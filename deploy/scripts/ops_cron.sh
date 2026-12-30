#!/usr/bin/env bash
# TIDE 潮汐 AI 电商内容工作台 - 生产环境定时运维脚本
#
# 推荐 Crontab 配置（宿主机 crontab -e）：
#   */5 * * * *  /opt/tide-ai/deploy/scripts/ops_cron.sh alert      >> /var/log/tide-ops-alert.log 2>&1
#   */5 * * * *  /opt/tide-ai/deploy/scripts/ops_cron.sh reconcile  >> /var/log/tide-ops-reconcile.log 2>&1
#   0   2 * * *  /opt/tide-ai/deploy/scripts/ops_cron.sh membership >> /var/log/tide-ops-membership.log 2>&1
#   0   3 * * *  /opt/tide-ai/deploy/scripts/ops_cron.sh backup     >> /var/log/tide-ops-backup.log 2>&1
#   30  4 * * 0  /opt/tide-ai/deploy/scripts/ops_cron.sh gc         >> /var/log/tide-ops-gc.log 2>&1

set -euo pipefail

MODE="${1:-alert}"
ROOT_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
COMPOSE_CMD="${COMPOSE_CMD:-docker compose}"
BACKUP_DIR="${BACKUP_DIR:-${ROOT_DIR}/backups/mysql}"
RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"

log() {
  printf '[%s] [tide-ops:%s] %s\n' "$(date -u +'%Y-%m-%dT%H:%M:%SZ')" "$MODE" "$*"
}

case "$MODE" in
  alert)
    log "Running live production OpsAlert check..."
    cd "$ROOT_DIR"
    $COMPOSE_CMD exec -T backend php -r '
      require "vendor/autoload.php";
      $app = new \think\App();
      $app->initialize();
      $svc = new \app\service\OpsAlertService();
      $res = $svc->evaluateAndNotify(false);
      echo json_encode($res, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    '
    ;;

  membership)
    log "Processing membership expiration reminders and automatic downgrades..."
    cd "$ROOT_DIR"
    $COMPOSE_CMD exec -T backend php -r '
      require "vendor/autoload.php";
      $app = new \think\App();
      $app->initialize();
      $svc = new \app\service\MembershipLifecycleService();
      $res = $svc->processExpirationsAndReminders(7);
      echo json_encode($res, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    '
    ;;

  backup)
    mkdir -p "$BACKUP_DIR"
    STAMP="$(date -u +'%Y%m%d_%H%M%S')"
    OUT_FILE="${BACKUP_DIR}/tide_ai_${STAMP}.sql.gz"
    log "Starting MySQL logical backup -> ${OUT_FILE}"
    cd "$ROOT_DIR"
    $COMPOSE_CMD exec -T mysql sh -c 'mysqldump --single-transaction --routines --triggers -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"' \
      | gzip -9 > "$OUT_FILE"
    test -s "$OUT_FILE"
    log "Backup succeeded ($(du -h "$OUT_FILE" | cut -f1)). Pruning backups older than ${RETENTION_DAYS} days..."
    find "$BACKUP_DIR" -type f -name 'tide_ai_*.sql.gz' -mtime +"$RETENTION_DAYS" -delete
    ;;

  reconcile)
    log "Reconciling pending orders, stale refunding orders, and credit ledger integrity..."
    cd "$ROOT_DIR"
    $COMPOSE_CMD exec -T backend php -r '
      require "vendor/autoload.php";
      $app = new \think\App();
      $app->initialize();
      $billing = new \app\service\BillingService();
      $ordersRes = $billing->reconcilePendingOrders(60, 48, 100);
      $refundsRes = $billing->reconcileRefundingOrders(5, 100);
      $finance = new \app\service\FinanceReconcileService();
      $ledger = $finance->generateReport()["ledger_audit"] ?? [];
      echo json_encode(["pending_orders" => $ordersRes, "stale_refunds" => $refundsRes, "ledger_audit" => $ledger], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    '
    ;;

  gc)
    log "Cleaning soft-deleted asset files older than 30 days across local/OSS/COS/S3..."
    cd "$ROOT_DIR"
    $COMPOSE_CMD exec -T backend php -r '
      require "vendor/autoload.php";
      $app = new \think\App();
      $app->initialize();
      $storage = new \app\service\StorageService();
      $res = $storage->purgeExpiredDeletedAssets(30, 500, false);
      echo json_encode($res, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    '
    ;;

  *)
    echo "Usage: $0 {alert|reconcile|membership|backup|gc}" >&2
    exit 1
    ;;
esac
