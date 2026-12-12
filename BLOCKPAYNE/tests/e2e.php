<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Http\Controllers\AuthController;
use App\Http\Controllers\GatewayController;
use App\Http\Controllers\InstallController;
use App\Http\Controllers\PrefundController;
use App\Http\Controllers\SecurityController;
use App\Http\Middleware\BruteForceProtection;
use App\Livewire\DashboardManager;
use App\Services\AccountSecurity;
use App\Services\BlockchainNodeService;
use App\Services\KycService;
use App\Services\LicenseService;
use App\Services\NotificationService;
use App\Support\Database;
use App\Support\PrivateCrypto;
use App\Support\Env;
use App\Support\Icons;
use App\Support\Settings;

$passed = 0;
$failed = 0;

function e2e_assert(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS [e2e] {$name}\n";
    } else {
        $failed++;
        echo "FAIL [e2e] {$name}" . ($detail !== '' ? " :: {$detail}" : '') . "\n";
    }
}

// Configure isolated PGlite database & test HTTP/email transports (no demo code in production).
$lastEmailCode = '';
NotificationService::setImmediateTransport(static function (string $to, string $subject, string $body) use (&$lastEmailCode): bool {
    if (preg_match('/\b([0-9]{6})\b/', $body, $match)) {
        $lastEmailCode = $match[1];
    }
    return true;
});
Env::setRuntime('DB_CONNECTION', 'pglite');
Env::setRuntime('DB_DATABASE', 'memory://');
Env::setRuntime('BP_PREBOUND_PDO', '1');

LicenseService::setTransport(static function (string $key, string $domain): array {
    if ($key === 'BP-PROD-E2E-KEY-2026' && $domain === 'gateway.blockpayne.com') {
        return ['code' => 200, 'body' => '{"status":1,"message":"License is valid."}', 'error' => ''];
    }
    return ['code' => 200, 'body' => '{"status":0,"message":"Invalid license key or domain."}', 'error' => ''];
});

$pdo = new PDO('pgsql:memory://', 'postgres', 'postgres', [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
]);
Database::setConnection($pdo);

@unlink(BP_STORAGE . '/installed');
$_SERVER['HTTP_HOST'] = 'gateway.blockpayne.com';
$_SERVER['REMOTE_ADDR'] = '102.89.33.10';

// 1. Run all 4 stages of the Dynamic Web Installer (Live contract)!
$installer = new InstallController();
$installer->clearInstallState();

// Verify Stage 1 HTML posts directly to /install/index.php (preventing Apache/LiteSpeed DirectorySlash 301 POST loss!)
$stage = 1;
$reqs = $installer->checkRequirements();
$error = null;
$message = null;
$old = [];
ob_start();
require BP_ROOT . '/resources/views/install.php';
$stage1Html = (string) ob_get_clean();
e2e_assert('Installer preflight checks PDO MySQL and image inspection for secure production setup',
    in_array('PDO MySQL Driver', array_column($reqs['checks'], 'label'), true)
    && in_array('Image Inspection (KYC)', array_column($reqs['checks'], 'label'), true)
    && $reqs['all_passed']);
e2e_assert('Installer Stage 1 form posts directly to /install/index.php (no DirectorySlash 301 reload)', str_contains($stage1Html, 'action="/install/index.php"'));

$badLic = $installer->submitStage(1, ['license_key' => 'WRONG-KEY-000000']);
e2e_assert('Installer Stage 1 rejects unauthorized license key', $badLic['ok'] === false && $badLic['stage'] === 1);

$_SERVER['HTTP_HOST'] = 'proxy.blockpayne.com';
$s1 = $installer->submitStage(1, ['license_key' => "  BP-PROD-E2E-KEY-2026\u{200B}  ", 'license_domain' => 'https://www.gateway.blockpayne.com/']);
e2e_assert('Installer Stage 1 verifies key for the editable domain instead of proxy host', $s1['ok'] === true && $s1['stage'] === 2, json_encode($s1));
$setupToken = (string) ($s1['setup_token'] ?? '');
e2e_assert('Installer issues a unique setup proof after license verification', strlen($setupToken) === 64);
$_SERVER['HTTP_HOST'] = 'gateway.blockpayne.com';

// Simulate cPanel proxy / session reset: disk stage survives, but only for the holder of the setup proof.
$_SESSION = [];
e2e_assert('Unrelated visitor cannot view private installer stages', $installer->currentStage() === 1 && $installer->currentStage(str_repeat('0', 64)) === 1);
e2e_assert('Installer preserves Stage 2 across session/cookie resets with its setup proof', $installer->currentStage($setupToken) === 2);
$stage = 2;
ob_start();
require BP_ROOT . '/resources/views/install.php';
$stage2Html = (string) ob_get_clean();
e2e_assert('Stage 2 form carries setup proof across cookie loss', str_contains($stage2Html, 'name="_setup_token" value="' . $setupToken . '"'));

$_SESSION = [];
$unauthorizedStage2 = $installer->submitStage(2, ['db_driver' => 'pglite']);
e2e_assert('Installer blocks Stage 2 POST without session or setup proof', $unauthorizedStage2['ok'] === false && $unauthorizedStage2['stage'] === 1);
Env::setRuntime('BP_PREBOUND_PDO', '0');
$unsupportedDatabase = $installer->submitStage(2, ['_setup_token' => $setupToken, 'db_driver' => 'pglite']);
e2e_assert('Production web installer refuses a test-only database driver', !$unsupportedDatabase['ok'] && $unsupportedDatabase['stage'] === 2);
Env::setRuntime('BP_PREBOUND_PDO', '1');
$s2 = $installer->submitStage(2, [
    '_setup_token' => $setupToken,
    'db_driver'    => 'pglite',
    'db_database'  => '/tmp/bp_e2e_db',
]);
e2e_assert('Installer Stage 2 writes .env & runs migrations + 250 ISO countries', $s2['ok'] === true && $s2['stage'] === 3, json_encode($s2));
$_SERVER['HTTP_HOST'] = "attacker.example.com";
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
$canonicalHook = bp_abs_url('api/webhooks/blockbee?invoice_id=INV-TEST');
e2e_assert('Host and forwarded-protocol headers cannot poison configured payment callbacks',
    $canonicalHook === 'https://gateway.blockpayne.com/api/webhooks/blockbee?invoice_id=INV-TEST');
$_SERVER['HTTP_HOST'] = 'gateway.blockpayne.com';
unset($_SERVER['HTTP_X_FORWARDED_PROTO']);

$countryCount = (int) $pdo->query('SELECT COUNT(*) FROM country_firewall')->fetchColumn();
$ngRule = (string) $pdo->query("SELECT action FROM country_firewall WHERE country_code = 'NG'")->fetchColumn();
e2e_assert('All 250 ISO countries seeded with Nigeria Whitelisted', $countryCount === 250 && $ngRule === 'Whitelisted', "count={$countryCount}, NG={$ngRule}");

$_SESSION = [];
e2e_assert('Installer Stage 3 persists securely across session loss', $installer->currentStage($setupToken) === 3);
$_SESSION = [];
$unauthorizedStage3 = $installer->submitStage(3, []);
e2e_assert('Installer blocks admin creation without session or setup proof', $unauthorizedStage3['ok'] === false && $unauthorizedStage3['stage'] === 1);

$adminSecret = $installer->adminTotpSecret($setupToken);
$_SESSION = []; // TOTP setup must also survive the proxy losing the session cookie
$s3 = $installer->submitStage(3, [
    '_setup_token'        => $setupToken,
    'site_title'          => 'BlockPayne',
    'brand_color'         => '#10b981',
    'gateway_fee_percent' => '1.00',
    'admin_name'          => 'Platform Admin',
    'admin_email'         => 'admin@blockpayne.com',
    'admin_password'      => 'AdminPassword123!',
    'admin_pin'           => '246813',
    'admin_pin_confirm'   => '246813',
    'mfa_method'          => 'totp',
    'security_code'       => AccountSecurity::totp($adminSecret, time()),
    'mail_from_address'   => 'security@blockpayne.com',
    'kyc_enabled'         => '1',
]);
e2e_assert('Installer creates Super Admin with verified TOTP/PIN, KYC policy, and lockfile', $s3['ok'] === true && bp_installed() && Settings::bool('kyc_enabled') && is_file(BP_STORAGE . '/cache/favicon.svg'), json_encode($s3));
$adminFull = $pdo->query("SELECT * FROM users WHERE role = 'admin' LIMIT 1")->fetch();
$adminSecurity = AccountSecurity::record((int) $adminFull['id']);
e2e_assert('Installer encrypts the TOTP seed and hashes admin PIN', is_array($adminSecurity) && $adminSecurity['totp_secret'] !== $adminSecret && password_verify('246813', $adminSecurity['pin_hash']));

// 2. Register a Merchant & Verify Welcome Credit ($2.00)
$auth = new AuthController();
$reg = $auth->register([
    'name'     => 'Lagos Gadget Hub',
    'email'    => 'merchant@gadgethub.ng',
    'password' => 'MerchantPass123!',
]);
e2e_assert('Merchant registration starts security/KYC onboarding without exposing live credentials', $reg['ok'] === true && $reg['redirect'] === bp_url('onboarding') && !isset($reg['user']['api_key']), json_encode($reg));
$merchantId = (int) $reg['user']['id'];

$mStmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
$mStmt->execute([$merchantId]);
$merchant = $mStmt->fetch();
e2e_assert('New merchant cannot use the gateway before security enrollment', !AccountSecurity::gatewayReady($merchant) && empty($merchant['api_key']));

// Verify email possession, enroll with a hashed PIN + email OTP; KYC is still mandatory.
$emailSend = AccountSecurity::sendEmailCode($merchant, 'verify_email');
e2e_assert('Verification email is sent immediately and code is NOT returned by API', $emailSend['ok'] === true && strlen($lastEmailCode) === 6 && !isset($emailSend['code']), json_encode($emailSend));
$wrongEnrollment = AccountSecurity::enroll($merchant, '382749', 'email', $lastEmailCode === '000000' ? '999999' : '000000', '');
e2e_assert('Enrollment rejects an unverified email OTP', !$wrongEnrollment['ok'] && !AccountSecurity::configured($merchant));
$enrolled = AccountSecurity::enroll($merchant, '382749', 'email', $lastEmailCode, '');
e2e_assert('Merchant PIN + email OTP enrollment succeeds and consumes the code', $enrolled['ok'] === true && AccountSecurity::configured($merchant) && AccountSecurity::emailVerified($merchant));
e2e_assert('KYC policy blocks API credentials even after email/PIN setup', !AccountSecurity::gatewayReady($merchant) && empty($merchant['api_key']));

$unverifiedInvoice = (new GatewayController())->createInvoice($merchantId, ['fiat_amount' => 10, 'currency' => 'BTC'], false);
e2e_assert('Invoice creation is blocked until KYC approval', $unverifiedInvoice['ok'] === false && str_contains($unverifiedInvoice['error'], 'identity'));

$balStmt = $pdo->prepare("SELECT balance FROM merchant_balances WHERE user_id = ? AND currency = 'USD'");
$balStmt->execute([$merchantId]);
$initBal = (float) $balStmt->fetchColumn();
e2e_assert('Merchant balance is $0.00 upon registration before admin approval', abs($initBal - 0.00) < 0.0001, "balance={$initBal}");

// KYC must require a current user-bound camera nonce, consent and real uploaded files.
$_SESSION['bp_user_id'] = $merchantId;
AccountSecurity::markUnlocked($merchantId);
$cameraNonce = KycService::cameraNonce($merchantId);
e2e_assert('Camera nonce is stable for the user but rotates on account switch', KycService::cameraNonce($merchantId) === $cameraNonce && KycService::cameraNonce((int) $adminFull['id']) !== $cameraNonce);
$invalidNonce = KycService::submit($merchant, ['camera_nonce' => $cameraNonce, 'identity_consent' => 1], []);
e2e_assert('A nonce issued for a different account cannot submit identity documents', !$invalidNonce['ok'] && str_contains($invalidNonce['error'], 'Camera'));
$cameraNonce = KycService::cameraNonce($merchantId);
$missingConsent = KycService::submit($merchant, ['camera_nonce' => $cameraNonce], []);
$missingFiles = KycService::submit($merchant, [
    'camera_nonce' => $cameraNonce, 'identity_consent' => 1, 'entity_type' => 'individual',
    'document_type' => 'passport', 'legal_name' => 'Lagos Merchant',
], []);
e2e_assert('KYC refuses missing consent or missing camera selfie/ID uploads', !$missingConsent['ok'] && !$missingFiles['ok'] && KycService::status($merchantId) === 'not_submitted');

// Private, encrypted files are stored outside public paths. The fixture is a synthetically
// generated PNG (not a real identity): only the admin makes the human review decision.
$idPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAGAAAABACAIAAABqVuVZAAAAaUlEQVR42u3QMQ0AAAgDsElBAhKRjgNujiZV0Ew1hygQJEiQIEGCBAlCkCBBggQJEiQIQYIECRIkSJAgBAkSJEiQIEGCBCFIkCBBggQJEoQgQYIECRIkSBCCBAkSJEiQIEGCECRIkKB/FhGvgR7pf3SaAAAAAElFTkSuQmCC', true);
$selfiePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAMgAAADICAIAAAAiOjnJAAABeElEQVR42u3SMQ0AAAgEsdeDGpShGRMMDE2q4HKpaTgXCTAWxsJYYCyMhbHAWBgLY4GxMBbGAmNhLIwFxsJYGAuMhbEwFhgLY2EsMBbGwlhgLIyFscBYGAtjgbEwFsYCY2EsjAXGwlgYC4yFsTAWGAtjYSwwFsbCWGAsjIWxwFgYC2OBsTAWxgJjYSyMBcbCWBgLjIWxMBYYC2NhLDAWxsJYYCyMhbHAWBgLY4GxMBbGAmNhLIwFxsJYGAtjqYCxMBbGAmNhLIwFxsJYGAuMhbEwFhgLY2EsMBbGwlhgLIyFscBYGAtjgbEwFsYCY2EsjAXGwlgYC4yFsTAWGAtjYSwwFsbCWGAsjIWxwFgYC2OBsTAWxgJjYSyMBcbCWBgLjIWxMBYYC2NhLDAWxsJYYCyMhbHAWBgLY4GxMBbGAmNhLIwFxsJYGAuMhbEwFhgLY2EsMBbGwlhgLIyFscBYGAtjgbH4ZgGvUytwgw3lswAAAABJRU5ErkJggg==', true);
e2e_assert('ID and selfie image bytes pass strict dimension and MIME validation', KycService::detectDocument($idPng) === 'image/png' && KycService::detectDocument($selfiePng, true) === 'image/png' && KycService::detectDocument($idPng, true) === null);
$storeDoc = new \ReflectionMethod(KycService::class, 'store');
$idName = $storeDoc->invoke(null, $merchantId, 'id', $idPng);
$selfieName = $storeDoc->invoke(null, $merchantId, 'selfie', $selfiePng);
$pdo->prepare('INSERT INTO merchant_kyc (user_id, entity_type, legal_name, document_type, document_file, selfie_file, status, submitted_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$merchantId, 'individual', 'Lagos Merchant', 'passport', $idName, $selfieName, 'pending', bp_now()]);
e2e_assert('KYC files at rest are encrypted and not stored as raw images', !str_contains((string) file_get_contents(BP_STORAGE . '/kyc/' . $idName), $idPng));
$_SESSION['bp_user_id'] = (int) $adminFull['id'];
AccountSecurity::clearUnlock();
e2e_assert('KYC list, files and decisions are hidden from an admin without recent step-up', KycService::forAdmin($adminFull) === [] && KycService::documentForAdmin($adminFull, $merchantId, 'id') === null && !KycService::review($adminFull, $merchantId, 'approved', '')['ok']);
AccountSecurity::markUnlocked((int) $adminFull['id']);
$idDownload = KycService::documentForAdmin($adminFull, $merchantId, 'id');
$selfieDownload = KycService::documentForAdmin($adminFull, $merchantId, 'selfie');
e2e_assert('Unlocked admin can decrypt genuine ID/selfie bytes only for their submission', $idDownload['bytes'] === $idPng && $selfieDownload['bytes'] === $selfiePng && count(KycService::forAdmin($adminFull)) === 1);
$blobPath = BP_STORAGE . '/kyc/' . $selfieName;
$originalBlob = (string) file_get_contents($blobPath);
file_put_contents($blobPath, 'tampered');
$corruptDecision = KycService::review($adminFull, $merchantId, 'approved', '');
e2e_assert('Admin cannot approve a corrupted or missing identity file', !$corruptDecision['ok'] && KycService::status($merchantId) === 'pending');
file_put_contents($blobPath, $originalBlob);
$approval = KycService::review($adminFull, $merchantId, 'approved', '');
e2e_assert('Unlocked admin approves valid KYC and enables merchant gateway access', $approval['ok'] === true && KycService::status($merchantId) === 'approved', json_encode($approval));
$balStmt->execute([$merchantId]);
$approvedBal = (float) $balStmt->fetchColumn();
e2e_assert('Merchant receives $2.00 starter prefund credit after admin approval', abs($approvedBal - 2.00) < 0.0001, "balance={$approvedBal}");
$_SESSION['bp_user_id'] = $merchantId;
AccountSecurity::markUnlocked($merchantId);
$mStmt->execute([$merchantId]);
$merchant = $mStmt->fetch();
e2e_assert('Live API credentials are issued only after security + KYC approval', AccountSecurity::gatewayReady($merchant) && str_starts_with((string) $merchant['api_key'], 'bp_live_'));
$auth->logout();
$loginResult = $auth->login(['email' => 'merchant@gadgethub.ng', 'password' => 'MerchantPass123!']);
e2e_assert('Password alone creates a pending sign-in, not an authenticated session', $loginResult['ok'] && $loginResult['redirect'] === bp_url('login/verify') && empty($_SESSION['bp_user_id']) && !empty($_SESSION['bp_pending_user_id']));
$invalidLogin = $auth->verifyLogin('382749', $lastEmailCode === '000000' ? '999999' : '000000');
e2e_assert('Sign-in rejects an incorrect one-time email code', !$invalidLogin['ok'] && empty($_SESSION['bp_user_id']));
$verifiedLogin = $auth->verifyLogin('382749', $lastEmailCode);
e2e_assert('PIN + email OTP complete sign-in and create a time-limited unlock', $verifiedLogin['ok'] && (int) ($_SESSION['bp_user_id'] ?? 0) === $merchantId && AccountSecurity::isUnlocked($merchant));
$spa = new DashboardManager();
AccountSecurity::clearUnlock();
$denied = $spa->dispatch($merchant, 'profile.credentials', []);
e2e_assert('Sensitive dashboard actions fail closed without recent PIN + OTP step-up', !$denied['ok'] && !empty($denied['security_required']) && !isset($denied['api_key']));
$sendStepup = AccountSecurity::sendEmailCode($merchant, 'stepup');
$badPin = AccountSecurity::verifyFactor($merchant, '000000', $lastEmailCode, 'stepup');
e2e_assert('A correct OTP with a wrong PIN cannot unlock account actions', $sendStepup['ok'] && !$badPin['ok']);
$stepup = AccountSecurity::verifyFactor($merchant, '382749', $lastEmailCode, 'stepup');
e2e_assert('Fresh email OTP + PIN unlocks dashboard actions', $stepup['ok'], json_encode($stepup));
$replayedStepup = AccountSecurity::verifyFactor($merchant, '382749', $lastEmailCode, 'stepup');
e2e_assert('Email OTP is single-use across all verified actions', !$replayedStepup['ok']);
AccountSecurity::markUnlocked($merchantId);
$revealed = $spa->dispatch($merchant, 'profile.credentials', []);
e2e_assert('API credentials are returned only to freshly verified merchant', $revealed['ok'] && $revealed['api_key'] === $merchant['api_key'] && !isset($revealed['state']['user']['api_key']));

// 3. Connect Non-Custodial BTC zPub Wallet & Create Deterministic Invoices (with redirect_url)
$gw = new GatewayController();
$zpub = 'zpub6rFR7y4Q2AijBEqTUquhVz398htDFrtymD9xYYfG1m4wAcvPhXNfE3EfH1r1ADqtfSdVCToUG868RvUUkgDKf31mGDtKsAYz2oz2AGutZYs';
$wRes = $gw->addWallet($merchant, [
    'coin_symbol'  => 'BTC',
    'wallet_label' => 'Ledger Nano BTC',
    'xpub_key'     => $zpub,
]);
e2e_assert('Connecting BTC zPub wallet derives canonical index 0 address', $wRes['ok'] === true && $wRes['sample_address'] === 'bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu');
$internalCallback = $gw->createInvoice($merchantId, [
    'fiat_amount' => 10, 'currency' => 'BTC', 'callback_url' => 'https://127.0.0.1/admin',
], false);
e2e_assert('An invoice cannot submit a webhook to an internal HTTPS address', !$internalCallback['ok']);

$inv1 = $gw->createInvoice($merchantId, [
    'fiat_amount'   => 100.00,
    'fiat_currency' => 'USD',
    'currency'      => 'BTC',
    'order_id'      => 'ORD-1',
    'redirect_url'  => 'https://gadgethub.ng/orders/ORD-1/complete',
], false);
$inv2 = $gw->createInvoice($merchantId, ['fiat_amount' => 50.00, 'fiat_currency' => 'USD', 'currency' => 'BTC', 'order_id' => 'ORD-2'], false);

e2e_assert(
    'Consecutive invoices derive unique deterministic addresses (index 0 and index 1) & store redirect_url',
    $inv1['ok'] && $inv2['ok']
    && $inv1['deposit_address'] === 'bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu'
    && $inv2['deposit_address'] === 'bc1qnjg0jd8228aq7egyzacy8cys3knf9xvrerkf9g'
    && $inv1['redirect_url'] === 'https://gadgethub.ng/orders/ORD-1/complete'
);

$listed = $gw->listMerchantInvoices($merchantId, ['order_id' => 'ORD-1']);
e2e_assert(
    'REST listMerchantInvoices filters by order_id and includes live explorer_url',
    count($listed) === 1 && str_contains($listed[0]['explorer_url'], 'mempool.space'),
    json_encode($listed)
);

// 4. Confirm Invoice #1 ($100) & Verify Atomic 1% ($1.00) Prefund Fee Deduction + Idempotency!
$gw->markInvoiceConfirmed($inv1['invoice_id'], $inv1['crypto_amount'], 2, '7a91e3f4b2c8d90123456789abcdef0123456789abcdef0123456789abcdef01');
$gw->markInvoiceConfirmed($inv1['invoice_id'], $inv1['crypto_amount'], 3, '7a91e3f4b2c8d90123456789abcdef0123456789abcdef0123456789abcdef01'); // Replay test!

$balStmt->execute([$merchantId]);
$afterFeeBal = (float) $balStmt->fetchColumn();
e2e_assert('Confirming $100 invoice deducts 1% ($1.00) fee exactly once ($2.00 -> $1.00)', abs($afterFeeBal - 1.00) < 0.0001, "balance={$afterFeeBal}");
$reusedCheckoutTx = $gw->markInvoiceConfirmed($inv2['invoice_id'], $inv2['crypto_amount'], 3,
    '7a91e3f4b2c8d90123456789abcdef0123456789abcdef0123456789abcdef01');
$claimCount = (int) $pdo->query('SELECT COUNT(*) FROM chain_tx_claims')->fetchColumn();
e2e_assert('On-chain TX is reserved in the ledger and cannot settle a second checkout',
    !$reusedCheckoutTx && $claimCount === 1 && $gw->getAndPollInvoice($inv2['invoice_id'], false)['status'] === 'pending');

// 5. Live Production Payhub Guard + Signed X-Payhub-Signature Webhook!
$pf = new PrefundController();
Settings::set('payhub_secret_key', '');
$phUnconfig = $pf->initializePayhub($merchant, ['usd_amount' => 25.00]);
e2e_assert('Payhub rejects unconfigured secret key cleanly (zero simulation mode)', $phUnconfig['ok'] === false);

// Insert a real pending Payhub reference & verify signed X-Payhub-Signature webhook idempotency
$liveRef = 'PH_BP_LIVE99001122';
$pdo->prepare(
    'INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, gateway_amount_minor, gateway_currency, description, status, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([$merchantId, 'prefund_deposit', '25.00000000', 'USD', $liveRef, 'payhub', 4000000, 'NGN', 'Payhub Live Top-Up ($25.00)', 'pending', bp_now()]);

Settings::set('payhub_secret_key', 'sk_live_payhub_e2e_secret');
$webhookJson = json_encode([
    'event' => 'charge.success',
    'data'  => [
        'reference' => $liveRef,
        'amount'    => 4000000,
        'status'    => 'success',
        'currency'  => 'NGN',
    ],
]);
$signedUnderpay = str_replace('4000000', '400', (string) $webhookJson);
$underpaySig = hash_hmac('sha256', $signedUnderpay, 'sk_live_payhub_e2e_secret');
$underpay = $pf->handlePayhubWebhook($signedUnderpay, $underpaySig);
$wrongCurrency = str_replace('"NGN"', '"USD"', (string) $webhookJson);
$currencySig = hash_hmac('sha256', $wrongCurrency, 'sk_live_payhub_e2e_secret');
$wrongCurRes = $pf->handlePayhubWebhook($wrongCurrency, $currencySig);
$balStmt->execute([$merchantId]);
e2e_assert('Even signed Payhub events cannot credit an underpayment or wrong currency',
    !$underpay['ok'] && !$wrongCurRes['ok'] && abs((float) $balStmt->fetchColumn() - 1.00) < 0.0001);
$sig = hash_hmac('sha256', (string) $webhookJson, 'sk_live_payhub_e2e_secret');
$whRes1 = $pf->handlePayhubWebhook((string) $webhookJson, $sig);
$whRes2 = $pf->handlePayhubWebhook((string) $webhookJson, $sig);

$balStmt->execute([$merchantId]);
$afterPayhubBal = (float) $balStmt->fetchColumn();
e2e_assert('Signed Payhub webhook credits $25.00 idempotently ($1.00 -> $26.00)', $whRes1['ok'] && $whRes2['ok'] && abs($afterPayhubBal - 26.00) < 0.0001, "balance={$afterPayhubBal}");
$legacyRef = 'PH_BP_UNQUOTED_OLD';
$pdo->prepare("INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, status) VALUES (?, 'prefund_deposit', 2500, 'USD', ?, 'payhub', 'pending')")
    ->execute([$merchantId, $legacyRef]);
$legacyJson = json_encode(['event' => 'charge.success', 'data' => [
    'reference' => $legacyRef, 'amount' => 4000000, 'currency' => 'NGN', 'status' => 'success',
]]);
$legacyResult = $pf->handlePayhubWebhook($legacyJson, hash_hmac('sha256', $legacyJson, 'sk_live_payhub_e2e_secret'));
$balStmt->execute([$merchantId]);
e2e_assert('Legacy Payhub reference without its original NGN quote fails closed',
    !$legacyResult['ok'] && abs((float) $balStmt->fetchColumn() - 26.00) < 0.0001);

// 6. Shared direct treasury addresses require admin-reviewed reconciliation; a public
// callback with an invented amount/TXID must NEVER mint prefund credit.
Settings::set('admin_usdt_trc20_address', 'not-a-tron-address');
$badTreasury = $pf->createCryptoTopUp($merchant, ['usd_amount' => 10.00, 'coin_symbol' => 'USDT-TRC20']);
e2e_assert('An invalid treasury address cannot be presented as a payable crypto top-up', !$badTreasury['ok']);
Settings::set('admin_usdt_trc20_address', 'TCMgrALZwWyW5FM3DkeqnxSoc2kDCSZiW3');
$cryptoTop = $pf->createCryptoTopUp($merchant, ['usd_amount' => 10.00, 'coin_symbol' => 'USDT-TRC20']);
e2e_assert('Direct crypto top-up creates a manual-review invoice, never an auto-credit promise', $cryptoTop['ok'] && $cryptoTop['manual_review'] && str_starts_with($cryptoTop['invoice_id'], 'TOPUP-'));
$forgedCallback = $gw->handleBlockBeeCallback([
    'invoice_id' => $cryptoTop['invoice_id'], 'value_coin' => '10.00', 'pending' => 0,
    'confirmations' => 19, 'txid_in' => str_repeat('a', 64),
]);
$topupInvoice = $gw->getAndPollInvoice($cryptoTop['invoice_id'], true);
$balStmt->execute([$merchantId]);
e2e_assert('Forged callback and public invoice polling cannot credit a shared treasury address',
    !$forgedCallback['ok'] && $topupInvoice['manual_review'] && $topupInvoice['status'] === 'pending'
    && abs((float) $balStmt->fetchColumn() - 26.00) < 0.0001);
$manualTx = str_repeat('b', 64);
$adminDenied = $pf->confirmManualCryptoTopUp($adminFull, [
    'invoice_id' => $cryptoTop['invoice_id'], 'tx_hash' => $manualTx, 'confirmed_review' => 1,
]);
e2e_assert('Admin cannot confirm a direct crypto deposit without fresh PIN + OTP', !$adminDenied['ok']);
$_SESSION['bp_user_id'] = (int) $adminFull['id'];
AccountSecurity::markUnlocked((int) $adminFull['id']);
$manualConfirmed = $pf->confirmManualCryptoTopUp($adminFull, [
    'invoice_id' => $cryptoTop['invoice_id'], 'tx_hash' => $manualTx, 'confirmed_review' => 1,
]);
$balStmt->execute([$merchantId]);
$afterCryptoTopBal = (float) $balStmt->fetchColumn();
e2e_assert('Admin-attested manual reconciliation credits direct top-up once ($26.00 -> $36.00)',
    $manualConfirmed['ok'] && abs($afterCryptoTopBal - 36.00) < 0.0001, "balance={$afterCryptoTopBal}");
$secondTop = $pf->createCryptoTopUp($merchant, ['usd_amount' => 10.00, 'coin_symbol' => 'USDT-TRC20']);
$duplicateTx = $pf->confirmManualCryptoTopUp($adminFull, [
    'invoice_id' => $secondTop['invoice_id'], 'tx_hash' => $manualTx, 'confirmed_review' => 1,
]);
$balStmt->execute([$merchantId]);
e2e_assert('One shared-address transaction hash cannot credit two top-ups',
    $secondTop['ok'] && !$duplicateTx['ok'] && abs((float) $balStmt->fetchColumn() - 36.00) < 0.0001);
$topupClaim = $pdo->prepare('SELECT reviewed_by FROM chain_tx_claims WHERE tx_hash = ?');
$topupClaim->execute([$manualTx]);
e2e_assert('Manual deposit stores an auditable admin reviewer in the unique TX claim',
    (int) $topupClaim->fetchColumn() === (int) $adminFull['id']);

// 7. cPHulk Security Engine: Account Lockout, Admin Privilege Exception & 5-Session Smart King Whitelisting!
$attackerIp = '198.51.100.77';
for ($i = 0; $i < 5; $i++) {
    BruteForceProtection::recordFailedLogin('merchant@gadgethub.ng', $attackerIp, 'RU');
}
$mStmt->execute([$merchantId]);
$lockedMerchant = $mStmt->fetch();
e2e_assert('Merchant account auto-locks after 5 failed login attempts', ($lockedMerchant['status'] ?? '') === 'locked');

for ($i = 0; $i < 5; $i++) {
    BruteForceProtection::recordFailedLogin('admin@blockpayne.com', $attackerIp, 'RU');
}
$admRow = $pdo->query("SELECT status FROM users WHERE email = 'admin@blockpayne.com'")->fetch();
$ipRuleRow = $pdo->prepare('SELECT rule_type FROM ip_firewall WHERE ip_address = ?');
$ipRuleRow->execute([$attackerIp]);
$attackerRule = (string) $ipRuleRow->fetchColumn();

e2e_assert('Privilege Exception keeps default admin account active while blocking attacker IP at 10 failures', ($admRow['status'] ?? '') === 'active' && $attackerRule === 'block', "admin={$admRow['status']}, ip={$attackerRule}");

// Unlock merchant via Admin SecurityController & test 5-clean-session Smart King Whitelisting
$adminFull = $pdo->query("SELECT * FROM users WHERE role = 'admin' LIMIT 1")->fetch();
$secCtrl = new SecurityController();
$secCtrl->setMerchantStatus($adminFull, ['user_id' => $merchantId, 'status' => 'active']);
$secCtrl->updateCountryRule($adminFull, ['country_code' => 'KP', 'action' => 'Blacklisted']);

$mStmt->execute([$merchantId]);
$unlockedMerchant = $mStmt->fetch();
$cleanIp = '197.210.55.12';
$lastWlState = ['is_whitelisted' => false, 'clean_sessions' => 0];
unset($_SESSION['_bp_had_fail']);
for ($s = 1; $s <= 5; $s++) {
    $lastWlState = BruteForceProtection::recordSuccessfulLogin($unlockedMerchant, $cleanIp, 'NG', 'distinct-sess-' . $s);
}
e2e_assert(
    '5 clean logins from distinct sessions automatically grant King Crown green whitelist',
    $lastWlState['is_whitelisted'] === true && $lastWlState['clean_sessions'] === 5,
    json_encode($lastWlState)
);

// 8. SPA DashboardManager State, Menu Icons & Multi-Language API Docs Rendering
Settings::set('eth_rpc_url', 'https://rpc.example.test/v2/PRIVATE-ENDPOINT-TOKEN-123');
$spa = new DashboardManager();
$adminState = $spa->buildState($adminFull, true);
e2e_assert(
    'SPA DashboardManager builds full reactive state with 250 countries & King security logs (zero demo flags)',
    !array_key_exists('demo_enabled', $adminState)
    && isset($adminState['admin']['countries'])
    && count($adminState['admin']['countries']) === 250
    && count($adminState['admin']['security_logs']) > 0
);
$user = $adminFull;
$initialState = $adminState;
ob_start();
require BP_ROOT . '/resources/views/dashboard.php';
$dashboardHtml = (string) ob_get_clean();
e2e_assert('Dashboard JSON/HTML hides live API keys and provider secrets until verified',
    !str_contains($dashboardHtml, (string) $adminFull['api_key'])
    && !str_contains($dashboardHtml, (string) $adminFull['webhook_secret'])
    && !str_contains($dashboardHtml, 'sk_live_payhub_e2e_secret')
    && !str_contains($dashboardHtml, 'PRIVATE-ENDPOINT-TOKEN-123')
    && !str_contains(json_encode($adminState), 'PRIVATE-ENDPOINT-TOKEN-123')
    && str_contains($dashboardHtml, 'bp-btn-reveal-api')
    && str_contains($dashboardHtml, 'bp-admin-kyc-tbody'));
$settingsNoOverwrite = (new SecurityController())->savePlatformSettings($adminFull, [
    'site_title' => 'BlockPayne', 'eth_rpc_url' => '', 'payhub_secret_key' => '',
]);
e2e_assert('Saving unrelated settings does not erase masked provider secrets or RPC endpoints',
    $settingsNoOverwrite['ok'] && Settings::get('eth_rpc_url') === 'https://rpc.example.test/v2/PRIVATE-ENDPOINT-TOKEN-123'
    && Settings::get('payhub_secret_key') === 'sk_live_payhub_e2e_secret');

$menuSvg = Icons::svg('wallet', 18);
e2e_assert('Menu Icons helper renders crisp stroke-based inline SVG icons', str_contains($menuSvg, '<svg class="bp-icon"') && str_contains($menuSvg, 'viewBox="0 0 24 24"'));

ob_start();
require BP_ROOT . '/resources/views/api-docs.php';
$docsHtml = (string) ob_get_clean();
e2e_assert(
    'API Documentation page renders 7 languages plus cURL, PHP examples, 10 integration kits & HMAC webhooks',
    str_contains($docsHtml, 'Merchant API &amp; Checkout Integrations')
    && str_contains($docsHtml, 'data-lang="php"')
    && str_contains($docsHtml, 'data-lang="node"')
    && str_contains($docsHtml, 'data-lang="python"')
    && str_contains($docsHtml, 'data-lang="curl"')
    && str_contains($docsHtml, 'data-lang="go"')
    && str_contains($docsHtml, 'data-lang="csharp"')
    && str_contains($docsHtml, 'data-lang="ruby"')
    && str_contains($docsHtml, 'data-lang="java"')
    && str_contains($docsHtml, 'data-lang="fw-laravel"')
    && str_contains($docsHtml, 'WHMCS')
    && str_contains($docsHtml, 'WooCommerce')
    && str_contains($docsHtml, 'FOSSBilling')
    && str_contains($docsHtml, 'PrestaShop')
    && str_contains($docsHtml, 'Joomla')
    && str_contains($docsHtml, 'Shopify')
    && str_contains($docsHtml, 'Wix')
    && str_contains($docsHtml, 'Invoice Ninja v5')
    && str_contains($docsHtml, 'Telegram Shop Bot')
    && str_contains($docsHtml, 'X-BlockPayne-Signature')
);

// 9. AUTO Coin Invoice + Metadata + Live Buyer Coin Switching (BTC -> LTC)
$gw->addWallet($unlockedMerchant, [
    'coin_symbol'  => 'LTC',
    'wallet_label' => 'Litecoin SegWit',
    'xpub_key'     => $zpub,
]);
$autoInv = $gw->createInvoice($merchantId, [
    'amount'        => 35.00,
    'fiat_currency' => 'USD',
    'currency'      => 'AUTO',
    'order_id'      => 'WHMCS-9001',
    'metadata'      => ['telegram_chat_id' => 778899, 'platform' => 'whmcs'],
], false);
e2e_assert(
    'AUTO currency invoice selects active wallet & persists JSON metadata',
    $autoInv['ok'] === true
    && $autoInv['currency'] === 'BTC'
    && ($autoInv['metadata']['telegram_chat_id'] ?? 0) === 778899
);

$switched = $gw->switchInvoiceCoin($autoInv['invoice_id'], 'LTC', false);
e2e_assert(
    'Buyer switchInvoiceCoin switches pending invoice from BTC to LTC Bech32 & regenerates QR SVG',
    $switched['ok'] === true
    && $switched['invoice']['currency'] === 'LTC'
    && $switched['invoice']['deposit_address'] === 'ltc1qcr8te4kr609gcawutmrza0j4xv80jy8z4nqduv'
    && str_contains($switched['invoice']['qr_svg'], '<svg')
);

// A static merchant receiving address must NOT auto-confirm from an aggregate balance.
$directBch = (new \App\Services\BitcoinHDWalletService())->deriveAddress($zpub, 4, 'BCH');
$directWallet = $gw->addWallet($unlockedMerchant, [
    'coin_symbol' => 'BCH', 'wallet_label' => 'Static BCH', 'xpub_key' => $directBch,
]);
$directInvoice = $gw->createInvoice($merchantId, [
    'fiat_amount' => 18, 'currency' => 'BCH', 'order_id' => 'MANUAL-18',
], false);
$manualWithoutAdmin = $gw->markInvoiceConfirmed($directInvoice['invoice_id'],
    $directInvoice['crypto_amount'], 1, str_repeat('c', 64));
e2e_assert('Static merchant checkout requires review, even with a purported on-chain TX hash',
    $directWallet['ok'] && $directInvoice['ok'] && $directInvoice['manual_review']
    && !$manualWithoutAdmin && $gw->getAndPollInvoice($directInvoice['invoice_id'], true)['status'] === 'pending');
$_SESSION['bp_user_id'] = (int) $adminFull['id'];
AccountSecurity::markUnlocked((int) $adminFull['id']);
$adminManualState = (new DashboardManager())->buildState($adminFull, false);
$listedManual = array_filter($adminManualState['admin']['manual_payments'] ?? [],
    static fn(array $row): bool => $row['invoice_id'] === $directInvoice['invoice_id']);
e2e_assert('Unlocked admin sees merchant checkout and top-up review rows',
    count($listedManual) === 1 && count($adminManualState['admin']['manual_payments']) >= 2);
AccountSecurity::clearUnlock();
$lockedManualState = (new DashboardManager())->buildState($adminFull, false);
e2e_assert('Manual payment details are absent from locked admin dashboard state',
    ($lockedManualState['admin']['manual_payments'] ?? null) === []);
AccountSecurity::markUnlocked((int) $adminFull['id']);
$merchantManual = $pf->confirmManualInvoice($adminFull, [
    'invoice_id' => $directInvoice['invoice_id'], 'tx_hash' => str_repeat('c', 64), 'confirmed_review' => 1,
]);
$merchantConfirmed = $gw->getAndPollInvoice($directInvoice['invoice_id'], false);
e2e_assert('Admin-attested merchant checkout confirms once with reviewer and avoids aggregate polling',
    $merchantManual['ok'] && $merchantConfirmed['status'] === 'confirmed'
    && (int) $pdo->query("SELECT COUNT(*) FROM chain_tx_claims WHERE reviewed_by = " . (int) $adminFull['id'])->fetchColumn() === 2);

// 10. All 10 Official Integration .zip Kits Build Valid PKZIP Archives
$kitService = new \App\Services\IntegrationKitService();
$slugs = ['whmcs', 'woocommerce', 'fossbilling', 'prestashop', 'joomla', 'shopify', 'wix', 'invoiceninja', 'telegram-bot', 'php-sdk'];
$allZipsValid = true;
foreach ($slugs as $slug) {
    $pkg = $kitService->buildZip($slug);
    if ($pkg === null || !str_starts_with($pkg['binary'], "PK\x03\x04") || !str_contains($pkg['binary'], "PK\x05\x06")) {
        $allZipsValid = false;
        break;
    }
}
e2e_assert('All 10 downloadable integration .zip packages build valid PKZIP archives', $allZipsValid);

// 11. Public pricing and developer guidance use live settings without leaking API secrets.
ob_start();
require BP_ROOT . '/resources/views/pricing.php';
$defaultPricing = (string) ob_get_clean();
e2e_assert('Public pricing shows the installed 1% fee, $1 per $100 example and $2 signup fee credit',
    str_contains($defaultPricing, 'class="bp-pricing-value">1.00<span>%</span>')
    && str_contains($defaultPricing, '<strong>$1.00 USD</strong>')
    && str_contains($defaultPricing, '<strong>$2.00 USD</strong>'));

Settings::set('gateway_fee_percent', '2.50');
Settings::set('welcome_credit_usd', '3.25');
ob_start();
require BP_ROOT . '/resources/views/pricing.php';
$updatedPricing = (string) ob_get_clean();
e2e_assert('Pricing reads changed operator fee and welcome-credit settings, not stale hard-coded copy',
    str_contains($updatedPricing, 'class="bp-pricing-value">2.50<span>%</span>')
    && str_contains($updatedPricing, '<strong>$2.50 USD</strong>')
    && str_contains($updatedPricing, '<strong>$3.25 USD</strong>')
    && str_contains($updatedPricing, 'pricing.css'));
e2e_assert('Pricing distinguishes supported networks, third-party charges and watch-only scope',
    str_contains($updatedPricing, 'USDT-TRC20') && str_contains($updatedPricing, 'USDT-ERC20')
    && str_contains($updatedPricing, 'provider charges are separate')
    && str_contains($updatedPricing, 'no Buy, Swap or payout API'));

Settings::set('gateway_fee_percent', '0.00');
Settings::set('welcome_credit_usd', '0.00');
ob_start();
require BP_ROOT . '/resources/views/pricing.php';
$zeroPricing = (string) ob_get_clean();
e2e_assert('Disabled fee and signup credit are reflected accurately in public pricing',
    str_contains($zeroPricing, 'class="bp-pricing-value">0.00<span>%</span>')
    && str_contains($zeroPricing, 'No welcome fee credit is currently configured.')
    && !str_contains($zeroPricing, 'receive <strong>$2.00 USD</strong>'));

ob_start();
require BP_ROOT . '/resources/views/api-docs.php';
$docsHtml = (string) ob_get_clean();
e2e_assert('API docs explain manual review, gap limits, lifecycle and missed-webhook reconciliation',
    str_contains($docsHtml, 'id="wallet-setup"')
    && str_contains($docsHtml, 'id="invoice-lifecycle"')
    && str_contains($docsHtml, 'BIP44 gap-limit guidance')
    && str_contains($docsHtml, 'Delivery is best-effort.')
    && str_contains($docsHtml, '/pricing'));
e2e_assert('Public pricing and API docs never embed live merchant credentials',
    !str_contains($docsHtml, (string) $merchant['api_key'])
    && !str_contains($docsHtml, (string) $merchant['webhook_secret'])
    && !str_contains($updatedPricing, (string) $merchant['api_key'])
    && !str_contains($updatedPricing, (string) $merchant['webhook_secret']));
ob_start();
require BP_ROOT . '/resources/views/landing.php';
$landingHtml = (string) ob_get_clean();
e2e_assert('Landing, dashboard and API docs link to pricing and the landing labels fallback rates',
    str_contains($landingHtml, 'href="/pricing"')
    && str_contains($docsHtml, 'href="/pricing"')
    && str_contains($dashboardHtml, 'href="/pricing"')
    && (str_contains($landingHtml, 'Live checkout locks real-time multi-oracle rates') || str_contains($landingHtml, 'Indicative USD rates may be cached or offline fallbacks.')));

// 12. Inline Checkout SDK, API Documentation & Merchant View
$inlineJsContent = (string) file_get_contents(BP_ROOT . '/public/assets/inline.js');
e2e_assert('Inline checkout client SDK exists and exposes universal BlockPayne API',
    str_contains($inlineJsContent, 'BlockPayne = {')
    && str_contains($inlineJsContent, 'setup: function')
    && str_contains($inlineJsContent, 'open: function')
    && str_contains($inlineJsContent, 'checkout: function')
    && str_contains($inlineJsContent, 'close: function')
    && str_contains($inlineJsContent, 'initDataAttributes: function')
    && str_contains($inlineJsContent, 'bp-inline-backdrop')
    && str_contains($inlineJsContent, 'blockpayne:ready')
    && str_contains($inlineJsContent, 'data-blockpayne-checkout')
);

e2e_assert('Invoice creation returns inline_checkout_url and inline_script_url',
    !empty($autoInv['inline_checkout_url'])
    && str_ends_with($autoInv['inline_checkout_url'], '?inline=1')
    && !empty($autoInv['inline_script_url'])
    && str_ends_with($autoInv['inline_script_url'], '/inline.js')
);

// Verify checkout view in inline mode (?inline=1)
$_GET['inline'] = '1';
$invoice = $autoInv;
$merchantCoins = ['BTC', 'LTC'];
ob_start();
require BP_ROOT . '/resources/views/checkout.php';
$inlineCheckoutHtml = (string) ob_get_clean();
unset($_GET['inline']);
e2e_assert('Checkout page in inline mode renders compact header and close button without topbar',
    str_contains($inlineCheckoutHtml, 'bp-inline-header')
    && str_contains($inlineCheckoutHtml, 'bp-inline-close-btn-standalone')
    && str_contains($inlineCheckoutHtml, 'bp-card-inline')
    && str_contains($inlineCheckoutHtml, '"is_inline":true')
    && !str_contains($inlineCheckoutHtml, '<header class="bp-topbar">')
);

e2e_assert('API docs comprehensively documents Inline Checkout SDK, patterns, postMessage and demo',
    str_contains($docsHtml, 'id="inline-checkout"')
    && str_contains($docsHtml, 'href="#inline-checkout"')
    && str_contains($docsHtml, 'bp-demo-inline-btn')
    && str_contains($docsHtml, 'BlockPayne.setup')
    && str_contains($docsHtml, 'BlockPayne.open')
    && str_contains($docsHtml, 'data-blockpayne-checkout')
    && str_contains($docsHtml, 'blockpayne:ready')
    && str_contains($docsHtml, 'blockpayne:detected')
    && str_contains($docsHtml, 'blockpayne:confirmed')
    && str_contains($docsHtml, 'useBlockPayne.jsx')
    && str_contains($docsHtml, 'CryptoCheckout.vue')
    && str_contains($docsHtml, '/inline.js')
    && str_contains($docsHtml, '/api/v1/inline-checkout')
);

e2e_assert('API docs comprehensively documents Custody Payouts, PayHub webhooks, Endpoints table, and Error Handling',
    str_contains($docsHtml, 'id="payouts"')
    && str_contains($docsHtml, 'href="#payouts"')
    && str_contains($docsHtml, '/api/v1/payouts')
    && str_contains($docsHtml, 'X-Payhub-Signature')
    && str_contains($docsHtml, '/api/webhooks/payhub')
    && str_contains($docsHtml, '/api/lookup')
    && str_contains($docsHtml, '/api/invoice-status')
    && str_contains($docsHtml, '/api/switch-coin')
    && str_contains($docsHtml, '/docs/how-to-get-xpub-zpub')
    && str_contains($docsHtml, 'id="error-handling"')
    && str_contains($docsHtml, 'href="#error-handling"')
    && str_contains($docsHtml, 'HTTP Status Codes')
);

Settings::set('gateway_fee_percent', '1.00');
Settings::set('welcome_credit_usd', '2.00');

echo sprintf("\nE2E Summary: %d passed, %d failed\n", $passed, $failed);
if ($failed > 0) {
    exit(1);
}
