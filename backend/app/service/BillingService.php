<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\Crypto;
use app\common\EnvLoader;
use app\common\IdGenerator;
use think\facade\Db;

class BillingService
{
    public const RECHARGE_PACKAGES = [
        ['code' => 'pack_500',   'name' => '轻量体验包', 'amount' => 49.00,  'credits' => 500,   'bonus' => 50],
        ['code' => 'pack_2000',  'name' => '店铺常用包', 'amount' => 169.00, 'credits' => 2000,  'bonus' => 300],
        ['code' => 'pack_6000',  'name' => '爆款成长包', 'amount' => 459.00, 'credits' => 6000,  'bonus' => 1200],
        ['code' => 'pack_20000', 'name' => '品牌大卖包', 'amount' => 1399.00,'credits' => 20000, 'bonus' => 5000],
    ];

    public function createMembershipOrder(int $tenantId, int $userId, int $planId, string $cycle = 'monthly'): array
    {
        $plan = Db::name('membership_plan')->where('id', $planId)->where('status', 1)->find();
        if (!$plan) {
            throw new BizException('所选套餐不存在', 40440, 404);
        }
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

        Db::transaction(function () use ($orderNo, $paymentNo, $tenantId, $userId, $planId, $cycle, $amount, $credits, $orderType, $now) {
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
                'channel'    => 'sandbox',
                'amount'     => $amount,
                'status'     => 'pending',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        return $this->buildSandboxPayResponse($orderNo, $paymentNo, 'membership', $amount, $plan['name']);
    }

    public function createRechargeOrder(int $tenantId, int $userId, string $packageCode): array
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

        $orderNo = IdGenerator::generate('RORD');
        $paymentNo = IdGenerator::generate('PAY');
        $now = date('Y-m-d H:i:s');

        Db::transaction(function () use ($orderNo, $paymentNo, $tenantId, $userId, $pkg, $now) {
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
                'channel'    => 'sandbox',
                'amount'     => $pkg['amount'],
                'status'     => 'pending',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        return $this->buildSandboxPayResponse($orderNo, $paymentNo, 'recharge', (float)$pkg['amount'], $pkg['name']);
    }

    /**
     * 验签支付异步回调（严格 HMAC-SHA256 签名校验 + 幂等防重复到账）
     */
    public function handlePaymentCallback(string $rawBody, string $signature): array
    {
        $secret = (string)EnvLoader::get('PAYMENT_SANDBOX_SECRET', 'tide-payment-sandbox-secret-change-me-2026');
        if (!Crypto::verifyHmac($rawBody, $signature, $secret)) {
            throw new BizException('支付回调签名验证失败，拒绝入账', 40195, 401);
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || empty($payload['order_no'])) {
            throw new BizException('支付回调参数无效', 42295, 422);
        }

        $orderNo = (string)$payload['order_no'];
        $channelTradeNo = (string)($payload['channel_trade_no'] ?? ('SBX_' . bin2hex(random_bytes(6))));
        $cbStatus = strtolower(trim((string)($payload['status'] ?? 'paid')));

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
     * 沙箱快捷完成支付（服务端自行签名并走完整回调验签状态机）
     */
    public function confirmSandboxPayment(int $tenantId, string $orderNo): array
    {
        $enabled = Db::name('system_config')->where('config_key', 'sandbox_enabled')->value('config_value');
        if ($enabled === 'false' || $enabled === '0') {
            throw new BizException('沙箱支付已关闭，请使用生产支付渠道', 40340, 403);
        }
        $payment = Db::name('payment_transaction')->where('order_no', $orderNo)->where('tenant_id', $tenantId)->find();
        if (!$payment) {
            throw new BizException('订单不存在或无权操作', 40445, 404);
        }
        $body = json_encode([
            'order_no'         => $orderNo,
            'payment_no'       => $payment['payment_no'],
            'amount'           => $payment['amount'],
            'channel'          => 'sandbox',
            'channel_trade_no' => 'SBX_' . bin2hex(random_bytes(6)),
            'paid_at'          => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE);
        $secret = (string)EnvLoader::get('PAYMENT_SANDBOX_SECRET', 'tide-payment-sandbox-secret-change-me-2026');
        $sig = Crypto::signHmac($body, $secret);
        return $this->handlePaymentCallback($body, $sig);
    }

    private function buildSandboxPayResponse(string $orderNo, string $paymentNo, string $orderType, float $amount, string $title): array
    {
        return [
            'order_no'     => $orderNo,
            'payment_no'   => $paymentNo,
            'order_type'   => $orderType,
            'title'        => $title,
            'amount'       => $amount,
            'channel'      => 'sandbox',
            'status'       => 'pending',
            'sandbox_note' => '当前为可验证沙箱支付流程，生产环境需在支付配置中接入支付宝/微信/Stripe真实商户密钥并校验异步回调签名',
        ];
    }
}
