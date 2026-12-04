#!/usr/bin/env bash
# scripts/ops_slack_classify.sh の振る舞いを固定する。
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
CLASSIFY="$ROOT/scripts/ops_slack_classify.sh"
PASS=0
FAIL=0

assert_eq() {
  local label="$1"
  local expected="$2"
  local actual="$3"
  if [ "$expected" = "$actual" ]; then
    PASS=$((PASS + 1))
    echo "OK  $label"
  else
    FAIL=$((FAIL + 1))
    echo "NG  $label"
    echo "    expected: $expected"
    echo "    actual:   $actual"
  fi
}

run_case() {
  local label="$1"
  local job="$2"
  local event="$3"
  local schedule="$4"
  local stdout="$5"
  local expect_notify="$6"
  local expect_text_substr="$7"

  local out
  out="$(printf '%s\n' "$stdout" | "$CLASSIFY" "$job" "$event" "$schedule")"
  local notify text
  notify="$(printf '%s\n' "$out" | sed -n 's/^should_notify=//p' | head -n 1)"
  text="$(printf '%s\n' "$out" | sed -n 's/^text=//p' | head -n 1)"

  assert_eq "$label notify" "$expect_notify" "$notify"
  if [ -n "$expect_text_substr" ]; then
    if printf '%s' "$text" | grep -q -- "$expect_text_substr"; then
      PASS=$((PASS + 1))
      echo "OK  $label text contains: $expect_text_substr"
    else
      FAIL=$((FAIL + 1))
      echo "NG  $label text contains: $expect_text_substr"
      echo "    text: $text"
    fi
  fi
}

chmod +x "$CLASSIFY"

# --- backup ---
run_case "backup new dump (retry cron)" \
  backup schedule "15 16 * * *" \
  $'Backup saved: /home/ubuntu/backups/shokusu/dump_261204.sql\nOld backups cleaned up.' \
  true "新規作成"

run_case "backup already complete on primary" \
  backup schedule "37 16 * * *" \
  $'Today\'s backup is already complete: /home/ubuntu/backups/shokusu/dump_261204.sql\nOld backups cleaned up.' \
  true "当日分は既存"

run_case "backup already complete on retry" \
  backup schedule "30 16 * * *" \
  $'Today\'s backup is already complete: /home/ubuntu/backups/shokusu/dump_261204.sql\nOld backups cleaned up.' \
  false "通知スキップ"

run_case "backup already complete on manual" \
  backup workflow_dispatch "" \
  $'Today\'s backup is already complete: /tmp/dump.sql\nOld backups cleaned up.' \
  true "当日分は既存"

run_case "backup unknown success stdout" \
  backup schedule "37 16 * * *" \
  $'something unexpected but exit 0' \
  true "成功しました"

# --- room_transfer ---
run_case "transfer applied N>0 on retry" \
  room_transfer schedule "15 15 * * *" \
  $'Starting...\n適用完了: 2件\ndone' \
  true "2件"

run_case "transfer 0 on primary" \
  room_transfer schedule "17 15 * * *" \
  $'Starting...\n適用完了: 0件\ndone' \
  true "適用0件"

run_case "transfer 0 on retry" \
  room_transfer schedule "45 15 * * *" \
  $'Starting...\n適用完了: 0件\ndone' \
  false "通知スキップ"

run_case "transfer 0 on manual" \
  room_transfer workflow_dispatch "" \
  $'適用完了: 0件' \
  true "適用0件"

run_case "transfer missing count on primary" \
  room_transfer schedule "17 15 * * *" \
  $'completed without marker' \
  true "成功しました"

# --- ワークフローの本体 cron と判定スクリプトの対応 ---
# 本体の時刻を変えたのに判定が古いままだと、本体の実行が再試行と誤判定され、成功の連絡が沈黙する。
wf_primary_cron() {
  grep -m1 'cron:' "$ROOT/.github/workflows/$1" | sed -E "s/.*cron: '([^']+)'.*/\1/"
}
run_case "backup: db_backup.yml の本体 cron は本体として扱われる" \
  backup schedule "$(wf_primary_cron db_backup.yml)" \
  $'Today\'s backup is already complete: /tmp/dump.sql\nOld backups cleaned up.' \
  true "当日分は既存"
run_case "transfer: room_transfer_apply.yml の本体 cron は本体として扱われる" \
  room_transfer schedule "$(wf_primary_cron room_transfer_apply.yml)" \
  $'Starting...\n適用完了: 0件\ndone' \
  true "適用0件"

echo
echo "passed=$PASS failed=$FAIL"
if [ "$FAIL" -ne 0 ]; then
  exit 1
fi
