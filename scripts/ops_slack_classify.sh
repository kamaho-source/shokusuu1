#!/usr/bin/env bash
# 定期ジョブ（DBバックアップ / 部屋異動適用）の Slack 成功通知を出すかを判定する。
#
# 使い方:
#   ops_slack_classify.sh <job> <event_name> <schedule_cron> <<EOF
#   ...SSH stdout...
#   EOF
#
# job:
#   backup         … DBバックアップ
#   room_transfer  … 部屋異動適用
#
# 標準出力（GITHUB_OUTPUT 形式）:
#   should_notify=true|false
#   title=...
#   text=...
#   color=good
#
# 方針（#1037）:
# - 失敗通知は本スクリプトの対象外（WF 側で必須）
# - 成功ハートビートは「その日の本体実行」で送る
# - 再試行 cron で already complete / 適用0件だけのときは通知しない（ノイズ抑制）

set -euo pipefail

usage() {
  echo "Usage: $0 <backup|room_transfer> <event_name> <schedule_cron>" >&2
  exit 2
}

if [ "$#" -lt 3 ]; then
  usage
fi

JOB="$1"
EVENT_NAME="$2"
SCHEDULE_CRON="${3:-}"
STDOUT="$(cat || true)"

emit() {
  local should_notify="$1"
  local title="$2"
  local text="$3"
  local color="${4:-good}"
  printf 'should_notify=%s\n' "$should_notify"
  printf 'title=%s\n' "$title"
  printf 'text=%s\n' "$text"
  printf 'color=%s\n' "$color"
}

is_primary_or_manual() {
  # workflow_dispatch / その他手動系は常にハートビート対象
  if [ "$EVENT_NAME" != "schedule" ]; then
    return 0
  fi
  # 空の schedule は想定外だが、沈黙より通知を優先
  if [ -z "$SCHEDULE_CRON" ]; then
    return 0
  fi
  case "$JOB" in
    backup)
      # db_backup.yml の本体: UTC 16:37 = JST 1:37
      [ "$SCHEDULE_CRON" = "37 16 * * *" ]
      ;;
    room_transfer)
      # room_transfer_apply.yml の本体: UTC 15:17 = JST 0:17
      [ "$SCHEDULE_CRON" = "17 15 * * *" ]
      ;;
    *)
      return 1
      ;;
  esac
}

extract_transfer_count() {
  # 「適用完了: N件」の N を拾う。無ければ空。
  printf '%s\n' "$STDOUT" | sed -n 's/.*適用完了: \([0-9][0-9]*\)件.*/\1/p' | head -n 1
}

case "$JOB" in
  backup)
    if printf '%s\n' "$STDOUT" | grep -q 'Backup saved:'; then
      emit true "DB Backup / Success" "DBバックアップ完了しました（新規作成）:white_check_mark:"
      exit 0
    fi
    if printf '%s\n' "$STDOUT" | grep -q "Today's backup is already complete"; then
      if is_primary_or_manual; then
        emit true "DB Backup / Heartbeat" "DBバックアップ確認済み（当日分は既存）:white_check_mark:"
        exit 0
      fi
      emit false "DB Backup / Skipped" "再試行のため通知スキップ（当日バックアップ済み）" "good"
      exit 0
    fi
    # 成功だが想定外の stdout。沈黙より通知を優先。
    emit true "DB Backup / Success" "DBバックアップジョブが成功しました:white_check_mark:"
    ;;

  room_transfer)
    COUNT="$(extract_transfer_count)"
    if [ -n "$COUNT" ] && [ "$COUNT" -gt 0 ] 2>/dev/null; then
      emit true "Room Transfer Apply / Success" "部屋異動予約の適用が完了しました（${COUNT}件）:white_check_mark:"
      exit 0
    fi
    # 0件または件数不明
    if is_primary_or_manual; then
      if [ "$COUNT" = "0" ]; then
        emit true "Room Transfer Apply / Heartbeat" "部屋異動予約の適用ジョブ完了（適用0件）:white_check_mark:"
      else
        emit true "Room Transfer Apply / Success" "部屋異動予約の適用ジョブが成功しました:white_check_mark:"
      fi
      exit 0
    fi
    emit false "Room Transfer Apply / Skipped" "再試行のため通知スキップ（適用0件）" "good"
    ;;

  *)
    usage
    ;;
esac
