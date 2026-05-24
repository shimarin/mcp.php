# 0011. LLM 作業用の非公開ディレクトリ

- Status: Accepted
- Date: 2026-05-24

## Context

LLM が作業記録や調査結果、次回セッションのための目次を残せる場所があると、サイトの保守が
セッションをまたいで継続しやすくなる（サイト自身の中に LLM の長期記憶が貯まる）。ただしその
内容を外部に公開してはいけない。

## Decision

サイトルート（base_dir）配下に **`.ht-mcp/`** という非公開の作業用ディレクトリを設ける。

- **保護**: ディレクトリ内に deny-all の `.htaccess` を置く（Apache 2.4 の `Require all denied` と
  2.2 の `Deny from all` を `<IfModule>` で両対応）。これが保護の本体。`.ht` プレフィックスは
  二重化（`.htaccess` 自体が `^\.ht` 規則で守られる／dotディレクトリを隠す設定のホストで追加で
  効く）。**`.ht` プレフィックス単独ではディレクトリ内ファイルは守られない**（既定の
  `<Files ~ "^\.ht">` は basename にマッチするため）点に注意。
- **所有者**: ディレクトリと `.htaccess` は **mcp.php が生成・所有**する（LLM に `.htaccess` を
  書かせない）。
- **生成タイミング**: `initialize` 時に冪等に ensure（無ければ作る、あれば stat のみ）。設定済み
  （セーフ・ロックでない）ときだけ。
- **通知**: `initialize` の `instructions` で存在と用途を伝える。`INDEX.md` を目次とし、
  「作業前に読む」「区切りで更新する」という規約を案内する。アクセスは既存の
  `read_file`/`write_file` で行え、新ツールは不要（base_dir 配下なのでパス閉じ込めを通る）。
- **非Apache**: `$_SERVER['SERVER_SOFTWARE']` に `Apache` を含まなければ機能ごと suppress
  （ディレクトリも作らず案内も出さない）。設置対象はほぼ Apache のため割り切る。
- **設定**: `'workspace'` で `null`=自動（Apacheのみ）/ `true`=強制 / `false`=無効。

## Alternatives considered

- **`.ht` プレフィックスだけに頼る**: 既定の Apache 規則はディレクトリ内ファイルを守らないため
  不十分。内側の `.htaccess` が必須。
- **遅延生成／専用ツールで生成**: 存在保証が弱く instructions での案内が確実でない、または
  ステップが増える。initialize オートクリエイトが最も確実。

## Consequences

- LLM がセッションをまたいで作業文脈を引き継げる（実機で書き込み/読み戻し確認）。
- 生成失敗（書込不可）や非Apacheでは自動的に無効化され、未保護のディレクトリを作らない。
- `search` ツールは `.ht-mcp/` 配下も走査対象に含む（自分のメモも検索できる）。
