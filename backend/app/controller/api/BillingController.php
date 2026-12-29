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
        $registerGiftRule = Db::name('credit_rule')->where('rule_code', 'register_gift')->where('status', 1)->find();
        $registerGiftCredits = $registerGiftRule ? (int)$registerGiftRule['credits_amount'] : 0;
        foreach ($plans as &$p) {
            $p['allowed_models'] = json_decode((string)($p['allowed_models_json'] ?? '[]'), true) ?: [];
            $p['features'] = json_decode((string)($p['features_json'] ?? '[]'), true) ?: [];
            if (\app\common\SecurityConfig::isProduction() && $p['code'] === 'free') {
                $p['monthly_credits'] = 0;
                $p['features'] = $registerGiftCredits > 0
                    ? ['工作台和素材空间体验', "新商家审核通过后赠送 {$registerGiftCredits} 体验积分（按系统规则发放）"]
                    : ['工作台和素材空间体验', '生成任务须经审核及购买积分'];
            }
        }
        unset($p);
        return ApiResponse::success([
            'plans'             => $plans,
            'recharge_packages' => (new BillingService())->listActiveRechargePackages(),
        ]);
    }

    public function channels(): Response
    {
        return ApiResponse::success((new BillingService())->getEnabledChannels());
    }

    public function createMembershipOrder(Request $request): Response
    {
        if (\app\common\SecurityConfig::isProduction() && ($request->authTenant['audit_status'] ?? '') !== 'approved') {
            throw new \app\common\BizException('商家审核通过后才可购买', 40348, 403);
        }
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
        if (\app\common\SecurityConfig::isProduction() && ($request->authTenant['audit_status'] ?? '') !== 'approved') {
            throw new \app\common\BizException('商家审核通过后才可购买', 40348, 403);
        }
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

    public function stripeCallback(Request $request): Response
    {
        return ApiResponse::success((new \app\service\StripeCheckoutService())->callback(
            $request->getInput(), (string)$request->header('stripe-signature', '')
        ));
    }

    /**
     * 外部支付渠道异步回调（HMAC-SHA256 验签，无须登录态）
     */
    public function paymentCallback(Request $request): Response
    {
        $rawBody = $request->getInput();
        $sig = (string)$request->header('x-tide-signature', '');
        $res = (new BillingService())->handlePaymentCallback($rawBody, $sig);
        return ApiResponse::success($res);
    }

    /**
     * P0-2: 支付宝 RSA2 异步回调通知（验签入账，按支付宝协议返回纯文本 success）
     */
    public function alipayCallback(Request $request): Response
    {
        $rawBody = $request->getInput();
        if ($rawBody === '' && !empty($request->post())) {
            $rawBody = http_build_query($request->post());
        }
        $headers = array_change_key_case((array)$request->header(), CASE_LOWER);
        (new BillingService())->handleAlipayCallback($rawBody, $headers);
        return Response::create('success', 'html', 200)->header(['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * P0-2: 微信支付 V3 异步回调通知（验签 + AEAD_AES_256_GCM 解密入账，按微信协议返回 JSON）
     */
    public function wechatCallback(Request $request): Response
    {
        $rawBody = $request->getInput();
        $headers = array_change_key_case((array)$request->header(), CASE_LOWER);
        (new BillingService())->handleWechatCallback($rawBody, $headers);
        return json(['code' => 'SUCCESS', 'message' => '成功'], 200);
    }

    public function invoices(Request $request): Response
    {
        $items = (new \app\service\InvoiceService())->listTenantInvoices((int)$request->tenantId);
        return ApiResponse::success($items);
    }

    public function createInvoice(Request $request): Response
    {
        $item = (new \app\service\InvoiceService())->createInvoiceRequest(
            (int)$request->tenantId,
            (int)$request->userId,
            $request->post()
        );
        return ApiResponse::success($item, '开票申请已提交，预计 1-3 个工作日内开具电子发票', 201);
    }
}
