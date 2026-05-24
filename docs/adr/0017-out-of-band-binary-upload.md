# 0017. 帯域外バイナリアップロード（prepare_upload + /upload エンドポイント）

- Status: Accepted
- Date: 2026-05-24
- Related: [0016](0016-binary-and-image-upload.md)

## Context

[0016](0016-binary-and-image-upload.md) のとおり、チャット添付画像をサイトに置けない根本原因は
「MCP ツール引数が JSON テキストで、モデルが添付の生バイトを引数として運べない」こと。base64
write も download も、結局モデルが「バイトを base64 で出せる」か「URL を渡せる」かに依存し、
Grok では不発だった。

一方、Grok のような多くのクライアントは**自前の bash / コード実行ツール**を持つ。もしその実行
環境に画像が実ファイルとして存在し、外部へ HTTP 送信できるなら、**MCP を経由せず curl で生バイトを
直接 POST する**ことで、JSON 引数の制約を回避できる。

## Decision

帯域外（out-of-band）アップロード経路を追加する。

- **HTTP エンドポイント `mcp.php/upload`**：`POST` の生本文（`curl --data-binary @file`）または
  multipart を受け、ファイルとして保存する。認証は **prepare_upload が発行する短命・パス限定の
  upload トークン**（`Authorization: Bearer`）。保存先は**トークンに束ねた path**を使い（リクエスト
  側で変更不可）、パス閉じ込め・画像マジック検査・監査ログを通す。
- **MCP ツール `prepare_upload(path)`**：upload トークン（typ=upload・path 埋め込み・10分）を発行し、
  そのまま実行できる curl コマンド文字列を返す。モデルは `LOCAL_FILE` を自分の環境の実ファイルに
  置き換え、bash/コードツールで実行する。クレデンシャルとコマンドは MCP チャネルで渡し、**バイト列は
  生 HTTP で運ぶ**という役割分担。
- 誘導：binary は write_file への base64 直渡しより prepare_upload を優先するよう、tool 説明・
  サーバ instructions・クライアント側プロジェクト指示の三方向で促す（[0014](0014-mutation-must-call-tools.md)
  の「強いチャネルはクライアント側指示」の知見を踏襲）。

## Consequences

- MCP 引数のバイナリ制約を、別トランスポート（生 HTTP）で迂回できる。手元テストで
  prepare_upload → curl POST → 保存（sha256 一致）、非画像の拒否、`../` の発行段階拒否、監査記録を確認。
- ただし成否は**クライアント実行環境依存**：(1) サンドボックスに実ファイルがあること、(2) そこから
  外部へ egress できること。コード実行環境がネットワーク遮断だと不発。確実な解決ではなく
  「現状で最有望の経路」。
- upload トークンは短命・単一パス・署名付きなので、長命 access token を curl（ログに残りうる）に
  晒さずに済む。`/upload` は署名トークン必須で新たな無認証surfaceは増やさない。

## 実地観測（Grok, 2026-05-24）

- **確認済み**：Grok は curl の実行に流れず、内蔵の **WebFetch（GET 取得）ツール**に逃げる。任意の
  curl コマンドを bash で実行させる誘導が効きにくい。WebFetch は GET 専用で binary POST には使えない。
- **強い推定（未確定）**：curl を実行できた場合も `curl: (7) Failed to connect ... :443`（DNS は解決＝
  (6) ではない、171ms で即拒否）。**bash サンドボックスの egress 制限**と見られる。中立サイトへの
  probe は WebFetch に流れて未実施のため断定はしない。
- 含意：Grok では `prepare_upload`+curl は二重に不利（egress 遮断＋curl に誘導しにくい）。
  `download` はサーバ側 pull で egress 制限と無関係だが、**Grok ではユーザー添付写真にも
  チャット内で生成した画像にも到達可能な公開 URL が付かない**ため、download に渡せる URL が事実上
  無い。結果、**現状の Grok ではどの経路でも画像をサイトに入れられない**（MCP 引数はバイト不可／
  sandbox は egress 遮断／添付・生成物に公開 URL 無し）。download が活きるのは、別途どこかに公開 URL
  が存在する素材のみ。
- WebFetch が別系統で egress を持つ事実から、Grok 自体は外部到達可能で、**遮断はコード実行
  サンドボックス固有**と推測できる。bash+egress が揃う別クライアントでは prepare_upload が機能しうる。
