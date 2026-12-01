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

echo "PASS $n PayHub security hardening checks\n";
