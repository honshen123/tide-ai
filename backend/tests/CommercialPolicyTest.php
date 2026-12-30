<?php
declare(strict_types=1);
namespace Tests;

use app\service\CommercialPricing;
use app\service\StripeCheckoutService;
use PHPUnit\Framework\TestCase;

final class CommercialPolicyTest extends TestCase
{
    public function testMinimumCreditsAndCurrency(): void
    {
        self::assertSame(81, CommercialPricing::minimumCredits(0.66, 0.15, 0.02, 5000));
        self::assertSame(4900, StripeCheckoutService::cents('49.00'));
        self::assertSame(1, StripeCheckoutService::cents('0.01'));
    }

    public function testStripeSignatureRejectsTamperingAndStaleReplay(): void
    {
        $raw = '{"type":"checkout.session.completed"}';
        $time = 1700000000;
        $secret = 'test-only-webhook-secret';
        $signature = "t={$time},v1=" . hash_hmac('sha256', $time . '.' . $raw, $secret);
        self::assertTrue(StripeCheckoutService::verifySignature($raw, $signature, $secret, $time));
        self::assertFalse(StripeCheckoutService::verifySignature($raw . ' ', $signature, $secret, $time));
        self::assertFalse(StripeCheckoutService::verifySignature($raw, $signature, $secret, $time + 301));
        self::assertFalse(StripeCheckoutService::verifySignature($raw, $signature, '', $time));
    }
}
