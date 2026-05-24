<?php
// ============================================================
//  mcp.php — 総合Webサイト管理MCPサーバー (generated, do not edit)
//  Source: src/   Build: build/build.py   PHP target: 5.6
//  設置先で編集してよいのは下記 CONFIG ブロックのみ。
// ============================================================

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

// ============================================================
//  COMPAT — 古いPHP向け polyfill 層
//  言語フロア PHP 5.6。標準関数名そのものを function_exists ガードで定義する。
//  min PHP を上げたら、@compat-since が目標以下のブロックは結合ツールが自動除外する。
// ============================================================

if (!function_exists('random_bytes')) {
    function random_bytes($length) {
        $length = (int)$length;
        if ($length < 1) {
            throw new Exception('random_bytes: length must be positive');
        }
        if (function_exists('openssl_random_pseudo_bytes')) {
            $strong = false;
            $bytes = openssl_random_pseudo_bytes($length, $strong);
            if ($bytes !== false && $strong === true) {
                return $bytes;
            }
        }
        if (function_exists('mcrypt_create_iv')) {
            $bytes = @mcrypt_create_iv($length, MCRYPT_DEV_URANDOM);
            if ($bytes !== false && strlen($bytes) === $length) {
                return $bytes;
            }
        }
        $fh = @fopen('/dev/urandom', 'rb');
        if ($fh !== false) {
            $bytes = fread($fh, $length);
            fclose($fh);
            if ($bytes !== false && strlen($bytes) === $length) {
                return $bytes;
            }
        }
        throw new Exception('No secure random source available');
    }
}


// getallheaders() は Apache 以外で未定義のことがある（SAPI依存、PHPバージョン非依存）
if (!function_exists('getallheaders')) {
    function getallheaders() {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (substr($name, 0, 5) === 'HTTP_') {
                $key = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))));
                $headers[$key] = $value;
            }
        }
        return $headers;
    }
}

// ============================================================
//  共通ユーティリティ — HTTP入出力 / URL組み立て / 署名トークン
// ============================================================

function mcp_b64url_encode($s) {
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function mcp_b64url_decode($s) {
    $r = strlen($s) % 4;
    if ($r) {
        $s .= str_repeat('=', 4 - $r);
    }
    return base64_decode(strtr($s, '-_', '+/'));
}

// CONFIG がサンプル値のまま（未設定）か。設置直後の判定に使う。
function mcp_is_unconfigured() {
    global $CONFIG;
    if (empty($CONFIG['clients'])) {
        return true;
    }
    foreach ($CONFIG['clients'] as $secret) {
        if ($secret === 'CHANGE_ME_long_random_secret') {
            return true;
        }
    }
    return false;
}

// CORS とプリフライト
function mcp_cors() {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, Mcp-Protocol-Version, Mcp-Session-Id');
    header('Access-Control-Max-Age: 86400');
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

function mcp_send_json($data, $status = 200, $extra = []) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    foreach ($extra as $k => $v) {
        header($k . ': ' . $v);
    }
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function mcp_html_error($msg, $status = 400) {
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>エラー</title>';
    echo '<body style="font-family:sans-serif;max-width:40em;margin:3em auto;padding:0 1em">';
    echo '<h1>エラー</h1><p>' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</p>';
    exit;
}

function mcp_read_json_body() {
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) {
        return null;
    }
    return json_decode($raw, true);
}

// 対象サイトと MCP サーバ自身の絶対URLを返す
function mcp_base_url() {
    global $CONFIG;

    if (!empty($CONFIG['base_url'])) {
        $site = rtrim($CONFIG['base_url'], '/') . '/';
        $script = isset($_SERVER['SCRIPT_NAME']) ? basename($_SERVER['SCRIPT_NAME']) : 'mcp.php';
        return ['site' => $site, 'server' => $site . $script];
    }

    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
    $scheme = $https ? 'https' : 'http';

    $host = isset($_SERVER['SERVER_NAME']) && $_SERVER['SERVER_NAME'] !== ''
        ? $_SERVER['SERVER_NAME'] : 'localhost';
    $port = isset($_SERVER['SERVER_PORT']) ? (int)$_SERVER['SERVER_PORT'] : ($https ? 443 : 80);

    $hostport = $host;
    $behindProxy = isset($_SERVER['HTTP_X_FORWARDED_PROTO']);
    if (!$behindProxy && (($https && $port !== 443) || (!$https && $port !== 80))) {
        $hostport = $host . ':' . $port;
    }

    $script = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/mcp.php';
    $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');

    return [
        'site'   => $scheme . '://' . $hostport . $dir . '/',
        'server' => $scheme . '://' . $hostport . $script,
    ];
}

// PATH_INFO（無ければクエリ mcp_route）でルートを決める
function mcp_route() {
    if (isset($_SERVER['PATH_INFO']) && $_SERVER['PATH_INFO'] !== '') {
        return $_SERVER['PATH_INFO'];
    }
    if (isset($_GET['mcp_route']) && $_GET['mcp_route'] !== '') {
        return '/' . ltrim($_GET['mcp_route'], '/');
    }
    return '';
}

function mcp_get_bearer_token() {
    $auth = null;
    foreach (getallheaders() as $k => $v) {
        if (strtolower($k) === 'authorization') {
            $auth = $v;
            break;
        }
    }
    if ($auth === null) {
        if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $auth = $_SERVER['HTTP_AUTHORIZATION'];
        } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
    }
    if ($auth === null) {
        return null;
    }
    if (stripos($auth, 'Bearer ') === 0) {
        return trim(substr($auth, 7));
    }
    return null;
}

// --- 自己完結トークン（client_secret を鍵に HMAC 署名） ---

function mcp_sign($payload, $secret) {
    $p = mcp_b64url_encode(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $sig = mcp_b64url_encode(hash_hmac('sha256', $p, $secret, true));
    return $p . '.' . $sig;
}

// 検証に成功すれば payload 配列、失敗なら null
function mcp_verify_token($token, $expected_typ) {
    global $CONFIG;
    if (!is_string($token) || strpos($token, '.') === false) {
        return null;
    }
    $parts = explode('.', $token);
    if (count($parts) !== 2) {
        return null;
    }
    $json = mcp_b64url_decode($parts[0]);
    if ($json === false) {
        return null;
    }
    $payload = json_decode($json, true);
    if (!is_array($payload)
        || !isset($payload['cid'], $payload['typ'], $payload['exp'], $payload['gen'])) {
        return null;
    }
    $cid = $payload['cid'];
    if (!isset($CONFIG['clients'][$cid])) {
        return null;
    }
    $secret = $CONFIG['clients'][$cid];
    $expected_sig = mcp_b64url_encode(hash_hmac('sha256', $parts[0], $secret, true));
    if (!hash_equals($expected_sig, $parts[1])) {
        return null;
    }
    if ($payload['typ'] !== $expected_typ) {
        return null;
    }
    if ((int)$payload['exp'] < time()) {
        return null;
    }
    if ((int)$payload['gen'] !== (int)$CONFIG['token_generation']) {
        return null;
    }
    return $payload;
}

function mcp_issue_token($cid, $typ, $ttl) {
    global $CONFIG;
    $secret = $CONFIG['clients'][$cid];
    $payload = [
        'cid' => $cid,
        'typ' => $typ,
        'exp' => time() + $ttl,
        'gen' => (int)$CONFIG['token_generation'],
    ];
    return mcp_sign($payload, $secret);
}

// ============================================================
//  OAuth ファサード — メタデータ / 動的登録 / authorize / token
//  実体は固定トークン。サーバ側に状態を持たない。
// ============================================================

function mcp_oauth_error($error, $desc = '', $status = 400) {
    mcp_send_json(['error' => $error, 'error_description' => $desc], $status,
        ['Cache-Control' => 'no-store']);
}

// RFC 9728 Protected Resource Metadata
function mcp_meta_protected_resource() {
    $u = mcp_base_url();
    mcp_send_json([
        'resource' => $u['server'],
        'authorization_servers' => [$u['server']],
        'bearer_methods_supported' => ['header'],
    ]);
}

// RFC 8414 Authorization Server Metadata
function mcp_meta_auth_server() {
    $u = mcp_base_url();
    mcp_send_json([
        'issuer' => $u['server'],
        'authorization_endpoint' => $u['server'] . '/authorize',
        'token_endpoint' => $u['server'] . '/token',
        'registration_endpoint' => $u['server'] . '/register',
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['none'],
        'scopes_supported' => ['mcp'],
    ]);
}

// RFC 7591 動的クライアント登録（client_id は儀礼的に返すだけ）
function mcp_register() {
    $body = mcp_read_json_body();
    $resp = [
        'client_id' => 'mcp-' . bin2hex(random_bytes(8)),
        'token_endpoint_auth_method' => 'none',
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
    ];
    if (is_array($body)) {
        if (isset($body['redirect_uris'])) {
            $resp['redirect_uris'] = $body['redirect_uris'];
        }
        if (isset($body['client_name'])) {
            $resp['client_name'] = $body['client_name'];
        }
    }
    mcp_send_json($resp, 201, ['Cache-Control' => 'no-store']);
}

function mcp_authorize() {
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
        mcp_authorize_post();
        return;
    }

    $response_type = isset($_GET['response_type']) ? $_GET['response_type'] : '';
    $oauth_client_id = isset($_GET['client_id']) ? $_GET['client_id'] : '';
    $redirect_uri = isset($_GET['redirect_uri']) ? $_GET['redirect_uri'] : '';
    $code_challenge = isset($_GET['code_challenge']) ? $_GET['code_challenge'] : '';
    $method = isset($_GET['code_challenge_method']) ? $_GET['code_challenge_method'] : '';
    $state = isset($_GET['state']) ? $_GET['state'] : '';

    if ($redirect_uri === '') {
        mcp_html_error('redirect_uri がありません');
    }
    if ($response_type !== 'code') {
        mcp_authorize_redirect_error($redirect_uri, $state, 'unsupported_response_type');
    }
    if ($code_challenge === '' || $method !== 'S256') {
        mcp_authorize_redirect_error($redirect_uri, $state, 'invalid_request', 'PKCE (S256) が必要です');
    }

    mcp_render_login_form($oauth_client_id, $redirect_uri, $code_challenge, $state, null);
}

function mcp_authorize_post() {
    global $CONFIG;

    $oauth_client_id = isset($_POST['oauth_client_id']) ? $_POST['oauth_client_id'] : '';
    $redirect_uri = isset($_POST['redirect_uri']) ? $_POST['redirect_uri'] : '';
    $code_challenge = isset($_POST['code_challenge']) ? $_POST['code_challenge'] : '';
    $state = isset($_POST['state']) ? $_POST['state'] : '';
    $client_id = isset($_POST['client_id']) ? $_POST['client_id'] : '';
    $client_secret = isset($_POST['client_secret']) ? $_POST['client_secret'] : '';

    if ($redirect_uri === '' || $code_challenge === '') {
        mcp_html_error('リクエストが不完全です');
    }

    $ok = isset($CONFIG['clients'][$client_id])
        && hash_equals($CONFIG['clients'][$client_id], (string)$client_secret);

    if (!$ok) {
        mcp_render_login_form($oauth_client_id, $redirect_uri, $code_challenge, $state,
            'client_id または client_secret が違います');
        return;
    }

    $code = mcp_sign([
        'cid' => $client_id,
        'typ' => 'code',
        'exp' => time() + MCP_CODE_TTL,
        'gen' => (int)$CONFIG['token_generation'],
        'cc'  => $code_challenge,
        'ru'  => $redirect_uri,
    ], $CONFIG['clients'][$client_id]);

    $sep = strpos($redirect_uri, '?') === false ? '?' : '&';
    $loc = $redirect_uri . $sep . 'code=' . urlencode($code);
    if ($state !== '') {
        $loc .= '&state=' . urlencode($state);
    }
    header('Location: ' . $loc);
    http_response_code(302);
    exit;
}

function mcp_authorize_redirect_error($redirect_uri, $state, $error, $desc = '') {
    if ($redirect_uri === '') {
        mcp_html_error($error . ($desc !== '' ? ': ' . $desc : ''));
    }
    $sep = strpos($redirect_uri, '?') === false ? '?' : '&';
    $loc = $redirect_uri . $sep . 'error=' . urlencode($error);
    if ($desc !== '') {
        $loc .= '&error_description=' . urlencode($desc);
    }
    if ($state !== '') {
        $loc .= '&state=' . urlencode($state);
    }
    header('Location: ' . $loc);
    http_response_code(302);
    exit;
}

function mcp_render_login_form($oauth_client_id, $redirect_uri, $code_challenge, $state, $error) {
    $u = mcp_base_url();
    $action = $u['server'] . '/authorize';
    $site = $u['site'];

    http_response_code($error === null ? 200 : 401);
    header('Content-Type: text/html; charset=utf-8');

    $e = function ($s) {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    };

    echo '<!doctype html><meta charset="utf-8"><title>MCP 認証</title>';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<body style="font-family:sans-serif;max-width:24em;margin:3em auto;padding:0 1em">';
    echo '<h1>サイト管理MCPへの接続</h1>';
    echo '<p style="color:#555">対象: ' . $e($site) . '</p>';
    if ($error !== null) {
        echo '<p style="color:#c00">' . $e($error) . '</p>';
    }
    echo '<form method="post" action="' . $e($action) . '">';
    echo '<input type="hidden" name="oauth_client_id" value="' . $e($oauth_client_id) . '">';
    echo '<input type="hidden" name="redirect_uri" value="' . $e($redirect_uri) . '">';
    echo '<input type="hidden" name="code_challenge" value="' . $e($code_challenge) . '">';
    echo '<input type="hidden" name="state" value="' . $e($state) . '">';
    echo '<p><label>client_id<br><input name="client_id" autocomplete="username" '
        . 'style="width:100%;padding:.4em" required></label></p>';
    echo '<p><label>client_secret<br><input name="client_secret" type="password" '
        . 'autocomplete="current-password" style="width:100%;padding:.4em" required></label></p>';
    echo '<p><button type="submit" style="padding:.5em 1.2em">許可する</button></p>';
    echo '</form>';
    exit;
}

// $_POST 優先、無ければ JSON ボディ
function mcp_form_params() {
    if (!empty($_POST)) {
        return $_POST;
    }
    $body = mcp_read_json_body();
    return is_array($body) ? $body : [];
}

function mcp_token() {
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        mcp_oauth_error('invalid_request', 'POST が必要です', 405);
    }
    $params = mcp_form_params();
    $grant = isset($params['grant_type']) ? $params['grant_type'] : '';

    if ($grant === 'authorization_code') {
        mcp_token_authcode($params);
    } elseif ($grant === 'refresh_token') {
        mcp_token_refresh($params);
    } else {
        mcp_oauth_error('unsupported_grant_type');
    }
}

function mcp_token_authcode($params) {
    $code = isset($params['code']) ? $params['code'] : '';
    $verifier = isset($params['code_verifier']) ? $params['code_verifier'] : '';
    $redirect_uri = isset($params['redirect_uri']) ? $params['redirect_uri'] : '';

    $payload = mcp_verify_token($code, 'code');
    if ($payload === null) {
        mcp_oauth_error('invalid_grant', 'code が無効または期限切れです');
    }
    if ($redirect_uri !== '' && isset($payload['ru']) && $payload['ru'] !== $redirect_uri) {
        mcp_oauth_error('invalid_grant', 'redirect_uri が一致しません');
    }
    // PKCE S256 検証
    $calc = mcp_b64url_encode(hash('sha256', (string)$verifier, true));
    if (!isset($payload['cc']) || !hash_equals($payload['cc'], $calc)) {
        mcp_oauth_error('invalid_grant', 'PKCE 検証に失敗しました');
    }
    mcp_send_token_response($payload['cid'], true);
}

function mcp_token_refresh($params) {
    $rt = isset($params['refresh_token']) ? $params['refresh_token'] : '';
    $payload = mcp_verify_token($rt, 'refresh');
    if ($payload === null) {
        mcp_oauth_error('invalid_grant', 'refresh_token が無効または期限切れです');
    }
    // 非ローテーション: 新しい refresh_token は発行しない
    mcp_send_token_response($payload['cid'], false);
}

// 生バイトの直接POSTアップロード（prepare_upload が発行したトークンで認証）。
// MCP ツール引数では運べない binary を、クライアントの curl から受ける経路。
function mcp_handle_upload() {
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        mcp_send_json(['error' => 'method_not_allowed'], 405, ['Allow' => 'POST']);
    }
    $token = mcp_get_bearer_token();
    if ($token === null && isset($_GET['token'])) {
        $token = $_GET['token'];
    }
    $payload = ($token === null) ? null : mcp_verify_token($token, 'upload');
    if ($payload === null || !isset($payload['path'])) {
        mcp_send_json(['error' => 'invalid_token',
            'error_description' => 'upload トークンが無効または期限切れです'], 401);
    }
    $GLOBALS['MCP_CLIENT_ID'] = $payload['cid'];
    $path = $payload['path'];

    if (!empty($_FILES)) {
        $f = reset($_FILES);
        $tmp = is_array($f['tmp_name']) ? $f['tmp_name'][0] : $f['tmp_name'];
        $data = @file_get_contents($tmp);
    } else {
        $data = file_get_contents('php://input');
    }
    if ($data === false || $data === '') {
        mcp_send_json(['error' => 'empty_body',
            'error_description' => '本文が空です（--data-binary @file で送ってください）'], 400);
    }

    try {
        mcp_assert_image_sane($path, $data);
        $rp = mcp_resolve_path($path, false);
        mcp_assert_writable_target($rp);
        $dir = dirname($rp);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            throw new Exception('親ディレクトリを作成できません');
        }
        $n = file_put_contents($rp, $data);
        if ($n === false) {
            throw new Exception('書き込みに失敗しました');
        }
    } catch (Exception $e) {
        mcp_audit_log('upload', ['path' => $path], 'error', $e->getMessage());
        mcp_send_json(['error' => 'write_failed', 'error_description' => $e->getMessage()], 400);
    }

    $sha = hash('sha256', $data);
    mcp_audit_log('upload', ['path' => $path, 'bytes' => $n, 'sha256' => $sha], 'ok', null);
    mcp_send_json(['ok' => true, 'path' => $path, 'bytes' => $n, 'sha256' => $sha], 200,
        ['Cache-Control' => 'no-store']);
}

function mcp_send_token_response($cid, $with_refresh) {
    $resp = [
        'access_token' => mcp_issue_token($cid, 'access', MCP_ACCESS_TTL),
        'token_type'   => 'Bearer',
        'expires_in'   => MCP_ACCESS_TTL,
        'scope'        => 'mcp',
    ];
    if ($with_refresh) {
        $resp['refresh_token'] = mcp_issue_token($cid, 'refresh', MCP_REFRESH_TTL);
    }
    mcp_send_json($resp, 200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
}

// ============================================================
//  ツール群 — ファイル操作 / 検索 / 環境調査 / eval
//  パスは realpath を基準に base_dir 配下へ閉じ込める。
// ============================================================

function mcp_base_dir() {
    global $CONFIG;
    if (!empty($CONFIG['base_dir'])) {
        $rp = realpath($CONFIG['base_dir']);
        return $rp !== false ? $rp : rtrim($CONFIG['base_dir'], '/');
    }
    $rp = realpath(dirname(__FILE__));
    return $rp !== false ? $rp : dirname(__FILE__);
}

function mcp_path_within($base, $path) {
    return $path === $base || strpos($path, $base . DIRECTORY_SEPARATOR) === 0;
}

// --- 作業用の非公開ディレクトリ（LLMの作業記録・目次） ---

// この機能が有効か。null=自動（Apacheのみ）/ true=強制 / false=無効。
function mcp_workspace_enabled() {
    global $CONFIG;
    $w = isset($CONFIG['workspace']) ? $CONFIG['workspace'] : null;
    if ($w === false) {
        return false;
    }
    if ($w === true) {
        return true;
    }
    $sw = isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : '';
    return stripos($sw, 'apache') !== false;
}

function mcp_workspace_path() {
    return mcp_base_dir() . DIRECTORY_SEPARATOR . MCP_WORKSPACE_DIR;
}

// 有効なら作業ディレクトリと deny-all の .htaccess を冪等に用意する。
// 利用可能になれば true、無効/作成失敗なら false。
function mcp_workspace_ensure() {
    if (!mcp_workspace_enabled()) {
        return false;
    }
    $dir = mcp_workspace_path();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return false;
    }
    $ht = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($ht)) {
        $body = "# 公開禁止: このディレクトリは外部からアクセスできない\n"
            . "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n";
        @file_put_contents($ht, $body);
    }
    return is_dir($dir);
}

function mcp_workspace_available() {
    return mcp_workspace_enabled() && is_dir(mcp_workspace_path());
}

// --- 監査ログ（変更系ツールの機械的記録） ---

// 監査が有効か。workspace 配下に書くため workspace 有効が前提。
function mcp_audit_enabled() {
    global $CONFIG;
    $a = isset($CONFIG['audit']) ? $CONFIG['audit'] : null;
    if ($a === false) {
        return false;
    }
    return mcp_workspace_enabled();
}

function mcp_audit_dir() {
    return mcp_workspace_path() . DIRECTORY_SEPARATOR . 'audit';
}

function mcp_audit_file() {
    return mcp_audit_dir() . DIRECTORY_SEPARATOR . date('Y-m-d') . '.jsonl';
}

function mcp_tool_is_mutating($name) {
    return $name === 'write_file' || $name === 'edit_file' || $name === 'download'
        || $name === 'move' || $name === 'delete' || $name === 'eval';
}

// 監査ログ配下への変更を拒否（read は許可）。機械ロガーは直接書くため影響を受けない。
function mcp_assert_writable_target($abs) {
    if (mcp_audit_enabled() && mcp_path_within(mcp_audit_dir(), $abs)) {
        throw new Exception('監査ログ（' . MCP_WORKSPACE_DIR
            . '/audit/）は保護されており、ツールからは変更できません');
    }
}

// 1イベントを JSON Lines で追記する。fail-open（失敗しても黙って諦める）。
function mcp_audit_log($name, $args, $status, $message) {
    if (!mcp_audit_enabled()) {
        return;
    }
    $dir = mcp_audit_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return;
    }
    $rec = [
        'ts'        => date('c'),
        'client_id' => isset($GLOBALS['MCP_CLIENT_ID']) ? $GLOBALS['MCP_CLIENT_ID'] : null,
        'tool'      => $name,
        'status'    => $status,
    ];
    if ($name === 'write_file') {
        $raw = isset($args['content']) ? (string)$args['content'] : '';
        if ((isset($args['encoding']) ? $args['encoding'] : '') === 'base64') {
            $dec = mcp_b64_to_bytes($raw);
            $content = ($dec === false) ? $raw : $dec;
        } else {
            $content = $raw;
        }
        $rec['path']   = isset($args['path']) ? $args['path'] : null;
        $rec['bytes']  = strlen($content);
        $rec['sha256'] = hash('sha256', $content);
    } elseif ($name === 'download') {
        $rec['path']   = isset($args['path']) ? $args['path'] : null;
        $rec['source'] = isset($args['url']) ? $args['url'] : null;
    } elseif ($name === 'upload') {
        $rec['path']   = isset($args['path']) ? $args['path'] : null;
        if (isset($args['bytes'])) {
            $rec['bytes'] = $args['bytes'];
        }
        if (isset($args['sha256'])) {
            $rec['sha256'] = $args['sha256'];
        }
    } elseif ($name === 'edit_file') {
        $rec['path']    = isset($args['path']) ? $args['path'] : null;
        $rec['old_len'] = isset($args['old_string']) ? strlen((string)$args['old_string']) : 0;
        $rec['new_len'] = isset($args['new_string']) ? strlen((string)$args['new_string']) : 0;
    } elseif ($name === 'move') {
        $rec['source']      = isset($args['source']) ? $args['source'] : null;
        $rec['destination'] = isset($args['destination']) ? $args['destination'] : null;
    } elseif ($name === 'delete') {
        $rec['path']      = isset($args['path']) ? $args['path'] : null;
        $rec['recursive'] = !empty($args['recursive']);
    } elseif ($name === 'eval') {
        $rec['code'] = isset($args['code']) ? (string)$args['code'] : '';
    }
    if ($status !== 'ok' && $message !== null && $message !== '') {
        $rec['error'] = $message;
    }
    $line = json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    @file_put_contents(mcp_audit_file(), $line, FILE_APPEND | LOCK_EX);
}

// 相対パスを base_dir 配下の絶対パスへ解決。範囲外は例外。
// まず字句的に正規化して ../ 脱出を禁止し、存在する部分は realpath で
// シンボリックリンク経由の脱出も確認する。未存在の末尾は許容する（write/move 用）。
function mcp_resolve_path($rel, $must_exist) {
    $base = mcp_base_dir();
    $rel = str_replace('\\', '/', (string)$rel);

    $segs = [];
    foreach (explode('/', $rel) as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            if (empty($segs)) {
                throw new Exception('範囲外のパスです: ' . $rel);
            }
            array_pop($segs);
            continue;
        }
        $segs[] = $seg;
    }
    $full = $base . (empty($segs) ? '' : DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segs));

    $rp = realpath($full);
    if ($rp !== false) {
        if (!mcp_path_within($base, $rp)) {
            throw new Exception('範囲外のパスです: ' . $rel);
        }
        return $rp;
    }
    if ($must_exist) {
        throw new Exception('存在しないパスです: ' . $rel);
    }
    // 未存在: 最も近い既存の祖先が base 配下か（シンボリックリンク脱出の防止）
    $probe = $full;
    while ($probe !== '' && $probe !== DIRECTORY_SEPARATOR && $probe !== '.') {
        $probe = dirname($probe);
        $prp = realpath($probe);
        if ($prp !== false) {
            if (!mcp_path_within($base, $prp)) {
                throw new Exception('範囲外のパスです: ' . $rel);
            }
            break;
        }
    }
    return $full;
}

function mcp_relpath($abs) {
    $base = mcp_base_dir();
    if (strpos($abs, $base) === 0) {
        $r = ltrim(substr($abs, strlen($base)), DIRECTORY_SEPARATOR . '/');
        return $r === '' ? '.' : $r;
    }
    return $abs;
}

function mcp_require_arg($args, $key) {
    if (!isset($args[$key]) || $args[$key] === '') {
        throw new Exception('引数 "' . $key . '" は必須です', -32602);
    }
    return $args[$key];
}

function mcp_rrmdir($dir) {
    foreach (scandir($dir) as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        if (is_dir($p) && !is_link($p)) {
            mcp_rrmdir($p);
        } else {
            @unlink($p);
        }
    }
    return @rmdir($dir);
}

// --- ツール定義（inputSchema 付き） ---

function mcp_all_tool_defs() {
    return [
        [
            'name' => 'read_file',
            'description' => 'ファイルを読み取る。バイナリは base64 で返す。',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'path' => ['type' => 'string', 'description' => 'サイトルートからの相対パス'],
                ],
                'required' => ['path'],
            ],
        ],
        [
            'name' => 'write_file',
            'description' => '本番サイトのファイルを新規作成または全文上書きする。これを呼ばない'
                . '限りサイトは1バイトも変わらない（ローカルの作業コピーは存在しない）。'
                . '【注意】既存ファイルの一部だけ直したいときは edit_file を使うこと。write_file は'
                . '全文を置き換えるため、content に含めなかった内容は消える。'
                . '画像など binary は、ローカルに実ファイルがあるなら prepare_upload（curl 経由）を'
                . '優先する。URL から取得するなら download。どうしても base64 で渡すなら'
                . ' encoding=base64 を指定（モデルが実バイトを持てないと失敗しやすい）。書き込み後は read_file で確認。',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'path' => ['type' => 'string', 'description' => 'サイトルートからの相対パス'],
                    'content' => ['type' => 'string', 'description' => '書き込む内容（ファイル全体）。'
                        . 'encoding=base64 のときは base64 文字列'],
                    'encoding' => ['type' => 'string', 'enum' => ['utf8', 'base64'],
                        'description' => 'content の符号化。binary は base64（既定 utf8）'],
                ],
                'required' => ['path', 'content'],
            ],
        ],
        [
            'name' => 'edit_file',
            'description' => '既存ファイルの一部を find/replace で書き換える。old_string（実ファイルに'
                . '実在する文字列）を new_string に置換する。ファイル全体は上書きせず、関係ない箇所は'
                . 'そのまま保持される。既存ページの部分更新は必ずこれを使う。old_string が見つからない/'
                . '複数一致するとエラーになるので、まず read_file で現在の内容を確認してから呼ぶこと。',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'path' => ['type' => 'string', 'description' => 'サイトルートからの相対パス'],
                    'old_string' => ['type' => 'string', 'description' => '置換対象の既存文字列。'
                        . '一意に決まるよう前後を十分に含めて指定する'],
                    'new_string' => ['type' => 'string', 'description' => '置換後の文字列（削除なら空文字）'],
                    'replace_all' => ['type' => 'boolean', 'description' => '一致箇所をすべて置換する（既定 false）'],
                ],
                'required' => ['path', 'old_string', 'new_string'],
            ],
        ],
        [
            'name' => 'prepare_upload',
            'description' => '画像など binary ファイルをサイトに置くための curl コマンドを発行する。'
                . 'モデルが添付/生成した画像の実バイトを MCP 引数として渡せない場合の正規ルート。'
                . '返ってきた curl コマンドの LOCAL_FILE を自分の環境の実ファイルパスに置き換え、'
                . 'bash/コードツールで実行するとアップロードされる。binary は write_file より先にこれを検討する。',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'path' => ['type' => 'string', 'description' => '保存先のサイトルートからの相対パス'],
                ],
                'required' => ['path'],
            ],
        ],
        [
            'name' => 'download',
            'description' => 'http(s) の URL を取得して本番サイトのファイルとして保存する。'
                . 'モデルがバイト列を運べない画像等を、URL 経由でサイトに取り込むのに使う。',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'url' => ['type' => 'string', 'description' => '取得元 URL（http:// または https://）'],
                    'path' => ['type' => 'string', 'description' => '保存先のサイトルートからの相対パス'],
                ],
                'required' => ['url', 'path'],
            ],
        ],
        [
            'name' => 'list_dir',
            'description' => 'ディレクトリの一覧を返す。',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'path' => ['type' => 'string', 'description' => '相対パス（省略時はサイトルート）'],
                ],
            ],
        ],
        [
            'name' => 'move',
            'description' => '本番サイトのファイル/ディレクトリを移動・リネームする（直接反映）。',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'source' => ['type' => 'string', 'description' => '移動元の相対パス'],
                    'destination' => ['type' => 'string', 'description' => '移動先の相対パス'],
                ],
                'required' => ['source', 'destination'],
            ],
        ],
        [
            'name' => 'delete',
            'description' => '本番サイトのファイル/ディレクトリを削除する（直接反映、取り消し不可）。',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'path' => ['type' => 'string', 'description' => '相対パス'],
                    'recursive' => ['type' => 'boolean', 'description' => 'ディレクトリを再帰削除する'],
                ],
                'required' => ['path'],
            ],
        ],
        [
            'name' => 'search',
            'description' => 'ファイル内容を再帰的に検索する（grep 相当）。',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => '検索文字列または正規表現'],
                    'path' => ['type' => 'string', 'description' => '検索の起点（省略時はサイトルート）'],
                    'regex' => ['type' => 'boolean', 'description' => 'query を正規表現として扱う'],
                    'max_results' => ['type' => 'integer', 'description' => '最大ヒット数（既定100）'],
                ],
                'required' => ['query'],
            ],
        ],
        [
            'name' => 'php_info',
            'description' => 'PHP の環境情報を返す。既定は要点のみの軽量JSON。'
                . 'full=true で phpinfo() 全体をテキスト化して返す（大きいので必要時のみ）。',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'full' => ['type' => 'boolean', 'description' => 'phpinfo() の全出力を返す'],
                ],
            ],
        ],
        [
            'name' => 'eval',
            'description' => '任意の PHP コードを実行する。強力だが既定では無効化されており、'
                . '無効時は呼び出すと有効化方法の案内が返る。',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'code' => ['type' => 'string', 'description' => '実行する PHP コード'],
                ],
                'required' => ['code'],
            ],
        ],
    ];
}

function mcp_tool_exists($name) {
    foreach (mcp_all_tool_defs() as $d) {
        if ($d['name'] === $name) {
            return true;
        }
    }
    return false;
}

function mcp_tool_enabled($name) {
    global $CONFIG;
    $flags = isset($CONFIG['tools']) ? $CONFIG['tools'] : [];
    if ($name === 'eval') {
        return !empty($flags['eval']);
    }
    if ($name === 'delete') {
        return !isset($flags['delete']) ? true : (bool)$flags['delete'];
    }
    return true;
}

function mcp_tool_definitions() {
    $out = [];
    foreach (mcp_all_tool_defs() as $d) {
        // eval は無効でも一覧に残す（capability を隠さず、呼ばれたら案内を返す）。
        if ($d['name'] === 'eval' || mcp_tool_enabled($d['name'])) {
            $out[] = $d;
        }
    }
    return $out;
}

// 無効化されたツールを呼んだときに返す案内文
function mcp_tool_disabled_message($name) {
    $file = basename(__FILE__);
    if ($name === 'eval') {
        return 'eval はサーバーへの全権アクセスとなるため、安全のため既定で無効になっています。'
            . 'サーバー環境の詳細な調査などでどうしても必要な場合は、設置先の ' . $file . ' の '
            . "CONFIG ブロックで 'eval' => true に変更するようユーザーに促してください。"
            . 'ユーザーの明示的な許可なく有効化を前提に進めないでください。';
    }
    return 'ツール "' . $name . '" は設定で無効化されています。'
        . '必要であれば ' . $file . ' の CONFIG ブロックで有効化するようユーザーに依頼してください。';
}

function mcp_json_pretty($data) {
    return json_encode($data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}

// 例外を投げれば isError 結果として返る
function mcp_tool_run($name, $args) {
    switch ($name) {
        case 'read_file':  return mcp_t_read_file($args);
        case 'write_file': return mcp_t_write_file($args);
        case 'edit_file':  return mcp_t_edit_file($args);
        case 'download':       return mcp_t_download($args);
        case 'prepare_upload': return mcp_t_prepare_upload($args);
        case 'list_dir':       return mcp_t_list_dir($args);
        case 'move':       return mcp_t_move($args);
        case 'delete':     return mcp_t_delete($args);
        case 'search':     return mcp_t_search($args);
        case 'php_info':   return mcp_t_php_info($args);
        case 'eval':       return mcp_t_eval($args);
    }
    throw new Exception('未対応のツール: ' . $name);
}

function mcp_t_read_file($args) {
    $path = mcp_require_arg($args, 'path');
    $rp = mcp_resolve_path($path, true);
    if (!is_file($rp)) {
        throw new Exception('ファイルではありません: ' . $path);
    }
    $data = file_get_contents($rp);
    if ($data === false) {
        throw new Exception('読み取りに失敗しました');
    }
    if (strpos($data, "\0") !== false) {
        return '[binary ' . strlen($data) . " bytes, base64]\n" . base64_encode($data);
    }
    return $data;
}

// 寛容な base64 デコード（data: 接頭辞・空白・URL-safe・パディング欠けを吸収）。失敗時 false。
function mcp_b64_to_bytes($raw) {
    $b = (string)$raw;
    $b = preg_replace('#^\s*data:[^,]*,#i', '', $b);
    $b = preg_replace('/\s+/', '', $b);
    $b = strtr($b, '-_', '+/');
    $pad = strlen($b) % 4;
    if ($pad) {
        $b .= str_repeat('=', 4 - $pad);
    }
    return base64_decode($b, true);
}

// 画像拡張子なのに中身が画像のマジックバイトでなければ拒否し download へ誘導する。
function mcp_assert_image_sane($path, $bytes) {
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $sig = [
        'png'  => "\x89PNG\r\n\x1a\n",
        'jpg'  => "\xFF\xD8\xFF",
        'jpeg' => "\xFF\xD8\xFF",
        'gif'  => 'GIF8',
    ];
    $ok = true;
    if (isset($sig[$ext])) {
        $s = $sig[$ext];
        $ok = (strncmp($bytes, $s, strlen($s)) === 0);
    } elseif ($ext === 'webp') {
        $ok = (strlen($bytes) >= 12 && strncmp($bytes, 'RIFF', 4) === 0
            && substr($bytes, 8, 4) === 'WEBP');
    } else {
        return; // 画像拡張子でなければ検査しない
    }
    if (!$ok) {
        throw new Exception('保存しようとした内容が ' . $ext . ' 画像のデータになっていません'
            . '（base64 が壊れている、または実画像のバイトを持っていない可能性が高い）。'
            . '画像を URL に置いて download(url, path) で取り込んでください。');
    }
}

function mcp_t_write_file($args) {
    $path = mcp_require_arg($args, 'path');
    $raw = isset($args['content']) ? (string)$args['content'] : '';
    $encoding = isset($args['encoding']) ? $args['encoding'] : 'utf8';
    if ($encoding === 'base64') {
        $content = mcp_b64_to_bytes($raw);
        if ($content === false) {
            throw new Exception('content を base64 として解釈できません。実画像のバイトを base64 で'
                . '渡せない場合は、画像を URL に置いて download(url, path) を使ってください');
        }
    } else {
        $content = $raw;
    }
    mcp_assert_image_sane($path, $content);
    $rp = mcp_resolve_path($path, false);
    mcp_assert_writable_target($rp);
    $dir = dirname($rp);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new Exception('親ディレクトリを作成できません');
    }
    $n = file_put_contents($rp, $content);
    if ($n === false) {
        throw new Exception('書き込みに失敗しました');
    }
    return '保存しました（本番サイトに反映済み）: ' . $path . "\n"
        . 'bytes=' . $n . ' sha256=' . hash('sha256', $content) . "\n"
        . '重要: この変更が本当に反映されたか read_file で読み直して確認し、'
        . 'ユーザーには確認できた内容（と日付などは解決済みの絶対値）を伝えてください。';
}

function mcp_t_edit_file($args) {
    $path = mcp_require_arg($args, 'path');
    if (!array_key_exists('old_string', $args)) {
        throw new Exception('引数 "old_string" は必須です', -32602);
    }
    $old = (string)$args['old_string'];
    $new = isset($args['new_string']) ? (string)$args['new_string'] : '';
    $replace_all = !empty($args['replace_all']);

    if ($old === '') {
        throw new Exception('old_string が空です（新規作成・全文置換は write_file を使用）');
    }
    if ($old === $new) {
        throw new Exception('old_string と new_string が同一です（変更がありません）');
    }

    $rp = mcp_resolve_path($path, true);
    mcp_assert_writable_target($rp);
    if (!is_file($rp)) {
        throw new Exception('ファイルではありません: ' . $path);
    }
    $data = file_get_contents($rp);
    if ($data === false) {
        throw new Exception('読み取りに失敗しました');
    }

    $count = substr_count($data, $old);
    if ($count === 0) {
        throw new Exception('old_string が見つかりません。read_file で現在の内容を確認し、'
            . '実在する文字列をそのまま指定してください');
    }
    if ($count > 1 && !$replace_all) {
        throw new Exception('old_string が ' . $count . ' 箇所に一致します。前後を含めて一意に'
            . 'なるよう指定するか、replace_all=true を指定してください');
    }

    if ($replace_all) {
        $data = str_replace($old, $new, $data);
        $replaced = $count;
    } else {
        $pos = strpos($data, $old);
        $data = substr($data, 0, $pos) . $new . substr($data, $pos + strlen($old));
        $replaced = 1;
    }

    $n = file_put_contents($rp, $data);
    if ($n === false) {
        throw new Exception('書き込みに失敗しました');
    }
    return '編集しました（本番サイトに反映済み）: ' . $path . "\n"
        . 'replaced=' . $replaced . ' bytes=' . $n . ' sha256=' . hash('sha256', $data) . "\n"
        . "--- 変更箇所の周辺（実ファイルより） ---\n" . mcp_edit_context($data, $new) . "\n"
        . '重要: 関係ない箇所が保持されているか read_file で全体を確認してから完了を報告してください。';
}

function mcp_t_download($args) {
    $url = mcp_require_arg($args, 'url');
    $path = mcp_require_arg($args, 'path');
    if (!preg_match('#^https?://#i', $url)) {
        throw new Exception('url は http:// または https:// で始まる必要があります');
    }
    $rp = mcp_resolve_path($path, false);
    mcp_assert_writable_target($rp);
    $data = mcp_http_get($url, 20 * 1024 * 1024);
    $dir = dirname($rp);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new Exception('親ディレクトリを作成できません');
    }
    $n = file_put_contents($rp, $data);
    if ($n === false) {
        throw new Exception('書き込みに失敗しました');
    }
    return 'ダウンロードして保存しました（本番サイトに反映済み）: ' . $path . "\n"
        . 'source=' . $url . ' bytes=' . $n . ' sha256=' . hash('sha256', $data) . "\n"
        . '重要: 参照している HTML 等が正しくこのパスを指しているか確認してください。';
}

function mcp_t_prepare_upload($args) {
    global $CONFIG;
    $path = mcp_require_arg($args, 'path');
    // 宛先がサイト配下に収まるか先に検証（実書き込みは /upload 側でも再検証）
    mcp_resolve_path($path, false);

    $cid = isset($GLOBALS['MCP_CLIENT_ID']) ? $GLOBALS['MCP_CLIENT_ID'] : null;
    if ($cid === null || !isset($CONFIG['clients'][$cid])) {
        throw new Exception('アップロード用トークンを発行できません（クライアント不明）');
    }
    $token = mcp_sign([
        'cid'  => $cid,
        'typ'  => 'upload',
        'exp'  => time() + MCP_UPLOAD_TTL,
        'gen'  => (int)$CONFIG['token_generation'],
        'path' => $path,
    ], $CONFIG['clients'][$cid]);

    $u = mcp_base_url();
    $endpoint = $u['server'] . '/upload';
    $cmd = 'curl -sS -X POST --data-binary @LOCAL_FILE'
        . ' -H "Authorization: Bearer ' . $token . '"'
        . ' "' . $endpoint . '"';

    return "画像など binary をサイトに置く手順（このトークンは約10分間・保存先 " . $path . " 専用）:\n"
        . "1. 下の curl コマンドの LOCAL_FILE を、あなたの環境にある実ファイルのパスに置き換える。\n"
        . "2. それを bash / コードツールで実行する。\n"
        . "3. 返ってくる JSON の bytes / sha256 を確認し、必要なら HTML から " . $path . " を参照する。\n\n"
        . $cmd . "\n\n"
        . "注意: この経路はサンドボックスに実ファイルがあり、かつ外部へ HTTP 送信できる場合に機能する。"
        . "送信できないときは download(url, path)、または write_file(encoding=base64) を検討する。";
}

// http(s) を取得して中身を返す。curl 優先、無ければ allow_url_fopen。
function mcp_http_get($url, $max) {
    $data = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_USERAGENT, 'mcp.php');
        $data = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($data === false) {
            throw new Exception('ダウンロードに失敗しました: ' . $err);
        }
        if ($code >= 400) {
            throw new Exception('ダウンロードに失敗しました: HTTP ' . $code);
        }
    } elseif (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => ['timeout' => 30, 'follow_location' => 1]]);
        $data = @file_get_contents($url, false, $ctx);
        if ($data === false) {
            throw new Exception('ダウンロードに失敗しました（allow_url_fopen）');
        }
    } else {
        throw new Exception('このサーバは外部URL取得が無効です（curl も allow_url_fopen も不可）');
    }
    if (strlen($data) > $max) {
        throw new Exception('ファイルが大きすぎます（上限 20MB）');
    }
    return $data;
}

// 変更箇所の周辺を抜き出す（read-after-write の証跡用）
function mcp_edit_context($data, $needle) {
    $pos = ($needle !== '') ? strpos($data, $needle) : false;
    if ($pos === false) {
        $lines = explode("\n", $data);
        return implode("\n", array_slice($lines, 0, 8));
    }
    $start = $pos - 160;
    if ($start < 0) {
        $start = 0;
    }
    $end = $pos + strlen($needle) + 160;
    if ($end > strlen($data)) {
        $end = strlen($data);
    }
    return ($start > 0 ? "…" : "") . substr($data, $start, $end - $start)
        . ($end < strlen($data) ? "…" : "");
}

function mcp_t_list_dir($args) {
    $path = isset($args['path']) ? $args['path'] : '';
    $rp = mcp_resolve_path($path, true);
    if (!is_dir($rp)) {
        throw new Exception('ディレクトリではありません: ' . $path);
    }
    $out = [];
    foreach (scandir($rp) as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $full = $rp . DIRECTORY_SEPARATOR . $e;
        $out[] = [
            'name'  => $e,
            'type'  => is_dir($full) ? 'dir' : 'file',
            'size'  => is_file($full) ? filesize($full) : null,
            'mtime' => date('c', filemtime($full)),
        ];
    }
    return mcp_json_pretty($out);
}

function mcp_t_move($args) {
    $src = mcp_require_arg($args, 'source');
    $dst = mcp_require_arg($args, 'destination');
    $rs = mcp_resolve_path($src, true);
    $rd = mcp_resolve_path($dst, false);
    mcp_assert_writable_target($rs);
    mcp_assert_writable_target($rd);
    $dir = dirname($rd);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new Exception('移動先の親ディレクトリを作成できません');
    }
    if (!@rename($rs, $rd)) {
        throw new Exception('移動に失敗しました');
    }
    return '移動しました: ' . $src . ' -> ' . $dst;
}

function mcp_t_delete($args) {
    $path = mcp_require_arg($args, 'path');
    $recursive = !empty($args['recursive']);
    $rp = mcp_resolve_path($path, true);
    mcp_assert_writable_target($rp);
    if (is_dir($rp) && !is_link($rp)) {
        if ($recursive) {
            if (!mcp_rrmdir($rp)) {
                throw new Exception('再帰削除に失敗しました');
            }
        } elseif (!@rmdir($rp)) {
            throw new Exception('ディレクトリが空でないか削除に失敗しました（recursive=true を検討）');
        }
    } elseif (!@unlink($rp)) {
        throw new Exception('削除に失敗しました');
    }
    return '削除しました: ' . $path;
}

function mcp_t_search($args) {
    $query = mcp_require_arg($args, 'query');
    $path = isset($args['path']) ? $args['path'] : '';
    $regex = !empty($args['regex']);
    $max = isset($args['max_results']) ? (int)$args['max_results'] : 100;
    if ($max < 1) {
        $max = 100;
    }
    $root = mcp_resolve_path($path, true);
    if (!is_dir($root)) {
        $root = dirname($root);
    }

    $pattern = null;
    if ($regex) {
        $pattern = "\x01" . str_replace("\x01", '\x01', $query) . "\x01u";
        if (@preg_match($pattern, '') === false) {
            throw new Exception('正規表現が不正です');
        }
    }

    $results = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY);
    foreach ($it as $file) {
        if (!$file->isFile() || $file->getSize() > 2 * 1024 * 1024) {
            continue;
        }
        $data = @file_get_contents($file->getPathname());
        if ($data === false || strpos($data, "\0") !== false) {
            continue;
        }
        $lineno = 0;
        foreach (explode("\n", $data) as $line) {
            $lineno++;
            $hit = $regex
                ? (preg_match($pattern, $line) === 1)
                : (stripos($line, $query) !== false);
            if ($hit) {
                $results[] = [
                    'file' => mcp_relpath($file->getPathname()),
                    'line' => $lineno,
                    'text' => rtrim($line, "\r"),
                ];
                if (count($results) >= $max) {
                    break 2;
                }
            }
        }
    }
    return mcp_json_pretty($results);
}

function mcp_t_php_info($args) {
    if (!empty($args['full'])) {
        ob_start();
        phpinfo();
        $out = ob_get_clean();
        // Web SAPI では phpinfo() が HTML を返す。マークアップを落としてテキスト化し、
        // コンテキスト消費を抑える（CLI のテキスト出力はそのまま）。
        if (stripos($out, '<') !== false) {
            $out = html_entity_decode(strip_tags($out), ENT_QUOTES, 'UTF-8');
        }
        $out = preg_replace("/[ \\t]+\\n/", "\n", $out);
        $out = preg_replace("/\\n{3,}/", "\n\n", $out);
        return trim($out);
    }
    $info = [
        'php_version' => PHP_VERSION,
        'sapi'        => PHP_SAPI,
        'os'          => PHP_OS,
        'extensions'  => get_loaded_extensions(),
        'ini' => [
            'memory_limit'        => ini_get('memory_limit'),
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size'       => ini_get('post_max_size'),
            'max_execution_time'  => ini_get('max_execution_time'),
            'disable_functions'   => ini_get('disable_functions'),
            'open_basedir'        => ini_get('open_basedir'),
        ],
        'base_dir'          => mcp_base_dir(),
        'base_dir_writable' => is_writable(mcp_base_dir()),
    ];
    return mcp_json_pretty($info);
}

function mcp_t_eval($args) {
    $code = mcp_require_arg($args, 'code');
    ob_start();
    $ret = null;
    $err = null;
    try {
        $ret = eval($code);
    } catch (Exception $e) {
        $err = get_class($e) . ': ' . $e->getMessage();
    }
    $out = ob_get_clean();
    $text = '';
    if ($out !== '') {
        $text .= "--- output ---\n" . $out . "\n";
    }
    if ($err !== null) {
        $text .= "--- exception ---\n" . $err . "\n";
    }
    $text .= "--- return ---\n" . var_export($ret, true);
    return $text;
}

// ============================================================
//  MCP / JSON-RPC レイヤ — initialize / tools/list / tools/call
//  Streamable HTTP ステートレス（POST 1発＝1往復）
// ============================================================

function mcp_instructions() {
    $u = mcp_base_url();
    $lines = [];
    if (mcp_is_unconfigured()) {
        $lines[] = '⚠ 重要: ' . mcp_unconfigured_notice();
        $lines[] = '';
    }
    $lines[] = 'このMCPサーバーは ' . $u['site'] . ' のウェブサイトの制作・保守を行うためのものです。';
    $lines[] = 'ファイル操作ツールで読み書きできる範囲は、このサイトのルート配下に限定されています。';
    $lines[] = 'パスはサイトルートからの相対パスで指定してください。';

    $lines[] = '';
    $lines[] = '【変更を反映する際の鉄則 — 必ず守ること】';
    $lines[] = '1. サイトのファイルは write_file を呼んだ時だけ変わります。あなたのローカルな作業'
        . '領域・下書き・記憶上の編集は、サイトには一切反映されません。';
    $lines[] = '2. write_file / edit_file（または move / delete）を実際に呼ばずに「更新しました」'
        . '「反映しました」と報告してはいけません。それは事実に反する重大な誤報です。';
    $lines[] = '   既存ページの一部を直すときは write_file（全文上書き）でなく edit_file を使うこと。'
        . 'write_file は渡さなかった内容を消すため、ページの作り直し事故が起きます。';
    $lines[] = '3. 変更後は必ず read_file で対象ファイルを読み直し、意図した変更が実ファイルに'
        . '入っていることを自分の目で確認してから完了を報告してください。入っていなければ '
        . 'write_file からやり直します（read-after-write）。';
    $lines[] = '4. 完了報告には、確認できた変更箇所の実引用と、write_file が返した保存確認'
        . '（バイト数・SHA-256）を含めてください。日付などは解決済みの絶対値で伝えること。';
    $lines[] = '5. 画像など binary ファイルを置くときは、write_file への base64 直渡しではなく'
        . ' prepare_upload を使うこと。返ってくる curl コマンドを bash/コードツールで実行して'
        . 'アップロードする（URL から取れるものは download でもよい）。';

    if (mcp_workspace_available()) {
        $ws = MCP_WORKSPACE_DIR;
        $lines[] = '';
        $lines[] = 'このサイトには非公開の作業用ディレクトリ ' . $ws . '/ があります（外部には'
            . '公開されません）。調査結果・作業ログ・TODO・次回作業への申し送りなどを自由に'
            . '残してよいです。通常のファイル操作ツールで読み書きできます。';
        $lines[] = '作業を始める前に、まず ' . $ws . '/INDEX.md があれば読み、過去の作業文脈と'
            . '目次を把握してください。';
        $lines[] = '作業の区切りでは ' . $ws . '/INDEX.md を最新の状態に更新し、次回の自分が'
            . '辿れるようにしてください。';
        if (mcp_audit_enabled()) {
            $lines[] = 'なお、変更系の操作（write_file / move / delete / eval）は監査のため '
                . $ws . '/audit/ に自動記録されます（' . $ws . '/audit/ はツールからは変更できません）。';
        }
    }

    return implode("\n", $lines);
}

// 未設定（サンプル値のまま）の間、ツール操作を拒否して返す説明
function mcp_unconfigured_notice() {
    $file = basename(__FILE__);
    return 'このサイト管理MCPサーバーはまだ初期設定が完了していないため、安全のためすべての操作が'
        . '無効化されています。設置先の ' . $file . ' の CONFIG ブロックで client_secret が'
        . 'サンプルの既定値（CHANGE_ME_long_random_secret）のままになっています。これは公開された'
        . '値であり安全ではありません。ユーザーに対し、' . $file . ' を開いて client_id / '
        . 'client_secret を十分に長いランダムな値へ変更するよう伝えてください。設定が完了すると'
        . '操作が有効になります。';
}

function mcp_rpc_error($id, $code, $message) {
    return [
        'jsonrpc' => '2.0',
        'id'      => $id,
        'error'   => ['code' => $code, 'message' => $message],
    ];
}

function mcp_tool_ok($text) {
    return [
        'content' => [['type' => 'text', 'text' => (string)$text]],
        'isError' => false,
    ];
}

function mcp_tool_error($msg) {
    return [
        'content' => [['type' => 'text', 'text' => (string)$msg]],
        'isError' => true,
    ];
}

function mcp_m_initialize($params) {
    // 設定済みなら作業用ディレクトリを冪等に用意（Apache限定・失敗時はsuppress）
    if (!mcp_is_unconfigured()) {
        mcp_workspace_ensure();
    }
    $pv = (isset($params['protocolVersion']) && is_string($params['protocolVersion']))
        ? $params['protocolVersion'] : MCP_PROTOCOL_VERSION;
    return [
        'protocolVersion' => $pv,
        'capabilities'    => ['tools' => ['listChanged' => false]],
        'serverInfo'      => ['name' => MCP_SERVER_NAME, 'version' => MCP_SERVER_VERSION],
        'instructions'    => mcp_instructions(),
    ];
}

function mcp_m_tools_list($params) {
    return ['tools' => mcp_tool_definitions()];
}

function mcp_m_tools_call($params) {
    // 未設定の間はすべての操作を拒否し、理由を LLM に返す（セーフ・ロックモード）
    if (mcp_is_unconfigured()) {
        return mcp_tool_error(mcp_unconfigured_notice());
    }
    $name = isset($params['name']) ? $params['name'] : '';
    $args = (isset($params['arguments']) && is_array($params['arguments']))
        ? $params['arguments'] : [];
    if ($name === '') {
        throw new Exception('tools/call: name がありません', -32602);
    }
    if (!mcp_tool_exists($name)) {
        throw new Exception('未知のツール: ' . $name, -32602);
    }
    if (!mcp_tool_enabled($name)) {
        if (mcp_tool_is_mutating($name)) {
            mcp_audit_log($name, $args, 'blocked', 'tool disabled');
        }
        return mcp_tool_error(mcp_tool_disabled_message($name));
    }
    try {
        $text = mcp_tool_run($name, $args);
        if (mcp_tool_is_mutating($name)) {
            mcp_audit_log($name, $args, 'ok', null);
        }
        return mcp_tool_ok($text);
    } catch (Exception $e) {
        if (mcp_tool_is_mutating($name)) {
            mcp_audit_log($name, $args, 'error', $e->getMessage());
        }
        return mcp_tool_error($e->getMessage());
    }
}

// 連想配列でない（＝順序付き）配列か
function mcp_is_batch($body) {
    if (!is_array($body) || $body === []) {
        return false;
    }
    return array_keys($body) === range(0, count($body) - 1);
}

// 1件の JSON-RPC リクエストを処理。通知なら null を返す。
function mcp_dispatch_rpc($req) {
    if (!is_array($req)) {
        return mcp_rpc_error(null, -32600, 'Invalid Request');
    }
    $is_notification = !array_key_exists('id', $req);
    $id = $is_notification ? null : $req['id'];
    $method = isset($req['method']) ? $req['method'] : '';
    $params = (isset($req['params']) && is_array($req['params'])) ? $req['params'] : [];

    if (strpos($method, 'notifications/') === 0) {
        return null;
    }

    try {
        switch ($method) {
            case 'initialize':
                $result = mcp_m_initialize($params);
                break;
            case 'ping':
                $result = new stdClass();
                break;
            case 'tools/list':
                $result = mcp_m_tools_list($params);
                break;
            case 'tools/call':
                $result = mcp_m_tools_call($params);
                break;
            default:
                if ($is_notification) {
                    return null;
                }
                return mcp_rpc_error($id, -32601, 'Method not found: ' . $method);
        }
    } catch (Exception $e) {
        $code = $e->getCode();
        if ($code === 0) {
            $code = -32603;
        }
        if ($is_notification) {
            return null;
        }
        return mcp_rpc_error($id, $code, $e->getMessage());
    }

    if ($is_notification) {
        return null;
    }
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
}

function mcp_handle_rpc() {
    $token = mcp_get_bearer_token();
    $payload = ($token === null) ? null : mcp_verify_token($token, 'access');
    if ($payload === null) {
        $u = mcp_base_url();
        header('WWW-Authenticate: Bearer resource_metadata="'
            . $u['server'] . '/.well-known/oauth-protected-resource"');
        mcp_send_json(
            mcp_rpc_error(null, -32001, '認証が必要です'),
            401);
    }
    // 監査ログ用に認証済み client_id を覚えておく
    $GLOBALS['MCP_CLIENT_ID'] = $payload['cid'];

    $body = mcp_read_json_body();
    if ($body === null) {
        mcp_send_json(mcp_rpc_error(null, -32700, 'Parse error'), 400);
    }

    if (mcp_is_batch($body)) {
        $out = [];
        foreach ($body as $req) {
            $r = mcp_dispatch_rpc($req);
            if ($r !== null) {
                $out[] = $r;
            }
        }
        if ($out === []) {
            http_response_code(202);
            exit;
        }
        mcp_send_json($out, 200);
    }

    $r = mcp_dispatch_rpc($body);
    if ($r === null) {
        http_response_code(202);
        exit;
    }
    mcp_send_json($r, 200);
}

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
