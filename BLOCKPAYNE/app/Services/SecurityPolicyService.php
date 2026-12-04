<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\PrivateCrypto;
use App\Support\Security;
use App\Support\Settings;

/**
 * Enterprise Multi-Factor Security Policy & Granular Controls:
 * - Security PIN
 * - Email OTP
 * - Google Authenticator (TOTP)
 * - Email Confirmation Link
 *
 * Scopes: Admin Account, All Merchants (Global), and Individual Merchants.
 * Turning ON requires: Security PIN + Email Confirmation Link.
 * Turning OFF requires: Security PIN + Email OTP + Google Auth + Email Confirmation Link.
 */
final class SecurityPolicyService
{
    public const FEATURES = [
        'sec_pin'          => 'Security PIN',
        'sec_email_otp'    => 'Email OTP',
        'sec_google_auth'  => 'Google Authenticator',
        'sec_confirm_link' => 'Confirmation Link',
    ];

    /**
     * Check if a specific security control is enabled for a given user or context.
     */
    public static function isEnabled(string $feature, ?array $user = null): bool
    {
        if (!isset(self::FEATURES[$feature])) {
            return true;
        }

        if ($user !== null && ($user['role'] ?? '') === 'admin') {
            return Settings::get('sec_policy_admin_' . $feature, '1') === '1';
        }

        if ($user !== null) {
            $uid = (int) ($user['id'] ?? 0);
            if (!empty($user['parent_user_id'])) {
                $uid = (int) $user['parent_user_id'];
            }
            $userSetting = Settings::get("sec_policy_user_{$uid}_{$feature}", null);
            if ($userSetting !== null && $userSetting !== '') {
                return $userSetting === '1';
            }
        }

        return Settings::get('sec_policy_all_merchants_' . $feature, '1') === '1';
    }

    /**
     * Get summary of all policies for admin dashboard.
     *
     * @param int|null $selectedMerchantId
     * @return array<string, mixed>
     */
    public static function getPoliciesSummary(?int $selectedMerchantId = null): array
    {
        $adminPolicies = [];
        $allMerchantsPolicies = [];
        foreach (self::FEATURES as $k => $label) {
            $adminPolicies[$k] = [
                'key'     => $k,
                'label'   => $label,
                'enabled' => Settings::get('sec_policy_admin_' . $k, '1') === '1',
            ];
            $allMerchantsPolicies[$k] = [
                'key'     => $k,
                'label'   => $label,
                'enabled' => Settings::get('sec_policy_all_merchants_' . $k, '1') === '1',
            ];
        }

        $merchantPolicies = null;
        if ($selectedMerchantId !== null && $selectedMerchantId > 0) {
            $merchantPolicies = [];
            foreach (self::FEATURES as $k => $label) {
                $val = Settings::get("sec_policy_user_{$selectedMerchantId}_{$k}", null);
                $isInherited = ($val === null || $val === '');
                $enabled = $isInherited ? ($allMerchantsPolicies[$k]['enabled']) : ($val === '1');
                $merchantPolicies[$k] = [
                    'key'         => $k,
                    'label'       => $label,
                    'enabled'     => $enabled,
                    'is_override' => !$isInherited,
                ];
            }
        }

        $pdo = Database::connection();
        $pending = [];
        try {
            $stmt = $pdo->query(
                "SELECT r.*, u.name as target_merchant_name, u.email as target_merchant_email
                 FROM security_toggle_requests r
                 LEFT JOIN users u ON u.id = r.target_user_id
                 WHERE r.status = 'pending' AND r.expires_at >= " . (Database::isPostgres($pdo) ? 'CURRENT_TIMESTAMP' : 'NOW()') . "
                 ORDER BY r.id DESC LIMIT 15"
            );
            $pending = $stmt ? ($stmt->fetchAll() ?: []) : [];
        } catch (\Throwable) {}

        return [
            'admin'            => $adminPolicies,
            'all_merchants'    => $allMerchantsPolicies,
            'merchant'         => $merchantPolicies,
            'pending_requests' => $pending,
            'features'         => self::FEATURES,
        ];
    }

    /**
     * Send email OTP to admin for toggle off authorization.
     */
    public static function sendToggleOtp(array $admin): array
    {
        if (($admin['role'] ?? '') !== 'admin') {
            return ['ok' => false, 'error' => 'Only administrators can request security policy changes.'];
        }
        return AccountSecurity::sendEmailCode($admin, 'stepup');
    }

    /**
     * Request a security toggle (ON or OFF).
     */
    public static function requestToggle(array $admin, array $payload): array
    {
        if (($admin['role'] ?? '') !== 'admin') {
            return ['ok' => false, 'error' => 'Only administrators can modify security policy.'];
        }

        $adminId = (int) $admin['id'];
        $feature = trim((string) ($payload['feature'] ?? ''));
        if (!isset(self::FEATURES[$feature])) {
            return ['ok' => false, 'error' => 'Invalid security feature specified.'];
        }

        $actionType = strtolower(trim((string) ($payload['action_type'] ?? '')));
        if (!in_array($actionType, ['turn_on', 'turn_off'], true)) {
            return ['ok' => false, 'error' => 'Invalid action type. Must be turn_on or turn_off.'];
        }

        $scope = strtolower(trim((string) ($payload['target_scope'] ?? 'admin')));
        if (!in_array($scope, ['admin', 'all_merchants', 'merchant'], true)) {
            return ['ok' => false, 'error' => 'Invalid target scope.'];
        }

        $targetUserId = null;
        $targetDesc = 'Super Admin Account';
        if ($scope === 'all_merchants') {
            $targetDesc = 'All Merchants (Global)';
        } elseif ($scope === 'merchant') {
            $targetUserId = (int) ($payload['target_user_id'] ?? 0);
            if ($targetUserId < 1) {
                return ['ok' => false, 'error' => 'Please select a valid merchant.'];
            }
            $targetRow = Database::connection()->query("SELECT name, email FROM users WHERE id = {$targetUserId} LIMIT 1")->fetch();
            if (!is_array($targetRow)) {
                return ['ok' => false, 'error' => 'Target merchant not found.'];
            }
            $targetDesc = "Merchant: {$targetRow['name']} ({$targetRow['email']})";
        }

        $pin = trim((string) ($payload['security_pin'] ?? ''));
        if ($pin === '') {
            return ['ok' => false, 'error' => 'Administrator Security PIN is required.'];
        }

        // Verify PIN against admin's record
        $secRow = AccountSecurity::record($adminId);
        if (!is_array($secRow) || empty($secRow['pin_hash']) || !password_verify($pin, (string) $secRow['pin_hash'])) {
            return ['ok' => false, 'error' => 'Incorrect Administrator Security PIN.'];
        }

        // If turning OFF: require Security PIN, Email OTP, and Google Auth
        if ($actionType === 'turn_off') {
            $emailOtp = trim((string) ($payload['email_otp'] ?? ''));
            $googleAuth = trim((string) ($payload['google_auth'] ?? ''));

            if ($emailOtp === '' || !preg_match('/^[0-9]{6}$/', $emailOtp)) {
                return ['ok' => false, 'error' => 'A valid 6-digit Email OTP is required to turn OFF security.'];
            }
            if ($googleAuth === '' || !preg_match('/^[0-9]{6}$/', $googleAuth)) {
                return ['ok' => false, 'error' => 'A valid 6-digit Google Authenticator code is required to turn OFF security.'];
            }

            // Verify Email OTP
            $emailOk = self::consumeEmailOtp($adminId, $emailOtp);
            if (!$emailOk) {
                return ['ok' => false, 'error' => 'Invalid or expired Email OTP code. Request a fresh code.'];
            }

            // Verify Google Authenticator (TOTP)
            if (empty($secRow['totp_secret'])) {
                return ['ok' => false, 'error' => 'Administrator Google Authenticator secret is not configured.'];
            }
            try {
                $secret = PrivateCrypto::decrypt((string) $secRow['totp_secret'], 'totp:' . $adminId);
                $step = AccountSecurity::matchingTotpStep($secret, $googleAuth);
                if ($step === null) {
                    return ['ok' => false, 'error' => 'Invalid Google Authenticator code. Check your clock and try again.'];
                }
            } catch (\Throwable) {
                return ['ok' => false, 'error' => 'Authenticator verification failed.'];
            }
        }

        // Generate Confirmation Link
        $token = bin2hex(random_bytes(32));
        $expiresAt = bp_now(1800); // 30 minutes expiration

        $pdo = Database::connection();
        $pdo->prepare(
            "INSERT INTO security_toggle_requests (admin_id, target_scope, target_user_id, feature, action_type, token, status, expires_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, 'pending', ?, ?)"
        )->execute([
            $adminId,
            $scope,
            $targetUserId,
            $feature,
            $actionType,
            $token,
            $expiresAt,
            bp_now(),
        ]);

        $confirmUrl = bp_url('security/confirm-toggle?token=' . $token);
        $featureTitle = self::FEATURES[$feature];
        $actionTitle = $actionType === 'turn_on' ? 'ENABLE (Turn ON)' : 'DISABLE (Turn OFF)';

        $adminEmail = (string) ($admin['email'] ?? 'admin@blockpayne.com');
        $subject = "Confirm Security Policy Change: {$actionTitle} {$featureTitle}";
        $body = "Super Administrator Security Confirmation\n\n"
              . "A request has been initiated to {$actionTitle} the following security control:\n"
              . "• Feature: {$featureTitle}\n"
              . "• Target Scope: {$targetDesc}\n"
              . "• Initiated By: {$admin['name']} ({$adminEmail})\n"
              . "• Timestamp: " . bp_now() . "\n\n"
              . "To finalize and apply this security change, click the confirmation link below:\n"
              . "{$confirmUrl}\n\n"
              . "This link expires in 30 minutes.\n"
              . "If you did not initiate this request, your administrator credentials may be compromised. Log in immediately and rotate your credentials.";

        $from = Settings::get('mail_from_address');
        NotificationService::sendImmediate($adminEmail, $subject, $body, $from);

        return [
            'ok'             => true,
            'message'        => "Verification complete! A confirmation link has been sent to {$adminEmail}. Click the link in your email to finalize this change.",
            'token'          => $token,
            'confirm_url'    => $confirmUrl,
            'action_type'    => $actionType,
            'feature'        => $feature,
            'feature_title'  => $featureTitle,
            'target_desc'    => $targetDesc,
        ];
    }

    /**
     * Complete and apply a security toggle using its confirmation token.
     */
    public static function confirmToggle(string $token, ?array $admin = null): array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            "SELECT * FROM security_toggle_requests
             WHERE token = ? AND status = 'pending' AND expires_at >= " . (Database::isPostgres($pdo) ? 'CURRENT_TIMESTAMP' : 'NOW()') . "
             LIMIT 1"
        );
        $stmt->execute([$token]);
        $req = $stmt->fetch();

        if (!is_array($req)) {
            return ['ok' => false, 'error' => 'This confirmation link is invalid, expired, or has already been used.'];
        }

        $feature = (string) $req['feature'];
        $actionType = (string) $req['action_type'];
        $scope = (string) $req['target_scope'];
        $targetUserId = !empty($req['target_user_id']) ? (int) $req['target_user_id'] : null;
        $newState = $actionType === 'turn_on' ? '1' : '0';

        // Apply setting based on scope
        if ($scope === 'admin') {
            Settings::set('sec_policy_admin_' . $feature, $newState);
        } elseif ($scope === 'all_merchants') {
            Settings::set('sec_policy_all_merchants_' . $feature, $newState);
        } elseif ($scope === 'merchant' && $targetUserId !== null) {
            Settings::set("sec_policy_user_{$targetUserId}_{$feature}", $newState);
        }

        // Mark request confirmed
        $pdo->prepare("UPDATE security_toggle_requests SET status = 'confirmed', confirmed_at = ? WHERE id = ?")
            ->execute([bp_now(), (int) $req['id']]);

        // Audit log in security_logs
        $featureName = self::FEATURES[$feature] ?? $feature;
        $actionDesc = $actionType === 'turn_on' ? 'ENABLED' : 'DISABLED';
        try {
            $pdo->prepare(
                "INSERT INTO security_logs (ip_address, username_attempted, event_type, details, created_at)
                 VALUES (?, ?, 'admin_alert', ?, ?)"
            )->execute([
                Security::clientIp(),
                $admin ? ($admin['email'] ?? 'admin') : 'admin_via_token',
                "security_policy_updated: {$featureName} has been {$actionDesc} for {$scope}" . ($targetUserId ? " (User ID: {$targetUserId})" : ''),
                bp_now(),
            ]);
        } catch (\Throwable) {}

        return [
            'ok'            => true,
            'message'       => "Security control '{$featureName}' successfully {$actionDesc}!",
            'feature'       => $feature,
            'feature_title' => $featureName,
            'action_type'   => $actionType,
            'scope'         => $scope,
            'new_state'     => $newState,
        ];
    }

    private static function consumeEmailOtp(int $userId, string $code): bool
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare("SELECT code_hash, attempts, expires_at FROM security_challenges WHERE user_id = ? AND purpose IN ('stepup', 'login') ORDER BY sent_at DESC LIMIT 1");
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!is_array($row) || (int) $row['attempts'] >= 5 || strtotime((string) $row['expires_at'] . ' UTC') < time()) {
            return false;
        }
        $valid = (bool) preg_match('/\A[0-9]{6}\z/D', $code) && password_verify($code, (string) $row['code_hash']);
        if (!$valid) {
            $pdo->prepare('UPDATE security_challenges SET attempts = attempts + 1 WHERE user_id = ?')->execute([$userId]);
            return false;
        }
        $pdo->prepare('DELETE FROM security_challenges WHERE user_id = ? AND code_hash = ?')->execute([$userId, (string) $row['code_hash']]);
        return true;
    }
}
