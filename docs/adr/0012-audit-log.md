# 0012. 変更系ツールの監査ログ

- Status: Accepted
- Date: 2026-05-24

## Context

作業ディレクトリ（[0011](0011-llm-workspace-directory.md)）を監査用途にも使いたい。変更系
（mutation のありうる）ツール呼び出しを記録に残したい。記録方法に2案あった。

- A: LLM に日付つきの作業記録ファイルを残させる。
- B: mutation 系ツール呼び出しを、ツール層で機械的にログへ追記する。

## Decision

**B（機械的追記）を採用**する。理由は、コンテキスト消費がないことに加え、**監査記録としての
信頼性**が本質的に高いこと。A は「監査対象者（LLM）が自分の行いを自己申告する」構図で、
省略・要約・失念が起こり得て監査に向かない。B はツール層で全件を機械的に残すため漏れがない。

役割分担: `INDEX.md` = LLM 自身の作業メモリ（curated、A の領分はこちらで満たす）／
`audit/*.jsonl` = 機械的な監査記録（complete）。

実装:

- **形式**: JSON Lines。`.ht-mcp/audit/YYYY-MM-DD.jsonl` に日次でローテーション（ファイル名に
  日付。日付はサーバのタイムゾーン）。追記は `file_put_contents(FILE_APPEND | LOCK_EX)`。
- **対象**: `write_file` / `move` / `delete` / `eval`。read 系は記録しない。無効化された
  mutation 呼び出し（例: eval オフ）も `blocked` として記録する。
- **記録項目**: `ts`(ISO8601) / `client_id`(トークン由来) / `tool` / `status`(ok|error|blocked) /
  ツール別詳細 / `error`。`write_file` は **path・bytes・SHA-256**（内容全文は残さない。内容は
  サイトファイル側にある）。`eval` は **コード本文**（監査の肝）。
- **失敗時**: **fail-open**。ログ書込に失敗しても操作自体は継続する（ツールが壊れにくさを優先）。
- **改ざん耐性**: `audit/` 配下はファイルツールからの write/move/delete を拒否（read は許可）。
  機械ロガーは PHP から直接追記するためこの制限を受けない。eval オフの通常運用ではツール経由で
  監査ログを消せない。
- **有効範囲**: workspace 配下に書くため workspace 有効が前提。設定 `audit`（null=自動 / true /
  false）。非Apache 等で workspace が無効なら audit も suppress。
- **通知**: `initialize` の `instructions` に「変更系操作は監査記録される」と一行添える。

## Alternatives considered

- **A: LLM に作業記録を残させる**: 監査対象の自己申告で信頼性が低く、LLM のコンテキストも消費。
- **fail-closed（記録できなければ操作拒否）**: 監査の完全性は最大だが、書込不可環境でツールが
  使えなくなるリスク。本ツールの「まず動く」方針から fail-open を採用。
- **write_file 内容全文をログ化**: 完全な差分復元は可能だがログが急速に肥大化。メタデータ＋
  ハッシュで「何をいつ変えたか」は追えるため不採用。

## Consequences

- LLM のコンテキストを消費せず、全 mutation を信頼できる形で記録できる（実機で確認）。
- 内容の完全復元はできない（バックアップは別途の責務）。差分が必要なら write_file 内容全文化を
  検討。
- 監査ログのタイムスタンプ／ファイル名はタイムゾーン依存。既定は php.ini（date.timezone）準拠
  だが、CONFIG の `timezone`（例 `'Asia/Tokyo'`）で実行時に上書きできる。無効な識別子のときは
  警告を抑止してフォールバックする。
