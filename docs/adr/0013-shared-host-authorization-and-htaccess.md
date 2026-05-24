# 0013. 共有ホストでの Authorization 受け渡しと .htaccess 同梱

- Status: Accepted
- Date: 2026-05-24
- Amends: [0001](0001-single-file-distribution-and-path-info-routing.md)

## Context

ADR-0001 では「配布物は `mcp.php` 単一ファイルのみ、`.htaccess` 等は不要」とした。実クライアント
（Grok）と無料共有ホスト（cloudfree.jp, SAPI `cgi-fcgi`）で検証したところ、2つの現実に直面した。

1. **Apache の CGI/FastCGI は `Authorization` ヘッダをスクリプトに渡さない。** CGI 仕様上、
   サーバが処理すべき認証情報はアプリに渡さない設計のため。結果、OAuth ログイン（ヘッダを
   使わない）は通るのに、Bearer を使う MCP 本体リクエストが毎回 401 になる。`Authorization` が
   `$_SERVER` にも `getallheaders()` にも一切現れないことを実機で確認した。
   - 切り分けの結果、手前のキャッシュプロキシは Authorization を Apache まで届けており、
     落としていたのは **Apache → FastCGI の受け渡し層**だった（プロキシは無罪）。
   - PHP-FPM も FastCGI（`fpm-fcgi`）。渡す/落とすを決めるのは手前の Web サーバで、Apache 経由
     なら同じ問題、nginx 経由なら通常そのまま通る。
2. **OAuth メタデータをホストのトップレベル `/.well-known/...` から探すクライアントがある**
   （Grok）。単一ファイルが PATH_INFO で出す `…/mcp.php/.well-known/...` を見ないため、認証/
   トークンエンドポイントの自動補完が空になる（ADR-0001 が予見したトレードオフの顕在化）。

## Decision

「追加ファイル不要」を撤回し、**Apache 向けの `.htaccess` を同梱**する。

- `.htaccess` は `Authorization` を PHP に渡すためのもの：`CGIPassAuth On`（Apache 2.4.13+）と、
  古い環境向けの `mod_rewrite`／`mod_setenvif` による環境変数注入を併記。`mcp.php` は
  `HTTP_AUTHORIZATION` / `REDIRECT_HTTP_AUTHORIZATION` / `getallheaders()` の全てを見る。
- `mod_php` や `nginx + PHP-FPM` では不要（nginx は通常 Authorization を渡す）。
- well-known の自動補完が効かないクライアントは、**各エンドポイントを手入力**して登録する
  （PATH_INFO で生きている）。全クライアントで自動補完したい場合に限り、ルート well-known を
  `mcp.php` へ転送する rewrite を `.htaccess` に足すのは任意（issuer 整合の検討が要るため既定では
  同梱しない）。

## Consequences

- 「単一 PHP ファイル」の理念は保ちつつ、**Apache 共有ホストでは実質「mcp.php + .htaccess」の
  2点配布**になる。getting-started に必須ステップとして明記した。
- `.htaccess` を置いても `Authorization` が全く届かない場合（上流プロキシが剥がす無料ホスト等）は、
  そのホストが Bearer 必須のクライアントと根本的に非互換であり、別ホストが必要。これは mcp.php
  側で解決できない範囲。
- nginx 利用者向けには `.htaccess` ではなく `fastcgi_param HTTP_AUTHORIZATION $http_authorization;`
  を案内する。
