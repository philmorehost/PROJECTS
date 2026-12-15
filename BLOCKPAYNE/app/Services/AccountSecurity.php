<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\PrivateCrypto;
use App\Support\Security;
use App\Support\Settings;
use PDO;

/** PIN + email one-time code or RFC 6238 authenticator for human account actions. */
final class AccountSecurity
{
    public const UNLOCK_SECONDS = 300; // short, non-sliding step-up window
    private const CODE_SECONDS = 300;
    private const ENROLL_SECONDS = 600;
    private const MAX_ATTEMPTS = 5;

    /** @return array<string,mixed>|null */
    public static function record(int $userId): ?array
    {
        Database::ensureSecuritySchema();
        $stmt = Database::connection()->prepare('SELECT * FROM user_security WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public static function isSecurityEnabled(string $feature, ?array $user = null): bool
    {
        return SecurityPolicyService::isEnabled($feature, $user);
    }

    public static function configured(array $user): bool
    {
        $uid = (int) ($user['id'] ?? 0);
        if (!empty($user['parent_user_id'])) {
            $uid = (int) $user['parent_user_id'];
        }
        $pinRequired = self::isSecurityEnabled('sec_pin', $user);
        $mfaRequired = self::isSecurityEnabled('sec_email_otp', $user) || self::isSecurityEnabled('sec_google_auth', $user);

        if (!$pinRequired && !$mfaRequired) {
            return true;
        }

        $row = self::record($uid);
        if (!is_array($row)) {
            return false;
        }
        $hasPin = !$pinRequired || !empty($row['pin_hash']);
        $hasMfa = !$mfaRequired || in_array($row['mfa_method'], ['email', 'totp'], true);
        return $hasPin && $hasMfa;
    }

    public static function method(array $user): string
    {
        $uid = (int) ($user['id'] ?? 0);
        if (!empty($user['parent_user_id'])) {
            $uid = (int) $user['parent_user_id'];
        }
        return (string) (self::record($uid)['mfa_method'] ?? 'none');
    }

    public static function emailVerified(array $user): bool
    {
        $uid = (int) ($user['id'] ?? 0);
        if (!empty($user['parent_user_id'])) {
            $uid = (int) $user['parent_user_id'];
        }
        return !empty(self::record($uid)['email_verified_at']);
    }

    public static function isUnlocked(array $user): bool
    {
        // If all interactive security factors are turned OFF by policy, user is automatically considered unlocked
        if (!self::isSecurityEnabled('sec_pin', $user)
            && !self::isSecurityEnabled('sec_email_otp', $user)
            && !self::isSecurityEnabled('sec_google_auth', $user)) {
            return true;
        }

        Security::startSession();
        $uid = (int) ($user['id'] ?? 0);
        $sessionUid = (int) ($_SESSION['bp_user_id'] ?? 0);
        $checkUid = !empty($user['parent_user_id']) ? (int) $user['parent_user_id'] : $uid;

        if ($checkUid < 1 || ($sessionUid > 0 && $sessionUid !== $checkUid)
            || (int) ($_SESSION['bp_stepup_uid'] ?? 0) !== $checkUid
            || (int) ($_SESSION['bp_stepup_until'] ?? 0) < time()) {
            return false;
        }
        $row = self::record($checkUid);
        return is_array($row) && (empty($row['locked_until'])
            || strtotime((string) $row['locked_until'] . ' UTC') <= time());
    }

    public static function markUnlocked(int $userId): void
    {
        Security::startSession();
        $sessionUid = (int) ($_SESSION['bp_user_id'] ?? 0);
        $targetUid = $sessionUid > 0 ? $sessionUid : $userId;
        $_SESSION['bp_stepup_uid'] = $targetUid;
        $_SESSION['bp_stepup_until'] = time() + self::UNLOCK_SECONDS;
    }

    public static function clearUnlock(): void
    {
        Security::startSession();
        unset($_SESSION['bp_stepup_uid'], $_SESSION['bp_stepup_until']);
    }

    /** True only for fully onboarded users; background gateway webhooks are not human actions. */
    public static function gatewayReady(array $user): bool
    {
        if (!self::configured($user)) {
            return false;
        }
        if (($user['role'] ?? '') === 'admin') {
            return true;
        }
        if (($user['status'] ?? '') !== 'active') {
            return false;
        }
        if (!self::emailVerified($user)) {
            return false;
        }
        // Sub-accounts always require approved KYC/KYB before live payment processing
        if (!empty($user['parent_user_id'])) {
            return KycService::status((int) $user['id']) === 'approved';
        }
        return KycService::status((int) $user['id']) === 'approved';
    }

    public static function needsOnboarding(array $user): bool
    {
        // Sub-accounts require onboarding compliance whenever their KYC/KYB is not yet approved
        if (!empty($user['parent_user_id'])) {
            return KycService::status((int) $user['id']) !== 'approved';
        }
        return !self::gatewayReady($user);
    }

    /** Reserve API credentials only after email/security enrollment and any required identity approval. */
    public static function activateCredentials(array $user): void
    {
        if (!self::gatewayReady($user)) {
            return;
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare('UPDATE users SET api_key = COALESCE(api_key, ?), webhook_secret = COALESCE(webhook_secret, ?), updated_at = ? WHERE id = ?');
        $stmt->execute([
            'bp_live_' . bin2hex(random_bytes(20)),
            'whsec_' . bin2hex(random_bytes(18)),
            bp_now(),
            (int) $user['id'],
        ]);
    }

    public static function validPin(string $pin): bool
    {
        return (bool) preg_match('/\A[0-9]{6,12}\z/D', $pin)
            && !preg_match('/\A([0-9]{1,4})\1+\z/D', $pin)
            && !str_contains('012345678901234567890', $pin)
            && !str_contains('987654321098765432109', $pin);
    }

    public static function newTotpSecret(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bytes = random_bytes(20);
        $bits = '';
        for ($i = 0; $i < 20; $i++) {
            $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
        }
        $encoded = '';
        for ($i = 0; $i < 160; $i += 5) {
            $encoded .= $alphabet[bindec(substr($bits, $i, 5))];
        }
        return $encoded;
    }

    public static function totpUri(string $secret, string $email): string
    {
        return 'otpauth://totp/' . rawurlencode('BlockPayne:' . $email)
            . '?secret=' . rawurlencode($secret) . '&issuer=BlockPayne&algorithm=SHA1&digits=6&period=30';
    }

    /** RFC 6238 TOTP; optional time only for deterministic test vectors. */
    public static function totp(string $secret, int $at): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split(strtoupper($secret)) as $char) {
            $idx = strpos($alphabet, $char);
            if ($idx === false) {
                return '';
            }
            $bits .= str_pad(decbin($idx), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        for ($i = 0, $len = strlen($bits); $i + 8 <= $len; $i += 8) {
            $key .= chr(bindec(substr($bits, $i, 8)));
        }
        $counter = intdiv($at, 30);
        // A 30-second epoch counter fits signed 32-bit PHP through approximately year 4011.
        $digest = hash_hmac('sha1', pack('N2', 0, $counter), $key, true);
        $offset = ord($digest[19]) & 0x0f;
        $value = (unpack('N', substr($digest, $offset, 4))[1] & 0x7fffffff) % 1000000;
        return str_pad((string) $value, 6, '0', STR_PAD_LEFT);
    }

    public static function matchingTotpStep(string $secret, string $code, ?int $now = null): ?int
    {
        if (!preg_match('/\A[0-9]{6}\z/D', $code)) {
            return null;
        }
        $time = $now ?? time();
        foreach ([0, -1, 1] as $delta) {
            $at = $time + ($delta * 30);
            if ($at >= 0 && hash_equals(self::totp($secret, $at), $code)) {
                return intdiv($at, 30);
            }
        }
        return null;
    }

    /** @return array{ok:bool,error?:string} */
    public static function sendEmailCode(array $user, string $purpose, ?string $fromOverride = null): array
    {
        if (!in_array($purpose, ['verify_email', 'login', 'stepup', 'unblock'], true)) {
            return ['ok' => false, 'error' => 'Invalid security challenge.'];
        }
        // Sub-accounts inherit security settings and email OTP from the primary master account
        if (!empty($user['parent_user_id'])) {
            $pStmt = Database::connection()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
            $pStmt->execute([(int) $user['parent_user_id']]);
            $pUser = $pStmt->fetch();
            if (is_array($pUser)) {
                $user = $pUser;
            }
        }
        $id = (int) ($user['id'] ?? 0);
        $email = (string) ($user['email'] ?? '');
        if ($id < 1 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Account email is invalid.'];
        }
        // Legacy admins may need a cPanel sender address before their first security
        // enrollment. The recipient remains their existing account email; never redirect OTPs.
        if ($fromOverride !== null && ($purpose !== 'verify_email' || ($user['role'] ?? '') !== 'admin'
            || self::configured($user) || !filter_var($fromOverride, FILTER_VALIDATE_EMAIL))) {
            return ['ok' => false, 'error' => 'Enter a valid cPanel sender email for administrator enrollment.'];
        }

        Database::ensureSecuritySchema();
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT * FROM security_challenges WHERE user_id = ? AND purpose = ?');
        $stmt->execute([$id, $purpose]);
        $old = $stmt->fetch();
        $now = time();
        if (is_array($old)) {
            if ($now - strtotime((string) $old['sent_at'] . ' UTC') < 45) {
                return ['ok' => false, 'error' => 'Please wait 45 seconds before requesting another code.'];
            }
            $withinHour = $now - strtotime((string) $old['hour_started'] . ' UTC') < 3600;
            if ($withinHour && (int) $old['hour_count'] >= 6) {
                return ['ok' => false, 'error' => 'Too many codes requested. Please try again in one hour.'];
            }
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $hash = password_hash($code, PASSWORD_DEFAULT);
        $withinHour = is_array($old) && $now - strtotime((string) $old['hour_started'] . ' UTC') < 3600;
        $hourStart = $withinHour ? (string) $old['hour_started'] : bp_now();
        $hourCount = $withinHour ? ((int) $old['hour_count'] + 1) : 1;
        Database::upsert('security_challenges', [
            'user_id' => $id,
            'purpose' => $purpose,
            'code_hash' => $hash,
            'attempts' => 0,
            'sent_at' => bp_now(),
            'expires_at' => bp_now(self::CODE_SECONDS),
            'hour_started' => $hourStart,
            'hour_count' => $hourCount,
        ], ['user_id', 'purpose'], ['code_hash', 'attempts', 'sent_at', 'expires_at', 'hour_started', 'hour_count'], $pdo);

        $body = "A login attempt requires verification.\n\nEnter this verification code on the challenge page to continue:\n{$code}\n\nThis code expires in 5 minutes.\nIf you did not request this code, you can safely ignore this email.";
        $sent = NotificationService::sendImmediate($email, 'Your login verification code', $body, $fromOverride);
        if (!$sent) {
            $del = $pdo->prepare('DELETE FROM security_challenges WHERE user_id = ? AND purpose = ? AND code_hash = ?');
            $del->execute([$id, $purpose, $hash]);
            return ['ok' => false, 'error' => 'Unable to deliver the code. Check your cPanel mail sender settings and retry.'];
        }
        if ($fromOverride !== null) {
            Security::startSession();
            $_SESSION['bp_enroll_mail_uid'] = $id;
            $_SESSION['bp_enroll_mail_from'] = $fromOverride;
        }
        return ['ok' => true, 'email' => $email];
    }

    public static function consumeEmailCode(int $userId, string $purpose, string $code): bool
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT code_hash, attempts, expires_at FROM security_challenges WHERE user_id = ? AND purpose = ?');
        $stmt->execute([$userId, $purpose]);
        $row = $stmt->fetch();
        if (!is_array($row) || (int) $row['attempts'] >= self::MAX_ATTEMPTS
            || strtotime((string) $row['expires_at'] . ' UTC') < time()) {
            return false;
        }
        $valid = (bool) preg_match('/\A[0-9]{6}\z/D', $code) && password_verify($code, (string) $row['code_hash']);
        if (!$valid) {
            $pdo->prepare('UPDATE security_challenges SET attempts = attempts + 1 WHERE user_id = ? AND purpose = ?')->execute([$userId, $purpose]);
            return false;
        }
        // Compare-and-delete makes each email OTP single-use even across concurrent sessions.
        $del = $pdo->prepare('DELETE FROM security_challenges WHERE user_id = ? AND purpose = ? AND code_hash = ? AND attempts < ? AND expires_at >= ?');
        $del->execute([$userId, $purpose, $row['code_hash'], self::MAX_ATTEMPTS, bp_now()]);
        return $del->rowCount() === 1;
    }

    public static function beginEnrollment(array $user): string
    {
        // Sub-accounts inherit and configure security via the primary master account
        if (!empty($user['parent_user_id'])) {
            $pStmt = Database::connection()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
            $pStmt->execute([(int) $user['parent_user_id']]);
            $pUser = $pStmt->fetch();
            if (is_array($pUser)) {
                $user = $pUser;
            }
        }
        Security::startSession();
        $uid = (int) $user['id'];
        if ((int) ($_SESSION['bp_enroll_uid'] ?? 0) !== $uid
            || time() - (int) ($_SESSION['bp_enroll_at'] ?? 0) > self::ENROLL_SECONDS
            || empty($_SESSION['bp_enroll_secret'])) {
            $_SESSION['bp_enroll_uid'] = $uid;
            $_SESSION['bp_enroll_at'] = time();
            $_SESSION['bp_enroll_secret'] = self::newTotpSecret();
        }
        return (string) $_SESSION['bp_enroll_secret'];
    }

    /** @return array{ok:bool,error?:string} */
    public static function enroll(array $user, string $pin, string $method, string $emailCode, string $totpCode): array
    {
        // Sub-accounts inherit and configure security via the primary master account
        if (!empty($user['parent_user_id'])) {
            $pStmt = Database::connection()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
            $pStmt->execute([(int) $user['parent_user_id']]);
            $pUser = $pStmt->fetch();
            if (is_array($pUser)) {
                $user = $pUser;
            }
        }
        $uid = (int) $user['id'];
        if (self::configured($user) && !self::isUnlocked($user)) {
            return ['ok' => false, 'error' => 'Verify your existing security before changing your PIN or authenticator.'];
        }
        if (!self::validPin($pin)) {
            return ['ok' => false, 'error' => 'Choose a 6–12 digit PIN that is not repeated or sequential.'];
        }
        if (!in_array($method, ['email', 'totp'], true)) {
            return ['ok' => false, 'error' => 'Choose email code or Google Authenticator.'];
        }
        Security::startSession();
        $secret = null;
        $step = 0;
        if ($method === 'totp') {
            if ((int) ($_SESSION['bp_enroll_uid'] ?? 0) !== $uid
                || time() - (int) ($_SESSION['bp_enroll_at'] ?? 0) > self::ENROLL_SECONDS) {
                return ['ok' => false, 'error' => 'Authenticator setup expired. Reload the page and scan the new QR code.'];
            }
            $secret = (string) ($_SESSION['bp_enroll_secret'] ?? '');
            $match = self::matchingTotpStep($secret, $totpCode);
            if ($secret === '' || $match === null) {
                return ['ok' => false, 'error' => 'Invalid authenticator code. Check your device clock and retry.'];
            }
            $step = $match;
        }
        $wasConfigured = self::configured($user);
        $emailRequired = !$wasConfigured || ($user['role'] ?? '') !== 'admin' || $method === 'email';
        if ($emailRequired && !self::consumeEmailCode($uid, 'verify_email', $emailCode)) {
            return ['ok' => false, 'error' => 'Invalid or expired email verification code. Request a new code.'];
        }

        self::storeEnrollment($uid, $pin, $method, $secret, $emailRequired, $step);
        if (!$wasConfigured && ($user['role'] ?? '') === 'admin'
            && (int) ($_SESSION['bp_enroll_mail_uid'] ?? 0) === $uid
            && filter_var($_SESSION['bp_enroll_mail_from'] ?? '', FILTER_VALIDATE_EMAIL)) {
            Settings::set('mail_from_address', (string) $_SESSION['bp_enroll_mail_from']);
        }
        unset($_SESSION['bp_enroll_secret'], $_SESSION['bp_enroll_at'], $_SESSION['bp_enroll_uid'],
            $_SESSION['bp_enroll_mail_uid'], $_SESSION['bp_enroll_mail_from']);
        self::markUnlocked($uid);
        self::activateCredentials($user);
        return ['ok' => true];
    }

    /** Only call once the installer has already verified the PIN and selected factor. */
    public static function storeEnrollment(int $userId, string $pin, string $method, ?string $totpSecret, bool $emailVerified, int $totpStep = 0): void
    {
        if (!self::validPin($pin) || !in_array($method, ['email', 'totp'], true)
            || ($method === 'totp' && ($totpSecret === null || $totpSecret === ''))) {
            throw new \InvalidArgumentException('Invalid security enrollment.');
        }
        Database::ensureSecuritySchema();
        $pdo = Database::connection();
        Database::upsert('user_security', [
            'user_id' => $userId,
            'pin_hash' => Security::hashPassword($pin),
            'mfa_method' => $method,
            'totp_secret' => $method === 'totp' ? PrivateCrypto::encrypt((string) $totpSecret, 'totp:' . $userId) : null,
            'totp_last_step' => $totpStep,
            'email_verified_at' => $emailVerified ? bp_now() : null,
            'failures' => 0,
            'locked_until' => null,
            'created_at' => bp_now(),
            'updated_at' => bp_now(),
        ], ['user_id'], ['pin_hash', 'mfa_method', 'totp_secret', 'totp_last_step', 'email_verified_at', 'failures', 'locked_until', 'updated_at'], $pdo);
        self::clearUnlock(); // previous step-up must not survive a factor change
    }

    /** @return array{ok:bool,error?:string} */
    public static function verifyFactor(array $user, string $pin, string $code, string $purpose): array
    {
        // Sub-accounts inherit security settings from the primary master account
        $targetUser = $user;
        if (!empty($user['parent_user_id'])) {
            $pStmt = Database::connection()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
            $pStmt->execute([(int) $user['parent_user_id']]);
            $pUser = $pStmt->fetch();
            if (is_array($pUser)) {
                $targetUser = $pUser;
            }
        }
        $uid = (int) ($targetUser['id'] ?? 0);
        $row = self::record($uid);
        if (!is_array($row) || !in_array((string) $row['mfa_method'], ['email', 'totp'], true)) {
            return ['ok' => false, 'error' => 'Set up your security first.'];
        }
        $until = (string) ($row['locked_until'] ?? '');
        if ($until !== '' && strtotime($until . ' UTC') > time()) {
            return ['ok' => false, 'error' => 'Security temporarily locked after repeated failures. Try again in 15 minutes.'];
        }

        $pinRequired = self::isSecurityEnabled('sec_pin', $targetUser);
        if ($pinRequired && !password_verify($pin, (string) $row['pin_hash'])) {
            self::recordFailure($uid);
            return ['ok' => false, 'error' => 'Invalid PIN or verification code.'];
        }

        $valid = false;
        if ($row['mfa_method'] === 'email') {
            if (!self::isSecurityEnabled('sec_email_otp', $targetUser)) {
                $valid = true;
            } else {
                $valid = self::consumeEmailCode($uid, $purpose, $code);
            }
        } else {
            if (!self::isSecurityEnabled('sec_google_auth', $targetUser)) {
                $valid = true;
            } else {
                try {
                    $secret = PrivateCrypto::decrypt((string) $row['totp_secret'], 'totp:' . $uid);
                    $step = self::matchingTotpStep($secret, $code);
                    if ($step !== null) {
                        $lastStep = (int) ($row['totp_last_step'] ?? 0);
                        // For stepup or active sessions, allow matching the current time step so
                        // administrators and merchants are not rejected when submitting multiple actions
                        // within the same 30-second Google Authenticator time window.
                        if ($purpose === 'stepup' || $step >= $lastStep) {
                            $upd = Database::connection()->prepare('UPDATE user_security SET totp_last_step = ? WHERE user_id = ?');
                            $upd->execute([max($step, $lastStep), $uid]);
                            $valid = true;
                        }
                    }
                } catch (\Throwable) {
                    return ['ok' => false, 'error' => 'Authenticator secret unavailable. Restore your private security-key.php backup.'];
                }
            }
        }
        if (!$valid) {
            self::recordFailure($uid);
            return ['ok' => false, 'error' => 'Invalid or previously used verification code.'];
        }
        Database::connection()->prepare('UPDATE user_security SET failures = 0, locked_until = NULL, updated_at = ? WHERE user_id = ?')
            ->execute([bp_now(), $uid]);
        return ['ok' => true];
    }

    private static function recordFailure(int $userId): void
    {
        // Any failed challenge revokes this session's step-up immediately. On the fifth
        // failure, the account-wide lock also invalidates other sessions' unlock windows.
        Security::startSession();
        $sessionUid = (int) ($_SESSION['bp_user_id'] ?? 0);
        if ($sessionUid === $userId || (int) ($_SESSION['bp_stepup_uid'] ?? 0) === $userId) {
            self::clearUnlock();
        }
        Database::connection()->prepare('UPDATE user_security SET failures = failures + 1, locked_until = CASE WHEN failures + 1 >= ? THEN ? ELSE locked_until END WHERE user_id = ?')
            ->execute([self::MAX_ATTEMPTS, bp_now(900), $userId]);
    }
}
