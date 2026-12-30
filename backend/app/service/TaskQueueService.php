<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\EnvLoader;
use app\common\IdGenerator;
use app\common\RedisClient;
use think\facade\Db;
use Throwable;
use ZipArchive;

class TaskQueueService
{
    /**
     * P1-004: 合法任务状态迁移白名单（禁止非法跃迁，如 cancelled->succeeded、refunded->processing 等）
     */
    private const ALLOWED_TRANSITIONS = [
        'pending'          => ['queued', 'cancelled', 'failed'],
        'queued'           => ['processing', 'cancelled', 'failed'],
        'processing'       => ['cancel_requested', 'succeeded', 'partial_success', 'failed', 'cancelled'],
        'cancel_requested' => ['cancelled', 'partial_success', 'succeeded', 'failed'],
        'failed'           => ['queued', 'refunded'],
        'partial_success'  => ['queued', 'refunded'],
        'cancelled'        => ['refunded'],
        'succeeded'        => [],
        'refunded'         => [],
    ];

    /**
     * P1-001: 事务级创建任务 + 冻结积分 + 写入 task_outbox，再异步投递至 Redis
     */
    public function createGenerationTask(
        int $tenantId,
        int $userId,
        string $taskType,
        array $payload,
        string $idempotencyKey = '',
        ?array $professionalQuote = null,
        bool $deferDispatch = false
    ): array {
        // Professional metadata is only accepted from the validated internal service.
        if ($professionalQuote === null) { unset($payload['visual_pro']); }
        $prompt = trim((string)($payload['prompt'] ?? ''));
        if ($prompt === '') {
            throw new BizException('请输入提示词或商品描述', 42230, 422);
        }

        // 内容安全审核拦截（在冻结积分和创建任务之前执行，违规零扣费）
        $safetyText = trim(((string)($payload['title'] ?? '')) . "\n" . $prompt);
        (new ContentSafetyService())->assertSafeContent($tenantId, $userId, $taskType, $safetyText);

        if ($idempotencyKey === '') {
            $idempotencyKey = (string)($payload['idempotency_key'] ?? '');
        }
        if ($idempotencyKey === '') {
            $idempotencyKey = 'auto_' . bin2hex(random_bytes(12));
        }

        $existing = Db::name('ai_generation_task')
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $idempotencyKey)
            ->whereNull('deleted_at')
            ->find();
        if ($existing) {
            if ($professionalQuote !== null) {
                $old = json_decode((string)$existing['params_json'], true) ?: [];
                if (($old['visual_pro']['fingerprint'] ?? '') !== $payload['visual_pro']['fingerprint']) {
                    throw new BizException('幂等键已用于另一份生产方案', 40990, 409);
                }
            }
            return [
                'duplicated' => true,
                'task'       => $this->getTaskDetail($tenantId, $existing['task_no'], false),
            ];
        }

        $modelId = (int)($payload['model_id'] ?? 0);
        if ($modelId <= 0 && !empty($payload['model_code'])) {
            $modelId = (int)Db::name('ai_model')->where('model_code', $payload['model_code'])->where('status', 1)->value('id');
        }
        if ($modelId <= 0) {
            $targetType = $taskType === 'video_gen' ? 'video_gen' : 'image_gen';
            $modelId = (int)Db::name('ai_model')->where('model_type', $targetType)->where('is_default', 1)->where('status', 1)->value('id');
        }
        if ($modelId <= 0) {
            throw new BizException('未找到可用的 AI 模型', 40401, 404);
        }

        $inputAssetIds = array_values(array_unique(array_filter(array_map('intval', (array)($payload['input_asset_ids'] ?? [])))));
        $maxAssets = $taskType === 'product_set' ? 10 : 4;
        if (count($inputAssetIds) > $maxAssets) {
            throw new BizException("当前模块单次最多引用 {$maxAssets} 张参考素材", 42231, 422);
        }

        $inputAssets = [];
        if (!empty($inputAssetIds)) {
            $inputAssets = Db::name('asset_file')
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $inputAssetIds)
                ->whereNull('deleted_at')
                ->select()
                ->toArray();
            if (count($inputAssets) !== count($inputAssetIds)) {
                throw new BizException('部分参考素材不存在或无权访问', 40330, 403);
            }
            // 在冻结积分前对全部参考图执行合规复检（违规图 100% 拦截且零扣费）
            $safetySvc = new ContentSafetyService();
            $storageSvc = new StorageService();
            foreach ($inputAssets as $inAsset) {
                if ((int)($inAsset['is_violation'] ?? 0) === 1) {
                    throw new BizException('所选参考图已被标记为违规素材，已拦截本次生成（未扣除任何积分）。', 42291, 422);
                }
                if (str_starts_with((string)($inAsset['mime_type'] ?? ''), 'image/') && !empty($inAsset['storage_key'])) {
                    $absInPath = $storageSvc->getAbsolutePath((string)$inAsset['storage_key']);
                    if (is_file($absInPath)) {
                        $safetySvc->assertSafeImage(
                            $tenantId,
                            $userId,
                            'task_input:' . $taskType,
                            $absInPath,
                            (string)($inAsset['original_name'] ?? '')
                        );
                    }
                }
            }
        }

        if ($professionalQuote !== null) {
            $byId = array_column($inputAssets, null, 'id');
            foreach ($inputAssets as $asset) {
                if ((int)$asset['status'] !== 1 || (int)$asset['is_violation'] !== 0 ||
                    !in_array($asset['mime_type'], ['image/png', 'image/jpeg', 'image/webp'], true)) {
                    throw new BizException('专业参考图已不可用，请重新选择', 40330, 403);
                }
            }
            $inputAssets = array_map(fn($id) => $byId[$id], $inputAssetIds);
        }
        $resolution = (string)($payload['resolution'] ?? ($taskType === 'video_gen' ? '720p' : '1K'));
        $aspectRatio = (string)($payload['aspect_ratio'] ?? '1:1');
        $duration = (int)($payload['duration'] ?? 5);
        $subtasksSpec = $this->buildSubtasksSpec($taskType, $prompt, $payload, $resolution, $aspectRatio);
        $totalCount = count($subtasksSpec);

        // P1-007: 服务端严格精确算价（缺失价格配置直接抛出 42280 拒单）
        $creditService = new CreditService();
        $estimate = $creditService->estimate($modelId, $taskType, $resolution, $totalCount, $duration);
        if ($professionalQuote !== null && (
            $estimate['price_version'] !== $professionalQuote['price_version'] ||
            (int)$estimate['total_credits'] !== (int)$professionalQuote['total_credits']
        )) {
            throw new BizException('积分价格已变化，请重新规划确认', 40991, 409);
        }
        $modelCenter = new ModelCenterService();
        $runtimeModel = $modelCenter->resolveModelRuntimeConfig($modelId);
        if ($professionalQuote !== null && (!in_array($runtimeModel['adapter_class'], ['seedream', 'verification_sandbox'], true)
            || (bool)$runtimeModel['is_sandbox'] !== $professionalQuote['is_sandbox'])) {
            throw new BizException('模型能力已变化，请重新规划确认', 40991, 409);
        }

        $taskNo = IdGenerator::generate('TSK');
        $billingBatchId = IdGenerator::generate('BAT');
        $outboxEventId = IdGenerator::generate('EVT');
        $priority = max(1, min(10, (int)($payload['priority'] ?? 5)));
        $title = mb_substr((string)($payload['title'] ?? $this->defaultTaskTitle($taskType, $prompt)), 0, 250);

        $created = Db::transaction(function () use (
            $tenantId,
            $userId,
            $taskType,
            $taskNo,
            $billingBatchId,
            $outboxEventId,
            $idempotencyKey,
            $title,
            $modelId,
            $estimate,
            $runtimeModel,
            $prompt,
            $inputAssets,
            $payload,
            $priority,
            $subtasksSpec,
            $totalCount,
            $creditService,
            $professionalQuote
        ) {
            if ($professionalQuote !== null) {
                // Serialize double-click/network-retry admissions even in test deployments.
                Db::name('sys_tenant')->where('id', $tenantId)->lock(true)->find();
                $duplicate = Db::name('ai_generation_task')->where('tenant_id', $tenantId)
                    ->where('idempotency_key', $idempotencyKey)->whereNull('deleted_at')->lock(true)->find();
                if ($duplicate) {
                    $old = json_decode((string)$duplicate['params_json'], true) ?: [];
                    if (($old['visual_pro']['fingerprint'] ?? '') !== $payload['visual_pro']['fingerprint']) {
                        throw new BizException('幂等键已用于另一份生产方案', 40990, 409);
                    }
                    return ['duplicate_task_no' => $duplicate['task_no']];
                }
            }
            $this->assertTenantCapacity($tenantId, $modelId);
            $tenantQuota = Db::name('sys_tenant')->where('id', $tenantId)->field('storage_used_bytes,storage_quota_bytes')->find();
            if ($tenantQuota && (int)$tenantQuota['storage_quota_bytes'] > 0 && (int)$tenantQuota['storage_used_bytes'] >= (int)$tenantQuota['storage_quota_bytes']) {
                throw new BizException('存储空间已满，请先清理素材或升级套餐', 40320, 403);
            }
            // 1. P1-015: 按独立 billing_batch_id 事务内冻结积分
            $creditService->freezeForBatch($tenantId, $userId, $taskNo, $billingBatchId, (int)$estimate['total_credits'], $idempotencyKey);

            $now = date('Y-m-d H:i:s');
            $cleanParams = $payload;
            unset($cleanParams['api_key'], $cleanParams['detail_master']);
            // 从 system_config 透传 AIGC 合规元数据与可见角标开关至 AI Worker
            $aigcCfg = Db::name('system_config')
                ->whereIn('config_key', ['aigc_metadata_enabled', 'aigc_visible_watermark'])
                ->column('config_value', 'config_key');
            $cleanParams['aigc_metadata_enabled'] = !in_array(strtolower((string)($aigcCfg['aigc_metadata_enabled'] ?? '1')), ['0', 'false', 'off'], true);
            $cleanParams['aigc_visible_watermark'] = in_array(strtolower((string)($aigcCfg['aigc_visible_watermark'] ?? '0')), ['1', 'true', 'yes', 'on'], true);

            $assetsSnapshot = array_map(fn($a) => [
                'id'          => (int)$a['id'],
                'file_no'     => $a['file_no'],
                'name'        => $a['original_name'],
                'storage_key' => $a['storage_key'],
                'category'    => $a['category'],
            ], $inputAssets);

            // 2. 创建主任务（保存价格快照与当前计费批次）
            $taskId = (int)Db::name('ai_generation_task')->insertGetId([
                'task_no'                  => $taskNo,
                'idempotency_key'          => $idempotencyKey,
                'tenant_id'                => $tenantId,
                'user_id'                  => $userId,
                'task_type'                => $taskType,
                'title'                    => $title,
                'model_id'                 => $modelId,
                'model_code'               => $estimate['model_code'],
                'prompt'                   => $prompt,
                'input_assets_json'        => json_encode($assetsSnapshot, JSON_UNESCAPED_UNICODE),
                'params_json'              => json_encode($cleanParams, JSON_UNESCAPED_UNICODE),
                'price_snapshot_json'      => json_encode($estimate['price_snapshot'], JSON_UNESCAPED_UNICODE),
                'price_version'            => $estimate['price_version'],
                'current_billing_batch_id' => $billingBatchId,
                'priority'                 => $priority,
                'total_count'              => $totalCount,
                'completed_count'          => 0,
                'failed_count'             => 0,
                'progress'                 => 0,
                'estimated_credits'        => (int)$estimate['total_credits'],
                'actual_credits'           => 0,
                'refunded_credits'         => 0,
                'estimated_model_cost'     => (float)$estimate['estimated_model_cost'],
                'actual_model_cost'        => 0.0,
                'cost_is_estimated'        => 1,
                'status'                   => 'queued',
                'is_sandbox_output'        => $runtimeModel['is_sandbox'] ? 1 : 0,
                'created_at'               => $now,
                'updated_at'               => $now,
            ]);

            // 3. 创建子任务（关联首轮 billing_batch_id）
            $subRows = [];
            foreach ($subtasksSpec as $idx => $spec) {
                $subNo = IdGenerator::generate('SUB');
                $subId = (int)Db::name('ai_generation_subtask')->insertGetId([
                    'task_id'          => $taskId,
                    'task_no'          => $taskNo,
                    'subtask_no'       => $subNo,
                    'tenant_id'        => $tenantId,
                    'seq_index'        => $idx,
                    'slot_type'        => $spec['slot_type'],
                    'slot_label'       => $spec['slot_label'],
                    'sku_code'         => $spec['sku_code'] ?? null,
                    'prompt'           => $spec['prompt'],
                    'params_json'      => json_encode($spec['params'], JSON_UNESCAPED_UNICODE),
                    'unit_credits'     => (int)$estimate['subtask_credits'],
                    'billing_batch_id' => $billingBatchId,
                    'retry_count'      => 0,
                    'status'           => 'queued',
                    'created_at'       => $now,
                    'updated_at'       => $now,
                ]);
                $subRows[] = [
                    'subtask_id'   => $subId,
                    'subtask_no'   => $subNo,
                    'seq_index'    => $idx,
                    'slot_type'    => $spec['slot_type'],
                    'slot_label'   => $spec['slot_label'],
                    'sku_code'     => $spec['sku_code'] ?? null,
                    'prompt'       => $spec['prompt'],
                    'params'       => $spec['params'],
                    'unit_credits' => (int)$estimate['subtask_credits'],
                ];
            }

            // 4. 写入 Outbox 可靠投递表（与任务创建和冻结积分在同一 ACID 事务内！）
            $outboxPayload = [
                'task_id'       => $taskId,
                'task_no'       => $taskNo,
                'tenant_id'     => $tenantId,
                'user_id'       => $userId,
                'task_type'     => $taskType,
                'priority'      => $priority,
                'params'        => $cleanParams,
                'input_assets'  => $assetsSnapshot,
                'model_runtime' => $runtimeModel,
                'subtasks'      => $subRows,
                'callback_url'  => EnvLoader::get('BACKEND_CALLBACK_URL', 'http://127.0.0.1:8000/api/v1/internal/worker/callback'),
                'enqueued_at'   => time(),
            ];
            Db::name('task_outbox')->insert([
                'event_id'      => $outboxEventId,
                'tenant_id'     => $tenantId,
                'task_id'       => $taskId,
                'task_no'       => $taskNo,
                'event_type'    => 'task.dispatch',
                'payload'       => json_encode($outboxPayload, JSON_UNESCAPED_UNICODE),
                'status'        => 'pending',
                'retry_count'   => 0,
                'max_retries'   => 5,
                'next_retry_at' => $now,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);

            Db::name('task_queue_record')->insert([
                'task_id'      => $taskId,
                'task_no'      => $taskNo,
                'tenant_id'    => $tenantId,
                'queue_name'   => RedisClient::prefix() . 'priority',
                'priority'     => $priority,
                'status'       => 'queued',
                'enqueued_at'  => $now,
                'attempts'     => 0,
                'max_attempts' => (int)EnvLoader::get('WORKER_MAX_RETRIES', '3'),
            ]);

            $this->recordStateAudit($tenantId, $taskId, $taskNo, null, 'pending', 'queued', $userId, 'user', "创建任务并冻结 {$estimate['total_credits']} 积分", $outboxEventId);

            return ['task_id' => $taskId, 'event_id' => $outboxEventId];
        });

        if (isset($created['duplicate_task_no'])) {
            return ['duplicated' => true, 'task' => $this->getTaskDetail($tenantId, $created['duplicate_task_no'])];
        }
        // 5. 立即尝试投递 Outbox 事件至 Redis（若 Redis 暂时不可用，事件保留 pending，由 Dispatcher 指数退避自动重投！）
        // Batch admission owns the outer transaction: never publish uncommitted data.
        if (!$deferDispatch) $this->dispatchOutboxEvent($created['event_id']);

        $response = [
            'duplicated' => false,
            'task'       => $this->getTaskDetail($tenantId, $taskNo, false),
        ];
        if ($deferDispatch) $response['outbox_event_id'] = $created['event_id'];
        return $response;
    }

    /**
     * P1-001: 投递单条 Outbox 事件到 Redis（失败自动指数退避重试，超过上限进入 dead_letter）
     */
    public function dispatchOutboxEvent(string $eventId): bool
    {
        $row = Db::name('task_outbox')->where('event_id', $eventId)->find();
        if (!$row || $row['status'] === 'dispatched') {
            return true;
        }
        $now = date('Y-m-d H:i:s');
        try {
            $payload = json_decode((string)$row['payload'], true);
            if (!is_array($payload)) {
                throw new \RuntimeException('Outbox payload JSON invalid');
            }
            $taskNo = (string)$row['task_no'];
            $priority = (int)($payload['priority'] ?? 5);
            $prefix = RedisClient::prefix();
            $redis = RedisClient::instance();
            $score = ($priority * 10000000000) + time();
            $redis->hset("{$prefix}payloads", $taskNo, (string)$row['payload']);
            $redis->zadd("{$prefix}priority", [$taskNo => $score]);
            $redis->lpush("{$prefix}wakeup", [$taskNo]);

            Db::name('task_outbox')->where('id', $row['id'])->update([
                'status'        => 'dispatched',
                'dispatched_at' => $now,
                'last_error'    => null,
                'updated_at'    => $now,
            ]);
            return true;
        } catch (Throwable $e) {
            $retry = (int)$row['retry_count'] + 1;
            $max = (int)$row['max_retries'];
            $backoff = min(300, (int)pow(2, $retry));
            $newStatus = $retry >= $max ? 'dead_letter' : 'pending';
            Db::name('task_outbox')->where('id', $row['id'])->update([
                'status'        => $newStatus,
                'retry_count'   => $retry,
                'next_retry_at' => date('Y-m-d H:i:s', time() + $backoff),
                'last_error'    => mb_substr($e->getMessage(), 0, 500),
                'updated_at'    => $now,
            ]);
            return false;
        }
    }

    /**
     * P1-001: Dispatcher 批量扫描待投递 Outbox 事件并重试
     */
    public function processPendingOutbox(int $limit = 50): array
    {
        $rows = Db::name('task_outbox')
            ->where('status', 'pending')
            ->where('next_retry_at', '<=', date('Y-m-d H:i:s'))
            ->order('id', 'asc')
            ->limit($limit)
            ->select()
            ->toArray();

        $dispatched = 0;
        $failed = 0;
        foreach ($rows as $r) {
            if ($this->dispatchOutboxEvent((string)$r['event_id'])) {
                $dispatched++;
            } else {
                $failed++;
            }
        }
        return ['scanned' => count($rows), 'dispatched' => $dispatched, 'failed' => $failed];
    }

    /**
     * P1-001: 管理员人工恢复 dead_letter Outbox 事件
     */
    public function recoverOutboxEvent(int $outboxId): array
    {
        $row = Db::name('task_outbox')->where('id', $outboxId)->find();
        if (!$row) {
            throw new BizException('Outbox 事件不存在', 40491, 404);
        }
        Db::name('task_outbox')->where('id', $outboxId)->update([
            'status'        => 'pending',
            'retry_count'   => 0,
            'next_retry_at' => date('Y-m-d H:i:s'),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);
        $ok = $this->dispatchOutboxEvent((string)$row['event_id']);
        return ['event_id' => $row['event_id'], 'dispatched' => $ok];
    }

    /**
     * P1-003 & P1-004: 已通过内部 HMAC 验签的 Worker 回调处理器（严格按 event_id 去重 + 状态机校验）
     */
    public function handleVerifiedWorkerCallback(string $rawBody): array
    {
        $data = json_decode($rawBody, true);
        if (!is_array($data) || empty($data['task_no']) || empty($data['event'])) {
            throw new BizException('回调数据格式无效', 42290, 422);
        }

        $taskNo = (string)$data['task_no'];
        $event = (string)$data['event'];
        $workerId = (string)($data['worker_id'] ?? 'worker');
        $subtaskNo = isset($data['subtask_no']) ? (string)$data['subtask_no'] : null;
        $eventId = (string)($data['event_id'] ?? ($event . ':' . $taskNo . ':' . ($subtaskNo ?: 'all')));

        $now = date('Y-m-d H:i:s');
        $shouldPublish = false;
        $publishTenantId = 0;

        // P0-005: 回调幂等事件记录、子任务状态更新、资产落库与进度结算必须在同一数据库事务内原子提交，
        // 避免中途异常导致 event_id 已写入而子任务未落库/未结算的半提交状态。
        $result = Db::transaction(function () use (
            $data,
            $rawBody,
            $taskNo,
            $event,
            $workerId,
            $subtaskNo,
            $eventId,
            $now,
            &$shouldPublish,
            &$publishTenantId
        ) {
            if (Db::name('task_callback_event')->where('event_id', $eventId)->lock(true)->find()) {
                return ['handled' => true, 'duplicated' => true, 'event_id' => $eventId];
            }

            $task = Db::name('ai_generation_task')->where('task_no', $taskNo)->lock(true)->find();
            if (!$task) {
                throw new BizException("任务 {$taskNo} 不存在", 40490, 404);
            }
            $publishTenantId = (int)$task['tenant_id'];

            Db::name('task_callback_event')->insert([
                'event_id'     => $eventId,
                'task_no'      => $taskNo,
                'subtask_no'   => $subtaskNo,
                'event_type'   => $event,
                'worker_id'    => $workerId,
                'payload_hash' => hash('sha256', $rawBody),
                'processed_at' => $now,
            ]);

            if ($event === 'task_started') {
                if ($task['status'] === 'queued') {
                    $this->transitionTaskStatus($task, 'processing', null, 'worker', "Worker {$workerId} 开始执行", $eventId);
                    Db::name('ai_generation_task')->where('id', $task['id'])->update([
                        'started_at' => $task['started_at'] ?: $now,
                        'updated_at' => $now,
                    ]);
                    Db::name('task_queue_record')->where('task_no', $taskNo)->update([
                        'status'          => 'leased',
                        'worker_id'       => $workerId,
                        'leased_at'       => $now,
                        'lease_expire_at' => date('Y-m-d H:i:s', time() + 120),
                        'attempts'        => Db::raw('attempts + 1'),
                    ]);
                    $shouldPublish = true;
                }
                return ['handled' => true, 'event' => $event, 'event_id' => $eventId];
            }

            if ($event === 'subtask_succeeded') {
                $subtask = Db::name('ai_generation_subtask')->where('subtask_no', (string)$subtaskNo)->lock(true)->find();
                if (!$subtask) {
                    return ['handled' => false, 'reason' => 'subtask_not_found'];
                }
                if (in_array($subtask['status'], ['succeeded'], true)) {
                    return ['handled' => true, 'duplicated' => true];
                }

                $storage = new StorageService();
                $res = (array)($data['result'] ?? []);
                // 生成结果二次图片安全审核（违规产出拦截并自动退还该子任务冻结积分，不入库、不交付）
                $resMime = (string)($res['mime_type'] ?? ($task['task_type'] === 'video_gen' ? 'video/mp4' : 'image/png'));
                if (!empty($res['storage_key']) && str_starts_with($resMime, 'image/')) {
                    $absGenerated = $storage->getAbsolutePath((string)$res['storage_key']);
                    if (is_file($absGenerated)) {
                        try {
                            (new ContentSafetyService())->assertSafeImage(
                                (int)$task['tenant_id'],
                                (int)$task['user_id'],
                                'task_output:' . $task['task_type'],
                                $absGenerated,
                                (string)($res['original_name'] ?? basename($absGenerated))
                            );
                        } catch (BizException $safetyEx) {
                            foreach (['storage_key', 'preview_key', 'thumbnail_key'] as $k) {
                                if (!empty($res[$k])) {
                                    $p = $storage->getAbsolutePath((string)$res[$k]);
                                    if (is_file($p)) {
                                        @unlink($p);
                                    }
                                }
                            }
                            Db::name('ai_generation_subtask')->where('id', $subtask['id'])->update([
                                'status'        => 'failed',
                                'error_code'    => 'IMAGE_SAFETY_BLOCKED',
                                'error_message' => $safetyEx->getMessage(),
                                'finished_at'   => $now,
                                'updated_at'    => $now,
                            ]);
                            $this->recordStateAudit((int)$task['tenant_id'], (int)$task['id'], $taskNo, (int)$subtask['id'], $subtask['status'], 'failed', null, 'safety_guard', $safetyEx->getMessage(), $eventId);
                            $this->logModelCall($task, $data, false);
                            $this->recalculateTaskProgress((int)$task['id'], $eventId);
                            $shouldPublish = true;
                            return ['handled' => true, 'event' => 'subtask_safety_blocked', 'event_id' => $eventId];
                        }
                    }
                }

                $categoryMap = [
                    'image_gen'   => 'generated',
                    'product_set' => 'generated',
                    'detail_page' => 'detail_page',
                    'sku_batch'   => 'sku',
                    'replicate'   => 'generated',
                    'video_gen'   => 'video',
                ];
                $assetCategory = $categoryMap[$task['task_type']] ?? 'generated';
                $asset = null;
                $storageKey = trim((string)($res['storage_key'] ?? ''));
                $hasValidStorageFile = false;
                if ($storageKey !== '') {
                    $absPath = $storage->getAbsolutePath($storageKey);
                    if (is_file($absPath) && (int)@filesize($absPath) > 0) {
                        $hasValidStorageFile = true;
                        $defaultExt = $task['task_type'] === 'video_gen' ? '.mp4' : '.png';
                        $asset = $storage->registerGeneratedFile(
                            (int)$task['tenant_id'],
                            (int)$task['user_id'],
                            $storageKey,
                            (string)($res['original_name'] ?? ($subtask['slot_label'] . $defaultExt)),
                            $assetCategory,
                            $taskNo,
                            $res['preview_key'] ?? null,
                            $res['thumbnail_key'] ?? null,
                            (int)($res['width'] ?? 0),
                            (int)($res['height'] ?? 0),
                            (string)($res['mime_type'] ?? ($task['task_type'] === 'video_gen' ? 'video/mp4' : 'image/png'))
                        );
                    }
                }

                $resolvedFileUrl = trim((string)($asset ? ($asset['file_url'] ?? '') : ($res['file_url'] ?? '')));
                if (($storageKey !== '' && !$hasValidStorageFile) || $resolvedFileUrl === '') {
                    $errCode = 'EMPTY_RESULT_FILE';
                    $errMsg = '生成结果文件缺失或为空，系统已自动退还积分';
                    Db::name('ai_generation_subtask')->where('id', $subtask['id'])->update([
                        'status'        => 'failed',
                        'error_code'    => $errCode,
                        'error_message' => $errMsg,
                        'finished_at'   => $now,
                        'updated_at'    => $now,
                    ]);
                    $this->recordStateAudit((int)$task['tenant_id'], (int)$task['id'], $taskNo, (int)$subtask['id'], $subtask['status'], 'failed', null, 'worker', "[{$errCode}] {$errMsg}", $eventId);
                    $this->logModelCall($task, $data, false);
                    $this->recalculateTaskProgress((int)$task['id'], $eventId);
                    $shouldPublish = true;
                    return ['handled' => true, 'event' => 'subtask_failed', 'event_id' => $eventId];
                }

                Db::name('ai_generation_subtask')->where('id', $subtask['id'])->update([
                    'status'      => 'succeeded',
                    'finished_at' => $now,
                    'updated_at'  => $now,
                ]);
                $this->recordStateAudit((int)$task['tenant_id'], (int)$task['id'], $taskNo, (int)$subtask['id'], $subtask['status'], 'succeeded', null, 'worker', '子任务执行成功', $eventId);

                Db::name('ai_generation_result')->insert([
                    'task_id'           => (int)$task['id'],
                    'subtask_id'        => (int)$subtask['id'],
                    'tenant_id'         => (int)$task['tenant_id'],
                    'user_id'           => (int)$task['user_id'],
                    'asset_file_id'     => $asset ? (int)$asset['id'] : null,
                    'result_type'       => $task['task_type'] === 'video_gen' ? 'video' : 'image',
                    'slot_type'         => $subtask['slot_type'],
                    'slot_label'        => $subtask['slot_label'],
                    'sku_code'          => $subtask['sku_code'],
                    'file_url'          => $asset ? $asset['file_url'] : ($res['file_url'] ?? null),
                    'preview_url'       => $asset ? $asset['preview_url'] : ($res['preview_url'] ?? null),
                    'thumbnail_url'     => $asset ? $asset['thumbnail_url'] : ($res['thumbnail_url'] ?? null),
                    'width'             => $asset ? $asset['width'] : ($res['width'] ?? null),
                    'height'            => $asset ? $asset['height'] : ($res['height'] ?? null),
                    'mime_type'         => $asset ? $asset['mime_type'] : ($res['mime_type'] ?? 'image/png'),
                    'file_size'         => $asset ? (int)$asset['file_size'] : (int)($res['file_size'] ?? 0),
                    'is_sandbox_output' => !empty($res['is_sandbox']) ? 1 : (int)$task['is_sandbox_output'],
                    'metadata_json'     => json_encode($res['metadata'] ?? [], JSON_UNESCAPED_UNICODE),
                    'created_at'        => $now,
                ]);

                $this->logModelCall($task, $data, true);
                $this->recalculateTaskProgress((int)$task['id'], $eventId);
                $shouldPublish = true;
                return ['handled' => true, 'event' => $event, 'event_id' => $eventId];
            }

            if ($event === 'subtask_failed') {
                $subtask = Db::name('ai_generation_subtask')->where('subtask_no', (string)$subtaskNo)->lock(true)->find();
                if (!$subtask || $subtask['status'] === 'failed') {
                    return ['handled' => true, 'duplicated' => true];
                }
                $errCode = (string)($data['error_code'] ?? 'GENERATION_FAILED');
                $errMsg = (string)($data['error_message'] ?? '模型执行失败');
                Db::name('ai_generation_subtask')->where('id', $subtask['id'])->update([
                    'status'        => 'failed',
                    'error_code'    => $errCode,
                    'error_message' => $errMsg,
                    'retry_count'   => (int)($data['retry_count'] ?? $subtask['retry_count']),
                    'finished_at'   => $now,
                    'updated_at'    => $now,
                ]);
                $this->recordStateAudit((int)$task['tenant_id'], (int)$task['id'], $taskNo, (int)$subtask['id'], $subtask['status'], 'failed', null, 'worker', "[{$errCode}] {$errMsg}", $eventId);
                $this->logModelCall($task, $data, false);
                $this->recalculateTaskProgress((int)$task['id'], $eventId);
                $shouldPublish = true;
                return ['handled' => true, 'event' => $event, 'event_id' => $eventId];
            }

            if ($event === 'task_finished') {
                $this->recalculateTaskProgress((int)$task['id'], $eventId, true);
                $shouldPublish = true;
                return ['handled' => true, 'event' => $event, 'event_id' => $eventId];
            }

            return ['handled' => false, 'reason' => 'unknown_event'];
        });

        if ($shouldPublish && $publishTenantId > 0) {
            try {
                $this->maybeSynthesizeDetailPageMaster($taskNo, $publishTenantId);
            } catch (\Throwable $e) {
                error_log("[TIDE] detail master synthesis skipped for {$taskNo}: " . $e->getMessage());
            }
            $this->publishProgress($taskNo, $publishTenantId);
        }

        return $result;
    }

    public function recalculateTaskProgress(int $taskId, string $settlementKey, bool $forceFinalize = false): void
    {
        $task = Db::name('ai_generation_task')->where('id', $taskId)->find();
        if (!$task) {
            return;
        }
        // 已终态（succeeded/refunded）禁止再次改写
        if (in_array($task['status'], ['succeeded', 'refunded'], true)) {
            return;
        }

        $subtasks = Db::name('ai_generation_subtask')->where('task_id', $taskId)->select()->toArray();
        $total = count($subtasks);
        $succeeded = 0;
        $failed = 0;
        $cancelled = 0;
        $succeededCredits = 0;
        $firstError = null;
        $firstErrorCode = null;

        foreach ($subtasks as $s) {
            if ($s['status'] === 'succeeded') {
                $succeeded++;
                $succeededCredits += (int)$s['unit_credits'];
            } elseif ($s['status'] === 'failed') {
                $failed++;
                if ($firstError === null) {
                    $firstError = $s['error_message'];
                    $firstErrorCode = $s['error_code'];
                }
            } elseif ($s['status'] === 'cancelled') {
                $cancelled++;
            }
        }

        $done = $succeeded + $failed + $cancelled;
        $progress = $total > 0 ? (int)min(100, round(($done / $total) * 100)) : 100;
        $isTerminal = ($done >= $total) || $forceFinalize;
        $now = date('Y-m-d H:i:s');

        $newStatus = $task['status'];
        $validResultSubIds = [];
        if ($isTerminal) {
            $validRows = Db::name('ai_generation_result')
                ->alias('r')
                ->leftJoin('asset_file a', 'a.id = r.asset_file_id')
                ->where('r.task_id', $taskId)
                ->whereNotNull('r.file_url')
                ->where('r.file_url', '<>', '')
                ->field('r.subtask_id, r.asset_file_id, a.tenant_id AS asset_tenant_id, a.deleted_at AS asset_deleted_at')
                ->select()
                ->toArray();
            foreach ($validRows as $vr) {
                $aid = (int)($vr['asset_file_id'] ?? 0);
                if ($aid > 0) {
                    if ((int)($vr['asset_tenant_id'] ?? 0) !== (int)$task['tenant_id'] || !empty($vr['asset_deleted_at'])) {
                        continue;
                    }
                }
                $validResultSubIds[] = (int)$vr['subtask_id'];
            }
            $validResultSubIds = array_values(array_unique($validResultSubIds));
            $validResultCount = count($validResultSubIds);
            if (in_array($task['status'], ['cancelled', 'cancel_requested'], true)) {
                $newStatus = 'cancelled';
            } elseif ($validResultCount === 0 && ($succeeded > 0 || $total === 0)) {
                // BETA-P1-01: 绝不允许 0 有效产出伪装为成功并扣费
                $newStatus = 'failed';
                $firstErrorCode = $firstErrorCode ?? 'EMPTY_GENERATION_RESULT';
                $firstError = $firstError ?? '本次生成未产出可用文件，积分已自动退回';
            } elseif ($succeeded === $total && $total > 0 && $validResultCount >= $total) {
                $newStatus = 'succeeded';
            } elseif ($validResultCount > 0 && ($failed > 0 || $cancelled > 0 || $validResultCount < $total)) {
                $newStatus = 'partial_success';
            } else {
                $newStatus = 'failed';
            }
        } elseif ($task['status'] === 'queued') {
            $newStatus = 'processing';
        }

        if ($newStatus !== $task['status']) {
            $this->transitionTaskStatus($task, $newStatus, null, 'system', '子任务进度汇总', $settlementKey);
        }

        $update = [
            'completed_count' => $succeeded,
            'failed_count'    => $failed,
            'progress'        => $isTerminal ? 100 : $progress,
            'updated_at'      => $now,
        ];
        if ($firstError !== null) {
            $update['error_code'] = $firstErrorCode;
            $update['error_message'] = $firstError;
        }

        if ($isTerminal) {
            $creditService = new CreditService();
            $currentBatchId = (string)($task['current_billing_batch_id'] ?? '');
            // P1-015: 仅统计本轮计费批次中新增成功且尚未结算过的子任务（已成功历史子任务绝不重复扣费）
            $batchNewlySucceededCredits = 0;
            $newlyBilledSubIds = [];
            $validSubIdMap = array_flip($validResultSubIds);
            foreach ($subtasks as $s) {
                if ($s['status'] === 'succeeded' && empty($s['billed_in_batch_id']) && isset($validSubIdMap[(int)$s['id']])) {
                    $batchNewlySucceededCredits += (int)$s['unit_credits'];
                    $newlyBilledSubIds[] = (int)$s['id'];
                }
            }

            $refundReason = match ($newStatus) {
                'failed'          => "批次 {$currentBatchId} 执行失败，全额退还本轮冻结积分",
                'partial_success' => "批次 {$currentBatchId} 部分失败（累计成功 {$succeeded}/{$total}），退还本轮失败子任务积分",
                'cancelled'       => "任务已取消（累计完成 {$succeeded}/{$total}），退还本轮未执行子任务积分",
                default           => '',
            };
            $settlement = $currentBatchId !== ''
                ? $creditService->settleBatch($currentBatchId, $batchNewlySucceededCredits, $refundReason, $settlementKey)
                : $creditService->settleTask($task['task_no'], $batchNewlySucceededCredits, $refundReason, $settlementKey);

            if (!$settlement['already_settled'] && !empty($newlyBilledSubIds)) {
                Db::name('ai_generation_subtask')->whereIn('id', $newlyBilledSubIds)->update([
                    'billed_in_batch_id' => $currentBatchId ?: $task['task_no'],
                ]);
            }

            // 汇总全轮次已结算实扣与已退款总额
            $totalSettled = (int)Db::name('credit_freeze')->where('task_no', $task['task_no'])->sum('settled_amount');
            $totalRefunded = (int)Db::name('credit_freeze')->where('task_no', $task['task_no'])->sum('released_amount');
            $actualCost = (float)Db::name('ai_model_call_log')->where('task_no', $task['task_no'])->sum('estimated_cost');
            $update['actual_credits'] = $totalSettled;
            $update['refunded_credits'] = $totalRefunded;
            $update['actual_model_cost'] = round($actualCost, 4);
            $update['finished_at'] = $task['finished_at'] ?: $now;

            Db::name('task_queue_record')->where('task_no', $task['task_no'])->update([
                'status'      => in_array($newStatus, ['succeeded', 'partial_success'], true) ? 'completed' : ($newStatus === 'cancelled' ? 'cancelled' : 'failed'),
                'finished_at' => $now,
                'last_error'  => $firstError,
            ]);

            if (!$settlement['already_settled'] && (int)($task['user_id'] ?? 0) > 0) {
                $isVideo = ($task['task_type'] ?? '') === 'video_gen';
                $label = $isVideo ? 'AI 视频任务' : 'AI 图片任务';
                if ($newStatus === 'succeeded') {
                    NoticeService::sendToUser(
                        (int)$task['tenant_id'],
                        (int)$task['user_id'],
                        "{$label}已完成",
                        "任务 {$task['task_no']} 已全部生成完成（成功 {$succeeded}/{$total}，实扣 {$totalSettled} 积分），可前往任务中心或素材库查看下载。",
                        'task'
                    );
                } elseif ($newStatus === 'partial_success') {
                    NoticeService::sendToUser(
                        (int)$task['tenant_id'],
                        (int)$task['user_id'],
                        "{$label}部分完成",
                        "任务 {$task['task_no']} 成功 {$succeeded}/{$total}，失败部分已自动退还 {$totalRefunded} 积分，可前往任务中心一键重试失败项。",
                        'task'
                    );
                } elseif ($newStatus === 'failed') {
                    NoticeService::sendToUser(
                        (int)$task['tenant_id'],
                        (int)$task['user_id'],
                        "{$label}生成失败",
                        "任务 {$task['task_no']} 执行失败，已全额退还 {$totalRefunded} 积分。",
                        'task'
                    );
                }
            }

            if (!$settlement['already_settled']) {
                $this->recordDailyStats($task, count($newlyBilledSubIds), $settlement['actual_credits'], $actualCost);
            }
        }

        Db::name('ai_generation_task')->where('id', $taskId)->update($update);
    }

    /**
     * P1-005: 取消任务竞态处理
     * - queued: 直接取消并立即全额退款
     * - processing: 置为 cancel_requested + 写入 Redis 取消信号 + 仅取消未执行子任务；若无运行中子任务则立即结算
     */
    public function cancelTask(int $tenantId, string $taskNo, bool $isAdmin = false, ?int $operatorId = null): array
    {
        $query = Db::name('ai_generation_task')->where('task_no', $taskNo)->whereNull('deleted_at');
        if (!$isAdmin) {
            $query->where('tenant_id', $tenantId);
        }
        $task = $query->find();
        if (!$task) {
            throw new BizException('任务不存在或无权操作', 40410, 404);
        }
        if (in_array($task['status'], ['succeeded', 'failed', 'cancelled', 'refunded'], true)) {
            throw new BizException('当前任务已终态，无法取消', 40922, 409);
        }

        $prefix = RedisClient::prefix();
        try {
            $redis = RedisClient::instance();
            $redis->setex("{$prefix}cancel:{$taskNo}", 3600, '1');
            $redis->zrem("{$prefix}priority", $taskNo);
        } catch (Throwable) {
        }

        $now = date('Y-m-d H:i:s');
        $source = $isAdmin ? 'admin' : 'user';
        $cancelEventId = IdGenerator::generate('CNL');

        if ($task['status'] === 'queued') {
            $this->transitionTaskStatus($task, 'cancelled', $operatorId, $source, '排队中任务直接取消', $cancelEventId);
            Db::name('ai_generation_subtask')
                ->where('task_id', $task['id'])
                ->where('status', 'queued')
                ->update(['status' => 'cancelled', 'finished_at' => $now, 'updated_at' => $now]);
            $this->recalculateTaskProgress((int)$task['id'], "cancel:{$taskNo}", true);
        } else {
            // processing -> cancel_requested（保留已成功子任务，取消尚未执行的 queued 子任务）
            if ($task['status'] === 'processing') {
                $this->transitionTaskStatus($task, 'cancel_requested', $operatorId, $source, '运行中任务请求取消，等待 Worker 确认', $cancelEventId);
            }
            Db::name('ai_generation_subtask')
                ->where('task_id', $task['id'])
                ->where('status', 'queued')
                ->update(['status' => 'cancelled', 'finished_at' => $now, 'updated_at' => $now]);

            // 若当前已无 processing 子任务，则立即完成取消结算
            $runningSub = (int)Db::name('ai_generation_subtask')
                ->where('task_id', $task['id'])
                ->where('status', 'processing')
                ->count();
            if ($runningSub === 0) {
                $this->recalculateTaskProgress((int)$task['id'], "cancel:{$taskNo}", true);
            }
        }

        $this->publishProgress($taskNo, (int)$task['tenant_id']);
        return $this->getTaskDetail((int)$task['tenant_id'], $taskNo, $isAdmin);
    }

    public function retryTask(int $tenantId, int $userId, string $taskNo, bool $isAdmin = false): array
    {
        $query = Db::name('ai_generation_task')->where('task_no', $taskNo)->whereNull('deleted_at');
        if (!$isAdmin) {
            $query->where('tenant_id', $tenantId);
        }
        $task = $query->find();
        if (!$task) {
            throw new BizException('任务不存在或无权操作', 40410, 404);
        }
        if (!in_array($task['status'], ['failed', 'partial_success'], true)) {
            throw new BizException('仅失败或部分成功的任务支持重试', 40920, 409);
        }

        $failedSubtasks = Db::name('ai_generation_subtask')
            ->where('task_id', $task['id'])
            ->where('status', 'failed')
            ->select()
            ->toArray();

        if (empty($failedSubtasks)) {
            throw new BizException('当前任务没有可重试的失败子任务', 40921, 409);
        }

        $retryCredits = 0;
        foreach ($failedSubtasks as $fs) {
            $retryCredits += (int)$fs['unit_credits'];
        }

        $now = date('Y-m-d H:i:s');
        $retryBatchId = IdGenerator::generate('BAT');
        $outboxEventId = IdGenerator::generate('EVT');
        $runtimeModel = (new ModelCenterService())->resolveModelRuntimeConfig((int)$task['model_id']);
        $creditService = new CreditService();

        Db::transaction(function () use ($task, $userId, $failedSubtasks, $retryCredits, $retryBatchId, $now, $outboxEventId, $runtimeModel, $isAdmin, $creditService) {
            $this->assertTenantCapacity((int)$task['tenant_id'], (int)$task['model_id']);
            $lockedTask = Db::name('ai_generation_task')->where('id', $task['id'])->lock(true)->find();
            if (!$lockedTask || $lockedTask['current_billing_batch_id'] !== $task['current_billing_batch_id']
                || !in_array($lockedTask['status'], ['failed', 'partial_success'], true)) {
                throw new BizException('任务状态已变化，禁止重复重试', 40921, 409);
            }
            if (\app\common\SecurityConfig::isProduction()) {
                $params = json_decode((string)$task['params_json'], true) ?: [];
                $quote = $creditService->estimate((int)$task['model_id'], $task['task_type'],
                    (string)($params['resolution'] ?? '1K'), count($failedSubtasks), (int)($params['duration'] ?? 5));
                if ((int)$quote['total_credits'] !== $retryCredits) {
                    throw new BizException('成本报价已变化，请按最新价格重新生成失败素材', 40924, 409);
                }
            }
            // P1-015: 为本轮重试生成全新的 billing_batch_id 与独立冻结记录，严禁覆盖首轮冻结/退款历史
            if ($retryCredits > 0) {
                $creditService->freezeForBatch(
                    (int)$task['tenant_id'],
                    $userId,
                    (string)$task['task_no'],
                    $retryBatchId,
                    $retryCredits,
                    "retry:{$retryBatchId}"
                );
            }

            $retrySubPayload = [];
            foreach ($failedSubtasks as $fs) {
                Db::name('ai_generation_subtask')->where('id', $fs['id'])->update([
                    'status'           => 'queued',
                    'billing_batch_id' => $retryBatchId,
                    'error_code'       => null,
                    'error_message'    => null,
                    'retry_count'      => (int)$fs['retry_count'] + 1,
                    'updated_at'       => $now,
                ]);
                $retrySubPayload[] = [
                    'subtask_id'   => (int)$fs['id'],
                    'subtask_no'   => $fs['subtask_no'],
                    'seq_index'    => (int)$fs['seq_index'],
                    'slot_type'    => $fs['slot_type'],
                    'slot_label'   => $fs['slot_label'],
                    'sku_code'     => $fs['sku_code'],
                    'prompt'       => $fs['prompt'],
                    'params'       => json_decode((string)($fs['params_json'] ?? '{}'), true) ?: [],
                    'unit_credits' => (int)$fs['unit_credits'],
                ];
            }

            $this->transitionTaskStatus($task, 'queued', $userId, $isAdmin ? 'admin' : 'user', "第N轮重试失败子任务 (批次 {$retryBatchId})", $outboxEventId);
            Db::name('ai_generation_task')->where('id', $task['id'])->update([
                'current_billing_batch_id' => $retryBatchId,
                'failed_count'             => 0,
                'error_code'               => null,
                'error_message'            => null,
                'finished_at'              => null,
                'updated_at'               => $now,
            ]);

            $outboxPayload = [
                'task_id'       => (int)$task['id'],
                'task_no'       => $task['task_no'],
                'tenant_id'     => (int)$task['tenant_id'],
                'user_id'       => (int)$task['user_id'],
                'task_type'     => $task['task_type'],
                'priority'      => (int)$task['priority'],
                'params'        => json_decode((string)$task['params_json'], true) ?: [],
                'input_assets'  => json_decode((string)($task['input_assets_json'] ?? '[]'), true) ?: [],
                'model_runtime' => $runtimeModel,
                'subtasks'      => $retrySubPayload,
                'callback_url'  => EnvLoader::get('BACKEND_CALLBACK_URL', 'http://127.0.0.1:8000/api/v1/internal/worker/callback'),
                'enqueued_at'   => time(),
            ];
            Db::name('task_outbox')->insert([
                'event_id'      => $outboxEventId,
                'tenant_id'     => (int)$task['tenant_id'],
                'task_id'       => (int)$task['id'],
                'task_no'       => $task['task_no'],
                'event_type'    => 'task.retry',
                'payload'       => json_encode($outboxPayload, JSON_UNESCAPED_UNICODE),
                'status'        => 'pending',
                'retry_count'   => 0,
                'max_retries'   => 5,
                'next_retry_at' => $now,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
        });

        $this->dispatchOutboxEvent($outboxEventId);
        return $this->getTaskDetail((int)$task['tenant_id'], $taskNo, $isAdmin);
    }

    /**
     * 第九阶段: 单张子任务重新生成（为单个槽位/SKU 创建独立新任务并走完整冻结与 Outbox 投递）
     */
    public function regenerateSubtask(int $tenantId, int $userId, string $taskNo, int $subtaskId, ?string $overridePrompt = null): array
    {
        $task = Db::name('ai_generation_task')
            ->where('task_no', $taskNo)
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->find();
        if (!$task) {
            throw new BizException('原任务不存在或无权访问', 40410, 404);
        }
        $taskParams = json_decode((string)($task['params_json'] ?? '{}'), true) ?: [];
        if (isset($taskParams['visual_pro'])) {
            throw new BizException('专业版单张重做请在生产工作台选择对应分镜重新确认方案', 42293, 422);
        }
        $sub = Db::name('ai_generation_subtask')
            ->where('id', $subtaskId)
            ->where('task_id', $task['id'])
            ->find();
        if (!$sub) {
            throw new BizException('目标子任务不存在', 40413, 404);
        }
        $subParams = json_decode((string)($sub['params_json'] ?? '{}'), true) ?: [];
        $inputAssets = json_decode((string)($task['input_assets_json'] ?? '[]'), true) ?: [];
        // P1-08: 套图最多含 10 张参考图，单张重绘（image_gen）上限为 4 张；优先保留商品主体图再截取前 4 张
        usort($inputAssets, static function (array $a, array $b): int {
            $pa = (($a['category'] ?? '') === 'product') ? 0 : 1;
            $pb = (($b['category'] ?? '') === 'product') ? 0 : 1;
            return $pa <=> $pb;
        });
        $allAssetIds = array_values(array_unique(array_filter(array_map(fn($a) => (int)($a['id'] ?? 0), $inputAssets))));
        $trimmedCount = max(0, count($allAssetIds) - 4);
        $assetIds = array_slice($allAssetIds, 0, 4);

        $created = $this->createGenerationTask($tenantId, $userId, 'image_gen', [
            'model_id'        => (int)$task['model_id'],
            'title'           => "[单张重绘] {$sub['slot_label']}",
            'prompt'          => trim((string)($overridePrompt ?: $sub['prompt'])),
            'input_asset_ids' => $assetIds,
            'resolution'      => (string)($subParams['resolution'] ?? '1K'),
            'aspect_ratio'    => (string)($subParams['aspect_ratio'] ?? '1:1'),
            'count'           => 1,
            'source_task_no'  => $taskNo,
            'source_subtask'  => $sub['subtask_no'],
        ], 'regen_' . $sub['subtask_no'] . '_' . bin2hex(random_bytes(4)));
        if ($trimmedCount > 0) {
            $created['trimmed_ref_count'] = $trimmedCount;
        }
        return $created;
    }

    public function getTaskDetail(int $tenantId, string $taskNo, bool $isAdmin = false): array
    {
        $query = Db::name('ai_generation_task')->where('task_no', $taskNo)->whereNull('deleted_at');
        if (!$isAdmin) {
            $query->where('tenant_id', $tenantId);
        }
        $task = $query->find();
        if (!$task) {
            throw new BizException('任务不存在或无权访问', 40410, 404);
        }

        $task['input_assets'] = json_decode((string)($task['input_assets_json'] ?? '[]'), true) ?: [];
        $task['params'] = json_decode((string)($task['params_json'] ?? '{}'), true) ?: [];
        $task['detail_master'] = $task['params']['detail_master'] ?? null;
        $task['price_snapshot'] = json_decode((string)($task['price_snapshot_json'] ?? 'null'), true);
        $task['subtasks'] = Db::name('ai_generation_subtask')->where('task_id', $task['id'])->order('seq_index', 'asc')->select()->toArray();
        $task['results'] = Db::name('ai_generation_result')
            ->alias('r')
            ->leftJoin('ai_generation_subtask s', 's.id = r.subtask_id')
            ->where('r.task_id', $task['id'])
            ->field('r.*, s.seq_index')
            ->orderRaw('COALESCE(s.seq_index, 999999) ASC, r.id ASC')
            ->select()
            ->toArray();
        $task['state_audits'] = Db::name('task_state_audit')->where('task_id', $task['id'])->order('id', 'asc')->select()->toArray();
        $task['billing_batches'] = Db::name('credit_freeze')->where('task_no', $taskNo)->order('id', 'asc')->select()->toArray();
        $task['credit_transactions'] = Db::name('credit_transaction')
            ->where('tenant_id', (int)$task['tenant_id'])
            ->where('ref_type', 'task')
            ->where('ref_no', $taskNo)
            ->order('id', 'asc')
            ->select()
            ->toArray();

        return $task;
    }

    public function createResultsZip(int $tenantId, string $taskNo, bool $isAdmin = false): string
    {
        $task = $this->getTaskDetail($tenantId, $taskNo, $isAdmin);
        if (empty($task['results'])) {
            throw new BizException('该任务暂无可下载的生成结果', 40411, 404);
        }
        $storage = new StorageService();
        $zipDir = dirname(__DIR__, 2) . '/runtime/zips';
        if (!is_dir($zipDir)) {
            mkdir($zipDir, 0775, true);
        }
        $zipPath = "{$zipDir}/{$taskNo}.zip";
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new BizException('创建 ZIP 压缩包失败', 50031, 500);
        }
        $added = 0;
        $packed = [];
        $missing = [];
        $usedNames = [];
        $detailMasterPacked = null;
        $detailMaster = is_array($task['detail_master'] ?? null) ? $task['detail_master'] : null;
        $masterAssetId = (int)($detailMaster['asset_file_id'] ?? 0);
        if (($task['task_type'] ?? '') === 'detail_page' && $masterAssetId > 0) {
            // P0 安全信任边界：母版必须按当前租户 + 当前任务关联(linked_task_no) + 未删除状态从 asset_file 反查，并校验规范化目录边界
            $masterAsset = Db::name('asset_file')
                ->where('id', $masterAssetId)
                ->where('tenant_id', (int)$task['tenant_id'])
                ->where('linked_task_no', $taskNo)
                ->where('is_violation', 0)
                ->where('status', 1)
                ->whereNull('deleted_at')
                ->find();
            if ($masterAsset && !empty($masterAsset['storage_key'])) {
                $realMaster = $this->resolveSafeLocalPath($storage, (string)$masterAsset['storage_key']);
                if ($realMaster !== null) {
                    $mw = (int)($masterAsset['width'] ?: ($detailMaster['width'] ?? 750));
                    $mh = (int)($masterAsset['height'] ?: ($detailMaster['height'] ?? 0));
                    $masterExt = strtolower((string)($masterAsset['extension'] ?: pathinfo($realMaster, PATHINFO_EXTENSION) ?: 'png'));
                    $masterFilename = "00_完整详情长图_{$mw}x{$mh}.{$masterExt}";
                    if ($zip->addFile($realMaster, $masterFilename)) {
                        $usedNames[$masterFilename] = true;
                        $detailMasterPacked = [
                            'filename'         => $masterFilename,
                            'asset_file_id'    => $masterAssetId,
                            'width'            => $mw,
                            'height'           => $mh,
                            'slice_count'      => (int)($detailMaster['slice_count'] ?? 0),
                            'missing_sections' => $detailMaster['missing_sections'] ?? [],
                            'sha256'           => hash_file('sha256', $realMaster) ?: '',
                        ];
                    }
                }
            }
        }
        $runningYOffset = 0;
        foreach ($task['results'] as $idx => $res) {
            $assetId = (int)($res['asset_file_id'] ?? 0);
            $asset = $assetId > 0
                ? Db::name('asset_file')
                    ->where('id', $assetId)
                    ->where('tenant_id', (int)$task['tenant_id'])
                    ->where('is_violation', 0)
                    ->where('status', 1)
                    ->whereNull('deleted_at')
                    ->find()
                : null;
            if (!$asset) {
                $missing[] = [
                    'result_id'  => (int)($res['id'] ?? 0),
                    'seq_index'  => isset($res['seq_index']) ? (int)$res['seq_index'] : $idx,
                    'slot_label' => (string)($res['slot_label'] ?? ''),
                    'reason'     => 'not_found_or_unavailable',
                ];
                continue;
            }
            $abs = $this->resolveSafeLocalPath($storage, (string)$asset['storage_key']);
            if ($abs === null) {
                $missing[] = [
                    'result_id'  => (int)($res['id'] ?? 0),
                    'asset_id'   => $assetId,
                    'seq_index'  => isset($res['seq_index']) ? (int)$res['seq_index'] : $idx,
                    'slot_label' => (string)($res['slot_label'] ?? ''),
                    'reason'     => 'storage_file_missing',
                ];
                continue;
            }
            $ext = $asset['extension'] ?: 'png';
            $seqIdx = isset($res['seq_index']) ? (int)$res['seq_index'] : $idx;
            $skuPrefix = preg_replace('/[^\p{L}\p{N}_\-]/u', '_', (string)($res['sku_code'] ?? ''));
            $prefix = $skuPrefix !== '' ? ($skuPrefix . '_') : sprintf('%02d_', $seqIdx + 1);
            $label = preg_replace('/[^\p{L}\p{N}_\-]/u', '_', (string)($res['slot_label'] ?: 'result'));
            $baseName = "{$prefix}{$label}";
            $filename = "{$baseName}.{$ext}";
            $dupIdx = 2;
            while (isset($usedNames[$filename])) {
                $filename = "{$baseName}_{$dupIdx}.{$ext}";
                $dupIdx++;
            }
            if (!$zip->addFile($abs, $filename)) {
                $missing[] = [
                    'result_id'  => (int)($res['id'] ?? 0),
                    'asset_id'   => $assetId,
                    'seq_index'  => $seqIdx,
                    'slot_label' => (string)($res['slot_label'] ?? ''),
                    'reason'     => 'zip_add_failed',
                ];
                continue;
            }
            $usedNames[$filename] = true;
            $sliceW = (int)($res['width'] ?? $asset['width'] ?? 0);
            $sliceH = (int)($res['height'] ?? $asset['height'] ?? 0);
            $packed[] = [
                'filename'   => $filename,
                'asset_id'   => $assetId,
                'seq_index'  => $seqIdx,
                'slot_label' => (string)($res['slot_label'] ?? ''),
                'sku_code'   => (string)($res['sku_code'] ?? ''),
                'width'      => $sliceW,
                'height'     => $sliceH,
                'y_offset'   => $runningYOffset,
                'sha256'     => hash_file('sha256', $abs) ?: '',
            ];
            $runningYOffset += $sliceH;
            $added++;
        }
        if ($added === 0) {
            $zip->close();
            @unlink($zipPath);
            throw new BizException('结果文件均已丢失，无法打包下载', 40412, 404);
        }
        $manifestPayload = [
            'exported_at'   => date('c'),
            'task_no'       => $taskNo,
            'total_results' => count($task['results']),
            'packed_count'  => count($packed),
            'missing_count' => count($missing),
            'files'         => $packed,
            'missing'       => $missing,
        ];
        if ($detailMasterPacked !== null) {
            $manifestPayload['detail_master'] = $detailMasterPacked;
        }
        $manifestOk = $zip->addFromString('manifest.json', (string)json_encode($manifestPayload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        if (!$manifestOk) {
            $zip->close();
            @unlink($zipPath);
            throw new BizException('压缩包清单写入失败，请稍后重试', 50032, 500);
        }
        $closed = $zip->close();
        if (!$closed) {
            @unlink($zipPath);
            throw new BizException('压缩包生成失败，请稍后重试', 50033, 500);
        }
        return $zipPath;
    }

    /**
     * P1-004: 校验并执行合法状态迁移，写入 task_state_audit
     */
    /** Serialize production queue admission per tenant, including retries. */
    private function assertTenantCapacity(int $tenantId, int $modelId): void
    {
        if (!\app\common\SecurityConfig::isProduction()) { return; }
        $tenant = Db::name('sys_tenant')->where('id', $tenantId)->lock(true)->find();
        if (!$tenant || (int)$tenant['status'] !== 1 || $tenant['audit_status'] !== 'approved') {
            throw new BizException('商家尚未审核通过或已停用', 40348, 403);
        }
        $rawPlanId = (int)($tenant['plan_id'] ?? 0);
        $isPlanActive = $rawPlanId > 0 && (empty($tenant['plan_expire_at']) || strtotime((string)$tenant['plan_expire_at']) > time());
        $plan = $isPlanActive
            ? Db::name('membership_plan')->where('id', $rawPlanId)->find()
            : Db::name('membership_plan')->where('code', 'free')->where('status', 1)->find();
        if (!$plan) {
            $plan = Db::name('membership_plan')->where('code', 'free')->where('status', 1)->find();
        }
        $modelCode = (string)Db::name('ai_model')->where('id', $modelId)->value('model_code');
        $allowed = $plan ? (json_decode((string)$plan['allowed_models_json'], true) ?: []) : [];
        if (!$plan || (!in_array('*', $allowed, true) && !in_array($modelCode, $allowed, true))) {
            throw new BizException('当前套餐不支持该模型', 40349, 403);
        }
        $active = Db::name('ai_generation_task')->where('tenant_id', $tenantId)->whereNull('deleted_at')
            ->whereIn('status', ['queued', 'processing', 'cancel_requested'])->count();
        if ($active >= (int)$plan['max_concurrency']) {
            throw new BizException('当前套餐的排队及执行额度已用完', 42949, 429);
        }
    }

    private function transitionTaskStatus(
        array $task,
        string $newStatus,
        ?int $operatorId,
        string $source,
        string $reason,
        ?string $eventId
    ): void {
        $oldStatus = (string)$task['status'];
        if ($oldStatus === $newStatus) {
            return;
        }
        $allowed = self::ALLOWED_TRANSITIONS[$oldStatus] ?? [];
        if (!in_array($newStatus, $allowed, true)) {
            throw new BizException("非法任务状态迁移: {$oldStatus} -> {$newStatus}", 40930, 409);
        }
        Db::name('ai_generation_task')->where('id', $task['id'])->update([
            'status'     => $newStatus,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->recordStateAudit((int)$task['tenant_id'], (int)$task['id'], (string)$task['task_no'], null, $oldStatus, $newStatus, $operatorId, $source, $reason, $eventId);
    }

    private function recordStateAudit(
        int $tenantId,
        int $taskId,
        string $taskNo,
        ?int $subtaskId,
        string $oldStatus,
        string $newStatus,
        ?int $operatorId,
        string $source,
        string $reason,
        ?string $eventId
    ): void {
        Db::name('task_state_audit')->insert([
            'tenant_id'       => $tenantId,
            'task_id'         => $taskId,
            'task_no'         => $taskNo,
            'subtask_id'      => $subtaskId,
            'old_status'      => $oldStatus,
            'new_status'      => $newStatus,
            'operator_id'     => $operatorId,
            'operator_source' => $source,
            'reason'          => mb_substr($reason, 0, 255),
            'event_id'        => $eventId,
            'created_at'      => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 规范化路径并严格校验目录分隔符边界，防止同前缀目录越界（如 /storage_evil 匹配 /storage）
     */
    private function resolveSafeLocalPath(StorageService $storage, string $storageKey): ?string
    {
        if (trim($storageKey) === '') {
            return null;
        }
        $realRoot = realpath($storage->getAbsolutePath(''));
        $abs = $storage->getAbsolutePath($storageKey);
        $realFile = is_file($abs) ? realpath($abs) : false;
        if ($realRoot === false || $realFile === false) {
            return null;
        }
        $rootPrefix = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return str_starts_with($realFile, $rootPrefix) ? $realFile : null;
    }

    /**
     * BETA-P1-05: 详情切片经在线图文编辑器保存后，替换原结果资产并同步重合成无损 PNG 母版（事务原子性 + 行锁串行化 + 失败清理物理文件）
     */
    public function replaceResultAsset(int $tenantId, string $taskNo, int $resultId, int $assetFileId): array
    {
        $createdMasterAbs = null;
        try {
            Db::transaction(function () use ($tenantId, $taskNo, $resultId, $assetFileId, &$createdMasterAbs) {
                $task = Db::name('ai_generation_task')
                    ->where('task_no', $taskNo)
                    ->where('tenant_id', $tenantId)
                    ->whereNull('deleted_at')
                    ->lock(true)
                    ->find();
                if (!$task) {
                    throw new BizException('任务不存在或无权访问', 40410, 404);
                }
                $result = Db::name('ai_generation_result')
                    ->where('id', $resultId)
                    ->where('task_id', (int)$task['id'])
                    ->where('tenant_id', $tenantId)
                    ->lock(true)
                    ->find();
                if (!$result) {
                    throw new BizException('生成结果不存在', 40414, 404);
                }
                $asset = Db::name('asset_file')
                    ->where('id', $assetFileId)
                    ->where('tenant_id', $tenantId)
                    ->where('is_violation', 0)
                    ->where('status', 1)
                    ->whereNull('deleted_at')
                    ->find();
                if (!$asset || !in_array((string)($asset['mime_type'] ?? ''), ['image/png', 'image/jpeg', 'image/webp'], true)) {
                    throw new BizException('目标素材不存在、无权访问或不是有效图片', 40415, 404);
                }

                // 幂等早退：目标资产未变化且母版签名已匹配时，直接返回不重复写盘
                if ((int)$result['asset_file_id'] === $assetFileId) {
                    if (($task['task_type'] ?? '') !== 'detail_page') {
                        return;
                    }
                    $params = json_decode((string)($task['params_json'] ?? '{}'), true) ?: [];
                    $currentMasterSig = (string)($params['detail_master']['result_sig'] ?? '');
                    if ($currentMasterSig !== '') {
                        $results = Db::name('ai_generation_result')
                            ->alias('r')
                            ->leftJoin('ai_generation_subtask s', 's.id = r.subtask_id')
                            ->where('r.task_id', (int)$task['id'])
                            ->whereNotNull('r.asset_file_id')
                            ->field('r.id, r.asset_file_id, s.seq_index')
                            ->orderRaw('COALESCE(s.seq_index, 999999) ASC, r.id ASC')
                            ->select()
                            ->toArray();
                        $expectedSig = implode(',', array_map(fn($r) => $r['id'] . ':' . (int)$r['asset_file_id'], $results));
                        if ($expectedSig !== '' && $currentMasterSig === $expectedSig) {
                            return;
                        }
                    }
                }

                $storage = new StorageService();
                $newAbs = $this->resolveSafeLocalPath($storage, (string)($asset['storage_key'] ?? ''));
                if ($newAbs === null) {
                    throw new BizException('目标素材存储文件不可用', 42241, 422);
                }
                if (function_exists('imagecreatefromstring')) {
                    $probeRaw = @file_get_contents($newAbs);
                    $probeImg = $probeRaw !== false ? @imagecreatefromstring($probeRaw) : false;
                    if (!$probeImg) {
                        throw new BizException('目标素材图片已损坏或无法解码，拒绝替换', 42242, 422);
                    }
                    if (($task['task_type'] ?? '') === 'detail_page') {
                        $params = json_decode((string)($task['params_json'] ?? '{}'), true) ?: [];
                        $targetW = max(480, min(1500, (int)($params['width'] ?? 750)));
                        $targetH = max(600, min(1800, (int)($params['section_height'] ?? 1000)));
                        $pw = imagesx($probeImg);
                        $ph = imagesy($probeImg);
                        if ($pw !== $targetW || $ph !== $targetH) {
                            imagedestroy($probeImg);
                            throw new BizException(
                                "当前详情长图要求单屏尺寸为 {$targetW}×{$targetH}，上传图片为 {$pw}×{$ph}，请使用匹配尺寸的图片",
                                42243,
                                422
                            );
                        }
                    }
                    imagedestroy($probeImg);
                }

                Db::name('ai_generation_result')->where('id', $resultId)->update([
                    'asset_file_id' => (int)$asset['id'],
                    'file_url'      => $asset['file_url'],
                    'preview_url'   => $asset['preview_url'] ?: $asset['file_url'],
                    'thumbnail_url' => $asset['thumbnail_url'] ?: $asset['file_url'],
                    'width'         => $asset['width'],
                    'height'        => $asset['height'],
                    'mime_type'     => $asset['mime_type'],
                    'file_size'     => (int)$asset['file_size'],
                ]);

                if (($task['task_type'] ?? '') === 'detail_page') {
                    $synthesized = false;
                    try {
                        $synthesized = $this->maybeSynthesizeDetailPageMaster($taskNo, $tenantId, true, $createdMasterAbs);
                    } catch (\Throwable $e) {
                        error_log("[TIDE] detail master re-synthesis failed for {$taskNo}: " . $e->getMessage());
                        $synthesized = false;
                    }
                    if (!$synthesized) {
                        throw new BizException('完整长图母版重新合成失败，已回滚本次替换，请稍后重试', 50034, 500);
                    }
                }
            });
        } catch (\Throwable $e) {
            if ($createdMasterAbs !== null && is_file($createdMasterAbs)) {
                @unlink($createdMasterAbs);
            }
            throw $e;
        }

        return $this->getTaskDetail($tenantId, $taskNo, false);
    }

    /**
     * BETA-P1-05: 详情长图进入终态（succeeded/partial_success）后，按 seq_index 顺序合成无损 PNG 母版 W×(H×N) 并登记入资产库
     */
    private function maybeSynthesizeDetailPageMaster(string $taskNo, int $tenantId, bool $force = false, ?string &$createdMasterAbs = null): bool
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagecreatefromstring')) {
            return false;
        }
        $task = Db::name('ai_generation_task')
            ->where('task_no', $taskNo)
            ->where('tenant_id', $tenantId)
            ->find();
        if (!$task || ($task['task_type'] ?? '') !== 'detail_page') {
            return false;
        }
        if (!in_array((string)$task['status'], ['succeeded', 'partial_success'], true)) {
            return false;
        }

        $subtasks = Db::name('ai_generation_subtask')
            ->where('task_id', (int)$task['id'])
            ->order('seq_index', 'asc')
            ->select()
            ->toArray();

        $results = Db::name('ai_generation_result')
            ->alias('r')
            ->leftJoin('ai_generation_subtask s', 's.id = r.subtask_id')
            ->where('r.task_id', (int)$task['id'])
            ->whereNotNull('r.asset_file_id')
            ->field('r.*, s.seq_index')
            ->orderRaw('COALESCE(s.seq_index, 999999) ASC, r.id ASC')
            ->select()
            ->toArray();
        if (empty($results)) {
            return false;
        }

        $params = json_decode((string)($task['params_json'] ?? '{}'), true) ?: [];
        $resultSig = implode(',', array_map(fn($r) => $r['id'] . ':' . (int)$r['asset_file_id'], $results));
        if (!$force && !empty($params['detail_master']['result_sig']) && $params['detail_master']['result_sig'] === $resultSig) {
            return true;
        }

        $storage = new StorageService();
        $targetW = max(480, min(1500, (int)($params['width'] ?? 750)));
        $targetH = max(600, min(1800, (int)($params['section_height'] ?? 1000)));
        // 先验证并预解码每一屏，避免损坏文件导致画布留白或高度错位
        $decodedSlices = [];
        $packedSubIds = [];
        foreach ($results as $r) {
            $asset = Db::name('asset_file')
                ->where('id', (int)$r['asset_file_id'])
                ->where('tenant_id', $tenantId)
                ->where('is_violation', 0)
                ->where('status', 1)
                ->whereNull('deleted_at')
                ->find();
            if (!$asset || empty($asset['storage_key'])) {
                continue;
            }
            $abs = $this->resolveSafeLocalPath($storage, (string)$asset['storage_key']);
            if ($abs === null) {
                continue;
            }
            $raw = @file_get_contents($abs);
            if ($raw === false) {
                continue;
            }
            $src = @imagecreatefromstring($raw);
            if (!$src) {
                continue;
            }
            $decodedSlices[] = $src;
            $packedSubIds[(int)$r['subtask_id']] = true;
        }
        if (empty($decodedSlices) || ($force && count($decodedSlices) < count($results))) {
            foreach ($decodedSlices as $src) {
                imagedestroy($src);
            }
            return false;
        }

        $missingSections = [];
        foreach ($subtasks as $s) {
            if (!isset($packedSubIds[(int)$s['id']])) {
                $missingSections[] = [
                    'seq_index'  => (int)$s['seq_index'],
                    'slot_label' => (string)($s['slot_label'] ?? ''),
                    'status'     => (string)($s['status'] ?? 'failed'),
                ];
            }
        }

        $sliceCount = count($decodedSlices);
        $totalH = $targetH * $sliceCount;
        // 内存安全护栏：限制总像素 <= 3600 万
        if ($targetW * $totalH > 36_000_000) {
            foreach ($decodedSlices as $src) {
                imagedestroy($src);
            }
            return false;
        }

        $canvas = imagecreatetruecolor($targetW, $totalH);
        if (!$canvas) {
            foreach ($decodedSlices as $src) {
                imagedestroy($src);
            }
            return false;
        }
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white);

        $yOffset = 0;
        foreach ($decodedSlices as $src) {
            $sw = imagesx($src);
            $sh = imagesy($src);
            if ($sw === $targetW && $sh === $targetH) {
                imagecopy($canvas, $src, 0, $yOffset, 0, 0, $targetW, $targetH);
            } else {
                // 居中 cover 缩放裁切，保证不拉伸不变形
                $scale = max($targetW / max(1, $sw), $targetH / max(1, $sh));
                $cropW = (int)round($targetW / $scale);
                $cropH = (int)round($targetH / $scale);
                $srcX = max(0, (int)floor(($sw - $cropW) / 2));
                $srcY = max(0, (int)floor(($sh - $cropH) / 2));
                imagecopyresampled($canvas, $src, 0, $yOffset, $srcX, $srcY, $targetW, $targetH, max(1, $cropW), max(1, $cropH));
            }
            imagedestroy($src);
            $yOffset += $targetH;
        }

        $dateDir = date('Y/m/d');
        $verSuffix = $force ? ('_v' . bin2hex(random_bytes(4))) : '';
        $masterKey = "tenant_{$tenantId}/{$dateDir}/generated/{$taskNo}/detail_master_{$targetW}x{$totalH}{$verSuffix}.png";
        $masterAbs = $storage->getAbsolutePath($masterKey);
        $masterDir = dirname($masterAbs);
        if (!is_dir($masterDir)) {
            mkdir($masterDir, 0775, true);
        }
        $savedOk = imagepng($canvas, $masterAbs, 6);
        imagedestroy($canvas);
        if (!$savedOk || !is_file($masterAbs)) {
            return false;
        }
        $createdMasterAbs = $masterAbs;

        $masterAsset = $storage->registerGeneratedFile(
            $tenantId,
            (int)$task['user_id'],
            $masterKey,
            "完整详情长图_{$targetW}x{$totalH}.png",
            'detail_page',
            $taskNo,
            null,
            null,
            $targetW,
            $totalH,
            'image/png'
        );

        $params['detail_master'] = [
            'asset_file_id'    => (int)$masterAsset['id'],
            'file_url'         => $masterAsset['file_url'],
            'preview_url'      => $masterAsset['preview_url'] ?? $masterAsset['file_url'],
            'width'            => $targetW,
            'height'           => $totalH,
            'slice_count'      => $sliceCount,
            'missing_sections' => $missingSections,
            'result_sig'       => $resultSig,
            'generated_at'     => date('Y-m-d H:i:s'),
        ];
        Db::name('ai_generation_task')->where('id', (int)$task['id'])->update([
            'params_json' => json_encode($params, JSON_UNESCAPED_UNICODE),
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
        return true;
    }

    private function buildSubtasksSpec(string $taskType, string $prompt, array $payload, string $resolution, string $aspectRatio): array
    {
        $specs = [];
        if ($taskType === 'product_set') {
            $slots = (array)($payload['slots'] ?? []);
            if (empty($slots)) {
                $platform = (string)($payload['platform'] ?? 'TikTok Shop');
                $market = (string)($payload['market'] ?? '中国');
                $style = (string)($payload['style'] ?? '高级轻奢');
                $slots = [
                    ['slot_type' => 'main', 'slot_label' => '主图', 'prompt' => "{$prompt}。高点击率电商主图，{$style}风格，适配{$platform} {$market}市场"],
                    ['slot_type' => 'selling_point', 'slot_label' => '卖点图', 'prompt' => "{$prompt}。核心卖点可视化拆解，{$style}风格"],
                    ['slot_type' => 'scene', 'slot_label' => '场景图', 'prompt' => "{$prompt}。真实高品质使用场景图，{$style}风格"],
                    ['slot_type' => 'model', 'slot_label' => '模特展示图', 'prompt' => "{$prompt}。专业模特展示图，{$style}风格"],
                    ['slot_type' => 'promo', 'slot_label' => '促销图', 'prompt' => "{$prompt}。高转化营销促销海报构图，{$style}风格"],
                ];
            }
            foreach ($slots as $idx => $slot) {
                $pro = isset($payload['visual_pro']) ? [
                    'visual_pro' => true, 'required_ref_count' => count($payload['input_asset_ids']),
                    'shot_code' => $slot['code'],
                ] : [];
                $specs[] = [
                    'slot_type'  => (string)($slot['slot_type'] ?? 'main'),
                    'slot_label' => (string)($slot['slot_label'] ?? ('套图_' . ($idx + 1))),
                    'prompt'     => trim((string)($slot['prompt'] ?? $prompt)),
                    'params'     => ['resolution' => $resolution, 'aspect_ratio' => (string)($slot['aspect_ratio'] ?? $aspectRatio), 'style' => $payload['style'] ?? ''] + $pro,
                ];
            }
            return $specs;
        }
        if ($taskType === 'detail_page') {
            $sections = (array)($payload['sections'] ?? []);
            if (empty($sections)) {
                $sections = [
                    ['type' => 'brand', 'label' => '首屏品牌与核心价值'],
                    ['type' => 'feature', 'label' => '核心功能卖点拆解'],
                    ['type' => 'material', 'label' => '材质工艺细节特写'],
                    ['type' => 'scene', 'label' => '多场景使用展示'],
                    ['type' => 'specs', 'label' => '商品参数与尺码说明'],
                    ['type' => 'service', 'label' => '购买理由与售后保障'],
                ];
            }
            $targetW = max(480, min(1500, (int)($payload['width'] ?? 750)));
            $targetH = max(600, min(1800, (int)($payload['section_height'] ?? 1000)));
            $ratio = $targetW / max(1, $targetH);
            $matchedAr = '3:4';
            if ($ratio <= 0.65) {
                $matchedAr = '9:16';
            } elseif ($ratio <= 0.88) {
                $matchedAr = '3:4';
            } elseif ($ratio <= 1.15) {
                $matchedAr = '1:1';
            } elseif ($ratio <= 1.5) {
                $matchedAr = '4:3';
            } else {
                $matchedAr = '16:9';
            }
            foreach ($sections as $idx => $sec) {
                $label = (string)($sec['label'] ?? ('详情模块_' . ($idx + 1)));
                $secPrompt = trim((string)($sec['prompt'] ?? ''));
                $fullPrompt = $secPrompt !== '' ? "{$prompt}。详情长图第" . ($idx + 1) . "屏（{$label}）：{$secPrompt}" : "{$prompt}。详情长图第" . ($idx + 1) . "屏：{$label}";
                $specs[] = [
                    'slot_type'  => 'detail_section',
                    'slot_label' => $label,
                    'prompt'     => $fullPrompt,
                    'params'     => ['resolution' => $resolution, 'aspect_ratio' => $matchedAr, 'width' => $targetW, 'section_height' => $targetH],
                ];
            }
            return $specs;
        }
        if ($taskType === 'sku_batch') {
            $skus = (array)($payload['skus'] ?? []);
            if (empty($skus)) {
                throw new BizException('请至少添加一条 SKU 规格记录', 42232, 422);
            }
            if (count($skus) > 50) {
                throw new BizException('单次最多批量生成 50 个 SKU 图片', 42233, 422);
            }
            $seenSkuCodes = [];
            $hasFormula = static function (string $val): bool {
                if ($val === '') {
                    return false;
                }
                if (in_array($val[0], ['=', '+', '@', "\t", "\r"], true)) {
                    return true;
                }
                $trimmed = ltrim($val);
                if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '@'], true)) {
                    return true;
                }
                if (str_starts_with($trimmed, '-') && strlen($trimmed) > 1 && !ctype_digit($trimmed[1])) {
                    return true;
                }
                return false;
            };
            foreach ($skus as $idx => $sku) {
                $rowNo = $idx + 1;
                $rawCode = (string)($sku['sku_code'] ?? '');
                $rawColor = (string)($sku['color'] ?? '');
                $rawSize = (string)($sku['size'] ?? '');
                $rawSpec = (string)($sku['spec'] ?? '');
                foreach (['SKU 编号' => $rawCode, '颜色' => $rawColor, '尺码' => $rawSize, '规格' => $rawSpec] as $label => $rawVal) {
                    if (mb_strlen($rawVal) > 200) {
                        throw new BizException("第 {$rowNo} 行{$label}长度不能超过 200 字符", 42234, 422);
                    }
                    if ($hasFormula($rawVal)) {
                        throw new BizException("第 {$rowNo} 行{$label}不能以特殊公式符号开头", 42235, 422);
                    }
                }
                $skuCode = trim($rawCode);
                $color = trim($rawColor);
                $size = trim($rawSize);
                $specText = trim($rawSpec);
                if ($skuCode === '') {
                    throw new BizException("第 {$rowNo} 行 SKU 编号不能为空", 42236, 422);
                }
                if (mb_strlen($skuCode) > 64) {
                    throw new BizException("第 {$rowNo} 行 SKU 编号长度不能超过 64 字符", 42237, 422);
                }
                if (isset($seenSkuCodes[$skuCode])) {
                    throw new BizException("第 {$rowNo} 行 SKU 编号与第 {$seenSkuCodes[$skuCode]} 行重复", 42238, 422);
                }
                if ($color === '' || $size === '') {
                    throw new BizException("第 {$rowNo} 行颜色和尺码不能为空", 42239, 422);
                }
                $seenSkuCodes[$skuCode] = $rowNo;
                $specs[] = [
                    'slot_type'  => 'sku',
                    'slot_label' => mb_substr("{$skuCode}_{$color}_{$size}", 0, 128, 'UTF-8'),
                    'sku_code'   => $skuCode,
                    'prompt'     => "{$prompt}。严格保持原商品核心版型一致；SKU:{$skuCode}, 颜色:{$color}, 尺码:{$size}" . ($specText ? ", 规格:{$specText}" : ''),
                    'params'     => ['resolution' => $resolution, 'aspect_ratio' => $aspectRatio, 'sku_code' => $skuCode, 'color' => $color, 'size' => $size],
                ];
            }
            return $specs;
        }
        if ($taskType === 'video_gen') {
            $specs[] = [
                'slot_type'  => 'video',
                'slot_label' => 'AI商品展示视频',
                'prompt'     => $prompt,
                'params'     => ['resolution' => $resolution, 'aspect_ratio' => $aspectRatio, 'duration' => (int)($payload['duration'] ?? 5)],
            ];
            return $specs;
        }
        $count = max(1, min(8, (int)($payload['count'] ?? 1)));
        for ($i = 0; $i < $count; $i++) {
            $specs[] = [
                'slot_type'  => $taskType === 'replicate' ? 'replicate' : 'main',
                'slot_label' => ($taskType === 'replicate' ? '复刻创意_' : '生成图_') . ($i + 1),
                'prompt'     => $prompt,
                'params'     => ['resolution' => $resolution, 'aspect_ratio' => $aspectRatio, 'quality' => (string)($payload['quality'] ?? 'high')],
            ];
        }
        return $specs;
    }

    private function defaultTaskTitle(string $taskType, string $prompt): string
    {
        $prefix = match ($taskType) {
            'product_set' => '商品套图',
            'detail_page' => '详情长图',
            'sku_batch'   => 'SKU批量图',
            'replicate'   => '爆款复刻',
            'video_gen'   => 'AI商品视频',
            default       => 'AI图片生成',
        };
        return "[{$prefix}] " . mb_substr($prompt, 0, 48);
    }

    private function logModelCall(array $task, array $data, bool $ok): void
    {
        $cost = (float)($data['estimated_cost'] ?? 0);
        $latency = (int)($data['latency_ms'] ?? 0);
        Db::name('ai_model_call_log')->insert([
            'tenant_id'        => (int)$task['tenant_id'],
            'user_id'          => (int)$task['user_id'],
            'task_no'          => $task['task_no'],
            'provider_code'    => (string)($data['provider_code'] ?? 'unknown'),
            'model_code'       => $task['model_code'],
            'call_type'        => $task['task_type'] === 'video_gen' ? 'video_gen' : 'image_gen',
            'request_payload'  => json_encode(['subtask_no' => $data['subtask_no'] ?? null]),
            'response_summary' => json_encode(['status' => $ok ? 'ok' : 'failed', 'cost_is_estimated' => true]),
            'http_status'      => $ok ? 200 : (int)($data['http_status'] ?? 500),
            'latency_ms'       => $latency,
            'estimated_cost'   => $cost,
            'is_success'       => $ok ? 1 : 0,
            'error_code'       => $ok ? null : ($data['error_code'] ?? null),
            'error_message'    => $ok ? null : ($data['error_message'] ?? null),
            'created_at'       => date('Y-m-d H:i:s'),
        ]);
        $today = date('Y-m-d');
        Db::execute(
            "INSERT INTO statistics_model_cost (stat_date, model_code, call_count, success_count, total_cost, avg_latency_ms)
             VALUES (?, ?, 1, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               call_count = call_count + 1,
               success_count = success_count + VALUES(success_count),
               total_cost = total_cost + VALUES(total_cost),
               avg_latency_ms = ROUND((avg_latency_ms + VALUES(avg_latency_ms)) / 2)",
            [$today, $task['model_code'], $ok ? 1 : 0, $cost, $latency]
        );
    }

    private function recordDailyStats(array $task, int $succeededCount, int $actualCredits, float $modelCost): void
    {
        $today = date('Y-m-d');
        $isVideo = $task['task_type'] === 'video_gen';
        $imgDelta = $isVideo ? 0 : $succeededCount;
        $vidDelta = $isVideo ? $succeededCount : 0;
        $taskSuccess = $succeededCount > 0 ? 1 : 0;

        Db::execute(
            "INSERT INTO statistics_daily (stat_date, tasks_total, tasks_succeeded, images_generated, videos_generated, credits_consumed, ai_model_cost)
             VALUES (?, 1, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               tasks_total = tasks_total + 1,
               tasks_succeeded = tasks_succeeded + VALUES(tasks_succeeded),
               images_generated = images_generated + VALUES(images_generated),
               videos_generated = videos_generated + VALUES(videos_generated),
               credits_consumed = credits_consumed + VALUES(credits_consumed),
               ai_model_cost = ai_model_cost + VALUES(ai_model_cost)",
            [$today, $taskSuccess, $imgDelta, $vidDelta, $actualCredits, $modelCost]
        );
    }

    private function publishProgress(string $taskNo, int $tenantId): void
    {
        try {
            $task = Db::name('ai_generation_task')
                ->where('task_no', $taskNo)
                ->field('task_no,status,progress,completed_count,failed_count,total_count,error_message')
                ->find();
            if ($task) {
                RedisClient::instance()->publish("tide:progress:tenant:{$tenantId}", json_encode($task, JSON_UNESCAPED_UNICODE));
            }
        } catch (Throwable) {
        }
    }
}
