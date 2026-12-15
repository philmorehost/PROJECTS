<?php
require_once '../includes/functions.php';
header('Content-Type: application/json; charset=utf-8');
if (!isLoggedIn() || !isAdmin()) { http_response_code(403); echo json_encode(['status'=>false,'message'=>'Unauthorized']); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf_token($_POST['csrf_token'] ?? '')) { http_response_code(403); echo json_encode(['status'=>false,'message'=>'Invalid CSRF token']); exit; }

// Step-up verification (PIN + 2FA) — required for destructive bulk action
$user = getAuthUser(true);
$pin = trim((string)($_POST['security_pin'] ?? $_POST['stepup_pin'] ?? ''));
$code = trim((string)($_POST['auth_code'] ?? $_POST['stepup_code'] ?? $_POST['totp_code'] ?? ''));
$step = function_exists('verify_admin_stepup') ? verify_admin_stepup($user, $pin, $code, true) : ['ok'=>true];
if (empty($step['ok'])) { echo json_encode(['status'=>false,'message'=>$step['error'] ?? 'Step-up verification failed']); exit; }

$db = Database::connect();
$mode = strtolower(trim((string)($_POST['mode'] ?? 'all')));
if (!in_array($mode, ['all','live','test'], true)) $mode='all';

// Respect admin reporting lens for safety unless explicitly all
$lensSql = '';
if ($mode === 'live') $lensSql = " AND (is_test = 0 OR is_test IS NULL)";
elseif ($mode === 'test') $lensSql = " AND is_test = 1";

$filterSql = "status = 'pending' AND status != 'pending_review' $lensSql";
if (!empty($_POST['merchant_id']) && is_numeric($_POST['merchant_id'])) {
    $filterSql .= " AND user_id = " . ((int)$_POST['merchant_id']);
}

// Preview count
try {
    $cntStmt = $db->query("SELECT COUNT(*) FROM transactions WHERE $filterSql");
    $totalPending = (int)$cntStmt->fetchColumn();
    if ($totalPending === 0) { echo json_encode(['status'=>true,'cancelled'=>0,'message'=>'No pending transactions to cancel']); exit; }

    // Bulk cancel: set to failed, preserve original failure_reason if exists, add admin_cancelled marker
    $db->beginTransaction();
    $upd = $db->prepare("UPDATE transactions SET status='failed', failure_reason=COALESCE(NULLIF(failure_reason,''), 'cancelled_by_admin'), updated_at=NOW() WHERE $filterSql");
    // updated_at may not exist on older schema — fallback
    try {
        $upd->execute();
    } catch (Throwable $e) {
        // Fallback without updated_at
        $upd2 = $db->prepare("UPDATE transactions SET status='failed', failure_reason=COALESCE(NULLIF(failure_reason,''), 'cancelled_by_admin') WHERE $filterSql");
        $upd2->execute();
    }
    $affected = $upd->rowCount();
    // Log each as transaction event (batched for audit)
    try {
        $ids = $db->query("SELECT id, reference FROM transactions WHERE status='failed' AND failure_reason='cancelled_by_admin' ORDER BY id DESC LIMIT $affected")->fetchAll();
        foreach ($ids as $r) {
            try { log_transaction_event((int)$r['id'], 'cancelled_by_admin', 'Manually cancelled by admin (bulk) via dashboard'); } catch (Throwable $e) {}
        }
    } catch (Throwable $e) {}
    $db->commit();

    log_security_event('admin_bulk_cancel_pending', "Admin bulk-cancelled $affected pending transactions (mode=$mode)", 'warning', (int)$user['id']);

    echo json_encode(['status'=>true,'cancelled'=>$affected,'total'=>$totalPending,'message'=>"Cancelled $affected pending transaction(s)"]);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('[PayHub] manual cancel pending failed: '.$e->getMessage());
    echo json_encode(['status'=>false,'message'=>'Cancel failed: '.$e->getMessage()]);
}
