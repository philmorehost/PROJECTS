<?php
declare(strict_types=1);

/**
 * PHP-WASM dev harness only: its tiny PHP build omits OpenSSL. Production never loads
 * this file and requires the real OpenSSL extension for AES-256-GCM.
 * This authenticated HMAC stream shim exercises storage/integrity flows in tests/preview.
 */
if (!defined('OPENSSL_RAW_DATA')) {
    define('OPENSSL_RAW_DATA', 1);
}

if (!function_exists('openssl_encrypt')) {
    function bp_test_crypt_stream(string $bytes, string $key, string $iv): string
    {
        $out = '';
        for ($i = 0, $n = strlen($bytes); $i * 32 < $n; $i++) {
            $block = substr($bytes, $i * 32, 32);
            $out .= $block ^ substr(hash_hmac('sha256', $iv . pack('N', $i), $key, true), 0, strlen($block));
        }
        return $out;
    }

    function openssl_encrypt(string $data, string $cipher_algo, string $passphrase, int $options, string $iv, ?string &$tag = null, string $aad = '', int $tag_length = 16): string|false
    {
        if ($cipher_algo !== 'aes-256-gcm' || strlen($passphrase) !== 32 || strlen($iv) !== 12) {
            return false;
        }
        $cipher = bp_test_crypt_stream($data, hash_hmac('sha256', 'enc', $passphrase, true), $iv);
        $tag = substr(hash_hmac('sha256', $aad . $iv . $cipher, hash_hmac('sha256', 'mac', $passphrase, true), true), 0, $tag_length);
        return $cipher;
    }

    function openssl_decrypt(string $data, string $cipher_algo, string $passphrase, int $options, string $iv, string $tag = '', string $aad = ''): string|false
    {
        if ($cipher_algo !== 'aes-256-gcm' || strlen($passphrase) !== 32 || strlen($iv) !== 12) {
            return false;
        }
        $expected = substr(hash_hmac('sha256', $aad . $iv . $data, hash_hmac('sha256', 'mac', $passphrase, true), true), 0, 16);
        return hash_equals($expected, $tag) ? bp_test_crypt_stream($data, hash_hmac('sha256', 'enc', $passphrase, true), $iv) : false;
    }
}
