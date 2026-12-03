#!/bin/bash
set -e

DATE=$(TZ=Asia/Tokyo date +%y%m%d)
CONTAINER_NAME="kamakura-shokusu_web_db"
BACKUP_DIR="${BACKUP_DIR:-/home/ubuntu/backups/shokusu}"
DB_NAME="${DB_NAME:-shokusu}"
DB_USER="${DB_USER}"
DB_PASS="${DB_PASS}"
BACKUP_FILE="${BACKUP_DIR}/dump_${DATE}.sql"
TEMP_BACKUP_FILE="${BACKUP_FILE}.tmp.$$"
CONTAINER_TEMP_FILE="/tmp/dump_${DATE}_$$.sql"

cleanup() {
  docker exec "$CONTAINER_NAME" rm -f "$CONTAINER_TEMP_FILE" >/dev/null 2>&1 || true
  rm -f "$TEMP_BACKUP_FILE"
}
trap cleanup EXIT

if [ -s "$BACKUP_FILE" ] && grep -q '^-- Dump completed on ' "$BACKUP_FILE"; then
  echo "Today's backup is already complete: ${BACKUP_FILE}"
else
  # tablespace 情報の取得には PROCESS 権限が必要になるため除外する。
  docker exec "$CONTAINER_NAME" \
    mysqldump -u "$DB_USER" -p"$DB_PASS" "$DB_NAME" \
      --no-tablespaces --result-file="$CONTAINER_TEMP_FILE"

  mkdir -p "$BACKUP_DIR"
  docker cp "${CONTAINER_NAME}:${CONTAINER_TEMP_FILE}" "$TEMP_BACKUP_FILE"
  if [ ! -s "$TEMP_BACKUP_FILE" ] || ! grep -q '^-- Dump completed on ' "$TEMP_BACKUP_FILE"; then
    echo "Backup dump is incomplete: ${TEMP_BACKUP_FILE}" >&2
    exit 1
  fi
  mv "$TEMP_BACKUP_FILE" "$BACKUP_FILE"
  echo "Backup saved: ${BACKUP_FILE}"
fi

# 7日以上経過したバックアップファイルを削除
find "$BACKUP_DIR" -name "dump_*.sql" -mtime +7 -delete

echo "Old backups cleaned up."
