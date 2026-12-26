<?php
declare(strict_types=1);

const FLOWFI_SCHEMA_VERSION = 4;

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

function flowfi_maybe_add_index(PDO $db, string $table, string $indexName, string $sql): void
{
    $check = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
    );
    $check->execute([$table, $indexName]);
    if ((int)$check->fetchColumn() === 0) {
        $db->exec($sql);
    }
}

function flowfi_create_tenancy_tables(PDO $db): void
{
    $statements = [
        "CREATE TABLE IF NOT EXISTS businesses (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            slug VARCHAR(64) NOT NULL,
            status ENUM('active', 'suspended') NOT NULL DEFAULT 'active',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_businesses_slug (slug)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS branches (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            business_id BIGINT UNSIGNED NOT NULL,
            name VARCHAR(100) NOT NULL,
            slug VARCHAR(64) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_branches_business_slug (business_id, slug),
            CONSTRAINT fk_branches_business FOREIGN KEY (business_id) REFERENCES businesses (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS locations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            business_id BIGINT UNSIGNED NOT NULL,
            branch_id BIGINT UNSIGNED NOT NULL,
            name VARCHAR(100) NOT NULL,
            address VARCHAR(255) NOT NULL DEFAULT '',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_locations_business_branch (business_id, branch_id),
            CONSTRAINT fk_locations_business FOREIGN KEY (business_id) REFERENCES businesses (id),
            CONSTRAINT fk_locations_branch FOREIGN KEY (branch_id) REFERENCES branches (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS gateways (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            business_id BIGINT UNSIGNED NOT NULL,
            branch_id BIGINT UNSIGNED DEFAULT NULL,
            location_id BIGINT UNSIGNED DEFAULT NULL,
            name VARCHAR(100) NOT NULL,
            router_id VARCHAR(64) DEFAULT NULL,
            vendor VARCHAR(40) NOT NULL DEFAULT '',
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_gateways_router_id (router_id),
            KEY idx_gateways_business (business_id, is_active),
            KEY idx_gateways_branch (branch_id),
            CONSTRAINT fk_gateways_business FOREIGN KEY (business_id) REFERENCES businesses (id),
            CONSTRAINT fk_gateways_branch FOREIGN KEY (branch_id) REFERENCES branches (id),
            CONSTRAINT fk_gateways_location FOREIGN KEY (location_id) REFERENCES locations (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS admin_businesses (
            admin_id BIGINT UNSIGNED NOT NULL,
            business_id BIGINT UNSIGNED NOT NULL,
            role ENUM('owner', 'manager', 'support') NOT NULL DEFAULT 'support',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (admin_id, business_id),
            KEY idx_admin_businesses_business (business_id, role),
            CONSTRAINT fk_admin_businesses_admin FOREIGN KEY (admin_id) REFERENCES admins (id) ON DELETE CASCADE,
            CONSTRAINT fk_admin_businesses_business FOREIGN KEY (business_id) REFERENCES businesses (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS business_settings (
            business_id BIGINT UNSIGNED NOT NULL,
            setting_key VARCHAR(64) NOT NULL,
            setting_value TEXT NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (business_id, setting_key),
            CONSTRAINT fk_business_settings_business FOREIGN KEY (business_id) REFERENCES businesses (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    foreach ($statements as $sql) {
        $db->exec($sql);
    }
}

/**
 * Adds multi-tenant ownership (business/branch/location/gateway) and moves every existing
 * row into a default business so single-venue installs keep working unchanged.
 */
function flowfi_migrate_tenancy(PDO $db): void
{
    flowfi_create_tenancy_tables($db);
    flowfi_maybe_add_column($db, 'admins', 'is_super', 'TINYINT(1) NOT NULL DEFAULT 0');
    $db->exec('UPDATE admins SET is_super = 1');

    $columns = [
        ['packages', 'business_id'],
        ['payment_orders', 'business_id'],
        ['payment_orders', 'gateway_id'],
        ['subscriptions', 'business_id'],
        ['subscriptions', 'gateway_id'],
        ['devices', 'business_id'],
        ['devices', 'gateway_id'],
        ['voucher_batches', 'business_id'],
        ['voucher_batches', 'gateway_id'],
        ['vouchers', 'business_id'],
        ['vouchers', 'gateway_id'],
        ['admin_audit', 'business_id'],
        ['router_events', 'business_id'],
        ['router_events', 'gateway_id'],
        ['router_actions', 'business_id'],
        ['router_actions', 'gateway_id'],
        ['email_queue', 'business_id'],
    ];
    foreach ($columns as [$table, $column]) {
        flowfi_maybe_add_column($db, $table, $column, 'BIGINT UNSIGNED DEFAULT NULL');
    }

    $indexes = [
        ['packages', 'idx_packages_business', 'ALTER TABLE packages ADD KEY idx_packages_business (business_id, is_active, sort_order)'],
        ['payment_orders', 'idx_payment_orders_business', 'ALTER TABLE payment_orders ADD KEY idx_payment_orders_business (business_id, created_at)'],
        ['payment_orders', 'idx_payment_orders_business_status', 'ALTER TABLE payment_orders ADD KEY idx_payment_orders_business_status (business_id, status)'],
        ['subscriptions', 'idx_subscriptions_business', 'ALTER TABLE subscriptions ADD KEY idx_subscriptions_business (business_id, customer_email, status, ends_at)'],
        ['devices', 'idx_devices_business', 'ALTER TABLE devices ADD KEY idx_devices_business (business_id, gateway_id)'],
        ['devices', 'idx_devices_business_subscriber', 'ALTER TABLE devices ADD KEY idx_devices_business_subscriber (business_id, subscriber_email)'],
        ['voucher_batches', 'idx_voucher_batches_business', 'ALTER TABLE voucher_batches ADD KEY idx_voucher_batches_business (business_id, created_at)'],
        ['vouchers', 'idx_vouchers_business', 'ALTER TABLE vouchers ADD KEY idx_vouchers_business (business_id, status)'],
        ['admin_audit', 'idx_admin_audit_business', 'ALTER TABLE admin_audit ADD KEY idx_admin_audit_business (business_id, created_at)'],
        ['router_events', 'idx_router_events_business', 'ALTER TABLE router_events ADD KEY idx_router_events_business (business_id, received_at)'],
        ['router_actions', 'idx_router_actions_business', 'ALTER TABLE router_actions ADD KEY idx_router_actions_business (business_id, status, id)'],
        ['email_queue', 'idx_email_queue_business', 'ALTER TABLE email_queue ADD KEY idx_email_queue_business (business_id)'],
    ];
    foreach ($indexes as [$table, $indexName, $sql]) {
        flowfi_maybe_add_index($db, $table, $indexName, $sql);
    }

    $businessId = flowfi_ensure_default_tenant($db);

    $routerIds = $db->query(
        "SELECT DISTINCT router_id FROM (
            SELECT router_id FROM devices
            UNION SELECT router_id FROM router_events
            UNION SELECT router_id FROM router_actions
         ) routers WHERE router_id IS NOT NULL AND router_id <> '' ORDER BY router_id"
    )->fetchAll(PDO::FETCH_COLUMN);

    $mainGateway = $db->prepare("SELECT id FROM gateways WHERE business_id = ? AND router_id IS NULL ORDER BY id LIMIT 1");
    $mainGateway->execute([$businessId]);
    $mainGatewayId = (int)($mainGateway->fetchColumn() ?: 0);

    if (count($routerIds) === 1 && $mainGatewayId > 0) {
        $routerId = substr((string)$routerIds[0], 0, 64);
        $db->prepare('UPDATE gateways SET router_id = ?, name = ? WHERE id = ? AND router_id IS NULL')
            ->execute([$routerId, substr('Gateway ' . $routerId, 0, 100), $mainGatewayId]);
    } elseif ($routerIds !== []) {
        $branch = $db->prepare('SELECT id FROM branches WHERE business_id = ? ORDER BY id LIMIT 1');
        $branch->execute([$businessId]);
        $branchId = (int)($branch->fetchColumn() ?: 0) ?: null;
        $locationId = null;
        if ($branchId !== null) {
            $location = $db->prepare('SELECT id FROM locations WHERE business_id = ? AND branch_id = ? ORDER BY id LIMIT 1');
            $location->execute([$businessId, $branchId]);
            $locationId = (int)($location->fetchColumn() ?: 0) ?: null;
        }
        $insert = $db->prepare(
            "INSERT INTO gateways (business_id, branch_id, location_id, name, router_id, vendor, is_active)
             SELECT ?, ?, ?, ?, ?, '', 1
             WHERE NOT EXISTS (SELECT 1 FROM gateways WHERE router_id = ?)"
        );
        foreach ($routerIds as $routerId) {
            $routerId = substr((string)$routerId, 0, 64);
            $insert->execute([$businessId, $branchId, $locationId, substr('Gateway ' . $routerId, 0, 100), $routerId, $routerId]);
        }
    }

    $db->prepare("INSERT IGNORE INTO admin_businesses (admin_id, business_id, role) SELECT id, ?, 'owner' FROM admins")
        ->execute([$businessId]);

    $db->prepare('UPDATE packages SET business_id = ? WHERE business_id IS NULL')->execute([$businessId]);
    $db->prepare('UPDATE payment_orders SET business_id = ? WHERE business_id IS NULL')->execute([$businessId]);
    $db->prepare('UPDATE voucher_batches SET business_id = ? WHERE business_id IS NULL')->execute([$businessId]);
    $db->prepare('UPDATE admin_audit SET business_id = ? WHERE business_id IS NULL')->execute([$businessId]);
    $db->prepare('UPDATE devices SET business_id = ? WHERE business_id IS NULL')->execute([$businessId]);
    $db->exec('UPDATE vouchers v JOIN voucher_batches b ON b.id = v.batch_id
               SET v.business_id = COALESCE(v.business_id, b.business_id) WHERE v.business_id IS NULL');
    $db->exec('UPDATE subscriptions s JOIN payment_orders o ON o.id = s.payment_order_id
               SET s.business_id = COALESCE(s.business_id, o.business_id) WHERE s.business_id IS NULL');
    $db->exec('UPDATE devices d JOIN gateways g ON g.router_id = d.router_id
               SET d.business_id = g.business_id, d.gateway_id = g.id
               WHERE d.gateway_id IS NULL OR d.business_id IS NULL');
    $db->exec('UPDATE payment_orders o JOIN devices d ON d.mac_address = o.device_mac AND d.business_id = o.business_id
               SET o.gateway_id = d.gateway_id WHERE o.gateway_id IS NULL');
    $db->exec('UPDATE subscriptions s JOIN payment_orders o ON o.id = s.payment_order_id
               SET s.gateway_id = o.gateway_id, s.business_id = COALESCE(s.business_id, o.business_id)
               WHERE s.gateway_id IS NULL OR s.business_id IS NULL');
    $db->exec('UPDATE router_events e JOIN gateways g ON g.router_id = e.router_id
               SET e.business_id = g.business_id, e.gateway_id = g.id
               WHERE e.business_id IS NULL OR e.gateway_id IS NULL');
    $db->exec('UPDATE router_actions a JOIN gateways g ON g.router_id = a.router_id
               SET a.business_id = g.business_id, a.gateway_id = g.id
               WHERE a.business_id IS NULL OR a.gateway_id IS NULL');
    $db->prepare('UPDATE email_queue SET business_id = ? WHERE business_id IS NULL')->execute([$businessId]);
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
        // Auto-heal: ensure critical columns exist even on "up-to-date" databases.
        // This fixes the "Unknown column 'is_super'" error for databases that drifted
        // from the expected schema but have not been re-migrated.
        try {
            if (!flowfi_column_exists($db, 'admins', 'is_super')) {
                flowfi_maybe_add_column($db, 'admins', 'is_super', 'TINYINT(1) NOT NULL DEFAULT 0');
            }
        } catch (Throwable $e) {
            error_log('FlowFi auto-heal: ' . $e->getMessage());
        }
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

        if ($version < 4) {
            flowfi_migrate_tenancy($db);
        }

        flowfi_save_settings($db, ['schema_version' => (string)FLOWFI_SCHEMA_VERSION]);
    } catch (Throwable $exception) {
        error_log('FlowFi schema migration failed: ' . $exception->getMessage());
    }
}
