<?php
declare(strict_types=1);

namespace App\Support;

use PDO;
use PDOException;
use RuntimeException;

final class Database
{
    private static ?PDO $pdo = null;
    private static bool $securitySchemaChecked = false;

    /**
     * Inject an existing PDO connection (used by unit/e2e tests and preview runtime).
     */
    public static function setConnection(?PDO $pdo): void
    {
        if ($pdo instanceof PDO && self::driver($pdo) === 'mysql') {
            self::useUtc($pdo);
        }
        self::$pdo = $pdo;
        self::$securitySchemaChecked = false;
    }

    /** OTP expiry/lockout TIMESTAMP values must round-trip as UTC on cPanel/MySQL. */
    private static function useUtc(PDO $pdo): void
    {
        $pdo->exec("SET time_zone = '+00:00'");
    }

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $driver = strtolower((string) Env::get('DB_CONNECTION', 'mysql'));
        if ($driver === 'pglite' || $driver === 'pgsql') {
            $dbName = Env::get('DB_DATABASE', 'memory://') ?: 'memory://';
            $dsn = $driver === 'pglite' ? ('pgsql:' . $dbName) : sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                Env::get('DB_HOST', '127.0.0.1'),
                Env::get('DB_PORT', '5432'),
                $dbName
            );
            $pdo = new PDO($dsn, Env::get('DB_USERNAME', 'postgres') ?: 'postgres', Env::get('DB_PASSWORD', 'postgres') ?: 'postgres', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            self::$pdo = $pdo;
            return $pdo;
        }

        $host = (string) Env::get('DB_HOST', '127.0.0.1');
        $port = (string) Env::get('DB_PORT', '3306');
        $db   = (string) Env::get('DB_DATABASE', '');
        $user = (string) Env::get('DB_USERNAME', '');
        $pass = (string) Env::get('DB_PASSWORD', '');

        if ($db === '') {
            throw new RuntimeException('Database is not configured yet.');
        }

        $persistent = Env::get('DB_PERSISTENT', 'false') === 'true';
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $db);
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_PERSISTENT         => $persistent,
            PDO::ATTR_TIMEOUT            => 4,
        ]);
        self::useUtc($pdo);

        self::$pdo = $pdo;
        return $pdo;
    }

    /**
     * Test explicit database credentials during Stage 2 of the installer.
     *
     * @param array{driver?:string,host?:string,port?:string,database:string,username?:string,password?:string} $cfg
     */
    public static function testCredentials(array $cfg): PDO
    {
        $driver = strtolower((string) ($cfg['driver'] ?? 'mysql'));
        if ($driver === 'pglite') {
            $pdo = new PDO('pgsql:' . ($cfg['database'] ?: 'memory://'), 'postgres', 'postgres', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            return $pdo;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $cfg['host'] ?? '127.0.0.1',
            $cfg['port'] ?? '3306',
            $cfg['database']
        );
        $pdo = new PDO($dsn, (string) ($cfg['username'] ?? ''), (string) ($cfg['password'] ?? ''), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5,
        ]);
        self::useUtc($pdo);
        return $pdo;
    }

    public static function driver(?PDO $pdo = null): string
    {
        $conn = $pdo ?? self::connection();
        return strtolower((string) $conn->getAttribute(PDO::ATTR_DRIVER_NAME));
    }

    public static function isPostgres(?PDO $pdo = null): bool
    {
        $d = self::driver($pdo);
        return $d === 'pgsql' || $d === 'pglite';
    }

    /**
     * Execute a closure inside a database transaction.
     *
     * @param callable(PDO): mixed $callback
     * @return mixed
     */
    public static function transaction(callable $callback, ?PDO $pdo = null): mixed
    {
        $conn = $pdo ?? self::connection();
        $isNested = $conn->inTransaction();
        if (!$isNested) {
            $conn->beginTransaction();
        }
        try {
            $res = $callback($conn);
            if (!$isNested && $conn->inTransaction()) {
                $conn->commit();
            }
            return $res;
        } catch (\Throwable $e) {
            if (!$isNested && $conn->inTransaction()) {
                $conn->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Portable boolean bind value for MySQL TINYINT(1) and PostgreSQL BOOLEAN columns.
     */
    public static function boolVal(bool $value, ?PDO $pdo = null): int|string
    {
        return self::isPostgres($pdo) ? ($value ? 'true' : 'false') : ($value ? 1 : 0);
    }

    /**
     * Portable upsert across MySQL 8+ and PostgreSQL / PGlite.
     *
     * @param array<string, mixed> $data
     * @param list<string>         $conflictColumns
     * @param list<string>         $updateColumns
     */
    public static function upsert(string $table, array $data, array $conflictColumns, array $updateColumns, ?PDO $pdo = null): void
    {
        $conn = $pdo ?? self::connection();
        $cols = array_keys($data);
        $placeholders = array_fill(0, count($cols), '?');
        $values = array_values($data);

        if (self::isPostgres($conn)) {
            $updates = [];
            foreach ($updateColumns as $col) {
                $updates[] = sprintf('%s = EXCLUDED.%s', $col, $col);
            }
            $sql = sprintf(
                'INSERT INTO %s (%s) VALUES (%s) ON CONFLICT (%s) DO UPDATE SET %s',
                $table,
                implode(', ', $cols),
                implode(', ', $placeholders),
                implode(', ', $conflictColumns),
                implode(', ', $updates)
            );
        } else {
            $updates = [];
            foreach ($updateColumns as $col) {
                $updates[] = sprintf('`%s` = VALUES(`%s`)', $col, $col);
            }
            $quotedCols = array_map(static fn(string $c): string => '`' . $c . '`', $cols);
            $sql = sprintf(
                'INSERT INTO `%s` (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
                $table,
                implode(', ', $quotedCols),
                implode(', ', $placeholders),
                implode(', ', $updates)
            );
        }

        $stmt = $conn->prepare($sql);
        $stmt->execute($values);
    }

    /**
     * Run database/schema.sql and database/countries.sql idempotently.
     */
    public static function migrate(?PDO $pdo = null): void
    {
        $conn = $pdo ?? self::connection();
        $isPg = self::isPostgres($conn);

        if ($isPg) {
            self::migratePostgres($conn);
        } else {
            $schemaSql = (string) file_get_contents(BP_ROOT . '/database/schema.sql');
            foreach (self::splitStatements($schemaSql) as $stmt) {
                $conn->exec($stmt);
            }
            try {
                $conn->exec('ALTER TABLE `invoices` ADD COLUMN `metadata` TEXT NULL AFTER `redirect_url`');
            } catch (\Throwable) {
                // Column already exists
            }
            self::ensureProviderMysql($conn);
        }

        // Seed ISO countries if empty
        $count = (int) $conn->query('SELECT COUNT(*) FROM country_firewall')->fetchColumn();
        if ($count === 0) {
            $countriesSql = (string) file_get_contents(BP_ROOT . '/database/countries.sql');
            foreach (self::splitStatements($countriesSql) as $stmt) {
                $conn->exec($stmt);
            }
        }
    }

    /**
     * Upgrade existing installed sites on their next request. New security/ledger data lives
     * in private tables; legacy invoices default to manual review, not automatic credit.
     * A failed migration throws (fail closed) rather than silently allowing unsecured actions.
     */
    public static function ensureSecuritySchema(?PDO $pdo = null): void
    {
        $conn = $pdo ?? self::connection();
        if (self::$securitySchemaChecked) {
            return;
        }
        $stmt = $conn->prepare("SELECT key_value FROM settings WHERE key_name = 'security_schema_version' LIMIT 1");
        $stmt->execute();
        if ((int) $stmt->fetchColumn() < 7) {
            if (self::isPostgres($conn)) {
                $statements = self::securityPostgresDdls();
            } else {
                $all = self::splitStatements((string) file_get_contents(BP_ROOT . '/database/schema.sql'));
                $statements = array_values(array_filter($all, static fn(string $sql): bool =>
                    (bool) preg_match('/^CREATE TABLE IF NOT EXISTS `(user_security|security_challenges|merchant_kyc|chain_tx_claims)`/i', $sql)
                ));
                if (count($statements) !== 4) {
                    throw new RuntimeException('Security database schema is incomplete.');
                }
            }
            foreach ($statements as $sql) {
                $conn->exec($sql);
            }
            // Callback tokens are required before trusting BlockBee/CryptAPI notifications.
            // Upgrade pre-existing invoices without dropping any payment records.
            if (self::isPostgres($conn)) {
                $conn->exec('ALTER TABLE invoices ADD COLUMN IF NOT EXISTS metadata TEXT NULL');
                $conn->exec('ALTER TABLE invoices ADD COLUMN IF NOT EXISTS callback_token_hash VARCHAR(64) NULL');
                $conn->exec('ALTER TABLE invoices ADD COLUMN IF NOT EXISTS manual_review BOOLEAN NOT NULL DEFAULT TRUE');
                $conn->exec('ALTER TABLE invoices ADD COLUMN IF NOT EXISTS last_notified_at TIMESTAMP NULL');
                $conn->exec('ALTER TABLE invoices ADD COLUMN IF NOT EXISTS notify_count INT DEFAULT 0');
                $conn->exec('ALTER TABLE transactions ADD COLUMN IF NOT EXISTS gateway_amount_minor BIGINT NULL');
                $conn->exec('ALTER TABLE transactions ADD COLUMN IF NOT EXISTS gateway_currency VARCHAR(8) NULL');
                foreach (self::providerPostgresDdls() as $sql) {
                    $conn->exec($sql);
                }
                self::ensureProviderPostgres($conn);
                $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS referral_code VARCHAR(32) NULL');
                $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS referred_by_id BIGINT NULL');
                $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS exchange_markup_percent DECIMAL(5,2) DEFAULT 0.00');
                $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS parent_user_id BIGINT NULL');
                $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS company_name VARCHAR(255) NULL');
                $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS parent_cut_percent DECIMAL(5,2) DEFAULT 0.00');
                $conn->exec("ALTER TABLE users ADD COLUMN IF NOT EXISTS parent_cut_mode VARCHAR(30) DEFAULT 'balance_credit'");
                $conn->exec('ALTER TABLE invoices ADD COLUMN IF NOT EXISTS parent_cut_percent DECIMAL(5,2) DEFAULT 0.00');
                $conn->exec('ALTER TABLE invoices ADD COLUMN IF NOT EXISTS parent_cut_amount DECIMAL(18,8) DEFAULT 0.00');
                $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS deletion_requested_at TIMESTAMP NULL');
                $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS registration_ip VARCHAR(64) NULL');
                $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS registration_subnet VARCHAR(64) NULL');
                $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS device_hash VARCHAR(64) NULL');
                try {
                    $conn->exec('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_status_check');
                    $conn->exec("ALTER TABLE users ADD CONSTRAINT users_status_check CHECK (status IN ('active', 'suspended', 'locked', 'pending_deletion', 'pending', 'pending_approval', 'watch_list'))");
                } catch (\Throwable) {}
                $conn->exec("CREATE TABLE IF NOT EXISTS referrals (
                    id BIGSERIAL PRIMARY KEY,
                    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    source_user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    type VARCHAR(32) NOT NULL DEFAULT 'referrer_bonus',
                    reward_amount DECIMAL(18,2) NOT NULL DEFAULT 5.00,
                    status VARCHAR(20) NOT NULL DEFAULT 'pending',
                    settled_volume DECIMAL(18,2) NOT NULL DEFAULT 0.00,
                    qualified_at TIMESTAMP NULL,
                    converted_at TIMESTAMP NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )");
                try {
                    $conn->exec("ALTER TABLE referrals ADD COLUMN IF NOT EXISTS settled_volume DECIMAL(18,2) NOT NULL DEFAULT 0.00");
                    $conn->exec("ALTER TABLE referrals ADD COLUMN IF NOT EXISTS qualified_at TIMESTAMP NULL");
                    $conn->exec("ALTER TABLE referrals ALTER COLUMN status SET DEFAULT 'pending'");
                } catch (\Throwable) {}
                $conn->exec("CREATE TABLE IF NOT EXISTS security_toggle_requests (
                    id BIGSERIAL PRIMARY KEY,
                    admin_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    target_scope VARCHAR(40) NOT NULL,
                    target_user_id BIGINT NULL,
                    feature VARCHAR(40) NOT NULL,
                    action_type VARCHAR(10) NOT NULL,
                    token VARCHAR(64) UNIQUE NOT NULL,
                    status VARCHAR(20) DEFAULT 'pending',
                    expires_at TIMESTAMP NOT NULL,
                    confirmed_at TIMESTAMP NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )");
                $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS malware_strikes INT DEFAULT 0');
                $conn->exec("CREATE TABLE IF NOT EXISTS antimalware_scans (
                    id BIGSERIAL PRIMARY KEY,
                    scan_type VARCHAR(30) NOT NULL DEFAULT 'scheduled',
                    files_scanned INT NOT NULL DEFAULT 0,
                    threats_found INT NOT NULL DEFAULT 0,
                    quarantined_files INT NOT NULL DEFAULT 0,
                    started_at TIMESTAMP NULL,
                    completed_at TIMESTAMP NULL,
                    status VARCHAR(20) NOT NULL DEFAULT 'completed',
                    report_summary TEXT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )");
                $conn->exec("CREATE TABLE IF NOT EXISTS antimalware_findings (
                    id BIGSERIAL PRIMARY KEY,
                    scan_id BIGINT NULL,
                    user_id BIGINT NULL,
                    filename VARCHAR(255) NOT NULL,
                    filepath VARCHAR(500) NULL,
                    signature VARCHAR(100) NOT NULL,
                    threat_level VARCHAR(20) NOT NULL DEFAULT 'critical',
                    sha256 VARCHAR(64) NOT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT 'quarantined',
                    quarantine_path VARCHAR(500) NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )");
                $conn->exec("CREATE TABLE IF NOT EXISTS password_reset_tokens (
                    id BIGSERIAL PRIMARY KEY,
                    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    token_hash VARCHAR(64) NOT NULL,
                    ip_address VARCHAR(64) NULL,
                    expires_at TIMESTAMP NOT NULL,
                    used BOOLEAN NOT NULL DEFAULT FALSE,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )");
                $conn->exec("CREATE INDEX IF NOT EXISTS idx_pwd_reset_token ON password_reset_tokens (token_hash)");
                $conn->exec("CREATE INDEX IF NOT EXISTS idx_pwd_reset_user ON password_reset_tokens (user_id, used)");
            } else {
                if (!$conn->query("SHOW COLUMNS FROM `invoices` LIKE 'metadata'")->fetch()) {
                    $conn->exec('ALTER TABLE `invoices` ADD COLUMN `metadata` TEXT NULL AFTER `redirect_url`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `invoices` LIKE 'callback_token_hash'")->fetch()) {
                    $conn->exec('ALTER TABLE `invoices` ADD COLUMN `callback_token_hash` CHAR(64) NULL AFTER `callback_url`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `invoices` LIKE 'manual_review'")->fetch()) {
                    $conn->exec('ALTER TABLE `invoices` ADD COLUMN `manual_review` BOOLEAN NOT NULL DEFAULT TRUE AFTER `callback_token_hash`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `transactions` LIKE 'gateway_amount_minor'")->fetch()) {
                    $conn->exec('ALTER TABLE `transactions` ADD COLUMN `gateway_amount_minor` BIGINT NULL AFTER `gateway`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `transactions` LIKE 'gateway_currency'")->fetch()) {
                    $conn->exec('ALTER TABLE `transactions` ADD COLUMN `gateway_currency` VARCHAR(8) NULL AFTER `gateway_amount_minor`');
                }
                self::ensureProviderMysql($conn);
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'referral_code'")->fetch()) {
                    $conn->exec('ALTER TABLE `users` ADD COLUMN `referral_code` VARCHAR(32) NULL AFTER `callback_url`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'referred_by_id'")->fetch()) {
                    $conn->exec('ALTER TABLE `users` ADD COLUMN `referred_by_id` BIGINT NULL AFTER `referral_code`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'exchange_markup_percent'")->fetch()) {
                    $conn->exec('ALTER TABLE `users` ADD COLUMN `exchange_markup_percent` DECIMAL(5,2) DEFAULT 0.00 AFTER `referred_by_id`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'parent_user_id'")->fetch()) {
                    $conn->exec('ALTER TABLE `users` ADD COLUMN `parent_user_id` BIGINT UNSIGNED NULL AFTER `referred_by_id`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'company_name'")->fetch()) {
                    $conn->exec('ALTER TABLE `users` ADD COLUMN `company_name` VARCHAR(255) NULL AFTER `name`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'parent_cut_percent'")->fetch()) {
                    $conn->exec('ALTER TABLE `users` ADD COLUMN `parent_cut_percent` DECIMAL(5,2) DEFAULT 0.00 AFTER `exchange_markup_percent`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'parent_cut_mode'")->fetch()) {
                    $conn->exec("ALTER TABLE `users` ADD COLUMN `parent_cut_mode` VARCHAR(30) DEFAULT 'balance_credit' AFTER `parent_cut_percent`");
                }
                if (!$conn->query("SHOW COLUMNS FROM `invoices` LIKE 'parent_cut_percent'")->fetch()) {
                    $conn->exec('ALTER TABLE `invoices` ADD COLUMN `parent_cut_percent` DECIMAL(5,2) DEFAULT 0.00 AFTER `fee_deducted`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `invoices` LIKE 'parent_cut_amount'")->fetch()) {
                    $conn->exec('ALTER TABLE `invoices` ADD COLUMN `parent_cut_amount` DECIMAL(18,8) DEFAULT 0.00 AFTER `parent_cut_percent`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'deletion_requested_at'")->fetch()) {
                    $conn->exec('ALTER TABLE `users` ADD COLUMN `deletion_requested_at` TIMESTAMP NULL AFTER `referred_by_id`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'registration_ip'")->fetch()) {
                    $conn->exec('ALTER TABLE `users` ADD COLUMN `registration_ip` VARCHAR(64) NULL AFTER `deletion_requested_at`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'registration_subnet'")->fetch()) {
                    $conn->exec('ALTER TABLE `users` ADD COLUMN `registration_subnet` VARCHAR(64) NULL AFTER `registration_ip`');
                }
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'device_hash'")->fetch()) {
                    $conn->exec('ALTER TABLE `users` ADD COLUMN `device_hash` VARCHAR(64) NULL AFTER `registration_subnet`');
                }
                try {
                    $conn->exec("ALTER TABLE `users` MODIFY COLUMN `status` ENUM('active', 'suspended', 'locked', 'pending_deletion', 'pending', 'pending_approval', 'watch_list') DEFAULT 'pending'");
                } catch (\Throwable) {}
                $conn->exec("CREATE TABLE IF NOT EXISTS `referrals` (
                  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                  `user_id` BIGINT NOT NULL,
                  `source_user_id` BIGINT NOT NULL,
                  `type` ENUM('referrer_bonus', 'referred_bonus') NOT NULL DEFAULT 'referrer_bonus',
                  `reward_amount` DECIMAL(18,2) NOT NULL DEFAULT 5.00,
                  `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
                  `settled_volume` DECIMAL(18,2) NOT NULL DEFAULT 0.00,
                  `qualified_at` TIMESTAMP NULL,
                  `converted_at` TIMESTAMP NULL,
                  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                  INDEX `idx_ref_user` (`user_id`, `status`),
                  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
                  FOREIGN KEY (`source_user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                try {
                    if (!$conn->query("SHOW COLUMNS FROM `referrals` LIKE 'settled_volume'")->fetch()) {
                        $conn->exec("ALTER TABLE `referrals` ADD COLUMN `settled_volume` DECIMAL(18,2) NOT NULL DEFAULT 0.00 AFTER `status`");
                    }
                    if (!$conn->query("SHOW COLUMNS FROM `referrals` LIKE 'qualified_at'")->fetch()) {
                        $conn->exec("ALTER TABLE `referrals` ADD COLUMN `qualified_at` TIMESTAMP NULL AFTER `settled_volume`");
                    }
                    $conn->exec("ALTER TABLE `referrals` MODIFY COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'pending'");
                } catch (\Throwable) {}
                $conn->exec("CREATE TABLE IF NOT EXISTS `security_toggle_requests` (
                  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                  `admin_id` BIGINT NOT NULL,
                  `target_scope` VARCHAR(40) NOT NULL,
                  `target_user_id` BIGINT NULL,
                  `feature` VARCHAR(40) NOT NULL,
                  `action_type` VARCHAR(10) NOT NULL,
                  `token` VARCHAR(64) UNIQUE NOT NULL,
                  `status` VARCHAR(20) DEFAULT 'pending',
                  `expires_at` TIMESTAMP NOT NULL,
                  `confirmed_at` TIMESTAMP NULL,
                  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                  INDEX `idx_sec_toggle_token` (`token`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'malware_strikes'")->fetch()) {
                    $conn->exec('ALTER TABLE `users` ADD COLUMN `malware_strikes` INT DEFAULT 0 AFTER `deletion_requested_at`');
                }
                $conn->exec("CREATE TABLE IF NOT EXISTS `antimalware_scans` (
                  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                  `scan_type` VARCHAR(30) NOT NULL DEFAULT 'scheduled',
                  `files_scanned` INT NOT NULL DEFAULT 0,
                  `threats_found` INT NOT NULL DEFAULT 0,
                  `quarantined_files` INT NOT NULL DEFAULT 0,
                  `started_at` TIMESTAMP NULL,
                  `completed_at` TIMESTAMP NULL,
                  `status` VARCHAR(20) NOT NULL DEFAULT 'completed',
                  `report_summary` TEXT NULL,
                  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $conn->exec("CREATE TABLE IF NOT EXISTS `antimalware_findings` (
                  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                  `scan_id` BIGINT NULL,
                  `user_id` BIGINT NULL,
                  `filename` VARCHAR(255) NOT NULL,
                  `filepath` VARCHAR(500) NULL,
                  `signature` VARCHAR(100) NOT NULL,
                  `threat_level` VARCHAR(20) NOT NULL DEFAULT 'critical',
                  `sha256` VARCHAR(64) NOT NULL,
                  `status` VARCHAR(20) NOT NULL DEFAULT 'quarantined',
                  `quarantine_path` VARCHAR(500) NULL,
                  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                  INDEX `idx_am_user` (`user_id`),
                  INDEX `idx_am_sha` (`sha256`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $conn->exec("CREATE TABLE IF NOT EXISTS `password_reset_tokens` (
                  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                  `user_id` BIGINT NOT NULL,
                  `token_hash` VARCHAR(64) NOT NULL,
                  `ip_address` VARCHAR(64) NULL,
                  `expires_at` TIMESTAMP NOT NULL,
                  `used` BOOLEAN NOT NULL DEFAULT FALSE,
                  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                  INDEX `idx_pwd_reset_token` (`token_hash`),
                  INDEX `idx_pwd_reset_user` (`user_id`, `used`),
                  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
            self::upsert('settings', [
                'key_name' => 'security_schema_version',
                'key_value' => '7',
                'updated_at' => bp_now(),
            ], ['key_name'], ['key_value', 'updated_at'], $conn);
        }

        // Self-heal: ensure antimalware tables exist even on legacy/partially migrated systems
        self::ensureAntimalwareTables($conn);

        // Self-heal: ensure merchant registration anti-blast columns and status enum exist
        self::ensureRegistrationColumns($conn);
        // Auto-heal deposit limits affected by legacy HTML5 step increment artifact
        try {
            $conn->exec("UPDATE settings SET key_value = '10.00' WHERE key_name = 'min_prefund_deposit_usd' AND key_value IN ('10.10', '10.1')");
            $conn->exec("UPDATE settings SET key_value = '100000.00' WHERE key_name = 'max_prefund_deposit_usd' AND key_value IN ('100001.00', '100001')");
        } catch (\Throwable) {}

        // Ensure incomplete transaction notification columns exist on invoices
        try {
            if (self::isPostgres($conn)) {
                $conn->exec('ALTER TABLE invoices ADD COLUMN IF NOT EXISTS last_notified_at TIMESTAMP NULL');
                $conn->exec('ALTER TABLE invoices ADD COLUMN IF NOT EXISTS notify_count INT DEFAULT 0');
            } else {
                try { $conn->exec('ALTER TABLE `invoices` ADD COLUMN `last_notified_at` TIMESTAMP NULL'); } catch (\Throwable) {}
                try { $conn->exec('ALTER TABLE `invoices` ADD COLUMN `notify_count` INT DEFAULT 0'); } catch (\Throwable) {}
            }
        } catch (\Throwable) {}

        // Ensure password_reset_tokens table exists for secure password recovery
        try {
            if (self::isPostgres($conn)) {
                $conn->exec("CREATE TABLE IF NOT EXISTS password_reset_tokens (
                    id BIGSERIAL PRIMARY KEY,
                    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    token_hash VARCHAR(64) NOT NULL,
                    ip_address VARCHAR(64) NULL,
                    expires_at TIMESTAMP NOT NULL,
                    used BOOLEAN NOT NULL DEFAULT FALSE,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )");
                $conn->exec("CREATE INDEX IF NOT EXISTS idx_pwd_reset_token ON password_reset_tokens (token_hash)");
                $conn->exec("CREATE INDEX IF NOT EXISTS idx_pwd_reset_user ON password_reset_tokens (user_id, used)");
            } else {
                $conn->exec("CREATE TABLE IF NOT EXISTS `password_reset_tokens` (
                    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                    `user_id` BIGINT NOT NULL,
                    `token_hash` VARCHAR(64) NOT NULL,
                    `ip_address` VARCHAR(64) NULL,
                    `expires_at` TIMESTAMP NOT NULL,
                    `used` BOOLEAN NOT NULL DEFAULT FALSE,
                    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX `idx_pwd_reset_token` (`token_hash`),
                    INDEX `idx_pwd_reset_user` (`user_id`, `used`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }
        } catch (\Throwable) {}

        self::$securitySchemaChecked = true;
    }

    /**
     * Self-healing column and constraint creation for merchant registration anti-blast protection.
     */
    public static function ensureRegistrationColumns(PDO $conn): void
    {
        if (self::isPostgres($conn)) {
            try {
                $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS registration_ip VARCHAR(64) NULL');
                $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS registration_subnet VARCHAR(64) NULL');
                $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS device_hash VARCHAR(64) NULL');
                $conn->exec('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_status_check');
                $conn->exec("ALTER TABLE users ADD CONSTRAINT users_status_check CHECK (status IN ('active', 'suspended', 'locked', 'pending_deletion', 'pending', 'pending_approval', 'watch_list'))");
            } catch (\Throwable) {}
        } else {
            try {
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'registration_ip'")->fetch()) {
                    $conn->exec('ALTER TABLE `users` ADD COLUMN `registration_ip` VARCHAR(64) NULL');
                }
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'registration_subnet'")->fetch()) {
                    $conn->exec('ALTER TABLE `users` ADD COLUMN `registration_subnet` VARCHAR(64) NULL');
                }
                if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'device_hash'")->fetch()) {
                    $conn->exec('ALTER TABLE `users` ADD COLUMN `device_hash` VARCHAR(64) NULL');
                }
                $statusCol = $conn->query("SHOW COLUMNS FROM `users` LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
                if ($statusCol && strpos((string)($statusCol['Type'] ?? ''), 'pending_approval') === false) {
                    $conn->exec("ALTER TABLE `users` MODIFY COLUMN `status` ENUM('active', 'suspended', 'locked', 'pending_deletion', 'pending', 'pending_approval', 'watch_list') DEFAULT 'pending'");
                }
            } catch (\Throwable) {}
        }
    }

    /**
     * Self-healing table creation for antimalware scans and findings.
     */
    public static function ensureAntimalwareTables(PDO $conn): void
    {
        if (self::isPostgres($conn)) {
            $conn->exec('ALTER TABLE users ADD COLUMN IF NOT EXISTS malware_strikes INT DEFAULT 0');
            $conn->exec("CREATE TABLE IF NOT EXISTS antimalware_scans (
                id BIGSERIAL PRIMARY KEY,
                scan_type VARCHAR(30) NOT NULL DEFAULT 'scheduled',
                files_scanned INT NOT NULL DEFAULT 0,
                threats_found INT NOT NULL DEFAULT 0,
                quarantined_files INT NOT NULL DEFAULT 0,
                started_at TIMESTAMP NULL,
                completed_at TIMESTAMP NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'completed',
                report_summary TEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )");
            $conn->exec("CREATE TABLE IF NOT EXISTS antimalware_findings (
                id BIGSERIAL PRIMARY KEY,
                scan_id BIGINT NULL,
                user_id BIGINT NULL,
                filename VARCHAR(255) NOT NULL,
                filepath VARCHAR(500) NULL,
                signature VARCHAR(100) NOT NULL,
                threat_level VARCHAR(20) NOT NULL DEFAULT 'critical',
                sha256 VARCHAR(64) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'quarantined',
                quarantine_path VARCHAR(500) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )");
        } else {
            try {
                $hasAm = (bool) $conn->query("SHOW TABLES LIKE 'antimalware_scans'")->fetch();
                if (!$hasAm) {
                    if (!$conn->query("SHOW COLUMNS FROM `users` LIKE 'malware_strikes'")->fetch()) {
                        $conn->exec('ALTER TABLE `users` ADD COLUMN `malware_strikes` INT DEFAULT 0 AFTER `deletion_requested_at`');
                    }
                    $conn->exec("CREATE TABLE IF NOT EXISTS `antimalware_scans` (
                      `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                      `scan_type` VARCHAR(30) NOT NULL DEFAULT 'scheduled',
                      `files_scanned` INT NOT NULL DEFAULT 0,
                      `threats_found` INT NOT NULL DEFAULT 0,
                      `quarantined_files` INT NOT NULL DEFAULT 0,
                      `started_at` TIMESTAMP NULL,
                      `completed_at` TIMESTAMP NULL,
                      `status` VARCHAR(20) NOT NULL DEFAULT 'completed',
                      `report_summary` TEXT NULL,
                      `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                    $conn->exec("CREATE TABLE IF NOT EXISTS `antimalware_findings` (
                      `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                      `scan_id` BIGINT NULL,
                      `user_id` BIGINT NULL,
                      `filename` VARCHAR(255) NOT NULL,
                      `filepath` VARCHAR(500) NULL,
                      `signature` VARCHAR(100) NOT NULL,
                      `threat_level` VARCHAR(20) NOT NULL DEFAULT 'critical',
                      `sha256` VARCHAR(64) NOT NULL,
                      `status` VARCHAR(20) NOT NULL DEFAULT 'quarantined',
                      `quarantine_path` VARCHAR(500) NULL,
                      `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                      INDEX `idx_am_user` (`user_id`),
                      INDEX `idx_am_sha` (`sha256`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }
            } catch (\Throwable) {}
        }
    }

    /**
     * Equivalent DDL for PGlite / PostgreSQL test & preview environments.
     */
    private static function migratePostgres(PDO $conn): void
    {
        $ddls = [
            "CREATE TABLE IF NOT EXISTS settings (
                id SERIAL PRIMARY KEY,
                key_name VARCHAR(191) UNIQUE NOT NULL,
                key_value TEXT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS users (
                id BIGSERIAL PRIMARY KEY,
                name VARCHAR(255) NOT NULL,
                email VARCHAR(191) UNIQUE NOT NULL,
                password VARCHAR(255) NOT NULL,
                role VARCHAR(20) DEFAULT 'merchant' CHECK (role IN ('admin', 'merchant')),
                status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('active', 'suspended', 'locked', 'pending_deletion', 'pending', 'pending_approval', 'watch_list')),
                enable_login_notifications BOOLEAN DEFAULT TRUE,
                registration_ip VARCHAR(64) NULL,
                registration_subnet VARCHAR(64) NULL,
                device_hash VARCHAR(64) NULL,
                failed_login_attempts INT DEFAULT 0,
                last_failed_login TIMESTAMP NULL,
                remember_token VARCHAR(100) NULL,
                api_key VARCHAR(120) UNIQUE NULL,
                webhook_secret VARCHAR(120) NULL,
                callback_url TEXT NULL,
                referral_code VARCHAR(32) NULL,
                referred_by_id BIGINT NULL,
                exchange_markup_percent DECIMAL(5,2) DEFAULT 0.00,
                parent_user_id BIGINT NULL,
                company_name VARCHAR(255) NULL,
                parent_cut_percent DECIMAL(5,2) DEFAULT 0.00,
                parent_cut_mode VARCHAR(30) DEFAULT 'balance_credit',
                deletion_requested_at TIMESTAMP NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS merchant_wallets (
                id BIGSERIAL PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                coin_symbol VARCHAR(20) NOT NULL,
                wallet_label VARCHAR(100) DEFAULT 'Main Wallet',
                derivation_mode VARCHAR(20) DEFAULT 'xpub' CHECK (derivation_mode IN ('xpub', 'address', 'blockbee')),
                xpub_key TEXT NOT NULL,
                derived_index INT DEFAULT 0,
                status VARCHAR(20) DEFAULT 'active' CHECK (status IN ('active', 'inactive')),
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS merchant_balances (
                id BIGSERIAL PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                currency VARCHAR(20) DEFAULT 'USD',
                balance DECIMAL(18,8) DEFAULT 0.00000000,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (user_id, currency)
            )",
            "CREATE TABLE IF NOT EXISTS transactions (
                id BIGSERIAL PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                type VARCHAR(40) NOT NULL,
                amount DECIMAL(18,8) NOT NULL,
                currency VARCHAR(20) NOT NULL,
                tx_hash VARCHAR(191) NULL,
                gateway VARCHAR(40) DEFAULT 'internal',
                gateway_amount_minor BIGINT NULL,
                gateway_currency VARCHAR(8) NULL,
                description VARCHAR(255) NULL,
                status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending', 'confirmed', 'failed')),
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS invoices (
                id BIGSERIAL PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                wallet_id BIGINT NULL,
                invoice_id VARCHAR(100) UNIQUE NOT NULL,
                order_id VARCHAR(100) NULL,
                title VARCHAR(191) NULL,
                buyer_email VARCHAR(191) NULL,
                crypto_amount DECIMAL(18,8) NOT NULL,
                received_amount DECIMAL(18,8) DEFAULT 0.00000000,
                fiat_amount DECIMAL(18,2) NOT NULL,
                fiat_currency VARCHAR(10) DEFAULT 'USD',
                currency VARCHAR(20) NOT NULL,
                deposit_address VARCHAR(255) NOT NULL,
                derivation_index INT DEFAULT 0,
                tx_hash VARCHAR(191) NULL,
                is_prefund BOOLEAN DEFAULT FALSE,
                fee_deducted BOOLEAN DEFAULT FALSE,
                parent_cut_percent DECIMAL(5,2) DEFAULT 0.00,
                parent_cut_amount DECIMAL(18,8) DEFAULT 0.00,
                status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending', 'detected', 'confirmed', 'expired')),
                confirmations INT DEFAULT 0,
                callback_url TEXT NULL,
                callback_token_hash VARCHAR(64) NULL,
                manual_review BOOLEAN NOT NULL DEFAULT TRUE,
                redirect_url TEXT NULL,
                metadata TEXT NULL,
                expires_at TIMESTAMP NULL,
                last_notified_at TIMESTAMP NULL,
                notify_count INT DEFAULT 0,
                confirmed_at TIMESTAMP NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS payment_links (
                id BIGSERIAL PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                slug VARCHAR(64) UNIQUE NOT NULL,
                title VARCHAR(191) NOT NULL,
                description VARCHAR(255) NULL,
                fiat_amount DECIMAL(18,2) DEFAULT 0.00,
                fiat_currency VARCHAR(10) DEFAULT 'USD',
                allow_custom_amount BOOLEAN DEFAULT FALSE,
                accepted_coins VARCHAR(191) DEFAULT 'BTC,LTC,BCH,ETH,USDT-TRC20',
                redirect_url TEXT NULL,
                status VARCHAR(20) DEFAULT 'active' CHECK (status IN ('active', 'inactive')),
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS security_logs (
                id BIGSERIAL PRIMARY KEY,
                ip_address VARCHAR(45) NOT NULL,
                username_attempted VARCHAR(255) NULL,
                event_type VARCHAR(40) NOT NULL CHECK (event_type IN ('failed_login', 'account_lock', 'ip_block', 'whitelisted_success', 'admin_alert')),
                details TEXT NULL,
                country_code VARCHAR(5) NULL,
                is_whitelisted BOOLEAN DEFAULT FALSE,
                success_session_count INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS ip_firewall (
                id BIGSERIAL PRIMARY KEY,
                ip_address VARCHAR(45) UNIQUE NOT NULL,
                rule_type VARCHAR(20) DEFAULT 'tracker' CHECK (rule_type IN ('block', 'whitelist', 'tracker')),
                duration_label VARCHAR(20) DEFAULT '1_day',
                clean_sessions INT DEFAULT 0,
                last_session_token VARCHAR(128) NULL,
                reason VARCHAR(255) NULL,
                expires_at TIMESTAMP NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS country_firewall (
                id SERIAL PRIMARY KEY,
                country_code VARCHAR(5) UNIQUE NOT NULL,
                country_name VARCHAR(100) NOT NULL,
                action VARCHAR(20) DEFAULT 'Not Specified' CHECK (action IN ('Whitelisted', 'Not Specified', 'Blacklisted')),
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS notification_logs (
                id BIGSERIAL PRIMARY KEY,
                user_id BIGINT NULL,
                recipient_email VARCHAR(191) NOT NULL,
                subject VARCHAR(255) NOT NULL,
                body TEXT NOT NULL,
                event_type VARCHAR(50) DEFAULT 'security',
                status VARCHAR(20) DEFAULT 'queued' CHECK (status IN ('queued', 'sent', 'failed')),
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS referrals (
                id BIGSERIAL PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                source_user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                type VARCHAR(32) NOT NULL DEFAULT 'referrer_bonus',
                reward_amount DECIMAL(18,2) NOT NULL DEFAULT 5.00,
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                settled_volume DECIMAL(18,2) NOT NULL DEFAULT 0.00,
                qualified_at TIMESTAMP NULL,
                converted_at TIMESTAMP NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS security_toggle_requests (
                id BIGSERIAL PRIMARY KEY,
                admin_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                target_scope VARCHAR(40) NOT NULL,
                target_user_id BIGINT NULL,
                feature VARCHAR(40) NOT NULL,
                action_type VARCHAR(10) NOT NULL,
                token VARCHAR(64) UNIQUE NOT NULL,
                status VARCHAR(20) DEFAULT 'pending',
                expires_at TIMESTAMP NOT NULL,
                confirmed_at TIMESTAMP NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS antimalware_scans (
                id BIGSERIAL PRIMARY KEY,
                scan_type VARCHAR(30) NOT NULL DEFAULT 'scheduled',
                files_scanned INT NOT NULL DEFAULT 0,
                threats_found INT NOT NULL DEFAULT 0,
                quarantined_files INT NOT NULL DEFAULT 0,
                started_at TIMESTAMP NULL,
                completed_at TIMESTAMP NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'completed',
                report_summary TEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS antimalware_findings (
                id BIGSERIAL PRIMARY KEY,
                scan_id BIGINT NULL,
                user_id BIGINT NULL,
                filename VARCHAR(255) NOT NULL,
                filepath VARCHAR(500) NULL,
                signature VARCHAR(100) NOT NULL,
                threat_level VARCHAR(20) NOT NULL DEFAULT 'critical',
                sha256 VARCHAR(64) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'quarantined',
                quarantine_path VARCHAR(500) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS password_reset_tokens (
                id BIGSERIAL PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                token_hash VARCHAR(64) NOT NULL,
                ip_address VARCHAR(64) NULL,
                expires_at TIMESTAMP NOT NULL,
                used BOOLEAN NOT NULL DEFAULT FALSE,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
        ];
        foreach ($ddls as $sql) {
            $conn->exec($sql);
        }
        foreach (self::securityPostgresDdls() as $sql) {
            $conn->exec($sql);
        }
        foreach (self::providerPostgresDdls() as $sql) {
            $conn->exec($sql);
        }
        self::ensureProviderPostgres($conn);
        try {
            $conn->exec("ALTER TABLE referrals ADD COLUMN settled_volume DECIMAL(18,2) NOT NULL DEFAULT 0.00");
        } catch (\Throwable) {}
        try {
            $conn->exec("ALTER TABLE referrals ADD COLUMN qualified_at TIMESTAMP NULL");
        } catch (\Throwable) {}
    }

    /**
     * Additive provider-rail schema for existing MySQL installations.
     *
     * Everything is `IF NOT EXISTS`/column-checked, so re-running is safe and no
     * existing direct invoice, address or fee history is rewritten.
     */
    private static function ensureProviderMysql(PDO $conn): void
    {
        $tables = ['provider_accounts', 'provider_payment_attempts', 'provider_payment_events', 'merchant_outbox'];
        $all = self::splitStatements((string) file_get_contents(BP_ROOT . '/database/schema.sql'));
        $wanted = [];
        foreach ($all as $sql) {
            foreach ($tables as $table) {
                if (preg_match('/^CREATE TABLE IF NOT EXISTS `' . $table . '`/i', $sql)) {
                    $wanted[$table] = $sql;
                }
            }
        }
        if (count($wanted) !== count($tables)) {
            throw new RuntimeException('Provider database schema is incomplete.');
        }
        foreach ($tables as $table) {
            $conn->exec($wanted[$table]);
        }
        // Existing invoices default to the direct rail; provider columns are additive.
        $columns = [
            'rail'                => "VARCHAR(24) NOT NULL DEFAULT 'direct'",
            'provider'            => 'VARCHAR(24) NULL',
            'provider_account_id' => 'BIGINT NULL',
            'idempotency_key'     => 'VARCHAR(120) NULL',
        ];
        foreach ($columns as $column => $definition) {
            if (!$conn->query("SHOW COLUMNS FROM `invoices` LIKE '" . $column . "'")->fetch()) {
                $conn->exec('ALTER TABLE `invoices` ADD COLUMN `' . $column . '` ' . $definition);
            }
        }
        if (!$conn->query("SHOW INDEX FROM `invoices` WHERE Key_name = 'uniq_invoice_idem'")->fetch()) {
            $conn->exec('ALTER TABLE `invoices` ADD UNIQUE KEY `uniq_invoice_idem` (`user_id`, `idempotency_key`)');
        }
    }

    private static function ensureProviderPostgres(PDO $conn): void
    {
        $conn->exec("ALTER TABLE invoices ADD COLUMN IF NOT EXISTS rail VARCHAR(24) NOT NULL DEFAULT 'direct'");
        $conn->exec('ALTER TABLE invoices ADD COLUMN IF NOT EXISTS provider VARCHAR(24) NULL');
        $conn->exec('ALTER TABLE invoices ADD COLUMN IF NOT EXISTS provider_account_id BIGINT NULL');
        $conn->exec('ALTER TABLE invoices ADD COLUMN IF NOT EXISTS idempotency_key VARCHAR(120) NULL');
        try {
            $conn->exec('CREATE UNIQUE INDEX IF NOT EXISTS uniq_invoice_idem ON invoices (user_id, idempotency_key)');
        } catch (\Throwable) {
            // Index already exists under a different name.
        }
    }

    /**
     * @return list<string>
     */
    private static function providerPostgresDdls(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS provider_accounts (
                id BIGSERIAL PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                provider VARCHAR(24) NOT NULL DEFAULT 'nowpayments',
                ownership VARCHAR(24) NOT NULL DEFAULT 'merchant_owned',
                status VARCHAR(24) NOT NULL DEFAULT 'unconfigured',
                credential_sealed TEXT NULL,
                ipn_sealed TEXT NULL,
                payout_address VARCHAR(255) NULL,
                allowed_assets VARCHAR(191) NOT NULL DEFAULT 'BTC,USDT-TRC20',
                health VARCHAR(24) NOT NULL DEFAULT 'unknown',
                last_error VARCHAR(500) NULL,
                last_checked_at TIMESTAMP NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (provider, user_id)
            )",
            "CREATE TABLE IF NOT EXISTS provider_payment_attempts (
                id BIGSERIAL PRIMARY KEY,
                invoice_id BIGINT NOT NULL REFERENCES invoices(id) ON DELETE CASCADE,
                account_id BIGINT NOT NULL REFERENCES provider_accounts(id) ON DELETE CASCADE,
                provider VARCHAR(24) NOT NULL DEFAULT 'nowpayments',
                provider_payment_id VARCHAR(64) NULL,
                provider_invoice_ref VARCHAR(120) NULL,
                state VARCHAR(24) NOT NULL DEFAULT 'pending',
                pay_address VARCHAR(255) NULL,
                payin_extra_id VARCHAR(191) NULL,
                pay_amount DECIMAL(28,12) NULL,
                pay_currency VARCHAR(24) NULL,
                network VARCHAR(32) NULL,
                price_amount DECIMAL(18,2) NOT NULL,
                price_currency VARCHAR(8) NOT NULL DEFAULT 'USD',
                quoted_rate DECIMAL(28,12) NULL,
                provider_status VARCHAR(24) NULL,
                response_digest CHAR(64) NULL,
                last_error VARCHAR(500) NULL,
                quote_expires_at TIMESTAMP NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (provider, account_id, provider_payment_id)
            )",
            "CREATE TABLE IF NOT EXISTS provider_payment_events (
                id BIGSERIAL PRIMARY KEY,
                attempt_id BIGINT NOT NULL REFERENCES provider_payment_attempts(id) ON DELETE CASCADE,
                provider VARCHAR(24) NOT NULL DEFAULT 'nowpayments',
                provider_payment_id VARCHAR(64) NOT NULL,
                event_key CHAR(64) NOT NULL UNIQUE,
                provider_status VARCHAR(24) NOT NULL,
                payload_digest CHAR(64) NOT NULL,
                payload TEXT NULL,
                verified BOOLEAN NOT NULL DEFAULT FALSE,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS merchant_outbox (
                id BIGSERIAL PRIMARY KEY,
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                invoice_id BIGINT NULL,
                event VARCHAR(64) NOT NULL,
                target_url TEXT NULL,
                payload TEXT NOT NULL,
                signature VARCHAR(191) NULL,
                status VARCHAR(24) NOT NULL DEFAULT 'queued',
                attempts INT NOT NULL DEFAULT 0,
                next_attempt_at TIMESTAMP NULL,
                last_error VARCHAR(500) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
        ];
    }

    /**
     * @return list<string>
     */
    private static function securityPostgresDdls(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS user_security (
                user_id BIGINT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
                pin_hash VARCHAR(255) NOT NULL,
                mfa_method VARCHAR(12) NOT NULL CHECK (mfa_method IN ('email', 'totp')),
                totp_secret TEXT NULL,
                totp_last_step BIGINT DEFAULT 0,
                email_verified_at TIMESTAMP NULL,
                failures INT DEFAULT 0,
                locked_until TIMESTAMP NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
            "CREATE TABLE IF NOT EXISTS security_challenges (
                user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                purpose VARCHAR(24) NOT NULL,
                code_hash VARCHAR(255) NOT NULL,
                attempts INT DEFAULT 0,
                sent_at TIMESTAMP NOT NULL,
                expires_at TIMESTAMP NOT NULL,
                hour_started TIMESTAMP NOT NULL,
                hour_count INT DEFAULT 1,
                PRIMARY KEY (user_id, purpose)
            )",
            "CREATE TABLE IF NOT EXISTS merchant_kyc (
                user_id BIGINT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
                entity_type VARCHAR(12) NOT NULL,
                legal_name VARCHAR(160) NOT NULL,
                registration_number VARCHAR(100) NULL,
                document_type VARCHAR(24) NOT NULL,
                document_file VARCHAR(80) NOT NULL,
                selfie_file VARCHAR(80) NOT NULL,
                business_file VARCHAR(80) NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'pending',
                review_note VARCHAR(500) NULL,
                reviewed_by BIGINT NULL,
                submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                reviewed_at TIMESTAMP NULL
            )",
            "CREATE TABLE IF NOT EXISTS chain_tx_claims (
                chain_tx_key CHAR(64) PRIMARY KEY,
                invoice_id BIGINT NOT NULL UNIQUE REFERENCES invoices(id),
                tx_hash VARCHAR(66) NOT NULL,
                currency VARCHAR(20) NOT NULL,
                reviewed_by BIGINT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )",
        ];
    }

    /**
     * @return list<string>
     */
    private static function splitStatements(string $sql): array
    {
        $clean = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        $parts = explode(';', $clean);
        $out = [];
        foreach ($parts as $part) {
            $trimmed = trim($part);
            if ($trimmed !== '') {
                $out[] = $trimmed;
            }
        }
        return $out;
    }
}
