<?php
/**
 * Authenticated AJAX endpoint to dispatch a 6-digit Step-Up Email OTP
 * for Merchant & Admin action verification.
 */
require_once __DIR__ . '/includes/functions.php';

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => false, 'message' => 'Method not allowed.']);
    exit;
}

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['status' => false, 'message' => 'Your session has expired. Please sign in again.']);
    exit;
}

if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['status' => false, 'message' => 'Invalid security token. Reload the page and try again.']);
    exit;
}

$user = getAuthUser(true);
if (!$user || empty($user['email'])) {
    http_response_code(401);
    echo json_encode(['status' => false, 'message' => 'Unable to identify authenticated account.']);
    exit;
}
// Unified delegation: sub-accounts receive OTP on master email
$effective = function_exists('payhub_effective_security_user') ? payhub_effective_security_user($user) : $user;
$targetEmail = (string)($effective['email'] ?? $user['email']);

$purpose = ($_POST['purpose'] ?? '') === 'email_2fa_setup' ? 'email_2fa_setup' : 'action_stepup';

if (!email_send_allowed($targetEmail, $purpose)) {
    http_response_code(429);
    echo json_encode(['status' => false, 'message' => 'Too many OTP requests. Please wait a minute before requesting another code.']);
    exit;
}

$sent = generate_and_send_otp($targetEmail, $purpose);
if ($sent) {
    echo json_encode([
        'status' => true,
        'message' => '6-digit verification code sent to ' . mask_email_address($targetEmail) . '.',
    ]);
} else {
    http_response_code(500);
    echo json_encode([
        'status' => false,
        'message' => 'Unable to send verification email right now. Use Google Authenticator if enabled or try again shortly.',
    ]);
}
