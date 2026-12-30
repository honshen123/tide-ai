<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use app\service\CreditService;
use think\facade\Db;
use think\Request;
use think\Response;

class CreditController
{
    public function account(Request $request): Response
    {
        $account = (new CreditService())->getAccount((int)$request->tenantId);
        return ApiResponse::success($account);
    }

    public function transactions(Request $request): Response
    {
        $tenantId = (int)$request->tenantId;
        $page = max(1, (int)$request->get('page', 1));
        $pageSize = max(1, min(100, (int)$request->get('page_size', 20)));

        $query = Db::name('credit_transaction')->where('tenant_id', $tenantId);
        if ($txType = trim((string)$request->get('tx_type', ''))) {
            $query->where('tx_type', $txType);
        }

        $total = (int)(clone $query)->count();
        $items = $query->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ApiResponse::paginated($items, $total, $page, $pageSize);
    }

    public function estimate(Request $request): Response
    {
        $modelId = (int)($request->get('model_id') ?? $request->post('model_id') ?? 0);
        if ($modelId <= 0) {
            $modelId = (int)Db::name('ai_model')->where('model_type', 'image_gen')->where('is_default', 1)->value('id');
        }
        $taskType = (string)($request->get('task_type') ?? $request->post('task_type') ?? 'image_gen');
        $resolution = (string)($request->get('resolution') ?? $request->post('resolution') ?? '1K');
        $quantity = (int)($request->get('quantity') ?? $request->post('quantity') ?? 1);

        $svc = new CreditService();
        $duration = (int)($request->get('duration') ?? $request->post('duration') ?? 5);
        $est = $svc->estimate($modelId, $taskType, $resolution, $quantity, $duration);
        $account = $svc->getAccount((int)$request->tenantId);
        $est['available_credits'] = $account['available_credits'];
        $est['sufficient'] = $account['available_credits'] >= $est['total_credits'];

        return ApiResponse::success($est);
    }

    public function rules(): Response
    {
        $rules = Db::name('credit_rule')->where('status', 1)->order('id', 'asc')->select()->toArray();
        foreach ($rules as &$r) {
            $r['config'] = json_decode((string)($r['config_json'] ?? '{}'), true) ?: [];
        }
        unset($r);
        return ApiResponse::success($rules);
    }

    /**
     * P1-008: 积分账本一致性对账
     */
    public function reconcile(Request $request): Response
    {
        return ApiResponse::success((new CreditService())->reconcileAccount((int)$request->tenantId));
    }

    /**
     * P1-008: 积分流水 CSV 导出
     */
    public function exportCsv(Request $request): Response
    {
        $csv = (new CreditService())->exportTransactionsCsv((int)$request->tenantId);
        return Response::create($csv, 'html', 200)->header([
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="tide_credit_ledger.csv"',
        ]);
    }
}
