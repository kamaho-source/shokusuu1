# 定期ジョブの Slack 通知（DBバックアップ / 部屋異動）

対象 Issue: [#1037](https://github.com/kamaho-source/shokusuu1/issues/1037)

## 方針

| 結果 | 通知 |
|------|------|
| 失敗 | **必ず**メンション付き |
| 成功（本体 cron または手動） | ハートビート（0件 / 当日バックアップ済みも含む） |
| 成功（再試行 cron で実処理なし） | **送らない**（ノイズ抑制） |

判定ロジックの正本: `scripts/ops_slack_classify.sh`

## ワークフロー

| ジョブ | Workflow | 本体 cron（UTC） |
|--------|----------|------------------|
| DBバックアップ | `.github/workflows/db_backup.yml` | `37 16 * * *`（JST 1:37） |
| 部屋異動適用 | `.github/workflows/room_transfer_apply.yml` | `17 15 * * *`（JST 0:17） |

どちらも `workflow_dispatch` で手動実行できる。

## 疎通確認手順

1. GitHub → Actions → 対象 Workflow → **Run workflow**（branch: `main`）
2. 完了後、運用 Slack チャンネルに成功（またはハートビート）が届くこと
3. 届かないときは Secrets の `SLACK_WEBHOOK` / `SLACK_MENTION_USER_ID` と、Actions ログの通知ステップを確認

## ローカルでの判定テスト

```bash
bash tests/scripts/ops_slack_classify_test.sh
```
