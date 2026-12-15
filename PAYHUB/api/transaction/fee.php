<?php
// php-version/api/transaction/fee.php
require_once '../../includes/functions.php';

header('Content-Type: application/json');

// Allow authenticated requests or unauthenticated estimates using platform defaults
$user = null;
try {
    $apiAuth = authenticate_merchant_api_request([
        'allow_unverified_live' => true,
        'allow_security_setup_pending' => true,
    ]);
    $user = $apiAuth['user'] ?? null;
} catch (\Throwable $e) {
    // Fall back to unauthenticated public fee estimate
    $user = null;
}

$input = array_merge($_GET, get_api_input());

$rawAmount = is_numeric($input['amount'] ?? null) ? (float)$input['amount'] : (is_numeric($input['amount_kobo'] ?? null) ? (float)$input['amount_kobo'] / 100 : 0);
$amountUnit = strtolower(trim((string)($input['amount_unit'] ?? ($input['currency_unit'] ?? ''))));
$amount = in_array($amountUnit, ['kobo', 'minor'], true) ? round($rawAmount / 100, 2) : round($rawAmount, 2);

if ($amount <= 0) {
    http_response_code(400);
    echo json_encode(['status' => false, 'message' => 'Invalid or missing amount']);
    exit;
}

$channel = sanitize($input['channel'] ?? 'card');
$currency = strtoupper(sanitize($input['currency'] ?? 'NGN'));
$isInternational = !empty($input['is_international']) || in_array(strtolower((string)($input['international'] ?? '')), ['1', 'true', 'yes'], true);

$userId = $user ? (int) $user['id'] : null;
$fee = calculate_fees($amount, $isInternational, $userId, null, $channel);
$total = round($amount + $fee, 2);
$settled = round(max(0.0, $amount - $fee), 2);

echo json_encode([
    'status' => true,
    'message' => 'PayHub fee calculated',
    'data' => [
        'amount' => $amount,
        'amount_kobo' => to_minor_units($amount),
        'fee' => $fee,
        'fee_kobo' => to_minor_units($fee),
        'total' => $total,
        'total_kobo' => to_minor_units($total),
        'settled' => $settled,
        'settled_kobo' => to_minor_units($settled),
        'currency' => $currency,
        'channel' => $channel,
        'is_international' => $isInternational,
    ]
]);
