<?php
declare(strict_types=1);

namespace app\service\payment;

interface PaymentGatewayInterface
{
    /**
     * 向支付网关发起真实下单并返回收银台数据（checkout_url / qr_code_url / mode）
     */
    public function createCheckout(array $order, array $channel, string $secret): array;

    /**
     * 校验支付网关异步回调真实签名，返回标准化结构:
     * ['order_no' => string, 'channel_trade_no' => string, 'status' => 'paid'|'failed', 'raw_payload' => array]
     */
    public function verifyCallback(string $rawBody, array $headers, array $channel, string $secret): array;
}
