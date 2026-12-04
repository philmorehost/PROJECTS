<?php
/**
 * Secure Database Table Cleaner helper.
 * Scans live information_schema tables against codebase runtime references
 * and protects all core/active/transactional tables from accidental removal.
 */

if (!function_exists('bc_db_cleaner_valid_identifier')) {
    function bc_db_cleaner_valid_identifier($name) {
        return is_string($name) && preg_match('/^[A-Za-z0-9_]{1,64}$/D', $name) === 1;
    }
}

if (!function_exists('bc_db_cleaner_protected_tables')) {
    function bc_db_cleaner_protected_tables() {
        return array(
            // Core platform, admin, vendor & user identity/auth
            'sas_super_admin', 'sas_super_admin_options', 'sas_super_admin_site_details',
            'sas_super_admin_status_messages', 'sas_super_admin_payment_gateways',
            'sas_super_admin_payment_orders', 'sas_super_admin_payments',
            'sas_super_admin_submitted_payments', 'sas_super_admin_kyc_verifications',
            'sas_super_admin_email_templates',
            'sas_vendors', 'sas_pending_vendors', 'sas_vendor_options', 'sas_vendor_settings',
            'sas_vendor_banks', 'sas_vendor_billings', 'sas_vendor_subscriptions',
            'sas_vendor_transactions', 'sas_vendor_status_messages', 'sas_vendor_paid_bills',
            'sas_vendor_style_templates', 'sas_vendor_domain_requests', 'sas_vendor_downloads',
            'sas_vendor_giftcard_products', 'sas_vendor_signup_challenges',
            'sas_vendor_signup_daily', 'sas_vendor_signup_receipts',
            'sas_users', 'sas_user_banks', 'sas_user_biometrics', 'sas_user_crypto_wallets',
            'sas_user_minimum_funding', 'sas_user_payment_checkouts', 'sas_user_upgrade_price',

            // Financial ledger, wallets, gateways & payouts
            'sas_transactions', 'sas_bank_transfer_history', 'sas_bank_transfer_gateways',
            'sas_payment_gateways', 'sas_submitted_payments', 'sas_fund_transfer_requests',
            'sas_withdrawal_beneficiaries', 'sas_wallet_mutation_events',
            'sas_secure_payment_intents', 'sas_provider_settlement_claims',
            'sas_payout_reservations', 'sas_payout_reservation_events',
            'sas_checkout_intents', 'sas_checkout_intent_events', 'sas_payhub_deposits',
            'sas_platform_earnings', 'sas_billing_packages', 'sas_billing_addons',

            // Security, sessions, audit & compliance
            'sas_security_audit_log', 'sas_web_sessions', 'sas_auth_epochs', 'sas_demo_mode',
            'sas_bruteforce_settings', 'sas_login_attempts', 'sas_blocked_ips',
            'sas_blocked_accounts', 'sas_rate_limits', 'sas_password_reset_attempts',
            'sas_security_quests', 'sas_kyc_verifications', 'sas_ip_whitelist',
            'sas_customer_whitelist', 'sas_id_blocking_system', 'sas_country_security',
            'sas_unblock_requests', 'sas_schema_migrations',

            // Active service configuration, providers, dispatch & cards/crypto/giftcards
            'sas_apis', 'sas_gateway_api_credentials', 'sas_api_marketplace_listings',
            'sas_api_requests', 'sas_products', 'sas_site_details', 'sas_settings',
            'sas_service_control', 'sas_global_service_control',
            'sas_service_attempts', 'sas_service_attempt_events',
            'sas_service_dispatch_leases', 'sas_service_capability_matrix',
            'sas_service_abuse_events', 'sas_aggregator_health',
            'sas_daily_purchase_limit', 'sas_daily_purchase_tracker',
            'sas_validated_user_purchase_id_list', 'sas_reconciliation_limits',
            'sas_admin_payment_orders', 'sas_admin_payments',
            'sas_crypto_transactions', 'sas_crypto_withdrawals',
            'sas_crypto_trade_orders', 'sas_crypto_trade_events',
            'sas_crypto_quote_locks', 'sas_crypto_chain_deposits', 'sas_crypto_signer_outbox',
            'sas_giftcard_inventory', 'sas_global_giftcard_products',
            'sas_giftcard_orders', 'sas_giftcard_order_events',
            'sas_giftcard_escrows', 'sas_giftcard_escrow_events',
            'sas_virtualcard_orders', 'sas_virtualcard_order_events', 'sas_virtual_cards_v2',
            'sas_mail_queue', 'sas_mail_drafts', 'sas_email_templates',
            'sas_spadmin_style_templates', 'sas_dashboard_cache',
        );
    }
}

if (!function_exists('bc_db_cleaner_known_archaic_tables')) {
    function bc_db_cleaner_known_archaic_tables() {
        return array(
            'sas_virtualcard_holders',
            'sas_virtualcard_purchaseds',
            'sas_nairacard_status',
            'sas_dollarcard_status',
        );
    }
}

if (!function_exists('bc_db_cleaner_dynamic_active_regexes')) {
    function bc_db_cleaner_dynamic_active_regexes() {
        return array(
            '/^sas_(?:airtime|betting|bulk_sms|shared_data|sme_data|cg_data|dd_data|cable|exam|electric|datacard|rechargecard)_status$/i',
            '/^sas_(?:smart|agent|api)_(?:card_funding_|card_transaction_)?parameter_values$/i',
        );
    }
}

if (!function_exists('bc_db_cleaner_is_protected_table')) {
    function bc_db_cleaner_is_protected_table($table) {
        $lower = strtolower((string)$table);
        foreach (bc_db_cleaner_protected_tables() as $core) {
            if ($lower === strtolower($core)) {
                return true;
            }
        }
        foreach (bc_db_cleaner_dynamic_active_regexes() as $pattern) {
            if (preg_match($pattern, $lower) === 1) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('bc_db_cleaner_scan_codebase')) {
    function bc_db_cleaner_scan_codebase($root_dir = null) {
        if ($root_dir === null || $root_dir === '') {
            $root_dir = dirname(__DIR__);
        }
        $root_dir = rtrim($root_dir, '/\\');

        $scan_dirs = array(
            $root_dir . '/web',
            $root_dir . '/func',
            $root_dir . '/bc-admin',
            $root_dir . '/bc-spadmin',
            $root_dir . '/api',
            $root_dir . '/webhook',
            $root_dir . '/cron',
        );

        $files = array();
        foreach ($scan_dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it as $f) {
                if (!$f->isFile()) {
                    continue;
                }
                if (strtolower($f->getExtension()) !== 'php') {
                    continue;
                }
                $real = $f->getRealPath();
                if ($real === false) {
                    continue;
                }
                $base = basename($real);
                if (in_array($base, array(
                    'DatabaseTableCleaner.php',
                    'cleanup_platform.php',
                    'bc-db-table-cleaner.php',
                    'bc-db-table-cleaner-view.php',
                ), true)) {
                    continue;
                }
                $files[] = $real;
            }
        }

        $root_phps = glob($root_dir . '/*.php');
        if (is_array($root_phps)) {
            foreach ($root_phps as $rp) {
                if (is_file($rp)) {
                    $files[] = $rp;
                }
            }
        }

        $migration_dirs = array(
            dirname($root_dir) . '/migrations',
            $root_dir . '/migrations',
        );
        foreach ($migration_dirs as $mdir) {
            if (!is_dir($mdir)) {
                continue;
            }
            $sqls = glob($mdir . '/*.sql');
            if (is_array($sqls)) {
                foreach ($sqls as $sf) {
                    if (is_file($sf)) {
                        $files[] = $sf;
                    }
                }
            }
        }

        $files = array_values(array_unique($files));
        $schema_tables = array();
        $runtime_chunks = array();

        foreach ($files as $path) {
            $raw = @file_get_contents($path);
            if ($raw === false || $raw === '') {
                continue;
            }
            $lines = preg_split('/\R/', $raw);
            if (!is_array($lines)) {
                continue;
            }
            foreach ($lines as $line) {
                if (preg_match_all('/CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s*`?([A-Za-z0-9_]+)`?/i', $line, $m)) {
                    foreach ($m[1] as $tbl) {
                        $schema_tables[strtolower($tbl)] = true;
                    }
                }
                // Strip DDL and pure comment lines so only actual runtime references count.
                if (preg_match('/^\s*(?:\/\/|#|\/\*|\*|--)/', $line)) {
                    continue;
                }
                if (preg_match('/\b(?:CREATE|DROP)\s+TABLE\b/i', $line)) {
                    continue;
                }
                $runtime_chunks[] = strtolower($line);
            }
        }

        return array(
            'schema_tables' => $schema_tables,
            'runtime_corpus' => implode("\n", $runtime_chunks),
            'scanned_files' => count($files),
        );
    }
}

if (!function_exists('bc_db_cleaner_query')) {
    function bc_db_cleaner_query($db, $sql) {
        $res = mysqli_query($db, $sql);
        if ($res === false) {
            throw new RuntimeException('Database table cleaner could not complete a query.');
        }
        return $res;
    }
}

if (!function_exists('bc_db_cleaner_archive_name')) {
    function bc_db_cleaner_archive_name($table, $date = null) {
        $d = ($date !== null && preg_match('/^\d{8}$/', (string)$date)) ? (string)$date : date('Ymd');
        $prefix = '_deprecated_' . $d . '_';
        $candidate = $prefix . $table;
        if (strlen($candidate) <= 64) {
            return $candidate;
        }
        $suffix = '_' . substr(sha1($table), 0, 6);
        $max_tbl_len = 64 - strlen($prefix) - strlen($suffix);
        return $prefix . substr($table, 0, max(1, $max_tbl_len)) . $suffix;
    }
}

if (!function_exists('bc_db_cleaner_plan')) {
    function bc_db_cleaner_plan($db, $root_dir = null) {
        $scan = bc_db_cleaner_scan_codebase($root_dir);
        $schema_tables = $scan['schema_tables'];
        $runtime_corpus = $scan['runtime_corpus'];

        $live_tables = array();
        $q = bc_db_cleaner_query(
            $db,
            "SELECT TABLE_NAME, ENGINE, TABLE_ROWS, (IFNULL(DATA_LENGTH,0) + IFNULL(INDEX_LENGTH,0)) AS SIZE_BYTES, CREATE_TIME " .
            "FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME ASC"
        );
        while ($row = mysqli_fetch_assoc($q)) {
            $tname = (string)($row['TABLE_NAME'] ?? '');
            if ($tname === '' || !bc_db_cleaner_valid_identifier($tname)) {
                continue;
            }
            $live_tables[$tname] = $row;
        }

        // Track incoming foreign key dependencies so no parent table with active FKs can be removed.
        $incoming_fks = array();
        $fk_q = bc_db_cleaner_query(
            $db,
            "SELECT REFERENCED_TABLE_NAME, TABLE_NAME, CONSTRAINT_NAME " .
            "FROM information_schema.KEY_COLUMN_USAGE " .
            "WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL"
        );
        while ($fk = mysqli_fetch_assoc($fk_q)) {
            $ref = (string)($fk['REFERENCED_TABLE_NAME'] ?? '');
            $child = (string)($fk['TABLE_NAME'] ?? '');
            if ($ref !== '' && $child !== '' && $child !== $ref) {
                $incoming_fks[$ref][] = $child;
            }
        }

        $archaic_set = array_flip(array_map('strtolower', bc_db_cleaner_known_archaic_tables()));
        $candidates = array();
        $protected_count = 0;
        $fk_blocked_count = 0;

        foreach ($live_tables as $tname => $meta) {
            $lower = strtolower($tname);
            $is_archived_prefix = (strpos($lower, '_deprecated_') === 0);

            if (!$is_archived_prefix && bc_db_cleaner_is_protected_table($tname)) {
                $protected_count++;
                continue;
            }

            $has_runtime_ref = false;
            if (!$is_archived_prefix && $runtime_corpus !== '') {
                $has_runtime_ref = (preg_match('/\b' . preg_quote($lower, '/') . '\b/', $runtime_corpus) === 1);
            }

            if ($has_runtime_ref && !isset($archaic_set[$lower])) {
                $protected_count++;
                continue;
            }

            $in_schema = isset($schema_tables[$lower]);
            if (isset($archaic_set[$lower])) {
                $category = 'archaic';
                $reason = 'Explicitly retired legacy table with no active function.';
            } elseif ($is_archived_prefix) {
                $category = 'archived';
                $reason = 'Previously archived with _deprecated_ prefix; ready for permanent drop if no longer needed.';
            } elseif (!$in_schema) {
                $category = 'orphan';
                $reason = 'Not declared in active schema/migrations and has 0 runtime PHP/SQL references.';
            } else {
                $category = 'unreferenced';
                $reason = 'Defined in CREATE TABLE only; 0 runtime PHP/SQL references found (note: future schema updates may recreate if still in bc-tables.php).';
            }

            $fk_children = isset($incoming_fks[$tname]) ? array_values(array_unique($incoming_fks[$tname])) : array();
            $blocked_by_fk = !empty($fk_children);
            if ($blocked_by_fk) {
                $fk_blocked_count++;
            }

            $candidates[$tname] = array(
                'table' => $tname,
                'category' => $category,
                'reason' => $reason,
                'engine' => (string)($meta['ENGINE'] ?? 'Unknown'),
                'rows' => (int)($meta['TABLE_ROWS'] ?? 0),
                'size_kb' => round(((int)($meta['SIZE_BYTES'] ?? 0)) / 1024, 2),
                'create_time' => (string)($meta['CREATE_TIME'] ?? ''),
                'in_schema' => $in_schema,
                'is_archived' => $is_archived_prefix,
                'blocked_by_fk' => $blocked_by_fk,
                'fk_children' => $fk_children,
            );
        }

        $sig = array();
        foreach ($candidates as $tbl => $c) {
            $sig[$tbl] = array($c['category'], $c['blocked_by_fk'], $c['is_archived']);
        }

        $plan = array(
            'total_live_tables' => count($live_tables),
            'protected_count' => $protected_count,
            'fk_blocked_count' => $fk_blocked_count,
            'scanned_files' => (int)$scan['scanned_files'],
            'candidates' => $candidates,
            'live_table_names' => array_keys($live_tables),
        );
        $plan['hash'] = hash('sha256', json_encode($sig));
        return $plan;
    }
}

if (!function_exists('bc_db_cleaner_execute')) {
    function bc_db_cleaner_execute($db, $root_dir, $selected_tables, $action, $expected_hash) {
        if (!in_array($action, array('archive', 'drop'), true)) {
            throw new InvalidArgumentException('Invalid cleanup action requested.');
        }
        if (!is_string($expected_hash) || preg_match('/^[a-f0-9]{64}$/D', $expected_hash) !== 1) {
            throw new RuntimeException('A fresh preview scan is required before executing table cleanup.');
        }
        if (!is_array($selected_tables) || empty($selected_tables)) {
            throw new InvalidArgumentException('Select at least one redundant table to clean.');
        }

        $clean_selected = array();
        foreach ($selected_tables as $tbl) {
            if (!bc_db_cleaner_valid_identifier($tbl)) {
                throw new InvalidArgumentException('Invalid table identifier supplied.');
            }
            $clean_selected[] = (string)$tbl;
        }
        $clean_selected = array_values(array_unique($clean_selected));

        $plan = bc_db_cleaner_plan($db, $root_dir);
        if (!hash_equals($plan['hash'], $expected_hash)) {
            throw new RuntimeException('Database table list changed since your preview. Refresh the scan and try again.');
        }

        $candidates = $plan['candidates'];
        $live_lookup = array_flip(array_map('strtolower', $plan['live_table_names']));
        $ops = array();

        foreach ($clean_selected as $tbl) {
            if (bc_db_cleaner_is_protected_table($tbl)) {
                throw new RuntimeException("Protected core table '{$tbl}' cannot be modified or dropped.");
            }
            if (!isset($candidates[$tbl])) {
                throw new RuntimeException("Table '{$tbl}' is not an eligible redundant table.");
            }
            if (!empty($candidates[$tbl]['blocked_by_fk'])) {
                throw new RuntimeException("Table '{$tbl}' has active incoming foreign key references and cannot be removed.");
            }
            if ($action === 'archive') {
                if (!empty($candidates[$tbl]['is_archived'])) {
                    throw new RuntimeException("Table '{$tbl}' is already archived with a _deprecated_ prefix. Choose Permanent Drop to remove it.");
                }
                $target = bc_db_cleaner_archive_name($tbl);
                if (isset($live_lookup[strtolower($target)])) {
                    throw new RuntimeException("Archive target name '{$target}' already exists.");
                }
                $ops[] = array('table' => $tbl, 'target' => $target, 'rows' => $candidates[$tbl]['rows'], 'category' => $candidates[$tbl]['category']);
            } else {
                $ops[] = array('table' => $tbl, 'target' => null, 'rows' => $candidates[$tbl]['rows'], 'category' => $candidates[$tbl]['category']);
            }
        }

        $completed = array();
        foreach ($ops as $op) {
            $tbl = $op['table'];
            if ($action === 'archive') {
                $target = $op['target'];
                bc_db_cleaner_query($db, "RENAME TABLE `{$tbl}` TO `{$target}`");
            } else {
                bc_db_cleaner_query($db, "DROP TABLE IF EXISTS `{$tbl}`");
            }
            $completed[] = $op;
        }

        return array(
            'action' => $action,
            'plan_hash' => $plan['hash'],
            'completed' => $completed,
        );
    }
}
