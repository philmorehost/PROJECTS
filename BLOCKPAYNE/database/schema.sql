-- BLOCKPAYNE Unified Database Schema (MySQL 8.0+ / MariaDB 10.6+ InnoDB)

CREATE TABLE IF NOT EXISTS `settings` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `key_name` VARCHAR(191) UNIQUE NOT NULL,
  `key_value` LONGTEXT NULL,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(255) NOT NULL,
  `email` VARCHAR(191) UNIQUE NOT NULL,
  `password` VARCHAR(255) NOT NULL,
  `role` ENUM('admin', 'merchant') DEFAULT 'merchant',
  `status` ENUM('active', 'suspended', 'locked', 'pending_deletion', 'pending', 'pending_approval', 'watch_list') DEFAULT 'pending',
  `enable_login_notifications` BOOLEAN DEFAULT TRUE,
  `registration_ip` VARCHAR(64) NULL,
  `registration_subnet` VARCHAR(64) NULL,
  `device_hash` VARCHAR(64) NULL,
  `failed_login_attempts` INT DEFAULT 0,
  `last_failed_login` TIMESTAMP NULL,
  `remember_token` VARCHAR(100) NULL,
  `api_key` VARCHAR(120) UNIQUE NULL,
  `webhook_secret` VARCHAR(120) NULL,
  `callback_url` TEXT NULL,
  `referral_code` VARCHAR(32) NULL,
  `referred_by_id` BIGINT NULL,
  `exchange_markup_percent` DECIMAL(5,2) DEFAULT 0.00,
  `parent_user_id` BIGINT UNSIGNED NULL,
  `company_name` VARCHAR(255) NULL,
  `parent_cut_percent` DECIMAL(5,2) DEFAULT 0.00,
  `parent_cut_mode` VARCHAR(30) DEFAULT 'balance_credit',
  `deletion_requested_at` TIMESTAMP NULL,
  `malware_strikes` INT DEFAULT 0,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sensitive credentials never go into the public users table/API payloads.
CREATE TABLE IF NOT EXISTS `user_security` (
  `user_id` BIGINT PRIMARY KEY,
  `pin_hash` VARCHAR(255) NOT NULL,
  `mfa_method` VARCHAR(12) NOT NULL,
  `totp_secret` TEXT NULL,
  `totp_last_step` BIGINT DEFAULT 0,
  `email_verified_at` TIMESTAMP NULL,
  `failures` INT DEFAULT 0,
  `locked_until` TIMESTAMP NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `security_challenges` (
  `user_id` BIGINT NOT NULL,
  `purpose` VARCHAR(24) NOT NULL,
  `code_hash` VARCHAR(255) NOT NULL,
  `attempts` INT DEFAULT 0,
  `sent_at` TIMESTAMP NOT NULL,
  `expires_at` TIMESTAMP NOT NULL,
  `hour_started` TIMESTAMP NOT NULL,
  `hour_count` INT DEFAULT 1,
  PRIMARY KEY (`user_id`, `purpose`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `merchant_kyc` (
  `user_id` BIGINT PRIMARY KEY,
  `entity_type` VARCHAR(12) NOT NULL,
  `legal_name` VARCHAR(160) NOT NULL,
  `registration_number` VARCHAR(100) NULL,
  `document_type` VARCHAR(24) NOT NULL,
  `document_file` VARCHAR(80) NOT NULL,
  `selfie_file` VARCHAR(80) NOT NULL,
  `business_file` VARCHAR(80) NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending',
  `review_note` VARCHAR(500) NULL,
  `reviewed_by` BIGINT NULL,
  `submitted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `reviewed_at` TIMESTAMP NULL,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `merchant_wallets` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT NOT NULL,
  `coin_symbol` VARCHAR(20) NOT NULL,
  `wallet_label` VARCHAR(100) DEFAULT 'Main Wallet',
  `derivation_mode` ENUM('xpub', 'address', 'blockbee') DEFAULT 'xpub',
  `xpub_key` TEXT NOT NULL,
  `derived_index` INT DEFAULT 0,
  `status` ENUM('active', 'inactive') DEFAULT 'active',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_wallet_user_coin` (`user_id`, `coin_symbol`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `merchant_balances` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT NOT NULL,
  `currency` VARCHAR(20) DEFAULT 'USD',
  `balance` DECIMAL(18,8) DEFAULT 0.00000000,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_user_currency` (`user_id`, `currency`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `transactions` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT NOT NULL,
  `type` ENUM('prefund_deposit', 'fee_debit', 'withdrawal') NOT NULL,
  `amount` DECIMAL(18,8) NOT NULL,
  `currency` VARCHAR(20) NOT NULL,
  `tx_hash` VARCHAR(191) NULL,
  `gateway` VARCHAR(40) DEFAULT 'internal',
  `gateway_amount_minor` BIGINT NULL,
  `gateway_currency` VARCHAR(8) NULL,
  `description` VARCHAR(255) NULL,
  `status` ENUM('pending', 'confirmed', 'failed') DEFAULT 'pending',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_tx_user_created` (`user_id`, `created_at`),
  INDEX `idx_tx_hash` (`tx_hash`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `invoices` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT NOT NULL,
  `wallet_id` BIGINT NULL,
  `invoice_id` VARCHAR(100) UNIQUE NOT NULL,
  `order_id` VARCHAR(100) NULL,
  `title` VARCHAR(191) NULL,
  `buyer_email` VARCHAR(191) NULL,
  `crypto_amount` DECIMAL(18,8) NOT NULL,
  `received_amount` DECIMAL(18,8) DEFAULT 0.00000000,
  `fiat_amount` DECIMAL(18,2) NOT NULL,
  `fiat_currency` VARCHAR(10) DEFAULT 'USD',
  `currency` VARCHAR(20) NOT NULL,
  `deposit_address` VARCHAR(255) NOT NULL,
  `derivation_index` INT DEFAULT 0,
  `tx_hash` VARCHAR(191) NULL,
  `is_prefund` BOOLEAN DEFAULT FALSE,
  `fee_deducted` BOOLEAN DEFAULT FALSE,
  `parent_cut_percent` DECIMAL(5,2) DEFAULT 0.00,
  `parent_cut_amount` DECIMAL(18,8) DEFAULT 0.00,
  `status` ENUM('pending', 'detected', 'confirmed', 'expired') DEFAULT 'pending',
  `confirmations` INT DEFAULT 0,
  `callback_url` TEXT NULL,
  `callback_token_hash` CHAR(64) NULL,
  `manual_review` BOOLEAN NOT NULL DEFAULT TRUE,
  `redirect_url` TEXT NULL,
  `metadata` TEXT NULL,
  `rail` VARCHAR(24) NOT NULL DEFAULT 'direct',
  `provider` VARCHAR(24) NULL,
  `provider_account_id` BIGINT NULL,
  `idempotency_key` VARCHAR(120) NULL,
  `expires_at` TIMESTAMP NULL,
  `last_notified_at` TIMESTAMP NULL,
  `notify_count` INT DEFAULT 0,
  `confirmed_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_inv_user_status` (`user_id`, `status`),
  INDEX `idx_inv_address` (`deposit_address`),
  UNIQUE KEY `uniq_invoice_idem` (`user_id`, `idempotency_key`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A single on-chain transaction can settle at most one invoice on its network.
-- The unique primary key enforces this even when two callbacks race on MySQL.
CREATE TABLE IF NOT EXISTS `chain_tx_claims` (
  `chain_tx_key` CHAR(64) PRIMARY KEY,
  `invoice_id` BIGINT NOT NULL UNIQUE,
  `tx_hash` VARCHAR(66) NOT NULL,
  `currency` VARCHAR(20) NOT NULL,
  `reviewed_by` BIGINT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`invoice_id`) REFERENCES `invoices`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payment_links` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT NOT NULL,
  `slug` VARCHAR(64) UNIQUE NOT NULL,
  `title` VARCHAR(191) NOT NULL,
  `description` VARCHAR(255) NULL,
  `fiat_amount` DECIMAL(18,2) DEFAULT 0.00,
  `fiat_currency` VARCHAR(10) DEFAULT 'USD',
  `allow_custom_amount` BOOLEAN DEFAULT FALSE,
  `accepted_coins` VARCHAR(191) DEFAULT 'BTC,LTC,BCH,ETH,USDT-TRC20',
  `redirect_url` TEXT NULL,
  `status` ENUM('active', 'inactive') DEFAULT 'active',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `security_logs` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `ip_address` VARCHAR(45) NOT NULL,
  `username_attempted` VARCHAR(255) NULL,
  `event_type` ENUM('failed_login', 'account_lock', 'ip_block', 'whitelisted_success', 'admin_alert') NOT NULL,
  `details` TEXT NULL,
  `country_code` VARCHAR(5) NULL,
  `is_whitelisted` BOOLEAN DEFAULT FALSE,
  `success_session_count` INT DEFAULT 0,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_sec_ip_created` (`ip_address`, `created_at`),
  INDEX `idx_sec_user_created` (`username_attempted`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ip_firewall` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `ip_address` VARCHAR(45) UNIQUE NOT NULL,
  `rule_type` ENUM('block', 'whitelist', 'tracker') DEFAULT 'tracker',
  `duration_label` VARCHAR(20) DEFAULT '1_day',
  `clean_sessions` INT DEFAULT 0,
  `last_session_token` VARCHAR(128) NULL,
  `reason` VARCHAR(255) NULL,
  `expires_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `country_firewall` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `country_code` VARCHAR(5) UNIQUE NOT NULL,
  `country_name` VARCHAR(100) NOT NULL,
  `action` ENUM('Whitelisted', 'Not Specified', 'Blacklisted') DEFAULT 'Not Specified',
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notification_logs` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT NULL,
  `recipient_email` VARCHAR(191) NOT NULL,
  `subject` VARCHAR(255) NOT NULL,
  `body` TEXT NOT NULL,
  `event_type` VARCHAR(50) DEFAULT 'security',
  `status` ENUM('queued', 'sent', 'failed') DEFAULT 'queued',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Processed-provider rail (NOWPayments) — additive, isolated from direct invoices.
-- Every row is bound to one merchant and one invoice; a provider switch only
-- affects invoices created afterwards.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `provider_accounts` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT NOT NULL,
  `provider` VARCHAR(24) NOT NULL DEFAULT 'nowpayments',
  `ownership` ENUM('merchant_owned', 'operator_owned') NOT NULL DEFAULT 'merchant_owned',
  `status` ENUM('unconfigured', 'testable', 'verified_for_pilot', 'active', 'paused', 'revoked') NOT NULL DEFAULT 'unconfigured',
  `credential_sealed` MEDIUMTEXT NULL,
  `ipn_sealed` MEDIUMTEXT NULL,
  `payout_address` VARCHAR(255) NULL,
  `allowed_assets` VARCHAR(191) NOT NULL DEFAULT 'BTC,USDT-TRC20',
  `health` VARCHAR(24) NOT NULL DEFAULT 'unknown',
  `last_error` VARCHAR(500) NULL,
  `last_checked_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_provider_account` (`provider`, `user_id`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per creation attempt against a provider. A refused attempt shares the
-- same invoice; only a resolved attempt may present a payable address.
CREATE TABLE IF NOT EXISTS `provider_payment_attempts` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `invoice_id` BIGINT NOT NULL,
  `account_id` BIGINT NOT NULL,
  `provider` VARCHAR(24) NOT NULL DEFAULT 'nowpayments',
  `provider_payment_id` VARCHAR(64) NULL,
  `provider_invoice_ref` VARCHAR(120) NULL,
  `state` ENUM('pending', 'created', 'creation_unknown', 'denied', 'reconciled') NOT NULL DEFAULT 'pending',
  `pay_address` VARCHAR(255) NULL,
  `payin_extra_id` VARCHAR(191) NULL,
  `pay_amount` DECIMAL(28,12) NULL,
  `pay_currency` VARCHAR(24) NULL,
  `network` VARCHAR(32) NULL,
  `price_amount` DECIMAL(18,2) NOT NULL,
  `price_currency` VARCHAR(8) NOT NULL DEFAULT 'USD',
  `quoted_rate` DECIMAL(28,12) NULL,
  `provider_status` VARCHAR(24) NULL,
  `response_digest` CHAR(64) NULL,
  `last_error` VARCHAR(500) NULL,
  `quote_expires_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_provider_payment` (`provider`, `account_id`, `provider_payment_id`),
  KEY `idx_attempt_invoice` (`invoice_id`),
  FOREIGN KEY (`invoice_id`) REFERENCES `invoices`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`account_id`) REFERENCES `provider_accounts`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Verified, deduplicated provider callbacks. Raw payload is digested, never trusted alone.
CREATE TABLE IF NOT EXISTS `provider_payment_events` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `attempt_id` BIGINT NOT NULL,
  `provider` VARCHAR(24) NOT NULL DEFAULT 'nowpayments',
  `provider_payment_id` VARCHAR(64) NOT NULL,
  `event_key` CHAR(64) NOT NULL,
  `provider_status` VARCHAR(24) NOT NULL,
  `payload_digest` CHAR(64) NOT NULL,
  `payload` MEDIUMTEXT NULL,
  `verified` BOOLEAN NOT NULL DEFAULT FALSE,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uniq_provider_event` (`event_key`),
  KEY `idx_event_attempt` (`attempt_id`),
  FOREIGN KEY (`attempt_id`) REFERENCES `provider_payment_attempts`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Durable merchant notification outbox for provider-rail settlement events.
CREATE TABLE IF NOT EXISTS `merchant_outbox` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT NOT NULL,
  `invoice_id` BIGINT NULL,
  `event` VARCHAR(64) NOT NULL,
  `target_url` TEXT NULL,
  `payload` MEDIUMTEXT NOT NULL,
  `signature` VARCHAR(191) NULL,
  `status` ENUM('queued', 'delivered', 'failed') NOT NULL DEFAULT 'queued',
  `attempts` INT NOT NULL DEFAULT 0,
  `next_attempt_at` TIMESTAMP NULL,
  `last_error` VARCHAR(500) NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY `idx_outbox_due` (`status`, `next_attempt_at`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Refer & Earn Referral Ledger
CREATE TABLE IF NOT EXISTS `referrals` (
  `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT NOT NULL,
  `source_user_id` BIGINT NOT NULL,
  `type` ENUM('referrer_bonus', 'referred_bonus') NOT NULL DEFAULT 'referrer_bonus',
  `reward_amount` DECIMAL(18,2) NOT NULL DEFAULT 5.00,
  `status` ENUM('available', 'converted') NOT NULL DEFAULT 'available',
  `converted_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_ref_user` (`user_id`, `status`),
  FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  FOREIGN KEY (`source_user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Multi-Factor Security Toggle Authorization Requests
CREATE TABLE IF NOT EXISTS `security_toggle_requests` (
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
  INDEX `idx_sec_toggle_token` (`token`),
  FOREIGN KEY (`admin_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Antivirus & Anti-Malware Forensic Scan Runs
CREATE TABLE IF NOT EXISTS `antimalware_scans` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Antivirus & Anti-Malware Forensic Threat Findings & Quarantines
CREATE TABLE IF NOT EXISTS `antimalware_findings` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cryptographically Secure Password Reset Tokens (Self-Service Reset)
CREATE TABLE IF NOT EXISTS `password_reset_tokens` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


