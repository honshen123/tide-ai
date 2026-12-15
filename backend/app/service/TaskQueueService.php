<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\Crypto;
use app\common\EnvLoader;
use app\common\IdGenerator;
use app\common\RedisClient;
use think\facade\Db;
use Throwable;
use ZipArchive;

class TaskQueueService
{
    /**
     * 创建 AI 生成任务（原子事务：校验 -> 幂等 -> 服务端算价 -> 冻结积分 -> 拆分子任务 -> 写队列记录 -> 推入Redis）
     */
    public function createGenerationTask(
        int $tenantId,
        int $userId,
        string $taskType,
        array $payload,
        string $idempotencyKey = ''
    ): array {
        $prompt = trim((string)($payload['prompt'] ?? ''));
        if ($prompt === '') {
            throw new BizException('请输入提示词或商品描述', 42230, 422);
        }

        if ($idempotencyKey === '') {
            $idempotencyKey = (string)($payload['idempotency_key'] ?? '');
        }
        if ($idempotencyKey === '') {
            $idempotencyKey = 'auto_' . bin2hex(random_bytes(12));
        }

        // 幂等检查：相同租户 + 相同幂等键直接返回既有任务，防止重复扣费
        $existing = Db::name('ai_generation_task')
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $idempotencyKey)
            ->whereNull('deleted_at')
            ->find();
        if ($existing) {
            return [
                'duplicated' => true,
                'task'       => $this->getTaskDetail($tenantId, $existing['task_no'], false),
            ];
        }

        // 解析模型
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

        // 校验输入素材均属于当前租户（防跨租户引用素材）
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
        }

        // 构造子任务清单（批量任务必须拆分为独立子任务）
        $resolution = (string)($payload['resolution'] ?? ($taskType === 'video_gen' ? '720p' : '1K'));
        $aspectRatio = (string)($payload['aspect_ratio'] ?? '1:1');
        $subtasksSpec = $this->buildSubtasksSpec($taskType, $prompt, $payload, $resolution, $aspectRatio);
        $totalCount = count($subtasksSpec);

        // 服务端计费（忽略任何前端传入价格）
        $creditService = new CreditService();
        $estimate = $creditService->estimate($modelId, $taskType, $resolution, $totalCount);
        $modelCenter = new ModelCenterService();
        $runtimeModel = $modelCenter->resolveModelRuntimeConfig($modelId);

        $taskNo = IdGenerator::generate('TSK');
        $priority = max(1, min(10, (int)($payload['priority'] ?? 5)));
        $title = mb_substr((string)($payload['title'] ?? $this->defaultTaskTitle($taskType, $prompt)), 0, 250);

        $createdTaskId = Db::transaction(function () use (
            $tenantId,
            $userId,
            $taskType,
            $taskNo,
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
            $creditService
        ) {
            // 1. 事务内冻结积分（余额不足自动抛出402并回滚）
            $creditService->freezeForTask($tenantId, $userId, $taskNo, (int)$estimate['total_credits'], $idempotencyKey);

            $now = date('Y-m-d H:i:s');
            $cleanParams = $payload;
            unset($cleanParams['api_key']);

            // 2. 创建主任务
            $taskId = (int)Db::name('ai_generation_task')->insertGetId([
                'task_no'           => $taskNo,
                'idempotency_key'   => $idempotencyKey,
                'tenant_id'         => $tenantId,
                'user_id'           => $userId,
                'task_type'         => $taskType,
                'title'             => $title,
                'model_id'          => $modelId,
                'model_code'        => $estimate['model_code'],
                'prompt'            => $prompt,
                'input_assets_json' => json_encode(array_map(fn($a) => [
                    'id'          => (int)$a['id'],
                    'file_no'     => $a['file_no'],
                    'name'        => $a['original_name'],
                    'storage_key' => $a['storage_key'],
                    'file_url'    => $a['file_url'],
                    'category'    => $a['category'],
                ], $inputAssets), JSON_UNESCAPED_UNICODE),
                'params_json'       => json_encode($cleanParams, JSON_UNESCAPED_UNICODE),
                'priority'          => $priority,
                'total_count'       => $totalCount,
                'completed_count'   => 0,
                'failed_count'      => 0,
                'progress'          => 0,
                'estimated_credits' => (int)$estimate['total_credits'],
                'actual_credits'    => 0,
                'refunded_credits'  => 0,
                'status'            => 'queued',
                'is_sandbox_output' => $runtimeModel['is_sandbox'] ? 1 : 0,
                'created_at'        => $now,
                'updated_at'        => $now,
            ]);

            // 3. 创建所有子任务
            foreach ($subtasksSpec as $idx => $spec) {
                Db::name('ai_generation_subtask')->insert([
                    'task_id'      => $taskId,
                    'task_no'      => $taskNo,
                    'subtask_no'   => IdGenerator::generate('SUB'),
                    'tenant_id'    => $tenantId,
                    'seq_index'    => $idx,
                    'slot_type'    => $spec['slot_type'],
                    'slot_label'   => $spec['slot_label'],
                    'sku_code'     => $spec['sku_code'] ?? null,
                    'prompt'       => $spec['prompt'],
                    'params_json'  => json_encode($spec['params'], JSON_UNESCAPED_UNICODE),
                    'unit_credits' => (int)$estimate['unit_credits'],
                    'retry_count'  => 0,
                    'status'       => 'queued',
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ]);
            }

            // 4. 登记任务队列记录与执行日志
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

            Db::name('task_execution_log')->insert([
                'task_id'    => $taskId,
                'task_no'    => $taskNo,
                'level'      => 'INFO',
                'event'      => 'TASK_ENQUEUED',
                'message'    => "任务创建成功并冻结 {$estimate['total_credits']} 积分，共拆分为 {$totalCount} 个子任务等待执行",
                'created_at' => $now,
            ]);

            return $taskId;
        });

        // 5. 推送任务到 Redis 优先级队列
        $this->dispatchToRedisQueue($createdTaskId, false);

        return [
            'duplicated' => false,
            'task'       => $this->getTaskDetail($tenantId, $taskNo, false),
        ];
    }

    /**
     * 将任务载荷推入 Redis 优先级队列（ZSET 按 priority*1e12 + timestamp 排序）
     */
    public function dispatchToRedisQueue(int $taskId, bool $failedSubtasksOnly = false): void
    {
        $task = Db::name('ai_generation_task')->where('id', $taskId)->find();
        if (!$task) {
            return;
        }
        $subQuery = Db::name('ai_generation_subtask')->where('task_id', $taskId)->order('seq_index', 'asc');
        if ($failedSubtasksOnly) {
            $subQuery->whereIn('status', ['failed', 'queued']);
        } else {
            $subQuery->where('status', 'queued');
        }
        $subtasks = $subQuery->select()->toArray();
        if (empty($subtasks)) {
            return;
        }

        $runtimeModel = (new ModelCenterService())->resolveModelRuntimeConfig((int)$task['model_id']);
        $inputAssets = json_decode((string)($task['input_assets_json'] ?? '[]'), true) ?: [];
        $storage = new StorageService();
        foreach ($inputAssets as &$asset) {
            $asset['local_path'] = $storage->getAbsolutePath((string)($asset['storage_key'] ?? ''));
        }
        unset($asset);

        $jobPayload = [
            'task_id'        => (int)$task['id'],
            'task_no'        => $task['task_no'],
            'tenant_id'      => (int)$task['tenant_id'],
            'user_id'        => (int)$task['user_id'],
            'task_type'      => $task['task_type'],
            'priority'       => (int)$task['priority'],
            'params'         => json_decode((string)$task['params_json'], true) ?: [],
            'input_assets'   => $inputAssets,
            'model_runtime'  => $runtimeModel,
            'subtasks'       => array_map(fn($s) => [
                'subtask_id'   => (int)$s['id'],
                'subtask_no'   => $s['subtask_no'],
                'seq_index'    => (int)$s['seq_index'],
                'slot_type'    => $s['slot_type'],
                'slot_label'   => $s['slot_label'],
                'sku_code'     => $s['sku_code'],
                'prompt'       => $s['prompt'],
                'params'       => json_decode((string)($s['params_json'] ?? '{}'), true) ?: [],
                'unit_credits' => (int)$s['unit_credits'],
            ], $subtasks),
            'callback_url'   => EnvLoader::get('BACKEND_CALLBACK_URL', 'http://127.0.0.1:8000/api/v1/internal/worker/callback'),
            'enqueued_at'    => time(),
        ];

        $prefix = RedisClient::prefix();
        try {
            $redis = RedisClient::instance();
            $score = ((int)$task['priority'] * 10000000000) + time();
            $redis->hset("{$prefix}payloads", $task['task_no'], json_encode($jobPayload, JSON_UNESCAPED_UNICODE));
            $redis->zadd("{$prefix}priority", [$task['task_no'] => $score]);
            $redis->lpush("{$prefix}wakeup", [$task['task_no']]);
        } catch (Throwable $e) {
            Db::name('task_execution_log')->insert([
                'task_id'    => $taskId,
                'task_no'    => $task['task_no'],
                'level'      => 'ERROR',
                'event'      => 'REDIS_ENQUEUE_FAILED',
                'message'    => '写入 Redis 队列失败: ' . $e->getMessage(),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }

    /**
     * 处理 Python Worker 的签名回调（完全幂等，支持子任务进度更新、结果入库、完成结算/失败退款）
     */
    public function handleWorkerCallback(string $rawBody, string $signature): array
    {
        $secret = (string)EnvLoader::get('INTERNAL_WEBHOOK_SECRET', 'tide-internal-hmac-secret-change-me-2026');
        if (!Crypto::verifyHmac($rawBody, $signature, $secret)) {
            throw new BizException('Worker 回调签名验证失败', 40190, 401);
        }

        $data = json_decode($rawBody, true);
        if (!is_array($data) || empty($data['task_no']) || empty($data['event'])) {
            throw new BizException('回调数据格式无效', 42290, 422);
        }

        $taskNo = (string)$data['task_no'];
        $event = (string)$data['event'];
        $workerId = (string)($data['worker_id'] ?? 'worker');
        $eventId = (string)($data['event_id'] ?? ($event . ':' . $taskNo . ':' . ($data['subtask_no'] ?? 'all')));

        $task = Db::name('ai_generation_task')->where('task_no', $taskNo)->find();
        if (!$task) {
            throw new BizException("任务 {$taskNo} 不存在", 40490, 404);
        }

        $now = date('Y-m-d H:i:s');

        if ($event === 'task_started') {
            if ($task['status'] === 'queued') {
                Db::name('ai_generation_task')->where('id', $task['id'])->update([
                    'status'     => 'processing',
                    'started_at' => $task['started_at'] ?: $now,
                    'updated_at' => $now,
                ]);
                Db::name('task_queue_record')->where('task_no', $taskNo)->update([
                    'status'          => 'leased',
                    'worker_id'       => $workerId,
                    'leased_at'       => $now,
                    'lease_expire_at' => date('Y-m-d H:i:s', time() + 300),
                    'attempts'        => Db::raw('attempts + 1'),
                ]);
                $this->appendLog((int)$task['id'], null, $taskNo, $workerId, 'INFO', 'TASK_STARTED', 'Worker 开始执行任务');
                $this->publishProgress($taskNo, (int)$task['tenant_id']);
            }
            return ['handled' => true, 'event' => $event];
        }

        if ($event === 'subtask_succeeded') {
            $subtaskNo = (string)($data['subtask_no'] ?? '');
            $subtask = Db::name('ai_generation_subtask')->where('subtask_no', $subtaskNo)->find();
            if (!$subtask) {
                return ['handled' => false, 'reason' => 'subtask_not_found'];
            }
            // 幂等：如果子任务已成功，忽略重复回调
            if ($subtask['status'] === 'succeeded') {
                return ['handled' => true, 'duplicated' => true];
            }

            $storage = new StorageService();
            $res = (array)($data['result'] ?? []);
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
            if (!empty($res['storage_key'])) {
                $asset = $storage->registerGeneratedFile(
                    (int)$task['tenant_id'],
                    (int)$task['user_id'],
                    (string)$res['storage_key'],
                    (string)($res['original_name'] ?? ($subtask['slot_label'] . '.png')),
                    $assetCategory,
                    $taskNo,
                    $res['preview_key'] ?? null,
                    $res['thumbnail_key'] ?? null,
                    (int)($res['width'] ?? 0),
                    (int)($res['height'] ?? 0),
                    (string)($res['mime_type'] ?? 'image/png')
                );
            }

            Db::name('ai_generation_subtask')->where('id', $subtask['id'])->update([
                'status'      => 'succeeded',
                'finished_at' => $now,
                'updated_at'  => $now,
            ]);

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
                'file_size'         => $asset ? (int)$asset['file_size'] : 0,
                'is_sandbox_output' => !empty($res['is_sandbox']) ? 1 : (int)$task['is_sandbox_output'],
                'metadata_json'     => json_encode($res['metadata'] ?? [], JSON_UNESCAPED_UNICODE),
                'created_at'        => $now,
            ]);

            $this->logModelCall($task, $data, true);
            $this->recalculateTaskProgress((int)$task['id'], $eventId);
            $this->publishProgress($taskNo, (int)$task['tenant_id']);
            return ['handled' => true, 'event' => $event];
        }

        if ($event === 'subtask_failed') {
            $subtaskNo = (string)($data['subtask_no'] ?? '');
            $subtask = Db::name('ai_generation_subtask')->where('subtask_no', $subtaskNo)->find();
            if (!$subtask) {
                return ['handled' => false, 'reason' => 'subtask_not_found'];
            }
            if ($subtask['status'] === 'failed') {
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

            $this->appendLog((int)$task['id'], (int)$subtask['id'], $taskNo, $workerId, 'ERROR', 'SUBTASK_FAILED', "[{$errCode}] {$errMsg}");
            $this->logModelCall($task, $data, false);
            $this->recalculateTaskProgress((int)$task['id'], $eventId);
            $this->publishProgress($taskNo, (int)$task['tenant_id']);
            return ['handled' => true, 'event' => $event];
        }

        if ($event === 'task_finished') {
            $this->recalculateTaskProgress((int)$task['id'], $eventId, true);
            $this->publishProgress($taskNo, (int)$task['tenant_id']);
            return ['handled' => true, 'event' => $event];
        }

        return ['handled' => false, 'reason' => 'unknown_event'];
    }

    /**
     * 重新计算任务进度；当全部子任务到达终态时幂等结算积分并写入运营统计
     */
    public function recalculateTaskProgress(int $taskId, string $settlementKey, bool $forceFinalize = false): void
    {
        $task = Db::name('ai_generation_task')->where('id', $taskId)->find();
        if (!$task) {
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
        if ($isTerminal) {
            if ($task['status'] === 'cancelled') {
                $newStatus = 'cancelled';
            } elseif ($succeeded === $total && $total > 0) {
                $newStatus = 'succeeded';
            } elseif ($succeeded > 0 && ($failed > 0 || $cancelled > 0)) {
                $newStatus = 'partial_success';
            } else {
                $newStatus = 'failed';
            }
        } else {
            $newStatus = 'processing';
        }

        $update = [
            'completed_count' => $succeeded,
            'failed_count'    => $failed,
            'progress'        => $isTerminal ? 100 : $progress,
            'status'          => $newStatus,
            'updated_at'      => $now,
        ];
        if ($firstError !== null) {
            $update['error_code'] = $firstErrorCode;
            $update['error_message'] = $firstError;
        }

        if ($isTerminal) {
            $creditService = new CreditService();
            $refundReason = match ($newStatus) {
                'failed'          => '任务执行失败，全额退还冻结积分',
                'partial_success' => "批量任务部分失败（成功 {$succeeded}/{$total}），自动退还失败子任务积分",
                'cancelled'       => "任务已取消（已完成 {$succeeded}/{$total}），退还未执行子任务积分",
                default           => '',
            };
            $settlement = $creditService->settleTask($task['task_no'], $succeededCredits, $refundReason, $settlementKey);
            $update['actual_credits'] = $settlement['actual_credits'];
            $update['refunded_credits'] = $settlement['refunded_credits'];
            $update['finished_at'] = $task['finished_at'] ?: $now;

            Db::name('task_queue_record')->where('task_no', $task['task_no'])->update([
                'status'      => in_array($newStatus, ['succeeded', 'partial_success'], true) ? 'completed' : ($newStatus === 'cancelled' ? 'cancelled' : 'failed'),
                'finished_at' => $now,
                'last_error'  => $firstError,
            ]);

            if (!$settlement['already_settled']) {
                $this->recordDailyStats($task, $succeeded, $settlement['actual_credits']);
            }
        }

        Db::name('ai_generation_task')->where('id', $taskId)->update($update);
    }

    /**
     * 重试任务（批量任务部分失败时，仅重试失败的子任务并补充冻结对应差额积分，已成功的结果完整保留！）
     */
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
        if (!in_array($task['status'], ['failed', 'partial_success', 'cancelled'], true)) {
            throw new BizException('仅失败、部分成功或已取消的任务支持重试', 40920, 409);
        }

        $failedSubtasks = Db::name('ai_generation_subtask')
            ->where('task_id', $task['id'])
            ->whereIn('status', ['failed', 'cancelled'])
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
        Db::transaction(function () use ($task, $userId, $failedSubtasks, $retryCredits, $now) {
            // 若原冻结已结算/释放，则为本次重试重新冻结失败部分的积分
            $creditService = new CreditService();
            $retryTag = 'retry_' . bin2hex(random_bytes(6));

            // 清理原终态冻结记录索引冲突：使用新的冻结任务号或重置原冻结记录
            $oldFreeze = Db::name('credit_freeze')->where('task_no', $task['task_no'])->lock(true)->find();
            if ($oldFreeze && $oldFreeze['status'] !== 'frozen' && $retryCredits > 0) {
                $account = Db::name('credit_account')->where('tenant_id', (int)$task['tenant_id'])->lock(true)->find();
                if ((int)$account['available_credits'] < $retryCredits) {
                    throw new BizException("积分不足以重试失败子任务（需要 {$retryCredits} 积分）", 40200, 402);
                }
                Db::name('credit_account')->where('id', $account['id'])->update([
                    'available_credits' => (int)$account['available_credits'] - $retryCredits,
                    'frozen_credits'    => (int)$account['frozen_credits'] + $retryCredits,
                    'version'           => (int)$account['version'] + 1,
                    'updated_at'        => $now,
                ]);
                Db::name('credit_freeze')->where('id', $oldFreeze['id'])->update([
                    'frozen_amount'   => (int)$oldFreeze['settled_amount'] + $retryCredits,
                    'released_amount' => 0,
                    'status'          => 'frozen',
                    'settled_at'      => null,
                ]);
                Db::name('credit_transaction')->insert([
                    'tx_no'           => IdGenerator::generate('TX'),
                    'idempotency_key' => "retry_freeze:{$task['task_no']}:{$retryTag}",
                    'tenant_id'       => (int)$task['tenant_id'],
                    'user_id'         => $userId,
                    'tx_type'         => 'freeze',
                    'amount'          => -$retryCredits,
                    'balance_before'  => (int)$account['available_credits'],
                    'balance_after'   => (int)$account['available_credits'] - $retryCredits,
                    'frozen_before'   => (int)$account['frozen_credits'],
                    'frozen_after'    => (int)$account['frozen_credits'] + $retryCredits,
                    'ref_type'        => 'task',
                    'ref_no'          => $task['task_no'],
                    'remark'          => "重试任务 {$task['task_no']} 失败子任务重新冻结 {$retryCredits} 积分",
                    'created_at'      => $now,
                ]);
            }

            foreach ($failedSubtasks as $fs) {
                Db::name('ai_generation_subtask')->where('id', $fs['id'])->update([
                    'status'        => 'queued',
                    'error_code'    => null,
                    'error_message' => null,
                    'retry_count'   => (int)$fs['retry_count'] + 1,
                    'updated_at'    => $now,
                ]);
                Db::name('task_retry_record')->insert([
                    'task_id'         => (int)$task['id'],
                    'subtask_id'      => (int)$fs['id'],
                    'attempt_no'      => (int)$fs['retry_count'] + 1,
                    'backoff_seconds' => 0,
                    'reason'          => '用户手动触发重试失败子任务',
                    'scheduled_at'    => $now,
                    'executed_at'     => $now,
                    'status'          => 'executed',
                    'created_at'      => $now,
                ]);
            }

            Db::name('ai_generation_task')->where('id', $task['id'])->update([
                'status'        => 'queued',
                'failed_count'  => 0,
                'error_code'    => null,
                'error_message' => null,
                'finished_at'   => null,
                'updated_at'    => $now,
            ]);
            Db::name('task_queue_record')->where('task_no', $task['task_no'])->update([
                'status'     => 'queued',
                'last_error' => null,
            ]);
        });

        $this->dispatchToRedisQueue((int)$task['id'], true);
        return $this->getTaskDetail((int)$task['tenant_id'], $taskNo, $isAdmin);
    }

    /**
     * 取消任务：写入 Redis 取消标志，标记未完成子任务为 cancelled，并按已完成数量结算/退还剩余积分
     */
    public function cancelTask(int $tenantId, string $taskNo, bool $isAdmin = false): array
    {
        $query = Db::name('ai_generation_task')->where('task_no', $taskNo)->whereNull('deleted_at');
        if (!$isAdmin) {
            $query->where('tenant_id', $tenantId);
        }
        $task = $query->find();
        if (!$task) {
            throw new BizException('任务不存在或无权操作', 40410, 404);
        }
        if (in_array($task['status'], ['succeeded', 'failed', 'cancelled'], true)) {
            throw new BizException('当前任务已结束，无法取消', 40922, 409);
        }

        // 通知 Redis Worker 停止执行后续子任务
        try {
            $prefix = RedisClient::prefix();
            RedisClient::instance()->setex("{$prefix}cancel:{$taskNo}", 3600, '1');
            RedisClient::instance()->zrem("{$prefix}priority", $taskNo);
        } catch (Throwable) {
            // ignore
        }

        $now = date('Y-m-d H:i:s');
        Db::name('ai_generation_subtask')
            ->where('task_id', $task['id'])
            ->whereIn('status', ['queued', 'processing'])
            ->update(['status' => 'cancelled', 'finished_at' => $now, 'updated_at' => $now]);

        Db::name('ai_generation_task')->where('id', $task['id'])->update([
            'status'     => 'cancelled',
            'updated_at' => $now,
        ]);

        $this->recalculateTaskProgress((int)$task['id'], "cancel:{$taskNo}", true);
        $this->publishProgress($taskNo, (int)$task['tenant_id']);
        return $this->getTaskDetail((int)$task['tenant_id'], $taskNo, $isAdmin);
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
        $task['subtasks'] = Db::name('ai_generation_subtask')->where('task_id', $task['id'])->order('seq_index', 'asc')->select()->toArray();
        $task['results'] = Db::name('ai_generation_result')->where('task_id', $task['id'])->order('id', 'asc')->select()->toArray();
        $task['logs'] = Db::name('task_execution_log')->where('task_id', $task['id'])->order('id', 'desc')->limit(30)->select()->toArray();
        $task['credit_transactions'] = Db::name('credit_transaction')
            ->where('tenant_id', (int)$task['tenant_id'])
            ->where('ref_type', 'task')
            ->where('ref_no', $taskNo)
            ->order('id', 'asc')
            ->select()
            ->toArray();

        return $task;
    }

    /**
     * 打包下载任务全部生成结果 ZIP
     */
    public function createResultsZip(int $tenantId, string $taskNo, bool $isAdmin = false): string
    {
        $task = $this->getTaskDetail($tenantId, $taskNo, $isAdmin);
        if (empty($task['results'])) {
            throw new BizException('该任务暂无可下载的生成结果', 40411, 404);
        }
        if (!class_exists(ZipArchive::class)) {
            throw new BizException('服务器未启用 PHP zip 扩展', 50030, 500);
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
        foreach ($task['results'] as $idx => $res) {
            $asset = $res['asset_file_id'] ? Db::name('asset_file')->where('id', $res['asset_file_id'])->find() : null;
            if (!$asset) {
                continue;
            }
            $abs = $storage->getAbsolutePath($asset['storage_key']);
            if (!is_file($abs)) {
                continue;
            }
            $ext = $asset['extension'] ?: 'png';
            $prefix = $res['sku_code'] ? ($res['sku_code'] . '_') : sprintf('%02d_', $idx + 1);
            $label = preg_replace('/[^\p{L}\p{N}_\-]/u', '_', (string)($res['slot_label'] ?: 'result'));
            $zip->addFile($abs, "{$prefix}{$label}.{$ext}");
            $added++;
        }
        $zip->close();

        if ($added === 0) {
            @unlink($zipPath);
            throw new BizException('结果文件均已丢失，无法打包下载', 40412, 404);
        }
        return $zipPath;
    }

    private function buildSubtasksSpec(string $taskType, string $prompt, array $payload, string $resolution, string $aspectRatio): array
    {
        $specs = [];

        if ($taskType === 'product_set') {
            $slots = (array)($payload['slots'] ?? []);
            if (empty($slots)) {
                // 智能配置默认 5 张电商套图结构
                $platform = (string)($payload['platform'] ?? 'TikTok Shop');
                $market = (string)($payload['market'] ?? '中国');
                $style = (string)($payload['style'] ?? '高级轻奢');
                $slots = [
                    ['slot_type' => 'main', 'slot_label' => '主图', 'prompt' => "{$prompt}。高点击率电商主图，主体居中突出，{$style}风格，适配{$platform} {$market}市场"],
                    ['slot_type' => 'selling_point', 'slot_label' => '卖点图', 'prompt' => "{$prompt}。核心卖点可视化拆解，细节工艺微距展示，{$style}风格"],
                    ['slot_type' => 'scene', 'slot_label' => '场景图', 'prompt' => "{$prompt}。真实高品质使用场景氛围图，符合{$market}消费者审美，{$style}风格"],
                    ['slot_type' => 'model', 'slot_label' => '模特展示图', 'prompt' => "{$prompt}。专业模特上身/手持展示图，自然光影与比例，{$style}风格"],
                    ['slot_type' => 'promo', 'slot_label' => '促销图', 'prompt' => "{$prompt}。高转化营销促销海报构图，预留清晰文案留白区，{$style}风格"],
                ];
            }
            foreach ($slots as $idx => $slot) {
                $specs[] = [
                    'slot_type'  => (string)($slot['slot_type'] ?? 'main'),
                    'slot_label' => (string)($slot['slot_label'] ?? ('套图_' . ($idx + 1))),
                    'prompt'     => trim((string)($slot['prompt'] ?? $prompt)),
                    'params'     => [
                        'resolution'   => $resolution,
                        'aspect_ratio' => (string)($slot['aspect_ratio'] ?? $aspectRatio),
                        'platform'     => $payload['platform'] ?? '',
                        'market'       => $payload['market'] ?? '',
                        'language'     => $payload['language'] ?? '中文',
                        'style'        => $payload['style'] ?? '',
                    ],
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
            $width = (int)($payload['width'] ?? 750);
            $sectionHeight = (int)($payload['section_height'] ?? 1000);
            foreach ($sections as $idx => $sec) {
                $label = (string)($sec['label'] ?? ('详情模块_' . ($idx + 1)));
                $secPrompt = trim((string)($sec['prompt'] ?? "{$prompt}。详情长图第" . ($idx + 1) . "屏：{$label}，排版清晰，商业级电商视觉"));
                $specs[] = [
                    'slot_type'  => 'detail_section',
                    'slot_label' => $label,
                    'prompt'     => $secPrompt,
                    'params'     => [
                        'resolution'     => $resolution,
                        'aspect_ratio'   => '3:4',
                        'width'          => $width,
                        'section_height' => $sectionHeight,
                        'language'       => $payload['language'] ?? '中文',
                        'section_type'   => $sec['type'] ?? 'feature',
                    ],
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
            foreach ($skus as $idx => $sku) {
                $skuCode = trim((string)($sku['sku_code'] ?? ('SKU-' . ($idx + 1))));
                $color = trim((string)($sku['color'] ?? '标准色'));
                $size = trim((string)($sku['size'] ?? '均码'));
                $specText = trim((string)($sku['spec'] ?? ''));
                $skuPrompt = "{$prompt}。严格保持原商品核心版型、结构与品牌细节一致，绝对不可随意改变款式；SKU编码:{$skuCode}，颜色:{$color}，尺码:{$size}" . ($specText ? "，规格:{$specText}" : '');
                $specs[] = [
                    'slot_type'  => 'sku',
                    'slot_label' => "{$skuCode}_{$color}_{$size}",
                    'sku_code'   => $skuCode,
                    'prompt'     => $skuPrompt,
                    'params'     => [
                        'resolution'      => $resolution,
                        'aspect_ratio'    => $aspectRatio,
                        'sku_code'        => $skuCode,
                        'color'           => $color,
                        'size'            => $size,
                        'spec'            => $specText,
                        'preserve_layout' => true,
                    ],
                ];
            }
            return $specs;
        }

        if ($taskType === 'video_gen') {
            $specs[] = [
                'slot_type'  => 'video',
                'slot_label' => 'AI商品展示视频',
                'prompt'     => $prompt,
                'params'     => [
                    'resolution'   => $resolution,
                    'aspect_ratio' => $aspectRatio,
                    'duration'     => (int)($payload['duration'] ?? 5),
                    'video_mode'   => (string)($payload['video_mode'] ?? 'image_to_video'),
                ],
            ];
            return $specs;
        }

        // image_gen / replicate
        $count = max(1, min(8, (int)($payload['count'] ?? 1)));
        for ($i = 0; $i < $count; $i++) {
            $specs[] = [
                'slot_type'  => $taskType === 'replicate' ? 'replicate' : 'main',
                'slot_label' => ($taskType === 'replicate' ? '复刻创意_' : '生成图_') . ($i + 1),
                'prompt'     => $prompt,
                'params'     => [
                    'resolution'   => $resolution,
                    'aspect_ratio' => $aspectRatio,
                    'quality'      => (string)($payload['quality'] ?? 'high'),
                    'seed_offset'  => $i,
                ],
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

    private function appendLog(int $taskId, ?int $subtaskId, string $taskNo, string $workerId, string $level, string $event, string $msg): void
    {
        Db::name('task_execution_log')->insert([
            'task_id'    => $taskId,
            'subtask_id' => $subtaskId,
            'task_no'    => $taskNo,
            'worker_id'  => $workerId,
            'level'      => $level,
            'event'      => $event,
            'message'    => $msg,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function logModelCall(array $task, array $data, bool $ok): void
    {
        $cost = (float)($data['estimated_cost'] ?? 0);
        $latency = (int)($data['latency_ms'] ?? 0);
        $providerCode = (string)($data['provider_code'] ?? 'unknown');
        Db::name('ai_model_call_log')->insert([
            'tenant_id'        => (int)$task['tenant_id'],
            'user_id'          => (int)$task['user_id'],
            'task_no'          => $task['task_no'],
            'provider_code'    => $providerCode,
            'model_code'       => $task['model_code'],
            'call_type'        => $task['task_type'] === 'video_gen' ? 'video_gen' : 'image_gen',
            'request_payload'  => json_encode(['subtask_no' => $data['subtask_no'] ?? null]),
            'response_summary' => json_encode(['status' => $ok ? 'ok' : 'failed']),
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

    private function recordDailyStats(array $task, int $succeededCount, int $actualCredits): void
    {
        $today = date('Y-m-d');
        $isVideo = $task['task_type'] === 'video_gen';
        $imgDelta = $isVideo ? 0 : $succeededCount;
        $vidDelta = $isVideo ? $succeededCount : 0;
        $taskSuccess = $succeededCount > 0 ? 1 : 0;

        Db::execute(
            "INSERT INTO statistics_daily (stat_date, tasks_total, tasks_succeeded, images_generated, videos_generated, credits_consumed)
             VALUES (?, 1, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               tasks_total = tasks_total + 1,
               tasks_succeeded = tasks_succeeded + VALUES(tasks_succeeded),
               images_generated = images_generated + VALUES(images_generated),
               videos_generated = videos_generated + VALUES(videos_generated),
               credits_consumed = credits_consumed + VALUES(credits_consumed)",
            [$today, $taskSuccess, $imgDelta, $vidDelta, $actualCredits]
        );

        Db::execute(
            "INSERT INTO statistics_tenant_usage (stat_date, tenant_id, tasks_count, images_count, videos_count, credits_consumed)
             VALUES (?, ?, 1, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               tasks_count = tasks_count + 1,
               images_count = images_count + VALUES(images_count),
               videos_count = videos_count + VALUES(videos_count),
               credits_consumed = credits_consumed + VALUES(credits_consumed)",
            [$today, (int)$task['tenant_id'], $imgDelta, $vidDelta, $actualCredits]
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
            // ignore
        }
    }
}
