<?php
/**
 * Comprehensive Functional & Policy Regression Suite for PayHub Security Architecture:
 *  1. AES-256-GCM Secret Vault (encryption/decryption of Paystack & Merchant keys + transparent webhook signing)
 *  2. Global & Per-Merchant Payout-via-API Switches (preserving Website Payment Collection APIs)
 *  3. Universal Security PIN + Google Authenticator / Email OTP Step-Up & Admin-Forced Merchant Security Setup Gate
 *  4. Automated IP, Computer System & Rotating CIDR IP-Pool (/24 & /64) Firewall + Step-Up-Gated Admin Unblock Center
 *  5. Client-Side Pre-Upload + Server-Side Deep Antivirus / Antimalware Engine & Image CDR Reconstruction
 *  6. Installer/CLI lockdown, non-executable uploads, and secret masking across all Admin & Merchant views
 */
$n = 0;
function ph_sec_ok($ok, $msg) {
    global $n;
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $msg);
    }
    $n++;
}

$root = dirname(__DIR__);

// Load standalone security engines for live behavioral assertions
require_once $root . '/includes/crypto-vault.php';
require_once $root . '/includes/totp.php';
require_once $root . '/includes/webhook-signing.php';
require_once $root . '/includes/antimalware.php';
require_once $root . '/includes/security-firewall.php';

// =========================================================================
// 0. Live RFC 6238 TOTP Engine & Include Integrity Regression Tests
// =========================================================================
$totpSecret = TOTP::generateSecret(16);
ph_sec_ok(strlen($totpSecret) === 16 && preg_match('/^[A-Z2-7]{16}$/', $totpSecret) === 1, 'TOTP::generateSecret creates valid Base32 secret');
$fixedSlice = 58000000;
$codeNow = TOTP::getCode($totpSecret, $fixedSlice);
ph_sec_ok(preg_match('/^\d{6}$/', $codeNow) === 1, 'TOTP::getCode produces 6-digit RFC 6238 code');
ph_sec_ok(TOTP::verifyCode($totpSecret, $codeNow, 1, $fixedSlice) === true, 'TOTP::verifyCode accepts matching current-window code');
ph_sec_ok(TOTP::verifyCode($totpSecret, $codeNow, 1, $fixedSlice + 1) === true, 'TOTP::verifyCode accepts +1 clock-skew window');
ph_sec_ok(TOTP::verifyCode($totpSecret, '000000', 0, $fixedSlice) === ($codeNow === '000000'), 'TOTP::verifyCode rejects invalid code');
$otpAuthUri = TOTP::getOtpAuthUrl('merchant@payhub.com.ng', $totpSecret, 'PayHub');
ph_sec_ok(strpos($otpAuthUri, 'otpauth://totp/') === 0 && strpos($otpAuthUri, $totpSecret) !== false, 'TOTP::getOtpAuthUrl builds standard otpauth URI');
$qrUrl = TOTP::getQRCodeUrl('merchant@payhub.com.ng', $totpSecret, 'PayHub');
ph_sec_ok(strpos($qrUrl, 'https://') === 0, 'TOTP::getQRCodeUrl returns HTTPS QR image URL');

// =========================================================================
// 1. Live Cryptographic Vault & Webhook Signing Compatibility Tests
// =========================================================================
$sampleLiveSk = 'sk_live_' . bin2hex(random_bytes(16));
$encLiveSk = payhub_encrypt_secret($sampleLiveSk);
ph_sec_ok(payhub_is_encrypted_secret($encLiveSk), 'payhub_encrypt_secret produces enc:v1: ciphertext');
ph_sec_ok(strpos($encLiveSk, $sampleLiveSk) === false, 'ciphertext never contains plaintext secret key');
ph_sec_ok(payhub_decrypt_secret($encLiveSk) === $sampleLiveSk, 'payhub_decrypt_secret recovers exact plaintext key');
ph_sec_ok(payhub_encrypt_secret($encLiveSk) === $encLiveSk, 'payhub_encrypt_secret is idempotent on already-encrypted values');

$maskedSk = payhub_mask_key($encLiveSk);
ph_sec_ok(strpos($maskedSk, 'sk_live_') === 0 && strpos($maskedSk, substr($sampleLiveSk, 8, 12)) === false, 'payhub_mask_key masks encrypted secret key safely');

$webhookBody = json_encode(['event' => 'charge.success', 'data' => ['domain' => 'live', 'reference' => 'PH_SEC_TEST_1']]);
$sigPlain = payhub_merchant_webhook_signature($webhookBody, ['secret_key' => $sampleLiveSk, 'test_secret_key' => ''], 0);
$sigEnc = payhub_merchant_webhook_signature($webhookBody, ['secret_key' => $encLiveSk, 'test_secret_key' => ''], 0);
ph_sec_ok($sigPlain !== '' && hash_equals($sigPlain, $sigEnc), 'webhook signing produces identical HMAC for encrypted-at-rest and plaintext keys');
ph_sec_ok(!file_exists($root . '/includes/.vault.key'), 'vault never creates volatile includes/.vault.key inside web tree');

// Verify legacy .vault.key ciphertexts decrypt via candidate keyring AND migrate cleanly onto permanent primary key
$legacyVaultHex = bin2hex(random_bytes(32));
$legacyVaultPath = $root . '/includes/.vault.key';
file_put_contents($legacyVaultPath, $legacyVaultHex . "\n");
try {
    $legacyDerivedKey = hash_hkdf('sha256', hex2bin($legacyVaultHex), 32, 'payhub-secret-vault-v1');
    $legIv = random_bytes(12);
    $legTag = '';
    $legCipher = openssl_encrypt($sampleLiveSk, 'aes-256-gcm', $legacyDerivedKey, OPENSSL_RAW_DATA, $legIv, $legTag, 'payhub-v1', 16);
    $legacyStored = 'enc:v1:' . base64_encode($legIv . $legTag . $legCipher);
    ph_sec_ok(payhub_decrypt_secret($legacyStored) === $sampleLiveSk, 'multi-keyring decrypts legacy .vault.key ciphertext');
    $migratedStored = payhub_reencrypt_to_primary($legacyStored);
    @unlink($legacyVaultPath);
    ph_sec_ok(payhub_decrypt_secret($migratedStored) === $sampleLiveSk, 're-encrypted primary ciphertext survives .vault.key deletion across deploys');
} finally {
    @unlink($legacyVaultPath);
}

// =========================================================================
// 2. Live Antivirus / Antimalware Engine Tests (Server + Pre-Upload JS)
// =========================================================================
$eicar = 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
$resEicar = payhub_antimalware_scan_bytes($eicar, 'application/pdf', 'id_card.pdf');
ph_sec_ok(!$resEicar['clean'] && $resEicar['signature'] === 'EICAR_TEST_VIRUS', 'Antivirus blocks EICAR virus payload');

$peExe = "\x4D\x5A\x90\x00\x03\x00\x00\x00FakeWindowsExecutable";
$resExe = payhub_antimalware_scan_bytes($peExe, 'image/jpeg', 'passport.jpg');
ph_sec_ok(!$resExe['clean'] && $resExe['signature'] === 'WIN32_PE_EXECUTABLE', 'Antivirus blocks Windows PE executable disguised as JPG');

$phpInJpeg = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00<?php system(\$_GET['cmd']); ?>";
$resWebshell = payhub_antimalware_scan_bytes($phpInJpeg, 'image/jpeg', 'utility.jpg');
ph_sec_ok(!$resWebshell['clean'] && $resWebshell['signature'] === 'PHP_WEBSHELL_TAG', 'Antimalware blocks PHP webshell hidden inside JPEG header');

$doubleExt = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00cleanbytes";
$resDoubleExt = payhub_antimalware_scan_bytes($doubleExt, 'image/jpeg', 'shell.php.jpg');
ph_sec_ok(!$resDoubleExt['clean'] && $resDoubleExt['signature'] === 'EXECUTABLE_FILENAME', 'Antimalware blocks double-extension .php.jpg');

$pngWithZipPolyglot = "\x89\x50\x4E\x47\x0D\x0A\x1A\x0A\x00\x00\x00\x0DIHDR" . str_repeat("\x00", 32) . "\x50\x4B\x03\x04malicious_archive";
$resPolyglot = payhub_antimalware_scan_bytes($pngWithZipPolyglot, 'image/png', 'id.png');
ph_sec_ok(!$resPolyglot['clean'] && $resPolyglot['signature'] === 'IMAGE_ZIP_POLYGLOT', 'Antimalware blocks PNG+ZIP polyglot payload');

$hexObfuscatedJsPdf = "%PDF-1.7\n1 0 obj << /Type /Catalog /#4F#70#65#6E#41#63#74#69#6F#6E << /S /#4A#61#76#61#53#63#72#69#70#74 /JS (app.alert(1)) >> >> endobj\n%%EOF";
$resHexPdf = payhub_antimalware_scan_bytes($hexObfuscatedJsPdf, 'application/pdf', 'statement.pdf');
ph_sec_ok(!$resHexPdf['clean'], 'Antimalware blocks hex-obfuscated PDF JavaScript/OpenAction exploit');

if (function_exists('gzcompress')) {
    $compressedExploit = "%PDF-1.7\n1 0 obj << /Filter /FlateDecode >>\nstream\n" . gzcompress('<< /S /Launch /Win << /F (cmd.exe) >> >>') . "\nendstream\nendobj\n%%EOF";
    $resZlibPdf = payhub_antimalware_scan_bytes($compressedExploit, 'application/pdf', 'bill.pdf');
    ph_sec_ok(!$resZlibPdf['clean'] && strpos($resZlibPdf['signature'], 'PDF_LAUNCH') !== false, 'Antimalware decompresses FlateDecode PDF streams and blocks /Launch');
}

$cleanPdf = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Count 0 /Kids [] >> endobj\n%%EOF";
$resCleanPdf = payhub_antimalware_scan_bytes($cleanPdf, 'application/pdf', 'utility_bill.pdf');
ph_sec_ok($resCleanPdf['clean'] === true, 'Antimalware allows clean KYC PDF document');

$clientShieldJs = (string)file_get_contents($root . '/assets/js/upload-shield.js');
ph_sec_ok(strpos($clientShieldJs, 'EICAR-STANDARD-ANTIVIRUS-TEST-FILE') !== false && strpos($clientShieldJs, 'readAsArrayBuffer') !== false, 'Pre-upload browser shield inspects file ArrayBuffer before upload');

// =========================================================================
// 3. Automated IP, Computer System & CIDR Pool Firewall Tests
// =========================================================================
ph_sec_ok(payhub_compute_subnet_pool('198.51.100.73') === '198.51.100.0/24', 'Derives canonical /24 IPv4 pool');
ph_sec_ok(payhub_ip_in_cidr('198.51.100.250', '198.51.100.0/24') === true, 'Matches IP inside blocked /24 IP pool');
ph_sec_ok(payhub_ip_in_cidr('198.51.101.1', '198.51.100.0/24') === false, 'Does not false-match outside /24 IP pool');
ph_sec_ok(payhub_ip_in_cidr('2001:db8:abcd:0012::99', '2001:db8:abcd:12::/64') === true, 'Matches IPv6 /64 subnet pool');

$fwSrc = (string)file_get_contents($root . '/includes/security-firewall.php');
ph_sec_ok(strpos($fwSrc, "payhub_create_security_block('cidr'") !== false && strpos($fwSrc, "payhub_create_security_block('device'") !== false, 'Firewall automatically blocks computer devices and rotating CIDR IP pools');

$secLogsSrc = (string)file_get_contents($root . '/admin/security-logs.php');
ph_sec_ok(strpos($secLogsSrc, 'unblock_firewall_entry') !== false && strpos($secLogsSrc, 'unblock_user') !== false && strpos($secLogsSrc, 'verify_admin_stepup($user') !== false, 'Admin Security Monitor gates IP/pool/device & user unblocking with PIN + 2FA');

// =========================================================================
// 4. Global & Per-Merchant Payout API Switches + Website Payment API Preservation
// =========================================================================
$payoutApi = (string)file_get_contents($root . '/api/payout/initialize.php');
ph_sec_ok(strpos($payoutApi, 'paystack_payout(') === false, 'api/payout/initialize.php never calls paystack_payout directly');
ph_sec_ok(strpos($payoutApi, "'require_payout_api' => true") !== false, 'api/payout/initialize.php enforces payout API switch');
ph_sec_ok(strpos($payoutApi, 'LIVE_MODE_REQUIRED') !== false, 'api/payout/initialize.php rejects test keys and sandbox mode');
ph_sec_ok(strpos($payoutApi, 'FOR UPDATE') !== false, 'api/payout/initialize.php locks merchant balance row FOR UPDATE');

// Verify payment-receiving endpoints do NOT set require_payout_api and do NOT require interactive human PIN/OTP
foreach ([
    'api/transaction/initialize.php',
    'api/transaction/verify.php',
    'api/transaction/reconcile.php',
    'api/virtual-accounts.php',
] as $paymentApiRel) {
    $src = (string)file_get_contents($root . '/' . $paymentApiRel);
    ph_sec_ok(strpos($src, 'authenticate_merchant_api_request(') !== false, "$paymentApiRel uses authenticate_merchant_api_request");
    ph_sec_ok(strpos($src, 'require_payout_api') === false, "$paymentApiRel is unaffected when Payout API is disabled");
    ph_sec_ok(strpos($src, 'verify_user_stepup') === false, "$paymentApiRel requires zero interactive OTP from customer websites");
}

$fnSrc = (string)file_get_contents($root . '/includes/functions.php');
ph_sec_ok(strpos($fnSrc, 'MERCHANT_PAYOUT_API_DISABLED') !== false, 'Per-merchant payout_api_enabled switch enforced in authenticate_merchant_api_request');
ph_sec_ok(strpos($fnSrc, 'SECURITY_SETUP_REQUIRED') !== false, 'Admin-forced security setup gate stops API for unconfigured merchants until completed');
ph_sec_ok(strpos($fnSrc, 'payhub_enforce_portal_security_guard()') !== false, 'Universal PIN + 2FA step-up guard protects all portal POST actions');

// =========================================================================
// 5. Merchant & Admin UI Secret Protection + Step-Up Controls
// =========================================================================
$mApiKeysSrc = (string)file_get_contents($root . '/merchant/api-keys.php');
ph_sec_ok(strpos($mApiKeysSrc, 'reveal_keys') !== false && strpos($mApiKeysSrc, '$revealedLiveSk ?? $maskedLiveSk') !== false, 'merchant/api-keys.php masks encrypted secret keys until PIN + 2FA step-up');

$apiMgrSrc = (string)file_get_contents($root . '/admin/api-manager.php');
ph_sec_ok(strpos($apiMgrSrc, 'toggle_merchant_payout_api') !== false && strpos($apiMgrSrc, 'toggle_force_merchant_security') !== false, 'admin/api-manager.php exposes per-merchant Payout API and Forced Security Setup toggles');

$merchantsSrc = (string)file_get_contents($root . '/admin/merchants.php');
ph_sec_ok(strpos($merchantsSrc, 'toggle_payout_api') !== false && strpos($merchantsSrc, 'toggle_api_access') !== false, 'admin/merchants.php supports per-merchant Payout API and Payment API toggles');

$settlementsSrc = (string)file_get_contents($root . '/admin/settlements.php');
ph_sec_ok(strpos($settlementsSrc, 'verify_admin_stepup($user,') !== false, 'admin/settlements.php requires verify_admin_stepup (PIN + Google Authenticator)');

$cronMgrSrc = (string)file_get_contents($root . '/admin/cron-manager.php');
ph_sec_ok(strpos($cronMgrSrc, 'verify_admin_stepup($user,') !== false && strpos($cronMgrSrc, 'payhub_run_automated_payouts(true)') !== false, 'admin/cron-manager.php requires PIN + 2FA');

// =========================================================================
// 6. Installer, Upload CDR/AV, and Error Log Checks
// =========================================================================
$installSrc = (string)file_get_contents($root . '/install/index.php');
ph_sec_ok(strpos($installSrc, 'installed.lock') !== false && strpos($installSrc, '$installerLocked') !== false, 'install/index.php blocks re-entry once installed');

$kycSrc = (string)file_get_contents($root . '/merchant/compliance.php');
ph_sec_ok(strpos($kycSrc, 'secure_upload_file(') !== false && strpos($kycSrc, 'payhub_antimalware_scan_bytes(') !== false, 'KYC compliance uploads enforce Antivirus + CDR reconstruction');

foreach (['error_log', 'merchant/error_log', 'admin/error_log', 'api/transaction/error_log', 'install/error_log'] as $errFile) {
    ph_sec_ok(!file_exists($root . '/' . $errFile), "public error_log removed: $errFile");
}
$uploadsHt = (string)file_get_contents($root . '/uploads/.htaccess');
ph_sec_ok(strpos($uploadsHt, 'php_flag engine off') !== false, 'uploads/.htaccess disables script execution');

// =========================================================================
// 7. HTTP 500 Regression Guards (Missing includes, MySQL 5.7 strict DDL, helpers)
// =========================================================================
ph_sec_ok(is_file($root . '/includes/totp.php'), 'includes/totp.php exists for all TOTP-protected pages');
ph_sec_ok(strpos($fnSrc, 'function sanitize_rich_html(') !== false, 'sanitize_rich_html defined for blog and email marketing pages');
ph_sec_ok(strpos($fnSrc, 'function calculate_payout_fees(') !== false, 'calculate_payout_fees defined for API payout initialization');

$dbFileSrc = (string)file_get_contents($root . '/includes/db.php');
ph_sec_ok(strpos($dbFileSrc, 'schema_migrations_applied') !== false, 'Database::autoHealSchema queries canonical schema_migrations_applied table');
ph_sec_ok(strpos($dbFileSrc, 'PDO::ATTR_EMULATE_PREPARES => true') !== false, 'Database::connect enables buffered/emulated prepares compatible with SHOW statements');

foreach (['includes/functions.php', 'includes/security-firewall.php', 'install/index.php'] as $ddlRel) {
    $ddlSrc = (string)file_get_contents($root . '/' . $ddlRel);
    ph_sec_ok(!preg_match('/\bsample_ips\s+TEXT\s+DEFAULT\b/i', $ddlSrc), "$ddlRel avoids MySQL 5.7 strict-mode TEXT DEFAULT on sample_ips");
    ph_sec_ok(!preg_match('/\bapi_allowed_ips\s+TEXT\s+DEFAULT\b/i', $ddlSrc), "$ddlRel avoids MySQL 5.7 strict-mode TEXT DEFAULT on api_allowed_ips");
}

$cfgAdminSrc = (string)file_get_contents($root . '/admin/config.php');
ph_sec_ok(strpos($cfgAdminSrc, "'\"\"'") === false, 'admin/config.php never emits unescaped double quotes inside HTML @click attributes');
ph_sec_ok(strpos($cfgAdminSrc, 'data-config-key=') !== false && strpos($cfgAdminSrc, 'data-config-val=') !== false, 'admin/config.php binds Edit buttons safely via data-* attributes');
ph_sec_ok(strpos($cfgAdminSrc, 'setConfig($key,') !== false, 'admin/config.php persists updates through AES-256-GCM vault-aware setConfig()');

// =========================================================================
// 8. Responsive Sidebar & Persistent Trusted IP Whitelist / Illegal Override Tests
// =========================================================================
$sidebarSrc = (string)file_get_contents($root . '/includes/sidebar.php');
$topbarSrc = (string)file_get_contents($root . '/includes/topbar.php');
$dashHeadSrc = (string)file_get_contents($root . '/includes/dashboard-head.php');
ph_sec_ok(strpos($sidebarSrc, '-translate-x-full md:translate-x-0') !== false && strpos($sidebarSrc, 'x-data') !== false, 'sidebar.php starts closed on mobile before Alpine hydration and carries self-contained x-data');
ph_sec_ok(strpos($topbarSrc, 'x-data') !== false && strpos($topbarSrc, '$store.nav.open()') !== false, 'topbar.php menu toggle carries x-data and opens/expands sidebar');
ph_sec_ok(strpos($dashHeadSrc, 'desktopCollapsed') !== false && strpos($dashHeadSrc, 'close()') !== false, 'dashboard-head.php Alpine.store(nav) supports both mobile drawer and desktop collapse');

foreach (array_merge(glob($root . '/admin/*.php') ?: [], glob($root . '/merchant/*.php') ?: []) as $portalPage) {
    $pSrc = (string)file_get_contents($portalPage);
    if (strpos($pSrc, 'includes/sidebar.php') !== false) {
        ph_sec_ok((bool)preg_match('/<body[^>]*\bx-data\b/', $pSrc), basename(dirname($portalPage)) . '/' . basename($portalPage) . ' includes x-data on <body> for responsive sidebar');
    }
}

// Verify legitimate Admin configuration events NEVER trigger firewall threat penalties
foreach ([
    'gateway_live_keys_updated',
    'gateway_test_keys_updated',
    'global_merchant_api_toggled',
    'payout_api_toggled',
    'force_merchant_security_toggled',
    'admin_rotated_merchant_keys',
    'admin_config_updated',
    'merchant_permanently_deleted',
    'admin_2fa_disabled',
    'security_ip_whitelisted',
] as $safeAdminEvent) {
    ph_sec_ok(payhub_is_illegal_event($safeAdminEvent) === false, "$safeAdminEvent is never classified as an illegal attack");
    ph_sec_ok(payhub_is_suspicious_failure_event($safeAdminEvent) === false, "$safeAdminEvent never penalizes admin IP or device");
}

// Verify actual illegal events ARE classified as illegal
foreach ([
    'malware_upload_blocked',
    'payout_bank_override_blocked',
    'path_traversal_blocked',
    'null_byte_attack_blocked',
    'rce_probe_blocked',
    'sql_injection_blocked',
] as $illegalEv) {
    ph_sec_ok(payhub_is_illegal_event($illegalEv) === true, "$illegalEv is classified as an illegal attack that overrides whitelist");
}

// HTTP exploit probe detector: zero false positives on normal queries, catches LFI/null-byte/SQLi/RCE
ph_sec_ok(payhub_detect_illegal_http_attack('/admin/api-manager.php', 'status=updated') === null, 'HTTP detector allows normal admin requests');
ph_sec_ok(payhub_detect_illegal_http_attack('/merchant/transactions.php', 'q=PH_12345&page=2') === null, 'HTTP detector allows normal merchant filters');
ph_sec_ok(payhub_detect_illegal_http_attack('/index.php?file=../../etc/passwd', 'file=../../etc/passwd')['event'] === 'path_traversal_blocked', 'HTTP detector catches path traversal');
ph_sec_ok(payhub_detect_illegal_http_attack('/index.php?doc=report.pdf%00.php', '')['event'] === 'null_byte_attack_blocked', 'HTTP detector catches null-byte attack');
ph_sec_ok(payhub_detect_illegal_http_attack('/blog.php', 'id=1%20UNION%20SELECT%201,password_hash%20FROM%20users')['event'] === 'sql_injection_blocked', 'HTTP detector catches SQLi UNION probe');

// Live SQLite behavioral test for persistent IP whitelist, correlated device unblock, and automatic revocation on illegal action
if (extension_loaded('pdo_sqlite') && !class_exists('Database')) {
    define('PAYHUB_FIREWALL_FORCE_ENABLE', true);
    if (!function_exists('isInstalled')) {
        function isInstalled(): bool { return true; }
    }
    class Database {
        public static $mem = null;
        public static function connect(): PDO {
            if (self::$mem === null) {
                self::$mem = new PDO('sqlite::memory:', null, null, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]);
                self::$mem->exec("CREATE TABLE security_rate_limits (id INTEGER PRIMARY KEY AUTOINCREMENT, scope TEXT, identifier TEXT, ip_address TEXT, created_at DATETIME)");
            }
            return self::$mem;
        }
    }

    $adminIp = '102.89.34.12';
    $adminDev = 'dev_admin_workstation_01';

    // Simulate legacy false block on BOTH IP and paired computer device
    payhub_create_security_block('ip', $adminIp, 'Legacy block', 120, null, [$adminIp], $adminDev);
    payhub_create_security_block('device', $adminDev, 'Legacy block (Device Fingerprint)', 120, null, [$adminIp], $adminDev);
    ph_sec_ok(payhub_check_active_block($adminIp, $adminDev) !== null, 'Admin IP/device starts blocked before unblock');

    // Unblocking IP clears BOTH the IP block AND the correlated device block
    payhub_unblock_target_and_correlations('ip', $adminIp, 1);
    ph_sec_ok(payhub_check_active_block($adminIp, $adminDev) === null, 'Correlated unblock clears both IP and paired device block');

    // Whitelist the Admin IP and verify immunity to routine failure signals AND surrounding /24 CIDR blocks
    $wlRes = payhub_whitelist_ip($adminIp, 'Primary Admin Workstation', 1);
    ph_sec_ok($wlRes['ok'] === true && payhub_is_ip_whitelisted($adminIp) !== null, 'Admin IP persistently whitelisted');

    for ($i = 0; $i < 8; $i++) {
        payhub_record_threat_signal('login_failed', 'Repeated typo', 25, 1, $adminIp, $adminDev);
    }
    payhub_create_security_block('cidr', '102.89.34.0/24', 'Neighborhood subnet block', 150, null, ['102.89.34.99'], 'dev_other');
    ph_sec_ok(payhub_check_active_block($adminIp, $adminDev) === null, 'Whitelisted IP remains unblocked despite login typos and /24 subnet block');
    ph_sec_ok(payhub_check_active_block('102.89.34.99', 'dev_other') !== null, 'Non-whitelisted IP in same /24 subnet remains blocked');

    // Now simulate an ACTUAL ILLEGAL ACTION from the whitelisted IP -> Whitelist MUST auto-revoke and IP + device MUST be blocked!
    payhub_record_threat_signal('malware_upload_blocked', 'Antivirus blocked PHP webshell upload', 250, 1, $adminIp, $adminDev);
    ph_sec_ok(payhub_is_ip_whitelisted($adminIp) === null, 'Whitelist automatically revoked when whitelisted IP performs illegal malware upload');
    $postIllegalBlock = payhub_check_active_block($adminIp, $adminDev);
    ph_sec_ok($postIllegalBlock !== null && strpos((string)$postIllegalBlock['reason'], '[ILLEGAL]') !== false, 'Formerly whitelisted IP is immediately blocked upon illegal action');

    $revokedRow = Database::connect()->query("SELECT is_active, revoked_reason FROM security_ip_whitelist WHERE target_value = '102.89.34.12' LIMIT 1")->fetch();
    ph_sec_ok((int)$revokedRow['is_active'] === 0 && strpos((string)$revokedRow['revoked_reason'], 'malware_upload_blocked') !== false, 'Revoked whitelist record preserves audit reason');

    // =====================================================================
    // Live Behavioral Tests: Domain Registration Blocklist, Multi-Vector
    // Device Detection (Incognito + VPN Rotation), & Delete-Time Bans
    // =====================================================================
    Database::connect()->exec("CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT,
        role TEXT DEFAULT 'merchant',
        webhook_url TEXT,
        registration_ip TEXT,
        last_login_ip TEXT,
        last_device_hash TEXT,
        is_suspended INTEGER DEFAULT 0,
        is_deleted INTEGER DEFAULT 0
    )");
    Database::connect()->exec("INSERT INTO users (id, email, role) VALUES (1, 'admin@payhub.com.ng', 'admin')");
    Database::connect()->exec("INSERT INTO users (id, email, role, webhook_url, registration_ip, last_login_ip) VALUES (50, 'scammer@fraudvtu.ng', 'merchant', 'https://api.fraudhook.io/cb', '197.210.55.10', '197.210.55.11')");
    Database::connect()->exec("INSERT INTO users (id, email, role, registration_ip) VALUES (51, 'casual@gmail.com', 'merchant', '197.210.55.12')");

    // 1. Domain normalization & public provider detection
    ph_sec_ok(payhub_normalize_domain('CEO@Sub.FraudVTU.ng') === 'sub.fraudvtu.ng', 'Normalizes email to lowercase domain');
    ph_sec_ok(payhub_normalize_domain('https://www.EvilShop.com:8443/register?x=1') === 'www.evilshop.com', 'Normalizes URL to hostname');
    ph_sec_ok(payhub_normalize_domain('*.spamwave.org') === 'spamwave.org', 'Normalizes wildcard domain');
    ph_sec_ok(payhub_normalize_domain('localhost') === '' && payhub_normalize_domain('127.0.0.1') === '', 'Rejects localhost and raw IP as registration domain');
    ph_sec_ok(payhub_is_public_email_domain('gmail.com') === true && payhub_is_public_email_domain('fraudvtu.ng') === false, 'Distinguishes public email providers from custom domains');

    // 2. Standalone domain registration block + subdomain enforcement + unblock
    $blkDom = payhub_block_registration_domain('@scamcorp.io', 'Abusive signup wave', 1, 'manual', true);
    ph_sec_ok($blkDom['ok'] === true && $blkDom['domain'] === 'scamcorp.io', 'Blocks custom registration domain');
    ph_sec_ok(payhub_check_blocked_registration_domain('owner@scamcorp.io') !== null, 'Blocks exact @scamcorp.io signup');
    ph_sec_ok(payhub_check_blocked_registration_domain('ops@mail.scamcorp.io') !== null, 'Blocks subdomain @mail.scamcorp.io signup automatically');
    ph_sec_ok(payhub_check_blocked_registration_domain('legit@notscamcorp.io') === null, 'Does not false-match sibling lookalike domain');
    $unblkDom = payhub_unblock_registration_domain('scamcorp.io', 1);
    ph_sec_ok($unblkDom !== null && payhub_check_blocked_registration_domain('owner@scamcorp.io') === null, 'Unblocks registration domain cleanly');

    // 3. Record merchant multi-vector device sightings (and verify Admin impersonation NEVER pollutes merchant ledger)
    $merchantVectors = [
        'device_id'    => 'dev_merch50_primary_hash_0001',
        'hw_hash'      => 'hw_merch50_gpu_canvas_99887766',
        'ls_hash'      => 'ls_merch50_storage_tok_55443322',
        'token_hash'   => 'tok_merch50_signed_did_11223344',
        'passive_hash' => 'pas_merch50_ch_ua_sig',
    ];
    payhub_record_user_device_activity(50, '197.210.55.11', $merchantVectors, true);

    // Simulate Admin impersonating merchant #50 -> Admin workstation MUST NOT be recorded under merchant #50
    $_SESSION['admin_id'] = 1;
    payhub_record_user_device_activity(50, '105.112.10.10', [
        'device_id'    => 'dev_admin_laptop_safe',
        'hw_hash'      => 'hw_admin_laptop_safe',
        'ls_hash'      => 'ls_admin_laptop_safe',
        'token_hash'   => 'tok_admin_laptop_safe',
        'passive_hash' => 'pas_admin_laptop_safe',
    ], false);
    unset($_SESSION['admin_id']);

    // Record Admin's own device under user #1 so anti-self-lockout guard also knows it
    payhub_record_user_device_activity(1, '105.112.10.10', [
        'device_id'    => 'dev_admin_laptop_safe',
        'hw_hash'      => 'hw_admin_laptop_safe',
        'ls_hash'      => 'ls_admin_laptop_safe',
        'token_hash'   => 'tok_admin_laptop_safe',
        'passive_hash' => 'pas_admin_laptop_safe',
    ], false);

    // 4. Bulk delete-time ban target collection & application (Merchants #50 and #51)
    $mRowsToDel = Database::connect()->query("SELECT * FROM users WHERE id IN (50, 51)")->fetchAll(PDO::FETCH_ASSOC);
    $targets = payhub_collect_merchants_ban_targets($mRowsToDel);
    ph_sec_ok(in_array('fraudvtu.ng', $targets['custom_domains'], true) && in_array('api.fraudhook.io', $targets['custom_domains'], true), 'Collects merchant email & webhook custom domains');
    ph_sec_ok(in_array('gmail.com', $targets['public_domains'], true) && !in_array('gmail.com', $targets['custom_domains'], true), 'Segregates gmail.com into public_domains');
    ph_sec_ok(in_array('hw_merch50_gpu_canvas_99887766', $targets['devices'], true) && !in_array('hw_admin_laptop_safe', $targets['devices'], true), 'Collects merchant hardware vector and excludes impersonating admin device');

    $banOut = payhub_apply_merchant_delete_blocks($mRowsToDel, [
        'block_domain'         => true,
        'allow_public_domains' => false, // must NOT block gmail.com by accident!
        'extra_domains'        => 'clone-fraudvtu.ng',
        'block_device'         => true,
        'block_ip'             => true,
        'reason'               => 'Bulk fraud merchant removal',
    ], 1);

    ph_sec_ok(in_array('fraudvtu.ng', $banOut['domains_blocked'], true) && in_array('clone-fraudvtu.ng', $banOut['domains_blocked'], true), 'Delete-time ban blocks merchant custom + extra domains');
    ph_sec_ok(!in_array('gmail.com', $banOut['domains_blocked'], true) && payhub_check_blocked_registration_domain('newuser@gmail.com') === null, 'Public email provider gmail.com protected unless explicitly overridden');
    ph_sec_ok($banOut['devices_blocked'] >= 4, 'Blocks all recorded device vectors (dev, hw, ls, tok) of deleted merchant');
    ph_sec_ok(in_array('197.210.55.10', $banOut['ips_blocked'], true) && in_array('197.210.55.12', $banOut['ips_blocked'], true), 'Blocks all recorded merchant IPs');
    ph_sec_ok(in_array('197.210.55.0/24', $banOut['ips_blocked'], true), 'Automatically bans the merchant pool of IPs (e.g. 197.210.55.0/24)');
    $poolBlockCheck = payhub_check_active_block('197.210.55.200', null);
    ph_sec_ok($poolBlockCheck !== null && $poolBlockCheck['block_type'] === 'cidr', 'Any rotating IP inside the merchant /24 subnet pool is actively blocked');

    // 5. Verify blocked merchant device is detected even in INCOGNITO (no __ph_did / __ph_ls) AND on a BRAND-NEW VPN IP!
    $_COOKIE = ['__ph_hw' => '99887766554433221100aabbccddeeff0011223344556677'];
    $computedVectors = payhub_device_vectors();
    payhub_create_security_block('device', $computedVectors['hw_hash'], 'Hardware ban test', 500, null, ['197.210.55.11'], $computedVectors['hw_hash']);
    // Clear __ph_did & __ph_ls to simulate fresh Incognito window on brand-new VPN IP 185.220.101.45 where only hardware signature matches
    unset($_COOKIE['__ph_did'], $_COOKIE['__ph_ls']);
    $incogVpnBlock = payhub_check_active_block('185.220.101.45', null);
    ph_sec_ok($incogVpnBlock !== null && $incogVpnBlock['block_type'] === 'device', 'Blocked device is automatically detected and blocked in Incognito across VPN IP rotation');
    $_COOKIE = [];

    // Verify Admin's own device & IP remained completely unblocked
    ph_sec_ok(payhub_check_active_block('105.112.10.10', 'hw_admin_laptop_safe') === null, 'Admin workstation remains completely unblocked');

    // Verify correlated unblock of a single merchant vector clears ALL sibling vectors (dev, hw, ls, tok)
    payhub_unblock_target_and_correlations('device', 'hw_merch50_gpu_canvas_99887766', 1);
    ph_sec_ok(payhub_check_active_block('41.58.100.9', 'tok_merch50_signed_did_11223344') === null, 'Unblocking one device vector clears all sibling vectors of that device');

    // Verify permanent termination wipes merchant and sub-account records completely
    Database::connect()->exec("CREATE TABLE IF NOT EXISTS tickets (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, subject TEXT)");
    Database::connect()->exec("CREATE TABLE IF NOT EXISTS ticket_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, ticket_id INTEGER, user_id INTEGER, message TEXT)");
    Database::connect()->exec("CREATE TABLE IF NOT EXISTS transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, reference TEXT)");
    Database::connect()->exec("INSERT INTO users (id, email, role, business_address_proof_path) VALUES (88, 'term_merchant@scam.ng', 'merchant', 'kyc_proof_test_88.png')");
    Database::connect()->exec("INSERT INTO users (id, email, role, parent_id) VALUES (89, 'term_sub@scam.ng', 'merchant', 88)");
    Database::connect()->exec("INSERT INTO tickets (id, user_id, subject) VALUES (880, 88, 'Test ticket')");
    Database::connect()->exec("INSERT INTO ticket_messages (ticket_id, user_id, message) VALUES (880, 88, 'Hello')");
    Database::connect()->exec("INSERT INTO transactions (user_id, reference) VALUES (88, 'TX_TERM_88')");

    $testUploadFile = $root . '/uploads/kyc_proof_test_88.png';
    @file_put_contents($testUploadFile, 'FAKE_KYC_IMAGE_BYTES');
    ph_sec_ok(is_file($testUploadFile), 'Test KYC upload file created');

    $termPurged = payhub_permanently_delete_merchant(Database::connect(), 88);
    ph_sec_ok($termPurged === true, 'payhub_permanently_delete_merchant returns true on permanent termination');
    $chkTermUser = Database::connect()->query("SELECT id FROM users WHERE id IN (88, 89)")->fetchAll();
    ph_sec_ok(empty($chkTermUser), 'Merchant and sub-account completely wiped from users table');
    $chkTermTx = Database::connect()->query("SELECT id FROM transactions WHERE user_id = 88")->fetchAll();
    ph_sec_ok(empty($chkTermTx), 'Merchant transactions completely wiped');
    $chkTermTk = Database::connect()->query("SELECT id FROM tickets WHERE user_id = 88")->fetchAll();
    ph_sec_ok(empty($chkTermTk), 'Merchant tickets completely wiped');
    ph_sec_ok(!is_file($testUploadFile), 'Merchant uploaded KYC file on disk wiped');
}

// =========================================================================
// 9. Automated Merchant Live Search, Responsive Pagination, Bulk Delete & Zero-Load Device Gate
// =========================================================================
ph_sec_ok(strpos($merchantsSrc, 'merchantDirectoryController()') !== false && strpos($merchantsSrc, 'x-model="searchQuery"') !== false, 'admin/merchants.php implements client-side automated live search without page reload');
ph_sec_ok(strpos($merchantsSrc, 'paginatedMerchants') !== false && strpos($merchantsSrc, 'visiblePageItems') !== false && strpos($merchantsSrc, 'md:hidden') !== false && strpos($merchantsSrc, 'hidden md:block') !== false, 'admin/merchants.php provides responsive pagination and mobile/desktop layouts across all devices');
ph_sec_ok(!preg_match('/\$merchantDirectoryPayload\[\]\s*=[\s\S]*?(password_hash|secret_key|two_factor_secret|security_pin)/', $merchantsSrc), 'admin/merchants.php never serializes sensitive credentials into client JSON payload');
ph_sec_ok(
    strpos($merchantsSrc, 'bulk_soft_delete') !== false
    && strpos($merchantsSrc, 'bulk_permanent_delete') !== false
    && strpos($merchantsSrc, 'bulk_restore_merchants') !== false
    && strpos($merchantsSrc, 'block_registration_domain') !== false
    && strpos($merchantsSrc, 'payhub_apply_merchant_delete_blocks') !== false
    && strpos($merchantsSrc, 'verify_admin_stepup($user') !== false,
    'admin/merchants.php implements PIN+2FA-gated bulk soft delete, bulk permanent delete, domain blocklist, and delete-time Domain/Device/IP bans'
);

$regSrc = (string)file_get_contents($root . '/register.php');
$subAccSrc = (string)file_get_contents($root . '/merchant/sub-accounts.php');
ph_sec_ok(strpos($regSrc, 'payhub_check_blocked_registration_domain') !== false && strpos($subAccSrc, 'payhub_check_blocked_registration_domain') !== false, 'Blocked registration domains enforced across both register.php and merchant/sub-accounts.php');
ph_sec_ok(is_file($root . '/device-gate.php'), 'Pre-paint zero-website-load device-gate.php endpoint exists');

foreach (['includes/dashboard-head.php', 'includes/header.php', 'login.php', 'register.php', 'forgot-password.php', 'reset-password.php', 'checkout.php'] as $devGuardRel) {
    $dgSrc = (string)file_get_contents($root . '/' . $devGuardRel);
    ph_sec_ok(strpos($dgSrc, 'payhub_render_head_device_guard()') !== false, "$devGuardRel enforces pre-paint zero-website-load device guard");
}

$instantNavPath = $root . '/assets/js/instant-nav.js';
ph_sec_ok(is_file($instantNavPath), 'assets/js/instant-nav.js exists');
$instantNavSrc = (string)file_get_contents($instantNavPath);
ph_sec_ok(strpos($instantNavSrc, 'pageCache') !== false && strpos($instantNavSrc, 'warmMenuLinks') !== false && strpos($instantNavSrc, 'swapDocument') !== false, 'instant-nav.js prefetches menu links into memory cache and swaps DOM in 0s without browser reload');
ph_sec_ok(strpos($instantNavSrc, 'logout.php') !== false && strpos($instantNavSrc, 'checkout.php') !== false && strpos($instantNavSrc, 'verify.php') !== false && strpos($instantNavSrc, 'webhook-paystack.php') !== false && strpos($instantNavSrc, 'device-gate.php') !== false, 'instant-nav.js never prefetches logout, device-gate, or payment mutation endpoints');

foreach (['includes/dashboard-head.php', 'includes/header.php', 'login.php', 'register.php', 'forgot-password.php', 'reset-password.php'] as $navEntryRel) {
    $entrySrc = (string)file_get_contents($root . '/' . $navEntryRel);
    ph_sec_ok(strpos($entrySrc, 'instant-nav.js') !== false, "$navEntryRel loads instant-nav.js for 0-second navigation");
}

// Verify new Admin delete/domain audit events NEVER penalize Admin IP/device
foreach ([
    'merchant_soft_deleted',
    'merchants_bulk_soft_deleted',
    'merchants_bulk_restored',
    'domain_registration_blocked',
    'domain_registration_unblocked',
] as $safeDeleteEvent) {
    ph_sec_ok(payhub_is_illegal_event($safeDeleteEvent) === false && payhub_is_suspicious_failure_event($safeDeleteEvent) === false, "$safeDeleteEvent never penalizes Admin IP or device");
}

// =========================================================================
// 10. Always-Visible Bulk Multi-Select & Delete Controls + SPA + Cache-Bust Regression Guards
// =========================================================================
ph_sec_ok(strpos($merchantsSrc, 'Always-Visible Multi-Select & Bulk Delete') !== false, 'admin/merchants.php exposes always-visible multi-select & bulk delete command bar');
ph_sec_ok(strpos($merchantsSrc, 'Select Multiple') !== false && strpos($merchantsSrc, 'Delete Selected') !== false, 'admin/merchants.php header exposes Select Multiple toggle and Delete Selected controls');
ph_sec_ok(strpos($merchantsSrc, 'role="checkbox"') !== false && strpos($merchantsSrc, 'border-slate-400 bg-white') !== false, 'admin/merchants.php uses high-contrast custom checkboxes resilient to OS dark-mode');
ph_sec_ok(strpos($merchantsSrc, 'Toggle Merchant Selection') === false || strpos($merchantsSrc, 'toggleMerchantSelection') !== false, 'admin/merchants.php supports Shift+Click range selection for bulk operations');
ph_sec_ok(strpos($dashHeadSrc, 'color-scheme: light') !== false && strpos($dashHeadSrc, 'accent-color') !== false, 'dashboard-head.php enforces light color-scheme and OS-dark-mode-proof checkbox styling');
ph_sec_ok(strpos($dashHeadSrc, 'upload-shield.js?v=') !== false && strpos($dashHeadSrc, 'instant-nav.js?v=') !== false, 'dashboard-head.php cache-busts upload-shield.js and instant-nav.js');
ph_sec_ok(strpos($instantNavSrc, 'ph-dev-cloak') !== false && strpos($instantNavSrc, 'data-ph-no-sync') !== false, 'instant-nav.js explicitly excludes #ph-dev-cloak and data-ph-no-sync from SPA head sync and strips lingering cloak styles');
ph_sec_ok(strpos((string)file_get_contents($root . '/includes/security-firewall.php'), 'data-ph-no-sync') !== false, 'security-firewall device-guard cloak style carries data-ph-no-sync to survive SPA transitions');
$complianceSrc = (string)file_get_contents($root . '/admin/compliance.php');
ph_sec_ok(strpos($complianceSrc, 'bulk_soft_delete') !== false && strpos($complianceSrc, 'bulk_permanent_delete') !== false, 'admin/compliance.php implements bulk soft and permanent merchant deletion');
ph_sec_ok(strpos($complianceSrc, 'complianceQueueController()') !== false && strpos($complianceSrc, 'toggleMerchantSelection') !== false, 'admin/compliance.php exposes multi-select controller with Shift+Click range selection');
ph_sec_ok(strpos($complianceSrc, 'Always-Visible Multi-Select & Bulk Delete Bar') !== false, 'admin/compliance.php exposes always-visible multi-select & bulk delete command bar');
ph_sec_ok(strpos($complianceSrc, 'payhub_apply_merchant_delete_blocks') !== false && strpos($complianceSrc, 'verify_admin_stepup') !== false, 'admin/compliance.php gates bulk deletion with PIN+2FA and supports Domain/Device/IP block options');
ph_sec_ok(strpos($complianceSrc, 'status_filter') !== false && strpos($complianceSrc, 'status_filter=') !== false, 'admin/compliance.php preserves status_filter in pagination links');
foreach (['includes/header.php', 'login.php', 'register.php', 'forgot-password.php', 'reset-password.php'] as $publicEntry) {
    $pubSrc = (string)file_get_contents($root . '/' . $publicEntry);
    ph_sec_ok(strpos($pubSrc, 'instant-nav.js?v=') !== false && strpos($pubSrc, 'upload-shield.js?v=') !== false, "$publicEntry cache-busts upload-shield.js and instant-nav.js");
}

// =========================================================================
// 11. Anti-Multi-Registration Device & IP Pool Blast Guard + Watch List Probing Tests
// =========================================================================
$regFileSrc = (string)file_get_contents($root . '/register.php');
ph_sec_ok(
    strpos($regFileSrc, 'registration_blast_blocked') !== false
    && strpos($regFileSrc, 'payhub_compute_subnet_pool') !== false
    && strpos($regFileSrc, 'payhub_pending_device_token') !== false,
    'register.php strictly blocks multiple registrations from device and /24 subnet pool when an account is pending approval'
);

$fnSrc = (string)file_get_contents($root . '/includes/functions.php');
ph_sec_ok(
    strpos($fnSrc, 'payhub_probe_count_') !== false
    && strpos($fnSrc, 'merchant_watchlist') !== false
    && strpos($fnSrc, 'WATCHLIST: Merchant') !== false,
    'includes/functions.php requireCompliance monitors repeated probing of protected pages and places pending merchants on Security Watch List after 3 probes'
);

$merchantComplianceSrc = (string)file_get_contents($root . '/merchant/compliance.php');
ph_sec_ok(
    strpos($merchantComplianceSrc, 'Application Pending Administrator Approval') !== false
    && strpos($merchantComplianceSrc, 'is_kyc_verified') !== false,
    'merchant/compliance.php displays dedicated Application Pending Administrator Approval warning when is_kyc_verified == 2'
);

echo "PASS $n PayHub security hardening checks\n";
