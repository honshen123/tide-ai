<?php
declare(strict_types=1);

/**
 * P1-001: 数据库 Outbox 可靠投递 Dispatcher 进程
 * 用法: php backend/app/queue/outbox_dispatcher.php [--once]
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
\app\common\EnvLoader::load();

$app = new \think\App();
$app->initialize();

$once = in_array('--once', $argv ?? [], true);
$svc = new \app\service\TaskQueueService();

do {
    $res = $svc->processPendingOutbox(50);
    if ($res['scanned'] > 0 || $once) {
        echo sprintf(
            "[OutboxDispatcher] %s scanned=%d dispatched=%d failed=%d\n",
            date('Y-m-d H:i:s'),
            $res['scanned'],
            $res['dispatched'],
            $res['failed']
        );
    }
    if (!$once) {
        sleep(3);
    }
} while (!$once);
