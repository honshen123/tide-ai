<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use app\common\BizException;
use app\service\DownloadTokenService;
use app\service\TaskQueueService;
use think\facade\Db;
use think\Request;
use think\Response;

class TaskController
{
    public function index(Request $request): Response
    {
        $tenantId = (int)$request->tenantId;
        $page = max(1, (int)$request->get('page', 1));
        $pageSize = max(1, min(50, (int)$request->get('page_size', 15)));

        $query = Db::name('ai_generation_task')
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at');

        if ($type = trim((string)$request->get('task_type', ''))) {
            $query->where('task_type', $type);
        }
        if ($status = trim((string)$request->get('status', ''))) {
            $query->where('status', $status);
        }
        if ($keyword = trim((string)$request->get('keyword', ''))) {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('task_no', "%{$keyword}%")->whereOrLike('title', "%{$keyword}%");
            });
        }

        $total = (int)(clone $query)->count();
        $items = $query->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        $taskIds = array_column($items, 'id');
        $resMap = [];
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
                $resMap[(int)$r['task_id']][] = $r;
            }
        }
        foreach ($items as &$item) {
            $item['results'] = $resMap[(int)$item['id']] ?? [];
        }
        unset($item);

        return ApiResponse::paginated($items, $total, $page, $pageSize);
    }

    public function show(Request $request, string $id): Response
    {
        $detail = (new TaskQueueService())->getTaskDetail((int)$request->tenantId, $id, false);
        return ApiResponse::success($detail);
    }

    public function results(Request $request, string $id): Response
    {
        $detail = (new TaskQueueService())->getTaskDetail((int)$request->tenantId, $id, false);
        return ApiResponse::success($detail['results']);
    }

    public function retry(Request $request, string $id): Response
    {
        $detail = (new TaskQueueService())->retryTask((int)$request->tenantId, (int)$request->userId, $id, false);
        return ApiResponse::success($detail, '已重新加入队列');
    }

    public function cancel(Request $request, string $id): Response
    {
        $detail = (new TaskQueueService())->cancelTask((int)$request->tenantId, $id, false, (int)$request->userId);
        return ApiResponse::success($detail, '任务已取消');
    }

    public function regenerateSubtask(Request $request, string $id, int $subId): Response
    {
        $overridePrompt = $request->post('prompt') ? (string)$request->post('prompt') : null;
        $res = (new TaskQueueService())->regenerateSubtask((int)$request->tenantId, (int)$request->userId, $id, $subId, $overridePrompt);
        return ApiResponse::success($res, '已提交单张重新生成任务', 201);
    }

    public function batchRetry(Request $request): Response
    {
        $taskNos = array_values(array_filter(array_map('strval', (array)$request->post('task_nos', []))));
        if (empty($taskNos)) {
            throw new BizException('请选择要重试的任务', 42235, 422);
        }
        $svc = new TaskQueueService();
        $ok = [];
        $errors = [];
        foreach ($taskNos as $no) {
            try {
                $svc->retryTask((int)$request->tenantId, (int)$request->userId, $no, false);
                $ok[] = $no;
            } catch (\Throwable $e) {
                $errors[$no] = $e->getMessage();
            }
        }
        return ApiResponse::success(['retried' => $ok, 'errors' => $errors]);
    }

    public function batchDelete(Request $request): Response
    {
        $taskNos = array_values(array_filter(array_map('strval', (array)$request->post('task_nos', []))));
        if (empty($taskNos)) {
            throw new BizException('请选择要删除的任务', 42236, 422);
        }
        // 仅允许删除已终态的任务（防止删除正在执行或等待退款的任务）
        $count = Db::name('ai_generation_task')
            ->where('tenant_id', (int)$request->tenantId)
            ->whereIn('task_no', $taskNos)
            ->whereIn('status', ['succeeded', 'partial_success', 'failed', 'cancelled'])
            ->update(['deleted_at' => date('Y-m-d H:i:s')]);
        return ApiResponse::success(['deleted_count' => $count], "已删除 {$count} 条已结束的任务记录");
    }

    public function replaceResultAsset(Request $request, string $id, int $resultId): Response
    {
        $assetFileId = (int)$request->post('asset_file_id', 0);
        if ($assetFileId <= 0) {
            throw new BizException('请提供有效的素材 ID', 42237, 422);
        }
        $detail = (new TaskQueueService())->replaceResultAsset((int)$request->tenantId, $id, $resultId, $assetFileId);
        return ApiResponse::success($detail, '已更新该屏素材并同步刷新完整长图');
    }

    public function downloadZip(Request $request, string $id): Response
    {
        $zipPath = (new TaskQueueService())->createResultsZip((int)$request->tenantId, $id, false);
        return download($zipPath, "{$id}_results.zip");
    }

    /**
     * P1-012: 签发任务 ZIP 一次性下载凭证
     */
    public function createDownloadToken(Request $request, string $id): Response
    {
        (new TaskQueueService())->getTaskDetail((int)$request->tenantId, $id, false);
        $issued = (new DownloadTokenService())->issue((int)$request->tenantId, (int)$request->userId, 'task_zip', $id, 60, 1);
        return ApiResponse::success([
            'token_id'     => $issued['token_id'],
            'token'        => $issued['token'],
            'expires_at'   => $issued['expires_at'],
            'download_url' => "/api/v1/downloads/task/{$id}?dt={$issued['token']}",
        ]);
    }

    public function serveSignedZip(Request $request, string $id): Response
    {
        $dt = (string)$request->get('dt', '');
        $claim = (new DownloadTokenService())->consume($dt, 'task_zip', $id);
        $zipPath = (new TaskQueueService())->createResultsZip($claim['tenant_id'], $id, false);
        return download($zipPath, "{$id}_results.zip");
    }

    /**
     * P1-012: 签发短时 SSE 流授权凭证（取代 URL 传递长期 JWT）
     */
    public function createStreamToken(Request $request): Response
    {
        $issued = (new DownloadTokenService())->issue((int)$request->tenantId, (int)$request->userId, 'task_stream', 'tenant_' . $request->tenantId, 120, 3);
        return ApiResponse::success([
            'token'      => $issued['token'],
            'expires_at' => $issued['expires_at'],
            'stream_url' => "/api/v1/tasks/stream?st={$issued['token']}&tid={$request->tenantId}",
        ]);
    }

    /**
     * SSE 实时推送当前租户活跃任务进度（使用短时 st 授权凭证而非长期 JWT）
     */
    public function stream(Request $request): void
    {
        $st = (string)$request->get('st', '');
        $tid = (int)$request->get('tid', 0);
        $claim = (new DownloadTokenService())->consume($st, 'task_stream', 'tenant_' . $tid);
        $tenantId = (int)$claim['tenant_id'];
        $taskNo = trim((string)$request->get('task_no', ''));
        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');
        header('Access-Control-Allow-Origin: ' . ($request->header('origin') ?: '*'));

        $endAt = time() + 20;
        $lastHash = '';
        while (time() < $endAt) {
            if (connection_aborted()) {
                break;
            }
            $q = Db::name('ai_generation_task')
                ->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')
                ->field('task_no,status,progress,completed_count,failed_count,total_count,actual_credits,refunded_credits,error_message,updated_at');
            if ($taskNo !== '') {
                $q->where('task_no', $taskNo);
            } else {
                $q->order('id', 'desc')->limit(15);
            }
            $rows = $q->select()->toArray();
            $payload = json_encode(['tasks' => $rows, 'ts' => time()], JSON_UNESCAPED_UNICODE);
            $hash = md5($payload);
            if ($hash !== $lastHash) {
                echo "event: progress\n";
                echo "data: {$payload}\n\n";
                @ob_flush();
                @flush();
                $lastHash = $hash;
            }
            if ($taskNo !== '' && !empty($rows) && in_array($rows[0]['status'], ['succeeded', 'partial_success', 'failed', 'cancelled'], true)) {
                echo "event: done\ndata: {$payload}\n\n";
                @ob_flush();
                @flush();
                break;
            }
            usleep(800000);
        }
        exit;
    }
}
