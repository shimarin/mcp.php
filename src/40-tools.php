<?php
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
