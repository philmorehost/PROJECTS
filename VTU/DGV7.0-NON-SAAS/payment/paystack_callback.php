<?php
require_once __DIR__ . '/../func/bc-secure-session.php';

bc_secure_session_start();
include("../func/bc-connect.php");
require_once __DIR__ . '/../func/bc-vendor-registration-commerce.php';
require_once __DIR__ . '/../func/bc-vendor-registration.php';
header('Cache-Control: no-store, private');

$reference = isset($_GET['reference']) ? $_GET['reference'] : '';

if (!is_string($reference) || !preg_match('/\A[A-Za-z0-9_-]{8,120}\z/D', $reference)) {
    http_response_code(400);
    die("Invalid or missing reference.");
}

try {
    bc_vreg_limit('payment_verify_ip', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 30, 900);
    bc_vreg_limit('payment_verify_ref', $reference, 10, 900);
} catch (Throwable $e) {
    http_response_code(429);
    die("Too many verification attempts. Please wait and try again.");
}

// Get Paystack secret key
$gateway_query = mysqli_query($connection_server, "SELECT secret_key FROM sas_super_admin_payment_gateways WHERE gateway_name = 'paystack'");
if (!$gateway_query || mysqli_num_rows($gateway_query) == 0) {
    die("Paystack gateway not configured.");
}
$gateway = mysqli_fetch_assoc($gateway_query);
$secret_key = $gateway['secret_key'];

$curl = curl_init();
// cURL waits forever by default - bound the connect and the whole call so one slow provider cannot
// hold this PHP worker open indefinitely.
curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 10);
curl_setopt($curl, CURLOPT_TIMEOUT, 30);
curl_setopt_array($curl, array(
    CURLOPT_URL => "https://api.paystack.co/transaction/verify/" . rawurlencode($reference),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        "Authorization: Bearer $secret_key",
        "Cache-Control: no-cache",
    ],
));

$response = curl_exec($curl);
$verify_http = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
$err = curl_error($curl);
curl_close($curl);

if ($err) {
    header("Location: /bc-spadmin/VendorReg.php?status=error&message=" . urlencode("Payment verification failed. Please contact support."));
    exit();
}

$result = json_decode((string)$response, true);

if (($result['status'] ?? false) === true && is_array($result['data'] ?? null) && ($result['data']['status'] ?? '') === 'success') {
    if ($verify_http === 200 && bc_vreg_online_receipt($result['data'], $reference)) {
        $_SESSION['product_purchase_response'] = "Payment verified against your registration invoice! Your registration is now pending admin approval.";
        header("Location: /bc-spadmin/VendorReg.php?status=success");
        exit();
    } else {
        header("Location: /bc-spadmin/VendorReg.php?status=error&message=" . urlencode("Payment did not match a trusted registration invoice. Contact support."));
        exit();
    }
} else {
    $gw_msg = (string)($result['data']['gateway_response'] ?? ($result['message'] ?? 'Payment was not successful'));
    header("Location: /bc-spadmin/VendorReg.php?status=failed&message=" . urlencode($gw_msg));
    exit();
}
?>
