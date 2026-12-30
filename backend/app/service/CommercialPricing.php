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
            'credit_floor_cny' => (float)EnvLoader::get('COMMERCIAL_CREDIT_FLOOR_CNY', '0.035'),
            'margin_bps' => (int)EnvLoader::get('COMMERCIAL_MARGIN_BPS', '3500'),
            'overhead_cny' => (float)EnvLoader::get('COMMERCIAL_OVERHEAD_CNY', '0.15'),
            'cost_approved' => EnvLoader::get('COMMERCIAL_PRICING_APPROVED', 'false') === 'true',
        ];
    }

    /**
     * 核算所有上架付费套餐（月付/年付）× 所有非沙箱计费模型的实测毛利率，检测是否存在年付倒挂或低于最低毛利率红线
     */
    public static function auditPlanModelMargins(float $minMarginRate = 0.35): array
    {
        $plans = \think\facade\Db::name('membership_plan')
            ->where('status', 1)
            ->order('sort_order', 'asc')
            ->select()
            ->toArray();

        $prices = \think\facade\Db::name('ai_model_price')
            ->alias('p')
            ->join('ai_model m', 'm.id = p.model_id')
            ->where('p.status', 1)
            ->where('m.status', 1)
            ->where('m.is_sandbox', 0)
            ->where('p.provider_unit_cost', '>', 0)
            ->field('p.id, p.model_id, m.model_code, m.display_name, p.task_type, p.resolution, p.credits_per_unit, p.provider_unit_cost')
            ->select()
            ->toArray();

        $planRates = [];
        foreach ($plans as $plan) {
            $monthlyCredits = (int)$plan['monthly_credits'];
            if ($monthlyCredits <= 0) {
                continue;
            }
            $monthlyPrice = (float)$plan['price_monthly'];
            $yearlyPrice = (float)$plan['price_yearly'];
            if ($monthlyPrice > 0) {
                $planRates[] = [
                    'plan_code'        => (string)$plan['code'],
                    'plan_name'        => (string)$plan['name'],
                    'billing_cycle'    => 'monthly',
                    'price_cny'        => $monthlyPrice,
                    'total_credits'    => $monthlyCredits,
                    'cny_per_credit'   => $monthlyPrice / $monthlyCredits,
                ];
            }
            if ($yearlyPrice > 0) {
                $planRates[] = [
                    'plan_code'        => (string)$plan['code'],
                    'plan_name'        => (string)$plan['name'],
                    'billing_cycle'    => 'yearly',
                    'price_cny'        => $yearlyPrice,
                    'total_credits'    => $monthlyCredits * 12,
                    'cny_per_credit'   => $yearlyPrice / ($monthlyCredits * 12),
                ];
            }
        }

        $violations = [];
        $minObserved = 1.0;
        $checkedPairs = 0;

        foreach ($planRates as $pr) {
            foreach ($prices as $mp) {
                $credits = max(1, (int)$mp['credits_per_unit']);
                $cost = (float)$mp['provider_unit_cost'];
                $revenue = $credits * $pr['cny_per_credit'];
                $margin = $revenue > 0 ? ($revenue - $cost) / $revenue : -1.0;
                $checkedPairs++;
                if ($margin < $minObserved) {
                    $minObserved = $margin;
                }
                if ($margin + 1e-9 < $minMarginRate) {
                    $violations[] = [
                        'plan_code'        => $pr['plan_code'],
                        'billing_cycle'    => $pr['billing_cycle'],
                        'cny_per_credit'   => round($pr['cny_per_credit'], 5),
                        'model_code'       => $mp['model_code'],
                        'task_type'        => $mp['task_type'],
                        'resolution'       => $mp['resolution'],
                        'credits_per_unit' => $credits,
                        'revenue_cny'      => round($revenue, 4),
                        'cost_cny'         => round($cost, 4),
                        'margin_rate'      => round($margin, 4),
                    ];
                }
            }
        }

        return [
            'healthy'              => count($violations) === 0,
            'min_margin_threshold' => $minMarginRate,
            'min_observed_margin'  => round($minObserved, 4),
            'checked_combinations' => $checkedPairs,
            'violation_count'      => count($violations),
            'violations'           => $violations,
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
