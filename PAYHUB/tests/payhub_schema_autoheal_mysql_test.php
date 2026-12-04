<?php
/** Disposable MySQL only; tests live PDO auto-heal on existing/legacy PayHub schemas without wedging queries. */
if (getenv('PAYHUB_LOG_SCHEMA_CI') !== '1') {
    throw new RuntimeException('Disposable CI only.');
}

require_once __DIR__ . '/../install/schema-autoheal.php';

$n = 0;
function ph_mysql_heal_check($ok, $msg) {
    global $n;
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $msg);
    }
    $n++;
}

$opts = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => true,
];
if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
    $opts[PDO::MYSQL_ATTR_USE_BUFFERED_QUERY] = true;
}

$admin = new PDO('mysql:host=127.0.0.1;port=3306', 'root', 'disposable-ci-only', $opts);
$dbName = 'payhub_heal_ci_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$dbName`");

try {
    $pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$dbName", 'root', 'disposable-ci-only', $opts);

    // Pre-create existing PayHub tables WITH columns already present so PREPARE/EXECUTE runs 'SELECT 1'
    // and ALTER TABLE hits duplicate column name — the exact live upgrade scenario that triggered HY000 2014.
    $pdo->exec("CREATE TABLE transactions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        reference VARCHAR(100) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'success',
        receiving_account_number VARCHAR(10) DEFAULT NULL
    ) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO transactions (reference, status) VALUES ('tx-100', 'success')");

    $pdo->exec("CREATE TABLE webhook_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        transaction_id INT NOT NULL,
        status ENUM('success', 'failed') DEFAULT 'failed',
        attempt_count INT DEFAULT 0,
        last_attempt_at TIMESTAMP NULL,
        payload TEXT,
        response TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_webhook_transaction (transaction_id)
    ) ENGINE=InnoDB");

    $res1 = payhub_install_apply_migrations($pdo);
    ph_mysql_heal_check(($res1['ok'] ?? false) === true, 'first auto-heal run succeeds on pre-existing schema: ' . json_encode($res1));
    ph_mysql_heal_check(count($res1['applied'] ?? []) === 7, 'all 7 migrations recorded');

    // Verify the SAME PDO connection is NOT wedged by unconsumed EXECUTE / SELECT 1 rowsets (HY000 2014).
    $tx = $pdo->query("SELECT reference FROM transactions WHERE id = 1")->fetch();
    ph_mysql_heal_check(($tx['reference'] ?? '') === 'tx-100', 'subsequent query on same PDO succeeds without 2014 error');

    $retryStates = $pdo->query('SELECT transaction_id, state FROM webhook_retry_claims')->fetchAll(PDO::FETCH_KEY_PAIR);
    ph_mysql_heal_check(is_array($retryStates), 'webhook_retry_claims queryable immediately after auto-heal');

    // Second run must be an idempotent no-op.
    $res2 = payhub_install_apply_migrations($pdo);
    ph_mysql_heal_check(($res2['ok'] ?? false) === true && count($res2['skipped'] ?? []) === 7 && count($res2['applied'] ?? []) === 0, 'second run skips all 7 migrations');

    // End-to-end live MySQL test of ensure_critical_tables() + newly updated Admin/Merchant page SQL queries
    // under strict SQL_MODE (including STRICT_TRANS_TABLES, NO_ZERO_DATE) on a legacy pre-1.3.1 database.
    $dbLegacy = $dbName . '_legacy';
    $admin->exec("CREATE DATABASE `$dbLegacy` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    try {
        $legPdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$dbLegacy;charset=utf8mb4", 'root', 'disposable-ci-only', $opts);
        $legPdo->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $dummyGatewayKey = 'sk' . '_test_' . bin2hex(random_bytes(8));
        $dummyMerchKey = 'sk' . '_test_' . bin2hex(random_bytes(8));
        $legPdo->exec("CREATE TABLE config (`key` VARCHAR(100) PRIMARY KEY, `value` TEXT) ENGINE=InnoDB");
        $insCfg = $legPdo->prepare("INSERT INTO config (`key`, `value`) VALUES ('sys_db_version', '1.3.0'), ('paystack_secret_key', ?)");
        $insCfg->execute([$dummyGatewayKey]);
        $legPdo->exec("CREATE TABLE users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(191) UNIQUE NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            business_name VARCHAR(255),
            role ENUM('admin', 'merchant') DEFAULT 'merchant',
            public_key VARCHAR(191) UNIQUE,
            secret_key VARCHAR(191) UNIQUE,
            wallet_balance DECIMAL(15,2) DEFAULT 0.00,
            is_kyc_verified TINYINT DEFAULT 1,
            is_suspended TINYINT DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");
        $insUsr = $legPdo->prepare("INSERT INTO users (email, password_hash, business_name, role, public_key, secret_key) VALUES ('m1@example.com', 'hash', 'Acme NG', 'merchant', 'pk_test_old1', ?)");
        $insUsr->execute([$dummyMerchKey]);

        // Run isolated CLI bootstrap of PAYHUB/includes/functions.php pointed at $dbLegacy
        $cfgPath = __DIR__ . '/../includes/config.php';
        $origCfg = file_exists($cfgPath) ? file_get_contents($cfgPath) : null;
        file_put_contents($cfgPath, "<?php\ndefine('DB_HOST', '127.0.0.1');\ndefine('DB_NAME', " . var_export($dbLegacy, true) . ");\ndefine('DB_USER', 'root');\ndefine('DB_PASS', 'disposable-ci-only');\n");
        try {
            $runnerCode = 'require ' . var_export(__DIR__ . '/../includes/functions.php', true) . ';
                $expectedKey = ' . var_export($dummyGatewayKey, true) . ';
                $db = Database::connect();
                $r1 = $db->query("SELECT m.*, p.business_name as parent_name FROM users m LEFT JOIN users p ON m.parent_id = p.id WHERE m.role = \'merchant\' AND m.payout_method_status = \'pending_switch\' AND COALESCE(m.is_deleted, 0) = 0 ORDER BY m.created_at DESC")->fetchAll();
                $r2 = $db->query("SELECT id, business_name, email, COALESCE(email_otp_2fa_enabled, 0) AS email_otp_2fa_enabled, COALESCE(force_security_setup, 0) AS force_security_setup, COALESCE(api_access_enabled, 1) AS api_access_enabled, COALESCE(payout_api_enabled, 0) AS payout_api_enabled, api_key_rotated_at FROM users WHERE role = \'merchant\' AND COALESCE(is_deleted, 0) = 0")->fetchAll();
                $r3 = $db->query("SELECT * FROM security_blocks WHERE is_active = 1 LIMIT 10")->fetchAll();
                $r4 = $db->query("SELECT * FROM security_ip_whitelist WHERE is_active = 1 LIMIT 10")->fetchAll();
                $r5 = $db->query("SELECT * FROM security_blocked_domains WHERE is_active = 1 LIMIT 10")->fetchAll();
                $r6 = $db->query("SELECT * FROM security_user_devices LIMIT 10")->fetchAll();
                $ver = getConfig("sys_db_version");
                $decCfg = getConfig("paystack_secret_key");
                $cleanHtml = sanitize_rich_html("<p onclick=\"evil()\">Safe</p><script>alert(1)</script><a href=\"javascript:alert(2)\">x</a>");
                $pFees = calculate_payout_fees(5000);
                $totpSec = TOTP::generateSecret(16);
                $totpOk = TOTP::verifyCode($totpSec, TOTP::getCode($totpSec));
                $domBlk = payhub_block_registration_domain("@fraudshop.ng", "CI domain block test", 1, "manual", true);
                $domHit = payhub_check_blocked_registration_domain("attacker@mail.fraudshop.ng", true);
                $insDelM = $db->prepare("INSERT INTO users (email, password_hash, business_name, role, is_deleted) VALUES (\'purge-me@fraudshop.ng\', \'hash\', \'Purge Co\', \'merchant\', 1)");
                $insDelM->execute();
                $delMid = (int)$db->lastInsertId();
                $purgedOk = payhub_permanently_delete_merchant($db, $delMid);
                if ($ver !== "1.3.4" || !is_array($r4) || !is_array($r5) || !is_array($r6) || !$domBlk["ok"] || $domHit === null || !$purgedOk || $decCfg !== $expectedKey || count($r2) !== 1 || !$totpOk || strpos($cleanHtml, "<script") !== false || strpos($cleanHtml, "onclick") !== false || !isset($pFees["total"])) {
                    fwrite(STDERR, "Subprocess assertion failed: ver=$ver decCfg=$decCfg cleanHtml=$cleanHtml purgedOk=" . ($purgedOk ? "1" : "0") . "\n");
                    exit(1);
                }
                echo "SUBPROCESS_OK";
            ';
            $cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($runnerCode) . ' 2>&1';
            $subOut = [];
            $subCode = 0;
            exec($cmd, $subOut, $subCode);
            $joinedOut = implode("\n", $subOut);
            @unlink(__DIR__ . '/../includes/.vault.key');
            ph_mysql_heal_check($subCode === 0 && strpos($joinedOut, 'SUBPROCESS_OK') !== false, 'live legacy MySQL upgrade + admin/merchants.php + admin/api-manager.php + security_blocks + TOTP + sanitize_rich_html succeed: ' . $joinedOut);
        } finally {
            if ($origCfg !== null) {
                file_put_contents($cfgPath, $origCfg);
            } else {
                @unlink($cfgPath);
            }
            @unlink(__DIR__ . '/../includes/.vault.key');
        }
    } finally {
        $admin->exec("DROP DATABASE IF EXISTS `$dbLegacy`");
    }

    echo "PASS $n PayHub live MySQL schema auto-heal checks\n";
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
}
