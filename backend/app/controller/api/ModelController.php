<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use app\common\BizException;
use app\service\ModelCenterService;
use think\Request;
use think\Response;

class ModelController
{
    public function index(Request $request): Response
    {
        $type = $request->get('model_type') ? (string)$request->get('model_type') : null;
        return ApiResponse::success((new ModelCenterService())->listAvailableModels($type));
    }

    public function available(Request $request): Response
    {
        return $this->index($request);
    }

    /**
     * 仅授权管理员可调用模型测试接口
     */
    public function test(Request $request): Response
    {
        $modelId = (int)$request->post('model_id', 0);
        if ($modelId <= 0) {
            throw new BizException('请指定要测试的 model_id', 42260, 422);
        }
        $res = (new ModelCenterService())->testModelConnection($modelId, (int)$request->tenantId, (int)$request->userId);
        return ApiResponse::success($res);
    }
}
