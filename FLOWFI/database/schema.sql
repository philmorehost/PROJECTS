CREATE DATABASE IF NOT EXISTS flowfi
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE flowfi;

CREATE TABLE IF NOT EXISTS packages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(100) NOT NULL,
  description VARCHAR(255) NOT NULL DEFAULT '',
  price_kobo BIGINT NOT NULL,
  duration_minutes INT UNSIGNED NOT NULL,
  data_limit_mb BIGINT UNSIGNED DEFAULT NULL,
  speed_down_kbps INT UNSIGNED DEFAULT NULL,
  speed_up_kbps INT UNSIGNED DEFAULT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_packages_active_order (is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admins (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email VARCHAR(254) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_admins_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_settings (
  setting_key VARCHAR(64) NOT NULL,
  setting_value TEXT NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payment_orders (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  reference VARCHAR(40) NOT NULL,
  package_id BIGINT UNSIGNED NOT NULL,
  buyer_email VARCHAR(254) NOT NULL,
  amount_kobo BIGINT NOT NULL,
  gateway ENUM('payhub_ngn', 'blockpayne_crypto', 'voucher') NOT NULL,
  gateway_reference VARCHAR(100) DEFAULT NULL,
  gateway_invoice_id VARCHAR(100) DEFAULT NULL,
  idempotency_key VARCHAR(64) DEFAULT NULL,
  device_mac VARCHAR(17) DEFAULT NULL,
  status ENUM('pending', 'paid', 'failed', 'verification_required', 'expired', 'refunded') NOT NULL DEFAULT 'pending',
  fulfillment_status ENUM('not_started', 'pending', 'active', 'failed') NOT NULL DEFAULT 'not_started',
  expires_at DATETIME DEFAULT NULL,
  last_verified_at DATETIME DEFAULT NULL,
  paid_at DATETIME DEFAULT NULL,
  refunded_at DATETIME DEFAULT NULL,
  refund_reason VARCHAR(255) DEFAULT NULL,
  refunded_by BIGINT UNSIGNED DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_payment_orders_reference (reference),
  UNIQUE KEY uq_payment_orders_gateway_reference (gateway, gateway_reference),
  UNIQUE KEY uq_payment_orders_gateway_invoice (gateway, gateway_invoice_id),
  KEY idx_payment_orders_reconcile (status, created_at),
  KEY idx_payment_orders_expiry (status, expires_at),
  KEY idx_payment_orders_idem (idempotency_key),
  KEY idx_payment_orders_paid (paid_at),
  CONSTRAINT fk_payment_orders_package
    FOREIGN KEY (package_id) REFERENCES packages (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscriptions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  payment_order_id BIGINT UNSIGNED NOT NULL,
  package_id BIGINT UNSIGNED NOT NULL,
  customer_email VARCHAR(254) NOT NULL,
  status ENUM('active', 'expired', 'cancelled') NOT NULL DEFAULT 'active',
  starts_at DATETIME NOT NULL,
  ends_at DATETIME NOT NULL,
  data_limit_bytes BIGINT DEFAULT NULL,
  data_used_bytes BIGINT NOT NULL DEFAULT 0,
  ended_reason VARCHAR(64) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_subscriptions_payment_order (payment_order_id),
  KEY idx_subscriptions_customer_active (customer_email, status, ends_at),
  CONSTRAINT fk_subscriptions_order
    FOREIGN KEY (payment_order_id) REFERENCES payment_orders (id),
  CONSTRAINT fk_subscriptions_package
    FOREIGN KEY (package_id) REFERENCES packages (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS devices (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  router_id VARCHAR(64) NOT NULL,
  identity_key VARCHAR(191) NOT NULL,
  mac_address CHAR(17) NOT NULL,
  subscriber_email VARCHAR(254) DEFAULT NULL,
  current_ip VARCHAR(45) DEFAULT NULL,
  connection_status ENUM('connected', 'disconnected') NOT NULL DEFAULT 'disconnected',
  access_state ENUM('allowed', 'block_pending', 'blocked', 'unblock_pending') NOT NULL DEFAULT 'allowed',
  block_reason VARCHAR(100) DEFAULT NULL,
  total_bytes BIGINT NOT NULL DEFAULT 0,
  last_seen_at DATETIME DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_devices_router_identity (router_id, identity_key),
  KEY idx_devices_status (connection_status, access_state),
  KEY idx_devices_subscriber (subscriber_email),
  CONSTRAINT chk_devices_total_bytes CHECK (total_bytes >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS device_sessions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  device_id BIGINT UNSIGNED NOT NULL,
  router_id VARCHAR(64) NOT NULL,
  session_key VARCHAR(128) NOT NULL,
  status ENUM('connected', 'disconnected') NOT NULL DEFAULT 'connected',
  input_bytes BIGINT NOT NULL DEFAULT 0,
  output_bytes BIGINT NOT NULL DEFAULT 0,
  sequence_no BIGINT NOT NULL DEFAULT 0,
  started_at DATETIME NOT NULL,
  last_report_at DATETIME NOT NULL,
  ended_at DATETIME DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_device_sessions_router_key (router_id, session_key),
  KEY idx_device_sessions_device_status (device_id, status),
  CONSTRAINT fk_device_sessions_device
    FOREIGN KEY (device_id) REFERENCES devices (id),
  CONSTRAINT chk_device_sessions_counters CHECK (input_bytes >= 0 AND output_bytes >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS device_usage (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  device_id BIGINT UNSIGNED NOT NULL,
  session_id BIGINT UNSIGNED NOT NULL,
  bytes_used BIGINT NOT NULL,
  observed_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_device_usage_window (device_id, observed_at),
  CONSTRAINT fk_device_usage_device
    FOREIGN KEY (device_id) REFERENCES devices (id),
  CONSTRAINT fk_device_usage_session
    FOREIGN KEY (session_id) REFERENCES device_sessions (id),
  CONSTRAINT chk_device_usage_bytes CHECK (bytes_used >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS router_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  router_id VARCHAR(64) NOT NULL,
  event_id VARCHAR(128) NOT NULL,
  received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_router_events_id (router_id, event_id),
  KEY idx_router_events_received (received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS router_actions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  router_id VARCHAR(64) NOT NULL,
  device_id BIGINT UNSIGNED NOT NULL,
  action ENUM('block', 'unblock', 'throttle') NOT NULL,
  payload TEXT DEFAULT NULL,
  status ENUM('pending', 'completed') NOT NULL DEFAULT 'pending',
  attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  completed_at DATETIME DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_router_actions_pending (router_id, status, id),
  CONSTRAINT fk_router_actions_device
    FOREIGN KEY (device_id) REFERENCES devices (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS voucher_batches (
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
  CONSTRAINT fk_voucher_batches_package
    FOREIGN KEY (package_id) REFERENCES packages (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vouchers (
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
  CONSTRAINT fk_vouchers_batch
    FOREIGN KEY (batch_id) REFERENCES voucher_batches (id),
  CONSTRAINT fk_vouchers_package
    FOREIGN KEY (package_id) REFERENCES packages (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payment_events (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email VARCHAR(254) NOT NULL DEFAULT '',
  ip_address VARCHAR(45) NOT NULL DEFAULT '',
  success TINYINT(1) NOT NULL DEFAULT 0,
  attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_login_attempts_email_time (email, attempted_at),
  KEY idx_login_attempts_ip_time (ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS email_queue (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
  rl_key VARCHAR(191) NOT NULL,
  hits INT UNSIGNED NOT NULL DEFAULT 0,
  window_started_at DATETIME NOT NULL,
  PRIMARY KEY (rl_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_audit (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  admin_id BIGINT UNSIGNED DEFAULT NULL,
  admin_email VARCHAR(254) NOT NULL DEFAULT '',
  action VARCHAR(64) NOT NULL,
  details VARCHAR(500) NOT NULL DEFAULT '',
  ip_address VARCHAR(45) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_admin_audit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO packages (name, description, price_kobo, duration_minutes, data_limit_mb, sort_order)
SELECT 'Quick Pass', 'A little uninterrupted time to get things done.', 35000, 60, 1024, 1
WHERE NOT EXISTS (SELECT 1 FROM packages WHERE name = 'Quick Pass');

INSERT INTO packages (name, description, price_kobo, duration_minutes, data_limit_mb, sort_order)
SELECT 'Day Pass', 'Reliable WiFi from morning through evening.', 80000, 1440, 5120, 2
WHERE NOT EXISTS (SELECT 1 FROM packages WHERE name = 'Day Pass');

INSERT INTO packages (name, description, price_kobo, duration_minutes, data_limit_mb, sort_order)
SELECT 'Monthly', 'The best value for your longer stay.', 500000, 43200, 30720, 3
WHERE NOT EXISTS (SELECT 1 FROM packages WHERE name = 'Monthly');
