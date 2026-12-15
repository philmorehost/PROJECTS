<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Http\Controllers\AuthController;
use App\Http\Controllers\GatewayController;
use App\Http\Controllers\InstallController;
use App\Services\AccountSecurity;
use App\Services\LicenseService;
use App\Services\NotificationService;
use App\Support\Database;
use App\Support\Env;
use App\Support\Security;
use App\Support\Settings;

$passed = 0;
$failed = 0;
function upgrade_assert(string $name, bool $condition): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . " [upgrade] {$name}\n";
    $condition ? $passed++ : $failed++;
}

Env::setRuntime('DB_CONNECTION', 'pglite');
Env::setRuntime('DB_DATABASE', 'memory://');
$pdo = new PDO('pgsql:memory://', 'postgres', 'postgres', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
Database::setConnection($pdo);
Database::migrate($pdo);
Settings::set('security_schema_version', '1');
$pdo->exec('DROP TABLE merchant_kyc');
$pdo->exec('DROP TABLE security_challenges');
$pdo->exec('DROP TABLE user_security');
$pdo->exec('DROP TABLE chain_tx_claims');
$pdo->exec('ALTER TABLE invoices DROP COLUMN callback_token_hash');
$pdo->exec('ALTER TABLE invoices DROP COLUMN manual_review');
$pdo->exec('ALTER TABLE transactions DROP COLUMN gateway_amount_minor');
$pdo->exec('ALTER TABLE transactions DROP COLUMN gateway_currency');

// Simulate existing live users and API keys from a site installed before security enrollment.
$legacyKey = 'bp_live_' . str_repeat('a', 40);
$insert = $pdo->prepare('INSERT INTO users (name, email, password, role, status, api_key, webhook_secret, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
$insert->execute(['Legacy Admin', 'admin@old.example.com', Security::hashPassword('OldAdminPassword123!'), 'admin', 'active', null, null, bp_now(), bp_now()]);
$adminId = (int) $pdo->lastInsertId();
$insert->execute(['Legacy Merchant', 'merchant@old.example.com', Security::hashPassword('OldMerchantPassword123!'), 'merchant', 'active', $legacyKey, 'whsec_legacy', bp_now(), bp_now()]);
$merchantId = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO invoices (user_id, invoice_id, crypto_amount, fiat_amount, fiat_currency, currency, deposit_address, is_prefund, status)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$merchantId, 'INV-OLD-SHARED', '0.001', '10.00', 'USD', 'BTC',
    'bc1qoldunusedaddress', Database::boolVal(false, $pdo), 'pending']);
$pdo->prepare('INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, ?, ?, ?)')->execute([$merchantId, 'USD', '2.00', bp_now()]);
@file_put_contents(BP_STORAGE . '/installed', '{}');
$_SERVER['HTTP_HOST'] = 'old.example.com';
$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
$_SESSION = [];
Database::setConnection($pdo); // reset per-process schema cache
Database::ensureSecuritySchema($pdo);
$version = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'security_schema_version'")->fetchColumn();
$column = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_name = 'invoices' AND column_name = 'callback_token_hash'")->fetchColumn();
$manualColumn = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_name = 'invoices' AND column_name = 'manual_review'")->fetchColumn();
$claimTable = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_name = 'chain_tx_claims'")->fetchColumn();
$minorColumn = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_name = 'transactions' AND column_name = 'gateway_amount_minor'")->fetchColumn();
$providerAccountsTable = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_name = 'provider_accounts'")->fetchColumn();
$admin = $pdo->query("SELECT * FROM users WHERE role = 'admin' LIMIT 1")->fetch();
$merchant = $pdo->query("SELECT * FROM users WHERE role = 'merchant' LIMIT 1")->fetch();
upgrade_assert('Existing database adds security/KYC tables, payment claims, and safe-review columns',
    in_array($version, ['6', '7'], true) && $column === 'callback_token_hash' && $manualColumn === 'manual_review'
    && $claimTable === 'chain_tx_claims' && $minorColumn === 'gateway_amount_minor'
    && $providerAccountsTable === 'provider_accounts'
    && AccountSecurity::record($adminId) === null
    && (bool) $pdo->query("SELECT manual_review FROM invoices WHERE invoice_id = 'INV-OLD-SHARED'")->fetchColumn());
upgrade_assert('Existing live API key cannot use gateway without account security',
    !AccountSecurity::gatewayReady($merchant) && $merchant['api_key'] === $legacyKey);

$lastCode = '';
NotificationService::setImmediateTransport(static function (string $to, string $subject, string $body) use (&$lastCode): bool {
    if (preg_match('/\b([0-9]{6})\b/', $body, $matches)) {
        $lastCode = $matches[1];
    }
    return true;
});
$auth = new AuthController();
$login = $auth->login(['email' => 'admin@old.example.com', 'password' => 'OldAdminPassword123!']);
upgrade_assert('Legacy admin password reaches restricted onboarding rather than dashboard',
    $login['ok'] && $login['redirect'] === bp_url('onboarding') && !AccountSecurity::gatewayReady($admin));
$secret = AccountSecurity::beginEnrollment($admin);
$authenticatorCode = AccountSecurity::totp($secret, time());
$withoutEmail = AccountSecurity::enroll($admin, '684219', 'totp', '', $authenticatorCode);
upgrade_assert('Legacy admin cannot seize a new authenticator without verifying existing email',
    !$withoutEmail['ok'] && !AccountSecurity::configured($admin));
$sender = 'security@old.example.com';
$sent = AccountSecurity::sendEmailCode($admin, 'verify_email', $sender);
$enrolled = AccountSecurity::enroll($admin, '684219', 'totp', $lastCode, $authenticatorCode);
upgrade_assert('Legacy admin verifies original email and activates TOTP/PIN and usable sender',
    $sent['ok'] && $enrolled['ok'] && AccountSecurity::gatewayReady($admin)
    && Settings::get('mail_from_address') === $sender);

AccountSecurity::clearUnlock();
for ($i = 0; $i < 5; $i++) {
    AccountSecurity::verifyFactor($admin, 'wrongpin', $authenticatorCode, 'stepup');
}
AccountSecurity::markUnlocked($adminId); // simulate an older session that was still unlocked
$locked = AccountSecurity::record($adminId);
upgrade_assert('Repeated PIN failures lock all existing step-up sessions for 15 minutes',
    !AccountSecurity::isUnlocked($admin) && strtotime((string) $locked['locked_until'] . ' UTC') > time());

Settings::set('kyc_enabled', '1');
$_SESSION['bp_user_id'] = $merchantId;
$merchantLogin = $auth->login(['email' => 'merchant@old.example.com', 'password' => 'OldMerchantPassword123!']);
$merchantCode = AccountSecurity::sendEmailCode($merchant, 'verify_email');
$merchantEnroll = AccountSecurity::enroll($merchant, '862495', 'email', $lastCode, '');
upgrade_assert('Legacy merchant key still cannot create invoices until KYC approval',
    $merchantLogin['ok'] && $merchantCode['ok'] && $merchantEnroll['ok']
    && !AccountSecurity::gatewayReady($merchant)
    && !(new GatewayController())->createInvoice($merchantId, ['amount' => 10, 'currency' => 'BTC'], false)['ok']);

// ── Admin Self-Unblock with Security PIN + Google Auth / Email OTP ──
$testAdminIp = '203.0.113.88';
$_SERVER['REMOTE_ADDR'] = $testAdminIp;
BruteForceProtection::blockIp($testAdminIp, '1_day', 'Automated test firewall block');
$pdo->prepare("UPDATE users SET status = 'locked', failed_login_attempts = 6 WHERE id = ?")->execute([$adminId]);

// Non-admin cannot self-unblock
$failMerchant = $auth->selfUnblock([
    'email'         => 'merchant@old.example.com',
    'password'      => 'OldMerchantPassword123!',
    'security_pin'  => '862495',
    'security_code' => '123456',
]);
upgrade_assert('Non-admin user cannot use self-unblock endpoint',
    !$failMerchant['ok'] && str_contains($failMerchant['error'] ?? '', 'reserved for system administrators'));

// Admin with wrong PIN is rejected
$failPin = $auth->selfUnblock([
    'email'         => 'admin@old.example.com',
    'password'      => 'OldAdminPassword123!',
    'security_pin'  => '000000',
    'security_code' => '123456',
]);
upgrade_assert('Admin self-unblock strictly rejects incorrect Security PIN',
    !$failPin['ok'] && str_contains($failPin['error'] ?? '', 'Invalid Security PIN'));

// Admin can send Email OTP for unblock
$otpSendRes = $auth->sendUnblockOtp('admin@old.example.com', 'OldAdminPassword123!');
upgrade_assert('Admin can request email OTP code for self-unblocking',
    $otpSendRes['ok'] && $lastCode !== '');

// Admin self-unblock succeeds with Security PIN + Email OTP
$unblockOtpRes = $auth->selfUnblock([
    'email'         => 'admin@old.example.com',
    'password'      => 'OldAdminPassword123!',
    'security_pin'  => '684219',
    'security_code' => $lastCode,
]);
$freshAdm = $pdo->query("SELECT status, failed_login_attempts FROM users WHERE id = {$adminId}")->fetch();
$ipRule = $pdo->query("SELECT rule_type FROM ip_firewall WHERE ip_address = '{$testAdminIp}'")->fetchColumn();

upgrade_assert('Admin self-unblock with Security PIN + Email OTP restores account to active and whitelists IP',
    $unblockOtpRes['ok'] === true
    && ($freshAdm['status'] ?? '') === 'active'
    && (int) ($freshAdm['failed_login_attempts'] ?? 1) === 0
    && $ipRule === 'whitelist'
    && AccountSecurity::isUnlocked($admin));

// Admin self-unblock also succeeds with Google Authenticator (TOTP)
BruteForceProtection::blockIp($testAdminIp, '1_day', 'Second block test');
$adminTotpSecret = PrivateCrypto::decrypt((string) AccountSecurity::record($adminId)['totp_secret'], 'totp:' . $adminId);
$liveTotpCode = AccountSecurity::totp($adminTotpSecret, time());
$unblockTotpRes = $auth->selfUnblock([
    'email'         => 'admin@old.example.com',
    'password'      => 'OldAdminPassword123!',
    'security_pin'  => '684219',
    'security_code' => $liveTotpCode,
]);
$freshIpRule = $pdo->query("SELECT rule_type FROM ip_firewall WHERE ip_address = '{$testAdminIp}'")->fetchColumn();
upgrade_assert('Admin self-unblock succeeds with live Google Authenticator TOTP code',
    $unblockTotpRes['ok'] === true && $freshIpRule === 'whitelist');

echo sprintf("\nSecurity Upgrade Summary: %d passed, %d failed\n", $passed, $failed);
if ($failed) { exit(1); }
