<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\IdGenerator;
use think\facade\Db;
use Throwable;

/** One atomic admission for 1-8 catalog products, one ordinary visual task per product. */
final class VisualBatchService
{
    public const VERSION = '1.3.1';
    private const TERMINAL = ['succeeded', 'partial_success', 'failed', 'cancelled', 'refunded', 'deleted'];

    public static function normalize(array $input): array
    {
        $options = VisualProPlanner::catalog();
        $settings = $input['settings'] ?? null;
        if (!is_array($settings)) self::invalid('缺少生产设置');
        $model = VisualCatalogService::positiveInt($settings['model_id'] ?? null);
        $resolution = VisualCatalogService::text($settings, 'resolution', 8);
        $ratio = VisualCatalogService::text($settings, 'aspect_ratio', 8);
        $slots = $settings['slots'] ?? null;
        if (!in_array($resolution, $options['resolutions'], true) || !in_array($ratio, $options['ratios'], true)
            || !is_array($slots) || !array_is_list($slots) || count($slots) < 1 || count($slots) > 8) self::invalid('请选择有效的分辨率、比例和分镜');
        $selected = [];
        foreach ($slots as $slot) {
            if (!is_string($slot) || !in_array($slot, array_column($options['slots'], 'code'), true) || in_array($slot, $selected, true)) self::invalid('分镜无效或重复');
            $selected[] = $slot;
        }
        $cleanSettings = ['model_id' => $model, 'resolution' => $resolution, 'aspect_ratio' => $ratio, 'slots' => $selected];
        foreach (['platform' => 32, 'market' => 80, 'language' => 40] as $key => $length) {
            $value = VisualCatalogService::text($settings, $key, $length, false);
            if ($value !== '') {
                if ($key === 'platform' && !in_array($value, array_column($options['platforms'], 'code'), true)) self::invalid('目标渠道无效');
                $cleanSettings[$key] = $value;
            }
        }
        return ['title' => VisualCatalogService::text($input, 'title', 100),
            'product_ids' => VisualCatalogService::ids($input['product_ids'] ?? null, 8), 'settings' => $cleanSettings];
    }

    private static function hash(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function preview(int $tenantId, array $input): array
    {
        return $this->compile($tenantId, self::normalize($input));
    }

    private function compile(int $tenantId, array $request): array
    {
        $catalog = new VisualCatalogService();
        $visual = new VisualProService();
        $items = [];
        $commitments = [];
        $total = 0;
        $planned = 0;
        $available = (new CreditService())->getAccount($tenantId)['available_credits'];
        foreach ($request['product_ids'] as $id) {
            $resolved = $catalog->resolveProduct($tenantId, $id, $request['settings']);
            $plan = $visual->preview($tenantId, $resolved['brief']);
            $source = $resolved['source'];
            $quote = $plan['quote'];
            $items[] = ['source' => $source, 'plan' => $plan];
            $commitments[] = ['source' => $source, 'fingerprint' => $plan['fingerprint'],
                'price_version' => $quote['price_version'], 'total_credits' => $quote['total_credits'], 'is_sandbox' => $quote['is_sandbox']];
            $total += (int)$quote['total_credits'];
            $planned += count($plan['slots']);
        }
        return [
            'version' => self::VERSION, 'request' => $request,
            'fingerprint' => self::hash([self::VERSION, $request, $commitments]), 'items' => $items,
            'total_credits' => $total, 'available_credits' => $available, 'sufficient' => $available >= $total,
            'planned_count' => $planned,
        ];
    }

    public function submit(int $tenantId, int $userId, array $input, string $idem): array
    {
        if (!preg_match('/^vbatch_[A-Za-z0-9_-]{8,80}$/D', $idem)) self::invalid('缺少批次提交幂等键');
        $request = self::normalize($input);
        $fingerprint = $input['fingerprint'] ?? null;
        $expected = $input['expected_credits'] ?? null;
        if (!is_string($fingerprint) || !preg_match('/^[0-9a-f]{64}$/D', $fingerprint) || !is_int($expected) || $expected <= 0) self::invalid('缺少有效的报价确认');
        $requestHash = self::hash($request);
        $admitted = Db::transaction(function () use ($tenantId, $userId, $request, $requestHash, $fingerprint, $expected, $idem) {
            // Prevent duplicate admissions and concurrent catalog edits. Nested task writes
            // share this DB transaction, including balances, freezes, tasks and outbox.
            Db::name('sys_tenant')->where('id', $tenantId)->lock(true)->find();
            $existing = Db::name('visual_pro_batch')->where('tenant_id', $tenantId)->where('idempotency_key', $idem)->lock(true)->find();
            if ($existing) {
                if ($existing['fingerprint'] !== $fingerprint || $existing['request_hash'] !== $requestHash || (int)$existing['estimated_credits'] !== $expected) {
                    throw new BizException('该幂等键已用于另一批生产任务', 40965, 409);
                }
                return ['batch_no' => $existing['batch_no'], 'duplicated' => true, 'events' => []];
            }
            $compiled = $this->compile($tenantId, $request);
            if (!hash_equals($compiled['fingerprint'], $fingerprint) || $compiled['total_credits'] !== $expected) {
                throw new BizException('商品、品牌规范或价格已变化，请重新规划批次', 40966, 409);
            }
            if (!$compiled['sufficient']) throw new BizException('整批可用积分不足，未创建任何任务', 40202, 402);
            $batchNo = IdGenerator::generate('VPB');
            $batchId = (int)Db::name('visual_pro_batch')->insertGetId([
                'batch_no' => $batchNo, 'tenant_id' => $tenantId, 'user_id' => $userId, 'title' => $request['title'],
                'idempotency_key' => $idem, 'request_hash' => $requestHash, 'fingerprint' => $fingerprint,
                'product_count' => count($request['product_ids']), 'planned_count' => $compiled['planned_count'],
                'estimated_credits' => $expected, 'settings_json' => json_encode($request['settings'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
            $events = [];
            $visual = new VisualProService();
            foreach ($compiled['items'] as $seq => $item) {
                $source = $item['source'];
                $plan = $item['plan'];
                // Unique internal child key. No Redis publication until the entire
                // parent transaction has committed.
                $childKey = 'vpro_b_' . hash('sha256', $batchNo . ':' . $seq);
                $created = $visual->createFromPlan($tenantId, $userId, $plan, $childKey, $source + ['batch_no' => $batchNo, 'sequence' => $seq + 1], true);
                if ($created['duplicated'] || empty($created['outbox_event_id'])) {
                    throw new BizException('批次子任务编号冲突，整批未提交', 40967, 409);
                }
                $events[] = $created['outbox_event_id'];
                Db::name('visual_pro_batch_item')->insert($source + [
                    'tenant_id' => $tenantId, 'batch_id' => $batchId, 'seq_index' => $seq,
                    'task_no' => $created['task']['task_no'], 'planned_count' => count($plan['slots']),
                    'estimated_credits' => (int)$plan['quote']['total_credits'],
                ]);
            }
            return ['batch_no' => $batchNo, 'duplicated' => false, 'events' => $events];
        });
        $queue = new TaskQueueService();
        foreach ($admitted['events'] as $event) {
            try { $queue->dispatchOutboxEvent($event); } catch (Throwable) {
                // Committed outbox will retry via the existing dispatcher.
            }
        }
        return ['duplicated' => $admitted['duplicated'], 'batch' => $this->detail($tenantId, $admitted['batch_no'])];
    }

    public function history(int $tenantId, int $page): array
    {
        $query = Db::name('visual_pro_batch')->where('tenant_id', $tenantId);
        $total = (int)(clone $query)->count();
        $rows = $query->field('batch_no,title,product_count,planned_count,estimated_credits,created_at')->order('id', 'desc')->page($page, 15)->select()->toArray();
        return ['items' => $rows, 'total' => $total, 'page' => $page, 'page_size' => 15];
    }

    public function detail(int $tenantId, string $batchNo): array
    {
        $batch = Db::name('visual_pro_batch')->where('tenant_id', $tenantId)->where('batch_no', $batchNo)->find();
        if (!$batch) throw new BizException('生产批次不存在或无权访问', 40462, 404);
        $items = Db::name('visual_pro_batch_item')->where('tenant_id', $tenantId)->where('batch_id', $batch['id'])->order('seq_index')->select()->toArray();
        $taskNos = array_column($items, 'task_no');
        $tasks = $taskNos ? Db::name('ai_generation_task')->where('tenant_id', $tenantId)->whereIn('task_no', $taskNos)
            ->field('task_no,status,total_count,completed_count,failed_count,progress,actual_credits,refunded_credits,is_sandbox_output,deleted_at')->select()->toArray() : [];
        $byNo = array_column($tasks, null, 'task_no');
        $completed = 0;
        $failed = 0;
        $actual = 0;
        $refunded = 0;
        $terminal = 0;
        foreach ($items as &$item) {
            $task = $byNo[$item['task_no']] ?? null;
            $item['status'] = !$task || $task['deleted_at'] ? 'deleted' : $task['status'];
            $item['completed_count'] = (int)($task['completed_count'] ?? 0);
            $item['failed_count'] = (int)($task['failed_count'] ?? 0);
            $item['actual_credits'] = (int)($task['actual_credits'] ?? 0);
            $item['refunded_credits'] = (int)($task['refunded_credits'] ?? 0);
            $item['is_sandbox_output'] = (bool)($task['is_sandbox_output'] ?? true);
            $completed += $item['completed_count'];
            $failed += $item['failed_count'];
            $actual += $item['actual_credits'];
            $refunded += $item['refunded_credits'];
            if (in_array($item['status'], self::TERMINAL, true)) $terminal++;
            unset($item['tenant_id'], $item['batch_id'], $item['id']);
        }
        unset($item);
        return [
            'batch_no' => $batch['batch_no'], 'title' => $batch['title'], 'created_at' => $batch['created_at'],
            'product_count' => (int)$batch['product_count'], 'planned_count' => (int)$batch['planned_count'],
            'estimated_credits' => (int)$batch['estimated_credits'], 'completed_count' => $completed, 'failed_count' => $failed,
            'actual_credits' => $actual, 'refunded_credits' => $refunded,
            'all_terminal' => $terminal === count($items), 'items' => $items,
        ];
    }

    private static function invalid(string $message): never { throw new BizException($message, 42265, 422); }
}
