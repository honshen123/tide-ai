<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use app\common\BizException;
use app\common\EnvLoader;
use app\service\ModelCenterService;
use app\service\StorageService;
use app\service\TaskQueueService;
use GuzzleHttp\Client;
use think\facade\Db;
use think\Request;
use think\Response;
use Throwable;

class GenerationController
{
    public function image(Request $request): Response
    {
        return $this->submit($request, 'image_gen');
    }

    public function productSet(Request $request): Response
    {
        return $this->submit($request, 'product_set');
    }

    public function detailPage(Request $request): Response
    {
        return $this->submit($request, 'detail_page');
    }

    public function skuBatch(Request $request): Response
    {
        return $this->submit($request, 'sku_batch');
    }

    public function replicate(Request $request): Response
    {
        return $this->submit($request, 'replicate');
    }

    public function video(Request $request): Response
    {
        return $this->submit($request, 'video_gen');
    }

    public function history(Request $request): Response
    {
        $tenantId = (int)$request->tenantId;
        $page = max(1, (int)$request->get('page', 1));
        $pageSize = max(1, min(50, (int)$request->get('page_size', 12)));
        $query = Db::name('ai_generation_task')
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at');

        if ($type = trim((string)$request->get('task_type', ''))) {
            $query->where('task_type', $type);
        }
        if ($status = trim((string)$request->get('status', ''))) {
            $query->where('status', $status);
        }

        $total = (int)(clone $query)->count();
        $items = $query->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        $taskIds = array_column($items, 'id');
        $resultMap = [];
        if (!empty($taskIds)) {
            $results = Db::name('ai_generation_result')->whereIn('task_id', $taskIds)->order('id', 'asc')->select()->toArray();
            foreach ($results as $r) {
                $resultMap[(int)$r['task_id']][] = $r;
            }
        }
        foreach ($items as &$item) {
            $item['params'] = json_decode((string)$item['params_json'], true) ?: [];
            $item['results'] = $resultMap[(int)$item['id']] ?? [];
        }
        unset($item);

        return ApiResponse::paginated($items, $total, $page, $pageSize);
    }

    public function show(Request $request, string $id): Response
    {
        $task = (new TaskQueueService())->getTaskDetail((int)$request->tenantId, $id, false);
        return ApiResponse::success($task);
    }

    public function retry(Request $request, string $id): Response
    {
        $task = (new TaskQueueService())->retryTask((int)$request->tenantId, (int)$request->userId, $id, false);
        return ApiResponse::success($task, '已重新提交失败子任务');
    }

    public function cancel(Request $request, string $id): Response
    {
        $task = (new TaskQueueService())->cancelTask((int)$request->tenantId, $id, false);
        return ApiResponse::success($task, '任务已取消并完成积分结算');
    }

    public function templates(Request $request): Response
    {
        $query = Db::name('ai_prompt_template')
            ->where('status', 1)
            ->where(function ($q) use ($request) {
                $q->whereNull('tenant_id')->whereOr('tenant_id', (int)$request->tenantId);
            });
        if ($cat = trim((string)$request->get('category', ''))) {
            $query->where('category', $cat);
        }
        $items = $query->order('is_featured', 'desc')->order('usage_count', 'desc')->select()->toArray();
        foreach ($items as &$item) {
            $item['default_params'] = json_decode((string)($item['default_params'] ?? '{}'), true) ?: [];
        }
        unset($item);
        return ApiResponse::success($items);
    }

    /**
     * AI 提示词优化 / 商品卖点帮写 / 爆款参考图拆解（代理至 Python AI 服务）
     */
    public function assist(Request $request): Response
    {
        $action = (string)$request->post('action', 'optimize_prompt');
        $payload = $request->post();
        $tenantId = (int)$request->tenantId;

        // 解析引用的租户素材本地路径供 OpenCV/视觉模型分析
        $assetPaths = [];
        $assetIds = array_values(array_unique(array_filter(array_map('intval', (array)($payload['asset_ids'] ?? [])))));
        if (!empty($assetIds)) {
            $assets = Db::name('asset_file')
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $assetIds)
                ->whereNull('deleted_at')
                ->select()
                ->toArray();
            $storage = new StorageService();
            foreach ($assets as $a) {
                $assetPaths[] = [
                    'id'         => (int)$a['id'],
                    'name'       => $a['original_name'],
                    'local_path' => $storage->getAbsolutePath($a['storage_key']),
                    'file_url'   => $a['file_url'],
                ];
            }
        }

        // 读取默认文本/视觉模型配置
        $llmModelId = (int)Db::name('ai_model')
            ->whereIn('model_type', ['image_vision', 'prompt_opt', 'text'])
            ->where('status', 1)
            ->order('is_default', 'desc')
            ->value('id');
        $runtime = $llmModelId > 0 ? (new ModelCenterService())->resolveModelRuntimeConfig($llmModelId) : null;

        $aiUrl = rtrim((string)EnvLoader::get('AI_SERVICE_URL', 'http://127.0.0.1:8001'), '/');
        try {
            $client = new Client(['timeout' => 45]);
            $resp = $client->post("{$aiUrl}/internal/assist", [
                'json' => [
                    'action'        => $action,
                    'payload'       => $payload,
                    'assets'        => $assetPaths,
                    'model_runtime' => $runtime,
                ],
            ]);
            $body = json_decode((string)$resp->getBody(), true) ?: [];
            return ApiResponse::success($body);
        } catch (Throwable $e) {
            throw new BizException('AI 辅助服务暂时不可用: ' . $e->getMessage(), 50310, 503);
        }
    }

    private function submit(Request $request, string $taskType): Response
    {
        $idem = trim((string)$request->header('x-idempotency-key', ''));
        $service = new TaskQueueService();
        $result = $service->createGenerationTask(
            (int)$request->tenantId,
            (int)$request->userId,
            $taskType,
            $request->post(),
            $idem
        );
        return ApiResponse::success($result, $result['duplicated'] ? '幂等命中既有任务' : '任务已提交至异步队列', 201);
    }
}
