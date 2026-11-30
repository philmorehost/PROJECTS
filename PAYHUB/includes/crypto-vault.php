<?php
/**
 * PayHub Cryptographic Secret Vault (AES-256-GCM at-rest encryption for Gateway & Merchant API keys).
 * Self-contained with zero database or session side-effects so CLI tools and webhook-signing.php can load it safely.
 */

if (!function_exists('payhub_master_key')) {
    function payhub_master_key(): string {
        static $derived = null;
        if ($derived !== null) {
            return $derived;
        }

        $envKey = getenv('PAYHUB_APP_KEY');
        if (is_string($envKey) && strlen(trim($envKey)) >= 16) {
            $derived = hash_hkdf('sha256', trim($envKey), 32, 'payhub-secret-vault-v1');
            return $derived;
        }

        $vaultFile = __DIR__ . '/.vault.key';
        if (is_file($vaultFile) && is_readable($vaultFile)) {
            $raw = trim((string)@file_get_contents($vaultFile));
            if (strlen($raw) >= 64 && ctype_xdigit($raw)) {
                $derived = hash_hkdf('sha256', hex2bin($raw), 32, 'payhub-secret-vault-v1');
                return $derived;
            }
        }

        // Auto-provision a high-entropy server-local vault key outside the database
        try {
            $freshHex = bin2hex(random_bytes(32));
            if (@file_put_contents($vaultFile, $freshHex . "\n", LOCK_EX) !== false) {
                @chmod($vaultFile, 0600);
                $derived = hash_hkdf('sha256', hex2bin($freshHex), 32, 'payhub-secret-vault-v1');
                return $derived;
            }
        } catch (\Throwable $e) {
            // Fall through to deterministic installation-bound derivation if filesystem is read-only
        }

        $seedParts = [
            defined('DB_NAME') ? DB_NAME : 'payhub',
            defined('DB_USER') ? DB_USER : 'payhub_user',
            defined('DB_PASS') ? DB_PASS : '',
            __DIR__,
        ];
        $derived = hash_hkdf('sha256', implode('|', $seedParts), 32, 'payhub-secret-vault-fallback-v1');
        return $derived;
    }

    function payhub_is_encrypted_secret(?string $value): bool {
        return is_string($value) && strncmp($value, 'enc:v1:', 7) === 0;
    }

    function payhub_encrypt_secret(string $plaintext): string {
        if ($plaintext === '') {
            return '';
        }
        if (payhub_is_encrypted_secret($plaintext)) {
            return $plaintext;
        }
        if (!function_exists('openssl_encrypt')) {
            return $plaintext;
        }
        $key = payhub_master_key();
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'payhub-v1', 16);
        if ($cipher === false || strlen($tag) !== 16) {
            return $plaintext;
        }
        return 'enc:v1:' . base64_encode($iv . $tag . $cipher);
    }

    function payhub_decrypt_secret(?string $stored): string {
        if (!is_string($stored) || $stored === '') {
            return '';
        }
        if (!payhub_is_encrypted_secret($stored)) {
            return $stored;
        }
        if (!function_exists('openssl_decrypt')) {
            return '';
        }
        $b64 = substr($stored, 7);
        $raw = base64_decode($b64, true);
        if (!is_string($raw) || strlen($raw) < 29) {
            return '';
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', payhub_master_key(), OPENSSL_RAW_DATA, $iv, $tag, 'payhub-v1');
        return is_string($plain) ? $plain : '';
    }

    function payhub_mask_key(?string $secret): string {
        $plain = payhub_decrypt_secret($secret);
        $plain = trim($plain);
        if ($plain === '') {
            return 'Not configured';
        }
        if (preg_match('/^(sk_live_|sk_test_|pk_live_|pk_test_)/', $plain, $m)) {
            $prefix = $m[1];
            $tail = substr($plain, -4);
            return $prefix . str_repeat('•', 20) . $tail;
        }
        if (strlen($plain) <= 8) {
            return str_repeat('•', 12);
        }
        return substr($plain, 0, 4) . str_repeat('•', 16) . substr($plain, -4);
    }
}
