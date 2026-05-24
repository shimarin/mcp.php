<?php
// ============================================================
//  COMPAT — 古いPHP向け polyfill 層
//  言語フロア PHP 5.6。標準関数名そのものを function_exists ガードで定義する。
//  min PHP を上げたら、@compat-since が目標以下のブロックは結合ツールが自動除外する。
// ============================================================

// @compat-since 7.0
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
// @compat-end

// @compat-since 5.6
if (!function_exists('hash_equals')) {
    function hash_equals($known, $user) {
        if (!is_string($known) || !is_string($user)) {
            return false;
        }
        $len = strlen($known);
        if ($len !== strlen($user)) {
            return false;
        }
        $result = 0;
        for ($i = 0; $i < $len; $i++) {
            $result |= ord($known[$i]) ^ ord($user[$i]);
        }
        return $result === 0;
    }
}
// @compat-end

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
