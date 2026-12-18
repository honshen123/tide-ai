<?php
declare(strict_types=1);

namespace app\service\payment;

use app\common\BizException;
use app\common\Crypto;
use GuzzleHttp\Client;
use Throwable;

/**
 * 微信支付 V3 Native 扫码支付真实网关适配器
 * - 下单: POST https://api.mch.weixin.qq.com/v3/pay/transactions/native (WECHATPAY2-SHA256-RSA2048 签名，返回 code_url)
 * - 验签与解密: 校验 Wechatpay-Signature (RSA-SHA256) 并使用 APIv3 密钥 AEAD_AES_256_GCM 解密 resource.ciphertext
 */
class WechatV3Gateway implements PaymentGatewayInterface
{
    public function createCheckout(array $order, array $channel, string $secret): array
    {
        $extra = json_decode((string)($channel['extra_config_json'] ?? '{}'), true) ?: [];
        $serialNo = trim((string)($extra['mch_serial_no'] ?? ''));
        $privateKeyRaw = trim((string)($extra['mch_private_key'] ?? ''));
        $notifyUrl = (string)($channel['notify_url'] ?? '/api/v1/payment/callback/wechat');

        // 若管理员仅配置了 APIv3 回调密钥而尚未上传商户 RSA 私钥证书，明确返回配置指引而非伪造二维码
        if ($serialNo === '' || $privateKeyRaw === '') {
            return [
                'checkout_mode' => 'pending_gateway_config',
                'qr_code_url'   => null,
                'note'          => '微信支付 V3 已关联商户密钥；如需实时生成扫码 code_url，请在渠道扩展参数中配置 mch_serial_no 与 mch_private_key',
            ];
        }

        $path = '/v3/pay/transactions/native';
        $reqBody = json_encode([
            'appid'        => (string)$channel['app_id'],
            'mchid'        => (string)$channel['mch_id'],
            'description'  => mb_substr((string)$order['title'], 0, 120),
            'out_trade_no' => (string)$order['order_no'],
            'notify_url'   => $notifyUrl,
            'amount'       => ['total' => (int)round(((float)$order['amount']) * 100), 'currency' => 'CNY'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $ts = (string)time();
        $nonce = bin2hex(random_bytes(16));
        $message = "POST\n{$path}\n{$ts}\n{$nonce}\n{$reqBody}\n";
        $privKey = @openssl_pkey_get_private(AlipayRsa2Gateway::normalizePem($privateKeyRaw, 'PRIVATE KEY'));
        if ($privKey === false) {
            throw new BizException('微信支付商户私钥格式无效', 42250, 422);
        }
        $sigBin = '';
        if (!@openssl_sign($message, $sigBin, $privKey, OPENSSL_ALGO_SHA256)) {
            throw new BizException('微信支付 V3 请求签名失败', 50050, 500);
        }
        $authHeader = sprintf(
            'WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",signature="%s",timestamp="%s",serial_no="%s"',
            $channel['mch_id'],
            $nonce,
            base64_encode($sigBin),
            $ts,
            $serialNo
        );

        try {
            $client = new Client(['base_uri' => 'https://api.mch.weixin.qq.com', 'timeout' => 20, 'http_errors' => false]);
            $resp = $client->post($path, [
                'headers' => [
                    'Authorization' => $authHeader,
                    'Accept'        => 'application/json',
                    'Content-Type'  => 'application/json',
                    'User-Agent'    => 'TIDE-AI-SaaS/1.1.3',
                ],
                'body' => $reqBody,
            ]);
            $data = json_decode((string)$resp->getBody(), true) ?: [];
            if ($resp->getStatusCode() >= 400 || empty($data['code_url'])) {
                $err = (string)($data['message'] ?? ('HTTP ' . $resp->getStatusCode()));
                throw new BizException("微信支付 V3 Native 下单失败: {$err}", 50243, 502);
            }
            return [
                'checkout_mode' => 'qrcode',
                'qr_code_url'   => (string)$data['code_url'],
                'note'          => '请使用微信扫描下方二维码完成支付',
            ];
        } catch (BizException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new BizException('微信支付网关请求异常: ' . $e->getMessage(), 50244, 502);
        }
    }

    public function verifyCallback(string $rawBody, array $headers, array $channel, string $secret): array
    {
        $wxSig = (string)($headers['wechatpay-signature'] ?? '');
        $wxTs = (string)($headers['wechatpay-timestamp'] ?? '');
        $wxNonce = (string)($headers['wechatpay-nonce'] ?? '');

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new BizException('微信回调载荷无效', 42295, 422);
        }

        // 标准微信支付 V3 回调：平台证书公钥验签 + AEAD_AES_256_GCM 解密 resource
        if ($wxSig !== '' && $wxTs !== '' && $wxNonce !== '' && !empty($channel['public_key'])) {
            if (abs(time() - (int)$wxTs) > 300) {
                throw new BizException('微信支付回调时间戳过期', 40196, 401);
            }
            $msg = "{$wxTs}\n{$wxNonce}\n{$rawBody}\n";
            $pubKey = @openssl_pkey_get_public(AlipayRsa2Gateway::normalizePem((string)$channel['public_key'], 'PUBLIC KEY'));
            if ($pubKey === false || @openssl_verify($msg, base64_decode($wxSig, true) ?: '', $pubKey, OPENSSL_ALGO_SHA256) !== 1) {
                throw new BizException('微信支付 V3 回调 RSA 验签失败', 40198, 401);
            }
            $res = (array)($payload['resource'] ?? []);
            $decrypted = self::decryptAes256Gcm(
                (string)($res['ciphertext'] ?? ''),
                $secret,
                (string)($res['nonce'] ?? ''),
                (string)($res['associated_data'] ?? '')
            );
            $plain = json_decode($decrypted, true);
            if (!is_array($plain) || empty($plain['out_trade_no'])) {
                throw new BizException('微信支付 V3 回调密文解密失败', 42297, 422);
            }
            $state = strtoupper((string)($plain['trade_state'] ?? ''));
            return [
                'order_no'         => (string)$plain['out_trade_no'],
                'channel_trade_no' => (string)($plain['transaction_id'] ?? ('WX_' . bin2hex(random_bytes(6)))),
                'status'           => $state === 'SUCCESS' ? 'paid' : 'failed',
                'raw_payload'      => $plain,
            ];
        }

        // 兼容统一 X-Tide-Signature HMAC 验签
        $tideSig = (string)($headers['x-tide-signature'] ?? '');
        if (!Crypto::verifyHmac($rawBody, $tideSig, $secret)) {
            throw new BizException('微信支付回调签名验证失败', 40195, 401);
        }
        $orderNo = (string)($payload['out_trade_no'] ?? $payload['order_no'] ?? '');
        if ($orderNo === '') {
            throw new BizException('微信回调缺少订单号', 42296, 422);
        }
        $st = strtolower((string)($payload['status'] ?? $payload['trade_state'] ?? 'paid'));
        return [
            'order_no'         => $orderNo,
            'channel_trade_no' => (string)($payload['transaction_id'] ?? $payload['channel_trade_no'] ?? ('WX_' . bin2hex(random_bytes(6)))),
            'status'           => in_array($st, ['paid', 'succeeded', 'success'], true) ? 'paid' : 'failed',
            'raw_payload'      => $payload,
        ];
    }

    public function queryOrder(string $orderNo, array $channel, string $secret): array
    {
        $mchId = trim((string)($channel['mch_id'] ?? ''));
        $path = '/v3/pay/transactions/out-trade-no/' . rawurlencode($orderNo) . '?mchid=' . rawurlencode($mchId);
        $data = $this->requestV3('GET', $path, '', $channel);
        $state = strtoupper((string)($data['trade_state'] ?? ''));
        $status = match ($state) {
            'SUCCESS'              => 'paid',
            'NOTPAY', 'USERPAYING' => 'pending',
            'CLOSED', 'REVOKED'    => 'closed',
            default                => 'failed',
        };
        return [
            'order_no'         => $orderNo,
            'channel_trade_no' => (string)($data['transaction_id'] ?? ''),
            'status'           => $status,
            'raw_payload'      => $data,
        ];
    }

    public function refund(array $refundReq, array $channel, string $secret): array
    {
        $orderNo = (string)$refundReq['order_no'];
        $refundNo = (string)$refundReq['refund_no'];
        $refundFen = (int)round((float)$refundReq['amount'] * 100);
        $totalFen = (int)round((float)($refundReq['total_amount'] ?? $refundReq['amount']) * 100);
        $body = json_encode([
            'out_trade_no'  => $orderNo,
            'out_refund_no' => $refundNo,
            'reason'        => mb_substr((string)($refundReq['reason'] ?? '商家退款'), 0, 80),
            'amount'        => [
                'refund'   => max(1, $refundFen),
                'total'    => max(1, $totalFen),
                'currency' => 'CNY',
            ],
        ], JSON_UNESCAPED_UNICODE);

        $data = $this->requestV3('POST', '/v3/refund/domestic/refunds', (string)$body, $channel);
        $wxStatus = strtoupper((string)($data['status'] ?? 'PROCESSING'));
        $mapped = match ($wxStatus) {
            'SUCCESS'    => 'succeeded',
            'PROCESSING' => 'processing',
            default      => 'failed',
        };
        return [
            'refund_no'         => $refundNo,
            'channel_refund_no' => (string)($data['refund_id'] ?? $refundNo),
            'status'            => $mapped,
            'raw_payload'       => $data,
        ];
    }

    private function requestV3(string $method, string $path, string $body, array $channel): array
    {
        $extra = json_decode((string)($channel['extra_json'] ?? '{}'), true) ?: [];
        $serialNo = trim((string)($extra['merchant_serial_no'] ?? ''));
        $privateKeyRaw = trim((string)($extra['merchant_private_key'] ?? ''));
        if ($serialNo === '' || $privateKeyRaw === '') {
            throw new BizException('微信支付 V3 缺少商户证书序列号或商户私钥，请先在【支付配置】补全', 42250, 422);
        }
        $privKey = @openssl_pkey_get_private(AlipayRsa2Gateway::normalizePem($privateKeyRaw, 'PRIVATE KEY'));
        if ($privKey === false) {
            throw new BizException('微信支付商户私钥格式无效', 42250, 422);
        }
        $timestamp = (string)time();
        $nonce = bin2hex(random_bytes(16));
        $message = "{$method}\n{$path}\n{$timestamp}\n{$nonce}\n{$body}\n";
        $signature = '';
        if (!@openssl_sign($message, $signature, $privKey, OPENSSL_ALGO_SHA256)) {
            throw new BizException('微信支付 V3 请求签名失败', 50049, 500);
        }
        $authHeader = sprintf(
            'WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",signature="%s",timestamp="%s",serial_no="%s"',
            $channel['mch_id'],
            $nonce,
            base64_encode($signature),
            $timestamp,
            $serialNo
        );

        $client = new Client(['timeout' => 15, 'http_errors' => false]);
        $opts = [
            'headers' => [
                'Authorization' => $authHeader,
                'Accept'        => 'application/json',
                'User-Agent'    => 'TIDE-AI-Workbench/1.3',
            ],
        ];
        if ($method === 'POST') {
            $opts['headers']['Content-Type'] = 'application/json';
            $opts['body'] = $body;
        }
        $resp = $client->request($method, 'https://api.mch.weixin.qq.com' . $path, $opts);
        $data = json_decode((string)$resp->getBody(), true) ?: [];
        if ($resp->getStatusCode() >= 400) {
            $err = (string)($data['message'] ?? ('HTTP ' . $resp->getStatusCode()));
            throw new BizException("微信支付 V3 接口调用失败: {$err}", 50248, 502);
        }
        return $data;
    }

    public static function decryptAes256Gcm(string $ciphertextB64, string $apiV3Key, string $nonce, string $aad): string
    {
        $bin = base64_decode($ciphertextB64, true);
        if ($bin === false || strlen($bin) <= 16) {
            throw new BizException('微信 V3 密文长度无效', 42297, 422);
        }
        $ct = substr($bin, 0, -16);
        $tag = substr($bin, -16);
        $plain = @openssl_decrypt($ct, 'aes-256-gcm', $apiV3Key, OPENSSL_RAW_DATA, $nonce, $tag, $aad);
        if ($plain === false) {
            throw new BizException('微信 V3 AEAD_AES_256_GCM 解密失败，请核对 APIv3 密钥', 40199, 401);
        }
        return $plain;
    }
}
