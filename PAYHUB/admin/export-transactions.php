<?php
require_once '../includes/functions.php';
require_once '../includes/transaction-report.php';
if (!isLoggedIn() || !isAdmin()) { http_response_code(403); exit('Unauthorized'); }

$db = Database::connect();
$filters = transaction_report_filters($_GET);
[$where, $params] = transaction_report_where('t', $filters, true);
$where .= admin_tx_lens_sql('t');
$stmt = $db->prepare("SELECT t.*, COALESCE(NULLIF(u.business_name, ''), CONCAT('Merchant #', t.user_id), 'Unknown merchant') AS business_name,
    u.email AS merchant_email
    FROM transactions t LEFT JOIN users u ON u.id = t.user_id$where ORDER BY t.created_at DESC, t.id DESC");
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
$format = strtolower((string)($_GET['format'] ?? 'csv'));
$stamp = gmdate('Ymd-His');

$accountInfo = [];
$merchantId = (int)($filters['merchant_id'] ?? 0);
$isSingleMerchant = false;

if ($merchantId > 0) {
    $mStmt = $db->prepare("SELECT id, business_name, email, wallet_balance, is_test_mode FROM users WHERE id = ?");
    $mStmt->execute([$merchantId]);
    $m = $mStmt->fetch(PDO::FETCH_ASSOC);
    if ($m) {
        $isSingleMerchant = true;
        $accountInfo = [
            'business_name' => $m['business_name'] ?: ('Merchant #' . $m['id']),
            'email' => $m['email'] ?: '',
            'account_number' => 'PH-ACC-' . str_pad((string)$m['id'], 8, '0', STR_PAD_LEFT),
            'mode' => strtoupper(admin_reporting_mode()),
            'wallet_balance' => (float)($m['wallet_balance'] ?? 0),
        ];
    }
}

$title = $isSingleMerchant
    ? ($accountInfo['business_name'] . ' — ' . strtoupper(admin_reporting_mode()) . ' Transaction Statement')
    : ('PayHub ' . strtoupper(admin_reporting_mode()) . ' Central Switch Clearing Statement');

$filename = $isSingleMerchant
    ? ('payhub-merchant-' . $merchantId . '-' . admin_reporting_mode() . '-statement-' . $stamp)
    : ('payhub-' . admin_reporting_mode() . '-clearing-statement-' . $stamp);

if ($format === 'pdf') {
    transaction_report_pdf($rows, $filename, $title, $isSingleMerchant, $filters, $accountInfo);
} else {
    transaction_report_csv($rows, $filename, $isSingleMerchant);
}
