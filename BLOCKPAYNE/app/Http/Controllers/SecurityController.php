<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\BruteForceProtection;
use App\Services\AccountSecurity;
use App\Services\NotificationService;
use App\Support\Database;
use App\Support\DynamicBrand;
use App\Support\Security;
use App\Support\Settings;

/**
 * Admin Security & Platform Configuration Controller:
 * - Country Firewall (`Whitelisted`, `Not Specified`, `Blacklisted`)
 * - cPHulk Brute-Force Protection parameters & Privilege Exception toggle
 * - Manual IP Block / Whitelist (King Icon with Green Marking) / Unblock
 * - Merchant Lock / Suspend / Activate management
 * - Gateway, Payhub, BlockBee & Crypto Deposit Settings
 */
final class SecurityController
{
    /**
     * @param array<string, mixed> $admin
     */
    private function assertAdmin(array $admin): void
    {
        if (($admin['role'] ?? '') !== 'admin' || !AccountSecurity::isUnlocked($admin)) {
            bp_json(['ok' => false, 'error' => 'Administrator PIN and security code are required.'], 403);
        }
    }

    /**
     * Update a single country's firewall rule (`Whitelisted`, `Not Specified`, `Blacklisted`).
     *
     * @param array<string, mixed> $admin
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateCountryRule(array $admin, array $input): array
    {
        $this->assertAdmin($admin);

        $code = strtoupper(trim((string) ($input['country_code'] ?? '')));
        $action = trim((string) ($input['action'] ?? 'Not Specified'));

        if (!preg_match('/^[A-Z]{2}$/', $code)) {
            return ['ok' => false, 'error' => 'Invalid ISO country code.'];
        }
        if (!in_array($action, ['Whitelisted', 'Not Specified', 'Blacklisted'], true)) {
            return ['ok' => false, 'error' => 'Invalid firewall action.'];
        }

        $pdo = Database::connection();
        $stmt = $pdo->prepare('UPDATE country_firewall SET action = ?, updated_at = ? WHERE country_code = ?');
        $stmt->execute([$action, bp_now(), $code]);

        return [
            'ok'           => true,
            'country_code' => $code,
            'action'       => $action,
            'message'      => "{$code} set to {$action}.",
        ];
    }

    /**
     * Save cPHulk Brute-Force & Smart Whitelisting parameters.
     *
     * @param array<string, mixed> $admin
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function saveBruteForceConfig(array $admin, array $input): array
    {
        $this->assertAdmin($admin);

        $period = max(1, min(1440, (int) ($input['bf_period_minutes'] ?? 15)));
        $maxAcct = max(2, min(100, (int) ($input['bf_max_failures_account'] ?? 5)));
        $maxIp = max(2, min(250, (int) ($input['bf_max_failures_ip'] ?? 10)));
        $duration = (string) ($input['bf_ip_block_duration'] ?? '1_day');
        if (!isset(BruteForceProtection::DURATIONS[$duration])) {
            $duration = '1_day';
        }
        $smartThresh = max(1, min(50, (int) ($input['smart_whitelist_threshold'] ?? 5)));

        Settings::setMany([
            'firewall_enabled'          => !empty($input['firewall_enabled']) ? '1' : '0',
            'bf_period_minutes'         => (string) $period,
            'bf_max_failures_account'   => (string) $maxAcct,
            'bf_max_failures_ip'        => (string) $maxIp,
            'bf_protect_default_admin'  => !empty($input['bf_protect_default_admin']) ? '1' : '0',
            'bf_lock_account_on_fail'   => !empty($input['bf_lock_account_on_fail']) ? '1' : '0',
            'bf_ip_block_duration'      => $duration,
            'smart_whitelist_threshold' => (string) $smartThresh,
        ]);

        return ['ok' => true, 'message' => 'Brute-force & firewall rules updated.'];
    }

    /**
     * Add or remove manual IP block / King whitelist rule.
     *
     * @param array<string, mixed> $admin
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function manageIpRule(array $admin, array $input): array
    {
        $this->assertAdmin($admin);

        $ip = trim((string) ($input['ip_address'] ?? ''));
        $op = strtolower(trim((string) ($input['operation'] ?? 'block')));
        $duration = (string) ($input['duration'] ?? '1_day');
        $reason = trim((string) ($input['reason'] ?? 'Manual admin rule'));

        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'error' => 'Enter a valid IPv4 or IPv6 address.'];
        }

        $pdo = Database::connection();
        if ($op === 'remove' || $op === 'unblock') {
            $stmt = $pdo->prepare('DELETE FROM ip_firewall WHERE ip_address = ?');
            $stmt->execute([$ip]);
            return ['ok' => true, 'message' => "IP {$ip} rule cleared."];
        }

        if ($op === 'whitelist') {
            BruteForceProtection::whitelistIp($ip, $reason);
            BruteForceProtection::logEvent($ip, (string) $admin['email'], 'whitelisted_success', 'Manually whitelisted by Admin', null, true, 5);
            return ['ok' => true, 'message' => "IP {$ip} whitelisted with King Crown status."];
        }

        BruteForceProtection::blockIp($ip, $duration, $reason);
        BruteForceProtection::logEvent($ip, (string) $admin['email'], 'ip_block', "Manually blocked ({$duration}): {$reason}", null, false, 0);
        return ['ok' => true, 'message' => "IP {$ip} blocked ({$duration})."];
    }

    /**
     * Unlock, suspend, or reactivate a merchant account.
     *
     * @param array<string, mixed> $admin
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function setMerchantStatus(array $admin, array $input): array
    {
        $this->assertAdmin($admin);

        $targetId = (int) ($input['user_id'] ?? 0);
        $status = strtolower(trim((string) ($input['status'] ?? 'active')));
        if (!in_array($status, ['active', 'suspended', 'locked'], true)) {
            return ['ok' => false, 'error' => 'Invalid user status.'];
        }
        if ($targetId === (int) $admin['id'] && $status !== 'active') {
            return ['ok' => false, 'error' => 'You cannot suspend or lock your own active admin session.'];
        }

        $pdo = Database::connection();
        $targetStmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND role != 'admin' LIMIT 1");
        $targetStmt->execute([$targetId]);
        $target = $targetStmt->fetch();
        if (!is_array($target)) {
            return ['ok' => false, 'error' => 'Merchant account not found.'];
        }

        $stmt = $pdo->prepare("UPDATE users SET status = ?, failed_login_attempts = 0, last_failed_login = NULL, updated_at = ? WHERE id = ? AND role != 'admin'");
        $stmt->execute([$status, bp_now(), $targetId]);

        if ($status === 'active') {
            $welcomeCredit = max(0.0, Settings::float('welcome_credit_usd', 2.00));
            if ($welcomeCredit > 0) {
                $chkBonus = $pdo->prepare("SELECT COUNT(*) FROM transactions WHERE user_id = ? AND gateway = 'welcome_bonus'");
                $chkBonus->execute([$targetId]);
                if ((int) $chkBonus->fetchColumn() === 0) {
                    $pdo->prepare("UPDATE merchant_balances SET balance = balance + ?, updated_at = ? WHERE user_id = ? AND currency = 'USD'")
                        ->execute([number_format($welcomeCredit, 8, '.', ''), bp_now(), $targetId]);

                    $pdo->prepare(
                        "INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
                         VALUES (?, 'prefund_deposit', ?, 'USD', ?, 'welcome_bonus', 'Starter fee credit bonus (Admin Approved)', 'confirmed', ?)"
                    )->execute([
                        $targetId,
                        number_format($welcomeCredit, 8, '.', ''),
                        'WELCOME-' . $targetId,
                        bp_now(),
                    ]);
                }
            }
            AccountSecurity::activateCredentials($target);
        }

        $ip = Security::clientIp();
        $actionWord = match ($status) {
            'suspended' => 'suspended',
            'locked'    => 'locked',
            default     => 'unsuspended / activated',
        };
        $adminEmail = (string) ($admin['email'] ?? 'admin@blockpayne.com');
        BruteForceProtection::logEvent(
            $ip,
            $adminEmail,
            'admin_alert',
            "admin_merchant_status: Super Admin {$adminEmail} {$actionWord} merchant account {$target['email']} (ID: {$targetId})",
            null,
            true,
            0
        );

        $message = match ($status) {
            'suspended' => "Merchant account for {$target['name']} has been suspended.",
            'locked'    => "Merchant account for {$target['name']} has been locked.",
            default     => "Merchant account for {$target['name']} has been unsuspended and activated.",
        };

        return ['ok' => true, 'message' => $message, 'status' => $status];
    }

    /**
     * Edit merchant profile details (name, email, company, callback URL, exchange markup, status, notifications).
     *
     * @param array<string, mixed> $admin
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateMerchantDetails(array $admin, array $input): array
    {
        $this->assertAdmin($admin);

        $targetId = (int) ($input['user_id'] ?? 0);
        if ($targetId <= 0 || $targetId === (int) $admin['id']) {
            return ['ok' => false, 'error' => 'Invalid merchant account selected.'];
        }

        $pdo = Database::connection();
        $targetStmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND role != 'admin' LIMIT 1");
        $targetStmt->execute([$targetId]);
        $target = $targetStmt->fetch();
        if (!is_array($target)) {
            return ['ok' => false, 'error' => 'Merchant account not found.'];
        }

        $name = trim((string) ($input['name'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $companyName = trim((string) ($input['company_name'] ?? ''));
        $callbackUrl = trim((string) ($input['callback_url'] ?? ''));
        $markup = max(0.00, min(1.00, round((float) ($input['exchange_markup_percent'] ?? 0.0), 2)));
        $status = strtolower(trim((string) ($input['status'] ?? $target['status'])));
        $notifications = !empty($input['enable_login_notifications']);

        if ($name === '') {
            return ['ok' => false, 'error' => 'Merchant name cannot be empty.'];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Enter a valid merchant email address.'];
        }
        if (!in_array($status, ['active', 'suspended', 'locked'], true)) {
            $status = (string) $target['status'];
        }

        // Email uniqueness check excluding self
        $emailCheck = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1");
        $emailCheck->execute([$email, $targetId]);
        if ($emailCheck->fetchColumn()) {
            return ['ok' => false, 'error' => 'That email address is already in use by another account.'];
        }

        if ($callbackUrl !== '' && !filter_var($callbackUrl, FILTER_VALIDATE_URL)) {
            return ['ok' => false, 'error' => 'Invalid webhook callback URL format.'];
        }

        $upd = $pdo->prepare(
            "UPDATE users
             SET name = ?, email = ?, company_name = ?, callback_url = ?, exchange_markup_percent = ?,
                 status = ?, enable_login_notifications = ?, updated_at = ?
             WHERE id = ? AND role != 'admin'"
        );
        $upd->execute([
            $name,
            $email,
            $companyName !== '' ? $companyName : null,
            $callbackUrl !== '' ? $callbackUrl : null,
            $markup,
            $status,
            Database::boolVal($notifications, $pdo),
            bp_now(),
            $targetId,
        ]);

        $ip = Security::clientIp();
        $adminEmail = (string) ($admin['email'] ?? 'admin@blockpayne.com');
        BruteForceProtection::logEvent(
            $ip,
            $adminEmail,
            'admin_alert',
            "admin_merchant_update: Super Admin {$adminEmail} edited details for merchant {$email} (ID: {$targetId})",
            null,
            true,
            0
        );

        return ['ok' => true, 'message' => "Merchant details for {$name} updated successfully."];
    }

    /**
     * Admin reset of merchant account password.
     * Generates a strong random password if none provided, or sets custom password.
     *
     * @param array<string, mixed> $admin
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function resetMerchantPassword(array $admin, array $input): array
    {
        $this->assertAdmin($admin);

        $targetId = (int) ($input['user_id'] ?? 0);
        if ($targetId <= 0 || $targetId === (int) $admin['id']) {
            return ['ok' => false, 'error' => 'Invalid merchant account selected.'];
        }

        $pdo = Database::connection();
        $targetStmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND role != 'admin' LIMIT 1");
        $targetStmt->execute([$targetId]);
        $target = $targetStmt->fetch();
        if (!is_array($target)) {
            return ['ok' => false, 'error' => 'Merchant account not found.'];
        }

        $newPassword = trim((string) ($input['new_password'] ?? ''));
        if ($newPassword === '') {
            $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#$%&*';
            $gen = '';
            for ($i = 0; $i < 16; $i++) {
                $gen .= $chars[random_int(0, strlen($chars) - 1)];
            }
            $newPassword = $gen;
        } elseif (strlen($newPassword) < 8) {
            return ['ok' => false, 'error' => 'Password must be at least 8 characters long.'];
        }

        $hashed = Security::hashPassword($newPassword);
        $upd = $pdo->prepare(
            "UPDATE users
             SET password = ?, failed_login_attempts = 0, last_failed_login = NULL, remember_token = NULL,
                 status = CASE WHEN status = 'locked' THEN 'active' ELSE status END, updated_at = ?
             WHERE id = ? AND role != 'admin'"
        );
        $upd->execute([$hashed, bp_now(), $targetId]);

        NotificationService::sendAndLog(
            $targetId,
            (string) $target['email'],
            'Security Alert: Your Password Was Reset by Administrator',
            "<p>Your merchant password was reset by an administrator.</p><p>Please log in with your updated credentials and change your password in account settings.</p>",
            'security'
        );

        $ip = Security::clientIp();
        $adminEmail = (string) ($admin['email'] ?? 'admin@blockpayne.com');
        BruteForceProtection::logEvent(
            $ip,
            $adminEmail,
            'admin_alert',
            "admin_merchant_password_reset: Super Admin {$adminEmail} reset password for merchant {$target['email']} (ID: {$targetId})",
            null,
            true,
            0
        );

        return [
            'ok'           => true,
            'message'      => "Password for merchant {$target['name']} ({$target['email']}) has been reset.",
            'new_password' => $newPassword,
        ];
    }

    /**
     * Super Admin securely logs into a merchant account with an audit trail and safe return pathway.
     *
     * @param array<string, mixed> $admin
     * @return array<string, mixed>
     */
    public function loginAsMerchant(array $admin, int $merchantId): array
    {
        $this->assertAdmin($admin);

        if ($merchantId <= 0 || $merchantId === (int) $admin['id']) {
            return ['ok' => false, 'error' => 'Invalid merchant account selected.'];
        }

        $pdo = Database::connection();
        $targetStmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND role != 'admin' LIMIT 1");
        $targetStmt->execute([$merchantId]);
        $target = $targetStmt->fetch();
        if (!is_array($target)) {
            return ['ok' => false, 'error' => 'Merchant account not found.'];
        }

        Security::startSession();
        $_SESSION['bp_impersonator_admin_id'] = (int) $admin['id'];
        $_SESSION['bp_user_id'] = (int) $target['id'];
        unset($_SESSION['bp_active_sub_id']);

        $ip = Security::clientIp();
        $adminEmail = (string) ($admin['email'] ?? 'admin@blockpayne.com');
        BruteForceProtection::logEvent(
            $ip,
            $adminEmail,
            'admin_alert',
            "admin_login_as_merchant: Super Admin {$adminEmail} securely logged into merchant account {$target['email']} (ID: {$merchantId})",
            null,
            true,
            0
        );

        return [
            'ok'       => true,
            'message'  => "Securely logged into merchant account for {$target['name']}.",
            'redirect' => bp_url('dashboard'),
        ];
    }

    /**
     * Save Platform Branding, Gateway Fee, Payhub, BlockBee & Master Crypto Deposit Settings.
     *
     * @param array<string, mixed> $admin
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function savePlatformSettings(array $admin, array $input): array
    {
        $this->assertAdmin($admin);

        $allowedKeys = [
            'site_title', 'site_tagline', 'brand_color', 'custom_logo_url', 'custom_domain', 'primary_domain',
            // Corporate Identity & Regulatory Transparency
            'company_name', 'company_rc_number', 'company_address', 'company_hotline',
            'company_support_email', 'company_compliance_email', 'company_vasp_statement',
            'status_page_enabled',
            'gateway_fee_percent', 'welcome_credit_usd', 'invoice_expiry_minutes',
            'exchange_rate_markup_percent',
            'usd_ngn_rate',
            'blockchain_provider', 'blockbee_api_key',
            'btc_rpc_or_api_url', 'ltc_api_url', 'eth_rpc_url', 'tron_api_url',
            'admin_btc_address', 'admin_ltc_address', 'admin_bch_address', 'admin_usdt_trc20_address', 'admin_eth_address',
            'payhub_enabled', 'payhub_base_url', 'payhub_public_key', 'payhub_secret_key',
            'mail_from_address', 'admin_alert_email', 'maintenance_mode', 'kyc_enabled',
            // SMTP Transactional Mailer Settings
            'smtp_host', 'smtp_port', 'smtp_user', 'smtp_pass', 'smtp_secure', 'smtp_from',
            // Processed provider rail: global new-invoice switch, account model and pilot list.
            'direct_new_invoices', 'nowpayments_new_invoices', 'provider_account_model',
            'provider_pilot_allowlist', 'custody_fee_percent', 'custody_fee_mode', 'usd_ngn_auto', 'usd_ngn_mode',
            // Prefund Deposit Limits & Fee Handling
            'min_prefund_deposit_usd', 'max_prefund_deposit_usd', 'payhub_fee_bearer',
            // Antivirus & Anti-Malware
            'antimalware_enabled', 'antimalware_scan_interval_hours', 'antimalware_auto_quarantine',
        ];

        $toSave = [];
        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $input)) {
                $value = trim((string) $input[$key]);
                if (in_array($key, ['payhub_secret_key', 'blockbee_api_key', 'payhub_base_url',
                    'btc_rpc_or_api_url', 'ltc_api_url', 'eth_rpc_url', 'tron_api_url', 'smtp_pass'], true) && $value === '') {
                    continue; // masked fields never overwrite stored credentials/endpoints with blanks
                }
                if (in_array($key, ['payhub_base_url', 'btc_rpc_or_api_url', 'ltc_api_url', 'eth_rpc_url', 'tron_api_url'], true)) {
                    $parts = parse_url($value);
                    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
                        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
                        || ($key === 'payhub_base_url' && isset($parts['query']))
                        || preg_match('/[\x00-\x20\x7f]/', $value)) {
                        return ['ok' => false, 'error' => 'Provider endpoints must be valid HTTPS URLs without userinfo or fragments.'];
                    }
                }
                if ($key === 'primary_domain') {
                    $val = trim($value);
                    if ($val !== '') {
                        $clean = preg_replace('#^https?://#i', '', $val);
                        $clean = strtolower(rtrim($clean, '/'));
                        if (!preg_match('/^[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?)+(:[0-9]{1,5})?$/i', $clean)) {
                            return ['ok' => false, 'error' => 'Primary domain must be a valid domain name (e.g. payhub.com.ng).'];
                        }
                        $value = $clean;
                    }
                }
                if ($key === 'min_prefund_deposit_usd') {
                    $val = (float) $value;
                    if ($val < 0.01) {
                        return ['ok' => false, 'error' => 'Minimum prefund deposit must be at least $0.01 USD.'];
                    }
                    $value = number_format($val, 2, '.', '');
                }
                if ($key === 'max_prefund_deposit_usd') {
                    $val = (float) $value;
                    $minVal = (float) ($input['min_prefund_deposit_usd'] ?? Settings::get('min_prefund_deposit_usd', '1.00'));
                    if ($val < $minVal) {
                        return ['ok' => false, 'error' => 'Maximum prefund deposit cannot be less than minimum deposit.'];
                    }
                    $value = number_format($val, 2, '.', '');
                }
                if ($key === 'payhub_fee_bearer' && !in_array($value, ['merchant', 'platform'], true)) {
                    $value = 'merchant';
                }
                $toSave[$key] = $value;
            }
        }
        if (array_key_exists('usd_ngn_rate', $input)) {
            $rawNgn = trim((string) $input['usd_ngn_rate']);
            if ($rawNgn === '' || $rawNgn === 'auto' || $rawNgn === '0') {
                $toSave['usd_ngn_rate'] = '';
                $toSave['usd_ngn_mode'] = 'auto';
            } else {
                $toSave['usd_ngn_rate'] = (string) (float) $rawNgn;
                $toSave['usd_ngn_mode'] = 'manual';
            }
        }
        if (isset($toSave['kyc_enabled'])) {
            $toSave['kyc_enabled'] = !empty($toSave['kyc_enabled']) ? '1' : '0';
        }
        foreach (['direct_new_invoices', 'nowpayments_new_invoices'] as $switchKey) {
            if (isset($toSave[$switchKey])) {
                $toSave[$switchKey] = !empty($toSave[$switchKey]) ? '1' : '0';
            }
        }
        if (isset($toSave['provider_account_model'])
            && !in_array($toSave['provider_account_model'], ['merchant_owned', 'operator_owned'], true)) {
            return ['ok' => false, 'error' => 'Choose merchant_owned or operator_owned as the provider account model.'];
        }
        if (isset($toSave['provider_pilot_allowlist'])) {
            $ids = [];
            foreach (preg_split('/[\s,]+/', $toSave['provider_pilot_allowlist']) ?: [] as $entry) {
                if ($entry === '') {
                    continue;
                }
                if (!ctype_digit($entry)) {
                    return ['ok' => false, 'error' => 'The pilot allowlist accepts numeric merchant IDs only.'];
                }
                $ids[(int) $entry] = true;
            }
            $toSave['provider_pilot_allowlist'] = implode(',', array_keys($ids));
        }
        if (isset($toSave['mail_from_address']) && !filter_var($toSave['mail_from_address'], FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Enter a valid sender email for security codes.'];
        }
        if (!empty($toSave['company_support_email']) && !filter_var($toSave['company_support_email'], FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Enter a valid company support email address.'];
        }
        if (!empty($toSave['company_compliance_email']) && !filter_var($toSave['company_compliance_email'], FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Enter a valid company compliance email address.'];
        }

        if (isset($toSave['site_title']) && $toSave['site_title'] === '') {
            return ['ok' => false, 'error' => 'Site Title cannot be empty.'];
        }
        if (isset($toSave['brand_color'])) {
            $toSave['brand_color'] = DynamicBrand::accentColor($toSave['brand_color']);
        }

        Settings::setMany($toSave);

        // Regenerate dynamic First-Letter SVG favicon whenever branding updates
        $svg = DynamicBrand::faviconSvg(Settings::get('site_title'), Settings::get('brand_color'));
        @file_put_contents(BP_STORAGE . '/cache/favicon.svg', $svg);

        return ['ok' => true, 'message' => 'Platform & gateway configuration saved.'];
    }
}
