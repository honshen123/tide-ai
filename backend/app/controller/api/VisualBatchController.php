<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use app\service\VisualBatchService;
use think\Request;
use think\Response;

final class VisualBatchController
{
    public function preview(Request $request): Response
    {
        return ApiResponse::success((new VisualBatchService())->preview((int)$request->tenantId, $request->post()));
    }

    public function submit(Request $request): Response
    {
        $result = (new VisualBatchService())->submit((int)$request->tenantId, (int)$request->userId, $request->post(), (string)$request->header('x-idempotency-key', ''));
        return ApiResponse::success($result, '生产批次已提交', 201);
    }

    public function index(Request $request): Response
    {
        return ApiResponse::success((new VisualBatchService())->history((int)$request->tenantId, max(1, min(1000, (int)$request->get('page', 1)))));
    }

    public function show(Request $request, string $id): Response
    {
        return ApiResponse::success((new VisualBatchService())->detail((int)$request->tenantId, $id));
    }
}
