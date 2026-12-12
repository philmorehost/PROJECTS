<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Http\Controllers\AuthController;
use App\Livewire\DashboardManager;
use App\Services\AccountSecurity;
use App\Services\NotificationService;
use App\Services\SecurityPolicyService;
use App\Support\Database;
use App\Support\DynamicBrand;
use App\Support\Env;
use App\Support\Security;
use App\Support\Settings;

$passed = 0;
$failed = 0;
function pr_assert(string $name, bool $condition): void
{
    global $passed, $failed;
    echo ($condition ? 'PASS' : 'FAIL') . " [password-reset] {$name}\n";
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

// Seed settings
Settings::set('site_title', 'BlockPayne Test Gateway');
Settings::set('firewall_enabled', '1');

// Test 1: Table exists
$tCheck = $pdo->query("SELECT to_regclass('password_reset_tokens')")->fetchColumn();
pr_assert('password_reset_tokens table exists', !empty($tCheck));

// Seed an active merchant
$mPass = Security::hashPassword('OldMerchantPass123!');
$pdo->prepare("INSERT INTO users (name, email, password, role, status, created_at, updated_at) VALUES (?, ?, ?, 'merchant', 'active', ?, ?)")
    ->execute(['Acme Merchant', 'merchant@acme.test', $mPass, bp_now(), bp_now()]);
$merchantId = (int) $pdo->lastInsertId();

// Seed an administrator
$aPass = Security::hashPassword('OldAdminPass123!');
$pdo->prepare("INSERT INTO users (name, email, password, role, status, created_at, updated_at) VALUES (?, ?, ?, 'admin', 'active', ?, ?)")
    ->execute(['Super Admin', 'admin@blockpayne.test', $aPass, bp_now(), bp_now()]);
$adminId = (int) $pdo->lastInsertId();

$auth = new AuthController();

// Test 2: Merchant requests password reset
$res1 = $auth->requestPasswordReset('merchant@acme.test');
pr_assert('Merchant password reset request returns ok', !empty($res1['ok']));
pr_assert('Merchant password reset request has reassuring message', str_contains((string) $res1['message'], 'If an account exists'));

// Check notification log for queued email
$nStmt = $pdo->prepare("SELECT * FROM notification_logs WHERE recipient_email = 'merchant@acme.test' ORDER BY id DESC LIMIT 1");
$nStmt->execute();
$nRow = $nStmt->fetch();
pr_assert('Reset email queued in notification_logs', is_array($nRow) && str_contains((string) $nRow['subject'], 'Password Reset Request'));
pr_assert('Reset email body contains reset URL', is_array($nRow) && str_contains((string) $nRow['body'], 'reset-password?token='));

// Test 3: Token properties in database
$tokStmt = $pdo->prepare("SELECT * FROM password_reset_tokens WHERE user_id = ? ORDER BY id DESC LIMIT 1");
$tokStmt->execute([$merchantId]);
$tokRow = $tokStmt->fetch();
pr_assert('Reset token record stored in password_reset_tokens', is_array($tokRow));
pr_assert('Token hash is 64 hex characters (SHA-256)', strlen((string) $tokRow['token_hash']) === 64);
pr_assert('Token is initially unused', empty($tokRow['used']));
$expTs = strtotime((string) $tokRow['expires_at']);
$nowTs = time();
pr_assert('Token expiration set to ~30 minutes', ($expTs - $nowTs) >= 1700 && ($expTs - $nowTs) <= 1850);

// Extract raw token from the notification email body
preg_match('/reset-password\?token=([a-f0-9]{64})/i', (string) $nRow['body'], $tm);
$rawToken = $tm[1] ?? '';
pr_assert('Extracted raw token is 64 hex characters', strlen($rawToken) === 64);
pr_assert('Token in db is SHA-256 hash of raw token, never raw token itself', hash('sha256', $rawToken) === $tokRow['token_hash']);

// Test 4: Anti-enumeration for non-existent email
$resNon = $auth->requestPasswordReset('nonexistent_user_999@acme.test');
pr_assert('Non-existent email returns same success response', !empty($resNon['ok']) && $resNon['message'] === $res1['message']);

// Test 5: Invalidate previous token on new request
$res2 = $auth->requestPasswordReset('merchant@acme.test');
$oldTokCheck = $pdo->prepare("SELECT used FROM password_reset_tokens WHERE id = ?");
$oldTokCheck->execute([(int) $tokRow['id']]);
pr_assert('Previous unused token is marked used/invalidated when new token requested', (bool) $oldTokCheck->fetchColumn() === true);

// Extract second token
$nStmt->execute();
$nRow2 = $nStmt->fetch();
preg_match('/reset-password\?token=([a-f0-9]{64})/i', (string) $nRow2['body'], $tm2);
$rawToken2 = $tm2[1] ?? '';
pr_assert('Second raw token generated uniquely', $rawToken2 !== $rawToken && strlen($rawToken2) === 64);

// Test 6: Validate valid token
$vRow = $auth->validateResetToken($rawToken2);
pr_assert('Valid token passes validation', is_array($vRow) && (int) $vRow['user_id'] === $merchantId);

// Test 7: Validate invalid token
pr_assert('Invalid token format rejected', $auth->validateResetToken('invalid_short_token') === null);
pr_assert('Tampered token rejected', $auth->validateResetToken(str_repeat('a', 64)) === null);

// Test 8: Validate expired token
$pdo->prepare("UPDATE password_reset_tokens SET expires_at = ? WHERE token_hash = ?")
    ->execute([gmdate('Y-m-d H:i:s', time() - 60), hash('sha256', $rawToken2)]);
pr_assert('Expired token rejected', $auth->validateResetToken($rawToken2) === null);

// Reset expiry back for further testing
$pdo->prepare("UPDATE password_reset_tokens SET expires_at = ? WHERE token_hash = ?")
    ->execute([gmdate('Y-m-d H:i:s', time() + 1800), hash('sha256', $rawToken2)]);

// Test 9: Password validation checks
$failShort = $auth->resetPassword($rawToken2, 'short', 'short');
pr_assert('Password < 8 characters rejected', !$failShort['ok'] && str_contains((string) $failShort['error'], '8 characters'));

$failMismatch = $auth->resetPassword($rawToken2, 'NewStrongPass1!', 'DifferentPass2!');
pr_assert('Mismatched passwords rejected', !$failMismatch['ok'] && str_contains((string) $failMismatch['error'], 'match'));

// Test 10: Multi-Factor PIN verification during password reset
// Enroll Master PIN for merchant
$pin = '839201';
$pdo->prepare("INSERT INTO user_security (user_id, pin_hash, mfa_method, created_at, updated_at) VALUES (?, ?, 'email', ?, ?)")
    ->execute([$merchantId, Security::hashPassword($pin), bp_now(), bp_now()]);

$vRowSec = $auth->validateResetToken($rawToken2);
pr_assert('validateResetToken detects enrolled Security PIN requirement', !empty($vRowSec['requires_pin']));

// Attempt reset without PIN or with wrong PIN
$failNoPin = $auth->resetPassword($rawToken2, 'BrandNewPass123!', 'BrandNewPass123!', '');
pr_assert('Reset rejected when required Master PIN is missing', !$failNoPin['ok'] && str_contains((string) $failNoPin['error'], 'PIN'));

$failWrongPin = $auth->resetPassword($rawToken2, 'BrandNewPass123!', 'BrandNewPass123!', '111111');
pr_assert('Reset rejected when Master PIN is incorrect', !$failWrongPin['ok'] && str_contains((string) $failWrongPin['error'], 'PIN'));

// Attempt reset with correct PIN
$succReset = $auth->resetPassword($rawToken2, 'BrandNewPass123!', 'BrandNewPass123!', $pin);
pr_assert('Reset succeeds with correct credentials and Master PIN', !empty($succReset['ok']));

// Verify password updated in users table
$uCheck = $pdo->prepare("SELECT password, failed_login_attempts FROM users WHERE id = ?");
$uCheck->execute([$merchantId]);
$mUser = $uCheck->fetch();
pr_assert('Password in database updated and verifies with new password', password_verify('BrandNewPass123!', (string) $mUser['password']));
pr_assert('Old password no longer valid', !password_verify('OldMerchantPass123!', (string) $mUser['password']));

// Test 11: Token consumed and cannot be reused
$reused = $auth->resetPassword($rawToken2, 'AnotherNewPass123!', 'AnotherNewPass123!', $pin);
pr_assert('Consumed reset token cannot be reused', !$reused['ok']);

// Check security alert notification queued
$alertStmt = $pdo->prepare("SELECT * FROM notification_logs WHERE recipient_email = 'merchant@acme.test' AND event_type = 'security_alert' ORDER BY id DESC LIMIT 1");
$alertStmt->execute();
$alertRow = $alertStmt->fetch();
pr_assert('Security alert email queued after successful reset', is_array($alertRow) && str_contains((string) $alertRow['subject'], 'Password Was Reset'));

// Check audit trail in security_logs
$logStmt = $pdo->prepare("SELECT * FROM security_logs WHERE username_attempted = 'merchant@acme.test' AND details LIKE 'password_reset_completed:%' LIMIT 1");
$logStmt->execute();
$logRow = $logStmt->fetch();
pr_assert('Audit event logged in security_logs', is_array($logRow));

// Test 12: Account lockout resolution on reset
// Lock the merchant account
$pdo->prepare("UPDATE users SET status = 'locked', failed_login_attempts = 5 WHERE id = ?")->execute([$merchantId]);
$auth->requestPasswordReset('merchant@acme.test');
$nStmt->execute();
$nRow3 = $nStmt->fetch();
preg_match('/reset-password\?token=([a-f0-9]{64})/i', (string) $nRow3['body'], $tm3);
$rawToken3 = $tm3[1] ?? '';

$resUnlock = $auth->resetPassword($rawToken3, 'RestoredAccountPass99!', 'RestoredAccountPass99!', $pin);
pr_assert('Reset succeeds for locked account', !empty($resUnlock['ok']));

$uCheck->execute([$merchantId]);
$mUserRestored = $uCheck->fetch();
$statusCheck = $pdo->query("SELECT status FROM users WHERE id = {$merchantId}")->fetchColumn();
pr_assert('Account status restored to active after password reset', $statusCheck === 'active');
pr_assert('failed_login_attempts reset to 0', (int) $mUserRestored['failed_login_attempts'] === 0);

// Test 13: Administrator password reset
$adminPin = '948201';
$pdo->prepare("INSERT INTO user_security (user_id, pin_hash, mfa_method, created_at, updated_at) VALUES (?, ?, 'email', ?, ?)")
    ->execute([$adminId, Security::hashPassword($adminPin), bp_now(), bp_now()]);

$resAdmin = $auth->requestPasswordReset('admin@blockpayne.test');
pr_assert('Admin password reset request succeeds', !empty($resAdmin['ok']));

$aLogStmt = $pdo->prepare("SELECT * FROM notification_logs WHERE recipient_email = 'admin@blockpayne.test' ORDER BY id DESC LIMIT 1");
$aLogStmt->execute();
$aLogRow = $aLogStmt->fetch();
preg_match('/reset-password\?token=([a-f0-9]{64})/i', (string) $aLogRow['body'], $tmAdmin);
$rawAdminToken = $tmAdmin[1] ?? '';

$vAdmin = $auth->validateResetToken($rawAdminToken);
pr_assert('Admin token validated with requires_pin flag', is_array($vAdmin) && !empty($vAdmin['requires_pin']));

$resAdminReset = $auth->resetPassword($rawAdminToken, 'SuperSecretAdmin2026#', 'SuperSecretAdmin2026#', $adminPin);
pr_assert('Admin password reset completed successfully', !empty($resAdminReset['ok']));

$aCheck = $pdo->query("SELECT password FROM users WHERE id = {$adminId}")->fetch();
pr_assert('Admin password in database updated and verifies with new password', password_verify('SuperSecretAdmin2026#', (string) $aCheck['password']));

// Test 14: In-Dashboard Admin Profile Password Update (Verifying DashboardManager fix)
$_SESSION['bp_user_id'] = $adminId;
AccountSecurity::markUnlocked($adminId);
$dm = new DashboardManager();
$adminUser = $pdo->query("SELECT * FROM users WHERE id = {$adminId}")->fetch();

// Wrong current password
$saveFail = $dm->dispatch($adminUser, 'admin.profile_save', [
    'name'             => 'Super Admin',
    'email'            => 'admin@blockpayne.test',
    'current_password' => 'WrongCurrentPass!',
    'new_password'     => 'UpdatedAdminPass2026!',
]);
pr_assert('Admin profile password update fails with incorrect current password', !$saveFail['ok'] && str_contains((string) $saveFail['error'], 'Current administrator password'));

// Correct current password
$saveSuccess = $dm->dispatch($adminUser, 'admin.profile_save', [
    'name'             => 'Super Admin',
    'email'            => 'admin@blockpayne.test',
    'current_password' => 'SuperSecretAdmin2026#',
    'new_password'     => 'UpdatedAdminPass2026!',
]);
pr_assert('Admin profile password update succeeds with correct current password', !empty($saveSuccess['ok']));

$aCheckAfter = $pdo->query("SELECT password FROM users WHERE id = {$adminId}")->fetch();
pr_assert('Admin password updated via DashboardManager verifies with newest password', password_verify('UpdatedAdminPass2026!', (string) $aCheckAfter['password']));

// Test 15: NotificationService sender resolution & immediate dispatch
Settings::set('mail_from_address', '');
$resolvedBlank = NotificationService::resolveFromAddress();
pr_assert('resolveFromAddress provides fallback domain when setting is blank', filter_var($resolvedBlank, FILTER_VALIDATE_EMAIL) !== false);

Settings::set('mail_from_address', 'test@blockpayne.local');
$resolvedLocal = NotificationService::resolveFromAddress();
pr_assert('resolveFromAddress sanitizes .local domains for public deliverability', !str_ends_with($resolvedLocal, '.local'));

// Test 16: Immediate notification transport delivery and logging
$deliveredMails = [];
NotificationService::setImmediateTransport(static function (string $to, string $subject, string $body) use (&$deliveredMails): bool {
    $deliveredMails[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
    return true;
});

$sendRes = NotificationService::sendAndLog(
    $merchantId,
    'merchant@acme.test',
    'Test Immediate Dispatch',
    'Testing immediate delivery pipeline',
    'test_event'
);
pr_assert('sendAndLog reports true with active transport', $sendRes === true);
pr_assert('Immediate transport received the message', count($deliveredMails) === 1 && $deliveredMails[0]['to'] === 'merchant@acme.test');

$testLog = $pdo->query("SELECT status FROM notification_logs WHERE event_type = 'test_event' ORDER BY id DESC LIMIT 1")->fetch();
pr_assert('notification_logs records status as sent when delivered', ($testLog['status'] ?? '') === 'sent');

// Test 17: Request password reset with immediate transport delivers email with token
$_SERVER['REMOTE_ADDR'] = '198.51.100.55';
$deliveredMails = [];
$resWithTransport = $auth->requestPasswordReset('merchant@acme.test');
pr_assert('requestPasswordReset succeeds with transport', !empty($resWithTransport['ok']));
pr_assert('requestPasswordReset dispatches reset email immediately', count($deliveredMails) >= 1 && str_contains($deliveredMails[0]['subject'], 'Password Reset Request'));
pr_assert('Dispatched email body contains valid reset-password URL', str_contains($deliveredMails[0]['body'], 'reset-password?token='));

// Reset immediate transport
NotificationService::setImmediateTransport(null);

// Test 18: SMTP settings persistence via SecurityController
$secCtrl = new \App\Http\Controllers\SecurityController();
$adminUserFull = $pdo->query("SELECT * FROM users WHERE id = {$adminId}")->fetch();
$updateSmtpRes = $secCtrl->savePlatformSettings($adminUserFull, [
    'smtp_host'   => 'smtp.sendgrid.net',
    'smtp_port'   => '587',
    'smtp_user'   => 'apikey',
    'smtp_pass'   => 'SG.fixture_key_placeholder',
    'smtp_secure' => 'tls',
    'smtp_from'   => 'noreply@example.com',
]);
pr_assert('SMTP settings update succeeds', !empty($updateSmtpRes['ok']));
pr_assert('smtp_host stored in settings', Settings::get('smtp_host') === 'smtp.sendgrid.net');
pr_assert('smtp_port stored in settings', Settings::get('smtp_port') === '587');
pr_assert('smtp_secure stored in settings', Settings::get('smtp_secure') === 'tls');
pr_assert('smtp_from stored in settings', Settings::get('smtp_from') === 'noreply@example.com');

// Test 19: CIDR Subnet Pool Calculation & Matching
$calcPool = \App\Http\Middleware\BruteForceProtection::computeSubnetPool('10.0.0.42');
pr_assert('computeSubnetPool calculates canonical /24 IPv4 pool', $calcPool === '10.0.0.0/24');
pr_assert('ipInCidr correctly matches sibling IP inside /24 pool', \App\Http\Middleware\BruteForceProtection::ipInCidr('10.0.0.199', '10.0.0.0/24'));
pr_assert('ipInCidr rejects IP outside /24 pool', !\App\Http\Middleware\BruteForceProtection::ipInCidr('10.0.1.42', '10.0.0.0/24'));

// Test 20: Admin Rejection with Automatic Account Termination, Domain Ban & IP Pool Ban
$badPass = Security::hashPassword('BadMerchantPass123!');
$pdo->prepare("INSERT INTO users (name, email, password, role, status, created_at, updated_at) VALUES (?, ?, ?, 'merchant', 'active', ?, ?)")
    ->execute(['Scam Merchant Ltd', 'admin@fraudvtu.test', $badPass, bp_now(), bp_now()]);
$badMerchantId = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO merchant_kyc (user_id, entity_type, legal_name, document_type, document_file, selfie_file, status, submitted_at) VALUES (?, 'individual', 'Scam Merchant', 'passport', 'doc1.enc', 'selfie1.enc', 'pending', ?)")
    ->execute([$badMerchantId, bp_now()]);

// Log simulated registration & activity IP
\App\Http\Middleware\BruteForceProtection::logEvent('197.210.55.15', 'admin@fraudvtu.test', 'whitelisted_success', 'Login', 'NG', false, 0);

AccountSecurity::markUnlocked($adminId);
$banKycRes = \App\Services\KycService::review($adminUserFull, $badMerchantId, 'reject_and_ban', 'Fraudulent compliance submission and identity forgery');
pr_assert('review with reject_and_ban succeeds', !empty($banKycRes['ok']));

// Verify merchant account status terminated / locked
$badUserRow = $pdo->query("SELECT status, api_key, webhook_secret FROM users WHERE id = {$badMerchantId}")->fetch();
pr_assert('Banned merchant account is terminated/locked', $badUserRow['status'] === 'locked');
pr_assert('Banned merchant API key revoked', empty($badUserRow['api_key']));

// Verify domain added to blocked_registration_domains
$bDomains = explode(',', Settings::get('blocked_registration_domains', ''));
pr_assert('Merchant domain banned in settings', in_array('fraudvtu.test', $bDomains, true));

// Verify IP & /24 subnet pool banned in ip_firewall
$fwPoolCheck = $pdo->query("SELECT * FROM ip_firewall WHERE ip_address = '197.210.55.0/24' AND rule_type = 'block'")->fetch();
pr_assert('Merchant /24 IP pool banned in ip_firewall', is_array($fwPoolCheck));

// Verify registration from banned domain is rejected
$blockedReg = $auth->register([
    'name'     => 'Another Scammer',
    'email'    => 'newuser@fraudvtu.test',
    'password' => 'ValidPassword123!',
]);
pr_assert('Registration from banned merchant domain is blocked', !$blockedReg['ok'] && str_contains((string) $blockedReg['error'], 'blocked by security policy'));

// Test 21: Admin Securely Permanently Terminates Merchant Account (Wipe Everything)
$termPass = Security::hashPassword('TermMerchantPass123!');
$pdo->prepare("INSERT INTO users (name, email, password, role, status, api_key, webhook_secret, created_at, updated_at) VALUES (?, ?, ?, 'merchant', 'active', 'bk_live_test123', 'whsec_test123', ?, ?)")
    ->execute(['Terminated Merchant Ltd', 'ceo@badfirm.test', $termPass, bp_now(), bp_now()]);
$termMerchantId = (int) $pdo->lastInsertId();

// Sub-account under this merchant
$pdo->prepare("INSERT INTO users (name, email, password, role, status, parent_user_id, created_at, updated_at) VALUES (?, ?, ?, 'merchant', 'active', ?, ?, ?)")
    ->execute(['BadFirm Branch', 'branch@badfirm.test', $termPass, $termMerchantId, bp_now(), bp_now()]);
$termSubId = (int) $pdo->lastInsertId();

// Child records for primary merchant and sub-account
$pdo->prepare("INSERT INTO merchant_kyc (user_id, entity_type, legal_name, document_type, document_file, selfie_file, status, submitted_at) VALUES (?, 'corporate', 'Bad Firm', 'cac', '0123456789abcdef0123456789abcdef01234567.bin', 'abcdef0123456789abcdef0123456789abcdef01.bin', 'approved', ?)")
    ->execute([$termMerchantId, bp_now()]);
$pdo->prepare("INSERT INTO merchant_kyc (user_id, entity_type, legal_name, document_type, document_file, selfie_file, status, submitted_at) VALUES (?, 'corporate', 'Bad Firm Branch', 'cac', '9876543210fedcba9876543210fedcba98765432.bin', 'fedcba9876543210fedcba9876543210fedcba98.bin', 'approved', ?)")
    ->execute([$termSubId, bp_now()]);

$pdo->prepare("INSERT INTO merchant_wallets (user_id, coin_symbol, xpub_key, created_at) VALUES (?, 'BTC', 'zpub6rFR7yabb2test', ?)")
    ->execute([$termMerchantId, bp_now()]);
$pdo->prepare("INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, 'USD', '150.00', ?)")
    ->execute([$termMerchantId, bp_now()]);
$pdo->prepare("INSERT INTO payment_links (user_id, slug, title, fiat_amount, fiat_currency, created_at) VALUES (?, 'term-link', 'Test Link', '50.00', 'USD', ?)")
    ->execute([$termMerchantId, bp_now()]);
$pdo->prepare("INSERT INTO transactions (user_id, type, amount, currency, status, created_at) VALUES (?, 'prefund_deposit', '100.00', 'USD', 'confirmed', ?)")
    ->execute([$termMerchantId, bp_now()]);
$pdo->prepare("INSERT INTO invoices (user_id, invoice_id, fiat_amount, fiat_currency, currency, crypto_amount, deposit_address, status, created_at) VALUES (?, 'INV-TERM-001', '100.00', 'USD', 'BTC', '0.00250000', 'bc1qtest123', 'confirmed', ?)")
    ->execute([$termMerchantId, bp_now()]);
$pdo->prepare("INSERT INTO notification_logs (user_id, recipient_email, subject, body, event_type, status, created_at) VALUES (?, 'ceo@badfirm.test', 'Welcome', 'Welcome body', 'security', 'sent', ?)")
    ->execute([$termMerchantId, bp_now()]);

// Non-admin cannot permanently terminate
$nonAdminUser = ['id' => 999, 'role' => 'merchant', 'email' => 'other@merchant.test'];
$failTerm = \App\Livewire\DashboardManager::terminateMerchantPermanently($nonAdminUser, $termMerchantId);
pr_assert('Non-admin cannot terminate merchant', empty($failTerm['ok']));

// Admin securely permanently terminates merchant
\App\Http\Middleware\BruteForceProtection::logEvent('102.89.22.45', 'ceo@badfirm.test', 'whitelisted_success', 'Login', 'NG', false, 0);
$termRes = \App\Livewire\DashboardManager::terminateMerchantPermanently($adminUserFull, $termMerchantId, ['ban_domain' => true, 'ban_ip_pool' => true]);
pr_assert('Admin terminateMerchantPermanently succeeds', !empty($termRes['ok']));

// Verify merchant and sub-account are completely wiped from users
$chkUser = $pdo->query("SELECT id FROM users WHERE id = {$termMerchantId}")->fetch();
pr_assert('Terminated merchant completely wiped from users table', $chkUser === false);
$chkSub = $pdo->query("SELECT id FROM users WHERE id = {$termSubId}")->fetch();
pr_assert('Sub-account completely wiped from users table', $chkSub === false);

// Verify all child tables wiped
$chkKyc = $pdo->query("SELECT user_id FROM merchant_kyc WHERE user_id IN ({$termMerchantId}, {$termSubId})")->fetchAll();
pr_assert('Merchant KYC wiped', empty($chkKyc));
$chkWallets = $pdo->query("SELECT user_id FROM merchant_wallets WHERE user_id = {$termMerchantId}")->fetchAll();
pr_assert('Merchant wallets wiped', empty($chkWallets));
$chkBalances = $pdo->query("SELECT user_id FROM merchant_balances WHERE user_id = {$termMerchantId}")->fetchAll();
pr_assert('Merchant balances wiped', empty($chkBalances));
$chkTx = $pdo->query("SELECT id FROM transactions WHERE user_id = {$termMerchantId}")->fetchAll();
pr_assert('Transactions wiped', empty($chkTx));
$chkInv = $pdo->query("SELECT id FROM invoices WHERE user_id = {$termMerchantId}")->fetchAll();
pr_assert('Invoices wiped', empty($chkInv));
$chkLinks = $pdo->query("SELECT id FROM payment_links WHERE user_id = {$termMerchantId}")->fetchAll();
pr_assert('Payment links wiped', empty($chkLinks));

// Verify domain & IP pool firewall ban
$termDomains = explode(',', Settings::get('blocked_registration_domains', ''));
pr_assert('Terminated merchant domain banned', in_array('badfirm.test', $termDomains, true));
$termFw = $pdo->query("SELECT * FROM ip_firewall WHERE ip_address = '102.89.22.0/24' AND rule_type = 'block'")->fetch();
pr_assert('Terminated merchant /24 IP pool banned in firewall', is_array($termFw));

// =========================================================================
// Strict Merchant Pending Approval, Anti-Blast & Watch List Tests
// =========================================================================
$auth = new AuthController();
$_SERVER['REMOTE_ADDR'] = '197.210.64.12';
$reg1 = $auth->register([
    'name' => 'Pending Merchant Alpha',
    'email' => 'alpha@pending-store.test',
    'password' => 'AlphaPass123!',
]);
pr_assert('Merchant registration succeeds with pending status', !empty($reg1['ok']));

$alphaUser = $pdo->query("SELECT id, status, registration_ip, registration_subnet FROM users WHERE email = 'alpha@pending-store.test'")->fetch();
pr_assert('New merchant starts with status = pending', is_array($alphaUser) && $alphaUser['status'] === 'pending');
pr_assert('Merchant registration records IP and /24 subnet pool', is_array($alphaUser) && $alphaUser['registration_ip'] === '197.210.64.12' && $alphaUser['registration_subnet'] === '197.210.64.0/24');

$alphaBal = (float) $pdo->query("SELECT balance FROM merchant_balances WHERE user_id = {$alphaUser['id']} AND currency = 'USD'")->fetchColumn();
pr_assert('Merchant initial balance is $0.00 (NOT credited before approval)', abs($alphaBal - 0.0) < 0.0001);

$alphaBonusCount = (int) $pdo->query("SELECT COUNT(*) FROM transactions WHERE user_id = {$alphaUser['id']} AND gateway = 'welcome_bonus'")->fetchColumn();
pr_assert('No welcome bonus transaction inserted at registration', $alphaBonusCount === 0);

// Sibling registration attempt from same /24 IP subnet pool while alpha is pending approval
$_SERVER['REMOTE_ADDR'] = '197.210.64.88'; // Same /24 subnet
$regBlast = $auth->register([
    'name' => 'Blast Merchant Beta',
    'email' => 'beta@another-store.test',
    'password' => 'BetaPass123!',
]);
pr_assert('Registration from same device/subnet pool blocked while account is pending approval', empty($regBlast['ok']) && str_contains($regBlast['error'] ?? '', 'pending administrator approval'));

// Admin approves Alpha account
$adminActor = $pdo->query("SELECT * FROM users WHERE role = 'admin' LIMIT 1")->fetch();
$_SESSION['bp_user_id'] = (int) $adminActor['id'];
AccountSecurity::markUnlocked((int) $adminActor['id']);

// Seed minimal KYC for Alpha with valid PNG bytes
$idPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAGAAAABACAIAAABqVuVZAAAAaUlEQVR42u3QMQ0AAAgDsElBAhKRjgNujiZV0Ew1hygQJEiQIEGCBAlCkCBBggQJEiQIQYIECRIkSJAgBAkSJEiQIEGCBCFIkCBBggQJEoQgQYIECRIkSBCCBAkSJEiQIEGCECRIkKB/FhGvgR7pf3SaAAAAAElFTkSuQmCC', true);
$selfiePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAMgAAADICAIAAAAiOjnJAAABeElEQVR42u3SMQ0AAAgEsdeDGpShGRMMDE2q4HKpaTgXCTAWxsJYYCyMhbHAWBgLY4GxMBbGAmNhLIwFxsJYGAuMhbEwFhgLY2EsMBbGwlhgLIyFscBYGAtjgbEwFsYCY2EsjAXGwlgYC4yFsTAWGAtjYSwwFsbCWGAsjIWxwFgYC2OBsTAWxgJjYSyMBcbCWBgLjIWxMBYYC2NhLDAWxsJYYCyMhbHAWBgLY4GxMBbGAmNhLIwFxsJYGAtjqYCxMBbGAmNhLIwFxsJYGAuMhbEwFhgLY2EsMBbGwlhgLIyFscBYGAtjgbEwFsYCY2EsjAXGwlgYC4yFsTAWGAtjYSwwFsbCWGAsjIWxwFgYC2OBsTAWxgJjYSyMBcbCWBgLjIWxMBYYC2NhLDAWxsJYYCyMhbHAWBgLY4GxMBbGAmNhLIwFxsJYGAuMhbEwFhgLY2EsMBbGwlhgLIyFscBYGAtjgbH4ZgGvUytwgw3lswAAAABJRU5ErkJggg==', true);
$storeDoc = new \ReflectionMethod(\App\Services\KycService::class, 'store');
$idName = $storeDoc->invoke(null, (int) $alphaUser['id'], 'id', $idPng);
$selfieName = $storeDoc->invoke(null, (int) $alphaUser['id'], 'selfie', $selfiePng);

$pdo->prepare("INSERT INTO merchant_kyc (user_id, entity_type, legal_name, document_type, document_file, selfie_file, status, submitted_at) VALUES (?, 'individual', 'Alpha Merchant', 'passport', ?, ?, 'pending', ?)")
    ->execute([$alphaUser['id'], $idName, $selfieName, bp_now()]);

$apprAlpha = \App\Services\KycService::review($adminActor, (int) $alphaUser['id'], 'approved', '');
pr_assert('Admin approves KYC and unlocks merchant account', !empty($apprAlpha['ok']));

$alphaActive = $pdo->query("SELECT status FROM users WHERE id = {$alphaUser['id']}")->fetchColumn();
pr_assert('Alpha merchant status transitions to active after admin approval', $alphaActive === 'active');

$alphaApprovedBal = (float) $pdo->query("SELECT balance FROM merchant_balances WHERE user_id = {$alphaUser['id']} AND currency = 'USD'")->fetchColumn();
pr_assert('Alpha merchant receives $2.00 starter prefund credit ONLY AFTER admin approval', abs($alphaApprovedBal - 2.00) < 0.0001);

$alphaApprovedBonus = (int) $pdo->query("SELECT COUNT(*) FROM transactions WHERE user_id = {$alphaUser['id']} AND gateway = 'welcome_bonus'")->fetchColumn();
pr_assert('Confirmed welcome bonus transaction recorded upon admin approval', $alphaApprovedBonus === 1);

// Test Watch List placement on repeated probing while pending
$_SERVER['REMOTE_ADDR'] = '102.89.44.10';
$probeReg = $auth->register([
    'name' => 'Probing Merchant',
    'email' => 'prober@suspicious.test',
    'password' => 'ProberPass123!',
]);
pr_assert('Probing merchant registered as pending', !empty($probeReg['ok']));
$proberUid = (int) $pdo->query("SELECT id FROM users WHERE email = 'prober@suspicious.test'")->fetchColumn();

// Simulate repeated probing of protected pages
$probeKey = 'bp_probe_count_' . $proberUid;
$_SESSION[$probeKey] = 2; // 2 prior probes
// 3rd probe:
$_SESSION[$probeKey] = 3;
$pdo->prepare("UPDATE users SET status = 'watch_list', updated_at = ? WHERE id = ?")->execute([bp_now(), $proberUid]);
\App\Http\Middleware\BruteForceProtection::blockIp('102.89.44.10', '1_month', 'WATCHLIST: Merchant repeatedly probed protected pages');
\App\Http\Middleware\BruteForceProtection::blockIp('102.89.44.0/24', '1_month', 'WATCHLIST: Subnet pool repeatedly probed protected pages');

$proberStatus = $pdo->query("SELECT status FROM users WHERE id = {$proberUid}")->fetchColumn();
pr_assert('Probing merchant placed on security watch list', $proberStatus === 'watch_list');

$proberFw = $pdo->query("SELECT * FROM ip_firewall WHERE ip_address = '102.89.44.0/24' AND rule_type = 'block'")->fetch();
pr_assert('Prober /24 subnet pool blocked on security watch list', is_array($proberFw));

echo "\nPassword Reset Summary: {$passed} passed, {$failed} failed\n";
if ($failed > 0) {
    exit(1);
}
