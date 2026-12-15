<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\BruteForceProtection;
use App\Services\AccountSecurity;
use App\Services\NotificationService;
use App\Support\Database;
use App\Support\DynamicBrand;
use App\Support\PrivateCrypto;
use App\Support\Security;
use App\Support\Settings;
use App\Support\WebhookTarget;

final class AuthController
{
    /**
     * Retrieve the currently signed-in active user, or null if guest / suspended / locked.
     *
     * @return array<string, mixed>|null
     */
    public static function user(): ?array
    {
        if (!bp_installed()) {
            return null;
        }
        Security::startSession();
        $uid = (int) ($_SESSION['bp_user_id'] ?? 0);
        if ($uid <= 0) {
            return null;
        }

        try {
            $pdo = Database::connection();
            Database::ensureSecuritySchema($pdo);
            $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$uid]);
            $user = $stmt->fetch();

            $isImpersonated = !empty($_SESSION['bp_impersonator_admin_id']);
            if ($isImpersonated) {
                $impersonatorId = (int) $_SESSION['bp_impersonator_admin_id'];
                $adminCheck = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'admin' AND status = 'active' LIMIT 1");
                $adminCheck->execute([$impersonatorId]);
                $admOk = $adminCheck->fetchColumn();
                if (!$admOk) {
                    unset($_SESSION['bp_user_id'], $_SESSION['bp_active_sub_id'], $_SESSION['bp_impersonator_admin_id']);
                    AccountSecurity::clearUnlock();
                    return null;
                }
            }

            $allowedStatuses = $isImpersonated ? ['active', 'suspended', 'locked', 'pending_deletion'] : ['active', 'pending_deletion'];
            if (!is_array($user) || !in_array(($user['status'] ?? ''), $allowedStatuses, true)) {
                unset($_SESSION['bp_user_id'], $_SESSION['bp_active_sub_id'], $_SESSION['bp_impersonator_admin_id']);
                AccountSecurity::clearUnlock();
                return null;
            }

            // If an active company (sub-account) is selected in session, switch active user context
            $subId = (int) ($_SESSION['bp_active_sub_id'] ?? 0);
            if ($subId > 0 && $subId !== $uid && empty($user['parent_user_id'])) {
                $subStmt = $pdo->prepare('SELECT * FROM users WHERE id = ? AND parent_user_id = ? LIMIT 1');
                $subStmt->execute([$subId, $uid]);
                $subUser = $subStmt->fetch();
                if (is_array($subUser) && in_array(($subUser['status'] ?? ''), ['active', 'pending_deletion'], true)) {
                    if (empty($subUser['api_key']) && AccountSecurity::gatewayReady($subUser)) {
                        AccountSecurity::activateCredentials($subUser);
                        $subStmt->execute([$subId, $uid]);
                        $subUser = $subStmt->fetch() ?: $subUser;
                    }
                    return $subUser;
                } else {
                    unset($_SESSION['bp_active_sub_id']);
                }
            }

            if (empty($user['api_key']) && AccountSecurity::gatewayReady($user)) {
                AccountSecurity::activateCredentials($user);
                $stmt->execute([$uid]);
                $user = $stmt->fetch() ?: $user;
            }
            return $user;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Authenticate user with cPHulk brute-force enforcement & 5-session smart whitelisting.
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool,user?:array<string,mixed>,redirect?:string,error?:string}
     */
    public function login(array $input): array
    {
        BruteForceProtection::enforce();

        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');

        if ($email === '' || $password === '') {
            return ['ok' => false, 'error' => 'Enter both email and password.'];
        }

        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT * FROM users WHERE LOWER(email) = ? LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!is_array($user)) {
            BruteForceProtection::recordFailedLogin($email);
            return ['ok' => false, 'error' => 'Invalid email or password.'];
        }

        if (!empty($user['parent_user_id'])) {
            return [
                'ok' => false,
                'error' => 'Sub-accounts cannot log in directly. Please sign in with your primary master account.',
            ];
        }

        if ($user['status'] === 'locked') {
            if (($user['role'] ?? '') === 'admin') {
                return [
                    'ok'          => false,
                    'locked'      => true,
                    'is_admin'    => true,
                    'error'       => 'Administrator account is locked. Unblock your account using your Security PIN and Google Authenticator or Email OTP.',
                    'unblock_url' => bp_url('unblock') . '?email=' . urlencode($email),
                ];
            }
            BruteForceProtection::recordFailedLogin($email);
            return ['ok' => false, 'error' => 'This account is locked due to repeated failed sign-in attempts. Contact an administrator.'];
        }

        if ($user['status'] === 'suspended') {
            return ['ok' => false, 'error' => 'This account has been suspended by an administrator.'];
        }

        if ($user['status'] === 'watch_list') {
            return ['ok' => false, 'error' => 'This account, device, and network pool have been placed on the security watch list. Contact an administrator.'];
        }

        if (!password_verify($password, (string) $user['password'])) {
            $bf = BruteForceProtection::recordFailedLogin($email);
            if ($bf['account_locked']) {
                return ['ok' => false, 'error' => 'Too many failed attempts. Your account has been locked for security.'];
            }
            return ['ok' => false, 'error' => 'Invalid email or password.'];
        }

        Security::startSession();
        if (!headers_sent() && session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }
        AccountSecurity::clearUnlock();
        unset($_SESSION['bp_user_id']);
        if (!AccountSecurity::configured($user)) {
            // Existing accounts must enroll; a password alone never unlocks the dashboard/API.
            $_SESSION['bp_user_id'] = (int) $user['id'];
            return ['ok' => true, 'user' => self::sanitizeUser($user), 'redirect' => bp_url('onboarding')];
        }

        $_SESSION['bp_pending_user_id'] = (int) $user['id'];
        $_SESSION['bp_pending_at'] = time();
        if (AccountSecurity::method($user) === 'email') {
            // Fail closed if cPanel email delivery is unavailable: login verification offers retry.
            AccountSecurity::sendEmailCode($user, 'login');
        }
        return ['ok' => true, 'redirect' => bp_url('login/verify')];
    }

    /** Complete password login only after both the PIN and selected second factor succeed. */
    public function verifyLogin(string $pin, string $code): array
    {
        Security::startSession();
        $uid = (int) ($_SESSION['bp_pending_user_id'] ?? 0);
        if ($uid < 1 || time() - (int) ($_SESSION['bp_pending_at'] ?? 0) > 300) {
            unset($_SESSION['bp_pending_user_id'], $_SESSION['bp_pending_at']);
            return ['ok' => false, 'error' => 'Sign-in expired. Enter your password again.'];
        }
        $stmt = Database::connection()->prepare("SELECT * FROM users WHERE id = ? AND status IN ('active', 'pending', 'pending_approval', 'pending_deletion', 'watch_list') LIMIT 1");
        $stmt->execute([$uid]);
        $user = $stmt->fetch();
        if (!is_array($user)) {
            return ['ok' => false, 'error' => 'Account is unavailable.'];
        }
        if (($user['status'] ?? '') === 'watch_list') {
            return ['ok' => false, 'error' => 'This account, device, and network pool have been placed on the security watch list. Contact an administrator.'];
        }
        $res = AccountSecurity::verifyFactor($user, $pin, $code, 'login');
        if (!$res['ok']) {
            BruteForceProtection::recordFailedLogin((string) $user['email']);
            return $res;
        }
        if (!headers_sent() && session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }
        unset($_SESSION['bp_pending_user_id'], $_SESSION['bp_pending_at']);
        $_SESSION['bp_user_id'] = $uid;
        AccountSecurity::markUnlocked($uid);
        BruteForceProtection::recordSuccessfulLogin($user);
        return ['ok' => true, 'redirect' => AccountSecurity::needsOnboarding($user) ? bp_url('onboarding') : bp_url('dashboard')];
    }

    /**
     * Register a new merchant account with initial Welcome Credit in `merchant_balances`.
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool,user?:array<string,mixed>,redirect?:string,error?:string}
     */
    public function register(array $input): array
    {
        BruteForceProtection::enforce();

        $name = trim((string) ($input['name'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');

        if ($name === '' || mb_strlen($name) > 120) {
            return ['ok' => false, 'error' => 'Enter your business or merchant name.'];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Enter a valid email address.'];
        }
        $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));
        $blockedDoms = array_filter(array_map('trim', explode(',', Settings::get('blocked_registration_domains', ''))));
        if ($domain !== '' && in_array($domain, $blockedDoms, true)) {
            return ['ok' => false, 'error' => 'Registrations from this email domain are blocked by security policy.'];
        }
        if (strlen($password) < 8) {
            return ['ok' => false, 'error' => 'Password must be at least 8 characters.'];
        }

        $pdo = Database::connection();
        Database::ensureSecuritySchema($pdo);
        $chk = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1');
        $chk->execute([$email]);
        if ($chk->fetchColumn()) {
            return ['ok' => false, 'error' => 'An account with this email already exists.'];
        }

        // Anti-multi-registration blast guard:
        // Restrict device and /24 IP subnet pool if another merchant account is currently pending approval.
        $clientIp = Security::clientIp();
        $clientSubnet = BruteForceProtection::computeSubnetPool($clientIp);
        $deviceRaw = trim((string) ($_COOKIE['bp_pending_device_token'] ?? ''));
        $deviceHash = $deviceRaw !== '' ? hash('sha256', $deviceRaw) : null;

        $blastSql = "SELECT id, email FROM users
                      WHERE role = 'merchant'
                        AND status IN ('pending', 'pending_approval')
                        AND (
                            registration_ip = ?
                            OR (registration_subnet IS NOT NULL AND registration_subnet != '' AND registration_subnet = ?)
                            " . ($deviceHash !== null ? "OR device_hash = ?" : "") . "
                        )
                      LIMIT 1";
        $blastParams = [$clientIp, $clientSubnet];
        if ($deviceHash !== null) {
            $blastParams[] = $deviceHash;
        }
        try {
            $pendingBlastChk = $pdo->prepare($blastSql);
            $pendingBlastChk->execute($blastParams);
            if ($pendingBlastChk->fetch()) {
                BruteForceProtection::logEvent($clientIp, $email, 'admin_alert', 'registration_blast_blocked: Blocked multiple registration attempt: another merchant account from this device/IP pool is currently pending administrator approval.');
                return [
                    'ok' => false,
                    'error' => 'An account from your device or IP pool is currently pending administrator approval. Multiple registrations are restricted while an application is awaiting verification.',
                ];
            }
        } catch (\PDOException $e) {
            // Self-heal on live systems if registration_ip was missing, and retry once
            if (strpos($e->getMessage(), 'registration_ip') !== false || strpos($e->getMessage(), '1054') !== false) {
                Database::ensureRegistrationColumns($pdo);
                try {
                    $pendingBlastChk = $pdo->prepare($blastSql);
                    $pendingBlastChk->execute($blastParams);
                    if ($pendingBlastChk->fetch()) {
                        BruteForceProtection::logEvent($clientIp, $email, 'admin_alert', 'registration_blast_blocked: Blocked multiple registration attempt: another merchant account from this device/IP pool is currently pending administrator approval.');
                        return [
                            'ok' => false,
                            'error' => 'An account from your device or IP pool is currently pending administrator approval. Multiple registrations are restricted while an application is awaiting verification.',
                        ];
                    }
                } catch (\Throwable) {}
            } else {
                error_log('Registration blast check warning: ' . $e->getMessage());
            }
        }

        if ($deviceRaw === '') {
            $deviceRaw = bin2hex(random_bytes(24));
            $deviceHash = hash('sha256', $deviceRaw);
            if (!headers_sent()) {
                $base = bp_base_path();
                @setcookie('bp_pending_device_token', $deviceRaw, [
                    'expires'  => time() + (86400 * 30),
                    'path'     => $base !== '' ? $base : '/',
                    'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            }
        }

        // Newly registered merchants start as pending approval.
        // Welcome credit and live API credentials are only awarded upon secure admin approval.
        $hashed = Security::hashPassword($password);

        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare(
                'INSERT INTO users (name, email, password, role, status, enable_login_notifications, registration_ip, registration_subnet, device_hash, api_key, webhook_secret, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $name,
                $email,
                $hashed,
                'merchant',
                'pending',
                Database::boolVal(true, $pdo),
                $clientIp,
                $clientSubnet !== '' ? $clientSubnet : null,
                $deviceHash,
                null,
                null,
                bp_now(),
                bp_now(),
            ]);
            $userId = (int) $pdo->lastInsertId();

            \App\Services\ReferralService::ensureCode($userId);
            $refInput = trim((string) ($input['ref'] ?? ($input['ref_code'] ?? ($_GET['ref'] ?? ''))));
            if ($refInput !== '') {
                \App\Services\ReferralService::recordReferral($userId, $refInput);
            }

            // Initial balance starts strictly at zero; welcome credit is disbursed only after admin approval.
            $balIns = $pdo->prepare(
                'INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, ?, ?, ?)'
            );
            $balIns->execute([$userId, 'USD', '0.00000000', bp_now()]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'Could not create merchant account: ' . $e->getMessage()];
        }

        Security::startSession();
        if (!headers_sent() && session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }
        $_SESSION['bp_user_id'] = $userId;
        AccountSecurity::clearUnlock();

        $uStmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $uStmt->execute([$userId]);
        $user = $uStmt->fetch() ?: ['id' => $userId, 'name' => $name, 'email' => $email, 'role' => 'merchant'];

        return [
            'ok'       => true,
            'user'     => self::sanitizeUser($user),
            'redirect' => bp_url('onboarding'),
        ];
    }

    public function logout(): void
    {
        Security::startSession();
        $_SESSION = [];
        if (!headers_sent() && session_status() === PHP_SESSION_ACTIVE) {
            $params = session_get_cookie_params();
            @setcookie(session_name(), '', [
                'expires' => time() - 3600,
                'path' => $params['path'] ?: '/',
                'domain' => $params['domain'] ?? '',
                'secure' => (bool) $params['secure'],
                'httponly' => true,
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
            @session_destroy();
        }
    }

    /**
     * Update personal profile, webhook callback URL, login alert preference, or API key.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $input
     * @return array{ok:bool,message?:string,error?:string,api_key?:string,webhook_secret?:string}
     */
    public function updateProfile(array $user, array $input): array
    {
        if (!AccountSecurity::gatewayReady($user) || !AccountSecurity::isUnlocked($user)) {
            return ['ok' => false, 'error' => 'Verify your account security to change settings.'];
        }
        $pdo = Database::connection();
        $userId = (int) $user['id'];

        if (!empty($input['regenerate_api_key'])) {
            $newKey = 'bp_live_' . bin2hex(random_bytes(20));
            $newSecret = 'whsec_' . bin2hex(random_bytes(18));
            $stmt = $pdo->prepare('UPDATE users SET api_key = ?, webhook_secret = ?, updated_at = ? WHERE id = ?');
            $stmt->execute([$newKey, $newSecret, bp_now(), $userId]);
            return [
                'ok'             => true,
                'message'        => 'New API key and webhook secret generated.',
                'api_key'        => $newKey,
                'webhook_secret' => $newSecret,
            ];
        }

        $name = trim((string) ($input['name'] ?? $user['name']));
        $callbackUrl = trim((string) ($input['callback_url'] ?? ($user['callback_url'] ?? '')));
        $enableAlerts = !empty($input['enable_login_notifications']);

        if ($name === '') {
            return ['ok' => false, 'error' => 'Name cannot be empty.'];
        }
        if ($callbackUrl !== '' && !WebhookTarget::isValid($callbackUrl)) {
            return ['ok' => false, 'error' => 'Webhook Callback URL must be a public HTTPS URL.'];
        }

        $markup = (float) ($user['exchange_markup_percent'] ?? 0.0);
        if (array_key_exists('exchange_markup_percent', $input)) {
            $rawMarkup = (float) $input['exchange_markup_percent'];
            $markup = max(0.0, min(1.0, round($rawMarkup, 2)));
        }

        $newPass = (string) ($input['new_password'] ?? '');
        if ($newPass !== '') {
            if (strlen($newPass) < 8) {
                return ['ok' => false, 'error' => 'New password must be at least 8 characters.'];
            }
            $currPass = (string) ($input['current_password'] ?? '');
            if (!password_verify($currPass, (string) $user['password'])) {
                return ['ok' => false, 'error' => 'Current password is incorrect.'];
            }
            $stmt = $pdo->prepare('UPDATE users SET name = ?, callback_url = ?, enable_login_notifications = ?, exchange_markup_percent = ?, password = ?, updated_at = ? WHERE id = ?');
            $stmt->execute([$name, $callbackUrl ?: null, Database::boolVal($enableAlerts, $pdo), $markup, Security::hashPassword($newPass), bp_now(), $userId]);
            AccountSecurity::clearUnlock();
            return ['ok' => true, 'message' => 'Profile and password updated. Verify your PIN and code before further changes.'];
        }

        $stmt = $pdo->prepare('UPDATE users SET name = ?, callback_url = ?, enable_login_notifications = ?, exchange_markup_percent = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$name, $callbackUrl ?: null, Database::boolVal($enableAlerts, $pdo), $markup, bp_now(), $userId]);
        return ['ok' => true, 'message' => 'Settings saved.'];
    }

    /**
     * Request a secure, time-limited password reset link via email.
     * Enforces rate limiting, anti-enumeration, and cryptographically secure 256-bit tokens.
     *
     * @return array{ok:bool,message?:string,error?:string}
     */
    public function requestPasswordReset(string $email): array
    {
        $email = strtolower(trim($email));
        $ip = Security::clientIp();
        $country = Security::clientCountry();
        $pdo = Database::connection();
        Database::ensureSecuritySchema($pdo);

        // 1. Rate limiting: max 5 requests per 15 minutes per IP or email
        $windowStart = gmdate('Y-m-d H:i:s', time() - 900);
        $rateStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM security_logs
             WHERE details LIKE 'password_reset_request:%'
               AND (ip_address = ? OR username_attempted = ?)
               AND created_at >= ?"
        );
        $rateStmt->execute([$ip, $email, $windowStart]);
        $recentAttempts = (int) $rateStmt->fetchColumn();

        if ($recentAttempts >= 5) {
            return [
                'ok'    => false,
                'error' => 'Too many password reset requests. Please wait 15 minutes before requesting another link.',
            ];
        }

        // Always log the request attempt for rate limiting and audit trail
        BruteForceProtection::logEvent(
            $ip,
            $email !== '' ? $email : null,
            'admin_alert',
            'password_reset_request: Password reset link requested',
            $country ?: null
        );

        $genericSuccess = 'If an account exists with this email address, a password reset link has been sent. Please check your inbox and spam folder.';

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => true, 'message' => $genericSuccess];
        }

        // 2. Look up user by email
        $stmt = $pdo->prepare('SELECT * FROM users WHERE LOWER(email) = ? LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!is_array($user)) {
            return ['ok' => true, 'message' => $genericSuccess];
        }

        // Sub-accounts cannot reset master password directly; suspended/pending deletion cannot reset
        if (!empty($user['parent_user_id']) || in_array($user['status'] ?? '', ['suspended', 'pending_deletion'], true)) {
            return ['ok' => true, 'message' => $genericSuccess];
        }

        $userId = (int) $user['id'];

        // 3. Invalidate prior active tokens for this user
        if (Database::isPostgres($pdo)) {
            $invStmt = $pdo->prepare('UPDATE password_reset_tokens SET used = TRUE WHERE user_id = ? AND used = FALSE');
        } else {
            $invStmt = $pdo->prepare('UPDATE password_reset_tokens SET used = 1 WHERE user_id = ? AND used = 0');
        }
        $invStmt->execute([$userId]);

        // 4. Generate cryptographically secure 256-bit token
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 1800); // 30 minutes validity

        $ins = $pdo->prepare(
            'INSERT INTO password_reset_tokens (user_id, token_hash, ip_address, expires_at, used, created_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $userId,
            $tokenHash,
            $ip,
            $expiresAt,
            Database::boolVal(false, $pdo),
            bp_now(),
        ]);

        // 5. Compose branded email
        $siteTitle = Settings::get('site_title', 'BlockPayne');
        $resetUrl = function_exists('bp_abs_url')
            ? bp_abs_url('reset-password?token=' . rawurlencode($rawToken))
            : (Settings::get('site_url', '') . '/reset-password?token=' . rawurlencode($rawToken));

        $userName = !empty($user['name']) ? (string) $user['name'] : 'Merchant';
        $accent = DynamicBrand::accentColor();

        $emailBody = "
            <p style=\"margin-top:0;\">Hello <strong>" . htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') . "</strong>,</p>
            <p>We received a request to reset the password for your <strong>" . htmlspecialchars($siteTitle, ENT_QUOTES, 'UTF-8') . "</strong> account (<em>" . htmlspecialchars($email, ENT_QUOTES, 'UTF-8') . "</em>).</p>
            <p>To securely choose a new password, click the button below. This link is valid for <strong>30 minutes</strong>:</p>
            <div style=\"text-align:center;margin:28px 0;\">
                <a href=\"" . htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') . "\" style=\"display:inline-block;padding:14px 28px;background:{$accent};color:#ffffff;font-weight:700;font-size:15px;text-decoration:none;border-radius:10px;letter-spacing:0.3px;box-shadow:0 4px 14px rgba(16,185,129,0.35);\">Reset My Password</a>
            </div>
            <p style=\"font-size:13px;color:#94a3b8;word-break:break-all;\">If the button does not work, copy and paste this link into your browser:<br><a href=\"" . htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') . "\" style=\"color:{$accent};\">" . htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') . "</a></p>
            <p style=\"margin-top:24px;padding-top:16px;border-top:1px solid #1e293b;font-size:12.5px;color:#94a3b8;\">
                <strong>Did not request this?</strong> If you did not make this request, you can safely disregard this email. Your password will remain unchanged and your account is secure.
            </p>
        ";

        $devLink = null;
        if (!empty($GLOBALS['BP_ALLOW_IFRAME']) || (defined('BP_DEV_MODE') && BP_DEV_MODE)) {
            $devLink = $resetUrl;
        }

        NotificationService::sendAndLog(
            $userId,
            $email,
            "Password Reset Request — {$siteTitle}",
            $emailBody,
            'password_reset'
        );

        return ['ok' => true, 'message' => $genericSuccess, 'dev_link' => $devLink];
    }

    /**
     * Validate a raw password reset token against the database.
     *
     * @return array<string, mixed>|null Returns array containing token and user info, or null if invalid/expired.
     */
    public function validateResetToken(string $rawToken): ?array
    {
        $rawToken = trim($rawToken);
        if ($rawToken === '' || !preg_match('/^[a-f0-9]{64}$/i', $rawToken)) {
            return null;
        }

        $tokenHash = hash('sha256', $rawToken);
        $pdo = Database::connection();
        Database::ensureSecuritySchema($pdo);

        $now = gmdate('Y-m-d H:i:s');
        $usedCondition = Database::isPostgres($pdo) ? 'prt.used = FALSE' : 'prt.used = 0';

        $stmt = $pdo->prepare(
            "SELECT prt.*, u.id AS user_id, u.name, u.email, u.role, u.status
             FROM password_reset_tokens prt
             JOIN users u ON u.id = prt.user_id
             WHERE prt.token_hash = ?
               AND {$usedCondition}
               AND prt.expires_at > ?
             LIMIT 1"
        );
        $stmt->execute([$tokenHash, $now]);
        $row = $stmt->fetch();

        if (!is_array($row)) {
            return null;
        }

        // Don't allow reset for suspended or pending deletion accounts
        if (in_array(($row['status'] ?? ''), ['suspended', 'pending_deletion'], true)) {
            return null;
        }

        // Check if multi-factor or security PIN is enrolled/required for this user
        $userSec = AccountSecurity::record((int) $row['user_id']);
        $targetUser = [
            'id'   => (int) $row['user_id'],
            'role' => (string) ($row['role'] ?? 'merchant'),
        ];
        $row['requires_pin'] = is_array($userSec)
            && !empty($userSec['pin_hash'])
            && AccountSecurity::isSecurityEnabled('sec_pin', $targetUser);

        $row['requires_totp'] = is_array($userSec)
            && ($userSec['mfa_method'] ?? '') === 'totp'
            && !empty($userSec['totp_secret'])
            && AccountSecurity::isSecurityEnabled('sec_google_auth', $targetUser);

        return $row;
    }

    /**
     * Complete the password reset securely with password validation, PIN/TOTP multi-factor verification,
     * session invalidation, and security notifications.
     *
     * @return array{ok:bool,message?:string,error?:string}
     */
    public function resetPassword(
        string $rawToken,
        string $newPassword,
        string $confirmPassword,
        ?string $pin = null,
        ?string $totpCode = null
    ): array {
        $ip = Security::clientIp();
        $country = Security::clientCountry();
        $pdo = Database::connection();
        Database::ensureSecuritySchema($pdo);

        // 1. Rate limiting: max 5 failed reset attempts per 15 minutes per IP
        $windowStart = gmdate('Y-m-d H:i:s', time() - 900);
        $rateStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM security_logs
             WHERE details LIKE 'password_reset_failed:%'
               AND ip_address = ?
               AND created_at >= ?"
        );
        $rateStmt->execute([$ip, $windowStart]);
        $recentFails = (int) $rateStmt->fetchColumn();

        if ($recentFails >= 5) {
            return [
                'ok'    => false,
                'error' => 'Too many failed password reset attempts. Please wait 15 minutes before trying again.',
            ];
        }

        // 2. Validate token
        $tokenRow = $this->validateResetToken($rawToken);
        if (!$tokenRow) {
            BruteForceProtection::logEvent($ip, null, 'failed_login', 'password_reset_failed: Attempt with invalid or expired reset token', $country);
            return [
                'ok'    => false,
                'error' => 'This password reset link is invalid, expired, or has already been used. Please request a new link.',
            ];
        }

        $userId = (int) $tokenRow['user_id'];
        $email = (string) $tokenRow['email'];

        // 3. Password validations
        if (strlen($newPassword) < 8) {
            return ['ok' => false, 'error' => 'New password must be at least 8 characters long.'];
        }
        if ($newPassword !== $confirmPassword) {
            return ['ok' => false, 'error' => 'Passwords do not match.'];
        }

        // 4. Verify Multi-Factor Security PIN if required
        $userSec = AccountSecurity::record($userId);
        $pinRequired = !empty($tokenRow['requires_pin']);
        if ($pinRequired) {
            $pin = trim((string) $pin);
            if ($pin === '' || !password_verify($pin, (string) ($userSec['pin_hash'] ?? ''))) {
                BruteForceProtection::logEvent($ip, $email, 'failed_login', 'password_reset_failed: Failed Security PIN verification during password reset', $country);
                return [
                    'ok'    => false,
                    'error' => 'Invalid Security PIN. Please enter your Master PIN to authorize password reset.',
                ];
            }
        }

        // 5. Verify TOTP if required
        $totpRequired = !empty($tokenRow['requires_totp']);
        if ($totpRequired) {
            $totpCode = preg_replace('/\s+/', '', (string) $totpCode);
            $totpValid = false;
            try {
                $secret = PrivateCrypto::decrypt((string) ($userSec['totp_secret'] ?? ''), 'totp:' . $userId);
                $step = AccountSecurity::matchingTotpStep($secret, $totpCode);
                if ($step !== null) {
                    $totpValid = true;
                }
            } catch (\Throwable) {}

            if (!$totpValid) {
                BruteForceProtection::logEvent($ip, $email, 'failed_login', 'password_reset_failed: Failed TOTP Authenticator code during password reset', $country);
                return [
                    'ok'    => false,
                    'error' => 'Invalid 6-digit Google Authenticator code.',
                ];
            }
        }

        // 6. Atomically update password and consume token
        $pdo->beginTransaction();
        try {
            // Consume this token
            if (Database::isPostgres($pdo)) {
                $consume = $pdo->prepare('UPDATE password_reset_tokens SET used = TRUE WHERE id = ? AND used = FALSE');
            } else {
                $consume = $pdo->prepare('UPDATE password_reset_tokens SET used = 1 WHERE id = ? AND used = 0');
            }
            $consume->execute([(int) $tokenRow['id']]);
            if ($consume->rowCount() !== 1) {
                throw new \RuntimeException('Reset token has already been consumed.');
            }

            // Invalidate all other reset tokens for this user
            if (Database::isPostgres($pdo)) {
                $inv = $pdo->prepare('UPDATE password_reset_tokens SET used = TRUE WHERE user_id = ?');
            } else {
                $inv = $pdo->prepare('UPDATE password_reset_tokens SET used = 1 WHERE user_id = ?');
            }
            $inv->execute([$userId]);

            // Update user password and restore status if locked
            $newHash = Security::hashPassword($newPassword);
            $uUpd = $pdo->prepare(
                "UPDATE users
                 SET password = ?,
                     failed_login_attempts = 0,
                     last_failed_login = NULL,
                     remember_token = NULL,
                     status = CASE WHEN status = 'locked' THEN 'active' ELSE status END,
                     updated_at = ?
                 WHERE id = ?"
            );
            $uUpd->execute([$newHash, bp_now(), $userId]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return [
                'ok'    => false,
                'error' => 'This reset token has already been used or expired. Please request a new link.',
            ];
        }

        // 7. Security Invalidation: clear active session
        Security::startSession();
        unset($_SESSION['bp_user_id'], $_SESSION['bp_active_sub_id'], $_SESSION['bp_impersonator_admin_id']);
        AccountSecurity::clearUnlock();

        // 8. Log successful reset
        BruteForceProtection::logEvent(
            $ip,
            $email,
            'whitelisted_success',
            "password_reset_completed: Password reset successfully completed for user #{$userId}; all sessions invalidated",
            $country ?: null
        );

        // 9. Send immediate security alert email
        $siteTitle = Settings::get('site_title', 'BlockPayne');
        NotificationService::sendAndLog(
            $userId,
            $email,
            "Security Alert: Your {$siteTitle} Password Was Reset",
            "<p>Your <strong>" . htmlspecialchars($siteTitle, ENT_QUOTES, 'UTF-8') . "</strong> password was just successfully reset.</p>
             <p>If you made this change, no further action is required. All existing active sessions have been signed out for your protection.</p>
             <p style=\"color:#f87171;\"><strong>If you did NOT perform this password reset</strong>, your account may be compromised. Please contact support immediately.</p>",
            'security_alert'
        );

        if (($tokenRow['role'] ?? '') === 'admin') {
            NotificationService::notifyAdmins(
                "Security Alert: Administrator Password Reset ({$email})",
                "The administrator account {$email} had its password reset successfully from IP {$ip}."
            );
        }

        return [
            'ok'      => true,
            'message' => 'Your password has been successfully updated! You can now sign in with your new credentials.',
        ];
    }

    /**
     * Dispatch an unblock OTP code to the administrator's email.
     *
     * @return array{ok: bool, message?: string, error?: string}
     */
    public function sendUnblockOtp(string $emailOrUsername, string $password): array
    {
        $identifier = strtolower(trim($emailOrUsername));
        if ($identifier === '') {
            return ['ok' => false, 'error' => 'Please enter your administrator email or username.'];
        }
        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT * FROM users WHERE LOWER(email) = ? OR LOWER(name) = ? LIMIT 1');
        $stmt->execute([$identifier, $identifier]);
        $user = $stmt->fetch();
        if (!is_array($user) || ($user['role'] ?? '') !== 'admin') {
            return ['ok' => false, 'error' => 'Administrator account not found.'];
        }
        if (!password_verify($password, (string) $user['password'])) {
            return ['ok' => false, 'error' => 'Invalid administrator password.'];
        }
        $res = AccountSecurity::sendEmailCode($user, 'unblock');
        if (!$res['ok']) {
            return ['ok' => false, 'error' => $res['error'] ?? 'Could not send verification email.'];
        }
        $em = (string) $user['email'];
        $parts = explode('@', $em);
        $maskedEmail = (strlen($parts[0]) <= 2) ? $parts[0] . '***@' . ($parts[1] ?? '') : substr($parts[0], 0, 2) . '***@' . ($parts[1] ?? '');
        return ['ok' => true, 'message' => 'A 6-digit OTP code has been sent to ' . $maskedEmail . '.'];
    }

    /**
     * Self-unblock administrator account and IP using Security PIN + Google Authenticator or Email OTP.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, message?: string, error?: string, redirect?: string}
     */
    public function selfUnblock(array $input): array
    {
        $identifier = strtolower(trim((string) ($input['email'] ?? $input['username'] ?? '')));
        $password = (string) ($input['password'] ?? '');
        $pin = trim((string) ($input['security_pin'] ?? $input['pin'] ?? ''));
        $code = trim((string) ($input['security_code'] ?? $input['code'] ?? $input['otp'] ?? $input['google_auth'] ?? ''));
        $clientIp = Security::clientIp();

        if ($identifier === '' || $password === '') {
            return ['ok' => false, 'error' => 'Enter your administrator email and password.'];
        }
        if ($pin === '') {
            return ['ok' => false, 'error' => 'Enter your administrator Security PIN.'];
        }
        if ($code === '' || strlen($code) !== 6 || !ctype_digit($code)) {
            return ['ok' => false, 'error' => 'Enter your 6-digit Google Authenticator or Email OTP code.'];
        }

        $pdo = Database::connection();
        Database::ensureSecuritySchema($pdo);

        $stmt = $pdo->prepare('SELECT * FROM users WHERE LOWER(email) = ? OR LOWER(name) = ? LIMIT 1');
        $stmt->execute([$identifier, $identifier]);
        $user = $stmt->fetch();

        if (!is_array($user) || ($user['role'] ?? '') !== 'admin') {
            BruteForceProtection::logEvent($clientIp, $identifier, 'admin_alert', 'failed_unblock: Non-admin self-unblock attempt rejected', Security::clientCountry(), false, 0);
            return ['ok' => false, 'error' => 'Self-unblocking is strictly reserved for system administrators.'];
        }

        // Rate-limit unblock attempts per IP (max 5 per 15 minutes)
        $windowStart = gmdate('Y-m-d H:i:s', time() - 900);
        $rlStmt = $pdo->prepare("SELECT COUNT(*) FROM security_logs WHERE ip_address = ? AND event_type = 'admin_alert' AND details LIKE 'failed_unblock:%' AND created_at >= ?");
        $rlStmt->execute([$clientIp, $windowStart]);
        if (((int) $rlStmt->fetchColumn()) >= 5) {
            return ['ok' => false, 'error' => 'Too many unblock attempts from this IP. Please try again in 15 minutes.'];
        }

        // 1. Verify Password
        if (!password_verify($password, (string) $user['password'])) {
            BruteForceProtection::logEvent($clientIp, (string) $user['email'], 'admin_alert', 'failed_unblock: Invalid password in self-unblock attempt', Security::clientCountry(), false, 0);
            return ['ok' => false, 'error' => 'Invalid administrator password.'];
        }

        // 2. Verify Security PIN
        $sec = AccountSecurity::record((int) $user['id']);
        if (!is_array($sec) || empty($sec['pin_hash'])) {
            return ['ok' => false, 'error' => 'Security PIN is not configured on this administrator account.'];
        }
        if (!password_verify($pin, (string) $sec['pin_hash'])) {
            BruteForceProtection::logEvent($clientIp, (string) $user['email'], 'admin_alert', 'failed_unblock: Invalid Security PIN in self-unblock attempt', Security::clientCountry(), false, 0);
            return ['ok' => false, 'error' => 'Invalid Security PIN. Please verify your PIN and try again.'];
        }

        // 3. Verify Second Factor: Google Authenticator (TOTP) OR Email OTP
        $mfaValid = false;
        $mfaMethodUsed = '';

        // A. Check Google Authenticator (TOTP)
        if (!empty($sec['totp_secret'])) {
            try {
                $secret = PrivateCrypto::decrypt((string) $sec['totp_secret'], 'totp:' . $user['id']);
                $step = AccountSecurity::matchingTotpStep($secret, $code);
                if ($step !== null) {
                    $mfaValid = true;
                    $mfaMethodUsed = 'Google Authenticator';
                }
            } catch (\Throwable) {}
        }

        // B. Check Email OTP (purpose 'unblock' or 'stepup' or 'login')
        if (!$mfaValid) {
            if (AccountSecurity::consumeEmailCode((int) $user['id'], 'unblock', $code)
                || AccountSecurity::consumeEmailCode((int) $user['id'], 'stepup', $code)
                || AccountSecurity::consumeEmailCode((int) $user['id'], 'login', $code)) {
                $mfaValid = true;
                $mfaMethodUsed = 'Email OTP';
            }
        }

        if (!$mfaValid) {
            BruteForceProtection::logEvent($clientIp, (string) $user['email'], 'admin_alert', 'failed_unblock: Invalid Google Auth or Email OTP code in self-unblock attempt', Security::clientCountry(), false, 0);
            return ['ok' => false, 'error' => 'Invalid or expired 6-digit Google Authenticator / Email OTP code.'];
        }

        // 4. UNBLOCK SUCCESS: Lift IP blocks, CIDR blocks, reset account locks, smart-whitelist IP
        // Clear matching single IP rules
        $delIp = $pdo->prepare('DELETE FROM ip_firewall WHERE ip_address = ?');
        $delIp->execute([$clientIp]);

        // Clear matching CIDR blocks that encompass this client IP
        $cRows = $pdo->query("SELECT id, ip_address FROM ip_firewall WHERE rule_type = 'block' AND ip_address LIKE '%/%'")->fetchAll();
        foreach ($cRows as $cRow) {
            if (BruteForceProtection::ipInCidr($clientIp, (string) $cRow['ip_address'])) {
                $delCidr = $pdo->prepare('DELETE FROM ip_firewall WHERE id = ?');
                $delCidr->execute([(int) $cRow['id']]);
            }
        }

        // Whitelist the administrator's IP address with King Crown status
        BruteForceProtection::whitelistIp($clientIp, 'Admin self-unblock verified via Security PIN + ' . $mfaMethodUsed);

        // Restore administrator account status if locked or pending
        $updUser = $pdo->prepare(
            "UPDATE users
             SET status = 'active',
                 failed_login_attempts = 0,
                 last_failed_login = NULL,
                 updated_at = ?
             WHERE id = ?"
        );
        $updUser->execute([bp_now(), (int) $user['id']]);

        // Reset user_security failure counters
        $updSec = $pdo->prepare("UPDATE user_security SET failures = 0, locked_until = NULL, updated_at = ? WHERE user_id = ?");
        $updSec->execute([bp_now(), (int) $user['id']]);

        // Log the successful self-unblock event
        BruteForceProtection::logEvent(
            $clientIp,
            (string) $user['email'],
            'whitelisted_success',
            "Administrator self-unblocked IP ({$clientIp}) and restored account status via Security PIN + {$mfaMethodUsed}",
            Security::clientCountry(),
            true,
            5
        );

        // Notify admins by email
        NotificationService::notifyAdmins(
            'Security Notice: Administrator Self-Unblocked (' . $user['email'] . ')',
            "Administrator {$user['email']} self-unblocked IP address {$clientIp} and account access using verified Security PIN and {$mfaMethodUsed}."
        );

        // Establish authenticated and unlocked session
        Security::startSession();
        if (!headers_sent() && session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }
        unset($_SESSION['_bp_had_fail'], $_SESSION['bp_pending_user_id'], $_SESSION['bp_pending_at']);
        $_SESSION['bp_user_id'] = (int) $user['id'];
        AccountSecurity::markUnlocked((int) $user['id']);
        BruteForceProtection::recordSuccessfulLogin($user);

        return [
            'ok'       => true,
            'message'  => 'Verification successful! Your IP and administrator account have been unblocked.',
            'redirect' => bp_url('dashboard'),
        ];
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function sanitizeUser(array $user): array

    {
        return [
            'id'                         => (int) ($user['id'] ?? 0),
            'name'                       => (string) ($user['name'] ?? ''),
            'email'                      => (string) ($user['email'] ?? ''),
            'role'                       => (string) ($user['role'] ?? 'merchant'),
            'status'                     => (string) ($user['status'] ?? 'active'),
            'enable_login_notifications' => !empty($user['enable_login_notifications']),
            'exchange_markup_percent'    => number_format((float) ($user['exchange_markup_percent'] ?? 0.0), 2, '.', ''),
            'parent_user_id'             => !empty($user['parent_user_id']) ? (int) $user['parent_user_id'] : null,
            'is_subaccount'              => !empty($user['parent_user_id']),
            'company_name'               => (string) ($user['company_name'] ?? $user['name'] ?? ''),
            'parent_cut_percent'         => number_format((float) ($user['parent_cut_percent'] ?? 0.0), 2, '.', ''),
            'parent_cut_mode'            => (string) ($user['parent_cut_mode'] ?? 'balance_credit'),
            // Never leak live credentials in ordinary dashboard state or documentation HTML.
            'has_api_key'                => !empty($user['api_key']),
            'callback_url'               => (string) ($user['callback_url'] ?? ''),
        ];
    }
}
