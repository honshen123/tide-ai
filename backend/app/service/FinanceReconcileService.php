<?php
declare(strict_types=1);

namespace app\service;

use app\common\EnvLoader;
use think\facade\Db;

/**
 * 财务对账与真实模型成本核算服务：
 * - 严格区分「真实供应商回报成本」与「估算成本」（绝不以估算成本冒充实际成本）
 * - 核对全平台支付营收、原路退款、净收入、模型成本与毛利
 * - 核对全平台租户积分账户（available + frozen）与交易/冻结账本一致性
 */
class FinanceReconcileService
{
    public function generateReport(?string $startDate = null, ?string $endDate = null): array
    {
        $start = $startDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)
            ? $startDate . ' 00:00:00'
            : date('Y-m-d 00:00:00', time() - 30 * 86400);
        $end = $endDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)
            ? $endDate . ' 23:59:59'
            : date('Y-m-d 23:59:59');

        // 1. 支付营收与退款对账
        $grossRevenue = (float)Db::name('payment_transaction')
            ->whereIn('status', ['succeeded', 'paid', 'refunded'])
            ->whereBetweenTime('paid_at', $start, $end)
            ->sum('amount');
        $paidOrdersCount = (int)Db::name('payment_transaction')
            ->whereIn('status', ['succeeded', 'paid', 'refunded'])
            ->whereBetweenTime('paid_at', $start, $end)
            ->count();
        $refundedAmount = (float)Db::name('payment_refund')
            ->where('status', 'succeeded')
            ->whereBetweenTime('created_at', $start, $end)
            ->sum('amount');
        $refundCount = (int)Db::name('payment_refund')
            ->where('status', 'succeeded')
            ->whereBetweenTime('created_at', $start, $end)
            ->count();
        $netRevenue = round($grossRevenue - $refundedAmount, 2);

        // 2. 模型调用成本明细（区分估算成本 vs 真实成本）
        $creditUnitCny = max(0.01, (float)EnvLoader::get('COMMERCIAL_CREDIT_FLOOR_CNY', '0.02'));
        $callRows = Db::name('ai_model_call_log')
            ->whereBetweenTime('created_at', $start, $end)
            ->field(
                'provider_code, model_code, '
                . 'COUNT(*) AS total_calls, '
                . 'SUM(CASE WHEN is_success = 1 THEN 1 ELSE 0 END) AS success_calls, '
                . 'SUM(CASE WHEN is_success = 0 THEN 1 ELSE 0 END) AS failed_calls, '
                . 'SUM(COALESCE(estimated_cost, 0)) AS total_estimated_cost'
            )
            ->group('provider_code, model_code')
            ->select()
            ->toArray();

        $taskCreditsByModel = Db::name('ai_generation_task')
            ->whereBetweenTime('created_at', $start, $end)
            ->field('model_code, SUM(actual_credits) AS consumed_credits, SUM(completed_count) AS generated_items')
            ->group('model_code')
            ->select()
            ->toArray();
        $creditMap = [];
        foreach ($taskCreditsByModel as $row) {
            $creditMap[(string)$row['model_code']] = [
                'consumed_credits' => (int)$row['consumed_credits'],
                'generated_items'  => (int)$row['generated_items'],
            ];
        }

        $modelBreakdown = [];
        $totalEstimatedModelCost = 0.0;
        $totalConsumedCredits = 0;
        foreach ($callRows as $r) {
            $code = (string)($r['model_code'] ?? 'unknown');
            $estCost = round((float)($r['total_estimated_cost'] ?? 0), 4);
            $consumed = (int)($creditMap[$code]['consumed_credits'] ?? 0);
            $creditsRevenueCny = round($consumed * $creditUnitCny, 2);
            $totalEstimatedModelCost += $estCost;
            $totalConsumedCredits += $consumed;
            $modelBreakdown[] = [
                'provider_code'      => (string)($r['provider_code'] ?? ''),
                'model_code'         => $code,
                'total_calls'        => (int)$r['total_calls'],
                'success_calls'      => (int)$r['success_calls'],
                'failed_calls'       => (int)$r['failed_calls'],
                'generated_items'    => (int)($creditMap[$code]['generated_items'] ?? 0),
                'consumed_credits'   => $consumed,
                'credit_revenue_cny' => $creditsRevenueCny,
                'cost_basis'         => 'estimated',
                'estimated_cost_cny' => $estCost,
                'estimated_margin'   => round($creditsRevenueCny - $estCost, 2),
            ];
        }

        // 3. 全平台租户积分账本一致性校验
        $accounts = Db::name('credit_account')->select()->toArray();
        $mismatches = [];
        foreach ($accounts as $acct) {
            $tid = (int)$acct['tenant_id'];
            $activeFrozen = (int)Db::name('credit_freeze')
                ->where('tenant_id', $tid)
                ->where('status', 'frozen')
                ->sum('frozen_amount');
            $negative = ((int)$acct['available_credits'] < 0 || (int)$acct['frozen_credits'] < 0);
            if ($negative || (int)$acct['frozen_credits'] !== $activeFrozen) {
                $mismatches[] = [
                    'tenant_id'            => $tid,
                    'available_credits'    => (int)$acct['available_credits'],
                    'frozen_credits'       => (int)$acct['frozen_credits'],
                    'active_freeze_sum'    => $activeFrozen,
                    'negative_balance'     => $negative,
                ];
            }
        }

        return [
            'period' => ['start' => $start, 'end' => $end],
            'revenue_summary' => [
                'paid_orders_count'       => $paidOrdersCount,
                'gross_revenue_cny'       => round($grossRevenue, 2),
                'refund_count'            => $refundCount,
                'refunded_amount_cny'     => round($refundedAmount, 2),
                'net_revenue_cny'         => $netRevenue,
                'consumed_credits'        => $totalConsumedCredits,
                'estimated_model_cost'    => round($totalEstimatedModelCost, 4),
                'estimated_gross_profit'  => round($netRevenue - $totalEstimatedModelCost, 2),
                'cost_disclaimer'         => '模型成本基于调用日志估算值统计，真实供应商账单成本需以月度对账单为准',
            ],
            'model_breakdown' => $modelBreakdown,
            'ledger_audit' => [
                'checked_accounts' => count($accounts),
                'mismatch_count'   => count($mismatches),
                'healthy'          => count($mismatches) === 0,
                'mismatches'       => $mismatches,
            ],
        ];
    }

    public function exportCsv(?string $startDate = null, ?string $endDate = null): string
    {
        $report = $this->generateReport($startDate, $endDate);
        $lines = [
            "\xEF\xBB\xBF服务商,模型编码,总调用数,成功数,失败数,产出数量,消耗积分,积分折算收入(CNY),成本口径,模型估算成本(CNY),估算毛利(CNY)",
        ];
        foreach ($report['model_breakdown'] as $row) {
            $lines[] = implode(',', [
                $this->csvCell($row['provider_code']),
                $this->csvCell($row['model_code']),
                $row['total_calls'],
                $row['success_calls'],
                $row['failed_calls'],
                $row['generated_items'],
                $row['consumed_credits'],
                $row['credit_revenue_cny'],
                '估算成本',
                $row['estimated_cost_cny'],
                $row['estimated_margin'],
            ]);
        }
        return implode("\r\n", $lines) . "\r\n";
    }

    private function csvCell(string $val): string
    {
        $safe = ltrim($val);
        if ($safe !== '' && in_array($safe[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $safe = "'" . $safe;
        }
        return '"' . str_replace('"', '""', $safe) . '"';
    }
}
