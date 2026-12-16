<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use app\service\VisualProPlanner;
use app\service\VisualProService;
use think\Request;
use think\Response;

final class VisualProController
{
    public function catalog(): Response
    {
        return ApiResponse::success(VisualProPlanner::catalog());
    }

    public function preview(Request $request): Response
    {
        return ApiResponse::success((new VisualProService())->preview((int)$request->tenantId, $request->post()));
    }

    public function submit(Request $request): Response
    {
        $result = (new VisualProService())->submit((int)$request->tenantId, (int)$request->userId, $request->post(), (string)$request->header('x-idempotency-key', ''));
        return ApiResponse::success($result, $result['duplicated'] ? '已存在的专业生产任务' : '专业生产任务已提交', 201);
    }

    public function history(Request $request): Response
    {
        return ApiResponse::success((new VisualProService())->history((int)$request->tenantId, max(1, min(10000, (int)$request->get('page', 1)))));
    }
    public function review(Request $request, string $id, int $resultId): Response
    {
        return ApiResponse::success((new VisualProService())->review((int)$request->tenantId, (int)$request->userId, $id, $resultId, $request->post()));
    }

    public function deliveryToken(Request $request, string $id): Response
    {
        return ApiResponse::success((new VisualProService())->deliveryToken((int)$request->tenantId, (int)$request->userId, $id));
    }

    public function serveDelivery(Request $request, string $id): Response
    {
        $claim = (new \app\service\DownloadTokenService())->consume((string)$request->get('dt', ''), 'visual_zip', $id);
        $path = (new \app\service\TaskQueueService())->createResultsZip((int)$claim['tenant_id'], $id, false, true);
        return download($path, "{$id}_approved.zip");
    }

}
