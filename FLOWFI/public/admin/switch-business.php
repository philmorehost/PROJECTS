<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
require_once dirname(__DIR__, 2) . '/src/Admin/auth.php';

$admin = flowfi_admin_require();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

$providedToken = is_string($_POST['csrf_token'] ?? null) ? (string)$_POST['csrf_token'] : '';
$expectedToken = (string)($_SESSION['flowfi_csrf'] ?? '');
if ($providedToken === '' || $expectedToken === '' || !hash_equals($expectedToken, $providedToken)) {
    http_response_code(419);
    exit('Your session expired. Refresh and try again.');
}

$businessId = flowfi_nonnegative_integer($_POST['business_id'] ?? null);
$allowed = false;
foreach (($admin['businesses'] ?? []) as $business) {
    if ($businessId !== null && (int)$business['id'] === $businessId) {
        $allowed = true;
        break;
    }
}
if (!$allowed || $businessId === null) {
    http_response_code(403);
    exit('You do not have access to that business.');
}

$_SESSION['flowfi_business_id'] = $businessId;
flowfi_admin_audit(flowfi_db(), (int)$admin['id'], (string)$admin['email'], 'switch_business', 'business #' . $businessId, $businessId);
header('Location: /admin/');
exit;
