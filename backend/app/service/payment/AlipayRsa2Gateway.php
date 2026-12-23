<?php
declare(strict_types=1);

namespace app\service\payment;

use app\common\BizException;
use app\common\Crypto;
use app\common\EnvLoader;
use app\common\SecurityConfig;

/**
 * 支付宝官方电脑网站支付 (alipay.trade.page.pay) RSA2 真实签名网关适配器
 * - 下单: 使用商户 RSA2 私钥签发标准 https://openapi.alipay.com/gateway.do 跳转支付 URL
 * - 验签: 使用支付宝公钥 (public_key) 通过 OPENSSL_ALGO_SHA256 验证异步通知签名
 */
class AlipayRsa2Gateway implements PaymentGatewayInterface
{
    public function createCheckout(array $order, array $channel, string $secret): array
    {
        $extra = json_decode((string)($channel['extra_config_json'] ?? '{}'), true) ?: [];
        $gateway = (string)($extra['gateway_url'] ?? 'https://openapi.alipay.com/gateway.do');
        $appUrl = rtrim((string)EnvLoader::get('APP_URL', ''), '/');
        if (SecurityConfig::isProduction() && ($appUrl === '' || !str_starts_with($appUrl, 'https://'))) {
            throw new BizException('生产环境必须配置 HTTPS 格式的 APP_URL 才能发起支付宝支付', 50345, 503);
        }
        $baseUrl = $appUrl !== '' ? $appUrl : 'http://localhost:5173';
        $returnUrl = (string)($extra['return_url'] ?? ($baseUrl . '/billing?pay=success&order=' . urlencode((string)$order['order_no'])));
        $rawNotify = trim((string)($channel['notify_url'] ?? ''));
        if ($rawNotify === '' || str_starts_with($rawNotify, '/')) {
            $notifyPath = $rawNotify !== '' ? $rawNotify : '/api/v1/payment/callback/alipay';
            $notifyUrl = $baseUrl . $notifyPath;
        } else {
            $notifyUrl = $rawNotify;
        }

        $bizContent = json_encode([
            'out_trade_no' => (string)$order['order_no'],
            'product_code' => 'FAST_INSTANT_TRADE_PAY',
            'total_amount' => number_format((float)$order['amount'], 2, '.', ''),
            'subject'      => (string)$order['title'],
        ], JSON_UNESCAPED_UNICODE);

        $params = [
            'app_id'      => (string)$channel['app_id'],
            'method'      => 'alipay.trade.page.pay',
            'format'      => 'JSON',
            'return_url'  => $returnUrl,
            'charset'     => 'utf-8',
            'sign_type'   => 'RSA2',
            'timestamp'   => date('Y-m-d H:i:s'),
            'version'     => '1.0',
            'notify_url'  => $notifyUrl,
            'biz_content' => $bizContent,
        ];

        $signStr = self::buildSignString($params);
        $pem = self::normalizePem($secret, 'PRIVATE KEY');
        $privKey = @openssl_pkey_get_private($pem);
        if ($privKey === false) {
            throw new BizException('支付宝商户 RSA2 私钥格式无效，请在后台支付配置填写标准 PEM 私钥', 42249, 422);
        }
        $signature = '';
        if (!@openssl_sign($signStr, $signature, $privKey, OPENSSL_ALGO_SHA256)) {
            throw new BizException('支付宝 RSA2 签名失败', 50049, 500);
        }
        $params['sign'] = base64_encode($signature);

        return [
            'checkout_mode' => 'redirect',
            'checkout_url'  => $gateway . '?' . http_build_query($params),
            'note'          => '已使用商户 RSA2 私钥生成支付宝官方收银台跳转链接，点击前往完成扫码或账号付款',
        ];
    }

    public function verifyCallback(string $rawBody, array $headers, array $channel, string $secret): array
    {
        // 支持标准支付宝表单异步通知 (application/x-www-form-urlencoded) 或 JSON 回调
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            parse_str($rawBody, $payload);
        }
        if (!is_array($payload)) {
            throw new BizException('支付宝回调参数解析失败', 42295, 422);
        }

        if (!empty($payload['sign']) && !empty($channel['public_key'])) {
            $signB64 = (string)$payload['sign'];
            $verifyParams = $payload;
            unset($verifyParams['sign'], $verifyParams['sign_type']);
            $signStr = self::buildSignString($verifyParams);
            $pubPem = self::normalizePem((string)$channel['public_key'], 'PUBLIC KEY');
            $pubKey = @openssl_pkey_get_public($pubPem);
            if ($pubKey === false) {
                throw new BizException('后台配置的支付宝公钥格式无效', 50048, 500);
            }
            $ok = @openssl_verify($signStr, base64_decode($signB64, true) ?: '', $pubKey, OPENSSL_ALGO_SHA256);
            if ($ok !== 1) {
                throw new BizException('支付宝 RSA2 异步回调验签失败', 40198, 401);
            }
        } else {
            $tideSig = (string)($headers['x-tide-signature'] ?? '');
            if (!Crypto::verifyHmac($rawBody, $tideSig, $secret)) {
                throw new BizException('支付宝回调签名验证失败', 40195, 401);
            }
        }

        $orderNo = (string)($payload['out_trade_no'] ?? $payload['order_no'] ?? '');
        if ($orderNo === '') {
            throw new BizException('支付宝回调缺少 out_trade_no', 42296, 422);
        }
        $tradeStatus = strtoupper((string)($payload['trade_status'] ?? $payload['status'] ?? ''));
        $isPaid = in_array($tradeStatus, ['TRADE_SUCCESS', 'TRADE_FINISHED', 'PAID', 'SUCCEEDED', 'SUCCESS'], true);

        return [
            'order_no'         => $orderNo,
            'channel_trade_no' => (string)($payload['trade_no'] ?? $payload['channel_trade_no'] ?? ('ALI_' . bin2hex(random_bytes(6)))),
            'status'           => $isPaid ? 'paid' : 'failed',
            'raw_payload'      => $payload,
        ];
    }

    public function queryOrder(string $orderNo, array $channel, string $secret): array
    {
        $resp = $this->executeGatewayMethod('alipay.trade.query', ['out_trade_no' => $orderNo], $channel, $secret);
        $node = (array)($resp['alipay_trade_query_response'] ?? []);
        $code = (string)($node['code'] ?? '');
        if ($code !== '10000') {
            $subCode = (string)($node['sub_code'] ?? '');
            if ($subCode === 'ACQ.TRADE_NOT_EXIST') {
                return ['order_no' => $orderNo, 'channel_trade_no' => '', 'status' => 'pending', 'raw_payload' => $node];
            }
            $msg = (string)($node['sub_msg'] ?? $node['msg'] ?? '支付宝主动查单失败');
            throw new BizException("支付宝查单失败: {$msg}", 50245, 502);
        }
        $tradeStatus = strtoupper((string)($node['trade_status'] ?? ''));
        $status = match ($tradeStatus) {
            'TRADE_SUCCESS', 'TRADE_FINISHED' => 'paid',
            'WAIT_BUYER_PAY'                  => 'pending',
            'TRADE_CLOSED'                    => 'closed',
            default                           => 'failed',
        };
        return [
            'order_no'         => $orderNo,
            'channel_trade_no' => (string)($node['trade_no'] ?? ''),
            'status'           => $status,
            'raw_payload'      => $node,
        ];
    }

    public function refund(array $refundReq, array $channel, string $secret): array
    {
        $orderNo = (string)$refundReq['order_no'];
        $refundNo = (string)$refundReq['refund_no'];
        $amount = number_format((float)$refundReq['amount'], 2, '.', '');
        $reason = (string)($refundReq['reason'] ?? '商家申请退款');

        $resp = $this->executeGatewayMethod('alipay.trade.refund', [
            'out_trade_no'   => $orderNo,
            'out_request_no' => $refundNo,
            'refund_amount'  => $amount,
            'refund_reason'  => mb_substr($reason, 0, 128),
        ], $channel, $secret);

        $node = (array)($resp['alipay_trade_refund_response'] ?? []);
        if ((string)($node['code'] ?? '') !== '10000') {
            $msg = (string)($node['sub_msg'] ?? $node['msg'] ?? '支付宝退款失败');
            throw new BizException("支付宝原路退款失败: {$msg}", 50246, 502);
        }
        return [
            'refund_no'         => $refundNo,
            'channel_refund_no' => (string)($node['trade_no'] ?? $refundNo),
            'status'            => 'succeeded',
            'raw_payload'       => $node,
        ];
    }

    private function executeGatewayMethod(string $method, array $bizData, array $channel, string $secret): array
    {
        $extra = json_decode((string)($channel['extra_json'] ?? '{}'), true) ?: [];
        $gateway = (string)($extra['gateway_url'] ?? 'https://openapi.alipay.com/gateway.do');
        $params = [
            'app_id'      => (string)$channel['app_id'],
            'method'      => $method,
            'format'      => 'JSON',
            'charset'     => 'utf-8',
            'sign_type'   => 'RSA2',
            'timestamp'   => date('Y-m-d H:i:s'),
            'version'     => '1.0',
            'biz_content' => json_encode($bizData, JSON_UNESCAPED_UNICODE),
        ];

        $privPem = self::normalizePem($secret, 'PRIVATE KEY');
        $privKey = @openssl_pkey_get_private($privPem);
        if ($privKey === false) {
            throw new BizException('支付宝商户 RSA2 私钥格式无效', 42249, 422);
        }
        $signature = '';
        if (!@openssl_sign(self::buildSignString($params), $signature, $privKey, OPENSSL_ALGO_SHA256)) {
            throw new BizException('支付宝 RSA2 请求签名失败', 50047, 500);
        }
        $params['sign'] = base64_encode($signature);

        $client = new \GuzzleHttp\Client(['timeout' => 15, 'http_errors' => false]);
        $httpResp = $client->post($gateway, ['form_params' => $params]);
        $decoded = json_decode((string)$httpResp->getBody(), true);
        if (!is_array($decoded)) {
            throw new BizException("支付宝网关返回异常 (HTTP {$httpResp->getStatusCode()})", 50247, 502);
        }
        return $decoded;
    }

    public static function buildSignString(array $params): string
    {
        ksort($params);
        $parts = [];
        foreach ($params as $k => $v) {
            if ($v === null || $v === '' || is_array($v)) {
                continue;
            }
            $parts[] = "{$k}={$v}";
        }
        return implode('&', $parts);
    }

    public static function normalizePem(string $raw, string $type): string
    {
        $trimmed = trim($raw);
        if (str_contains($trimmed, '-----BEGIN')) {
            return $trimmed;
        }
        $clean = preg_replace('/\s+/', '', $trimmed);
        return "-----BEGIN {$type}-----\n" . chunk_split((string)$clean, 64, "\n") . "-----END {$type}-----";
    }
}
