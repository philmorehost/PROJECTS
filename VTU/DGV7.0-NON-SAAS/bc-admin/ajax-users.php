<?php
require_once __DIR__ . '/../func/bc-secure-session.php';

bc_secure_session_start();
header("Content-Type: application/json");
include("../func/bc-admin-config.php");

if (!isset($get_logged_admin_details["id"])) {
    echo json_encode(["status" => "error", "message" => "Unauthorized access"]);
    exit;
}

if (session_status() === PHP_SESSION_ACTIVE) {
    @session_write_close();
}

$vid = $get_logged_admin_details["id"];
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit = 10;
$offset = ($page - 1) * $limit;
$search = isset($_GET['searchq']) ? mysqli_real_escape_string($connection_server, trim($_GET['searchq'])) : '';
$status = isset($_GET['status']) ? trim($_GET['status']) : '1';
if (!in_array($status, array('1', '2', '3', 'all', 'pending_reset', 'complied_reset'), true)) {
    $status = '1';
}

$search_statement = "";
if (!empty($search)) {
    $search_statement = " AND (u.email LIKE '%$search%' OR u.phone_number LIKE '%$search%' OR u.username LIKE '%$search%' OR u.firstname LIKE '%$search%' OR u.lastname LIKE '%$search%' OR u.othername LIKE '%$search%')";
}

if ($status === 'all') {
    $status_statement = "";
} elseif ($status === 'pending_reset') {
    $status_statement = " AND COALESCE(u.force_password_change, 0)=1";
} elseif ($status === 'complied_reset') {
    $status_statement = " AND COALESCE(u.force_password_change, 0)=0 AND (COALESCE(u.security_pin, '') <> '' OR (u.transaction_pin IS NOT NULL AND u.transaction_pin <> 0))";
} else {
    $status_statement = " AND u.status='$status'";
}

// Get total for current view
$total_query = mysqli_query($connection_server, "SELECT COUNT(*) as count FROM sas_users u WHERE u.vendor_id='$vid' $status_statement $search_statement");
if (!$total_query) {
    echo json_encode(["status" => "error", "message" => "Total query failed: " . mysqli_error($connection_server)]);
    exit;
}
$total_records = mysqli_fetch_assoc($total_query)['count'];
$total_pages = ceil($total_records / $limit);

// Get users
$sql = "SELECT u.*, r.username as referral_username_raw
        FROM sas_users u
        LEFT JOIN sas_users r ON u.referral_id = r.id
        WHERE u.vendor_id='$vid' $status_statement $search_statement
        ORDER BY u.reg_date DESC
        LIMIT $limit OFFSET $offset";
$result = mysqli_query($connection_server, $sql);
if (!$result) {
    echo json_encode(["status" => "error", "message" => "Users query failed: " . mysqli_error($connection_server)]);
    exit;
}

$users = [];
while ($row = mysqli_fetch_assoc($result)) {
    // Basic formatting for JSON
    $row['fullname'] = ucwords(trim(($row['firstname'] ?? '') . " " . ($row['lastname'] ?? '')));
    $row['reg_date_formatted'] = $row['reg_date'] ? date('d M Y', strtotime($row['reg_date'])) : 'N/A';
    $row['last_login_formatted'] = ($row['last_login'] && $row['last_login'] != '0000-00-00 00:00:00') ? date('d M Y H:i', strtotime($row['last_login'])) : 'Never';
    $row['balance_formatted'] = number_format((float)($row['balance'] ?? 0), 2);
    $row['level_name'] = accountLevel($row['account_level'] ?? 1);

    // Resolve referral
    $row['referral_username'] = $row['referral_username_raw'] ? "@" . $row['referral_username_raw'] : 'None';

    // Sanitize fields for JS — never expose Personal internal encrypted keys
    $is_biz_user = function_exists('bc_fintech_developer_api_allowed')
        ? bc_fintech_developer_api_allowed($row)
        : ((int)($row['account_level'] ?? 1) === 3);
    $row['username'] = $row['username'] ?? '';
    $row['api_key'] = $is_biz_user ? ($row['api_key'] ?? '') : '';
    $row['api_key_hidden'] = $is_biz_user ? 0 : 1;
    $row['force_password_change'] = (int)($row['force_password_change'] ?? 0);
    $row['pin_set'] = (!empty($row['security_pin']) || !empty($row['transaction_pin'])) ? 1 : 0;
    unset($row['password'], $row['security_pin'], $row['transaction_pin'], $row['totp_secret']);

    $users[] = $row;
}

// Get global stats (Total, Active, Blocked, Deleted) + forced password/PIN compliance stats
$stats_q = mysqli_query($connection_server, "SELECT
    COUNT(*) as total,
    COALESCE(SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END), 0) as active,
    COALESCE(SUM(CASE WHEN status = 2 THEN 1 ELSE 0 END), 0) as blocked,
    COALESCE(SUM(CASE WHEN status = 3 THEN 1 ELSE 0 END), 0) as deleted
    FROM sas_users WHERE vendor_id='$vid'");
$stats = $stats_q ? mysqli_fetch_assoc($stats_q) : ["total" => 0, "active" => 0, "blocked" => 0, "deleted" => 0];
if (!is_array($stats)) {
    $stats = ["total" => 0, "active" => 0, "blocked" => 0, "deleted" => 0];
}
if (function_exists('bc_force_password_compliance_stats')) {
    $compliance = bc_force_password_compliance_stats($vid);
    $stats['force_reset_pending'] = $compliance['pending'];
    $stats['force_reset_complied'] = $compliance['complied'];
    $stats['force_reset_pin_ready'] = $compliance['pin_ready'];
    $stats['force_reset_completed_audit'] = $compliance['completed_forced'];
    $stats['force_reset_no_pin'] = $compliance['no_pin'];
}

$json_flags = defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0;
$payload = json_encode([
    "status" => "success",
    "users" => $users,
    "pagination" => [
        "current_page" => $page,
        "total_pages" => $total_pages,
        "total_records" => $total_records
    ],
    "stats" => $stats
], $json_flags);
if ($payload === false) {
    $payload = json_encode([
        "status" => "error",
        "message" => "Failed to encode user list response."
    ]);
}
echo $payload;
exit;
