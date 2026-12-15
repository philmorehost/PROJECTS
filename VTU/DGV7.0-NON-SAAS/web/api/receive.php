<?php
require_once __DIR__ . '/../../func/bc-mobile-service-api.php';
require_once __DIR__ . '/../../func/bc-fintech-flutterwave.php';

$ctx = bc_mobile_svc_bootstrap('flutterwave', 'Receive by Invoice');
$vid = (int)$ctx['vendor_id'];
$user = $ctx['user'];
$input = $ctx['input'];
$action = $ctx['action'];

if ($action === 'create') {
    if (function_exists('bc_is_rate_limited') && bc_is_rate_limited('invoice_create', (string)$user['id'], 5, 300)) {
        bc_mobile_svc_json_exit(429, [
            'status' => 'error',
            'code' => 'RATE_LIMITED',
            'message' => 'Please wait a few minutes before generating another invoice.',
        ]);
    }

    $amount = trim((string)($input['amount'] ?? ''));
    $email = trim((string)($input['payer_email'] ?? ''));
    if (!preg_match('/^[0-9]{1,7}(?:\.[0-9]{1,2})?$/D', $amount) || (float)$amount < 1 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        bc_mobile_svc_json_exit(400, [
            'status' => 'error',
            'message' => 'Enter a valid NGN amount (at least 1) and a valid payer email address.',
        ]);
    }

    global $connection_server;
    $ref = 'INV-' . bin2hex(random_bytes(16));
    $unameEsc = mysqli_real_escape_string($connection_server, (string)$user['username']);
    $amtFmt = number_format((float)$amount, 2, '.', '');

    $saved = mysqli_query($connection_server, "INSERT INTO sas_user_payment_checkouts(vendor_id,username,reference,status) VALUES($vid,'$unameEsc','$ref','1')");
    if ($saved) {
        $saved = bc_q(
            "INSERT INTO sas_secure_payment_intents(reference,vendor_id,username,provider,currency,amount) VALUES(?,?,?,'flutterwave','NGN',?)",
            [$ref, $vid, (string)$user['username'], $amtFmt]
        ) === true;
    }
    if (!$saved) {
        bc_mobile_svc_json_exit(500, ['status' => 'error', 'message' => 'Could not record this invoice. Please try again.']);
    }

    $host = function_exists('bc_safe_host') ? bc_safe_host() : (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $response = bc_flw_create_payment_link($vid, [
        'tx_ref' => $ref,
        'amount' => $amtFmt,
        'currency' => 'NGN',
        'redirect_url' => 'https://' . $host . '/web/InvoiceReturn.php',
        'customer' => ['email' => $email],
        'customizations' => ['title' => 'Payment request', 'description' => 'Invoice ' . $ref],
        'meta' => ['vendor_id' => $vid, 'reference' => $ref],
    ]);

    $candidate = $response['json']['data']['link'] ?? '';
    $parts = is_string($candidate) ? parse_url($candidate) : false;
    if (empty($response['ok']) || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !empty($parts['user']) || !empty($parts['pass'])) {
        bc_mobile_svc_json_exit(502, [
            'status' => 'error',
            'message' => 'Could not generate a payment link right now. Contact support or try again later.',
        ]);
    }

    bc_mobile_svc_json_exit(200, [
        'status' => 'success',
        'reference' => $ref,
        'amount' => $amtFmt,
        'payer_email' => $email,
        'payment_link' => $candidate,
        'message' => 'Payment link created. Share only this payment link — never share your PIN, OTP, or password.',
    ]);
}

bc_mobile_svc_json_exit(200, [
    'status' => 'success',
    'currency' => 'NGN',
    'min_amount' => 1,
    'note' => 'Generate a secure NGN payment link and share it with your payer. Funds are credited after payment verification.',
]);
