<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\Crypto;
use app\common\EnvLoader;
use app\common\IdGenerator;
use app\service\payment\AlipayRsa2Gateway;
use app\service\payment\PaymentGatewayInterface;
use app\service\payment\StripeCheckoutGateway;
use app\service\payment\WechatV3Gateway;
use think\facade\Db;

class BillingService
{
    public const RECHARGE_PACKAGES = [
        ['code' => 'pack_500',   'name' => '轻量体验包', 'amount' => 49.00,  'credits' => 500,   'bonus' => 50],
        ['code' => 'pack_2000',  'name' => '店铺常用包', 'amount' => 169.00, 'credits' => 2000,  'bonus' => 300],
        ['code' => 'pack_6000',  'name' => '爆款成长包', 'amount' => 459.00, 'credits' => 6000,  'bonus' => 1200],
        ['code' => 'pack_20000', 'name' => '品牌大卖包', 'amount' => 1399.00,'credits' => 20000, 'bonus' => 5000],
    ];

    public function listAdminChannels(): array
    {
        $rows = Db::name('payment_channel')->order('sort_order', 'asc')->order('id', 'asc')->select()->toArray();
        foreach ($rows as &$r) {
            $r['has_secret'] = !empty($r['secret_encrypted']);
            $r['extra_config'] = json_decode((string)($r['extra_config_json'] ?? '{}'), true) ?: [];
            unset($r['secret_encrypted']);
        }
        unset($r);
        return $rows;
    }

    public function getEnabledChannels(): array
    {
        $rows = Db::name('payment_channel')
            ->where('is_enabled', 1)
            ->order('is_default', 'desc')
            ->order('sort_order', 'asc')
            ->field('id, code, name, driver, is_default, is_sandbox, sort_order')
            ->select()
            ->toArray();
        return $rows;
    }

    public function updateAdminChannel(int $id, array $payload): array
    {
        $channel = Db::name('payment_channel')->where('id', $id)->find();
        if (!$channel) {
            throw new BizException('支付渠道不存在', 40446, 404);
        }

        $now = date('Y-m-d H:i:s');
        $newEnabled = array_key_exists('is_enabled', $payload) ? ((int)$payload['is_enabled'] === 1 ? 1 : 0) : (int)$channel['is_enabled'];
        $newDefault = array_key_exists('is_default', $payload) ? ((int)$payload['is_default'] === 1 ? 1 : 0) : (int)$channel['is_default'];
        if ($newDefault === 1) {
            $newEnabled = 1;
        }

        $appId = array_key_exists('app_id', $payload) ? trim((string)$payload['app_id']) : (string)($channel['app_id'] ?? '');
        $mchId = array_key_exists('mch_id', $payload) ? trim((string)$payload['mch_id']) : (string)($channel['mch_id'] ?? '');
        $publicKey = array_key_exists('public_key', $payload) ? trim((string)$payload['public_key']) : (string)($channel['public_key'] ?? '');
        $notifyUrl = array_key_exists('notify_url', $payload) ? trim((string)$payload['notify_url']) : (string)($channel['notify_url'] ?? '/api/v1/payment/callback');

        if ($notifyUrl !== '' && !str_starts_with($notifyUrl, '/') && !preg_match('#^https?://#i', $notifyUrl)) {
            throw new BizException('回调地址格式无效，须以 / 或 http(s):// 开头', 42246, 422);
        }

        $newSecret = trim((string)($payload['secret'] ?? ''));
        $hasSecret = !empty($channel['secret_encrypted']) || $newSecret !== '';

        // 启用非沙箱生产支付渠道时，必须已配置 AppID 与密钥
        if ($newEnabled === 1 && (int)$channel['is_sandbox'] === 0) {
            if ($appId === '' || !$hasSecret) {
                throw new BizException('启用生产支付渠道前，请先配置 AppID/应用标识 与 商户密钥', 42247, 422);
            }
        }

        $update = [
            'name'       => trim((string)($payload['name'] ?? $channel['name'])) ?: $channel['name'],
            'is_enabled' => $newEnabled,
            'is_default' => $newDefault,
            'app_id'     => $appId !== '' ? $appId : null,
            'mch_id'     => $mchId !== '' ? $mchId : null,
            'public_key' => $publicKey !== '' ? $publicKey : null,
            'notify_url' => $notifyUrl !== '' ? $notifyUrl : '/api/v1/payment/callback',
            'updated_at' => $now,
        ];

        if ($newSecret !== '') {
            $update['secret_encrypted'] = Crypto::encrypt($newSecret);
            $update['secret_masked'] = Crypto::maskSecret($newSecret);
        }

        if (isset($payload['extra_config']) && is_array($payload['extra_config'])) {
            $update['extra_config_json'] = json_encode($payload['extra_config'], JSON_UNESCAPED_UNICODE);
        }

        Db::transaction(function () use ($id, $newDefault, $update, $channel, $newEnabled, $now) {
            if ($newDefault === 1) {
                Db::name('payment_channel')->where('id', '<>', $id)->update(['is_default' => 0, 'updated_at' => $now]);
            }
            Db::name('payment_channel')->where('id', $id)->update($update);
            // 同步 sandbox_enabled 全局开关以保持旧逻辑兼容
            if ($channel['code'] === 'sandbox') {
                Db::name('system_config')->where('config_key', 'sandbox_enabled')->update([
                    'config_value' => $newEnabled === 1 ? 'true' : 'false',
                    'updated_at'   => $now,
                ]);
            }
        });

        $updated = Db::name('payment_channel')->where('id', $id)->find();
        $updated['has_secret'] = !empty($updated['secret_encrypted']);
        $updated['extra_config'] = json_decode((string)($updated['extra_config_json'] ?? '{}'), true) ?: [];
        unset($updated['secret_encrypted']);
        return $updated;
    }

    private function resolveCheckoutChannel(?string $requestedCode): array
    {
        $code = trim((string)$requestedCode);
        if ($code !== '') {
            $ch = Db::name('payment_channel')->where('code', $code)->where('is_enabled', 1)->find();
            if (!$ch) {
                throw new BizException("所选支付渠道 [{$code}] 未启用或不存在", 42248, 422);
            }
            return $ch;
        }
        $ch = Db::name('payment_channel')->where('is_enabled', 1)->order('is_default', 'desc')->order('sort_order', 'asc')->find();
        if (!$ch) {
            throw new BizException('平台尚未启用任何支付渠道，请联系管理员在后台配置', 50340, 503);
        }
        return $ch;
    }

    public function createMembershipOrder(int $tenantId, int $userId, int $planId, string $cycle = 'monthly', ?string $channelCode = null): array
    {
        $plan = Db::name('membership_plan')->where('id', $planId)->where('status', 1)->find();
        if (!$plan) {
            throw new BizException('所选套餐不存在', 40440, 404);
        }
        $channel = $this->resolveCheckoutChannel($channelCode);
        $cycle = $cycle === 'yearly' ? 'yearly' : 'monthly';
        $amount = $cycle === 'yearly' ? (float)$plan['price_yearly'] : (float)$plan['price_monthly'];
        $credits = (int)$plan['monthly_credits'] * ($cycle === 'yearly' ? 12 : 1);

        $tenant = Db::name('sys_tenant')->where('id', $tenantId)->find();
        $orderType = 'new';
        if ($tenant && (int)$tenant['plan_id'] === $planId) {
            $orderType = 'renew';
        } elseif ($tenant && (int)$tenant['plan_id'] > 0 && (int)$tenant['plan_id'] !== $planId) {
            $orderType = 'upgrade';
        }

        $orderNo = IdGenerator::generate('MORD');
        $paymentNo = IdGenerator::generate('PAY');
        $now = date('Y-m-d H:i:s');

        Db::transaction(function () use ($orderNo, $paymentNo, $tenantId, $userId, $planId, $cycle, $amount, $credits, $orderType, $channel, $now) {
            Db::name('membership_order')->insert([
                'order_no'        => $orderNo,
                'tenant_id'       => $tenantId,
                'user_id'         => $userId,
                'plan_id'         => $planId,
                'billing_cycle'   => $cycle,
                'amount'          => $amount,
                'credits_granted' => $credits,
                'order_type'      => $orderType,
                'status'          => 'pending',
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);

            Db::name('payment_transaction')->insert([
                'payment_no' => $paymentNo,
                'order_type' => 'membership',
                'order_no'   => $orderNo,
                'tenant_id'  => $tenantId,
                'channel'    => (string)$channel['code'],
                'amount'     => $amount,
                'status'     => 'pending',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        return $this->buildCheckoutResponse($orderNo, $paymentNo, 'membership', $amount, $plan['name'], $channel);
    }

    public function createRechargeOrder(int $tenantId, int $userId, string $packageCode, ?string $channelCode = null): array
    {
        $pkg = null;
        foreach (self::RECHARGE_PACKAGES as $item) {
            if ($item['code'] === $packageCode) {
                $pkg = $item;
                break;
            }
        }
        if (!$pkg) {
            throw new BizException('无效的积分充值档位', 42240, 422);
        }
        $channel = $this->resolveCheckoutChannel($channelCode);

        $orderNo = IdGenerator::generate('RORD');
        $paymentNo = IdGenerator::generate('PAY');
        $now = date('Y-m-d H:i:s');

        Db::transaction(function () use ($orderNo, $paymentNo, $tenantId, $userId, $pkg, $channel, $now) {
            Db::name('recharge_order')->insert([
                'order_no'       => $orderNo,
                'tenant_id'      => $tenantId,
                'user_id'        => $userId,
                'package_name'   => $pkg['name'],
                'amount'         => $pkg['amount'],
                'credits_amount' => $pkg['credits'],
                'bonus_credits'  => $pkg['bonus'],
                'status'         => 'pending',
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);

            Db::name('payment_transaction')->insert([
                'payment_no' => $paymentNo,
                'order_type' => 'recharge',
                'order_no'   => $orderNo,
                'tenant_id'  => $tenantId,
                'channel'    => (string)$channel['code'],
                'amount'     => $pkg['amount'],
                'status'     => 'pending',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        return $this->buildCheckoutResponse($orderNo, $paymentNo, 'recharge', (float)$pkg['amount'], $pkg['name'], $channel);
    }

    /**
     * 验签支付异步回调（支持 Stripe-Signature / 支付宝 RSA2 / 微信支付 V3 AEAD-AES-256-GCM / 沙箱 HMAC-SHA256）
     */
    public function handlePaymentCallback(string $rawBody, string $signature, array $headers = [], ?string $channelHint = null): array
    {
        $normHeaders = [];
        foreach ($headers as $k => $v) {
            $normHeaders[strtolower((string)$k)] = is_array($v) ? (string)($v[0] ?? '') : (string)$v;
        }
        if ($signature !== '' && empty($normHeaders['x-tide-signature'])) {
            $normHeaders['x-tide-signature'] = $signature;
        }

        $channelCode = $channelHint ? strtolower(trim($channelHint)) : '';
        $parsedPre = json_decode($rawBody, true);
        if ($channelCode === '' && is_array($parsedPre) && !empty($parsedPre['order_no'])) {
            $pRow = Db::name('payment_transaction')->where('order_no', (string)$parsedPre['order_no'])->find();
            if (!$pRow) {
                throw new BizException("支付订单 {$parsedPre['order_no']} 不存在", 40445, 404);
            }
            $channelCode = (string)$pRow['channel'];
        }
        if ($channelCode === '') {
            $channelCode = 'sandbox';
        }

        $channel = Db::name('payment_channel')->where('code', $channelCode)->find();
        $secret = $this->resolveChannelSecret($channelCode);
        $gateway = $this->resolveGateway((string)($channel['driver'] ?? 'sandbox'));

        if ($gateway !== null && $channel !== null) {
            $verified = $gateway->verifyCallback($rawBody, $normHeaders, $channel, $secret);
            $orderNo = $verified['order_no'];
            $channelTradeNo = $verified['channel_trade_no'];
            $cbStatus = $verified['status'];
            $payload = $verified['raw_payload'];
        } else {
            if (!Crypto::verifyHmac($rawBody, (string)($normHeaders['x-tide-signature'] ?? ''), $secret)) {
                throw new BizException('支付回调签名验证失败，拒绝入账', 40195, 401);
            }
            if (!is_array($parsedPre) || empty($parsedPre['order_no'])) {
                throw new BizException('支付回调参数无效', 42295, 422);
            }
            $orderNo = (string)$parsedPre['order_no'];
            $channelTradeNo = (string)($parsedPre['channel_trade_no'] ?? ('SBX_' . bin2hex(random_bytes(6))));
            $cbStatus = strtolower(trim((string)($parsedPre['status'] ?? 'paid')));
            $payload = $parsedPre;
        }

        return Db::transaction(function () use ($orderNo, $channelTradeNo, $payload, $cbStatus) {
            $payment = Db::name('payment_transaction')->where('order_no', $orderNo)->lock(true)->find();
            if (!$payment) {
                throw new BizException("支付订单 {$orderNo} 不存在", 40445, 404);
            }
            if ($payment['status'] === 'succeeded') {
                return ['order_no' => $orderNo, 'duplicated' => true, 'status' => 'paid'];
            }

            $now = date('Y-m-d H:i:s');
            if (!in_array($cbStatus, ['paid', 'succeeded', 'success'], true)) {
                if ($payment['status'] === 'failed') {
                    return ['order_no' => $orderNo, 'duplicated' => true, 'status' => 'failed'];
                }
                Db::name('payment_transaction')->where('id', $payment['id'])->update([
                    'channel_trade_no'  => $channelTradeNo,
                    'status'            => 'failed',
                    'callback_verified' => 1,
                    'callback_payload'  => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    'updated_at'        => $now,
                ]);
                $orderTable = $payment['order_type'] === 'recharge' ? 'recharge_order' : 'membership_order';
                Db::name($orderTable)->where('order_no', $orderNo)->update([
                    'status'     => 'failed',
                    'updated_at' => $now,
                ]);
                return ['order_no' => $orderNo, 'duplicated' => false, 'status' => 'failed'];
            }

            $creditService = new CreditService();

            Db::name('payment_transaction')->where('id', $payment['id'])->update([
                'channel_trade_no'  => $channelTradeNo,
                'status'            => 'succeeded',
                'callback_verified' => 1,
                'callback_payload'  => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'paid_at'           => $now,
                'updated_at'        => $now,
            ]);

            if ($payment['order_type'] === 'recharge') {
                $order = Db::name('recharge_order')->where('order_no', $orderNo)->lock(true)->find();
                Db::name('recharge_order')->where('id', $order['id'])->update([
                    'status'     => 'paid',
                    'paid_at'    => $now,
                    'updated_at' => $now,
                ]);
                $totalCredits = (int)$order['credits_amount'] + (int)$order['bonus_credits'];
                $creditService->grantCredits(
                    (int)$order['tenant_id'],
                    (int)$order['user_id'],
                    'recharge',
                    $totalCredits,
                    'order',
                    $orderNo,
                    "积分充值 [{$order['package_name']}] 到账 {$totalCredits} 积分",
                    "order_pay:{$orderNo}"
                );
            } else {
                $order = Db::name('membership_order')->where('order_no', $orderNo)->lock(true)->find();
                $plan = Db::name('membership_plan')->where('id', (int)$order['plan_id'])->find();
                $days = $order['billing_cycle'] === 'yearly' ? 365 : (int)($plan['duration_days'] ?: 30);
                $expireAt = date('Y-m-d H:i:s', strtotime("+{$days} days"));

                Db::name('membership_order')->where('id', $order['id'])->update([
                    'status'     => 'paid',
                    'paid_at'    => $now,
                    'expire_at'  => $expireAt,
                    'updated_at' => $now,
                ]);

                if ($plan) {
                    Db::name('sys_tenant')->where('id', (int)$order['tenant_id'])->update([
                        'plan_id'             => (int)$plan['id'],
                        'plan_expire_at'      => $expireAt,
                        'storage_quota_bytes' => (int)$plan['storage_quota_gb'] * 1024 * 1024 * 1024,
                        'max_concurrency'     => (int)$plan['max_concurrency'],
                        'max_members'         => (int)$plan['max_team_members'],
                        'updated_at'          => $now,
                    ]);
                }

                if ((int)$order['credits_granted'] > 0) {
                    $creditService->grantCredits(
                        (int)$order['tenant_id'],
                        (int)$order['user_id'],
                        'plan_grant',
                        (int)$order['credits_granted'],
                        'order',
                        $orderNo,
                        "开通套餐 [{$plan['name']}] 赠送 {$order['credits_granted']} 积分",
                        "order_pay:{$orderNo}"
                    );
                }
            }

            // 更新营收统计
            $today = date('Y-m-d');
            Db::execute(
                "INSERT INTO statistics_daily (stat_date, recharge_revenue, gross_profit) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE recharge_revenue = recharge_revenue + VALUES(recharge_revenue), gross_profit = gross_profit + VALUES(gross_profit)",
                [$today, (float)$payment['amount'], (float)$payment['amount']]
            );

            return ['order_no' => $orderNo, 'duplicated' => false, 'status' => 'paid'];
        });
    }

    /**
     * 沙箱快捷完成支付（仅限 sandbox 渠道订单，服务端自行签名并走完整回调验签状态机）
     */
    public function confirmSandboxPayment(int $tenantId, string $orderNo): array
    {
        $sandboxCh = Db::name('payment_channel')->where('code', 'sandbox')->find();
        $enabled = $sandboxCh ? ((int)$sandboxCh['is_enabled'] === 1) : (Db::name('system_config')->where('config_key', 'sandbox_enabled')->value('config_value') !== 'false');
        if (!$enabled) {
            throw new BizException('沙箱支付已关闭，请使用生产支付渠道', 40340, 403);
        }
        $payment = Db::name('payment_transaction')->where('order_no', $orderNo)->where('tenant_id', $tenantId)->find();
        if (!$payment) {
            throw new BizException('订单不存在或无权操作', 40445, 404);
        }
        if ($payment['channel'] !== 'sandbox') {
            throw new BizException('非沙箱渠道订单禁止调用沙箱确认接口', 40341, 403);
        }
        $body = json_encode([
            'order_no'         => $orderNo,
            'payment_no'       => $payment['payment_no'],
            'amount'           => $payment['amount'],
            'channel'          => 'sandbox',
            'channel_trade_no' => 'SBX_' . bin2hex(random_bytes(6)),
            'paid_at'          => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE);
        $secret = $this->resolveChannelSecret('sandbox');
        $sig = Crypto::signHmac($body, $secret);
        return $this->handlePaymentCallback($body, $sig);
    }

    private function resolveChannelSecret(string $channelCode): string
    {
        $ch = Db::name('payment_channel')->where('code', $channelCode)->find();
        if ($ch && !empty($ch['secret_encrypted'])) {
            $dec = Crypto::decrypt((string)$ch['secret_encrypted']);
            if ($dec !== null && $dec !== '') {
                return $dec;
            }
        }
        if ($channelCode === 'sandbox') {
            return (string)EnvLoader::get('PAYMENT_SANDBOX_SECRET', 'tide-payment-sandbox-secret-change-me-2026');
        }
        throw new BizException("支付渠道 [{$channelCode}] 尚未配置回调验签密钥", 50341, 503);
    }

    private function resolveGateway(string $driver): ?PaymentGatewayInterface
    {
        return match ($driver) {
            'stripe_checkout' => new StripeCheckoutGateway(),
            'alipay_rsa2'     => new AlipayRsa2Gateway(),
            'wechat_v3'       => new WechatV3Gateway(),
            default           => null,
        };
    }

    private function buildCheckoutResponse(string $orderNo, string $paymentNo, string $orderType, float $amount, string $title, array $channel): array
    {
        $isSandbox = (int)$channel['is_sandbox'] === 1;
        $base = [
            'order_no'          => $orderNo,
            'payment_no'        => $paymentNo,
            'order_type'        => $orderType,
            'title'             => $title,
            'amount'            => $amount,
            'channel'           => (string)$channel['code'],
            'channel_name'      => (string)$channel['name'],
            'driver'            => (string)$channel['driver'],
            'is_sandbox'        => $isSandbox,
            'confirm_supported' => $isSandbox,
            'checkout_mode'     => $isSandbox ? 'sandbox' : 'pending_gateway_config',
            'checkout_url'      => null,
            'qr_code_url'       => null,
            'notify_url'        => (string)($channel['notify_url'] ?? '/api/v1/payment/callback'),
            'status'            => 'pending',
            'sandbox_note'      => '当前选择后台启用的沙箱验签渠道，可在测试环境下模拟完成回调',
        ];

        if (!$isSandbox) {
            $gateway = $this->resolveGateway((string)$channel['driver']);
            if ($gateway !== null) {
                $secret = $this->resolveChannelSecret((string)$channel['code']);
                $gwData = $gateway->createCheckout($base, $channel, $secret);
                $base['checkout_mode'] = (string)($gwData['checkout_mode'] ?? 'redirect');
                $base['checkout_url'] = $gwData['checkout_url'] ?? null;
                $base['qr_code_url'] = $gwData['qr_code_url'] ?? null;
                $base['sandbox_note'] = (string)($gwData['note'] ?? "已接入 [{$channel['name']}] 支付网关");
            }
        }
        return $base;
    }
}
