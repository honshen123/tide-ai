<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use app\common\BizException;
use app\common\ServiceAuth;
use app\service\ModelCenterService;
use app\service\TaskQueueService;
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
        $assetIds = [];
        foreach ($items as $it) {
            $decodedAssets = json_decode((string)($it['input_assets_json'] ?? '[]'), true) ?: [];
            foreach ($decodedAssets as $da) {
                if (!empty($da['id'])) {
                    $assetIds[] = (int)$da['id'];
                }
            }
        }
        $assetMap = [];
        if (!empty($assetIds)) {
            $assetRows = Db::name('asset_file')
                ->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')
                ->whereIn('id', array_values(array_unique($assetIds)))
                ->field('id,file_no,original_name,file_url,thumbnail_url,storage_key,category')
                ->select()
                ->toArray();
            foreach ($assetRows as $ar) {
                $assetMap[(int)$ar['id']] = $ar;
            }
        }
        if (!empty($taskIds)) {
            $results = Db::name('ai_generation_result')
                ->alias('r')
                ->leftJoin('ai_generation_subtask s', 's.id = r.subtask_id')
                ->whereIn('r.task_id', $taskIds)
                ->field('r.*, s.seq_index')
                ->orderRaw('COALESCE(s.seq_index, 999999) ASC, r.id ASC')
                ->select()
                ->toArray();
            foreach ($results as $r) {
                $resultMap[(int)$r['task_id']][] = $r;
            }
        }
        foreach ($items as &$item) {
            $item['params'] = json_decode((string)$item['params_json'], true) ?: [];
            $decodedAssets = json_decode((string)($item['input_assets_json'] ?? '[]'), true) ?: [];
            $resolvedAssets = [];
            foreach ($decodedAssets as $da) {
                $aid = (int)($da['id'] ?? 0);
                if ($aid > 0 && isset($assetMap[$aid])) {
                    $resolvedAssets[] = $assetMap[$aid];
                } else {
                    $resolvedAssets[] = [
                        'id'            => $aid,
                        'original_name' => (string)($da['name'] ?? $da['original_name'] ?? '已删除素材'),
                        'missing'       => true,
                    ];
                }
            }
            $item['input_assets'] = $resolvedAssets;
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
        $tenantId = (int)$request->tenantId;
        $userId = (int)$request->userId;
        $scope = trim((string)$request->get('scope', 'all'));
        $cat = trim((string)$request->get('category', ''));
        $platform = trim((string)$request->get('platform', ''));
        $style = trim((string)$request->get('style', ''));
        $keyword = trim((string)$request->get('keyword', ''));

        $favIds = [];
        try {
            $favIds = array_map('intval', Db::name('ai_prompt_template_favorite')
                ->where('user_id', $userId)
                ->column('template_id'));
        } catch (Throwable) {
            $favIds = [];
        }
        $favSet = array_flip($favIds);

        $query = Db::name('ai_prompt_template')->where('status', 1);
        if ($scope === 'official') {
            $query->whereNull('tenant_id');
        } elseif ($scope === 'mine') {
            $query->where('tenant_id', $tenantId);
        } elseif ($scope === 'favorites') {
            if (empty($favIds)) {
                return ApiResponse::success([]);
            }
            $query->whereIn('id', $favIds)->where(function ($q) use ($tenantId) {
                $q->whereNull('tenant_id')->whereOr('tenant_id', $tenantId);
            });
        } else {
            $query->where(function ($q) use ($tenantId) {
                $q->whereNull('tenant_id')->whereOr('tenant_id', $tenantId);
            });
        }

        if ($cat !== '') {
            $query->where('category', $cat);
        }
        if ($platform !== '') {
            $query->where('platform_tag', $platform);
        }
        if ($style !== '') {
            $query->where('style_tag', $style);
        }
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('title', "%{$keyword}%")
                  ->whereOrLike('description', "%{$keyword}%")
                  ->whereOrLike('prompt_content', "%{$keyword}%")
                  ->whereOrLike('style_tag', "%{$keyword}%")
                  ->whereOrLike('platform_tag', "%{$keyword}%");
            });
        }

        $items = $query->order('is_featured', 'desc')->order('usage_count', 'desc')->order('id', 'desc')->select()->toArray();
        $deduped = [];
        $seen = [];
        foreach ($items as $item) {
            $isMine = $item['tenant_id'] !== null && (int)$item['tenant_id'] === $tenantId;
            $dedupKey = ($isMine ? 'mine:' . $item['id'] : 'official:') . ($item['category'] ?? '') . '::' . trim((string)($item['title'] ?? ''));
            if (isset($seen[$dedupKey])) {
                continue;
            }
            $seen[$dedupKey] = true;
            $item['default_params'] = json_decode((string)($item['default_params'] ?? '{}'), true) ?: [];
            $item['is_mine'] = $isMine;
            $item['is_favorited'] = isset($favSet[(int)$item['id']]);
            $item['variables'] = $this->extractTemplateVariables((string)($item['prompt_content'] ?? ''));
            $deduped[] = $item;
        }
        return ApiResponse::success($deduped);
    }

    public function createTemplate(Request $request): Response
    {
        $tenantId = (int)$request->tenantId;
        $category = trim((string)$request->post('category', 'image_gen'));
        if (!in_array($category, ['image_gen', 'video', 'product_set', 'detail_page', 'sku_batch', 'replicate'], true)) {
            $category = 'image_gen';
        }
        $title = trim((string)$request->post('title', ''));
        $prompt = trim((string)$request->post('prompt_content', ''));
        $description = trim((string)$request->post('description', ''));
        $styleTag = trim((string)$request->post('style_tag', '')) ?: '我的模版';
        $platformTag = trim((string)$request->post('platform_tag', ''));
        $coverUrl = trim((string)$request->post('cover_url', ''));
        $defaultParams = $request->post('default_params', []);

        if ($title === '' || mb_strlen($title) > 100) {
            throw new BizException('模版名称必填且不能超过 100 字', 42270, 422);
        }
        if ($prompt === '') {
            throw new BizException('提示词或脚本内容不能为空', 42271, 422);
        }

        $now = date('Y-m-d H:i:s');
        $id = (int)Db::name('ai_prompt_template')->insertGetId([
            'tenant_id'      => $tenantId,
            'category'       => $category,
            'title'          => $title,
            'description'    => $description !== '' ? mb_substr($description, 0, 500) : null,
            'prompt_content' => $prompt,
            'style_tag'      => mb_substr($styleTag, 0, 60),
            'platform_tag'   => $platformTag !== '' ? mb_substr($platformTag, 0, 60) : null,
            'cover_url'      => $coverUrl !== '' ? mb_substr($coverUrl, 0, 500) : null,
            'default_params' => is_string($defaultParams) ? $defaultParams : json_encode($defaultParams ?: [], JSON_UNESCAPED_UNICODE),
            'usage_count'    => 0,
            'is_featured'    => 0,
            'status'         => 1,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);

        $row = Db::name('ai_prompt_template')->where('id', $id)->find();
        if ($row) {
            $row['default_params'] = json_decode((string)($row['default_params'] ?? '{}'), true) ?: [];
            $row['is_mine'] = true;
            $row['is_favorited'] = false;
            $row['variables'] = $this->extractTemplateVariables((string)$row['prompt_content']);
        }
        return ApiResponse::success($row, '已保存至我的模版', 201);
    }

    public function updateTemplate(Request $request, int $id): Response
    {
        $tenantId = (int)$request->tenantId;
        $row = Db::name('ai_prompt_template')->where('id', $id)->where('tenant_id', $tenantId)->find();
        if (!$row) {
            throw new BizException('仅支持编辑当前商家自建的私有模版', 40370, 403);
        }
        $update = ['updated_at' => date('Y-m-d H:i:s')];
        if ($request->has('title')) {
            $title = trim((string)$request->param('title'));
            if ($title === '' || mb_strlen($title) > 100) {
                throw new BizException('模版名称必填且不能超过 100 字', 42270, 422);
            }
            $update['title'] = $title;
        }
        if ($request->has('prompt_content')) {
            $prompt = trim((string)$request->param('prompt_content'));
            if ($prompt === '') {
                throw new BizException('提示词或脚本内容不能为空', 42271, 422);
            }
            $update['prompt_content'] = $prompt;
        }
        foreach (['description', 'style_tag', 'platform_tag', 'cover_url'] as $field) {
            if ($request->has($field)) {
                $val = trim((string)$request->param($field));
                $update[$field] = $val !== '' ? $val : null;
            }
        }
        if ($request->has('default_params')) {
            $dp = $request->param('default_params');
            $update['default_params'] = is_string($dp) ? $dp : json_encode($dp ?: [], JSON_UNESCAPED_UNICODE);
        }
        Db::name('ai_prompt_template')->where('id', $id)->where('tenant_id', $tenantId)->update($update);
        return ApiResponse::success(['updated' => true], '模版已更新');
    }

    public function deleteTemplate(Request $request, int $id): Response
    {
        $tenantId = (int)$request->tenantId;
        $deleted = Db::name('ai_prompt_template')->where('id', $id)->where('tenant_id', $tenantId)->delete();
        if (!$deleted) {
            throw new BizException('仅支持删除当前商家自建的私有模版', 40371, 403);
        }
        try {
            Db::name('ai_prompt_template_favorite')->where('template_id', $id)->delete();
        } catch (Throwable) {
        }
        return ApiResponse::success(['deleted' => true], '模版已删除');
    }

    public function toggleTemplateFavorite(Request $request, int $id): Response
    {
        $tenantId = (int)$request->tenantId;
        $userId = (int)$request->userId;
        $tpl = Db::name('ai_prompt_template')
            ->where('id', $id)
            ->where('status', 1)
            ->where(function ($q) use ($tenantId) {
                $q->whereNull('tenant_id')->whereOr('tenant_id', $tenantId);
            })
            ->find();
        if (!$tpl) {
            throw new BizException('模版不存在', 40470, 404);
        }

        $exists = Db::name('ai_prompt_template_favorite')
            ->where('user_id', $userId)
            ->where('template_id', $id)
            ->find();
        if ($exists) {
            Db::name('ai_prompt_template_favorite')->where('id', $exists['id'])->delete();
            return ApiResponse::success(['is_favorited' => false], '已取消收藏');
        }

        Db::name('ai_prompt_template_favorite')->insert([
            'tenant_id'   => $tenantId,
            'user_id'     => $userId,
            'template_id' => $id,
            'created_at'  => date('Y-m-d H:i:s'),
        ]);
        return ApiResponse::success(['is_favorited' => true], '已收藏模版');
    }

    public function recordTemplateUse(Request $request, int $id): Response
    {
        $tenantId = (int)$request->tenantId;
        Db::name('ai_prompt_template')
            ->where('id', $id)
            ->where('status', 1)
            ->where(function ($q) use ($tenantId) {
                $q->whereNull('tenant_id')->whereOr('tenant_id', $tenantId);
            })
            ->inc('usage_count', 1)
            ->update();
        return ApiResponse::success(['recorded' => true]);
    }

    private function extractTemplateVariables(string $prompt): array
    {
        if (!preg_match_all('/\{\{\s*([^{}\s][^{}]{0,24})\s*\}\}/u', $prompt, $m)) {
            return [];
        }
        return array_values(array_unique(array_map('trim', $m[1])));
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
            foreach ($assets as $a) {
                $assetPaths[] = [
                    'id'          => (int)$a['id'],
                    'name'        => $a['original_name'],
                    'storage_key' => $a['storage_key'],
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

        try {
            $body = ServiceAuth::postToAiService('/internal/assist', [
                'action'        => $action,
                'tenant_id'     => $tenantId,
                'payload'       => $payload,
                'assets'        => $assetPaths,
                'model_runtime' => $runtime,
            ], 45.0);
            return ApiResponse::success($body);
        } catch (Throwable $e) {
            throw new BizException('AI 辅助服务暂时不可用: ' . $e->getMessage(), 50310, 503);
        }
    }

    /**
     * 第九阶段: 下载标准 SKU Excel (.xlsx) 模板
     */
    public function skuTemplateXlsx(): Response
    {
        $res = ServiceAuth::postToAiService('/internal/sku/template-xlsx', [], 15.0);
        $bin = base64_decode((string)($res['content_b64'] ?? ''), true);
        if ($bin === false) {
            throw new BizException('生成 Excel 模板失败', 50050, 500);
        }
        return Response::create($bin, 'html', 200)->header([
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="tide_sku_template.xlsx"',
        ]);
    }

    /**
     * 第九阶段: 导入解析 Excel (.xlsx) / CSV SKU 表并返回逐行校验与错误行定位
     */
    public function skuParseExcel(Request $request): Response
    {
        $file = $request->file('file');
        if (!$file) {
            throw new BizException('请上传 .xlsx 或 .csv 格式的 SKU 表格', 42238, 422);
        }
        $name = (string)$file->getOriginalName();
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'csv', 'txt'], true)) {
            throw new BizException('仅支持 .xlsx 或 .csv 格式', 42239, 422);
        }
        $raw = file_get_contents($file->getPathname());
        if ($raw === false || strlen($raw) > 5 * 1024 * 1024) {
            throw new BizException('表格文件为空或超过 5MB 上限', 41301, 413);
        }
        $res = ServiceAuth::postToAiService('/internal/sku/parse-excel', [
            'filename'    => $name,
            'content_b64' => base64_encode($raw),
        ], 25.0);
        return ApiResponse::success($res);
    }

    /**
     * P1-017: 导出 SKU 校验错误行（防公式注入 CSV）
     */
    public function skuExportErrors(Request $request): Response
    {
        $errors = (array)$request->post('errors', []);
        if (empty($errors)) {
            throw new BizException('无错误行可导出', 42240, 422);
        }
        $res = ServiceAuth::postToAiService('/internal/sku/export-errors', [
            'errors' => $errors,
        ], 15.0);
        $bin = base64_decode((string)($res['content_b64'] ?? ''), true);
        if ($bin === false) {
            throw new BizException('导出错误表失败', 50051, 500);
        }
        return Response::create($bin, 'html', 200)->header([
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="tide_sku_errors.csv"',
        ]);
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
