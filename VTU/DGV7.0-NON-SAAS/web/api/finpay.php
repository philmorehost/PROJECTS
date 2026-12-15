<?php
require_once __DIR__ . '/../../func/bc-mobile-service-api.php';
require_once __DIR__ . '/../../func/bc-fintech-klasha.php';
require_once __DIR__ . '/../../func/bc-fintech-ledger.php';
require_once __DIR__ . '/../../func/bc-payment-gateway-settlement.php';

$ctx = bc_mobile_svc_bootstrap('intl_transfer', 'FinPay Multi-Currency');
$vid = (int)$ctx['vendor_id'];
$user = $ctx['user'];
$input = $ctx['input'];
$action = $ctx['action'];
$username = (string)($user['username'] ?? '');
$usernameEsc = mysqli_real_escape_string($connection_server, $username);

@mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_finpay_virtual_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NOT NULL,
    username VARCHAR(120) NOT NULL,
    currency VARCHAR(12) NOT NULL,
    account_name VARCHAR(180) NOT NULL,
    account_number VARCHAR(80) NOT NULL,
    bank_name VARCHAR(150) NOT NULL,
    provider_ref VARCHAR(160) NOT NULL DEFAULT '',
    status VARCHAR(32) NOT NULL DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_finpay_va (vendor_id, username, currency, account_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$klashaCfg = function_exists('bc_fintech_provider_configured') ? bc_fintech_provider_configured($vid, 'klasha') : ['ready' => false];
$klashaReady = is_array($klashaCfg) ? !empty($klashaCfg['ready']) : (bool)$klashaCfg;
$klashaAllowed = function_exists('bc_fintech_api_access') ? bc_fintech_api_access($vid, 'klasha') : true;

$buildBalances = static function () use ($vid, $username): array {
    $codes = ['NGN', 'GHS', 'USD', 'ZAR', 'USDC', 'USDT'];
    $out = [];
    foreach ($codes as $c) {
        $val = (float)(bc_fintech_ledger_balance($vid, $username, $c) ?? 0);
        $out[$c] = number_format($val, 2, '.', '');
    }
    return $out;
};

$buildVirtualAccounts = static function () use ($connection_server, $vid, $usernameEsc): array {
    $vas = [];
    $q = @mysqli_query($connection_server, "SELECT currency, account_name, account_number, bank_name, provider_ref, status, created_at FROM sas_finpay_virtual_accounts WHERE vendor_id='$vid' AND username='$usernameEsc' ORDER BY id DESC");
    if ($q) {
        while ($r = mysqli_fetch_assoc($q)) {
            $vas[] = [
                'currency' => (string)$r['currency'],
                'account_name' => (string)$r['account_name'],
                'account_number' => (string)$r['account_number'],
                'bank_name' => (string)$r['bank_name'],
                'reference' => (string)$r['provider_ref'],
                'status' => (string)$r['status'],
                'created_at' => (string)$r['created_at'],
            ];
        }
    }
    return $vas;
};

$buildLedgerHistory = static function () use ($connection_server, $vid, $usernameEsc): array {
    $list = [];
    $q = @mysqli_query($connection_server, "SELECT currency_code, direction, amount, balance_after, reference, created_at FROM sas_fintech_ledger WHERE vendor_id='$vid' AND username='$usernameEsc' ORDER BY id DESC LIMIT 30");
    if ($q) {
        while ($r = mysqli_fetch_assoc($q)) {
            $list[] = [
                'reference' => (string)$r['reference'],
                'direction' => strtoupper((string)$r['direction']),
                'currency' => strtoupper((string)$r['currency_code']),
                'amount' => number_format((float)$r['amount'], 2, '.', ''),
                'balance_after' => number_format((float)$r['balance_after'], 2, '.', ''),
                'rail' => 'FinPay Rail',
                'created_at' => (string)$r['created_at'],
            ];
        }
    }
    return $list;
};

$buildPayoutHistory = static function () use ($vid, $user, $ctx): array {
    $rows = bc_svc_requests_for_user($vid, (int)$user['id'], 'intl_transfer');
    $labels = [
        'klasha_wire' => 'Global Wire',
        'china_payout' => 'Pay to China',
        'klasha_pay_stablecoin' => 'Stablecoin Pay',
        'global_transfer' => 'Global Transfer',
        'stablecoins' => 'Stablecoin Transfer',
    ];
    return bc_mobile_svc_format_history($rows, static function (array $p) use ($labels): string {
        $svc = (string)($p['service'] ?? 'global_transfer');
        $lbl = $labels[$svc] ?? ucwords(str_replace('_', ' ', $svc));
        $cur = (string)($p['currency'] ?? 'USD');
        $amt = number_format((float)($p['amount_usd'] ?? 0), 2);
        $rcp = (string)($p['recipient_name'] ?? 'Recipient');
        return $lbl . ' · ' . $cur . ' ' . $amt . ' -> ' . $rcp;
    }, (string)$ctx['vendor_brand']);
};

$servicesList = [
    ['slug' => 'virtual_account', 'label' => 'Virtual Account (GHS / USD / NGN / ZAR)', 'badge' => 'NEW'],
    ['slug' => 'klasha_wire', 'label' => 'Global Wire', 'badge' => 'NEW'],
    ['slug' => 'pay_to_china', 'label' => 'Pay to China (CNY / RMB)', 'badge' => 'NEW'],
    ['slug' => 'klasha_pay', 'label' => 'Stablecoin Pay (USDC / USDT)', 'badge' => 'NEW'],
    ['slug' => 'payment_link', 'label' => 'Payment Link & Collection', 'badge' => 'NEW'],
    ['slug' => 'exchange_rates', 'label' => 'Live Exchange Rates', 'badge' => 'NEW'],
];

if ($action === 'info') {
    $cnyBanks = [];
    if ($klashaReady && function_exists('bc_klasha_cny_banks')) {
        $cb = bc_klasha_cny_banks($vid);
        if (!empty($cb['ok']) && is_array($cb['json']['data'] ?? null)) {
            foreach ($cb['json']['data'] as $row) {
                $code = (string)($row['bankCode'] ?? $row['code'] ?? '');
                $name = (string)($row['bankName'] ?? $row['name'] ?? $code);
                if ($code !== '') {
                    $cnyBanks[] = ['code' => $code, 'name' => $name];
                }
            }
        }
    }
    bc_mobile_svc_json_exit(200, [
        'status' => 'success',
        'service' => 'finpay',
        'provider_label' => (string)$ctx['vendor_brand'],
        'ready' => $klashaReady && $klashaAllowed,
        'balances' => $buildBalances(),
        'virtual_accounts' => $buildVirtualAccounts(),
        'services' => $servicesList,
        'cny_banks' => $cnyBanks,
        'ledger_history' => $buildLedgerHistory(),
        'requests' => $buildPayoutHistory(),
        'request_key' => bc_svc_form_key(null),
        'kyc_required' => $ctx['kyc_required'],
        'pin_required' => $ctx['pin_required'],
    ]);
}

if ($action === 'fx_quote') {
    $src = strtoupper(bc_mobile_svc_clean_str($input['source_currency'] ?? 'NGN', 8));
    $dst = strtoupper(bc_mobile_svc_clean_str($input['destination_currency'] ?? 'GHS', 8));
    $amt = (float)($input['amount'] ?? 0);
    if ($amt <= 0 || !is_finite($amt)) {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'INVALID_AMOUNT', 'message' => 'Enter a valid FX amount greater than zero.']);
    }
    if (!function_exists('bc_klasha_fx_quote')) {
        bc_mobile_svc_json_exit(503, ['status' => 'error', 'code' => 'FX_UNAVAILABLE', 'message' => 'Live FX quote service is currently unavailable.']);
    }
    $q = bc_klasha_fx_quote($vid, [
        'sourceCurrency' => $src,
        'sourceAmount' => number_format($amt, 2, '.', ''),
        'destinationCurrency' => $dst,
        'mode' => 'SOURCE',
    ]);
    $qd = is_array($q['json']['data'] ?? null) ? $q['json']['data'] : (is_array($q['json'] ?? null) ? $q['json'] : []);
    if (empty($q['ok']) || !isset($qd['destinationAmount'])) {
        $fxErr = trim((string)($q['json']['message'] ?? $q['json']['error'] ?? ''));
        if ($fxErr === '') $fxErr = trim((string)($q['error'] ?? ''));
        if ($fxErr === '') $fxErr = 'Live FX quote unavailable right now.';
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'FX_QUOTE_FAILED', 'message' => $fxErr]);
    }
    $dstAmt = number_format((float)$qd['destinationAmount'], 2);
    $rateStr = isset($qd['rate']) ? ' (Rate: ' . $qd['rate'] . ')' : '';
    bc_mobile_svc_json_exit(200, [
        'status' => 'success',
        'quote_note' => number_format($amt, 2) . " $src = $dstAmt $dst" . $rateStr,
        'destination_amount' => (float)$qd['destinationAmount'],
        'rate' => $qd['rate'] ?? null,
    ]);
}

// All mutating actions require KYC + PIN + rate-limit guards
if (!empty($ctx['kyc_required'])) {
    bc_mobile_svc_json_exit(403, ['status' => 'error', 'code' => 'KYC_REQUIRED', 'message' => 'Complete KYC verification before using FinPay transactions.']);
}
if (function_exists('bc_is_rate_limited') && bc_is_rate_limited('mobile_finpay_submit', (string)$user['id'], 12, 60)) {
    bc_mobile_svc_json_exit(429, ['status' => 'error', 'code' => 'RATE_LIMITED', 'message' => 'Too many requests. Please wait a minute.']);
}
if (!empty($ctx['pin_required'])) {
    $pin = trim((string)($input['pin'] ?? ''));
    if ($pin === '' || !function_exists('bc_verify_pin_secure') || !bc_verify_pin_secure($pin, $user, 'finpay_' . $action)) {
        bc_mobile_svc_json_exit(403, ['status' => 'error', 'code' => 'INVALID_PIN', 'message' => 'Valid transaction PIN is required.']);
    }
}

if ($action === 'create_va') {
    $cur = strtoupper(bc_mobile_svc_clean_str($input['currency'] ?? 'GHS', 8));
    $bvn = bc_mobile_svc_clean_str($input['bvn'] ?? '', 24);
    if (!in_array($cur, ['GHS', 'USD', 'NGN', 'ZAR'], true)) {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'INVALID_CURRENCY', 'message' => 'Select GHS, USD, NGN, or ZAR.']);
    }
    if (!$klashaAllowed) {
        bc_mobile_svc_json_exit(403, ['status' => 'error', 'code' => 'ACCESS_RESTRICTED', 'message' => 'Multi-currency virtual account access is restricted for this platform.']);
    }
    $vaPayload = [
        'email' => (string)($user['email'] ?? ''),
        'firstName' => (string)($user['firstname'] ?? $username),
        'lastName' => (string)($user['lastname'] ?? 'User'),
        'phoneNumber' => (string)($user['phone_number'] ?? ''),
        'currency' => $cur,
    ];
    if ($bvn !== '') {
        $vaPayload['bvn'] = $bvn;
    }
    $res = bc_klasha_create_virtual_account($vid, $vaPayload);
    $d = is_array($res['json']['data'] ?? null) ? $res['json']['data'] : (is_array($res['json'] ?? null) ? $res['json'] : null);
    if (!empty($res['ok']) && is_array($d)) {
        $acctNo = trim((string)($d['accountNumber'] ?? $d['account_number'] ?? ''));
        $acctName = trim((string)($d['accountName'] ?? $d['account_name'] ?? ($user['firstname'] . ' ' . $user['lastname'])));
        $bankName = trim((string)($d['bankName'] ?? $d['bank_name'] ?? ('FinPay ' . $cur . ' Virtual Bank')));
        $pref = trim((string)($d['reference'] ?? $d['accountReference'] ?? ('FPVA-' . strtoupper(bin2hex(random_bytes(5))))));
        if ($acctNo !== '') {
            $cEsc = mysqli_real_escape_string($connection_server, $cur);
            $anEsc = mysqli_real_escape_string($connection_server, $acctName);
            $numEsc = mysqli_real_escape_string($connection_server, $acctNo);
            $bnEsc = mysqli_real_escape_string($connection_server, $bankName);
            $prEsc = mysqli_real_escape_string($connection_server, $pref);
            @mysqli_query($connection_server, "INSERT IGNORE INTO sas_finpay_virtual_accounts (vendor_id, username, currency, account_name, account_number, bank_name, provider_ref)
                VALUES ($vid, '$usernameEsc', '$cEsc', '$anEsc', '$numEsc', '$bnEsc', '$prEsc')");
            bc_mobile_svc_json_exit(200, [
                'status' => 'success',
                'message' => "$cur virtual account provisioned: $bankName — $acctNo.",
                'virtual_accounts' => $buildVirtualAccounts(),
            ]);
        }
    }
    $vaErr = trim((string)($res['json']['message'] ?? $res['json']['error'] ?? ''));
    if ($vaErr === '') $vaErr = trim((string)($res['error'] ?? ''));
    if ($vaErr === '') $vaErr = 'Unable to provision virtual account right now.';
    bc_mobile_svc_json_exit(400, [
        'status' => 'error',
        'code' => 'VA_CREATE_FAILED',
        'message' => $vaErr,
    ]);
}

if ($action === 'verify_collection') {
    $ref = bc_mobile_svc_clean_str($input['collection_reference'] ?? '', 120);
    if ($ref === '') {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'MISSING_REF', 'message' => 'Enter a collection reference to verify.']);
    }
    $sync = bc_klasha_sync_virtual_collection($connection_server, $vid, $username, $ref);
    bc_mobile_svc_json_exit(!empty($sync['ok']) ? 200 : 400, [
        'status' => !empty($sync['ok']) ? 'success' : 'error',
        'message' => (string)($sync['message'] ?? 'Verification completed.'),
        'balances' => $buildBalances(),
        'ledger_history' => $buildLedgerHistory(),
    ]);
}

if ($action === 'create_payment_link') {
    $cur = strtoupper(bc_mobile_svc_clean_str($input['currency'] ?? 'GHS', 8));
    $amt = round((float)($input['amount'] ?? 0), 2);
    if (!in_array($cur, ['NGN', 'GHS', 'USD', 'ZAR'], true) || !is_finite($amt) || $amt <= 0) {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'INVALID_INPUT', 'message' => 'Select NGN, GHS, USD, or ZAR and a valid amount.']);
    }
    $ref = 'FPL-' . strtoupper(bin2hex(random_bytes(8)));
    $refEsc = mysqli_real_escape_string($connection_server, $ref);
    $curEsc = mysqli_real_escape_string($connection_server, $cur);
    $amtSql = number_format($amt, 2, '.', '');
    $savedC = @mysqli_query($connection_server, "INSERT INTO sas_user_payment_checkouts (vendor_id, username, reference, status) VALUES ($vid, '$usernameEsc', '$refEsc', '0')");
    $savedI = function_exists('bc_q')
        ? (bc_q("INSERT INTO sas_secure_payment_intents (reference, vendor_id, username, provider, currency, amount) VALUES (?,?,?,'klasha',?,?)", [$ref, $vid, $username, $cur, $amtSql]) === true)
        : @mysqli_query($connection_server, "INSERT INTO sas_secure_payment_intents (reference, vendor_id, username, provider, currency, amount) VALUES ('$refEsc', $vid, '$usernameEsc', 'klasha', '$curEsc', '$amtSql')");
    if (!$savedC && !$savedI) {
        bc_mobile_svc_json_exit(500, ['status' => 'error', 'code' => 'SAVE_FAILED', 'message' => 'Could not create collection reference.']);
    }
    bc_mobile_svc_json_exit(200, [
        'status' => 'success',
        'reference' => $ref,
        'message' => "Collection reference created ($ref) for $cur " . number_format($amt, 2) . ". Verify it under Virtual Account once paid.",
    ]);
}

// Payout intake requests (wire, pay_to_china, stablecoin)
$reqKey = bc_svc_form_key($input['request_key'] ?? null);
if ($action === 'submit_wire') {
    $name = bc_mobile_svc_clean_str($input['recipient_name'] ?? '', 120);
    $acct = bc_mobile_svc_clean_str($input['recipient_account'] ?? '', 120);
    $bank = bc_mobile_svc_clean_str($input['recipient_bank'] ?? '', 120);
    $country = strtoupper(bc_mobile_svc_clean_str($input['recipient_country'] ?? 'US', 32));
    $cur = strtoupper(bc_mobile_svc_clean_str($input['currency'] ?? 'USD', 8));
    $amt = round((float)($input['amount'] ?? 0), 2);
    if ($name === '' || $acct === '' || $amt <= 0) {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'INVALID_WIRE', 'message' => 'Provide beneficiary name, account/IBAN, and amount.']);
    }
    $payload = [
        'service' => 'klasha_wire',
        'recipient_name' => $name,
        'recipient_account' => $acct,
        'recipient_bank' => $bank,
        'recipient_country' => $country,
        'currency' => $cur,
        'amount_usd' => $amt,
    ];
    $res = bc_svc_request_once($vid, $user, 'intl_transfer', 'klasha', $payload, $reqKey);
    $ref = (string)($res['reference'] ?? '');
    if ($ref === '') {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'SUBMIT_FAILED', 'message' => bc_svc_retry_message($res)]);
    }
    if (empty($res['replayed'])) bc_svc_enqueue_held_attempt($vid, $ref);
    bc_mobile_svc_json_exit(200, [
        'status' => 'success',
        'reference' => $ref,
        'message' => "Global Wire request queued ($ref).",
        'request_key' => bc_svc_form_key(null),
        'requests' => $buildPayoutHistory(),
    ]);
}

if ($action === 'submit_china') {
    $name = bc_mobile_svc_clean_str($input['recipient_name'] ?? '', 120);
    $acct = bc_mobile_svc_clean_str($input['recipient_account'] ?? '', 120);
    $bank = bc_mobile_svc_clean_str($input['recipient_bank'] ?? 'ALIPAY', 64);
    $amtUsd = round((float)($input['amount_usd'] ?? 0), 2);
    if ($name === '' || $acct === '' || $amtUsd <= 0) {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'INVALID_CHINA', 'message' => 'Enter Chinese recipient name, Alipay/WeChat/Bank ID, and USD amount.']);
    }
    $payload = [
        'service' => 'china_payout',
        'recipient_name' => $name,
        'recipient_account' => $acct,
        'recipient_bank' => $bank,
        'recipient_country' => 'China',
        'currency' => 'CNY',
        'amount_usd' => $amtUsd,
    ];
    $res = bc_svc_request_once($vid, $user, 'intl_transfer', 'klasha', $payload, $reqKey);
    $ref = (string)($res['reference'] ?? '');
    if ($ref === '') {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'SUBMIT_FAILED', 'message' => bc_svc_retry_message($res)]);
    }
    if (empty($res['replayed'])) bc_svc_enqueue_held_attempt($vid, $ref);
    bc_mobile_svc_json_exit(200, [
        'status' => 'success',
        'reference' => $ref,
        'message' => "Pay to China request recorded ($ref).",
        'request_key' => bc_svc_form_key(null),
        'requests' => $buildPayoutHistory(),
    ]);
}

if ($action === 'submit_stablecoin') {
    $coin = strtoupper(bc_mobile_svc_clean_str($input['currency'] ?? 'USDC', 12));
    $net = strtoupper(bc_mobile_svc_clean_str($input['network'] ?? 'TRC20', 24));
    $addr = bc_mobile_svc_clean_str($input['wallet_address'] ?? '', 180);
    $amt = round((float)($input['amount'] ?? 0), 2);
    if (!in_array($coin, ['USDC', 'USDT'], true) || $addr === '' || $amt <= 0) {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'INVALID_STABLECOIN', 'message' => 'Select USDC or USDT, wallet address, and valid amount.']);
    }
    $payload = [
        'service' => 'klasha_pay_stablecoin',
        'recipient_name' => $coin . ' (' . $net . ')',
        'recipient_account' => $addr,
        'recipient_country' => $net,
        'currency' => $coin,
        'amount_usd' => $amt,
    ];
    $res = bc_svc_request_once($vid, $user, 'intl_transfer', 'klasha', $payload, $reqKey);
    $ref = (string)($res['reference'] ?? '');
    if ($ref === '') {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'SUBMIT_FAILED', 'message' => bc_svc_retry_message($res)]);
    }
    if (empty($res['replayed'])) bc_svc_enqueue_held_attempt($vid, $ref);
    bc_mobile_svc_json_exit(200, [
        'status' => 'success',
        'reference' => $ref,
        'message' => "Stablecoin Pay ($coin/$net) request recorded ($ref).",
        'request_key' => bc_svc_form_key(null),
        'requests' => $buildPayoutHistory(),
    ]);
}

bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'UNKNOWN_ACTION', 'message' => 'Unsupported action']);
