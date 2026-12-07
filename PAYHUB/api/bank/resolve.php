<?php
// php-version/api/bank/resolve.php
require_once '../../includes/functions.php';

header('Content-Type: application/json');

$apiAuth = authenticate_merchant_api_request(['allow_unverified_live' => true]);
$user = $apiAuth['user'];
$sk = $apiAuth['secret_key'];
$is_test = $apiAuth['is_test'];

$input = get_api_input();

// Support multiple parameter naming variants seen in merchant logs
$account = preg_replace('/\D+/', '', (string)($input['account_number'] ?? $input['account'] ?? $input['accountNumber'] ?? $input['accountnumber'] ?? ''));
$bank = preg_replace('/[^0-9A-Za-z_-]/', '', (string)($input['bank_code'] ?? $input['bank'] ?? $input['bankCode'] ?? $input['bankcode'] ?? ''));

if (strlen($account) !== 10 || $bank === '') {
    http_response_code(400);
    echo json_encode(['status' => false, 'message' => 'Valid 10-digit account number and bank code are required']);
    exit;
}

// Proxy to Paystack with strict URL encoding
if (function_exists('gateway_resolve_account') && function_exists('ensure_provider_schema')) { ensure_provider_schema(); $res = gateway_resolve_account($account, $bank, $is_test); } else { $res = paystack_call("bank/resolve?account_number=" . rawurlencode($account) . "&bank_code=" . rawurlencode($bank), 'GET', [], $is_test); }

if ($res && $res['status']) {
    echo json_encode([
        'status' => true,
        'message' => 'Account resolved successfully',
        'data' => [
            'account_name' => $res['data']['account_name'],
            'account_number' => $res['data']['account_number'],
            'bank_id' => $res['data']['bank_id'] ?? null,
            'bank_code' => $bank
        ]
    ]);
} else {
    http_response_code(422);
    echo json_encode([
        'status' => false,
        'message' => $res['message'] ?? 'Could not resolve account name. Please check the details.'
    ]);
}
