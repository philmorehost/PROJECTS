<?php
declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/** AES-256-GCM encryption for TOTP seeds and KYC documents; the key never enters the DB. */
final class PrivateCrypto
{
    private const KEY_FILE = BP_STORAGE . '/security-key.php';

    private static function key(): string
    {
        if (!is_file(self::KEY_FILE)) {
            $payload = "<?php\nreturn '" . bin2hex(random_bytes(32)) . "';\n";
            $handle = @fopen(self::KEY_FILE, 'x');
            if ($handle !== false) {
                @chmod(self::KEY_FILE, 0600);
                $written = fwrite($handle, $payload);
                fclose($handle);
                if ($written !== strlen($payload)) {
                    throw new RuntimeException('Could not write the private security encryption key.');
                }
            }
        }
        if (!is_file(self::KEY_FILE) || !is_readable(self::KEY_FILE)) {
            throw new RuntimeException('Private security encryption key is missing or unreadable.');
        }
        $hex = require self::KEY_FILE;
        if (!is_string($hex) || !preg_match('/\A[a-f0-9]{64}\z/D', $hex)) {
            throw new RuntimeException('Invalid private security encryption key. Restore it from your secure backup.');
        }
        $key = hex2bin($hex);
        if ($key === false) {
            throw new RuntimeException('Invalid private security encryption key.');
        }
        return $key;
    }

    public static function encrypt(string $plaintext, string $context): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $nonce, $tag, $context, 16);
        if (!is_string($ciphertext) || strlen($tag) !== 16) {
            throw new RuntimeException('Could not encrypt private security data.');
        }
        return base64_encode($nonce . $tag . $ciphertext);
    }

    public static function decrypt(string $encoded, string $context): string
    {
        $blob = base64_decode($encoded, true);
        if (!is_string($blob) || strlen($blob) < 29) {
            throw new RuntimeException('Invalid encrypted private security data.');
        }
        $plain = openssl_decrypt(substr($blob, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, 12, 16), $context);
        if (!is_string($plain)) {
            throw new RuntimeException('Could not decrypt private security data. Restore your security-key.php backup.');
        }
        return $plain;
    }
}
