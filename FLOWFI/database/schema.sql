CREATE DATABASE IF NOT EXISTS flowfi
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE flowfi;

CREATE TABLE IF NOT EXISTS businesses (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(100) NOT NULL,
  slug VARCHAR(64) NOT NULL,
  status ENUM('active', 'suspended') NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_businesses_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS branches (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  slug VARCHAR(64) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_branches_business_slug (business_id, slug),
  CONSTRAINT fk_branches_business
    FOREIGN KEY (business_id) REFERENCES businesses (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS locations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id BIGINT UNSIGNED NOT NULL,
  branch_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  address VARCHAR(255) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_locations_business_branch (business_id, branch_id),
  CONSTRAINT fk_locations_business
    FOREIGN KEY (business_id) REFERENCES businesses (id),
  CONSTRAINT fk_locations_branch
    FOREIGN KEY (branch_id) REFERENCES branches (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gateways (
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
  CONSTRAINT fk_gateways_business
    FOREIGN KEY (business_id) REFERENCES businesses (id),
  CONSTRAINT fk_gateways_branch
    FOREIGN KEY (branch_id) REFERENCES branches (id),
  CONSTRAINT fk_gateways_location
    FOREIGN KEY (location_id) REFERENCES locations (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS business_settings (
  business_id BIGINT UNSIGNED NOT NULL,
  setting_key VARCHAR(64) NOT NULL,
  setting_value TEXT NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (business_id, setting_key),
  CONSTRAINT fk_business_settings_business
    FOREIGN KEY (business_id) REFERENCES businesses (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS packages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id BIGINT UNSIGNED DEFAULT NULL,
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
  KEY idx_packages_active_order (is_active, sort_order),
  KEY idx_packages_business (business_id, is_active, sort_order),
  CONSTRAINT fk_packages_business
    FOREIGN KEY (business_id) REFERENCES businesses (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admins (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email VARCHAR(254) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  is_super TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_admins_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_businesses (
  admin_id BIGINT UNSIGNED NOT NULL,
  business_id BIGINT UNSIGNED NOT NULL,
  role ENUM('owner', 'manager', 'support') NOT NULL DEFAULT 'support',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (admin_id, business_id),
  KEY idx_admin_businesses_business (business_id, role),
  CONSTRAINT fk_admin_businesses_admin
    FOREIGN KEY (admin_id) REFERENCES admins (id) ON DELETE CASCADE,
  CONSTRAINT fk_admin_businesses_business
    FOREIGN KEY (business_id) REFERENCES businesses (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_settings (
  setting_key VARCHAR(64) NOT NULL,
  setting_value TEXT NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payment_orders (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id BIGINT UNSIGNED DEFAULT NULL,
  gateway_id BIGINT UNSIGNED DEFAULT NULL,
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
  KEY idx_payment_orders_business (business_id, created_at),
  KEY idx_payment_orders_business_status (business_id, status),
  CONSTRAINT fk_payment_orders_package
    FOREIGN KEY (package_id) REFERENCES packages (id),
  CONSTRAINT fk_payment_orders_business
    FOREIGN KEY (business_id) REFERENCES businesses (id),
  CONSTRAINT fk_payment_orders_gateway
    FOREIGN KEY (gateway_id) REFERENCES gateways (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscriptions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id BIGINT UNSIGNED DEFAULT NULL,
  gateway_id BIGINT UNSIGNED DEFAULT NULL,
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
  KEY idx_subscriptions_business (business_id, customer_email, status, ends_at),
  CONSTRAINT fk_subscriptions_order
    FOREIGN KEY (payment_order_id) REFERENCES payment_orders (id),
  CONSTRAINT fk_subscriptions_package
    FOREIGN KEY (package_id) REFERENCES packages (id),
  CONSTRAINT fk_subscriptions_business
    FOREIGN KEY (business_id) REFERENCES businesses (id),
  CONSTRAINT fk_subscriptions_gateway
    FOREIGN KEY (gateway_id) REFERENCES gateways (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS devices (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id BIGINT UNSIGNED DEFAULT NULL,
  gateway_id BIGINT UNSIGNED DEFAULT NULL,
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
  KEY idx_devices_business (business_id, gateway_id),
  KEY idx_devices_business_subscriber (business_id, subscriber_email),
  CONSTRAINT fk_devices_business
    FOREIGN KEY (business_id) REFERENCES businesses (id),
  CONSTRAINT fk_devices_gateway
    FOREIGN KEY (gateway_id) REFERENCES gateways (id),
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
  business_id BIGINT UNSIGNED DEFAULT NULL,
  gateway_id BIGINT UNSIGNED DEFAULT NULL,
  router_id VARCHAR(64) NOT NULL,
  event_id VARCHAR(128) NOT NULL,
  received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_router_events_id (router_id, event_id),
  KEY idx_router_events_received (received_at),
  KEY idx_router_events_business (business_id, received_at),
  CONSTRAINT fk_router_events_business
    FOREIGN KEY (business_id) REFERENCES businesses (id),
  CONSTRAINT fk_router_events_gateway
    FOREIGN KEY (gateway_id) REFERENCES gateways (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS router_actions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id BIGINT UNSIGNED DEFAULT NULL,
  gateway_id BIGINT UNSIGNED DEFAULT NULL,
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
  KEY idx_router_actions_business (business_id, status, id),
  CONSTRAINT fk_router_actions_device
    FOREIGN KEY (device_id) REFERENCES devices (id),
  CONSTRAINT fk_router_actions_business
    FOREIGN KEY (business_id) REFERENCES businesses (id),
  CONSTRAINT fk_router_actions_gateway
    FOREIGN KEY (gateway_id) REFERENCES gateways (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS voucher_batches (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id BIGINT UNSIGNED DEFAULT NULL,
  gateway_id BIGINT UNSIGNED DEFAULT NULL,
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
  KEY idx_voucher_batches_business (business_id, created_at),
  CONSTRAINT fk_voucher_batches_package
    FOREIGN KEY (package_id) REFERENCES packages (id),
  CONSTRAINT fk_voucher_batches_business
    FOREIGN KEY (business_id) REFERENCES businesses (id),
  CONSTRAINT fk_voucher_batches_gateway
    FOREIGN KEY (gateway_id) REFERENCES gateways (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vouchers (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id BIGINT UNSIGNED DEFAULT NULL,
  gateway_id BIGINT UNSIGNED DEFAULT NULL,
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
  KEY idx_vouchers_business (business_id, status),
  CONSTRAINT fk_vouchers_batch
    FOREIGN KEY (batch_id) REFERENCES voucher_batches (id),
  CONSTRAINT fk_vouchers_package
    FOREIGN KEY (package_id) REFERENCES packages (id),
  CONSTRAINT fk_vouchers_business
    FOREIGN KEY (business_id) REFERENCES businesses (id),
  CONSTRAINT fk_vouchers_gateway
    FOREIGN KEY (gateway_id) REFERENCES gateways (id)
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
  business_id BIGINT UNSIGNED DEFAULT NULL,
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
  KEY idx_email_queue_created (created_at),
  KEY idx_email_queue_business (business_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
  rl_key VARCHAR(191) NOT NULL,
  hits INT UNSIGNED NOT NULL DEFAULT 0,
  window_started_at DATETIME NOT NULL,
  PRIMARY KEY (rl_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_audit (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  business_id BIGINT UNSIGNED DEFAULT NULL,
  admin_id BIGINT UNSIGNED DEFAULT NULL,
  admin_email VARCHAR(254) NOT NULL DEFAULT '',
  action VARCHAR(64) NOT NULL,
  details VARCHAR(500) NOT NULL DEFAULT '',
  ip_address VARCHAR(45) DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_admin_audit_created (created_at),
  KEY idx_admin_audit_business (business_id, created_at),
  CONSTRAINT fk_admin_audit_business
    FOREIGN KEY (business_id) REFERENCES businesses (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO businesses (name, slug, status)
SELECT 'FlowFi', 'default', 'active'
WHERE NOT EXISTS (SELECT 1 FROM businesses WHERE slug = 'default');

INSERT INTO branches (business_id, name, slug)
SELECT id, 'Main branch', 'main' FROM businesses
WHERE slug = 'default'
  AND NOT EXISTS (SELECT 1 FROM branches WHERE business_id = (SELECT id FROM businesses WHERE slug = 'default') AND slug = 'main');

INSERT INTO locations (business_id, branch_id, name, address)
SELECT b.id, br.id, 'Main location', ''
FROM businesses b
JOIN branches br ON br.business_id = b.id AND br.slug = 'main'
WHERE b.slug = 'default'
  AND NOT EXISTS (SELECT 1 FROM locations l WHERE l.business_id = b.id);

INSERT INTO gateways (business_id, branch_id, location_id, name, router_id, vendor, is_active)
SELECT b.id, br.id, l.id, 'Main gateway', NULL, '', 1
FROM businesses b
JOIN branches br ON br.business_id = b.id AND br.slug = 'main'
LEFT JOIN locations l ON l.business_id = b.id AND l.branch_id = br.id
WHERE b.slug = 'default'
  AND NOT EXISTS (SELECT 1 FROM gateways g WHERE g.business_id = b.id);

INSERT INTO business_settings (business_id, setting_key, setting_value)
SELECT id, 'site_title', 'FlowFi' FROM businesses
WHERE slug = 'default'
  AND NOT EXISTS (SELECT 1 FROM business_settings bs WHERE bs.business_id = businesses.id AND bs.setting_key = 'site_title');

INSERT INTO packages (business_id, name, description, price_kobo, duration_minutes, data_limit_mb, sort_order)
SELECT (SELECT id FROM businesses WHERE slug = 'default' LIMIT 1), 'Quick Pass', 'A little uninterrupted time to get things done.', 35000, 60, 1024, 1
WHERE NOT EXISTS (SELECT 1 FROM packages WHERE name = 'Quick Pass' AND business_id = (SELECT id FROM businesses WHERE slug = 'default' LIMIT 1));

INSERT INTO packages (business_id, name, description, price_kobo, duration_minutes, data_limit_mb, sort_order)
SELECT (SELECT id FROM businesses WHERE slug = 'default' LIMIT 1), 'Day Pass', 'Reliable WiFi from morning through evening.', 80000, 1440, 5120, 2
WHERE NOT EXISTS (SELECT 1 FROM packages WHERE name = 'Day Pass' AND business_id = (SELECT id FROM businesses WHERE slug = 'default' LIMIT 1));

INSERT INTO packages (business_id, name, description, price_kobo, duration_minutes, data_limit_mb, sort_order)
SELECT (SELECT id FROM businesses WHERE slug = 'default' LIMIT 1), 'Monthly', 'The best value for your longer stay.', 500000, 43200, 30720, 3
WHERE NOT EXISTS (SELECT 1 FROM packages WHERE name = 'Monthly' AND business_id = (SELECT id FROM businesses WHERE slug = 'default' LIMIT 1));
