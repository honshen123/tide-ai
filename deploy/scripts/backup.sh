#!/usr/bin/env bash
set -euo pipefail
# TIDE 潮汐 AI 生产数据库备份脚本
BACKUP_DIR="${BACKUP_DIR:-./backups}"
mkdir -p "$BACKUP_DIR"
STAMP=$(date +%Y%m%d_%H%M%S)
FILE="$BACKUP_DIR/tide_ai_${STAMP}.sql.gz"
echo "[Backup] Exporting MySQL database ${DB_DATABASE:-tide_ai} -> ${FILE}"
mysqldump -h "${DB_HOST:-127.0.0.1}" -P "${DB_PORT:-3306}" -u "${DB_USERNAME:-root}" -p"${DB_PASSWORD}" \
  --single-transaction --routines --triggers "${DB_DATABASE:-tide_ai}" | gzip > "$FILE"
chmod 600 "$FILE"
echo "[Backup] Done: $(du -h "$FILE" | cut -f1)"
