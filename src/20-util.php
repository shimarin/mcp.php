<?php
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
