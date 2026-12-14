<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
header('Content-Type: application/json');
bc_secure_session_start();
include("../func/bc-admin-config.php");
require_once __DIR__ . '/../func/bc-hdkdata-helper.php';

if (!isset($_SESSION["admin_session"]) || empty($get_logged_admin_details["id"])) {
    http_response_code(401);
    echo json_encode(["success" => false, "message" => "Unauthorized"]);
    exit();
}

$vid = (int)$get_logged_admin_details["id"];
$action = strtolower(trim((string)($_REQUEST['action'] ?? 'fetch')));

$api_id = (int)($_REQUEST['api_id'] ?? 0);
if ($api_id > 0) {
    $api_q = mysqli_query($connection_server, "SELECT id, api_type, api_base_url, api_key FROM sas_apis WHERE vendor_id='$vid' AND id='$api_id' AND (api_base_url LIKE '%hdkdata%' OR api_base_url LIKE '%rpidatang%') LIMIT 1");
} else {
    $api_q = mysqli_query($connection_server, "SELECT id, api_type, api_base_url, api_key FROM sas_apis WHERE vendor_id='$vid' AND status=1 AND (api_base_url LIKE '%hdkdata%' OR api_base_url LIKE '%rpidatang%') AND api_key <> '' LIMIT 1");
}
$api_row = $api_q ? mysqli_fetch_assoc($api_q) : null;
if (!$api_row || empty(trim((string)$api_row['api_key']))) {
    echo json_encode(["success" => false, "message" => "No active HDKDATA / rPiDATANG API key configured."]);
    exit();
}

if ($action === 'fetch') {
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_write_close();
    }
    $feed = bc_hdk_list_transactions($api_row['api_base_url'], $api_row['api_key']);
    if (!$feed['success']) {
        echo json_encode(["success" => false, "message" => $feed['error'] ?: "Failed to fetch live transactions from provider."]);
        exit();
    }

    // Load local HDK/rPiDATANG transactions for this vendor over the last 7 days for cross-referencing
    $hdk_api_ids = [];
    $all_hdk_apis_q = mysqli_query($connection_server, "SELECT id FROM sas_apis WHERE vendor_id='$vid' AND (api_base_url LIKE '%hdkdata%' OR api_base_url LIKE '%rpidatang%')");
    while ($ar = $all_hdk_apis_q ? mysqli_fetch_assoc($all_hdk_apis_q) : null) {
        $hdk_api_ids[] = (int)$ar['id'];
    }
    $local_by_api_ref = [];
    if (!empty($hdk_api_ids)) {
        $id_list = implode(',', $hdk_api_ids);
        $lq = mysqli_query($connection_server, "SELECT id, reference, api_reference, product_unique_id, amount, discounted_amount, status, date, username FROM sas_transactions WHERE vendor_id='$vid' AND api_id IN ($id_list) AND date >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY id DESC LIMIT 500");
        while ($lr = $lq ? mysqli_fetch_assoc($lq) : null) {
            $aref = trim((string)($lr['api_reference'] ?? ''));
            if ($aref !== '') {
                $local_by_api_ref[$aref] = $lr;
            }
        }
    }

    $rows = [];
    $mismatch_count = 0;
    foreach (array_slice($feed['items'], 0, 100) as $item) {
        if (!is_array($item)) continue;
        $pid = trim((string)($item['id'] ?? ''));
        $pident = trim((string)($item['ident'] ?? ''));
        $verdict = bc_hdk_provider_verdict($item) ?? 'unknown';
        $local = ($pid !== '' && isset($local_by_api_ref[$pid])) ? $local_by_api_ref[$pid] : (($pident !== '' && isset($local_by_api_ref[$pident])) ? $local_by_api_ref[$pident] : null);
        $local_status = $local ? (string)$local['status'] : '';
        $mismatch = false;
        if ($local) {
            if (($local_status === '2' && in_array($verdict, ['successful', 'failed'], true)) || ($local_status === '1' && $verdict === 'failed')) {
                $mismatch = true;
                $mismatch_count++;
            }
        }
        $rows[] = [
            'provider_id' => $pid,
            'ident' => $pident,
            'phone' => (string)($item['mobile_number'] ?? ''),
            'plan' => (string)($item['plan_name'] ?? $item['plan'] ?? ''),
            'amount' => (string)($item['plan_amount'] ?? $item['amount'] ?? ''),
            'provider_status' => (string)($item['Status'] ?? $verdict),
            'provider_verdict' => $verdict,
            'created_at' => (string)($item['create_date'] ?? $item['date'] ?? ''),
            'local_ref' => $local ? (string)$local['reference'] : '',
            'local_user' => $local ? (string)$local['username'] : '',
            'local_status' => $local_status,
            'mismatch' => $mismatch,
        ];
    }

    echo json_encode([
        "success" => true,
        "provider" => bc_hdk_provider_label($api_row['api_base_url']),
        "mismatch_count" => $mismatch_count,
        "items" => $rows,
    ]);
    exit();
}

if ($action === 'sync' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if (empty($_SESSION["bc_admin_transactions_csrf"]) || !hash_equals((string)$_SESSION["bc_admin_transactions_csrf"], $csrf)) {
        http_response_code(403);
        echo json_encode(["success" => false, "message" => "Invalid security token. Please refresh and try again."]);
        exit();
    }
    $err = function_exists('bc_stepup_admin_verify') ? bc_stepup_admin_verify($get_logged_admin_details, $_POST, 'transaction_requery') : 'Verification unavailable.';
    if ($err !== '') {
        echo json_encode(["success" => false, "message" => $err]);
        exit();
    }

    $feed = bc_hdk_list_transactions($api_row['api_base_url'], $api_row['api_key']);
    if (!$feed['success']) {
        echo json_encode(["success" => false, "message" => $feed['error'] ?: "Failed to fetch live transactions from provider."]);
        exit();
    }

    $by_id = [];
    foreach ($feed['items'] as $item) {
        if (!is_array($item)) continue;
        $iid = trim((string)($item['id'] ?? ''));
        $iident = trim((string)($item['ident'] ?? ''));
        if ($iid !== '') $by_id[$iid] = $item;
        if ($iident !== '') $by_id[$iident] = $item;
    }

    $hdk_api_ids = [];
    $all_hdk_apis_q = mysqli_query($connection_server, "SELECT id FROM sas_apis WHERE vendor_id='$vid' AND (api_base_url LIKE '%hdkdata%' OR api_base_url LIKE '%rpidatang%')");
    while ($ar = $all_hdk_apis_q ? mysqli_fetch_assoc($all_hdk_apis_q) : null) {
        $hdk_api_ids[] = (int)$ar['id'];
    }
    $synced = 0;
    $refunded = 0;
    $confirmed = 0;

    if (!empty($hdk_api_ids)) {
        $id_list = implode(',', $hdk_api_ids);
        $tx_q = mysqli_query($connection_server, "SELECT t.*, u.id AS uid FROM sas_transactions t JOIN sas_users u ON u.vendor_id=t.vendor_id AND u.username=t.username WHERE t.vendor_id='$vid' AND t.api_id IN ($id_list) AND t.status IN ('1','2') AND t.date >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY t.id DESC LIMIT 200");
        while ($tx = $tx_q ? mysqli_fetch_assoc($tx_q) : null) {
            $aref = trim((string)($tx['api_reference'] ?? ''));
            $matched = ($aref !== '' && isset($by_id[$aref])) ? $by_id[$aref] : null;
            if (!$matched) continue;
            $verdict = bc_hdk_provider_verdict($matched);
            if ($verdict === null) continue;
            $local_status = (string)$tx['status'];
            if (!(($local_status === '2' && in_array($verdict, ['successful', 'failed'], true)) || ($local_status === '1' && $verdict === 'failed'))) {
                continue;
            }
            $u_q = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE vendor_id='$vid' AND username='" . mysqli_real_escape_string($connection_server, (string)$tx['username']) . "' LIMIT 1");
            $get_logged_user_details = $u_q ? mysqli_fetch_assoc($u_q) : null;
            if (!$get_logged_user_details) continue;

            $_POST['requery'] = (string)$tx['reference'];
            $purchase_method = 'WEB';
            $is_admin_requery = true;
            $json_response_encode = '';
            include __DIR__ . '/../web/func/requery-transaction.php';
            $synced++;
            $after_row = mysqli_fetch_assoc(mysqli_query($connection_server, "SELECT status FROM sas_transactions WHERE id='" . (int)$tx['id'] . "' LIMIT 1"));
            if (($after_row['status'] ?? '') === '3') $refunded++;
            if (($after_row['status'] ?? '') === '1') $confirmed++;
        }
    }

    echo json_encode([
        "success" => true,
        "message" => "Synced $synced transaction(s): $confirmed confirmed successful, $refunded failed & auto-refunded.",
        "synced" => $synced,
        "confirmed" => $confirmed,
        "refunded" => $refunded,
    ]);
    exit();
}

echo json_encode(["success" => false, "message" => "Invalid action"]);
