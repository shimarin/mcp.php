# 0001. 単一ファイル配布と PATH_INFO ルーティング

- Status: Accepted（[0013](0013-shared-host-authorization-and-htaccess.md) で一部改訂）
- Date: 2026-05-24

## Context

主対象は、レンタルサーバへ FTP で固定ID・パスワード接続してサイトを管理している層。彼らに
とって最も摩擦の少ない配布形態は「PHP を1枚アップロードするだけ」である。

一方、MCP クライアントは OAuth のメタデータを `/.well-known/...` という固定パスから取得しよう
とする。固定パスはドキュメントルート直下にあり、`mcp.php` 1枚では本来応答できない。

## Decision

配布物は `mcp.php` **単一ファイルのみ**とし、`.htaccess` や rewrite 設定を要求しない。
well-known を含む全URLは **PATH_INFO**（`mcp.php/.well-known/...` のようにスクリプトの後ろへ
パスを付ける形）で1枚に吸収する。`$_SERVER['PATH_INFO']` でルートを振り分ける。

エンドポイント（authorize/token/register）のURLはメタデータJSON内で明示するため任意に置ける。
protected-resource メタデータの所在も 401 の `WWW-Authenticate: ... resource_metadata=` で
任意URLを指せる。

## Alternatives considered

- **`.htaccess` を同梱して well-known をルーティング**: 全クライアントで最も確実に動くが、
  配布物が2ファイルになり「1枚を置くだけ」という価値が薄れる。nginx では別途設定も要る。
- **クエリ形式エンドポイントのみ（`mcp.php?route=...`）**: well-known の固定パスを
  クライアントが要求する以上、これ単独では discovery が成立しない。

## Consequences

- 「1枚アップロードで動く」を維持できる。
- 唯一の前提はホストが PATH_INFO をスクリプトへ渡すこと（Apache の `AcceptPathInfo` 既定、
  標準的な nginx+php-fpm 構成で有効）。これが無効な環境向けにはクエリ形式
  （`?mcp_route=`）のフォールバックを残す。
- PHP ビルトインサーバでも PATH_INFO が機能することを実機確認済み。
