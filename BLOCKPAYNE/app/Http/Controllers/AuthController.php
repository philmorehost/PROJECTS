<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\BruteForceProtection;
use App\Services\AccountSecurity;
use App\Support\Database;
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
            BruteForceProtection::recordFailedLogin($email);
            return ['ok' => false, 'error' => 'This account is locked due to repeated failed sign-in attempts. Contact an administrator.'];
        }

        if ($user['status'] === 'suspended') {
            return ['ok' => false, 'error' => 'This account has been suspended by an administrator.'];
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
        $stmt = Database::connection()->prepare("SELECT * FROM users WHERE id = ? AND status IN ('active', 'pending_deletion') LIMIT 1");
        $stmt->execute([$uid]);
        $user = $stmt->fetch();
        if (!is_array($user)) {
            return ['ok' => false, 'error' => 'Account is unavailable.'];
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

        // No live API credentials until security enrollment and any required KYC approval.
        $hashed = Security::hashPassword($password);
        $welcomeCredit = max(0.0, Settings::float('welcome_credit_usd', 2.00));

        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare(
                'INSERT INTO users (name, email, password, role, status, enable_login_notifications, api_key, webhook_secret, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $name,
                $email,
                $hashed,
                'merchant',
                'active',
                Database::boolVal(true, $pdo),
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

            $balIns = $pdo->prepare(
                'INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, ?, ?, ?)'
            );
            $balIns->execute([$userId, 'USD', number_format($welcomeCredit, 8, '.', ''), bp_now()]);

            if ($welcomeCredit > 0) {
                $txIns = $pdo->prepare(
                    'INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $txIns->execute([
                    $userId,
                    'prefund_deposit',
                    number_format($welcomeCredit, 8, '.', ''),
                    'USD',
                    'WELCOME-' . $userId,
                    'welcome_bonus',
                    'Starter fee credit bonus',
                    'confirmed',
                    bp_now(),
                ]);
            }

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
