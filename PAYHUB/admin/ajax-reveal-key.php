<?php
// Secure reveal of encrypted gateway secrets — PIN + OTP one-time unlock, 20-min grace
require_once '../includes/functions.php';
header('Content-Type: application/json; charset=utf-8');

if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    echo json_encode(['ok'=>false,'error'=>'Not authenticated']);
    exit;
}
if (!verify_csrf_token($_POST['csrf_token'] ?? $_GET['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['ok'=>false,'error'=>'Invalid security token — reload page']);
    exit;
}
$user = getAuthUser();
$key = preg_replace('/[^a-zA-Z0-9_.-]/','', (string)($_POST['key'] ?? $_GET['key'] ?? ''));
if ($key === '' || !payhub_is_secret_config_key($key)) {
    // Allow reveals only for known secrets
    echo json_encode(['ok'=>false,'error'=>'Invalid key']);
    exit;
}

// 20-min grace check
$hasGrace = false;
$mid = 0;
try {
    $eff = payhub_effective_security_user($user);
    $mid = (int)($eff['id'] ?? $user['id']);
    $unlockKey = '__payhub_stepup_unlocked_master_' . $mid;
    $unlockedAt = (int)($_SESSION[$unlockKey] ?? 0);
    if ($unlockedAt > 0 && (time() - $unlockedAt) < 1200) $hasGrace = true;
    // Also check GLOBALS set by portal guard in same request
    $prev = $GLOBALS['__payhub_stepup_verified_request'] ?? null;
    if (!$hasGrace && is_array($prev) && (int)($prev['user_id'] ?? 0) === $mid && ($prev['method']??'') !== '') $hasGrace = true;
} catch (Throwable $e) {}

if (!$hasGrace) {
    // Require PIN + OTP
    $pin = trim((string)($_POST['stepup_pin'] ?? $_POST['pin'] ?? ''));
    $code = preg_replace('/\s+/','', (string)($_POST['stepup_code'] ?? $_POST['code'] ?? $_POST['totp_code'] ?? ''));
    if ($pin === '' || $code === '') {
        echo json_encode(['ok'=>false,'error'=>'PIN + 6-digit code required — one unlock lasts 20 mins for all gateways']);
        exit;
    }
    $stepup = verify_admin_stepup($user, $pin, $code, false);
    if (!$stepup['ok']) {
        echo json_encode(['ok'=>false,'error'=>$stepup['error']]);
        exit;
    }
    // verify_admin_stepup already sets session unlock timestamp
}

// Fetch decrypted value
try {
    $val = (string)getConfig($key,'');
    if ($val === '') {
        echo json_encode(['ok'=>false,'error'=>'No value stored for '.$key]);
        exit;
    }
    // Audit (redacted value length only)
    log_security_event('admin_secret_revealed', "Admin revealed secret: {$key} (len=".strlen($val).")", 'warning', (int)$user['id']);
    echo json_encode(['ok'=>true,'key'=>$key,'value'=>$val,'grace_until'=> time()+1200 ]);
} catch (Throwable $e) {
    error_log('[reveal] '.$e->getMessage());
    echo json_encode(['ok'=>false,'error'=>'Failed to retrieve']);
}
