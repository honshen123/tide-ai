<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\Crypto;
use app\common\EnvLoader;
use app\common\IdGenerator;
use app\common\SecurityConfig;
use app\service\payment\AlipayRsa2Gateway;
use app\service\payment\WechatV3Gateway;
use think\facade\Db;
use Throwable;

class BillingService
{
    public const RECHARGE_PACKAGES = [
        ['code' => 'pack_500',   'name' => '轻量体验包', 'amount' => 49.00,  'credits' => 500,   'bonus' => 50],
        ['code' => 'pack_2000',  'name' => '店铺常用包', 'amount' => 169.00, 'credits' => 2000,  'bonus' => 300],
        ['code' => 'pack_6000',  'name' => '爆款成长包', 'amount' => 459.00, 'credits' => 6000,  'bonus' => 1200],
        ['code' => 'pack_20000', 'name' => '品牌大卖包', 'amount' => 1399.00,'credits' => 20000, 'bonus' => 5000],
    ];

    public function listActiveRechargePackages(): array
    {
        try {
            $rows = Db::name('recharge_package')
                ->where('status', 1)
                ->order('sort_order', 'asc')
                ->order('id', 'asc')
                ->select()
                ->toArray();
            if (!empty($rows)) {
                return array_map(static function (array $r): array {
                    return [
                        'id'          => (int)$r['id'],
                        'code'        => (string)$r['code'],
                        'name'        => (string)$r['name'],
                        'description' => (string)($r['description'] ?? ''),
                        'amount'      => (float)$r['amount'],
                        'credits'     => (int)$r['credits'],
                        'bonus'       => (int)$r['bonus'],
                        'sort_order'  => (int)$r['sort_order'],
                        'status'      => (int)$r['status'],
                    ];
                }, $rows);
            }
        } catch (\Throwable) {
        }
        return self::RECHARGE_PACKAGES;
    }

    public function findActiveRechargePackage(string $packageCode): ?array
    {
        foreach ($this->listActiveRechargePackages() as $item) {
            if ((string)$item['code'] === $packageCode) {
                return $item;
            }
        }
        return null;
    }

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
            ->field('id, code, name, driver, is_default, is_sandbox, sort_order, app_id, mch_id, secret_encrypted, public_key')
            ->select()
            ->toArray();

        $visible = [];
        foreach ($rows as $row) {
            if (!$this->channelAvailable($row)) {
                continue;
            }
            unset($row['app_id'], $row['mch_id'], $row['secret_encrypted'], $row['public_key']);
            $visible[] = $row;
        }
        return $visible;
    }

    private function channelAvailable(array $channel): bool
    {
        return match ($channel['driver']) {
            'sandbox' => !SecurityConfig::isProduction(),
            'stripe_checkout' => StripeCheckoutService::ready(),
            'alipay_rsa2' => !empty($channel['app_id']) && (!empty($channel['secret_encrypted']) || !empty($channel['_has_secret'])) && !empty($channel['public_key']),
            'wechat_v3' => !empty($channel['app_id']) && !empty($channel['mch_id']) && (!empty($channel['secret_encrypted']) || !empty($channel['_has_secret'])) && !empty($channel['public_key']),
            default => false,
        };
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

        $effective = array_merge($channel, [
            'app_id'      => $appId,
            'mch_id'      => $mchId,
            'public_key'  => $publicKey,
            '_has_secret' => $hasSecret,
        ]);
        if ($newEnabled === 1 && !$this->channelAvailable($effective)) {
            throw new BizException('支付驱动未实现、缺少必填商户凭证或禁止在生产使用', 42247, 422);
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
        $rows = Db::name('payment_channel')->where('is_enabled', 1)->order('is_default', 'desc')->order('sort_order', 'asc')->select()->toArray();
        foreach ($rows as $row) {
            if (($code === '' || $row['code'] === $code) && $this->channelAvailable($row)) {
                return $row;
            }
        }
        throw new BizException('没有已启用且可实际使用的支付渠道', 50340, 503);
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
        if ($amount <= 0) { throw new BizException('免费套餐不可重复下单领取积分', 42249, 422); }
        CommercialPricing::assertGrant($amount, $credits);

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
        $pkg = $this->findActiveRechargePackage($packageCode);
        if (!$pkg) {
            throw new BizException('无效的积分充值档位', 42240, 422);
        }
        $channel = $this->resolveCheckoutChannel($channelCode);
        CommercialPricing::assertGrant((float)$pkg['amount'], (int)$pkg['credits'] + (int)$pkg['bonus']);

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
     * 验签支付异步回调（按订单对应后台支付渠道动态加载密钥进行 HMAC-SHA256 验签 + 幂等防重复到账）
     */
    public function handlePaymentCallback(string $rawBody, string $signature): array
    {
        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || empty($payload['order_no'])) {
            throw new BizException('支付回调参数无效', 42295, 422);
        }

        $orderNo = (string)$payload['order_no'];
        $paymentPre = Db::name('payment_transaction')->where('order_no', $orderNo)->find();
        if (!$paymentPre) {
            throw new BizException("支付订单 {$orderNo} 不存在", 40445, 404);
        }

        if (SecurityConfig::isProduction() || $paymentPre['channel'] !== 'sandbox') {
            throw new BizException('通用 HMAC 回调仅允许非生产沙箱订单', 40342, 403);
        }
        $secret = $this->resolveChannelSecret('sandbox');
        if (!Crypto::verifyHmac($rawBody, $signature, $secret)) {
            throw new BizException('支付回调签名验证失败，拒绝入账', 40195, 401);
        }
        if (($payload['payment_no'] ?? '') !== $paymentPre['payment_no']
            || ($payload['channel'] ?? '') !== 'sandbox'
            || !isset($payload['amount'], $payload['status'], $payload['channel_trade_no'])
            || StripeCheckoutService::cents((string)$payload['amount']) !== StripeCheckoutService::cents((string)$paymentPre['amount'])) {
            throw new BizException('支付回调订单、金额或状态缺失/不一致', 42296, 422);
        }
        return $this->settleVerifiedPayment($paymentPre, (string)$payload['channel_trade_no'], (string)$payload['status'], $payload);
    }

    /**
     * P0-2: 支付宝 RSA2 异步回调验签与幂等入账
     */
    public function handleAlipayCallback(string $rawBody, array $headers = []): array
    {
        $channel = Db::name('payment_channel')->where('driver', 'alipay_rsa2')->find();
        if (!$channel) {
            throw new BizException('支付宝支付渠道未配置', 40446, 404);
        }
        $secret = $this->resolveChannelSecret((string)$channel['code']);
        $verified = (new AlipayRsa2Gateway())->verifyCallback($rawBody, $headers, $channel, $secret);
        $orderNo = (string)($verified['order_no'] ?? '');
        $payment = Db::name('payment_transaction')
            ->where('order_no', $orderNo)
            ->where('channel', (string)$channel['code'])
            ->order('id', 'desc')
            ->find();
        if (!$payment) {
            throw new BizException("支付宝回调订单 {$orderNo} 不存在", 40445, 404);
        }
        $rawPayload = (array)($verified['raw_payload'] ?? []);
        $expectedAppId = trim((string)($channel['app_id'] ?? ''));
        $callbackAppId = trim((string)($rawPayload['app_id'] ?? ''));
        if ($expectedAppId !== '' && ($callbackAppId === '' || !hash_equals($expectedAppId, $callbackAppId))) {
            throw new BizException('支付宝回调缺少或 app_id 与当前商户配置不一致，拒绝入账', 42297, 422);
        }
        if (isset($rawPayload['total_amount']) && StripeCheckoutService::cents((string)$rawPayload['total_amount']) !== StripeCheckoutService::cents((string)$payment['amount'])) {
            throw new BizException('支付宝回调金额与订单金额不一致，拒绝入账', 42296, 422);
        }
        if (($verified['status'] ?? '') !== 'paid') {
            return ['order_no' => $orderNo, 'status' => (string)($verified['status'] ?? 'ignored'), 'ignored' => true];
        }
        return $this->settleVerifiedPayment($payment, (string)$verified['channel_trade_no'], 'paid', $rawPayload);
    }

    /**
     * P0-2: 微信支付 V3 异步回调验签、AEAD 解密与幂等入账
     */
    public function handleWechatCallback(string $rawBody, array $headers = []): array
    {
        $channel = Db::name('payment_channel')->where('driver', 'wechat_v3')->find();
        if (!$channel) {
            throw new BizException('微信支付渠道未配置', 40447, 404);
        }
        $secret = $this->resolveChannelSecret((string)$channel['code']);
        $verified = (new WechatV3Gateway())->verifyCallback($rawBody, $headers, $channel, $secret);
        $orderNo = (string)($verified['order_no'] ?? '');
        $payment = Db::name('payment_transaction')
            ->where('order_no', $orderNo)
            ->where('channel', (string)$channel['code'])
            ->order('id', 'desc')
            ->find();
        if (!$payment) {
            throw new BizException("微信回调订单 {$orderNo} 不存在", 40445, 404);
        }
        $rawPayload = (array)($verified['raw_payload'] ?? []);
        $wxTotalCents = isset($rawPayload['amount']['total']) ? (int)$rawPayload['amount']['total'] : null;
        if ($wxTotalCents !== null && $wxTotalCents !== StripeCheckoutService::cents((string)$payment['amount'])) {
            throw new BizException('微信回调金额与订单金额不一致，拒绝入账', 42296, 422);
        }
        if (($verified['status'] ?? '') !== 'paid') {
            return ['order_no' => $orderNo, 'status' => (string)($verified['status'] ?? 'ignored'), 'ignored' => true];
        }
        return $this->settleVerifiedPayment($payment, (string)$verified['channel_trade_no'], 'paid', $rawPayload);
    }

    /** Only called by the verified, provider-specific callback paths. */
    public function settleVerifiedPayment(array $paymentPre, string $channelTradeNo, string $cbStatus, array $payload): array
    {
        $orderNo = (string)$paymentPre['order_no'];
        if ($channelTradeNo === '' || strlen($channelTradeNo) > 128 || !in_array($cbStatus, ['paid', 'failed'], true)) {
            throw new BizException('Invalid payment state or transaction identifier', 42295, 422);
        }
        return Db::transaction(function () use ($orderNo, $channelTradeNo, $payload, $cbStatus, $paymentPre) {
            $payment = Db::name('payment_transaction')->where('order_no', $orderNo)->lock(true)->find();
            if (!$payment || $payment['payment_no'] !== $paymentPre['payment_no'] || $payment['channel'] !== $paymentPre['channel']) {
                throw new BizException('Payment order mismatch', 40445, 404);
            }
            if ($payment['status'] === 'refunded') {
                return ['order_no' => $orderNo, 'duplicated' => true, 'status' => 'refunded'];
            }
            if ($payment['status'] === 'succeeded') {
                if ($cbStatus === 'paid' && $payment['channel_trade_no'] !== $channelTradeNo) {
                    throw new BizException('Payment transaction mismatch', 40945, 409);
                }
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

            // Unique receipt prevents the same provider transaction crediting two orders.
            Db::name('payment_gateway_receipt')->insert([
                'channel' => $payment['channel'], 'trade_no' => $channelTradeNo, 'payment_no' => $payment['payment_no'],
            ]);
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
                NoticeService::sendToUser(
                    (int)$order['tenant_id'],
                    (int)$order['user_id'],
                    '积分充值到账',
                    "您购买的「{$order['package_name']}」已支付成功，{$totalCredits} 积分已实时到账（订单号：{$orderNo}）。",
                    'billing'
                );
            } else {
                $order = Db::name('membership_order')->where('order_no', $orderNo)->lock(true)->find();
                $plan = Db::name('membership_plan')->where('id', (int)$order['plan_id'])->find();
                $days = $order['billing_cycle'] === 'yearly' ? 365 : (int)($plan['duration_days'] ?: 30);
                $tenant = Db::name('sys_tenant')->where('id', (int)$order['tenant_id'])->lock(true)->find();
                $base = $tenant && (int)$tenant['plan_id'] === (int)$order['plan_id']
                    ? max(time(), (int)strtotime((string)$tenant['plan_expire_at'])) : time();
                $expireAt = date('Y-m-d H:i:s', strtotime("+{$days} days", $base));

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
                $planDisplayName = (string)($plan['name'] ?? '订阅套餐');
                NoticeService::sendToUser(
                    (int)$order['tenant_id'],
                    (int)$order['user_id'],
                    '订阅套餐已生效',
                    "您已成功开通「{$planDisplayName}」，有效期至 " . substr($expireAt, 0, 10) . "（订单号：{$orderNo}）。",
                    'billing'
                );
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
        if (SecurityConfig::isProduction()) { throw new BizException('生产环境禁止沙箱支付', 40340, 403); }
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
            'channel_trade_no' => 'SBX_' . $payment['payment_no'],
            'status'           => 'paid',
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

    private function buildCheckoutResponse(string $orderNo, string $paymentNo, string $orderType, float $amount, string $title, array $channel): array
    {
        $isSandbox = (int)$channel['is_sandbox'] === 1;
        $driver = (string)$channel['driver'];
        $gateway = [];
        $defaultNote = '当前选择后台启用的沙箱验签渠道，可在测试环境下模拟完成回调';
        $notifyUrl = (string)($channel['notify_url'] ?? '/api/v1/payment/callback');

        if (!$isSandbox) {
            if ($driver === 'stripe_checkout') {
                $gateway = (new StripeCheckoutService())->create($orderNo, $paymentNo, $amount, $title);
                $notifyUrl = '/api/v1/payment/stripe/webhook';
                $defaultNote = '请前往 Stripe 托管收银台完成支付；仅以服务端验签结果入账。';
            } elseif ($driver === 'alipay_rsa2') {
                $secret = $this->resolveChannelSecret((string)$channel['code']);
                $gateway = (new AlipayRsa2Gateway())->createCheckout(
                    ['order_no' => $orderNo, 'amount' => $amount, 'title' => $title],
                    $channel,
                    $secret
                );
                $notifyUrl = '/api/v1/payment/callback/alipay';
                $defaultNote = (string)($gateway['note'] ?? '请前往支付宝官方收银台完成付款');
            } elseif ($driver === 'wechat_v3') {
                $secret = $this->resolveChannelSecret((string)$channel['code']);
                $gateway = (new WechatV3Gateway())->createCheckout(
                    ['order_no' => $orderNo, 'amount' => $amount, 'title' => $title],
                    $channel,
                    $secret
                );
                $notifyUrl = '/api/v1/payment/callback/wechat';
                $defaultNote = (string)($gateway['note'] ?? '请使用微信扫码完成支付');
            }
        }

        return $gateway + [
            'order_no'          => $orderNo,
            'payment_no'        => $paymentNo,
            'order_type'        => $orderType,
            'title'             => $title,
            'amount'            => $amount,
            'channel'           => (string)$channel['code'],
            'channel_name'      => (string)$channel['name'],
            'driver'            => $driver,
            'is_sandbox'        => $isSandbox,
            'confirm_supported' => $isSandbox,
            'notify_url'        => $notifyUrl,
            'status'            => 'pending',
            'sandbox_note'      => $defaultNote,
        ];
    }

    /**
     * 定时巡检并自动补单所有超期未收到回调的 pending 真实支付订单（供 ops_cron.sh reconcile 调用）
     */
    public function reconcilePendingOrders(int $minAgeSeconds = 60, int $maxAgeHours = 48, int $limit = 100): array
    {
        $minAge = max(0, $minAgeSeconds);
        $maxAge = max(1, min(168, $maxAgeHours));
        $batch = max(1, min(500, $limit));

        $upperTime = date('Y-m-d H:i:s', time() - $minAge);
        $lowerTime = date('Y-m-d H:i:s', time() - $maxAge * 3600);

        $rows = Db::name('payment_transaction')
            ->alias('t')
            ->join('payment_channel c', 'c.code = t.channel')
            ->where('t.status', 'pending')
            ->where('c.is_sandbox', 0)
            ->whereIn('c.driver', ['alipay_rsa2', 'wechat_v3', 'stripe_checkout'])
            ->where('t.created_at', '<=', $upperTime)
            ->where('t.created_at', '>=', $lowerTime)
            ->field('t.id, t.order_no, t.tenant_id, t.channel, c.driver, t.created_at')
            ->order('t.id', 'asc')
            ->limit($batch)
            ->select()
            ->toArray();

        $settled = 0;
        $stillPending = 0;
        $errors = [];

        foreach ($rows as $row) {
            $orderNo = (string)$row['order_no'];
            $tenantId = (int)$row['tenant_id'];
            try {
                $res = $this->syncOrderStatus($orderNo, $tenantId);
                if (($res['status'] ?? '') === 'succeeded' || !empty($res['synced'])) {
                    $settled++;
                } else {
                    $stillPending++;
                }
            } catch (Throwable $e) {
                $errors[] = [
                    'order_no' => $orderNo,
                    'driver'   => (string)$row['driver'],
                    'error'    => mb_substr($e->getMessage(), 0, 200),
                ];
            }
        }

        return [
            'checked'       => count($rows),
            'settled'       => $settled,
            'still_pending' => $stillPending,
            'error_count'   => count($errors),
            'errors'        => $errors,
            'window'        => ['from' => $lowerTime, 'to' => $upperTime],
        ];
    }

    /**
     * 巡检超期仍处于 refunding / processing 状态的退款单（供 ops_cron.sh reconcile 收口告警）
     */
    public function reconcileRefundingOrders(int $minAgeMinutes = 5, int $limit = 100): array
    {
        $cutoff = date('Y-m-d H:i:s', time() - max(0, $minAgeMinutes) * 60);
        $rows = Db::name('payment_refund')
            ->alias('r')
            ->join('payment_transaction t', 't.order_no = r.order_no')
            ->whereIn('r.status', ['pending', 'processing'])
            ->where('r.created_at', '<=', $cutoff)
            ->field('r.refund_no, r.order_no, r.tenant_id, r.amount, r.status AS refund_status, r.created_at, t.channel, t.status AS tx_status')
            ->order('r.id', 'asc')
            ->limit(max(1, min(500, $limit)))
            ->select()
            ->toArray();

        $pendingReview = [];
        foreach ($rows as $row) {
            $pendingReview[] = [
                'refund_no'     => (string)$row['refund_no'],
                'order_no'      => (string)$row['order_no'],
                'channel'       => (string)$row['channel'],
                'amount'        => (float)$row['amount'],
                'refund_status' => (string)$row['refund_status'],
                'tx_status'     => (string)$row['tx_status'],
                'created_at'    => (string)$row['created_at'],
            ];
        }

        return [
            'stale_count'    => count($pendingReview),
            'cutoff'         => $cutoff,
            'pending_review' => $pendingReview,
        ];
    }

    /**
     * P0-002: 主动向支付网关查单并自动补单入账（解决异步回调丢包/延迟）
     */
    public function syncOrderStatus(string $orderNo): array
    {
        $tx = Db::name('payment_transaction')->where('order_no', $orderNo)->order('id', 'desc')->find();
        if (!$tx) {
            throw new BizException("订单 {$orderNo} 不存在", 40471, 404);
        }
        if (in_array((string)$tx['status'], ['paid', 'succeeded', 'refunded'], true)) {
            return [
                'order_no' => $orderNo,
                'status'   => (string)$tx['status'],
                'synced'   => false,
                'message'  => '订单已处于终态，无需重复查单',
            ];
        }

        $channel = Db::name('payment_channel')->where('code', (string)$tx['channel'])->find();
        if (!$channel) {
            throw new BizException('订单关联支付渠道配置不存在', 40472, 404);
        }
        $driver = (string)($channel['driver'] ?? 'sandbox');
        if ($driver === 'sandbox') {
            return [
                'order_no' => $orderNo,
                'status'   => (string)$tx['status'],
                'synced'   => false,
                'message'  => '沙箱渠道不支持上游主动查单',
            ];
        }

        $secret = $this->resolveChannelSecret((string)$channel['code']);
        $queryRes = match ($driver) {
            'alipay_rsa2'     => (new AlipayRsa2Gateway())->queryOrder($orderNo, $channel, $secret),
            'wechat_v3'       => (new WechatV3Gateway())->queryOrder($orderNo, $channel, $secret),
            'stripe_checkout' => (new StripeCheckoutService())->queryOrder($orderNo, $tx),
            default           => throw new BizException("渠道 {$driver} 暂不支持主动查单", 42271, 422),
        };

        if (($queryRes['status'] ?? '') === 'paid') {
            $this->settleVerifiedPayment(
                $tx,
                (string)($queryRes['channel_trade_no'] ?: ('SYNC_' . bin2hex(random_bytes(6)))),
                'paid',
                (array)($queryRes['raw_payload'] ?? [])
            );
            return [
                'order_no'         => $orderNo,
                'status'           => 'paid',
                'synced'           => true,
                'channel_trade_no' => (string)($queryRes['channel_trade_no'] ?? ''),
                'message'          => '主动查单确认已支付，已完成幂等入账',
            ];
        }

        return [
            'order_no' => $orderNo,
            'status'   => (string)($queryRes['status'] ?? 'pending'),
            'synced'   => false,
            'message'  => '上游订单当前状态：' . (string)($queryRes['status'] ?? 'pending'),
        ];
    }

    /**
     * P0-002: 管理员发起订单原路退款（校验状态、防重复退款、真实网关退款、积分回退与审计）
     */
    public function refundPaidOrder(string $orderNo, string $reason, int $adminUserId): array
    {
        $reason = trim($reason) ?: '管理员审核原路退款';
        $now = date('Y-m-d H:i:s');

        // P1: 先在事务内加行锁抢占 refunding 状态并持久化唯一 refund_no，严禁并发双退
        $claim = Db::transaction(function () use ($orderNo, $reason, $now) {
            $tx = Db::name('payment_transaction')
                ->where('order_no', $orderNo)
                ->order('id', 'desc')
                ->lock(true)
                ->find();
            if (!$tx) {
                throw new BizException("订单 {$orderNo} 不存在", 40471, 404);
            }
            if ((string)$tx['status'] === 'refunding') {
                throw new BizException('该订单退款正在处理中，请勿重复提交', 40972, 409);
            }
            if (!in_array((string)$tx['status'], ['paid', 'succeeded'], true)) {
                throw new BizException("仅已支付订单支持退款（当前状态：{$tx['status']}）", 40971, 409);
            }
            if (Db::name('payment_refund')->where('order_no', $orderNo)->whereIn('status', ['pending', 'processing', 'succeeded'])->find()) {
                throw new BizException('该订单已存在退款记录，禁止重复退款', 40972, 409);
            }

            $channel = Db::name('payment_channel')->where('code', (string)$tx['channel'])->find();
            $driver = (string)($channel['driver'] ?? 'sandbox');
            if ($driver === 'sandbox' && SecurityConfig::isProduction()) {
                throw new BizException('生产环境禁止模拟沙箱退款，请使用真实支付渠道', 42249, 422);
            }

            $refundNo = IdGenerator::generate('PRFD');
            $amount = (float)$tx['amount'];
            $originalStatus = (string)$tx['status'];

            Db::name('payment_refund')->insert([
                'refund_no'    => $refundNo,
                'payment_no'   => (string)$tx['payment_no'],
                'order_no'     => $orderNo,
                'tenant_id'    => (int)$tx['tenant_id'],
                'amount'       => $amount,
                'reason'       => mb_substr($reason, 0, 255),
                'status'       => 'processing',
                'processed_at' => null,
                'created_at'   => $now,
            ]);

            Db::name('payment_transaction')->where('id', (int)$tx['id'])->update([
                'status'     => 'refunding',
                'updated_at' => $now,
            ]);

            return [
                'tx'              => $tx,
                'channel'         => $channel,
                'driver'          => $driver,
                'refund_no'       => $refundNo,
                'amount'          => $amount,
                'original_status' => $originalStatus,
            ];
        });

        $tx = $claim['tx'];
        $channel = $claim['channel'];
        $driver = $claim['driver'];
        $refundNo = $claim['refund_no'];
        $amount = $claim['amount'];
        $originalStatus = $claim['original_status'];

        // P0-3: 在数据库事务外使用已持久化的唯一 refund_no 调外部网关；失败时回滚状态为原已支付状态
        try {
            $gatewayRes = match ($driver) {
                'sandbox' => [
                    'refund_no'         => $refundNo,
                    'channel_refund_no' => 'SBX_RFD_' . bin2hex(random_bytes(6)),
                    'status'            => 'succeeded',
                    'raw_payload'       => ['driver' => 'sandbox', 'sandbox' => true],
                ],
                'alipay_rsa2' => (new AlipayRsa2Gateway())->refund(
                    [
                        'order_no'     => $orderNo,
                        'refund_no'    => $refundNo,
                        'amount'       => $amount,
                        'total_amount' => $amount,
                        'reason'       => $reason,
                    ],
                    $channel,
                    $this->resolveChannelSecret((string)$channel['code'])
                ),
                'wechat_v3' => (new WechatV3Gateway())->refund(
                    [
                        'order_no'     => $orderNo,
                        'refund_no'    => $refundNo,
                        'amount'       => $amount,
                        'total_amount' => $amount,
                        'reason'       => $reason,
                    ],
                    $channel,
                    $this->resolveChannelSecret((string)$channel['code'])
                ),
                'stripe_checkout' => (new StripeCheckoutService())->refund($orderNo, $refundNo, $amount, $reason, $tx),
                default => throw new BizException("支付渠道驱动 {$driver} 暂不支持原路退款，已拒绝假成功回写", 42248, 422),
            };
        } catch (Throwable $e) {
            // 区分确定性拒绝（4xx 业务异常）与网络超时/5xx 未知结果：未知结果保留 refunding 防止重复发起退款
            $isDeterministicReject = $e instanceof BizException && $e->getHttpStatus() < 500;
            if ($isDeterministicReject) {
                Db::transaction(function () use ($tx, $refundNo, $originalStatus) {
                    $failNow = date('Y-m-d H:i:s');
                    Db::name('payment_refund')->where('refund_no', $refundNo)->update([
                        'status'       => 'failed',
                        'processed_at' => $failNow,
                    ]);
                    Db::name('payment_transaction')
                        ->where('id', (int)$tx['id'])
                        ->where('status', 'refunding')
                        ->update([
                            'status'     => $originalStatus,
                            'updated_at' => $failNow,
                        ]);
                });
            } else {
                Db::name('sys_operation_log')->insert([
                    'tenant_id'       => (int)$tx['tenant_id'],
                    'user_id'         => $adminUserId,
                    'module'          => 'admin_order',
                    'action'          => 'refund_order_unknown',
                    'http_method'     => 'POST',
                    'path'            => "/api/v1/admin/orders/{$orderNo}/refund",
                    'ip'              => '127.0.0.1',
                    'request_summary' => json_encode([
                        'order_no'  => $orderNo,
                        'refund_no' => $refundNo,
                        'amount'    => $amount,
                        'error'     => mb_substr($e->getMessage(), 0, 200),
                    ], JSON_UNESCAPED_UNICODE),
                    'response_code'   => 502,
                    'duration_ms'     => 0,
                    'created_at'      => date('Y-m-d H:i:s'),
                ]);
            }
            throw $e;
        }

        $gatewayStatus = (string)($gatewayRes['status'] ?? 'succeeded');
        $doneNow = date('Y-m-d H:i:s');

        return Db::transaction(function () use ($tx, $orderNo, $refundNo, $amount, $reason, $adminUserId, $gatewayRes, $gatewayStatus, $doneNow) {
            $lockedTx = Db::name('payment_transaction')->where('id', (int)$tx['id'])->lock(true)->find();
            if (!$lockedTx) {
                throw new BizException('订单记录不存在', 40471, 404);
            }

            $tenantId = (int)$lockedTx['tenant_id'];

            // P1: 若上游网关返回异步处理中（processing），仅保留退款中状态，严禁提前扣分/降级/冲减营收
            if ($gatewayStatus !== 'succeeded') {
                Db::name('payment_refund')->where('refund_no', $refundNo)->update([
                    'status'       => 'processing',
                    'processed_at' => null,
                ]);
                Db::name('sys_operation_log')->insert([
                    'tenant_id'       => $tenantId,
                    'user_id'         => $adminUserId,
                    'module'          => 'admin_order',
                    'action'          => 'refund_order_processing',
                    'http_method'     => 'POST',
                    'path'            => "/api/v1/admin/orders/{$orderNo}/refund",
                    'ip'              => '127.0.0.1',
                    'request_summary' => json_encode([
                        'order_no' => $orderNo,
                        'refund_no' => $refundNo,
                        'amount' => $amount,
                        'status' => 'processing',
                        'reason' => $reason,
                    ], JSON_UNESCAPED_UNICODE),
                    'response_code'   => 202,
                    'duration_ms'     => 0,
                    'created_at'      => $doneNow,
                ]);
                return [
                    'order_no'          => $orderNo,
                    'refund_no'         => $refundNo,
                    'channel_refund_no' => (string)($gatewayRes['channel_refund_no'] ?? $refundNo),
                    'amount'            => $amount,
                    'deducted_credits'  => 0,
                    'plan_downgraded'   => false,
                    'status'            => 'processing',
                    'message'           => '上游渠道已受理退款，待异步回调确认到账后再执行积分回退与权益降级',
                ];
            }

            Db::name('payment_refund')->where('refund_no', $refundNo)->update([
                'status'       => 'succeeded',
                'processed_at' => $doneNow,
            ]);

            Db::name('payment_transaction')->where('id', (int)$lockedTx['id'])->update([
                'status'     => 'refunded',
                'updated_at' => $doneNow,
            ]);

            $clawbackCredits = 0;
            $planDowngraded = false;
            $orderUserId = 0;
            if ((string)$lockedTx['order_type'] === 'recharge') {
                $ord = Db::name('recharge_order')->where('order_no', $orderNo)->lock(true)->find();
                Db::name('recharge_order')->where('order_no', $orderNo)->update(['status' => 'refunded', 'updated_at' => $doneNow]);
                $clawbackCredits = (int)($ord['credits_amount'] ?? 0) + (int)($ord['bonus_credits'] ?? 0);
                $orderUserId = (int)($ord['user_id'] ?? 0);
            } else {
                $ord = Db::name('membership_order')->where('order_no', $orderNo)->lock(true)->find();
                Db::name('membership_order')->where('order_no', $orderNo)->update(['status' => 'refunded', 'updated_at' => $doneNow]);
                $clawbackCredits = (int)($ord['credits_granted'] ?? 0);
                $orderUserId = (int)($ord['user_id'] ?? 0);

                $otherActiveOrder = Db::name('membership_order')
                    ->where('tenant_id', $tenantId)
                    ->where('status', 'paid')
                    ->where('order_no', '<>', $orderNo)
                    ->where('expire_at', '>', $doneNow)
                    ->order('expire_at', 'desc')
                    ->find();
                if ($otherActiveOrder) {
                    $fallbackPlan = Db::name('membership_plan')->where('id', (int)$otherActiveOrder['plan_id'])->find();
                    $fallbackExpire = (string)$otherActiveOrder['expire_at'];
                } else {
                    $fallbackPlan = Db::name('membership_plan')->where('code', 'free')->find();
                    $fallbackExpire = null;
                }
                if ($fallbackPlan) {
                    Db::name('sys_tenant')->where('id', $tenantId)->update([
                        'plan_id'             => (int)$fallbackPlan['id'],
                        'plan_expire_at'      => $fallbackExpire,
                        'storage_quota_bytes' => (int)$fallbackPlan['storage_quota_gb'] * 1024 * 1024 * 1024,
                        'max_concurrency'     => (int)$fallbackPlan['max_concurrency'],
                        'max_members'         => (int)$fallbackPlan['max_team_members'],
                        'updated_at'          => $doneNow,
                    ]);
                    $planDowngraded = true;
                }
            }

            $deductedCredits = 0;
            if ($clawbackCredits > 0) {
                $acct = Db::name('credit_account')->where('tenant_id', $tenantId)->lock(true)->find();
                $deduct = min($clawbackCredits, max(0, (int)($acct['available_credits'] ?? 0)));
                if ($deduct > 0) {
                    (new CreditService())->adminAdjust(
                        $tenantId,
                        $adminUserId,
                        -$deduct,
                        "订单 {$orderNo} 原路退款回退积分（退款单 {$refundNo}）"
                    );
                    $deductedCredits = $deduct;
                }
            }

            $statDate = !empty($lockedTx['paid_at']) ? substr((string)$lockedTx['paid_at'], 0, 10) : date('Y-m-d');
            Db::execute(
                'UPDATE statistics_daily SET recharge_revenue = GREATEST(0, recharge_revenue - ?) WHERE stat_date = ?',
                [$amount, $statDate]
            );

            Db::name('sys_operation_log')->insert([
                'tenant_id'       => $tenantId,
                'user_id'         => $adminUserId,
                'module'          => 'admin_order',
                'action'          => 'refund_order',
                'http_method'     => 'POST',
                'path'            => "/api/v1/admin/orders/{$orderNo}/refund",
                'ip'              => '127.0.0.1',
                'request_summary' => json_encode([
                    'order_no'         => $orderNo,
                    'refund_no'        => $refundNo,
                    'amount'           => $amount,
                    'deducted_credits' => $deductedCredits,
                    'plan_downgraded'  => $planDowngraded,
                    'reason'           => $reason,
                ], JSON_UNESCAPED_UNICODE),
                'response_code'   => 200,
                'duration_ms'     => 0,
                'created_at'      => $doneNow,
            ]);

            if ($orderUserId > 0) {
                NoticeService::sendToUser(
                    $tenantId,
                    $orderUserId,
                    '订单退款完成',
                    "订单 {$orderNo} 已原路退款 ¥" . number_format($amount, 2) . ($deductedCredits > 0 ? "，并回退 {$deductedCredits} 积分" : '') . '。',
                    'billing'
                );
            }

            return [
                'order_no'          => $orderNo,
                'refund_no'         => $refundNo,
                'channel_refund_no' => (string)($gatewayRes['channel_refund_no'] ?? $refundNo),
                'amount'            => $amount,
                'deducted_credits'  => $deductedCredits,
                'plan_downgraded'   => $planDowngraded,
                'status'            => 'succeeded',
            ];
        });
    }
}
