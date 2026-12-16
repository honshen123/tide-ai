<?php
declare(strict_types=1);

namespace app\service;

use app\common\BizException;
use app\common\RedisClient;
use GuzzleHttp\Client;
use think\facade\Db;
use Throwable;

class OpsAlertService
{
    /**
     * 实时巡检生产关键指标：Redis 队列积压、近 1 小时失败率、死信 Outbox、未配置模型、内容安全拦截数
     */
    public function inspectHealthAndAlerts(): array
    {
        $cfgRows = Db::name('system_config')
            ->whereIn('config_group', ['alert', 'safety'])
            ->select()
            ->toArray();
        $cfg = [];
        foreach ($cfgRows as $r) {
            $cfg[$r['config_key']] = (string)$r['config_value'];
        }

        $backlogThreshold = max(1, (int)($cfg['alert_queue_backlog_threshold'] ?? 100));
        $failureRateThreshold = max(1, (int)($cfg['alert_failure_rate_threshold'] ?? 20));
        $webhookUrl = trim((string)($cfg['alert_webhook_url'] ?? ''));

        $queueBacklog = 0;
        $redisOk = false;
        try {
            $redis = RedisClient::instance();
            $queueBacklog = (int)$redis->zcard('tide:queue:tasks:ready')
                + (int)$redis->llen('tide:queue:tasks')
                + (int)$redis->hlen('tide:queue:leases');
            $redisOk = true;
        } catch (Throwable) {
            $redisOk = false;
        }

        $oneHourAgo = date('Y-m-d H:i:s', time() - 3600);
        $recentTotal = (int)Db::name('ai_generation_task')->where('created_at', '>=', $oneHourAgo)->count();
        $recentFailed = (int)Db::name('ai_generation_task')
            ->where('created_at', '>=', $oneHourAgo)
            ->where('status', 'failed')
            ->count();
        $failureRate = $recentTotal > 0 ? round(($recentFailed / $recentTotal) * 100, 2) : 0.0;

        $deadOutbox = (int)Db::name('task_outbox')->where('status', 'dead')->count();
        $safetyBlocked24h = (int)Db::name('content_safety_audit')
            ->where('created_at', '>=', date('Y-m-d H:i:s', time() - 86400))
            ->count();

        $alerts = [];
        if (!$redisOk) {
            $alerts[] = ['level' => 'critical', 'code' => 'REDIS_UNREACHABLE', 'message' => 'Redis 任务队列连接异常，请立即检查缓存与队列服务'];
        }
        if ($queueBacklog >= $backlogThreshold) {
            $alerts[] = ['level' => 'warning', 'code' => 'QUEUE_BACKLOG_HIGH', 'message' => "队列积压 {$queueBacklog} 条，已超过告警阈值 {$backlogThreshold}"];
        }
        if ($recentTotal >= 5 && $failureRate >= $failureRateThreshold) {
            $alerts[] = ['level' => 'critical', 'code' => 'FAILURE_RATE_HIGH', 'message' => "近 1 小时任务失败率 {$failureRate}%（{$recentFailed}/{$recentTotal}），超过阈值 {$failureRateThreshold}%"];
        }
        if ($deadOutbox > 0) {
            $alerts[] = ['level' => 'warning', 'code' => 'OUTBOX_DEAD_LETTER', 'message' => "存在 {$deadOutbox} 条 Outbox 死信事件待人工恢复"];
        }

        return [
            'alert_enabled'        => !in_array(strtolower($cfg['alert_enabled'] ?? '1'), ['0', 'false', 'off'], true),
            'safety_enabled'       => !in_array(strtolower($cfg['content_safety_enabled'] ?? '1'), ['0', 'false', 'off'], true),
            'webhook_configured'   => $webhookUrl !== '',
            'webhook_url_masked'   => $webhookUrl !== '' ? (substr($webhookUrl, 0, 28) . '****') : '',
            'thresholds'           => [
                'queue_backlog' => $backlogThreshold,
                'failure_rate'  => $failureRateThreshold,
            ],
            'metrics'              => [
                'redis_ok'           => $redisOk,
                'queue_backlog'      => $queueBacklog,
                'recent_1h_tasks'    => $recentTotal,
                'recent_1h_failed'   => $recentFailed,
                'failure_rate_pct'   => $failureRate,
                'dead_outbox_count'  => $deadOutbox,
                'safety_blocked_24h' => $safetyBlocked24h,
            ],
            'active_alerts'        => $alerts,
            'safety_audit_logs'    => (new ContentSafetyService())->listAuditLogs(50),
        ];
    }

    /**
     * 发送测试告警到管理员配置的 HTTPS Webhook（禁止内网 SSRF）
     */
    public function sendTestAlert(int $adminUserId): array
    {
        $webhookUrl = trim((string)(Db::name('system_config')->where('config_key', 'alert_webhook_url')->value('config_value') ?? ''));
        if ($webhookUrl === '') {
            throw new BizException('尚未配置生产告警 Webhook 地址，请先在下方系统配置中填写 alert_webhook_url（HTTPS）并保存', 42291, 422);
        }

        $parsed = parse_url($webhookUrl);
        $scheme = strtolower((string)($parsed['scheme'] ?? ''));
        $host = strtolower((string)($parsed['host'] ?? ''));
        if ($scheme !== 'https' || $host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            throw new BizException('告警 Webhook 仅允许公网 HTTPS 地址，禁止指向本机或内网', 42292, 422);
        }
        $ip = gethostbyname($host);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw new BizException('告警 Webhook 目标解析为内网或保留地址，已拦截（SSRF 防护）', 42293, 422);
        }

        $payload = [
            'msg_type' => 'text',
            'msgtype'  => 'text',
            'content'  => ['text' => '[TIDE AI 生产告警测试] 告警通道连通性测试成功 · ' . date('Y-m-d H:i:s')],
            'text'     => ['content' => '[TIDE AI 生产告警测试] 告警通道连通性测试成功 · ' . date('Y-m-d H:i:s')],
        ];

        try {
            $client = new Client(['timeout' => 6, 'http_errors' => false, 'allow_redirects' => false]);
            $resp = $client->post($webhookUrl, ['json' => $payload]);
            $code = $resp->getStatusCode();
            if ($code < 200 || $code >= 300) {
                throw new BizException("告警 Webhook 返回异常状态码 HTTP {$code}", 50290, 502);
            }
        } catch (BizException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new BizException('发送测试告警失败：' . $e->getMessage(), 50291, 502);
        }

        return [
            'sent'      => true,
            'sent_by'   => $adminUserId,
            'sent_at'   => date('Y-m-d H:i:s'),
        ];
    }
}
