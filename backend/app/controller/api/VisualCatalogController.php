<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use app\service\VisualCatalogService;
use think\Request;
use think\Response;

final class VisualCatalogController
{
    public function index(Request $request, string $type): Response
    {
        return ApiResponse::success((new VisualCatalogService())->list((int)$request->tenantId, $type,
            max(1, min(1000, (int)$request->get('page', 1))), (string)$request->get('q', ''), (string)$request->get('status', 'active')));
    }

    public function show(Request $request, string $type, int $id): Response
    {
        return ApiResponse::success((new VisualCatalogService())->find((int)$request->tenantId, $type, $id));
    }

    public function create(Request $request, string $type): Response
    {
        return ApiResponse::success((new VisualCatalogService())->save((int)$request->tenantId, (int)$request->userId, $type, null, $request->post()), '资料已创建', 201);
    }

    public function update(Request $request, string $type, int $id): Response
    {
        return ApiResponse::success((new VisualCatalogService())->save((int)$request->tenantId, (int)$request->userId, $type, $id, $request->put()));
    }

    public function status(Request $request, string $type, int $id): Response
    {
        return ApiResponse::success((new VisualCatalogService())->status((int)$request->tenantId, (int)$request->userId, $type, $id, $request->post()));
    }
}
