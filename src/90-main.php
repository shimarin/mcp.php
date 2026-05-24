<?php
// ============================================================
//  エントリポイント — ルーティング
// ============================================================

function mcp_apply_timezone() {
    global $CONFIG;
    if (!empty($CONFIG['timezone'])) {
        // 無効な識別子のときは警告を抑止し、php.ini / UTC のまま続行する
        @date_default_timezone_set($CONFIG['timezone']);
    }
}

function mcp_main() {
    mcp_apply_timezone();
    $route = mcp_route();

    switch ($route) {
        case '/.well-known/oauth-protected-resource':
            mcp_meta_protected_resource();
            return;
        case '/.well-known/oauth-authorization-server':
            mcp_meta_auth_server();
            return;
        case '/authorize':
            mcp_authorize();
            return;
        case '/token':
            mcp_token();
            return;
        case '/register':
            mcp_register();
            return;
        case '/upload':
            mcp_handle_upload();
            return;
    }

    $method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
    if ($method === 'POST') {
        mcp_handle_rpc();
        return;
    }

    // CONFIG がサンプル値のままの場合に限り、設置者向けの初期設定案内を表示する。
    // 設定が済めば素性を明かさず 404 を返す（リネームによる隠蔽を活かす）。
    if (mcp_is_unconfigured()) {
        mcp_render_setup_guidance();
        return;
    }
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not Found\n";
    exit;
}

function mcp_render_setup_guidance() {
    $file = basename(__FILE__);
    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    $e = function ($s) {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    };
    echo '<!doctype html><meta charset="utf-8"><title>サイト管理MCPサーバー — 初期設定</title>';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<body style="font-family:sans-serif;max-width:42em;margin:3em auto;padding:0 1em;line-height:1.7">';
    echo '<h1>サイト管理MCPサーバー</h1>';
    echo '<p>このファイル（<code>' . $e($file) . '</code>）は AI エージェント向けのサイト管理用 '
        . 'MCP サーバーです。<strong>まだ初期設定が済んでいません。</strong></p>';
    echo '<div style="background:#fff4f4;border:1px solid #e0b4b4;padding:.8em 1em;border-radius:6px">'
        . '⚠ 現在 <code>client_secret</code> がサンプルの既定値のままです。これは公開された値で、'
        . '第三者でも接続できてしまいます。必ず変更してください。</div>';
    echo '<h2>設定方法</h2>';
    echo '<ol><li><code>' . $e($file) . '</code> をエディタで開く</li>';
    echo '<li>先頭の <code>$CONFIG</code> ブロックの <code>clients</code> を、'
        . '自分だけが知る十分に長いランダムな値に変更する</li>';
    echo '<li>保存してアップロードし直す</li></ol>';
    echo '<pre style="background:#f5f5f5;padding:1em;border-radius:6px;overflow:auto">'
        . $e("'clients' => [\n    'my-site' => 'CHANGE_ME_long_random_secret',  // ← ここを変更\n],")
        . '</pre>';
    echo '<p>設定が済むと、この画面は表示されなくなり、ブラウザでの直接アクセスには '
        . '<code>404 Not Found</code> だけを返すようになります。</p>';
    exit;
}

mcp_cors();
mcp_main();
