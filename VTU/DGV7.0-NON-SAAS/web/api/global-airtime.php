<?php
/**
 * Mobile App & Developer API endpoint for Global Airtime (International Mobile Top-Up).
 *
 * Security model:
 *   - POST JSON (or POST form) with `api_key` or `app_token` / Authorization Bearer.
 *   - Validates active vendor, active non-blocked user, IP/account lockouts, and service control (`intl_airtime`).
 *   - For external Developer API calls (`!$is_app`), requires approved `api_status == 1`.
 *   - For `purchase`/`submit`: enforces rate limiting, KYC (if enabled), Transaction PIN (for mobile app or
 *     vendor-enforced PIN), optional `route_snapshot` match, `request_key` idempotency lock, server-side
 *     catalog & quote verification, atomic wallet debit via chargeUser(), and auto-refund on failure.
 */
require_once __DIR__ . '/../../func/bc-vtu-runtime.php';
bc_vtu_guard_hop();
require_once __DIR__ . '/../../func/bc-secure-session.php';
bc_secure_session_start();

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Accept, Authorization, X-Requested-With, X-App-Source");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'code' => 'METHOD_NOT_ALLOWED', 'message' => 'POST required']);
    exit;
}

require_once __DIR__ . '/../../func/bc-connect.php';
require_once __DIR__ . '/../../func/bc-intl-airtime.php';
if (is_file(__DIR__ . '/../../func/bc-stepup.php')) {
    require_once __DIR__ . '/../../func/bc-stepup.php';
}
if (is_file(__DIR__ . '/../../func/bc-service-request-idempotency.php')) {
    require_once __DIR__ . '/../../func/bc-service-request-idempotency.php';
}

$rawBody = @file_get_contents('php://input');
$input = (is_string($rawBody) && $rawBody !== '') ? json_decode($rawBody, true) : null;
if (!is_array($input) || empty($input)) {
    $input = $_POST;
}
if (!is_array($input)) {
    $input = [];
}

$vendor_id = (int)resolveVendorID();
if ($vendor_id <= 0) {
    http_response_code(404);
    echo json_encode(['status' => 'error', 'code' => 'VENDOR_NOT_FOUND', 'message' => 'Vendor not found or inactive']);
    exit;
}

$vq = mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='$vendor_id' AND status=1 LIMIT 1");
$vendor = $vq ? mysqli_fetch_assoc($vq) : null;
if (!$vendor) {
    http_response_code(404);
    echo json_encode(['status' => 'error', 'code' => 'VENDOR_NOT_FOUND', 'message' => 'Vendor not found or inactive']);
    exit;
}

$rawCred = trim(strip_tags((string)($input['api_key'] ?? ($input['app_token'] ?? ''))));
$apiKey = mysqli_real_escape_string($connection_server, bc_fintech_api_credential($rawCred, $vendor_id));
if ($apiKey === '') {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'code' => 'AUTH_REQUIRED', 'message' => 'API key or app token is required']);
    exit;
}

$uq = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE vendor_id='$vendor_id' AND api_key='$apiKey' LIMIT 1");
$user = $uq ? mysqli_fetch_assoc($uq) : null;
if (!$user || (int)($user['status'] ?? 0) !== 1 || !empty($user['is_blocked'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'code' => 'AUTH_INVALID', 'message' => 'Invalid credentials or suspended account']);
    exit;
}

$is_app = function_exists('bc_api_is_app_session')
    ? bc_api_is_app_session(false)
    : (($GLOBALS['bc_api_auth_mode'] ?? 'api_key') === 'app_token');

if (!$is_app && (int)($user['api_status'] ?? 0) !== 1) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'code' => 'API_NOT_APPROVED', 'message' => 'Developer API access is not enabled for this account']);
    exit;
}

if ($is_app && function_exists('bc_fintech_mobile_app_allowed') && !bc_fintech_mobile_app_allowed($user)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'code' => 'APP_ACCESS_DENIED', 'message' => 'Please sign in with an active personal account.']);
    exit;
}

if (!$is_app && function_exists('bc_api_key_is_expired') && bc_api_key_is_expired($user)) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'code' => 'API_KEY_EXPIRED', 'message' => 'Your API key has expired. Please regenerate or sign in again.']);
    exit;
}

$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
if ((function_exists('isIPBlocked') && isIPBlocked($ip, $vendor_id))
    || (function_exists('isAccountLocked') && isAccountLocked((string)$user['username'], $vendor_id))) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'code' => 'ACCOUNT_RESTRICTED', 'message' => 'Account access is restricted.']);
    exit;
}

if (function_exists('isServiceEnabled') && !isServiceEnabled('intl_airtime', $vendor_id)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'code' => 'SERVICE_DISABLED', 'message' => 'Global Airtime is currently disabled on this platform.']);
    exit;
}

// Bind user & vendor into globals for chargeUser / alterTransaction / requireTransactionPin
$GLOBALS['get_logged_user_details'] = $user;
$GLOBALS['get_vendor_details'] = $vendor;
$_SESSION['user_session'] = $user['username'];

$account_level = (int)($user['account_level'] ?? 1);
$active_provider = bc_intl_airtime_active_provider($connection_server, $vendor_id);
$provider_cfg = bc_intl_airtime_get_provider_config($connection_server, $vendor_id, $active_provider);
$providers_meta = bc_intl_airtime_providers();
$active_meta = $providers_meta[$active_provider] ?? $providers_meta['vtpass'];
$sample_quote = bc_intl_airtime_calculate_quote($provider_cfg, 10000.0, null, $account_level);
$tier_label = $account_level >= 3 ? 'Business' : 'Personal';

$action = strtolower(trim(strip_tags((string)($input['action'] ?? 'info'))));
if ($action === '') {
    $action = 'info';
}

$build_history = static function () use ($connection_server, $vendor_id, $user): array {
    $rows = [];
    $uname_e = mysqli_real_escape_string($connection_server, (string)$user['username']);
    $q = @mysqli_query($connection_server, "SELECT reference, product_unique_id, type_alternative, discounted_amount, status, date FROM sas_transactions WHERE vendor_id='$vendor_id' AND username='$uname_e' AND type_alternative LIKE '%Global Airtime%' ORDER BY id DESC LIMIT 15");
    if ($q) {
        while ($r = mysqli_fetch_assoc($q)) {
            $st = (int)($r['status'] ?? 0);
            $rows[] = [
                'reference' => (string)$r['reference'],
                'recipient' => (string)$r['product_unique_id'],
                'summary' => (string)$r['type_alternative'] . ' · ₦' . number_format((float)$r['discounted_amount'], 2),
                'amount_ngn' => (float)$r['discounted_amount'],
                'status' => $st === 1 ? 'successful' : ($st === 2 ? 'pending' : 'failed'),
                'created_at' => (string)($r['date'] ?? ''),
            ];
        }
    }
    return $rows;
};

if ($action === 'info') {
    $countries_res = bc_intl_airtime_fetch_countries($connection_server, $vendor_id);
    $ga_brand = bc_intl_airtime_service_branding($connection_server, $vendor_id, $active_provider);
    $kyc_required = function_exists('isKYCEnforced') && isKYCEnforced($vendor_id) && (int)($user['kyc_status'] ?? 0) !== 2;
    $pin_required = $is_app || ((int)($vendor['force_security_pin'] ?? 0) === 1);
    $req_key = function_exists('bc_svc_form_key') ? bc_svc_form_key(null) : bin2hex(random_bytes(12));

    unset($_SESSION['user_session']);
    echo json_encode([
        'status' => 'success',
        'service' => 'intl_airtime',
        'service_title' => $ga_brand['title'],
        'has_giftcards' => !empty($ga_brand['has_giftcards']),
        'route_snapshot' => $active_provider,
        'coverage' => $active_meta['coverage'],
        'tier' => $tier_label,
        'discount_pct' => (float)$sample_quote['user_discount_pct'],
        'discount_label' => bc_intl_airtime_format_discount_label((float)$sample_quote['user_discount_pct'], $tier_label),
        'kyc_required' => $kyc_required,
        'pin_required' => $pin_required,
        'request_key' => $req_key,
        'countries' => $countries_res['countries'] ?? [],
        'countries_ok' => !empty($countries_res['ok']),
        'countries_error' => (string)($countries_res['error'] ?? ''),
        'requests' => $build_history(),
    ]);
    exit;
}

if ($action === 'countries') {
    $res = bc_intl_airtime_fetch_countries($connection_server, $vendor_id);
    unset($_SESSION['user_session']);
    echo json_encode([
        'status' => !empty($res['ok']) ? 'success' : 'error',
        'route_snapshot' => $active_provider,
        'countries' => $res['countries'] ?? [],
        'message' => (string)($res['error'] ?? ''),
    ]);
    exit;
}

if ($action === 'operators') {
    $country = strtoupper(trim(strip_tags((string)($input['country'] ?? ''))));
    if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
        unset($_SESSION['user_session']);
        http_response_code(400);
        echo json_encode(['status' => 'error', 'code' => 'INVALID_COUNTRY', 'message' => 'Provide a valid 2-letter country ISO code.']);
        exit;
    }
    $res = bc_intl_airtime_fetch_operators($connection_server, $vendor_id, $country);
    unset($_SESSION['user_session']);
    echo json_encode([
        'status' => !empty($res['ok']) ? 'success' : 'error',
        'country' => $country,
        'operators' => $res['operators'] ?? [],
        'message' => (string)($res['error'] ?? ''),
    ]);
    exit;
}

if ($action === 'products') {
    $country = strtoupper(trim(strip_tags((string)($input['country'] ?? ''))));
    $operator = trim(strip_tags((string)($input['operator'] ?? '')));
    if (preg_match('/^[A-Z]{2}$/', $country) !== 1 || $operator === '') {
        unset($_SESSION['user_session']);
        http_response_code(400);
        echo json_encode(['status' => 'error', 'code' => 'INVALID_PARAMS', 'message' => 'Valid country code and operator are required.']);
        exit;
    }
    $res = bc_intl_airtime_fetch_products($connection_server, $vendor_id, $country, $operator, $account_level);
    unset($_SESSION['user_session']);
    echo json_encode([
        'status' => !empty($res['ok']) ? 'success' : 'error',
        'country' => $country,
        'operator' => $operator,
        'packages' => $res['packages'] ?? [],
        'message' => (string)($res['error'] ?? ''),
    ]);
    exit;
}

if ($action === 'quote') {
    $face_ngn = (float)($input['face_ngn'] ?? 0);
    if ($face_ngn <= 0) {
        unset($_SESSION['user_session']);
        http_response_code(400);
        echo json_encode(['status' => 'error', 'code' => 'INVALID_AMOUNT', 'message' => 'face_ngn must be greater than 0.']);
        exit;
    }
    $live_comm = (isset($input['live_commission']) && $input['live_commission'] !== '') ? (float)$input['live_commission'] : null;
    $quote = bc_intl_airtime_calculate_quote($provider_cfg, $face_ngn, $live_comm, $account_level);
    unset($_SESSION['user_session']);
    echo json_encode(['status' => 'success', 'quote' => $quote]);
    exit;
}

if (in_array($action, ['purchase', 'submit'], true)) {
    if (function_exists('bc_is_rate_limited') && bc_is_rate_limited('intl_airtime_buy', (string)$user['id'], 10, 60)) {
        unset($_SESSION['user_session']);
        http_response_code(429);
        echo json_encode(['status' => 'error', 'code' => 'RATE_LIMITED', 'message' => 'Too many requests. Please wait a minute before trying again.']);
        exit;
    }

    if (function_exists('isKYCEnforced') && isKYCEnforced($vendor_id) && (int)($user['kyc_status'] ?? 0) !== 2) {
        unset($_SESSION['user_session']);
        http_response_code(403);
        echo json_encode(['status' => 'error', 'code' => 'KYC_REQUIRED', 'message' => 'Please complete KYC verification first.']);
        exit;
    }

    // Enforce Transaction PIN for mobile app sessions or explicit user-scoped API callers.
    // External Business Developer API / reseller callers (api_status=1) are exempt like airtime/data/exam.
    $pin_enforced = $is_app || !empty($GLOBALS['pin_required_for_api_purchase']);
    if ($pin_enforced) {
        $pin_err = '';
        $pin_vendor = $vendor;
        $pin_vendor['force_security_pin'] = 1;
        if (!requireTransactionPin($pin_vendor, $user, $input, $pin_err)) {
            unset($_SESSION['user_session']);
            http_response_code(403);
            echo json_encode(['status' => 'error', 'code' => 'PIN_REQUIRED', 'message' => $pin_err ?: 'Invalid transaction PIN.']);
            exit;
        }
    }

    $snapshot = trim(strip_tags((string)($input['route_snapshot'] ?? '')));
    if ($snapshot !== '' && !hash_equals($active_provider, $snapshot)) {
        unset($_SESSION['user_session']);
        http_response_code(409);
        echo json_encode(['status' => 'error', 'code' => 'ROUTE_CHANGED', 'message' => 'Provider route updated. Please refresh this screen and retry.']);
        exit;
    }

    // Idempotency protection against mobile double-tap / retry double-spend
    $request_key = trim(strip_tags((string)($input['request_key'] ?? '')));
    $idem_file = '';
    if ($request_key !== '') {
        if (preg_match('/^[a-zA-Z0-9_\-]{8,80}$/', $request_key) !== 1) {
            unset($_SESSION['user_session']);
            http_response_code(400);
            echo json_encode(['status' => 'error', 'code' => 'INVALID_REQUEST_KEY', 'message' => 'Invalid idempotency request_key.']);
            exit;
        }
        $idem_dir = sys_get_temp_dir() . '/bc_intl_airtime_idem';
        if (!is_dir($idem_dir)) {
            @mkdir($idem_dir, 0755, true);
        }
        $idem_file = $idem_dir . '/' . md5($vendor_id . '_' . $user['id'] . '_' . $request_key) . '.json';
        if (is_file($idem_file) && (time() - @filemtime($idem_file)) < 900) {
            $prev = json_decode((string)@file_get_contents($idem_file), true);
            if (is_array($prev)) {
                $prev['replayed'] = true;
                unset($_SESSION['user_session']);
                echo json_encode($prev);
                exit;
            }
        }
        // Create lock marker immediately
        @file_put_contents($idem_file, json_encode(['status' => 'pending', 'message' => 'Order already in progress.']));
    }

    $country = strtoupper(trim(strip_tags((string)($input['country'] ?? ($input['country_code'] ?? '')))));
    $country_name = trim(strip_tags((string)($input['country_name'] ?? $country)));
    $operator_key = trim(strip_tags((string)($input['operator'] ?? ($input['operator_key'] ?? ''))));
    $operator_name = trim(strip_tags((string)($input['operator_name'] ?? $operator_key)));
    $variation_code = trim(strip_tags((string)($input['variation_code'] ?? '')));
    $custom_send_amount = (float)($input['send_amount'] ?? ($input['amount'] ?? 0));
    $phone = preg_replace('/[^0-9]/', '', (string)($input['phone'] ?? ($input['phone_no'] ?? ($input['recipient_phone'] ?? ''))));

    if (preg_match('/^[A-Z]{2}$/', $country) !== 1 || $operator_key === '' || $variation_code === '' || strlen($phone) < 7 || strlen($phone) > 16) {
        if ($idem_file !== '') @unlink($idem_file);
        unset($_SESSION['user_session']);
        http_response_code(400);
        echo json_encode(['status' => 'error', 'code' => 'INVALID_INPUT', 'message' => 'Valid country, operator, variation_code, and international phone number (7–16 digits) are required.']);
        exit;
    }

    // Re-fetch & verify package server-side (never trust client price)
    $prod_res = bc_intl_airtime_fetch_products($connection_server, $vendor_id, $country, $operator_key, $account_level);
    $selected_pkg = null;
    if (!empty($prod_res['ok']) && !empty($prod_res['packages'])) {
        foreach ($prod_res['packages'] as $p) {
            if ((string)$p['variation_code'] === $variation_code || (string)$p['id'] === $variation_code) {
                $selected_pkg = $p;
                break;
            }
        }
    }

    if (!$selected_pkg) {
        if ($idem_file !== '') @unlink($idem_file);
        unset($_SESSION['user_session']);
        http_response_code(400);
        echo json_encode(['status' => 'error', 'code' => 'PACKAGE_NOT_FOUND', 'message' => 'Selected package could not be verified with the upstream provider.']);
        exit;
    }

    if (($selected_pkg['type'] ?? 'fixed') === 'range') {
        $min_s = (float)($selected_pkg['min_send'] ?? 1);
        $max_s = (float)($selected_pkg['max_send'] ?? 500);
        if (!is_finite($custom_send_amount) || $custom_send_amount < $min_s || $custom_send_amount > $max_s) {
            if ($idem_file !== '') @unlink($idem_file);
            unset($_SESSION['user_session']);
            http_response_code(400);
            echo json_encode(['status' => 'error', 'code' => 'AMOUNT_OUT_OF_RANGE', 'message' => "Send amount must be between {$min_s} and {$max_s} {$selected_pkg['send_currency']}."]);
            exit;
        }
        $unit_ngn = (float)($selected_pkg['unit_ngn_rate'] ?? 1);
        $face_ngn = round($custom_send_amount * $unit_ngn, 2);
        $send_amount = $custom_send_amount;
    } else {
        $send_amount = (float)($selected_pkg['face_send'] ?? 0);
        $face_ngn = (float)($selected_pkg['face_ngn'] ?? 0);
    }

    $live_comm = (isset($selected_pkg['live_commission_pct']) && $selected_pkg['live_commission_pct'] !== null)
        ? (float)$selected_pkg['live_commission_pct']
        : null;
    $quote = bc_intl_airtime_calculate_quote($provider_cfg, $face_ngn, $live_comm, $account_level);
    $charge_ngn = (float)$quote['user_ngn'];

    if ($charge_ngn <= 0 || $face_ngn <= 0) {
        if ($idem_file !== '') @unlink($idem_file);
        unset($_SESSION['user_session']);
        http_response_code(400);
        echo json_encode(['status' => 'error', 'code' => 'INVALID_QUOTE', 'message' => 'Unable to compute a valid NGN charge for this package.']);
        exit;
    }

    $balance = (float)userBalance(1);
    if ($balance < $charge_ngn) {
        if ($idem_file !== '') @unlink($idem_file);
        unset($_SESSION['user_session']);
        http_response_code(402);
        echo json_encode([
            'status' => 'error',
            'code' => 'INSUFFICIENT_BALANCE',
            'message' => 'Insufficient wallet balance. Required: ₦' . number_format($charge_ngn, 2) . ', Available: ₦' . number_format($balance, 2),
        ]);
        exit;
    }

    $reference = 'GA' . date('YmdHis') . substr(str_shuffle('1234567890'), 0, 5);
    $mode = $is_app ? 'APP' : 'API';
    $type_alternative = 'Global Airtime (' . $country . ' - ' . $operator_name . ')';
    $desc = "Global Airtime top-up for +{$phone} ({$country_name} · {$operator_name})";

    $debit = chargeUser("debit", '+' . $phone, $type_alternative, $reference, "", $face_ngn, $charge_ngn, $desc, $mode, $_SERVER["HTTP_HOST"] ?? '', 3);
    if ($debit !== 'success') {
        if ($idem_file !== '') @unlink($idem_file);
        unset($_SESSION['user_session']);
        http_response_code(500);
        echo json_encode(['status' => 'error', 'code' => 'DEBIT_FAILED', 'message' => 'Unable to debit wallet. Please try again.']);
        exit;
    }

    $result = bc_intl_airtime_purchase($connection_server, $vendor_id, [
        'provider' => $active_provider,
        'phone' => $phone,
        'country' => $country,
        'operator_id' => $selected_pkg['operator_id'],
        'operator_key' => $selected_pkg['operator_key'] ?? $operator_key,
        'product_type_id' => $selected_pkg['product_type_id'] ?? '1',
        'variation_code' => $selected_pkg['variation_code'],
        'send_amount' => $send_amount,
        'reference' => $reference,
        'email' => $user['email'] ?? 'support@example.com',
    ]);

    $next_req_key = function_exists('bc_svc_form_key') ? bc_svc_form_key(null) : bin2hex(random_bytes(12));

    if ($result['status'] === 'successful') {
        alterTransaction($reference, 'status', 1);
        alterTransaction($reference, 'api_reference', (string)($result['reference'] ?? ''));
        alterTransaction($reference, 'description', $desc . ' | ' . ($result['description'] ?? 'Delivered'));
        $resp_payload = [
            'status' => 'success',
            'api_status' => 'successful',
            'reference' => $reference,
            'ref' => $reference,
            'provider_ref' => (string)($result['reference'] ?? ''),
            'charged_ngn' => $charge_ngn,
            'face_ngn' => $face_ngn,
            'discount_pct' => (float)$quote['user_discount_pct'],
            'message' => "Global Airtime delivered to +{$phone}! Charged: ₦" . number_format($charge_ngn, 2),
            'desc' => "Global Airtime delivered to +{$phone}! Charged: ₦" . number_format($charge_ngn, 2),
            'request_key' => $next_req_key,
            'requests' => $build_history(),
        ];
    } elseif ($result['status'] === 'pending') {
        alterTransaction($reference, 'status', 2);
        alterTransaction($reference, 'api_reference', (string)($result['reference'] ?? ''));
        alterTransaction($reference, 'description', $desc . ' | ' . ($result['description'] ?? 'Pending'));
        $resp_payload = [
            'status' => 'success',
            'api_status' => 'pending',
            'reference' => $reference,
            'ref' => $reference,
            'provider_ref' => (string)($result['reference'] ?? ''),
            'charged_ngn' => $charge_ngn,
            'face_ngn' => $face_ngn,
            'discount_pct' => (float)$quote['user_discount_pct'],
            'message' => "Global Airtime order submitted & processing for +{$phone} (Ref: {$reference}).",
            'desc' => "Global Airtime order submitted & processing for +{$phone} (Ref: {$reference}).",
            'request_key' => $next_req_key,
            'requests' => $build_history(),
        ];
    } else {
        $refund_ref = 'RF' . substr($reference, 2);
        chargeUser("credit", '+' . $phone, "Global Airtime Refund", $refund_ref, $reference, $charge_ngn, $charge_ngn, "Refund for failed Global Airtime ({$reference})", $mode, $_SERVER["HTTP_HOST"] ?? '', 1);
        alterTransaction($reference, 'status', 3);
        alterTransaction($reference, 'description', $desc . ' | Failed: ' . ($result['description'] ?? 'Provider error'));
        $resp_payload = [
            'status' => 'error',
            'api_status' => 'failed',
            'code' => 'PURCHASE_FAILED',
            'reference' => $reference,
            'ref' => $reference,
            'message' => 'Top-up failed: ' . ($result['description'] ?? 'Upstream error') . '. Your wallet has been refunded.',
            'desc' => 'Top-up failed: ' . ($result['description'] ?? 'Upstream error') . '. Your wallet has been refunded.',
            'request_key' => $next_req_key,
            'requests' => $build_history(),
        ];
    }

    if ($idem_file !== '') {
        @file_put_contents($idem_file, json_encode($resp_payload));
    }
    unset($_SESSION['user_session']);
    echo json_encode($resp_payload);
    exit;
}

unset($_SESSION['user_session']);
http_response_code(400);
echo json_encode(['status' => 'error', 'code' => 'UNKNOWN_ACTION', 'message' => 'Unknown action requested.']);
