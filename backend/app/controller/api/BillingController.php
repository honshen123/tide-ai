<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use app\service\BillingService;
use think\facade\Db;
use think\Request;
use think\Response;

class BillingController
{
    public function plans(): Response
    {
        $plans = Db::name('membership_plan')->where('status', 1)->order('sort_order', 'asc')->select()->toArray();
        foreach ($plans as &$p) {
            $p['allowed_models'] = json_decode((string)($p['allowed_models_json'] ?? '[]'), true) ?: [];
            $p['features'] = json_decode((string)($p['features_json'] ?? '[]'), true) ?: [];
        }
        unset($p);
        return ApiResponse::success([
            'plans'             => $plans,
            'recharge_packages' => BillingService::RECHARGE_PACKAGES,
        ]);
    }

    public function channels(): Response
    {
        return ApiResponse::success((new BillingService())->getEnabledChannels());
    }

    public function createMembershipOrder(Request $request): Response
    {
        $res = (new BillingService())->createMembershipOrder(
            (int)$request->tenantId,
            (int)$request->userId,
            (int)$request->post('plan_id', 0),
            (string)$request->post('billing_cycle', 'monthly'),
            $request->post('channel') ? (string)$request->post('channel') : null
        );
        return ApiResponse::success($res, '套餐订单已创建', 201);
    }

    public function createRechargeOrder(Request $request): Response
    {
        $res = (new BillingService())->createRechargeOrder(
            (int)$request->tenantId,
            (int)$request->userId,
            (string)$request->post('package_code', ''),
            $request->post('channel') ? (string)$request->post('channel') : null
        );
        return ApiResponse::success($res, '充值订单已创建', 201);
    }

    public function orders(Request $request): Response
    {
        $tenantId = (int)$request->tenantId;
        $membership = Db::name('membership_order')->alias('o')
            ->join('membership_plan p', 'p.id = o.plan_id')
            ->where('o.tenant_id', $tenantId)
            ->field('o.*, p.name as plan_name')
            ->order('o.id', 'desc')
            ->limit(50)
            ->select()
            ->toArray();
        $recharge = Db::name('recharge_order')
            ->where('tenant_id', $tenantId)
            ->order('id', 'desc')
            ->limit(50)
            ->select()
            ->toArray();
        return ApiResponse::success([
            'membership_orders' => $membership,
            'recharge_orders'   => $recharge,
        ]);
    }

    public function confirmSandbox(Request $request): Response
    {
        $orderNo = (string)$request->post('order_no', '');
        $res = (new BillingService())->confirmSandboxPayment((int)$request->tenantId, $orderNo);
        return ApiResponse::success($res, '沙箱支付验签通过并已入账');
    }

    /**
     * 外部支付渠道异步回调（支持 Stripe / 支付宝 RSA2 / 微信支付 V3 / 沙箱 HMAC 验签，无须登录态）
     */
    public function paymentCallback(Request $request, string $channel = ''): Response
    {
        $rawBody = $request->getInput();
        $sig = (string)$request->header('x-tide-signature', '');
        $headers = [
            'x-tide-signature'    => $sig,
            'stripe-signature'    => (string)$request->header('stripe-signature', ''),
            'wechatpay-signature' => (string)$request->header('wechatpay-signature', ''),
            'wechatpay-timestamp' => (string)$request->header('wechatpay-timestamp', ''),
            'wechatpay-nonce'     => (string)$request->header('wechatpay-nonce', ''),
        ];
        $res = (new BillingService())->handlePaymentCallback($rawBody, $sig, $headers, $channel !== '' ? $channel : null);
        return ApiResponse::success($res);
    }
}
