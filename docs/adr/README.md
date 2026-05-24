# Architecture Decision Records

このディレクトリは本プロジェクトの設計判断を記録する。README が「何をどう作るか（What/How）」を
説明するのに対し、ADR は「なぜそう決めたか（Why）・検討した代替案・その帰結」を残す。

形式は Michael Nygard の ADR スタイル（Context / Decision / Alternatives / Consequences）。
1ファイル1決定。番号は作成順で、後から覆る場合は新しい ADR で `Supersedes` する。

| # | タイトル | Status |
|---|---|---|
| [0001](0001-single-file-distribution-and-path-info-routing.md) | 単一ファイル配布と PATH_INFO ルーティング | Accepted |
| [0002](0002-streamable-http-stateless-transport.md) | Streamable HTTP のステートレス運用 | Accepted |
| [0003](0003-oauth-facade-with-login-form.md) | 見た目OAuthファサードと /authorize ログインフォーム | Accepted |
| [0004](0004-stateless-signed-tokens.md) | DBレス自己完結署名トークンと client_secret 由来の署名鍵 | Accepted |
| [0005](0005-refresh-token-strategy.md) | リフレッシュトークン方針（非ローテーション・一括失効） | Accepted |
| [0006](0006-php-5.6-language-floor.md) | 言語フロア PHP 5.6 と polyfill 隔離 | Accepted |
| [0007](0007-path-confinement.md) | パス閉じ込め（字句正規化 + realpath） | Accepted |
| [0008](0008-tool-gating-and-eval-visibility.md) | ツールのゲーティングと eval の可視化 | Accepted |
| [0009](0009-rename-and-obscurity.md) | リネーム対応と security by obscurity | Accepted |
| [0010](0010-unconfigured-safe-lock-mode.md) | 未設定時のセットアップ案内とセーフ・ロックモード | Accepted |
| [0011](0011-llm-workspace-directory.md) | LLM 作業用の非公開ディレクトリ | Accepted |
| [0012](0012-audit-log.md) | 変更系ツールの監査ログ | Accepted |
| [0013](0013-shared-host-authorization-and-htaccess.md) | 共有ホストでの Authorization 受け渡しと .htaccess 同梱 | Accepted |
| [0014](0014-mutation-must-call-tools.md) | 「ツールを呼ばずに完了報告」事故への対策（read-after-write） | Accepted |
| [0015](0015-edit-file-partial-edits.md) | 部分編集ツール edit_file（純PHP find/replace） | Accepted |
| [0016](0016-binary-and-image-upload.md) | バイナリ/画像のアップロード経路（base64 write と download） | Accepted |
| [0017](0017-out-of-band-binary-upload.md) | 帯域外バイナリアップロード（prepare_upload + /upload） | Accepted |
