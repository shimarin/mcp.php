<?php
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
