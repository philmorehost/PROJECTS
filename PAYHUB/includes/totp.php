<?php
/**
 * PayHub RFC 6238 Google Authenticator (TOTP) Helper.
 * Bridges Sonata\GoogleAuthenticator when Composer autoload is present and provides
 * a zero-dependency RFC 6238 Base32 + HMAC-SHA1 implementation so 2FA never fails.
 */

if (!class_exists('TOTP', false)) {
    class TOTP
    {
        private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

        public static function generateSecret(int $length = 16): string
        {
            $length = max(16, min(64, $length));
            $bytes = random_bytes($length);
            $secret = '';
            for ($i = 0; $i < $length; $i++) {
                $secret .= self::BASE32_ALPHABET[ord($bytes[$i]) & 31];
            }
            return $secret;
        }

        public static function getCode(string $secret, ?int $timeSlice = null): string
        {
            $cleanSecret = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $secret));
            if ($cleanSecret === '') {
                return '';
            }

            if ($timeSlice === null && class_exists('\Sonata\GoogleAuthenticator\GoogleAuthenticator')) {
                try {
                    $ga = new \Sonata\GoogleAuthenticator\GoogleAuthenticator();
                    return $ga->getCode($cleanSecret, new \DateTimeImmutable());
                } catch (\Throwable $e) {
                    // Fall through to native RFC 6238 calculation
                }
            }

            $key = self::base32Decode($cleanSecret);
            if ($key === '') {
                return '';
            }

            $slice = $timeSlice ?? (int)floor(time() / 30);
            $binaryTime = pack('N*', 0) . pack('N*', $slice);
            $hm = hash_hmac('sha1', $binaryTime, $key, true);
            $offset = ord(substr($hm, -1)) & 0x0F;
            $hashPart = substr($hm, $offset, 4);
            $unpacked = unpack('N', $hashPart);
            $value = ($unpacked[1] ?? 0) & 0x7FFFFFFF;

            return str_pad((string)($value % 1000000), 6, '0', STR_PAD_LEFT);
        }

        public static function verifyCode(string $secret, string $code, int $discrepancy = 1, ?int $currentTimeSlice = null): bool
        {
            $cleanSecret = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $secret));
            $cleanCode = preg_replace('/\s+/', '', $code);
            if ($cleanSecret === '' || !preg_match('/^\d{6}$/', (string)$cleanCode)) {
                return false;
            }

            if ($currentTimeSlice === null && class_exists('\Sonata\GoogleAuthenticator\GoogleAuthenticator')) {
                try {
                    $ga = new \Sonata\GoogleAuthenticator\GoogleAuthenticator();
                    if ($ga->checkCode($cleanSecret, $cleanCode, max(1, $discrepancy))) {
                        return true;
                    }
                } catch (\Throwable $e) {
                    // Fall through to native RFC 6238 verification
                }
            }

            $slice = $currentTimeSlice ?? (int)floor(time() / 30);
            $matched = false;
            $window = max(0, min(4, $discrepancy));
            for ($i = -$window; $i <= $window; $i++) {
                $candidate = self::getCode($cleanSecret, $slice + $i);
                if ($candidate !== '' && hash_equals($candidate, $cleanCode)) {
                    $matched = true;
                }
            }
            return $matched;
        }

        public static function getOtpAuthUrl(string $accountName, string $secret, string $issuer = 'PayHub'): string
        {
            $cleanIssuer = trim($issuer) !== '' ? trim($issuer) : 'PayHub';
            $cleanAccount = trim($accountName) !== '' ? trim($accountName) : 'user';
            $cleanSecret = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $secret));
            $label = rawurlencode($cleanIssuer . ':' . $cleanAccount);
            return 'otpauth://totp/' . $label
                . '?secret=' . rawurlencode($cleanSecret)
                . '&issuer=' . rawurlencode($cleanIssuer)
                . '&algorithm=SHA1&digits=6&period=30';
        }

        public static function getQRCodeUrl(string $accountName, string $secret, string $issuer = 'PayHub'): string
        {
            $cleanIssuer = trim($issuer) !== '' ? trim($issuer) : 'PayHub';
            $cleanAccount = trim($accountName) !== '' ? trim($accountName) : 'user';
            $cleanSecret = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $secret));

            if (class_exists('\Sonata\GoogleAuthenticator\GoogleQrUrl')) {
                try {
                    return \Sonata\GoogleAuthenticator\GoogleQrUrl::generate($cleanAccount, $cleanSecret, $cleanIssuer);
                } catch (\Throwable $e) {
                    // Fall through to standard QR endpoint
                }
            }

            $otpauth = self::getOtpAuthUrl($cleanAccount, $cleanSecret, $cleanIssuer);
            return 'https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=' . rawurlencode($otpauth);
        }

        private static function base32Decode(string $input): string
        {
            $input = rtrim(strtoupper($input), '=');
            if ($input === '') {
                return '';
            }
            $buffer = 0;
            $bitsLeft = 0;
            $output = '';
            $len = strlen($input);
            for ($i = 0; $i < $len; $i++) {
                $val = strpos(self::BASE32_ALPHABET, $input[$i]);
                if ($val === false) {
                    return '';
                }
                $buffer = ($buffer << 5) | $val;
                $bitsLeft += 5;
                if ($bitsLeft >= 8) {
                    $bitsLeft -= 8;
                    $output .= chr(($buffer >> $bitsLeft) & 0xFF);
                }
            }
            return $output;
        }
    }
}
