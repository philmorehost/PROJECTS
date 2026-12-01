<?php
/**
 * PayHub Cryptographic Secret Vault (AES-256-GCM at-rest encryption for Gateway & Merchant API keys).
 *
 * Key Persistence Guarantee:
 *  - Primary master key derives deterministically from server-only installation secrets in `includes/config.php`
 *    (`PAYHUB_APP_KEY` or `DB_NAME|DB_USER|DB_PASS`), NOT from a volatile dotfile inside `public_html/includes/`
 *    that Git/cPanel/rsync deployments can delete.
 *  - `payhub_decrypt_secret()` supports a multi-key candidate keyring (primary config-bound key, external home
 *    vault file, and any legacy `.vault.key` still present on disk) so existing ciphertexts seamlessly decrypt
 *    and migrate without breaking across deployments.
 */

if (!function_exists('payhub_master_key')) {
    function payhub_ensure_vault_config_loaded(): void {
        if (!defined('DB_NAME') && !defined('PAYHUB_APP_KEY')) {
            $cfgFile = __DIR__ . '/config.php';
            if (is_file($cfgFile) && is_readable($cfgFile)) {
                require_once $cfgFile;
            }
        }
    }

    function payhub_master_key(): string {
        payhub_ensure_vault_config_loaded();

        $appKey = getenv('PAYHUB_APP_KEY');
        if ((!is_string($appKey) || strlen(trim($appKey)) < 16) && defined('PAYHUB_APP_KEY')) {
            $appKey = (string)PAYHUB_APP_KEY;
        }
        if (is_string($appKey) && strlen(trim($appKey)) >= 16) {
            return hash_hkdf('sha256', trim($appKey), 32, 'payhub-secret-vault-v1');
        }

        $seedParts = [
            defined('DB_NAME') ? (string)DB_NAME : 'payhub',
            defined('DB_USER') ? (string)DB_USER : 'payhub_user',
            defined('DB_PASS') ? (string)DB_PASS : '',
        ];
        return hash_hkdf('sha256', implode('|', $seedParts), 32, 'payhub-config-vault-v2');
    }

    /**
     * Ordered keyring of all candidate 32-byte AES-256 keys (primary + legacy file/fallback keys)
     * so secrets encrypted before a deployment or migration remain readable.
     *
     * @return string[]
     */
    function payhub_candidate_master_keys(): array {
        payhub_ensure_vault_config_loaded();

        $keys = [];
        $primary = payhub_master_key();
        $keys[] = $primary;

        // Legacy fallback seed (included __DIR__)
        $legacySeedParts = [
            defined('DB_NAME') ? (string)DB_NAME : 'payhub',
            defined('DB_USER') ? (string)DB_USER : 'payhub_user',
            defined('DB_PASS') ? (string)DB_PASS : '',
            __DIR__,
        ];
        $legacyFallback = hash_hkdf('sha256', implode('|', $legacySeedParts), 32, 'payhub-secret-vault-fallback-v1');
        if (!in_array($legacyFallback, $keys, true)) {
            $keys[] = $legacyFallback;
        }

        // Check external home-directory vault key (outside public_html) and legacy includes/.vault.key if present
        $vaultFiles = [
            dirname(dirname(__DIR__)) . '/.payhub_vault.key',
            __DIR__ . '/.vault.key',
        ];
        foreach ($vaultFiles as $vf) {
            if (@is_file($vf) && @is_readable($vf)) {
                $raw = trim((string)@file_get_contents($vf));
                if (strlen($raw) >= 64 && ctype_xdigit($raw)) {
                    $bin = @hex2bin(substr($raw, 0, 64));
                    if (is_string($bin) && $bin !== '') {
                        $fileKey = hash_hkdf('sha256', $bin, 32, 'payhub-secret-vault-v1');
                        if (!in_array($fileKey, $keys, true)) {
                            $keys[] = $fileKey;
                        }
                    }
                }
            }
        }

        return $keys;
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

        foreach (payhub_candidate_master_keys() as $candidateKey) {
            $plain = openssl_decrypt($cipher, 'aes-256-gcm', $candidateKey, OPENSSL_RAW_DATA, $iv, $tag, 'payhub-v1');
            if (is_string($plain) && $plain !== '') {
                return $plain;
            }
        }
        return '';
    }

    /**
     * Decrypts with any key in the keyring and re-encrypts with the primary config-bound master key.
     * Never clobbers an unreadable ciphertext (returns original value if decryption fails).
     */
    function payhub_reencrypt_to_primary(?string $stored): string {
        if (!is_string($stored) || $stored === '') {
            return '';
        }
        $plain = payhub_decrypt_secret($stored);
        if ($plain === '') {
            return $stored;
        }
        if (payhub_is_encrypted_secret($stored)) {
            // Check if already encrypted under primary key
            $b64 = substr($stored, 7);
            $raw = base64_decode($b64, true);
            if (is_string($raw) && strlen($raw) >= 29) {
                $iv = substr($raw, 0, 12);
                $tag = substr($raw, 12, 16);
                $cipher = substr($raw, 28);
                $primaryCheck = openssl_decrypt($cipher, 'aes-256-gcm', payhub_master_key(), OPENSSL_RAW_DATA, $iv, $tag, 'payhub-v1');
                if (is_string($primaryCheck) && $primaryCheck === $plain) {
                    return $stored;
                }
            }
        }
        return payhub_encrypt_secret($plain);
    }

    function payhub_mask_key(?string $secret): string {
        $plain = payhub_decrypt_secret($secret);
        $plain = trim($plain);
        if ($plain === '') {
            if (payhub_is_encrypted_secret($secret)) {
                return 'Key re-save required';
            }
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
