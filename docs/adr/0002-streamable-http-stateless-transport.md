# 0002. Streamable HTTP のステートレス運用

- Status: Accepted
- Date: 2026-05-24

## Context

PHP は CGI/FPM モデルでリクエストごとにプロセスが起動し、リクエスト間でメモリ状態を保持
しない。MCP の Streamable HTTP トランスポートは SSE による長時間接続や `Mcp-Session-Id` に
よるセッション継続もサポートするが、これらは常駐プロセスを前提とした作りと相性がよい。

## Decision

Streamable HTTP を**ステートレスに運用**する。`POST` 1リクエストに JSON-RPC を1つ載せ、
`application/json` で1レスポンスを返す（1往復で完結）。SSE / `Mcp-Session-Id` は使わず、
`initialize` も毎回独立に処理する。GET（SSE 用）には応答しない。

## Alternatives considered

- **SSE / セッション保持**: サーバ push や長時間ストリームが可能だが、PHP の単発リクエスト
  モデルでは常駐や外部ストア無しに状態維持ができず、本プロジェクトの「依存ゼロ単一ファイル」
  方針に反する。

## Consequences

- PHP のリクエストモデルにそのまま乗る。スケールや状態管理の考慮が不要。
- サーバ起点の通知（listChanged 等）は提供しない。`capabilities.tools.listChanged = false`。
- ツール一覧やデータが各リクエストで都度算出されるが、規模的に問題ない。
