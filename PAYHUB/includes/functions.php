<?php
// php-version/includes/functions.php
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool {
        return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with(string $haystack, string $needle): bool {
        if ($needle === '') {
            return true;
        }
        $len = strlen($needle);
        return strlen($haystack) >= $len && substr($haystack, -$len) === $needle;
    }
}
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}

require_once __DIR__ . "/crypto-vault.php";
require_once __DIR__ . "/totp.php";
require_once __DIR__ . "/antimalware.php";
require_once __DIR__ . "/security-firewall.php";
require_once __DIR__ . "/webhook-signing.php";
require_once __DIR__ . "/webhook-initial.php";
require_once __DIR__ . "/debug-log.php";
// Multi-provider aggregator — Phase 0-1 (shim, no breakage)
if (file_exists(__DIR__ . "/providers/ProviderRouter.php")) require_once __DIR__ . "/providers/ProviderRouter.php";
if (file_exists(__DIR__ . "/settlement-cron.php")) require_once __DIR__ . "/settlement-cron.php";

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
        || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    } else {
        session_set_cookie_params(0, '/; SameSite=Lax', '', $isHttps, true);
    }
    session_start();
}

// Security Headers
if (!headers_sent()) {
    $isCheckoutEmbed = (strpos($_SERVER['SCRIPT_NAME'] ?? '', 'checkout.php') !== false) && (isset($_GET['embed']) && $_GET['embed'] === '1');
    if (!$isCheckoutEmbed) {
        header("X-Frame-Options: SAMEORIGIN");
    }
    header("X-Content-Type-Options: nosniff");
    header("X-XSS-Protection: 1; mode=block");
    header("Referrer-Policy: strict-origin-when-cross-origin");
    header("Permissions-Policy: camera=(self), microphone=(), geolocation=()");
}

// Define base path and sanitize HTTP_HOST against Host-header injection
define('BASE_PATH', dirname(__DIR__) . '/');
$protocol = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')) ? "https" : "http";
$rawHost = trim((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
$host = preg_match('/^[A-Za-z0-9.-]+(?::\d{1,5})?$/', $rawHost) ? $rawHost : 'localhost';
$script_name = $_SERVER['SCRIPT_NAME'] ?? '/';
$base_dir = str_replace(basename($script_name), '', $script_name);
// Ensure we get the root of the php-version directory by stripping subfolders
$base_dir = preg_replace('#/(admin|merchant|api)/.*$#', '/', $base_dir);
// Remove double slashes and ensure trailing slash
$base_dir = preg_replace('#/+#', '/', $base_dir);
if (substr($base_dir, -1) !== '/') $base_dir .= '/';

define('BASE_URL', $protocol . "://" . $host . $base_dir);

if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/config.php';
}
require_once __DIR__ . '/db.php';

// Include Composer Autoloader for PHPMailer
if (file_exists(BASE_PATH . 'vendor/autoload.php')) {
    require_once BASE_PATH . 'vendor/autoload.php';
}

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// Lightweight auto-migration for critical table stability
function ensure_critical_tables(bool $forceHeal = false) {
    if (!isInstalled()) return;

    // Quick version check to avoid redundant DB calls on every request once verified
    $version = '1.3.4';
    if (!$forceHeal && getConfig('sys_db_version') === $version) return;

    try {
        $db = Database::connect();
        if ($db->inTransaction()) {
            return;
        }

        // Upgrade legacy COMPACT row-format tables to DYNAMIC first so 30+ utf8mb4 columns never hit InnoDB's 8126-byte limit
        try {
            $db->exec("ALTER TABLE `users` ROW_FORMAT=DYNAMIC");
        } catch (\Throwable $e) {
            // Non-fatal if users table does not exist yet or engine ignores ROW_FORMAT
        }

        $essential_tables = [
            'config' => "CREATE TABLE IF NOT EXISTS config (`key` VARCHAR(100) PRIMARY KEY, `value` TEXT, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB",
            'api_logs' => "CREATE TABLE IF NOT EXISTS api_logs (id INT AUTO_INCREMENT PRIMARY KEY, endpoint VARCHAR(255), method VARCHAR(10), payload TEXT, response TEXT, status_code INT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
            'users' => "CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(191) UNIQUE NOT NULL, password_hash VARCHAR(255) NOT NULL, business_name VARCHAR(255), role ENUM('admin', 'merchant') DEFAULT 'merchant', wallet_balance DECIMAL(15, 2) DEFAULT 0.00, is_kyc_verified TINYINT DEFAULT 0, is_suspended TINYINT DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB ROW_FORMAT=DYNAMIC",
            'virtual_accounts' => "CREATE TABLE IF NOT EXISTS virtual_accounts (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, bank_name VARCHAR(255), account_number VARCHAR(50), account_name VARCHAR(255), customer_email VARCHAR(191), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
            'transactions' => "CREATE TABLE IF NOT EXISTS transactions (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, reference VARCHAR(100) UNIQUE, amount DECIMAL(15,2), status VARCHAR(20) DEFAULT 'pending', customer_email VARCHAR(255), payment_method VARCHAR(50) DEFAULT 'card', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
            'ledger' => "CREATE TABLE IF NOT EXISTS ledger (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, amount DECIMAL(15, 2), type ENUM('credit', 'debit'), category VARCHAR(50), description TEXT, balance_after DECIMAL(15, 2), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
            'disputes' => "CREATE TABLE IF NOT EXISTS disputes (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, transaction_id INT, reason TEXT, status ENUM('open', 'won', 'lost') DEFAULT 'open', evidence_path VARCHAR(255), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
            'customers' => "CREATE TABLE IF NOT EXISTS customers (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, full_name VARCHAR(255), email VARCHAR(191), phone VARCHAR(50), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY `merchant_customer` (`user_id`, `email`)) ENGINE=InnoDB",
            'transaction_timeline' => "CREATE TABLE IF NOT EXISTS transaction_timeline (id INT AUTO_INCREMENT PRIMARY KEY, transaction_id INT, event_type VARCHAR(50), description TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
            'payouts' => "CREATE TABLE IF NOT EXISTS payouts (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, amount DECIMAL(15,2), status VARCHAR(20) DEFAULT 'pending', reference VARCHAR(100), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
            'subscriptions' => "CREATE TABLE IF NOT EXISTS subscriptions (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, customer_email VARCHAR(255), plan_name VARCHAR(100), amount DECIMAL(15,2), status VARCHAR(20), next_billing_date DATE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
            'tickets' => "CREATE TABLE IF NOT EXISTS tickets (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NULL, guest_email VARCHAR(255) NULL, is_registered TINYINT DEFAULT 1, subject VARCHAR(255), message TEXT, status VARCHAR(20) DEFAULT 'open', priority ENUM('low', 'medium', 'high', 'critical') DEFAULT 'medium', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
            'ticket_messages' => "CREATE TABLE IF NOT EXISTS ticket_messages (id INT AUTO_INCREMENT PRIMARY KEY, ticket_id INT, user_id INT NULL, message TEXT, is_admin TINYINT DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
            'blog_posts' => "CREATE TABLE IF NOT EXISTS blog_posts (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255), slug VARCHAR(191), content TEXT, excerpt TEXT, author_id INT DEFAULT NULL, author VARCHAR(100), featured_image VARCHAR(255), meta_title VARCHAR(255), meta_description TEXT, meta_keywords VARCHAR(255), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
            'webhook_logs' => "CREATE TABLE IF NOT EXISTS webhook_logs (id INT AUTO_INCREMENT PRIMARY KEY, transaction_id INT NOT NULL, status ENUM('success', 'failed') DEFAULT 'failed', attempt_count INT DEFAULT 0, last_attempt_at TIMESTAMP NULL, payload TEXT, response TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY idx_webhook_transaction (transaction_id)) ENGINE=InnoDB",
            'staff_roles' => "CREATE TABLE IF NOT EXISTS staff_roles (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, name VARCHAR(100), role VARCHAR(50), permissions TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
            'staff_users' => "CREATE TABLE IF NOT EXISTS staff_users (id INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(191) UNIQUE NOT NULL, full_name VARCHAR(255), password_hash VARCHAR(255) NOT NULL, role_id INT DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
            'otp_codes' => "CREATE TABLE IF NOT EXISTS otp_codes (id INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(191) NOT NULL, otp_code VARCHAR(6) NOT NULL, purpose VARCHAR(64) NOT NULL, expires_at DATETIME NOT NULL, used TINYINT DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_email_purpose (email, purpose)) ENGINE=InnoDB",
            'password_reset_tokens' => "CREATE TABLE IF NOT EXISTS password_reset_tokens (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, expires_at DATETIME NOT NULL, used TINYINT DEFAULT 0, ip_address VARCHAR(64) DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_user_expires (user_id, expires_at)) ENGINE=InnoDB",
            'security_audit_logs' => "CREATE TABLE IF NOT EXISTS security_audit_logs (id INT AUTO_INCREMENT PRIMARY KEY, actor_user_id INT DEFAULT NULL, event_type VARCHAR(64) NOT NULL, severity VARCHAR(16) DEFAULT 'info', ip_address VARCHAR(64) DEFAULT NULL, user_agent VARCHAR(255) DEFAULT NULL, details TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_event_created (event_type, created_at)) ENGINE=InnoDB",
            'security_rate_limits' => "CREATE TABLE IF NOT EXISTS security_rate_limits (id INT AUTO_INCREMENT PRIMARY KEY, scope VARCHAR(48) NOT NULL, identifier VARCHAR(128) NOT NULL, ip_address VARCHAR(64) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_scope_ident (scope, identifier, created_at), INDEX idx_scope_ip (scope, ip_address, created_at)) ENGINE=InnoDB",
            'security_blocks' => "CREATE TABLE IF NOT EXISTS security_blocks (id INT AUTO_INCREMENT PRIMARY KEY, block_type VARCHAR(16) NOT NULL, target_value VARCHAR(191) NOT NULL, reason VARCHAR(255) NOT NULL, threat_score INT DEFAULT 100, hit_count INT DEFAULT 1, sample_ips TEXT, device_hash VARCHAR(64) DEFAULT NULL, is_active TINYINT DEFAULT 1, expires_at DATETIME DEFAULT NULL, unblocked_by INT DEFAULT NULL, unblocked_at DATETIME DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX idx_active_type (is_active, block_type), INDEX idx_target (target_value)) ENGINE=InnoDB",
            'security_device_sightings' => "CREATE TABLE IF NOT EXISTS security_device_sightings (id BIGINT AUTO_INCREMENT PRIMARY KEY, device_hash VARCHAR(64) NOT NULL, ip_address VARCHAR(64) NOT NULL, subnet_pool VARCHAR(64) NOT NULL, user_id INT DEFAULT NULL, event_type VARCHAR(64) NOT NULL, risk_weight INT NOT NULL DEFAULT 10, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_dev_created (device_hash, created_at), INDEX idx_pool_created (subnet_pool, created_at), INDEX idx_ip_created (ip_address, created_at)) ENGINE=InnoDB",
            'security_ip_whitelist' => "CREATE TABLE IF NOT EXISTS security_ip_whitelist (id INT AUTO_INCREMENT PRIMARY KEY, target_type VARCHAR(16) NOT NULL DEFAULT 'ip', target_value VARCHAR(191) NOT NULL, label VARCHAR(191) DEFAULT NULL, is_active TINYINT NOT NULL DEFAULT 1, whitelisted_by INT DEFAULT NULL, revoked_reason VARCHAR(255) DEFAULT NULL, revoked_at DATETIME DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uniq_whitelist_target (target_type, target_value), INDEX idx_whitelist_active (is_active, target_type)) ENGINE=InnoDB",
            'security_blocked_domains' => "CREATE TABLE IF NOT EXISTS security_blocked_domains (id INT AUTO_INCREMENT PRIMARY KEY, domain VARCHAR(190) NOT NULL, reason VARCHAR(255) NOT NULL DEFAULT '', source VARCHAR(32) NOT NULL DEFAULT 'manual', blocked_by INT DEFAULT NULL, hit_count INT NOT NULL DEFAULT 0, is_active TINYINT NOT NULL DEFAULT 1, unblocked_by INT DEFAULT NULL, unblocked_at DATETIME DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uniq_blocked_domain (domain), INDEX idx_domain_active (is_active, domain)) ENGINE=InnoDB",
            'security_user_devices' => "CREATE TABLE IF NOT EXISTS security_user_devices (id BIGINT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, device_id VARCHAR(128) NOT NULL, hw_hash VARCHAR(128) NOT NULL DEFAULT '', ls_hash VARCHAR(128) NOT NULL DEFAULT '', token_hash VARCHAR(128) NOT NULL DEFAULT '', passive_hash VARCHAR(128) NOT NULL DEFAULT '', ip_address VARCHAR(64) NOT NULL DEFAULT '', user_agent VARCHAR(255) NOT NULL DEFAULT '', hit_count INT NOT NULL DEFAULT 1, first_seen_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, last_seen_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uniq_user_device (user_id, device_id), INDEX idx_user_devices_uid (user_id), INDEX idx_user_devices_hw (hw_hash), INDEX idx_user_devices_ip (ip_address)) ENGINE=InnoDB"
        ];
        foreach ($essential_tables as $tblName => $sql) {
            try {
                $db->exec($sql);
            } catch (\Throwable $tblErr) {
                error_log("[PayHub Schema] Table {$tblName} DDL warning: " . $tblErr->getMessage());
            }
        }

        // Ensure critical columns exist (zero TEXT DEFAULT clauses for MySQL 5.7 strict-mode compatibility)
        $cols = [
            'users' => [
                'public_key' => "VARCHAR(191)",
                'secret_key' => "VARCHAR(512)",
                'is_deleted' => "TINYINT DEFAULT 0",
                'deleted_at' => "TIMESTAMP NULL",
                'settlement_bank' => "VARCHAR(100)",
                'settlement_account_number' => "VARCHAR(50)",
                'settlement_account_name' => "VARCHAR(255)",
                'settlement_bank_code' => "VARCHAR(10)",
                'parent_id' => "INT DEFAULT NULL",
                'fee_percentage' => "DECIMAL(5, 2) DEFAULT NULL",
                'fee_flat' => "DECIMAL(15, 2) DEFAULT NULL",
                'is_suspended' => "TINYINT DEFAULT 0",
                'registration_number' => "VARCHAR(100)",
                'bn_number' => "VARCHAR(100)",
                'tin' => "VARCHAR(100)",
                'business_type' => "VARCHAR(50)",
                'id_card_path' => "VARCHAR(255)",
                'utility_bill_path' => "VARCHAR(255)",
                'liveliness_path' => "VARCHAR(255)",
                'cac_cert_path' => "VARCHAR(255)",
                'cac_form_path' => "VARCHAR(255)",
                'memart_path' => "VARCHAR(255)",
                'bn_cert_path' => "VARCHAR(255)",
                'bn_form_path' => "VARCHAR(255)",
                'ngo_form_path' => "VARCHAR(255)",
                'ngo_constitution_path' => "VARCHAR(255)",
                'gov_auth_letter_path' => "VARCHAR(255)",
                'gov_gazette_path' => "VARCHAR(255)",
                'business_address_proof_path' => "VARCHAR(255)",
                'is_test_mode' => "TINYINT DEFAULT 1",
                'webhook_url' => "VARCHAR(255)",
                'has_payout_consent' => "TINYINT DEFAULT 0",
                'payout_consent_date' => "TIMESTAMP NULL",
                'payout_method' => "VARCHAR(20) DEFAULT 'manual'",
                'payout_method_status' => "VARCHAR(20) DEFAULT 'active'",
                'pending_payout_method' => "VARCHAR(20) DEFAULT NULL",
                'kyc_notes' => "TEXT",
                'country' => "VARCHAR(100) DEFAULT 'Nigeria'",
                'id_type' => "VARCHAR(100)",
                'id_expiry_date' => "DATE",
                'bvn' => "VARCHAR(20)",
                'residential_address' => "TEXT",
                'rc_number' => "VARCHAR(100)",
                'two_factor_secret' => "VARCHAR(255)",
                'two_factor_enabled' => "TINYINT DEFAULT 0",
                'security_pin' => "VARCHAR(255)",
                'phone_number' => "VARCHAR(50)",
                'settlement_currency' => "VARCHAR(10) DEFAULT 'NGN'",
                'require_payout_review' => "TINYINT DEFAULT 1",
                'api_access_enabled' => "TINYINT DEFAULT 1",
                'payout_api_enabled' => "TINYINT DEFAULT 0",
                'email_otp_2fa_enabled' => "TINYINT DEFAULT 0",
                'force_security_setup' => "TINYINT DEFAULT 0",
                'api_key_rotated_at' => "DATETIME DEFAULT NULL",
                'api_allowed_ips' => "TEXT",
                'secret_key_hash' => "CHAR(64) DEFAULT NULL",
                'test_secret_key_hash' => "CHAR(64) DEFAULT NULL",
                'test_public_key' => "VARCHAR(191)",
                'test_secret_key' => "VARCHAR(512)",
                'registration_ip' => "VARCHAR(64) DEFAULT NULL",
                'last_login_ip' => "VARCHAR(64) DEFAULT NULL",
                'last_device_hash' => "VARCHAR(128) DEFAULT NULL"
            ],
            'transactions' => [
                'customer_email' => "VARCHAR(255)",
                'customer_name' => "VARCHAR(255)",
                'payment_method' => "VARCHAR(50) DEFAULT 'card'",
                'is_test' => "TINYINT DEFAULT 0",
                'fee_amount' => "DECIMAL(15, 2) DEFAULT 0.00",
                'settled_amount' => "DECIMAL(15, 2) DEFAULT 0.00",
                'currency' => "VARCHAR(10) DEFAULT 'NGN'",
                'gateway_reference' => "VARCHAR(100)",
                'invoice_id' => "INT DEFAULT NULL",
                'metadata' => "TEXT"
            ],
            'invoices' => [
                'reference' => "VARCHAR(100)",
                'customer_name' => "VARCHAR(255)",
                'description' => "TEXT",
                'status' => "ENUM('pending', 'paid', 'cancelled') DEFAULT 'pending'",
                'is_test_mode' => "TINYINT DEFAULT 0"
            ],
            'virtual_accounts' => [
                'customer_email' => "VARCHAR(255)",
                'account_name' => "VARCHAR(255)",
                'metadata' => "TEXT"
            ],
            'payouts' => [
                'status_details' => "TEXT",
                'gateway_reference' => "VARCHAR(100)",
                'fee_amount' => "DECIMAL(15, 2) DEFAULT 0.00",
                'net_amount' => "DECIMAL(15, 2) DEFAULT 0.00",
                'bank_name' => "VARCHAR(255) DEFAULT NULL",
                'account_number' => "VARCHAR(50) DEFAULT NULL",
                'request_date' => "TIMESTAMP DEFAULT CURRENT_TIMESTAMP"
            ]
        ];
        foreach ($cols as $table => $columns) {
            $existingMap = [];
            try {
                $colStmt = $db->query("SHOW COLUMNS FROM `$table`");
                if ($colStmt) {
                    foreach ($colStmt->fetchAll(PDO::FETCH_COLUMN, 0) as $existingCol) {
                        $existingMap[strtolower((string)$existingCol)] = true;
                    }
                    $colStmt->closeCursor();
                }
            } catch (\Throwable $e) {
                continue;
            }

            foreach ($columns as $col => $def) {
                if (!isset($existingMap[strtolower($col)])) {
                    try {
                        $db->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
                        $existingMap[strtolower($col)] = true;
                    } catch (\Throwable $addErr) {
                        error_log("[PayHub Schema] ALTER TABLE {$table} ADD {$col} warning: " . $addErr->getMessage());
                    }
                }
            }
        }

        // Legacy payout tables used a status enum that rejected the statuses used by the
        // payout worker. Widen it once so scheduler updates cannot fail on older installs.
        try {
            $payoutStatus = $db->query("SHOW COLUMNS FROM `payouts` LIKE 'status'")->fetch();
            $payoutStatusType = strtolower((string)($payoutStatus['Type'] ?? ''));
            if (strpos($payoutStatusType, 'enum(') !== false
                && (strpos($payoutStatusType, 'processed') === false || strpos($payoutStatusType, 'declined') === false)) {
                $db->exec("ALTER TABLE `payouts` MODIFY COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'pending'");
            }
        } catch (\Throwable $e) {
            error_log('[PayHub] Payout status schema migration failed: ' . $e->getMessage());
        }

        // Legacy support installs disagree on whether an in-progress ticket is `pending`
        // or `processing`. Keep both values writable across upgrades.
        try {
            $ticketStatus = $db->query("SHOW COLUMNS FROM `tickets` LIKE 'status'")->fetch();
            $ticketStatusType = strtolower((string)($ticketStatus['Type'] ?? ''));
            if (strpos($ticketStatusType, 'enum(') !== false
                && (strpos($ticketStatusType, 'pending') === false || strpos($ticketStatusType, 'processing') === false)) {
                $db->exec("ALTER TABLE `tickets` MODIFY COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'open'");
            }
        } catch (\Throwable $e) {
            error_log('[PayHub] Ticket status schema migration failed: ' . $e->getMessage());
        }

        // Widen otp_codes.purpose from ENUM('registration','login') to VARCHAR(64)
        // so scoped verification purposes such as manual payout approval OTPs can be stored.
        try {
            $otpPurpose = $db->query("SHOW COLUMNS FROM `otp_codes` LIKE 'purpose'")->fetch();
            $otpPurposeType = strtolower((string)($otpPurpose['Type'] ?? ''));
            if (strpos($otpPurposeType, 'enum(') !== false) {
                $db->exec("ALTER TABLE `otp_codes` MODIFY COLUMN `purpose` VARCHAR(64) NOT NULL");
            }
        } catch (\Throwable $e) {
            error_log('[PayHub] OTP purpose schema migration failed: ' . $e->getMessage());
        }

        // Ensure support system columns and fix foreign key constraints
        // 1. Identify and Drop foreign keys on ticket_messages that point to users
        try {
            // Drop ALL foreign keys on ticket_messages to be sure
            $fks = $db->query("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_NAME = 'ticket_messages' AND CONSTRAINT_TYPE = 'FOREIGN KEY' AND TABLE_SCHEMA = DATABASE()")->fetchAll();
            foreach ($fks as $fk) {
                $db->exec("ALTER TABLE ticket_messages DROP FOREIGN KEY " . $fk['CONSTRAINT_NAME']);
            }
        } catch (\Throwable $e) {
            error_log("FK Drop Error: " . $e->getMessage());
        }

        // 2. Ensure tickets and ticket_messages tables have correct schema
        try {
            // Aggressive schema fix
            $db->exec("ALTER TABLE tickets MODIFY user_id INT NULL");
            $db->exec("ALTER TABLE ticket_messages MODIFY user_id INT NULL");

            $colsToAdd = [
                'tickets' => [
                    'guest_email' => "VARCHAR(255) NULL AFTER user_id",
                    'is_registered' => "TINYINT DEFAULT 1 AFTER guest_email",
                    'priority' => "ENUM('low', 'medium', 'high', 'critical') DEFAULT 'medium' AFTER status"
                ],
                'ticket_messages' => [
                    'is_admin' => "TINYINT DEFAULT 0 AFTER message"
                ]
            ];

            foreach ($colsToAdd as $table => $columns) {
                foreach ($columns as $col => $def) {
                    try {
                        $cCheck = $db->query("SHOW COLUMNS FROM `$table` LIKE '$col'")->fetch();
                        if (!$cCheck) {
                            $db->exec("ALTER TABLE `$table` ADD `$col` $def");
                        }
                    } catch (\Throwable $e) {}
                }
            }
        } catch (\Throwable $e) {
            error_log("Support Schema Fix Error: " . $e->getMessage());
        }

        // Seed safe security defaults, widen secret_key columns for AES-256-GCM ciphertext, and encrypt secrets at rest
        try {
            $db->exec("ALTER TABLE users MODIFY COLUMN secret_key VARCHAR(512) NULL");
        } catch (\Throwable $e) {
            // If legacy UNIQUE index restricts utf8mb4 key width to 767 bytes, VARCHAR(191) still fits enc:v1: (~99 chars)
            try { $db->exec("ALTER TABLE users MODIFY COLUMN secret_key VARCHAR(191) NULL"); } catch (\Throwable $e2) {}
        }
        try {
            $db->exec("ALTER TABLE users MODIFY COLUMN test_secret_key VARCHAR(512) NULL");
        } catch (\Throwable $e) {
            try { $db->exec("ALTER TABLE users MODIFY COLUMN test_secret_key VARCHAR(191) NULL"); } catch (\Throwable $e2) {}
        }

        try {
            $db->exec("INSERT IGNORE INTO config (`key`, `value`) VALUES
                ('global_payout_review', '1'),
                ('merchant_api_enabled', '1'),
                ('payout_api_enabled', '0'),
                ('force_merchant_security_setup', '0'),
                ('allow_custom_api_payout_bank', '0'),
                ('max_single_payout_amount', '50000000')");

            // Encrypt platform gateway & SMTP secrets at rest using the permanent config.php-bound master key
            foreach (['paystack_secret_key', 'paystack_test_secret_key', 'paystack_public_key', 'paystack_test_public_key', 'smtp_pass', 'smtp_password',
                     'provider_monnify_api_key','provider_monnify_secret_key','provider_monnify_contract_code',
                     'provider_monnify_test_api_key','provider_monnify_test_secret_key','provider_monnify_test_contract_code',
                     'provider_monnify_source_account','provider_monnify_test_source_account',
                     'provider_flutterwave_live_secret','provider_flutterwave_test_secret','provider_flutterwave_webhook_hash',
                     'provider_squad_live_secret','provider_squad_test_secret',
                     'provider_paystack_live_secret','provider_paystack_test_secret',
                     'provider_grey_api_key','provider_cleva_api_key','provider_dojah_api_key'] as $secCfgKey) {
                $cfgRow = $db->prepare("SELECT `value` FROM config WHERE `key` = ? LIMIT 1");
                $cfgRow->execute([$secCfgKey]);
                $rawCfgVal = $cfgRow->fetchColumn();
                if (is_string($rawCfgVal) && $rawCfgVal !== '') {
                    $migratedVal = payhub_reencrypt_to_primary($rawCfgVal);
                    if ($migratedVal !== '' && $migratedVal !== $rawCfgVal) {
                        $db->prepare("UPDATE config SET `value` = ? WHERE `key` = ?")
                           ->execute([$migratedVal, $secCfgKey]);
                    }
                }
            }

            // Heal missing merchant API keys, populate SHA-256 blind indexes, and migrate merchant secret keys onto primary vault key
            // NEVER overwrite an existing secret_key_hash if an older volatile .vault.key ciphertext is unreadable (it self-heals on next API call)
            $mRows = $db->query("SELECT id, public_key, secret_key, test_public_key, test_secret_key, secret_key_hash, test_secret_key_hash FROM users WHERE role = 'merchant'")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($mRows as $mkRow) {
                $pk = !empty($mkRow['public_key']) ? (string)$mkRow['public_key'] : ('pk_live_' . bin2hex(random_bytes(16)));
                $tpk = !empty($mkRow['test_public_key']) ? (string)$mkRow['test_public_key'] : ('pk_test_' . bin2hex(random_bytes(16)));

                $existingRawSk = (string)($mkRow['secret_key'] ?? '');
                $existingSkHash = (string)($mkRow['secret_key_hash'] ?? '');
                $plainSk = $existingRawSk !== '' ? payhub_decrypt_secret($existingRawSk) : '';
                if ($plainSk !== '') {
                    $skHash = hash('sha256', $plainSk);
                    $encSk = payhub_reencrypt_to_primary($existingRawSk);
                } elseif ($existingRawSk === '' && $existingSkHash === '') {
                    $plainSk = 'sk_live_' . bin2hex(random_bytes(16));
                    $skHash = hash('sha256', $plainSk);
                    $encSk = payhub_encrypt_secret($plainSk);
                } else {
                    // Preserve existing secret_key + secret_key_hash intact for SHA-256 verification & automatic self-healing
                    $encSk = $existingRawSk;
                    $skHash = $existingSkHash;
                }

                $existingRawTsk = (string)($mkRow['test_secret_key'] ?? '');
                $existingTskHash = (string)($mkRow['test_secret_key_hash'] ?? '');
                $plainTsk = $existingRawTsk !== '' ? payhub_decrypt_secret($existingRawTsk) : '';
                if ($plainTsk !== '') {
                    $tskHash = hash('sha256', $plainTsk);
                    $encTsk = payhub_reencrypt_to_primary($existingRawTsk);
                } elseif ($existingRawTsk === '' && $existingTskHash === '') {
                    $plainTsk = 'sk_test_' . bin2hex(random_bytes(16));
                    $tskHash = hash('sha256', $plainTsk);
                    $encTsk = payhub_encrypt_secret($plainTsk);
                } else {
                    $encTsk = $existingRawTsk;
                    $tskHash = $existingTskHash;
                }

                if (
                    $pk !== (string)($mkRow['public_key'] ?? '')
                    || $tpk !== (string)($mkRow['test_public_key'] ?? '')
                    || $encSk !== $existingRawSk
                    || $encTsk !== $existingRawTsk
                    || $existingSkHash !== $skHash
                    || $existingTskHash !== $tskHash
                ) {
                    $db->prepare("UPDATE users SET public_key = ?, secret_key = ?, secret_key_hash = ?, test_public_key = ?, test_secret_key = ?, test_secret_key_hash = ? WHERE id = ?")
                       ->execute([$pk, $encSk, $skHash, $tpk, $encTsk, $tskHash, (int)$mkRow['id']]);
                }
            }
        } catch (\Throwable $e) {
            error_log("[PayHub] Security defaults migration warning: " . $e->getMessage());
        }

        // Auto-clear any false-positive IP/Device firewall blocks caused by authorized Admin configuration logs prior to v1.3.3
        try {
            $db->exec("UPDATE security_blocks SET is_active = 0, unblocked_at = CURRENT_TIMESTAMP WHERE is_active = 1 AND (
                reason LIKE 'Admin updated Paystack%'
                OR reason LIKE 'Admin set %'
                OR reason LIKE 'Admin forcibly rotated%'
                OR reason LIKE 'Updated config key:%'
                OR reason LIKE 'Admin permanently deleted%'
                OR reason LIKE 'Google Authenticator 2FA disabled%'
            )");
            $db->exec("DELETE FROM security_device_sightings WHERE event_type IN (
                'gateway_live_keys_updated',
                'gateway_test_keys_updated',
                'global_merchant_api_toggled',
                'payout_api_toggled',
                'force_merchant_security_toggled',
                'admin_rotated_merchant_keys',
                'admin_config_updated',
                'merchant_permanently_deleted',
                'admin_2fa_disabled'
            )");
        } catch (\Throwable $e) {
            error_log("[PayHub] False-positive block cleanup warning: " . $e->getMessage());
        }

        // Verify required columns are present before locking sys_db_version so partial migrations always self-heal
        $verifiedCols = [];
        try {
            $vStmt = $db->query("SHOW COLUMNS FROM `users`");
            if ($vStmt) {
                foreach ($vStmt->fetchAll(PDO::FETCH_COLUMN, 0) as $vc) {
                    $verifiedCols[strtolower((string)$vc)] = true;
                }
                $vStmt->closeCursor();
            }
        } catch (\Throwable $e) {}

        $requiredUserCols = ['is_deleted', 'payout_method_status', 'api_access_enabled', 'payout_api_enabled', 'email_otp_2fa_enabled', 'force_security_setup', 'secret_key_hash', 'test_secret_key_hash'];
        $allVerified = true;
        foreach ($requiredUserCols as $reqCol) {
            if (!isset($verifiedCols[$reqCol])) {
                $allVerified = false;
                break;
            }
        }

        if ($allVerified) {
            $stmt = $db->prepare("INSERT INTO config (`key`, `value`) VALUES ('sys_db_version', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
            $stmt->execute([$version]);
        }

    } catch (\Throwable $e) {
        error_log("Critical Table Migration Error: " . $e->getMessage());
    }
}
ensure_critical_tables();

function isInstalled() {
    return file_exists(__DIR__ . '/config.php');
}

function establish_authenticated_session(array $user, array $extra = []): void {
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        @session_regenerate_id(true);
    }
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['role'] = (string)($user['role'] ?? 'merchant');
    $_SESSION['pwd_sig'] = substr(hash('sha256', (string)($user['password_hash'] ?? '')), 0, 24);
    $_SESSION['ua_sig'] = substr(hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 24);
    $_SESSION['last_activity'] = time();
    foreach ($extra as $k => $v) {
        $_SESSION[$k] = $v;
    }
    $GLOBALS['__payhub_auth_user_cache'] = null;

    if (empty($extra['admin_id']) && empty($_SESSION['admin_id']) && function_exists('payhub_record_user_device_activity')) {
        payhub_record_user_device_activity((int)$user['id']);
    }
}

function invalidate_current_session(): void {
    $_SESSION = [];
    $GLOBALS['__payhub_auth_user_cache'] = false;
}

function isLoggedIn() {
    if (!isset($_SESSION['user_id']) || (int)$_SESSION['user_id'] <= 0) {
        return false;
    }
    return getAuthUser() !== null;
}

function isAdmin() {
    $u = getAuthUser();
    return $u !== null && ($u['role'] ?? '') === 'admin';
}

function redirect($path) {
    header("Location: $path");
    exit;
}

/**
 * Validates a merchant-supplied `callback_url` (the API's `callback_url`, and the column the
 * checkout return reads).
 *
 * This value ends up as a **browser redirect target**, so it is an open-redirect risk by nature:
 * anything accepted here sends a payer to somebody else's site from ours, and it is the one place a
 * merchant can influence where a *third party's* browser goes. So only an absolute http/https URL
 * with a host is accepted. Everything else - a relative path, `javascript:`, `data:`, a
 * protocol-relative `//evil.example`, a URL with embedded credentials (`https://payhub.com.ng@evil.example`
 * reads as payhub but goes to evil.example), or anything holding control characters - is rejected by
 * returning ''.
 *
 * Returning '' is the contract: callers treat it as "no callback requested" and behave **exactly**
 * as they did before the parameter existed. A merchant that sends nothing must see no change.
 */
function safe_callback_url($url) {
    $url = trim((string) $url);
    $url = str_replace('&amp;', '&', $url);
    if ($url === '' || strlen($url) > 255) {
        return '';
    }
    // Control characters can smuggle a response/header split into a Location header.
    if (preg_match('/[\x00-\x20\x7f]/', $url)) {
        return '';
    }
    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
        return '';
    }
    if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
        return '';
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return '';
    }
    return $url;
}

/**
 * Appends query parameters to a URL, respecting an existing query string and any fragment.
 *
 * The result parameters have to reach the merchant, and a merchant's callback may already carry its
 * own query string (`.../return?order=17`) or a fragment. Appending with a blind `?` would corrupt
 * either.
 */
function append_query_params($url, array $params) {
    if (!$params) {
        return $url;
    }
    $parts = parse_url($url);
    if (!$parts || empty($parts['host'])) {
        return $url;
    }
    $query = $parts['query'] ?? '';
    $query = $query === '' ? http_build_query($params) : $query . '&' . http_build_query($params);

    $rebuilt = $parts['scheme'] . '://' . $parts['host']
        . (isset($parts['port']) ? ':' . $parts['port'] : '')
        . ($parts['path'] ?? '');
    if ($query !== '') {
        $rebuilt .= '?' . $query;
    }
    return $rebuilt . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
}

/**
 * Enforces mandatory compliance for merchant portal pages.
 * Redirects unverified/pending merchants to the compliance page.
 */
function requireCompliance() {
    if (!isLoggedIn()) {
        redirect(BASE_URL . 'login.php');
    }
    
    // Admins bypass compliance lockdown
    if (isAdmin()) {
        return;
    }
    
    $user = getAuthUser();
    if (!$user) {
        redirect(BASE_URL . 'login.php');
    }

    $current_page = basename($_SERVER['PHP_SELF'] ?? '');

    // Mandatory Security PIN + 2FA Setup Gate (takes precedence over everything when forced by Admin)
    if (merchant_security_setup_forced($user) && !has_completed_security_setup($user)) {
        if (!in_array($current_page, ['security.php', 'logout.php'], true)) {
            $_SESSION['security_setup_notice'] = 'Mandatory Security Upgrade: Configure your 4-digit Security PIN and Google Authenticator / Email OTP 2FA to unlock your account and API.';
            redirect(BASE_URL . 'merchant/security.php?setup_required=1');
        }
        return;
    }
    
    // If merchant is not approved (is_kyc_verified != 1)
    if ((int)$user['is_kyc_verified'] !== 1) {
        $allowed_pages = ['compliance.php', 'security.php', 'tickets.php', 'logout.php'];
        
        if (!in_array($current_page, $allowed_pages, true)) {
            $clientIp = getClientIp();
            $clientSubnet = function_exists('payhub_compute_subnet_pool') ? payhub_compute_subnet_pool($clientIp) : '';
            $probeKey = 'payhub_probe_count_' . (int)$user['id'];
            $probes = (int)($_SESSION[$probeKey] ?? 0) + 1;
            $_SESSION[$probeKey] = $probes;

            if ($probes >= 3) {
                // Place merchant on security watch list
                payhub_create_security_block('ip', $clientIp, "WATCHLIST: Merchant #{$user['id']} repeatedly probed protected pages ({$current_page}) while pending approval", 80, null, [$clientIp]);
                if ($clientSubnet !== '') {
                    payhub_create_security_block('cidr', $clientSubnet, "WATCHLIST: Subnet {$clientSubnet} for Merchant #{$user['id']} placed on watch list", 80, null, [$clientIp]);
                }
                log_security_event('merchant_watchlist', "Merchant #{$user['id']} ({$user['email']}) placed on security watch list after {$probes} unauthorized access attempts while pending approval.", 'critical', (int)$user['id']);

                http_response_code(403);
                echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Security Watch List - PayHub</title>'
                    . '<link rel="stylesheet" href="' . BASE_URL . 'assets/css/style.css">'
                    . '<script src="https://cdn.tailwindcss.com"></script></head>'
                    . '<body class="bg-slate-900 text-slate-100 min-h-screen flex items-center justify-center p-4">'
                    . '<div class="max-w-md w-full bg-slate-800 border border-red-500/40 rounded-2xl p-8 text-center shadow-2xl">'
                    . '<div class="text-5xl mb-4">🚨</div>'
                    . '<span class="inline-block px-3 py-1 bg-red-500/20 text-red-400 text-xs font-semibold rounded-full uppercase tracking-wider mb-3">Security Watch List</span>'
                    . '<h1 class="text-xl font-bold text-white mb-2">Access Disabled by Security Policy</h1>'
                    . '<p class="text-sm text-slate-300 leading-relaxed mb-4">Your merchant account, device, and network pool have been placed on the <strong>Security Watch List</strong> due to repeated unauthorized attempts to access internal platform pages while pending administrator approval.</p>'
                    . '<p class="text-xs text-slate-400 mb-6">All portal access has been disabled for your network pool. Please contact administration for compliance review.</p>'
                    . '<a href="' . BASE_URL . 'merchant/logout.php" class="inline-block px-5 py-2.5 bg-slate-700 hover:bg-slate-600 text-white text-sm font-medium rounded-xl transition">Sign Out Safely</a>'
                    . '</div></body></html>';
                exit;
            }

            $_SESSION['compliance_notice'] = "Your merchant account is pending admin approval. Repeated attempts to access protected pages will place your account, device, and network pool on the security watch list.";
            redirect(BASE_URL . 'merchant/compliance.php');
        }
    }
}


function formatCurrency($amount) {
    return '₦' . number_format($amount, 2);
}

function generateApiKey($prefix) {
    return $prefix . bin2hex(random_bytes(16));
}

function getAuthUser(bool $forceRefresh = false) {
    if (!isset($_SESSION['user_id']) || (int)$_SESSION['user_id'] <= 0) {
        return null;
    }
    $sessionUserId = (int)$_SESSION['user_id'];
    if (
        !$forceRefresh
        && array_key_exists('__payhub_auth_user_cache', $GLOBALS)
        && is_array($GLOBALS['__payhub_auth_user_cache'])
        && (int)($GLOBALS['__payhub_auth_user_cache']['id'] ?? 0) === $sessionUserId
    ) {
        return $GLOBALS['__payhub_auth_user_cache'];
    }
    try {
        $db = Database::connect();
        $stmt = $db->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$sessionUserId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            invalidate_current_session();
            return null;
        }
        if ((int)($user['is_deleted'] ?? 0) === 1 || (int)($user['is_suspended'] ?? 0) === 1) {
            invalidate_current_session();
            return null;
        }

        // Enforce session idle timeout (30 min for admin, 60 min for merchant)
        $maxIdle = (($user['role'] ?? '') === 'admin') ? 1800 : 3600;
        if (isset($_SESSION['last_activity']) && (time() - (int)$_SESSION['last_activity']) > $maxIdle) {
            invalidate_current_session();
            return null;
        }
        $_SESSION['last_activity'] = time();

        // Verify password-hash signature so password changes/resets instantly revoke stolen sessions
        $expectedPwdSig = substr(hash('sha256', (string)($user['password_hash'] ?? '')), 0, 24);
        $isImpersonating = isset($_SESSION['admin_id']) && (int)$_SESSION['admin_id'] > 0 && (int)$_SESSION['admin_id'] !== $sessionUserId;
        if (!$isImpersonating && isset($_SESSION['pwd_sig']) && is_string($_SESSION['pwd_sig'])) {
            if (!hash_equals($_SESSION['pwd_sig'], $expectedPwdSig)) {
                invalidate_current_session();
                return null;
            }
        } elseif (!$isImpersonating) {
            $_SESSION['pwd_sig'] = $expectedPwdSig;
        }

        // If impersonating, verify the underlying admin account is still active and has role='admin'
        if ($isImpersonating) {
            $admStmt = $db->prepare("SELECT id, role, is_deleted, is_suspended FROM users WHERE id = ? LIMIT 1");
            $admStmt->execute([(int)$_SESSION['admin_id']]);
            $adm = $admStmt->fetch(PDO::FETCH_ASSOC);
            if (!$adm || ($adm['role'] ?? '') !== 'admin' || (int)($adm['is_deleted'] ?? 0) === 1 || (int)($adm['is_suspended'] ?? 0) === 1) {
                invalidate_current_session();
                return null;
            }
        }

        $_SESSION['role'] = (string)($user['role'] ?? 'merchant');
        $GLOBALS['__payhub_auth_user_cache'] = $user;
        return $user;
    } catch (\Throwable $e) {
        return null;
    }
}

function sanitize($data) {
    if (is_array($data)) {
        return array_map('sanitize', $data);
    }
    return htmlspecialchars(strip_tags(trim((string)$data)), ENT_QUOTES, 'UTF-8');
}

/**
 * Sanitizes rich HTML content (blog posts & email campaigns) by stripping active script/embed tags,
 * inline event handlers (on*=), and dangerous URI schemes (javascript:, vbscript:, data:text/html).
 */
function sanitize_rich_html(string $html): string {
    if ($html === '') {
        return '';
    }
    // Strip active/executable containers including their inner content
    $clean = preg_replace('#<\s*(script|iframe|object|embed|applet|meta|link|style|form|base)\b[^>]*>.*?<\s*/\s*\1\s*>#is', '', $html) ?? $html;
    $clean = preg_replace('#<\s*/?\s*(script|iframe|object|embed|applet|meta|link|style|form|base|input|button|textarea|select)\b[^>]*>#is', '', $clean) ?? $clean;

    $allowedTags = '<p><br><b><strong><i><em><u><s><ul><ol><li><h1><h2><h3><h4><h5><h6><a><blockquote><code><pre><img><table><thead><tbody><tr><th><td><span><div><hr><figure><figcaption><sub><sup>';
    $clean = strip_tags($clean, $allowedTags);

    // Strip inline event handlers (onload=, onerror=, onclick=, etc.)
    $clean = preg_replace('/\s+on[a-z0-9_-]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean) ?? $clean;

    // Neutralize javascript:, vbscript:, and data:text/html URIs in href/src attributes
    $clean = preg_replace_callback(
        '/\b(href|src)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i',
        static function (array $m): string {
            $attr = $m[1];
            $rawVal = trim($m[2], "\"' \t\r\n");
            $decoded = html_entity_decode($rawVal, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $norm = preg_replace('/[\x00-\x20]+/', '', strtolower($decoded)) ?? '';
            if (
                strpos($norm, 'javascript:') === 0
                || strpos($norm, 'vbscript:') === 0
                || strpos($norm, 'data:text/html') === 0
                || strpos($norm, 'data:application/') === 0
            ) {
                return $attr . '="#"';
            }
            return $m[0];
        },
        $clean
    ) ?? $clean;

    return $clean;
}

/**
 * Returns the client IP address without trusting spoofable X-Forwarded-For headers from untrusted peers.
 */
function getClientIp() {
    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($remote !== '' && filter_var($remote, FILTER_VALIDATE_IP)) {
        $isPrivateOrLoopback = !filter_var(
            $remote,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );
        // Only inspect proxy headers when behind a local/private reverse proxy OR explicitly configured
        if ($isPrivateOrLoopback || (isInstalled() && getConfig('trust_proxy_headers', '0') === '1')) {
            foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'] as $key) {
                if (!empty($_SERVER[$key])) {
                    $candidate = trim(explode(',', (string)$_SERVER[$key])[0]);
                    if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                        return $candidate;
                    }
                }
            }
        }
        return $remote;
    }
    return '0.0.0.0';
}

/**
 * True when the email is a known test/disposable/burner address
 * (or fails a DNS MX/A lookup). Used to stop OTP spam via public forms.
 */
function is_burner_email($email) {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return true;
    }
    $domain = strtolower(substr($email, strrpos($email, '@') + 1));
    $burner = [
        'example.com', 'example.org', 'example.net', 'test.com', 'tests.com', 'test.test',
        'localhost', 'invalid', 'mailinator.com', 'guerrillamail.com', 'sharklasers.com',
        'guerrillamail.info', 'temp-mail.org', 'yopmail.com', 'throwawaymail.com',
        '10minutemail.com', 'getnada.com', 'dispostable.com', 'maildrop.cc', 'mytemp.email',
        'trashmail.com', 'spam4.me', 'fakeinbox.com', 'mailnesia.com', 'mintemail.com',
        'maileater.com', 'emailondeck.com', 'tempmail.com', 'jetable.org', 'tempinbox.com',
        'burnermail.io', '1secmail.com', 'tmail.io', 'mailto.plus', 'tempr.email',
        'fakemail.net', 'emailfake.com', 'mailcatch.com', 'buzzr.ga', 'gufum.com',
        'telegmail.com', 'pookmail.com', 'mailsac.com', 'spambox.us', 'spamgourmet.com',
        'meltmail.com', 'mailnull.com', '30minutemail.com', 'cuvox.de', 'einrot.com',
        'hu2.pl', 'zippymail.info', 'xww.ro', 'mintyhash.com',
    ];
    if (in_array($domain, $burner, true)) {
        return true;
    }
    // Cheap DNS sanity check (best-effort, skipped if unavailable).
    if (function_exists('checkdnsrr')) {
        try {
            if (!@checkdnsrr($domain, 'MX') && !@checkdnsrr($domain, 'A')) {
                return true;
            }
        } catch (\Throwable $e) {
            // Never block a legitimate user because a DNS lookup failed.
        }
    }
    return false;
}

/**
 * Lazy-create the email abuse guard table.
 */
function ensure_email_guard_table() {
    static $ready = false;
    if ($ready) return;
    try {
        $db = Database::connect();
        $driver = strtolower((string)$db->getAttribute(PDO::ATTR_DRIVER_NAME));
        if ($driver === 'sqlite') {
            $db->exec("CREATE TABLE IF NOT EXISTS email_guard_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL,
                ip TEXT NOT NULL,
                purpose TEXT NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )");
        } elseif (!$db->inTransaction()) {
            $db->exec("CREATE TABLE IF NOT EXISTS email_guard_log (
                id INT AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(255) NOT NULL,
                ip VARCHAR(45) NOT NULL,
                purpose VARCHAR(64) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_email_guard_email (email, purpose, created_at),
                INDEX idx_email_guard_ip (ip, purpose, created_at)
            ) ENGINE=InnoDB");
        }
        $ready = true;
    } catch (\Throwable $e) {
        // Non-fatal: fall back to allowing the request if the table can't be created.
    }
}

/**
 * Rate-limit guard for OTP/email sends. Returns true if the send is allowed.
 * Limits: 3 per email per hour, 6 per IP per hour (per purpose).
 */
function email_send_allowed($email, $purpose) {
    ensure_email_guard_table();
    try {
        $db  = Database::connect();
        $ip  = getClientIp();
        $key = strtolower(trim((string)$email));
        $cutoff = date('Y-m-d H:i:s', time() - 3600);
        $now = date('Y-m-d H:i:s');
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM email_guard_log
             WHERE email = ? AND purpose = ? AND created_at > ?"
        );
        $stmt->execute([$key, $purpose, $cutoff]);
        if ((int)$stmt->fetchColumn() >= 3) {
            return false;
        }
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM email_guard_log
             WHERE ip = ? AND purpose = ? AND created_at > ?"
        );
        $stmt->execute([$ip, $purpose, $cutoff]);
        if ((int)$stmt->fetchColumn() >= 6) {
            return false;
        }
        $stmt = $db->prepare("INSERT INTO email_guard_log (email, ip, purpose, created_at) VALUES (?, ?, ?, ?)");
        $stmt->execute([$key, $ip, $purpose, $now]);
        return true;
    } catch (\Throwable $e) {
        return true; // Never block legitimate signups because of a DB hiccup.
    }
}

/**
 * Log a suspected email-abuse / bot attempt to logs/email_abuse.log
 */
function log_email_abuse($email, $reason, $ip = null) {
    $ip = $ip ?: getClientIp();
    $log_dir = BASE_PATH . 'logs';
    if (!is_dir($log_dir)) {
        @mkdir($log_dir, 0755, true);
    }
    @file_put_contents(
        $log_dir . '/email_abuse.log',
        "[" . date('Y-m-d H:i:s') . "] {$reason} | email={$email} | ip={$ip}\n",
        FILE_APPEND | LOCK_EX
    );
}

/**
 * Robustly get input for API requests, merging GET, POST, and JSON body.
 */
function get_api_input() {
    $input = [];
    // 1. Get query params
    $input = array_merge($input, $_GET);
    // 2. Get POST params
    $input = array_merge($input, $_POST);
    // 3. Get JSON body
    $json = json_decode(file_get_contents('php://input'), true);
    if (is_array($json)) {
        $input = array_merge($input, $json);
    }
    return $input;
}

function csrf_token() {
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf_token($token) {
    return is_string($token)
        && $token !== ''
        && isset($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function payhub_is_secret_config_key(string $key): bool {
    $k = strtolower(trim($key));
    // Explicit aggregator secrets — keep in sync with admin/config.php stepupProtectedKeys
    $secrets = [
        'paystack_secret_key',
        'paystack_test_secret_key',
        'paystack_public_key',
        'paystack_test_public_key',
        'smtp_pass',
        'smtp_password',
        // Monnify
        'provider_monnify_api_key',
        'provider_monnify_secret_key',
        'provider_monnify_contract_code',
        'provider_monnify_test_api_key',
        'provider_monnify_test_secret_key',
        'provider_monnify_test_contract_code',
        'provider_monnify_source_account',
        'provider_monnify_test_source_account',
        // Flutterwave / Squad
        'provider_flutterwave_live_secret',
        'provider_flutterwave_test_secret',
        'provider_flutterwave_webhook_hash',
        'provider_squad_live_secret',
        'provider_squad_test_secret',
        'provider_paystack_live_secret',
        'provider_paystack_test_secret',
        // FX / Dojah
        'provider_grey_api_key',
        'provider_cleva_api_key',
        'provider_dojah_api_key',
        'provider_dojah_app_id',
        // Legacy aliases
        'flutterwave_live_secret',
        'flutterwave_test_secret',
        'squad_live_secret',
        'squad_test_secret',
    ];
    if (in_array($k, $secrets, true)) return true;
    // Pattern fallback: any key containing secret/password/pass/api_key/private_key/webhook_hash/contract_code/source_account
    // Exclude paystack public keys (publishable) — handled explicitly above as desired
    if (preg_match('/secret|password|passwd|private_key|webhook_hash|contract_code/i', $k)) return true;
    if (preg_match('/api_key/i', $k) && strpos($k, 'public') === false) return true;
    return false;
}

/**
 * Inspects whether a secret config key is empty, readable, or encrypted with an orphaned key.
 * Returns 'ok' | 'empty' | 'unreadable_ciphertext'.
 */
function payhub_secret_health_status(string $key): string {
    try {
        $db = Database::connect();
        $stmt = $db->prepare("SELECT `value` FROM config WHERE `key` = ? LIMIT 1");
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return 'empty';
        }
        $raw = trim((string)($row['value'] ?? ''));
        if ($raw === '') {
            return 'empty';
        }
        if (payhub_is_encrypted_secret($raw)) {
            return payhub_decrypt_secret($raw) !== '' ? 'ok' : 'unreadable_ciphertext';
        }
        return 'ok';
    } catch (\Throwable $e) {
        return 'empty';
    }
}

function getConfig($key, $default = '') {
    try {
        $db = Database::connect();
        $stmt = $db->prepare("SELECT `value` FROM config WHERE `key` = ?");
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        if (!$row) {
            return $default;
        }
        $val = (string)($row['value'] ?? '');
        if ($val !== '' && (payhub_is_secret_config_key((string)$key) || payhub_is_encrypted_secret($val))) {
            return payhub_decrypt_secret($val);
        }
        return $val;
    } catch (\Throwable $e) {
        return $default;
    }
}

function setConfig(string $key, ?string $value): bool {
    try {
        $db = Database::connect();
        $storeVal = (string)($value ?? '');
        // Trim secrets (keys & tokens must not have stray spaces/newlines from copy-paste)
        if (payhub_is_secret_config_key($key) || preg_match('/^(paystack_(?:test_)?(?:secret|public)_key)$/i', trim($key))) {
            $storeVal = trim($storeVal);
        } else {
            // Non-secrets: trim only surrounding whitespace, keep interior
            $storeVal = trim($storeVal);
        }
        if ($storeVal !== '' && payhub_is_secret_config_key($key)) {
            $storeVal = payhub_encrypt_secret($storeVal);
        }
        $stmt = $db->prepare("INSERT INTO config (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
        $ok = $stmt->execute([$key, $storeVal]);
        if ($ok) {
            // Clear per-request cache if used
            $GLOBALS['__payhub_config_cache'] = null;
            if (function_exists('payhub_config_cache_clear')) payhub_config_cache_clear($key);
        }
        return $ok;
    } catch (\Throwable $e) {
        error_log("setConfig error [{$key}]: " . $e->getMessage());
        return false;
    }
}

/**
 * Generates and stores encrypted + SHA-256 indexed live & test API keys for a merchant account.
 */
function rotate_merchant_api_keys_encrypted(int $merchantId, ?PDO $db = null): array {
    $db = $db ?? Database::connect();
    $pk = generateApiKey('pk_live_');
    $sk = generateApiKey('sk_live_');
    $tpk = generateApiKey('pk_test_');
    $tsk = generateApiKey('sk_test_');
    $encSk = payhub_encrypt_secret($sk);
    $encTsk = payhub_encrypt_secret($tsk);
    $skHash = hash('sha256', $sk);
    $tskHash = hash('sha256', $tsk);

    $stmt = $db->prepare("UPDATE users SET public_key = ?, secret_key = ?, secret_key_hash = ?, test_public_key = ?, test_secret_key = ?, test_secret_key_hash = ?, api_key_rotated_at = NOW() WHERE id = ? AND role = 'merchant'");
    $stmt->execute([$pk, $encSk, $skHash, $tpk, $encTsk, $tskHash, $merchantId]);

    return [
        'public_key' => $pk,
        'secret_key' => $sk,
        'test_public_key' => $tpk,
        'test_secret_key' => $tsk,
    ];
}

/** Store cron heartbeats in the database so the admin can verify execution. */
function payhub_ensure_cron_runs_table() {
    static $ready = false;
    if ($ready) return true;
    try {
        $db = Database::connect();
        $db->exec("CREATE TABLE IF NOT EXISTS cron_runs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            job_name VARCHAR(64) NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'running',
            summary TEXT NULL,
            started_at DATETIME NOT NULL,
            finished_at DATETIME NULL,
            INDEX idx_cron_job_started (job_name, started_at)
        ) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS cron_run_logs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            run_id BIGINT UNSIGNED NOT NULL,
            level VARCHAR(12) NOT NULL DEFAULT 'info',
            message TEXT NOT NULL,
            context TEXT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_cron_log_run_created (run_id, created_at),
            INDEX idx_cron_log_created (created_at)
        ) ENGINE=InnoDB");
        $ready = true;
        return true;
    } catch (\Throwable $e) {
        error_log('[PayHub cron] Could not initialize run tracking: ' . $e->getMessage());
        return false;
    }
}

function payhub_cron_start($jobName) {
    if (!payhub_ensure_cron_runs_table()) return 0;
    try {
        $db = Database::connect();
        $stmt = $db->prepare("INSERT INTO cron_runs (job_name, status, summary, started_at) VALUES (?, 'running', 'Job started', NOW())");
        $stmt->execute([$jobName]);
        $runId = (int)$db->lastInsertId();
        register_shutdown_function(function () use ($runId) {
            try {
                $error = error_get_last();
                $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
                $db = Database::connect();
                if ($error && in_array($error['type'], $fatalTypes, true)) {
                    $summary = substr((string)$error['message'] . ' in ' . (string)$error['file'] . ':' . (int)$error['line'], 0, 2000);
                    $stmt = $db->prepare("UPDATE cron_runs SET status = 'failed', summary = ?, finished_at = NOW() WHERE id = ? AND status = 'running'");
                    $stmt->execute([$summary, $runId]);
                    if ($stmt->rowCount() > 0) payhub_cron_log($runId, 'error', 'Fatal cron failure', ['details' => $summary]);
                } else {
                    $stmt = $db->prepare("UPDATE cron_runs SET status = 'failed', summary = 'Job exited without recording a result', finished_at = NOW() WHERE id = ? AND status = 'running'");
                    $stmt->execute([$runId]);
                    if ($stmt->rowCount() > 0) payhub_cron_log($runId, 'error', 'Job exited without recording a result');
                }
            } catch (\Throwable $e) {
                error_log('[PayHub cron] Could not close heartbeat: ' . $e->getMessage());
            }
        });
        payhub_cron_log($runId, 'info', 'Run started', ['job' => $jobName]);
        return $runId;
    } catch (\Throwable $e) {
        error_log('[PayHub cron] Could not start heartbeat for ' . $jobName . ': ' . $e->getMessage());
        return 0;
    }
}

function payhub_cron_log($runId, $level, $message, array $context = []) {
    if ((int)$runId <= 0 || !payhub_ensure_cron_runs_table()) return false;
    $level = in_array($level, ['info', 'warning', 'error'], true) ? $level : 'info';
    try {
        $stmt = Database::connect()->prepare("INSERT INTO cron_run_logs (run_id, level, message, context, created_at) VALUES (?, ?, ?, ?, NOW())");
        $contextJson = $context ? json_encode($context, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : null;
        return $stmt->execute([(int)$runId, $level, substr((string)$message, 0, 2000), $contextJson]);
    } catch (\Throwable $e) {
        error_log('[PayHub cron] Could not write run log #' . (int)$runId . ': ' . $e->getMessage());
        return false;
    }
}

function payhub_cron_finish($runId, $status, $summary) {
    if ((int)$runId <= 0) return false;
    $status = in_array($status, ['success', 'failed', 'skipped'], true) ? $status : 'failed';
    try {
        $stmt = Database::connect()->prepare("UPDATE cron_runs SET status = ?, summary = ?, finished_at = NOW() WHERE id = ?");
        $saved = $stmt->execute([$status, substr((string)$summary, 0, 2000), (int)$runId]);
        if ($saved) payhub_cron_log($runId, $status === 'failed' ? 'error' : ($status === 'skipped' ? 'warning' : 'info'), $summary);
        return $saved;
    } catch (\Throwable $e) {
        error_log('[PayHub cron] Could not finish heartbeat #' . (int)$runId . ': ' . $e->getMessage());
        return false;
    }
}

/* =============================================================================
 * ADMIN REPORTING LENS (live vs test)
 * =============================================================================
 * Transactions carry `is_test`, derived from the Paystack key the merchant used. Platform
 * reporting must never blend the two: a sandbox charge is not revenue, and counting it in
 * GTV (or in a success count) inflates the platform's own numbers with money that does not
 * exist.
 *
 * The admin works through a "lens" - live unless explicitly switched - held in the session
 * and flipped by the switcher in the topbar. Every admin aggregate and listing is scoped to
 * it, so switching to test shows that world on its own terms and switching back restores
 * live. This is reporting only: it never changes what a transaction IS. Enforcement of the
 * test/live boundary lives in the fulfilment paths.
 */

/** 'live', 'test' or 'all'. Defaults to 'all' so admin sees every settlement by default. */
function admin_reporting_mode() {
    $m = $_SESSION['admin_reporting_mode'] ?? 'all';
    return in_array($m, ['live','test','all'], true) ? $m : 'all';
}

/** 1 for test, 0 for live, null for all (no filter). */
function admin_reporting_is_test() {
    $mode = admin_reporting_mode();
    return $mode === 'test' ? 1 : ($mode === 'live' ? 0 : null);
}

/**
 * SQL fragment restricting a transaction query to the admin's current lens.
 * Pass a table alias for joined queries: admin_tx_lens_sql('t') -> " AND t.is_test = 0".
 * Returns empty string when lens is 'all' so cleared reports show live + test + legacy NULL rows.
 */
function admin_tx_lens_sql($alias = '') {
    $isTest = admin_reporting_is_test();
    if ($isTest === null) return '';
    $col = ($alias !== '') ? preg_replace('/[^A-Za-z0-9_]/', '', (string)$alias) . '.is_test' : 'is_test';
    if ($isTest === 0) {
        return ' AND (' . $col . ' = 0 OR ' . $col . ' IS NULL)';
    }
    return ' AND ' . $col . ' = ' . $isTest;
}

function get_stats($userId, $is_test = 0) {
    $db = Database::connect();
    $stmt = $db->prepare("
        SELECT 
            SUM(amount) as total_volume,
            COUNT(*) as transaction_count,
            (SELECT wallet_balance FROM users WHERE id = ?) as balance
        FROM transactions 
        WHERE user_id = ? AND status = 'success' AND is_test = ?
    ");
    $stmt->execute([$userId, $userId, $is_test]);
    $stats = $stmt->fetch();

    $stmt = $db->prepare("SELECT COUNT(*) as count FROM transactions WHERE user_id = ? AND is_test = ?");
    $stmt->execute([$userId, $is_test]);
    $total = $stmt->fetch();

    $stmt = $db->prepare("SELECT COUNT(*) as count FROM transactions WHERE user_id = ? AND status = 'success' AND is_test = ?");
    $stmt->execute([$userId, $is_test]);
    $success = $stmt->fetch();

    $successRate = $total['count'] > 0 ? number_format(($success['count'] / $total['count']) * 100, 1) : '100';

    return [
        'total_volume' => $stats['total_volume'] ?? 0,
        'transaction_count' => $stats['transaction_count'] ?? 0,
        'balance' => $stats['balance'] ?? 0,
        'success_rate' => $successRate . '%'
    ];
}

/**
 * Paystack Integration Helpers
 */
function paystack_call($endpoint, $method = 'GET', $data = [], $is_test = null) {
    if ($is_test === null) {
        /*
         * Infer the environment from the signed-in MERCHANT only.
         *
         * Every users row carries is_test_mode, and its schema default is 1 - so inferring
         * from an ADMIN row silently pointed platform-level calls (the settlement balance,
         * the bank list) at the sandbox account. That was invisible while this function
         * quietly substituted the live key on failure; once it began failing closed, the
         * admin dashboard's Settlement Pool started reading 0.00.
         *
         * A caller who is not a merchant is talking about the platform, and the platform
         * means the live account. Callers that care should still pass the mode explicitly.
         */
        $user = getAuthUser();
        $is_test = ($user && ($user['role'] ?? '') === 'merchant') ? ($user['is_test_mode'] == 1) : false;
    }
    $is_test = (bool)$is_test;

    /*
     * STRICT MODE SEPARATION. The key for the requested mode is used and nothing else.
     * This previously fell back to the live key when no test key was configured, which
     * let a sandbox operation act on the live Paystack account (and a live one be
     * verified against whatever key happened to be configured). Fail closed instead:
     * callers treat a failed call as "unverified", and every fulfilment path already
     * refuses to credit an unverified payment.
     */
    $cfgKeyName = $is_test ? 'paystack_test_secret_key' : 'paystack_secret_key';
    $secret_key = trim((string)getConfig($cfgKeyName));
    if ($secret_key === '') {
        $health = payhub_secret_health_status($cfgKeyName);
        if ($health === 'unreadable_ciphertext') {
            $msg = 'Paystack ' . ($is_test ? 'test' : 'live') . ' secret key needs to be re-saved in API Manager (vault key changed across deployment)';
        } else {
            $msg = 'Paystack ' . ($is_test ? 'test' : 'live') . ' secret key is not configured';
        }
        error_log('[PayHub] paystack_call refused: ' . $msg);
        return ['status' => false, 'message' => $msg, '_key_status' => $health];
    }

    $url = "https://api.paystack.co/" . ltrim((string)$endpoint, '/');
    $headers = [
        "Authorization: Bearer " . $secret_key,
        "Accept: application/json",
    ];
    if ($method !== 'GET') {
        $headers[] = "Content-Type: application/json";
    }

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_USERAGENT, 'PayHub-Gateway/1.3');
    if (defined('CURL_IPRESOLVE_V4')) {
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    }
    // Cron and request handlers must not wait forever on a stalled gateway connection.
    // A bounded timeout lets expiry reconciliation reach its final state even when
    // Paystack is unavailable; callers still treat timed-out lookups as unverified.
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    } elseif ($method === 'PUT' || $method === 'PATCH' || $method === 'DELETE') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if (!empty($data)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }
    }

    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_err = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        $errDetail = $curl_err !== '' ? ('Gateway connection error: ' . $curl_err) : 'CURL error';
        error_log('[PayHub] paystack_call transport failure [' . $endpoint . ']: ' . $errDetail);
        return ['status' => false, 'message' => $errDetail];
    }

    // Log the API call with sensitive gateway/token fields scrubbed
    try {
        $db = Database::connect();
        $scrubbedReq = $data;
        if (is_array($scrubbedReq)) {
            foreach (['otp', 'pin', 'secret_key', 'authorization', 'account_number'] as $sensField) {
                if (isset($scrubbedReq[$sensField]) && is_string($scrubbedReq[$sensField])) {
                    $scrubbedReq[$sensField] = '[REDACTED]';
                }
            }
        }
        $safeResp = preg_replace('/("authorization_code"\s*:\s*")[^"]+(")/i', '$1[REDACTED]$2', (string)$response);
        $safeResp = preg_replace('/(sk_(?:live|test)_[A-Za-z0-9]+)/', '[REDACTED_KEY]', (string)$safeResp);
        $stmt = $db->prepare("INSERT INTO api_logs (endpoint, method, payload, response, status_code) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$endpoint, $method, json_encode($scrubbedReq), $safeResp, (int)$http_code]);
    } catch (\Throwable $t) {}

    $result = json_decode($response, true);

    // Surface the HTTP status so callers can tell "gateway unreachable" (retry later) apart
    // from "this reference does not exist" (Paystack answers 404 transaction_not_found, which
    // for reconciliation means the charge was never created and can be safely expired).
    // Prefixed so it can never collide with a Paystack field.
    if (is_array($result)) {
        $result['_http_code'] = (int)$http_code;
    }

    return $result;
}

/**
 * Normalizes a metadata column or payload field (JSON string, double-encoded string, array, or empty) into an array.
 */
function normalize_metadata_array($raw): array {
    if (is_array($raw)) {
        return $raw;
    }
    if (!is_string($raw)) {
        return [];
    }
    $trimmed = trim($raw);
    if ($trimmed === '') {
        return [];
    }
    $decoded = json_decode($trimmed, true);
    if (is_string($decoded)) {
        $decoded = json_decode($decoded, true);
    }
    return is_array($decoded) ? $decoded : [];
}

/**
 * Ensures a customer has a virtual account and is registered locally.
 */
function ensure_virtual_account($userId, $email, $customerData = [], $is_test = null, $metadata = '') {
    $log = function($msg) {
        payhub_debug_log('va_debug', $msg);
    };

    try {
        $db = Database::connect();
        $stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $merchant = $stmt->fetch();
        if (!$merchant) {
            $log("ERROR: Merchant not found for userId: $userId");
            return ['status' => false, 'message' => 'Merchant not found'];
        }

        if ($is_test === null) {
            $is_test = ($merchant['is_test_mode'] == 1);
        }
        $log("VA request for merchant userId=$userId, email=$email, is_test=" . ($is_test ? 'YES' : 'NO'));

        $incomingMeta = normalize_metadata_array($metadata);
        $metadataJson = !empty($incomingMeta) ? json_encode($incomingMeta) : (is_string($metadata) ? $metadata : '');

        $stmt = $db->prepare("SELECT * FROM virtual_accounts WHERE user_id = ? AND customer_email = ?");
        $stmt->execute([$userId, $email]);
        $existing = $stmt->fetch();

        ensure_column('virtual_accounts', 'metadata', 'TEXT');

        if ($existing && !empty($existing['account_number']) && $existing['account_number'] !== '0000000000') {
            if (!empty($incomingMeta)) {
                $mergedMeta = array_merge(normalize_metadata_array($existing['metadata'] ?? null), $incomingMeta);
                $mergedJson = json_encode($mergedMeta);
                if ($mergedJson !== false && $mergedJson !== ($existing['metadata'] ?? '')) {
                    $db->prepare("UPDATE virtual_accounts SET metadata = ? WHERE id = ?")
                       ->execute([$mergedJson, $existing['id']]);
                    $existing['metadata'] = $mergedJson;
                    $log("Existing VA found: " . $existing['account_number'] . " | Refreshed metadata keys: " . implode(',', array_keys($mergedMeta)));
                } else {
                    $log("Existing VA found: " . $existing['account_number']);
                }
            } else {
                $log("Existing VA found: " . $existing['account_number']);
            }
            return ['status' => true, 'message' => 'Account exists', 'data' => $existing];
        }

        $fullName = trim((string)($customerData['full_name'] ?? ''));
        $phone = trim((string)($customerData['phone'] ?? ''));

        // Fall back to saved customer profile details if initialize omitted phone/name
        if ($phone === '' || $fullName === '') {
            try {
                $custStmt = $db->prepare("SELECT full_name, phone FROM customers WHERE user_id = ? AND email = ? LIMIT 1");
                $custStmt->execute([$userId, $email]);
                $custRow = $custStmt->fetch();
                if ($custRow) {
                    if ($phone === '' && !empty($custRow['phone'])) {
                        $phone = trim((string)$custRow['phone']);
                    }
                    if ($fullName === '' && !empty($custRow['full_name'])) {
                        $fullName = trim((string)$custRow['full_name']);
                    }
                }
            } catch (\Throwable $e) { /* non-fatal */ }
        }
        if ($fullName === '') {
            $fullName = 'Customer';
        }
        $log("Creating Paystack customer: name=$fullName, phone=$phone, email=$email");

        // Insert or update customer in local database so they show in Customer Directory
        if ($phone !== '') {
            $stmt = $db->prepare("INSERT INTO customers (user_id, full_name, email, phone) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), phone = VALUES(phone)");
            $stmt->execute([$userId, $fullName, $email, $phone]);
        } else {
            $stmt = $db->prepare("INSERT INTO customers (user_id, full_name, email, phone) VALUES (?, ?, ?, '') ON DUPLICATE KEY UPDATE full_name = VALUES(full_name)");
            $stmt->execute([$userId, $fullName, $email]);
        }

        // Paystack Customer logic
        $customerPayload = [
            'email' => $email,
            'first_name' => explode(' ', $fullName)[0],
            'last_name' => explode(' ', $fullName)[1] ?? 'Merchant',
            'metadata' => ['merchant_id' => $userId]
        ];
        if ($phone !== '') {
            $customerPayload['phone'] = $phone;
        }
        $paystackCustomer = paystack_call('customer', 'POST', $customerPayload, $is_test);

        $log("Paystack customer response: " . json_encode($paystackCustomer));

        if (!$paystackCustomer || !$paystackCustomer['status']) {
            $log("ERROR: Paystack Customer creation failed: " . ($paystackCustomer['message'] ?? 'Unknown'));
            return ['status' => false, 'message' => 'Paystack Customer Error: ' . ($paystackCustomer['message'] ?? 'Unknown error')];
        }
        $customerCode = $paystackCustomer['data']['customer_code'];
        $log("Customer code obtained: $customerCode");

        // Paystack Gotcha: If customer already existed on Paystack, calling POST customer returns the customer
        // but does NOT update their phone number if it was missing. We must explicitly update it.
        $paystackPhone = trim((string)($paystackCustomer['data']['phone'] ?? ''));
        if ($phone === '' && $paystackPhone !== '') {
            $phone = $paystackPhone;
            try {
                $db->prepare("UPDATE customers SET phone = ? WHERE user_id = ? AND email = ? AND (phone IS NULL OR phone = '')")
                   ->execute([$phone, $userId, $email]);
            } catch (\Throwable $e) { /* non-fatal */ }
        }
        if (empty($paystackPhone) && !empty($phone)) {
            $log("Customer phone is empty on Paystack. Updating customer profile for $customerCode with phone $phone");
            $updateRes = paystack_call('customer/' . $customerCode, 'PUT', [
                'phone' => $phone,
                'first_name' => explode(' ', $fullName)[0],
                'last_name' => explode(' ', $fullName)[1] ?? 'Merchant'
            ], $is_test);
            $log("Paystack customer update response: " . json_encode($updateRes));
        }

        if ($phone === '') {
            $log("SKIP DVA: Customer phone number is required to assign a dedicated virtual account for $email");
            return ['status' => false, 'message' => 'Customer phone number is required to generate a virtual account'];
        }

        $log("Requesting dedicated virtual account for customer: $customerCode");
        
        // Fetch available providers first to solve the "Please choose a provider" error
        $preferred_bank = null;
        $providersRes = paystack_call('dedicated_account/available_providers', 'GET', [], $is_test);
        $log("Available providers response: " . json_encode($providersRes));
        if ($providersRes && $providersRes['status'] && !empty($providersRes['data'])) {
            $preferred_bank = $providersRes['data'][0]['provider_slug'] ?? null;
            $log("Selected preferred bank provider: " . $preferred_bank);
        }

        $dvaParams = ['customer' => $customerCode];
        if ($preferred_bank) {
            $dvaParams['preferred_bank'] = $preferred_bank;
        }

        $dvaRes = paystack_call('dedicated_account', 'POST', $dvaParams, $is_test);
        $log("Paystack DVA response: " . json_encode($dvaRes));

        if ($dvaRes && $dvaRes['status']) {
            $acc = $dvaRes['data'];
            $bank = $acc['bank']['name'] ?? 'Virtual Bank';
            $number = $acc['account_number'] ?? '';
            $accName = $acc['account_name'] ?? $merchant['business_name'];

            if (!empty($number)) {
                $stmt = $db->prepare("INSERT INTO virtual_accounts (user_id, bank_name, account_number, account_name, customer_email, metadata) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE bank_name = VALUES(bank_name), account_number = VALUES(account_number), account_name = VALUES(account_name), metadata = VALUES(metadata)");
                $stmt->execute([$userId, $bank, $number, $accName, $email, $metadataJson]);
                $log("SUCCESS: VA created - Bank=$bank, Number=$number, Name=$accName");
                return ['status' => true, 'message' => 'VA generated', 'data' => ['account_number' => $number, 'bank_name' => $bank, 'account_name' => $accName, 'customer_email' => $email, 'metadata' => $metadataJson]];
            }
            $log("ERROR: DVA response was successful but account_number is empty");
        } else {
            $log("ERROR: DVA creation failed. Response: " . json_encode($dvaRes));
        }
        return ['status' => false, 'message' => 'Failed to generate VA: ' . ($dvaRes['message'] ?? 'Unknown error')];
    } catch (\Throwable $e) {
        if (isset($log)) $log("EXCEPTION: " . $e->getMessage());
        return ['status' => false, 'message' => $e->getMessage()];
    }
}

function log_transaction_event($transactionId, $type, $desc) {
    try {
        $db = Database::connect();
        $stmt = $db->prepare("INSERT INTO transaction_timeline (transaction_id, event_type, description) VALUES (?, ?, ?)");
        return $stmt->execute([$transactionId, $type, $desc]);
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * Processes a payout via Paystack Transfer API.
 * Can use merchant's default settlement details OR custom provided bank details for customer withdrawals.
 */
/**
 * Provider-agnostic payout wrapper — Phase 1 (router)
 * Keeps old paystack_payout() as shim for backward compat; new callers use gateway_payout()
 */
function gateway_payout($userId, $amount, $reason = "Merchant Payout", $customBank = []) {
    // Ensure schema exists
    if (function_exists('ensure_provider_schema')) ensure_provider_schema();
    // Try router
    if (function_exists('gateway_initiate_payout') || file_exists(__DIR__ . '/providers/ProviderRouter.php')) {
        if (!function_exists('gateway_initiate_payout') && file_exists(__DIR__ . '/providers/ProviderRouter.php')) require_once __DIR__ . '/providers/ProviderRouter.php';
        // Determine is_test from merchant
        $db = Database::connect();
        $stmt = $db->prepare("SELECT is_test_mode FROM users WHERE id=?");
        $stmt->execute([$userId]);
        $u = $stmt->fetch();
        $isTest = $u ? ($u['is_test_mode']==1) : false;

        $provider = ProviderFactory::makeActive();
        // Normalize bank details for provider's initiatePayout
        $bankDetails = [
            'bank_code' => $customBank['bank_code'] ?? '',
            'account_number' => $customBank['account_number'] ?? '',
            'name' => $customBank['account_name'] ?? $customBank['bank_name'] ?? '',
            'bank_name' => $customBank['bank_name'] ?? '',
        ];
        // Monnify/Flutterwave need name; fallback
        if (empty($bankDetails['name'])) $bankDetails['name'] = $customBank['bank_name'] ?? $reason;

        // Step 1: recipient (Paystack only, others noop)
        $recip = $provider->createTransferRecipient($bankDetails, $isTest);
        if (empty($recip['status'])) {
            return ['status'=>false,'message'=>$recip['message']??'recipient failed','_stage'=>'recipient','_http_code'=>$recip['_http_code']??0];
        }
        $params = [
            'amount' => $amount,
            'bank_code' => $customBank['bank_code'] ?? '',
            'account_number' => $customBank['account_number'] ?? '',
            'name' => $bankDetails['name'],
            'reference' => 'PHO_'.bin2hex(random_bytes(6)),
            'narration' => $reason,
            'recipient_code' => $recip['recipient_code'] ?? '',
        ];
        // Also pass original customBank for providers that need bank_name
        $params['bank_name'] = $customBank['bank_name'] ?? '';
        return $provider->initiatePayout($params, $isTest);
    }
    // Fallback to old paystack path
    return paystack_payout_legacy($userId, $amount, $reason, $customBank);
}

if (!function_exists('gateway_get_balance')) {
function gateway_get_balance(bool $isTest=false): array {
    if (function_exists('ensure_provider_schema')) ensure_provider_schema();
    try {
        if (file_exists(__DIR__ . '/providers/ProviderFactory.php')) require_once __DIR__ . '/providers/ProviderFactory.php';
        if (class_exists('ProviderFactory')) {
            $provider = ProviderFactory::makeActive();
            $res = $provider->getBalance($isTest);
            // Normalize: provider returns either ['data'=>['balance'=>kobo]] (legacy) or ['balance'=>naira,'currency'=>NGN]
            if (!empty($res['status'])) {
                // If provider already returned data.balance in kobo, keep it; otherwise normalize top-level balance to data
                if (isset($res['data']) && is_array($res['data']) && isset($res['data']['balance'])) {
                    // Paystack legacy already has kobo in data.balance — return as-is
                    return $res;
                }
                if (isset($res['balance'])) {
                    $balNaira = (float)($res['balance'] ?? 0);
                    $cur = strtoupper((string)($res['currency'] ?? 'NGN'));
                    // Dashboard expects data.balance in kobo (divide by 100 later), so convert naira -> kobo
                    $res['data'] = ['balance' => (int)round($balNaira * 100), 'currency' => $cur];
                    // Keep top-level for backwards compat but dashboard reads data
                    return $res;
                }
                // data array without balance key but status ok — pass through
                if (isset($res['data']) && is_array($res['data'])) return $res;
            }
            return $res;
        }
    } catch (Throwable $e) { error_log('[PayHub] gateway_get_balance via provider failed: '.$e->getMessage()); }
    return paystack_call('balance', 'GET', [], $isTest);
}
}

function paystack_payout($userId, $amount, $reason = "Merchant Payout", $customBank = []) {
    // Legacy shim — keep backward compat, delegates to gateway_payout (active_provider-aware)
    return gateway_payout($userId, $amount, $reason, $customBank);
}

function paystack_payout_legacy($userId, $amount, $reason = "Merchant Payout", $customBank = []) {
    $db = Database::connect();
    $stmt = $db->prepare("SELECT settlement_bank, settlement_bank_code, settlement_account_number, settlement_account_name, is_test_mode FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $u = $stmt->fetch();

    if (!$u) return ['status' => false, 'message' => 'Merchant not found'];

    $is_test = ($u['is_test_mode'] == 1);

    // Determine target account details
    $targetBankCode = $customBank['bank_code'] ?? $u['settlement_bank_code'];
    $targetAccountNumber = $customBank['account_number'] ?? $u['settlement_account_number'];
    $targetAccountName = $customBank['account_name'] ?? ($customBank['bank_name'] ?? ($u['settlement_account_name'] ?: $reason));

    if (empty($targetBankCode) || empty($targetAccountNumber)) {
        return ['status' => false, 'message' => 'Target bank details incomplete'];
    }

    // 1. Create Transfer Recipient
    $recipient = paystack_call('transferrecipient', 'POST', [
        'type' => 'nuban',
        'name' => $targetAccountName,
        'account_number' => $targetAccountNumber,
        'bank_code' => $targetBankCode,
        'currency' => 'NGN'
    ], $is_test);

    if (!$recipient || empty($recipient['status']) || empty($recipient['data']['recipient_code'])) {
        return [
            'status' => false,
            'message' => 'Failed to create recipient: ' . ($recipient['message'] ?? 'Unknown error'),
            '_stage' => 'recipient',
            '_http_code' => (int)($recipient['_http_code'] ?? 0),
        ];
    }

    $recipient_code = $recipient['data']['recipient_code'];

    // 2. Initiate Transfer
    $transfer = paystack_call('transfer', 'POST', [
        'source' => 'balance',
        'amount' => (int)($amount * 100),
        'recipient' => $recipient_code,
        'reason' => $reason
    ], $is_test);

    // Detailed Logging
    payhub_debug_log('payout_debug', "Payout for user $userId status=" . (!empty($transfer['status']) ? 'ok' : 'failed'));

    return $transfer;
}

/**
 * Calculates the payout fee based on tiered structure and stamp duty rules.
 */
function calculate_payout_fee($amount) {
    // 1. Determine the Base Transfer Fee
    $tier1_max = (float)getConfig('payout_tier1_max', '5000');
    $tier1_fee = (float)getConfig('payout_tier1_fee', '10');

    $tier2_max = (float)getConfig('payout_tier2_max', '50000');
    $tier2_fee = (float)getConfig('payout_tier2_fee', '25');

    $tier3_fee = (float)getConfig('payout_tier3_fee', '50');

    if ($amount <= $tier1_max) {
        $transferFee = $tier1_fee;
    } elseif ($amount <= $tier2_max) {
        $transferFee = $tier2_fee;
    } else {
        $transferFee = $tier3_fee;
    }

    // 2. Add Government Stamp Duty (Tax Act 2025)
    $stamp_threshold = (float)getConfig('stamp_duty_threshold', '10000');
    $stamp_fee = (float)getConfig('stamp_duty_fee', '50');
    $stampDuty = ($amount >= $stamp_threshold) ? $stamp_fee : 0;

    // 3. PayHub payout margin: existing flat key remains supported, with an optional percentage.
    $payhubMargin = max(0, (float)getConfig('payout_markup', '5'))
        + ($amount * max(0, (float)getConfig('payout_markup_percent', '0')) / 100);

    return round($transferFee + $stampDuty + $payhubMargin, 2);
}

/**
 * Structured payout fee helper returning ['total' => float] for API & portal callers.
 */
function calculate_payout_fees($amount): array {
    $total = round((float)calculate_payout_fee((float)$amount), 2);
    return ['total' => $total];
}

/**
 * T+1 Settlement: manual merchants can only withdraw funds settled before the last 10:00 Africa/Lagos run.
 * Payments received today are only available next day at 10:00 WAT, same time automated payouts run.
 */
function payhub_settlement_cutoff_timestamp(?int $nowTs = null): int {
    $tz = new DateTimeZone('Africa/Lagos');
    $now = $nowTs !== null ? (new DateTime('@' . $nowTs))->setTimezone($tz) : new DateTime('now', $tz);
    $today10 = new DateTime($now->format('Y-m-d') . ' 10:00:00', $tz);
    if ($now >= $today10) {
        return $today10->getTimestamp();
    }
    $yesterday10 = clone $today10;
    $yesterday10->modify('-1 day');
    return $yesterday10->getTimestamp();
}
function payhub_get_manual_available_balance(int $userId, bool $is_test = false, ?int $nowTs = null): float {
    $db = Database::connect();
    $stmt = $db->prepare("SELECT wallet_balance, payout_method FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return 0.0;
    $wallet = (float)($row['wallet_balance'] ?? 0);
    if (($row['payout_method'] ?? 'manual') === 'automated') {
        return $wallet;
    }
    $cutoffTs = payhub_settlement_cutoff_timestamp($nowTs);
    $cutoffStr = date('Y-m-d H:i:s', $cutoffTs);
    $stmt = $db->prepare("SELECT COALESCE(SUM(settled_amount),0) FROM transactions WHERE user_id = ? AND status = 'success' AND is_test = ? AND created_at >= ?");
    $stmt->execute([$userId, $is_test ? 1 : 0, $cutoffStr]);
    $unsettled = (float)$stmt->fetchColumn();
    $available = $wallet - $unsettled;
    return max(0.0, round($available, 2));
}
function payhub_get_available_balance_for_merchant(array $merchant): float {
    $uid = (int)($merchant['id'] ?? 0);
    if ($uid <= 0) return 0.0;
    $isTest = !empty($merchant['is_test_mode']);
    return payhub_get_manual_available_balance($uid, $isTest);
}

/* =============================================================================
 * PAYMENT AMOUNT INTEGRITY
 * =============================================================================
 * `transactions.amount` is the amount a merchant ASKED us to collect. It is
 * merchant-controlled and, for every hosted-checkout flow, it is also rendered
 * into the page that calls Paystack Inline - so it can be rewritten in the
 * browser, or skipped entirely by calling Paystack's API directly with the same
 * reference. The amount the customer ACTUALLY settled is only ever known from
 * the gateway response.
 *
 * Nothing used to compare the two. A customer could therefore pay a token sum
 * (observed in production: NGN 102.54) while the stored record still said
 * NGN 10,175.00. Every fulfilment path trusted the local figure, so the merchant
 * webhook announced "charge.success, amount=1017500" and the merchant credited
 * a wallet that was never funded.
 *
 * Every path that marks a transaction paid MUST:
 *   1. call amount_covers() with the gateway figure, and
 *   2. persist that figure via record_gateway_amount().
 *
 * (1) was amounts_match(), which demanded equality and rejected the gateway's own fee when a
 * payer was charged it on top - see amount_covers() for the full reasoning. The property that
 * matters is that the payment must not fall SHORT: the token-sum attack above is unchanged,
 * because 102.54 still does not cover 10,175.00.
 * ========================================================================== */

/**
 * Converts a currency value to integer minor units (kobo) so comparisons are
 * exact and immune to binary floating-point representation drift.
 */
// to_minor_units is supplied by the bootstrap-free webhook-money module.

/**
 * True when the amount settled at the gateway equals the amount we expected to
 * collect. The tolerance is in minor units and defaults to 1 kobo purely to
 * absorb representation noise - far below any economically meaningful
 * underpayment.
 */
function amounts_match($expected, $paid, $tolerance_minor = 1) {
    return abs(to_minor_units($expected) - to_minor_units($paid)) <= $tolerance_minor;
}

/**
 * True when the payment COVERS what we expected to collect: equal, or more.
 *
 * This is the rule every collection path uses to decide whether a payment is real. It is one-sided on
 * purpose, and it replaces `amounts_match()` there, which demanded the settled figure be within a kobo
 * of the merchant's amount and therefore rejected legitimate payments.
 *
 * ⚠️ **A payer is normally charged MORE than the merchant asked for**, because the gateway adds its
 * transaction fee on top at the moment of payment: a merchant amount of ₦100 settles as ₦101.53 on the
 * payer's page. The strict check read that as an amount-manipulation attempt - it marked the
 * transaction `failed` with `failure_reason = 'amount_mismatch'`, answered the merchant's verification
 * with *"Payment amount mismatch. Transaction rejected."*, and left a payment that had already been
 * taken sitting unfulfilled. The payer was charged; the merchant was told it failed.
 *
 * The property worth keeping is the one the check was written for, and it is **underpayment**: the
 * amount is rendered into the page that drives the payment window, so a payer can rewrite it - or call
 * the gateway directly with the same reference - and settle a token sum while the record still holds
 * the larger figure. Paying *more* than the merchant asked cannot be turned against them and cannot
 * conjure a credit that was never funded, so it is accepted. The figure that actually settled is still
 * persisted by `record_gateway_amount()`, so the ledger and the merchant's webhook work from evidence
 * rather than from what the merchant hoped to collect.
 *
 * A caller that accepts a fee-inclusive payment should record it - see the `fee_included` timeline
 * event at the call sites - so the difference is visible instead of silently absorbed.
 */
function amount_covers($expected, $paid, $tolerance_minor = 1) {
    if (amounts_match($expected, $paid, $tolerance_minor)) {
        return true;
    }

    return to_minor_units($paid) > to_minor_units($expected);
}

/**
 * Idempotently adds a column when the live database predates it, so installs
 * that have not run install/migrate.php still gain the schema they need.
 * Never throws: a read-only database user must not be able to break payments.
 */
function ensure_column($table, $column, $definition) {
    static $cache = [];
    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) return $cache[$key];

    // Identifiers are whitelisted rather than escaped: they are interpolated
    // into DDL, where bound placeholders are not permitted.
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
        return $cache[$key] = false;
    }

    try {
        $db = Database::connect();
        $stmt = $db->query("SHOW COLUMNS FROM `$table` LIKE " . $db->quote($column));
        $found = $stmt ? (bool)$stmt->fetch() : false;
        if ($stmt) {
            $stmt->closeCursor();
        }
        if ($found) return $cache[$key] = true;

        // MySQL implicitly commits on DDL, so an ALTER issued inside an open transaction
        // would release a fulfilment claim early and break the exactly-once guarantee.
        // Entry points call ensure_payment_schema() before opening one.
        if ($db->inTransaction()) {
            error_log("[PayHub] ensure_column($key) skipped: DDL refused inside an open transaction.");
            return false; // deliberately not cached - a later call outside one may still succeed
        }

        $db->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        return $cache[$key] = true;
    } catch (\Throwable $e) {
        return $cache[$key] = false;
    }
}

/**
 * Persists the amount the gateway actually settled. Returns false when the
 * column could not be created; the payment itself must still proceed.
 */
function record_gateway_amount($transactionId, $paidAmount) {
    if (!ensure_column('transactions', 'gateway_amount', 'DECIMAL(15,2) DEFAULT NULL')) {
        return false;
    }
    try {
        $db = Database::connect();
        $stmt = $db->prepare("UPDATE transactions SET gateway_amount = ? WHERE id = ?");
        return $stmt->execute([(float)$paidAmount, $transactionId]);
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * The amount the gateway is believed to have settled for a transaction, or null
 * when there is no recorded evidence. Rows fulfilled before gateway_amount
 * existed fall back to null so they can still be announced to merchants.
 */
function trusted_paid_amount($tx) {
    if (isset($tx['gateway_amount']) && $tx['gateway_amount'] !== null && $tx['gateway_amount'] !== '') {
        return (float)$tx['gateway_amount'];
    }
    return null;
}

/**
 * Records an amount-manipulation attempt: the transaction is left unfulfilled,
 * no wallet is credited, and the merchant is never told the payment succeeded.
 * Returns the description that was logged.
 */
function flag_amount_mismatch($tx, $expected, $paid, $context = 'fulfilment') {
    $txId = is_array($tx) ? ($tx['id'] ?? null) : $tx;
    $ref  = is_array($tx) ? ($tx['reference'] ?? '?') : '?';

    $desc = sprintf(
        'BLOCKED amount mismatch during %s: expected %s, gateway settled %s for Ref: %s',
        $context,
        number_format((float)$expected, 2),
        number_format((float)$paid, 2),
        $ref
    );

    if ($txId) {
        log_transaction_event($txId, 'amount_mismatch', $desc);

        // Mark failed, and label *why*. 'failed' alone conflates "nothing was ever
        // paid" (benign, thousands of them) with "we blocked a manipulation attempt"
        // (a fraud signal worth alerting on).
        ensure_column('transactions', 'failure_reason', 'VARCHAR(50) DEFAULT NULL');
        try {
            $db = Database::connect();
            $db->prepare("UPDATE transactions SET status = 'failed', failure_reason = 'amount_mismatch' WHERE id = ? AND (status IS NULL OR status <> 'success')")
               ->execute([$txId]);
        } catch (\Throwable $e) {
            // Non-fatal: the transaction simply stays pending for review.
        }
    }

    error_log('[PayHub] ' . $desc);
    return $desc;
}

/**
 * Raised when a transaction was already fulfilled by a concurrent worker.
 * Callers treat it as "already done" rather than as a failure: the payment is
 * good, we simply must not credit it a second time.
 */
class AlreadyFulfilledException extends \RuntimeException {}

/**
 * Atomically transitions a transaction out of its pre-success state as the
 * precondition for crediting money. Returns true only for the single caller
 * that wins the race; every other concurrent worker gets false and MUST NOT
 * credit.
 *
 * Why this exists: every fulfilment path guarded on a plain
 * `SELECT * FROM transactions WHERE reference = ?` followed by
 * `if ($tx['status'] !== 'success')`. Two workers - a Paystack webhook retry
 * alongside the merchant polling api/transaction/verify.php, or a double page
 * load of verify.php - could both read 'pending' and both credit the merchant
 * wallet, because log_ledger_entry() is a read-modify-write (SELECT
 * wallet_balance, then UPDATE).
 *
 * A single conditional UPDATE is atomic under InnoDB row locking: exactly one
 * concurrent writer can observe the row still outside 'success'. Call this
 * INSIDE the fulfilment transaction so the claim and the credit commit together.
 */
function claim_transaction_for_fulfilment($transactionId) {
    // Deliberately no try/catch: `false` must mean exactly "another worker
    // already fulfilled this". A database error has to propagate so the caller
    // rolls back rather than being told the payment was handled.
    $db = Database::connect();
    $stmt = $db->prepare("UPDATE transactions SET status = 'success' WHERE id = ? AND (status IS NULL OR status NOT IN ('success', 'superseded'))");
    $stmt->execute([$transactionId]);
    return $stmt->rowCount() === 1;
}

/**
 * Creates a table when it does not exist yet. Same contract as ensure_column():
 * never throws, refuses to run DDL inside a transaction, and is idempotent.
 */
function ensure_table($table, $ddl) {
    static $cache = [];
    if (array_key_exists($table, $cache)) return $cache[$table];

    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) return $cache[$table] = false;

    try {
        $db = Database::connect();
        $stmt = $db->query("SHOW TABLES LIKE " . $db->quote($table));
        $found = $stmt ? (bool)$stmt->fetch() : false;
        if ($stmt) {
            $stmt->closeCursor();
        }
        if ($found) return $cache[$table] = true;

        if ($db->inTransaction()) {
            error_log("[PayHub] ensure_table($table) skipped: DDL refused inside an open transaction.");
            return false;
        }

        $db->exec($ddl);
        return $cache[$table] = true;
    } catch (\Throwable $e) {
        return $cache[$table] = false;
    }
}

/**
 * Primes everything the payment-integrity code needs.
 *
 * MUST be called before a transaction is opened, because MySQL implicitly commits on
 * DDL. Every payment entry point (webhook, verify pages, API verify, expiry cron)
 * calls this first so the columns are guaranteed to exist by the time money moves.
 */
function ensure_payment_schema() {
    static $statusWidened = false;
    ensure_column('transactions', 'gateway_amount', 'DECIMAL(15,2) DEFAULT NULL');
    // Server-owned DVA evidence; never populated from checkout metadata or backfilled heuristically.
    ensure_column('transactions', 'receiving_account_number', 'VARCHAR(10) DEFAULT NULL');
    ensure_column('transactions', 'failure_reason', 'VARCHAR(50) DEFAULT NULL');
    ensure_column('transactions', 'card_bin', 'VARCHAR(20) DEFAULT NULL');
    ensure_column('transactions', 'card_last4', 'VARCHAR(8) DEFAULT NULL');
    ensure_column('transactions', 'card_type', 'VARCHAR(40) DEFAULT NULL');
    ensure_column('transactions', 'card_country', 'VARCHAR(8) DEFAULT NULL');
    ensure_column('transactions', 'checkout_token', 'VARCHAR(64) DEFAULT NULL');
    ensure_column('transactions', 'metadata', 'TEXT');
    // Where the merchant asked the payer to be returned to. Held on the transaction because the
    // return happens after a full Paystack round trip, on a different request, from
    // checkout.php/verify.php - the query string that carried the parameter is long gone by then.
    ensure_column('transactions', 'callback_url', 'VARCHAR(255) DEFAULT NULL');
    ensure_column('virtual_accounts', 'metadata', 'TEXT');

    if (!$statusWidened) {
        try {
            $db = Database::connect();
            if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && !$db->inTransaction()) {
                $col = $db->query("SHOW COLUMNS FROM `transactions` LIKE 'status'")->fetch();
                $colType = (string)($col['Type'] ?? '');
                if ($colType !== '' && stripos($colType, 'enum(') !== false && stripos($colType, 'superseded') === false) {
                    $db->exec("ALTER TABLE `transactions` MODIFY COLUMN `status` VARCHAR(20) DEFAULT 'pending'");
                }
            }
            $statusWidened = true;
        } catch (\Throwable $e) {
            // Non-fatal on read-only DB users; supersede fallback still preserves integrity.
        }
    }

    ensure_table('transaction_reversals', "CREATE TABLE IF NOT EXISTS transaction_reversals (
        id INT AUTO_INCREMENT PRIMARY KEY,
        transaction_id INT NOT NULL,
        reversal_reference VARCHAR(120) NOT NULL,
        kind VARCHAR(40) NOT NULL,
        amount DECIMAL(15,2) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_reversal_reference (reversal_reference),
        KEY idx_tx (transaction_id)
    ) ENGINE=InnoDB");
}

/**
 * Persists the card fingerprint from a gateway response so repeat abuse is detectable
 * and chargebacks can be defended with evidence.
 *
 * Safe to call inside a fulfilment transaction: ensure_payment_schema() has already
 * created the columns, and ensure_column() refuses DDL here.
 */
/**
 * Ensure multi-provider columns — Phase 0 additive migration (no downtime, no lock beyond DDL)
 * Called on every request via ensure_critical_tables or directly in api/transaction/initialize
 */
function ensure_provider_schema() {
    try {
        $db = Database::connect();
        if ($db->inTransaction()) {
            error_log('[PayHub] ensure_provider_schema skipped: DDL refused inside an open transaction.');
            return;
        }
        // Add gateway_provider to transactions if missing
        $hasProvider = false;
        try {
            $cols = $db->query("SHOW COLUMNS FROM `transactions` LIKE 'gateway_provider'")->fetch();
            $hasProvider = !empty($cols);
        } catch (Throwable $e) {}
        if (!$hasProvider) {
            try { $db->exec("ALTER TABLE `transactions` ADD COLUMN `gateway_provider` VARCHAR(20) DEFAULT 'paystack' AFTER `is_test`"); } catch (Throwable $e) {}
            try { $db->exec("ALTER TABLE `transactions` ADD INDEX `idx_gateway_provider` (`gateway_provider`)"); } catch (Throwable $e) {}
            try { $db->exec("ALTER TABLE `transactions` ADD INDEX `idx_status_provider` (`status`,`gateway_provider`)"); } catch (Throwable $e) {}
            // Backfill legacy rows
            try { $db->exec("UPDATE `transactions` SET `gateway_provider`='paystack' WHERE `gateway_provider` IS NULL OR `gateway_provider`=''"); } catch (Throwable $e) {}
        }
        // api_logs provider columns
        try {
            $cols = $db->query("SHOW COLUMNS FROM `api_logs` LIKE 'provider'")->fetch();
            if (empty($cols)) $db->exec("ALTER TABLE `api_logs` ADD COLUMN `provider` VARCHAR(20) DEFAULT NULL AFTER `endpoint`");
        } catch (Throwable $e) {}
        try {
            $cols = $db->query("SHOW COLUMNS FROM `api_logs` LIKE 'provider_reference'")->fetch();
            if (empty($cols)) $db->exec("ALTER TABLE `api_logs` ADD COLUMN `provider_reference` VARCHAR(100) DEFAULT NULL AFTER `provider`");
        } catch (Throwable $e) {}
        // payouts gateway_provider
        try {
            $cols = $db->query("SHOW COLUMNS FROM `payouts` LIKE 'gateway_provider'")->fetch();
            if (empty($cols)) $db->exec("ALTER TABLE `payouts` ADD COLUMN `gateway_provider` VARCHAR(20) DEFAULT NULL AFTER `status`");
        } catch (Throwable $e) {}
        try {
            $cols = $db->query("SHOW COLUMNS FROM `payouts` LIKE 'gateway_response'")->fetch();
            if (empty($cols)) $db->exec("ALTER TABLE `payouts` ADD COLUMN `gateway_response` TEXT DEFAULT NULL AFTER `gateway_provider`");
        } catch (Throwable $e) {}

        // New tables for enhancements A1-A10 (create if not exists — no-op if already)
        $db->exec("CREATE TABLE IF NOT EXISTS `settlement_preferences` (user_id INT PRIMARY KEY, mode ENUM('t1','instant','split') DEFAULT 't1', split_rules JSON, instant_fee_percent DECIMAL(5,3) DEFAULT 0.500, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS `settlement_queue` (id INT AUTO_INCREMENT PRIMARY KEY, transaction_id INT, user_id INT, amount DECIMAL(15,2), net_amount DECIMAL(15,2), mode VARCHAR(20), status ENUM('queued','processing','success','failed') DEFAULT 'queued', provider_ref VARCHAR(100), batch_id VARCHAR(100), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, settled_at TIMESTAMP NULL, UNIQUE KEY uniq_tx_split (transaction_id, mode), KEY idx_status (status)) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS `fx_accounts` (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT UNIQUE, usd_account_number VARCHAR(50), usd_bank_name VARCHAR(100), usd_account_name VARCHAR(255), provider ENUM('grey','cleva','squad_fx') DEFAULT 'grey', usd_balance DECIMAL(15,2) DEFAULT 0, fx_markup_percent DECIMAL(5,3) DEFAULT 1.000, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS `fx_swaps` (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, from_currency VARCHAR(10), to_currency VARCHAR(10), from_amount DECIMAL(15,2), to_amount DECIMAL(15,2), fx_rate DECIMAL(15,6), markup_rate DECIMAL(5,3), provider_ref VARCHAR(120), status VARCHAR(20) DEFAULT 'pending', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uniq_provider_ref (provider_ref)) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS `risk_rules` (id INT AUTO_INCREMENT PRIMARY KEY, rule_name VARCHAR(100), type ENUM('velocity','bin_block','amount_anomaly','ip_velocity') DEFAULT 'velocity', config JSON, enabled TINYINT(1) DEFAULT 1, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS `fraud_events` (id INT AUTO_INCREMENT PRIMARY KEY, transaction_id INT, rule_triggered VARCHAR(100), risk_score INT, action ENUM('allow','review','block') DEFAULT 'allow', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS `marketplace_splits` (id INT AUTO_INCREMENT PRIMARY KEY, parent_transaction_id INT, vendor_user_id INT, external_bank_code VARCHAR(20), external_account_number VARCHAR(50), share_percent DECIMAL(5,2), share_flat DECIMAL(15,2) DEFAULT 0, amount DECIMAL(15,2), status ENUM('held','released','refunded') DEFAULT 'held', release_condition ENUM('manual','auto_24h','buyer_confirm') DEFAULT 'auto_24h', held_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, released_at TIMESTAMP NULL, UNIQUE KEY uniq_split (parent_transaction_id, vendor_user_id)) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS `subscriptions` (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, customer_email VARCHAR(255), plan_name VARCHAR(100), amount DECIMAL(15,2), currency VARCHAR(6) DEFAULT 'NGN', `interval` VARCHAR(20) DEFAULT 'monthly', status ENUM('active','paused','cancelled','past_due') DEFAULT 'active', next_billing_date DATE, retry_count INT DEFAULT 0, max_retries INT DEFAULT 3, authorization_code VARCHAR(100), provider_ref VARCHAR(100), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY idx_user_status (user_id, status)) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS `subscription_invoices` (id INT AUTO_INCREMENT PRIMARY KEY, subscription_id INT, invoice_reference VARCHAR(64) UNIQUE, amount DECIMAL(15,2), status ENUM('pending','paid','failed') DEFAULT 'pending', attempt_no INT DEFAULT 1, paid_at TIMESTAMP NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, KEY idx_sub (subscription_id)) ENGINE=InnoDB");
        $db->exec("CREATE TABLE IF NOT EXISTS `kyc_submissions` (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, bvn VARCHAR(20), nin VARCHAR(20), cac_number VARCHAR(50), status ENUM('pending','auto_approved','manual_review','rejected') DEFAULT 'pending', provider VARCHAR(20), provider_ref VARCHAR(100), selfie_path VARCHAR(255), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uniq_user (user_id)) ENGINE=InnoDB");
        // Backfill missing columns on existing subscriptions (added by ensure_critical_tables)
        try { $cols=$db->query("SHOW COLUMNS FROM `subscriptions` LIKE 'customer_email'")->fetch(); if(empty($cols)) $db->exec("ALTER TABLE `subscriptions` ADD COLUMN `customer_email` VARCHAR(255) AFTER `user_id`"); } catch(\Throwable $e){}
        try { $cols=$db->query("SHOW COLUMNS FROM `subscriptions` LIKE 'currency'")->fetch(); if(empty($cols)) $db->exec("ALTER TABLE `subscriptions` ADD COLUMN `currency` VARCHAR(6) DEFAULT 'NGN' AFTER `amount`"); } catch(\Throwable $e){}
        try { $cols=$db->query("SHOW COLUMNS FROM `subscriptions` LIKE 'interval'")->fetch(); if(empty($cols)) $db->exec("ALTER TABLE `subscriptions` ADD COLUMN `interval` VARCHAR(20) DEFAULT 'monthly' AFTER `currency`"); else { try{$db->exec("ALTER TABLE `subscriptions` MODIFY `interval` VARCHAR(20) DEFAULT 'monthly'");}catch(\Throwable $e){} } } catch(\Throwable $e){}
        try { $cols=$db->query("SHOW COLUMNS FROM `subscriptions` LIKE 'next_billing_date'")->fetch(); if(empty($cols)) $db->exec("ALTER TABLE `subscriptions` ADD COLUMN `next_billing_date` DATE AFTER `status`"); } catch(\Throwable $e){}
        try { $cols=$db->query("SHOW COLUMNS FROM `subscriptions` LIKE 'retry_count'")->fetch(); if(empty($cols)) $db->exec("ALTER TABLE `subscriptions` ADD COLUMN `retry_count` INT DEFAULT 0 AFTER `next_billing_date`"); } catch(\Throwable $e){}
        try { $cols=$db->query("SHOW COLUMNS FROM `subscriptions` LIKE 'max_retries'")->fetch(); if(empty($cols)) $db->exec("ALTER TABLE `subscriptions` ADD COLUMN `max_retries` INT DEFAULT 3 AFTER `retry_count`"); } catch(\Throwable $e){}
        try { $cols=$db->query("SHOW COLUMNS FROM `subscriptions` LIKE 'authorization_code'")->fetch(); if(empty($cols)) $db->exec("ALTER TABLE `subscriptions` ADD COLUMN `authorization_code` VARCHAR(100) AFTER `max_retries`"); } catch(\Throwable $e){}
        try { $cols=$db->query("SHOW COLUMNS FROM `subscriptions` LIKE 'provider_ref'")->fetch(); if(empty($cols)) $db->exec("ALTER TABLE `subscriptions` ADD COLUMN `provider_ref` VARCHAR(100) AFTER `authorization_code`"); } catch(\Throwable $e){}
        // risk rules seed defaults
        try { $c=$db->query("SELECT COUNT(*) FROM risk_rules")->fetchColumn(); if((int)$c===0){ $db->exec("INSERT INTO risk_rules (rule_name, type, config, enabled) VALUES ('velocity_15m', 'velocity', '{\"max_open\":5,\"window_minutes\":15}', 1), ('bin_block', 'bin_block', '{\"blocked_bins\":[]}', 1)"); } } catch(\Throwable $e){}

        $db->exec("CREATE TABLE IF NOT EXISTS `analytics_daily` (`date` DATE, user_id INT, total_volume DECIMAL(15,2) DEFAULT 0, total_count INT DEFAULT 0, success_count INT DEFAULT 0, failed_count INT DEFAULT 0, channel_card INT DEFAULT 0, channel_dva INT DEFAULT 0, avg_ticket DECIMAL(15,2) DEFAULT 0, unique_customers INT DEFAULT 0, PRIMARY KEY (`date`, user_id)) ENGINE=InnoDB");

        // Seed default active_provider if missing
        if (getConfig('active_provider','')==='') setConfig('active_provider','paystack');
        // Seed per-provider fallback fees from legacy globals (Phase 0)
        $legacy = ['local_fee_percent'=>'1.5','local_fee_flat'=>'100','local_fee_cap'=>'2000','local_flat_waiver_below'=>'2500','dva_fee_percent'=>'1','dva_fee_cap'=>'300','international_fee_percent'=>'3.9','international_fee_flat'=>'100'];
        foreach(['paystack','monnify','flutterwave','squad'] as $pid) {
            foreach($legacy as $k=>$def) {
                if (getConfig("aggregator_{$pid}_{$k}",'')==='') {
                    $val = getConfig("aggregator_{$k}", $def);
                    if ($val!=='') setConfig("aggregator_{$pid}_{$k}", $val);
                }
            }
        }
    } catch (Throwable $e) { error_log('[PayHub] ensure_provider_schema failed: '.$e->getMessage()); }
}

function store_card_fingerprint($transactionId, $authorization) {
    if (!is_array($authorization) || empty($authorization)) return false;

    $candidates = [
        'card_bin'     => $authorization['bin'] ?? null,
        'card_last4'   => $authorization['last4'] ?? null,
        'card_type'    => $authorization['card_type'] ?? ($authorization['brand'] ?? null),
        'card_country' => $authorization['country_code'] ?? null,
    ];

    $sets = [];
    $params = [];
    foreach ($candidates as $col => $value) {
        if ($value === null || $value === '') continue;
        $sets[] = "`$col` = ?";
        $params[] = substr((string)$value, 0, 20);
    }
    if (!$sets) return false;

    $params[] = $transactionId;
    try {
        $db = Database::connect();
        $stmt = $db->prepare("UPDATE transactions SET " . implode(', ', $sets) . " WHERE id = ?");
        return $stmt->execute($params);
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * Records money being pulled back from a merchant - a refund, a lost dispute or a
 * chargeback - and debits the ledger exactly once per reversal reference.
 *
 * Two independent guards, because over-debiting a merchant is a real-money error:
 *  1. `reversal_reference` is UNIQUE, so a retried webhook cannot debit twice.
 *  2. The running total can never exceed what was credited in the first place, so two
 *     different references describing the same refund (e.g. a dashboard refund that
 *     also arrives as refund.processed) cannot debit twice either.
 * Partial reversals accumulate; `status` only flips to 'refunded' once fully reversed.
 *
 * @return array{applied:bool, debited:float, reason:string}
 */
function record_transaction_reversal($transactionId, $reversalReference, $amount, $kind = 'refund') {
    $db = Database::connect();

    $stmt = $db->prepare("SELECT * FROM transactions WHERE id = ?");
    $stmt->execute([$transactionId]);
    $tx = $stmt->fetch();
    if (!$tx) return ['applied' => false, 'debited' => 0.0, 'reason' => 'not_found'];

    // What did we actually credit? That is the hard ceiling on any reversal.
    $credited = (float)$tx['settled_amount'];
    if ($credited <= 0) $credited = (float)$tx['amount'];

    // Guard 1: per-event idempotency. INSERT IGNORE + rowCount() is atomic.
    try {
        $ins = $db->prepare("INSERT IGNORE INTO transaction_reversals (transaction_id, reversal_reference, kind, amount) VALUES (?, ?, ?, ?)");
        $ins->execute([$transactionId, substr((string)$reversalReference, 0, 120), substr((string)$kind, 0, 40), (float)$amount]);
        if ($ins->rowCount() !== 1) {
            return ['applied' => false, 'debited' => 0.0, 'reason' => 'duplicate'];
        }
    } catch (\Throwable $e) {
        error_log('[PayHub] reversal record failed: ' . $e->getMessage());
        return ['applied' => false, 'debited' => 0.0, 'reason' => 'db_error'];
    }

    // Guard 2: never reverse more in total than was credited.
    $already = 0.0;
    try {
        $sum = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM transaction_reversals WHERE transaction_id = ? AND reversal_reference <> ?");
        $sum->execute([$transactionId, substr((string)$reversalReference, 0, 120)]);
        $already = (float)$sum->fetchColumn();
    } catch (\Throwable $e) { /* treat as zero; guard 1 still applies */ }

    $remaining = round($credited - $already, 2);
    $debit = min(round((float)$amount, 2), max(0.0, $remaining));

    if ($debit <= 0) {
        log_transaction_event($transactionId, 'reversal_capped', "Reversal '$kind' for " . number_format((float)$amount, 2)
            . " not applied: the credit of " . number_format($credited, 2) . " is already fully reversed.");
        return ['applied' => false, 'debited' => 0.0, 'reason' => 'already_reversed'];
    }

    // Credit test transactions in the ledger only - a sandbox reversal must never move
    // a real balance.
    log_ledger_entry($tx['user_id'], $debit, 'debit', $kind,
        ucfirst($kind) . ' for Ref: ' . $tx['reference'] . " (" . $reversalReference . ")",
        ((int)$tx['is_test'] === 1));

    $total = $already + $debit;
    if ($total >= $credited - 0.01) {
        try {
            $db->prepare("UPDATE transactions SET status = 'refunded' WHERE id = ? AND status = 'success'")->execute([$transactionId]);
        } catch (\Throwable $e) { /* status is cosmetic; the ledger is authoritative */ }
    }

    log_transaction_event($transactionId, 'reversal_applied', ucfirst($kind) . " of " . number_format($debit, 2)
        . " debited (" . number_format($total, 2) . " of " . number_format($credited, 2) . " reversed). Ref: " . $reversalReference);

    return ['applied' => true, 'debited' => $debit, 'reason' => 'ok'];
}

/**
 * Undoes a reversal when a dispute is won, putting the credit back. Guarded on the
 * reversal actually having been applied, so a won dispute on an untouched (or not yet
 * reversed) transaction cannot conjure money.
 */
function restore_transaction_reversal($transactionId, $reversalReference) {
    $db = Database::connect();

    try {
        // Only restore a reversal we know about, and only once.
        $sel = $db->prepare("SELECT amount, kind FROM transaction_reversals WHERE transaction_id = ? AND reversal_reference = ? AND kind <> 'restored' LIMIT 1");
        $sel->execute([$transactionId, substr((string)$reversalReference, 0, 120)]);
        $row = $sel->fetch();
        if (!$row) return ['applied' => false, 'reason' => 'nothing_to_restore'];

        $mark = $db->prepare("UPDATE transaction_reversals SET kind = 'restored' WHERE transaction_id = ? AND reversal_reference = ? AND kind <> 'restored'");
        $mark->execute([$transactionId, substr((string)$reversalReference, 0, 120)]);
        if ($mark->rowCount() !== 1) return ['applied' => false, 'reason' => 'already_restored'];

        $stmt = $db->prepare("SELECT * FROM transactions WHERE id = ?");
        $stmt->execute([$transactionId]);
        $tx = $stmt->fetch();
        if (!$tx) return ['applied' => false, 'reason' => 'not_found'];

        log_ledger_entry($tx['user_id'], (float)$row['amount'], 'credit', 'chargeback_won',
            'Dispute won - reversal restored for Ref: ' . $tx['reference'], ((int)$tx['is_test'] === 1));

        try {
            $db->prepare("UPDATE transactions SET status = 'success' WHERE id = ? AND status = 'refunded'")->execute([$transactionId]);
        } catch (\Throwable $e) { /* cosmetic */ }

        log_transaction_event($transactionId, 'reversal_restored', 'Dispute won - ' . number_format((float)$row['amount'], 2) . ' credited back.');
        return ['applied' => true, 'reason' => 'ok'];
    } catch (\Throwable $e) {
        error_log('[PayHub] restore_transaction_reversal failed: ' . $e->getMessage());
        return ['applied' => false, 'reason' => 'db_error'];
    }
}

/** Determine whether a payment is international, including foreign cards settled in NGN. */
function is_international_payment($currency = 'NGN', $authorization = [], $channel = '') {
    if (strtoupper((string)$currency) !== 'NGN') return true;
    $channel = strtolower((string)$channel);
    if (preg_match('/dedicated|virtual.?account|bank|transfer|ussd|mobile.?money|qr/', $channel)) return false;
    $hasCardEvidence = preg_match('/card|apple.?pay|google.?pay/', $channel)
        || (!empty($authorization['card_type']) || !empty($authorization['bin']) || !empty($authorization['brand']));
    if (!$hasCardEvidence) return false;
    $country = strtoupper((string)($authorization['country_code'] ?? $authorization['country'] ?? ''));
    return $country !== '' && !in_array($country, ['NG', 'NGA', 'NIGERIA'], true);
}

/** Estimate the payment aggregator's published processing fee if its API did not return the confirmed fee. */
function estimate_paystack_fee($amount, $is_international = false, $channel = '') {
    $amount = max(0, (float)$amount);
    $channel = strtolower((string)$channel);

    // Defaults match the aggregator's published Nigeria pricing; these are editable in admin.
    if (!$is_international && (strpos($channel, 'dedicated') !== false || strpos($channel, 'virtual_account') !== false)) {
        $percent = max(0, (float)getConfig('aggregator_dva_fee_percent', '1'));
        $cap = max(0, (float)getConfig('aggregator_dva_fee_cap', '300'));
        $fee = $amount * $percent / 100;
        return $cap > 0 ? min($fee, $cap) : $fee;
    }
    if ($is_international) {
        return ($amount * max(0, (float)getConfig('aggregator_international_fee_percent', '3.9')) / 100)
            + max(0, (float)getConfig('aggregator_international_fee_flat', '100'));
    }
    $percent = max(0, (float)getConfig('aggregator_local_fee_percent', '1.5'));
    $flat = $amount < max(0, (float)getConfig('aggregator_local_flat_waiver_below', '2500'))
        ? 0 : max(0, (float)getConfig('aggregator_local_fee_flat', '100'));
    $cap = max(0, (float)getConfig('aggregator_local_fee_cap', '2000'));
    $fee = ($amount * $percent / 100) + $flat;
    return $cap > 0 ? min($fee, $cap) : $fee;
}

/**
 * The confirmed Paystack fee is a processing cost, not PayHub revenue. Charge that cost (or
 * the published-rate estimate when no confirmed fee is available) plus an explicit PayHub
 * markup. The optional trailing arguments keep all existing API integrations compatible.
 */
function calculate_fees($amount, $is_international = false, $userId = null, $gatewayFee = null, $channel = '') {
    $amount = max(0, (float)$amount);
    $providerFee = (is_numeric($gatewayFee) && (float)$gatewayFee > 0)
        ? (float)$gatewayFee
        : estimate_paystack_fee($amount, $is_international, $channel);

    $prefix = $is_international ? 'international' : 'local';
    $markupPercent = max(0, (float)getConfig($prefix . '_markup_percent', '0'));
    $markupFlat = max(0, (float)getConfig($prefix . '_markup_flat', '0'));
    $markupCap = (float)getConfig($prefix . '_markup_cap', '0');
    $markup = ($amount * $markupPercent / 100) + $markupFlat;
    if ($markupCap > 0) $markup = min($markup, $markupCap);

    // Merchant-specific fee overrides keep their historical meaning as a total quoted fee.
    // Floor that custom fee at Paystack's actual cost, so it can never create a loss.
    if ($userId) {
        try {
            $db = Database::connect();
            $stmt = $db->prepare("SELECT fee_percentage, fee_flat FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $merchant = $stmt->fetch();
            if ($merchant && ($merchant['fee_percentage'] !== null || $merchant['fee_flat'] !== null)) {
                $merchantTotal = ($amount * max(0, (float)($merchant['fee_percentage'] ?? 0)) / 100)
                    + max(0, (float)($merchant['fee_flat'] ?? 0));
                return round(max($providerFee, $merchantTotal), 2);
            }
        } catch (\Throwable $e) {
            // A pricing lookup failure must not break payment fulfillment.
        }
    }

    return round($providerFee + $markup, 2);
}

/**
 * Checks whether a settled DVA transaction has already been bound to another checkout reference.
 */
function is_dva_tx_already_linked($db, $userId, $settledReference, $excludeCheckoutRef = '') {
    $settledReference = (string)$settledReference;
    if ($settledReference === '') return false;
    $stmt = $db->prepare("SELECT reference, metadata FROM transactions WHERE user_id = ? AND status IN ('superseded', 'failed') AND reference <> ? AND metadata LIKE ?");
    $stmt->execute([$userId, $excludeCheckoutRef, '%' . $settledReference . '%']);
    foreach ($stmt->fetchAll() as $row) {
        $meta = normalize_metadata_array($row['metadata'] ?? null);
        if (($meta['settled_reference'] ?? '') === $settledReference) {
            return true;
        }
    }
    return false;
}

/**
 * Marks a pending PH_... checkout row as superseded by a settled DVA transaction without
 * double-counting GTV (`status = 'success'`) or triggering integrity alerts (`failure_reason`).
 */
function supersede_checkout_transaction($db, array $tx, array $settledTx) {
    $txMeta = normalize_metadata_array($tx['metadata'] ?? null);
    $txMeta['settled_reference'] = $settledTx['reference'];
    $txMetaJson = json_encode($txMeta);

    try {
        $stmt = $db->prepare("UPDATE transactions SET status = 'superseded', fee_amount = 0.00, settled_amount = 0.00, metadata = ? WHERE id = ? AND status = 'pending'");
        $stmt->execute([$txMetaJson, $tx['id']]);
    } catch (\Throwable $e) {
        // Fallback if a restricted DB user could not alter an older ENUM('pending','success','failed','refunded') column.
        $stmt = $db->prepare("UPDATE transactions SET status = 'failed', failure_reason = NULL, fee_amount = 0.00, settled_amount = 0.00, metadata = ? WHERE id = ? AND status = 'pending'");
        $stmt->execute([$txMetaJson, $tx['id']]);
    }

    log_transaction_event($tx['id'], 'settled_via_dva', 'Superseded by DVA payment Ref: ' . $settledTx['reference']);
}

/**
 * Resolves a checkout transaction (PH_...) that was paid via Dedicated Virtual Account transfer.
 * Matches locally settled DVA transfers first, and optionally queries Paystack directly when
 * a Paystack DVA webhook was delayed or missed. Returns the settled DVA transaction row or null.
 */
function reconcile_dva_for_checkout($db, $userId, array $tx, $allowGatewayLookup = true) {
    $txMeta = normalize_metadata_array($tx['metadata'] ?? null);
    $settledRef = trim((string)($txMeta['settled_reference'] ?? ''));

    // Already linked to a settled DVA transaction
    if ($settledRef !== '' && in_array($tx['status'] ?? '', ['superseded', 'failed'], true) && empty($tx['failure_reason'])) {
        $stmt = $db->prepare("SELECT * FROM transactions WHERE reference = ? AND user_id = ? LIMIT 1");
        $stmt->execute([$settledRef, $userId]);
        $resolved = $stmt->fetch();
        if ($resolved && $resolved['status'] === 'success') {
            return $resolved;
        }
    }

    if (($tx['status'] ?? '') !== 'pending') {
        return null;
    }

    $createdTs = strtotime((string)($tx['created_at'] ?? 'now')) ?: time();
    $windowStart = date('Y-m-d H:i:s', min($createdTs, time()) - 86400);
    $nearStartTs = $createdTs - 300;
    $isTestInt = ((int)($tx['is_test'] ?? 0) === 1) ? 1 : 0;
    $expectedLedgerId = (int)($txMeta['ledger_id'] ?? 0);

    $findLocalMatch = function() use ($db, $userId, $tx, $isTestInt, $windowStart, $nearStartTs, $expectedLedgerId) {
        $candStmt = $db->prepare(
            "SELECT * FROM transactions
              WHERE user_id = ? AND is_test = ? AND status = 'success'
                AND payment_method IN ('bank_transfer', 'dedicated_account', 'dedicated_nuban', 'transfer', 'bank')
                AND created_at >= ?
              ORDER BY id DESC LIMIT 40"
        );
        $candStmt->execute([$userId, $isTestInt, $windowStart]);
        $candidates = $candStmt->fetchAll();

        $ledgerMatch = null;
        $timeMatch = null;

        foreach ($candidates as $cand) {
            $candMeta = normalize_metadata_array($cand['metadata'] ?? null);
            $candPaid = trusted_paid_amount($cand);
            if ($candPaid === null) {
                $candPaid = (float)$cand['amount'];
            }
            if (!amount_covers($tx['amount'], $candPaid)) {
                continue;
            }

            if (($candMeta['checkout_reference'] ?? '') === $tx['reference']
                && !is_dva_tx_already_linked($db, $userId, $cand['reference'], $tx['reference'])) {
                return $cand;
            }

            if (strcasecmp((string)$cand['customer_email'], (string)$tx['customer_email']) !== 0) {
                continue;
            }
            if (is_dva_tx_already_linked($db, $userId, $cand['reference'], $tx['reference'])) {
                continue;
            }

            if ($expectedLedgerId > 0 && (int)($candMeta['ledger_id'] ?? 0) === $expectedLedgerId && $ledgerMatch === null) {
                $ledgerMatch = $cand;
            }
            $candTs = strtotime((string)($cand['created_at'] ?? 'now')) ?: 0;
            if ($candTs >= $nearStartTs && $timeMatch === null) {
                $timeMatch = $cand;
            }
        }

        return $ledgerMatch ?: $timeMatch;
    };

    $matched = $findLocalMatch();
    if ($matched) {
        supersede_checkout_transaction($db, $tx, $matched);
        return $matched;
    }

    if (!$allowGatewayLookup) {
        return null;
    }

    // Pull missed/delayed DVA transfers from Paystack for this customer's Virtual Account
    try {
        $va = null;
        $vaNumMeta = trim((string)($txMeta['virtual_account_number'] ?? ''));
        if ($vaNumMeta !== '') {
            $stmt = $db->prepare("SELECT * FROM virtual_accounts WHERE user_id = ? AND account_number = ? LIMIT 1");
            $stmt->execute([$userId, $vaNumMeta]);
            $va = $stmt->fetch() ?: null;
        }
        if (!$va && !empty($tx['customer_email'])) {
            $stmt = $db->prepare("SELECT * FROM virtual_accounts WHERE user_id = ? AND customer_email = ? LIMIT 1");
            $stmt->execute([$userId, $tx['customer_email']]);
            $va = $stmt->fetch() ?: null;
        }
        if (!$va || empty($va['account_number'])) {
            return null;
        }

        $targetAccClean = ltrim((string)$va['account_number'], '0');
        $vaCountStmt = $db->prepare("SELECT COUNT(*) FROM virtual_accounts WHERE account_number = ? OR account_number = ? OR account_number = ?");
        $vaCountStmt->execute([(string)$va['account_number'], str_pad($targetAccClean, 10, '0', STR_PAD_LEFT), $targetAccClean]);
        if ((int)$vaCountStmt->fetchColumn() !== 1) {
            return null;
        }
        $receivingAcc = preg_match('/\A[0-9]{10}\z/', (string)$va['account_number']) ? (string)$va['account_number'] : null;
        $from = gmdate('Y-m-d\T00:00:00\Z', min($createdTs, time()) - 86400);
        $to = gmdate('Y-m-d\T23:59:59\Z', max($createdTs, time()) + 86400);
        $response = paystack_call("transaction?from=" . urlencode($from) . "&to=" . urlencode($to) . "&status=success", 'GET', [], ($isTestInt === 1));
        if (!$response || empty($response['status']) || !is_array($response['data'] ?? null)) {
            return null;
        }

        $vaMeta = normalize_metadata_array($va['metadata'] ?? null);
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $insertSql = ($driver === 'sqlite')
            ? "INSERT OR IGNORE INTO transactions (user_id, reference, amount, gateway_amount, status, customer_email, payment_method, is_test, fee_amount, settled_amount, currency, gateway_reference, metadata, receiving_account_number) VALUES (?, ?, ?, ?, 'pending', ?, ?, ?, 0, 0, ?, ?, ?, ?)"
            : "INSERT IGNORE INTO transactions (user_id, reference, amount, gateway_amount, status, customer_email, payment_method, is_test, fee_amount, settled_amount, currency, gateway_reference, metadata, receiving_account_number) VALUES (?, ?, ?, ?, 'pending', ?, ?, ?, 0, 0, ?, ?, ?, ?)";

        foreach ($response['data'] as $rtx) {
            if (($rtx['status'] ?? '') !== 'success') continue;
            $remoteAcc = (string)(
                $rtx['dedicated_account']['account_number']
                ?? ($rtx['authorization']['receiver_bank_account_number']
                ?? ($rtx['receiver_bank_account_number']
                ?? ($rtx['metadata']['receiver_account_number'] ?? '')))
            );
            if ($remoteAcc === '' || ltrim($remoteAcc, '0') !== $targetAccClean) {
                continue;
            }

            $rtxRef = (string)($rtx['reference'] ?? '');
            if ($rtxRef === '') continue;

            $existsStmt = $db->prepare("SELECT id FROM transactions WHERE reference = ? LIMIT 1");
            $existsStmt->execute([$rtxRef]);
            if (!$existsStmt->fetch()) {
                $amount = (float)$rtx['amount'] / 100;
                $custEmail = (string)($rtx['customer']['email'] ?? ($va['customer_email'] ?? $tx['customer_email']));
                $channelType = (string)($rtx['channel'] ?? 'dedicated_account');
                $txCurrency = (is_string($rtx['currency'] ?? null) && trim($rtx['currency']) !== '')
                    ? strtoupper(substr(trim($rtx['currency']), 0, 10))
                    : 'NGN';
                $gatewayFee = (isset($rtx['fees']) && is_numeric($rtx['fees']) && (float)$rtx['fees'] > 0)
                    ? ((float)$rtx['fees'] / 100)
                    : null;
                $isIntl = is_international_payment($txCurrency, $rtx['authorization'] ?? [], $channelType);
                $fee = calculate_fees($amount, $isIntl, $userId, $gatewayFee, $channelType);
                $settled = round(max(0.0, $amount - $fee), 2);
                $rtxMeta = array_merge(normalize_metadata_array($rtx['metadata'] ?? null), $vaMeta);
                if (empty($rtxMeta['checkout_reference'])) {
                    $rtxMeta['checkout_reference'] = $tx['reference'];
                }
                if ($expectedLedgerId > 0 && empty($rtxMeta['ledger_id'])) {
                    $rtxMeta['ledger_id'] = $expectedLedgerId;
                }
                $txMetaJson = json_encode($rtxMeta);

                $db->beginTransaction();
                try {
                    $insStmt = $db->prepare($insertSql);
                    $insStmt->execute([$userId, $rtxRef, $amount, $amount, $custEmail, $channelType, $isTestInt, $txCurrency, $rtx['id'] ?? null, $txMetaJson, $receivingAcc]);
                    if ($insStmt->rowCount() === 1) {
                        $tId = $db->lastInsertId();
                        if (claim_transaction_for_fulfilment($tId)) {
                            $db->prepare("UPDATE transactions SET fee_amount = ?, settled_amount = ? WHERE id = ?")
                               ->execute([$fee, $settled, $tId]);
                            record_gateway_amount($tId, $amount);
                            log_transaction_event($tId, 'reconciled', 'Payment reconciled via DVA verification check.');
                            log_ledger_entry($userId, $settled, 'credit', 'payment', "Reconciled VA Payment: $rtxRef", ($isTestInt === 1));
                            payhub_enqueue_generic_outbox($db,(int)$tId,'dva_reconcile');
                            $db->commit();
                            trigger_merchant_webhook($tId);
                        } else {
                            $db->rollBack();
                        }
                    } else {
                        $db->rollBack();
                    }
                } catch (\Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                }
            }
        }

        $matched = $findLocalMatch();
        if ($matched) {
            supersede_checkout_transaction($db, $tx, $matched);
            return $matched;
        }
    } catch (\Throwable $e) {
        error_log('[PayHub] reconcile_dva_for_checkout error: ' . $e->getMessage());
    }

    return null;
}

/**
 * Triggers the merchant's webhook for a specific transaction.
 */
/** Shared generic contract; preserves legacy payload values and requested fallback semantics. */
function payhub_generic_webhook_payload(array $tx, $paid) {
    $metaArr = normalize_metadata_array($tx['metadata'] ?? null);
    $settledAmount = (isset($tx['settled_amount']) && is_numeric($tx['settled_amount'])) ? (float)$tx['settled_amount'] : null;
    $feeAmount = (isset($tx['fee_amount']) && is_numeric($tx['fee_amount'])) ? (float)$tx['fee_amount'] : 0.0;
    $grossPaid = $paid !== null ? $paid : (float)$tx['amount'];
    $computedNet = $settledAmount !== null ? $settledAmount : max(0.0, $grossPaid - $feeAmount);

    $payload = [
        'event' => 'charge.success',
        'data' => [
            'id' => $tx['gateway_reference'] ?? $tx['id'],
            'reference' => $tx['reference'],
            'receiving_account_number' => $tx['receiving_account_number'] ?? null,
            'deposit_evidence_version' => !empty($tx['receiving_account_number']) ? 1 : null,
            // Report what actually settled. `amount` is merchant-supplied
            // and must never be trusted as evidence of payment.
            // Additive contract: preserve the legacy amount value and declare its meaning.
            'money_contract_version' => 1,
            'amount_unit' => 'minor',
            'amount_basis' => $paid !== null ? 'gateway' : 'requested',
            'amount' => to_minor_units($grossPaid),
            'requested_amount' => to_minor_units($tx['amount']),
            'gateway_amount' => to_minor_units($grossPaid),
            'fee_amount' => to_minor_units($feeAmount),
            'settled_amount' => to_minor_units($computedNet),
            'status' => 'success',
            // Tell the merchant whether this was real money. Paystack's own
            // webhooks carry this field; without it a sandbox payment is
            // indistinguishable from a live one and a merchant script that
            // credits on charge.success would fund a wallet for free.
            'domain' => ((int)$tx['is_test'] === 1) ? 'test' : 'live',
            'currency' => $tx['currency'],
            'customer' => ['email' => $tx['customer_email']],
            'metadata' => $metaArr,
            'channel' => $tx['payment_method'],
            'paid_at' => $tx['created_at']
        ]
    ];

    return $payload;
}

/** API verification: persist notification on the caller's accounting transaction. */
function payhub_enqueue_generic_outbox(PDO $db, $transactionId, $producer) {
    if(!in_array($producer,['api_verify','merchant_reconcile','api_reconcile','va_reconcile','dva_reconcile','expiry_cron','simulation'],true))throw new RuntimeException('Unknown generic outbox producer.');
    if (!$db->inTransaction()) throw new RuntimeException('API outbox requires accounting transaction.');
    $q=$db->prepare('SELECT t.*,u.webhook_url,u.secret_key,u.test_secret_key FROM transactions t JOIN users u ON t.user_id=u.id WHERE t.id=? FOR UPDATE');
    $q->execute([(int)$transactionId]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['status']!=='success') throw new RuntimeException('API payment not fulfilled.');
    if ($producer==='simulation' && !in_array($row['is_test'],[1,'1',true],true))throw new RuntimeException('Simulation outbox is test-only.');
    if (empty($row['webhook_url'])) return;
    $paid=trusted_paid_amount($row);
    if ($paid===null || !amount_covers($row['amount'],$paid)) throw new RuntimeException('API outbox needs stored paid evidence.');
    $body=json_encode(payhub_generic_webhook_payload($row,$paid),JSON_THROW_ON_ERROR);
    payhub_enqueue_webhook_outbox($db,(int)$transactionId,$body,$producer);
}

function payhub_enqueue_api_verify_outbox(PDO $db, $transactionId) {
    payhub_enqueue_generic_outbox($db,$transactionId,'api_verify');
}

function trigger_merchant_webhook($transactionId) {
    try {
        $db = Database::connect();
        $stmt = $db->prepare("SELECT t.*, u.webhook_url, u.secret_key, u.test_secret_key FROM transactions t JOIN users u ON t.user_id = u.id WHERE t.id = ?");
        $stmt->execute([$transactionId]);
        $tx = $stmt->fetch();

        if ($tx && !empty($tx['webhook_url']) && $tx['status'] === 'success') {
            // SECURITY: only announce a payment we can independently account for.
            // Underpayment - the settled figure falling short of what was expected - is the
            // artefact of an amount-manipulation attempt; never tell the merchant to credit
            // it. Paying MORE is not: it is the gateway fee the payer was charged on top
            // (see amount_covers()), and announcing it is correct.
            $paid = trusted_paid_amount($tx);
            if ($paid !== null && !amount_covers($tx['amount'], $paid)) {
                flag_amount_mismatch($tx, $tx['amount'], $paid, 'merchant webhook');
                return;
            }

            $payload = payhub_generic_webhook_payload($tx, $paid);

            $body = json_encode($payload);
            // SECURITY: sign the webhook body so the merchant can verify it genuinely
            // came from PayHub. Signature = HMAC-SHA256(raw JSON body, merchant secret key),
            // sent in the X-Payhub-Signature header. Verify with the SAME secret key.
            $signature = payhub_merchant_webhook_signature($body, $tx, $tx['is_test'] ?? null);

            if ($signature === '') {
                $res = false; $code = 0;
                $curlErr = 'Webhook signing refused: check mode-specific merchant key and payload domain.';
            } elseif (safe_webhook_url((string)$tx['webhook_url'], true) === '') {
                $res = false; $code = 0;
                $curlErr = 'Webhook delivery blocked: unsafe or non-HTTPS destination URL.';
            } else {
                $initialClaim = payhub_claim_initial_webhook($db, $tx, $body);
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $tx['webhook_url']);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
                curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
                $headers = ['Content-Type: application/json'];
                if ($signature !== '') {
                    $headers[] = 'X-Payhub-Signature: ' . $signature;
                }
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
                curl_setopt($ch, CURLOPT_TIMEOUT, 10);
                $res = curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlErr = curl_error($ch);
                curl_close($ch);
            }

            if (isset($initialClaim)) payhub_finish_webhook_retry($db, $initialClaim, $code, $res !== false && $curlErr === '');

            payhub_debug_log(
                'webhook_debug',
                'Outbound merchant webhook (trigger_merchant_webhook) tx='
                . ($tx['reference'] ?? $tx['id']) . ' url=' . $tx['webhook_url']
                . ' algo=sha256 http=' . $code . ($curlErr !== '' ? ' curl_err=' . $curlErr : '')
            );

            // Exact payload/log and exclusive claim were committed before HTTP.

        }
    } catch (\Throwable $e) {
        error_log('[PayHub] Generic merchant delivery unavailable; check required schema and durable claim state. No automatic replay.');
    }
}

function log_ledger_entry($userId, $amount, $type, $category, $desc, $is_test = false) {
    $db = Database::connect();
    $amount = round(abs((float)$amount), 2);
    $userId = (int)$userId;

    if ($is_test) {
        $stmt = $db->prepare("SELECT wallet_balance FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $current = $row ? (float)$row['wallet_balance'] : 0.0;
        $stmt = $db->prepare("INSERT INTO ledger (user_id, amount, type, category, description, balance_after) VALUES (?, ?, ?, ?, ?, ?)");
        return $stmt->execute([$userId, $amount, $type, $category, "[TEST] " . $desc, $current]);
    }

    // Atomic balance mutation to prevent concurrent read-modify-write race conditions
    if ($type === 'credit') {
        $db->prepare("UPDATE users SET wallet_balance = wallet_balance + ? WHERE id = ?")
           ->execute([$amount, $userId]);
    } else {
        $db->prepare("UPDATE users SET wallet_balance = wallet_balance - ? WHERE id = ?")
           ->execute([$amount, $userId]);
    }

    $stmt = $db->prepare("SELECT wallet_balance FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $newBalance = $row ? (float)$row['wallet_balance'] : 0.0;

    $stmt = $db->prepare("INSERT INTO ledger (user_id, amount, type, category, description, balance_after) VALUES (?, ?, ?, ?, ?, ?)");
    return $stmt->execute([$userId, $amount, $type, $category, $desc, $newBalance]);
}

/**
 * Resizes and optimizes an image to reduce file size while maintaining readability.
 * Targets roughly < 50KB as requested.
 */
function resize_and_optimize_image($source_path, $target_path, $max_width = 1000, $quality = 50) {
    if (!extension_loaded('gd')) {
        return copy($source_path, $target_path);
    }

    $info = getimagesize($source_path);
    if (!$info) return copy($source_path, $target_path);

    $mime = $info['mime'];
    switch ($mime) {
        case 'image/jpeg': $image = imagecreatefromjpeg($source_path); break;
        case 'image/png': $image = imagecreatefrompng($source_path); break;
        case 'image/webp': $image = imagecreatefromwebp($source_path); break;
        default: return copy($source_path, $target_path);
    }

    $width = $info[0];
    $height = $info[1];

    if ($width > $max_width) {
        $ratio = $max_width / $width;
        $new_width = $max_width;
        $new_height = (int)($height * $ratio);
        $new_image = imagecreatetruecolor($new_width, $new_height);

        // Handle transparency for PNG/WebP
        if ($mime == 'image/png' || $mime == 'image/webp') {
            imagealphablending($new_image, false);
            imagesavealpha($new_image, true);
        }

        imagecopyresampled($new_image, $image, 0, 0, 0, 0, $new_width, $new_height, $width, $height);
        imagedestroy($image);
        $image = $new_image;
    }

    // Save as JPEG to optimize size
    $res = imagejpeg($image, $target_path, $quality);
    imagedestroy($image);
    return $res;
}

/**
 * Ensure otp_codes exists and supports scoped purposes (e.g. payout_approval_<id>).
 */
function ensure_otp_schema(): void {
    static $ready = false;
    if ($ready) return;
    try {
        $db = Database::connect();
        $driver = strtolower((string)$db->getAttribute(PDO::ATTR_DRIVER_NAME));
        if ($driver === 'sqlite') {
            $db->exec("CREATE TABLE IF NOT EXISTS otp_codes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL,
                otp_code TEXT NOT NULL,
                purpose TEXT NOT NULL,
                expires_at DATETIME NOT NULL,
                used INTEGER DEFAULT 0,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )");
        } elseif (!$db->inTransaction()) {
            $db->exec("CREATE TABLE IF NOT EXISTS otp_codes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(255) NOT NULL,
                otp_code VARCHAR(6) NOT NULL,
                purpose VARCHAR(64) NOT NULL,
                expires_at DATETIME NOT NULL,
                used TINYINT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_email_purpose (email, purpose)
            ) ENGINE=InnoDB");
            $otpPurpose = $db->query("SHOW COLUMNS FROM `otp_codes` LIKE 'purpose'")->fetch();
            $otpPurposeType = strtolower((string)($otpPurpose['Type'] ?? ''));
            if (strpos($otpPurposeType, 'enum(') !== false) {
                $db->exec("ALTER TABLE `otp_codes` MODIFY COLUMN `purpose` VARCHAR(64) NOT NULL");
            }
        }
        $ready = true;
    } catch (\Throwable $e) {
        error_log("OTP Schema Ensure Error: " . $e->getMessage());
    }
}

/**
 * Mask an email address for UI feedback (e.g. a***n@example.com).
 */
function mask_email_address(string $email): string {
    $email = trim($email);
    if (strpos($email, '@') === false) return '***';
    [$local, $domain] = explode('@', $email, 2);
    if (strlen($local) <= 2) {
        $maskedLocal = substr($local, 0, 1) . '***';
    } else {
        $maskedLocal = substr($local, 0, 1) . str_repeat('*', min(4, strlen($local) - 2)) . substr($local, -1);
    }
    return $maskedLocal . '@' . $domain;
}

/**
 * Generates a 6-digit OTP, stores it in the database, and sends it via email.
 * Returns true on success, false on failure.
 */
function generate_and_send_otp($email, $purpose, array $context = []) {
    ensure_otp_schema();
    try {
        $db = Database::connect();
        // Invalidate any previous unused OTPs for this email/purpose
        $db->prepare("UPDATE otp_codes SET used = 1 WHERE email = ? AND purpose = ? AND used = 0")
           ->execute([$email, $purpose]);

        $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = date('Y-m-d H:i:s', time() + 600);

        $stmt = $db->prepare("INSERT INTO otp_codes (email, otp_code, purpose, expires_at) VALUES (?, ?, ?, ?)");
        $stmt->execute([$email, $otp, $purpose, $expiresAt]);

        $site_name = getConfig('site_name', 'Payhub');
        // Copy-friendly OTP block — selectable + Gmail native Copy-pill trigger (as in Cloudflare screenshot)
        $safeOtp = htmlspecialchars($otp, ENT_QUOTES, 'UTF-8');
        $loginUrl = htmlspecialchars(BASE_URL . 'login.php', ENT_QUOTES, 'UTF-8');
        $otpBlock = "
            <div style='display:none;max-height:0;overflow:hidden;mso-hide:all;opacity:0;color:transparent;'>Your verification code is {$safeOtp} — expires in 10 minutes. Copy: {$safeOtp}</div>
            <div style='margin:24px 0;text-align:center;'>
                <div style='display:inline-block;background:#eef2ff;border:2px dashed #6366f1;border-radius:18px;padding:22px 32px 16px;min-width:260px;'>
                    <div style=\"font-family:'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;font-size:38px;font-weight:800;letter-spacing:14px;color:#1e293b;line-height:1;user-select:all;-webkit-user-select:all;-ms-user-select:all;cursor:text;\">{$safeOtp}</div>
                    <div style='margin-top:10px;font-size:11px;font-weight:700;letter-spacing:1.4px;color:#6366f1;text-transform:uppercase;'>✋ Tap & hold to copy • Expires in 10 min</div>
                </div>
            </div>
            <div style='text-align:center;margin:16px 0 0;'>
                <a href='{$loginUrl}' style='display:inline-block;padding:12px 24px;background:#4f46e5;color:#ffffff;text-decoration:none;border-radius:9999px;font-weight:700;font-size:13px;'>Verify on PayHub →</a>
                <div style='margin-top:8px;font-size:11px;color:#94a3b8;'>Gmail on Android will also show “Copy code” above this email — tap it for one-tap copy</div>
            </div>";

        if (strpos((string)$purpose, 'payout_approval') === 0) {
            $payoutId = isset($context['payout_id']) ? (int)$context['payout_id'] : 0;
            $amountFormatted = htmlspecialchars((string)($context['amount_formatted'] ?? ''), ENT_QUOTES, 'UTF-8');
            $merchantName = htmlspecialchars((string)($context['merchant_name'] ?? ''), ENT_QUOTES, 'UTF-8');
            $bankSummary = htmlspecialchars((string)($context['bank_summary'] ?? ''), ENT_QUOTES, 'UTF-8');

            $subject = ($payoutId > 0 ? "Payout #{$payoutId} approval code" : "Manual payout approval code") . " - {$site_name}";
            $detailsHtml = '';
            if ($payoutId > 0 || $amountFormatted !== '' || $merchantName !== '') {
                $detailsHtml = "<div style='margin:0 0 20px;padding:14px 16px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;font-size:13px;color:#334155'>"
                    . ($payoutId > 0 ? "<div style='margin-bottom:4px'><strong>Request:</strong> #{$payoutId}</div>" : "")
                    . ($merchantName !== '' ? "<div style='margin-bottom:4px'><strong>Merchant:</strong> {$merchantName}</div>" : "")
                    . ($amountFormatted !== '' ? "<div style='margin-bottom:4px'><strong>Net Payout:</strong> {$amountFormatted}</div>" : "")
                    . ($bankSummary !== '' ? "<div><strong>Destination:</strong> {$bankSummary}</div>" : "")
                    . "</div>";
            }

            $body = "
                <h2 style='color:#1e293b;margin:0 0 12px'>Manual Payout Approval Verification</h2>
                <p style='color:#475569;margin:0 0 16px'>Enter this 6-digit verification code together with your 4-digit Security PIN to authorize the manual payout below. It expires in 10 minutes.</p>
                {$detailsHtml}
                {$otpBlock}
                <p style='color:#94a3b8;font-size:13px;margin:16px 0 0'>Never share this code. If you did not initiate this manual payout approval, update your admin password and Security PIN immediately.</p>";
        } elseif ($purpose === 'merchant_payout_request') {
            $subject = "Payout request verification code - {$site_name}";
            $body = "
                <h2 style='color:#1e293b;margin:0 0 12px'>Confirm Your Payout Request</h2>
                <p style='color:#475569;margin:0 0 24px'>Enter this 6-digit verification code together with your account password to submit your payout request. It expires in 10 minutes.</p>
                {$otpBlock}
                <p style='color:#94a3b8;font-size:13px;margin:16px 0 0'>If you did not initiate a payout request, change your password immediately.</p>";
        } elseif ($purpose === 'merchant_settings_change') {
            $subject = "Settlement & Security Settings verification code - {$site_name}";
            $body = "
                <h2 style='color:#1e293b;margin:0 0 12px'>Confirm Account Settings Update</h2>
                <p style='color:#475569;margin:0 0 24px'>Enter this 6-digit verification code together with your password to update your settlement bank or webhook URL. It expires in 10 minutes.</p>
                {$otpBlock}
                <p style='color:#94a3b8;font-size:13px;margin:16px 0 0'>If you did not request this change, rotate your password and API keys immediately.</p>";
        } else {
            $subject = "Your {$site_name} verification code";
            $label   = $purpose === 'registration' ? 'complete your registration' : 'log in to your account';
            $body    = "
                <h2 style='color:#1e293b;margin:0 0 12px'>Your verification code</h2>
                <p style='color:#475569;margin:0 0 24px'>Use the code below to {$label}. It expires in 10 minutes.</p>
                {$otpBlock}
                <p style='color:#94a3b8;font-size:13px;margin:16px 0 0'>If you did not request this code, you can safely ignore this email.</p>";
        }

        return sendEmail($email, $subject, $body);
    } catch (\Throwable $e) {
        error_log("generate_and_send_otp error [{$purpose}] for {$email}: " . $e->getMessage());
        return false;
    }
}

/**
 * Verifies an OTP for the given email and purpose with brute-force protection.
 * Invalidates active OTPs after 5 failed attempts.
 */
function verify_otp($email, $otp, $purpose) {
    ensure_otp_schema();
    $emailNorm = strtolower(trim((string)$email));
    $otp = preg_replace('/\s+/', '', (string)$otp);
    if ($emailNorm === '' || !preg_match('/^\d{6}$/', $otp)) {
        return false;
    }

    $rateScope = 'otp_fail:' . substr((string)$purpose, 0, 48);
    if (
        security_rate_limit_exceeded($rateScope, $emailNorm, 5, 900)
        || security_rate_limit_exceeded('otp_fail_ip', getClientIp(), 15, 900)
    ) {
        return false;
    }

    try {
        $db = Database::connect();
        $now = date('Y-m-d H:i:s');
        $stmt = $db->prepare(
            "SELECT id, otp_code FROM otp_codes
             WHERE email = ? AND purpose = ? AND used = 0 AND expires_at > ?
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$email, $purpose, $now]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && hash_equals((string)$row['otp_code'], $otp)) {
            $upd = $db->prepare("UPDATE otp_codes SET used = 1 WHERE id = ? AND used = 0");
            $upd->execute([$row['id']]);
            if ($upd->rowCount() > 0) {
                security_rate_limit_clear($rateScope, $emailNorm);
                return true;
            }
        }

        security_rate_limit_record($rateScope, $emailNorm);
        security_rate_limit_record('otp_fail_ip', getClientIp());
        if (security_rate_limit_exceeded($rateScope, $emailNorm, 5, 900)) {
            // Burn any active OTP for this email/purpose so 6-digit brute-force is impossible
            $db->prepare("UPDATE otp_codes SET used = 1 WHERE email = ? AND purpose = ? AND used = 0")
               ->execute([$email, $purpose]);
        }
        return false;
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * Ensure dedicated security_rate_limits and security_audit_logs tables exist (MySQL & SQLite compatible).
 */
function ensure_security_guard_table(): void {
    static $ready = false;
    if ($ready) return;
    try {
        $db = Database::connect();
        $driver = strtolower((string)$db->getAttribute(PDO::ATTR_DRIVER_NAME));
        if ($driver === 'sqlite') {
            $db->exec("CREATE TABLE IF NOT EXISTS security_rate_limits (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                scope TEXT NOT NULL,
                identifier TEXT NOT NULL,
                ip_address TEXT NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )");
            $db->exec("CREATE TABLE IF NOT EXISTS security_audit_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                actor_user_id INTEGER DEFAULT NULL,
                event_type TEXT NOT NULL,
                severity TEXT DEFAULT 'info',
                ip_address TEXT DEFAULT NULL,
                user_agent TEXT DEFAULT NULL,
                details TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )");
            $db->exec("CREATE TABLE IF NOT EXISTS password_reset_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                token_hash TEXT NOT NULL UNIQUE,
                expires_at DATETIME NOT NULL,
                used INTEGER DEFAULT 0,
                ip_address TEXT DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )");
        } elseif (!$db->inTransaction()) {
            $db->exec("CREATE TABLE IF NOT EXISTS security_rate_limits (
                id INT AUTO_INCREMENT PRIMARY KEY,
                scope VARCHAR(48) NOT NULL,
                identifier VARCHAR(128) NOT NULL,
                ip_address VARCHAR(64) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_scope_ident (scope, identifier, created_at),
                INDEX idx_scope_ip (scope, ip_address, created_at)
            ) ENGINE=InnoDB");
            $db->exec("CREATE TABLE IF NOT EXISTS security_audit_logs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                actor_user_id INT DEFAULT NULL,
                event_type VARCHAR(64) NOT NULL,
                severity VARCHAR(16) DEFAULT 'info',
                ip_address VARCHAR(64) DEFAULT NULL,
                user_agent VARCHAR(255) DEFAULT NULL,
                details TEXT,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_event_created (event_type, created_at)
            ) ENGINE=InnoDB");
            $db->exec("CREATE TABLE IF NOT EXISTS password_reset_tokens (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                token_hash CHAR(64) NOT NULL UNIQUE,
                expires_at DATETIME NOT NULL,
                used TINYINT DEFAULT 0,
                ip_address VARCHAR(64) DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user_expires (user_id, expires_at)
            ) ENGINE=InnoDB");
        }
        $ready = true;
    } catch (\Throwable $e) {
        error_log("Security Guard Table Error: " . $e->getMessage());
    }
}

function security_rate_limit_exceeded(string $scope, string $identifier, int $maxAttempts, int $windowSeconds = 900): bool {
    if (function_exists('payhub_is_ip_whitelisted') && payhub_is_ip_whitelisted(getClientIp()) !== null) {
        return false;
    }
    ensure_security_guard_table();
    try {
        $db = Database::connect();
        $cutoff = date('Y-m-d H:i:s', time() - $windowSeconds);
        $stmt = $db->prepare("SELECT COUNT(*) FROM security_rate_limits WHERE scope = ? AND identifier = ? AND created_at > ?");
        $stmt->execute([substr($scope, 0, 64), strtolower(trim($identifier)), $cutoff]);
        return (int)$stmt->fetchColumn() >= $maxAttempts;
    } catch (\Throwable $e) {
        error_log("Rate Limit Check Error: " . $e->getMessage());
        return false;
    }
}

function security_rate_limit_record(string $scope, string $identifier): void {
    ensure_security_guard_table();
    try {
        $db = Database::connect();
        $ip = substr(getClientIp(), 0, 64);
        $now = date('Y-m-d H:i:s');
        $stmt = $db->prepare("INSERT INTO security_rate_limits (scope, identifier, ip_address, created_at) VALUES (?, ?, ?, ?)");
        $stmt->execute([substr($scope, 0, 64), strtolower(trim($identifier)), $ip, $now]);
    } catch (\Throwable $e) {
        error_log("Rate Limit Record Error: " . $e->getMessage());
    }
}

function security_rate_limit_clear(string $scope, string $identifier): void {
    ensure_security_guard_table();
    try {
        $db = Database::connect();
        $stmt = $db->prepare("DELETE FROM security_rate_limits WHERE scope = ? AND identifier = ?");
        $stmt->execute([substr($scope, 0, 64), strtolower(trim($identifier))]);
    } catch (\Throwable $e) {
        error_log("Rate Limit Clear Error: " . $e->getMessage());
    }
}

function payout_approval_locked_out(string $email, int $maxFailures = 5, int $windowSeconds = 900): bool {
    return security_rate_limit_exceeded('payout_auth_fail', $email, $maxFailures, $windowSeconds);
}

function record_payout_approval_failure(string $email): void {
    security_rate_limit_record('payout_auth_fail', $email);
}

function clear_payout_approval_failures(string $email): void {
    security_rate_limit_clear('payout_auth_fail', $email);
}

function log_security_event(string $eventType, string $details, string $severity = 'info', ?int $actorUserId = null): void {
    ensure_security_guard_table();
    try {
        $db = Database::connect();
        if ($actorUserId === null && isset($_SESSION['user_id'])) {
            $actorUserId = (int)$_SESSION['user_id'];
        }
        $ip = substr(getClientIp(), 0, 64);
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $now = date('Y-m-d H:i:s');
        $stmt = $db->prepare("INSERT INTO security_audit_logs (actor_user_id, event_type, severity, ip_address, user_agent, details, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$actorUserId, substr($eventType, 0, 64), substr($severity, 0, 16), $ip, $ua, $details, $now]);
    } catch (\Throwable $e) {
        error_log("Security Audit Log Error: " . $e->getMessage());
    }

    // Feed ONLY genuine illegal attacks and unauthorized/failed auth signals into the Automated Threat Firewall.
    // Legitimate authorized admin/merchant audit logs (e.g. gateway_live_keys_updated) must NEVER penalize the actor's IP or device.
    if (function_exists('payhub_record_threat_signal')) {
        if (function_exists('payhub_is_illegal_event') && payhub_is_illegal_event($eventType)) {
            payhub_record_threat_signal($eventType, $details, 250, $actorUserId);
        } elseif (function_exists('payhub_is_suspicious_failure_event') && payhub_is_suspicious_failure_event($eventType)) {
            payhub_record_threat_signal($eventType, $details, 20, $actorUserId);
        }
    }
}

/**
 * Unified Security Delegation: sub-accounts inherit the primary master account's security enrollment.
 * Master is resolved via parent_id. All PIN/TOTP/Email OTP checks, rate-limits and lockouts are
 * centrally managed on the master record; session-wide unlock is shared across master + its subs.
 */
function payhub_is_subaccount(array $user): bool {
    return !empty($user['parent_id']);
}
function payhub_resolve_master_user(array $user): array {
    if (empty($user['parent_id'])) return $user;
    $pid = (int)$user['parent_id'];
    if ($pid <= 0) return $user;
    try {
        $db = Database::connect();
        $stmt = $db->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$pid]);
        $master = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($master) && !empty($master['id'])) return $master;
    } catch (\Throwable $e) {}
    return $user;
}
function payhub_effective_security_user(array $user): array {
    if (($user['role'] ?? 'merchant') !== 'merchant') return $user;
    if (empty($user['parent_id'])) return $user;
    $master = payhub_resolve_master_user($user);
    // If master fetch fails, fall back to original
    return is_array($master) && !empty($master['id']) ? $master : $user;
}
function payhub_master_display_info(array $currentUser): array {
    $master = payhub_resolve_master_user($currentUser);
    return [
        'master_id' => (int)($master['id'] ?? $currentUser['id']),
        'master_email' => (string)($master['email'] ?? $currentUser['email'] ?? ''),
        'master_name' => (string)($master['business_name'] ?? $master['name'] ?? $currentUser['business_name'] ?? ''),
        'is_sub' => payhub_is_subaccount($currentUser),
    ];
}

/**
 * Returns true if the user has configured BOTH a 4-digit Security PIN AND a second factor
 * (Google Authenticator TOTP or verified Email OTP 2FA).
 */
function has_completed_security_setup(array $user): bool {
    // Delegated: sub-accounts inherit master's enrollment
    $user = payhub_effective_security_user($user);
    if (empty($user['security_pin'])) {
        return false;
    }
    $hasTotp = !empty($user['two_factor_enabled']) && !empty($user['two_factor_secret']);
    $hasEmailOtp = !empty($user['email_otp_2fa_enabled']);
    return $hasTotp || $hasEmailOtp;
}

/**
 * Returns true when mandatory Security PIN + 2FA setup is enforced globally or specifically on this merchant.
 */
function merchant_security_setup_forced(array $merchant): bool {
    // Delegated: check master when called with sub-account context
    $eff = payhub_effective_security_user($merchant);
    // Use effective merchant for role check but also check original master flag
    if (($eff['role'] ?? 'merchant') !== 'merchant') {
        return false;
    }
    return getConfig('force_merchant_security_setup', '0') === '1'
        || (int)($eff['force_security_setup'] ?? 0) === 1;
}

/**
 * Unified Step-Up Security Verification for ALL Merchant & Admin actions:
 * Verifies 4-digit Security PIN + (6-digit Google Authenticator TOTP OR 6-digit Email OTP).
 * Set $requireTotpOnly = true for ultra-critical admin operations like live payout disbursement.
 */
function verify_user_stepup(array $user, string $pin, ?string $code = null, bool $requireTotpOnly = false): array {
    // Unified delegation: sub-accounts use master security enrollment (PIN, TOTP, Email OTP, lockout)
    $effective = payhub_effective_security_user($user);
    $masterId = (int)($effective['id'] ?? $user['id']);
    $actingUserId = (int)($user['id'] ?? 0);
    $userId = $masterId;
    $email = strtolower(trim((string)($effective['email'] ?? $user['email'] ?? '')));
    $pin = trim($pin);
    $cleanCode = preg_replace('/\s+/', '', (string)$code);
    // Preserve original actor for audit but use effective for verification
    $auditUserId = $actingUserId;
    $effectivePinHash = (string)($effective['security_pin'] ?? '');
    $effectiveTotpEnabled = !empty($effective['two_factor_enabled']) && !empty($effective['two_factor_secret']);
    $effectiveTotpSecret = (string)($effective['two_factor_secret'] ?? '');

    // Same-request idempotence: if the central portal guard already verified this exact (user, pin, code) in this HTTP request, avoid double-consuming single-use codes
    $prev = $GLOBALS['__payhub_stepup_verified_request'] ?? null;
    if (
        is_array($prev)
        && (int)($prev['user_id'] ?? 0) === $userId
        && hash_equals((string)($prev['pin'] ?? ''), $pin)
        && hash_equals((string)($prev['code'] ?? ''), $cleanCode)
        && (!$requireTotpOnly || ($prev['method'] ?? '') === 'totp')
    ) {
        return ['ok' => true, 'error' => '', 'method' => $prev['method'] ?? 'totp'];
    }

    if (payout_approval_locked_out($email)) {
        return ['ok' => false, 'error' => 'Too many failed security verification attempts. Please wait 15 minutes before trying again.'];
    }

    if (empty($effectivePinHash)) {
        $setupPath = (($effective['role'] ?? '') === 'admin') ? 'Admin Security Settings' : 'Merchant Security Center';
        return ['ok' => false, 'error' => "Configure your 4-digit Security PIN in {$setupPath} before performing actions."];
    }

    if (!preg_match('/^\d{4}$/', $pin) || !password_verify($pin, $effectivePinHash)) {
        record_payout_approval_failure($email);
        $ev = (($effective['role'] ?? '') === 'admin') ? 'admin_stepup_failed' : 'user_stepup_failed';
        log_security_event($ev, 'Invalid 4-digit Security PIN entered during action step-up.', 'warning', $auditUserId);
        return ['ok' => false, 'error' => 'Invalid 4-digit Security PIN.'];
    }

    $hasTotp = $effectiveTotpEnabled;
    if ($requireTotpOnly && !$hasTotp) {
        return ['ok' => false, 'error' => 'Google Authenticator 2FA is mandatory for this action. Enable Google Authenticator in Security Settings first.'];
    }

    if (!preg_match('/^\d{6}$/', $cleanCode)) {
        record_payout_approval_failure($email);
        return ['ok' => false, 'error' => 'Enter a valid 6-digit Google Authenticator or Email OTP code.'];
    }

    $verifiedMethod = '';

    // 1. Try Google Authenticator TOTP if enabled on the account
    if ($hasTotp) {
        require_once __DIR__ . '/totp.php';
        $replaySlot = (int)floor(time() / 30);
        $lastUsed = $_SESSION['last_used_stepup_totp_' . $userId] ?? null;
        if (is_array($lastUsed) && ($lastUsed['code'] ?? '') === $cleanCode && (int)($lastUsed['slot'] ?? 0) >= ($replaySlot - 1)) {
            if ($requireTotpOnly) {
                record_payout_approval_failure($email);
                return ['ok' => false, 'error' => 'This Google Authenticator code was just used. Wait for the next 6-digit code and try again.'];
            }
        } elseif (TOTP::verifyCode($effectiveTotpSecret, $cleanCode)) {
            $_SESSION['last_used_stepup_totp_' . $userId] = ['code' => $cleanCode, 'slot' => $replaySlot];
            $verifiedMethod = 'totp';
        }
    }

    // 2. Try Email OTP when TOTP wasn't used and $requireTotpOnly is false (delegated to master email)
    if ($verifiedMethod === '' && !$requireTotpOnly) {
        foreach (['action_stepup', 'merchant_payout_request', 'merchant_settings_change', 'email_2fa_setup'] as $otpPurpose) {
            if (verify_otp($email, $cleanCode, $otpPurpose)) {
                $verifiedMethod = 'email_otp';
                break;
            }
        }
    }

    if ($verifiedMethod === '') {
        record_payout_approval_failure($email);
        $ev = (($effective['role'] ?? '') === 'admin') ? 'admin_stepup_failed' : 'user_stepup_failed';
        log_security_event($ev, 'Invalid or expired 6-digit 2FA / Email OTP code entered during action step-up.', 'warning', $auditUserId);
        return [
            'ok' => false,
            'error' => $requireTotpOnly
                ? 'Invalid or expired Google Authenticator code.'
                : 'Invalid or expired 6-digit Google Authenticator / Email OTP verification code.',
        ];
    }

    clear_payout_approval_failures($email);
    // Session-wide unlock: store under master id so sub-accounts share unlock within same session/request
    $GLOBALS['__payhub_stepup_verified_request'] = [
        'user_id' => $userId,
        'pin' => $pin,
        'code' => $cleanCode,
        'method' => $verifiedMethod,
        'master_id' => $masterId,
        'acting_user_id' => $auditUserId,
    ];
    // Also mirror for backward compat and session-wide master unlock
    $_SESSION['__payhub_master_stepup_unlocked'] = $masterId;
    try { $_SESSION['__payhub_stepup_unlocked_master_' . $masterId] = time(); } catch (\Throwable $e) {}
    return ['ok' => true, 'error' => '', 'method' => $verifiedMethod];
}

/**
 * Validates strong password policy across registration, staff creation, and password resets.
 */
function validate_strong_password(string $password): ?string {
    if (strlen($password) < 8) {
        return "Password must be at least 8 characters long.";
    }
    if (strlen($password) > 128) {
        return "Password must not exceed 128 characters.";
    }
    if (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9\W_]/', $password)) {
        return "Password must contain at least one uppercase letter, one lowercase letter, and one number or symbol.";
    }
    return null;
}

/**
 * Verifies Admin Security PIN + Google Authenticator TOTP / Email OTP (delegates to unified verify_user_stepup).
 * Payout approvals pass $requireTotp = true to strictly enforce Google Authenticator TOTP.
 */
function verify_admin_stepup(array $adminUser, string $pin, ?string $totpCode = null, bool $requireTotp = false): array {
    return verify_user_stepup($adminUser, $pin, $totpCode, $requireTotp);
}

/**
 * Centralized Merchant API authentication & kill-switch enforcement for all /api/* endpoints.
 * Payment collection APIs (/api/transaction/*, /api/virtual-accounts.php) require zero extra parameters
 * from compliant merchants so existing merchant websites continue receiving payments seamlessly.
 */
function authenticate_merchant_api_request(array $options = []): array {
    $requirePayoutApi = !empty($options['require_payout_api']);
    $allowUnverifiedLive = !empty($options['allow_unverified_live']);
    $allowSecuritySetupPending = !empty($options['allow_security_setup_pending']);
    $ip = getClientIp();

    // 0. Automated IP / CIDR Pool / Computer Device Firewall check
    if (function_exists('payhub_enforce_firewall')) {
        payhub_enforce_firewall();
    }

    // 1. Global Merchant API Kill-Switch (Admin controlled)
    if (getConfig('merchant_api_enabled', '1') !== '1') {
        log_security_event('api_blocked_global', 'API request rejected because global merchant_api_enabled is OFF.', 'warning');
        http_response_code(403);
        echo json_encode([
            'status' => false,
            'code' => 'MERCHANT_API_DISABLED',
            'message' => 'Merchant API access is currently disabled by platform administration.'
        ]);
        exit;
    }

    // 2. Global Payout API Kill-Switch (Admin controlled — never affects payment collection APIs)
    if ($requirePayoutApi && getConfig('payout_api_enabled', '0') !== '1') {
        log_security_event('payout_api_blocked', 'Payout API request rejected because global payout_api_enabled is OFF.', 'warning');
        http_response_code(403);
        echo json_encode([
            'status' => false,
            'code' => 'PAYOUT_API_DISABLED',
            'message' => 'API payout initiation is disabled globally by platform administration. Request payouts from the Merchant Dashboard.'
        ]);
        exit;
    }

    // 3. Per-IP brute-force protection against invalid API keys
    if (security_rate_limit_exceeded('api_auth_fail', $ip, 20, 900)) {
        http_response_code(429);
        echo json_encode(['status' => false, 'message' => 'Too many failed API authentication attempts. Try again later.']);
        exit;
    }

    // 4. Extract Authorization header cleanly & enforce strict sk_(live|test)_ format (blocks empty Bearer "")
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $auth = '';
    if (is_array($headers)) {
        foreach ($headers as $hName => $hVal) {
            if (strcasecmp((string)$hName, 'Authorization') === 0) {
                $auth = (string)$hVal;
                break;
            }
        }
    }
    if ($auth === '') {
        $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] ?? '')));
    }

    if (!preg_match('/^\s*Bearer\s+(sk_(live|test)_[A-Za-z0-9_-]{8,200})\s*$/', $auth, $matches)) {
        security_rate_limit_record('api_auth_fail', $ip);
        log_security_event('api_invalid_key', 'Missing or malformed Merchant Bearer token from IP ' . $ip, 'warning');
        http_response_code(401);
        echo json_encode(['status' => false, 'message' => 'Unauthorized: Valid Merchant Secret Key required']);
        exit;
    }

    $sk = $matches[1];
    $keyMode = strtolower($matches[2]);
    $isTestKey = ($keyMode === 'test');
    $skHash = hash('sha256', $sk);

    // 5. Lookup merchant via SHA-256 blind index (with legacy fallback) and verify decrypted key via constant-time hash_equals
    $db = Database::connect();
    $stmt = $db->prepare("SELECT * FROM users WHERE role = 'merchant' AND COALESCE(is_deleted, 0) = 0 AND (secret_key_hash = ? OR test_secret_key_hash = ? OR secret_key = ? OR test_secret_key = ?) LIMIT 3");
    $stmt->execute([$skHash, $skHash, $sk, $sk]);
    $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $merchant = null;
    foreach ($candidates as $cand) {
        $liveKey = payhub_decrypt_secret((string)($cand['secret_key'] ?? ''));
        $testKey = payhub_decrypt_secret((string)($cand['test_secret_key'] ?? ''));
        $storedLiveHash = strtolower(trim((string)($cand['secret_key_hash'] ?? '')));
        $storedTestHash = strtolower(trim((string)($cand['test_secret_key_hash'] ?? '')));

        if (!$isTestKey) {
            if ($liveKey !== '' && hash_equals($liveKey, $sk)) {
                $merchant = $cand;
                break;
            }
            if ($liveKey === '' && strlen($storedLiveHash) === 64 && hash_equals($storedLiveHash, $skHash)) {
                // Verified via 256-bit SHA-256 blind index; self-heal ciphertext under permanent vault key
                $reEnc = payhub_encrypt_secret($sk);
                try {
                    $db->prepare("UPDATE users SET secret_key = ? WHERE id = ?")->execute([$reEnc, (int)$cand['id']]);
                    $cand['secret_key'] = $reEnc;
                } catch (\Throwable $e) {}
                $merchant = $cand;
                break;
            }
        } else {
            if ($testKey !== '' && hash_equals($testKey, $sk)) {
                $merchant = $cand;
                break;
            }
            if ($testKey === '' && strlen($storedTestHash) === 64 && hash_equals($storedTestHash, $skHash)) {
                $reEnc = payhub_encrypt_secret($sk);
                try {
                    $db->prepare("UPDATE users SET test_secret_key = ? WHERE id = ?")->execute([$reEnc, (int)$cand['id']]);
                    $cand['test_secret_key'] = $reEnc;
                } catch (\Throwable $e) {}
                $merchant = $cand;
                break;
            }
        }
    }

    if (!$merchant) {
        security_rate_limit_record('api_auth_fail', $ip);
        log_security_event('api_invalid_key', 'Invalid or revoked API key presented from IP ' . $ip, 'warning');
        http_response_code(401);
        echo json_encode(['status' => false, 'message' => 'Invalid API Key']);
        exit;
    }

    // 6. Account suspension & per-merchant API switches
    if ((int)($merchant['is_suspended'] ?? 0) === 1) {
        http_response_code(403);
        echo json_encode(['status' => false, 'message' => 'Account is suspended']);
        exit;
    }

    if ((int)($merchant['api_access_enabled'] ?? 1) !== 1) {
        log_security_event('api_blocked_merchant', 'Blocked API call for merchant #' . $merchant['id'] . ' (api_access_enabled=0)', 'warning', (int)$merchant['id']);
        http_response_code(403);
        echo json_encode([
            'status' => false,
            'code' => 'MERCHANT_API_REVOKED',
            'message' => 'API access is disabled for your merchant account. Contact support.'
        ]);
        exit;
    }

    // 6b. Per-Merchant Payout API Switch (blocks ONLY /api/payout/* while keeping payment collection APIs working)
    if ($requirePayoutApi && (int)($merchant['payout_api_enabled'] ?? 0) !== 1) {
        log_security_event('payout_api_blocked_merchant', 'Blocked Payout API call for merchant #' . $merchant['id'] . ' (payout_api_enabled=0)', 'info', (int)$merchant['id']);
        http_response_code(403);
        echo json_encode([
            'status' => false,
            'code' => 'MERCHANT_PAYOUT_API_DISABLED',
            'message' => 'Payout via API is disabled for your merchant account. Please initiate payouts from your Merchant Dashboard.'
        ]);
        exit;
    }

    // 6c. Admin-Forced Security PIN + 2FA Setup Gate:
    //     When forced by Admin and the merchant has NOT set up their Security PIN + Google Auth/Email OTP,
    //     their API stops working until they complete setup in the Merchant Security Center.
    //     Read-only transaction verification (allow_security_setup_pending) remains available so downstream
    //     merchant webhook receivers can always verify already-paid transactions without HTTP 503 holds.
    if (!$allowSecuritySetupPending && merchant_security_setup_forced($merchant) && !has_completed_security_setup($merchant)) {
        http_response_code(403);
        echo json_encode([
            'status' => false,
            'code' => 'SECURITY_SETUP_REQUIRED',
            'message' => 'Action Required: Please sign in to your Merchant Dashboard and complete Security PIN + 2FA setup to reactivate API operations.'
        ]);
        exit;
    }

    // 6d. Optional Per-Merchant Server IP / CIDR Allowlist (when configured by the merchant)
    $allowedIpsRaw = trim((string)($merchant['api_allowed_ips'] ?? ''));
    if ($allowedIpsRaw !== '' && !in_array($ip, ['127.0.0.1', '::1'], true)) {
        $ipAllowed = false;
        foreach (preg_split('/[\s,;]+/', $allowedIpsRaw) ?: [] as $rule) {
            $rule = trim($rule);
            if ($rule !== '' && payhub_ip_in_cidr($ip, $rule)) {
                $ipAllowed = true;
                break;
            }
        }
        if (!$ipAllowed) {
            log_security_event('api_ip_allowlist_blocked', "Blocked API request for merchant #{$merchant['id']} from non-allowlisted IP {$ip}", 'warning', (int)$merchant['id']);
            http_response_code(403);
            echo json_encode([
                'status' => false,
                'code' => 'API_IP_NOT_ALLOWLISTED',
                'message' => 'API request denied: server IP is not in your configured API IP allowlist.'
            ]);
            exit;
        }
    }

    // 7. Live API keys strictly require KYC verification
    if (!$isTestKey && !$allowUnverifiedLive && (int)($merchant['is_kyc_verified'] ?? 0) !== 1) {
        http_response_code(403);
        echo json_encode([
            'status' => false,
            'code' => 'KYC_REQUIRED',
            'message' => 'Live API operations require approved KYC compliance.'
        ]);
        exit;
    }

    return [
        'user' => $merchant,
        'is_test' => $isTestKey,
        'secret_key' => $sk,
    ];
}

/**
 * Audited admin-authorized re-delivery of a webhook that previously failed with HTTP 503
 * (merchant hold / temporary unavailable — zero credit performed by VTU on 503).
 * Leaves standard payhub_claim_webhook_retry() invariants untouched.
 */
function payhub_claim_503_webhook_redelivery(PDO $db, $logId, $reconciled): array {
    if ($db->inTransaction()) {
        throw new RuntimeException('Retry requires a separate database transaction.');
    }
    if ($reconciled !== true || !is_int($logId) || $logId < 1) {
        throw new RuntimeException('Confirm independent reconciliation before requesting a 503 re-delivery.');
    }
    $engines = $db->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('transactions','users','webhook_logs','webhook_retry_claims')")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach (['transactions', 'users', 'webhook_logs', 'webhook_retry_claims'] as $table) {
        if (strtolower((string)($engines[$table] ?? '')) !== 'innodb') {
            throw new RuntimeException('Retry schema is unavailable; apply and verify the required InnoDB migrations.');
        }
    }
    if ((int)$db->query('SELECT @@autocommit')->fetchColumn() !== 1) {
        throw new RuntimeException('Retry requires autocommit before claiming.');
    }
    $db->beginTransaction();
    try {
        $stmt = $db->prepare("SELECT w.id, w.transaction_id, w.status AS delivery_status, w.payload, w.response, w.attempt_count, w.last_attempt_at, t.reference, t.status AS transaction_status, t.is_test, u.webhook_url, u.secret_key, u.test_secret_key FROM webhook_logs w JOIN transactions t ON w.transaction_id=t.id JOIN users u ON t.user_id=u.id WHERE w.id=? FOR UPDATE");
        $stmt->execute([$logId]);
        $delivery = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$delivery || $delivery['transaction_status'] !== 'success' || $delivery['delivery_status'] !== 'failed') {
            throw new RuntimeException('Only a linked failed HTTP 503 delivery for a successful payment can be re-sent.');
        }
        $ack = $db->prepare("SELECT id FROM webhook_logs WHERE transaction_id=? AND status='success' LIMIT 1");
        $ack->execute([(int)$delivery['transaction_id']]);
        if ($ack->fetchColumn() !== false) {
            throw new RuntimeException('This payment already has an acknowledged delivery; do not replay it.');
        }
        $claimStmt = $db->prepare('SELECT log_id, state, http_code FROM webhook_retry_claims WHERE transaction_id=? FOR UPDATE');
        $claimStmt->execute([(int)$delivery['transaction_id']]);
        $existingClaim = $claimStmt->fetch(PDO::FETCH_ASSOC);
        $respText = trim((string)($delivery['response'] ?? ''));
        $is503 = ($existingClaim && (int)($existingClaim['http_code'] ?? 0) === 503) || strpos($respText, 'HTTP 503') === 0;
        if (!$existingClaim || ($existingClaim['state'] ?? '') !== 'unknown' || !$is503) {
            throw new RuntimeException('Only an HTTP 503 hold delivery in unknown state is eligible for 503 re-delivery.');
        }
        $payload = (string)$delivery['payload'];
        $data = json_decode($payload, true);
        if (!is_array($data) || ($data['data']['reference'] ?? null) !== $delivery['reference']) {
            throw new RuntimeException('Stored payload does not match this transaction.');
        }
        $url = (string)$delivery['webhook_url'];
        $parts = parse_url($url);
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new RuntimeException('Retry requires a valid canonical HTTPS merchant endpoint.');
        }
        $signature = payhub_merchant_webhook_signature($payload, $delivery, $delivery['is_test'] ?? null);
        if ($signature === '') {
            throw new RuntimeException('Webhook signing refused: check mode-specific merchant key and payload domain.');
        }
        $token = bin2hex(random_bytes(32));
        $reclaim = $db->prepare("UPDATE webhook_retry_claims SET log_id=?, claim_token=?, state='attempting', http_code=NULL, completed_at=NULL, endpoint_sha256=?, prior_response=?, prior_status=?, prior_attempt_count=?, prior_last_attempt_at=? WHERE transaction_id=? AND state='unknown'");
        $reclaim->execute([$logId, $token, hash('sha256', $url), $delivery['response'], $delivery['delivery_status'], $delivery['attempt_count'], $delivery['last_attempt_at'], (int)$delivery['transaction_id']]);
        if ($reclaim->rowCount() !== 1) {
            throw new RuntimeException('Could not reserve 503 re-delivery claim.');
        }
        $updLog = $db->prepare('UPDATE webhook_logs SET attempt_count=COALESCE(attempt_count,0)+1, last_attempt_at=CURRENT_TIMESTAMP WHERE id=? AND transaction_id=?');
        $updLog->execute([$logId, (int)$delivery['transaction_id']]);
        $db->commit();
        return ['delivery' => $delivery, 'token' => $token, 'signature' => $signature];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Validates merchant webhook URLs against SSRF (blocks loopback, private, link-local, metadata IPs).
 */
function safe_webhook_url(string $url, bool $requireHttps = true): string {
    $url = trim($url);
    if ($url === '' || strlen($url) > 255 || preg_match('/[\x00-\x20\x7f]/', $url)) {
        return '';
    }
    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
        return '';
    }
    $scheme = strtolower((string)$parts['scheme']);
    if ($requireHttps && $scheme !== 'https') {
        return '';
    }
    if (!$requireHttps && !in_array($scheme, ['http', 'https'], true)) {
        return '';
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return '';
    }

    $host = strtolower(trim((string)$parts['host'], '[]'));
    if (
        $host === 'localhost'
        || str_ends_with($host, '.localhost')
        || str_ends_with($host, '.local')
        || str_ends_with($host, '.internal')
        || $host === 'metadata.google.internal'
    ) {
        return '';
    }

    // Direct IP literal check
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return '';
        }
        return $url;
    }

    // Best-effort DNS resolution check against private/reserved IP targets
    if (function_exists('gethostbynamel')) {
        $resolved = @gethostbynamel($host);
        if (is_array($resolved)) {
            foreach ($resolved as $ip) {
                if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return '';
                }
            }
        }
    }

    return $url;
}

/**
 * Secure file upload helper: enforces finfo real MIME detection, deep Antivirus/Antimalware inspection,
 * Content Disarm & Reconstruction (CDR) pixel re-encoding for images, strict canonical extensions,
 * file size limits, and cryptographically random filenames (blocking .php / virus / polyglot RCE).
 */
function secure_upload_file(
    array $file,
    string $destDir,
    string $prefix = 'upload',
    array $allowedMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'],
    int $maxBytes = 5242880,
    ?string &$errorOut = null
): ?string {
    $errorOut = null;
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $errorOut = 'File upload failed or no file was selected.';
        return null;
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        $mb = round($maxBytes / 1048576, 1);
        $errorOut = "File size must be between 1 byte and {$mb} MB.";
        return null;
    }

    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_file($tmpPath) || (PHP_SAPI !== 'cli' && !is_uploaded_file($tmpPath))) {
        $errorOut = 'Invalid uploaded file stream.';
        return null;
    }

    $origName = (string)($file['name'] ?? '');
    $mime = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = strtolower((string)finfo_file($finfo, $tmpPath));
            finfo_close($finfo);
        }
    }
    if ($mime === '' && function_exists('mime_content_type')) {
        $mime = strtolower((string)@mime_content_type($tmpPath));
    }
    if ($mime === 'image/jpg') {
        $mime = 'image/jpeg';
    }

    if (!isset($allowedMimes[$mime])) {
        @unlink($tmpPath);
        $errorOut = 'Unsupported or unsafe file format (' . htmlspecialchars($mime ?: 'unknown', ENT_QUOTES, 'UTF-8') . ').';
        return null;
    }

    // Deep Server-Side Antivirus / Antimalware Scan BEFORE writing to disk
    $avScan = payhub_antimalware_scan_file($tmpPath, $mime, $origName);
    if (!$avScan['clean']) {
        @unlink($tmpPath);
        log_security_event(
            'malware_upload_blocked',
            'Antivirus blocked infected upload (' . $avScan['signature'] . ') in "' . substr($origName, 0, 120) . '": ' . $avScan['reason'],
            'critical'
        );
        $errorOut = $avScan['reason'];
        return null;
    }

    // Extra structural validation for raster images
    if (strpos($mime, 'image/') === 0 && function_exists('getimagesize')) {
        $imgInfo = @getimagesize($tmpPath);
        if (!$imgInfo || empty($imgInfo[0]) || empty($imgInfo[1])) {
            @unlink($tmpPath);
            $errorOut = 'Uploaded file is not a valid image.';
            return null;
        }
    }

    if (!is_dir($destDir) && !@mkdir($destDir, 0755, true)) {
        $errorOut = 'Upload storage directory is unavailable.';
        return null;
    }

    $safePrefix = preg_replace('/[^A-Za-z0-9_-]/', '', $prefix) ?: 'file';
    $ext = $allowedMimes[$mime];
    $filename = $safePrefix . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
    $targetPath = rtrim($destDir, '/\\') . '/' . $filename;

    // Content Disarm & Reconstruction (CDR) for images strips 100% of EXIF, metadata chunks, and steganographic trailers
    if (strpos($mime, 'image/') === 0) {
        $saved = payhub_reconstruct_clean_image($tmpPath, $targetPath, $mime);
    } else {
        $saved = (PHP_SAPI === 'cli' && !is_uploaded_file($tmpPath))
            ? @copy($tmpPath, $targetPath)
            : @move_uploaded_file($tmpPath, $targetPath);
    }

    if (!$saved) {
        @unlink($tmpPath);
        $errorOut = 'Could not save uploaded file securely.';
        return null;
    }
    @chmod($targetPath, 0644);
    return $filename;
}

function sendEmail($to, $subject, $body, array $options = []) {
    $to = trim((string)$to);
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        error_log("sendEmail: skipped invalid recipient address '{$to}'");
        return false;
    }

    $smtp_host = trim((string)getConfig('smtp_host'));
    $smtp_port = trim((string)getConfig('smtp_port'));
    $smtp_user = trim((string)getConfig('smtp_user'));
    $smtp_pass = (string)getConfig('smtp_pass');
    $smtp_from = trim((string)getConfig('smtp_from'));
    $site_name = str_replace(["\r", "\n"], '', trim((string)getConfig('site_name', 'Payhub')));
    if ($site_name === '') {
        $site_name = 'Payhub';
    }
    $logo = getConfig('site_logo');

    $replyTo = trim((string)($options['reply_to'] ?? ''));
    if ($replyTo !== '' && !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
        $replyTo = '';
    }
    $replyToName = str_replace(["\r", "\n"], '', trim((string)($options['reply_to_name'] ?? '')));
    $cleanSubject = str_replace(["\r", "\n"], ' ', (string)$subject);

    // Development Fallback: Log email instead of sending if email_mock_mode is enabled
    if (getConfig('email_mock_mode') === '1') {
        if (isset($GLOBALS['__payhub_mock_emails']) && is_array($GLOBALS['__payhub_mock_emails'])) {
            $GLOBALS['__payhub_mock_emails'][] = [
                'to' => $to,
                'subject' => $cleanSubject,
                'body' => $body,
                'options' => $options,
            ];
        }
        error_log("sendEmail (MOCKED) to {$to}: [{$cleanSubject}] " . strip_tags((string)$body));
        return true;
    }

    $smtpUserIsEmail = ($smtp_user !== '' && filter_var($smtp_user, FILTER_VALIDATE_EMAIL));

    // Resolve a valid From address. Replace the installer's placeholder noreply@payhub.com
    // when a real mailbox is configured in smtp_user so strict SMTP servers (cPanel/Exim) do not reject MAIL FROM.
    if (
        $smtp_from === ''
        || !filter_var($smtp_from, FILTER_VALIDATE_EMAIL)
        || (strcasecmp($smtp_from, 'noreply@payhub.com') === 0 && $smtpUserIsEmail)
    ) {
        if ($smtpUserIsEmail) {
            $smtp_from = $smtp_user;
        } else {
            $rawHost = preg_replace('/:\d+$/', '', strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? ''))));
            $fallbackCandidate = ($rawHost !== '' && strpos($rawHost, '.') !== false)
                ? ('noreply@' . $rawHost)
                : 'noreply@payhub.com';
            $smtp_from = filter_var($fallbackCandidate, FILTER_VALIDATE_EMAIL) ? $fallbackCandidate : 'noreply@payhub.com';
        }
    }

    $safe_site_name = htmlspecialchars($site_name, ENT_QUOTES, 'UTF-8');

    // Resolve brand logo: custom upload or default brand asset — always use website logo (PAYHUB/uploads/logo.png) if available
    $resolved_logo_url = '';
    $defaultLogoPath = dirname(__DIR__) . '/uploads/logo.png';
    $defaultLogoWhite = dirname(__DIR__) . '/uploads/payhub-logo-white.png';
    if ($logo && file_exists(dirname(__DIR__) . '/uploads/' . $logo)) {
        $resolved_logo_url = htmlspecialchars(BASE_URL . 'uploads/' . rawurlencode($logo), ENT_QUOTES, 'UTF-8');
    } elseif (file_exists($defaultLogoPath)) {
        $resolved_logo_url = htmlspecialchars(BASE_URL . 'uploads/logo.png', ENT_QUOTES, 'UTF-8');
    } elseif (file_exists($defaultLogoWhite)) {
        $resolved_logo_url = htmlspecialchars(BASE_URL . 'uploads/payhub-logo-white.png', ENT_QUOTES, 'UTF-8');
    } elseif (file_exists(dirname(__DIR__) . '/assets/img/logo.png')) {
        $resolved_logo_url = htmlspecialchars(BASE_URL . 'assets/img/logo.png', ENT_QUOTES, 'UTF-8');
    } elseif (file_exists(dirname(__DIR__) . '/assets/logo.png')) {
        $resolved_logo_url = htmlspecialchars(BASE_URL . 'assets/logo.png', ENT_QUOTES, 'UTF-8');
    }

    if ($resolved_logo_url !== '') {
        // Larger logo for email clarity — matches header branding enlargement (h-20+ on site)
        $logo_html = "<img src='{$resolved_logo_url}' alt='{$safe_site_name}' style='height:56px;max-width:260px;width:auto;display:block;border:0;outline:none;'>";
    } else {
        $logo_html = "
            <table role='presentation' border='0' cellpadding='0' cellspacing='0'>
                <tr>
                    <td style='vertical-align:middle;padding-right:12px;'>
                        <div style='width:38px;height:38px;border-radius:12px;background:linear-gradient(135deg,#10b981 0%,#06b6d4 100%);color:#ffffff;font-size:18px;font-weight:900;text-align:center;line-height:38px;box-shadow:0 4px 12px rgba(16,185,129,0.3);'>&#9830;</div>
                    </td>
                    <td style='vertical-align:middle;'>
                        <span style='font-family:-apple-system,BlinkMacSystemFont,\"Segoe UI\",Roboto,sans-serif;font-size:20px;font-weight:800;letter-spacing:-0.4px;color:#f8fafc;'>{$safe_site_name}</span>
                    </td>
                </tr>
            </table>";
    }

    $modern_body = "
    <!DOCTYPE html>
    <html lang='en'>
    <head>
        <meta charset='UTF-8'>
        <meta name='viewport' content='width=device-width, initial-scale=1.0'>
        <title>" . htmlspecialchars($cleanSubject, ENT_QUOTES, 'UTF-8') . "</title>
    </head>
    <body style='margin:0;padding:0;background-color:#070b14;font-family:-apple-system,BlinkMacSystemFont,\"Segoe UI\",Roboto,Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased;color:#e2e8f0;'>
        <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='100%' style='background-color:#070b14;padding:40px 16px;'>
            <tr>
                <td align='center'>
                    <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='100%' style='max-width:600px;background-color:#0f172a;border-radius:24px;border:1px solid #1e293b;overflow:hidden;box-shadow:0 20px 40px -15px rgba(0,0,0,0.5);'>
                        <!-- Top Glowing Crypto Accent Bar -->
                        <tr>
                            <td height='3' style='background:linear-gradient(90deg,#10b981 0%,#06b6d4 50%,#6366f1 100%);font-size:0;line-height:0;'>&nbsp;</td>
                        </tr>
                        <!-- Header with Logo and Verified Badge -->
                        <tr>
                            <td style='padding:32px 36px 24px;border-bottom:1px solid #1e293b;'>
                                <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='100%'>
                                    <tr>
                                        <td align='left' style='vertical-align:middle;'>
                                            {$logo_html}
                                        </td>
                                        <td align='right' style='vertical-align:middle;'>
                                            <span style='display:inline-block;padding:5px 12px;border-radius:9999px;background:rgba(16,185,129,0.12);border:1px solid rgba(16,185,129,0.3);color:#34d399;font-size:11px;font-weight:700;letter-spacing:0.5px;text-transform:uppercase;'>Verified Gateway</span>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                        <!-- Email Body Content -->
                        <tr>
                            <td style='padding:36px;font-size:15px;line-height:1.7;color:#cbd5e1;'>
                                {$body}
                            </td>
                        </tr>
                        <!-- Security Transmission Callout -->
                        <tr>
                            <td style='padding:0 36px 32px;'>
                                <div style='padding:14px 18px;border-radius:14px;background:#090d16;border:1px solid #1e293b;'>
                                    <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='100%'>
                                        <tr>
                                            <td width='26' style='vertical-align:middle;font-size:16px;'>&#128274;</td>
                                            <td style='vertical-align:middle;padding-left:10px;font-size:12px;color:#94a3b8;font-weight:500;'>
                                                256-Bit Cryptographically Signed &amp; Verified Delivery
                                            </td>
                                        </tr>
                                    </table>
                                </div>
                            </td>
                        </tr>
                        <!-- Footer -->
                        <tr>
                            <td style='padding:24px 36px 36px;border-top:1px solid #1e293b;background-color:#0b1120;text-align:center;'>
                                <div style='font-size:11px;font-weight:700;color:#64748b;letter-spacing:1px;text-transform:uppercase;margin-bottom:12px;'>
                                    BTC &bull; ETH &bull; USDT &bull; LTC &bull; BCH &bull; FIAT NGN
                                </div>
                                <div style='font-size:12px;color:#64748b;line-height:1.6;margin-bottom:8px;'>
                                    &copy; " . date('Y') . " {$safe_site_name}. Non-Custodial Cryptocurrency &amp; Fiat Infrastructure.
                                </div>
                                <div style='font-size:11px;color:#475569;'>
                                    Never share your security PIN, passwords, or recovery seeds with anyone.
                                </div>
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>
    </body>
    </html>";

    if ($smtp_host === '' || $smtp_user === '') {
        $headers = "MIME-Version: 1.0\r\nContent-type:text/html;charset=UTF-8\r\nFrom: {$site_name} <{$smtp_from}>\r\n";
        if ($replyTo !== '') {
            $headers .= ($replyToName !== '' ? "Reply-To: {$replyToName} <{$replyTo}>\r\n" : "Reply-To: {$replyTo}\r\n");
        }
        $result = @mail($to, $cleanSubject, $modern_body, $headers);
        if (!$result) {
            $last_error = error_get_last();
            error_log("sendEmail: PHP mail() failed sending to {$to}. Error: " . ($last_error['message'] ?? 'Unknown error'));
        }
        return (bool)$result;
    }

    $scheme = '';
    $normalizedHost = $smtp_host;
    if (preg_match('#^(ssl|tls)://(.+)$#i', $smtp_host, $m)) {
        $scheme = strtolower($m[1]);
        $normalizedHost = trim($m[2]);
    }
    $port = (int)$smtp_port > 0 ? (int)$smtp_port : ($scheme === 'ssl' ? 465 : 587);

    $attemptSmtpSend = function ($fromAddress) use (
        $normalizedHost,
        $scheme,
        $port,
        $smtp_user,
        $smtp_pass,
        $site_name,
        $to,
        $replyTo,
        $replyToName,
        $cleanSubject,
        $modern_body
    ) {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->CharSet  = 'UTF-8';
        $mail->Timeout  = 15;
        $mail->Host     = $normalizedHost;
        $mail->SMTPAuth = true;
        $mail->Username = $smtp_user;
        $mail->Password = $smtp_pass;
        if ($scheme === 'ssl' || $port === 465) {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($scheme === 'tls' || $port === 587) {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            $mail->SMTPSecure  = '';
            $mail->SMTPAutoTLS = true;
        }
        $mail->Port = $port;
        $mail->setFrom($fromAddress, $site_name);
        $mail->addAddress($to);
        if ($replyTo !== '') {
            $mail->addReplyTo($replyTo, $replyToName);
        }
        $mail->isHTML(true);
        $mail->Subject = $cleanSubject;
        $mail->Body    = $modern_body;
        $mail->AltBody = trim(strip_tags(preg_replace('/<br\s*\/?>/i', "\n", (string)$modern_body)));
        $mail->send();
        return true;
    };

    try {
        return $attemptSmtpSend($smtp_from);
    } catch (\Throwable $e) {
        // Retry once with authenticated smtp_user as From if a custom From address was rejected by the SMTP server.
        if ($smtpUserIsEmail && strcasecmp($smtp_from, $smtp_user) !== 0) {
            try {
                return $attemptSmtpSend($smtp_user);
            } catch (\Throwable $retryErr) {
                error_log("sendEmail: SMTP error sending to {$to} (retry with smtp_user failed): " . $retryErr->getMessage());
                return false;
            }
        }
        error_log("sendEmail: SMTP error sending to {$to}: " . $e->getMessage());
        return false;
    }
}

/**
 * Email address(es) that should receive administrative notifications.
 * Resolves configured admin/support notification email(s), active admin user accounts,
 * and valid SMTP mailbox fallbacks — deduplicated and validated.
 */
function getAdminEmails() {
    $emails = [];
    $addParsedList = function ($raw) use (&$emails) {
        if (!is_string($raw) || trim($raw) === '') {
            return;
        }
        $parts = preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($parts as $part) {
            $candidate = strtolower(trim($part));
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                $emails[] = $candidate;
            }
        }
    };

    $addParsedList((string)getConfig('admin_email', ''));
    $addParsedList((string)getConfig('support_email', ''));

    try {
        $db = Database::connect();
        try {
            $rows = $db->query("SELECT email FROM users WHERE role = 'admin' AND (is_deleted = 0 OR is_deleted IS NULL)")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $inner) {
            $rows = $db->query("SELECT email FROM users WHERE role = 'admin'")->fetchAll(PDO::FETCH_ASSOC);
        }
        foreach ($rows as $r) {
            $addr = strtolower(trim((string)($r['email'] ?? '')));
            if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                $emails[] = $addr;
            }
        }
    } catch (\Throwable $e) {
        error_log("getAdminEmails: " . $e->getMessage());
    }

    $smtpUser = strtolower(trim((string)getConfig('smtp_user', '')));
    if ($smtpUser !== '' && filter_var($smtpUser, FILTER_VALIDATE_EMAIL)) {
        $emails[] = $smtpUser;
    }

    if (empty($emails)) {
        $smtpFrom = strtolower(trim((string)getConfig('smtp_from', '')));
        if ($smtpFrom !== '' && strcasecmp($smtpFrom, 'noreply@payhub.com') !== 0 && filter_var($smtpFrom, FILTER_VALIDATE_EMAIL)) {
            $emails[] = $smtpFrom;
        }
    }

    return array_values(array_unique($emails));
}

/**
 * Send an email notification to all platform administrators (best-effort).
 */
function notifyAdmins($subject, $body, array $options = []) {
    $sent = false;
    try {
        $recipients = getAdminEmails();
        if (empty($recipients)) {
            error_log("notifyAdmins: no valid admin email recipients configured for subject '{$subject}'");
            return false;
        }
        foreach ($recipients as $email) {
            try {
                if (sendEmail($email, $subject, $body, $options)) {
                    $sent = true;
                }
            } catch (\Throwable $inner) {
                error_log("notifyAdmins: error sending to {$email}: " . $inner->getMessage());
            }
        }
    } catch (\Throwable $e) {
        error_log("notifyAdmins: " . $e->getMessage());
    }
    return $sent;
}

/**
 * Sends a structured support ticket notification (new request or any reply) to the admin email(s).
 */
function notifySupportTicketAdmins(array $ticketData) {
    try {
        $event = (string)($ticketData['event'] ?? 'new_ticket');
        $ticketId = (int)($ticketData['ticket_id'] ?? 0);
        $subjectText = trim((string)($ticketData['subject'] ?? '(No subject)'));
        if ($subjectText === '') {
            $subjectText = '(No subject)';
        }
        $priority = strtolower(trim((string)($ticketData['priority'] ?? 'medium')));
        $status = strtolower(trim((string)($ticketData['status'] ?? 'open')));
        $merchantName = trim((string)($ticketData['merchant_name'] ?? ''));
        $merchantEmail = trim((string)($ticketData['merchant_email'] ?? ''));
        $senderName = trim((string)($ticketData['sender_name'] ?? ''));
        $message = (string)($ticketData['message'] ?? '');

        if ($merchantName === '') {
            $merchantName = $merchantEmail !== '' ? $merchantEmail : 'Merchant';
        }

        $ticketLabel = $ticketId > 0 ? ('#' . $ticketId) : 'New';
        if ($event === 'merchant_reply') {
            $emailSubject = "[Ticket {$ticketLabel}] New Reply: {$subjectText}";
            $heading = "New Reply on Support Ticket {$ticketLabel}";
            $subtext = 'A merchant added a new reply to an existing support ticket.';
        } elseif ($event === 'admin_reply') {
            $emailSubject = "[Ticket {$ticketLabel}] Support Reply: {$subjectText}";
            $heading = "Support Reply on Ticket {$ticketLabel}";
            $subtext = 'A support team reply was posted on this ticket.';
        } else {
            $emailSubject = "[Ticket {$ticketLabel}] New Support Ticket: {$subjectText}";
            $heading = "New Support Ticket {$ticketLabel}";
            $subtext = 'A new support ticket has been submitted and awaits attention.';
        }

        $safeHeading = htmlspecialchars($heading, ENT_QUOTES, 'UTF-8');
        $safeSubtext = htmlspecialchars($subtext, ENT_QUOTES, 'UTF-8');
        $safeTicketLabel = htmlspecialchars($ticketLabel, ENT_QUOTES, 'UTF-8');
        $safeSubject = htmlspecialchars($subjectText, ENT_QUOTES, 'UTF-8');
        $safeMerchantName = htmlspecialchars($merchantName, ENT_QUOTES, 'UTF-8');
        $safeMerchantEmail = htmlspecialchars($merchantEmail, ENT_QUOTES, 'UTF-8');
        $safePriority = htmlspecialchars(ucfirst($priority !== '' ? $priority : 'medium'), ENT_QUOTES, 'UTF-8');
        $statusDisplay = in_array($status, ['pending', 'processing'], true) ? 'In progress' : ucfirst($status !== '' ? $status : 'open');
        $safeStatus = htmlspecialchars($statusDisplay, ENT_QUOTES, 'UTF-8');
        $safeSender = htmlspecialchars($senderName, ENT_QUOTES, 'UTF-8');
        $safeMessage = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
        $inboxUrl = htmlspecialchars(BASE_URL . 'admin/tickets.php' . ($ticketId > 0 ? ('?q=' . rawurlencode($subjectText)) : ''), ENT_QUOTES, 'UTF-8');

        $merchantDisplay = ($merchantEmail !== '' && strcasecmp($merchantName, $merchantEmail) !== 0)
            ? "{$safeMerchantName} &lt;{$safeMerchantEmail}&gt;"
            : $safeMerchantName;

        $senderRow = '';
        if ($event === 'admin_reply' && $senderName !== '') {
            $senderRow = "<tr><td style='padding: 6px 0; color: #64748b; font-weight: 600; width: 120px;'>Replied By</td><td style='padding: 6px 0; color: #0f172a; font-weight: 600;'>{$safeSender}</td></tr>";
        }

        $body = "
            <h2 style='margin: 0 0 8px; color: #0f172a; font-size: 20px;'>{$safeHeading}</h2>
            <p style='margin: 0 0 20px; color: #64748b; font-size: 14px;'>{$safeSubtext}</p>
            <table role='presentation' cellspacing='0' cellpadding='0' style='width: 100%; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 14px; padding: 16px; margin-bottom: 20px; font-size: 14px;'>
                <tr><td style='padding: 6px 0; color: #64748b; font-weight: 600; width: 120px;'>Ticket</td><td style='padding: 6px 0; color: #0f172a; font-weight: 700;'>{$safeTicketLabel}</td></tr>
                <tr><td style='padding: 6px 0; color: #64748b; font-weight: 600;'>Subject</td><td style='padding: 6px 0; color: #0f172a; font-weight: 600;'>{$safeSubject}</td></tr>
                <tr><td style='padding: 6px 0; color: #64748b; font-weight: 600;'>Merchant</td><td style='padding: 6px 0; color: #0f172a;'>{$merchantDisplay}</td></tr>
                <tr><td style='padding: 6px 0; color: #64748b; font-weight: 600;'>Priority</td><td style='padding: 6px 0; color: #0f172a;'>{$safePriority}</td></tr>
                <tr><td style='padding: 6px 0; color: #64748b; font-weight: 600;'>Status</td><td style='padding: 6px 0; color: #0f172a;'>{$safeStatus}</td></tr>
                {$senderRow}
            </table>
            <div style='background: #ffffff; border: 1px solid #e2e8f0; border-left: 4px solid #4f46e5; border-radius: 12px; padding: 16px 18px; margin-bottom: 24px;'>
                <div style='font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: #64748b; margin-bottom: 8px;'>Message</div>
                <div style='color: #1e293b; font-size: 15px; line-height: 1.6;'>{$safeMessage}</div>
            </div>
            <p style='margin: 0;'>
                <a href='{$inboxUrl}' style='display: inline-block; background-color: #4f46e5; color: #ffffff; text-decoration: none; font-weight: 700; font-size: 14px; padding: 12px 22px; border-radius: 12px;'>Open Support Inbox</a>
            </p>";

        $options = [];
        if ($merchantEmail !== '' && filter_var($merchantEmail, FILTER_VALIDATE_EMAIL)) {
            $options['reply_to'] = $merchantEmail;
            $options['reply_to_name'] = $merchantName;
        }

        return notifyAdmins($emailSubject, $body, $options);
    } catch (\Throwable $e) {
        error_log("notifySupportTicketAdmins: " . $e->getMessage());
        return false;
    }
}

/**
 * Portal-wide Security Guard:
 *  1. Enforces the Automated IP / CIDR Pool / Computer Device Firewall on every request.
 *  2. Enforces Admin-Forced Security PIN + 2FA setup lockdown across ALL merchant pages (even those that don't call requireCompliance).
 *  3. Enforces Security PIN + Google Authenticator / Email OTP step-up on ALL state-changing POST actions
 *     across ALL Admin and Merchant portal pages.
 */
function payhub_enforce_portal_security_guard(): void {
    try {
    if (PHP_SAPI === 'cli' || !isInstalled()) {
        return;
    }

    payhub_enforce_firewall();

    $scriptPath = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $scriptBase = basename($scriptPath);
    $isAdminArea = (strpos($scriptPath, '/admin/') !== false);
    $isMerchantArea = (strpos($scriptPath, '/merchant/') !== false);

    if (!$isAdminArea && !$isMerchantArea) {
        return;
    }

    $authUser = getAuthUser();
    if (!$authUser) {
        return;
    }

    if (empty($_SESSION['admin_id']) && function_exists('payhub_record_user_device_activity')) {
        payhub_record_user_device_activity((int)$authUser['id']);
    }

    $postAction = (string)($_POST['action'] ?? '');

    // Allow impersonating admin to exit back to their admin session cleanly
    if ($isAdminArea && $scriptBase === 'merchants.php' && $postAction === 'exit_impersonation') {
        return;
    }

    // 1. Forced Merchant Security Setup Lockdown:
    //    Blocks ALL portal navigation & changes until Security PIN + Google Auth / Email OTP are configured.
    if (($authUser['role'] ?? '') === 'merchant' && merchant_security_setup_forced($authUser) && !has_completed_security_setup($authUser)) {
        if ($scriptBase !== 'security.php') {
            $_SESSION['security_setup_notice'] = 'Mandatory Security Upgrade: Configure your 4-digit Security PIN and Google Authenticator / Email OTP 2FA to unlock your account and API.';
            redirect(BASE_URL . 'merchant/security.php?setup_required=1');
        }
    }

    // 2. Universal Step-Up Verification on ALL Admin & Merchant POST Actions
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }

    // Read-only / OTP-dispatch / initial-enrollment exemptions
    if ($isAdminArea && $scriptBase === 'reporting-mode.php') {
        return;
    }
    if (in_array($postAction, ['send_payout_otp', 'send_settings_otp', 'send_stepup_otp', 'send_email_2fa_setup_otp'], true)) {
        return;
    }
    if ($scriptBase === 'security.php' && !has_completed_security_setup($authUser)) {
        return;
    }

    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        log_security_event('csrf_failed', "Blocked POST with invalid CSRF token on {$scriptBase}", 'warning', (int)$authUser['id']);
        $GLOBALS['__payhub_stepup_flash_error'] = 'Security session token expired or invalid. Please reload the page and try again.';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        $_FILES = [];
        return;
    }

    $pin = trim((string)($_POST['stepup_pin'] ?? ($_POST['security_pin'] ?? '')));
    $code = trim((string)($_POST['stepup_code'] ?? ($_POST['totp_code'] ?? ($_POST['auth_code'] ?? ($_POST['otp_code'] ?? '')))));

    // Session-wide delegated unlock: if master already unlocked within 20 min (1200s), trust without re-prompting — continuous save grace
    try {
        $eff = payhub_effective_security_user($authUser);
        $mid = (int)($eff['id'] ?? $authUser['id']);
        $unlockKey = '__payhub_stepup_unlocked_master_' . $mid;
        $unlockedAt = (int)($_SESSION[$unlockKey] ?? 0);
        if ($unlockedAt > 0 && (time() - $unlockedAt) < 1200) {
            // Session has valid delegated master unlock — skip re-verification for this sensitive POST
            $GLOBALS['__payhub_stepup_verified_request'] = [
                'user_id' => $mid,
                'pin' => '__session_unlocked__',
                'code' => '__session_unlocked__',
                'method' => 'session_master_unlock',
                'master_id' => $mid,
            ];
            return;
        }
    } catch (\Throwable $e) {}
    $stepCheck = verify_user_stepup($authUser, $pin, $code, false);
    if (!$stepCheck['ok']) {
        $GLOBALS['__payhub_stepup_flash_error'] = $stepCheck['error'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        $_FILES = [];
    }
    } catch (Throwable $e) { error_log('[PayHub] portal guard inner error: '.$e->getMessage()); }
}

/**
 * Permanently, securely, and atomically purges a merchant account (`role = 'merchant'`) and all dependent child records and files.
 * Completely wipes everything about the merchant: sub-accounts, transactions, invoices, payouts, tickets, disputes,
 * KYC documents and uploaded files on disk, authentication tokens, and rate-limit records.
 * Never touches `role = 'admin'` accounts.
 */
function payhub_permanently_delete_merchant(PDO $db, int $merchantId): bool {
    if ($merchantId <= 0) {
        return false;
    }
    $chk = $db->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
    $chk->execute([$merchantId]);
    $row = $chk->fetch(PDO::FETCH_ASSOC);
    if (!$row || ($row['role'] ?? '') !== 'merchant') {
        return false;
    }

    $merchantEmail = (string)($row['email'] ?? '');

    $ownTx = !$db->inTransaction();
    if ($ownTx) {
        $db->beginTransaction();
    }

    try {
        // 1. Recursively wipe any sub-accounts belonging to this merchant
        try {
            $subStmt = $db->prepare("SELECT id FROM users WHERE parent_id = ? AND role = 'merchant'");
            $subStmt->execute([$merchantId]);
            $subIds = array_map('intval', $subStmt->fetchAll(PDO::FETCH_COLUMN, 0) ?: []);
            foreach ($subIds as $sId) {
                if ($sId > 0 && $sId !== $merchantId) {
                    payhub_permanently_delete_merchant($db, $sId);
                }
            }
            $db->prepare("UPDATE users SET parent_id = NULL WHERE parent_id = ?")->execute([$merchantId]);
        } catch (\Throwable $e) {}

        // 2. Wipe uploaded KYC and dispute files on disk
        $uploadsDir = dirname(__DIR__) . '/uploads';
        $fileCols = ['certificate_path', 'id_card_path', 'business_address_proof_path', 'liveliness_path'];
        foreach ($fileCols as $fc) {
            $fn = basename((string)($row[$fc] ?? ''));
            if ($fn !== '' && !in_array($fn, ['logo.png', 'payhub-logo.png', 'payhub-logo-transparent.png', 'payhub-logo-white.png', '.htaccess'], true)) {
                $filePath = $uploadsDir . '/' . $fn;
                if (is_file($filePath)) {
                    @unlink($filePath);
                }
            }
        }
        try {
            $dspStmt = $db->prepare("SELECT evidence_path FROM disputes WHERE user_id = ?");
            $dspStmt->execute([$merchantId]);
            foreach ($dspStmt->fetchAll(PDO::FETCH_COLUMN, 0) ?: [] as $evPath) {
                $fn = basename((string)$evPath);
                if ($fn !== '' && !in_array($fn, ['logo.png', 'payhub-logo.png', '.htaccess'], true)) {
                    $filePath = $uploadsDir . '/' . $fn;
                    if (is_file($filePath)) {
                        @unlink($filePath);
                    }
                }
            }
        } catch (\Throwable $e) {}

        // 3. Clean up transaction-dependent records first so foreign keys never block transaction cleanup
        try {
            $txStmt = $db->prepare("SELECT id FROM transactions WHERE user_id = ?");
            $txStmt->execute([$merchantId]);
            $txIds = array_map('intval', $txStmt->fetchAll(PDO::FETCH_COLUMN, 0) ?: []);
            if (!empty($txIds)) {
                $txPh = implode(',', array_fill(0, count($txIds), '?'));
                foreach (['transaction_timeline', 'disputes', 'webhook_retry_claims', 'webhook_initial_claims', 'transaction_reversals'] as $txChildTbl) {
                    try {
                        $db->prepare("DELETE FROM {$txChildTbl} WHERE transaction_id IN ({$txPh})")->execute($txIds);
                    } catch (\Throwable $e) {}
                }
                // Best-effort cleanup of webhook_logs (skip individual rows if pinned by immutable audit FK)
                try {
                    $db->prepare("DELETE FROM webhook_logs WHERE transaction_id IN ({$txPh})")->execute($txIds);
                } catch (\Throwable $e) {}
            }
        } catch (\Throwable $e) {}

        // 4. Clean up ticket messages for merchant's tickets
        try {
            $tkStmt = $db->prepare("SELECT id FROM tickets WHERE user_id = ?");
            $tkStmt->execute([$merchantId]);
            $tkIds = array_map('intval', $tkStmt->fetchAll(PDO::FETCH_COLUMN, 0) ?: []);
            if (!empty($tkIds)) {
                $tkPh = implode(',', array_fill(0, count($tkIds), '?'));
                $db->prepare("DELETE FROM ticket_messages WHERE ticket_id IN ({$tkPh})")->execute($tkIds);
            }
        } catch (\Throwable $e) {}

        // 5. Clean up staff users associated with merchant's staff roles
        try {
            $stfStmt = $db->prepare("SELECT id FROM staff_roles WHERE user_id = ?");
            $stfStmt->execute([$merchantId]);
            $stfRoleIds = array_map('intval', $stfStmt->fetchAll(PDO::FETCH_COLUMN, 0) ?: []);
            if (!empty($stfRoleIds)) {
                $stfPh = implode(',', array_fill(0, count($stfRoleIds), '?'));
                $db->prepare("DELETE FROM staff_users WHERE role_id IN ({$stfPh})")->execute($stfRoleIds);
            }
        } catch (\Throwable $e) {}

        // 6. Clean up direct user_id child tables
        foreach ([
            'virtual_accounts',
            'customers',
            'subscriptions',
            'invoices',
            'payouts',
            'disputes',
            'ledger',
            'tickets',
            'ticket_messages',
            'staff_roles',
            'password_reset_tokens',
            'security_user_devices',
            'security_device_sightings',
            'transactions',
        ] as $childTbl) {
            try {
                $db->prepare("DELETE FROM {$childTbl} WHERE user_id = ?")->execute([$merchantId]);
            } catch (\Throwable $e) {}
        }

        // 7. Clean up email-based authentication and rate limit records
        if ($merchantEmail !== '') {
            try {
                $db->prepare("DELETE FROM otp_codes WHERE email = ?")->execute([$merchantEmail]);
            } catch (\Throwable $e) {}
            try {
                $db->prepare("DELETE FROM security_rate_limits WHERE identifier = ? OR identifier = ?")
                   ->execute([$merchantEmail, (string)$merchantId]);
            } catch (\Throwable $e) {}
        }

        $delUser = $db->prepare("DELETE FROM users WHERE id = ? AND role = 'merchant'");
        $delUser->execute([$merchantId]);
        $deleted = ($delUser->rowCount() > 0);

        if ($ownTx) {
            $db->commit();
        }
        return $deleted;
    } catch (\Throwable $e) {
        if ($ownTx && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

try { payhub_enforce_portal_security_guard(); } catch (Throwable $e) { error_log('[PayHub] portal guard error: '.$e->getMessage()); }


