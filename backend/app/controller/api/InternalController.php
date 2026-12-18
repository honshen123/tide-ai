<?php
declare(strict_types=1);

namespace app\controller\api;

use app\common\ApiResponse;
use app\common\RedisClient;
use app\common\ServiceAuth;
use app\service\TaskQueueService;
use think\facade\Db;
use think\Request;
use think\Response;
use Throwable;

class InternalController
{
    public function health(): Response
    {
        $dbOk = false;
        try {
            Db::query('SELECT 1');
            $dbOk = true;
        } catch (Throwable) {
        }
        $redisOk = RedisClient::ping();

        return ApiResponse::success([
            'service' => 'tide-ai-backend',
            'status'  => ($dbOk && $redisOk) ? 'healthy' : 'degraded',
            'mysql'   => $dbOk,
            'redis'   => $redisOk,
            'time'    => date('Y-m-d H:i:s'),
        ]);
    }

    public function workerCallback(Request $request): Response
    {
        $rawBody = $request->getInput();
        // P0-001: 强制验证内部服务 HMAC-SHA256 签名 + 时间窗 + Redis Nonce 防重放
        ServiceAuth::verifyIncomingRequest($request, $rawBody);
        $res = (new TaskQueueService())->handleVerifiedWorkerCallback($rawBody);
        return ApiResponse::success($res);
    }

    public function workerHeartbeat(Request $request): Response
    {
        $rawBody = $request->getInput();
        ServiceAuth::verifyIncomingRequest($request, $rawBody);
        $data = json_decode($rawBody, true) ?: [];
        $workerId = (string)($data['worker_id'] ?? 'worker-01');
        $now = date('Y-m-d H:i:s');
        Db::execute(
            "INSERT INTO task_worker (worker_id, hostname, concurrency, active_jobs, processed_total, failed_total, status, last_heartbeat_at, started_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               hostname = VALUES(hostname),
               concurrency = VALUES(concurrency),
               active_jobs = VALUES(active_jobs),
               processed_total = VALUES(processed_total),
               failed_total = VALUES(failed_total),
               status = VALUES(status),
               last_heartbeat_at = VALUES(last_heartbeat_at)",
            [
                $workerId,
                (string)($data['hostname'] ?? 'localhost'),
                (int)($data['concurrency'] ?? 4),
                (int)($data['active_jobs'] ?? 0),
                (int)($data['processed_total'] ?? 0),
                (int)($data['failed_total'] ?? 0),
                (string)($data['status'] ?? 'online'),
                $now,
                $now,
            ]
        );
        return ApiResponse::success(['ok' => true]);
    }

    public function openapi(): Response
    {
        $specPath = dirname(__DIR__, 4) . '/docs/api/openapi.json';
        if (is_file($specPath)) {
            $content = file_get_contents($specPath);
            return Response::create($content, 'json', 200)->contentType('application/json');
        }
        return json([
            'openapi' => '3.0.3',
            'info'    => [
                'title'   => 'TIDE 潮汐 AI 电商内容工作台 API',
                'version' => '1.3.1',
            ],
            'servers' => [['url' => '/api/v1']],
        ]);
    }
}
