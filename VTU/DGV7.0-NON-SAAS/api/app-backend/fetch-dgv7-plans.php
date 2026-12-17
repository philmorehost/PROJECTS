<?php
// Diagnostics must never reach the body: this answer is parsed as JSON by ANOTHER DGV7 install, and
// a single notice printed before the payload reads to that client as "Invalid format returned from
// DGV7 provider" - a message that points at the wrong end of the connection. Every sibling under
// api/app-backend/ starts with this for the same reason; this file was the exception.
error_reporting(0);
header('Content-Type: application/json');
include("app-config.php");
if (is_file(__DIR__ . "/../../func/bc-promo-ads.php")) {
    include_once(__DIR__ . "/../../func/bc-promo-ads.php");
}

try {
    // Read the API key from every place a DGV7 client may put it. Reading ONLY the Authorization
    // header made this endpoint answer "Missing API Key" on any host where PHP cannot see that
    // header - which is common on cPanel/LiteSpeed, and also happens whenever cURL follows a
    // redirect to another host, because cURL drops custom headers in that case.
    $auth_header = '';

    // apache_request_headers() only exists under some SAPIs - guard it instead of fataling.
    if (function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        if (is_array($headers)) {
            $auth_header = $headers['Authorization'] ?? ($headers['authorization'] ?? '');
        }
    }
    if ($auth_header === '') {
        $auth_header = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    }

    $api_key = '';
    if (is_string($auth_header) && preg_match('/Bearer\s+(\S+)/i', $auth_header, $matches)) {
        $api_key = trim($matches[1]);
    }
    if ($api_key === '') {
        $api_key = trim((string)($_GET['api_key'] ?? ($_POST['api_key'] ?? '')));
    }
    if ($api_key === '') {
        // The rest of the DGV7 ecosystem posts the key in the request body, so accept that shape.
        $raw_body = file_get_contents('php://input');
        if (is_string($raw_body) && $raw_body !== '') {
            $body_json = json_decode($raw_body, true);
            if (is_array($body_json) && !empty($body_json['api_key'])) {
                $api_key = trim((string)$body_json['api_key']);
            }
        }
    }
    if ($api_key === '' && !empty($_SERVER['PHP_AUTH_PW'])) {
        $api_key = trim((string)$_SERVER['PHP_AUTH_PW']);
    }

    if ($api_key === '') {
        throw new Error("Missing API Key");
    }

    $api_key_esc = mysqli_real_escape_string($connection_server, $api_key);
    $user_q = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE api_key='$api_key_esc' LIMIT 1");
    if (mysqli_num_rows($user_q) == 0) {
        throw new Error("Invalid API Key");
    }
    
    $user = mysqli_fetch_assoc($user_q);
    bc_enrollment_api_guard($user);
    // The same access rule the sibling web/api/*-plans.php endpoints apply: this catalogue is only
    // served to an API user the SELLER has approved. Without it, a suspended or still-pending key
    // could keep reading prices, and "activate another vendor's API" would mean nothing.
    if ((int)($user['status'] ?? 0) !== 1 || !empty($user['is_blocked']) || (int)($user['api_status'] ?? 0) !== 1) {
        throw new Error("API approval needed, Contact Admin");
    }
    if (function_exists('bc_fintech_developer_api_allowed') && !bc_fintech_developer_api_allowed($user)) {
        throw new Error("Developer API access is restricted to business accounts");
    }
    if (function_exists('bc_api_key_is_expired') && bc_api_key_is_expired($user)) {
        throw new Error("API Key expired");
    }
    $vendor_id = $user['vendor_id'];
    $account_level = (int)$user['account_level'];
    
    $table_map = [
        1 => 'sas_smart_parameter_values',
        2 => 'sas_smart_parameter_values',
        3 => 'sas_api_parameter_values'
    ];
    $pricing_table = $table_map[$account_level] ?? 'sas_smart_parameter_values';

    $network = mysqli_real_escape_string($connection_server, $_GET['network'] ?? '');
    $type = mysqli_real_escape_string($connection_server, $_GET['type'] ?? '');

    if (!$network || !$type) {
        throw new Error("Missing network or type parameters");
    }

    $type_map = [
        'dd' => 'dd-data',
        'sme' => 'sme-data',
        'shared' => 'shared-data',
        'cg' => 'cg-data',
        'airtime' => 'airtime',
        'cable' => 'cable',
        'electric' => 'electric',
        'exam' => 'exam',
        'betting' => 'betting'
    ];
    $api_type = $type_map[$type] ?? $type;

    $val_col = in_array($api_type, ['airtime', 'electric', 'betting']) ? 'val_1' : 'val_2';

    $prod_q = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vendor_id' AND product_name='$network' LIMIT 1");
    if (mysqli_num_rows($prod_q) == 0) {
        throw new Error("Product $network not found");
    }
    $product_id = mysqli_fetch_assoc($prod_q)['id'];

    $api_ids_q = mysqli_query($connection_server, "SELECT id FROM sas_apis WHERE vendor_id='$vendor_id' AND api_type='$api_type'");
    $api_ids = [];
    while ($arow = mysqli_fetch_assoc($api_ids_q)) {
        $api_ids[] = $arow['id'];
    }

    if (empty($api_ids)) {
        throw new Error("No upstream API configured for $api_type");
    }

    $api_list = implode(',', $api_ids);
    $plans = [];
    $is_data_api = in_array($api_type, ['sme-data', 'cg-data', 'dd-data', 'shared-data'], true);
    $plans_q = mysqli_query($connection_server, "SELECT api_id, val_1, $val_col, val_3, val_4 FROM $pricing_table WHERE vendor_id='$vendor_id' AND product_id='$product_id' AND api_id IN ($api_list) AND status=1 GROUP BY val_1");
    
    while ($p = mysqli_fetch_assoc($plans_q)) {
        $base_price = (float)$p[$val_col];
        $eff_price = $base_price;
        $is_promo = false;
        if ($is_data_api && function_exists('bc_promo_resolve_data_plan_price')) {
            $pr = bc_promo_resolve_data_plan_price($connection_server, (int)$vendor_id, (string)$api_type, (string)$network, (string)$p['val_1'], $base_price, (int)$account_level, (int)$p['api_id']);
            if (!empty($pr['is_promo'])) {
                $eff_price = (float)$pr['effective_price'];
                $is_promo = true;
            }
        }
        $plan_item = [
            'name' => !empty($p['val_4']) ? $p['val_4'] : strtoupper($network) . " " . str_replace(["_", "-"], " ", strtoupper($p['val_1'])),
            'code' => $p['val_1'],
            'price' => $eff_price,
            'days' => (int)($p['val_3'] ?? 30)
        ];
        if ($is_promo) {
            $plan_item['original_price'] = $base_price;
            $plan_item['is_promo'] = true;
        }
        $plans[] = $plan_item;
    }

    usort($plans, function($a, $b) {
        return $a['days'] <=> $b['days'];
    });

    echo json_encode(["success" => true, "plans" => $plans]);

} catch (Error $e) {
    echo json_encode(["success" => false, "message" => $e->getMessage()]);
} catch (Exception $e) {
    echo json_encode(["success" => false, "message" => $e->getMessage()]);
}
?>
