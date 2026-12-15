<?php
// php-version/api/bank/list.php
require_once '../../includes/functions.php';

header('Content-Type: application/json');

$apiAuth = authenticate_merchant_api_request(['allow_unverified_live' => true]);
$sk = $apiAuth['secret_key'];
$is_test = $apiAuth['is_test'];
if (function_exists('gateway_get_banks') && function_exists('ensure_provider_schema')) { ensure_provider_schema(); $res = gateway_get_banks($is_test); } else { $res = paystack_call("bank?currency=NGN", 'GET', [], $is_test); }

if ($res && $res['status']) {
    echo json_encode([
        'status' => true,
        'message' => 'Banks retrieved successfully',
        'data' => $res['data']
    ]);
} else {
    http_response_code(502);
    echo json_encode([
        'status' => false,
        'message' => 'Could not retrieve banks from provider'
    ]);
}
