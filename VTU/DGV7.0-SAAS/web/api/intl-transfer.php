<?php
require_once __DIR__ . '/../../func/bc-mobile-service-api.php';
require_once __DIR__ . '/../../func/bc-fintech-klasha.php';
require_once __DIR__ . '/../../func/bc-fintech-flutterwave.php';
require_once __DIR__ . '/../../func/bc-fintech-ledger.php';

$ctx = bc_mobile_svc_bootstrap('intl_transfer', 'Send Money Abroad');
$vid = (int)$ctx['vendor_id'];
$user = $ctx['user'];
$input = $ctx['input'];
$action = $ctx['action'];
$username = (string)($user['username'] ?? '');
$usernameEsc = mysqli_real_escape_string($connection_server, $username);

@mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_flw_virtual_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NOT NULL,
    username VARCHAR(120) NOT NULL,
    currency VARCHAR(12) NOT NULL,
    account_name VARCHAR(180) NOT NULL,
    account_number VARCHAR(80) NOT NULL,
    bank_name VARCHAR(150) NOT NULL,
    order_ref VARCHAR(160) NOT NULL DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_flw_va (vendor_id, username, currency, account_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$provider = bc_service_route_provider($vid, 'intl_transfer');
$providerLabel = $provider !== '' ? (string)$ctx['vendor_brand'] : 'Unavailable';
$serviceMap = bc_service_route_services($vid, 'intl_transfer', $provider);
$allowedCurrencies = ['USD', 'GBP', 'EUR', 'CNY', 'CAD', 'AUD', 'AED', 'GHS', 'KES', 'USDC', 'RLUSD', 'USDT'];
$supportedVaCurrencies = ['NGN', 'GHS', 'KES', 'EGP'];
$stablecoinNetworks = ['XRPL', 'ERC20', 'TRC20', 'BEP20', 'SOL'];
$rlusdEnabled = function_exists('bc_fintech_provider_asset_enabled')
    ? bc_fintech_provider_asset_enabled($vid, 'flutterwave', 'RLUSD')
    : false;

$extraServices = [
    'global_transfer' => 'Global Transfers',
    'stablecoins' => 'Stablecoin Transfers (USDC / RLUSD)',
    'invoices' => 'Invoices',
    'payment_links' => 'Payment Links',
    'payment_plans' => 'Payment Plans',
    'bill_payment' => 'Cross-Border Bills',
    'fixed_va' => 'Fixed Virtual Accounts',
    'pos' => 'POS Terminals',
];

$buildServices = static function () use ($serviceMap, $extraServices): array {
    $seen = [];
    $list = [];
    foreach ($serviceMap as $slug => $meta) {
        $label = is_array($meta) ? (string)($meta['label'] ?? $slug) : (string)$meta;
        $list[] = ['slug' => (string)$slug, 'label' => $label, 'badge' => 'NEW'];
        $seen[(string)$slug] = true;
    }
    foreach ($extraServices as $slug => $label) {
        if (!isset($seen[$slug])) {
            $list[] = ['slug' => $slug, 'label' => $label, 'badge' => 'NEW'];
        }
    }
    return $list;
};

$buildBalances = static function () use ($vid, $username): array {
    $ngn = (float)(bc_fintech_ledger_balance($vid, $username, 'NGN') ?? 0);
    $usd = (float)(bc_fintech_ledger_balance($vid, $username, 'USD') ?? 0);
    $usdc = (float)(bc_fintech_ledger_balance($vid, $username, 'USDC') ?? 0);
    return [
        'NGN' => number_format($ngn, 2, '.', ''),
        'USD' => number_format($usd, 2, '.', ''),
        'GBP' => '0.00',
        'EUR' => '0.00',
        'USDC' => number_format($usdc, 2, '.', ''),
        'RLUSD' => '0.00',
    ];
};

$buildVirtualAccounts = static function () use ($connection_server, $vid, $usernameEsc): array {
    $vas = [];
    $q = @mysqli_query($connection_server, "SELECT currency, account_name, account_number, bank_name, order_ref, created_at FROM sas_flw_virtual_accounts WHERE vendor_id='$vid' AND username='$usernameEsc' ORDER BY id DESC");
    if ($q) {
        while ($r = mysqli_fetch_assoc($q)) {
            $vas[] = [
                'currency' => (string)$r['currency'],
                'account_name' => (string)$r['account_name'],
                'account_number' => (string)$r['account_number'],
                'bank_name' => (string)$r['bank_name'],
                'reference' => (string)$r['order_ref'],
                'created_at' => (string)$r['created_at'],
            ];
        }
    }
    return $vas;
};

$buildHistory = static function () use ($vid, $user, $ctx): array {
    $rows = bc_svc_requests_for_user($vid, (int)$user['id'], 'intl_transfer');
    return bc_mobile_svc_format_history($rows, static function (array $p): string {
        $amt = number_format((float)($p['amount_usd'] ?? 0), 2);
        $cur = (string)($p['currency'] ?? 'USD');
        $rcp = (string)($p['recipient_name'] ?? 'Recipient');
        $ctry = (string)($p['recipient_country'] ?? '');
        return '$' . $amt . ' -> ' . $cur . ' · ' . $rcp . ($ctry !== '' ? ' (' . $ctry . ')' : '');
    }, (string)$ctx['vendor_brand']);
};

if ($action === 'info') {
    bc_mobile_svc_json_exit(200, [
        'status' => 'success',
        'service' => 'intl_transfer',
        'provider_label' => $providerLabel,
        'route_snapshot' => $provider,
        'routing_available' => $provider !== '' && !empty($serviceMap),
        'rlusd_enabled' => $rlusdEnabled,
        'balances' => $buildBalances(),
        'services' => $buildServices(),
        'currencies' => $allowedCurrencies,
        'va_currencies' => $supportedVaCurrencies,
        'networks' => $stablecoinNetworks,
        'virtual_accounts' => $buildVirtualAccounts(),
        'request_key' => bc_svc_form_key(null),
        'kyc_required' => $ctx['kyc_required'],
        'pin_required' => $ctx['pin_required'],
        'requests' => $buildHistory(),
    ]);
}

if ($action === 'quote') {
    if (function_exists('bc_is_rate_limited') && bc_is_rate_limited('mobile_intl_quote', (string)$user['id'], 20, 60)) {
        bc_mobile_svc_json_exit(429, ['status' => 'error', 'code' => 'RATE_LIMITED', 'message' => 'Too many quote requests.']);
    }
    $amountUsd = (float)($input['amount_usd'] ?? 0);
    $currency = strtoupper(bc_mobile_svc_clean_str($input['currency'] ?? 'USD', 8));
    if (!in_array($currency, $allowedCurrencies, true) || !is_finite($amountUsd) || $amountUsd <= 0 || $amountUsd > 1000000) {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'INVALID_QUOTE_INPUT', 'message' => 'Enter a valid USD amount and currency.']);
    }
    $quoteNote = 'Indicative quote is confirmed during settlement review.';
    if (in_array($currency, ['USDC', 'RLUSD', 'USDT'], true)) {
        $quoteNote = 'Indicative 1:1 USD stablecoin settlement: $' . number_format($amountUsd, 2) . ' ≈ ' . number_format($amountUsd, 2) . ' ' . $currency;
    } elseif ($provider === 'klasha' && function_exists('bc_klasha_fx_quote')) {
        $q = bc_klasha_fx_quote($vid, [
            'sourceCurrency' => 'USD',
            'sourceAmount' => number_format($amountUsd, 2, '.', ''),
            'destinationCurrency' => $currency,
            'mode' => 'SOURCE',
        ]);
        $qd = (isset($q['json']['data']) && is_array($q['json']['data'])) ? $q['json']['data'] : [];
        if (!empty($q['ok']) && isset($qd['destinationAmount']) && is_numeric($qd['destinationAmount'])) {
            $quoteNote = 'Indicative live quote: $' . number_format($amountUsd, 2) . ' ≈ ' . number_format((float)$qd['destinationAmount'], 2) . ' ' . $currency;
        }
    } elseif ($provider === 'flutterwave' && function_exists('bc_flw_endpoint')) {
        $q = bc_flw_endpoint($vid, 'transfer_rates', 'GET', [
            'source_currency' => 'USD',
            'destination_currency' => $currency,
            'amount' => $amountUsd,
        ]);
        $qd = (isset($q['json']['data']) && is_array($q['json']['data'])) ? $q['json']['data'] : [];
        if (!empty($q['ok']) && isset($qd['rate']) && is_numeric($qd['rate'])) {
            $quoteNote = 'Indicative live rate: 1 USD = ' . $qd['rate'] . ' ' . $currency;
        }
    }
    bc_mobile_svc_json_exit(200, ['status' => 'success', 'quote_note' => $quoteNote]);
}

if ($action === 'create_va') {
    bc_mobile_svc_require_submit_guards($ctx, 'intl_transfer', $provider);
    $vaCur = strtoupper(bc_mobile_svc_clean_str($input['currency'] ?? 'NGN', 8));
    $vaBvn = bc_mobile_svc_clean_str($input['bvn'] ?? '', 24);
    if (!in_array($vaCur, $supportedVaCurrencies, true)) {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'INVALID_CURRENCY', 'message' => 'Select NGN, GHS, KES, or EGP. USD, GBP, and EUR virtual accounts are not issued on this rail.']);
    }
    if ($vaCur === 'NGN' && !preg_match('/^\d{11}$/', $vaBvn)) {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'INVALID_BVN', 'message' => 'Enter a valid 11-digit BVN to provision a permanent NGN virtual account.']);
    }
    $vaFirst = trim((string)($user['firstname'] ?? ''));
    $vaLast = trim((string)($user['lastname'] ?? ''));
    if ($vaFirst === '') $vaFirst = $username !== '' ? $username : 'Customer';
    if ($vaLast === '') $vaLast = 'User';
    $vaNarration = substr(trim($vaFirst . ' ' . $vaLast), 0, 35);
    $vaPayload = [
        'email' => (string)($user['email'] ?? ''),
        'is_permanent' => true,
        'tx_ref' => 'INTLVA-' . strtoupper(bin2hex(random_bytes(5))),
        'currency' => $vaCur,
        'firstname' => $vaFirst,
        'lastname' => $vaLast,
        'narration' => $vaNarration,
    ];
    if ($vaCur === 'NGN' && $vaBvn !== '') {
        $vaPayload['bvn'] = $vaBvn;
    }
    $vaPhone = trim((string)($user['phone_number'] ?? ''));
    if ($vaPhone !== '') {
        $vaPayload['phonenumber'] = $vaPhone;
    }
    $res = function_exists('bc_flw_create_virtual_account')
        ? bc_flw_create_virtual_account($vid, $vaPayload)
        : (function_exists('bc_flw_endpoint') ? bc_flw_endpoint($vid, 'virtual_accounts', 'POST', $vaPayload) : ['ok' => false, 'error' => 'Unavailable']);
    $d = is_array($res['json']['data'] ?? null) ? $res['json']['data'] : [];
    $acctNo = trim((string)($d['account_number'] ?? ''));
    $bankName = trim((string)($d['bank_name'] ?? ($vaCur . ' Virtual Bank')));
    $acctName = trim((string)($d['account_name'] ?? ($vaFirst . ' ' . $vaLast)));
    $orderRef = trim((string)($d['order_ref'] ?? ('VA-' . strtoupper(bin2hex(random_bytes(4))))));
    if (!empty($res['ok']) && $acctNo !== '') {
        $cEsc = mysqli_real_escape_string($connection_server, $vaCur);
        $anEsc = mysqli_real_escape_string($connection_server, $acctName);
        $numEsc = mysqli_real_escape_string($connection_server, $acctNo);
        $bnEsc = mysqli_real_escape_string($connection_server, $bankName);
        $orEsc = mysqli_real_escape_string($connection_server, $orderRef);
        @mysqli_query($connection_server, "INSERT IGNORE INTO sas_flw_virtual_accounts (vendor_id, username, currency, account_name, account_number, bank_name, order_ref)
            VALUES ($vid, '$usernameEsc', '$cEsc', '$anEsc', '$numEsc', '$bnEsc', '$orEsc')");
        bc_mobile_svc_json_exit(200, [
            'status' => 'success',
            'message' => "$vaCur virtual account created: $bankName — $acctNo.",
            'virtual_accounts' => $buildVirtualAccounts(),
        ]);
    }
    bc_mobile_svc_json_exit(400, [
        'status' => 'error',
        'code' => 'VA_CREATE_FAILED',
        'message' => (string)($res['json']['message'] ?? $res['error'] ?? 'Could not issue fixed virtual account right now.'),
    ]);
}

if ($action === 'submit') {
    bc_mobile_svc_require_submit_guards($ctx, 'intl_transfer', $provider);

    $serviceSlug = bc_mobile_svc_clean_str($input['service'] ?? 'global_transfer', 48);
    $currency = strtoupper(bc_mobile_svc_clean_str($input['currency'] ?? 'USD', 8));
    $network = strtoupper(bc_mobile_svc_clean_str($input['network'] ?? '', 24));
    $amountUsd = round((float)($input['amount_usd'] ?? 0), 2);
    $recipientName = bc_mobile_svc_clean_str($input['recipient_name'] ?? '', 120);
    $recipientCountry = bc_mobile_svc_clean_str($input['recipient_country'] ?? '', 80);
    $recipientAccount = bc_mobile_svc_clean_str($input['recipient_account'] ?? '', 120);

    $validSlugs = array_merge(array_keys($serviceMap), array_keys($extraServices));
    if (!in_array($serviceSlug, $validSlugs, true)) {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'INVALID_SERVICE', 'message' => 'Select a valid transfer corridor.']);
    }
    if (!in_array($currency, $allowedCurrencies, true)) {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'INVALID_CURRENCY', 'message' => 'Unsupported destination currency.']);
    }
    if (!is_finite($amountUsd) || $amountUsd < 1 || $amountUsd > 1000000) {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'INVALID_AMOUNT', 'message' => 'Amount must be between $1 and $1,000,000 USD.']);
    }
    if ($recipientName === '' || $recipientCountry === '' || $recipientAccount === '') {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'MISSING_RECIPIENT', 'message' => 'Recipient name, country/network, and account/IBAN/wallet address are required.']);
    }

    $payload = [
        'recipient_name' => $recipientName,
        'recipient_country' => $network !== '' ? ($recipientCountry . ' · ' . $network) : $recipientCountry,
        'recipient_account' => $recipientAccount,
        'currency' => $currency,
        'network' => $network,
        'amount_usd' => $amountUsd,
        'service' => $serviceSlug,
    ];
    $reqKey = bc_svc_form_key($input['request_key'] ?? null);
    $svcResult = bc_svc_request_once($vid, $user, 'intl_transfer', $provider, $payload, $reqKey);
    $ref = (string)($svcResult['reference'] ?? '');
    if ($ref === '') {
        bc_mobile_svc_json_exit(400, [
            'status' => 'error',
            'code' => 'SUBMIT_FAILED',
            'message' => bc_svc_retry_message($svcResult),
        ]);
    }
    if (empty($svcResult['replayed'])) {
        bc_svc_enqueue_held_attempt($vid, $ref);
        if (function_exists('bc_sec_audit')) {
            bc_sec_audit($vid, 'user', (string)$user['username'], 'mobile_intl_transfer_submit', $ref, $currency . ' ' . $amountUsd);
        }
    }

    $msg = !empty($svcResult['replayed'])
        ? "Existing transfer request recovered ($ref). No duplicate request was created."
        : "Transfer request received ($ref). This records a settlement review request; no wallet debit has occurred yet.";

    bc_mobile_svc_json_exit(200, [
        'status' => 'success',
        'reference' => $ref,
        'replayed' => !empty($svcResult['replayed']),
        'message' => $msg,
        'request_key' => bc_svc_form_key(null),
        'requests' => $buildHistory(),
    ]);
}

bc_mobile_svc_json_exit(400, ['status' => 'error', 'code' => 'UNKNOWN_ACTION', 'message' => 'Unsupported action']);
