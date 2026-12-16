<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use think\facade\Db;

final class VisualProService
{
    private const REVIEW_CHECKS = ['identity', 'color_packaging', 'claim_accuracy', 'rights'];

    /** Returns only customer-facing quote data; no API key, storage path or model cost. */
    public function preview(int $tenantId, array $input): array
    {
        $plan = VisualProPlanner::compile($input);
        $brief = $plan['brief'];
        $this->assertAssets($tenantId, $brief['asset_ids']);
        $runtime = (new ModelCenterService())->resolveModelRuntimeConfig($brief['model_id']);
        $model = Db::name('ai_model')->where('id', $brief['model_id'])->where('status', 1)->find();
        $cap = json_decode((string)($model['capabilities'] ?? '{}'), true) ?: [];
        if (!$model || $runtime['model_type'] !== 'image_gen' || !in_array($runtime['adapter_class'], ['seedream', 'verification_sandbox'], true)
            || (!$runtime['is_sandbox'] && !$runtime['api_key']) || (int)($cap['max_ref_images'] ?? 0) < count($brief['asset_ids'])
            || !in_array($brief['resolution'], $cap['resolutions'] ?? [], true)
            || !in_array($brief['aspect_ratio'], $cap['aspect_ratios'] ?? [], true)
            || !(int)Db::name('ai_provider')->where('id', $model['provider_id'])->value('status')) {
            throw new BizException('请选择就绪且实际支持参考图的生图模型与规格', 42291, 422);
        }
        $credit = new CreditService();
        $estimate = $credit->estimate($brief['model_id'], 'product_set', $brief['resolution'], count($plan['slots']));
        $account = $credit->getAccount($tenantId);
        $plan['quote'] = [
            'total_credits' => $estimate['total_credits'], 'unit_credits' => $estimate['subtask_credits'],
            'price_version' => $estimate['price_version'], 'available_credits' => $account['available_credits'],
            'sufficient' => $account['available_credits'] >= $estimate['total_credits'],
            'is_sandbox' => (bool)$runtime['is_sandbox'],
        ];
        return $plan;
    }

    public function submit(int $tenantId, int $userId, array $input, string $idem): array
    {
        if (!preg_match('/^vpro_[A-Za-z0-9_-]{8,100}$/D', $idem)) {
            throw new BizException('缺少有效的专业版提交幂等键', 42292, 422);
        }
        // Duplicate requests must return the original task even if the current price has changed.
        $compiled = VisualProPlanner::compile($input);
        $existing = Db::name('ai_generation_task')->where('tenant_id', $tenantId)->where('idempotency_key', $idem)->whereNull('deleted_at')->find();
        if ($existing) {
            $params = json_decode((string)$existing['params_json'], true) ?: [];
            if (($params['visual_pro']['fingerprint'] ?? '') !== $compiled['fingerprint']) {
                throw new BizException('幂等键已用于另一份生产方案', 40990, 409);
            }
            return ['duplicated' => true, 'task' => (new TaskQueueService())->getTaskDetail($tenantId, $existing['task_no'])];
        }
        $plan = $this->preview($tenantId, $input);
        $quote = $plan['quote'];
        if (($input['fingerprint'] ?? null) !== $plan['fingerprint'] ||
            ($input['price_version'] ?? null) !== $quote['price_version'] ||
            filter_var($input['expected_credits'] ?? null, FILTER_VALIDATE_INT) !== (int)$quote['total_credits']) {
            throw new BizException('方案或积分价格已变化，请重新规划确认', 40991, 409);
        }
        if (!$quote['sufficient']) throw new BizException('可用积分不足', 40202, 402);
        return $this->createFromPlan($tenantId, $userId, $plan, $idem);
    }

    /** Internal admission of a server-validated plan; optional immutable catalog source. */
    public function createFromPlan(int $tenantId, int $userId, array $plan, string $idem, ?array $source = null, bool $deferDispatch = false): array
    {
        $brief = $plan['brief'];
        $metadata = ['version' => VisualProPlanner::VERSION, 'fingerprint' => $plan['fingerprint'], 'brief' => $brief];
        if ($source !== null) $metadata['source'] = $source;
        return (new TaskQueueService())->createGenerationTask($tenantId, $userId, 'product_set', [
            'model_id' => $brief['model_id'], 'title' => '[视觉专业版] ' . $brief['product_name'],
            'prompt' => $plan['prompt'], 'input_asset_ids' => $brief['asset_ids'],
            'resolution' => $brief['resolution'], 'aspect_ratio' => $brief['aspect_ratio'],
            'slots' => $plan['slots'], 'style' => $brief['style'],
            'visual_pro' => $metadata,
        ], $idem, $plan['quote'], $deferDispatch);
    }

    public function assertAssets(int $tenantId, array $ids): void
    {
        $count = Db::name('asset_file')->where('tenant_id', $tenantId)->whereIn('id', $ids)
            ->whereNull('deleted_at')->where('is_violation', 0)->where('status', 1)
            ->whereIn('mime_type', ['image/png', 'image/jpeg', 'image/webp'])->count();
        if ((int)$count !== count($ids)) {
            throw new BizException('参考图不存在、已禁用或不属于当前租户', 40330, 403);
        }
    }

    public function history(int $tenantId, int $page): array
    {
        $query = Db::name('ai_generation_task')->where('tenant_id', $tenantId)->whereNull('deleted_at')
            ->where('task_type', 'product_set')->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(params_json, '$.visual_pro.version')) = ?", [VisualProPlanner::VERSION]);
        $total = (int)(clone $query)->count();
        return ['items' => $query->field('task_no,title,status,completed_count,total_count,created_at')->order('id', 'desc')->page($page, 15)->select()->toArray(),
            'total' => $total, 'page' => $page, 'page_size' => 15];
    }
    /** A human review is deliberately separate from automatic dimension validation. */
    public function review(int $tenantId, int $userId, string $taskNo, int $resultId, array $input): array
    {
        $decision = $input['decision'] ?? null;
        $note = $input['note'] ?? '';
        $checklist = $input['checklist'] ?? [];
        $checks = self::REVIEW_CHECKS;
        if ($decision === 'approved') {
            if (!is_array($checklist)) throw new BizException('必须完成全部人工审核项', 42294, 422);
            foreach ($checks as $check) {
                if (($checklist[$check] ?? null) !== true) throw new BizException('必须完成全部人工审核项', 42294, 422);
            }
        }

        if (!in_array($decision, ['approved', 'rejected', 'pending'], true) ||
            !is_string($note) || mb_strlen($note, 'UTF-8') > 500 || ($decision === 'rejected' && trim($note) === '')) {
            throw new BizException('请选择审核结论，驳回时必须填写原因（最多500字）', 42294, 422);
        }
        return Db::transaction(function () use ($tenantId, $userId, $taskNo, $resultId, $decision, $note, $checks) {
            $task = Db::name('ai_generation_task')->where('tenant_id', $tenantId)->where('task_no', $taskNo)->whereNull('deleted_at')->lock(true)->find();
            $params = json_decode((string)($task['params_json'] ?? '{}'), true) ?: [];
            if (!$task || ($params['visual_pro']['version'] ?? null) !== VisualProPlanner::VERSION ||
                !in_array($task['status'], ['succeeded', 'partial_success', 'failed', 'cancelled'], true)) {
                throw new BizException('专业版任务不存在或尚未结束', 40410, 404);
            }
            $result = Db::name('ai_generation_result')->where('id', $resultId)->where('task_id', $task['id'])->lock(true)->find();
            if (!$result) throw new BizException('结果不存在或无权访问', 40411, 404);
            $metadata = json_decode((string)($result['metadata_json'] ?? '{}'), true) ?: [];
            if ($decision === 'approved' && ((int)$result['is_sandbox_output'] === 1 ||
                ($metadata['visual_quality']['technical_status'] ?? null) !== 'pass')) {
                throw new BizException('沙箱或技术质检未通过的图片不能进入交付包', 42295, 422);
            }
            if ($decision === 'approved') {
                $this->assertAssets($tenantId, [(int)$result['asset_file_id']]);
            }
            $metadata['visual_review'] = ['decision' => $decision, 'note' => trim($note), 'checklist' => $decision === 'approved' ? $checks : [], 'reviewer_id' => $userId, 'reviewed_at' => date('c')];
            Db::name('ai_generation_result')->where('id', $resultId)->update(['metadata_json' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            return $metadata['visual_review'];
        });
    }

    public function deliveryToken(int $tenantId, int $userId, string $taskNo): array
    {
        $task = (new TaskQueueService())->getTaskDetail($tenantId, $taskNo);
        if (($task['params']['visual_pro']['version'] ?? null) !== VisualProPlanner::VERSION ||
            !in_array($task['status'], ['succeeded', 'partial_success', 'failed', 'cancelled'], true)) {
            throw new BizException('专业版任务不存在或尚未结束', 40410, 404);
        }
        $approved = array_filter($task['results'], [self::class, 'isDeliverable']);
        if (!$approved) throw new BizException('没有通过技术质检及人工审核的正式图片', 42296, 422);
        $issued = (new DownloadTokenService())->issue($tenantId, $userId, 'visual_zip', $taskNo, 60, 1);
        return ['download_url' => "/api/v1/downloads/visual-pro/{$taskNo}?dt={$issued['token']}", 'expires_at' => $issued['expires_at']];
    }

    public static function isDeliverable(array $result): bool
    {
        $meta = json_decode((string)($result['metadata_json'] ?? '{}'), true) ?: [];
        $review = $meta['visual_review'] ?? [];
        return (int)($result['is_sandbox_output'] ?? 1) === 0 &&
            ($meta['visual_quality']['version'] ?? '') === VisualProPlanner::VERSION &&
            ($meta['visual_quality']['technical_status'] ?? '') === 'pass' &&
            ($review['decision'] ?? '') === 'approved' &&
            ($review['checklist'] ?? []) === self::REVIEW_CHECKS &&
            (int)($review['reviewer_id'] ?? 0) > 0 && !empty($review['reviewed_at']);
    }

}
