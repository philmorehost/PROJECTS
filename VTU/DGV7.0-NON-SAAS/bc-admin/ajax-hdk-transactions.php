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
$active_apis = bc_hdk_get_active_apis($connection_server, $vid, $api_id);
$api_row = !empty($active_apis) ? $active_apis[0] : null;
if (!$api_row) {
    http_response_code(403);
    echo json_encode([
        "success" => false,
        "message" => "Live HDK / rPiDATANG Data Feed & Sync is available only when HDKDATA or rPiDATANG is activated with an API key."
    ]);
    exit();
}

if ($action === 'send_otp' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if (empty($_SESSION["bc_admin_transactions_csrf"]) || !hash_equals((string)$_SESSION["bc_admin_transactions_csrf"], $csrf)) {
        http_response_code(403);
        echo json_encode(["success" => false, "message" => "Invalid security token. Please refresh and try again."]);
        exit();
    }
    $admin_email = (string)($get_logged_admin_details['email'] ?? '');
    $send_err = function_exists('bc_stepup_send_email_otp')
        ? bc_stepup_send_email_otp($vid, $admin_email, $admin_email, 'transaction_requery', 'Live HDK / rPiDATANG Data Sync')
        : 'Email verification is unavailable.';
    if ($send_err !== '') {
        echo json_encode(["success" => false, "message" => $send_err]);
        exit();
    }
    echo json_encode([
        "success" => true,
        "message" => "Verification code sent to your admin email. Enter it with your Security PIN to sync."
    ]);
    exit();
}

$family_api_ids = bc_hdk_get_family_api_ids($connection_server, $vid, $api_row['api_base_url']);
if (empty($family_api_ids)) {
    $family_api_ids = [(int)$api_row['id']];
}
$id_list = implode(',', array_map('intval', $family_api_ids));

if ($action === 'fetch') {
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_write_close();
    }
    $feed = bc_hdk_list_transactions($api_row['api_base_url'], $api_row['api_key']);
    if (!$feed['success']) {
        echo json_encode(["success" => false, "message" => $feed['error'] ?: "Failed to fetch live transactions from provider."]);
        exit();
    }

    // Load local transactions for this vendor & provider family over the last 7 days for cross-referencing
    $local_by_api_ref = [];
    $pending_without_ref = [];
    $lq = mysqli_query($connection_server, "SELECT reference, api_reference, product_unique_id, amount, discounted_amount, status, date, username FROM sas_transactions WHERE vendor_id='$vid' AND api_id IN ($id_list) AND date >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY date DESC LIMIT 500");
    while ($lr = $lq ? mysqli_fetch_assoc($lq) : null) {
        $aref = trim((string)($lr['api_reference'] ?? ''));
        if ($aref !== '') {
            $local_by_api_ref[$aref] = $lr;
        } elseif ((string)($lr['status'] ?? '') === '2') {
            $pending_without_ref[] = $lr;
        }
    }

    $rows = [];
    $mismatch_count = 0;
    foreach (array_slice($feed['items'], 0, 100) as $item) {
        if (!is_array($item)) continue;
        $pid = trim((string)($item['id'] ?? ''));
        $pident = trim((string)($item['ident'] ?? ''));
        $verdict = bc_hdk_provider_verdict($item) ?? 'unknown';
        $local = ($pid !== '' && isset($local_by_api_ref[$pid]))
            ? $local_by_api_ref[$pid]
            : (($pident !== '' && isset($local_by_api_ref[$pident])) ? $local_by_api_ref[$pident] : null);

        if (!$local && !empty($pending_without_ref)) {
            $item_phone = bc_hdk_normalize_phone11($item['mobile_number'] ?? '');
            $item_ts = strtotime((string)($item['create_date'] ?? $item['date'] ?? ''));
            if ($item_phone !== '' && $item_ts !== false) {
                $phone_hits = [];
                foreach ($pending_without_ref as $pwr) {
                    if (bc_hdk_normalize_phone11($pwr['product_unique_id'] ?? '') !== $item_phone) continue;
                    $lts = strtotime((string)($pwr['date'] ?? ''));
                    if ($lts !== false && abs($lts - $item_ts) <= 600) {
                        $phone_hits[] = $pwr;
                    }
                }
                if (count($phone_hits) === 1) {
                    $local = $phone_hits[0];
                }
            }
        }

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
    if (empty($_POST['otp_code']) && isset($_POST['otp'])) {
        $_POST['otp_code'] = (string)$_POST['otp'];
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
    $by_ident = [];
    foreach ($feed['items'] as $item) {
        if (!is_array($item)) continue;
        $iid = trim((string)($item['id'] ?? ''));
        $iident = trim((string)($item['ident'] ?? ''));
        if ($iid !== '') $by_id[$iid] = $item;
        if ($iident !== '') $by_ident[$iident] = $item;
    }

    $synced = 0;
    $refunded = 0;
    $confirmed = 0;

    $_SESSION['tmp_vendor_override'] = $vid;
    $GLOBALS['vendor_id'] = $vid;
    if (function_exists('resolveVendorID')) resolveVendorID(true);

    $tx_q = mysqli_query($connection_server, "SELECT t.* FROM sas_transactions t JOIN sas_users u ON u.vendor_id=t.vendor_id AND u.username=t.username WHERE t.vendor_id='$vid' AND t.api_id IN ($id_list) AND t.status IN ('1','2') AND t.date >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY t.date DESC LIMIT 200");
    while ($tx = $tx_q ? mysqli_fetch_assoc($tx_q) : null) {
        $local_status = (string)$tx['status'];
        $aref = trim((string)($tx['api_reference'] ?? ''));
        $matched = null;
        if ($aref !== '') {
            $matched = $by_id[$aref] ?? ($by_ident[$aref] ?? null);
        } elseif ($local_status === '2') {
            $target_phone = bc_hdk_normalize_phone11($tx['product_unique_id'] ?? '');
            $target_ts = strtotime((string)($tx['date'] ?? ''));
            $phone_matches = [];
            if ($target_phone !== '' && $target_ts !== false) {
                foreach ($feed['items'] as $item) {
                    if (!is_array($item)) continue;
                    if (bc_hdk_normalize_phone11($item['mobile_number'] ?? '') !== $target_phone) continue;
                    $its = strtotime((string)($item['create_date'] ?? $item['date'] ?? ''));
                    if ($its !== false && abs($its - $target_ts) <= 600) {
                        $phone_matches[] = $item;
                    }
                }
            }
            if (count($phone_matches) === 1) {
                $matched = $phone_matches[0];
                $discovered_id = trim((string)($matched['id'] ?? ''));
                if ($discovered_id !== '') {
                    $disc_esc = mysqli_real_escape_string($connection_server, $discovered_id);
                    $ref_esc_bf = mysqli_real_escape_string($connection_server, (string)$tx['reference']);
                    mysqli_query($connection_server, "UPDATE sas_transactions SET api_reference='$disc_esc' WHERE vendor_id='$vid' AND reference='$ref_esc_bf' AND (api_reference='' OR api_reference IS NULL) LIMIT 1");
                }
            }
        }
        if (!$matched) continue;
        $verdict = bc_hdk_provider_verdict($matched);
        if ($verdict === null) continue;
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
        $ref_esc = mysqli_real_escape_string($connection_server, (string)$tx['reference']);
        $after_row = mysqli_fetch_assoc(mysqli_query($connection_server, "SELECT status FROM sas_transactions WHERE vendor_id='$vid' AND reference='$ref_esc' LIMIT 1"));
        if (($after_row['status'] ?? '') === '3') $refunded++;
        if (($after_row['status'] ?? '') === '1') $confirmed++;
    }

    unset($_SESSION['tmp_vendor_override']);
    if (function_exists('resolveVendorID')) resolveVendorID(true);

    echo json_encode([
        "success" => true,
        "message" => "Synced $synced transaction(s): $confirmed confirmed successful, $refunded failed & auto-refunded.",
        "synced" => $synced,
        "confirmed" => $confirmed,
        "refunded" => $refunded,
    ]);
    exit();
}

http_response_code(400);
echo json_encode(["success" => false, "message" => "Invalid action"]);
