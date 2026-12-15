<?php
require_once __DIR__ . '/../../func/bc-mobile-service-api.php';
require_once __DIR__ . '/../../func/bc-mobile-fx.php';

$ctx = bc_mobile_svc_bootstrap('', 'Live Currency Converter');
$vid = (int)$ctx['vendor_id'];
$input = $ctx['input'];
$action = $ctx['action'];

$currencies = ['NGN', 'USD', 'GBP', 'EUR', 'GHS', 'ZAR', 'CAD', 'KES', 'AED'];

if ($action === 'quote') {
    $from = strtoupper(bc_mobile_svc_clean_str($input['from'] ?? 'USD', 8));
    $to = strtoupper(bc_mobile_svc_clean_str($input['to'] ?? 'NGN', 8));
    $amountRaw = trim((string)($input['amount'] ?? '1'));
    if (!in_array($from, $currencies, true) || !in_array($to, $currencies, true)) {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'message' => 'Select valid source and target currencies.']);
    }
    if (!is_numeric($amountRaw) || (float)$amountRaw <= 0 || (float)$amountRaw > 1000000000) {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'message' => 'Enter a valid amount greater than zero.']);
    }
    $quote = bc_mobile_live_quote($vid, $from, $to, $amountRaw);
    if (!$quote) {
        bc_mobile_svc_json_exit(503, [
            'status' => 'error',
            'code' => 'RATE_UNAVAILABLE',
            'message' => 'A fresh rate is unavailable right now. No conversion has been made. Try again later.',
        ]);
    }
    bc_mobile_svc_json_exit(200, [
        'status' => 'success',
        'from' => $from,
        'to' => $to,
        'amount' => (float)$amountRaw,
        'rate' => (float)$quote['rate'],
        'result' => (float)$quote['result'],
        'as_of' => (string)$quote['as_of'],
    ]);
}

bc_mobile_svc_json_exit(200, [
    'status' => 'success',
    'currencies' => $currencies,
    'disclaimer' => 'Indicative currency conversion only. This calculator does not exchange or move wallet funds.',
]);
