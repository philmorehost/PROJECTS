<?php
/**
 * api-check-license.php — verify license status for a transaction reference.
 *
 * Hardened against unauthenticated key scraping: requires matching customer
 * session or email parameter to disclose the raw license key; otherwise
 * confirms status and informs that details were sent to the masked email.
 */

require_once __DIR__ . '/includes/security.php';
lm_session_start();
lm_security_headers();
header('Content-Type: application/json; charset=utf-8');

$throttle = lm_rate_limit(lm_rate_limit_ip('check-license'), 30, 60, true);
if (!$throttle['allowed']) {
    http_response_code(429);
    echo json_encode(['success' => false, 'message' => 'Too many requests. Please wait a moment.']);
    exit;
}

require_once __DIR__ . '/db.php';

$ref = trim((string) ($_GET['ref'] ?? ''));
$reqEmail = strtolower(trim((string) ($_GET['email'] ?? '')));

if (empty($ref) || !preg_match('/^[A-Za-z0-9._-]{4,100}$/', $ref)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'No valid transaction reference provided']);
    exit;
}

function lm_mask_email_str($email) {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return '***@***';
    }
    $parts = explode('@', $email, 2);
    $name = $parts[0];
    $len = strlen($name);
    $maskedName = ($len <= 2) ? (substr($name, 0, 1) . '*') : (substr($name, 0, 2) . str_repeat('*', min(6, $len - 2)));
    return $maskedName . '@' . $parts[1];
}

try {
    // Check if transaction exists
    $stmt = $pdo->prepare("SELECT * FROM transactions WHERE transaction_ref = ? LIMIT 1");
    $stmt->execute([$ref]);
    $transaction = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$transaction) {
        echo json_encode(['success' => false, 'message' => 'Processing payment...']);
        exit;
    }

    if (empty($transaction['license_id'])) {
        echo json_encode(['success' => false, 'message' => 'Processing your license...']);
        exit;
    }

    // Get the license
    $license_stmt = $pdo->prepare("SELECT id, license_key, customer_email, domain FROM licenses WHERE id = ? LIMIT 1");
    $license_stmt->execute([$transaction['license_id']]);
    $license = $license_stmt->fetch(PDO::FETCH_ASSOC);

    if (!$license || empty($license['license_key'])) {
        echo json_encode(['success' => false, 'message' => 'Finalizing your license...']);
        exit;
    }

    $customerEmail = strtolower(trim((string) ($license['customer_email'] ?? '')));
    $sessionEmail = strtolower(trim((string) ($_SESSION['user_email'] ?? $_SESSION['checkout_email'] ?? '')));

    // Disclose raw license key only if caller is the verified owner
    $isOwner = ($sessionEmail !== '' && $sessionEmail === $customerEmail)
        || ($reqEmail !== '' && $reqEmail === $customerEmail);

    if ($isOwner) {
        echo json_encode([
            'success' => true,
            'license_key' => $license['license_key'],
            'customer_email' => $license['customer_email'],
            'domain' => $license['domain'] ?? '',
            'message' => 'License found!'
        ]);
    } else {
        echo json_encode([
            'success' => true,
            'message' => 'Payment verified. License key was issued and sent to ' . lm_mask_email_str($customerEmail) . '.'
        ]);
    }
} catch (PDOException $e) {
    error_log("License check error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Processing payment...']);
}
