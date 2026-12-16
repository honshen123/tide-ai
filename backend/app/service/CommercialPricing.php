<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\EnvLoader;
use app\common\SecurityConfig;

/** Pricing policy uses explicitly approved CNY estimates, not supplier invoice data. */
final class CommercialPricing
{
    public static function minimumCredits(float $upstream, float $overhead, float $creditFloor, int $marginBps): int
    {
        if (!is_finite($upstream) || !is_finite($overhead) || !is_finite($creditFloor)
            || $upstream <= 0 || $overhead < 0 || $creditFloor <= 0 || $marginBps < 0 || $marginBps >= 10000) {
            throw new BizException('商业成本策略无效，禁止创建收费任务', 42283, 422);
        }
        return (int)ceil(($upstream + $overhead) / ($creditFloor * (1 - $marginBps / 10000)));
    }

    public static function policy(): array
    {
        return [
            'credit_floor_cny' => (float)EnvLoader::get('COMMERCIAL_CREDIT_FLOOR_CNY', '0.02'),
            'margin_bps' => (int)EnvLoader::get('COMMERCIAL_MARGIN_BPS', '5000'),
            'overhead_cny' => (float)EnvLoader::get('COMMERCIAL_OVERHEAD_CNY', '0.15'),
            'cost_approved' => EnvLoader::get('COMMERCIAL_PRICING_APPROVED', 'false') === 'true',
        ];
    }

    public static function quote(array $model, float $providerCost, int $configured): array
    {
        $policy = self::policy();
        if (!SecurityConfig::isProduction()) {
            return ['unit_credits' => $configured, 'policy' => $policy + ['enforced' => false]];
        }
        if ((int)$model['is_sandbox'] === 1 || !$policy['cost_approved']) {
            throw new BizException('生产模型/成本尚未完成商业验收，暂不可收费', 50344, 503);
        }
        $minimum = self::minimumCredits($providerCost, $policy['overhead_cny'], $policy['credit_floor_cny'], $policy['margin_bps']);
        return ['unit_credits' => max($configured, $minimum), 'policy' => $policy + ['enforced' => true, 'minimum_credits' => $minimum]];
    }

    public static function assertGrant(float $amount, int $credits): void
    {
        if (!SecurityConfig::isProduction()) { return; }
        $floor = self::policy()['credit_floor_cny'];
        if ($floor <= 0 || $amount <= 0 || $credits <= 0 || $amount + 0.000001 < $credits * $floor) {
            throw new BizException('套餐积分折算价低于商业底价，请管理员重新定价', 42284, 422);
        }
    }
}
