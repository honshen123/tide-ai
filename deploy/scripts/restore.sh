#!/usr/bin/env bash
set -euo pipefail
# TIDE 潮汐 AI 数据库恢复脚本
if [ $# -lt 1 ]; then
  echo "Usage: $0 <backup_file.sql.gz>"
  exit 1
fi
FILE="$1"
echo "[Restore] Restoring $FILE into ${DB_DATABASE:-tide_ai}..."
gunzip < "$FILE" | mysql -h "${DB_HOST:-127.0.0.1}" -P "${DB_PORT:-3306}" -u "${DB_USERNAME:-root}" -p"${DB_PASSWORD}" "${DB_DATABASE:-tide_ai}"
echo "[Restore] Completed successfully."
