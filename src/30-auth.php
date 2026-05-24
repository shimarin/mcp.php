<?php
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
