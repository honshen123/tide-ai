#!/usr/bin/env bash
set -euo pipefail
# TIDE 潮汐 AI 版本升级迁移脚本（先备份，再增量执行迁移，不删除已有数据）
echo "[Upgrade] Step 1: Taking pre-upgrade backup..."
bash "$(dirname "$0")/backup.sh"
echo "[Upgrade] Step 2: Running non-destructive database migrations..."
php backend/database/migrate.php
echo "[Upgrade] Step 3: Checking services health..."
curl -fsS "${APP_URL:-http://127.0.0.1:8080}/api/v1/health"
echo ""
echo "[Upgrade] Upgrade completed cleanly."
