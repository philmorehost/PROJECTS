<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-config.php");

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'failed', 'desc' => 'Method not allowed']);
    exit;
}

if (empty($get_logged_user_details) || empty($get_logged_user_details['username'])) {
    http_response_code(401);
    echo json_encode(['status' => 'failed', 'desc' => 'Session expired. Please log in again.']);
    exit;
}

if (function_exists('bc_validate_csrf')) {
    bc_validate_csrf(true);
}

$vid = (int)$get_logged_user_details['vendor_id'];
$uname = mysqli_real_escape_string($connection_server, (string)$get_logged_user_details['username']);
$ref = mysqli_real_escape_string($connection_server, trim((string)($_POST['ref'] ?? '')));
$pin = trim((string)($_POST['pin'] ?? ''));

if ($ref === '') {
    echo json_encode(['status' => 'failed', 'desc' => 'Missing transaction reference.']);
    exit;
}

$sql = "SELECT t.*, p.product_name, a.api_type
        FROM sas_transactions t
        LEFT JOIN sas_products p ON t.product_id = p.id AND t.vendor_id = p.vendor_id
        LEFT JOIN sas_apis a ON t.api_id = a.id AND t.vendor_id = a.vendor_id
        WHERE t.vendor_id = '$vid' AND t.username = '$uname' AND t.reference = '$ref'
        LIMIT 1";
$q = mysqli_query($connection_server, $sql);
if (!$q || mysqli_num_rows($q) !== 1) {
    echo json_encode(['status' => 'failed', 'desc' => 'Transaction not found.']);
    exit;
}
$tx = mysqli_fetch_assoc($q);

$api_type = strtolower(trim((string)($tx['api_type'] ?? '')));
$prod_name = strtolower(trim((string)($tx['product_name'] ?? '')));
$type_alt = strtolower(trim((string)($tx['type_alternative'] ?? '')));
$target = preg_replace('/\s+/', '', trim((string)($tx['product_unique_id'] ?? '')));
$amount = (float)($tx['amount'] ?? 0);
$desc_text = (string)($tx['description'] ?? '');

if ($api_type === '') {
    if (strpos($type_alt, 'airtime') !== false) $api_type = 'airtime';
    elseif (strpos($type_alt, 'sme data') !== false || strpos($type_alt, 'sme-data') !== false) $api_type = 'sme-data';
    elseif (strpos($type_alt, 'cg data') !== false || strpos($type_alt, 'cg-data') !== false) $api_type = 'cg-data';
    elseif (strpos($type_alt, 'dd data') !== false || strpos($type_alt, 'dd-data') !== false) $api_type = 'dd-data';
    elseif (strpos($type_alt, 'shared data') !== false || strpos($type_alt, 'shared-data') !== false) $api_type = 'shared-data';
    elseif (strpos($type_alt, 'cable') !== false) $api_type = 'cable';
    elseif (strpos($type_alt, 'electric') !== false) $api_type = 'electric';
    elseif (strpos($type_alt, 'betting') !== false) $api_type = 'betting';
    elseif (strpos($type_alt, 'exam') !== false) $api_type = 'exam';
}

if ($prod_name === '' && $type_alt !== '') {
    $parts = preg_split('/\s+/', $type_alt);
    $prod_name = strtolower(trim((string)($parts[0] ?? '')));
}

if (
    in_array($api_type, ['airtime', 'sme-data', 'cg-data', 'dd-data', 'shared-data', 'cable', 'electric', 'betting'], true)
    && $target !== ''
    && is_numeric($target)
    && function_exists('productIDPurchaseChecker')
) {
    $limit_type = in_array($api_type, ['sme-data', 'cg-data', 'dd-data', 'shared-data'], true) ? 'data' : $api_type;
    if (productIDPurchaseChecker($target, $limit_type, 'WEB_CHECK') === 'LIMIT_REACHED') {
        echo json_encode([
            'status' => 'failed',
            'code' => 'limit_reached',
            'limit_reached' => true,
            'desc' => "ABUSE LIMIT: Daily purchase limit reached for $target. This repeat purchase cannot be processed today."
        ]);
        exit;
    }
}

$get_vendor_details = is_array($select_vendor_table ?? null) ? $select_vendor_table : (is_array($get_vendor_details ?? null) ? $get_vendor_details : []);
$force_pin = (int)($force_security_pin_for_users ?? ($get_vendor_details['force_security_pin'] ?? 0));
if ($force_pin === 1 && $pin === '') {
    echo json_encode([
        'status' => 'failed',
        'code' => 'pin_required',
        'desc' => 'Enter your 4-digit Transaction PIN to complete this repeat purchase.'
    ]);
    exit;
}

$lvl = (int)($get_logged_user_details['account_level'] ?? 1);
$acc_level_table_name = ($lvl === 3) ? 'sas_api_parameter_values' : 'sas_smart_parameter_values';

$resolve_plan_code = function ($api_id, $product_id, $amt, $desc_hint, $svc_type = '', $svc_prod = '') use ($connection_server, $vid, $acc_level_table_name, $lvl) {
    $aid = (int)$api_id;
    $pid = (int)$product_id;
    $svc_tables = [
        'sme-data' => 'sas_sme_data_status',
        'cg-data' => 'sas_cg_data_status',
        'dd-data' => 'sas_dd_data_status',
        'shared-data' => 'sas_shared_data_status',
        'cable' => 'sas_cable_status',
        'exam' => 'sas_exam_status',
    ];
    if (($aid <= 0 || $pid <= 0) && $svc_type !== '' && $svc_prod !== '' && isset($svc_tables[$svc_type])) {
        $st_tbl = $svc_tables[$svc_type];
        $sp_esc = mysqli_real_escape_string($connection_server, $svc_prod);
        if ($aid <= 0) {
            $qs = mysqli_query($connection_server, "SELECT api_id FROM $st_tbl WHERE vendor_id='$vid' AND product_name='$sp_esc' LIMIT 1");
            if ($qs && ($rs = mysqli_fetch_assoc($qs))) $aid = (int)($rs['api_id'] ?? 0);
        }
        if ($pid <= 0) {
            $qp = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vid' AND product_name='$sp_esc' LIMIT 1");
            if ($qp && ($rp = mysqli_fetch_assoc($qp))) $pid = (int)($rp['id'] ?? 0);
        }
    }
    if ($aid <= 0 || $pid <= 0 || $amt <= 0) return '';
    $q_plans = mysqli_query($connection_server, "SELECT val_1, val_2, val_4 FROM $acc_level_table_name WHERE vendor_id='$vid' AND api_id='$aid' AND product_id='$pid' AND status='1'");
    if ((!$q_plans || mysqli_num_rows($q_plans) === 0) && $svc_type !== '' && $svc_prod !== '' && isset($svc_tables[$svc_type])) {
        $st_tbl = $svc_tables[$svc_type];
        $sp_esc = mysqli_real_escape_string($connection_server, $svc_prod);
        $qs = mysqli_query($connection_server, "SELECT api_id FROM $st_tbl WHERE vendor_id='$vid' AND product_name='$sp_esc' LIMIT 1");
        if ($qs && ($rs = mysqli_fetch_assoc($qs)) && (int)$rs['api_id'] > 0 && (int)$rs['api_id'] !== $aid) {
            $aid = (int)$rs['api_id'];
            $q_plans = mysqli_query($connection_server, "SELECT val_1, val_2, val_4 FROM $acc_level_table_name WHERE vendor_id='$vid' AND api_id='$aid' AND product_id='$pid' AND status='1'");
        }
    }
    if (!$q_plans) return '';
    $matches = [];
    $is_data_svc = in_array($svc_type, ['sme-data', 'cg-data', 'dd-data', 'shared-data'], true);
    while ($r = mysqli_fetch_assoc($q_plans)) {
        $matched = abs((float)$r['val_2'] - (float)$amt) < 0.01;
        if (!$matched && $is_data_svc && function_exists('bc_promo_resolve_data_plan_price')) {
            $pr = bc_promo_resolve_data_plan_price($connection_server, (int)$vid, (string)$svc_type, (string)$svc_prod, (string)$r['val_1'], (float)$r['val_2'], (int)$lvl, (int)$aid);
            if (!empty($pr['is_promo']) && abs((float)$pr['effective_price'] - (float)$amt) < 0.01) {
                $matched = true;
            }
        }
        if ($matched) {
            $matches[] = $r;
        }
    }
    if (count($matches) === 1) return (string)$matches[0]['val_1'];
    if (count($matches) > 1) {
        foreach ($matches as $m) {
            $v4 = trim((string)($m['val_4'] ?? ''));
            $v1 = trim((string)($m['val_1'] ?? ''));
            if (($v4 !== '' && stripos($desc_hint, $v4) !== false) || ($v1 !== '' && stripos($desc_hint, $v1) !== false)) {
                return $v1;
            }
        }
        return (string)$matches[0]['val_1'];
    }
    return '';
};

$purchase_method = 'WEB';
$json_response_encode = '';
$_POST['pin'] = $pin;

if ($api_type === 'airtime' && $prod_name !== '' && $target !== '' && $amount > 0) {
    $_POST['isp'] = $prod_name;
    $_POST['phone-number'] = $target;
    $_POST['amount'] = (string)$amount;
    include("func/airtime.php");
} elseif (in_array($api_type, ['sme-data', 'cg-data', 'dd-data', 'shared-data'], true) && $prod_name !== '' && $target !== '') {
    $plan_code = $resolve_plan_code($tx['api_id'] ?? 0, $tx['product_id'] ?? 0, $amount, $desc_text, $api_type, $prod_name);
    if ($plan_code === '') {
        echo json_encode([
            'status' => 'redirect',
            'desc' => 'Please select the data plan on the Data page.',
            'fallback_url' => 'Data.php?repeat_phone=' . rawurlencode($target)
        ]);
        exit;
    }
    $_POST['isp'] = $prod_name;
    $_POST['phone-number'] = $target;
    $_POST['type'] = $api_type;
    $_POST['quantity'] = $plan_code;
    $_POST['api-id'] = (string)(int)($tx['api_id'] ?? 0);
    include("func/data.php");
} elseif ($api_type === 'cable' && $prod_name !== '' && $target !== '') {
    $pkg = $resolve_plan_code($tx['api_id'] ?? 0, $tx['product_id'] ?? 0, $amount, $desc_text, 'cable', $prod_name);
    if ($pkg === '') {
        echo json_encode([
            'status' => 'redirect',
            'desc' => 'Please choose the Cable TV package.',
            'fallback_url' => 'Cable.php?repeat_iuc=' . rawurlencode($target)
        ]);
        exit;
    }
    unset($_SESSION['cable_name'], $_SESSION['cable_provider'], $_SESSION['iuc_number'], $_SESSION['cable_package']);
    $action_function = 1;
    $_POST['isp'] = $prod_name;
    $_POST['iuc-number'] = $target;
    $_POST['quantity'] = $pkg;
    include("func/cable.php");
} elseif ($api_type === 'electric' && $prod_name !== '' && $target !== '' && $amount > 0) {
    unset($_SESSION['meter_name'], $_SESSION['meter_provider'], $_SESSION['meter_type'], $_SESSION['meter_amount'], $_SESSION['meter_number']);
    $action_function = 1;
    $mtype = (stripos($desc_text, 'postpaid') !== false || stripos($type_alt, 'postpaid') !== false) ? 'postpaid' : 'prepaid';
    $_POST['epp'] = $prod_name;
    $_POST['type'] = $mtype;
    $_POST['meter-number'] = $target;
    $_POST['amount'] = (string)$amount;
    include("func/electric.php");
} elseif ($api_type === 'betting' && $prod_name !== '' && $target !== '' && $amount > 0) {
    unset($_SESSION['customer_name'], $_SESSION['customer_provider'], $_SESSION['customer_amount'], $_SESSION['customer_id']);
    $action_function = 1;
    $_POST['epp'] = $prod_name;
    $_POST['customer-id'] = $target;
    $_POST['amount'] = (string)$amount;
    include("func/betting.php");
} elseif ($api_type === 'exam' && $prod_name !== '') {
    $pkg = $resolve_plan_code($tx['api_id'] ?? 0, $tx['product_id'] ?? 0, $amount, $desc_text, 'exam', $prod_name);
    if ($pkg === '') {
        echo json_encode([
            'status' => 'redirect',
            'desc' => 'Please choose the exam package.',
            'fallback_url' => 'Exam.php'
        ]);
        exit;
    }
    $_POST['epp'] = $prod_name;
    $_POST['quantity'] = $pkg;
    include("func/exam.php");
} else {
    echo json_encode([
        'status' => 'failed',
        'desc' => 'Quick repeat is not supported for this transaction type.'
    ]);
    exit;
}

$decoded = json_decode((string)$json_response_encode, true);
if (!is_array($decoded)) {
    $decoded = ['status' => 'failed', 'desc' => 'Unable to process repeat purchase.'];
}

$bal_q = mysqli_query($connection_server, "SELECT balance FROM sas_users WHERE vendor_id='$vid' AND username='$uname' LIMIT 1");
$bal_row = $bal_q ? mysqli_fetch_assoc($bal_q) : null;
if ($bal_row && isset($bal_row['balance'])) {
    $decoded['new_balance'] = (float)$bal_row['balance'];
}

echo json_encode($decoded);
