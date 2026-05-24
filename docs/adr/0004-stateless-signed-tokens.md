# 0004. DBレス自己完結署名トークンと client_secret 由来の署名鍵

- Status: Accepted
- Date: 2026-05-24

## Context

ステートレス運用（[0002](0002-streamable-http-stateless-transport.md)）かつ依存ゼロのため、
トークンDBもセッションストアも持てない。それでも認可コード・access/refresh トークンを発行・
検証する必要がある。

## Decision

authorization code・access token・refresh token をいずれも、**サーバ側状態を持たない
自己完結トークン**にする。具体的には `{client_id, typ, exp, token_generation, ...}` を JSON 化し、
HMAC-SHA256 で署名した `base64url(payload).base64url(sig)` 形式（ミニJWT相当）。

署名鍵は**各クライアントの `client_secret` そのもの**を使う。検証時はトークン内の `client_id`
から設定の secret を引いて署名を再計算する。authorization code には PKCE の `code_challenge` と
`redirect_uri` を埋め込み、`/authorize`〜`/token` 間の状態保存を不要にする。

## Alternatives considered

- **別途マスター署名鍵を設定項目に持つ**: secret と署名鍵を分離できるが、ユーザーがランダム値を
  用意する手間が増え、未設定時に脆弱化する。client_secret 由来なら設定が1つ減る。secret を
  知る者は自分のトークンを偽造できるが、それは正規利用者であり実害がない。クロスクライアントの
  偽造も（各トークンが発行元 secret で署名されるため）起こらない。

## Consequences

- DB・セッション無しでコード/トークンの発行・検証が完結する。
- 設定は client 配列・フラグ・token_generation・base_dir・base_url のみで済む。
- 個別トークンの失効はできない（→ [0005](0005-refresh-token-strategy.md) の一括失効レバー）。
