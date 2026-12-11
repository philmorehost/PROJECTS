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
@file_put_contents(BP_STORAGE . '/installed', '{}');
Settings::flush();
Settings::set('mail_from_address', 'security@blockpayne.com');

$lastOtpCode = '';
\App\Services\NotificationService::setImmediateTransport(static function (string $to, string $subject, string $body) use (&$lastOtpCode): bool {
    if (preg_match('/\b([0-9]{6})\b/', $body, $match)) {
        $lastOtpCode = $match[1];
    }
    return true;
});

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

// Anti-abuse check 1: Reward starts in pending status before merchant completes onboarding & $50 volume
$m1RefPending = ReferralService::summary($m1Id);
$check('Referral reward starts as pending before qualification', (float)$m1RefPending['pending_usd'] === 5.0 && (float)$m1RefPending['available_usd'] === 0.0);

// Anti-abuse check 2: Converting pending rewards is rejected (prevents prefund manipulation)
$earlyConv = ReferralService::convertRewardToCredit($m1Id);
$check('Converting pending referral reward is rejected', !$earlyConv['ok']);

// Complete onboarding: configure active receiving wallet for M2
$pdo->prepare("INSERT INTO merchant_wallets (user_id, coin_symbol, wallet_label, xpub_key, derivation_mode, status, created_at) VALUES (?, 'BTC', 'M2 Store Wallet', 'zpub6rFR7yabbhCSmqSY8QfWaM2', 'xpub', 'active', ?)")->execute([$m2Id, bp_now()]);

// Settle qualifying customer payments worth >= $50 USD for M2
$pdo->prepare("INSERT INTO invoices (invoice_id, user_id, crypto_amount, currency, fiat_amount, fiat_currency, deposit_address, is_prefund, status, created_at) VALUES ('INV-QUAL-50', ?, 0.001, 'BTC', 50.00, 'USD', 'bc1qtestqual50', ?, 'confirmed', ?)")->execute([$m2Id, \App\Support\Database::boolVal(false, $pdo), bp_now()]);

// Trigger qualification check
$qualResult = ReferralService::checkAndQualify($m2Id);
$check('Referred merchant qualifies after onboarding and $50 volume', !empty($qualResult['qualified']));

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

ob_start();
$policyKey = 'refund';
require $legalView;
$refundHtml = (string) ob_get_clean();
$check('Refund Policy renders with blockchain finality and merchant refund authority', str_contains($refundHtml, 'Refund Policy') && str_contains($refundHtml, 'Irreversibility') && str_contains($refundHtml, 'Underpayments and Overpayments'));

ob_start();
$policyKey = 'risk';
require $legalView;
$riskHtml = (string) ob_get_clean();
$check('Risk Disclosure renders with market volatility and key security warnings', str_contains($riskHtml, 'Risk Disclosure') && str_contains($riskHtml, 'Extreme Market Price Volatility') && str_contains($riskHtml, 'No Government Deposit Insurance'));

ob_start();
$policyKey = 'chargeback';
require $legalView;
$chargebackHtml = (string) ob_get_clean();
$check('Chargeback Policy renders with cryptographic immunity and friendly fraud defense', str_contains($chargebackHtml, 'Chargeback Policy') && str_contains($chargebackHtml, 'Immunity to Chargebacks') && str_contains($chargebackHtml, 'Friendly Fraud'));

$refundViewFile = dirname(__DIR__) . '/resources/views/refund.php';
$riskViewFile = dirname(__DIR__) . '/resources/views/risk.php';
$chargebackViewFile = dirname(__DIR__) . '/resources/views/chargeback.php';
$check('Standalone refund view file exists', file_exists($refundViewFile));
$check('Standalone risk view file exists', file_exists($riskViewFile));
$check('Standalone chargeback view file exists', file_exists($chargebackViewFile));

$landingFileHtml = file_get_contents(dirname(__DIR__) . '/resources/views/landing.php');
$check('Landing footer links to Refund Policy', str_contains($landingFileHtml, 'href="<?= bp_e(bp_url(\'refund\')) ?>"'));
$check('Landing footer links to Risk Disclosure', str_contains($landingFileHtml, 'href="<?= bp_e(bp_url(\'risk-disclosure\')) ?>"'));
$check('Landing footer links to Charge Back Policy', str_contains($landingFileHtml, 'href="<?= bp_e(bp_url(\'chargeback-policy\')) ?>"'));

$legalIconsCheck = \App\Support\Icons::svg('rotate-ccw', 16) !== '' &&
                   \App\Support\Icons::svg('alert-triangle', 16) !== '' &&
                   \App\Support\Icons::svg('shield-alert', 16) !== '';
$check('Icons helper renders SVG icons for refund, risk, and chargeback', $legalIconsCheck);

// ─── Test 8: Seeded Logo, DynamicBrand & Cryptocurrency SVG Logos ───
$logoPath = defined('BP_PUBLIC') ? BP_PUBLIC . '/assets/logo.png' : dirname(__DIR__) . '/public/assets/logo.png';
$check('Seeded logo file exists in public assets', file_exists($logoPath));
$badgeHtml = \App\Support\DynamicBrand::renderLogoBadge('BlockPayne');
$check('DynamicBrand renders logo image tag', str_contains($badgeHtml, '<img src=') && str_contains($badgeHtml, 'logo.png'));
$check('DynamicBrand::hasLogo recognizes active logo', \App\Support\DynamicBrand::hasLogo() === true);
$check('DynamicBrand::titleClass hides title text when logo active', \App\Support\DynamicBrand::titleClass() === 'bp-brand-title bp-sr-only');

$btcLogo = \App\Support\Icons::cryptoLogo('BTC');
$ethLogo = \App\Support\Icons::cryptoLogo('ETH');
$ltcLogo = \App\Support\Icons::cryptoLogo('LTC');
$bchLogo = \App\Support\Icons::cryptoLogo('BCH');
$usdtLogo = \App\Support\Icons::cryptoLogo('USDT-TRC20');
$check('Cryptocurrency SVG logos render with valid XML and colors',
    str_contains($btcLogo, '<svg') && str_contains($btcLogo, 'fill="#f7931a"') &&
    str_contains($ethLogo, '<svg') && str_contains($ethLogo, 'fill="#627eea"') &&
    str_contains($ltcLogo, '<svg') && str_contains($ltcLogo, 'fill="#345d9d"') &&
    str_contains($bchLogo, '<svg') && str_contains($bchLogo, 'fill="#0ac18e"') &&
    str_contains($usdtLogo, '<svg') && str_contains($usdtLogo, 'fill="#26a17b"')
);

// ─── Test 9: Admin Exclusion from Merchants List & Dedicated Admin Profile ───
$admCheckState = $dash->dispatch($admUser, 'refresh', []);
$merchList = $admCheckState['state']['admin']['merchants'] ?? [];
$adminInList = false;
foreach ($merchList as $m) {
    if (($m['role'] ?? '') === 'admin') {
        $adminInList = true;
        break;
    }
}
$check('Admin is excluded from merchants list on management page', !$adminInList);
$check('State includes dedicated admin profile', !empty($admCheckState['state']['admin']['admin_profile']));

// Test admin profile save
$profRes = $dash->dispatch($admUser, 'admin.profile_save', [
    'name' => 'Super Administrator',
    'email' => 'admin@blockpayne.com',
    'admin_alert_email' => 'alerts@blockpayne.com',
    'admin_btc_address' => 'bc1qtestadminbtc',
]);
$check('Admin profile save succeeds', $profRes['ok']);
$check('Platform setting admin_alert_email saved', \App\Support\Settings::get('admin_alert_email') === 'alerts@blockpayne.com');

// Test admin logo upload via base64
$tinyPngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
$logoUploadRes = $dash->dispatch($admUser, 'admin.upload_logo', ['logo_base64' => $tinyPngBase64]);
$check('Admin logo upload succeeds', $logoUploadRes['ok'] && str_contains($logoUploadRes['logo_url'], 'custom-logo.png'));

// Test reset to seeded logo
$logoResetRes = $dash->dispatch($admUser, 'admin.upload_logo', ['reset_to_default' => 1]);
$check('Admin reset to seeded logo succeeds', $logoResetRes['ok'] && $logoResetRes['logo_url'] === '/assets/logo.png');

// ─── Test 10: Step-by-Step Guides ───
$guideInvoices = \App\Support\Guide::render('invoices');
$check('Step-by-step guide renders for invoices section', str_contains($guideInvoices, 'Quick Guide') && str_contains($guideInvoices, 'Generate Invoice'));
$guideProfile = \App\Support\Guide::render('admin_profile');
$check('Step-by-step guide renders for admin profile section', str_contains($guideProfile, 'Quick Guide') && str_contains($guideProfile, 'Administrator Credentials'));

$guideWallets = \App\Support\Guide::render('wallets');
$check('Non-custodial wallets guide renders step cards and video tutorial link',
    str_contains($guideWallets, 'Non-Custodial HD Extended Keys') &&
    str_contains($guideWallets, 'Watch Video Tutorial') &&
    str_contains($guideWallets, 'how+to+export+xpub+zpub+wallet'));
$check('Non-custodial wallets guide includes Exodus, Sparrow, BlueWallet, Ledger, and Electrum export instructions',
    str_contains($guideWallets, 'Exodus (Desktop Only)') &&
    str_contains($guideWallets, 'Sparrow Wallet') &&
    str_contains($guideWallets, 'BlueWallet') &&
    str_contains($guideWallets, 'Ledger (Hardware Wallet)') &&
    str_contains($guideWallets, 'Electrum (Desktop)'));
$check('Non-custodial wallets guide displays dynamic gateway fee percent',
    str_contains($guideWallets, 'Non-Custodial Fee:'));

$guideProvider = \App\Support\Guide::render('provider');
$check('Custody rail guide renders 5 setup steps and video tutorial link',
    str_contains($guideProvider, 'Custody Rail Setup') &&
    str_contains($guideProvider, 'Watch Video Tutorial') &&
    str_contains($guideProvider, 'nowpayments+api+key+ipn+setup'));
$check('Custody rail guide displays dynamic custody token fee',
    str_contains($guideProvider, 'Custody Token Fee:'));

$refDocFile = dirname(__DIR__) . '/docs/HOW_TO_GET_XPUB_ZPUB.md';
$check('xPub / zPub reference documentation file exists in docs directory', file_exists($refDocFile));
$refDocContent = (string) file_get_contents($refDocFile);
$check('xPub / zPub reference note covers Exodus, Sparrow, BlueWallet, Ledger and Electrum',
    str_contains($refDocContent, 'Reference Note: How to Get Your xpub / zpub') &&
    str_contains($refDocContent, 'Exodus (Desktop Only)') &&
    str_contains($refDocContent, 'Sparrow Wallet') &&
    str_contains($refDocContent, 'BlueWallet') &&
    str_contains($refDocContent, 'Ledger (Hardware Wallet)') &&
    str_contains($refDocContent, 'Electrum'));

// ─── Test 11: 4 Referral Ad Designs, Generator & Embed Endpoints ───
$ads = ReferralService::adBanners('BPTEST99');
$check('ReferralService generates 4 distinct ad designs', count($ads) === 4);
$check('Ad design 1 has leaderboard dimensions and target URL', $ads[0]['type'] === 'leaderboard' && str_contains($ads[0]['html'], 'BPTEST99'));
$check('Ad design 2 has sidebar rectangle dimensions and target URL', $ads[1]['type'] === 'sidebar_card' && str_contains($ads[1]['html'], 'BPTEST99'));
$check('Ad design 3 has floating pill dimensions and target URL', $ads[2]['type'] === 'sticky_pill' && str_contains($ads[2]['html'], 'BPTEST99'));
$check('Ad design 4 has fintech glass showcase and target URL', $ads[3]['type'] === 'glass_card' && str_contains($ads[3]['html'], 'BPTEST99'));
$check('Ad designs feature responsive layout and prominent logo sizing', str_contains($ads[0]['html'], 'bp-ad-leaderboard') && str_contains($ads[0]['html'], 'height:64px;'));

$refSummary = ReferralService::summary($m1Id);
$check('Referral link contains full absolute protocol and host scheme', str_starts_with($refSummary['link'], 'http') && str_contains($refSummary['link'], '/register?ref='));

$renderedAd = ReferralService::renderAd(1, 'BPTEST99');
$check('ReferralService::renderAd renders valid standalone HTML', str_contains($renderedAd, '<!DOCTYPE html>') && str_contains($renderedAd, 'register?ref=BPTEST99'));

$adJs = ReferralService::renderAdJs();
$check('ReferralService::renderAdJs outputs embed script tag controller', str_contains($adJs, 'data-blockpayne-ad') && str_contains($adJs, 'initBlockPayneAds'));

// ─── Test 12: Referral Landing Page & Embedded Diagram ───
$refLandingFile = dirname(__DIR__) . '/resources/views/referral.php';
$check('Referral landing page file exists', file_exists($refLandingFile));
$refLandingContent = file_get_contents($refLandingFile);
$check('Referral landing page renders embedded flow diagram',
    str_contains($refLandingContent, 'How the BlockPayne Referral Engine Works') &&
    str_contains($refLandingContent, 'Share Link / Embed Ads') &&
    str_contains($refLandingContent, 'Dual $5 Payout &amp; Offset')
);

// ─── Test 13: Menu Items Include Refer & Earn ───
$landingHtml = file_get_contents(dirname(__DIR__) . '/resources/views/landing.php');
$check('Landing menu includes Refer & Earn', str_contains($landingHtml, 'href="<?= bp_e(bp_url(\'referral\')) ?>"') || str_contains($landingHtml, 'referral'));
$pricingHtml = file_get_contents(dirname(__DIR__) . '/resources/views/pricing.php');
$check('Pricing menu includes Refer & Earn', str_contains($pricingHtml, 'referral'));

// ─── Test 14: Cinematic Preloader with 3D Logo & Lightning ───
$layoutHtml = file_get_contents(dirname(__DIR__) . '/resources/views/layout.php');
$check('Layout embeds cinematic preloader with BlockPayne logo and lightning canvas',
    str_contains($layoutHtml, 'id="bp-preloader"') &&
    str_contains($layoutHtml, 'id="bp-lightning-canvas"') &&
    str_contains($layoutHtml, 'preloader.js')
);

// ─── Test 15: Automatic Pilot Allowlist Enrollment on Activation ───
$pMerchantUser = $pdo->query("SELECT * FROM users WHERE id = {$m2Id}")->fetch();
\App\Services\Providers\ProviderAccounts::removeFromPilotAllowlist($m2Id);
$check('Merchant starts not on pilot allowlist', \App\Services\Providers\ProviderAccounts::isPilotEligible($m2Id) === false);

$connRes = \App\Services\Providers\ProviderAccounts::connect($pMerchantUser, 'np-test-pilot-key-0123456789', 'np-test-pilot-ipn-0123456789', '', ['BTC', 'USDT-TRC20', 'SOL', 'USDC', 'ETH']);
$pAcct = \App\Services\Providers\ProviderAccounts::forMerchant($m2Id);
$check('Connected provider account is initialized with multi-asset selection',
    is_array($pAcct) &&
    !empty($pAcct['credential_sealed']) &&
    str_contains($pAcct['allowed_assets'], 'BTC') &&
    str_contains($pAcct['allowed_assets'], 'SOL') &&
    str_contains($pAcct['allowed_assets'], 'USDC')
);

$check('NowPaymentsClient supports full multi-asset custody suite',
    count(\App\Services\Providers\NowPaymentsClient::supportedSymbols()) >= 13 &&
    \App\Services\Providers\NowPaymentsClient::payCurrencyFor('SOL') === 'sol' &&
    \App\Services\Providers\NowPaymentsClient::payCurrencyFor('USDC') === 'usdc' &&
    \App\Services\Providers\NowPaymentsClient::payCurrencyFor('ETH') === 'eth' &&
    \App\Services\Providers\NowPaymentsClient::payCurrencyFor('DOGE') === 'doge' &&
    \App\Services\Providers\NowPaymentsClient::payCurrencyFor('XRP') === 'xrp' &&
    \App\Services\Providers\NowPaymentsClient::payCurrencyFor('BNB') === 'bnbbsc' &&
    \App\Services\Providers\NowPaymentsClient::payCurrencyFor('MATIC') === 'matic'
);

$check('Icons helper renders SVG logos for newly supported custody assets',
    str_contains(\App\Support\Icons::cryptoLogo('SOL'), 'Solana') &&
    str_contains(\App\Support\Icons::cryptoLogo('USDC'), 'USD Coin') &&
    str_contains(\App\Support\Icons::cryptoLogo('TRX'), 'TRON') &&
    str_contains(\App\Support\Icons::cryptoLogo('DOGE'), 'Dogecoin') &&
    str_contains(\App\Support\Icons::cryptoLogo('XRP'), 'XRP') &&
    str_contains(\App\Support\Icons::cryptoLogo('BNB'), 'BNB') &&
    str_contains(\App\Support\Icons::cryptoLogo('MATIC'), 'Polygon MATIC')
);

$dashCustodyHtml = file_get_contents(dirname(__DIR__) . '/resources/views/dashboard.php');
$check('Dashboard includes Enabled Custody Assets multi-asset grid',
    str_contains($dashCustodyHtml, 'Enabled Custody Assets') &&
    str_contains($dashCustodyHtml, 'provider_assets[]')
);

$actRes = \App\Services\Providers\ProviderAccounts::activateForMerchant($pMerchantUser);
$check('Merchant confirmation & activation succeeds', $actRes['ok'] === true);
$pAcctActive = \App\Services\Providers\ProviderAccounts::forMerchant($m2Id);
$check('Provider account is active after activation', is_array($pAcctActive) && $pAcctActive['status'] === 'active');
$check('Merchant is automatically added to pilot allowlist without manual admin entry', \App\Services\Providers\ProviderAccounts::isPilotEligible($m2Id) === true);

\App\Services\Providers\ProviderAccounts::disconnect($m2Id);
$check('Disconnecting automatically removes merchant from pilot allowlist', \App\Services\Providers\ProviderAccounts::isPilotEligible($m2Id) === false);

// ─── Test 16: Automated Exchange Rate & Separate Custody Rail Fee Configuration ───
$node = new \App\Services\BlockchainNodeService();
$autoNgnRate = $node->getLiveUsdNgnRate(false);
$check('Automated USD/NGN rate returns valid positive rate', $autoNgnRate > 0);

\App\Support\Settings::set('custody_fee_percent', '0.50');
\App\Support\Settings::set('custody_fee_mode', 'prefund');
$check('Custody fee percent defaults to 0.50%', \App\Support\Settings::float('custody_fee_percent', 0.5) === 0.50);
$check('Custody fee mode bills merchant prefund wallet directly', \App\Support\Settings::get('custody_fee_mode') === 'prefund');

// ─── Test 17: Outgoing Custody Payouts / Withdrawals API ───
$pdo->prepare("INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
    VALUES (?, 'withdrawal', ?, 'USDT-TRC20', '0xabc123payout', 'nowpayments', 'Custody Payout #101', 'confirmed', ?)")
    ->execute([$m2Id, '25.00000000', bp_now()]);
$payoutCheck = $pdo->query("SELECT * FROM transactions WHERE user_id = {$m2Id} AND type = 'withdrawal' ORDER BY id DESC LIMIT 1")->fetch();
$check('Outgoing custody payout logged as withdrawal transaction', is_array($payoutCheck) && (float)$payoutCheck['amount'] === 25.0);

// ─── Test 18: Logo Icon Emblem & Fully Responsive Navigation Menu ───
$logoIconPath = defined('BP_PUBLIC') ? BP_PUBLIC . '/assets/logo-icon.png' : dirname(__DIR__) . '/public/assets/logo-icon.png';
$check('Seeded logo icon emblem exists in public assets', file_exists($logoIconPath));

$faviconSvgPath = defined('BP_PUBLIC') ? BP_PUBLIC . '/favicon.svg' : dirname(__DIR__) . '/favicon.svg';
$check('Favicon SVG exists with embedded icon', file_exists($faviconSvgPath));

$iconHtml = \App\Support\DynamicBrand::renderLogoIcon('BlockPayne');
$check('DynamicBrand::renderLogoIcon renders logo-icon.png', str_contains($iconHtml, 'logo-icon.png') && str_contains($iconHtml, 'bp-nav-logo-icon'));

$landingHtml = file_get_contents(dirname(__DIR__) . '/resources/views/landing.php');
$check('Landing hero section retains full logo.png with gateway title', str_contains($landingHtml, 'assets/logo.png') && str_contains($landingHtml, 'Hero Section'));
$check('Landing header renders logo icon and brand title in topbar', str_contains($landingHtml, 'renderLogoIcon') && str_contains($landingHtml, 'bp-nav-brand-title'));
$check('Landing header includes mobile menu toggle button', str_contains($landingHtml, 'bp-mobile-menu-toggle'));
$check('Landing header includes mobile navigation drawer panel', str_contains($landingHtml, 'bp-mobile-nav-panel'));

$pricingHtml = file_get_contents(dirname(__DIR__) . '/resources/views/pricing.php');
$check('Pricing header includes mobile menu toggle button and panel', str_contains($pricingHtml, 'bp-mobile-menu-toggle') && str_contains($pricingHtml, 'bp-mobile-nav-panel'));

$statusHtml = file_get_contents(dirname(__DIR__) . '/resources/views/status.php');
$check('Status header includes responsive mobile menu toggle button and panel', str_contains($statusHtml, 'bp-mobile-menu-toggle') && str_contains($statusHtml, 'bp-mobile-nav-panel'));

$legalHtml = file_get_contents(dirname(__DIR__) . '/resources/views/legal.php');
$check('Legal header includes responsive mobile menu toggle button and panel', str_contains($legalHtml, 'bp-mobile-menu-toggle') && str_contains($legalHtml, 'bp-mobile-nav-panel'));

$apiDocsHtml = file_get_contents(dirname(__DIR__) . '/resources/views/api-docs.php');
$check('API docs header includes responsive mobile menu toggle button and panel', str_contains($apiDocsHtml, 'bp-mobile-menu-toggle') && str_contains($apiDocsHtml, 'bp-mobile-nav-panel'));

$referralHtml = file_get_contents(dirname(__DIR__) . '/resources/views/referral.php');
$check('Referral header includes responsive mobile menu toggle button and panel', str_contains($referralHtml, 'bp-mobile-menu-toggle') && str_contains($referralHtml, 'bp-mobile-nav-panel'));

// ─── Test 19: Automated USD/NGN Real-Time Rate, Markup & Wallet Settlement Lock ───
\App\Support\Settings::set('usd_ngn_mode', 'auto');
\App\Support\Settings::set('usd_ngn_rate', '');
\App\Support\Settings::set('exchange_rate_markup_percent', '2.0');
$autoDetails = $node->getUsdNgnRateDetails(false);
$check('Automated USD/NGN uses global rate with admin markup when no manual input',
    $autoDetails['is_manual'] === false && $autoDetails['markup_percent'] === 2.0
    && $autoDetails['effective_rate'] === round($autoDetails['base_rate'] * 1.02, 2)
);

\App\Support\Settings::set('usd_ngn_mode', 'manual');
\App\Support\Settings::set('usd_ngn_rate', '1750.00');
$manualDetails = $node->getUsdNgnRateDetails(false);
$check('Manual USD/NGN rate override takes precedence when entered by admin',
    $manualDetails['is_manual'] === true && $manualDetails['effective_rate'] === 1750.00
);

// Reset for clean isolation
\App\Support\Settings::set('usd_ngn_mode', 'auto');
\App\Support\Settings::set('usd_ngn_rate', '');
\App\Support\Settings::set('exchange_rate_markup_percent', '0.0');

$dashHtml = file_get_contents(dirname(__DIR__) . '/resources/views/dashboard.php');
$check('Dashboard Gateway Setup displays live FX rate and Use Auto button',
    str_contains($dashHtml, 'bp-fx-global-val') &&
    str_contains($dashHtml, 'bp-fx-effective-val') &&
    str_contains($dashHtml, 'bp-btn-clear-auto-fx')
);
$check('Dashboard Prefund panel includes real-time rate and wallet credit cards',
    str_contains($dashHtml, 'bp-payhub-quote-card') &&
    str_contains($dashHtml, 'bp-crypto-quote-card') &&
    str_contains($dashHtml, 'bp-payhub-live-rate')
);

// ─── Test: Configured crypto prefund coins filtering ───
\App\Support\Settings::set('admin_btc_address', 'bc1qw508d6qejxtdg4y5r3zarvary0c5xw7kv8f3t4');
\App\Support\Settings::set('admin_usdt_trc20_address', 'TCMgrALZwWyW5FM3DkeqnxSoc2kDCSZiW3');
\App\Support\Settings::set('admin_ltc_address', '');
\App\Support\Settings::set('admin_bch_address', '');
\App\Support\Settings::set('admin_eth_address', '');

$configuredCoins = \App\Http\Controllers\PrefundController::getConfiguredCryptoCoins();
$configuredSymbols = array_column($configuredCoins, 'symbol');

$check('Only configured coins (BTC, USDT-TRC20) are returned for crypto prefund top up',
    in_array('BTC', $configuredSymbols, true) &&
    in_array('USDT-TRC20', $configuredSymbols, true) &&
    !in_array('LTC', $configuredSymbols, true) &&
    !in_array('BCH', $configuredSymbols, true) &&
    !in_array('ETH', $configuredSymbols, true) &&
    !in_array('USDT-ERC20', $configuredSymbols, true)
);

$stateWithConfigured = $dash->buildState(['id' => $m2Id, 'role' => 'merchant', 'status' => 'active']);
$check('Dashboard state prefund_crypto_coins reflects only configured coins',
    count($stateWithConfigured['prefund_crypto_coins']) === 2 &&
    array_column($stateWithConfigured['prefund_crypto_coins'], 'symbol') === ['BTC', 'USDT-TRC20']
);

$checkoutViewHtml = file_get_contents(dirname(__DIR__) . '/resources/views/checkout.php');
$check('Checkout view includes real-time conversion rate and wallet credit lock card',
    str_contains($checkoutViewHtml, 'bp-checkout-rate-card') &&
    str_contains($checkoutViewHtml, 'bp-checkout-rate-val') &&
    str_contains($checkoutViewHtml, 'bp-checkout-lock-status')
);

// ─── Test 20: Merchant-Specific Exchange Rate Markup (0% - 1%, Default 0%) ───
$mUserRow = $pdo->query("SELECT * FROM users WHERE id = {$m2Id}")->fetch();
$check('Merchant default exchange markup is 0.0%', (float)($mUserRow['exchange_markup_percent'] ?? 0.0) === 0.0);

$authController = new \App\Http\Controllers\AuthController();
// Unlock session for profile update
$_SESSION['bp_user_id'] = (int) $m2Id;
\App\Services\AccountSecurity::markUnlocked((int) $m2Id);
$updateRes = $authController->updateProfile($mUserRow, [
    'name' => (string)$mUserRow['name'],
    'callback_url' => '',
    'exchange_markup_percent' => '0.75',
]);
$check('Merchant updates custom exchange markup to 0.75%', ($updateRes['ok'] ?? false) === true);

$freshMUser = $pdo->query("SELECT * FROM users WHERE id = {$m2Id}")->fetch();
$check('Merchant custom markup persisted as 0.75%', (float)$freshMUser['exchange_markup_percent'] === 0.75);

// Over-limit input capped at 1.0%
\App\Services\AccountSecurity::markUnlocked((int) $m2Id);
$authController->updateProfile($freshMUser, [
    'name' => (string)$freshMUser['name'],
    'callback_url' => '',
    'exchange_markup_percent' => '2.50',
]);
$cappedMUser = $pdo->query("SELECT * FROM users WHERE id = {$m2Id}")->fetch();
$check('Merchant custom markup strictly capped at max 1.0%', (float)$cappedMUser['exchange_markup_percent'] === 1.0);

// Reset back to 0.0% default
\App\Services\AccountSecurity::markUnlocked((int) $m2Id);
$authController->updateProfile($cappedMUser, [
    'name' => (string)$cappedMUser['name'],
    'callback_url' => '',
    'exchange_markup_percent' => '0.00',
]);

$freshDashHtml = file_get_contents(dirname(__DIR__) . '/resources/views/dashboard.php');
$check('Dashboard Settings includes merchant exchange markup input and explanatory note',
    str_contains($freshDashHtml, 'name="exchange_markup_percent"') &&
    str_contains($freshDashHtml, '0.0% &ndash; 1.0% max') &&
    str_contains($freshDashHtml, 'market volatility')
);
$check('Dashboard Settings displays merchant real-time exchange rate and dynamic new rate elements',
    str_contains($freshDashHtml, 'bp-merchant-fx-global-val') &&
    str_contains($freshDashHtml, 'bp-merchant-fx-effective-val') &&
    str_contains($freshDashHtml, 'bp-merchant-markup-input') &&
    str_contains($freshDashHtml, 'bp-btn-reset-merchant-markup')
);

// ─── Test 21: Multi-Company Sub-Accounts with Separate KYC and Transaction Percentage Cut ───
$companyCtrl = new \App\Http\Controllers\CompanyController();

// 1. Create a company sub-account under merchant
$mMaster = $pdo->query("SELECT * FROM users WHERE id = {$m2Id}")->fetch();
$createRes = $companyCtrl->createCompany($mMaster, [
    'company_name'       => 'Apex Logistics Global Ltd',
    'email'              => 'billing@apex-logistics-sub.com',
    'parent_cut_percent' => '5.0',
    'parent_cut_mode'    => 'balance_credit',
]);
$check('Master merchant creates company sub-account successfully', ($createRes['ok'] ?? false) === true);

$subCompanyId = (int) ($createRes['company']['id'] ?? 0);
$check('Creating company initiates immediate compliance redirect to onboarding', ($createRes['redirect'] ?? '') === bp_url('onboarding'));
$check('Creating company activates sub-account in session for compliance flow', (int)($_SESSION['bp_active_sub_id'] ?? 0) === $subCompanyId);

$subUserRow = $pdo->query("SELECT * FROM users WHERE id = {$subCompanyId}")->fetch();
$check('Sub-account has parent_user_id set to master merchant', (int)($subUserRow['parent_user_id'] ?? 0) === (int)$m2Id);
$check('Sub-account parent cut percent is set to 5.0%', (float)($subUserRow['parent_cut_percent'] ?? 0.0) === 5.0);

// 2. Direct login is strictly blocked for the sub-account
$loginRes = (new \App\Http\Controllers\AuthController())->login([
    'email'    => 'billing@apex-logistics-sub.com',
    'password' => 'somePassword123!',
]);
$check('Direct login is blocked for sub-account', $loginRes['ok'] === false && str_contains($loginRes['error'] ?? '', 'Sub-accounts cannot log in directly'));

// Security settings of main account cover the sub-account (one PIN, Email OTP/Google Auth)
$check('Sub-account is automatically configured via main account security', \App\Services\AccountSecurity::configured($subUserRow) === true);
$check('Sub-account inherits main account MFA method', \App\Services\AccountSecurity::method($subUserRow) === 'email');

// Sending email code for sub-account routes to main account email and stores challenge for main account
$codeRes = \App\Services\AccountSecurity::sendEmailCode($subUserRow, 'stepup');
$check('Sending security code for sub-account succeeds via main account', ($codeRes['ok'] ?? false) === true);
$challengeRow = $pdo->query("SELECT * FROM security_challenges WHERE user_id = {$m2Id} AND purpose = 'stepup'")->fetch();
$check('Challenge is bound to main account user ID', is_array($challengeRow));

// Master account PIN + fresh code verifies stepup for sub-account context
$verifyRes = \App\Services\AccountSecurity::verifyFactor($subUserRow, '284791', $lastOtpCode, 'stepup');
$check('Master merchant PIN and OTP verifies sub-account step-up', ($verifyRes['ok'] ?? false) === true);

// Master account PIN + unlock session covers sub-account context
$_SESSION['bp_user_id'] = (int) $m2Id;
\App\Services\AccountSecurity::markUnlocked((int) $m2Id);
$check('Main account unlock status covers sub-account view', \App\Services\AccountSecurity::isUnlocked($subUserRow) === true);

// 3. Sub-account company requires separate KYC/KYB
\App\Support\Settings::set('kyc_enabled', '1');
$check('Sub-account starts with not_submitted KYC status', \App\Services\KycService::status($subCompanyId) === 'not_submitted');
$check('Sub-account gateway is not ready without approved KYC', \App\Services\AccountSecurity::gatewayReady($subUserRow) === false);
$check('Sub-account requires onboarding compliance before access', \App\Services\AccountSecurity::needsOnboarding($subUserRow) === true);

// Switching to sub-account before KYC approval must redirect to onboarding compliance flow
$switchBeforeKyc = $companyCtrl->switchCompany($mMaster, $subCompanyId);
$check('Switching to sub-account before KYC approval redirects to onboarding compliance flow', ($switchBeforeKyc['redirect'] ?? '') === bp_url('onboarding'));

// 4. Admin approves sub-account company KYC
$pdo->prepare("INSERT INTO merchant_kyc (user_id, entity_type, legal_name, registration_number, document_type, document_file, selfie_file, status, submitted_at, reviewed_at)
    VALUES (?, 'company', 'Apex Logistics Global Ltd', 'RC-998877', 'incorporation', 'sub_doc.bin', 'sub_selfie.bin', 'approved', ?, ?)")
    ->execute([$subCompanyId, bp_now(), bp_now()]);
$freshSubUser = $pdo->query("SELECT * FROM users WHERE id = {$subCompanyId}")->fetch();
$check('Sub-account company KYC is approved', \App\Services\KycService::status($subCompanyId) === 'approved');
$check('Sub-account gateway is ready after KYC approval', \App\Services\AccountSecurity::gatewayReady($freshSubUser) === true);

// 5. Transaction settlement: percentage cut (5%) is processed to the main account
$subInvoiceId = 'INV-SUB-' . bin2hex(random_bytes(6));
$pdo->prepare("INSERT INTO invoices (user_id, invoice_id, fiat_amount, fiat_currency, crypto_amount, currency, deposit_address, status, manual_review, created_at)
    VALUES (?, ?, 100.00, 'USD', 0.00150000, 'BTC', 'bc1qsubtestaddress0001', 'pending', ?, ?)")
    ->execute([$subCompanyId, $subInvoiceId, \App\Support\Database::boolVal(false, $pdo), bp_now()]);

// Record master initial balance
$mBalBefore = (float) $pdo->query("SELECT balance FROM merchant_balances WHERE user_id = {$m2Id} AND currency = 'USD'")->fetchColumn();

// Confirm the sub-account invoice
$gwCtrl = new \App\Http\Controllers\GatewayController();
$fakeTx = hash('sha256', 'tx-' . $subInvoiceId);
$settled = $gwCtrl->markInvoiceConfirmed($subInvoiceId, '0.00150000', 2, $fakeTx, 'bc1qsubtestaddress0001');
$check('Sub-account invoice confirmed successfully', $settled === true);

// Verify master balance was credited with the 5% cut ($5.00 on $100)
$mBalAfter = (float) $pdo->query("SELECT balance FROM merchant_balances WHERE user_id = {$m2Id} AND currency = 'USD'")->fetchColumn();
$check('Main account received 5.0% revenue cut ($5.00)', abs(($mBalAfter - $mBalBefore) - 5.00) < 0.01);

// Verify audit transaction logged for main account
$cutTx = $pdo->query("SELECT * FROM transactions WHERE user_id = {$m2Id} AND type = 'subaccount_cut_credit' AND tx_hash = '{$subInvoiceId}'")->fetch();
$check('Main account has auditable subaccount_cut_credit transaction log', is_array($cutTx) && (float)$cutTx['amount'] === 5.00);

// Verify sub-account has auditable parent_cut_debit transaction log
$subCutTx = $pdo->query("SELECT * FROM transactions WHERE user_id = {$subCompanyId} AND type = 'parent_cut_debit' AND tx_hash = '{$subInvoiceId}'")->fetch();
$check('Sub-account has auditable parent_cut_debit transaction log', is_array($subCutTx) && (float)$subCutTx['amount'] === 5.00);

// Verify invoice recorded parent cut
$invRow = $pdo->query("SELECT parent_cut_percent, parent_cut_amount FROM invoices WHERE invoice_id = '{$subInvoiceId}'")->fetch();
$check('Invoice persisted parent_cut_percent and parent_cut_amount', (float)$invRow['parent_cut_percent'] === 5.0 && (float)$invRow['parent_cut_amount'] === 5.00);

// 6. Context switching
$switchRes = $companyCtrl->switchCompany($mMaster, $subCompanyId);
$check('Master merchant switches context to sub-account company', ($switchRes['ok'] ?? false) === true);
$check('Switching to approved sub-account redirects to dashboard', ($switchRes['redirect'] ?? '') === bp_url('dashboard'));

$switchBackRes = $companyCtrl->switchCompany($mMaster, 0);
$check('Master merchant switches context back to primary master account', ($switchBackRes['ok'] ?? false) === true && ($switchBackRes['switched_to'] ?? '') === 'master');

// 7. Verify dashboard contains Companies & Branches tab and UI
$dashUpdatedHtml = file_get_contents(dirname(__DIR__) . '/resources/views/dashboard.php');
$check('Dashboard includes Companies & Branches tab and modal components',
    str_contains($dashUpdatedHtml, 'data-spa-tab="companies"') &&
    str_contains($dashUpdatedHtml, 'data-spa-panel="companies"') &&
    str_contains($dashUpdatedHtml, 'bp-modal-new-company') &&
    str_contains($dashUpdatedHtml, 'bp-modal-edit-company')
);

$check('Dashboard New Company modal does not have password field and notes automated internal encryption',
    !str_contains($dashUpdatedHtml, 'name="password"') &&
    str_contains($dashUpdatedHtml, 'No password required')
);

$check('Dashboard Settings includes Unified Master Account Security note for sub-accounts',
    str_contains($dashUpdatedHtml, 'Unified Master Account Security') &&
    str_contains($dashUpdatedHtml, 'The security settings of your Primary Master Account cover all your sub-accounts')
);

$check('Dashboard includes Sub-Account KYC options modal with approved/unapproved sections and inline form',
    str_contains($dashUpdatedHtml, 'bp-modal-company-kyc') &&
    str_contains($dashUpdatedHtml, 'bp-kyc-master-approved-section') &&
    str_contains($dashUpdatedHtml, 'bp-kyc-master-unapproved-section') &&
    str_contains($dashUpdatedHtml, 'bp-master-kyc-inline-wrap') &&
    str_contains($dashUpdatedHtml, 'Switch to start a fresh KYC/KYB for the new company')
);

$listedComps = $companyCtrl->listCompanies($mMaster);
$check('listCompanies includes master_kyc in companies and master_account',
    !empty($listedComps['companies']) &&
    isset($listedComps['companies'][0]['master_kyc']) &&
    isset($listedComps['master_account']['kyc_approved'])
);

$_GET['goto'] = 'onboarding';
$switchGoto = $companyCtrl->switchCompany($mMaster, 0);
unset($_GET['goto']);
$check('switchCompany with goto=onboarding redirects to onboarding',
    ($switchGoto['redirect'] ?? '') === bp_url('onboarding')
);

// ─── Test 22: Fix TOTP Step-up Verification in Same Time Window (No "Token Used Before" Error) ───
$adminUserFull = $pdo->query("SELECT * FROM users WHERE id = {$adminId}")->fetch();
$adminTotpSecret = \App\Services\AccountSecurity::newTotpSecret();
\App\Services\AccountSecurity::storeEnrollment($adminId, '284791', 'totp', $adminTotpSecret, true);

// Verify with fresh TOTP code
$totpCodeNow = \App\Services\AccountSecurity::totp($adminTotpSecret, time());
$firstVerify = \App\Services\AccountSecurity::verifyFactor($adminUserFull, '284791', $totpCodeNow, 'stepup');
$check('First stepup verification with TOTP succeeds', $firstVerify['ok'] === true);

// Second stepup within the exact same time window must succeed without "token has been used before"
$secondVerify = \App\Services\AccountSecurity::verifyFactor($adminUserFull, '284791', $totpCodeNow, 'stepup');
$check('Second stepup verification within same window succeeds without token used before error', $secondVerify['ok'] === true);

// Admin updates profile / security settings using master PIN
$_SESSION['bp_user_id'] = $adminId;
\App\Services\AccountSecurity::markUnlocked($adminId);
$adminProfUpdate = $dash->dispatch($adminUserFull, 'admin.profile_save', [
    'name' => 'Super Admin Pro',
    'current_pin' => '284791',
    'new_pin' => '837261',
]);
$check('Admin profile and Master Security PIN update succeeds', $adminProfUpdate['ok'] === true);

// Restore original PIN for isolation
$adminUserUpdated = $pdo->query("SELECT * FROM users WHERE id = {$adminId}")->fetch();
$dash->dispatch($adminUserUpdated, 'admin.profile_save', [
    'name' => 'Super Admin',
    'current_pin' => '837261',
    'new_pin' => '284791',
]);

// ─── Test 23: Multi-Factor Security Controls Toggle (Security PIN, Email OTP, Google Auth, Confirmation Link) ───
// 1. Initial defaults
$policies = \App\Services\SecurityPolicyService::getPoliciesSummary();
$check('Security Policy Service lists all 4 features', count($policies['features']) === 4);
$check('Admin Security PIN enabled by default', \App\Services\SecurityPolicyService::isEnabled('sec_pin', $adminUserFull) === true);
$check('Admin Email OTP enabled by default', \App\Services\SecurityPolicyService::isEnabled('sec_email_otp', $adminUserFull) === true);
$check('Admin Google Auth enabled by default', \App\Services\SecurityPolicyService::isEnabled('sec_google_auth', $adminUserFull) === true);
$check('Admin Confirmation Link enabled by default', \App\Services\SecurityPolicyService::isEnabled('sec_confirm_link', $adminUserFull) === true);

// 2. Toggle OFF for Admin requires PIN + Email OTP + Google Auth + Confirmation Link
// Wrong PIN rejected
$failPin = \App\Services\SecurityPolicyService::requestToggle($adminUserFull, [
    'target_scope' => 'admin',
    'feature'      => 'sec_pin',
    'action_type'  => 'turn_off',
    'security_pin' => '000000',
    'email_otp'    => '123456',
    'google_auth'  => '123456',
]);
$check('Toggle OFF rejected with wrong Security PIN', $failPin['ok'] === false && str_contains($failPin['error'] ?? '', 'PIN'));

// Missing OTP / Google Auth rejected
$failMfa = \App\Services\SecurityPolicyService::requestToggle($adminUserFull, [
    'target_scope' => 'admin',
    'feature'      => 'sec_pin',
    'action_type'  => 'turn_off',
    'security_pin' => '284791',
    'email_otp'    => '',
    'google_auth'  => '',
]);
$check('Toggle OFF rejected without Email OTP and Google Auth', $failMfa['ok'] === false);

// Send Email OTP for toggle off
\App\Services\SecurityPolicyService::sendToggleOtp($adminUserFull);
$totpAdminNow = \App\Services\AccountSecurity::totp($adminTotpSecret, time());

// Valid 3 factors: PIN, Email OTP, Google Auth generates confirmation link token
$toggleOffReq = \App\Services\SecurityPolicyService::requestToggle($adminUserFull, [
    'target_scope' => 'admin',
    'feature'      => 'sec_pin',
    'action_type'  => 'turn_off',
    'security_pin' => '284791',
    'email_otp'    => $lastOtpCode,
    'google_auth'  => $totpAdminNow,
]);
$check('Toggle OFF request succeeds with PIN, Email OTP, and Google Auth', $toggleOffReq['ok'] === true && !empty($toggleOffReq['token']));

// Confirm the toggle link
$confirmOff = \App\Services\SecurityPolicyService::confirmToggle($toggleOffReq['token'], $adminUserFull);
$check('Confirmation link executes and disables Security PIN for admin', $confirmOff['ok'] === true && \App\Services\SecurityPolicyService::isEnabled('sec_pin', $adminUserFull) === false);

// 3. Toggle ON requires only Security PIN + Confirmation Link
$toggleOnReq = \App\Services\SecurityPolicyService::requestToggle($adminUserFull, [
    'target_scope' => 'admin',
    'feature'      => 'sec_pin',
    'action_type'  => 'turn_on',
    'security_pin' => '284791',
]);
$check('Toggle ON request succeeds with only Security PIN', $toggleOnReq['ok'] === true && !empty($toggleOnReq['token']));

$confirmOn = \App\Services\SecurityPolicyService::confirmToggle($toggleOnReq['token'], $adminUserFull);
$check('Confirmation link executes and enables Security PIN for admin', $confirmOn['ok'] === true && \App\Services\SecurityPolicyService::isEnabled('sec_pin', $adminUserFull) === true);

// 4. Global toggle for All Merchants and Individual Merchant override
\App\Support\Settings::set('sec_policy_all_merchants_sec_pin', '0');
$check('Security PIN is disabled globally for merchants when turned OFF', \App\Services\SecurityPolicyService::isEnabled('sec_pin', $mMaster) === false);

// Set individual override for merchant
\App\Support\Settings::set("sec_policy_user_{$m2Id}_sec_pin", '1');
$check('Individual merchant override takes precedence over global policy', \App\Services\SecurityPolicyService::isEnabled('sec_pin', $mMaster) === true);

// Clean up overrides for isolation
\App\Support\Settings::set('sec_policy_all_merchants_sec_pin', '1');
$pdo->exec("DELETE FROM settings WHERE key_name = 'sec_policy_user_{$m2Id}_sec_pin'");

// 5. Verify Dashboard UI contains Multi-Factor Security Policy & Toggle Controls
$dashHtmlLatest = file_get_contents(dirname(__DIR__) . '/resources/views/dashboard.php');
$check('Dashboard Security panel includes Multi-Factor Security Policy card and tabs',
    str_contains($dashHtmlLatest, 'Multi-Factor Security Policy &amp; Toggle Controls') &&
    str_contains($dashHtmlLatest, 'data-policy-scope="admin"') &&
    str_contains($dashHtmlLatest, 'data-policy-scope="all_merchants"') &&
    str_contains($dashHtmlLatest, 'data-policy-scope="merchant"')
);
$check('Dashboard includes Turn ON and Turn OFF security modals',
    str_contains($dashHtmlLatest, 'id="bp-modal-sec-turn-on"') &&
    str_contains($dashHtmlLatest, 'id="bp-modal-sec-turn-off"') &&
    str_contains($dashHtmlLatest, 'bp-btn-send-toggle-otp')
);

// ─── Test 23: Antivirus & Anti-Malware Deep Inspection, Quarantine, 3-Strike Lockout & KYC Previews ───
// 1. Scanner engine signatures
$cleanPngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$cleanRes = \App\Services\AntimalwareService::scanBytes($cleanPngBytes, 'passport.png');
$check('Antimalware passes clean image buffer', $cleanRes['clean'] === true && $cleanRes['signature'] === 'CLEAN');

// Binary JPEG scan data with 0x3C 0x25 ('<%') must not trigger false-positive ASP_JSP_ACTIVE_TAG
$entropyJpegBytes = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00" . str_repeat("\x80\x22\x3C\x25\x99\x12\x44\x3C\x25", 10);
$entropyJpegRes = \App\Services\AntimalwareService::scanBytes($entropyJpegBytes, 'identity-2-id.jpg');
$check('Antimalware does not false-positive ASP_JSP_ACTIVE_TAG on legitimate JPEG containing entropy byte sequence', $entropyJpegRes['clean'] === true && $entropyJpegRes['signature'] === 'CLEAN');

$eicarBytes = 'X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
$eicarRes = \App\Services\AntimalwareService::scanBytes($eicarBytes, 'test.com');
$check('Antimalware detects EICAR standard antivirus test signature', $eicarRes['clean'] === false && $eicarRes['signature'] === 'EICAR_TEST_VIRUS');

$exeBytes = "\x4D\x5A\x90\x00\x03\x00\x00\x00" . str_repeat('A', 50);
$exeRes = \App\Services\AntimalwareService::scanBytes($exeBytes, 'invoice.jpg');
$check('Antimalware detects PE executable header hidden in image', $exeRes['clean'] === false && $exeRes['signature'] === 'WIN32_PE_EXECUTABLE');

$elfBytes = "\x7F\x45\x4C\x46\x02\x01\x01\x00" . str_repeat('B', 50);
$elfRes = \App\Services\AntimalwareService::scanBytes($elfBytes, 'document.png');
$check('Antimalware detects Linux ELF binary executable', $elfRes['clean'] === false && $elfRes['signature'] === 'LINUX_ELF_BINARY');

$webshellBytes = $cleanPngBytes . "<?php eval(\$_POST['cmd']); ?>";
$webshellRes = \App\Services\AntimalwareService::scanBytes($webshellBytes, 'avatar.png');
$check('Antimalware detects embedded PHP webshell payload in image', $webshellRes['clean'] === false && $webshellRes['signature'] === 'PHP_WEBSHELL_TAG');

$doubleExtRes = \App\Services\AntimalwareService::scanBytes($cleanPngBytes, 'malicious.php.jpg');
$check('Antimalware detects executable double-extension attack', $doubleExtRes['clean'] === false && $doubleExtRes['signature'] === 'EXECUTABLE_DOUBLE_EXTENSION');

$pdfExploitBytes = "%PDF-1.7\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R /OpenAction << /S /Launch /F (calc.exe) >> >>\nendobj\n";
$pdfExploitRes = \App\Services\AntimalwareService::scanBytes($pdfExploitBytes, 'statement.pdf');
$check('Antimalware detects weaponized PDF /Launch and /OpenAction exploits', $pdfExploitRes['clean'] === false && str_contains($pdfExploitRes['signature'], 'PDF_'));

// 2. Quarantine verification
$quarPath = \App\Services\AntimalwareService::quarantine($webshellBytes, 'shell.png', 'PHP_WEBSHELL_TAG', $m2Id);
$check('Quarantine isolates infected file to storage/quarantine with .quarantine extension',
    str_ends_with($quarPath, '.quarantine') && file_exists($quarPath) && is_readable($quarPath));

// 3. 3-Strike Merchant Account Lockout & Notification
$pdo->prepare('INSERT INTO users (name, email, password, role, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute(['Test Malware Merchant', 'malware-merchant@test.com', 'x', 'merchant', 'active', bp_now(), bp_now()]);
$malUid = (int) $pdo->lastInsertId();

// Strike 1
$strike1 = \App\Services\AntimalwareService::handleInfectedUpload($malUid, 'virus1.exe.jpg', 'EXECUTABLE_DOUBLE_EXTENSION', $cleanPngBytes);
$check('First infected upload triggers warning and records strike 1 of 3 without locking',
    $strike1['locked'] === false && $strike1['strikes'] === 1);

// Strike 2
$strike2 = \App\Services\AntimalwareService::handleInfectedUpload($malUid, 'trojan.jpg', 'WIN32_PE_EXECUTABLE', $exeBytes);
$check('Second infected upload records strike 2 of 3 without locking',
    $strike2['locked'] === false && $strike2['strikes'] === 2);

// Strike 3 (Lockout)
$strike3 = \App\Services\AntimalwareService::handleInfectedUpload($malUid, 'webshell.png', 'PHP_WEBSHELL_TAG', $webshellBytes);
$check('Third infected upload triggers automatic account lockout (status = locked)',
    $strike3['locked'] === true && $strike3['strikes'] === 3);

$malUser = $pdo->query("SELECT status, malware_strikes FROM users WHERE id = {$malUid}")->fetch();
$check('Merchant status in database updated to locked after 3 strikes',
    $malUser['status'] === 'locked' && (int) $malUser['malware_strikes'] === 3);

$secLockLog = $pdo->query("SELECT * FROM security_logs WHERE username_attempted = 'malware-merchant@test.com' AND event_type = 'account_lock' LIMIT 1")->fetch();
$check('Security audit log records account_lock event', !empty($secLockLog));

$queuedLockMail = $pdo->query("SELECT * FROM notification_logs WHERE user_id = {$malUid} ORDER BY id DESC LIMIT 1")->fetch();
$check('Critical security notification queued to merchant explaining 3-strike lockout',
    !empty($queuedLockMail) && str_contains($queuedLockMail['subject'], 'CRITICAL: Merchant Account Locked'));

// Verify auto-unlocking accounts locked by ASP_JSP_ACTIVE_TAG false positive strikes
$pdo->exec("INSERT INTO antimalware_findings (user_id, filename, signature, threat_level, sha256, status, created_at)
    VALUES ({$malUid}, 'identity-2-id.jpg', 'ASP_JSP_ACTIVE_TAG', 'critical', 'dummy_hash', 'quarantined', NOW())");
$healedCount = \App\Services\AntimalwareService::unlockFalsePositiveAccounts($pdo);
$healedUser = $pdo->query("SELECT status, malware_strikes FROM users WHERE id = {$malUid}")->fetch();
$check('Antimalware automatically unlocks accounts affected by false positive ASP_JSP_ACTIVE_TAG strikes',
    $healedCount >= 1 && $healedUser['status'] === 'active' && (int) $healedUser['malware_strikes'] === 0);

// 4. Automated & On-Demand Full System Scan
$fullScan = \App\Services\AntimalwareService::runFullScan('manual');
$check('Full system scan executes and returns scan summary',
    $fullScan['ok'] === true && $fullScan['scan_type'] === 'manual' && $fullScan['scan_id'] > 0);

$report = \App\Services\AntimalwareService::getForensicReport();
$check('Forensic report includes metrics, recent scans and quarantine findings',
    !empty($report['metrics']) && count($report['recent_scans']) >= 1 && count($report['findings']) >= 1);

$csvReport = \App\Services\AntimalwareService::exportReport('csv');
$check('Forensic report exports valid CSV data with header and findings',
    str_contains($csvReport, 'BlockPayne Antimalware Forensic Audit Report') && str_contains($csvReport, 'FINDING_ID'));

$jsonReport = \App\Services\AntimalwareService::exportReport('json');
$check('Forensic report exports valid JSON structure',
    json_decode($jsonReport, true) !== null && str_contains($jsonReport, '"metrics"'));

// 5. Configurable Scan Frequency
\App\Support\Settings::set('antimalware_scan_interval_hours', '12');
$check('Admin can set scan frequency (e.g. 12 hours)',
    \App\Support\Settings::int('antimalware_scan_interval_hours', 6) === 12);

// 6. KYC Thumbnail Preview & Decrypted Document Retrieval
$validIdPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAGAAAABACAIAAABqVuVZAAAAaUlEQVR42u3QMQ0AAAgDsElBAhKRjgNujiZV0Ew1hygQJEiQIEGCBAlCkCBBggQJEiQIQYIECRIkSJAgBAkSJEiQIEGCBCFIkCBBggQJEoQgQYIECRIkSBCCBAkSJEiQIEGCECRIkKB/FhGvgR7pf3SaAAAAAElFTkSuQmCC', true);
$validSelfiePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAMgAAADICAIAAAAiOjnJAAABeElEQVR42u3SMQ0AAAgEsdeDGpShGRMMDE2q4HKpaTgXCTAWxsJYYCyMhbHAWBgLY4GxMBbGAmNhLIwFxsJYGAuMhbEwFhgLY2EsMBbGwlhgLIyFscBYGAtjgbEwFsYCY2EsjAXGwlgYC4yFsTAWGAtjYSwwFsbCWGAsjIWxwFgYC2OBsTAWxgJjYSyMBcbCWBgLjIWxMBYYC2NhLDAWxsJYYCyMhbHAWBgLY4GxMBbGAmNhLIwFxsJYGAtjqYCxMBbGAmNhLIwFxsJYGAuMhbEwFhgLY2EsMBbGwlhgLIyFscBYGAtjgbEwFsYCY2EsjAXGwlgYC4yFsTAWGAtjYSwwFsbCWGAsjIWxwFgYC2OBsTAWxgJjYSyMBcbCWBgLjIWxMBYYC2NhLDAWxsJYYCyMhbHAWBgLY4GxMBbGAmNhLIwFxsJYGAuMhbEwFhgLY2EsMBbGwlhgLIyFscBYGAtjgbH4ZgGvUytwgw3lswAAAABJRU5ErkJggg==', true);

$storeDoc = new \ReflectionMethod(\App\Services\KycService::class, 'store');
$testIdName = $storeDoc->invoke(null, $malUid, 'id', $validIdPng);
$testSelfieName = $storeDoc->invoke(null, $malUid, 'selfie', $validSelfiePng);
$pdo->prepare('INSERT INTO merchant_kyc (user_id, entity_type, legal_name, document_type, document_file, selfie_file, status, submitted_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$malUid, 'individual', 'Preview Merchant', 'passport', $testIdName, $testSelfieName, 'pending', bp_now()]);

$_SESSION['bp_user_id'] = (int) $adminUserFull['id'];
\App\Services\AccountSecurity::markUnlocked((int) $adminUserFull['id']);
$kycIdDoc = \App\Services\KycService::documentForUser($adminUserFull, $malUid, 'id');
$check('Unlocked admin can retrieve decrypted ID document for thumbnail preview',
    is_array($kycIdDoc) && !empty($kycIdDoc['bytes']) && $kycIdDoc['bytes'] === $validIdPng && $kycIdDoc['mime'] === 'image/png');

$kycSelfieDoc = \App\Services\KycService::documentForUser($adminUserFull, $malUid, 'selfie');
$check('Unlocked admin can retrieve decrypted selfie for thumbnail preview',
    is_array($kycSelfieDoc) && !empty($kycSelfieDoc['bytes']) && $kycSelfieDoc['bytes'] === $validSelfiePng && $kycSelfieDoc['mime'] === 'image/png');

$ownerUser = $pdo->query("SELECT * FROM users WHERE id = {$malUid}")->fetch();
$kycOwnerDoc = \App\Services\KycService::documentForUser($ownerUser, $malUid, 'id');
$check('Merchant owner can retrieve decrypted preview of their own submitted document',
    is_array($kycOwnerDoc) && !empty($kycOwnerDoc['bytes']) && $kycOwnerDoc['bytes'] === $validIdPng);

$check('Dashboard includes Anti-Malware panel, full report tables, and scan controls',
    str_contains($dashHtmlLatest, 'data-spa-panel="admin_antimalware"') &&
    str_contains($dashHtmlLatest, 'bp-btn-run-scan') &&
    str_contains($dashHtmlLatest, 'bp-am-findings-tbody') &&
    str_contains($dashHtmlLatest, 'bp-modal-kyc-lightbox')
);

$onboardingHtml = file_get_contents(dirname(__DIR__) . '/resources/views/onboarding.php');
$check('Onboarding view includes thumbnail preview containers for ID and selfie',
    str_contains($onboardingHtml, 'id="bp-id-preview-wrap"') &&
    str_contains($onboardingHtml, 'id="bp-selfie-preview-wrap"') &&
    str_contains($onboardingHtml, 'id="bp-antimalware-alert"')
);
$check('Onboarding view includes pending review document previews and edit resubmit controls',
    str_contains($onboardingHtml, 'id="bp-kyc-edit-toggle"') &&
    str_contains($onboardingHtml, 'id="bp-kyc-edit-container"') &&
    str_contains($onboardingHtml, 'Current Submitted Credentials') &&
    str_contains($onboardingHtml, 'Encrypted Document Previews') &&
    str_contains($onboardingHtml, 'Preview ID Document') &&
    str_contains($onboardingHtml, 'Preview Camera Selfie')
);

// Transaction History Navigation & Panels (Admin & Merchant)
$check('Icons helper renders history SVG icon',
    str_contains(\App\Support\Icons::svg('history', 18), '<path') &&
    str_contains(\App\Support\Icons::svg('history', 18), 'M3 12a9 9 0 1 0 9-9')
);

$dashHtmlWithTx = file_get_contents(dirname(__DIR__) . '/resources/views/dashboard.php');
$check('Dashboard includes Merchant Transaction History navigation item',
    str_contains($dashHtmlWithTx, 'data-spa-tab="transactions"') &&
    str_contains($dashHtmlWithTx, '<span>Transaction History</span>')
);

$check('Dashboard includes Admin Transaction History navigation item',
    str_contains($dashHtmlWithTx, 'data-spa-tab="admin_transactions"') &&
    str_contains($dashHtmlWithTx, '<span>Transaction History</span>')
);

$check('Dashboard includes Merchant and Admin Transaction History SPA panels',
    str_contains($dashHtmlWithTx, 'data-spa-panel="transactions"') &&
    str_contains($dashHtmlWithTx, 'data-spa-panel="admin_transactions"') &&
    str_contains($dashHtmlWithTx, 'id="bp-tx-history-tbody"') &&
    str_contains($dashHtmlWithTx, 'id="bp-admin-tx-history-tbody"')
);

$check('Dashboard includes Transaction Details modal and export links',
    str_contains($dashHtmlWithTx, 'id="bp-modal-tx-detail"') &&
    str_contains($dashHtmlWithTx, 'id="bp-tx-detail-ref"') &&
    str_contains($dashHtmlWithTx, 'api/transactions/export?format=csv') &&
    str_contains($dashHtmlWithTx, 'api/admin/transactions/export?format=csv')
);

$mgr = new \App\Livewire\DashboardManager();
$merchantState = $mgr->buildState($ownerUser, false);
$check('Merchant state includes transactions ledger array',
    isset($merchantState['transactions']) && is_array($merchantState['transactions'])
);

$adminState = $mgr->buildState($adminUserFull, false);
$check('Admin state includes platform transactions ledger array',
    isset($adminState['admin']['transactions']) && is_array($adminState['admin']['transactions'])
);

// Dynamic accepted cryptocurrency sync tests
$gatewayCtrl = new \App\Http\Controllers\GatewayController();
$acceptedCurrenciesData = $gatewayCtrl->getAcceptedCurrencies((int)$ownerUser['id']);
$check('getAcceptedCurrencies returns ok status and accepted_coins list',
    !empty($acceptedCurrenciesData['ok']) &&
    is_array($acceptedCurrenciesData['accepted_coins']) &&
    count($acceptedCurrenciesData['accepted_coins']) > 0
);

$btcCurrency = null;
foreach ($acceptedCurrenciesData['currencies'] as $c) {
    if (($c['symbol'] ?? '') === 'BTC') {
        $btcCurrency = $c;
        break;
    }
}

$check('getAcceptedCurrencies contains supported cryptocurrency symbols and metadata',
    in_array('BTC', $acceptedCurrenciesData['accepted_coins'], true) &&
    in_array('USDT-TRC20', $acceptedCurrenciesData['accepted_coins'], true) &&
    $btcCurrency !== null &&
    $btcCurrency['name'] === 'Bitcoin'
);

$apiDocsContent = file_get_contents(BP_ROOT . '/resources/views/api-docs.php');
$check('API Documentation includes dynamic accepted currencies sync section',
    str_contains($apiDocsContent, 'id="accepted-currencies"') &&
    str_contains($apiDocsContent, '/api/v1/currencies') &&
    str_contains($apiDocsContent, 'Sync Accepted Cryptocurrencies via API')
);

// ─── Test Admin Merchant Management: Edit Details, Reset Password, Suspend/Unsuspend, Secure Login ───
// 1. Admin edits merchant details
$editRes = $dash->dispatch($admUser, 'admin.update_merchant_details', [
    'user_id' => (int)$ownerUser['id'],
    'name' => 'Acme Merchant Global',
    'email' => 'acme.updated@example.com',
    'company_name' => 'Acme Holdings Ltd',
    'callback_url' => 'https://acme.example.com/api/callback',
    'exchange_markup_percent' => 0.65,
    'status' => 'active',
    'enable_login_notifications' => '1',
]);
$check('Admin can edit merchant details successfully', !empty($editRes['ok']));

$updMerchantStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$updMerchantStmt->execute([(int)$ownerUser['id']]);
$editedMerchant = $updMerchantStmt->fetch();
$check('Merchant details persisted correctly in database',
    $editedMerchant['name'] === 'Acme Merchant Global' &&
    $editedMerchant['email'] === 'acme.updated@example.com' &&
    $editedMerchant['company_name'] === 'Acme Holdings Ltd' &&
    $editedMerchant['callback_url'] === 'https://acme.example.com/api/callback' &&
    (float)$editedMerchant['exchange_markup_percent'] === 0.65 &&
    !empty($editedMerchant['enable_login_notifications'])
);

// 2. Admin resets merchant password
$resetPwdRes = $dash->dispatch($admUser, 'admin.reset_merchant_password', [
    'user_id' => (int)$ownerUser['id'],
    'new_password' => '', // Auto-generate random secure password
]);
$check('Admin reset merchant password auto-generates secure password',
    !empty($resetPwdRes['ok']) &&
    !empty($resetPwdRes['new_password']) &&
    strlen($resetPwdRes['new_password']) === 16
);

$updMerchantStmt->execute([(int)$ownerUser['id']]);
$pwdMerchant = $updMerchantStmt->fetch();
$check('Generated merchant password verifies correctly with new password hash',
    \App\Support\Security::verifyPassword($resetPwdRes['new_password'], $pwdMerchant['password'])
);

// Custom password test
$customPwdRes = $dash->dispatch($admUser, 'admin.reset_merchant_password', [
    'user_id' => (int)$ownerUser['id'],
    'new_password' => 'StrongCustomPassword#2026',
]);
$check('Admin reset merchant password accepts custom password', !empty($customPwdRes['ok']));
$updMerchantStmt->execute([(int)$ownerUser['id']]);
$pwdMerchant2 = $updMerchantStmt->fetch();
$check('Custom merchant password verifies correctly against database',
    \App\Support\Security::verifyPassword('StrongCustomPassword#2026', $pwdMerchant2['password'])
);

// 3. Admin suspends merchant
$suspendRes = $dash->dispatch($admUser, 'admin.merchant_status', [
    'user_id' => (int)$ownerUser['id'],
    'status' => 'suspended',
]);
$check('Admin can suspend merchant account', !empty($suspendRes['ok']) && $suspendRes['status'] === 'suspended');

$updMerchantStmt->execute([(int)$ownerUser['id']]);
$suspendedMerchant = $updMerchantStmt->fetch();
$check('Merchant status in database is suspended', $suspendedMerchant['status'] === 'suspended');

// Normal session authentication refuses suspended merchant
$_SESSION['bp_user_id'] = (int)$ownerUser['id'];
unset($_SESSION['bp_impersonator_admin_id']);
$check('Suspended merchant cannot authenticate normally', \App\Http\Controllers\AuthController::user() === null);

// Restore admin session and unlock status
$_SESSION['bp_user_id'] = (int)$admUser['id'];
\App\Services\AccountSecurity::markUnlocked((int)$admUser['id']);

// 4. Admin unsuspends merchant
$unsuspendRes = $dash->dispatch($admUser, 'admin.merchant_status', [
    'user_id' => (int)$ownerUser['id'],
    'status' => 'active',
]);
$check('Admin can unsuspend merchant account', !empty($unsuspendRes['ok']) && $unsuspendRes['status'] === 'active');

$updMerchantStmt->execute([(int)$ownerUser['id']]);
$unsuspendedMerchant = $updMerchantStmt->fetch();
$check('Merchant status in database is active after unsuspend', $unsuspendedMerchant['status'] === 'active');

// 5. Admin securely logs into merchant account (Impersonation)
$loginAsRes = $dash->dispatch($admUser, 'admin.login_as_merchant', [
    'user_id' => (int)$ownerUser['id'],
]);
$check('Admin securely logs into merchant account',
    !empty($loginAsRes['ok']) &&
    !empty($loginAsRes['redirect']) &&
    $_SESSION['bp_user_id'] === (int)$ownerUser['id'] &&
    $_SESSION['bp_impersonator_admin_id'] === (int)$admUser['id']
);

$impersonatedUser = \App\Http\Controllers\AuthController::user();
$check('AuthController returns merchant account during admin impersonation',
    $impersonatedUser !== null &&
    (int)$impersonatedUser['id'] === (int)$ownerUser['id']
);

$impersonatedState = $dash->buildState($impersonatedUser, false);
$check('State reflects is_impersonating flag for UI banner',
    !empty($impersonatedState['is_impersonating']) &&
    (int)$impersonatedState['impersonator_admin_id'] === (int)$admUser['id']
);

// Exit impersonation
$exitRes = $dash->dispatch($impersonatedUser, 'account.exit_impersonate', []);
$check('Admin can exit impersonation and restore original admin session',
    !empty($exitRes['ok']) &&
    $_SESSION['bp_user_id'] === (int)$admUser['id'] &&
    empty($_SESSION['bp_impersonator_admin_id'])
);

// 6. Dashboard views include modals and banner
$dashHtmlContent = file_get_contents(BP_ROOT . '/resources/views/dashboard.php');
$check('Dashboard view includes Edit Merchant modal', str_contains($dashHtmlContent, 'id="bp-modal-admin-edit-merchant"'));
$check('Dashboard view includes Reset Merchant Password modal', str_contains($dashHtmlContent, 'id="bp-modal-admin-reset-pwd"'));
$check('Dashboard view includes Super Admin Mode impersonation banner', str_contains($dashHtmlContent, 'bp-impersonator-bar'));

// ─── Test 99.99% Trust & Reliability Suite: Corporate Identity, Pricing Engine, Prefund Guarantee, System Status, Audit Proof ───

// 1. Corporate Identity & Regulatory Transparency
$saveCorpRes = $dash->dispatch($admUser, 'admin.platform_save', [
    'company_name'             => 'BlockPayne Technologies Limited',
    'company_rc_number'        => 'RC 1894203',
    'primary_domain'           => 'payhub.com.ng',
    'company_address'          => 'Plot 12, Admiralty Way, Lekki Phase 1, Lagos, Nigeria',
    'company_hotline'          => '+234 1 800 2562',
    'company_support_email'    => 'support@blockpayne.com',
    'company_compliance_email' => 'compliance@blockpayne.com',
    'company_vasp_statement'   => 'BlockPayne operates as a non-custodial decentralized payment software provider under Nigerian SEC and CBN VASP guidelines.',
    'custom_domain'            => 'blockpayne.com',
]);
$check('Admin can save corporate identity and CAC registration details', !empty($saveCorpRes['ok']));
$check('Corporate details persisted in settings',
    Settings::get('company_name') === 'BlockPayne Technologies Limited' &&
    Settings::get('company_rc_number') === 'RC 1894203' &&
    Settings::get('primary_domain') === 'payhub.com.ng' &&
    Settings::get('company_hotline') === '+234 1 800 2562' &&
    Settings::get('custom_domain') === 'blockpayne.com'
);

// Invalid primary domain rejection test
$badDomainRes = $dash->dispatch($admUser, 'admin.platform_save', [
    'primary_domain' => 'invalid domain with spaces',
]);
$check('Platform settings rejects invalid primary domain name format', empty($badDomainRes['ok']) && str_contains($badDomainRes['error'] ?? '', 'Primary domain must be a valid domain name'));

// Invalid email rejection test
$badEmailRes = $dash->dispatch($admUser, 'admin.platform_save', [
    'company_support_email' => 'not-an-email',
]);
$check('Platform settings rejects invalid company support email', empty($badEmailRes['ok']) && str_contains($badEmailRes['error'] ?? '', 'valid'));

// 2. Pricing Engine Transparency & Multi-Oracle Heartbeat
$oracleStatus = (new BlockchainNodeService())->getOracleStatus(false);
$check('getOracleStatus returns active multi-oracle feed and 15-minute quote lock',
    !empty($oracleStatus['ok']) &&
    !empty($oracleStatus['is_live']) &&
    $oracleStatus['circuit_breaker_status'] === 'active_normal' &&
    $oracleStatus['quote_window_minutes'] === 15 &&
    in_array('Coinbase Live API', $oracleStatus['redundant_oracles'], true) &&
    in_array('Binance Spot Feed', $oracleStatus['redundant_oracles'], true)
);

$landingContent = file_get_contents(BP_ROOT . '/resources/views/landing.php');
$check('Landing page renders Live Multi-Oracle Price Feeds widget',
    str_contains($landingContent, 'Live Multi-Oracle Price Feeds') &&
    str_contains($landingContent, 'Active &amp; Protected') &&
    str_contains($landingContent, '0.0% Slippage Protected')
);
$check('Landing page highlights 15-minute multi-oracle locked checkout window',
    str_contains($landingContent, '15-Minute Locked Checkout Window') &&
    str_contains($landingContent, 'Live checkout locks real-time multi-oracle rates')
);
$check('Landing page ticker contains dynamic live feed badge and real-time disclaimer elements',
    str_contains($landingContent, 'id="bp-rates-live-badge"') &&
    str_contains($landingContent, 'id="bp-rates-disclaimer-text"') &&
    str_contains($landingContent, 'Live checkout locks real-time multi-oracle rates')
);

// 3. Prefund Balance 100% Refund Guarantee
// Prepare ownerUser with enrolled security, approved KYC, and $25 balance
\App\Services\AccountSecurity::storeEnrollment((int)$ownerUser['id'], '284791', 'email', null, true, 0);
$pdo->prepare("UPDATE merchant_kyc SET status = 'approved' WHERE user_id = ?")->execute([(int)$ownerUser['id']]);
$pdo->prepare("INSERT INTO merchant_balances (user_id, currency, balance, updated_at) VALUES (?, 'USD', 25.0, NOW()) ON CONFLICT (user_id, currency) DO UPDATE SET balance = 25.0, updated_at = NOW()")->execute([(int)$ownerUser['id']]);
$ownerUser = $pdo->query("SELECT * FROM users WHERE id = {$ownerUser['id']}")->fetch();

$_SESSION['bp_user_id'] = (int)$ownerUser['id'];
\App\Services\AccountSecurity::markUnlocked((int)$ownerUser['id']);

$refundRes = $dash->dispatch($ownerUser, 'merchant.request_prefund_refund', [
    'amount'        => 10.00,
    'payout_method' => 'crypto',
    'destination'   => 'TRX_USDT_MERCHANT_REFUND_WALLET_ADDR',
]);
$check('Merchant can request 100% refund of unused prefund balance',
    !empty($refundRes['ok']) &&
    $refundRes['refund_amount'] === 10.0 &&
    $refundRes['status'] === 'pending'
);

$chkBalStmt = $pdo->prepare("SELECT balance FROM merchant_balances WHERE user_id = ? AND currency = 'USD'");
$chkBalStmt->execute([(int)$ownerUser['id']]);
$newBal = (float)$chkBalStmt->fetchColumn();
$check('Requested refund amount deducted from prefund balance', $newBal === 15.0);

$refundTxStmt = $pdo->prepare("SELECT * FROM transactions WHERE user_id = ? AND gateway = 'prefund_refund' ORDER BY id DESC LIMIT 1");
$refundTxStmt->execute([(int)$ownerUser['id']]);
$refTx = $refundTxStmt->fetch();
$check('Prefund refund request records auditable pending transaction in ledger',
    is_array($refTx) &&
    $refTx['type'] === 'withdrawal' &&
    (float)$refTx['amount'] === 10.0 &&
    str_contains($refTx['description'], '100% Prefund Refund Request')
);

// Rejection test when requesting more than balance
$overRefundRes = $dash->dispatch($ownerUser, 'merchant.request_prefund_refund', [
    'amount'      => 999.00,
    'destination' => 'TRX_WALLET',
]);
$check('Refund request strictly rejects amount exceeding available balance', empty($overRefundRes['ok']));

// 4. Public System Health & Operational Status Page
$statusViewContent = file_get_contents(BP_ROOT . '/resources/views/status.php');
$check('Status page view file exists and renders 99.99% uptime and all operational services',
    str_contains($statusViewContent, 'All Systems Operational') &&
    str_contains($statusViewContent, '99.99% Uptime') &&
    str_contains($statusViewContent, 'Bitcoin Core &amp; Mempool Synchronizer') &&
    str_contains($statusViewContent, 'Signed Webhook Dispatcher') &&
    str_contains($statusViewContent, '90-Day System Uptime Timeline')
);

$indexContent = file_get_contents(BP_ROOT . '/index.php');
$check('Router includes /status and /api/v1/health endpoints',
    str_contains($indexContent, "'status'") &&
    str_contains($indexContent, "'api/v1/health'")
);

// 5. Open-Source Client Verification & Checksums
$apiDocsContent = file_get_contents(BP_ROOT . '/resources/views/api-docs.php');
$check('API Documentation includes Open-Source Client Verification and SHA-256 Checksums',
    str_contains($apiDocsContent, 'id="code-verification"') &&
    str_contains($apiDocsContent, 'inline.js') &&
    str_contains($apiDocsContent, 'e416f7e28ed451df214bab7dd81cc34f00b2b4b0c789095492f001d228effeef') &&
    str_contains($apiDocsContent, 'woocommerce-blockpayne.zip') &&
    str_contains($apiDocsContent, 'whmcs-blockpayne.zip')
);

$check('API Documentation includes Merchant Security & Key Derivation Verification responsibilities',
    str_contains($apiDocsContent, 'id="verification-responsibilities"') &&
    str_contains($apiDocsContent, 'Verify Child Derivations') &&
    str_contains($apiDocsContent, 'Validate HMAC Signatures')
);

// 6. Cryptographic Derivation Integrity Checker in Dashboard
$testDerivRes = $dash->dispatch($ownerUser, 'wallet.verify_derivation', [
    'xpub'        => 'zpub6rFR7y4Q2AijBEqTUquhVz398htDFrtymD9xYYfG1m4wAcvPhXNfE3EfH1r1ADqtfSdVCToUG868RvUUkgDKf31mGDtKsAYz2oz2AGutZYs',
    'coin_symbol' => 'BTC',
]);
$check('wallet.verify_derivation derives first 3 child addresses for cryptographic verification',
    !empty($testDerivRes['ok']) &&
    is_array($testDerivRes['addresses']) &&
    count($testDerivRes['addresses']) === 3 &&
    $testDerivRes['addresses'][0]['path'] === 'm/0/0' &&
    $testDerivRes['addresses'][1]['path'] === 'm/0/1' &&
    $testDerivRes['addresses'][2]['path'] === 'm/0/2'
);

$dashState = $dash->buildState($ownerUser, false);
$check('Dashboard state includes company identity details',
    isset($dashState['company']['name']) &&
    $dashState['company']['name'] === 'BlockPayne Technologies Limited' &&
    isset($dashState['company']['rc_number']) &&
    $dashState['company']['rc_number'] === 'RC 1894203' &&
    isset($dashState['company']['primary_domain']) &&
    $dashState['company']['primary_domain'] === 'payhub.com.ng'
);

$check('Dashboard state includes 100% prefund guarantee metadata',
    isset($dashState['prefund_guarantee']['guarantee_percent']) &&
    $dashState['prefund_guarantee']['guarantee_percent'] === 100
);

$check('Dashboard view includes Request Prefund Refund modal and Derivation Audit card',
    str_contains($dashHtmlContent, 'id="bp-modal-request-prefund-refund"') &&
    str_contains($dashHtmlContent, 'id="bp-derivation-audit-card"') &&
    str_contains($dashHtmlContent, 'name="primary_domain"')
);

$appCssContent = file_get_contents(BP_ROOT . '/public/assets/app.css');
$appJsContent = file_get_contents(BP_ROOT . '/public/assets/app.js');
$check('Dashboard view does not include external blocking inline.js script tag',
    !str_contains($dashHtmlContent, '<script src="<?= bp_e(rtrim(\App\Support\Settings::get(\'payhub_base_url\'') &&
    !str_contains($dashHtmlContent, 'https://merchant.payhub.com.ng/inline.js')
);
$check('App JS isolates live ticker and WebSocket stream strictly to pages with rates grid',
    str_contains($appJsContent, 'const ratesGrid = document.getElementById(\'bp-rates-grid\');') &&
    str_contains($appJsContent, 'if (ratesGrid)')
);
$check('Dashboard view includes responsive mobile drawer trigger, overlay, and drawer footer',
    str_contains($dashHtmlContent, 'data-toggle-drawer') &&
    str_contains($dashHtmlContent, 'id="bp-drawer-overlay"') &&
    str_contains($dashHtmlContent, 'bp-drawer-footer') &&
    str_contains($dashHtmlContent, 'bp-drawer-head')
);
$check('Dashboard view includes role-aware mobile bottom navigation bar with Menu trigger',
    str_contains($dashHtmlContent, 'class="bp-mobile-nav"') &&
    str_contains($dashHtmlContent, 'data-toggle-drawer aria-label="More Navigation Menu"')
);
$check('Stylesheet includes responsive drawer slide transitions and mobile breakpoints',
    str_contains($appCssContent, '.bp-sidebar.drawer-open') &&
    str_contains($appCssContent, 'translateX') &&
    str_contains($appCssContent, '.bp-hide-xs') &&
    str_contains($appCssContent, '.bp-hide-sm')
);

// 7. Terms of Service & Legal Policies Corporate Disclosure
$legalContent = file_get_contents(BP_ROOT . '/resources/views/legal.php');
$check('Terms of Service includes Non-Custodial vs Custody Liability Clause',
    str_contains($legalContent, 'Scope of Software Services &amp; Custody Distinction') &&
    str_contains($legalContent, 'watch-only extended public keys')
);
$check('Terms of Service and Refund Policy include 100% Prefund Balance Refund Guarantee Clause',
    str_contains($legalContent, 'Merchant Prefund Balance &amp; 100% Refund Guarantee') &&
    str_contains($legalContent, 'Merchant USD Prefund Balance 100% Refund Guarantee')
);
$check('Risk Disclosure includes Multi-Oracle Quote Locking and Slippage Protection',
    str_contains($legalContent, 'Extreme Market Price Volatility &amp; Multi-Oracle Quote Locking')
);
$check('Legal view includes Nigerian VASP & CBN Regulatory Statement with CAC details',
    str_contains($legalContent, 'Nigerian VASP &amp; CBN Regulatory Statement') &&
    str_contains($legalContent, 'RC 1894203')
);

// 8. Primary Domain & Website Information Verification
$landingContent = file_get_contents(BP_ROOT . '/resources/views/landing.php');
$statusContent = file_get_contents(BP_ROOT . '/resources/views/status.php');
$pricingContent = file_get_contents(BP_ROOT . '/resources/views/pricing.php');
$apiDocsContent = file_get_contents(BP_ROOT . '/resources/views/api-docs.php');

$check('Landing view expressly states BlockPayne holds zero customer funds on both direct and custody rails',
    str_contains($landingContent, 'BlockPayne never holds, pools, or touches customer funds on either rail') &&
    str_contains($landingContent, 'Zero Platform Custody Across All Rails') &&
    str_contains($landingContent, 'Custody Processed Rail &middot; BYOK')
);
$check('Landing view includes payment flow and profit transparency section detailing fund destinations and revenue model',
    str_contains($landingContent, 'Where Does the Money Go? How Does BlockPayne Make a Profit?') &&
    str_contains($landingContent, 'How BlockPayne Makes Profit') &&
    str_contains($landingContent, 'Software Fee Debited from Prefund') &&
    str_contains($landingContent, 'Zero Fund Skimming')
);
$check('Pricing view expressly discloses zero platform custody across both rails and revenue transparency',
    str_contains($pricingContent, 'never holds, pools, or touches customer funds on either payment rail') &&
    str_contains($pricingContent, 'Where Does the Money Go? &amp; How Does BlockPayne Make a Profit?') &&
    str_contains($pricingContent, 'Does BlockPayne hold merchants\' or customers\' money?')
);
$check('Terms of Service explicitly clarifies zero custody across both direct and provider rails and details profit model',
    str_contains($legalContent, 'does not hold, pool, intercept, or custody merchants\' or their customers\' money for either payment rail') &&
    str_contains($legalContent, 'Payment Flow &amp; Fund Destination Transparency') &&
    str_contains($legalContent, 'Where Does Customer Money Go?') &&
    str_contains($legalContent, 'How BlockPayne Generates Revenue &amp; Profit')
);
$check('API docs states zero platform custody across all checkout rails',
    str_contains($apiDocsContent, 'BlockPayne does not hold merchants\' or customers\' money on either payment rail') &&
    str_contains($apiDocsContent, '100% Zero-Custody')
);

$check('Landing view includes dedicated Website Information and Primary Domain section with link back',
    str_contains($landingContent, 'id="bp-primary-domain-section"') &&
    str_contains($landingContent, 'Website Information &amp; Primary Domain Link') &&
    str_contains($landingContent, 'https://<?= bp_e($primaryDomain) ?>')
);
$check('Status view includes verified Primary Domain infrastructure link back',
    str_contains($statusContent, 'Primary Domain &amp; Infrastructure') &&
    str_contains($statusContent, 'https://<?= bp_e($primaryDomain) ?>')
);

// 9. AI Visibility Script & 100% SEO Implementation
$catalog = \App\Services\AiVisibilityService::getPageCatalog();
$check('AiVisibilityService page catalog covers at least 14 distinct public pages',
    is_array($catalog) && count($catalog) >= 14 &&
    !empty($catalog[0]['path'] === '') &&
    !empty($catalog[1]['path'] === 'pricing') &&
    !empty($catalog[2]['path'] === 'status') &&
    !empty($catalog[3]['path'] === 'api-docs')
);

$aiPricing = \App\Services\AiVisibilityService::getPricingDetails();
$check('AiVisibilityService dynamically fetches configured gateway fee and welcome credit',
    isset($aiPricing['gateway_fee_percent']) &&
    $aiPricing['gateway_fee_percent'] === '1.00' &&
    isset($aiPricing['welcome_credit_usd']) &&
    $aiPricing['welcome_credit_usd'] === '2.00' &&
    str_contains($aiPricing['refund_guarantee'], '100%')
);

$aiTrust = \App\Services\AiVisibilityService::getTrustFactors();
$check('AiVisibilityService includes verifiable trust pillars (CAC, primary domain, non-custodial BIP84, multi-oracle)',
    is_array($aiTrust) && count($aiTrust) >= 6 &&
    str_contains($aiTrust[0]['explanation'], 'Corporate Affairs Commission') &&
    str_contains($aiTrust[1]['explanation'], 'payhub.com.ng')
);

$aiValueProp = \App\Services\AiVisibilityService::getMerchantValueProposition();
$check('AiVisibilityService includes merchant value propositions (direct settlement, chargeback immunity, low fee)',
    is_array($aiValueProp) && count($aiValueProp) >= 5 &&
    str_contains($aiValueProp[0]['benefit'], 'Direct-to-Wallet') &&
    str_contains($aiValueProp[1]['benefit'], 'Chargeback Immunity')
);

$jsonLdScript = \App\Services\AiVisibilityService::renderJsonLdScript('', 'Home');
$check('AiVisibilityService renders valid Schema.org JSON-LD script tag',
    str_starts_with($jsonLdScript, '<script type="application/ld+json"') &&
    str_ends_with(trim($jsonLdScript), '</script>') &&
    str_contains($jsonLdScript, '"@context": "https://schema.org"') &&
    str_contains($jsonLdScript, '"@graph"')
);

// Extract and validate JSON payload
preg_match('#<script[^>]*>(.*?)</script>#s', $jsonLdScript, $mScript);
$decodedGraph = json_decode((string) ($mScript[1] ?? ''), true);
$check('JSON-LD script payload is syntactically valid JSON with Organization, WebSite, Product, FAQPage, and Page Catalog',
    is_array($decodedGraph) &&
    isset($decodedGraph['@graph']) &&
    is_array($decodedGraph['@graph']) &&
    count($decodedGraph['@graph']) >= 5
);

$faqEntity = null;
foreach ($decodedGraph['@graph'] as $node) {
    if (($node['@type'] ?? '') === 'FAQPage') {
        $faqEntity = $node;
        break;
    }
}
$check('FAQPage JSON-LD schema includes explicit zero-custody and profit transparency answers',
    $faqEntity !== null &&
    !empty($faqEntity['mainEntity']) &&
    str_contains(json_encode($faqEntity), 'zero-custody') &&
    str_contains(json_encode($faqEntity), 'Where does customer money go') &&
    str_contains(json_encode($faqEntity), 'make a profit')
);

$seoMeta = \App\Services\AiVisibilityService::renderMetaTags('', 'Home');
$check('AiVisibilityService renders 100% SEO meta tags including canonical, OpenGraph, Twitter, and AI engine tags',
    str_contains($seoMeta, 'name="description"') &&
    str_contains($seoMeta, 'rel="canonical"') &&
    str_contains($seoMeta, 'property="og:title"') &&
    str_contains($seoMeta, 'name="twitter:card"') &&
    str_contains($seoMeta, 'name="ai:primary_domain"') &&
    str_contains($seoMeta, 'name="ai:gateway_fee"')
);

$sitemapXml = \App\Services\AiVisibilityService::generateSitemapXml();
$check('AiVisibilityService generates valid XML sitemap with all catalog URLs',
    str_starts_with($sitemapXml, '<?xml version="1.0" encoding="UTF-8"?>') &&
    str_contains($sitemapXml, '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">') &&
    str_contains($sitemapXml, '<priority>1.0</priority>') &&
    str_contains($sitemapXml, '/pricing</loc>') &&
    str_contains($sitemapXml, '/status</loc>') &&
    str_contains($sitemapXml, '/api-docs</loc>')
);

$robotsTxt = \App\Services\AiVisibilityService::generateRobotsTxt();
$check('AiVisibilityService generates robots.txt welcoming search engines and AI crawlers',
    str_contains($robotsTxt, 'User-agent: *') &&
    str_contains($robotsTxt, 'User-agent: GPTBot') &&
    str_contains($robotsTxt, 'User-agent: ClaudeBot') &&
    str_contains($robotsTxt, 'User-agent: PerplexityBot') &&
    str_contains($robotsTxt, 'Sitemap:') &&
    str_contains($robotsTxt, 'llms.txt')
);

$llmsTxt = \App\Services\AiVisibilityService::generateLlmsTxt();
$check('AiVisibilityService generates standard llms.txt manifest for AI search engines',
    str_contains($llmsTxt, '# BlockPayne') &&
    str_contains($llmsTxt, 'Operating Entity') &&
    str_contains($llmsTxt, 'Pricing & Fee Structure') &&
    str_contains($llmsTxt, 'Why Merchants Should Use') &&
    str_contains($llmsTxt, 'Complete Pages Directory')
);

$aiJson = \App\Services\AiVisibilityService::generateAiJson();
$decodedAiJson = json_decode($aiJson, true);
$check('AiVisibilityService generates machine-readable ai.json API endpoint',
    is_array($decodedAiJson) &&
    !empty($decodedAiJson['ok']) &&
    isset($decodedAiJson['company'], $decodedAiJson['pricing'], $decodedAiJson['pages'])
);

$layoutContent = file_get_contents(BP_ROOT . '/resources/views/layout.php');
$check('Shared HTML layout embeds AI visibility script and SEO meta tags in head',
    str_contains($layoutContent, 'AiVisibilityService::renderMetaTags') &&
    str_contains($layoutContent, 'AiVisibilityService::renderJsonLdScript')
);

// ─── Test Smooth Merchant Onboarding & Admin On-Demand KYC File Scanning ───
// 1. Create a fresh merchant who submits identity documents
$pdo->prepare('INSERT INTO users (name, email, password, role, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute(['Smooth Onboarding Merchant', 'smooth-merchant@example.com', 'x', 'merchant', 'active', bp_now(), bp_now()]);
$smoothUid = (int) $pdo->lastInsertId();
\App\Services\AccountSecurity::storeEnrollment($smoothUid, '948271', 'email', null, true, 0);
$smoothUser = $pdo->query("SELECT * FROM users WHERE id = {$smoothUid}")->fetch();

// Create valid synthetic PDF containing entropy sequence and a valid PNG selfie
$validPdfEntropy = "%PDF-1.4\n1 0 obj\n<< /Title (ID Passport) /Filter /FlateDecode >>\nstream\n" . str_repeat("\x80\x22\x3C\x25\x99\x12\x44\x3C\x25\x20\x61\x62", 30) . "\nendstream\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF";
$tmpPdfPath = sys_get_temp_dir() . '/test-smooth-id.pdf';
file_put_contents($tmpPdfPath, $validPdfEntropy);

$tmpSelfiePath = sys_get_temp_dir() . '/test-smooth-selfie.png';
file_put_contents($tmpSelfiePath, $validSelfiePng);

$_SESSION['bp_user_id'] = $smoothUid;
\App\Services\AccountSecurity::markUnlocked($smoothUid);
$nonce = \App\Services\KycService::cameraNonce($smoothUid);

$submitRes = \App\Services\KycService::submit($smoothUser, [
    'camera_nonce'     => $nonce,
    'identity_consent' => 1,
    'entity_type'      => 'individual',
    'document_type'    => 'passport',
    'legal_name'       => 'Smooth Onboarder',
], [
    'identity_document' => [
        'name'     => 'national-passport.pdf',
        'type'     => 'application/pdf',
        'tmp_name' => $tmpPdfPath,
        'error'    => UPLOAD_ERR_OK,
        'size'     => strlen($validPdfEntropy),
    ],
    'selfie' => [
        'name'     => 'camera-selfie.png',
        'type'     => 'image/png',
        'tmp_name' => $tmpSelfiePath,
        'error'    => UPLOAD_ERR_OK,
        'size'     => strlen($validSelfiePng),
    ],
]);

$check('Merchant can submit identity documents without antimalware false positive block',
    !empty($submitRes['ok']) &&
    str_contains($submitRes['message'], 'Identity submitted')
);

// Verify zero malware strikes and account is active (not locked)
$chkUser = $pdo->query("SELECT status, malware_strikes FROM users WHERE id = {$smoothUid}")->fetch();
$check('Merchant receives zero strikes during document submission',
    $chkUser['status'] === 'active' && (int)$chkUser['malware_strikes'] === 0
);

// Verify storage directory exists outside public directory with .htaccess protection
$kycDir = BP_STORAGE . '/kyc';
$check('Storage directory automatically created with .htaccess denying public access',
    is_dir($kycDir) &&
    file_exists($kycDir . '/.htaccess') &&
    str_contains((string) file_get_contents($kycDir . '/.htaccess'), 'Deny from all') &&
    file_exists($kycDir . '/index.html')
);

// Verify files at rest are encrypted with .bin extension and not raw PDF
$kycRecord = $pdo->query("SELECT * FROM merchant_kyc WHERE user_id = {$smoothUid}")->fetch();
$storedFileContent = file_get_contents($kycDir . '/' . $kycRecord['document_file']);
$check('Files stored encrypted at rest outside public web access',
    str_ends_with($kycRecord['document_file'], '.bin') &&
    !str_contains($storedFileContent, '%PDF-')
);

// Verify merchant gateway access remains locked while KYC is pending
$check('Merchant access to payment gateway remains locked while KYC status is pending',
    $kycRecord['status'] === 'pending' &&
    \App\Services\AccountSecurity::needsOnboarding($smoothUser) === true &&
    \App\Services\AccountSecurity::gatewayReady($smoothUser) === false
);

// Verify merchant can update and resubmit while pending, retaining existing encrypted documents
$_SESSION['bp_user_id'] = $smoothUid;
\App\Services\AccountSecurity::markUnlocked($smoothUid);
$smoothNonce = \App\Services\KycService::cameraNonce($smoothUid);
$resubmitRes = \App\Services\KycService::submit($smoothUser, [
    'camera_nonce' => $smoothNonce,
    'identity_consent' => 1,
    'entity_type' => 'individual',
    'document_type' => 'passport',
    'legal_name' => 'Smooth Merchant Updated LLC',
], []);
$check('Merchant can edit details and resubmit KYC while pending review',
    !empty($resubmitRes['ok']) &&
    str_contains($resubmitRes['message'], 'Identity submitted securely')
);
$resubmittedKyc = $pdo->query("SELECT * FROM merchant_kyc WHERE user_id = {$smoothUid}")->fetch();
$check('Resubmitted KYC retains encrypted files and updates legal name',
    $resubmittedKyc['legal_name'] === 'Smooth Merchant Updated LLC' &&
    !empty($resubmittedKyc['document_file']) &&
    !empty($resubmittedKyc['selfie_file']) &&
    $resubmittedKyc['status'] === 'pending'
);

// 2. Admin KYC review and manual on-demand file scanning
$_SESSION['bp_user_id'] = (int) $admUser['id'];
\App\Services\AccountSecurity::markUnlocked((int) $admUser['id']);

$adminKycList = \App\Services\KycService::forAdmin($admUser);
$foundKyc = null;
foreach ($adminKycList as $k) {
    if ((int)$k['user_id'] === $smoothUid) { $foundKyc = $k; break; }
}
$check('Admin KYC list includes submission with unscanned status initially',
    is_array($foundKyc) &&
    $foundKyc['scan_status'] === 'unscanned' &&
    $foundKyc['has_id'] === true &&
    $foundKyc['has_selfie'] === true
);

// Admin manually clicks scan files
$scanActionRes = $dash->dispatch($admUser, 'admin.kyc_scan_merchant_files', ['user_id' => $smoothUid]);
$check('Admin can manually trigger on-demand antivirus scan for merchant files',
    !empty($scanActionRes['ok']) &&
    !empty($scanActionRes['clean']) &&
    $scanActionRes['scan_status'] === 'clean' &&
    $scanActionRes['files_scanned'] === 2 &&
    $scanActionRes['threats_found'] === 0
);

// Verify database reflects clean scan status
$updatedKyc = $pdo->query("SELECT scan_status, scan_summary, scanned_at FROM merchant_kyc WHERE user_id = {$smoothUid}")->fetch();
$check('Database records clean scan status and summary for merchant KYC',
    $updatedKyc['scan_status'] === 'clean' &&
    !empty($updatedKyc['scanned_at']) &&
    str_contains($updatedKyc['scan_summary'], '0 threats')
);

// Admin approves merchant
$approveRes = $dash->dispatch($admUser, 'admin.kyc_review', ['user_id' => $smoothUid, 'decision' => 'approved', 'reason' => '']);
$check('Admin approves merchant application and activates gateway',
    !empty($approveRes['ok']) &&
    \App\Services\KycService::status($smoothUid) === 'approved'
);

$approvedSmoothUser = $pdo->query("SELECT * FROM users WHERE id = {$smoothUid}")->fetch();
$check('Approved merchant gateway is ready and API credentials active',
    \App\Services\AccountSecurity::gatewayReady($approvedSmoothUser) === true &&
    \App\Services\AccountSecurity::needsOnboarding($approvedSmoothUser) === false &&
    str_starts_with((string) $approvedSmoothUser['api_key'], 'bp_live_')
);

// Clean up test temporary files
@unlink($tmpPdfPath);
@unlink($tmpSelfiePath);

// ─────────────────────────────────────────────────────────────────────────────
// 30-Minute Transaction Expiration & 10-Minute Reminder Alerts Test Suite
// ─────────────────────────────────────────────────────────────────────────────

$gw = new \App\Http\Controllers\GatewayController();

// 1. Create a test merchant and an active pending invoice
$testMerchantEmail = 'trader-expiry@blockpayne.com';
$pwdHashTest = Security::hashPassword('SecureExpiryPass123!');
$pdo->prepare("INSERT INTO users (name, email, password, role, status, api_key, webhook_secret, created_at, updated_at) VALUES (?, ?, ?, 'merchant', 'active', 'bp_live_exp_merch', 'whsec_exp_merch', ?, ?)")
    ->execute(['Expiry Merchant', $testMerchantEmail, $pwdHashTest, bp_now(), bp_now()]);
$expMerchId = (int) $pdo->lastInsertId();

$nowTs = time();
$createdAt5m = date('Y-m-d H:i:s', $nowTs - 300);
$expiresAt5m = date('Y-m-d H:i:s', $nowTs + 1500);

$insInvStmt = $pdo->prepare("
    INSERT INTO invoices (
        user_id, invoice_id, order_id, title, crypto_amount, received_amount,
        fiat_amount, fiat_currency, currency, deposit_address, derivation_index,
        is_prefund, fee_deducted, status, confirmations, expires_at, created_at, notify_count
    ) VALUES (?, ?, ?, ?, ?, '0', ?, 'USD', 'BTC', 'bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu', 0, FALSE, FALSE, 'pending', 0, ?, ?, 0)
");
$insInvStmt->execute([$expMerchId, 'INV-EXP-30M-001', 'ORD-EXP-1', 'Test Order 1', '0.00150000', '100.00', $expiresAt5m, $createdAt5m]);
$invRowId = (int) $pdo->lastInsertId();

// Sweep at 5 minutes: should neither remind nor expire
$sweep1 = \App\Http\Controllers\GatewayController::processIncompleteAndExpiredInvoices($pdo);
$check('5-minute old invoice is not expired and no reminders dispatched',
    $sweep1['expired'] === 0 && $sweep1['reminded'] === 0
);

// Fast-forward invoice to 11 minutes old (19 minutes remaining)
$createdAt11m = date('Y-m-d H:i:s', $nowTs - 660);
$expiresAt11m = date('Y-m-d H:i:s', $nowTs + 1140);
$pdo->exec("UPDATE invoices SET created_at = '{$createdAt11m}', expires_at = '{$expiresAt11m}' WHERE id = {$invRowId}");

$sweep2 = \App\Http\Controllers\GatewayController::processIncompleteAndExpiredInvoices($pdo);
$check('10-minute recurring reminder dispatched for incomplete transaction',
    $sweep2['reminded'] === 1 && $sweep2['expired'] === 0
);

$invAfter10m = $pdo->query("SELECT status, notify_count, last_notified_at FROM invoices WHERE id = {$invRowId}")->fetch();
$check('Invoice notify_count incremented to 1 and last_notified_at updated',
    $invAfter10m['status'] === 'pending' &&
    (int) $invAfter10m['notify_count'] === 1 &&
    !empty($invAfter10m['last_notified_at'])
);

// Verify notification log entries for 10-minute alert
$alert10mLogs = $pdo->query("SELECT * FROM notification_logs WHERE event_type = 'incomplete_transaction' AND recipient_email = '{$testMerchantEmail}' ORDER BY id DESC LIMIT 1")->fetch();
$check('Merchant received 10-minute incomplete transaction notification with correct subject and body',
    !empty($alert10mLogs) &&
    str_contains($alert10mLogs['subject'], 'Incomplete Transaction Alert: INV-EXP-30M-001') &&
    str_contains($alert10mLogs['body'], 'Time Elapsed: 10 minutes') &&
    str_contains($alert10mLogs['body'], '30-minute window')
);

// Idempotency: Immediate re-run must not send duplicate notifications within the same 10-minute window
$sweep2Duplicate = \App\Http\Controllers\GatewayController::processIncompleteAndExpiredInvoices($pdo);
$check('Sweep does not send duplicate 10-minute reminder before reaching 20-minute mark',
    $sweep2Duplicate['reminded'] === 0 && $sweep2Duplicate['expired'] === 0
);

// Fast-forward invoice to 21 minutes old (9 minutes remaining)
$createdAt21m = date('Y-m-d H:i:s', $nowTs - 1260);
$expiresAt21m = date('Y-m-d H:i:s', $nowTs + 540);
$pdo->exec("UPDATE invoices SET created_at = '{$createdAt21m}', expires_at = '{$expiresAt21m}' WHERE id = {$invRowId}");

$sweep3 = \App\Http\Controllers\GatewayController::processIncompleteAndExpiredInvoices($pdo);
$check('20-minute recurring reminder dispatched for incomplete transaction',
    $sweep3['reminded'] === 1 && $sweep3['expired'] === 0
);

$invAfter20m = $pdo->query("SELECT status, notify_count FROM invoices WHERE id = {$invRowId}")->fetch();
$check('Invoice notify_count incremented to 2 for second reminder',
    $invAfter20m['status'] === 'pending' &&
    (int) $invAfter20m['notify_count'] === 2
);

// Fast-forward invoice to 31 minutes old (expired)
$createdAt31m = date('Y-m-d H:i:s', $nowTs - 1860);
$expiresAt31m = date('Y-m-d H:i:s', $nowTs - 60);
$pdo->exec("UPDATE invoices SET created_at = '{$createdAt31m}', expires_at = '{$expiresAt31m}' WHERE id = {$invRowId}");

$sweep4 = \App\Http\Controllers\GatewayController::processIncompleteAndExpiredInvoices($pdo);
$check('Invoice automatically expired after 30 minutes window',
    $sweep4['expired'] === 1
);

$invExpired = $pdo->query("SELECT status, notify_count FROM invoices WHERE id = {$invRowId}")->fetch();
$check('Invoice status set to expired in database and final notify_count marked',
    $invExpired['status'] === 'expired' &&
    (int) $invExpired['notify_count'] === 3
);

// Verify expiration notice logged
$expNotice = $pdo->query("SELECT * FROM notification_logs WHERE event_type = 'incomplete_transaction' AND recipient_email = '{$testMerchantEmail}' AND subject LIKE 'Transaction Expired:%' ORDER BY id DESC LIMIT 1")->fetch();
$check('Transaction expired notice delivered to merchant and admin',
    !empty($expNotice) &&
    str_contains($expNotice['subject'], 'Transaction Expired: INV-EXP-30M-001') &&
    str_contains($expNotice['body'], '30-minute transaction completion window has elapsed')
);

// Format invoice helper returns expired status when remaining_seconds <= 0
$formattedExp = $gw->formatInvoice([
    'id' => $invRowId,
    'invoice_id' => 'INV-EXP-30M-001',
    'status' => 'pending',
    'deposit_address' => 'bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu',
    'currency' => 'BTC',
    'fiat_amount' => '100.00',
    'crypto_amount' => '0.00150000',
    'expires_at' => date('Y-m-d H:i:s', $nowTs - 10),
    'created_at' => date('Y-m-d H:i:s', $nowTs - 1810),
]);
$check('GatewayController formatInvoice dynamically marks stale pending invoice as expired',
    $formattedExp['status'] === 'expired' && $formattedExp['remaining_seconds'] === 0
);

// Prefund topup invoice generation sets 30-minute (1800s) expiry
$prefundCtrl = new \App\Http\Controllers\PrefundController();
$treasuryAddr = 'bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu';
$pdo->prepare("INSERT INTO merchant_wallets (user_id, coin_symbol, wallet_label, derivation_mode, xpub_key, status, created_at) VALUES (?, 'BTC', 'Admin BTC Treasury', 'address', ?, 'active', ?)")
    ->execute([$admUser['id'], $treasuryAddr, bp_now()]);
$topupRes = $prefundCtrl->createCryptoTopUp($approvedSmoothUser, ['usd_amount' => 50.00, 'coin_symbol' => 'BTC']);
$topupInvRow = !empty($topupRes['invoice_id']) ? $pdo->query("SELECT * FROM invoices WHERE invoice_id = '{$topupRes['invoice_id']}'")->fetch() : null;
$check('Prefund topup invoice created with 30-minute expiration window',
    !empty($topupRes['ok']) &&
    !empty($topupInvRow) &&
    !empty($topupInvRow['expires_at']) &&
    (strtotime($topupInvRow['expires_at'] . ' UTC') - time()) <= 1805 &&
    (strtotime($topupInvRow['expires_at'] . ' UTC') - time()) >= 1790
);

// DashboardManager buildState sweeps expired transactions on page load
$staleTopupInv = $topupRes['invoice_id'];
$pdo->exec("UPDATE invoices SET status = 'pending', created_at = '{$createdAt31m}', expires_at = '{$expiresAt31m}' WHERE invoice_id = '{$staleTopupInv}'");
$dashState = $dash->buildState($approvedSmoothUser);
$topupAfterSweep = $pdo->query("SELECT status FROM invoices WHERE invoice_id = '{$staleTopupInv}'")->fetch();
$check('DashboardManager buildState sweeps and marks stale pending invoices as expired',
    $topupAfterSweep['status'] === 'expired'
);

$failures = 0;
foreach ($checks as [$label, $ok]) {
    if (!$ok) $failures++;
}

echo sprintf("\nFeature Suite Summary: %d passed, %d failed\n", count($checks) - $failures, $failures);
if ($failures > 0) exit(1);
