# 総合Webサイト管理MCPサーバー

PHPが動くWebサーバのドキュメントルートにPHPファイルを1枚置くだけで、AIエージェントが
MCP経由でサイトの制作・保守を行えるようにするリモートMCPサーバー。

レンタルサーバ等にFTPアップロードするだけで動くことを狙う、依存ゼロ・単一ファイル構成。

## 想定する使い方

- `mcp.php`（単一ファイル）をサイトのドキュメントルートに設置する
- AIプラットフォームにリモートMCPサーバーとして登録する
- `mcp.php` が一連のファイル操作・サイト管理ツールを提供する
- AIエージェントはMCPサーバーを通じてサイトの制作やメンテナンスを行う

想定ユーザーは、もともと露出したFTPサーバへ固定ID・パスワードで接続してサイトを管理して
いる層。`mcp.php` を設置しても漏洩時のリスクレベルは上がらない（漏洩のシナリオは増えうる）
という前提に立つ。

## 始め方

設置から AI プラットフォーム登録までの手順は **[docs/getting-started.md](docs/getting-started.md)**
を参照。最短では「`mcp.php` をドキュメントルートに置く → 冒頭 `$CONFIG` の `client_secret` を
強いランダム値に変える → MCPクライアントに URL を登録してログイン」。

以降のセクションは設計・内部仕様の説明（What/How）。設計判断の理由（Why）は
[docs/adr/](docs/adr/) を参照。

## 形態

- 配布物は `mcp.php` 単一ファイル。URLルーティングは rewrite 不要（PATH_INFO で1枚に吸収）。
  ただし **Apache の FastCGI 構成では、Bearer トークンを PHP に通すため同梱の `.htaccess` を
  併せて設置する**（mod_php / nginx+PHP-FPM では不要）。詳細は
  [getting-started](docs/getting-started.md) と [ADR-0013](docs/adr/0013-shared-host-authorization-and-htaccess.md)
- well-known を含むすべてのURLを PATH_INFO で1枚に吸収する（後述）
- **任意のファイル名にリネームして動く**。URLは実行時に `SCRIPT_NAME` から導出するため、
  ランダムな名前（例 `x7f3k9.php`）に変えればエンドポイントが推測されにくくなる（security
  by obscurity）。無認証の素の GET には素性を返さず 404 を返すので、設置していること自体を
  気取られにくい
- 開発時は機能別に分割したPHPスクリプトとして書き、Python製の結合（＋minify）ツールで
  `mcp.php` を生成する。生成は Makefile から呼び出す

## ディレクトリ構成とビルド

```
src/
  00-header.php   設定ブロック + 定数
  10-compat.php   COMPAT（polyfill層）
  20-util.php     HTTP入出力 / URL組み立て / 署名トークン
  30-auth.php     OAuthファサード（メタデータ / authorize / token / register）
  40-tools.php    ツール群 + パス閉じ込め
  50-mcp.php      JSON-RPC / MCP メソッド
  90-main.php     ルーティング（エントリポイント）
build/build.py    結合ツール
Makefile
mcp.php           生成物（配布物）
.htaccess         Apache FastCGI 向け（Authorization を PHP に渡す。mcp.php と一緒に配布）
```

```sh
make            # src/*.php を結合して mcp.php を生成し php -l で検査
make minify     # 軽量minify版を生成
make clean
make PHP_TARGET=7.0   # 目標を上げると不要な @compat ブロックを自動除外
```

結合ツールは各ソースの `<?php`/`?>` を除去して1枚に連結し、`@compat-since` が目標バージョン
以下のpolyfillブロックを除外する。`CONFIG` ブロックは minify 時も保護される。

## トランスポート

- MCP の **Streamable HTTP をステートレス運用**する
- `POST /mcp.php` に JSON-RPC を1リクエスト送ると、`application/json` で1レスポンスを返す
  （1往復で完結）
- SSE や `Mcp-Session-Id` による長時間接続・セッション保持は使わない。`initialize` も毎回
  独立に処理する

PHPのリクエストごとに起動するモデルと相性がよい。

## 認証（見た目OAuth・サーバ側に状態を持たない）

最近のMCPクライアントはOAuthの作法を要求することが多いため、表面上だけ OAuth 2.1 の作法を
踏襲する。実体は固定トークンであり、サーバ側はトークンDBもセッションも持たない。

肝は、**authorization code も access token も refresh token も、`client_secret` から導出した鍵で
HMAC署名した自己完結トークンにする**こと。これによりエンドポイント間で状態を保存する必要が
なくなり、別途の署名用マスター鍵も不要になる。各トークンは発行元クライアントの `client_secret`
で署名されるため、`client_secret` を知る正規利用者以外はトークンを偽造できない。

### フロー

1. `/authorize`（GET）→ ログインフォームを表示。`client_id` / `redirect_uri` /
   `code_challenge`(PKCE) / `state` を保持する
2. フォームPOSTで `client_secret` を検証 → 一致したら **authorization code** を発行。
   code は `{client_id, code_challenge, redirect_uri, exp}` をHMAC署名した改ざん不可な文字列
   （PKCEのchallengeを内包するため、`/authorize`〜`/token` 間で状態保存が不要）
3. `/token` → code の署名を検証し、PKCE（`code_verifier` の SHA256 が `code_challenge` と
   一致すること）を確認 → **access_token** と **refresh_token** を発行
4. `POST /mcp.php` → `Authorization: Bearer` を再計算で検証する（DB参照なし）

### トークン仕様

- access_token / refresh_token はいずれも `{client_id, exp, token_generation}` を、その
  `client_id` に対応する `client_secret` を鍵としてHMAC署名したミニJWT相当のblob
- **access_token TTL = 1時間**：毎リクエストで送信される短命クレデンシャル
- **refresh_token TTL = 30日**：`/token` にのみ送られる長命クレデンシャル。期限切れのたびに
  ブラウザでOAuthをやり直さずに済む
- **refresh_token は非ローテーション**（DBレスのため再利用検知はできない、と割り切る）

### 失効

DBを持たないため個別のトークン失効はできない。代わりに設定の `token_generation`（整数）を
署名に混ぜておき、これをインクリメントすると**全トークンを一括失効**できる。これが唯一の
非常停止レバー。多人数での利用を想定しないため、個別管理は不要と判断している。

## URLルーティング

`/.well-known/...` は固定パスのため通常は単一ファイルで応答できないが、`mcp.php` の後ろに
パスを付ける PATH_INFO 形式（`mcp.php/.well-known/...`）を使えば、Apache+PHP の既定
（`AcceptPathInfo`）や標準的な nginx+php-fpm 構成でリクエストが `mcp.php` に届く。
`$_SERVER['PATH_INFO']` で振り分けることで、rewrite なしに全URLを1枚で吸収する。

サーバURL = `https://example.com/mcp.php` の場合：

| クライアントが叩くURL | `mcp.php` 内の処理 |
|---|---|
| `POST mcp.php`（無認証） | 401 + `WWW-Authenticate: Bearer resource_metadata="…/mcp.php/.well-known/oauth-protected-resource"` |
| `mcp.php/.well-known/oauth-protected-resource` | Protected Resource Metadata（RFC 9728）。`authorization_servers: ["…/mcp.php"]` |
| `mcp.php/.well-known/oauth-authorization-server` | Authorization Server Metadata（RFC 8414）。authorize/token/register のURLを明示 |
| `mcp.php/authorize` | ログインフォーム → code発行 |
| `mcp.php/token` | code検証 → access_token / refresh_token |
| `mcp.php/register` | 動的クライアント登録（RFC 7591）。client_idを返すのみ |
| `POST mcp.php/upload` | `prepare_upload` が発行した upload トークンで binary を直接受信し保存 |
| `POST mcp.php`（Bearer付） | JSON-RPC本体（initialize / tools/list / tools/call …） |

唯一の前提はホストが PATH_INFO を `mcp.php` に渡すこと。これが無効な環境向けには、クエリ形式
（`mcp.php?...`）へのフォールバックの余地を残す。

## MCP instructions（管理対象サイトの明示）

`initialize` 応答の `instructions` フィールドを動的に組み立て、このサーバがどのサイトを管理する
ためのものかをエージェントに明示する。

> このMCPサーバーは `https://example.com/path/` のウェブサイトの制作・保守を行うためのものです。

絶対URLは設定の `base_url`（null のときは `$_SERVER` から自動検出）を用いて組み立てる：

- **ホスト名**：`SERVER_NAME`（サーバ設定由来で改ざんされにくい）を基本とする。クライアント由来で
  操作可能な `HTTP_HOST` は使わない
- **スキーム**：`$_SERVER['HTTPS']` / `SERVER_PORT` で判定。リバースプロキシ下では `X-Forwarded-Proto`
  も考慮する
- **パス**：`dirname($_SERVER['SCRIPT_NAME'])` から `mcp.php` のあるディレクトリ＝管理対象サイトの
  ルートを導出し、末尾スラッシュを正規化する

この絶対URL組み立てロジックは、OAuthのwell-knownメタデータや `WWW-Authenticate` ヘッダのURL生成
でも共有する。

## 提供ツール

| ツール | 概要 | 既定 |
|---|---|---|
| `read_file` | ファイル読み取り | on |
| `write_file` | ファイル新規作成・全文上書き（`encoding=base64` で binary 可） | on |
| `edit_file` | 既存ファイルの部分置換（find/replace） | on |
| `download` | http(s) URL を取得してサイトに保存（画像等） | on |
| `prepare_upload` | binary 直接アップロード用の curl コマンドを発行（→ `/upload`） | on |
| `list_dir` | ディレクトリ一覧 | on |
| `move` | 移動・リネーム | on |
| `delete` | 削除 | on（offにできる） |
| `search` | grep相当の検索 | on |
| `php_info` | 環境調査（phpinfo等） | on |
| `eval` | 任意PHPコード実行 | **off**（明示的に有効化） |

`eval` は既定オフでも `tools/list` には常に出す（capabilityを隠さない）。オフのまま呼ばれた
ときは「安全のため既定オフであること、必要ならユーザーに有効化を促すこと」を伝えるエラー
メッセージを返す。`delete` は既定オン・オプトアウト型のため、オフ時は一覧から外す。

### パスの閉じ込め

ファイル操作は base_dir 配下に閉じ込める。まず相対パスを**字句的に正規化**して（`.` を除去、
`..` で base より上に出ようとしたら拒否）`../` 脱出を防ぎ、既存パスは `realpath` で再確認して
シンボリックリンク経由の脱出も検出する。未存在の末尾は許容するため、`write_file` / `move` で
ネストした新規パスも作成できる。詳細は [ADR-0007](docs/adr/0007-path-confinement.md)。

`eval` は任意コード実行のため閉じ込めの対象外（別格扱い）であり、既定で無効。

## PHP互換性方針

主な対象ユーザーはEOL済みの古いPHPを使い続けていることが想定されるため、可能な範囲で古い
PHPでも動かす。ただし将来きれいに切り捨てられるよう、互換対応は二層に分離する。

### 言語フロア = PHP 5.6

コアは **PHP 5.6 の構文だけ**で書く。`??`（7.0）/ アロー関数（7.4）/ `??=`（7.4）/ null安全
`?->`（8.0）/ 型付きプロパティ（7.4）などの新構文は使わない（これらは polyfill できないため）。
短縮配列 `[]` や可変長引数 `...` は使ってよい。

### 関数シム（polyfill層）

5.6 以降で不足する標準関数は、`function_exists()` ガード付きで**標準関数名そのものを定義**する。
新しいPHPではネイティブが、古いPHPではシムが使われる。

```php
// === BEGIN COMPAT (min PHP を上げたらこのブロックごと削除) ===
if (!function_exists('random_bytes')) {
    /** @since 7.0 */
    function random_bytes($len) { /* openssl_random_pseudo_bytes 等で代替 */ }
}
// === END COMPAT ===
```

- **コアは常に標準関数名を呼ぶ**（独自ラッパ名にしない）。切り捨て時は COMPATブロックを丸ごと
  削除し言語フロアを上げるだけで、コア側は書き換え不要
- 結合ツールは各シムの `@since` を読み、ビルド目標バージョン以上のシムを自動除外できる

### このプロジェクトで効く関数ギャップ

- `random_bytes`（7.0）— code / nonce / secret 生成に必須。最重要
- `hash_equals`（5.6）— トークンのタイミング安全比較
- `hash_hmac`（5.1.2）— 署名。概ね問題なし
- `getallheaders()`（Apache依存）— `$_SERVER['HTTP_*']` から組む。`Authorization` ヘッダは
  FastCGI等で落ちるため `REDIRECT_HTTP_AUTHORIZATION` も参照する

### 注意

開発環境にはPHP 8.3しかないため、**古いPHPでの実機テストはできない**。防御的に実装するが
「5.x実機で確認済み」は保証されない。

## 設定ブロック

設定は `mcp.php` 冒頭の人間が編集できるヘッダに置く。結合ツールはこの部分をminifyせず明確に
区切って残し、ユーザーはアップロード後にここだけを書き換える。

```php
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

    // 監査ログ等の日時に使うタイムゾーン。null なら php.ini 準拠。
    // 例 'Asia/Tokyo'（date_default_timezone_set で実行時に上書き）
    'timezone' => null,

    // ファイル操作のルート。null なら mcp.php のあるディレクトリ
    'base_dir' => null,

    // 対象サイトの絶対URL。null なら $_SERVER から自動検出
    // （リバースプロキシ/CDNで自動検出が外れる場合に明示する）
    'base_url' => null,

    // 作業用の非公開ディレクトリ（LLMの作業記録・目次置き場）。
    // null = 自動（Apacheのときだけ有効）/ true = 強制有効 / false = 無効
    'workspace' => null,

    // 変更系ツールの監査ログ（workspace 配下に追記）。workspace 有効時のみ機能する。
    // null = 自動（workspace有効なら有効）/ true / false
    'audit' => null,
];
```

- 署名用マスター鍵は持たない。トークンは各クライアントの `client_secret` を鍵にHMAC署名する
- TTL（access 1h / refresh 30d）はユーザーが触る必要が薄いため `$CONFIG` ではなく定数で持ち、
  設定の肥大化を避ける
- redirect_uri は `/register` で登録された値を code に埋め、`/token` で整合を検証する

## 未設定時の挙動（セットアップ案内とセーフ・ロックモード）

出荷時の `client_secret` はサンプルの既定値（`CHANGE_ME_long_random_secret`）であり、これは
公開された値なので変更前は第三者でも接続できてしまう。これを塞ぐため、**いずれかの
`client_secret` がサンプル既定値のまま（または clients が空）の間だけ**、次の挙動になる。
設定が済めば自動的に通常動作へ戻る。

- **ブラウザの素の GET → セットアップ案内ページ（200）**。実ファイル名・変更手順・既定値が
  危険である旨を表示。設定後は素性を返さない 404 に戻る。
- **セーフ・ロックモード**：認証自体は通すが `tools/call` を全て拒否し、`isError` で理由を返す。
  `initialize` の `instructions` 冒頭にも警告を入れる。これにより、第三者が既定値で接続しても
  何も操作できない一方、LLM はツール結果と instructions の2系統で理由を受け取り、ユーザーに
  設定を促せる。

代替案（認証を完全拒否）を採らなかった理由を含め、詳細は
[ADR-0010](docs/adr/0010-unconfigured-safe-lock-mode.md)。

## LLM 作業用の非公開ディレクトリ

サイトルート配下に **`.ht-mcp/`** という非公開ディレクトリを設け、LLM が作業記録・調査結果・
TODO・次回への申し送りを残せるようにする。サイト自身の中に LLM の作業文脈が蓄積され、
セッションをまたいだ保守がしやすくなる。

- **保護**：ディレクトリ内に deny-all の `.htaccess`（Apache 2.4 / 2.2 両対応）を置く。これが
  保護の本体。`.ht` プレフィックスは二重化（既定の `<Files ~ "^\.ht">` は basename にしか効かず、
  ディレクトリ内ファイルは守らないため、内側の `.htaccess` が必須）。
- **生成**：`mcp.php` が `initialize` 時に冪等に作成・所有する（`.htaccess` も自動設置）。
- **通知**：`initialize` の `instructions` で存在と用途を伝え、`INDEX.md`（目次）を「作業前に読む／
  区切りで更新する」運用を案内する。読み書きは既存の `read_file`/`write_file` を使う。
- **非Apache / 書込不可**：機能ごと suppress（ディレクトリも作らず案内も出さない）。
- 設定 `workspace`：`null`=自動（Apacheのみ）/ `true`=強制 / `false`=無効。

詳細は [ADR-0011](docs/adr/0011-llm-workspace-directory.md)。

### 監査ログ

変更系ツール（`write_file` / `move` / `delete` / `eval`）の呼び出しは、`.ht-mcp/audit/` に
**機械的に追記**される（LLM に記録させるのではなく、ツール層で全件記録）。監査としての信頼性が
高く、LLM のコンテキストも消費しない。

- **形式**：JSON Lines（`audit/YYYY-MM-DD.jsonl`、日次ローテーション）。
- **記録**：`ts` / `client_id` / `tool` / `status`(ok·error·blocked) / ツール別詳細。`write_file`
  は path・サイズ・SHA-256（内容全文は残さない）、`eval` はコード本文。無効化された呼び出しも
  `blocked` として残る。
- **fail-open**：ログ書込に失敗しても操作は継続する。
- **改ざん耐性**：`audit/` 配下はファイルツールからの write/move/delete を拒否（read は可）。
  機械ロガーは直接追記するため影響を受けない。
- 設定 `audit`：`null`=自動（workspace有効なら有効）/ `true` / `false`。

詳細は [ADR-0012](docs/adr/0012-audit-log.md)。

## 設計判断の記録（ADR）

主要な設計判断は、その理由・検討した代替案・帰結とともに [`docs/adr/`](docs/adr/) に記録している。
