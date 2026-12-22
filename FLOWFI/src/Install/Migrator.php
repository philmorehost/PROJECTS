<?php
declare(strict_types=1);

const FLOWFI_SCHEMA_VERSION = 3;

function flowfi_column_exists(PDO $db, string $table, string $column): bool
{
    $statement = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $statement->execute([$table, $column]);
    return (int)$statement->fetchColumn() > 0;
}

function flowfi_maybe_add_column(PDO $db, string $table, string $column, string $definition): void
{
    if (!flowfi_column_exists($db, $table, $column)) {
        $db->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
    }
}

function flowfi_create_hardening_tables(PDO $db): void
{
    $statements = [
        "CREATE TABLE IF NOT EXISTS payment_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            gateway ENUM('payhub_ngn', 'blockpayne_crypto') NOT NULL,
            event_key VARCHAR(190) NOT NULL,
            event_type VARCHAR(100) NOT NULL DEFAULT '',
            reference VARCHAR(64) DEFAULT NULL,
            signature_valid TINYINT(1) NOT NULL DEFAULT 0,
            payload LONGTEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_payment_events_key (event_key),
            KEY idx_payment_events_reference (reference),
            KEY idx_payment_events_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS login_attempts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            email VARCHAR(254) NOT NULL DEFAULT '',
            ip_address VARCHAR(45) NOT NULL DEFAULT '',
            success TINYINT(1) NOT NULL DEFAULT 0,
            attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_login_attempts_email_time (email, attempted_at),
            KEY idx_login_attempts_ip_time (ip_address, attempted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS email_queue (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            email_type VARCHAR(32) NOT NULL DEFAULT 'receipt',
            recipient VARCHAR(254) NOT NULL,
            subject VARCHAR(255) NOT NULL,
            body MEDIUMTEXT NOT NULL,
            status ENUM('pending', 'sent', 'failed') NOT NULL DEFAULT 'pending',
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            last_error VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            sent_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            KEY idx_email_queue_status (status, id),
            KEY idx_email_queue_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS rate_limits (
            rl_key VARCHAR(191) NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            window_started_at DATETIME NOT NULL,
            PRIMARY KEY (rl_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS admin_audit (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            admin_id BIGINT UNSIGNED DEFAULT NULL,
            admin_email VARCHAR(254) NOT NULL DEFAULT '',
            action VARCHAR(64) NOT NULL,
            details VARCHAR(500) NOT NULL DEFAULT '',
            ip_address VARCHAR(45) DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_admin_audit_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    foreach ($statements as $sql) {
        $db->exec($sql);
    }
}

function flowfi_column_type(PDO $db, string $table, string $column): string
{
    $statement = $db->prepare(
        'SELECT COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $statement->execute([$table, $column]);
    return (string)$statement->fetchColumn();
}

function flowfi_create_voucher_tables(PDO $db): void
{
    $statements = [
        "CREATE TABLE IF NOT EXISTS voucher_batches (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            package_id BIGINT UNSIGNED NOT NULL,
            name VARCHAR(100) NOT NULL DEFAULT '',
            quantity INT UNSIGNED NOT NULL,
            note VARCHAR(255) NOT NULL DEFAULT '',
            expires_at DATETIME DEFAULT NULL,
            created_by BIGINT UNSIGNED DEFAULT NULL,
            created_by_email VARCHAR(254) NOT NULL DEFAULT '',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_voucher_batches_created (created_at),
            CONSTRAINT fk_voucher_batches_package FOREIGN KEY (package_id) REFERENCES packages (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS vouchers (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            batch_id BIGINT UNSIGNED NOT NULL,
            package_id BIGINT UNSIGNED NOT NULL,
            code VARCHAR(24) NOT NULL,
            status ENUM('unused', 'redeemed', 'revoked', 'expired') NOT NULL DEFAULT 'unused',
            redeemed_at DATETIME DEFAULT NULL,
            redeemed_email VARCHAR(254) DEFAULT NULL,
            redeemed_order_id BIGINT UNSIGNED DEFAULT NULL,
            redeemed_ip VARCHAR(45) DEFAULT NULL,
            expires_at DATETIME DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_vouchers_code (code),
            KEY idx_vouchers_batch_status (batch_id, status),
            KEY idx_vouchers_package (package_id),
            CONSTRAINT fk_vouchers_batch FOREIGN KEY (batch_id) REFERENCES voucher_batches (id),
            CONSTRAINT fk_vouchers_package FOREIGN KEY (package_id) REFERENCES packages (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    foreach ($statements as $sql) {
        $db->exec($sql);
    }
}

/**
 * Applies pending schema upgrades for already-installed sites.
 * Fresh installs get the current shape from database/schema.sql and are stamped by the installer.
 */
function flowfi_run_migrations(PDO $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        if (flowfi_setting($db, 'installation_complete') !== '1') {
            return;
        }
        $version = (int)(flowfi_setting($db, 'schema_version') ?? '1');
    } catch (Throwable) {
        return;
    }
    if ($version >= FLOWFI_SCHEMA_VERSION) {
        return;
    }

    try {
        if ($version < 2) {
            flowfi_maybe_add_column($db, 'payment_orders', 'idempotency_key', 'VARCHAR(64) DEFAULT NULL');
            flowfi_maybe_add_column($db, 'payment_orders', 'expires_at', 'DATETIME DEFAULT NULL');
            flowfi_maybe_add_column($db, 'payment_orders', 'last_verified_at', 'DATETIME DEFAULT NULL');
            flowfi_maybe_add_column($db, 'payment_orders', 'refunded_at', 'DATETIME DEFAULT NULL');
            flowfi_maybe_add_column($db, 'payment_orders', 'refund_reason', 'VARCHAR(255) DEFAULT NULL');
            flowfi_maybe_add_column($db, 'payment_orders', 'refunded_by', 'BIGINT UNSIGNED DEFAULT NULL');
            flowfi_maybe_add_column($db, 'payment_orders', 'device_mac', 'VARCHAR(17) DEFAULT NULL');

            $column = $db->prepare(
                'SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
            );
            $column->execute(['payment_orders', 'status']);
            $type = (string)$column->fetchColumn();
            if ($type !== '' && !str_contains($type, 'refunded')) {
                $db->exec(
                    "ALTER TABLE payment_orders MODIFY COLUMN status
                     ENUM('pending','paid','failed','verification_required','expired','refunded')
                     NOT NULL DEFAULT 'pending'"
                );
            }

            $indexes = [
                'idx_payment_orders_expiry' => 'ALTER TABLE payment_orders ADD KEY idx_payment_orders_expiry (status, expires_at)',
                'idx_payment_orders_idem' => 'ALTER TABLE payment_orders ADD KEY idx_payment_orders_idem (idempotency_key)',
                'idx_payment_orders_paid' => 'ALTER TABLE payment_orders ADD KEY idx_payment_orders_paid (paid_at)',
            ];
            foreach ($indexes as $name => $sql) {
                $check = $db->prepare(
                    'SELECT COUNT(*) FROM information_schema.STATISTICS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
                );
                $check->execute(['payment_orders', $name]);
                if ((int)$check->fetchColumn() === 0) {
                    $db->exec($sql);
                }
            }

            flowfi_create_hardening_tables($db);
        }

        if ($version < 3) {
            flowfi_maybe_add_column($db, 'packages', 'speed_down_kbps', 'INT UNSIGNED DEFAULT NULL AFTER data_limit_mb');
            flowfi_maybe_add_column($db, 'packages', 'speed_up_kbps', 'INT UNSIGNED DEFAULT NULL AFTER speed_down_kbps');
            flowfi_maybe_add_column($db, 'subscriptions', 'data_used_bytes', 'BIGINT NOT NULL DEFAULT 0 AFTER data_limit_bytes');
            flowfi_maybe_add_column($db, 'subscriptions', 'ended_reason', 'VARCHAR(64) DEFAULT NULL AFTER data_used_bytes');
            flowfi_maybe_add_column($db, 'router_actions', 'payload', 'TEXT DEFAULT NULL AFTER action');

            if (!str_contains(flowfi_column_type($db, 'router_actions', 'action'), 'throttle')) {
                $db->exec("ALTER TABLE router_actions MODIFY COLUMN action ENUM('block','unblock','throttle') NOT NULL");
            }
            if (!str_contains(flowfi_column_type($db, 'payment_orders', 'gateway'), 'voucher')) {
                $db->exec("ALTER TABLE payment_orders MODIFY COLUMN gateway ENUM('payhub_ngn','blockpayne_crypto','voucher') NOT NULL");
            }

            flowfi_create_voucher_tables($db);
        }

        flowfi_save_settings($db, ['schema_version' => (string)FLOWFI_SCHEMA_VERSION]);
    } catch (Throwable $exception) {
        error_log('FlowFi schema migration failed: ' . $exception->getMessage());
    }
}
