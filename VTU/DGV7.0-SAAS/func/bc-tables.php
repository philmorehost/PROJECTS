<?php
// ─────────────────────────────────────────────────────────────────────────────────────────────────
// SCHEMA VERSION GATE
//
// This file is the schema/migration file, but it is included by EVERY mobile API request
// (api/app-backend/app-config.php), every admin page (bc-admin-config.php), every super-admin page
// (bc-spadmin-config.php), a couple of web endpoints and every cron run. Running it unconditionally
// means hundreds of DDL statements before any page logic starts - 528 mysqli_query call sites, 146
// CREATE TABLE IF NOT EXISTS, 54 SHOW COLUMNS, 23 SHOW INDEX and 127 conditional ALTERs. Each one is a
// round trip, and DDL takes metadata locks, so concurrent requests serialise on them: that is why every
// page felt slow and why transactions seemed to hang before doing anything.
//
// >>> BUMP BC_TABLES_VERSION EVERY TIME YOU ADD OR CHANGE ANYTHING BELOW. <<<
// If you do not, installations that already recorded the current value will never run your change.
// The marker is written only after the whole file completes, so a partial run (fatal error, timeout)
// leaves no marker and the next request runs the file again - everything here is written to be
// repeatable, which is what makes that safe.
// To force a full run regardless (installer, debugging): $GLOBALS['bc_tables_force_run'] = true;
if (!defined('BC_TABLES_VERSION')) define('BC_TABLES_VERSION', '2026.12.19-fresh-install-1');

if (!function_exists('bc_ensure_wallet_transactional_schema')) {
    function bc_ensure_wallet_transactional_schema($connection_server) {
        if (!($connection_server instanceof mysqli)) return;
        @mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_wallet_mutation_events (
            event_key CHAR(64) NOT NULL PRIMARY KEY, payload_hash CHAR(64) NOT NULL,
            vendor_id INT UNSIGNED NOT NULL, actor VARCHAR(240) NOT NULL,
            direction VARCHAR(6) NOT NULL, reference VARCHAR(225) NOT NULL,
            amount DECIMAL(30,8) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX wallet_event_lookup(vendor_id,reference)
        ) ENGINE=InnoDB");
        @mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_payhub_deposits (
            provider_reference VARCHAR(128) NOT NULL,
            fingerprint CHAR(64) NOT NULL,
            vendor_id INT UNSIGNED NOT NULL,
            target VARCHAR(16) NOT NULL,
            username VARCHAR(225) NOT NULL DEFAULT '',
            account_number CHAR(10) NOT NULL,
            gross_minor BIGINT UNSIGNED NOT NULL,
            fee_minor BIGINT UNSIGNED NOT NULL,
            net_minor BIGINT UNSIGNED NOT NULL,
            local_reference VARCHAR(160) NOT NULL,
            state VARCHAR(24) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            credited_at TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (provider_reference),
            UNIQUE KEY uq_payhub_local_reference (local_reference),
            KEY idx_payhub_owner (vendor_id, target, username),
            KEY idx_payhub_account (account_number)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $chk_api_ref = @mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_transactions` LIKE 'api_reference'");
        if ($chk_api_ref && mysqli_num_rows($chk_api_ref) === 0) {
            @mysqli_query($connection_server, "ALTER TABLE `sas_transactions` ADD COLUMN api_reference VARCHAR(225) AFTER reference");
        }

        $wallet_tables = ['sas_users', 'sas_vendors', 'sas_user_banks', 'sas_vendor_banks', 'sas_transactions', 'sas_vendor_transactions', 'sas_wallet_mutation_events', 'sas_payhub_deposits', 'sas_payment_gateways', 'sas_super_admin_payment_gateways'];
        $in_list = "'" . implode("','", $wallet_tables) . "'";
        $q_eng = @mysqli_query($connection_server, "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($in_list)");
        if ($q_eng) {
            $non_innodb = [];
            while ($q_eng && ($r_eng = mysqli_fetch_assoc($q_eng))) {
                if (strtoupper((string)($r_eng['ENGINE'] ?? '')) !== 'INNODB') {
                    $non_innodb[] = $r_eng['TABLE_NAME'];
                }
            }
            mysqli_free_result($q_eng);
            if (!empty($non_innodb)) {
                $orig_mode = null;
                $qm = @mysqli_query($connection_server, "SELECT @@SESSION.sql_mode AS m");
                if ($qm && ($rm = mysqli_fetch_assoc($qm))) $orig_mode = $rm['m'];
                foreach ($non_innodb as $tbl) {
                    if (!@mysqli_query($connection_server, "ALTER TABLE `$tbl` ENGINE=InnoDB")) {
                        if ($orig_mode !== null) @mysqli_query($connection_server, "SET SESSION sql_mode=''");
                        @mysqli_query($connection_server, "ALTER TABLE `$tbl` ENGINE=InnoDB");
                        if ($orig_mode !== null) @mysqli_query($connection_server, "SET SESSION sql_mode='" . mysqli_real_escape_string($connection_server, $orig_mode) . "'");
                    }
                }
            }
        }
    }
}

if ($connection_server && empty($GLOBALS['bc_tables_force_run'])) {
    // Two cheap statements instead of hundreds: an options lookup and one data-dictionary probe.
    $bc_schema_marker = null;
    $q_bc_marker = @mysqli_query($connection_server, "SELECT option_value FROM sas_super_admin_options WHERE option_name='bc_schema_version' LIMIT 1");
    if ($q_bc_marker && ($r_bc_marker = mysqli_fetch_assoc($q_bc_marker))) $bc_schema_marker = $r_bc_marker['option_value'];

    if ($bc_schema_marker === BC_TABLES_VERSION) {
        // The marker is only written after a complete run, but confirm one core table exists so that a
        // restored/emptied database cannot be told "schema is current".
        $q_bc_core = @mysqli_query($connection_server, "SHOW TABLES LIKE 'sas_users'");
        if ($q_bc_core && mysqli_num_rows($q_bc_core) > 0) {
            return; // schema is already at BC_TABLES_VERSION
        }
    }
}

if ($connection_server) {
//Create Super Admin Table
$create_super_admin_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_super_admin (id INT NOT NULL AUTO_INCREMENT, email VARCHAR(225) NOT NULL, password VARCHAR(225) NOT NULL, firstname VARCHAR(225) NOT NULL, lastname VARCHAR(225) NOT NULL, phone_number VARCHAR(225) NOT NULL, gender VARCHAR(225) NOT NULL, home_address VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, reg_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, last_login VARCHAR(225), totp_secret VARCHAR(225), two_factor_type VARCHAR(20) DEFAULT 'none', security_pin VARCHAR(255), is_blocked TINYINT(1) DEFAULT 0, failed_login_count INT DEFAULT 0, last_failed_login TIMESTAMP NULL, failed_pin_count INT DEFAULT 0, last_failed_pin TIMESTAMP NULL, smtp_host VARCHAR(255) DEFAULT NULL, smtp_user VARCHAR(255) DEFAULT NULL, smtp_pass VARCHAR(255) DEFAULT NULL, smtp_port VARCHAR(50) DEFAULT NULL, smtp_sec VARCHAR(50) DEFAULT NULL, PRIMARY KEY (id))");

if ($create_super_admin_table) {
    $cols = [
        "security_pin" => "VARCHAR(255)",
        "is_blocked" => "TINYINT(1) DEFAULT 0",
        "failed_login_count" => "INT DEFAULT 0",
        "last_failed_login" => "TIMESTAMP NULL",
        "failed_pin_count" => "INT DEFAULT 0",
        "last_failed_pin" => "TIMESTAMP NULL",
        "smtp_host" => "VARCHAR(255) DEFAULT NULL",
        "smtp_user" => "VARCHAR(255) DEFAULT NULL",
        "smtp_pass" => "VARCHAR(255) DEFAULT NULL",
        "smtp_port" => "VARCHAR(50) DEFAULT NULL",
        "smtp_sec" => "VARCHAR(50) DEFAULT NULL",
        "totp_last_step" => "BIGINT NOT NULL DEFAULT 0",
        "google_id" => "VARCHAR(255) DEFAULT NULL"
    ];
    $res = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_super_admin");
    $existing = []; while ($res && ($r = mysqli_fetch_assoc($res))) $existing[] = $r['Field'];
    foreach($cols as $col => $def) {
        if(!in_array($col, $existing)) mysqli_query($connection_server, "ALTER TABLE sas_super_admin ADD COLUMN $col $def");
    }
}

//Create Super Admin Status Message Table
$create_super_admin_status_message_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_super_admin_status_messages (message LONGTEXT NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

//Create Vendors Table
$create_vendor_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_vendors (id INT NOT NULL AUTO_INCREMENT, email VARCHAR(225) NOT NULL, password VARCHAR(225) NOT NULL, firstname VARCHAR(225) NOT NULL, lastname VARCHAR(225) NOT NULL, phone_number VARCHAR(225) NOT NULL, balance DECIMAL(65,30) UNSIGNED NOT NULL, website_url VARCHAR(225) NOT NULL, home_address VARCHAR(225) NOT NULL, bank_code VARCHAR(225), account_number VARCHAR(225), bvn VARCHAR(225), nin VARCHAR(225), status INT UNSIGNED NOT NULL, reg_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, last_login VARCHAR(225), force_security_pin TINYINT(1) DEFAULT 0, force_2fa TINYINT(1) DEFAULT 0, force_google_sso TINYINT(1) DEFAULT 0, force_kyc TINYINT(1) NOT NULL DEFAULT 0, totp_secret VARCHAR(225), two_factor_type VARCHAR(20) DEFAULT 'none', google_client_id VARCHAR(225), security_pin VARCHAR(255), is_blocked TINYINT(1) DEFAULT 0, failed_login_count INT DEFAULT 0, last_failed_login TIMESTAMP NULL, failed_pin_count INT DEFAULT 0, last_failed_pin TIMESTAMP NULL, smtp_host VARCHAR(255) DEFAULT NULL, smtp_user VARCHAR(255) DEFAULT NULL, smtp_pass VARCHAR(255) DEFAULT NULL, smtp_port VARCHAR(50) DEFAULT NULL, smtp_sec VARCHAR(50) DEFAULT NULL, PRIMARY KEY (id))");

// Keep existing databases aligned with the canonical vendor schema.
if ($create_vendor_table) {
    $force_kyc_column = @mysqli_query($connection_server, "SHOW COLUMNS FROM sas_vendors LIKE 'force_kyc'");
    if ($force_kyc_column && mysqli_num_rows($force_kyc_column) === 0) {
        if (!@mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN force_kyc TINYINT(1) NOT NULL DEFAULT 0")) {
            error_log('[DGV-SCHEMA] Could not add sas_vendors.force_kyc; schema version was not advanced.');
            return;
        }
    } elseif (!$force_kyc_column) {
        error_log('[DGV-SCHEMA] Could not inspect sas_vendors.force_kyc; schema version was not advanced.');
        return;
    }
} else {
    error_log('[DGV-SCHEMA] Could not create or inspect sas_vendors; schema version was not advanced.');
    return;
}

if ($create_vendor_table) {
    $cols = [
        "security_pin" => "VARCHAR(255)",
        "is_blocked" => "TINYINT(1) DEFAULT 0",
        "failed_login_count" => "INT DEFAULT 0",
        "last_failed_login" => "TIMESTAMP NULL",
        "failed_pin_count" => "INT DEFAULT 0",
        "last_failed_pin" => "TIMESTAMP NULL",
        "smtp_host" => "VARCHAR(255) DEFAULT NULL",
        "smtp_user" => "VARCHAR(255) DEFAULT NULL",
        "smtp_pass" => "VARCHAR(255) DEFAULT NULL",
        "smtp_port" => "VARCHAR(50) DEFAULT NULL",
        "smtp_sec" => "VARCHAR(50) DEFAULT NULL",
        "hollatags_username" => "VARCHAR(255) DEFAULT NULL",
        "hollatags_password" => "VARCHAR(255) DEFAULT NULL",
        "hollatags_ussd_code" => "VARCHAR(50) DEFAULT NULL",
        "ussd_activation_fee" => "DECIMAL(10,2) DEFAULT 0.00",
        "ussd_per_call_charge" => "DECIMAL(10,2) DEFAULT 0.00",
        "ussd_channel_mode" => "VARCHAR(20) DEFAULT 'Both'",
        "ussd_access" => "TINYINT(1) NOT NULL DEFAULT 0",
        "support_whatsapp" => "VARCHAR(20) DEFAULT ''",
        "kyc_status" => "INT DEFAULT 0",
        "email_verified_at" => "DATETIME NULL",
        "onboarding_compliance_review" => "TEXT NULL",
        "identity_api_enabled" => "TINYINT(1) DEFAULT 0",
        // NULL = inherit the super-admin global default; 1 = this vendor forces login OTP on;
        // 0 = this vendor has opted out (their own account only).
        "login_otp_enabled" => "TINYINT(1) NULL DEFAULT NULL",
        // END USER accounts: 1 requires OTP for this vendor; the platform policy
        // can require it for all vendors regardless of this value.
        "user_login_otp_enabled" => "TINYINT(1) NULL DEFAULT NULL",
        // 1 = Super admin enabled Security PIN-only recovery mode for this vendor.
        "pin_only_mode" => "TINYINT(1) NOT NULL DEFAULT 0"
    ];
    $res = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_vendors");
    $existing = []; while ($res && ($r = mysqli_fetch_assoc($res))) $existing[] = $r['Field'];
    foreach($cols as $col => $def) {
        if(!in_array($col, $existing)) mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN $col $def");
    }
    // Check for and add subscription columns if they don't exist
    $vendor_columns = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_vendors");
    $existing_columns = [];
    while ($vendor_columns && ($col = mysqli_fetch_assoc($vendor_columns))) {
        $existing_columns[] = $col['Field'];
    }

    if (!in_array('expiry_date', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN expiry_date DATE NULL");
    }

    if (!in_array('start_date', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN start_date DATE NULL");
    }

    if (!in_array('current_billing_id', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN current_billing_id INT NULL");
    }

    if (!in_array('crypto_withdrawal_approval', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN crypto_withdrawal_approval TINYINT(1) DEFAULT 1");
    }

    if (!in_array('withdrawal_fee', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN withdrawal_fee DECIMAL(10,2) DEFAULT 0.00");
    }

    if (!in_array('approve_withdrawal', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN approve_withdrawal TINYINT(1) DEFAULT 1");
    }

    if (!in_array('crypto_swap_fee', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN crypto_swap_fee DECIMAL(10,2) DEFAULT 0.00");
    }

    if (!in_array('plisio_activated', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN plisio_activated TINYINT(1) DEFAULT 0");
    }

    if (!in_array('payout_activated', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN payout_activated TINYINT(1) DEFAULT 0");
    }

    if (!in_array('payout_provider', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN payout_provider VARCHAR(20) NULL");
    }

    if (!in_array('min_withdrawal_amount', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN min_withdrawal_amount DECIMAL(20,2) DEFAULT 1000.00");
    }

    if (!in_array('max_withdrawal_amount', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN max_withdrawal_amount DECIMAL(20,2) DEFAULT 50000.00");
    }

    if (!in_array('daily_payout_limit', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN daily_payout_limit INT DEFAULT 10");
    }

    if (!in_array('identity_provider', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN identity_provider VARCHAR(20) DEFAULT NULL");
    }

    if (!in_array('nin_card_enabled', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN nin_card_enabled TINYINT(1) DEFAULT 0");
    }

    if (!in_array('nin_card_fee', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN nin_card_fee DECIMAL(10,2) DEFAULT 300.00");
    }

    if (!in_array('nin_card_fee_agent', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN nin_card_fee_agent DECIMAL(10,2) DEFAULT 250.00");
    }

    if (!in_array('nin_card_fee_api', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN nin_card_fee_api DECIMAL(10,2) DEFAULT 200.00");
    }

    if (!in_array('bvn_verify_enabled', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN bvn_verify_enabled TINYINT(1) DEFAULT 0");
    }

    if (!in_array('bvn_verify_fee', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN bvn_verify_fee DECIMAL(10,2) DEFAULT 200.00");
    }

    if (!in_array('bvn_verify_fee_agent', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN bvn_verify_fee_agent DECIMAL(10,2) DEFAULT 150.00");
    }

    if (!in_array('bvn_verify_fee_api', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN bvn_verify_fee_api DECIMAL(10,2) DEFAULT 100.00");
    }

    if (!in_array('reg_otp_enabled', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN reg_otp_enabled TINYINT(1) DEFAULT 1");
    }

    if (!in_array('trans_email_enabled', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN trans_email_enabled TINYINT(1) DEFAULT 1");
    }

    if (!in_array('identity_api_id', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN identity_api_id INT DEFAULT NULL");
    }

    if (!in_array('force_password_change', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN force_password_change TINYINT(1) NOT NULL DEFAULT 0");
    }

    if (!in_array('totp_last_step', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN totp_last_step BIGINT NOT NULL DEFAULT 0");
    }

    if (!in_array('print_hub_secret', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN print_hub_secret VARCHAR(255) DEFAULT NULL");
    }

    if (!in_array('google_id', $existing_columns)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN google_id VARCHAR(255) DEFAULT NULL");
    }
}

//Create Pending Vendors Table
$create_pending_vendors_table = mysqli_query($connection_server, "
CREATE TABLE IF NOT EXISTS sas_pending_vendors (
    id INT AUTO_INCREMENT PRIMARY KEY,
    website_url VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL,
    password VARCHAR(255) NOT NULL,
    firstname VARCHAR(255) NOT NULL,
    lastname VARCHAR(255) NOT NULL,
    phone_number VARCHAR(50) NOT NULL,
    home_address TEXT NOT NULL,
    billing_package_id INT NOT NULL,
    payment_method VARCHAR(50) NOT NULL,
    payment_status VARCHAR(50) NOT NULL DEFAULT 'pending', -- Added here
    paystack_reference VARCHAR(255) NULL,
    status INT NOT NULL DEFAULT 0,
    reg_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (email),
    UNIQUE (website_url)) ENGINE=InnoDB");


// Add columns to pending vendors as well
$check_pending_cols = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_pending_vendors");
if ($check_pending_cols) {
    $pending_existing = [];
    while ($check_pending_cols && ($c = mysqli_fetch_assoc($check_pending_cols))) $pending_existing[] = $c['Field'];

    if (!in_array('min_withdrawal_amount', $pending_existing)) {
        mysqli_query($connection_server, "ALTER TABLE sas_pending_vendors ADD COLUMN min_withdrawal_amount DECIMAL(20,2) DEFAULT 1000.00");
    }
    if (!in_array('max_withdrawal_amount', $pending_existing)) {
        mysqli_query($connection_server, "ALTER TABLE sas_pending_vendors ADD COLUMN max_withdrawal_amount DECIMAL(20,2) DEFAULT 50000.00");
    }
    if (!in_array('daily_payout_limit', $pending_existing)) {
        mysqli_query($connection_server, "ALTER TABLE sas_pending_vendors ADD COLUMN daily_payout_limit INT DEFAULT 10");
    }

    // Every column is added on its own. They used to be grouped under "app_base_url is
    // missing", so a table that already had app_base_url but was missing any of the later
    // columns never received them - and the add-vendor INSERT, which names every column,
    // then failed with an unknown-column error while the pre-checks still passed.
    $pending_column_ddl = [
        'price_snapshot' => "ALTER TABLE sas_pending_vendors ADD COLUMN price_snapshot TEXT NULL",
        'payment_evidence' => "ALTER TABLE sas_pending_vendors ADD COLUMN payment_evidence TEXT NULL",
        'email_verified_at' => "ALTER TABLE sas_pending_vendors ADD COLUMN email_verified_at DATETIME NULL",
        'business_name' => "ALTER TABLE sas_pending_vendors ADD COLUMN business_name VARCHAR(190) DEFAULT NULL",
        'business_registration_no' => "ALTER TABLE sas_pending_vendors ADD COLUMN business_registration_no VARCHAR(100) DEFAULT NULL",
        'compliance_review' => "ALTER TABLE sas_pending_vendors ADD COLUMN compliance_review TEXT NULL",

        'app_base_url' => "ALTER TABLE sas_pending_vendors ADD COLUMN app_base_url VARCHAR(255) DEFAULT NULL",
        'order_apk' => "ALTER TABLE sas_pending_vendors ADD COLUMN order_apk TINYINT(1) DEFAULT 0",
        'order_ios' => "ALTER TABLE sas_pending_vendors ADD COLUMN order_ios TINYINT(1) DEFAULT 0",
        'order_playstore' => "ALTER TABLE sas_pending_vendors ADD COLUMN order_playstore TINYINT(1) DEFAULT 0",
        'order_sms_bridge' => "ALTER TABLE sas_pending_vendors ADD COLUMN order_sms_bridge TINYINT(1) DEFAULT 0",
        'domain_registration_fee' => "ALTER TABLE sas_pending_vendors ADD COLUMN domain_registration_fee DECIMAL(10,2) DEFAULT 0",
        'total_amount' => "ALTER TABLE sas_pending_vendors ADD COLUMN total_amount DECIMAL(10,2) DEFAULT 0",
        'whmp_domain_id' => "ALTER TABLE sas_pending_vendors ADD COLUMN whmp_domain_id VARCHAR(255) DEFAULT NULL",
    ];
    foreach ($pending_column_ddl as $pending_column => $pending_ddl) {
        if (in_array($pending_column, $pending_existing, true)) continue;
        // AFTER fails when the referenced column is not there yet, so only use it once the
        // table has been brought up to date by an earlier iteration of this loop.
        if ($pending_column === 'order_sms_bridge' && in_array('order_playstore', $pending_existing, true)) {
            $pending_ddl .= ' AFTER order_playstore';
        }
        mysqli_query($connection_server, $pending_ddl);
        $pending_existing[] = $pending_column;
    }
}

// Add columns to vendors as well
$check_vendor_cols = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_vendors");
$vendor_existing = [];
while ($check_vendor_cols && ($v = mysqli_fetch_assoc($check_vendor_cols))) $vendor_existing[] = $v['Field'];

if (!in_array('app_base_url', $vendor_existing)) {
    mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN app_base_url VARCHAR(255) DEFAULT NULL");
    mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN apk_ordered TINYINT(1) DEFAULT 0");
    mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN ios_ordered TINYINT(1) DEFAULT 0");
    mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN playstore_ordered TINYINT(1) DEFAULT 0");
    mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN sms_bridge_ordered TINYINT(1) DEFAULT 0");
}

if (!in_array('selected_addons', $vendor_existing)) {
    mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN selected_addons TEXT DEFAULT NULL");
}

if (!in_array('total_order_amount', $vendor_existing)) {
    mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN total_order_amount DECIMAL(10,2) DEFAULT 0.00");
}

if (!in_array('access_hash', $vendor_existing)) {
    mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN access_hash VARCHAR(100) UNIQUE DEFAULT NULL AFTER email");
}
// DGV6.90 Migration: Mint or rotate missing/legacy weak portal hashes.
        // Old 32-character hashes are rejected by the portal URL validator. Replace them with
        // random 64-hex bearer tokens so existing vendors get secure, usable portal links too.
        $q_access_hash_missing = mysqli_query($connection_server, "SELECT id FROM sas_vendors WHERE access_hash IS NULL OR access_hash = '' OR access_hash NOT REGEXP '^[a-fA-F0-9]{48,100}$'");
        if ($q_access_hash_missing) {
            while ($q_access_hash_missing && ($r_access_hash_missing = mysqli_fetch_assoc($q_access_hash_missing))) {
                $new_access_hash = bin2hex(random_bytes(32));
                mysqli_query($connection_server, "UPDATE sas_vendors SET access_hash='$new_access_hash' WHERE id='".(int)$r_access_hash_missing['id']."'");
            }
        }

if (!in_array('sms_bridge_ordered', $vendor_existing) && in_array('app_base_url', $vendor_existing)) {
    mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN sms_bridge_ordered TINYINT(1) DEFAULT 0 AFTER playstore_ordered");
}

if (!in_array('ai_marketing_bg', $vendor_existing)) {
    mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN ai_marketing_bg VARCHAR(50) DEFAULT 'midnight'");
}

//Create Vendor Banks Table
$create_vendor_banks_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_vendor_banks (id INT AUTO_INCREMENT PRIMARY KEY, vendor_id INT UNSIGNED NOT NULL, reference VARCHAR(225) NOT NULL, bank_code VARCHAR(225) NOT NULL, bank_name VARCHAR(225) NOT NULL, account_name VARCHAR(225) NOT NULL, account_number VARCHAR(225) NOT NULL, gateway_name VARCHAR(100) DEFAULT 'monnify', status TINYINT(1) DEFAULT 1)");

if ($create_vendor_banks_table) {
    // Branch DG6.9 Migration: Add gateway and status columns
    $bank_cols = ["gateway_name" => "VARCHAR(100) DEFAULT 'monnify'", "status" => "TINYINT(1) DEFAULT 1"];
    $res = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_vendor_banks");
    $existing = []; while ($res && ($r = mysqli_fetch_assoc($res))) $existing[] = $r['Field'];
    foreach($bank_cols as $col => $def) {
        if(!in_array($col, $existing)) mysqli_query($connection_server, "ALTER TABLE sas_vendor_banks ADD COLUMN $col $def");
    }

    // Branch DG6.7 Optimization: Add index to sas_vendor_banks
    $check_idx_vendor_banks = mysqli_query($connection_server, "SHOW INDEX FROM `sas_vendor_banks` WHERE Key_name = 'idx_vendor_id'");
    if ($check_idx_vendor_banks && mysqli_num_rows($check_idx_vendor_banks) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_vendor_banks` ADD INDEX idx_vendor_id (vendor_id)");
    }
}

//Create Vendors Billing Table
$create_vendor_billing_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_vendor_billings (id INT NOT NULL AUTO_INCREMENT, amount VARCHAR(225) NOT NULL, bill_type VARCHAR(225) NOT NULL, description LONGTEXT NOT NULL, starting_date VARCHAR(225), ending_date VARCHAR(225), date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))");

//Create Vendors Paid Bills Table
$create_vendor_paid_bills_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_vendor_paid_bills (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, bill_id INT UNSIGNED NOT NULL, amount VARCHAR(225) NOT NULL, bill_type VARCHAR(225) NOT NULL, description LONGTEXT NOT NULL, starting_date VARCHAR(225), ending_date VARCHAR(225), date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))");

//Create Domain Extensions Table
$create_domain_extensions_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_domain_extensions (id INT NOT NULL AUTO_INCREMENT, extension VARCHAR(20) NOT NULL, price DECIMAL(10,2) NOT NULL, PRIMARY KEY (id), UNIQUE(extension))");
$create_vendor_domain_requests_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_vendor_domain_requests (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, request_type ENUM('registration','change') NOT NULL, current_domain VARCHAR(253) NOT NULL DEFAULT '', requested_domain VARCHAR(253) NOT NULL, quoted_price DECIMAL(12,2) NOT NULL DEFAULT 0.00, status ENUM('pending','processing','approved','rejected') NOT NULL DEFAULT 'pending', vendor_note VARCHAR(500) DEFAULT NULL, decision_note VARCHAR(500) DEFAULT NULL, reviewed_by INT UNSIGNED DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, reviewed_at TIMESTAMP NULL DEFAULT NULL, PRIMARY KEY (id), KEY vendor_status (vendor_id,status), KEY status_created (status,created_at))");

if ($create_domain_extensions_table) {
    $check_promo_col = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_domain_extensions` LIKE 'promo_price'");
    if ($check_promo_col && mysqli_num_rows($check_promo_col) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_domain_extensions` ADD COLUMN promo_price DECIMAL(10,2) DEFAULT 0.00 AFTER price");
    }
}

if ($create_pending_vendors_table) {
    $check_pv_addons = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_pending_vendors LIKE 'selected_addons'");
    if ($check_pv_addons && mysqli_num_rows($check_pv_addons) == 0) {
        mysqli_query($connection_server, "ALTER TABLE sas_pending_vendors ADD COLUMN selected_addons TEXT AFTER order_sms_bridge");
    }
}

//Create Billing Packages Table
$create_billing_packages_table = mysqli_query($connection_server, "
    CREATE TABLE IF NOT EXISTS sas_billing_packages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    price DECIMAL(10, 2) NOT NULL,
    duration_days INT NOT NULL,
    download_url TEXT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

if ($create_billing_packages_table) {
    $check_pkg_dl = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_billing_packages LIKE 'download_url'");
    if ($check_pkg_dl && mysqli_num_rows($check_pkg_dl) == 0) {
        mysqli_query($connection_server, "ALTER TABLE sas_billing_packages ADD COLUMN download_url TEXT DEFAULT NULL AFTER duration_days");
    }
}

if ($create_billing_packages_table) {
    $check_bp_type = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_billing_packages LIKE 'package_type'");
    if ($check_bp_type && mysqli_num_rows($check_bp_type) == 0) {
        mysqli_query($connection_server, "ALTER TABLE sas_billing_packages ADD COLUMN package_type VARCHAR(20) DEFAULT 'subscription' AFTER name");
    }
}

//Create Billing Addons Table
$create_billing_addons_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_billing_addons (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NOT NULL, price DECIMAL(10, 2) NOT NULL, icon VARCHAR(50) DEFAULT 'bi-box-seam', download_url TEXT DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

if ($create_billing_addons_table) {
    $check_addon_dl = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_billing_addons LIKE 'download_url'");
    if ($check_addon_dl && mysqli_num_rows($check_addon_dl) == 0) {
        mysqli_query($connection_server, "ALTER TABLE sas_billing_addons ADD COLUMN download_url TEXT DEFAULT NULL AFTER icon");
    }
}

//Create Vendor Downloads Tracking Table
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_vendor_downloads (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NOT NULL,
    addon_id INT DEFAULT NULL,
    package_id INT DEFAULT NULL,
    token VARCHAR(255) NOT NULL,
    expiry DATETIME NOT NULL,
    download_count INT DEFAULT 0,
    ip_address VARCHAR(50) DEFAULT NULL,
    last_download_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX (token),
    INDEX (vendor_id)
)");

if ($create_billing_addons_table) {
    $check_addons_seed = mysqli_query($connection_server, "SELECT id FROM sas_billing_addons LIMIT 1");
    if ($check_addons_seed && mysqli_num_rows($check_addons_seed) == 0) {
        // Only seed if functions exist
        if(function_exists('getSuperAdminOption')) {
            $default_addons = [
                ['Android APK', getSuperAdminOption('apk_development_price', '0'), 'bi-android2'],
                ['iOS App', getSuperAdminOption('ios_development_price', '0'), 'bi-apple'],
                ['PlayStore Listing', getSuperAdminOption('playstore_listing_price', '0'), 'bi-google-play'],
                ['PrintHub APP', getSuperAdminOption('sms_bridge_price', '0'), 'bi-chat-dots']
            ];
            foreach($default_addons as $da) {
                $da_name = mysqli_real_escape_string($connection_server, $da[0]);
                $da_price = mysqli_real_escape_string($connection_server, $da[1]);
                $da_icon = mysqli_real_escape_string($connection_server, $da[2]);
                mysqli_query($connection_server, "INSERT INTO sas_billing_addons (name, price, icon) VALUES ('$da_name', '$da_price', '$da_icon')");
            }
        }
    }
}

//Create Vendor Status Message Table
$create_vendor_status_message_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_vendor_status_messages (vendor_id INT UNSIGNED NOT NULL, message LONGTEXT NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

//Create User Table
$create_user_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_users (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, email VARCHAR(225) NOT NULL, username VARCHAR(225) NOT NULL, password VARCHAR(225) NOT NULL, phone_number VARCHAR(225) NOT NULL, balance DECIMAL(65,30) UNSIGNED NOT NULL, firstname VARCHAR(225) NOT NULL, lastname VARCHAR(225) NOT NULL, othername VARCHAR(225), home_address VARCHAR(225) NOT NULL, bank_code VARCHAR(225), account_number VARCHAR(225), bvn VARCHAR(225), nin VARCHAR(225), transaction_pin BIGINT, security_quest BIGINT, security_answer VARCHAR(225), referral_id VARCHAR(225), referral_bonus_awarded TINYINT(1) DEFAULT 0, account_level INT UNSIGNED NOT NULL, api_key VARCHAR(225) NOT NULL, api_status INT UNSIGNED NOT NULL, status INT UNSIGNED NOT NULL, reg_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, last_login VARCHAR(225), google_id VARCHAR(225), totp_secret VARCHAR(225), two_factor_type VARCHAR(20) DEFAULT 'none', security_pin VARCHAR(255), is_blocked TINYINT(1) DEFAULT 0, failed_login_count INT DEFAULT 0, last_failed_login TIMESTAMP NULL, failed_pin_count INT DEFAULT 0, last_failed_pin TIMESTAMP NULL, kyc_status TINYINT(1) DEFAULT 0, kyc_id_expiry VARCHAR(50) DEFAULT NULL, kyc_refresh_required TINYINT(1) DEFAULT 0, kyc_id_ok TINYINT(1) DEFAULT 0, PRIMARY KEY (id))");

if ($create_user_table) {
    $cols = [
        "security_pin" => "VARCHAR(255)",
        "is_blocked" => "TINYINT(1) DEFAULT 0",
        "failed_login_count" => "INT DEFAULT 0",
        "last_failed_login" => "TIMESTAMP NULL",
        "failed_pin_count" => "INT DEFAULT 0",
        "last_failed_pin" => "TIMESTAMP NULL",
        "last_low_balance_email" => "TIMESTAMP NULL",
        "last_weekly_sales_email" => "TIMESTAMP NULL",
        "last_inactivity_email" => "TIMESTAMP NULL",
        "kyc_status" => "TINYINT(1) DEFAULT 0",
        "kyc_id_expiry" => "VARCHAR(50) DEFAULT NULL",
        "kyc_refresh_required" => "TINYINT(1) DEFAULT 0",
        "kyc_id_ok" => "TINYINT(1) DEFAULT 0",
        // Manual (non-API) KYC timeline, used by bc-admin/KYCManagement.php. Created here as well as in
        // bc-config.php so the vendor console does not depend on a visitor hitting a front-end page first.
        "kyc_submitted_at" => "DATETIME NULL",
        "kyc_reviewed_at" => "DATETIME NULL",
        // API (provider) identity verification: kyc_api_verified=1 means the BVN/NIN was confirmed
        // against the provider's records for this account holder, not merely typed in.
        "kyc_api_verified" => "TINYINT(1) DEFAULT 0",
        "kyc_provider" => "VARCHAR(40) DEFAULT NULL",
        "kyc_provider_ref" => "VARCHAR(120) DEFAULT NULL",
        "kyc_provider_data" => "LONGTEXT NULL",
        "kyc_api_verified_at" => "DATETIME NULL",
        // ─── Transaction-failure abuse guard ─────────────────────────────────────
        // Counters live ON the user row on purpose: the pre-transaction check then costs no
        // extra query beyond the user lookup every flow already performs. See
        // bc_tx_failure_guard_check() / bc_tx_failure_record() in bc-func.php.
        // tx_fail_service scopes the current window/streak to one service, so switching service
        // does not accumulate across services; tx_lock_service NULL means the lock is global.
        "tx_fail_streak"       => "INT DEFAULT 0",
        "tx_fail_window_count" => "INT DEFAULT 0",
        "tx_fail_window_start" => "DATETIME NULL",
        "tx_fail_service"      => "VARCHAR(40) DEFAULT NULL",
        "tx_lock_until"        => "DATETIME NULL",
        "tx_lock_service"      => "VARCHAR(40) DEFAULT NULL",
        "tx_lock_reason"       => "VARCHAR(255) DEFAULT NULL",
        // Referral ("Refer and Earn"). These two columns are created by the CREATE TABLE above on a
        // fresh install, but CREATE TABLE IF NOT EXISTS never alters an existing table - so every
        // upgraded install was missing them. web/api/referral.php then hit an SQL error, and PHP 8
        // turns "mysqli_stmt_get_result(false)" into a fatal TypeError, which surfaced in the apps
        // as "The server returned an error (HTTP 500)" on the Refer and Earn screen.
        "referral_id"            => "VARCHAR(225)",
        "referral_bonus_awarded" => "TINYINT(1) DEFAULT 0",
        "country"                => "VARCHAR(100) NULL DEFAULT NULL",
        "email_verified"         => "TINYINT(1) NOT NULL DEFAULT 1",
        "force_password_change"  => "TINYINT(1) NOT NULL DEFAULT 0",
        "api_key_created_at"     => "DATETIME NULL",
        "api_key_expires_at"     => "DATETIME NULL",
        "totp_last_step"         => "BIGINT NOT NULL DEFAULT 0",
        "api_domain"             => "VARCHAR(255) NULL DEFAULT NULL",
        "api_domain_verified"    => "TINYINT(1) NOT NULL DEFAULT 0",
        "api_domain_token"       => "VARCHAR(64) NULL DEFAULT NULL",
        "api_domain_verified_at" => "DATETIME NULL DEFAULT NULL",
        "pin"                    => "VARCHAR(4) NULL DEFAULT NULL",
        "liveliness_video"       => "VARCHAR(255) NULL DEFAULT NULL",
        "liveliness_picture"     => "VARCHAR(255) NULL DEFAULT NULL",
        "govt_id_card"           => "VARCHAR(255) NULL DEFAULT NULL",
        "kyc_id_type"            => "VARCHAR(100) NULL DEFAULT NULL",
        "kyc_id_image"           => "VARCHAR(255) NULL DEFAULT NULL",
        "kyc_face_image"         => "VARCHAR(255) NULL DEFAULT NULL",
        "kyc_picture_ok"         => "TINYINT(1) DEFAULT 0",
        "kyc_video_ok"           => "TINYINT(1) DEFAULT 0",
        "kyc_approved_date"      => "DATETIME NULL",
        "kyc_reject_reason"      => "TEXT NULL",
        "proof_of_address"       => "VARCHAR(255) NULL DEFAULT NULL",
        "kyc_address_ok"         => "TINYINT(1) DEFAULT 0"
    ];
    $res = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_users");
    $existing = []; while ($res && ($r = mysqli_fetch_assoc($res))) $existing[] = $r['Field'];
    foreach($cols as $col => $def) {
        if(!in_array($col, $existing)) mysqli_query($connection_server, "ALTER TABLE sas_users ADD COLUMN $col $def");
    }
    // Explicitly ensure security_pin column exists for Branch DG6.7
    $check_pin = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_users LIKE 'security_pin'");
    if ($check_pin && mysqli_num_rows($check_pin) == 0) {
        mysqli_query($connection_server, "ALTER TABLE sas_users ADD COLUMN security_pin VARCHAR(255) AFTER password");
    }

    // Branch DG6.87 Optimization: Add indexes for faster user management
    $idx_to_add = [
        'idx_vendor_status_reg' => '(vendor_id, status, reg_date)',
        'idx_username' => '(username)',
        'idx_email' => '(email)',
        'idx_phone' => '(phone_number)',
        // The KYC review queue filters on (vendor_id, kyc_status) and pages through it. Without this
        // index every page of the queue was a full scan of the vendor's users. No dependency on
        // kyc_submitted_at, which may not exist yet on an older install.
        'idx_users_kyc' => '(vendor_id, kyc_status, id)'
    ];
    foreach($idx_to_add as $name => $def) {
        $check_idx = mysqli_query($connection_server, "SHOW INDEX FROM `sas_users` WHERE Key_name = '$name'");
        if ($check_idx && mysqli_num_rows($check_idx) == 0) {
            mysqli_query($connection_server, "ALTER TABLE `sas_users` ADD INDEX $name $def");
        }
    }
}

//Create User Banks Table
$create_user_banks_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_user_banks (id INT AUTO_INCREMENT PRIMARY KEY, vendor_id INT UNSIGNED NOT NULL, username VARCHAR(225) NOT NULL, reference VARCHAR(225) NOT NULL, bank_code VARCHAR(225) NOT NULL, bank_name VARCHAR(225) NOT NULL, account_name VARCHAR(225) NOT NULL, account_number VARCHAR(225) NOT NULL, gateway_name VARCHAR(100) DEFAULT 'monnify', status TINYINT(1) DEFAULT 1)");

if ($create_user_banks_table) {
    // Branch DG6.9 Migration: Add gateway and status columns
    $bank_cols = ["gateway_name" => "VARCHAR(100) DEFAULT 'monnify'", "status" => "TINYINT(1) DEFAULT 1"];
    $res = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_user_banks");
    $existing = []; while ($res && ($r = mysqli_fetch_assoc($res))) $existing[] = $r['Field'];
    foreach($bank_cols as $col => $def) {
        if(!in_array($col, $existing)) mysqli_query($connection_server, "ALTER TABLE sas_user_banks ADD COLUMN $col $def");
    }

    // Branch DG6.7 Optimization: Add indexes to sas_user_banks for faster dashboard loading
    $check_idx_user_banks = mysqli_query($connection_server, "SHOW INDEX FROM `sas_user_banks` WHERE Key_name = 'idx_user_lookup'");
    if ($check_idx_user_banks && mysqli_num_rows($check_idx_user_banks) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_user_banks` ADD INDEX idx_user_lookup (vendor_id, username)");
    }
}

//Create User Minimum Funding Table
$create_user_minimum_funding_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_user_minimum_funding (vendor_id INT UNSIGNED NOT NULL, min_amount VARCHAR(225) NOT NULL)");

//Create ID Blocking System Table
$create_id_blocking_system_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_id_blocking_system (vendor_id INT UNSIGNED NOT NULL, product_id VARCHAR(225) NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

//Create Recaptcha Setting
$recaptcha_setting = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_recaptcha_setting (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, site_key VARCHAR(225) NOT NULL, secret_key VARCHAR(225) NOT NULL, PRIMARY KEY (id))");

//Create Security Question Table
$create_security_question_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_security_quests (id INT NOT NULL AUTO_INCREMENT, quest VARCHAR(225) NOT NULL, PRIMARY KEY (id))");
if ($create_security_question_table == true) {
	$select_sas_security_quests = mysqli_query($connection_server, "SELECT * FROM sas_security_quests");
	if ($select_sas_security_quests && mysqli_num_rows($select_sas_security_quests) == 0) {
		//Security Quests
		mysqli_query($connection_server, "INSERT INTO sas_security_quests (quest) VALUES ('What is your favorite childhood pets name?')");
		mysqli_query($connection_server, "INSERT INTO sas_security_quests (quest) VALUES ('In which city were you born?')");
		mysqli_query($connection_server, "INSERT INTO sas_security_quests (quest) VALUES ('What is the name of your maternal grandmother?')");
		mysqli_query($connection_server, "INSERT INTO sas_security_quests (quest) VALUES ('What is your favorite movie or book?')");
		mysqli_query($connection_server, "INSERT INTO sas_security_quests (quest) VALUES ('What is the first school you attended?')");
		mysqli_query($connection_server, "INSERT INTO sas_security_quests (quest) VALUES ('What is your mothers maiden name?')");
		mysqli_query($connection_server, "INSERT INTO sas_security_quests (quest) VALUES ('Which street did you grow up on?')");
		mysqli_query($connection_server, "INSERT INTO sas_security_quests (quest) VALUES ('What is the name of your best childhood friend?')");
		mysqli_query($connection_server, "INSERT INTO sas_security_quests (quest) VALUES ('In which year did you graduate from high school?')");
		mysqli_query($connection_server, "INSERT INTO sas_security_quests (quest) VALUES ('What is your favorite holiday destination?')");
	}
}

//Create Referral Percentage Table
$create_referral_percentage_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_referral_percents (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, account_level INT UNSIGNED NOT NULL, percentage VARCHAR(225), PRIMARY KEY (id))");

//Create Product Table
$create_product_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_products (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, product_name VARCHAR(225) NOT NULL, description LONGTEXT, status INT UNSIGNED NOT NULL, PRIMARY KEY (id))");

//Create APIS Table
$create_apis_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_apis (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, api_base_url VARCHAR(225) NOT NULL, api_type VARCHAR(225) NOT NULL, api_key VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, PRIMARY KEY (id))");

//Create User Ugrade Price Table
$create_user_upgrade_price_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_user_upgrade_price (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, account_type VARCHAR(225) NOT NULL, price VARCHAR(225), PRIMARY KEY (id))");

//Create User Payment Checkout Table
$create_user_payment_checkout_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_user_payment_checkouts (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, username VARCHAR(225) NOT NULL, reference VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, payment_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))");

//Create Vendor Payment Checkout Table
$create_vendor_payment_checkout_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_vendor_payment_checkouts (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, reference VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, payment_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))");

//Create Airtime Status Table
$create_airtime_status_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_airtime_status (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_name VARCHAR(225) NOT NULL, description LONGTEXT, status INT UNSIGNED NOT NULL, PRIMARY KEY (id))");

//Create Betting Status Table
$create_betting_status_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_betting_status (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_name VARCHAR(225) NOT NULL, description LONGTEXT, status INT UNSIGNED NOT NULL, PRIMARY KEY (id))");

//Create Bulk SMS Status Table
$create_bulk_sms_status_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_bulk_sms_status (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_name VARCHAR(225) NOT NULL, description LONGTEXT, status INT UNSIGNED NOT NULL, PRIMARY KEY (id))");

//Create Bulk SMS Sender ID Table
$create_bulk_sms_sender_id_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_bulk_sms_sender_id (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, username VARCHAR(225) NOT NULL, sender_id VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))");

//Alter Bulk SMS Sender ID Table
$check_col_sms = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_bulk_sms_sender_id` LIKE 'sample_message'");
if ($check_col_sms && mysqli_num_rows($check_col_sms) == 0) {
    mysqli_query($connection_server, "ALTER TABLE `sas_bulk_sms_sender_id` ADD COLUMN sample_message VARCHAR(225) NOT NULL AFTER sender_id");
}

//Create Shared Data Status Table
$create_shared_data_status_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_shared_data_status (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_name VARCHAR(225) NOT NULL, description LONGTEXT, status INT UNSIGNED NOT NULL, PRIMARY KEY (id))");

//Create SME Data Status Table
$create_sme_data_status_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_sme_data_status (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_name VARCHAR(225) NOT NULL, description LONGTEXT, status INT UNSIGNED NOT NULL, PRIMARY KEY (id))");

//Create CG Data Status Table
$create_cg_data_status_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_cg_data_status (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_name VARCHAR(225) NOT NULL, description LONGTEXT, status INT UNSIGNED NOT NULL, PRIMARY KEY (id))");

//Create DD Data Status Table
$create_dd_data_status_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_dd_data_status (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_name VARCHAR(225) NOT NULL, description LONGTEXT, status INT UNSIGNED NOT NULL, PRIMARY KEY (id))");

//Create Bulk Airtime & Data Table
$create_bulk_product_purchase_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_bulk_product_purchase (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, username VARCHAR(225) NOT NULL, product_name VARCHAR(225) NOT NULL, batch_number INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))");

//Create Cable Status Table
$create_cable_status_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_cable_status (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_name VARCHAR(225) NOT NULL, description LONGTEXT, status INT UNSIGNED NOT NULL, PRIMARY KEY (id))");

//Create Exam Status Table
$create_exam_status_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_exam_status (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_name VARCHAR(225) NOT NULL, description LONGTEXT, status INT UNSIGNED NOT NULL, PRIMARY KEY (id))");

//Create Electric Status Table
$create_electric_status_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_electric_status (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_name VARCHAR(225) NOT NULL, description LONGTEXT, status INT UNSIGNED NOT NULL, PRIMARY KEY (id))");

//Create Electric Purchased Table
$create_electric_purchased_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_electric_purchaseds (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, username VARCHAR(225) NOT NULL, reference VARCHAR(225) NOT NULL, meter_provider VARCHAR(225) NOT NULL, meter_type VARCHAR(225) NOT NULL, meter_number VARCHAR(225), meter_token VARCHAR(225) NOT NULL, token_unit VARCHAR(225) NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))");

if ($create_electric_purchased_table) {
    //Alter Electric Purchase Table
    $check_col_electric_name = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_electric_purchaseds` LIKE 'meter_owner_name'");
    if ($check_col_electric_name && mysqli_num_rows($check_col_electric_name) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_electric_purchaseds` ADD COLUMN meter_owner_name VARCHAR(225) NOT NULL AFTER reference");
    }
    $check_col_electric_address = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_electric_purchaseds` LIKE 'meter_owner_address'");
    if ($check_col_electric_address && mysqli_num_rows($check_col_electric_address) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_electric_purchaseds` ADD COLUMN meter_owner_address VARCHAR(225) NOT NULL AFTER meter_owner_name");
    }
}

//Create Datacard Status Table
$create_datacard_status_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_datacard_status (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_name VARCHAR(225) NOT NULL, description LONGTEXT, status INT UNSIGNED NOT NULL, PRIMARY KEY (id))");

//Create Rechargecard Status Table
$create_rechargecard_status_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_rechargecard_status (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_name VARCHAR(225) NOT NULL, description LONGTEXT, status INT UNSIGNED NOT NULL, PRIMARY KEY (id))");

//Create Card Table
$create_card_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_cards (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, card_name VARCHAR(225) NOT NULL, cards LONGTEXT, dial_code VARCHAR(225) NOT NULL, PRIMARY KEY (id))");

//Create Card Purchased Table
$create_card_purchased_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_card_purchaseds (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, reference VARCHAR(225) NOT NULL, card_type VARCHAR(225) NOT NULL, username VARCHAR(225) NOT NULL, business_name VARCHAR(225), card_name VARCHAR(225) NOT NULL, cards LONGTEXT, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))");

// --- Legacy Virtual Card Tables Removed ---

//Create Virtual Card OTP Table
$create_virtualcard_transaction_otp_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_virtualcard_transaction_otp (vendor_id INT UNSIGNED NOT NULL, reference VARCHAR(225) NOT NULL, api_reference VARCHAR(225), username VARCHAR(225) NOT NULL, card_id VARCHAR(225) NOT NULL, card_pan VARCHAR(225) NOT NULL, otp VARCHAR(225) NOT NULL, request_source VARCHAR(225) NOT NULL, api_website VARCHAR(225) NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

//Create SMART PARAMETER VALUE Table
$create_smart_parameter_value_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_smart_parameter_values (vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, val_1 VARCHAR(225), val_2 VARCHAR(225), val_3 VARCHAR(225), val_4 VARCHAR(225), val_5 VARCHAR(225), val_6 VARCHAR(225), val_7 VARCHAR(225), val_8 VARCHAR(225), val_9 VARCHAR(225), val_10 VARCHAR(225))");

//Create AGENT PARAMETER VALUE Table
$create_agent_parameter_value_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_agent_parameter_values (vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, val_1 VARCHAR(225), val_2 VARCHAR(225), val_3 VARCHAR(225), val_4 VARCHAR(225), val_5 VARCHAR(225), val_6 VARCHAR(225), val_7 VARCHAR(225), val_8 VARCHAR(225), val_9 VARCHAR(225), val_10 VARCHAR(225))");

//Create API PARAMETER VALUE Table
$create_api_parameter_value_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_api_parameter_values (vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, val_1 VARCHAR(225), val_2 VARCHAR(225), val_3 VARCHAR(225), val_4 VARCHAR(225), val_5 VARCHAR(225), val_6 VARCHAR(225), val_7 VARCHAR(225), val_8 VARCHAR(225), val_9 VARCHAR(225), val_10 VARCHAR(225))");

//Create DOLLAR EXCHANGE RATE Table
$create_dollar_exchange_rate_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_dollar_exchange_rates (vendor_id INT UNSIGNED NOT NULL, product_type VARCHAR(225), currency VARCHAR(225), credit_amount VARCHAR(225), debit_amount VARCHAR(225))");

//Create SMART CARD FUNDING PARAMETER VALUE Table
$create_smart_card_funding_parameter_value_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_smart_card_funding_parameter_values (vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, val_1 VARCHAR(225), val_2 VARCHAR(225), val_3 VARCHAR(225), val_4 VARCHAR(225), val_5 VARCHAR(225), val_6 VARCHAR(225), val_7 VARCHAR(225), val_8 VARCHAR(225), val_9 VARCHAR(225), val_10 VARCHAR(225))");

//Create AGENT CARD FUNDING PARAMETER VALUE Table
$create_agent_card_funding_parameter_value_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_agent_card_funding_parameter_values (vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, val_1 VARCHAR(225), val_2 VARCHAR(225), val_3 VARCHAR(225), val_4 VARCHAR(225), val_5 VARCHAR(225), val_6 VARCHAR(225), val_7 VARCHAR(225), val_8 VARCHAR(225), val_9 VARCHAR(225), val_10 VARCHAR(225))");

//Create API CARD FUNDING PARAMETER VALUE Table
$create_api_card_funding_parameter_value_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_api_card_funding_parameter_values (vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, val_1 VARCHAR(225), val_2 VARCHAR(225), val_3 VARCHAR(225), val_4 VARCHAR(225), val_5 VARCHAR(225), val_6 VARCHAR(225), val_7 VARCHAR(225), val_8 VARCHAR(225), val_9 VARCHAR(225), val_10 VARCHAR(225))");

//Create SMART CARD TRANSACTION PARAMETER VALUE Table
$create_smart_card_transaction_parameter_value_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_smart_card_transaction_parameter_values (vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, val_1 VARCHAR(225), val_2 VARCHAR(225), val_3 VARCHAR(225), val_4 VARCHAR(225), val_5 VARCHAR(225), val_6 VARCHAR(225), val_7 VARCHAR(225), val_8 VARCHAR(225), val_9 VARCHAR(225), val_10 VARCHAR(225))");

//Create AGENT CARD TRANSACTION PARAMETER VALUE Table
$create_agent_card_transaction_parameter_value_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_agent_card_transaction_parameter_values (vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, val_1 VARCHAR(225), val_2 VARCHAR(225), val_3 VARCHAR(225), val_4 VARCHAR(225), val_5 VARCHAR(225), val_6 VARCHAR(225), val_7 VARCHAR(225), val_8 VARCHAR(225), val_9 VARCHAR(225), val_10 VARCHAR(225))");

//Create API CARD TRANSACTION PARAMETER VALUE Table
$create_api_card_transaction_parameter_value_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_api_card_transaction_parameter_values (vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, val_1 VARCHAR(225), val_2 VARCHAR(225), val_3 VARCHAR(225), val_4 VARCHAR(225), val_5 VARCHAR(225), val_6 VARCHAR(225), val_7 VARCHAR(225), val_8 VARCHAR(225), val_9 VARCHAR(225), val_10 VARCHAR(225))");

// Check for and add status column to pricing tables for older databases
$pricing_tables = ['sas_smart_parameter_values', 'sas_agent_parameter_values', 'sas_api_parameter_values'];
foreach ($pricing_tables as $table) {
    $check_col = mysqli_query($connection_server, "SHOW COLUMNS FROM `$table` LIKE 'status'");
    if ($check_col && mysqli_num_rows($check_col) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `$table` ADD COLUMN status TINYINT(1) NOT NULL DEFAULT 1");
    }
}

//Create User Transaction Table
$create_user_transaction_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_transactions (vendor_id INT UNSIGNED NOT NULL, api_id INT UNSIGNED, product_id INT UNSIGNED, product_unique_id VARCHAR(225) NOT NULL, type_alternative VARCHAR(225), reference VARCHAR(225) NOT NULL, api_reference VARCHAR(225), username VARCHAR(225) NOT NULL, amount DECIMAL(65,30) UNSIGNED NOT NULL, discounted_amount DECIMAL(65,30) UNSIGNED NOT NULL, balance_before DECIMAL(65,30) UNSIGNED NOT NULL, balance_after DECIMAL(65,30) UNSIGNED NOT NULL, description LONGTEXT NOT NULL, mode VARCHAR(225) NOT NULL, api_website VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

if ($create_user_transaction_table) {
    $check_col_trans = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_transactions` LIKE 'vendor_id'");
    if ($check_col_trans && mysqli_num_rows($check_col_trans) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_transactions` ADD COLUMN vendor_id INT UNSIGNED NOT NULL AFTER id");
    }

    $check_col_trans = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_transactions` LIKE 'batch_number'");
    if ($check_col_trans && mysqli_num_rows($check_col_trans) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_transactions` ADD COLUMN batch_number INT UNSIGNED AFTER reference");
    }

    // Bounded late-reversal rechecks: counts how many times a transaction has been
    // re-queried so a RECENT successful purchase is only rechecked a few times (see
    // cron/process_requery_queue.php).
    $check_col_trans = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_transactions` LIKE 'requery_count'");
    if ($check_col_trans && mysqli_num_rows($check_col_trans) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_transactions` ADD COLUMN requery_count INT UNSIGNED NOT NULL DEFAULT 0");
    }

    // Branch DG6.7 Optimization: Add indexes to sas_transactions for faster lookups
    $check_idx_trans = mysqli_query($connection_server, "SHOW INDEX FROM `sas_transactions` WHERE Key_name = 'idx_user_lookup'");
    if ($check_idx_trans && mysqli_num_rows($check_idx_trans) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_transactions` ADD INDEX idx_user_lookup (vendor_id, username)");
    }
    $check_idx_ref = mysqli_query($connection_server, "SHOW INDEX FROM `sas_transactions` WHERE Key_name = 'idx_reference'");
    if ($check_idx_ref && mysqli_num_rows($check_idx_ref) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_transactions` ADD INDEX idx_reference (reference)");
    }
    $check_idx_vendor = mysqli_query($connection_server, "SHOW INDEX FROM `sas_transactions` WHERE Key_name = 'idx_vendor_lookup'");
    if ($check_idx_vendor && mysqli_num_rows($check_idx_vendor) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_transactions` ADD INDEX idx_vendor_lookup (vendor_id, status, type_alternative)");
    }
}

//Create Vendor Transaction Table
$create_vendor_transaction_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_vendor_transactions (vendor_id INT UNSIGNED NOT NULL, product_unique_id VARCHAR(225) NOT NULL, type_alternative VARCHAR(225), reference VARCHAR(225) NOT NULL, amount DECIMAL(65,30) UNSIGNED NOT NULL, discounted_amount DECIMAL(65,30) UNSIGNED NOT NULL, balance_before DECIMAL(65,30) UNSIGNED NOT NULL, balance_after DECIMAL(65,30) UNSIGNED NOT NULL, description LONGTEXT NOT NULL, api_website VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

//Create Daily Product Tracker Table
$create_daily_product_tracker_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_daily_purchase_tracker (vendor_id INT UNSIGNED NOT NULL, reference VARCHAR(225) NOT NULL, product_type VARCHAR(225) NOT NULL, product_id VARCHAR(225) NOT NULL, username VARCHAR(225) NOT NULL, date_purchased VARCHAR(225) NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

if ($create_daily_product_tracker_table) {
    // Branch DG6.7 Optimization: Add indexes to speed up limit checks
    $check_idx_tracker = mysqli_query($connection_server, "SHOW INDEX FROM `sas_daily_purchase_tracker` WHERE Key_name = 'idx_tracker_lookup'");
    if ($check_idx_tracker && mysqli_num_rows($check_idx_tracker) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_daily_purchase_tracker` ADD INDEX idx_tracker_lookup (vendor_id, username, product_id, product_type, date_purchased)");
    }
    $check_idx_limit = mysqli_query($connection_server, "SHOW INDEX FROM `sas_daily_purchase_tracker` WHERE Key_name = 'idx_limit_check'");
    if ($check_idx_limit && mysqli_num_rows($check_idx_limit) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_daily_purchase_tracker` ADD INDEX idx_limit_check (vendor_id, product_id, date_purchased)");
    }
}

// Optimization DG6.7: Session-based caching for dashboard queries
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_dashboard_cache (vendor_id INT, username VARCHAR(100), cache_key VARCHAR(100), cache_value TEXT, expiry DATETIME, PRIMARY KEY (vendor_id, username, cache_key))");

//Create Daily Validated Product Tracker Table
$create_daily_validated_product_tracker_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_validated_user_purchase_id_list (vendor_id INT UNSIGNED NOT NULL, product_id VARCHAR(225) NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

if ($create_daily_validated_product_tracker_table) {
    // Branch DG6.7 Optimization: Add index for validation checks
    $check_idx_validation = mysqli_query($connection_server, "SHOW INDEX FROM `sas_validated_user_purchase_id_list` WHERE Key_name = 'idx_validation'");
    if ($check_idx_validation && mysqli_num_rows($check_idx_validation) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_validated_user_purchase_id_list` ADD INDEX idx_validation (vendor_id, product_id)");
    }
}

//Create Service Abuse Events Table (tracks per-user, per-number daily-limit hits to detect number-cycling abuse)
$create_service_abuse_events_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_service_abuse_events (id INT AUTO_INCREMENT PRIMARY KEY, vendor_id INT UNSIGNED NOT NULL, username VARCHAR(100) NOT NULL, product_id VARCHAR(50) NOT NULL, product_type VARCHAR(30) NOT NULL, date_created DATE NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

if ($create_service_abuse_events_table) {
    $check_idx_abuse = mysqli_query($connection_server, "SHOW INDEX FROM `sas_service_abuse_events` WHERE Key_name = 'idx_abuse_user_day'");
    if ($check_idx_abuse && mysqli_num_rows($check_idx_abuse) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_service_abuse_events` ADD INDEX idx_abuse_user_day (vendor_id, username, date_created)");
    }
}

//Create Daily Product Limit Table
$create_daily_product_limit_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_daily_purchase_limit (vendor_id INT UNSIGNED NOT NULL, `limit` INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
if ($create_daily_product_limit_table) {
    $existing_cols = [];
    $res = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_daily_purchase_limit");
    while ($res && ($row = mysqli_fetch_assoc($res))) $existing_cols[] = $row['Field'];

    if (!in_array('limit_phone', $existing_cols)) {
        mysqli_query($connection_server, "ALTER TABLE sas_daily_purchase_limit ADD COLUMN limit_phone INT UNSIGNED NOT NULL DEFAULT 5 AFTER vendor_id");
    }
    if (!in_array('limit_cable', $existing_cols)) {
        mysqli_query($connection_server, "ALTER TABLE sas_daily_purchase_limit ADD COLUMN limit_cable INT UNSIGNED NOT NULL DEFAULT 5 AFTER limit_phone");
    }
    if (!in_array('limit_betting', $existing_cols)) {
        mysqli_query($connection_server, "ALTER TABLE sas_daily_purchase_limit ADD COLUMN limit_betting INT UNSIGNED NOT NULL DEFAULT 5 AFTER limit_cable");
    }
    if (!in_array('limit_electric', $existing_cols)) {
        mysqli_query($connection_server, "ALTER TABLE sas_daily_purchase_limit ADD COLUMN limit_electric INT UNSIGNED NOT NULL DEFAULT 5 AFTER limit_betting");
    }
    if (!in_array('date', $existing_cols)) {
        mysqli_query($connection_server, "ALTER TABLE sas_daily_purchase_limit ADD COLUMN date TIMESTAMP DEFAULT CURRENT_TIMESTAMP");
    }
}

//Create Admin Payment Order Table
$create_admin_payment_order_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_admin_payment_orders (vendor_id INT UNSIGNED NOT NULL, min_amount VARCHAR(225) NOT NULL, max_amount VARCHAR(225) NOT NULL)");

//Create Admin Payment Table
$create_admin_payment_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_admin_payments (vendor_id INT UNSIGNED NOT NULL, bank_name VARCHAR(225) NOT NULL, account_name VARCHAR(225) NOT NULL, account_number VARCHAR(225) NOT NULL, phone_number VARCHAR(225) NOT NULL, amount_charged VARCHAR(225) NOT NULL)");

//Create Super Admin Payment Order Table
$create_super_admin_payment_order_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_super_admin_payment_orders (min_amount VARCHAR(225) NOT NULL, max_amount VARCHAR(225) NOT NULL)");

//Create Super Admin Payment Table
$create_super_admin_payment_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_super_admin_payments (bank_name VARCHAR(225) NOT NULL, account_name VARCHAR(225) NOT NULL, account_number VARCHAR(225) NOT NULL, phone_number VARCHAR(225) NOT NULL, amount_charged VARCHAR(225) NOT NULL)");

//Create Submitted Payment Table
$create_submitted_payment_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_submitted_payments (vendor_id INT UNSIGNED NOT NULL, username VARCHAR(225) NOT NULL, reference VARCHAR(225) NOT NULL, amount DECIMAL(65,30) UNSIGNED NOT NULL, discounted_amount DECIMAL(65,30) UNSIGNED NOT NULL, description LONGTEXT NOT NULL, mode VARCHAR(225) NOT NULL, api_website VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

//Create Fund Transfer Request Table
$create_fund_transfer_request_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_fund_transfer_requests (vendor_id INT UNSIGNED NOT NULL, username VARCHAR(225) NOT NULL, recipient_username VARCHAR(225) NOT NULL, reference VARCHAR(225) NOT NULL, amount DECIMAL(65,30) UNSIGNED NOT NULL, discounted_amount DECIMAL(65,30) UNSIGNED NOT NULL, description LONGTEXT NOT NULL, mode VARCHAR(225) NOT NULL, api_website VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

//Create Super Admin Submitted Payment Table
$create_super_admin_submitted_payment_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_super_admin_submitted_payments (vendor_id INT UNSIGNED NOT NULL, reference VARCHAR(225) NOT NULL, amount DECIMAL(65,30) UNSIGNED NOT NULL, discounted_amount DECIMAL(65,30) UNSIGNED NOT NULL, description LONGTEXT NOT NULL, mode VARCHAR(225) NOT NULL, api_website VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

//Create Payment Gateway Table
$create_payment_gateway_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_payment_gateways (vendor_id INT UNSIGNED NOT NULL, gateway_name VARCHAR(225) NOT NULL, public_key VARCHAR(500) NOT NULL, secret_key VARCHAR(500) NOT NULL, encrypt_key VARCHAR(500) NOT NULL, percentage VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

if ($create_payment_gateway_table) {
    // Branch DG6.8 Migration: Ensure key columns are long enough
    $cols = ["public_key", "secret_key", "encrypt_key"];
    foreach($cols as $col) {
        mysqli_query($connection_server, "ALTER TABLE sas_payment_gateways MODIFY $col VARCHAR(500)");
    }
}

// Add webhook_secret if it is missing. Both the admin screen (bc-admin/PaymentGateway.php) and the
// webhook handlers (web/api/monnify-webhook.php, paystack-webhook.php, beewave-webhook.php) read
// sas_payment_gateways.webhook_secret, and the save lists it in its INSERT/UPDATE columns - but no
// migration ever created the column on this table. Where it is absent that statement fails with
// "Unknown column 'webhook_secret' in 'field list'", the result is never checked, and the page still
// reports "Updated Successfully" while nothing was written. The gateway is left with no row at all,
// so the form re-renders every key field empty and the credentials look impossible to save.
// Deliberately NOT gated on $create_payment_gateway_table: that flag is false when the CREATE fails
// for an already-existing table, which is exactly the situation that needs this migration.
$bc_webhook_secret_column = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_payment_gateways LIKE 'webhook_secret'");
if ($bc_webhook_secret_column && mysqli_num_rows($bc_webhook_secret_column) == 0) {
    mysqli_query($connection_server, "ALTER TABLE sas_payment_gateways ADD COLUMN webhook_secret VARCHAR(500) NULL DEFAULT NULL AFTER encrypt_key");
}

//Create Bank Transfer Gateway Table
$create_bank_transfer_gateway_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_bank_transfer_gateways (vendor_id INT UNSIGNED NOT NULL, gateway_name VARCHAR(225) NOT NULL, public_key VARCHAR(500) NOT NULL, secret_key VARCHAR(500) NOT NULL, encrypt_key VARCHAR(500) NOT NULL, transfer_fee VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (vendor_id, gateway_name))");

if ($create_bank_transfer_gateway_table) {
    // Branch DG6.8 Migration: Ensure key columns are long enough
    $cols = ["public_key", "secret_key", "encrypt_key"];
    foreach($cols as $col) {
        mysqli_query($connection_server, "ALTER TABLE sas_bank_transfer_gateways MODIFY $col VARCHAR(500)");
    }
}

if ($create_bank_transfer_gateway_table) {
    // Add primary key if it doesn't exist (for older installs)
    $res = mysqli_query($connection_server, "SHOW INDEX FROM sas_bank_transfer_gateways WHERE Key_name = 'PRIMARY'");
    if ($res && mysqli_num_rows($res) == 0) {
        mysqli_query($connection_server, "ALTER TABLE sas_bank_transfer_gateways ADD PRIMARY KEY (vendor_id, gateway_name)");
    }
}

//Create Bank Transfers Table
$create_bank_transfer_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_bank_transfer_history (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, reference VARCHAR(225) NOT NULL, username VARCHAR(225) NOT NULL, amount DECIMAL(65,30) UNSIGNED NOT NULL, amount_charged DECIMAL(65,30) UNSIGNED NOT NULL, bank_code VARCHAR(225) NOT NULL, bank_name VARCHAR(225) NOT NULL, account_name VARCHAR(225) NOT NULL, account_number VARCHAR(225) NOT NULL, narration VARCHAR(225) NOT NULL, session_id VARCHAR(225) NOT NULL, tranStatus INT DEFAULT 0, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))");

//Create Withdrawal Beneficiaries Table
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_withdrawal_beneficiaries (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, username VARCHAR(225) NOT NULL, bank_code VARCHAR(225) NOT NULL, bank_name VARCHAR(225) NOT NULL, account_name VARCHAR(225) NOT NULL, account_number VARCHAR(225) NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))");

if ($create_bank_transfer_table) {
    $check_tran_status = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_bank_transfer_history LIKE 'tranStatus'");
    if ($check_tran_status && mysqli_num_rows($check_tran_status) == 0) {
        mysqli_query($connection_server, "ALTER TABLE sas_bank_transfer_history ADD COLUMN tranStatus INT DEFAULT 0 AFTER session_id");
    }
}

//Create KYC Verification Table
$create_kyc_verification_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_kyc_verifications (vendor_id INT UNSIGNED NOT NULL, verification_name VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

//Create Super Admin Admin Payment Gateway Table
$create_admin_payment_gateway_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_super_admin_payment_gateways (gateway_name VARCHAR(225) NOT NULL, public_key VARCHAR(500) NOT NULL, secret_key VARCHAR(500) NOT NULL, encrypt_key VARCHAR(500) NOT NULL, percentage VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

if ($create_admin_payment_gateway_table) {
    // Branch DG6.8 Migration: Ensure key columns are long enough
    $cols = ["public_key", "secret_key", "encrypt_key"];
    foreach($cols as $col) {
        mysqli_query($connection_server, "ALTER TABLE sas_super_admin_payment_gateways MODIFY $col VARCHAR(500)");
    }
    $gateways = ["monnify", "flutterwave", "paystack", "payvessel", "payhub", "plisio", "vpay", "vpay-2", "dojah", "qoreid", "smileid", "prembly"];
    foreach ($gateways as $g) {
        $check = mysqli_query($connection_server, "SELECT gateway_name FROM sas_super_admin_payment_gateways WHERE LOWER(TRIM(gateway_name))='$g' OR gateway_name LIKE '%$g%' LIMIT 1");
        if ($check && mysqli_num_rows($check) == 0) {
            mysqli_query($connection_server, "INSERT INTO sas_super_admin_payment_gateways (gateway_name, public_key, secret_key, encrypt_key, percentage, status) VALUES ('$g', '', '', '', '0', '2')");
        }

        // Also ensure Vendor 1 (default admin) has these records to prevent "Not Found" during user syncs
        $check_v = mysqli_query($connection_server, "SELECT gateway_name FROM sas_payment_gateways WHERE vendor_id='1' AND (LOWER(TRIM(gateway_name))='$g' OR gateway_name LIKE '%$g%') LIMIT 1");
        if ($check_v && mysqli_num_rows($check_v) == 0) {
            mysqli_query($connection_server, "INSERT INTO sas_payment_gateways (vendor_id, gateway_name, public_key, secret_key, encrypt_key, percentage, status) VALUES ('1', '$g', '', '', '', '0.5', '2')");
        }
    }
}

//Create Super Admin KYC Verification Table
$create_admin_kyc_verification_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_super_admin_kyc_verifications (verification_name VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

//Create Account Number Store Table
$create_account_number_store_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_account_number_store (vendor_id INT UNSIGNED NOT NULL, gateway_name VARCHAR(225) NOT NULL, public_key VARCHAR(225) NOT NULL, secret_key VARCHAR(225) NOT NULL, encrypt_key VARCHAR(225) NOT NULL, percentage VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

//Create API Marketplace Table
$create_api_marketplace_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_api_marketplace_listings (id INT NOT NULL AUTO_INCREMENT, api_website VARCHAR(225) NOT NULL, api_type VARCHAR(225) NOT NULL, price VARCHAR(225) NOT NULL, description LONGTEXT NOT NULL, status INT UNSIGNED NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))");

//Create Site Details Table
$create_site_detail_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_site_details (vendor_id INT UNSIGNED NOT NULL, site_title VARCHAR(225) NOT NULL, site_desc VARCHAR(225) NOT NULL)");
if ($create_site_detail_table) {
    $check_apk_col = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_site_details LIKE 'apk_download_url'");
    if ($check_apk_col && mysqli_num_rows($check_apk_col) == 0) {
        mysqli_query($connection_server, "ALTER TABLE sas_site_details ADD COLUMN apk_download_url VARCHAR(500) DEFAULT ''");
    }

    // Branch SEO Migrations: Dynamic Columns for Per-Vendor SEO & Custom Code Injection
    $seo_columns = [
        "meta_keywords" => "VARCHAR(500) DEFAULT ''",
        "meta_author" => "VARCHAR(255) DEFAULT ''",
        "og_image" => "VARCHAR(500) DEFAULT ''",
        "favicon_url" => "VARCHAR(500) DEFAULT ''",
        "ga_tracking_id" => "VARCHAR(50) DEFAULT ''",
        "gtm_id" => "VARCHAR(50) DEFAULT ''",
        "fb_pixel_id" => "VARCHAR(50) DEFAULT ''",
        "custom_head_code" => "TEXT DEFAULT NULL",
        "custom_footer_code" => "TEXT DEFAULT NULL",
        "robots_txt" => "TEXT DEFAULT NULL",
        "sitemap_enabled" => "TINYINT(1) DEFAULT 1",
        "social_twitter" => "VARCHAR(255) DEFAULT ''",
        "social_facebook" => "VARCHAR(255) DEFAULT ''",
        "social_instagram" => "VARCHAR(255) DEFAULT ''",
        "social_whatsapp" => "VARCHAR(20) DEFAULT ''",
        "schema_org_type" => "VARCHAR(50) DEFAULT 'Organization'",
        "schema_org_phone" => "VARCHAR(30) DEFAULT ''",
        "schema_org_address" => "VARCHAR(500) DEFAULT ''",
        "app_redirect_mode" => "VARCHAR(10) DEFAULT 'off'"
    ];

    foreach ($seo_columns as $col => $def) {
        $check_col = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_site_details LIKE '$col'");
        if ($check_col && mysqli_num_rows($check_col) == 0) {
            mysqli_query($connection_server, "ALTER TABLE sas_site_details ADD COLUMN $col $def");
        }
    }
}

//Create Super Admin Site Details Table
$create_super_admin_site_detail_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_super_admin_site_details (site_title VARCHAR(225) NOT NULL, site_desc VARCHAR(225) NOT NULL)");

//Create Email Template Table
$create_email_template_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_email_templates (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, email_type VARCHAR(225) NOT NULL, subject VARCHAR(225) NOT NULL, body LONGTEXT NOT NULL, body_json LONGTEXT, PRIMARY KEY (id))");

if ($create_email_template_table) {
    // Add unique constraint for vendor isolation (Wrapped in try-catch to ignore existing duplicate entries error on PHP 8.1+)
    try {
        $check_idx = mysqli_query($connection_server, "SHOW INDEX FROM sas_email_templates WHERE Key_name = 'idx_vendor_email_type'");
        if ($check_idx && mysqli_num_rows($check_idx) == 0) {
            mysqli_query($connection_server, "ALTER TABLE sas_email_templates ADD UNIQUE INDEX idx_vendor_email_type (vendor_id, email_type)");
        }
    } catch (mysqli_sql_exception $e) {
        // Log quietly, do not crash script
        error_log("[DGV DB] Non-fatal error creating idx_vendor_email_type: " . $e->getMessage());
    }

    $check_json_col = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_email_templates LIKE 'body_json'");
    if ($check_json_col && mysqli_num_rows($check_json_col) == 0) {
        mysqli_query($connection_server, "ALTER TABLE sas_email_templates ADD COLUMN body_json LONGTEXT AFTER body");
    }
}

//Create Super Admin Email Template Table
$create_super_admin_email_template_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_super_admin_email_templates (id INT NOT NULL AUTO_INCREMENT, email_type VARCHAR(225) NOT NULL, subject VARCHAR(225) NOT NULL, body LONGTEXT NOT NULL, body_json LONGTEXT, PRIMARY KEY (id))");

if ($create_super_admin_email_template_table) {
    $check_idx = mysqli_query($connection_server, "SHOW INDEX FROM sas_super_admin_email_templates WHERE Key_name = 'idx_email_type'");
    if ($check_idx && mysqli_num_rows($check_idx) == 0) {
        mysqli_query($connection_server, "ALTER TABLE sas_super_admin_email_templates ADD UNIQUE INDEX idx_email_type (email_type)");
    }

    $check_json_col = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_super_admin_email_templates LIKE 'body_json'");
    if ($check_json_col && mysqli_num_rows($check_json_col) == 0) {
        mysqli_query($connection_server, "ALTER TABLE sas_super_admin_email_templates ADD COLUMN body_json LONGTEXT AFTER body");
    }
}

// Create Email Drafts Table (Branch DG6.92)
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_mail_drafts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT UNSIGNED NOT NULL,
    subject VARCHAR(255) NOT NULL,
    mailto VARCHAR(50),
    body_html LONGTEXT NOT NULL,
    body_json LONGTEXT NOT NULL,
    is_super_admin TINYINT(1) DEFAULT 0,
    last_updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX (vendor_id),
    INDEX (is_super_admin)
)");

// Store vendor-specific integration and account settings. The composite unique key supports
// the upsert operations used by voveid-client.php and the vendor identity settings UI.
$bc_vendor_settings_schema_ready = (bool)@mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_vendor_settings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    vendor_id INT UNSIGNED NOT NULL,
    option_name VARCHAR(150) NOT NULL,
    option_value LONGTEXT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_vendor_setting (vendor_id, option_name),
    KEY idx_vendor_settings_vendor (vendor_id)
)");

//Create Vendor Style Template Table
$create_vendor_style_templates_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_vendor_style_templates (vendor_id INT UNSIGNED NOT NULL, template_name VARCHAR(225) NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

if ($create_vendor_style_templates_table) {
    $cols = ["primary_color" => "VARCHAR(20) DEFAULT '#287bff'", "header_image" => "VARCHAR(255) DEFAULT ''"];
    $res = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_vendor_style_templates");
    $existing = []; 
    if ($res) {
        while ($res && ($r = mysqli_fetch_assoc($res))) $existing[] = $r['Field'];
    }
    foreach($cols as $col => $def) {
        if(!in_array($col, $existing)) {
            mysqli_query($connection_server, "ALTER TABLE sas_vendor_style_templates ADD COLUMN $col $def");
        }
    }
}

//Create Super Admin Style Template Table
$create_spadmin_style_templates_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_spadmin_style_templates (template_name VARCHAR(225) NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

//Create Super Admin Options Table
$create_super_admin_options_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_super_admin_options (option_name VARCHAR(255) PRIMARY KEY, option_value TEXT) ENGINE=InnoDB");
if ($create_super_admin_options_table) {
    $q_sa_opt_eng = @mysqli_query($connection_server, "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sas_super_admin_options'");
    if ($q_sa_opt_eng && ($r_sa_opt_eng = mysqli_fetch_assoc($q_sa_opt_eng)) && strtoupper((string)($r_sa_opt_eng['ENGINE'] ?? '')) !== 'INNODB') {
        @mysqli_query($connection_server, "ALTER TABLE sas_super_admin_options ENGINE=InnoDB");
    }
    // One-time migration: gateway processing fees are now auto-loaded per provider, while
    // sas_payment_gateways.percentage holds the vendor markup (0%–1%, default 0.5%).
    $bc_pg_markup_mig = @mysqli_query($connection_server, "SELECT option_value FROM sas_super_admin_options WHERE option_name='bc_pg_markup_migrated_v1' LIMIT 1");
    if ($bc_pg_markup_mig && mysqli_num_rows($bc_pg_markup_mig) === 0) {
        @mysqli_query($connection_server, "UPDATE sas_payment_gateways SET percentage='0.5' WHERE TRIM(COALESCE(percentage,''))='' OR CAST(percentage AS DECIMAL(10,4)) > 1 OR CAST(percentage AS DECIMAL(10,4)) < 0");
        @mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('bc_pg_markup_migrated_v1', '1') ON DUPLICATE KEY UPDATE option_value='1'");
    }
    $check_opt = mysqli_query($connection_server, "SELECT * FROM sas_super_admin_options WHERE option_name='print_hub_secret'");
    if ($check_opt && mysqli_num_rows($check_opt) == 0) {
        $sec = md5(uniqid(rand(), true));
        mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('print_hub_secret', '$sec')");
    }
    $check_kyc = mysqli_query($connection_server, "SELECT * FROM sas_super_admin_options WHERE option_name='force_kyc'");
    if ($check_kyc && mysqli_num_rows($check_kyc) == 0) {
        mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('force_kyc', '0')");
    }
    $check_plis_fee = mysqli_query($connection_server, "SELECT * FROM sas_super_admin_options WHERE option_name='plisio_activation_fee'");
    if ($check_plis_fee && mysqli_num_rows($check_plis_fee) == 0) {
        mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('plisio_activation_fee', '10000')");
    }
    $check_payout_fee = mysqli_query($connection_server, "SELECT * FROM sas_super_admin_options WHERE option_name='payout_activation_fee'");
    if ($check_payout_fee && mysqli_num_rows($check_payout_fee) == 0) {
        mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('payout_activation_fee', '15000')");
    }
    $check_identity_api_fee = mysqli_query($connection_server, "SELECT * FROM sas_super_admin_options WHERE option_name='identity_api_activation_fee'");
    if ($check_identity_api_fee && mysqli_num_rows($check_identity_api_fee) == 0) {
        mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('identity_api_activation_fee', '7000')");
    }
    $check_local_id_fee = mysqli_query($connection_server, "SELECT * FROM sas_super_admin_options WHERE option_name='local_identity_fee'");
    if ($check_local_id_fee && mysqli_num_rows($check_local_id_fee) == 0) {
        mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('local_identity_fee', '50')");
    }
    $check_local_id_min = mysqli_query($connection_server, "SELECT * FROM sas_super_admin_options WHERE option_name='local_identity_min_balance'");
    if ($check_local_id_min && mysqli_num_rows($check_local_id_min) == 0) {
        mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('local_identity_min_balance', '1000')");
    }
    $check_identity_provider = mysqli_query($connection_server, "SELECT * FROM sas_super_admin_options WHERE option_name='identity_provider'");
    if ($check_identity_provider && mysqli_num_rows($check_identity_provider) == 0) {
        mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('identity_provider', 'monnify')");
    }
    $defaults = [
        'default_min_withdrawal' => '1000',
        'default_max_withdrawal' => '50000',
        'default_daily_payout_limit' => '10'
    ];
    foreach($defaults as $opt => $val) {
        $check = mysqli_query($connection_server, "SELECT * FROM sas_super_admin_options WHERE option_name='$opt'");
        if ($check && mysqli_num_rows($check) == 0) {
            mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('$opt', '$val')");
        }
    }
}

$test_check_admin_table_exists = mysqli_query($connection_server, "SELECT * FROM sas_super_admin");
// Test Infos
if ($test_check_admin_table_exists && mysqli_num_rows($test_check_admin_table_exists) == 0) {
	//$def_super_admin_pass = md5("12345678");
	//mysqli_query($connection_server, "INSERT INTO sas_super_admin (email, password, firstname, lastname, phone_number, gender, home_address, status) VALUES ('admin@example.com','$def_super_admin_pass','VTU','Administrator','08124232128','male', 'No 72, Edun Isale Akanni Ilorin', '1')");
	// mysqli_query($connection_server, "INSERT INTO sas_vendors (website_url, email, password, firstname, lastname, phone_number, balance, home_address, status) VALUES ('".$_SERVER["HTTP_HOST"]."', 'beebayads@gmail.com', '".md5("12345678")."', 'Omotere', 'Ebenezer', '08124232128', '500000', 'Ilorin, Kwara', '1')");

	// mysqli_query($connection_server, "INSERT INTO sas_users (vendor_id, email, username, password, phone_number, balance, firstname, lastname, home_address, account_level, api_key, api_status, status) VALUES ('1', 'beebayads@gmail.com', 'realbeebay', '".md5("12345678")."', '08124232128', '1500000', 'Abdulrahaman', 'Habeebullahi', 'Ilorin, Kwara', '1', 'hsye6rtsJdu5sh44wgh589evtoyee6rri654h', '1', '1')");
	// mysqli_query($connection_server, "INSERT INTO sas_users (vendor_id, email, username, password, phone_number, balance, firstname, lastname, home_address, account_level, api_key, api_status, status) VALUES ('1', 'beebsnaija@gmail.com', 'philmore', '".md5("12345678")."', '08124232128', '1500000', 'Omotere', 'Ebenezer', 'Ikeja, Lagos', '1', 'uyuioeuyurioporjkf77685uiuguir78rriu74', '1', '1')");

	// //User Upgrade Price
	// mysqli_query($connection_server, "INSERT INTO sas_user_upgrade_price (vendor_id, account_type, price) VALUES ('1', '1', '1')");
	// mysqli_query($connection_server, "INSERT INTO sas_user_upgrade_price (vendor_id, account_type, price) VALUES ('1', '2', '3500')");
	// mysqli_query($connection_server, "INSERT INTO sas_user_upgrade_price (vendor_id, account_type, price) VALUES ('1', '3', '5000')");

	// //Referral Percentage
	// mysqli_query($connection_server, "INSERT INTO sas_referral_percents (vendor_id, account_level, percentage) VALUES ('1', '2', '15')");
	// mysqli_query($connection_server, "INSERT INTO sas_referral_percents (vendor_id, account_level, percentage) VALUES ('1', '3', '20')");

	//Products List
	/*mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('1', 'mtn', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('1', 'airtel', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('1', '9mobile', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('1', 'glo', '0')");
			 mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('1', 'startimes', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('1', 'dstv', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('1', 'gotv', '0')");
			 mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('1', 'waec', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('1', 'nabteb', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('1', 'neco', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('1', 'ikedc', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('1', 'jedc', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('1', 'ibedc', '1')");
			 */
	// //APIs
	// mysqli_query($connection_server, "INSERT INTO sas_apis (vendor_id, api_base_url, api_type, api_key, status) VALUES ('1', 'smartrechargeapi.com', 'airtime', 'iych6iz31vf8buljy18c87raktrlmjef44heettud98', '1')");
	// mysqli_query($connection_server, "INSERT INTO sas_apis (vendor_id, api_base_url, api_type, api_key, status) VALUES ('1', 'smartrecharge.ng', 'airtime', 'bkxwnqna9pzvqllm5qfdvvm9t6npw1pp5deid4kcu2j56x', '0')");
	// mysqli_query($connection_server, "INSERT INTO sas_apis (vendor_id, api_base_url, api_type, api_key, status) VALUES ('1', 'smartrechargeapi.com', 'sme-data', 'iych6iz31vf8buljy18c87raktrlmjef44heettud98', '1')");
	// mysqli_query($connection_server, "INSERT INTO sas_apis (vendor_id, api_base_url, api_type, api_key, status) VALUES ('1', 'smartrechargeapi.com', 'cable', 'iych6iz31vf8buljy18c87raktrlmjef44heettud98', '1')");
	// mysqli_query($connection_server, "INSERT INTO sas_apis (vendor_id, api_base_url, api_type, api_key, status) VALUES ('1', 'abumpay.com', 'exam', '8rfrusvnkr3wt90wvka5uvousceu8e3tg953sghgxby7', '1')");
	// mysqli_query($connection_server, "INSERT INTO sas_apis (vendor_id, api_base_url, api_type, api_key, status) VALUES ('1', 'smartrechargeapi.com', 'electric', 'iych6iz31vf8buljy18c87raktrlmjef44heettud98', '1')");
	// mysqli_query($connection_server, "INSERT INTO sas_apis (vendor_id, api_base_url, api_type, api_key, status) VALUES ('1', 'localserver', 'datacard', '1', '1')");
	// mysqli_query($connection_server, "INSERT INTO sas_apis (vendor_id, api_base_url, api_type, api_key, status) VALUES ('1', 'localserver', 'rechargecard', '1', '1')");

	//Airtime Status
	/*mysqli_query($connection_server, "INSERT INTO sas_airtime_status (vendor_id, api_id, product_name, status) VALUES ('1', '1', 'mtn', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_airtime_status (vendor_id, api_id, product_name, status) VALUES ('1', '2', 'airtel', '0')");
			 mysqli_query($connection_server, "INSERT INTO sas_airtime_status (vendor_id, api_id, product_name, status) VALUES ('1', '1', '9mobile', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_airtime_status (vendor_id, api_id, product_name, status) VALUES ('1', '1', 'glo', '1')");
			 */

	//Bulk SMS Sender ID
	// mysqli_query($connection_server, "INSERT INTO sas_bulk_sms_sender_id (vendor_id, username, sender_id, status) VALUES ('1', 'realbeebay', 'BeeTech', '1')");
	// mysqli_query($connection_server, "INSERT INTO sas_bulk_sms_sender_id (vendor_id, username, sender_id, status) VALUES ('1', 'realbeebay', 'D-Pally', '2')");
	// mysqli_query($connection_server, "INSERT INTO sas_bulk_sms_sender_id (vendor_id, username, sender_id, status) VALUES ('1', 'philmore', 'Datagifting', '1')");


	//Data Status
	/*mysqli_query($connection_server, "INSERT INTO sas_sme_data_status (vendor_id, api_id, product_name, status) VALUES ('1', '3', 'mtn', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_sme_data_status (vendor_id, api_id, product_name, status) VALUES ('1', '3', 'airtel', '0')");
			 mysqli_query($connection_server, "INSERT INTO sas_sme_data_status (vendor_id, api_id, product_name, status) VALUES ('1', '3', '9mobile', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_sme_data_status (vendor_id, api_id, product_name, status) VALUES ('1', '3', 'glo', '1')");

			 mysqli_query($connection_server, "INSERT INTO sas_cg_data_status (vendor_id, api_id, product_name, status) VALUES ('1', '3', 'mtn', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_cg_data_status (vendor_id, api_id, product_name, status) VALUES ('1', '3', 'airtel', '0')");
			 mysqli_query($connection_server, "INSERT INTO sas_cg_data_status (vendor_id, api_id, product_name, status) VALUES ('1', '3', '9mobile', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_cg_data_status (vendor_id, api_id, product_name, status) VALUES ('1', '3', 'glo', '1')");

			 mysqli_query($connection_server, "INSERT INTO sas_dd_data_status (vendor_id, api_id, product_name, status) VALUES ('1', '3', 'mtn', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_dd_data_status (vendor_id, api_id, product_name, status) VALUES ('1', '3', 'airtel', '0')");
			 mysqli_query($connection_server, "INSERT INTO sas_dd_data_status (vendor_id, api_id, product_name, status) VALUES ('1', '3', '9mobile', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_dd_data_status (vendor_id, api_id, product_name, status) VALUES ('1', '3', 'glo', '1')");
			 */
	//Cable Status
	/*mysqli_query($connection_server, "INSERT INTO sas_cable_status (vendor_id, api_id, product_name, status) VALUES ('1', '4', 'startimes', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_cable_status (vendor_id, api_id, product_name, status) VALUES ('1', '4', 'dstv', '0')");
			 mysqli_query($connection_server, "INSERT INTO sas_cable_status (vendor_id, api_id, product_name, status) VALUES ('1', '4', 'gotv', '1')");
			 */
	//Exam Status
	/*mysqli_query($connection_server, "INSERT INTO sas_exam_status (vendor_id, api_id, product_name, status) VALUES ('1', '5', 'neco', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_exam_status (vendor_id, api_id, product_name, status) VALUES ('1', '5', 'waec', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_exam_status (vendor_id, api_id, product_name, status) VALUES ('1', '5', 'nabteb', '0')");
			 */
	//Electric Status
	/*mysqli_query($connection_server, "INSERT INTO sas_electric_status (vendor_id, api_id, product_name, status) VALUES ('1', '6', 'ikedc', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_electric_status (vendor_id, api_id, product_name, status) VALUES ('1', '6', 'ibedc', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_electric_status (vendor_id, api_id, product_name, status) VALUES ('1', '6', 'jedc', '0')");
			 */
	//Datacard Status
	/*mysqli_query($connection_server, "INSERT INTO sas_datacard_status (vendor_id, api_id, product_name, status) VALUES ('1', '7', 'mtn', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_datacard_status (vendor_id, api_id, product_name, status) VALUES ('1', '7', 'airtel', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_datacard_status (vendor_id, api_id, product_name, status) VALUES ('1', '7', '9mobile', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_datacard_status (vendor_id, api_id, product_name, status) VALUES ('1', '7', 'glo', '1')");
			 */
	//Rechargecard Status
	/*mysqli_query($connection_server, "INSERT INTO sas_rechargecard_status (vendor_id, api_id, product_name, status) VALUES ('1', '8', 'mtn', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_rechargecard_status (vendor_id, api_id, product_name, status) VALUES ('1', '8', 'airtel', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_rechargecard_status (vendor_id, api_id, product_name, status) VALUES ('1', '8', '9mobile', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_rechargecard_status (vendor_id, api_id, product_name, status) VALUES ('1', '8', 'glo', '1')");
			 */
	//Airtime
	/*mysqli_query($connection_server, "INSERT INTO sas_smart_parameter_values (vendor_id, api_id, product_id, val_1) VALUES ('1', '1', '1', '2.5')");
			 mysqli_query($connection_server, "INSERT INTO sas_agent_parameter_values (vendor_id, api_id, product_id, val_1) VALUES ('1', '1', '1', '2.8')");
			 mysqli_query($connection_server, "INSERT INTO sas_api_parameter_values (vendor_id, api_id, product_id, val_1) VALUES ('1', '1', '1', '3.0')");

			 mysqli_query($connection_server, "INSERT INTO sas_smart_parameter_values (vendor_id, api_id, product_id, val_1) VALUES ('1', '2', '2', '2.5')");
			 mysqli_query($connection_server, "INSERT INTO sas_agent_parameter_values (vendor_id, api_id, product_id, val_1) VALUES ('1', '2', '2', '2.8')");
			 mysqli_query($connection_server, "INSERT INTO sas_api_parameter_values (vendor_id, api_id, product_id, val_1) VALUES ('1', '2', '2', '3.0')");
			 */
	//Data
	/*mysqli_query($connection_server, "INSERT INTO sas_smart_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '3', '1', '500mb', '115')");
			 mysqli_query($connection_server, "INSERT INTO sas_agent_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '3', '1', '500mb', '111')");
			 mysqli_query($connection_server, "INSERT INTO sas_api_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '3', '1', '500mb', '109.5')");

			 mysqli_query($connection_server, "INSERT INTO sas_smart_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '3', '2', '500mb', '115')");
			 mysqli_query($connection_server, "INSERT INTO sas_agent_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '3', '2', '500mb', '111')");
			 mysqli_query($connection_server, "INSERT INTO sas_api_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '3', '2', '500mb', '109.5')");
			 */
	//Cable TV
	/*mysqli_query($connection_server, "INSERT INTO sas_smart_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '4', '5', 'nova', '1500')");
			 mysqli_query($connection_server, "INSERT INTO sas_agent_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '4', '5', 'nova', '1445')");
			 mysqli_query($connection_server, "INSERT INTO sas_api_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '4', '5', 'nova', '1440')");

			 mysqli_query($connection_server, "INSERT INTO sas_smart_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '4', '7', 'jolli', '1500')");
			 mysqli_query($connection_server, "INSERT INTO sas_agent_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '4', '7', 'jolli', '1445')");
			 mysqli_query($connection_server, "INSERT INTO sas_api_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '4', '7', 'jolli', '1440')");
			 */
	//Exam PIN
	/*mysqli_query($connection_server, "INSERT INTO sas_smart_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '5', '8', '1', '2500')");
			 mysqli_query($connection_server, "INSERT INTO sas_agent_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '5', '8', '1', '2450')");
			 mysqli_query($connection_server, "INSERT INTO sas_api_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '5', '8', '1', '2430')");

			 mysqli_query($connection_server, "INSERT INTO sas_smart_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '5', '9', '1', '1000')");
			 mysqli_query($connection_server, "INSERT INTO sas_agent_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '5', '9', '1', '980')");
			 mysqli_query($connection_server, "INSERT INTO sas_api_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '5', '9', '1', '975')");
			 */
	//Electric
	/*mysqli_query($connection_server, "INSERT INTO sas_smart_parameter_values (vendor_id, api_id, product_id, val_1) VALUES ('1', '6', '11', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_agent_parameter_values (vendor_id, api_id, product_id, val_1) VALUES ('1', '6', '11', '1.5')");
			 mysqli_query($connection_server, "INSERT INTO sas_api_parameter_values (vendor_id, api_id, product_id, val_1) VALUES ('1', '6', '11', '2')");

			 mysqli_query($connection_server, "INSERT INTO sas_smart_parameter_values (vendor_id, api_id, product_id, val_1) VALUES ('1', '6', '13', '0.5')");
			 mysqli_query($connection_server, "INSERT INTO sas_agent_parameter_values (vendor_id, api_id, product_id, val_1) VALUES ('1', '6', '13', '1')");
			 mysqli_query($connection_server, "INSERT INTO sas_api_parameter_values (vendor_id, api_id, product_id, val_1) VALUES ('1', '6', '13', '1.5')");
			 */
	//Datacard
	/*mysqli_query($connection_server, "INSERT INTO sas_smart_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '8', '1', '100', '99')");
			 mysqli_query($connection_server, "INSERT INTO sas_agent_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '8', '1', '100', '97')");
			 mysqli_query($connection_server, "INSERT INTO sas_api_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '8', '1', '100', '95')");

			 mysqli_query($connection_server, "INSERT INTO sas_smart_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '8', '1', '200', '198')");
			 mysqli_query($connection_server, "INSERT INTO sas_agent_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '8', '1', '200', '194')");
			 mysqli_query($connection_server, "INSERT INTO sas_api_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '8', '1', '200', '190')");
			 */
	//Rechargecard
	/*mysqli_query($connection_server, "INSERT INTO sas_smart_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '7', '1', '1gb', '315')");
			 mysqli_query($connection_server, "INSERT INTO sas_agent_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '7', '1', '1gb', '308')");
			 mysqli_query($connection_server, "INSERT INTO sas_api_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '7', '1', '1gb', '300')");

			 mysqli_query($connection_server, "INSERT INTO sas_smart_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '7', '1', '2gb', '630')");
			 mysqli_query($connection_server, "INSERT INTO sas_agent_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '7', '1', '2gb', '616')");
			 mysqli_query($connection_server, "INSERT INTO sas_api_parameter_values (vendor_id, api_id, product_id, val_1, val_2) VALUES ('1', '7', '1', '2gb', '600')");
			 */
	//Transaction
	// mysqli_query($connection_server, "INSERT INTO sas_transactions (vendor_id, product_unique_id, type_alternative, reference, username, amount, discounted_amount, balance_before, balance_after, description, mode, api_website, status) VALUES ('1', '', 'Wallet Credit', '8754673636', 'realbeebay', '1500000', '1500000', '0', '1500000', 'Account Credited by Admin', 'WEB', '".$_SERVER["HTTP_HOST"]."', '1')");
	// mysqli_query($connection_server, "INSERT INTO sas_transactions (vendor_id, product_unique_id, type_alternative, reference, username, amount, discounted_amount, balance_before, balance_after, description, mode, api_website, status) VALUES ('1', '', 'Wallet Credit', '9874567856', 'philmore', '1500000', '1500000', '0', '1500000', 'Account Credited by Admin', 'WEB', '".$_SERVER["HTTP_HOST"]."', '1')");

	//Admin Payment Details
	// mysqli_query($connection_server, "INSERT INTO sas_admin_payments (vendor_id, bank_name, account_name, account_number, phone_number, amount_charged) VALUES ('1', 'UNITED BANK OF AFRICA', 'ABDULRAHAMAN HABEEBULLAHI', '2161120728', '08124232128', '50')");

	//API Market Listings
	// mysqli_query($connection_server, "INSERT INTO `sas_api_marketplace_listings` (api_website, api_type, price, description, status) VALUES ('https://abumpay.com', 'cable', '1500', 'Cable are as affordable as N1450','1')");
	// mysqli_query($connection_server, "INSERT INTO `sas_api_marketplace_listings` (api_website, api_type, price, description, status) VALUES ('https://clickpay.com.ng', 'airtime', '1500', 'MTN @ 7% per airtime, Airtel @ 9%, Glo @ 5% and 9mobile(formerly Etisalat) @ 8%','1')");
	// mysqli_query($connection_server, "INSERT INTO `sas_api_marketplace_listings` (api_website, api_type, price, description, status) VALUES ('https://clubkonnect.com', 'airtime', '1000', 'Airtel @ %8 per airtime','1')");
	// mysqli_query($connection_server, "INSERT INTO `sas_api_marketplace_listings` (api_website, api_type, price, description, status) VALUES ('https://smartrechargeapi.com', 'airtime', '1200', '9mobile @ %10 per airtime','1')");
	// mysqli_query($connection_server, "INSERT INTO `sas_api_marketplace_listings` (api_website, api_type, price, description, status) VALUES ('https://termii.com', 'bulk-sms', '3567.89', 'MTN SMS @ 2.14 naira','1')");

} else {
	/*echo mysqli_error($connection_server);*/
}

// --- Subscription and Blog Tables ---

//Create Vendor Subscription Log Table
$create_vendor_subscriptions_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_vendor_subscriptions (id INT AUTO_INCREMENT PRIMARY KEY, vendor_id INT NOT NULL, package_id INT NOT NULL, purchase_date DATETIME NOT NULL, expiry_date DATE NOT NULL, amount_paid DECIMAL(10, 2) NOT NULL, INDEX (vendor_id), INDEX (package_id))");

//Create Blog Posts Table
$create_blog_posts_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS blog_posts (id INT AUTO_INCREMENT PRIMARY KEY, author_id INT NOT NULL, title VARCHAR(255) NOT NULL, content TEXT NOT NULL, featured_image VARCHAR(255) NULL, status ENUM('draft', 'published') NOT NULL DEFAULT 'draft', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX (author_id), INDEX (status))");

//Create Blog Categories Table
$create_blog_categories_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS blog_categories (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, slug VARCHAR(100) NOT NULL UNIQUE)");

//Create Blog Post/Category Association Table
$create_blog_post_categories_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS blog_post_categories (id INT AUTO_INCREMENT PRIMARY KEY, post_id INT NOT NULL, category_id INT NOT NULL, INDEX (post_id), INDEX (category_id))");


//Create Points Log Table
$create_points_log_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_points_log (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, username VARCHAR(225) NOT NULL, point_amount INT NOT NULL, log_type VARCHAR(225) NOT NULL, date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id)) ENGINE=InnoDB");
if ($create_points_log_table) {
    $q_pl_eng = @mysqli_query($connection_server, "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sas_points_log'");
    if ($q_pl_eng && ($r_pl_eng = mysqli_fetch_assoc($q_pl_eng)) && strtoupper((string)($r_pl_eng['ENGINE'] ?? '')) !== 'INNODB') {
        @mysqli_query($connection_server, "ALTER TABLE sas_points_log ENGINE=InnoDB");
    }
}

//Create Loyalty Bonus Settings Table
$create_loyalty_bonus_settings_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_loyalty_bonus_settings (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, day_1_bonus INT UNSIGNED NOT NULL DEFAULT 20, day_2_bonus INT UNSIGNED NOT NULL DEFAULT 20, day_3_bonus INT UNSIGNED NOT NULL DEFAULT 20, day_4_bonus INT UNSIGNED NOT NULL DEFAULT 20, day_5_bonus INT UNSIGNED NOT NULL DEFAULT 20, day_6_bonus INT UNSIGNED NOT NULL DEFAULT 20, day_7_bonus INT UNSIGNED NOT NULL DEFAULT 20, first_purchase_bonus INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (id))");
if ($create_loyalty_bonus_settings_table) {
    $check_idx = mysqli_query($connection_server, "SHOW INDEX FROM sas_loyalty_bonus_settings WHERE Key_name = 'idx_vendor_loyalty'");
    if ($check_idx && mysqli_num_rows($check_idx) == 0) {
        mysqli_query($connection_server, "ALTER TABLE sas_loyalty_bonus_settings ADD UNIQUE INDEX idx_vendor_loyalty (vendor_id)");
    }
}

//Create Settings Table
$create_settings_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_settings (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, setting_name VARCHAR(225) NOT NULL, setting_value LONGTEXT NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB");
if ($create_settings_table) {
    $q_set_eng = @mysqli_query($connection_server, "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sas_settings'");
    if ($q_set_eng && ($r_set_eng = mysqli_fetch_assoc($q_set_eng)) && strtoupper((string)($r_set_eng['ENGINE'] ?? '')) !== 'INNODB') {
        @mysqli_query($connection_server, "ALTER TABLE sas_settings ENGINE=InnoDB");
    }
    $q_set_col = @mysqli_query($connection_server, "SHOW COLUMNS FROM sas_settings LIKE 'setting_value'");
    if ($q_set_col && ($r_set_col = mysqli_fetch_assoc($q_set_col))) {
        $set_col_type = strtolower((string)($r_set_col['Type'] ?? ''));
        if (strpos($set_col_type, 'varchar') === 0 || $set_col_type === 'text') {
            @mysqli_query($connection_server, "ALTER TABLE sas_settings MODIFY COLUMN setting_value LONGTEXT NOT NULL");
        }
    }
    $check_idx = mysqli_query($connection_server, "SHOW INDEX FROM sas_settings WHERE Key_name = 'idx_vendor_setting'");
    if ($check_idx && mysqli_num_rows($check_idx) == 0) {
        @mysqli_query($connection_server, "DELETE s1 FROM sas_settings s1 INNER JOIN sas_settings s2 ON s1.vendor_id = s2.vendor_id AND s1.setting_name = s2.setting_name AND s1.id < s2.id");
        mysqli_query($connection_server, "ALTER TABLE sas_settings ADD UNIQUE INDEX idx_vendor_setting (vendor_id, setting_name)");
    }
}

//Create Conversions Table
$create_conversions_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_conversions (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, username VARCHAR(225) NOT NULL, points INT UNSIGNED NOT NULL, amount DECIMAL(10, 2) NOT NULL, status VARCHAR(225) NOT NULL DEFAULT 'pending', request_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, completion_date TIMESTAMP NULL, PRIMARY KEY (id)) ENGINE=InnoDB");

if ($create_conversions_table) {
    $q_conv_eng = @mysqli_query($connection_server, "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sas_conversions'");
    if ($q_conv_eng && ($r_conv_eng = mysqli_fetch_assoc($q_conv_eng)) && strtoupper((string)($r_conv_eng['ENGINE'] ?? '')) !== 'INNODB') {
        @mysqli_query($connection_server, "ALTER TABLE sas_conversions ENGINE=InnoDB");
    }
    $check_idx_conv = mysqli_query($connection_server, "SHOW INDEX FROM `sas_conversions` WHERE Key_name = 'idx_conv_lookup'");
    if ($check_idx_conv && mysqli_num_rows($check_idx_conv) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_conversions` ADD INDEX idx_conv_lookup (vendor_id, username, status)");
    }
}

//Create DataBundleCard Table (Renamed internally to Hub)
$create_databundle_cards_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_databundle_cards (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, service_type VARCHAR(50) NOT NULL DEFAULT 'data', data_type VARCHAR(50) NOT NULL, network VARCHAR(50) NOT NULL, plan_name VARCHAR(225) NOT NULL, validity VARCHAR(50), price VARCHAR(50), epin VARCHAR(50) NOT NULL, serial_number VARCHAR(50) NOT NULL, sms_number VARCHAR(20), status ENUM('Available', 'Sold', 'Used') NOT NULL DEFAULT 'Available', batch_reference VARCHAR(225), processed_phone_number VARCHAR(20), date_generated TIMESTAMP DEFAULT CURRENT_TIMESTAMP, date_sold TIMESTAMP NULL, date_used TIMESTAMP NULL, PRIMARY KEY (id), UNIQUE (epin))");

if ($create_databundle_cards_table) {
    $check_col = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_databundle_cards` LIKE 'service_type'");
    if ($check_col && mysqli_num_rows($check_col) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_databundle_cards` ADD COLUMN service_type VARCHAR(50) NOT NULL DEFAULT 'data' AFTER product_id");
    }
    $check_col = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_databundle_cards` LIKE 'price'");
    if ($check_col && mysqli_num_rows($check_col) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_databundle_cards` ADD COLUMN price VARCHAR(50) AFTER validity");
    }
}

//Create DataBundleCard Config Table
$create_databundle_config_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_databundle_config (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, service_type VARCHAR(50) NOT NULL DEFAULT 'data', network VARCHAR(50) NOT NULL, sms_to_number VARCHAR(20) NOT NULL, PRIMARY KEY (id))");
if ($create_databundle_config_table) {
    $check_col = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_databundle_config` LIKE 'service_type'");
    if ($check_col && mysqli_num_rows($check_col) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_databundle_config` ADD COLUMN service_type VARCHAR(50) NOT NULL DEFAULT 'data' AFTER vendor_id");
    }
    $check_col = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_databundle_config` LIKE 'ussd_channel_enabled'");
    if ($check_col && mysqli_num_rows($check_col) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_databundle_config` ADD COLUMN ussd_channel_enabled TINYINT(1) DEFAULT 0");
    }
    $check_col = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_databundle_config` LIKE 'ussd_code'");
    if ($check_col && mysqli_num_rows($check_col) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_databundle_config` ADD COLUMN ussd_code VARCHAR(50) DEFAULT NULL");
    }
}

//Create USSD Activations Table
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_ussd_activations (id INT AUTO_INCREMENT PRIMARY KEY, vendor_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NOT NULL, amount_paid DECIMAL(10,2) DEFAULT 0.00, activated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, status TINYINT(1) DEFAULT 1, INDEX (vendor_id), INDEX (user_id))");

//Create USSD Sessions Table
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_ussd_sessions (id INT AUTO_INCREMENT PRIMARY KEY, vendor_id INT UNSIGNED NOT NULL, session_id VARCHAR(100) NOT NULL, msisdn VARCHAR(20) NOT NULL, session_data TEXT, current_step VARCHAR(50) DEFAULT 'start', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX (vendor_id), INDEX (session_id), INDEX (msisdn))");

//Create DataBundleCard Plans Table
$create_databundle_plans_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_databundle_plans (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, product_id INT UNSIGNED NOT NULL, service_type VARCHAR(50) NOT NULL DEFAULT 'data', data_type VARCHAR(50) NOT NULL, plan_code VARCHAR(225) NOT NULL, validity_days VARCHAR(50), price VARCHAR(50), status INT UNSIGNED NOT NULL DEFAULT 1, PRIMARY KEY (id))");

if ($create_databundle_plans_table) {
    $check_col = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_databundle_plans` LIKE 'service_type'");
    if ($check_col && mysqli_num_rows($check_col) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_databundle_plans` ADD COLUMN service_type VARCHAR(50) NOT NULL DEFAULT 'data' AFTER product_id");
    }
    $check_col = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_databundle_plans` LIKE 'price'");
    if ($check_col && mysqli_num_rows($check_col) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_databundle_plans` ADD COLUMN price VARCHAR(50) AFTER validity_days");
    }
}

//Create Floating Service Icons Table
$create_float_services_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_float_services (vendor_id INT UNSIGNED NOT NULL, service_name VARCHAR(225) NOT NULL, status INT UNSIGNED NOT NULL DEFAULT 1, PRIMARY KEY (vendor_id, service_name))");

//Create Platform Earnings Table
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_platform_earnings (id INT NOT NULL AUTO_INCREMENT, vendor_id INT, amount DECIMAL(65,30), source VARCHAR(225), reference VARCHAR(225), date TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))");

// --- Gift Card Integration Tables ---

// 1. Global Product Cache (Super Admin level)
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_global_giftcard_products` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `reloadly_product_id` INT UNIQUE,
    `product_name` VARCHAR(255),
    `country_code` VARCHAR(10),
    `category_name` VARCHAR(100),
    `logo_url` TEXT,
    `min_value` DECIMAL(20,2),
    `max_value` DECIMAL(20,2),
    `fixed_values` TEXT, -- JSON array of allowed values
    `denomination_type` ENUM('FIXED', 'RANGE') DEFAULT 'FIXED',
    `currency_code` VARCHAR(10),
    `status` TINYINT(1) DEFAULT 1,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");

// 2. Vendor-Installed Products
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_vendor_giftcard_products` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT,
    `reloadly_product_id` INT,
    `product_name` VARCHAR(255),
    `logo_url` TEXT,
    `vendor_markup` DECIMAL(10,2) DEFAULT 0.00, -- Percentage or fixed? Let's use percentage by default
    `status` TINYINT(1) DEFAULT 1,
    `date_installed` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `vendor_product` (`vendor_id`, `reloadly_product_id`)
)");

// 3. Internal Inventory (The Master Ledger for Codes)
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_giftcard_inventory` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT,
    `reloadly_tx_id` VARCHAR(100),
    `product_id` INT, -- Local product ID
    `card_name` VARCHAR(255),
    `card_code` TEXT, -- Encrypted actual code
    `card_pin` VARCHAR(100),
    `face_value` DECIMAL(20,2),
    `currency` VARCHAR(10),
    `current_owner_id` INT, -- Link to sas_users
    `source` ENUM('api', 'user_upload') DEFAULT 'api',
    `is_for_sale` TINYINT(1) DEFAULT 0,
    `sale_price_ngn` DECIMAL(20,2) DEFAULT 0.00,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (`current_owner_id`),
    INDEX (`vendor_id`)
)");

// 4. P2P Trades (Escrow Engine)
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_p2p_trades` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT,
    `seller_id` INT,
    `buyer_id` INT,
    `card_id` INT, -- Link to sas_giftcard_inventory
    `amount_ngn` DECIMAL(20,2),
    `fee_ngn` DECIMAL(20,2),
    `status` ENUM('initiated', 'funded', 'released', 'disputed', 'cancelled') DEFAULT 'initiated',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `released_at` TIMESTAMP NULL
)");

// Ensure users table has pending_escrow column
$check_escrow_col = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_users` LIKE 'pending_escrow'");
if ($check_escrow_col && mysqli_num_rows($check_escrow_col) == 0) {
    mysqli_query($connection_server, "ALTER TABLE `sas_users` ADD COLUMN `pending_escrow` DECIMAL(65,30) UNSIGNED NOT NULL DEFAULT 0.000000000000000000000000000000 AFTER `balance` ");
}

} // End of connection_server check

if ($connection_server) {
    //Create Brute Force Settings Table
    $create_bruteforce_settings_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_bruteforce_settings (vendor_id INT UNSIGNED NOT NULL, is_enabled TINYINT(1) NOT NULL DEFAULT 1, period_mins INT UNSIGNED NOT NULL DEFAULT 10, max_failures_account INT UNSIGNED NOT NULL DEFAULT 5, max_failures_ip INT UNSIGNED NOT NULL DEFAULT 10, block_duration VARCHAR(50) NOT NULL DEFAULT 'one-day', lock_admin TINYINT(1) NOT NULL DEFAULT 0, notify_admin TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (vendor_id))");

    // ─── Transaction-failure abuse guard settings ────────────────────────────────
    // Guarded ALTERs rather than an edit to the CREATE above: CREATE TABLE IF NOT EXISTS is a
    // no-op on an existing install, so a new column there would never be added.
    // Defaults are deliberately generous (5 failures / 24h / auto-unlock) because most VTU
    // failures are provider-side, not user abuse - see bc_tx_failure_record().
    $bf_guard_cols = [
        "tx_guard_enabled"      => "TINYINT(1) NOT NULL DEFAULT 1",
        "tx_guard_max_failures" => "INT UNSIGNED NOT NULL DEFAULT 5",
        "tx_guard_window_hours" => "INT UNSIGNED NOT NULL DEFAULT 24",
        "tx_guard_scope"        => "VARCHAR(20) NOT NULL DEFAULT 'all'",
        "tx_guard_notify_admin" => "TINYINT(1) NOT NULL DEFAULT 1",
        "tx_guard_auto_unlock"  => "TINYINT(1) NOT NULL DEFAULT 1"
    ];
    $bf_cols_res = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_bruteforce_settings");
    $bf_existing = []; while ($bf_cols_res && ($bf_row = mysqli_fetch_assoc($bf_cols_res))) $bf_existing[] = $bf_row['Field'];
    foreach($bf_guard_cols as $bf_col => $bf_def) {
        if(!in_array($bf_col, $bf_existing)) mysqli_query($connection_server, "ALTER TABLE sas_bruteforce_settings ADD COLUMN $bf_col $bf_def");
    }

    //Create Login Attempts Table
    $create_login_attempts_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_login_attempts (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, username VARCHAR(225), ip_address VARCHAR(50) NOT NULL, success TINYINT(1) NOT NULL, timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))");

    if ($create_login_attempts_table) {
        $check_col = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_login_attempts LIKE 'vendor_id'");
        if ($check_col && mysqli_num_rows($check_col) == 0) {
            mysqli_query($connection_server, "ALTER TABLE sas_login_attempts ADD COLUMN vendor_id INT UNSIGNED NOT NULL AFTER id");
        }
        // Optimization DG6.7: Add indexes to speed up brute force checks
        try {
            $check_idx = mysqli_query($connection_server, "SHOW INDEX FROM sas_login_attempts WHERE Key_name = 'idx_login_lookup'");
            if ($check_idx && mysqli_num_rows($check_idx) == 0) {
                mysqli_query($connection_server, "ALTER TABLE sas_login_attempts ADD INDEX idx_login_lookup (vendor_id, ip_address, timestamp)");
            }
        } catch (mysqli_sql_exception $e) { error_log($e->getMessage()); }
    }

    //Create Blocked IPs Table
    $create_blocked_ips_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_blocked_ips (ip_address VARCHAR(50) NOT NULL, vendor_id INT UNSIGNED NOT NULL, block_until DATETIME NOT NULL, reason VARCHAR(225), PRIMARY KEY (ip_address, vendor_id))");

    if ($create_blocked_ips_table) {
        $check_col = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_blocked_ips LIKE 'vendor_id'");
        if ($check_col && mysqli_num_rows($check_col) == 0) {
            try {
                mysqli_query($connection_server, "ALTER TABLE sas_blocked_ips DROP PRIMARY KEY, ADD COLUMN vendor_id INT UNSIGNED NOT NULL AFTER ip_address, ADD PRIMARY KEY (ip_address, vendor_id)");
            } catch (Exception $e) {}
        }
        // Optimization DG6.7: Add index for expiry checks
        try {
            $check_idx = mysqli_query($connection_server, "SHOW INDEX FROM sas_blocked_ips WHERE Key_name = 'idx_block_expiry'");
            if ($check_idx && mysqli_num_rows($check_idx) == 0) {
                mysqli_query($connection_server, "ALTER TABLE sas_blocked_ips ADD INDEX idx_block_expiry (block_until)");
            }
        } catch (mysqli_sql_exception $e) { error_log($e->getMessage()); }
    }

    //Create Blocked Accounts Table
    $create_blocked_accounts_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_blocked_accounts (username VARCHAR(225) NOT NULL, vendor_id INT UNSIGNED NOT NULL, block_until DATETIME NOT NULL, reason VARCHAR(225), PRIMARY KEY (username, vendor_id))");

    if ($create_blocked_accounts_table) {
        $check_col = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_blocked_accounts LIKE 'vendor_id'");
        if ($check_col && mysqli_num_rows($check_col) == 0) {
            try {
                mysqli_query($connection_server, "ALTER TABLE sas_blocked_accounts DROP PRIMARY KEY, ADD COLUMN vendor_id INT UNSIGNED NOT NULL AFTER username, ADD PRIMARY KEY (username, vendor_id)");
            } catch (Exception $e) {}
        }
        // Optimization DG6.7: Add index for expiry checks
        try {
            $check_idx = mysqli_query($connection_server, "SHOW INDEX FROM sas_blocked_accounts WHERE Key_name = 'idx_acc_block_expiry'");
            if ($check_idx && mysqli_num_rows($check_idx) == 0) {
                mysqli_query($connection_server, "ALTER TABLE sas_blocked_accounts ADD INDEX idx_acc_block_expiry (block_until)");
            }
        } catch (mysqli_sql_exception $e) { error_log($e->getMessage()); }
    }

    //Create Password Reset Attempts Table (anti-bruteforce for the forgot-password flow)
    $create_password_reset_attempts_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_password_reset_attempts (
        id INT NOT NULL AUTO_INCREMENT,
        vendor_id INT UNSIGNED NOT NULL,
        username VARCHAR(225) DEFAULT NULL,
        ip_address VARCHAR(50) NOT NULL,
        success TINYINT(1) NOT NULL DEFAULT 0,
        attempt_type VARCHAR(30) NOT NULL DEFAULT 'request',
        timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_reset_lookup (vendor_id, ip_address, timestamp),
        KEY idx_reset_user (vendor_id, username, timestamp)
    )");

    //Create Country Security Table
    $create_country_security_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_country_security (country_code VARCHAR(5) NOT NULL, vendor_id INT UNSIGNED NOT NULL, status ENUM('Whitelisted', 'Blacklisted', 'Not Specified') NOT NULL DEFAULT 'Not Specified', PRIMARY KEY (country_code, vendor_id))");

    //Create IP Whitelist Table
    $create_ip_whitelist_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_ip_whitelist (ip_address VARCHAR(50) NOT NULL, vendor_id INT UNSIGNED NOT NULL, success_count INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (ip_address, vendor_id))");

    //Create Unblock Requests Table
    $create_reconciliation_limits_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_reconciliation_limits (id INT NOT NULL AUTO_INCREMENT, vendor_id INT UNSIGNED NOT NULL, username VARCHAR(225) NOT NULL, recheck_date DATE NOT NULL, recheck_count INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (id), UNIQUE KEY user_date (vendor_id, username, recheck_date))");
    $create_unblock_requests_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_unblock_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        vendor_id INT,
        username VARCHAR(255),
        ip_address VARCHAR(255),
        reason TEXT,
        status VARCHAR(50) DEFAULT 'pending',
        date TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    //Create API Access Requests Table
    $create_api_requests_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_api_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        vendor_id INT,
        user_id INT,
        username VARCHAR(255),
        status VARCHAR(50) DEFAULT 'pending',
        date_requested TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        date_approved TIMESTAMP NULL
    )");

    // Crypto Hub Tables
    mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_user_crypto_wallets` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `vendor_id` INT NOT NULL DEFAULT 0,
        `username` VARCHAR(100) NOT NULL DEFAULT '',
        `currency_code` VARCHAR(20) NOT NULL DEFAULT '',
        `address` TEXT,
        `balance` DECIMAL(65,18) DEFAULT 0,
        `ledger_balance` DECIMAL(65,18) DEFAULT 0,
        UNIQUE KEY `user_currency` (`vendor_id`, `username`, `currency_code`)
    )");

    $cols_wallets = [
        "vendor_id" => "INT NOT NULL DEFAULT 0",
        "username" => "VARCHAR(100) NOT NULL DEFAULT ''",
        "currency_code" => "VARCHAR(20) NOT NULL DEFAULT ''",
        "address" => "TEXT",
        "balance" => "DECIMAL(65,18) DEFAULT 0",
        "ledger_balance" => "DECIMAL(65,18) DEFAULT 0"
    ];
    $res_wallets = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_user_crypto_wallets` ");
    if ($res_wallets) {
        $existing = []; while ($res_wallets && ($r = mysqli_fetch_assoc($res_wallets))) $existing[] = $r['Field'];
        foreach($cols_wallets as $col => $def) {
            if(!in_array($col, $existing)) {
                mysqli_query($connection_server, "ALTER TABLE `sas_user_crypto_wallets` ADD COLUMN `$col` $def");
            }
        }
        // Ensure the unique key exists
        $idx_res = mysqli_query($connection_server, "SHOW INDEX FROM `sas_user_crypto_wallets` WHERE Key_name = 'user_currency'");
        if ($idx_res && @mysqli_num_rows($idx_res) == 0) {
            mysqli_query($connection_server, "ALTER TABLE `sas_user_crypto_wallets` ADD UNIQUE KEY `user_currency` (`vendor_id`, `username`, `currency_code`)");
        }
    }

    mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_crypto_transactions` (
        `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `vendor_id` INT NOT NULL DEFAULT 0,
        `username` VARCHAR(225) NOT NULL DEFAULT '',
        `reference` VARCHAR(225) NOT NULL DEFAULT '',
        `plisio_tx_id` VARCHAR(225),
        `blockchain_txid` VARCHAR(225),
        `type` VARCHAR(50) NOT NULL DEFAULT '',
        `currency_code` VARCHAR(20) NOT NULL DEFAULT '',
        `amount` DECIMAL(65,18) NOT NULL DEFAULT 0,
        `status` VARCHAR(50) NOT NULL DEFAULT '',
        `invoice_url` TEXT,
        `address` TEXT,
        `view_key` VARCHAR(225),
        `metadata` TEXT,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $cols_trans = [
        "vendor_id" => "INT NOT NULL DEFAULT 0",
        "username" => "VARCHAR(225) NOT NULL DEFAULT ''",
        "reference" => "VARCHAR(225) NOT NULL DEFAULT ''",
        "plisio_tx_id" => "VARCHAR(225)",
        "blockchain_txid" => "VARCHAR(225)",
        "type" => "VARCHAR(50) NOT NULL DEFAULT ''",
        "currency_code" => "VARCHAR(20) NOT NULL DEFAULT ''",
        "amount" => "DECIMAL(65,18) NOT NULL DEFAULT 0",
        "status" => "VARCHAR(50) NOT NULL DEFAULT ''",
        "invoice_url" => "TEXT",
        "address" => "TEXT",
        "view_key" => "VARCHAR(225)",
        "metadata" => "TEXT",
        "created_at" => "TIMESTAMP DEFAULT CURRENT_TIMESTAMP"
    ];
    $res_trans = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_crypto_transactions` ");
    if ($res_trans) {
        $existing = [];
        $id_col_info = null;
        while ($res_trans && ($r = mysqli_fetch_assoc($res_trans))) {
            $existing[] = $r['Field'];
            if ($r['Field'] == 'id') $id_col_info = $r;
        }

        // Fix: Ensure ID has AUTO_INCREMENT
        if ($id_col_info && strpos(strtolower((string)($id_col_info['Extra'] ?? '')), 'auto_increment') === false) {
            mysqli_query($connection_server, "ALTER TABLE `sas_crypto_transactions` MODIFY `id` INT NOT NULL AUTO_INCREMENT");
        }

        foreach($cols_trans as $col => $def) {
            if(!in_array($col, $existing)) {
                $alter_q = "ALTER TABLE `sas_crypto_transactions` ADD COLUMN `$col` $def";
                if (!mysqli_query($connection_server, $alter_q)) {
                    @file_put_contents(__DIR__ . "/../logs/crypto_db.log", "[" . date('Y-m-d H:i:s') . "] ALTER Error: " . mysqli_error($connection_server) . " | SQL: $alter_q\n", FILE_APPEND);
                }
            }
        }

        // Add indexes for performance to prevent slow page loads
        $idx_check = mysqli_query($connection_server, "SHOW INDEX FROM `sas_crypto_transactions` WHERE Key_name = 'idx_vid_user'");
        if ($idx_check && mysqli_num_rows($idx_check) == 0) {
            mysqli_query($connection_server, "ALTER TABLE `sas_crypto_transactions` ADD INDEX `idx_vid_user` (`vendor_id`, `username`)");
        }
    }

    mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_crypto_withdrawals` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `vendor_id` INT NOT NULL DEFAULT 0,
        `username` VARCHAR(225) NOT NULL DEFAULT '',
        `reference` VARCHAR(225) NOT NULL DEFAULT '',
        `currency_code` VARCHAR(20) NOT NULL DEFAULT '',
        `crypto_amount` DECIMAL(65,18) NOT NULL DEFAULT 0,
        `ngn_amount` DECIMAL(65,2) NOT NULL DEFAULT 0,
        `bank_name` VARCHAR(225),
        `account_number` VARCHAR(20),
        `address` TEXT,
        `status` VARCHAR(50) DEFAULT 'pending',
        `reject_reason` TEXT,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $cols_with = [
        "vendor_id" => "INT NOT NULL DEFAULT 0",
        "username" => "VARCHAR(225) NOT NULL DEFAULT ''",
        "reference" => "VARCHAR(225) NOT NULL DEFAULT ''",
        "currency_code" => "VARCHAR(20) NOT NULL DEFAULT ''",
        "crypto_amount" => "DECIMAL(65,18) NOT NULL DEFAULT 0",
        "ngn_amount" => "DECIMAL(65,2) NOT NULL DEFAULT 0",
        "bank_name" => "VARCHAR(225)",
        "account_number" => "VARCHAR(20)",
        "address" => "TEXT",
        "status" => "VARCHAR(50) DEFAULT 'pending'",
        "reject_reason" => "TEXT",
        "created_at" => "TIMESTAMP DEFAULT CURRENT_TIMESTAMP"
    ];
    $res_with = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_crypto_withdrawals` ");
    if ($res_with) {
        $existing = []; while ($res_with && ($r = mysqli_fetch_assoc($res_with))) $existing[] = $r['Field'];
        foreach($cols_with as $col => $def) {
            if(!in_array($col, $existing)) {
                $alter_q = "ALTER TABLE `sas_crypto_withdrawals` ADD COLUMN `$col` $def";
                if (!mysqli_query($connection_server, $alter_q)) {
                    @file_put_contents(__DIR__ . "/../logs/crypto_db.log", "[" . date('Y-m-d H:i:s') . "] ALTER Error: " . mysqli_error($connection_server) . " | SQL: $alter_q\n", FILE_APPEND);
                }
            }
        }
    }
// --- Branch DG6.6 Migration for Gift Card & P2P enhancements ---

// 1. Vendor Gift Card Commission & Default Markup
$check_fee_col = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_vendors` LIKE 'giftcard_fee_percent'");
if ($check_fee_col && mysqli_num_rows($check_fee_col) == 0) {
    mysqli_query($connection_server, "ALTER TABLE `sas_vendors` ADD `giftcard_fee_percent` DECIMAL(10,2) DEFAULT 0.00 ");
}

$check_markup_col = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_vendors` LIKE 'default_giftcard_markup'");
if ($check_markup_col && mysqli_num_rows($check_markup_col) == 0) {
    mysqli_query($connection_server, "ALTER TABLE `sas_vendors` ADD `default_giftcard_markup` DECIMAL(10,2) DEFAULT 0.00 ");
}

// 1c. Vendor Domain Expiry (Branch DG6.9)
$check_domain_exp = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_vendors` LIKE 'domain_expiry_date'");
if ($check_domain_exp && mysqli_num_rows($check_domain_exp) == 0) {
    mysqli_query($connection_server, "ALTER TABLE `sas_vendors` ADD `domain_expiry_date` DATE NULL AFTER `expiry_date` ");
}

// 1b. Fix Gift Card ID Type Mismatch & Missing Columns (Branch DG6.7)
$gc_tables_to_fix = ['sas_vendor_giftcard_products', 'sas_global_giftcard_products'];
foreach ($gc_tables_to_fix as $table) {
    $res = mysqli_query($connection_server, "SHOW COLUMNS FROM `$table` LIKE 'reloadly_product_id'");
    if ($res && $row = mysqli_fetch_assoc($res)) {
        if (stripos($row['Type'], 'int') === false) {
            // Clean and Alter
            mysqli_query($connection_server, "UPDATE `$table` SET reloadly_product_id = TRIM(reloadly_product_id)");
            mysqli_query($connection_server, "ALTER TABLE `$table` MODIFY reloadly_product_id INT");
        }

        // Add missing critical columns
        $missing_cols = [
            'denomination_type' => "VARCHAR(20) DEFAULT 'FIXED' AFTER reloadly_product_id",
            'fixed_values' => "TEXT NULL AFTER denomination_type",
            'currency_code' => "VARCHAR(10) DEFAULT 'USD' AFTER fixed_values",
            'country_code' => "VARCHAR(10) DEFAULT 'US' AFTER currency_code"
        ];
        $res_cols = mysqli_query($connection_server, "SHOW COLUMNS FROM `$table` ");
        $existing_cols = []; while ($res_cols && ($rc = mysqli_fetch_assoc($res_cols))) $existing_cols[] = $rc['Field'];
        foreach($missing_cols as $c => $def) {
            if(!in_array($c, $existing_cols)) mysqli_query($connection_server, "ALTER TABLE `$table` ADD COLUMN `$c` $def");
        }

        // Branch DG6.7: Ensure all installed products have status=1 initially and sync categories
        if ($table == 'sas_vendor_giftcard_products') {
            mysqli_query($connection_server, "UPDATE `$table` SET status=1 WHERE status=0 OR status IS NULL");

            // Healing Migration Phase 1: If reloadly_product_id is mistakenly set to the table ID (usually small numbers while reloadly IDs are large)
            // Or if reloadly_product_id is missing/zero but name exists
            mysqli_query($connection_server, "UPDATE `$table` v
                JOIN `sas_global_giftcard_products` g ON UPPER(TRIM(v.product_name)) = UPPER(TRIM(g.product_name))
                SET v.reloadly_product_id = g.reloadly_product_id
                WHERE (v.reloadly_product_id IS NULL OR v.reloadly_product_id < 10) AND (g.reloadly_product_id IS NOT NULL AND g.reloadly_product_id > 10)");

            // Sync categories and full metadata if missing or mismatched
            mysqli_query($connection_server, "UPDATE `$table` v
                JOIN `sas_global_giftcard_products` g ON TRIM(CAST(v.reloadly_product_id AS CHAR)) = TRIM(CAST(g.reloadly_product_id AS CHAR))
                SET v.category_name = g.category_name, v.category_id = g.category_id, v.product_name = g.product_name, v.denomination_type = g.denomination_type, v.fixed_values = g.fixed_values, v.currency_code = g.currency_code, v.country_code = g.country_code
                WHERE v.category_name IS NULL OR v.category_name = '' OR v.category_name = 'General'");
        }
    }
}

// 2. Gift Card Product Metadata (Description, Terms, Instructions)
$giftcard_tables = ['sas_global_giftcard_products', 'sas_vendor_giftcard_products'];
$meta_cols = [
    'category_id' => "INT DEFAULT NULL",
    'category_name' => "VARCHAR(255) DEFAULT NULL",
    'description' => "TEXT DEFAULT NULL",
    'terms' => "TEXT DEFAULT NULL",
    'redemption_instructions' => "TEXT DEFAULT NULL"
];

foreach ($giftcard_tables as $table) {
    $res = mysqli_query($connection_server, "SHOW COLUMNS FROM `$table` ");
    if ($res) {
        $existing = []; while ($res && ($r = mysqli_fetch_assoc($res))) $existing[] = $r['Field'];
        foreach($meta_cols as $col => $def) {
            if(!in_array($col, $existing)) mysqli_query($connection_server, "ALTER TABLE `$table` ADD COLUMN `$col` $def");
        }
    }
}

// 3. Gift Card Inventory Alignment
$inv_cols = [
    'reloadly_product_id' => "INT",
    'product_name' => "VARCHAR(255)",
    'card_pin' => "VARCHAR(255) DEFAULT NULL",
    'reloadly_tx_id' => "VARCHAR(255) DEFAULT NULL",
    'source' => "VARCHAR(50) DEFAULT 'api'"
];
$res_inv = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_giftcard_inventory` ");
if ($res_inv) {
    $existing = []; while ($res_inv && ($r = mysqli_fetch_assoc($res_inv))) $existing[] = $r['Field'];
    foreach($inv_cols as $col => $def) {
        if(!in_array($col, $existing)) mysqli_query($connection_server, "ALTER TABLE `sas_giftcard_inventory` ADD COLUMN `$col` $def");
    }
}

// 4. P2P Trade Commission & Completion
$p2p_cols = [
    'fee_ngn' => "DECIMAL(20,2) DEFAULT 0.00 AFTER `amount_ngn` ",
    'released_at' => "DATETIME DEFAULT NULL"
];
$res_p2p = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_p2p_trades` ");
if ($res_p2p) {
    $existing = []; while ($res_p2p && ($r = mysqli_fetch_assoc($res_p2p))) $existing[] = $r['Field'];
    foreach($p2p_cols as $col => $def) {
        if(!in_array($col, $existing)) mysqli_query($connection_server, "ALTER TABLE `sas_p2p_trades` ADD COLUMN $col $def");
    }
}

// 5. P2P Chat Messages Table
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_p2p_messages` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT NOT NULL,
    `trade_id` INT NOT NULL,
    `sender_id` INT NOT NULL, -- 0 for admin
    `receiver_id` INT NOT NULL,
    `sender_type` ENUM('user', 'admin') DEFAULT 'user',
    `message` TEXT,
    `is_read` TINYINT DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

// --- Virtual Card V2 (Flutterwave Integration) ---

// 3. Modern Virtual Card Instances
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_virtual_cards_v2` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT,
    `username` VARCHAR(100),
    `reference` VARCHAR(100) UNIQUE,
    `provider_card_id` VARCHAR(255),
    `card_name` VARCHAR(255),
    `masked_pan` VARCHAR(25),
    `expiry_month` VARCHAR(5),
    `expiry_year` VARCHAR(5),
    `cvv` VARCHAR(10),
    `balance_usd` DECIMAL(20,2) DEFAULT 0.00,
    `status` ENUM('active', 'frozen', 'terminated') DEFAULT 'active',
    `is_frozen_auto` TINYINT(1) DEFAULT 0,
    `metadata` TEXT,
    `provider` VARCHAR(50) DEFAULT 'flutterwave',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX (`vendor_id`, `username`),
    INDEX (`provider_card_id`)
)");

// Section 39: the card-id column was named for a retired provider; rename it in
// place on existing installs (data preserved). New installs already create it as
// provider_card_id above, so this is a no-op for them.
$vc2_cols_q = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_virtual_cards_v2`");
$vc2_existing = array();
if ($vc2_cols_q) { while ($vc2_cols_q && ($vc2_r = mysqli_fetch_assoc($vc2_cols_q))) $vc2_existing[] = $vc2_r['Field']; }
if (in_array('chimoney_card_id', $vc2_existing) && !in_array('provider_card_id', $vc2_existing)) {
    mysqli_query($connection_server, "ALTER TABLE `sas_virtual_cards_v2` CHANGE `chimoney_card_id` `provider_card_id` VARCHAR(255)");
} elseif (in_array('chimoney_card_id', $vc2_existing) && in_array('provider_card_id', $vc2_existing)) {
    mysqli_query($connection_server, "UPDATE `sas_virtual_cards_v2` SET `provider_card_id` = `chimoney_card_id` WHERE (`provider_card_id` IS NULL OR `provider_card_id` = '') AND `chimoney_card_id` IS NOT NULL");
}

// ── Android Push Notification: Device Token Registry ──────────────────────────
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_device_tokens (
    id INT NOT NULL AUTO_INCREMENT,
    vendor_id INT UNSIGNED NOT NULL,
    username VARCHAR(225) NOT NULL,
    fcm_token TEXT NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_token (fcm_token(191)),
    INDEX idx_vendor_user (vendor_id, username)
)");

// ── Android Push Notification: FCM Settings per Vendor ────────────────────────
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_fcm_settings (
    id INT NOT NULL AUTO_INCREMENT,
    vendor_id INT UNSIGNED NOT NULL,
    project_id VARCHAR(225) NOT NULL,
    service_account_json LONGTEXT NOT NULL,
    date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_vendor (vendor_id)
)");

// ── App Update Broadcast: per-vendor update source (local /apk directory vs Google Play) ──
// "local" is the default, matching the behaviour before this setting existed.
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_app_update_settings (
    id INT NOT NULL AUTO_INCREMENT,
    vendor_id INT UNSIGNED NOT NULL,
    update_source VARCHAR(20) NOT NULL DEFAULT 'local',
    play_store_url VARCHAR(500) DEFAULT NULL,
    apk_version_code INT NOT NULL DEFAULT 0,
    apk_version_name VARCHAR(50) DEFAULT NULL,
    apk_filename VARCHAR(255) DEFAULT NULL,
    changelog TEXT DEFAULT NULL,
    date TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_vendor (vendor_id)
)");


// Durable app-update send claims: a version is never automatically retried after uncertainty.
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_app_update_dispatches (
    event_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    vendor_id INT UNSIGNED NOT NULL,
    version_code INT UNSIGNED NOT NULL,
    payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    state VARCHAR(20) NOT NULL,
    provider_receipt_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (event_key), UNIQUE KEY uniq_vendor_release (vendor_id,version_code)
) ENGINE=InnoDB");

// Cleanup Archaic Tables
mysqli_query($connection_server, "DROP TABLE IF EXISTS `sas_virtualcard_holders` ");
mysqli_query($connection_server, "DROP TABLE IF EXISTS `sas_virtualcard_purchaseds` ");
mysqli_query($connection_server, "DROP TABLE IF EXISTS `sas_nairacard_status` ");
mysqli_query($connection_server, "DROP TABLE IF EXISTS `sas_dollarcard_status` ");

// Default Virtual Card Settings in sas_settings (if not using per-product)
// These can serve as vendor-wide defaults
$check_vc_set = mysqli_query($connection_server, "SELECT id FROM sas_settings WHERE setting_name='vc_issuance_profit_usd' LIMIT 1");
if ($check_vc_set && mysqli_num_rows($check_vc_set) == 0) {
    mysqli_query($connection_server, "INSERT INTO sas_settings (vendor_id, setting_name, setting_value) VALUES (0, 'vc_issuance_profit_usd', '2.00')");
    mysqli_query($connection_server, "INSERT INTO sas_settings (vendor_id, setting_name, setting_value) VALUES (0, 'vc_funding_profit_percent', '3.00')");
}

// --- NIN Card Service ---
$create_nin_requests_table = mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_nin_card_requests` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `reference` VARCHAR(50) NOT NULL,
    `nin_input` VARCHAR(20) NOT NULL,
    `firstname` VARCHAR(100) DEFAULT '',
    `middlename` VARCHAR(100) DEFAULT '',
    `lastname` VARCHAR(100) DEFAULT '',
    `birthdate` VARCHAR(20) DEFAULT '',
    `gender` VARCHAR(20) DEFAULT '',
    `photo_data` MEDIUMTEXT DEFAULT NULL,
    `phone` VARCHAR(30) DEFAULT '',
    `address` VARCHAR(255) DEFAULT '',
    `state_of_origin` VARCHAR(100) DEFAULT '',
    `residence_state` VARCHAR(100) DEFAULT '',
    `price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `provider` VARCHAR(20) DEFAULT '',
    `user_portrait` MEDIUMTEXT DEFAULT NULL,
    `status` ENUM('success','failed','pending') NOT NULL DEFAULT 'pending',
    `date_created` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_ref` (`reference`)
)");

if ($create_nin_requests_table) {
    $check_portrait = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_nin_card_requests` LIKE 'user_portrait'");
    if ($check_portrait && mysqli_num_rows($check_portrait) == 0) {
        mysqli_query($connection_server, "ALTER TABLE `sas_nin_card_requests` ADD COLUMN `user_portrait` MEDIUMTEXT DEFAULT NULL AFTER `photo_data` ");
    }
}

mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_bvn_verify_requests` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `reference` VARCHAR(50) NOT NULL,
    `bvn_input` VARCHAR(20) NOT NULL,
    `firstname` VARCHAR(100) DEFAULT '',
    `middlename` VARCHAR(100) DEFAULT '',
    `lastname` VARCHAR(100) DEFAULT '',
    `birthdate` VARCHAR(20) DEFAULT '',
    `gender` VARCHAR(20) DEFAULT '',
    `phone` VARCHAR(30) DEFAULT '',
    `bank_of_enrolment` VARCHAR(100) DEFAULT '',
    `level_of_account` VARCHAR(50) DEFAULT '',
    `price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `provider` VARCHAR(20) DEFAULT '',
    `status` ENUM('success','failed','pending') NOT NULL DEFAULT 'pending',
    `date_created` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_bvn_ref` (`reference`)
)");

// ═══════════════════════════════════════════════════════════
// DGV6.90 AI EDITION — Database Schema Migrations
// Sprint 0: Security Tables  |  Sprint 1: AI Economy Tables
// ═══════════════════════════════════════════════════════════

// ─── RATE LIMITS TABLE (Sprint 0 — Security) ───────────────
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_rate_limits` (
    `id`           INT AUTO_INCREMENT PRIMARY KEY,
    `action`       VARCHAR(100) NOT NULL,
    `rate_key`     VARCHAR(150) NOT NULL,
    `attempted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_lookup` (`action`, `rate_key`, `attempted_at`)
)");

// ─── SECURITY AUDIT LOG TABLE (Sprint 0 — Security) ────────
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_ai_audit_log` (
    `id`          BIGINT AUTO_INCREMENT PRIMARY KEY,
    `event_type`  VARCHAR(50)  NOT NULL,
    `action`      VARCHAR(100) NOT NULL,
    `actor`       VARCHAR(100) NOT NULL,
    `detail`      VARCHAR(500) DEFAULT '',
    `ip_address`  VARCHAR(45)  DEFAULT '',
    `created_at`  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_event_time` (`event_type`, `created_at`),
    INDEX `idx_actor`      (`actor`)
)");


// ─── AI TRANSACTIONS TABLE (Sprint 3 — Token Economy) ──────
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_ai_transactions` (
    `id`            BIGINT AUTO_INCREMENT PRIMARY KEY,
    `vendor_id`     INT UNSIGNED NOT NULL,
    `username`      VARCHAR(225) NOT NULL,
    `action_type`   VARCHAR(50)  NOT NULL,
    `model_used`    VARCHAR(100) DEFAULT '',
    `tokens_burned` INT          DEFAULT 0,
    `cost_naira`    DECIMAL(10,2) DEFAULT 0.00,
    `prompt_hash`   VARCHAR(64)  DEFAULT '',
    `status`        ENUM('success','failed') DEFAULT 'success',
    `created_at`    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_vendor_user`  (`vendor_id`, `username`),
    INDEX `idx_created`      (`created_at`)
)");

// ─── AI PAGE GUIDES CACHE TABLE (Sprint 5 — Guides) ────────
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_ai_page_guides` (
    `id`           INT AUTO_INCREMENT PRIMARY KEY,
    `page_slug`    VARCHAR(100) NOT NULL,
    `vendor_id`    INT UNSIGNED NOT NULL,
    `guide_text`   MEDIUMTEXT   NOT NULL,
    `last_updated` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_page_vendor` (`page_slug`, `vendor_id`)
)");

// ─── AI TRUST SCORE HISTORY TABLE (Sprint 4 — Sentinel) ────
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_ai_trust_scores` (
    `id`          BIGINT AUTO_INCREMENT PRIMARY KEY,
    `vendor_id`   INT UNSIGNED NOT NULL,
    `username`    VARCHAR(225) NOT NULL,
    `score`       DECIMAL(5,2) DEFAULT 50.00,
    `reason`      VARCHAR(500) DEFAULT '',
    `computed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_user_score` (`vendor_id`, `username`, `computed_at`)
)");

// ─── CUSTOMER VIP WHITELIST TABLE (Sprint 4 — Sentinel) ────
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_customer_whitelist` (
    `id`                   INT AUTO_INCREMENT PRIMARY KEY,
    `vendor_id`            INT UNSIGNED NOT NULL,
    `product_id`           VARCHAR(100) NOT NULL,
    `is_whitelisted`       TINYINT(1) DEFAULT 1,
    `daily_limit_override` DECIMAL(20,2) DEFAULT 0.00,
    `override_expiry`      DATETIME NULL,
    `created_at`           TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_vendor_product` (`vendor_id`, `product_id`)
)");

// ─── AGGREGATOR HEALTH MONITOR TABLE (Sprint 6 — Failover) ─
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_aggregator_health` (
    `id`               INT AUTO_INCREMENT PRIMARY KEY,
    `provider_name`    VARCHAR(100) NOT NULL,
    `vendor_id`        INT UNSIGNED NOT NULL DEFAULT 0,
    `success_rate_1h`  DECIMAL(5,2) DEFAULT 100.00,
    `latency_ms`       INT DEFAULT 0,
    `is_active`        TINYINT(1) DEFAULT 1,
    `last_checked`     TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uniq_provider_vendor` (`provider_name`, `vendor_id`)
)");

// ─── AI COLUMN MIGRATIONS: sas_users ───────────────────────
$ai_user_cols = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_users");
$ai_user_existing = [];
while ($ai_user_cols && ($c = mysqli_fetch_assoc($ai_user_cols))) $ai_user_existing[] = $c['Field'];

$ai_user_new_cols = [
    'ai_status'            => "TINYINT(1) DEFAULT 0 COMMENT 'AI service enabled for this user'",
    'ai_token_balance'     => "INT DEFAULT 0 COMMENT 'Current AI token balance'",
    'ai_voice_status'      => "TINYINT(1) DEFAULT 0 COMMENT 'AI voice assistant enabled for this user'",
    'ai_quota_limit'       => "INT DEFAULT 1000 COMMENT 'Monthly AI request quota'",
    'ai_requests_used'     => "INT DEFAULT 0 COMMENT 'Monthly AI requests used'",
    'onboarding_stage'     => "TINYINT(1) DEFAULT 0 COMMENT '0=new,1=api,2=pricing,3=done'",
    'speech_vtu_enabled'   => "TINYINT(1) DEFAULT 0 COMMENT 'Voice-to-VTU feature enabled'",
    'successful_tx_count'  => "INT DEFAULT 0 COMMENT 'Cumulative successful transaction count'",
    'trust_score'          => "DECIMAL(5,2) DEFAULT 50.00 COMMENT 'AI trust score 0-100'",
    'last_trust_audit'     => "DATETIME NULL COMMENT 'Last time trust score was computed'",
];
foreach ($ai_user_new_cols as $col => $def) {
    if (!in_array($col, $ai_user_existing)) {
        mysqli_query($connection_server, "ALTER TABLE sas_users ADD COLUMN `$col` $def");
    }
}

// ─── AI COLUMN MIGRATIONS: sas_vendors ─────────────────────
$ai_vendor_cols = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_vendors");
$ai_vendor_existing = [];
while ($ai_vendor_cols && ($c = mysqli_fetch_assoc($ai_vendor_cols))) $ai_vendor_existing[] = $c['Field'];

$ai_vendor_new_cols = [
    'ai_per_tx_cost'          => "INT DEFAULT 5 COMMENT 'AI tokens burned per successful AI call'",
    'voice_tx_threshold'      => "INT DEFAULT 100 COMMENT 'Successful txns required to unlock voice'",
    'ai_price_per_1k_tokens'  => "DECIMAL(10,2) DEFAULT 100.00 COMMENT 'NGN price for 1000 AI tokens'",
    'ai_user_token_price'     => "DECIMAL(10,2) DEFAULT 150.00 COMMENT 'NGN price per 1000 AI tokens for end users'",
    'ai_bonus_tokens'         => "INT DEFAULT 500 COMMENT 'Welcome bonus tokens on first AI token purchase'",
    'ai_model_assigned'       => "VARCHAR(50) DEFAULT 'gemini-1.5-flash' COMMENT 'Cloud AI model assigned to vendor tier'",
    'ai_request_status'       => "VARCHAR(20) DEFAULT NULL COMMENT 'NULL=none, pending=requested, approved=active, rejected=denied'",
    'ai_status'               => "TINYINT(1) DEFAULT 0",
    'ai_token_balance'        => "INT DEFAULT 0",
    'ai_voice_fee_tokens'     => "INT DEFAULT 0",
    'ai_pending_cost'         => "DECIMAL(20,2) DEFAULT 0.00",
    'ai_pending_tokens'       => "INT DEFAULT 0",
    'ai_paid_usage'           => "TINYINT(1) DEFAULT 1",
];
foreach ($ai_vendor_new_cols as $col => $def) {
    if (!in_array($col, $ai_vendor_existing)) {
        mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN `$col` $def");
    }
}

// ─── AI COLUMN MIGRATIONS: sas_transactions (product_unique_id) ──
$ai_tx_cols = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_transactions");
$ai_tx_existing = [];
if ($ai_tx_cols) {
    while ($ai_tx_cols && ($c = mysqli_fetch_assoc($ai_tx_cols))) $ai_tx_existing[] = $c['Field'];
}
if (!in_array('product_unique_id', $ai_tx_existing)) {
    mysqli_query($connection_server, "ALTER TABLE sas_transactions ADD COLUMN `product_unique_id` VARCHAR(225) NOT NULL DEFAULT '' AFTER product_id");
}

// ─── ID COLUMN MIGRATION: sas_transactions / sas_vendor_transactions ──
// Both tables are created WITHOUT an `id` column (they are keyless), yet parts of the app address
// rows by it: processPayhubSuccess, the ORDER BY id in the AI context builders, and the backup
// transaction lookups. Where the column is missing those statements fail outright with
// "Unknown column 'id'", and an unguarded mysqli_fetch_assoc() on the false result fatals the
// page - that is what broke the PayHub success handler on a real payment. Add it once, appended
// (no FIRST) so existing SELECT * column positions do not shift. Checked per request, so it stops
// as soon as the column exists.
foreach (["sas_transactions", "sas_vendor_transactions"] as $id_tx_table) {
    $id_cols_q = mysqli_query($connection_server, "SHOW COLUMNS FROM `$id_tx_table`");
    $id_col_exists = false;
    if ($id_cols_q) {
        while ($id_cols_q && ($id_col = mysqli_fetch_assoc($id_cols_q))) {
            if (strcasecmp($id_col['Field'], 'id') === 0) { $id_col_exists = true; break; }
        }
    }
    if ($id_cols_q && !$id_col_exists) {
        mysqli_query($connection_server, "ALTER TABLE `$id_tx_table` ADD COLUMN `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY");
    }
}

// ─── AI GLOBAL OPTIONS: sas_super_admin_options ────────────
// Insert only if key does not already exist
$ai_global_options = [
    'ai_global_enabled'         => '0',
    'ai_default_model'          => 'gemini-1.5-flash',
    'ai_price_per_request'      => '5',
    'ai_voice_unlock_threshold' => '100',
    'ai_provider'               => 'gemini', 
    'ai_gemini_api_key'         => '',
    'ai_deepseek_api_key'       => '',
    'ai_groq_api_key'           => '',
    'ai_api_key'                => '',       // Legacy/Unified key fallback
    'ai_token_purchase_price_1k'=> '100.00', 
    'ai_default_token_bonus'    => '1000',   
];
// Only attempt if the options table exists
$check_options_table = mysqli_query($connection_server, "SHOW TABLES LIKE 'sas_super_admin_options'");
if ($check_options_table && mysqli_num_rows($check_options_table) > 0) {
    foreach ($ai_global_options as $key => $val) {
        $esc_key = mysqli_real_escape_string($connection_server, $key);
        $esc_val = mysqli_real_escape_string($connection_server, $val);
        $exists_q = mysqli_query($connection_server, "SELECT id FROM sas_super_admin_options WHERE option_name='$esc_key' LIMIT 1");
        if ($exists_q && mysqli_num_rows($exists_q) === 0) {
            mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('$esc_key', '$esc_val')");
        }
    }
}

// ─── AI INFRASTRUCTURE TABLES ───────────────────────────────
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_ai_transactions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NOT NULL,
    username VARCHAR(100) NOT NULL,
    tokens_burned INT NOT NULL,
    cost_naira DECIMAL(10,2) NOT NULL,
    service_type VARCHAR(50) NOT NULL,
    status ENUM('success','failed') DEFAULT 'success',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");


mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_ai_blueprints (
    id INT AUTO_INCREMENT PRIMARY KEY,
    month_label VARCHAR(20) NOT NULL,
    blueprint_json TEXT NOT NULL,
    generated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_ai_audit_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    event_type VARCHAR(50) NOT NULL,
    action VARCHAR(100) NOT NULL,
    actor VARCHAR(100) NOT NULL,
    detail TEXT,
    ip_address VARCHAR(45),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

// ─── CLOUD AI MIGRATION: Force transition from Ollama ────────
if ($check_options_table && mysqli_num_rows($check_options_table) > 0) {
    mysqli_query($connection_server, "UPDATE sas_super_admin_options SET option_value='gemini' WHERE option_name='ai_provider' AND (option_value='ollama' OR option_value='' OR option_value IS NULL)");
    mysqli_query($connection_server, "UPDATE sas_super_admin_options SET option_value='gemini-1.5-flash' WHERE option_name='ai_default_model' AND option_value IN ('phi4-mini', 'gemma:2b', 'llama3')");
}
mysqli_query($connection_server, "UPDATE sas_vendors SET ai_model_assigned='gemini-1.5-flash' WHERE ai_model_assigned IN ('phi4-mini', 'gemma:2b', 'llama3', 'llama4-scout', 'gemma4:e2b') OR ai_model_assigned IS NULL OR ai_model_assigned=''");
$chk_u_aim = @mysqli_query($connection_server, "SHOW COLUMNS FROM sas_users LIKE 'ai_model_assigned'");
if ($chk_u_aim && mysqli_num_rows($chk_u_aim) > 0) {
    mysqli_query($connection_server, "UPDATE sas_users SET ai_model_assigned='gemini-1.5-flash' WHERE ai_model_assigned IN ('phi4-mini', 'gemma:2b', 'llama3')");
}

// ─── SERVICE CONTROL TABLES (Global & Vendor) ───────────────
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_global_service_control (id INT AUTO_INCREMENT PRIMARY KEY, service_name VARCHAR(100) NOT NULL, status TINYINT(1) DEFAULT 1, date_updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY (service_name))");
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_service_control (id INT AUTO_INCREMENT PRIMARY KEY, vendor_id INT UNSIGNED NOT NULL, service_name VARCHAR(100) NOT NULL, status TINYINT(1) DEFAULT 1, date_updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY (vendor_id, service_name))");

// Seed Global Service Control with virtual_bank_display=0 (Disabled by default as requested)
// DGV7: Plisio.net is defunct. Seed it OFF for installs that have no row yet. An existing row
    // is left exactly as it is so a deliberate later decision (or a rollback) is not overwritten.
    $bc_plisio_retired = mysqli_query($connection_server, "SELECT id FROM sas_global_service_control WHERE service_name='plisio'");
    if ($bc_plisio_retired && mysqli_num_rows($bc_plisio_retired) === 0) {
        mysqli_query($connection_server, "INSERT INTO sas_global_service_control (service_name, status) VALUES ('plisio', 0)");
    }

    $check_vb = mysqli_query($connection_server, "SELECT id FROM sas_global_service_control WHERE service_name='virtual_bank_display'");
if ($check_vb && mysqli_num_rows($check_vb) == 0) {
    mysqli_query($connection_server, "INSERT INTO sas_global_service_control (service_name, status) VALUES ('virtual_bank_display', 0)");
}

// ─── AI INTELLIGENCE TABLE ──────────────────────────────────
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_ai_intelligence (id INT AUTO_INCREMENT PRIMARY KEY, vendor_id INT UNSIGNED NOT NULL, intel_type VARCHAR(100) NOT NULL, content LONGTEXT, metadata LONGTEXT, date_created TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX (vendor_id), INDEX (intel_type))");

// ─── AI FAILED INTENTS TABLE (For Training/Improvement) ──────
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_ai_failed_intents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT UNSIGNED NOT NULL DEFAULT 1,
    username VARCHAR(100) NOT NULL,
    prompt TEXT NOT NULL,
    raw_intent TEXT,
    model_used VARCHAR(50),
    confidence INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

// Create Unblock Requests Table
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_unblock_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT,
    username VARCHAR(255),
    ip_address VARCHAR(255),
    reason TEXT,
    status VARCHAR(50) DEFAULT 'pending',
    date TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

// Create User Biometrics Table
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_user_biometrics (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT,
    credential_id TEXT,
    public_key TEXT,
    sign_count INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (user_id)
)");

// Create AI Intelligence Memory Table
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_ai_intelligence (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT,
    intel_type VARCHAR(50),
    content TEXT,
    metadata TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

// Create Global Service Control Table
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_global_service_control (
    id INT AUTO_INCREMENT PRIMARY KEY, 
    service_name VARCHAR(100) NOT NULL, 
    status TINYINT(1) DEFAULT 1, 
    date_updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, 
    UNIQUE KEY (service_name)
)");

// Create Vendor Service Control Table
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_service_control (
    id INT AUTO_INCREMENT PRIMARY KEY, 
    vendor_id INT UNSIGNED NOT NULL, 
    service_name VARCHAR(100) NOT NULL, 
    status TINYINT(1) DEFAULT 1, 
    date_updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, 
    UNIQUE KEY (vendor_id, service_name)
)");

// Create AI Blueprints Table
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_ai_blueprints (
    id INT AUTO_INCREMENT PRIMARY KEY, 
    month_label VARCHAR(30), 
    blueprint_html LONGTEXT, 
    generated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

// Create Promo Ads & Service Traffic Analytics Tables
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_promo_ads (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT UNSIGNED NOT NULL,
    title VARCHAR(120) NOT NULL,
    color_theme VARCHAR(40) NOT NULL DEFAULT 'purple_glow',
    top_headline VARCHAR(120) NOT NULL,
    badge_label VARCHAR(60) NOT NULL,
    hero_value VARCHAR(60) NOT NULL,
    sub_value VARCHAR(90) NOT NULL DEFAULT '',
    tagline VARCHAR(120) NOT NULL DEFAULT '',
    cta_text VARCHAR(50) NOT NULL DEFAULT 'Explore Now',
    target_service VARCHAR(50) NOT NULL DEFAULT 'data',
    is_data_promo TINYINT(1) NOT NULL DEFAULT 0,
    promo_data_type VARCHAR(30) NOT NULL DEFAULT '',
    promo_network VARCHAR(30) NOT NULL DEFAULT '',
    promo_api_id INT UNSIGNED NOT NULL DEFAULT 0,
    promo_product_id INT UNSIGNED NOT NULL DEFAULT 0,
    promo_plan_code VARCHAR(120) NOT NULL DEFAULT '',
    promo_plan_label VARCHAR(160) NOT NULL DEFAULT '',
    promo_price DECIMAL(12,2) DEFAULT NULL,
    promo_target_levels VARCHAR(20) NOT NULL DEFAULT 'all',
    promo_starts_at DATETIME DEFAULT NULL,
    promo_expires_at DATETIME DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    ai_generated TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_vendor_active (vendor_id, is_active),
    INDEX idx_vendor_data_promo (vendor_id, is_data_promo, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_service_traffic_stats (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT UNSIGNED NOT NULL,
    service_key VARCHAR(50) NOT NULL,
    channel VARCHAR(12) NOT NULL DEFAULT 'web',
    stat_date DATE NOT NULL,
    views INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY uq_traffic (vendor_id, service_key, channel, stat_date),
    INDEX idx_vendor_date (vendor_id, stat_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Create Spend Milestone Awards Table ("Spend ₦50K, Get 50K Coins!")
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_spend_milestone_awards (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT UNSIGNED NOT NULL,
    username VARCHAR(225) NOT NULL,
    cycle_started_at VARCHAR(32) NOT NULL,
    milestone_index INT UNSIGNED NOT NULL,
    spend_amount DECIMAL(18,2) NOT NULL DEFAULT 0.00,
    coins_awarded INT UNSIGNED NOT NULL DEFAULT 0,
    reference VARCHAR(120) NOT NULL DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_milestone_cycle (vendor_id, username, cycle_started_at, milestone_index),
    INDEX idx_vendor_user (vendor_id, username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$check_upc_idx = mysqli_query($connection_server, "SHOW INDEX FROM sas_user_payment_checkouts WHERE Key_name = 'reference'");
if ($check_upc_idx && mysqli_num_rows($check_upc_idx) == 0) {
    mysqli_query($connection_server, "ALTER TABLE sas_user_payment_checkouts ADD INDEX (reference), ADD INDEX (vendor_id)");
}


$check_upc_idx = mysqli_query($connection_server, "SHOW INDEX FROM sas_user_payment_checkouts WHERE Key_name = 'reference'");
if ($check_upc_idx && mysqli_num_rows($check_upc_idx) == 0) {
    mysqli_query($connection_server, "ALTER TABLE sas_user_payment_checkouts ADD INDEX (reference), ADD INDEX (vendor_id)");
}

// Do not mark this version applied if the required vendor-settings table could not be created;
// leave the marker unchanged so the schema migration is retried on the next request.
if (empty($bc_vendor_settings_schema_ready)) {
    error_log('[DGV-SCHEMA] Unable to create sas_vendor_settings; schema version was not advanced.');
    return;
}

// Sensitive authentication data must never be retained. Preserve restricted evidence before deployment.
if (!mysqli_query($connection_server, "UPDATE sas_virtual_cards_v2 SET cvv='' WHERE cvv IS NOT NULL AND cvv<>''")) { error_log('Card security-data scrub failed; review migration before reopening cards.'); return; }
mysqli_query($connection_server, "UPDATE sas_virtual_cards_v2 SET masked_pan=CONCAT('**** **** **** ',RIGHT(REPLACE(REPLACE(masked_pan,' ',''),'-',''),4)) WHERE masked_pan REGEXP '^[0-9 -]{12,24}$'");

// Only server-created intents are authoritative for incoming payment ownership/currency.
if (!mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_secure_payment_intents (
 reference VARCHAR(100) NOT NULL PRIMARY KEY, vendor_id INT UNSIGNED NOT NULL,
 username VARCHAR(225) NOT NULL, provider VARCHAR(32) NOT NULL,
 currency VARCHAR(10) NOT NULL, amount DECIMAL(20,2) NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB")) { error_log('Payment intent migration failed; payment settlement will fail closed.'); return; }

if (!mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_provider_settlement_claims (
 settlement_key CHAR(64) NOT NULL PRIMARY KEY, payload_hash CHAR(64) NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB")) { error_log('Settlement claim migration failed.'); return; }

// Incident hardening: replay claim and wallet receipt share one InnoDB transaction.
if (!mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_wallet_mutation_events (
 event_key CHAR(64) NOT NULL PRIMARY KEY, payload_hash CHAR(64) NOT NULL,
 vendor_id INT UNSIGNED NOT NULL, actor VARCHAR(240) NOT NULL,
 direction VARCHAR(6) NOT NULL, reference VARCHAR(225) NOT NULL,
 amount DECIMAL(30,8) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 INDEX wallet_event_lookup(vendor_id,reference)
) ENGINE=InnoDB")) { error_log('Wallet security migration failed; wallet writes will fail closed.'); return; }

bc_ensure_wallet_transactional_schema($connection_server);

// Encrypted per-vendor API configuration; no service is activated by this storage.
if (!mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_gateway_api_credentials (
 vendor_id INT UNSIGNED NOT NULL, gateway_slug VARCHAR(32) NOT NULL,
 sealed_config LONGTEXT NOT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (vendor_id,gateway_slug)
) ENGINE=InnoDB")) { error_log('Gateway configuration migration failed; credential saves fail closed.'); return; }

// Vendor signup proofs are short-lived, browser-bound, hashed and never an active vendor account.
mysqli_query($connection_server,"CREATE TABLE IF NOT EXISTS sas_vendor_signup_challenges (
 token CHAR(64) PRIMARY KEY,email VARCHAR(225) NOT NULL,code_hash VARCHAR(255) NOT NULL,
 binding CHAR(64) NOT NULL,epoch VARCHAR(64) NOT NULL,attempts INT NOT NULL DEFAULT 0,
 expires_at DATETIME NOT NULL,consumed_at DATETIME NULL,application_used_at DATETIME NULL,KEY binding_idx(binding),KEY expiry_idx(expires_at)
) ENGINE=InnoDB");

$vreg_cols=mysqli_query($connection_server,"SHOW COLUMNS FROM sas_vendor_signup_challenges LIKE 'application_used_at'");
if($vreg_cols&&mysqli_num_rows($vreg_cols)===0)mysqli_query($connection_server,"ALTER TABLE sas_vendor_signup_challenges ADD COLUMN application_used_at DATETIME NULL");
mysqli_query($connection_server,"CREATE TABLE IF NOT EXISTS sas_vendor_signup_daily(identity_hash CHAR(64) PRIMARY KEY,until_at DATETIME NOT NULL) ENGINE=InnoDB");
mysqli_query($connection_server,"CREATE TABLE IF NOT EXISTS sas_vendor_signup_receipts(reference VARCHAR(150) PRIMARY KEY,pending_id INT NOT NULL UNIQUE) ENGINE=InnoDB");

// Fresh-install parity tables (step-up, bulk queue, coin notify, account deletion, referral coins, KYC docs)
@mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_bulk_queue_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NOT NULL,
    username VARCHAR(100) NOT NULL,
    user_id INT NOT NULL,
    batch_number VARCHAR(20) NOT NULL,
    product_name VARCHAR(20) NOT NULL,
    phone_number VARCHAR(20) NOT NULL,
    isp VARCHAR(20) DEFAULT NULL,
    amount VARCHAR(20) DEFAULT NULL,
    data_type VARCHAR(30) DEFAULT NULL,
    quantity VARCHAR(50) DEFAULT NULL,
    purchase_method VARCHAR(15) NOT NULL DEFAULT 'WEB',
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    claim_token VARCHAR(40) DEFAULT NULL,
    reference VARCHAR(50) DEFAULT NULL,
    response_desc VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    processed_at TIMESTAMP NULL DEFAULT NULL,
    INDEX idx_batch (batch_number),
    INDEX idx_status_queue (status, id),
    INDEX idx_batch_status (batch_number, status),
    INDEX idx_v_status (vendor_id, status)
) ENGINE=InnoDB");

@mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_coin_notify_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NOT NULL,
    username VARCHAR(225) NOT NULL,
    points_at_time INT NOT NULL,
    notified_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_coin_notify (vendor_id, username)
) ENGINE=InnoDB");

@mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_account_deletion_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NOT NULL,
    user_id INT NOT NULL,
    username VARCHAR(191) NOT NULL DEFAULT '',
    reason TEXT,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    requested_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    decided_at DATETIME NULL,
    decided_by VARCHAR(191) NULL,
    KEY idx_vendor_status (vendor_id, status),
    KEY idx_vendor_user (vendor_id, user_id)
) ENGINE=InnoDB");

@mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_referral_settlements (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NOT NULL,
    referee_id INT NOT NULL,
    category VARCHAR(40) NOT NULL,
    provider VARCHAR(40) NOT NULL,
    provider_reference VARCHAR(160) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    usd_cents BIGINT NOT NULL,
    state VARCHAR(20) NOT NULL DEFAULT 'completed',
    confirmed_by INT NOT NULL,
    created_at DATETIME NOT NULL,
    reversed_at DATETIME NULL,
    UNIQUE KEY uq_provider_reference(provider, provider_reference),
    KEY idx_referee(vendor_id, referee_id, state)
) ENGINE=InnoDB");

@mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_referral_coin_awards (
    vendor_id INT NOT NULL,
    referee_id INT NOT NULL,
    referrer_id INT NOT NULL,
    coins INT NOT NULL,
    referee_coins INT NOT NULL DEFAULT 0,
    qualifying_mode VARCHAR(16) NOT NULL DEFAULT 'intl_usd',
    state VARCHAR(20) NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY(vendor_id, referee_id),
    KEY idx_referrer(vendor_id, referrer_id)
) ENGINE=InnoDB");

@mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_security_audit_log (
    id BIGINT NOT NULL AUTO_INCREMENT,
    vendor_id INT UNSIGNED NOT NULL DEFAULT 0,
    actor_type VARCHAR(20) NOT NULL DEFAULT '',
    actor_ref VARCHAR(190) NOT NULL DEFAULT '',
    action VARCHAR(80) NOT NULL DEFAULT '',
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    detail TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY vendor_created (vendor_id, created_at),
    KEY action_created (action, created_at)
) ENGINE=InnoDB");

@mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_web_sessions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    session_token_hash CHAR(64) NOT NULL,
    role ENUM('user','vendor','spadmin') NOT NULL,
    vendor_id INT UNSIGNED NOT NULL DEFAULT 0,
    actor_id INT UNSIGNED NOT NULL DEFAULT 0,
    ip_address VARCHAR(45) NOT NULL DEFAULT '',
    user_agent_hash CHAR(64) NOT NULL DEFAULT '',
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_token_hash (session_token_hash),
    KEY idx_actor (role, vendor_id, actor_id)
) ENGINE=InnoDB");

@mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_vendor_kyc_documents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NOT NULL,
    doc_type VARCHAR(40) NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_vendor (vendor_id)
) ENGINE=InnoDB");

$chk_api_req_dom = @mysqli_query($connection_server, "SHOW COLUMNS FROM sas_api_requests LIKE 'api_domain'");
if ($chk_api_req_dom && mysqli_num_rows($chk_api_req_dom) === 0) {
    @mysqli_query($connection_server, "ALTER TABLE sas_api_requests ADD COLUMN api_domain VARCHAR(255) AFTER username");
}
$chk_dbp_pa = @mysqli_query($connection_server, "SHOW COLUMNS FROM sas_databundle_plans LIKE 'price_agent'");
if ($chk_dbp_pa && mysqli_num_rows($chk_dbp_pa) === 0) {
    @mysqli_query($connection_server, "ALTER TABLE sas_databundle_plans ADD COLUMN price_agent DECIMAL(10,2) DEFAULT 0.00 AFTER price, ADD COLUMN price_api DECIMAL(10,2) DEFAULT 0.00 AFTER price_agent");
}
$chk_dbc_bn = @mysqli_query($connection_server, "SHOW COLUMNS FROM sas_databundle_cards LIKE 'brand_name'");
if ($chk_dbc_bn && mysqli_num_rows($chk_dbc_bn) === 0) {
    @mysqli_query($connection_server, "ALTER TABLE sas_databundle_cards ADD COLUMN brand_name VARCHAR(100) DEFAULT '' AFTER network, ADD COLUMN custom_price VARCHAR(50) DEFAULT '' AFTER price");
}

if ($connection_server instanceof mysqli) {
    require_once __DIR__ . '/bc-schema-autoheal.php';
    $bc_autoheal_res = bc_schema_autoheal($connection_server);
    if (empty($bc_autoheal_res['ok'])) {
        error_log('[DGV-SCHEMA] bc_schema_autoheal failed; schema version was not advanced.');
        return;
    }
}

// Record the applied schema version so the next request takes the fast path at the top of this file.
// Deliberately DELETE + INSERT rather than an upsert: not every variant of sas_super_admin_options has
// a UNIQUE key on option_name, and an upsert there would silently append duplicate rows.
$bc_schema_marker_esc = mysqli_real_escape_string($connection_server, BC_TABLES_VERSION);
@mysqli_query($connection_server, "DELETE FROM sas_super_admin_options WHERE option_name='bc_schema_version'");
@mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('bc_schema_version', '$bc_schema_marker_esc')");

}
