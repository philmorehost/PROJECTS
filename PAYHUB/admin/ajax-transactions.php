<?php
require_once '../includes/functions.php';
require_once '../includes/transaction-report.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    echo json_encode(['status' => false, 'message' => 'Unauthorized']);
    exit;
}

$db = Database::connect();
$filters = transaction_report_filters($_GET);
$limit = filter_var($_GET['limit'] ?? 25, FILTER_VALIDATE_INT);
$limit = max(10, min(100, $limit === false ? 25 : $limit));
$offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT);
$offset = max(0, min(10000000, $offset === false ? 0 : $offset));
$mismatch = (($_GET['mismatch'] ?? '') === '1');

try {
    [$where, $params] = transaction_report_where('t', $filters, true);
    if ($mismatch) $where .= " AND (t.failure_reason IS NOT NULL OR (t.gateway_amount IS NOT NULL AND t.gateway_amount < t.amount))";
    $lensSql = admin_tx_lens_sql('t');
    $where .= $lensSql;
    $list = $db->prepare("SELECT t.*, COALESCE(NULLIF(u.business_name, ''), CONCAT('Merchant #', t.user_id), 'Unknown merchant') AS business_name,
        u.email AS merchant_email
        FROM transactions t LEFT JOIN users u ON u.id = t.user_id$where ORDER BY t.created_at DESC, t.id DESC LIMIT $limit OFFSET $offset");
    $list->execute($params);
    $rows = $list->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) unset($row['checkout_token']);
    unset($row);

    $count = $db->prepare("SELECT COUNT(*) FROM transactions t LEFT JOIN users u ON u.id = t.user_id$where");
    $count->execute($params);
    $total = (int)$count->fetchColumn();

    // Cards always reflect the selected search/date range, not only one clicked status.
    [$summaryWhere, $summaryParams] = transaction_report_where('t', $filters, false);
    if ($mismatch) $summaryWhere .= " AND (t.failure_reason IS NOT NULL OR (t.gateway_amount IS NOT NULL AND t.gateway_amount < t.amount))";
    $summaryWhere .= admin_tx_lens_sql('t');
    $summaryStmt = $db->prepare("SELECT COUNT(*) AS total,
        SUM(CASE WHEN t.status = 'success' THEN 1 ELSE 0 END) AS successful,
        SUM(CASE WHEN t.status = 'pending' THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN t.status = 'failed' THEN 1 ELSE 0 END) AS failed,
        SUM(CASE WHEN t.status = 'refunded' THEN 1 ELSE 0 END) AS refunded,
        COALESCE(SUM(CASE WHEN t.status = 'success' THEN t.amount ELSE 0 END), 0) AS volume,
        COALESCE(SUM(CASE WHEN t.status = 'success' THEN t.fee_amount ELSE 0 END), 0) AS fees,
        COALESCE(SUM(CASE WHEN t.status = 'success' THEN t.settled_amount ELSE 0 END), 0) AS settled
        FROM transactions t LEFT JOIN users u ON u.id = t.user_id$summaryWhere");
    $summaryStmt->execute($summaryParams);
    $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $pages = max(1, (int)ceil($total / $limit));

    $merchants = [];
    if (!empty($_GET['include_merchants']) || empty($offset)) {
                try {
            $mStmt = $db->query("SELECT id, business_name, email, is_kyc_verified, is_suspended, wallet_balance FROM users WHERE role = 'merchant' AND (deleted_at IS NULL OR deleted_at = '') ORDER BY business_name ASC");
            $merchants = $mStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $me) {
            try {
                $mStmt = $db->query("SELECT id, business_name, email, is_kyc_verified, is_suspended, wallet_balance FROM users WHERE role = 'merchant' AND COALESCE(is_deleted,0)=0 ORDER BY business_name ASC");
                $merchants = $mStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $me2) {
                $mStmt = $db->query("SELECT id, business_name, email, is_kyc_verified, is_suspended, wallet_balance FROM users WHERE role = 'merchant' ORDER BY business_name ASC");
                $merchants = $mStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }
        }
    }

    $selectedMerchant = null;
    if (!empty($filters['merchant_id'])) {
        $smStmt = $db->prepare("SELECT id, business_name, email, is_kyc_verified, is_suspended, wallet_balance, is_test_mode, created_at FROM users WHERE id = ?");
        $smStmt->execute([(int)$filters['merchant_id']]);
        $selectedMerchant = $smStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    // Diagnostics: counts per lens to surface lens-mismatch empty states without extra round-trips.
    $lensDiagnostics = null;
    try {
        $diagBaseWhere = '';
        // Rebuild base WHERE without lens for diagnostics (respect current filters except lens)
        [$diagWhere, $diagParams] = transaction_report_where('t', $filters, false);
        if ($mismatch) $diagWhere .= " AND (t.failure_reason IS NOT NULL OR (t.gateway_amount IS NOT NULL AND t.gateway_amount < t.amount))";
        // Counts: live vs test vs all
        $liveSql = $diagWhere . " AND (t.is_test = 0 OR t.is_test IS NULL)";
        $testSql = $diagWhere . " AND t.is_test = 1";
        $allSql  = $diagWhere;
        $liveSt = $db->prepare("SELECT COUNT(*) FROM transactions t LEFT JOIN users u ON u.id = t.user_id$liveSql");
        $liveSt->execute($diagParams);
        $liveCount = (int)$liveSt->fetchColumn();
        $testSt = $db->prepare("SELECT COUNT(*) FROM transactions t LEFT JOIN users u ON u.id = t.user_id$testSql");
        $testSt->execute($diagParams);
        $testCount = (int)$testSt->fetchColumn();
        $allSt = $db->prepare("SELECT COUNT(*) FROM transactions t LEFT JOIN users u ON u.id = t.user_id$allSql");
        $allSt->execute($diagParams);
        $allCount = (int)$allSt->fetchColumn();
        $lensDiagnostics = ['live' => $liveCount, 'test' => $testCount, 'all' => $allCount];
    } catch (Throwable $diagE) {
        // Column missing on older DBs — omit diagnostics rather than fail the report.
        $lensDiagnostics = null;
    }

    echo json_encode([
        'status' => true,
        'data' => $rows,
        'summary' => [
            'total' => (int)($summary['total'] ?? 0),
            'successful' => (int)($summary['successful'] ?? 0),
            'pending' => (int)($summary['pending'] ?? 0),
            'failed' => (int)($summary['failed'] ?? 0),
            'refunded' => (int)($summary['refunded'] ?? 0),
            'volume' => (float)($summary['volume'] ?? 0),
            'fees' => (float)($summary['fees'] ?? 0),
            'settled' => (float)($summary['settled'] ?? 0),
        ],
        'pagination' => [
            'total' => $total,
            'per_page' => $limit,
            'current_page' => (int)floor($offset / $limit) + 1,
            'total_pages' => $pages,
            'from' => $total ? $offset + 1 : 0,
            'to' => min($offset + count($rows), $total),
        ],
        'mode' => admin_reporting_mode(),
        'merchant' => $selectedMerchant,
        'merchants' => $merchants,
        'diagnostics' => $lensDiagnostics,
    ], JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    error_log('[PayHub] Admin transaction report error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => false, 'message' => 'Unable to load transaction report. Please retry or contact support.']);
}
