<?php
/**
 * PayHub Pre-Paint Hardware Device Gate (`device-gate.php`)
 *
 * Evaluates multi-vector device identity (`device_id`, `hw_hash`, `ls_hash`, `token_hash`)
 * BEFORE the browser paints the website on first/Incognito visits:
 *  - If any vector or IP/CIDR matches an active block, immediately returns HTTP 403 {"blocked":true}
 *    and destroys any active session so the website never renders.
 *  - If clean, marks the hardware signature verified in session (`__ph_hw_verified`) for 0ms subsequent loads
 *    and records the device vector onto the authenticated user's device ledger if logged in.
 */

$rawBody = @file_get_contents('php://input');
if (is_string($rawBody) && $rawBody !== '') {
    $parsed = json_decode($rawBody, true);
    if (is_array($parsed)) {
        if (!empty($parsed['hw']) && is_string($parsed['hw'])) {
            $cleanHw = preg_replace('/[^a-f0-9]/', '', strtolower($parsed['hw']));
            if (strlen($cleanHw) >= 16) {
                $_COOKIE['__ph_hw'] = substr($cleanHw, 0, 64);
                $_SERVER['HTTP_X_PAYHUB_DEVICE'] = $_COOKIE['__ph_hw'];
            }
        }
        if (!empty($parsed['ls']) && is_string($parsed['ls'])) {
            $cleanLs = preg_replace('/[^a-f0-9]/', '', strtolower($parsed['ls']));
            if (strlen($cleanLs) >= 16) {
                $_COOKIE['__ph_ls'] = substr($cleanLs, 0, 64);
                $_SERVER['HTTP_X_PAYHUB_LS'] = $_COOKIE['__ph_ls'];
            }
        }
    }
}

require_once __DIR__ . '/includes/functions.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isInstalled()) {
    echo json_encode(['status' => true, 'blocked' => false]);
    exit;
}

$activeBlock = payhub_check_active_block();
if ($activeBlock !== null) {
    payhub_terminate_blocked_request($activeBlock);
}

$verifiedHw = preg_replace('/[^a-f0-9]/', '', strtolower((string)($_COOKIE['__ph_hw'] ?? '')));
if ($verifiedHw !== '' && strlen($verifiedHw) >= 16 && session_status() === PHP_SESSION_ACTIVE) {
    $_SESSION['__ph_hw_verified'] = $verifiedHw;
}

if (function_exists('getAuthUser')) {
    $authUser = getAuthUser();
    if (is_array($authUser) && !empty($authUser['id'])) {
        payhub_record_user_device_activity((int)$authUser['id']);
    }
}

echo json_encode([
    'status'  => true,
    'blocked' => false,
]);
