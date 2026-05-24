<?php
// ============================================================
//  設定ブロック
//  設置先で編集してよいのはこの CONFIG ブロックのみ。
// ============================================================

// === BEGIN CONFIG ===
$CONFIG = [
    // client_id => client_secret。/authorize のログインもこの secret で行う
    'clients' => [
        'my-site' => 'CHANGE_ME_long_random_secret',
    ],

    // 機能フラグ
    'tools' => [
        'eval'   => false,  // 任意PHP実行。既定オフ
        'delete' => true,   // 削除。オフにできる
    ],

    // インクリメントすると全トークン一括失効（非常停止レバー）
    'token_generation' => 1,

    // 監査ログ等の日時に使うタイムゾーン。null なら php.ini（date.timezone）準拠。
    // 指定する場合は 'Asia/Tokyo' のような識別子（date_default_timezone_set で実行時に上書き）
    'timezone' => null,

    // ファイル操作のルート。null なら mcp.php のあるディレクトリ
    'base_dir' => null,

    // 対象サイトの絶対URL。null なら $_SERVER から自動検出
    'base_url' => null,

    // 作業用の非公開ディレクトリ（LLMの作業記録・目次置き場）。
    // null = 自動（Apache のときだけ有効）/ true = 強制有効 / false = 無効
    'workspace' => null,

    // 変更系ツールの監査ログ（workspace 配下に追記）。workspace が有効な場合のみ機能する。
    // null = 自動（workspace有効なら有効）/ true / false
    'audit' => null,
];
// === END CONFIG ===

define('MCP_SERVER_NAME', 'mcp.php');
define('MCP_SERVER_VERSION', '0.1.0');
define('MCP_PROTOCOL_VERSION', '2025-06-18');
define('MCP_ACCESS_TTL', 3600);      // access_token: 1h
define('MCP_REFRESH_TTL', 2592000);  // refresh_token: 30d
define('MCP_CODE_TTL', 600);         // authorization code: 10m
define('MCP_UPLOAD_TTL', 600);       // upload token: 10m（prepare_upload → /upload）
define('MCP_WORKSPACE_DIR', '.ht-mcp');  // 作業用の非公開ディレクトリ名（.ht 始まり）
