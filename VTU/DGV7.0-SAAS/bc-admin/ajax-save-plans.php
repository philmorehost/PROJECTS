<?php
require_once __DIR__ . '/../func/bc-secure-session.php';

header('Content-Type: application/json');
bc_secure_session_start();
include("../func/bc-admin-config.php");
include_once(__DIR__ . "/../func/bc-pricing-notifications.php");

if (!isset($_SESSION["admin_session"])) {
    echo json_encode(["success" => false, "message" => "Unauthorized"]);
    exit();
}

$data = json_decode(file_get_contents("php://input"), true);

if (!$data || !isset($data['plans']) || !isset($data['network']) || !isset($data['api_id'])) {
    echo json_encode(["success" => false, "message" => "Missing data"]);
    exit();
}

$vid = $get_logged_admin_details["id"];
$network = mysqli_real_escape_string($connection_server, strtolower(trim((string)$data['network'])));
$api_id = mysqli_real_escape_string($connection_server, $data['api_id']);
$plans = $data['plans'];
$service_type = $data['type'] ?? '';

// Services where val_1 is the discount/commission % (no code-based plans)
$is_percent_service = in_array($service_type, ['airtime', 'electric', 'betting']);
$valid_exam_boards = ['waec', 'neco', 'nabteb', 'jamb', 'nbais', 'examinify'];

$product_id_cache = [];
$get_or_create_product_id = function($prod_name) use ($connection_server, $vid, $api_id, $service_type, &$product_id_cache) {
    if (isset($product_id_cache[$prod_name])) return $product_id_cache[$prod_name];
    $prod_esc = mysqli_real_escape_string($connection_server, $prod_name);
    $prod_q = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vid' AND product_name='$prod_esc' LIMIT 1");
    if (mysqli_num_rows($prod_q) == 0) {
        mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('$vid', '$prod_esc', '1')");
        $prod_q = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vid' AND product_name='$prod_esc' LIMIT 1");
    }
    $pid = (int)(mysqli_fetch_assoc($prod_q)['id'] ?? 0);
    if ($service_type === 'exam' && $pid > 0) {
        $st_q = mysqli_query($connection_server, "SELECT id FROM sas_exam_status WHERE vendor_id='$vid' AND product_name='$prod_esc' LIMIT 1");
        if ($st_q && mysqli_num_rows($st_q) == 0) {
            mysqli_query($connection_server, "INSERT INTO sas_exam_status (vendor_id, api_id, product_name, status) VALUES ('$vid', '$api_id', '$prod_esc', '1')");
        }
    }
    $data_status_map = [
        'sme-data'    => 'sas_sme_data_status',
        'cg-data'     => 'sas_cg_data_status',
        'shared-data' => 'sas_shared_data_status',
        'dd-data'     => 'sas_dd_data_status',
    ];
    if (isset($data_status_map[$service_type]) && $pid > 0) {
        $dst_tbl = $data_status_map[$service_type];
        $st_q = mysqli_query($connection_server, "SELECT id FROM $dst_tbl WHERE vendor_id='$vid' AND product_name='$prod_esc' LIMIT 1");
        if ($st_q && mysqli_num_rows($st_q) == 0) {
            mysqli_query($connection_server, "INSERT INTO $dst_tbl (vendor_id, api_id, product_name, status) VALUES ('$vid', '$api_id', '$prod_esc', '1')");
        }
    }
    $product_id_cache[$prod_name] = $pid;
    return $pid;
};

$count = 0;
$saved_boards = [];

$notify_mode = $is_percent_service ? 'discount_pct' : ($service_type === 'bulk-sms' ? 'unit_price' : 'plan_price');
$existing_prod_ids = [];
$all_pq = @mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vid'");
if ($all_pq) {
    while ($pr = mysqli_fetch_assoc($all_pq)) {
        $existing_prod_ids[] = (int)$pr['id'];
    }
}
$before_plan_snap = bc_pricing_snapshot_params($connection_server, (int)$vid, [(int)$api_id], $existing_prod_ids, $notify_mode);
$extra_disc_changes = [];
$before_dd_disc = ($service_type === 'dd-data' && function_exists('bc_dd_get_fetch_discounts')) ? bc_dd_get_fetch_discounts($connection_server, (int)$vid, $network) : null;
$before_cable_disc = ($service_type === 'cable' && function_exists('bc_cable_get_fetch_discounts')) ? bc_cable_get_fetch_discounts($connection_server, (int)$vid, $network) : null;
$before_exam_discs = [];

foreach($plans as $plan){
    $plan_network = $network;
    if ($service_type === 'exam') {
        $plan_exam = strtolower(trim((string)($plan['exam_type'] ?? '')));
        if ($plan_exam !== '' && in_array($plan_exam, $valid_exam_boards, true)) {
            $plan_network = $plan_exam;
        }
        if (!in_array($plan_network, $valid_exam_boards, true)) {
            continue;
        }
    }
    $product_id = $get_or_create_product_id($plan_network);
    if ($product_id <= 0) continue;

    $code_raw = trim((string)($plan['code'] ?? ''));
    if ($code_raw === '' && !$is_percent_service) continue;

    $code = mysqli_real_escape_string($connection_server, $code_raw);
    $name = mysqli_real_escape_string($connection_server, (string)($plan['name'] ?? $code_raw));
    $smart_price = mysqli_real_escape_string($connection_server, $plan['smartPrice'] ?? $plan['calculatedPrice'] ?? $plan['price']);
    $agent_price = $smart_price;
    $api_price = mysqli_real_escape_string($connection_server, $plan['apiPrice'] ?? $plan['calculatedPrice'] ?? $plan['price']);
    $days = (int)($plan['days'] ?? 30);

    $level_map = [
        'sas_smart_parameter_values' => $smart_price,
        'sas_agent_parameter_values' => $agent_price,
        'sas_api_parameter_values' => $api_price
    ];

    foreach($level_map as $table => $price){
        if($is_percent_service){
            // For percent-based services (airtime, electric, betting), val_1 stores the discount %.
            // There is one row per product; update val_1 directly.
            $check = mysqli_query($connection_server, "SELECT id FROM $table WHERE vendor_id='$vid' AND api_id='$api_id' AND product_id='$product_id' LIMIT 1");
            if($check && mysqli_num_rows($check) == 0){
                mysqli_query($connection_server, "INSERT INTO $table (vendor_id, api_id, product_id, val_1, val_4, status) VALUES ('$vid', '$api_id', '$product_id', '$price', '$name', 1)");
            } else {
                mysqli_query($connection_server, "UPDATE $table SET val_1='$price', val_4='$name' WHERE vendor_id='$vid' AND api_id='$api_id' AND product_id='$product_id'");
            }
        } else {
            // For code-based services (data, cable, exam, bulk-sms), val_1=code, val_2=price.
            $check = mysqli_query($connection_server, "SELECT * FROM $table WHERE vendor_id='$vid' AND api_id='$api_id' AND product_id='$product_id' AND val_1='$code'");
            if(mysqli_num_rows($check) == 0){
                mysqli_query($connection_server, "INSERT INTO $table (vendor_id, api_id, product_id, val_1, val_2, val_3, val_4, status) VALUES ('$vid', '$api_id', '$product_id', '$code', '$price', '$days', '$name', 1)");
            } else {
                mysqli_query($connection_server, "UPDATE $table SET val_2='$price', val_3='$days', val_4='$name' WHERE vendor_id='$vid' AND api_id='$api_id' AND product_id='$product_id' AND val_1='$code'");
            }
        }
    }
    $saved_boards[$plan_network] = strtoupper($plan_network);
    $count++;
}

if ($service_type === 'dd-data' && (isset($data['smart_disc']) || isset($data['api_disc'])) && function_exists('bc_dd_save_fetch_discounts')) {
    bc_dd_save_fetch_discounts($connection_server, (int)$vid, $network, $data['smart_disc'] ?? 0, $data['api_disc'] ?? 0);
    if ($before_dd_disc && function_exists('bc_dd_get_fetch_discounts')) {
        $after_dd_disc = bc_dd_get_fetch_discounts($connection_server, (int)$vid, $network);
        if (abs((float)$after_dd_disc['smart'] - (float)$before_dd_disc['smart']) >= 0.005) {
            $extra_disc_changes[] = ['label' => strtoupper($network) . ' Direct Data Discount (Personal)', 'old' => bc_pricing_fmt_pct($before_dd_disc['smart']), 'new' => bc_pricing_fmt_pct($after_dd_disc['smart']), 'favorable' => ($after_dd_disc['smart'] > $before_dd_disc['smart'])];
        }
        if (abs((float)$after_dd_disc['api'] - (float)$before_dd_disc['api']) >= 0.005) {
            $extra_disc_changes[] = ['label' => strtoupper($network) . ' Direct Data Discount (Business)', 'old' => bc_pricing_fmt_pct($before_dd_disc['api']), 'new' => bc_pricing_fmt_pct($after_dd_disc['api']), 'favorable' => ($after_dd_disc['api'] > $before_dd_disc['api'])];
        }
    }
}
if ($service_type === 'cable' && (isset($data['smart_disc']) || isset($data['api_disc'])) && function_exists('bc_cable_save_fetch_discounts')) {
    bc_cable_save_fetch_discounts($connection_server, (int)$vid, $network, $data['smart_disc'] ?? 0, $data['api_disc'] ?? 0);
    if ($before_cable_disc && function_exists('bc_cable_get_fetch_discounts')) {
        $after_cable_disc = bc_cable_get_fetch_discounts($connection_server, (int)$vid, $network);
        if (abs((float)$after_cable_disc['smart'] - (float)$before_cable_disc['smart']) >= 0.005) {
            $extra_disc_changes[] = ['label' => strtoupper($network) . ' Cable Discount (Personal)', 'old' => bc_pricing_fmt_pct($before_cable_disc['smart']), 'new' => bc_pricing_fmt_pct($after_cable_disc['smart']), 'favorable' => ($after_cable_disc['smart'] > $before_cable_disc['smart'])];
        }
        if (abs((float)$after_cable_disc['api'] - (float)$before_cable_disc['api']) >= 0.005) {
            $extra_disc_changes[] = ['label' => strtoupper($network) . ' Cable Discount (Business)', 'old' => bc_pricing_fmt_pct($before_cable_disc['api']), 'new' => bc_pricing_fmt_pct($after_cable_disc['api']), 'favorable' => ($after_cable_disc['api'] > $before_cable_disc['api'])];
        }
    }
}
if ($service_type === 'exam' && (isset($data['smart_disc']) || isset($data['api_disc'])) && function_exists('bc_exam_save_fetch_discounts')) {
    $boards_to_save = !empty($saved_boards) ? array_keys($saved_boards) : (($network !== 'all') ? [$network] : []);
    foreach ($boards_to_save as $exam_board_name) {
        $before_ed = function_exists('bc_exam_get_fetch_discounts') ? bc_exam_get_fetch_discounts($connection_server, (int)$vid, (string)$exam_board_name) : null;
        bc_exam_save_fetch_discounts($connection_server, (int)$vid, (string)$exam_board_name, $data['smart_disc'] ?? 0, $data['api_disc'] ?? 0);
        if ($before_ed && function_exists('bc_exam_get_fetch_discounts')) {
            $after_ed = bc_exam_get_fetch_discounts($connection_server, (int)$vid, (string)$exam_board_name);
            if (abs((float)$after_ed['smart'] - (float)$before_ed['smart']) >= 0.005) {
                $extra_disc_changes[] = ['label' => strtoupper((string)$exam_board_name) . ' Exam Discount (Personal)', 'old' => bc_pricing_fmt_pct($before_ed['smart']), 'new' => bc_pricing_fmt_pct($after_ed['smart']), 'favorable' => ($after_ed['smart'] > $before_ed['smart'])];
            }
            if (abs((float)$after_ed['api'] - (float)$before_ed['api']) >= 0.005) {
                $extra_disc_changes[] = ['label' => strtoupper((string)$exam_board_name) . ' Exam Discount (Business)', 'old' => bc_pricing_fmt_pct($before_ed['api']), 'new' => bc_pricing_fmt_pct($after_ed['api']), 'favorable' => ($after_ed['api'] > $before_ed['api'])];
            }
        }
    }
}

$after_prod_ids = array_values(array_unique(array_merge($existing_prod_ids, array_values($product_id_cache))));
if ($service_type !== '') {
    bc_pricing_diff_and_notify($connection_server, (int)$vid, (string)$service_type, $before_plan_snap, [(int)$api_id], $after_prod_ids, $notify_mode, $extra_disc_changes);
}

$target_label = !empty($saved_boards) ? implode(', ', $saved_boards) : strtoupper($network);
echo json_encode(["success" => true, "message" => "Successfully saved $count plan(s) for $target_label"]);
?>
