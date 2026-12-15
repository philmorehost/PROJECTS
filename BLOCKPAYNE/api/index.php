<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Http\Controllers\AuthController;
use App\Http\Controllers\GatewayController;
use App\Http\Controllers\PrefundController;
use App\Http\Middleware\BruteForceProtection;
use App\Http\Middleware\CheckInstalled;
use App\Livewire\DashboardManager;
use App\Services\AccountSecurity;
use App\Services\BlockchainNodeService;
use App\Services\KycService;
use App\Services\Providers\MerchantOutbox;
use App\Services\Providers\NowPaymentsClient;
use App\Services\Providers\ProviderAccounts;
use App\Services\Providers\ProviderPayments;
use App\Support\Database;
use App\Support\Security;
use App\Support\Settings;

CheckInstalled::handle(false);
Security::startSession();
Security::sendHeaders();
BruteForceProtection::enforce();
try {
    Database::ensureSecuritySchema();
} catch (\Throwable) {
    bp_json(['ok' => false, 'error' => 'Security database upgrade failed. Contact the administrator.'], 503);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uriPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/api', PHP_URL_PATH);

// Cross-Origin Resource Sharing (CORS) for merchant websites & inline checkout
if (!headers_sent()) {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, X-API-Key, Content-Type, X-Requested-With, Accept, Origin');
}
if ($method === 'OPTIONS') {
    if (!headers_sent()) {
        header('Access-Control-Max-Age: 86400');
    }
    http_response_code(204);
    bp_halt('', 204);
}
$basePath = bp_base_path();
if ($basePath !== '' && str_starts_with($uriPath, $basePath)) {
    $uriPath = substr($uriPath, strlen($basePath));
}
$subRoute = trim((string) preg_replace('#^/api(/index\.php)?#', '', $uriPath), '/');

// 1. Cryptographically Signed External Webhooks (Payhub & BlockBee)
if ($subRoute === 'webhooks/payhub' && $method === 'POST') {
    $rawBody = isset($GLOBALS['BP_RAW_BODY']) ? (string) $GLOBALS['BP_RAW_BODY'] : (string) file_get_contents('php://input');
    $sig = (string) ($_SERVER['HTTP_X_PAYHUB_SIGNATURE'] ?? '');
    $pf = new PrefundController();
    $res = $pf->handlePayhubWebhook($rawBody, $sig);
    bp_json(['ok' => $res['ok'], 'message' => $res['message']], $res['status_code']);
}

// NOWPayments IPN: verify against the account bound to the stored payment id,
// persist the verified event, then let the scheduler reconcile. Never fulfil here.
if ($subRoute === 'webhooks/nowpayments' && $method === 'POST') {
    $rawBody = isset($GLOBALS['BP_RAW_BODY']) ? (string) $GLOBALS['BP_RAW_BODY'] : (string) file_get_contents('php://input');
    if (strlen($rawBody) > 65536) {
        bp_json(['ok' => false, 'error' => 'Payload too large.'], 413);
    }
    $signature = (string) ($_SERVER['HTTP_X_NOWPAYMENTS_SIG'] ?? '');
    $decoded = json_decode($rawBody, true);

    // Support outgoing custody payout / withdrawal IPN notifications
    if (is_array($decoded) && (!empty($decoded['payout_id']) || !empty($decoded['batch_withdrawal_id']))) {
        $pId = (string) ($decoded['payout_id'] ?? $decoded['batch_withdrawal_id'] ?? '');
        $pStatus = strtolower((string) ($decoded['status'] ?? $decoded['payout_status'] ?? 'confirmed'));
        $amount = (float) ($decoded['amount'] ?? 0);
        $curr = strtoupper((string) ($decoded['currency'] ?? 'USDT-TRC20'));
        $addr = (string) ($decoded['address'] ?? '');
        $tx = (string) ($decoded['tx_hash'] ?? $decoded['hash'] ?? '');

        if ($amount > 0) {
            $pdo = Database::connection();
            $pdo->prepare(
                "INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
                 SELECT pa.user_id, 'withdrawal', ?, ?, ?, 'nowpayments', ?, ?, ?
                   FROM provider_accounts pa WHERE pa.provider = 'nowpayments' LIMIT 1"
            )->execute([
                number_format($amount, 8, '.', ''),
                $curr,
                $tx !== '' ? $tx : null,
                'Custody Payout #' . $pId . ($addr !== '' ? ' to ' . substr($addr, 0, 8) . '...' : ''),
                in_array($pStatus, ['finished', 'confirmed', 'success'], true) ? 'confirmed' : 'pending',
                bp_now(),
            ]);
        }
        bp_json(['ok' => true, 'event' => 'payout_logged'], 200);
    }

    $result = ProviderPayments::handleIpn($rawBody, $signature);
    if (!$result['ok']) {
        bp_json(['ok' => false, 'error' => $result['error']], 401);
    }
    // Reconciling here is bounded work; it still only settles on a re-read `finished`.
    ProviderPayments::reconcile((int) $result['attempt_id']);
    bp_json(['ok' => true], 200);
}

if ($subRoute === 'webhooks/blockbee') {
    $params = array_merge($_GET, Security::input());
    $gw = new GatewayController();
    $res = $gw->handleBlockBeeCallback($params);
    if ($res['ok']) {
        header('Content-Type: text/plain; charset=UTF-8');
        bp_halt('*ok*', 200);
    }
    bp_json($res, 400);
}

// 2. Live Merchant REST API v1 (`Authorization: Bearer bp_live_...` or `X-API-Key: bp_live_...`)
if (str_starts_with($subRoute, 'v1/')) {
    if ($subRoute === 'v1/rates' && $method === 'GET') {
        $node = new BlockchainNodeService();
        $usdRates = $node->getUsdRates(true);
        $ngnDetails = $node->getUsdNgnRateDetails(true);
        bp_json([
            'ok'            => true,
            'base_currency' => 'USD',
            'rates_usd'     => $usdRates,
            'fiat_per_usd'  => [
                'USD' => 1.00,
                'NGN' => $ngnDetails['effective_rate'],
                'EUR' => 0.9259,
                'GBP' => 0.7874,
            ],
            'usd_ngn_details' => $ngnDetails,
            'timestamp'     => time(),
        ]);
    }

    // Dynamic Sync of Accepted Cryptocurrencies (Supports public query & merchant-authenticated sync)
    if (in_array($subRoute, ['v1/currencies', 'v1/coins', 'v1/accepted-currencies', 'currencies', 'coins'], true) && $method === 'GET') {
        $keyAttempt = '';
        $authH = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
        $xKey = trim((string) ($_SERVER['HTTP_X_API_KEY'] ?? ''));
        if (preg_match('/^Bearer\s+(bp_live_[a-f0-9]+)$/i', $authH, $km)) {
            $keyAttempt = $km[1];
        } elseif (preg_match('/^(bp_live_[a-f0-9]+)$/i', $xKey, $km2)) {
            $keyAttempt = $km2[1];
        } elseif (!empty($_GET['api_key']) && is_string($_GET['api_key']) && preg_match('/^(bp_live_[a-f0-9]+)$/i', $_GET['api_key'], $km3)) {
            $keyAttempt = $km3[1];
        } elseif (!empty($_GET['key']) && is_string($_GET['key']) && preg_match('/^(bp_live_[a-f0-9]+)$/i', $_GET['key'], $km4)) {
            $keyAttempt = $km4[1];
        }

        $merchantId = 0;
        if ($keyAttempt !== '') {
            $pdo = Database::connection();
            $uStmt = $pdo->prepare("SELECT id FROM users WHERE api_key = ? AND status = 'active' LIMIT 1");
            $uStmt->execute([$keyAttempt]);
            $merchantId = (int) ($uStmt->fetchColumn() ?: 0);
        }

        $gw = new GatewayController();
        $res = $gw->getAcceptedCurrencies($merchantId);
        bp_json($res, 200);
    }

    $authHeader = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
    $xApiKey = trim((string) ($_SERVER['HTTP_X_API_KEY'] ?? ''));
    $apiKey = '';

    if (preg_match('/^Bearer\s+(bp_live_[a-f0-9]+)$/i', $authHeader, $m)) {
        $apiKey = $m[1];
    } elseif (preg_match('/^(bp_live_[a-f0-9]+)$/i', $xApiKey, $m2)) {
        $apiKey = $m2[1];
    } else {
        $rawInput = Security::input();
        if (!empty($rawInput['key']) && is_string($rawInput['key']) && preg_match('/^(bp_live_[a-f0-9]+)$/i', $rawInput['key'], $m3)) {
            $apiKey = $m3[1];
        } elseif (!empty($rawInput['api_key']) && is_string($rawInput['api_key']) && preg_match('/^(bp_live_[a-f0-9]+)$/i', $rawInput['api_key'], $m4)) {
            $apiKey = $m4[1];
        } elseif (!empty($_GET['key']) && is_string($_GET['key']) && preg_match('/^(bp_live_[a-f0-9]+)$/i', $_GET['key'], $m5)) {
            $apiKey = $m5[1];
        }
    }

    if ($apiKey === '') {
        bp_json([
            'ok'    => false,
            'error' => 'Missing or invalid API credentials. Pass Authorization: Bearer bp_live_... or X-API-Key: bp_live_...',
        ], 401);
    }

    $pdo = Database::connection();
    $uStmt = $pdo->prepare("SELECT * FROM users WHERE api_key = ? LIMIT 1");
    $uStmt->execute([$apiKey]);
    $merchant = $uStmt->fetch();
    if (!is_array($merchant)) {
        bp_json(['ok' => false, 'error' => 'Invalid, suspended, or revoked API key.'], 401);
    }
    if (($merchant['status'] ?? '') === 'pending_deletion') {
        bp_json(['ok' => false, 'error' => 'API access is locked. This merchant account is pending deletion.'], 403);
    }
    if (($merchant['status'] ?? '') !== 'active') {
        bp_json(['ok' => false, 'error' => 'Invalid, suspended, or revoked API key.'], 401);
    }
    if (!AccountSecurity::gatewayReady($merchant)) {
        bp_json(['ok' => false, 'error' => 'Account security enrollment and any required KYC/KYB approval must be completed before API use.'], 403);
    }

    $merchantId = (int) $merchant['id'];

    if ($subRoute === 'v1/balance' && $method === 'GET') {
        $balStmt = $pdo->prepare("SELECT balance FROM merchant_balances WHERE user_id = ? AND currency = 'USD' LIMIT 1");
        $balStmt->execute([$merchantId]);
        $bal = (float) ($balStmt->fetchColumn() ?: 0.0);

        $wStmt = $pdo->prepare("SELECT coin_symbol, wallet_label, derivation_mode, derived_index FROM merchant_wallets WHERE user_id = ? AND status = 'active' ORDER BY id ASC");
        $wStmt->execute([$merchantId]);
        $wallets = $wStmt->fetchAll();

        bp_json([
            'ok'                  => true,
            'prefund_balance_usd' => number_format($bal, 2, '.', ''),
            'fee_percent'         => Settings::get('gateway_fee_percent', '0.50'),
            'active_wallets'      => $wallets,
        ]);
    }

    if ($subRoute === 'v1/invoices' && $method === 'POST') {
        $payload = Security::input();
        // Rail selection is explicit; omitting it keeps the v1 direct behaviour.
        $rail = strtolower(trim((string) ($payload['checkout_mode'] ?? $payload['rail'] ?? 'direct')));
        if ($rail === 'nowpayments' || $rail === 'provider') {
            $res = ProviderPayments::createInvoice($merchant, $payload);
            bp_json($res, $res['ok'] ? 201 : 422);
        }
        if ($rail !== 'direct') {
            bp_json(['ok' => false, 'error' => 'Unknown checkout mode. Use direct or nowpayments.'], 422);
        }
        $gw = new GatewayController();
        $res = $gw->createInvoice($merchantId, $payload, true);
        bp_json($res, $res['ok'] ? 201 : 422);
    }

    if (($subRoute === 'v1/inline-checkout' || $subRoute === 'inline/checkout') && $method === 'POST') {
        $gw = new GatewayController();
        $res = $gw->createInvoice($merchantId, Security::input(), true);
        bp_json($res, $res['ok'] ? 201 : 422);
    }

    // Provider connection status for a merchant's own server-side integration.
    if ($subRoute === 'v1/provider' && $method === 'GET') {
        $account = ProviderAccounts::forMerchant($merchantId);
        bp_json([
            'ok'               => true,
            'provider'         => ProviderAccounts::PROVIDER,
            'account'          => ProviderAccounts::publicView($account),
            'pilot_eligible'   => ProviderAccounts::isPilotEligible($merchantId),
            'rails'            => (static function () use ($account): array {
                $rails = ['direct' => true];
                $rails['nowpayments'] = is_array($account) && ProviderAccounts::canCreate($account)['ok'];
                return $rails;
            })(),
        ]);
    }

    if ($subRoute === 'v1/provider/activate' && $method === 'POST') {
        $userRow = Database::connection()->query("SELECT * FROM users WHERE id = {$merchantId} LIMIT 1")->fetch();
        if (!is_array($userRow)) {
            bp_json(['ok' => false, 'error' => 'Merchant not found.'], 404);
        }
        $res = ProviderAccounts::activateForMerchant($userRow);
        bp_json($res, $res['ok'] ? 200 : 422);
    }

    if ($subRoute === 'v1/payouts' && $method === 'POST') {
        $input = Security::input();
        $amount = (float) ($input['amount'] ?? 0);
        $currency = strtoupper(trim((string) ($input['currency'] ?? 'USDT-TRC20')));
        $destination = trim((string) ($input['payout_address'] ?? $input['destination_address'] ?? $input['address'] ?? ''));
        $txHash = trim((string) ($input['tx_hash'] ?? ''));
        $desc = trim((string) ($input['description'] ?? 'Custody Payout'));

        if ($amount <= 0) {
            bp_json(['ok' => false, 'error' => 'Enter a positive payout amount.'], 422);
        }
        if ($destination === '') {
            bp_json(['ok' => false, 'error' => 'Provide a valid destination payout wallet address.'], 422);
        }

        $explorerUrl = BlockchainNodeService::explorerUrl($currency, $txHash !== '' ? $txHash : null, $destination);
        $fullDesc = $desc . ' to ' . substr($destination, 0, 8) . '...' . substr($destination, -6);

        $pdo = Database::connection();
        $ins = $pdo->prepare(
            "INSERT INTO transactions (user_id, type, amount, currency, tx_hash, gateway, description, status, created_at)
             VALUES (?, 'withdrawal', ?, ?, ?, 'nowpayments', ?, 'confirmed', ?)"
        );
        $ins->execute([
            $merchantId,
            number_format($amount, 8, '.', ''),
            $currency,
            $txHash !== '' ? $txHash : null,
            $fullDesc,
            bp_now(),
        ]);
        $payoutId = (int) $pdo->lastInsertId();

        bp_json([
            'ok'             => true,
            'payout_id'      => $payoutId,
            'type'           => 'outgoing_payout',
            'amount'         => number_format($amount, 2, '.', ''),
            'currency'       => $currency,
            'payout_address' => $destination,
            'tx_hash'        => $txHash,
            'explorer_url'   => $explorerUrl,
            'status'         => 'confirmed',
            'message'        => 'Outgoing custody payout successfully reported and logged.',
            'created_at'     => bp_now(),
        ], 201);
    }

    if ($subRoute === 'v1/payouts' && $method === 'GET') {
        $pdo = Database::connection();
        $stmt = $pdo->prepare("SELECT * FROM transactions WHERE user_id = ? AND type = 'withdrawal' ORDER BY id DESC LIMIT 50");
        $stmt->execute([$merchantId]);
        $rows = $stmt->fetchAll() ?: [];
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'           => (int) $r['id'],
                'type'         => 'outgoing_payout',
                'amount'       => (string) $r['amount'],
                'currency'     => (string) $r['currency'],
                'tx_hash'      => (string) ($r['tx_hash'] ?? ''),
                'explorer_url' => BlockchainNodeService::explorerUrl((string) $r['currency'], (string) ($r['tx_hash'] ?? '')),
                'gateway'      => (string) $r['gateway'],
                'description'  => (string) $r['description'],
                'status'       => (string) $r['status'],
                'created_at'   => (string) $r['created_at'],
            ];
        }
        bp_json(['ok' => true, 'count' => count($out), 'payouts' => $out]);
    }

    if ($subRoute === 'v1/outbox' && $method === 'GET') {
        bp_json([
            'ok'      => true,
            'health'  => MerchantOutbox::health(),
            'recent'  => MerchantOutbox::recentForMerchant($merchantId),
        ]);
    }

    if ($subRoute === 'v1/invoices' && $method === 'GET') {
        $gw = new GatewayController();
        $list = $gw->listMerchantInvoices($merchantId, $_GET);
        bp_json([
            'ok'       => true,
            'count'    => count($list),
            'invoices' => $list,
        ]);
    }

    if (preg_match('#^v1/invoices/([A-Za-z0-9\-]+)$#', $subRoute, $im) && $method === 'GET') {
        $ownChk = $pdo->prepare('SELECT user_id FROM invoices WHERE invoice_id = ? LIMIT 1');
        $ownChk->execute([$im[1]]);
        $ownerId = $ownChk->fetchColumn();
        if ($ownerId === false || ((int) $ownerId !== $merchantId && ($merchant['role'] ?? '') !== 'admin')) {
            bp_json(['ok' => false, 'error' => 'Invoice not found.'], 404);
        }

        $gw = new GatewayController();
        $inv = $gw->getAndPollInvoice($im[1], true);
        if ($inv === null) {
            bp_json(['ok' => false, 'error' => 'Invoice not found.'], 404);
        }
        bp_json(['ok' => true, 'invoice' => $inv]);
    }

    bp_json(['ok' => false, 'error' => 'Unknown REST API v1 endpoint. Visit ' . bp_abs_url('api-docs') . ' for documentation.'], 404);
}

// 3. Live Blockchain Address / xPub Inspector & Checkout Invoice Watcher
if ($subRoute === 'rates/sync-fiat' && $method === 'POST') {
    $input = Security::input();
    $rate = (float) ($input['rate'] ?? 0);
    $source = trim((string) ($input['source'] ?? 'client'));
    if ($rate > 100.0 && $rate < 100000.0) {
        $node = new BlockchainNodeService();
        $node->updateLiveUsdNgnCache($rate, $source);
        bp_json(['ok' => true, 'rate' => $rate, 'source' => $source]);
    }
    bp_json(['ok' => false, 'error' => 'Invalid rate value.'], 400);
}

if (($subRoute === 'rates' || $subRoute === 'v1/rates') && $method === 'GET') {
    $node = new BlockchainNodeService();
    $rawRates = $node->getUsdRates(true);
    $ngnDetails = $node->getUsdNgnRateDetails(true);
    bp_json([
        'ok'              => true,
        'rates'           => $rawRates,
        'rates_usd'       => $rawRates,
        'raw_rates'       => $rawRates,
        'marked_up_rates' => $node->getMarkedUpRates(true),
        'markup_percent'  => $node->getMarkupPercent(),
        'usd_ngn_rate'    => $ngnDetails['effective_rate'],
        'usd_ngn_base'    => $ngnDetails['base_rate'],
        'usd_ngn_is_auto' => !$ngnDetails['is_manual'],
        'usd_ngn_markup'  => $ngnDetails['markup_percent'],
        'timestamp'       => time(),
    ]);
}

if ($subRoute === 'lookup' && $method === 'GET') {
    $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    $node = new BlockchainNodeService();
    bp_json($node->lookupAddressSummary($q));
}

if ($subRoute === 'invoice-status' && $method === 'GET') {
    $invId = is_string($_GET['invoice_id'] ?? null) ? trim($_GET['invoice_id']) : '';
    $gw = new GatewayController();
    $inv = $gw->getAndPollInvoice($invId, true);
    if ($inv === null) {
        bp_json(['ok' => false, 'error' => 'Invoice not found.'], 404);
    }
    bp_json(['ok' => true, 'invoice' => $inv]);
}

if ($subRoute === 'switch-coin' && $method === 'POST') {
    Security::requireCsrf();
    $payload = Security::input();
    $invId = (string) ($payload['invoice_id'] ?? '');
    $coin  = (string) ($payload['currency'] ?? '');
    $gw = new GatewayController();
    $res = $gw->switchInvoiceCoin($invId, $coin, true);
    bp_json($res, ($res['ok'] ?? false) ? 200 : 422);
}

// Administrator Self-Unblock API Endpoints (accessible without prior login)
if ($subRoute === 'security/unblock-otp' && $method === 'POST') {
    Security::requireCsrf();
    $payload = Security::input();
    $auth = new AuthController();
    $res = $auth->sendUnblockOtp((string) ($payload['email'] ?? ''), (string) ($payload['password'] ?? ''));
    bp_json($res, $res['ok'] ? 200 : 422);
}

if ($subRoute === 'security/unblock' && $method === 'POST') {
    Security::requireCsrf();
    $payload = Security::input();
    $auth = new AuthController();
    $res = $auth->selfUnblock($payload);
    bp_json($res, $res['ok'] ? 200 : 422);
}

if ($subRoute === 'kyc/camera-nonce' && $method === 'GET') {
    $user = AuthController::user();
    if ($user === null) {
        bp_json(['ok' => false, 'error' => 'Sign in first.', 'redirect' => bp_url('login')], 401);
    }
    $masterId = !empty($user['parent_user_id']) ? (int) $user['parent_user_id'] : (int) $user['id'];
    bp_json(['ok' => true, 'camera_nonce' => KycService::cameraNonce($masterId)]);
}

// 4. Account security challenge, fresh step-up and private identity upload.
if (in_array($subRoute, ['security/code', 'security/unlock', 'kyc/submit'], true) && $method === 'POST') {
    Security::requireCsrf();
    $user = AuthController::user();
    if ($user === null) {
        bp_json(['ok' => false, 'error' => 'Sign in first.', 'redirect' => bp_url('login')], 401);
    }
    if ($subRoute === 'kyc/submit') {
        $result = KycService::submit($user, $_POST, $_FILES);
        bp_json($result, $result['ok'] ? 200 : (empty($result['security_required']) ? 422 : 403));
    }
    $payload = Security::input();
    if ($subRoute === 'security/code') {
        $purpose = (string) ($payload['purpose'] ?? 'stepup');
        if ($purpose === 'verify_email' && AccountSecurity::configured($user) && !AccountSecurity::isUnlocked($user)) {
            bp_json(['ok' => false, 'error' => 'Verify your existing security before changing factors.'], 403);
        }
        if ($purpose === 'stepup' && AccountSecurity::method($user) !== 'email') {
            bp_json(['ok' => false, 'error' => 'Use your authenticator code instead.'], 422);
        }
        if (!in_array($purpose, ['verify_email', 'stepup'], true)) {
            bp_json(['ok' => false, 'error' => 'Invalid challenge purpose.'], 422);
        }
        $from = $purpose === 'verify_email' && ($user['role'] ?? '') === 'admin' && !AccountSecurity::configured($user)
            ? trim((string) ($payload['mail_from_address'] ?? '')) : null;
        $result = AccountSecurity::sendEmailCode($user, $purpose, $from);
        bp_json($result, $result['ok'] ? 200 : 429);
    }
    $result = AccountSecurity::verifyFactor($user, (string) ($payload['security_pin'] ?? ''), (string) ($payload['security_code'] ?? ''), 'stepup');
    if ($result['ok']) {
        AccountSecurity::markUnlocked((int) $user['id']);
        $result['valid_seconds'] = AccountSecurity::UNLOCK_SECONDS;
    }
    bp_json($result, $result['ok'] ? 200 : 403);
}

// 5. Zero-Reload SPA Reactive Dispatcher (`POST /api/spa`)
if ($subRoute === 'spa' && $method === 'POST') {
    Security::requireCsrf();
    $user = AuthController::user();
    if ($user === null) {
        bp_json(['ok' => false, 'error' => 'Session expired. Please sign in again.', 'redirect' => bp_url('login')], 401);
    }
    if (($user['status'] ?? '') === 'watch_list') {
        bp_json(['ok' => false, 'error' => 'Your account, device, and network pool are on the security watch list. Access is disabled.', 'watch_list' => true], 403);
    }
    if (($user['role'] ?? '') === 'merchant' && (($user['status'] ?? '') !== 'active' || KycService::status((int) $user['id']) !== 'approved')) {
        $probeKey = 'bp_probe_count_' . (int) $user['id'];
        $probes = (int) ($_SESSION[$probeKey] ?? 0) + 1;
        $_SESSION[$probeKey] = $probes;

        if ($probes >= 3) {
            $pdo = Database::connection();
            $pdo->prepare("UPDATE users SET status = 'watch_list', updated_at = ? WHERE id = ?")->execute([bp_now(), (int) $user['id']]);

            $clientIp = Security::clientIp();
            $clientSubnet = BruteForceProtection::computeSubnetPool($clientIp);
            BruteForceProtection::blockIp($clientIp, '1_month', "WATCHLIST: Merchant #{$user['id']} repeatedly probed /api/spa while pending approval");
            if ($clientSubnet !== '') {
                BruteForceProtection::blockIp($clientSubnet, '1_month', "WATCHLIST: Subnet {$clientSubnet} for Merchant #{$user['id']}");
            }
            BruteForceProtection::logEvent($clientIp, (string) $user['email'], 'admin_alert', "merchant_watchlist: Placed on security watch list after {$probes} unauthorized attempts to dispatch SPA actions while pending approval.");

            bp_json(['ok' => false, 'error' => 'Security Alert: Your account, device, and network pool have been placed on the security watch list due to repeated unauthorized access attempts while pending administrator approval.', 'watch_list' => true], 403);
        }

        bp_json(['ok' => false, 'error' => 'Your merchant account is pending administrator approval. Access to internal platform features is disabled until verified.', 'pending_approval' => true, 'redirect' => bp_url('onboarding?pending_alert=1')], 403);
    }
    if (AccountSecurity::needsOnboarding($user)) {
        bp_json(['ok' => false, 'error' => 'Complete security enrollment and any required identity review first.', 'redirect' => bp_url('onboarding')], 403);
    }
    $payload = Security::input();
    $action = (string) ($payload['action'] ?? 'refresh');
    $manager = new DashboardManager();
    $res = $manager->dispatch($user, $action, $payload);
    bp_json($res, ($res['ok'] ?? false) ? 200 : 422);
}

bp_json(['ok' => false, 'error' => 'Endpoint not found.'], 404);
