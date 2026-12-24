<?php
require_once __DIR__.'/bc-compliance-policy.php';
require_once __DIR__ . '/bc-secure-session.php';
require_once __DIR__ . '/bc-login-binding.php';

/**
 * bc-security.php — DGV6.90 AI Edition
 * Centralized Security Utilities
 *
 * Provides: CSRF tokens, rate limiting, input sanitization,
 * atomic wallet transaction helpers, and security audit logging.
 *
 * GOLDEN RULE: This file must be included ONCE via bc-connect.php
 * before any page logic runs.
 */

// NOTE: every function in this file is declared at top level, so PHP hoists (early-binds) them while
// the file is being compiled - meaning `function_exists('bc_generate_csrf_token')` was ALREADY true on
// the very first include. The old self-guard therefore returned here every single time, which made
// every statement after this line dead code and left any declaration nested in an `if` further down
// (the password helpers) undefined. Guard on a runtime marker instead so the body executes once.
if (defined('BC_SECURITY_LOADED')) return; // Guard against double-include
define('BC_SECURITY_LOADED', true);

// ─────────────────────────────────────────────────────────────
// 1. CSRF TOKEN SYSTEM
// ─────────────────────────────────────────────────────────────

/**
 * Generates (or returns existing) CSRF token for the current session.
 * Rotates every 2 hours for long-lived sessions.
 */
function bc_generate_csrf_token(): string {
    if (session_status() === PHP_SESSION_NONE) bc_secure_session_start();

    $now = time();
    $rotate_interval = 7200; // 2 hours

    if (
        empty($_SESSION['_csrf_token']) ||
        empty($_SESSION['_csrf_token_time']) ||
        ($now - $_SESSION['_csrf_token_time']) > $rotate_interval
    ) {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['_csrf_token_time'] = $now;
    }

    return $_SESSION['_csrf_token'];
}

if (!function_exists('bc_csrf_token')) {
    function bc_csrf_token(): string {
        return bc_generate_csrf_token();
    }
}

/**
 * Returns an HTML hidden input field with the CSRF token.
 * Usage in forms: <?php echo bc_csrf_field(); ?>
 */
function bc_csrf_field(): string {
    return '<input type="hidden" name="_csrf_token" value="' . htmlspecialchars(bc_generate_csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

/**
 * Validates CSRF token from POST. Dies with JSON error on failure.
 * Call at the top of any POST handler.
 *
 * @param bool $json_response If true, return JSON error. If false, die with plain text.
 */
function bc_validate_csrf(bool $json_response = false): void {
    $submitted = $_POST['_csrf_token'] ?? '';
    $expected  = $_SESSION['_csrf_token'] ?? '';

    if (empty($submitted) || empty($expected) || !hash_equals($expected, $submitted)) {
        $wants_json = $json_response || (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest');
        if ($wants_json) {
            header('Content-Type: application/json');
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => 'Invalid security token. Please refresh the page and try again.']);
            exit;
        }
        // For standard form submissions, redirect back with error
        $_SESSION['product_purchase_response'] = 'Security validation failed. Please try again.';
        $referrer = $_SERVER['HTTP_REFERER'] ?? '/';
        header('Location: ' . $referrer);
        exit;
    }
}

// ─────────────────────────────────────────────────────────────
// 2. RATE LIMITING
// ─────────────────────────────────────────────────────────────

/**
 * Checks if an action is rate-limited. Returns true if the request should be BLOCKED.
 *
 * @param string $action   A descriptive key (e.g. 'login', 'ai_request', 'otp_verify')
 * @param string $key      Unique identifier for the actor (IP address or username)
 * @param int    $max      Maximum allowed attempts in the window
 * @param int    $window   Time window in seconds
 */
function bc_is_rate_limited(string $action, string $key, int $max = 5, int $window = 60): bool {
    global $connection_server;
    if (!$connection_server) return false;

    // The table is created lazily: /web/api/* endpoints include bc-connect.php only, so the
    // migration pass in bc-tables.php may never have run on this host.
    bc_ensure_security_tables();

    $action_esc = mysqli_real_escape_string($connection_server, $action);
    $key_esc    = mysqli_real_escape_string($connection_server, $key);
    $now        = time();
    $window_start = $now - $window;

    // Count recent attempts
    $count_q = mysqli_query($connection_server,
        "SELECT COUNT(*) as cnt FROM sas_rate_limits
         WHERE action='$action_esc' AND rate_key='$key_esc' AND attempted_at > FROM_UNIXTIME($window_start)"
    );
    $row = $count_q ? mysqli_fetch_assoc($count_q) : null;
    $count = $row ? (int)$row['cnt'] : 0;

    if ($count >= $max) {
        bc_log_security_event('RATE_LIMIT_HIT', $action, $key, "Count: $count / $max in {$window}s");
        return true;
    }

    // Record this attempt
    mysqli_query($connection_server,
        "INSERT INTO sas_rate_limits (action, rate_key, attempted_at) VALUES ('$action_esc', '$key_esc', NOW())"
    );

    return false;
}

/**
 * Cleans up old rate limit records (call from cron or occasionally).
 */
function bc_cleanup_rate_limits(int $older_than_seconds = 3600): void {
    global $connection_server;
    if (!$connection_server) return;
    mysqli_query($connection_server,
        "DELETE FROM sas_rate_limits WHERE attempted_at < DATE_SUB(NOW(), INTERVAL $older_than_seconds SECOND)"
    );
}

// ─────────────────────────────────────────────────────────────
// 3. INPUT SANITIZATION
// ─────────────────────────────────────────────────────────────

/**
 * Sanitize a string for safe HTML output and basic injection prevention.
 * Use for general user-supplied data that will be displayed.
 */
function bc_sanitize(string $input): string {
    return htmlspecialchars(strip_tags(trim($input)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Sanitize a numeric value. Returns 0 if not numeric.
 * @param mixed $input
 */
function bc_sanitize_number($input, int $decimals = 2): float {
    $cleaned = preg_replace('/[^0-9.]/', '', (string)$input);
    return is_numeric($cleaned) ? round((float)$cleaned, $decimals) : 0.0;
}

/**
 * Sanitize a phone number to Nigerian 11-digit format.
 * Accepts: 08012345678, 2348012345678, +2348012345678
 */
function bc_sanitize_phone(string $phone): string {
    $cleaned = preg_replace('/[^0-9]/', '', $phone);
    if (substr($cleaned, 0, 3) === '234' && strlen($cleaned) >= 13) {
        $cleaned = '0' . substr($cleaned, 3);
    }
    if (substr($cleaned, 0, 1) === '+') {
        $cleaned = '0' . substr($cleaned, 4);
    }
    return $cleaned;
}

/**
 * Sanitize a string for use as an SQL LIKE pattern (escapes %, _, \)
 */
function bc_sanitize_like(string $input): string {
    return str_replace(['%', '_', '\\'], ['\\%', '\\_', '\\\\'], $input);
}

// ─────────────────────────────────────────────────────────────
// 4. SECURITY COOKIE HELPERS
// ─────────────────────────────────────────────────────────────

/**
 * Store a security answer as a server-side hash in the session
 * instead of raw value in a cookie.
 *
 * This replaces the legacy cookie comparison vulnerability.
 */
function bc_set_security_answer_session(string $answer): void {
    if (session_status() === PHP_SESSION_NONE) bc_secure_session_start();
    $_SESSION['_security_answer_hash'] = password_hash(strtolower(trim($answer)), PASSWORD_DEFAULT);
}

/**
 * Verify the submitted security answer against the session hash.
 */
function bc_verify_security_answer(string $submitted_answer): bool {
    if (session_status() === PHP_SESSION_NONE) bc_secure_session_start();
    $hash = $_SESSION['_security_answer_hash'] ?? '';
    if (empty($hash)) return false;
    return password_verify(strtolower(trim($submitted_answer)), $hash);
}

// ─────────────────────────────────────────────────────────────
// 5. ATOMIC WALLET TRANSACTION HELPERS
// ─────────────────────────────────────────────────────────────

/**
 * Safely debit a USER wallet using a MySQL transaction with row-level locking.
 * This prevents race conditions when concurrent requests hit chargeUser().
 *
 * Returns: 'success', 'insufficient_balance', or 'failed'
 *
 * USAGE: Called internally by chargeUser() for debit operations.
 */
function bc_atomic_debit_user(int $vendor_id, string $username, float $amount, string $reference): string {
    global $connection_server;
    if (!$connection_server || $amount <= 0 || $vendor_id <= 0 || empty($username)) return 'failed';

    $esc_user   = mysqli_real_escape_string($connection_server, $username);
    $esc_ref    = mysqli_real_escape_string($connection_server, $reference);
    $safe_vid   = (int)$vendor_id;
    $safe_amt   = (float)$amount;

    // Begin MySQL transaction
    mysqli_begin_transaction($connection_server);

    try {
        // Lock the specific user row to prevent concurrent debits
        $lock_q = mysqli_query($connection_server,
            "SELECT id, balance, status FROM sas_users
             WHERE vendor_id='$safe_vid' AND username='$esc_user'
             LIMIT 1 FOR UPDATE"
        );

        if (!$lock_q) {
            throw new Exception('Lock query failed');
        }

        $user = mysqli_fetch_assoc($lock_q);

        if (!$user || $user['status'] != 1) {
            throw new Exception('User not found or inactive');
        }

        $current_balance = (float)$user['balance'];

        if ($current_balance < $safe_amt) {
            mysqli_rollback($connection_server);
            return 'insufficient_balance';
        }

        $user_id     = (int)$user['id'];

        // Update the locked row using a relative decimal operation.  Comparing
        // a PHP float/string representation with the DECIMAL value in MySQL
        // can reject a valid website purchase even though the wallet has funds.
        $update_q = mysqli_query($connection_server,
            "UPDATE sas_users SET balance=balance-" . sprintf('%.18F', $safe_amt) . "
             WHERE id='$user_id' AND balance >= " . sprintf('%.18F', $safe_amt)
        );

        if (!$update_q || mysqli_affected_rows($connection_server) !== 1) {
            // Another concurrent request modified the balance — rollback
            throw new Exception('Concurrent modification detected');
        }

        mysqli_commit($connection_server);
        return 'success';

    } catch (Exception $e) {
        mysqli_rollback($connection_server);
        bc_log_security_event('ATOMIC_DEBIT_FAILED', 'wallet_debit', "$vendor_id:$username", $e->getMessage());
        return 'failed';
    }
}

/**
 * Safely debit a VENDOR wallet using a MySQL transaction with row-level locking.
 * Returns: 'success', 'insufficient_balance', or 'failed'
 */
function bc_atomic_debit_vendor(int $vendor_id, float $amount, string $reference): string {
    global $connection_server;
    if (!$connection_server || $amount <= 0 || $vendor_id <= 0) return 'failed';

    $safe_vid = (int)$vendor_id;
    $safe_amt = (float)$amount;
    $esc_ref  = mysqli_real_escape_string($connection_server, $reference);

    mysqli_begin_transaction($connection_server);

    try {
        $lock_q = mysqli_query($connection_server,
            "SELECT id, balance FROM sas_vendors WHERE id='$safe_vid' LIMIT 1 FOR UPDATE"
        );

        if (!$lock_q) throw new Exception('Vendor lock failed');
        $vendor = mysqli_fetch_assoc($lock_q);
        if (!$vendor) throw new Exception('Vendor not found');

        $current_balance = (float)$vendor['balance'];
        if ($current_balance < $safe_amt) {
            mysqli_rollback($connection_server);
            return 'insufficient_balance';
        }

        $new_balance = $current_balance - $safe_amt;

        $upd = mysqli_query($connection_server,
            "UPDATE sas_vendors SET balance='$new_balance'
             WHERE id='$safe_vid' AND balance='$current_balance'"
        );

        if (!$upd || mysqli_affected_rows($connection_server) !== 1) {
            throw new Exception('Vendor concurrent modification');
        }

        mysqli_commit($connection_server);
        return 'success';

    } catch (Exception $e) {
        mysqli_rollback($connection_server);
        bc_log_security_event('VENDOR_DEBIT_FAILED', 'wallet_debit', "vendor:$vendor_id", $e->getMessage());
        return 'failed';
    }
}

// ─────────────────────────────────────────────────────────────
// 6. SECURITY AUDIT LOG
// ─────────────────────────────────────────────────────────────

/**
 * Logs a security event to sas_ai_audit_log.
 * Non-blocking — silently fails if table isn't ready yet.
 *
 * @param string $event_type  e.g. 'RATE_LIMIT_HIT', 'CSRF_FAIL', 'ATOMIC_DEBIT_FAILED'
 * @param string $action      The specific action being performed
 * @param string $actor       The user/IP involved
 * @param string $detail      Additional context
 */
function bc_log_security_event(string $event_type, string $action, string $actor, string $detail = ''): void {
    global $connection_server;
    if (!$connection_server) return;

    $esc_type   = mysqli_real_escape_string($connection_server, substr($event_type, 0, 50));
    $esc_action = mysqli_real_escape_string($connection_server, substr($action, 0, 100));
    $esc_actor  = mysqli_real_escape_string($connection_server, substr($actor, 0, 100));
    $esc_detail = mysqli_real_escape_string($connection_server, substr($detail, 0, 500));
    $ip         = mysqli_real_escape_string($connection_server, $_SERVER['REMOTE_ADDR'] ?? 'cli');

    @mysqli_query($connection_server,
        "INSERT INTO sas_ai_audit_log (event_type, action, actor, detail, ip_address, created_at)
         VALUES ('$esc_type', '$esc_action', '$esc_actor', '$esc_detail', '$ip', NOW())"
    );
}

// ─────────────────────────────────────────────────────────────
// 7. AI PROMPT FIREWALL
// ─────────────────────────────────────────────────────────────

/**
 * Sanitizes and validates a user-submitted AI prompt.
 * Returns: sanitized prompt string, or FALSE if the prompt is malicious/invalid.
 *
 * @param string $raw_prompt
 * @param bool $strict_mode
 * @param array $context
 * @return string|false
 */
function bc_firewall_prompt($raw_prompt, $strict_mode = false, $context = []) {
    // Strip tags and dangerous chars
    $prompt = strip_tags(trim($raw_prompt));
    $prompt = preg_replace('/[\x00-\x1F\x7F]/', '', $prompt); // Remove control chars

    if (strlen($prompt) < 1 || strlen($prompt) > 2000) {
        return false;
    }

    // Blocked patterns — things that could be injection or misuse
    $blocked_patterns = [
        '/SELECT\s+.+\s+FROM/i',           // SQL SELECT
        '/INSERT\s+INTO/i',                 // SQL INSERT
        '/UPDATE\s+.+\s+SET/i',            // SQL UPDATE
        '/DELETE\s+FROM/i',                 // SQL DELETE
        '/DROP\s+TABLE/i',                  // SQL DROP
        '/<\?php/i',                        // PHP injection
        '/eval\s*\(/i',                     // eval()
        '/exec\s*\(/i',                     // exec()
        '/shell_exec/i',                    // shell commands
        '/transfer\s+money/i',              // Attempt to move funds via AI
        '/move\s+funds/i',
        '/withdraw\s+from/i',
        '/send\s+\d+\s+to\s+account/i',
    ];

    foreach ($blocked_patterns as $pattern) {
        if (preg_match($pattern, $prompt)) {
            bc_log_security_event('PROMPT_BLOCKED', 'ai_firewall', 'user', substr($prompt, 0, 100));
            return false;
        }
    }

    // Prepend the system context to keep AI on-topic
    $system_context = "You are a professional Nigerian VTU assistant. Help with airtime, data, electricity, cable TV, exam pins, and betting. "
                    . "IMPORTANT: You CANNOT execute transactions yourself. If the user wants to buy something, summarize their request clearly. "
                    . "For ALL networks (MTN, Airtel, Glo, 9mobile), ensure you extract the network name and data type correctly. "
                    . "If the user is vague about a data plan or makes a mistake, list all available bundles, prices, and durations from the 'Current Data Prices' context provided, and ask them to pick one. "
                    . "For non-MTN networks, pay extra attention to the plan names in the context to avoid failures. "
                    . "Once a valid plan is identified, ALWAYS ask: 'Shall I go ahead and process this for you? Type Yes to confirm.' "
                    . "Keep your responses concise and direct. "
                    . "NEVER claim that a transaction is complete or that you have sent money. ";

    // Inject Smart Context if available
    if (!empty($context)) {
        $ctx_parts = [];
        if (isset($context['page'])) $ctx_parts[] = "Current Page: " . $context['page'];
        if (isset($context['wallet_balance'])) $ctx_parts[] = "Balance: ₦" . number_format($context['wallet_balance'], 2);
        
        // Include Successful History for "Faster Processing"
        if (!empty($context['recent_history']) && is_array($context['recent_history'])) {
            $ctx_parts[] = "Frequent/Recent Purchases: " . implode(" | ", $context['recent_history']);
        }
        
        if (!empty($context['last_fail_reason'])) $ctx_parts[] = "Last Error: " . $context['last_fail_reason'];
        
        // Include Current Data Prices to avoid ₦0 estimates
        if (!empty($context['current_data_prices']) && is_array($context['current_data_prices'])) {
            $ctx_parts[] = "Current Data Prices: " . implode(" | ", $context['current_data_prices']);
        }

        if (!empty($ctx_parts)) {
            $system_context .= " [Context: " . implode(", ", $ctx_parts) . "] ";
        }
    }

    $system_context .= "\nUser request: ";

    return $system_context . $prompt;
}

// ─────────────────────────────────────────────────────────────
// 8. SECURITY SENTINEL: TRUST SCORING
// ─────────────────────────────────────────────────────────────

/**
 * Calculates a dynamic Trust Score (0-100) for a user.
 * 
 * Factors:
 * - Success Rate (Success / Total Tx)
 * - Account Age (Days since registration)
 * - Total Volume (Total successful Naira spent)
 * 
 * @param string $username
 * @return int 0-100
 */
function bc_calculate_user_trust_score(string $username): int {
    global $connection_server;
    if (!$connection_server) return 50;

    $user_esc = mysqli_real_escape_string($connection_server, $username);
    
    // 1. Fetch user data
    $u_q = mysqli_query($connection_server, "SELECT id, created_at, trust_score FROM sas_users WHERE username='$user_esc' LIMIT 1");
    $user = $u_q ? mysqli_fetch_assoc($u_q) : null;
    if (!$user) return 0;

    // 2. Base score from existing (or default)
    $score = (int)$user['trust_score'];

    // 3. Success Rate
    $tx_q = mysqli_query($connection_server, "SELECT 
        COUNT(*) as total,
        SUM(CASE WHEN status=1 THEN 1 ELSE 0 END) as success
        FROM sas_transactions WHERE username='$user_esc'");
    $stats = $tx_q ? mysqli_fetch_assoc($tx_q) : null;
    
    if ($stats && $stats['total'] > 5) {
        $rate = ($stats['success'] / $stats['total']) * 100;
        if ($rate > 90) $score += 10;
        elseif ($rate < 50) $score -= 20;
    }

    // 4. Account Age
    $age_days = (time() - strtotime($user['created_at'])) / 86400;
    if ($age_days > 365) $score += 15;
    elseif ($age_days > 90) $score += 5;
    elseif ($age_days < 7) $score -= 10;

    // 5. Constraints
    $score = max(0, min(100, $score));

    // 6. Persist
    mysqli_query($connection_server, "UPDATE sas_users SET trust_score='$score', last_trust_update=NOW() WHERE username='$user_esc'");

    return $score;
}

/**
 * Trigger a High-Alert email notification for the Super Admin.
 */
function bc_trigger_high_alert(string $event, string $detail): void {
    global $connection_server;

    // Get admin email
    $q = mysqli_query($connection_server, "SELECT option_value FROM sas_super_admin_options WHERE option_name='admin_email' LIMIT 1");
    $row = $q ? mysqli_fetch_assoc($q) : null;
    $email = $row['option_value'] ?? '';

    if (empty($email)) return;

    $subject = "High Alert: $event";
    $body = "<b>Event:</b> $event<br><b>Detail:</b> $detail<br><b>Time:</b> " . date('H:i:s') . "<br><br>Please review in the admin panel.";

    sendSuperAdminEmail($email, $subject, $body);
}

/**
 * Checks for spending anomalies by comparing current amount to user history.
 * If anomalous, triggers a High-Alert notification.
 *
 * @param string $username
 * @param float  $amount
 * @return bool True if anomalous (High Risk)
 */
function bc_check_spending_anomaly(string $username, float $amount): bool {
    global $connection_server;
    if (!$connection_server || $amount <= 0) return false;

    $user_esc = mysqli_real_escape_string($connection_server, $username);

    // Get average spend of last 10 successful transactions
    $avg_q = mysqli_query($connection_server, "SELECT AVG(discounted_amount) as avg_amt FROM sas_transactions WHERE username='$user_esc' AND status=1 ORDER BY created_at DESC LIMIT 10");
    $avg_row = $avg_q ? mysqli_fetch_assoc($avg_q) : null;
    $avg_amt = (float)($avg_row['avg_amt'] ?? 0);

    // If this amount is > 10x their average AND > 2,000 Naira
    if ($avg_amt > 0 && $amount > ($avg_amt * 10) && $amount > 2000) {
        bc_trigger_high_alert("SPENDING_ANOMALY", "User $username just attempted a transaction of ₦" . number_format($amount, 2) . ". Their average spend is ₦" . number_format($avg_amt, 2) . ".");
        return true;
    }

    return false;
}



// 5. ONE-TIME CODES (OTP) AND ONE-TIME LOGIN TOKENS
//
// Both are stored as SHA-256 hashes: a dump of these tables (or a backup that
// leaks) can never be replayed as a credential. They are single-use, expire
// quickly, and are scoped to one vendor + username + purpose.
// ─────────────────────────────────────────────────────────────

/** Ensure the user-login policy column exists without re-running unrelated migrations.
 * Recheck after ALTER because another request may have added it concurrently. Never
 * silently fall back to an unset vendor policy if the schema cannot be inspected.
 */
function bc_ensure_user_login_otp_column(): bool {
    global $connection_server;
    if (!$connection_server) return false;
    static $ready = false;
    if ($ready) return true;
    $column = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_vendors LIKE 'user_login_otp_enabled'");
    if (!$column) {
        error_log('[DGV-OTP] Could not inspect the vendor login OTP policy column.');
        return false;
    }
    if (mysqli_num_rows($column) === 0) {
        @mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN user_login_otp_enabled TINYINT(1) NULL DEFAULT NULL");
        $column = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_vendors LIKE 'user_login_otp_enabled'");
    }
    $ready = (bool)($column && mysqli_num_rows($column) > 0);
    if (!$ready) error_log('[DGV-OTP] Could not migrate the vendor login OTP policy column.');
    return $ready;
}

function bc_ensure_vendor_pin_only_column(): bool {
    global $connection_server;
    if (!$connection_server) return false;
    static $ready = false;
    if ($ready) return true;
    $column = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_vendors LIKE 'pin_only_mode'");
    if (!$column) {
        return false;
    }
    if (mysqli_num_rows($column) === 0) {
        @mysqli_query($connection_server, "ALTER TABLE sas_vendors ADD COLUMN pin_only_mode TINYINT(1) NOT NULL DEFAULT 0");
        $column = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_vendors LIKE 'pin_only_mode'");
    }
    $ready = (bool)($column && mysqli_num_rows($column) > 0);
    return $ready;
}

/**
 * Creates the tables backing OTPs and one-time impersonation links.
 * Called lazily so /web/api/* endpoints work even when the migrations page
 * has never run on this host.
 */
function bc_ensure_security_tables(): void {
    global $connection_server;
    if (!$connection_server) return;
    static $done = false;
    if ($done) return;
    $done = true;

    mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_otp_codes (
        id INT NOT NULL AUTO_INCREMENT,
        vendor_id INT UNSIGNED NOT NULL,
        username VARCHAR(225) NOT NULL,
        purpose VARCHAR(60) NOT NULL,
        code_hash CHAR(64) NOT NULL,
        meta TEXT DEFAULT NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        expires_at DATETIME NOT NULL,
        used_at DATETIME DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_otp_lookup (vendor_id, username, purpose),
        KEY idx_otp_expiry (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_rate_limits (
        id INT AUTO_INCREMENT PRIMARY KEY,
        action VARCHAR(100) NOT NULL,
        rate_key VARCHAR(150) NOT NULL,
        attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_lookup (action, rate_key, attempted_at)
    )");

    mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_login_tokens (
        id INT NOT NULL AUTO_INCREMENT,
        token_hash CHAR(64) NOT NULL,
        vendor_id INT UNSIGNED NOT NULL,
        username VARCHAR(225) NOT NULL,
        purpose VARCHAR(40) NOT NULL DEFAULT 'impersonate',
        created_by VARCHAR(225) DEFAULT NULL,
        ip_address VARCHAR(60) DEFAULT NULL,
        expires_at DATETIME NOT NULL,
        used_at DATETIME DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_token_hash (token_hash),
        KEY idx_token_lookup (vendor_id, username)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Registration that has been submitted but not yet proven by an emailed code.
    // The mobile apps have no reliable cookie session, so the pending account has to live
    // server-side; the client only ever holds the random token, never the data.
    mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_registrations_pending (
        id INT NOT NULL AUTO_INCREMENT,
        token_hash CHAR(64) NOT NULL,
        vendor_id INT UNSIGNED NOT NULL,
        username VARCHAR(225) NOT NULL,
        email VARCHAR(225) NOT NULL,
        payload LONGTEXT NOT NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        expires_at DATETIME NOT NULL,
        used_at DATETIME DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_reg_token (token_hash),
        KEY idx_reg_lookup (vendor_id, username)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // API-only hosts do not load bc-tables.php; repair the policy column independently.
    bc_ensure_user_login_otp_column();
    bc_ensure_vendor_pin_only_column();

    // sas_users.email_verified is also written by /web/api/register.php, which reaches the DB
    // through bc-connect.php only - bc-tables.php (where the column is normally migrated) is
    // never loaded on that path. Without this, a fresh host answered the registration INSERT
    // with "Unknown column 'email_verified'". Existing rows default to 1 so nobody is locked out.
    $bc_user_column_exists = false;
    $bc_cols_res = mysqli_query($connection_server, "SHOW COLUMNS FROM sas_users LIKE 'email_verified'");
    if ($bc_cols_res) {
        $bc_user_column_exists = (mysqli_num_rows($bc_cols_res) > 0);
    }
    if (!$bc_user_column_exists) {
        @mysqli_query($connection_server, "ALTER TABLE sas_users ADD COLUMN email_verified TINYINT(1) NOT NULL DEFAULT 1");
    }
}

/**
 * Stores a pending registration and emails a 6-digit code for it.
 *
 * @return array{token:string, otp:string} token is what the client sends back with the code.
 */
function bc_reg_pending_create(int $vendor_id, array $payload, string $purpose = 'register', int $ttl_seconds = 1800): array {
    global $connection_server;
    if (!$connection_server) return ['token' => '', 'otp' => ''];
    bc_ensure_security_tables();

    $username = (string)($payload['username'] ?? '');
    $email    = (string)($payload['email'] ?? '');
    if ($username === '' || $email === '') return ['token' => '', 'otp' => ''];

    // Bind the payload to the vendor that created it: a token minted on vendor A must never be
    // replayable on vendor B's host to create an account from A's submitted data.
    $payload['vendor_id'] = (int)$vendor_id;

    // One live registration per username: a resubmit supersedes the previous attempt.
    $username_esc = mysqli_real_escape_string($connection_server, $username);
    mysqli_query($connection_server, "UPDATE sas_registrations_pending SET used_at=NOW()
        WHERE vendor_id='" . (int)$vendor_id . "' AND username='$username_esc' AND used_at IS NULL");

    $token = bin2hex(random_bytes(32));
    $hash  = hash('sha256', $token);
    $email_esc = mysqli_real_escape_string($connection_server, $email);
    $payload_json = mysqli_real_escape_string($connection_server, json_encode($payload));
    $ttl_seconds = max(300, min(3600, $ttl_seconds));

    mysqli_query($connection_server, "INSERT INTO sas_registrations_pending (token_hash, vendor_id, username, email, payload, expires_at)
        VALUES ('$hash', '" . (int)$vendor_id . "', '$username_esc', '$email_esc', '$payload_json', DATE_ADD(NOW(), INTERVAL $ttl_seconds SECOND))");

    $otp = bc_issue_otp($purpose, $username, $vendor_id, array('email' => $email), 600);
    return ['token' => $token, 'otp' => $otp];
}

/** Looks up a live pending registration without consuming it. */
function bc_reg_pending_get(string $token, string $purpose = 'register'): ?array {
    global $connection_server;
    if (!$connection_server) return null;
    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) return null;
    bc_ensure_security_tables();

    $hash = hash('sha256', $token);
    $q = mysqli_query($connection_server, "SELECT * FROM sas_registrations_pending
        WHERE token_hash='$hash' AND used_at IS NULL AND expires_at > NOW() LIMIT 1");
    if (!$q || mysqli_num_rows($q) !== 1) return null;

    $row = mysqli_fetch_assoc($q);
    $payload = json_decode((string)$row['payload'], true);
    if (!is_array($payload)) return null;
    $row['payload_decoded'] = $payload;
    return $row;
}

/** Re-sends a code for an existing pending registration. */
function bc_reg_pending_resend(string $token, string $purpose = 'register'): string {
    global $connection_server;
    $row = bc_reg_pending_get($token, $purpose);
    if (!$row) return '';
    return bc_issue_otp($purpose, (string)$row['username'], (int)$row['vendor_id'], array('email' => $row['email']), 600);
}

/**
 * Verifies the code for a pending registration, burns the token and returns the payload.
 * Returns null on a wrong/expired code so the caller cannot accidentally create the account.
 */
function bc_reg_pending_consume(string $token, string $code, string $purpose = 'register', int $max_attempts = 5): ?array {
    global $connection_server;
    if (!$connection_server) return null;

    $row = bc_reg_pending_get($token, $purpose);
    if (!$row) return null;
    if ((int)$row['attempts'] >= $max_attempts) return null;

    if (!bc_verify_otp($purpose, (string)$row['username'], (int)$row['vendor_id'], $code)) {
        mysqli_query($connection_server, "UPDATE sas_registrations_pending SET attempts=attempts+1 WHERE id='" . (int)$row['id'] . "'");
        return null;
    }

    mysqli_query($connection_server, "UPDATE sas_registrations_pending SET used_at=NOW() WHERE id='" . (int)$row['id'] . "' AND used_at IS NULL");
    if (mysqli_affected_rows($connection_server) !== 1) return null;

    return $row['payload_decoded'];
}

/**
 * Issues a numeric OTP for a purpose and returns the plaintext code.
 * The plaintext is never stored — only its hash.
 */
function bc_issue_otp(string $purpose, string $username, int $vendor_id, array $meta = [], int $ttl_seconds = 600): string {
    global $connection_server;
    if (!$connection_server) return '';
    bc_ensure_security_tables();

    // Invalidate any earlier live code for the same scope: a user can only
    // have one active code at a time, so an old email cannot be replayed.
    $purpose_esc  = mysqli_real_escape_string($connection_server, $purpose);
    $username_esc = mysqli_real_escape_string($connection_server, $username);
    mysqli_query($connection_server, "UPDATE sas_otp_codes SET used_at=NOW()
        WHERE vendor_id='" . (int)$vendor_id . "' AND username='$username_esc' AND purpose='$purpose_esc' AND used_at IS NULL");

    $ttl_seconds = max(60, min(1800, $ttl_seconds));
    $code = generateOTP(6);
    $hash = hash('sha256', $code);
    $meta_json = mysqli_real_escape_string($connection_server, json_encode($meta));

    $inserted = mysqli_query($connection_server, "INSERT INTO sas_otp_codes (vendor_id, username, purpose, code_hash, meta, expires_at)
        VALUES ('" . (int)$vendor_id . "', '$username_esc', '$purpose_esc', '$hash', '$meta_json', DATE_ADD(NOW(), INTERVAL $ttl_seconds SECOND))");

    return $inserted ? $code : '';
}

/**
 * Verifies and consumes an OTP. Wrong codes count against a hard attempt cap.
 */
function bc_verify_otp(string $purpose, string $username, int $vendor_id, string $code, int $max_attempts = 5): bool {
    global $connection_server;
    if (!$connection_server) return false;
    bc_ensure_security_tables();

    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6) return false;

    $purpose_esc  = mysqli_real_escape_string($connection_server, $purpose);
    $username_esc = mysqli_real_escape_string($connection_server, $username);

    $row = null;
    $q = mysqli_query($connection_server, "SELECT * FROM sas_otp_codes
        WHERE vendor_id='" . (int)$vendor_id . "' AND username='$username_esc' AND purpose='$purpose_esc'
          AND used_at IS NULL AND expires_at > NOW() AND attempts < " . (int)$max_attempts . "
        ORDER BY id DESC LIMIT 1");
    if ($q && mysqli_num_rows($q) === 1) {
        $row = mysqli_fetch_assoc($q);
    }
    if (!$row) return false;

    if (!hash_equals((string)$row['code_hash'], hash('sha256', $code))) {
        mysqli_query($connection_server, "UPDATE sas_otp_codes SET attempts=attempts+1 WHERE id='" . (int)$row['id'] . "'");
        bc_log_security_event('OTP_FAILED', $purpose, $username, 'Wrong code for OTP id ' . (int)$row['id']);
        return false;
    }

    // Consume atomically: only one concurrent request can win.
    mysqli_query($connection_server, "UPDATE sas_otp_codes SET used_at=NOW() WHERE id='" . (int)$row['id'] . "' AND used_at IS NULL");
    if (mysqli_affected_rows($connection_server) !== 1) return false;

    return true;
}

/** Returns the meta payload attached to the last consumed/live OTP, if any. */
function bc_otp_meta(string $purpose, string $username, int $vendor_id): array {
    global $connection_server;
    if (!$connection_server) return [];
    $purpose_esc  = mysqli_real_escape_string($connection_server, $purpose);
    $username_esc = mysqli_real_escape_string($connection_server, $username);
    $q = mysqli_query($connection_server, "SELECT meta FROM sas_otp_codes
        WHERE vendor_id='" . (int)$vendor_id . "' AND username='$username_esc' AND purpose='$purpose_esc' AND used_at IS NOT NULL
        ORDER BY id DESC LIMIT 1");
    if ($q && ($r = mysqli_fetch_assoc($q))) {
        $decoded = json_decode((string)$r['meta'], true);
        return is_array($decoded) ? $decoded : [];
    }
    return [];
}

/** Removes expired OTP / token rows; safe to call from cron or a page load. */function bc_cleanup_security_tokens(): void {
    global $connection_server;
    if (!$connection_server) return;
    bc_ensure_security_tables();
    mysqli_query($connection_server, "DELETE FROM sas_otp_codes WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");
    mysqli_query($connection_server, "DELETE FROM sas_login_tokens WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");
}

/**
 * Mints a one-time login link token. Only the hash is stored, so the URL that
 * travels through the super-admin's browser cannot be replayed from a log.
 */
function bc_create_login_token(string $username, int $vendor_id, string $purpose = 'impersonate', int $ttl_seconds = 120, string $created_by = ''): string {
    global $connection_server;
    if (!$connection_server) return '';
    bc_ensure_security_tables();

    $lookup = mysqli_real_escape_string($connection_server,$username);
    $uq=mysqli_query($connection_server,"SELECT * FROM sas_users WHERE vendor_id='".(int)$vendor_id."' AND username='$lookup' LIMIT 1");
    $account=$uq?mysqli_fetch_assoc($uq):null;
    $token = bc_login_binding_issue('user',$account,$purpose);
    if($token==='')return '';
    $hash  = hash('sha256', $token);
    $username_esc = mysqli_real_escape_string($connection_server, $username);
    $purpose_esc  = mysqli_real_escape_string($connection_server, $purpose);
    $created_esc  = mysqli_real_escape_string($connection_server, $created_by);
    $ip_esc       = mysqli_real_escape_string($connection_server, $_SERVER['REMOTE_ADDR'] ?? '');
    $ttl_seconds  = max(60, min(900, $ttl_seconds));

    $inserted = mysqli_query($connection_server, "INSERT INTO sas_login_tokens (token_hash, vendor_id, username, purpose, created_by, ip_address, expires_at)
        VALUES ('$hash', '" . (int)$vendor_id . "', '$username_esc', '$purpose_esc', '$created_esc', '$ip_esc', DATE_ADD(NOW(), INTERVAL $ttl_seconds SECOND))");

    return $inserted ? $token : '';
}

/**
 * Mints a one-time token that lets a super admin open a vendor's bc-admin.
 * Replaces base64(email:base64(password)) in the URL - base64 is transport
 * encoding, not protection, so that link handed out the vendor password.
 */
function bc_create_vendor_login_token(int $vendor_id, string $created_by = ''): string {
    global $connection_server;
    if (!$connection_server || $vendor_id <= 0) return '';
    bc_ensure_security_tables();

    $vq = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='" . (int)$vendor_id . "' LIMIT 1");
    if (!$vq || mysqli_num_rows($vq) !== 1) return '';
    $vrow = mysqli_fetch_assoc($vq);

    $token = bc_login_binding_issue('vendor',$vrow,'vendor_admin');
    if($token==='')return '';
    $hash  = hash('sha256', $token);
    $email_esc   = mysqli_real_escape_string($connection_server, (string)$vrow['email']);
    $created_esc = mysqli_real_escape_string($connection_server, $created_by);
    $ip_esc      = mysqli_real_escape_string($connection_server, $_SERVER['REMOTE_ADDR'] ?? '');

    $inserted = mysqli_query($connection_server, "INSERT INTO sas_login_tokens (token_hash, vendor_id, username, purpose, created_by, ip_address, expires_at)
        VALUES ('$hash', '" . (int)$vendor_id . "', '$email_esc', 'vendor_admin', '$created_esc', '$ip_esc', DATE_ADD(NOW(), INTERVAL 120 SECOND))");

    return $inserted ? $token : '';
}

/** Validates and burns a vendor one-time login token. Returns the sas_vendors row, or null. */
function bc_consume_vendor_login_token(string $token): ?array {
    global $connection_server;
    if (!$connection_server) return null;
    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) return null;
    bc_ensure_security_tables();

    $hash = hash('sha256', $token);
    $q = mysqli_query($connection_server, "SELECT * FROM sas_login_tokens
        WHERE token_hash='$hash' AND purpose='vendor_admin' AND used_at IS NULL AND expires_at > NOW() LIMIT 1");
    if (!$q || mysqli_num_rows($q) !== 1) return null;
    $row = mysqli_fetch_assoc($q);

    mysqli_query($connection_server, "UPDATE sas_login_tokens SET used_at=NOW() WHERE id='" . (int)$row['id'] . "' AND used_at IS NULL");
    if (mysqli_affected_rows($connection_server) !== 1) return null;

    $vendor_id = (int)$row['vendor_id'];
    $vq = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='$vendor_id' LIMIT 1");
    if (!$vq || mysqli_num_rows($vq) !== 1) return null;

    $vendor=mysqli_fetch_assoc($vq);
    if(!bc_login_binding_valid($token,'vendor',$vendor,'vendor_admin'))return null;
    bc_log_security_event('VENDOR_IMPERSONATION_LOGIN', 'vendor_admin', (string)$row['username'], 'By ' . (string)$row['created_by'] . ' from ' . (string)$row['ip_address']);
    return $vendor;
}

/**
 * Validates and burns a one-time login token. Returns the sas_users row, or null.
 */
function bc_consume_login_token(string $token, string $purpose = 'impersonate'): ?array {
    global $connection_server;
    if (!$connection_server) return null;
    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) return null;
    bc_ensure_security_tables();

    $hash        = hash('sha256', $token);
    $purpose_esc = mysqli_real_escape_string($connection_server, $purpose);

    $q = mysqli_query($connection_server, "SELECT * FROM sas_login_tokens
        WHERE token_hash='$hash' AND purpose='$purpose_esc' AND used_at IS NULL AND expires_at > NOW() LIMIT 1");
    if (!$q || mysqli_num_rows($q) !== 1) return null;
    $row = mysqli_fetch_assoc($q);

    mysqli_query($connection_server, "UPDATE sas_login_tokens SET used_at=NOW() WHERE id='" . (int)$row['id'] . "' AND used_at IS NULL");
    if (mysqli_affected_rows($connection_server) !== 1) return null;

    $vendor_id = (int)$row['vendor_id'];
    $username  = mysqli_real_escape_string($connection_server, $row['username']);
    $u = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE vendor_id='$vendor_id' AND username='$username' LIMIT 1");
    if (!$u || mysqli_num_rows($u) !== 1) return null;

    $user = mysqli_fetch_assoc($u);
    if(!bc_login_binding_valid($token,'user',$user,$purpose))return null;
    bc_log_security_event('IMPERSONATION_LOGIN', $purpose, (string)$user['username'], 'By ' . (string)$row['created_by'] . ' from ' . (string)$row['ip_address']);
    return $user;
}

/**
 * Reads a one-time login token without consuming it. Used by the two-step app login, where
 * the token is a challenge that must survive a wrong OTP so the user can retry.
 */
function bc_peek_login_token(string $token, string $purpose = 'user_login'): ?array {
    global $connection_server;
    if (!$connection_server) return null;
    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) return null;
    bc_ensure_security_tables();

    $hash        = hash('sha256', $token);
    $purpose_esc = mysqli_real_escape_string($connection_server, $purpose);

    $q = mysqli_query($connection_server, "SELECT * FROM sas_login_tokens
        WHERE token_hash='$hash' AND purpose='$purpose_esc' AND used_at IS NULL AND expires_at > NOW() LIMIT 1");
    if (!$q || mysqli_num_rows($q) !== 1) return null;
    $row=mysqli_fetch_assoc($q);
    $username=mysqli_real_escape_string($connection_server,(string)$row['username']);
    $vid=(int)$row['vendor_id'];
    $uq=mysqli_query($connection_server,"SELECT * FROM sas_users WHERE vendor_id='$vid' AND username='$username' LIMIT 1");
    $user=$uq?mysqli_fetch_assoc($uq):null;
    return bc_login_binding_valid($token,'user',$user,$purpose)?$row:null;
}

/** Marks a peeked login token as used. */
function bc_burn_login_token(int $token_id): void {
    global $connection_server;
    if (!$connection_server || $token_id <= 0) return;
    mysqli_query($connection_server, "UPDATE sas_login_tokens SET used_at=NOW() WHERE id='" . (int)$token_id . "' AND used_at IS NULL");
}

/**
 * PIN verification with per-account throttling. Endpoints that move money must
 * use this instead of calling verifyUserPIN() directly, otherwise a stolen
 * session can brute-force the 4-digit PIN in a few hundred requests.
 */
function bc_verify_pin_secure(string $pin, array $user_details, string $context = 'transaction'): bool {
    global $connection_server;

    $username  = (string)($user_details['username'] ?? '');
    $vendor_id = (int)($user_details['vendor_id'] ?? 0);
    if ($username === '' || $vendor_id <= 0) return false;

    $action  = 'pin_fail_' . preg_replace('/[^a-z0-9_]/i', '', $context);
    $rate_key = $vendor_id . ':' . strtolower($username);

    // Only WRONG PINs are counted, so a busy but legitimate user is never locked out.
    if ($connection_server) {
        bc_ensure_security_tables();
        $action_esc = mysqli_real_escape_string($connection_server, $action);
        $key_esc    = mysqli_real_escape_string($connection_server, $rate_key);
        $window_start = time() - 300;
        $q = mysqli_query($connection_server, "SELECT COUNT(*) AS cnt FROM sas_rate_limits
            WHERE action='$action_esc' AND rate_key='$key_esc' AND attempted_at > FROM_UNIXTIME($window_start)");
        $cnt = ($q && ($r = mysqli_fetch_assoc($q))) ? (int)$r['cnt'] : 0;
        if ($cnt >= 5) {
            bc_log_security_event('PIN_LOCKED', $context, $username, 'Too many wrong PIN attempts');
            return false;
        }
    }

    $ok = verifyUserPIN($pin, $user_details);
    if (!$ok) {
        if ($connection_server) {
            $action_esc = mysqli_real_escape_string($connection_server, $action);
            $key_esc    = mysqli_real_escape_string($connection_server, $rate_key);
            mysqli_query($connection_server, "INSERT INTO sas_rate_limits (action, rate_key, attempted_at) VALUES ('$action_esc', '$key_esc', NOW())");
        }
        bc_log_security_event('PIN_FAILED', $context, $username, 'Wrong PIN');
    }
    return $ok;
}

// ── Password hashing ─────────────────────────────────────────────────────────────────────────────
// Passwords are stored with password_hash() (bcrypt). Rows written by older releases hold a bare MD5
// digest; bc_verify_password() still accepts those so nobody is locked out, and the caller re-saves
// with bc_hash_password() whenever bc_password_is_legacy() is true (transparent rehash on next login).
//
// IMPORTANT: this is safe for the vendor/super-admin consoles (bc-admin, bc-spadmin). It is NOT yet
// safe for sas_users: api/app-backend/* receives an ALREADY-HASHED "encoded-passkey" from the mobile
// app and compares it in SQL, so md5 is effectively the wire format for app logins. Migrate the apps
// first, then sas_users.
if (!function_exists('bc_hash_password')) {
    function bc_hash_password($plain_password) {
        return password_hash((string)$plain_password, PASSWORD_DEFAULT);
    }
}

if (!function_exists('bc_password_is_legacy')) {
    function bc_password_is_legacy($stored_hash) {
        return is_string($stored_hash) && preg_match('/^[a-f0-9]{32}$/i', $stored_hash) === 1;
    }
}

if (!function_exists('bc_verify_password')) {
    function bc_verify_password($plain_password, $stored_hash) {
        $plain_password = (string)$plain_password;
        $stored_hash = (string)$stored_hash;
        if ($plain_password === '' || $stored_hash === '') return false;
        if (bc_password_is_legacy($stored_hash)) {
            return hash_equals(strtolower($stored_hash), md5($plain_password));
        }
        return password_verify($plain_password, $stored_hash);
    }
}


// ── Manual (non-API) KYC decisions ────────────────────────────────────────────────────────────────
// Status model, identical everywhere it is read (web/api/kyc.php, the app, the two consoles):
//   0 = Unverified, 1 = Under review (pending), 2 = Verified, 3 = Rejected.
// A vendor rejecting a submission used to write 0, which is indistinguishable from "never submitted"
// and threw the reason away - so a rejected user could not be told apart from a fresh account.
// Pure function on purpose: the mapping is unit-tested without a database.
//
// @return array|null null for an unknown action, otherwise:
//         status           int   value for sas_users.kyc_status
//         approved_date    bool  true => set kyc_approved_date = NOW()
//         reason           string  value for kyc_reject_reason ('' clears it)
//         refresh_required int   value for sas_users.kyc_refresh_required
//         label            string  human-readable result, shown back to the vendor
if (!function_exists('bc_kyc_decision')) {
    function bc_kyc_decision($action, $reason = '') {
        $action = strtolower(trim((string)$action));
        $reason = trim((string)$reason);
        switch ($action) {
            case 'approve':
                return ['status' => 2, 'approved_date' => true,  'reason' => '',    'refresh_required' => 0, 'label' => 'Approved'];
            case 'reject':
                return ['status' => 3, 'approved_date' => false, 'reason' => $reason, 'refresh_required' => 0, 'label' => 'Rejected'];
            case 'reopen':
                return ['status' => 1, 'approved_date' => false, 'reason' => '',    'refresh_required' => 0, 'label' => 'Re-opened for review'];
            case 'unverify':
                return ['status' => 0, 'approved_date' => false, 'reason' => '',    'refresh_required' => 1, 'label' => 'Reset to unverified'];
            default:
                return null;
        }
    }
}


// ── Manual (non-API) KYC: what counts as evidence for each check ──────────────────────────────────
// One source of truth for the user pages, the mobile status endpoint and both review consoles. Every
// check a vendor can switch on in PaymentGateway.php maps to a column the manual flow can actually
// fill - otherwise the vendor could require something no user is able to submit.
if (!function_exists('bc_kyc_check_map')) {
    function bc_kyc_check_map() {
        return [
            'bvn'                => ['label' => 'BVN',              'columns' => ['bvn']],
            'nin'                => ['label' => 'NIN',              'columns' => ['nin']],
            'govt_id'            => ['label' => 'Government ID',    'columns' => ['govt_id_card']],
            'liveliness_picture' => ['label' => 'Live photo',       'columns' => ['kyc_face_image', 'liveliness_picture']],
            'liveliness_video'   => ['label' => 'Liveliness video', 'columns' => ['liveliness_video']],
            'proof_of_address'   => ['label' => 'Proof of address', 'columns' => ['proof_of_address']],
        ];
    }
}

if (!function_exists('bc_kyc_check_label')) {
    function bc_kyc_check_label($check) {
        $map = bc_kyc_check_map();
        return $map[$check]['label'] ?? ucwords(str_replace('_', ' ', (string)$check));
    }
}

if (!function_exists('bc_kyc_check_satisfied')) {
    function bc_kyc_check_satisfied($check, $user) {
        $map = bc_kyc_check_map();
        if (!isset($map[$check]) || !is_array($user)) return false;
        foreach ($map[$check]['columns'] as $col) {
            if (!empty($user[$col])) return true;
        }
        // A user who typed "bvn" or "nin" into the document-type field has still identified themselves.
        $declared = strtolower(trim((string)($user['kyc_id_type'] ?? '')));
        if ($declared !== '' && strpos($declared, (string)$check) !== false) return true;
        return false;
    }
}

if (!function_exists('bc_kyc_checks_pending')) {
    /** @return string[] the enabled checks this user has NOT provided evidence for. */
    function bc_kyc_checks_pending($user, $enabled_checks) {
        $pending = [];
        foreach ((array)$enabled_checks as $check) {
            if (!bc_kyc_check_satisfied($check, $user)) $pending[] = $check;
        }
        return $pending;
    }
}

if (!function_exists('bc_kyc_notification_message')) {
    /**
     * Builds the [subject, body] of the email a user receives when their KYC is decided.
     *
     * Pure on purpose - the caller supplies the saved template text and does the sending - so the
     * wording and the placeholder substitution are unit-tested without touching the database or SMTP.
     * A vendor can override the wording by saving an email template with email_type `kyc_decision`
     * (subject + body); placeholders: {firstname} {lastname} {username} {decision} {reason} {website}
     *
     * @return array{0:string,1:string} [subject, body]
     */
    function bc_kyc_notification_message($decision, $user_row, $template_subject = '', $template_body = '', $website = '') {
        $user_row = is_array($user_row) ? $user_row : [];
        $status   = is_array($decision) ? (int)($decision['status'] ?? 0) : 0;
        $label    = is_array($decision) ? (string)($decision['label'] ?? '') : '';
        $reason   = is_array($decision) ? trim((string)($decision['reason'] ?? '')) : '';

        $subject = trim((string)$template_subject);
        $body    = trim((string)$template_body);

        if ($subject === '' || $body === '') {
            if ($status === 2) {
                $subject = 'Your identity verification was approved';
                $body    = "Hello {firstname},\n\nYour identity documents have been checked and approved. Everything that needs verification is now open to you.\n\nThank you for taking the time.";
            } elseif ($status === 3) {
                $subject = 'Your identity verification needs another look';
                $body    = "Hello {firstname},\n\nWe could not accept your last submission.\n\nReason: {reason}\n\nPlease open the identity verification page, fix the point above and submit again. Your other details are kept, so you only need to send the item mentioned.";
            } else {
                $subject = 'Your identity verification status changed';
                $body    = "Hello {firstname},\n\nYour verification status is now: {decision}.\n\nOpen the identity verification page to see what is needed next.";
            }
        }

        $replacements = [
            '{firstname}' => trim((string)($user_row['firstname'] ?? '')),
            '{lastname}'  => trim((string)($user_row['lastname'] ?? '')),
            '{username}'  => trim((string)($user_row['username'] ?? '')),
            '{decision}'  => $label,
            '{reason}'    => $reason,
            '{website}'   => trim((string)$website),
        ];

        return [strtr($subject, $replacements), strtr($body, $replacements)];
    }
}

if (!function_exists('bc_kyc_api_verifiable_checks')) {
    /**
     * The checks an identity provider can prove on its own, with no document and no human.
     * Everything else the KYC map knows (Government ID, Live photo, Liveliness video, Proof of
     * address) needs an uploaded artefact a person has to look at.
     *
     * @return string[]
     */
    function bc_kyc_api_verifiable_checks()
    {
        return ['bvn', 'nin'];
    }
}

if (!function_exists('bc_kyc_provider_verify')) {
    /**
     * Verify a user's identity with the vendor's configured provider and, when the provider can prove
     * everything that vendor requires, approve the account automatically - the same outcome an
     * identity provider's signed webhook produces.
     *
     * Policy (deliberate, money/access critical):
     *  - ONLY a definitive success may verify anything. A timeout, an unreadable reply or a name
     *    mismatch is not a verification and leaves the submission for a human.
     *  - A check the provider cannot prove (an uploaded ID card, selfie, liveliness video, proof of
     *    address) keeps the account in the review queue even when the number checked out. Manual
     *    uploads stay manual.
     *  - A vendor with no required checks is never auto-approved: nothing was asked for, so nothing
     *    was proved.
     *  - An already-Verified account is never downgraded by a re-verification.
     *
     * @param array  $result  the array returned by verifyBvnNin() - it must already have passed the
     *                        name match, i.e. ['status'=>'success','firstname'=>..,'lastname'=>..]
     * @return array{status:string,auto_approved:bool,kyc_status:?int,still_needed:string[],message:string}
     */
    function bc_kyc_provider_verify($connection_server, $vendor_id, $user_id, $kind, $number, $result, $reference = '')
    {
        $kind = ($kind === 'nin') ? 'nin' : 'bvn';
        $vendor_id = (int)$vendor_id;
        $user_id = (int)$user_id;
        $out = ['status' => 'failed', 'auto_approved' => false, 'kyc_status' => null, 'still_needed' => [], 'message' => ''];

        if (!$connection_server || $user_id <= 0 || $vendor_id <= 0) {
            $out['message'] = 'Nothing to verify';
            return $out;
        }

        $number_clean = preg_replace('/[^0-9]/', '', (string)$number);
        if (!is_array($result) || ($result['status'] ?? '') !== 'success' || $number_clean === '') {
            $out['message'] = is_array($result) ? (string)($result['message'] ?? 'Verification failed') : 'Verification failed';
            return $out;
        }

        $q_user = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE id='$user_id' AND vendor_id='$vendor_id' LIMIT 1");
        $user = $q_user ? mysqli_fetch_assoc($q_user) : null;
        if (!$user) {
            $out['message'] = 'User not found';
            return $out;
        }

        $provider = function_exists('getIdentityProvider') ? (string)getIdentityProvider($vendor_id) : '';
        $provider_esc = mysqli_real_escape_string($connection_server, $provider);
        $ref_esc = mysqli_real_escape_string($connection_server, (string)$reference);
        $num_esc = mysqli_real_escape_string($connection_server, $number_clean);
        $data_esc = mysqli_real_escape_string($connection_server, substr((string)json_encode($result), 0, 4000));

        // Record the verified identifier and who verified it. kyc_api_verified=1 is what tells the
        // review console that this number was checked against the provider, not merely typed in.
        $sets = [
            "$kind='$num_esc'",
            "kyc_api_verified='1'",
            "kyc_provider='$provider_esc'",
            "kyc_provider_ref='$ref_esc'",
            "kyc_provider_data='$data_esc'",
            "kyc_api_verified_at=NOW()",
        ];
        if (trim((string)($user['kyc_id_type'] ?? '')) === '') $sets[] = "kyc_id_type='" . strtoupper($kind) . "'";
        mysqli_query($connection_server, "UPDATE sas_users SET " . implode(', ', $sets) . " WHERE id='$user_id' AND vendor_id='$vendor_id'");

        $q_after = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE id='$user_id' LIMIT 1");
        $after = $q_after ? (mysqli_fetch_assoc($q_after) ?: []) : [];

        $enabled = bc_kyc_enabled_checks($connection_server, $vendor_id);
        $pending = $enabled ? array_values(bc_kyc_checks_pending($after, $enabled)) : [];
        // Checks only a person can settle: an uploaded ID card, selfie, liveliness video or proof of
        // address. While a vendor requires one of those the account is NEVER approved automatically -
        // the upload has to be looked at. (An upload counts as "satisfied" for the queue, which is why
        // this is decided from the required set and not from what is still missing.)
        $manual_required = array_values(array_diff($enabled, bc_kyc_api_verifiable_checks()));

        $out['status'] = 'verified';
        $out['still_needed'] = $pending;
        $who = ucfirst($provider !== '' ? str_replace('_', ' ', $provider) : 'the identity provider');

        if (!$enabled) {
            $out['kyc_status'] = (int)($after['kyc_status'] ?? 0);
            $out['message'] = 'Identity verified with ' . $who . '. This vendor requires no KYC checks, so nothing was approved automatically.';
            return $out;
        }

        if (empty($pending) && $manual_required === []) {
            // §33: nothing is approved automatically any more. Every required
            // item has been provided and provider-proved, so the account joins
            // the admin review queue and waits for a human decision.
            mysqli_query($connection_server, "UPDATE sas_users SET
                    kyc_status='1',
                    kyc_reject_reason=NULL,
                    kyc_refresh_required='0',
                    kyc_submitted_at=COALESCE(kyc_submitted_at, NOW())
                WHERE id='$user_id' AND vendor_id='$vendor_id'");
            $out['auto_approved'] = false;
            $out['kyc_status'] = 1;
            $out['message'] = 'Identity verified with ' . $who . '. All required items are complete - your submission is now waiting for admin review.';
            return $out;
        }

        // Something is still outstanding. If it can only be judged by a person, the account goes to
        // the review queue with the identity already marked verified; if it is another API check
        // (e.g. the vendor wants BVN *and* NIN and only one was proved) it also stays pending.
        $current = (int)($after['kyc_status'] ?? 0);
        if ($current === 2) {
            $out['kyc_status'] = 2;
            $out['message'] = 'Identity verified with ' . $who . '. This account is already verified.';
            return $out;
        }

        $waiting = $manual_required !== [] ? $manual_required : $pending;
        if (empty($pending)) {
            // Complete: everything required has been provided; a person reviews it.
            mysqli_query($connection_server, "UPDATE sas_users SET
                    kyc_status='1',
                    kyc_submitted_at=COALESCE(kyc_submitted_at, NOW())
                WHERE id='$user_id' AND vendor_id='$vendor_id'");
            $out['kyc_status'] = 1;
            $out['message'] = 'Identity verified with ' . $who . '. Awaiting review for: '
                . implode(', ', array_map('bc_kyc_check_label', $waiting)) . '.';
        } else {
            // §33: incomplete submissions never enter the review queue.
            $out['kyc_status'] = $current;
            $out['message'] = 'Identity verified with ' . $who . '. Still needed before review: '
                . implode(', ', array_map('bc_kyc_check_label', $pending)) . '.';
        }
        return $out;
    }
}

if (!function_exists('bc_kyc_effective_statuses')) {
    /**
     * The effective KYC check list for one vendor: `name => status`, exactly one entry per check.
     *
     * Why this exists: sas_kyc_verifications historically had NO unique key while the installer
     * seeded it with `INSERT IGNORE` on every request, so the table accumulated a new copy of every
     * check each time a page loaded. Consumers that appended to a plain array (the review console,
     * the mobile endpoint) then showed one badge per copy - "Liveliness video / Live photo /
     * Government ID" repeating dozens of times for a single user. The set is read grouped by name,
     * and a check counts as enabled if ANY of its rows says 1 (the admin UI writes 1 = on, 0/2 = off).
     *
     * @return array<string,int> verification_name => 1 (enabled) or 0
     */
    function bc_kyc_effective_statuses($connection_server, $vendor_id)
    {
        $out = array();
        $vendor_id = (int)$vendor_id;
        if (!$connection_server || $vendor_id <= 0) return $out;

        $q = @mysqli_query($connection_server, "SELECT verification_name,
                    MAX(CASE WHEN status='1' THEN 1 ELSE 0 END) AS enabled
                FROM sas_kyc_verifications WHERE vendor_id='$vendor_id'
                GROUP BY verification_name");

        if (!$q) {
            // Unexpected schema: still collapse duplicates by name rather than return nothing.
            $q = @mysqli_query($connection_server, "SELECT verification_name, status FROM sas_kyc_verifications WHERE vendor_id='$vendor_id'");
            if (!$q) throw new RuntimeException('KYC checks are unavailable.');
            while ($q && ($r = mysqli_fetch_assoc($q))) {
                $name = (string)$r['verification_name'];
                $on = ((int)$r['status'] === 1) ? 1 : 0;
                $out[$name] = (isset($out[$name]) && $out[$name] === 1) ? 1 : $on;
            }
            return $out;
        }

        while ($r = mysqli_fetch_assoc($q)) {
            $out[(string)$r['verification_name']] = ((int)$r['enabled'] === 1) ? 1 : 0;
        }
        return $out;
    }
}


if (!function_exists('bc_kyc_app_confinement_required')) {
    /**
     * §33: must this account be confined to the compliance flow in the App?
     * True while forced KYC is on, the vendor requires at least one check,
     * and the account is not approved (kyc_status 2). Under-review accounts
     * stay confined while they wait for an admin decision.
     */
    function bc_kyc_app_confinement_required($user)
    {
        global $connection_server;
        if (!is_array($user) || !($connection_server instanceof mysqli)) throw new RuntimeException('KYC policy is unavailable.');
        if (bc_kyc_approval_current($user)) return false;
        $vendor_id = (int)($user['vendor_id'] ?? 0);
        if ($vendor_id <= 0 || !function_exists('isKYCEnforced')) throw new RuntimeException('KYC policy is unavailable.');
        if (!isKYCEnforced($vendor_id)) return false;
        $checks = bc_kyc_enabled_checks($connection_server, $vendor_id);
        return !empty($checks);
    }
}

if (!function_exists('bc_kyc_enabled_checks')) {
    /**
     * The names of the checks this vendor requires, each exactly once.
     *
     * @return string[]
     */
    function bc_kyc_enabled_checks($connection_server, $vendor_id)
    {
        $names = array();
        foreach (bc_kyc_effective_statuses($connection_server, $vendor_id) as $name => $status) {
            if ((int)$status === 1 && $name !== '') $names[] = $name;
        }
        return $names;
    }
}

// ─── AI KYC Compliance Engine: decision storage & logging ───────────────────────────────────────────

if (!function_exists('bc_kyc_ai_ensure_schema')) {
    /**
     * Lazily ensure KYC/KYB AI columns & audit table exist on live installations.
     */
    function bc_kyc_ai_ensure_schema($connection_server = null)
    {
        static $done = false;
        if ($connection_server === null && isset($GLOBALS['connection_server'])) {
            $connection_server = $GLOBALS['connection_server'];
        }
        if ($done || !$connection_server) return;
        $done = true;

        $q_v = @mysqli_query($connection_server, "SHOW COLUMNS FROM sas_vendors LIKE 'kyc_ai_enabled'");
        if ($q_v && mysqli_num_rows($q_v) === 0) {
            @mysqli_query($connection_server, "ALTER TABLE sas_vendors
                ADD COLUMN `kyc_ai_enabled` TINYINT(1) NOT NULL DEFAULT 0,
                ADD COLUMN `kyc_ai_auto_approve` TINYINT(1) NOT NULL DEFAULT 0,
                ADD COLUMN `kyc_ai_billing` TINYINT(1) NOT NULL DEFAULT 0");
        }

        $q_u = @mysqli_query($connection_server, "SHOW COLUMNS FROM sas_users LIKE 'kyc_ai_status'");
        if ($q_u && mysqli_num_rows($q_u) === 0) {
            @mysqli_query($connection_server, "ALTER TABLE sas_users
                ADD COLUMN `kyc_ai_status` VARCHAR(32) DEFAULT NULL,
                ADD COLUMN `kyc_ai_reason` TEXT NULL,
                ADD COLUMN `kyc_ai_confidence` INT NOT NULL DEFAULT 0,
                ADD COLUMN `kyc_ai_decision` LONGTEXT NULL,
                ADD COLUMN `kyc_ai_analyzed_at` DATETIME NULL,
                ADD COLUMN `kyc_ai_tokens_used` INT NOT NULL DEFAULT 0");
        }

        @mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS `sas_kyc_ai_results` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `vendor_id` INT NOT NULL DEFAULT 0,
            `user_id` INT NOT NULL DEFAULT 0,
            `username` VARCHAR(120) NOT NULL DEFAULT '',
            `ai_status` VARCHAR(32) NOT NULL DEFAULT '',
            `kyc_status` TINYINT(1) NOT NULL DEFAULT 0,
            `decision_reason` TEXT NULL,
            `confidence` INT NOT NULL DEFAULT 0,
            `ai_provider` VARCHAR(64) NOT NULL DEFAULT '',
            `ai_model` VARCHAR(120) NOT NULL DEFAULT '',
            `tokens_used` INT NOT NULL DEFAULT 0,
            `billing_markup` INT NOT NULL DEFAULT 0,
            `total_tokens` INT NOT NULL DEFAULT 0,
            `billed` TINYINT(1) NOT NULL DEFAULT 0,
            `results_json` LONGTEXT NULL,
            `duration_ms` INT NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_vendor_user_status` (`vendor_id`, `user_id`, `ai_status`, `id`)
        )");
    }
}

if (!function_exists('bc_kyc_ai_store_result')) {
    /**
     * Store an AI KYC analysis result on the user row and optionally apply the decision.
     *
     * @param mysqli $connection_server
     * @param int    $user_id
     * @param int    $vendor_id
     * @param array  $analysis  Full analysis result from bc_kyc_ai_analyze_all()
     * @param bool   $auto_apply  Whether to apply the AI decision (set kyc_status)
     * @return array ['stored' => bool, 'applied' => bool, 'decision' => array]
     */
    function bc_kyc_ai_store_result($connection_server, $user_id, $vendor_id, $analysis, $auto_apply = false)
    {
        bc_kyc_ai_ensure_schema($connection_server);
        $decision = $analysis['decision'] ?? [];
        $ai_status = $decision['status'] ?? 'error';
        $reason = $decision['reason'] ?? '';
        $confidence = (int)($decision['confidence'] ?? 0);
        $kyc_status = (int)($decision['kyc_status'] ?? 0);
        $tokens_used = (int)($analysis['total_tokens'] ?? 0);
        $results_json = json_encode($analysis['results'] ?? [], JSON_UNESCAPED_UNICODE);

        // Store the AI analysis on the user row
        $decision_json = json_encode([
            'decision' => $decision,
            'results'  => $analysis['results'] ?? [],
            'errors'   => $analysis['errors'] ?? [],
        ], JSON_UNESCAPED_UNICODE);

        mysqli_query($connection_server, "UPDATE sas_users SET
            kyc_ai_status = '" . mysqli_real_escape_string($connection_server, $ai_status) . "',
            kyc_ai_reason = '" . mysqli_real_escape_string($connection_server, $reason) . "',
            kyc_ai_confidence = $confidence,
            kyc_ai_decision = '" . mysqli_real_escape_string($connection_server, $decision_json) . "',
            kyc_ai_analyzed_at = NOW(),
            kyc_ai_tokens_used = $tokens_used
            WHERE id='$user_id' AND vendor_id='$vendor_id'");

        // Log to the audit table
        bc_kyc_ai_log_result($connection_server, $user_id, $vendor_id, $analysis);

        // Apply the decision if auto-apply is enabled and the AI recommends it
        $applied = false;
        if ($auto_apply && ($decision['auto_approved'] ?? false) === true) {
            mysqli_query($connection_server, "UPDATE sas_users SET
                kyc_status = $kyc_status,
                kyc_reject_reason = '" . mysqli_real_escape_string($connection_server, $reason) . "',
                kyc_approved_date = " . ($kyc_status === 2 ? "NOW()" : "NULL") . ",
                kyc_reviewed_at = NOW()
                WHERE id='$user_id' AND vendor_id='$vendor_id'");
            $applied = true;
        }

        return [
            'stored' => true,
            'applied' => $applied,
            'decision' => $decision,
        ];
    }
}

if (!function_exists('bc_kyc_ai_log_result')) {
    /**
     * Log an AI KYC analysis result to the audit table sas_kyc_ai_results.
     *
     * @param mysqli $connection_server
     * @param int    $user_id
     * @param int    $vendor_id
     * @param array  $analysis  Full analysis result
     */
    function bc_kyc_ai_log_result($connection_server, $user_id, $vendor_id, $analysis)
    {
        $decision = $analysis['decision'] ?? [];
        $billing = $analysis['billing'] ?? [];
        $results_json = json_encode($analysis['results'] ?? [], JSON_UNESCAPED_UNICODE);

        // Check if the audit table exists
        $check = mysqli_query($connection_server, "SHOW TABLES LIKE 'sas_kyc_ai_results'");
        if (!$check || mysqli_num_rows($check) === 0) return;

        mysqli_query($connection_server, "INSERT INTO sas_kyc_ai_results (
            vendor_id, user_id, username, ai_status, kyc_status, decision_reason, confidence,
            ai_provider, ai_model, tokens_used, billing_markup, total_tokens, billed,
            results_json, duration_ms
        ) VALUES (
            '$vendor_id', '$user_id', '" . mysqli_real_escape_string($connection_server, $analysis['username'] ?? '') . "',
            '" . mysqli_real_escape_string($connection_server, $decision['status'] ?? 'error') . "',
            '" . (int)($decision['kyc_status'] ?? 0) . "',
            '" . mysqli_real_escape_string($connection_server, $decision['reason'] ?? '') . "',
            '" . (int)($decision['confidence'] ?? 0) . "',
            '" . mysqli_real_escape_string($connection_server, $analysis['provider'] ?? '') . "',
            '" . mysqli_real_escape_string($connection_server, $analysis['model'] ?? '') . "',
            '" . (int)($analysis['total_tokens'] ?? 0) . "',
            '" . (int)($billing['markup_tokens'] ?? 0) . "',
            '" . (int)($billing['total_tokens'] ?? 0) . "',
            '" . (int)($billing['billed'] ?? 0) . "',
            '" . mysqli_real_escape_string($connection_server, $results_json) . "',
            '" . (int)($analysis['total_duration_ms'] ?? 0) . "'
        )");
    }
}

if (!function_exists('bc_kyc_ai_get_decision')) {
    /**
     * Get the current AI KYC decision for a user.
     *
     * @param mysqli $connection_server
     * @param int    $user_id
     * @return array|null  Decision array, or null if no AI analysis has been done
     */
    function bc_kyc_ai_get_decision($connection_server, $user_id)
    {
        bc_kyc_ai_ensure_schema($connection_server);
        $q = mysqli_query($connection_server, "SELECT kyc_ai_status, kyc_ai_reason, kyc_ai_confidence, kyc_ai_decision, kyc_ai_analyzed_at, kyc_ai_tokens_used FROM sas_users WHERE id='$user_id' LIMIT 1");
        if (!$q) return null;
        $row = mysqli_fetch_assoc($q);
        if (!$row) return null;
        if (empty($row['kyc_ai_status'])) return null;

        $decision = json_decode($row['kyc_ai_decision'] ?? '', true);
        if (!is_array($decision)) {
            $decision = ['decision' => [], 'results' => [], 'errors' => []];
        }

        return [
            'status' => $row['kyc_ai_status'],
            'reason' => $row['kyc_ai_reason'] ?? '',
            'confidence' => (int)($row['kyc_ai_confidence'] ?? 0),
            'decision' => $decision['decision'] ?? [],
            'results' => $decision['results'] ?? [],
            'errors' => $decision['errors'] ?? [],
            'analyzed_at' => $row['kyc_ai_analyzed_at'] ?? '',
            'tokens_used' => (int)($row['kyc_ai_tokens_used'] ?? 0),
        ];
    }
}

if (!function_exists('bc_kyc_ai_check_satisfied')) {
    /**
     * Check whether an AI-verified KYC check is satisfied.
     * This extends the standard check satisfaction with AI verification results.
     *
     * @param string $check  Check name (govt_id, liveliness_picture, etc.)
     * @param array  $user   User data row
     * @return bool  True if the check is satisfied by either file presence OR AI verification
     */
    function bc_kyc_ai_check_satisfied($check, $user)
    {
        // Standard file-based check first
        if (bc_kyc_check_satisfied($check, $user)) {
            return true;
        }

        // AI-verified check: look in the AI decision results
        if (empty($user['kyc_ai_decision'])) {
            return false;
        }

        $decision = json_decode($user['kyc_ai_decision'], true);
        if (!is_array($decision)) {
            return false;
        }

        $results = $decision['results'] ?? [];
        $check_map = [
            'govt_id'            => 'govt_id',
            'liveliness_picture' => 'selfie',
            'liveliness_video'   => 'liveliness_video',
            'proof_of_address'   => 'proof_of_address',
        ];

        if (isset($check_map[$check]) && isset($results[$check_map[$check]])) {
            $result = $results[$check_map[$check]];
            if (($result['status'] ?? '') === 'success') {
                // The AI verified this document
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('bc_kyb_ai_store_report')) {
    /**
     * Persist an AI KYB compliance review report & document rating for admin inspection.
     */
    function bc_kyb_ai_store_report($connection_server, int $user_id, int $vendor_id, string $username, array $report): bool
    {
        bc_kyc_ai_ensure_schema($connection_server);
        $ai_status = (string)($report['ai_status'] ?? 'kyb_review');
        if (strpos($ai_status, 'kyb_') !== 0) $ai_status = 'kyb_' . $ai_status;
        $reason = (string)($report['reason'] ?? '');
        $confidence = (int)($report['confidence'] ?? ($report['rating'] ?? 0));
        $payload = json_encode($report, JSON_UNESCAPED_UNICODE);

        $ok = @mysqli_query($connection_server, "INSERT INTO sas_kyc_ai_results (
            vendor_id, user_id, username, ai_status, kyc_status, decision_reason, confidence,
            ai_provider, ai_model, tokens_used, billing_markup, total_tokens, billed,
            results_json, duration_ms
        ) VALUES (
            '" . (int)$vendor_id . "', '" . (int)$user_id . "',
            '" . mysqli_real_escape_string($connection_server, $username) . "',
            '" . mysqli_real_escape_string($connection_server, $ai_status) . "',
            0,
            '" . mysqli_real_escape_string($connection_server, $reason) . "',
            '" . (int)$confidence . "',
            '" . mysqli_real_escape_string($connection_server, (string)($report['provider'] ?? '')) . "',
            '" . mysqli_real_escape_string($connection_server, (string)($report['model'] ?? '')) . "',
            '" . (int)($report['tokens_used'] ?? 0) . "',
            0, '" . (int)($report['tokens_used'] ?? 0) . "', 0,
            '" . mysqli_real_escape_string($connection_server, (string)$payload) . "',
            '" . (int)($report['duration_ms'] ?? 0) . "'
        )");
        return (bool)$ok;
    }
}

if (!function_exists('bc_kyb_ai_get_report')) {
    /**
     * Fetch the latest AI KYB compliance review report for an applicant.
     */
    function bc_kyb_ai_get_report($connection_server, int $user_id, int $vendor_id): ?array
    {
        bc_kyc_ai_ensure_schema($connection_server);
        $q = @mysqli_query($connection_server, "SELECT ai_status, decision_reason, confidence, ai_provider, ai_model, results_json, created_at
            FROM sas_kyc_ai_results
            WHERE user_id='" . (int)$user_id . "' AND vendor_id='" . (int)$vendor_id . "' AND ai_status LIKE 'kyb_%'
            ORDER BY id DESC LIMIT 1");
        if (!$q) return null;
        $row = mysqli_fetch_assoc($q);
        if (!$row) return null;
        $decoded = json_decode((string)($row['results_json'] ?? ''), true);
        if (!is_array($decoded)) $decoded = [];
        $decoded['ai_status'] = $decoded['ai_status'] ?? $row['ai_status'];
        $decoded['reason'] = $decoded['reason'] ?? ($row['decision_reason'] ?? '');
        $decoded['confidence'] = (int)($decoded['confidence'] ?? ($row['confidence'] ?? 0));
        $decoded['analyzed_at'] = $decoded['analyzed_at'] ?? ($row['created_at'] ?? '');
        return $decoded;
    }
}

// ─────────────────────────────────────────────────────────────

// ───────────────────────── shared migration gate (§45) ─────────────────────────
// bc-config.php (web), bc-admin-config.php and bc-spadmin-config.php share ONE
// session + database marker for "schema migrations are done". They used to each
// demand a different session value ('6.9.11-ai' vs '6.9.1' vs '2026.10.25-2'),
// so crossing between the web console and the back offices re-ran the
// 500+-statement migration file on every switch — a major page-load cost.
// bc-tables.php keeps its own BC_TABLES_VERSION gate for real schema changes;
// this layer only decides whether including it can be skipped entirely.
if (!function_exists('bc_migration_versions')) {
    function bc_migration_versions() {
        return array('6.9.11-ai', '6.9.11-ai-login-otp-1');
    }
}
if (!function_exists('bc_migrations_current')) {
    /** True when this deployment's migrations already ran (session or DB stamp). */
    function bc_migrations_current() {
        $versions = bc_migration_versions();
        if (isset($_SESSION['migrations_completed_version']) && in_array((string)$_SESSION['migrations_completed_version'], $versions, true)) {
            return true;
        }
        global $connection_server;
        if ($connection_server instanceof mysqli) {
            $q = @mysqli_query($connection_server, "SELECT option_value FROM sas_super_admin_options WHERE option_name='system_migration_version' LIMIT 1");
            $v = ($q && ($r = mysqli_fetch_assoc($q))) ? (string)$r['option_value'] : '';
            if (in_array($v, $versions, true)) {
                $_SESSION['migrations_completed_version'] = '6.9.11-ai';
                return true;
            }
        }
        return false;
    }
}
if (!function_exists('bc_migrations_mark_done')) {
    function bc_migrations_mark_done() {
        $_SESSION['migrations_completed_version'] = '6.9.11-ai';
        global $connection_server;
        if ($connection_server instanceof mysqli) {
            @mysqli_query($connection_server, "INSERT INTO sas_super_admin_options (option_name, option_value) VALUES ('system_migration_version', '6.9.11-ai') ON DUPLICATE KEY UPDATE option_value='6.9.11-ai'");
        }
    }
}
