<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

require_once dirname(__DIR__, 2) . '/src/Install/Installer.php';

flowfi_require_installed(true);
flowfi_start_session();

flowfi_require_post();
$data = flowfi_request_data();
flowfi_require_csrf($data);

if (!flowfi_rate_limit('voucher:' . flowfi_client_ip(), 10, 60)) {
    flowfi_json(['error' => 'Too many voucher attempts. Please wait a minute and try again.'], 429);
}

$code = trim((string)($data['code'] ?? ''));
$email = trim((string)($data['email'] ?? ''));
$deviceMac = trim((string)($data['device_mac'] ?? ''));
if ($code === '' || $email === '') {
    flowfi_json(['error' => 'Enter your voucher code and email address.'], 422);
}

try {
    $db = flowfi_db();
    $businessSlug = isset($data['business']) && is_string($data['business']) ? strtolower(trim($data['business'])) : '';
    if ($businessSlug !== '') {
        $business = flowfi_find_business_by_slug($db, $businessSlug);
        if ($business === null) {
            flowfi_json(['error' => 'That venue is no longer available. Scan the venue QR code again.'], 404);
        }
    } else {
        $business = flowfi_portal_business($db, '');
    }
    flowfi_set_runtime_business_id((int)$business['id']);
    $result = flowfi_voucher_redeem($db, $code, $email, $deviceMac, flowfi_client_ip(), (int)$business['id']);
    if (!$result['ok']) {
        flowfi_json(['error' => $result['error']], 422);
    }
    flowfi_json([
        'ok' => true,
        'reference' => $result['reference'],
        'package_name' => $result['package_name'],
        'duration_minutes' => $result['duration_minutes'],
        'subscription_ends_at' => $result['subscription_ends_at'],
    ], 200);
} catch (Throwable $exception) {
    error_log('FlowFi voucher redeem failed: ' . $exception->getMessage());
    flowfi_json(['error' => 'The voucher could not be redeemed right now. Please try again or contact the venue.'], 503);
}
