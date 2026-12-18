<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\EnvLoader;
use app\common\SecurityConfig;
use GuzzleHttp\Client;
use think\facade\Db;

/** Stripe hosted checkout; never accepts client-supplied amount or redirect URL. */
final class StripeCheckoutService
{
    public static function ready(): bool
    {
        $live = SecurityConfig::isProduction();
        $key = (string)EnvLoader::get('STRIPE_SECRET_KEY', '');
        $webhook = (string)EnvLoader::get('STRIPE_WEBHOOK_SECRET', '');
        $url = (string)EnvLoader::get('APP_URL', '');
        return EnvLoader::get('STRIPE_LIVE_ENABLED', 'false') === 'true'
            && str_starts_with($key, $live ? 'sk_live_' : 'sk_test_')
            && str_starts_with($webhook, 'whsec_')
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && parse_url($url, PHP_URL_SCHEME) === 'https'
            && !parse_url($url, PHP_URL_USER) && !parse_url($url, PHP_URL_QUERY)
            && !parse_url($url, PHP_URL_FRAGMENT);
    }

    public static function cents(string|float|int $amount): int
    {
        $value = (string)$amount;
        if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $value)) {
            throw new BizException('Invalid payment amount', 42294, 422);
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        return (int)$whole * 100 + (int)str_pad($fraction, 2, '0');
    }

    public function create(string $orderNo, string $paymentNo, float $amount, string $title): array
    {
        if (!self::ready() || self::cents($amount) <= 0) {
            throw new BizException('Stripe checkout is not configured', 50342, 503);
        }
        $base = rtrim((string)EnvLoader::get('APP_URL'), '/');
        $client = new Client(['timeout' => 20, 'connect_timeout' => 5, 'allow_redirects' => false, 'http_errors' => false]);
        try {
            $response = $client->post('https://api.stripe.com/v1/checkout/sessions', [
                'headers' => ['Authorization' => 'Bearer ' . EnvLoader::get('STRIPE_SECRET_KEY'),
                    'Idempotency-Key' => $paymentNo],
                'form_params' => [
                    'mode' => 'payment',
                    'payment_method_types' => ['card'],
                    'client_reference_id' => $paymentNo,
                    'metadata' => ['order_no' => $orderNo, 'payment_no' => $paymentNo],
                    'line_items' => [['quantity' => 1, 'price_data' => [
                        'currency' => 'cny', 'unit_amount' => self::cents($amount),
                        'product_data' => ['name' => $title],
                    ]]],
                    'success_url' => $base . '/billing?payment=returned',
                    'cancel_url' => $base . '/billing?payment=cancelled',
                ],
            ]);
            $data = json_decode((string)$response->getBody(), true);
            if ($response->getStatusCode() !== 200 || !is_array($data) || empty($data['id'])
                || parse_url((string)($data['url'] ?? ''), PHP_URL_SCHEME) !== 'https'
                || parse_url((string)($data['url'] ?? ''), PHP_URL_HOST) !== 'checkout.stripe.com'
                || ($data['livemode'] ?? null) !== SecurityConfig::isProduction()
                || ($data['client_reference_id'] ?? '') !== $paymentNo
                || ($data['currency'] ?? '') !== 'cny'
                || ($data['amount_total'] ?? null) !== self::cents($amount)) {
                throw new \RuntimeException('Invalid Stripe response');
            }
        } catch (\Throwable $e) {
            // Do not log credentials, response bodies, or claim payment completion.
            throw new BizException('Stripe 下单未确认，请联系运营查单；未发放积分', 50343, 503);
        }
        Db::name('payment_gateway_checkout')->insert([
            'payment_no' => $paymentNo, 'session_id' => (string)$data['id'],
            'currency' => 'cny', 'amount_minor' => self::cents($amount),
        ]);
        return ['checkout_url' => $data['url']];
    }

    public static function verifySignature(string $rawBody, string $header, string $secret, ?int $now = null): bool
    {
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't' && ctype_digit($value)) { $timestamp = (int)$value; }
            if ($key === 'v1') { $signatures[] = $value; }
        }
        if ($secret === '' || $timestamp === null || abs(($now ?? time()) - $timestamp) > 300) { return false; }
        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) { return true; }
        }
        return false;
    }

    public function callback(string $rawBody, string $signature): array
    {
        if (!self::verifySignature($rawBody, $signature, (string)EnvLoader::get('STRIPE_WEBHOOK_SECRET', ''))) {
            throw new BizException('Stripe webhook signature invalid', 40196, 401);
        }
        $event = json_decode($rawBody, true);
        if (!is_array($event) || ($event['livemode'] ?? null) !== SecurityConfig::isProduction()) {
            throw new BizException('Stripe webhook mode invalid', 42296, 422);
        }
        if (!in_array($event['type'] ?? '', ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
            return ['ignored' => true];
        }
        $session = $event['data']['object'] ?? [];
        if (($session['payment_status'] ?? '') !== 'paid') { return ['ignored' => true]; }
        $paymentNo = (string)($session['metadata']['payment_no'] ?? '');
        $orderNo = (string)($session['metadata']['order_no'] ?? '');
        $checkout = Db::name('payment_gateway_checkout')->where('payment_no', $paymentNo)->find();
        $payment = Db::name('payment_transaction')->where('payment_no', $paymentNo)->where('order_no', $orderNo)->where('channel', 'stripe')->find();
        if (!$checkout || !$payment || ($session['object'] ?? '') !== 'checkout.session'
            || ($session['mode'] ?? '') !== 'payment'
            || ($session['client_reference_id'] ?? '') !== $paymentNo
            || ($session['id'] ?? '') !== $checkout['session_id']
            || ($session['currency'] ?? '') !== $checkout['currency']
            || ($session['amount_total'] ?? null) !== (int)$checkout['amount_minor']
            || (int)$checkout['amount_minor'] !== self::cents((string)$payment['amount'])) {
            throw new BizException('Stripe order, currency or amount mismatch', 42297, 422);
        }
        $trade = (string)($session['payment_intent'] ?? '');
        if (!preg_match('/^pi_[A-Za-z0-9_]{1,100}$/', $trade)) {
            throw new BizException('Stripe payment intent missing', 42298, 422);
        }
        return (new BillingService())->settleVerifiedPayment($payment, $trade, 'paid', [
            'provider' => 'stripe', 'event_id' => (string)($event['id'] ?? ''),
            'session_id' => $session['id'], 'amount_minor' => (int)$checkout['amount_minor'], 'currency' => 'cny',
        ]);
    }
}
