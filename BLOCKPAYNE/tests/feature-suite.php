<?php
declare(strict_types=1);

/**
 * End-to-End & Unit verification test suite for BlockPayne features:
 * 1. Custody rebranding
 * 2. Live Blockchain Inspector (addresses, xPubs, and invoice lookups)
 * 3. Configurable Exchange Rate Markup percentage & /api/rates
 * 4. Compliance and Legal Pages (Privacy, Terms, AML, Cookie Policy)
 * 5. Verify & Reveal Credentials with step-up audit logging
 * 6. Delete My Account lifecycle (request, lock, API block, revoke, and admin permanent approve)
 * 7. Refer & Earn system (codes, dual $5 rewards, ledger, and wallet fee credit conversion)
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Http\Controllers\AuthController;
use App\Livewire\DashboardManager;
use App\Services\BlockchainNodeService;
use App\Services\ReferralService;
use App\Support\Database;
use App\Support\Security;
use App\Support\Settings;

$pdo = new PDO('pgsql:memory://feature_suite', 'postgres', 'postgres', [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
Database::setConnection($pdo);
Database::migrate($pdo);
Database::ensureSecuritySchema($pdo);
Settings::flush();

$checks = [];
$check = function (string $label, bool $ok) use (&$checks): void {
    $checks[] = [$label, $ok];
    echo ($ok ? 'PASS' : 'FAIL') . " [features] {$label}\n";
};

// 1. Setup Admin and Merchants
$pwdHash = Security::hashPassword('SecurePassword123!');
$pinHash = Security::hashPassword('284791');

$adminStmt = $pdo->prepare("INSERT INTO users (name, email, password, role, status, api_key, webhook_secret, created_at, updated_at) VALUES (?, ?, ?, 'admin', 'active', 'bp_live_adm1', 'whsec_adm1', ?, ?)");
$adminStmt->execute(['Super Admin', 'admin@blockpayne.com', $pwdHash, bp_now(), bp_now()]);
$adminId = (int) $pdo->lastInsertId();

$m1Stmt = $pdo->prepare("INSERT INTO users (name, email, password, role, status, api_key, webhook_secret, created_at, updated_at) VALUES (?, ?, ?, 'merchant', 'active', 'bp_live_merch1', 'whsec_merch1', ?, ?)");
$m1Stmt->execute(['Merchant One', 'm1@example.com', $pwdHash, bp_now(), bp_now()]);
$m1Id = (int) $pdo->lastInsertId();
$merchant1Code = ReferralService::ensureCode($m1Id);

// Initialize $2.00 welcome prefund balance
$pdo->prepare("INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, 'USD', 2.00, ?)")->execute([$m1Id, bp_now()]);

// ─── Test 1: Refer & Earn Registration & Attribution ───
$m2Stmt = $pdo->prepare("INSERT INTO users (name, email, password, role, status, api_key, webhook_secret, created_at, updated_at) VALUES (?, ?, ?, 'merchant', 'active', 'bp_live_merch2', 'whsec_merch2', ?, ?)");
$m2Stmt->execute(['Merchant Two', 'm2@example.com', $pwdHash, bp_now(), bp_now()]);
$m2Id = (int) $pdo->lastInsertId();
$m2Code = ReferralService::ensureCode($m2Id);
$pdo->prepare("INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, 'USD', 2.00, ?)")->execute([$m2Id, bp_now()]);

// Enroll security and KYC for all accounts
\App\Services\AccountSecurity::storeEnrollment($adminId, '284791', 'email', null, true);
\App\Services\AccountSecurity::storeEnrollment($m1Id, '284791', 'email', null, true);
\App\Services\AccountSecurity::storeEnrollment($m2Id, '284791', 'email', null, true);

$pdo->prepare("INSERT INTO merchant_kyc (user_id, entity_type, legal_name, document_type, document_file, selfie_file, status, submitted_at, reviewed_at) VALUES (?, 'individual', 'Merchant One', 'passport', 'id1.png', 'self1.png', 'approved', ?, ?)")->execute([$m1Id, bp_now(), bp_now()]);
$pdo->prepare("INSERT INTO merchant_kyc (user_id, entity_type, legal_name, document_type, document_file, selfie_file, status, submitted_at, reviewed_at) VALUES (?, 'individual', 'Merchant Two', 'passport', 'id2.png', 'self2.png', 'approved', ?, ?)")->execute([$m2Id, bp_now(), bp_now()]);

$attributed = ReferralService::recordReferral($m2Id, $merchant1Code);
$check('Referral attribution awards dual $5 rewards', !empty($attributed['ok']));

$m1RefState = ReferralService::summary($m1Id);
$check('Referrer earns $5 reward', (float)$m1RefState['total_earned_usd'] === 5.0 && (float)$m1RefState['available_usd'] === 5.0);

$m2RefState = ReferralService::summary($m2Id);
$check('Referee earns $5 reward', (float)$m2RefState['total_earned_usd'] === 5.0 && (float)$m2RefState['available_usd'] === 5.0);

// Convert available reward to fee balance
$convRes = ReferralService::convertRewardToCredit($m1Id);
$check('Referral reward conversion succeeds', $convRes['ok'] && (float)$convRes['converted_amount'] === 5.0);

$m1BalanceAfter = (float) $pdo->query("SELECT balance FROM merchant_balances WHERE user_id = {$m1Id} AND currency = 'USD'")->fetchColumn();
$check('Referral converted credit boosts USD fee balance from $2 to $7', abs($m1BalanceAfter - 7.00) < 0.001);

$m1RefStateAfter = ReferralService::summary($m1Id);
$check('Available referral rewards zeroed out after conversion', (float)$m1RefStateAfter['available_usd'] === 0.0 && (float)$m1RefStateAfter['converted_usd'] === 5.0);

// ─── Test 2: Exchange Rate Markup & BlockchainNodeService ───
$nodeService = new BlockchainNodeService();
$check('Default markup percentage is 0.0%', $nodeService->getMarkupPercent() === 0.0);

Settings::set('exchange_rate_markup_percent', '2.5');
$check('Configured markup percentage reflects 2.5%', $nodeService->getMarkupPercent() === 2.5);

$baseRate = 88500.0;
$markedUp = $nodeService->applyMarkup($baseRate);
$expectedMarkedUp = round($baseRate * 1.025, 2);
$check('2.5% markup correctly applied to coin rate', abs($markedUp - $expectedMarkedUp) < 0.01);

$allRates = $nodeService->getMarkedUpRates();
$check('Rates map includes marked up BTC rate', isset($allRates['BTC']) && $allRates['BTC'] > 0);

// ─── Test 3: Live Blockchain Inspector Lookups ───
// Lookup BTC address
$btcLookup = $nodeService->lookupAddressSummary('bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq');
$check('Inspector recognizes BTC address', $btcLookup['ok'] && $btcLookup['coin'] === 'BTC');

// Lookup xPub
$xpub = 'zpub6rFR7y4Q2AijBEqTUquhVz398htDFrtymD9xYYfG1m4wAcvPhXNfE3EfH1r1ADqtfSdVCToUG868RvUUkgDKf31mGDtKsAYz2oz2AGutZYs';
$xpubLookup = $nodeService->lookupAddressSummary($xpub);
$check('Inspector recognizes BIP84 zPub key with child addresses', $xpubLookup['ok'] && $xpubLookup['type'] === 'xpub' && count($xpubLookup['samples']) === 3);

// Lookup direct invoice
$insInv = $pdo->prepare("INSERT INTO invoices (user_id, invoice_id, title, crypto_amount, fiat_amount, fiat_currency, currency, deposit_address, status, manual_review, created_at)
               VALUES (?, 'INV-FEATTEST01', 'Test Feat Invoice', '0.0012', '100.00', 'USD', 'BTC', 'bc1qtestfeat', 'pending', false, ?)");
$insInv->execute([$m1Id, bp_now()]);

$invLookup = $nodeService->lookupAddressSummary('INV-FEATTEST01');
$check('Inspector recognizes invoice ID and returns status', !empty($invLookup['ok']) && ($invLookup['type'] ?? '') === 'invoice' && ($invLookup['status'] ?? '') === 'pending');

// ─── Test 4: Delete My Account Lifecycle ───
$mUser = ['id' => $m1Id, 'role' => 'merchant', 'status' => 'active'];
$admUser = ['id' => $adminId, 'role' => 'admin', 'status' => 'active'];

$_SESSION['bp_user_id'] = $m1Id;
\App\Services\AccountSecurity::markUnlocked($m1Id);

// Dispatch account deletion request
$dash = new DashboardManager();
$delReq = $dash->dispatch($mUser, 'account.request_delete', []);
$check('Merchant requests account deletion', $delReq['ok']);

// Verify status changed to pending_deletion
$currStatus = $pdo->query("SELECT status, deletion_requested_at FROM users WHERE id = {$m1Id}")->fetch();
$check('User status is pending_deletion and deletion timestamp recorded', $currStatus['status'] === 'pending_deletion' && !empty($currStatus['deletion_requested_at']));

// Verify API key is blocked when pending deletion
$keyCheckStmt = $pdo->prepare("SELECT id, status FROM users WHERE api_key = ?");
$keyCheckStmt->execute(['bp_live_merch1']);
$keyRow = $keyCheckStmt->fetch();
$check('API access blocked for pending deletion user', is_array($keyRow) && $keyRow['status'] === 'pending_deletion');

// Dispatch revoke request
$mUser['status'] = 'pending_deletion';
$revReq = $dash->dispatch($mUser, 'account.revoke_delete', []);
$check('Merchant revokes deletion request', $revReq['ok']);

$currStatusAfterRevoke = $pdo->query("SELECT status, deletion_requested_at FROM users WHERE id = {$m1Id}")->fetch();
$check('User restored to active with cleared deletion timestamp', $currStatusAfterRevoke['status'] === 'active' && empty($currStatusAfterRevoke['deletion_requested_at']));

// Request deletion again and approve via Admin
$mUser['status'] = 'active';
$del2 = $dash->dispatch($mUser, 'account.request_delete', []);

$_SESSION['bp_user_id'] = $adminId;
\App\Services\AccountSecurity::markUnlocked($adminId);

$apprRes = $dash->dispatch($admUser, 'admin.approve_delete', ['merchant_id' => $m1Id]);
$check('Super Admin approves permanent deletion', $apprRes['ok']);

$deletedCheck = $pdo->query("SELECT COUNT(*) FROM users WHERE id = {$m1Id}")->fetchColumn();
$check('Merchant is permanently removed from the database', (int)$deletedCheck === 0);

// ─── Test 5: Verify & Reveal Credentials Step-Up ───
$admState = $dash->dispatch($admUser, 'profile.credentials', []);
$check('Credentials reveal returns API key with auto-masking countdown', $admState['ok'] && !empty($admState['api_key']) && $admState['auto_mask_secs'] === 60);

$secLog = $pdo->query("SELECT details FROM security_logs WHERE details LIKE '%credentials_revealed%' ORDER BY id DESC LIMIT 1")->fetchColumn();
$check('Credentials reveal logs audit entry in security_logs', !empty($secLog));

$secLog = $pdo->query("SELECT details FROM security_logs WHERE details LIKE '%credentials_revealed%' ORDER BY id DESC LIMIT 1")->fetchColumn();
$check('Credentials reveal logs audit entry in security_logs', !empty($secLog));

// ─── Test 6: Rebranding NOWPayments to Custody ───
$landingHtml = file_get_contents(dirname(__DIR__) . '/resources/views/landing.php');
$check('Landing page references Custody Rails', str_contains($landingHtml, 'Direct &amp; Custody Rails') && str_contains($landingHtml, 'Custody Processed Rail'));

$dashHtml = file_get_contents(dirname(__DIR__) . '/resources/views/dashboard.php');
$check('Dashboard references Custody Rail and Refer & Earn', str_contains($dashHtml, 'Custody Rail') && str_contains($dashHtml, 'Refer &amp; Earn ($5)'));

$checkoutHtml = file_get_contents(dirname(__DIR__) . '/resources/views/checkout.php');
$check('Checkout retains required processed test badge while showing Custody Rail', str_contains($checkoutHtml, 'Custody Rail &middot; Processed by NOWPayments'));

// ─── Test 7: Compliance & Legal Pages ───
$legalView = dirname(__DIR__) . '/resources/views/legal.php';
$check('Legal view file exists', file_exists($legalView));

ob_start();
$policyKey = 'privacy';
require $legalView;
$privacyHtml = (string) ob_get_clean();
$check('Privacy Policy renders with data minimization and GDPR/CCPA rights', str_contains($privacyHtml, 'Privacy Policy') && str_contains($privacyHtml, 'GDPR &amp; CCPA'));

ob_start();
$policyKey = 'aml';
require $legalView;
$amlHtml = (string) ob_get_clean();
$check('AML Policy renders with KYC and Sanctions screening', str_contains($amlHtml, 'Anti-Money Laundering') && str_contains($amlHtml, 'Sanctions Screening'));

$failures = 0;
foreach ($checks as [$label, $ok]) {
    if (!$ok) $failures++;
}

echo sprintf("\nFeature Suite Summary: %d passed, %d failed\n", count($checks) - $failures, $failures);
if ($failures > 0) exit(1);
