# 0003. 見た目OAuthファサードと /authorize ログインフォーム

- Status: Accepted
- Date: 2026-05-24

## Context

実体は固定トークン（client_secret）で十分だが、最近の MCP クライアントは接続時に OAuth 2.1 の
作法（メタデータ discovery / 動的クライアント登録 / PKCE 付き認可コードフロー）を要求する
ことが多い。

固定トークンを「最終的に誰が手にできるか」を制御する関所が必要。OAuth の `/authorize` は
ブラウザで開かれるため、そこが資格情報を確認する自然な場所になる。

## Decision

表面上だけ OAuth 2.1 の作法を踏襲するファサードを実装する。`/authorize` で
**ログインフォーム**を表示し、`client_id` / `client_secret` を検証して一致した場合のみ
認可コードを発行する。動的クライアント登録（`/register`）は儀礼的に client_id を返すだけで、
認証は `/authorize` のフォーム入力（=設定の client_secret）で行う。

## Alternatives considered

- **全自動承認（純ファサード）**: `/authorize` が無条件にコードを発行する。手間は最小だが、
  誰でもトークンを取得でき保護にならない。別途 IP 制限等が前提になり、単体で完結しない。

## Consequences

- OAuth ダンスの中に実質的な認証ゲートが入り、secret を知る者だけがトークンを得られる。
- 動的登録の client_id は認証に使わない「儀礼的 ID」。実認証は設定の client_secret に集約。
- フォームは HTTPS 前提（設置サイトの TLS に依存）。
