<?php
declare(strict_types=1);

namespace app\service\payment;

use app\common\BizException;
use app\common\Crypto;
use GuzzleHttp\Client;
use Throwable;

/**
 * Stripe Checkout 真实国际支付网关适配器
 * - 下单: POST https://api.stripe.com/v1/checkout/sessions (返回官方 checkout_url)
 * - 验签: 官方 Stripe-Signature (t=...,v1=...) HMAC-SHA256 + 300s 防重放窗口
 */
class StripeCheckoutGateway implements PaymentGatewayInterface
{
    public function createCheckout(array $order, array $channel, string $secret): array
    {
        $extra = json_decode((string)($channel['extra_config_json'] ?? '{}'), true) ?: [];
        $currency = strtolower((string)($extra['currency'] ?? 'cny'));
        $successUrl = (string)($extra['success_url'] ?? 'http://localhost:5173/billing?pay=success&order=' . urlencode($order['order_no']));
        $cancelUrl = (string)($extra['cancel_url'] ?? 'http://localhost:5173/billing?pay=cancel&order=' . urlencode($order['order_no']));
        $apiBase = rtrim((string)($extra['api_base_url'] ?? 'https://api.stripe.com'), '/');

        $unitAmount = (int)round(((float)$order['amount']) * 100);
        try {
            $client = new Client(['base_uri' => $apiBase, 'timeout' => 20, 'http_errors' => false]);
            $resp = $client->post('/v1/checkout/sessions', [
                'headers' => [
                    'Authorization' => 'Bearer ' . $secret,
                ],
                'form_params' => [
                    'mode'                                           => 'payment',
                    'success_url'                                    => $successUrl,
                    'cancel_url'                                     => $cancelUrl,
                    'client_reference_id'                            => $order['order_no'],
                    'metadata[order_no]'                             => $order['order_no'],
                    'line_items[0][quantity]'                        => 1,
                    'line_items[0][price_data][currency]'            => $currency,
                    'line_items[0][price_data][unit_amount]'         => $unitAmount,
                    'line_items[0][price_data][product_data][name]'  => (string)$order['title'],
                ],
            ]);
            $body = json_decode((string)$resp->getBody(), true) ?: [];
            if ($resp->getStatusCode() >= 400 || empty($body['url'])) {
                $err = (string)($body['error']['message'] ?? ('HTTP ' . $resp->getStatusCode()));
                throw new BizException("Stripe 创建收银台失败: {$err}", 50241, 502);
            }
            return [
                'checkout_mode'    => 'redirect',
                'checkout_url'     => (string)$body['url'],
                'gateway_order_id' => (string)($body['id'] ?? ''),
                'note'             => '已成功创建 Stripe 官方收银台会话，点击按钮前往完成国际信用卡支付',
            ];
        } catch (BizException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new BizException('Stripe 网关请求异常: ' . $e->getMessage(), 50242, 502);
        }
    }

    public function verifyCallback(string $rawBody, array $headers, array $channel, string $secret): array
    {
        $extra = json_decode((string)($channel['extra_config_json'] ?? '{}'), true) ?: [];
        // 优先使用配置的 Webhook Signing Secret (whsec_...)，若未单独填则回退至渠道密钥
        $webhookSecret = trim((string)($extra['webhook_secret'] ?? '')) ?: $secret;

        $sigHeader = (string)($headers['stripe-signature'] ?? '');
        if ($sigHeader !== '') {
            $ts = '';
            $sigs = [];
            foreach (explode(',', $sigHeader) as $part) {
                $kv = explode('=', trim($part), 2);
                if (count($kv) === 2) {
                    if ($kv[0] === 't') {
                        $ts = $kv[1];
                    } elseif ($kv[0] === 'v1') {
                        $sigs[] = $kv[1];
                    }
                }
            }
            if ($ts === '' || empty($sigs) || abs(time() - (int)$ts) > 300) {
                throw new BizException('Stripe Webhook 签名时间戳无效或已过期', 40196, 401);
            }
            $expected = hash_hmac('sha256', "{$ts}.{$rawBody}", $webhookSecret);
            $matched = false;
            foreach ($sigs as $candidate) {
                if (hash_equals($expected, $candidate)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                throw new BizException('Stripe Webhook 签名校验失败', 40197, 401);
            }
        } else {
            // 兼容统一 X-Tide-Signature HMAC 验签
            $tideSig = (string)($headers['x-tide-signature'] ?? '');
            if (!Crypto::verifyHmac($rawBody, $tideSig, $webhookSecret)) {
                throw new BizException('Stripe 回调签名验证失败', 40195, 401);
            }
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new BizException('Stripe 回调载荷无效', 42295, 422);
        }
        // 标准 Stripe Event 格式: data.object
        $obj = is_array($payload['data']['object'] ?? null) ? $payload['data']['object'] : $payload;
        $orderNo = (string)($obj['client_reference_id'] ?? $obj['metadata']['order_no'] ?? $payload['order_no'] ?? '');
        if ($orderNo === '') {
            throw new BizException('Stripe 回调缺少订单号', 42296, 422);
        }
        $eventType = (string)($payload['type'] ?? '');
        $statusRaw = strtolower((string)($obj['payment_status'] ?? $payload['status'] ?? 'paid'));
        $isPaid = $eventType === 'checkout.session.completed'
            || in_array($statusRaw, ['paid', 'succeeded', 'success'], true);

        return [
            'order_no'         => $orderNo,
            'channel_trade_no' => (string)($obj['payment_intent'] ?? $obj['id'] ?? $payload['channel_trade_no'] ?? ('STR_' . bin2hex(random_bytes(6)))),
            'status'           => $isPaid ? 'paid' : 'failed',
            'raw_payload'      => $payload,
        ];
    }
}
