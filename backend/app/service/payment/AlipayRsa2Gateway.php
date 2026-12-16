<?php
declare(strict_types=1);

namespace app\service\payment;

use app\common\BizException;
use app\common\Crypto;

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
        $returnUrl = (string)($extra['return_url'] ?? 'http://localhost:5173/billing?pay=success&order=' . urlencode($order['order_no']));
        $notifyUrl = (string)($channel['notify_url'] ?? '/api/v1/payment/callback/alipay');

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
