<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include("../func/bc-admin-config.php");
if (is_file(__DIR__ . "/../func/bc-promo-ads.php")) {
    include_once(__DIR__ . "/../func/bc-promo-ads.php");
}
include_once(__DIR__ . "/../func/bc-pricing-notifications.php");

if (isset($_GET["action"]) && isset($_GET["product_id"]) && isset($_GET["val_1"]) && isset($_GET["api_id"])) {
    $action = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["action"])));
    $product_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["product_id"])));
    $val_1 = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["val_1"])));
    $api_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["api_id"])));
    $pricing_tables = ['sas_smart_parameter_values', 'sas_agent_parameter_values', 'sas_api_parameter_values'];
    $vid = (int)$get_logged_admin_details["id"];
    $info_q = @mysqli_query($connection_server, "SELECT s.val_4, p.product_name FROM sas_smart_parameter_values s LEFT JOIN sas_products p ON p.id=s.product_id WHERE s.vendor_id='$vid' AND s.product_id='$product_id' AND s.val_1='$val_1' AND s.api_id='$api_id' LIMIT 1");
    $info_r = $info_q ? mysqli_fetch_assoc($info_q) : null;
    $item_lbl = 'Shared Data — ' . trim(strtoupper((string)($info_r['product_name'] ?? '')) . ' ' . ((string)($info_r['val_4'] ?? '') !== '' ? $info_r['val_4'] : strtoupper($val_1)));

    if ($action == "enable" || $action == "disable") {
        $new_status = ($action == "enable") ? 1 : 0;
        foreach ($pricing_tables as $table) {
            mysqli_query($connection_server, "UPDATE $table SET status='$new_status' WHERE vendor_id='$vid' && product_id='$product_id' && val_1='$val_1' && api_id='$api_id'");
        }
        bc_pricing_notify_status($connection_server, $vid, 'shared-data', $item_lbl, ($new_status === 1));
        $_SESSION["product_purchase_response"] = "Package status updated successfully.";

    } elseif ($action == "delete") {
        foreach ($pricing_tables as $table) {
            mysqli_query($connection_server, "DELETE FROM $table WHERE vendor_id='$vid' && product_id='$product_id' && val_1='$val_1' && api_id='$api_id'");
        }
        bc_pricing_notify_deleted($connection_server, $vid, 'shared-data', $item_lbl);
        $_SESSION["product_purchase_response"] = "Package deleted successfully.";

    } else {
        $_SESSION["product_purchase_response"] = "Invalid action.";
    }
    header("Location: SharedData.php");
    exit();
}

if (isset($_POST["update-key"])) {
    $api_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["api-id"])));
    $apikey = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["api-key"])));
    $apistatus = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["api-status"])));

    if (!empty($api_id) && is_numeric($api_id)) {
        if (!empty($apikey)) {
            if (is_numeric($apistatus) && in_array($apistatus, array("0", "1"))) {
                $select_api_lists = mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && id='$api_id' && api_type='shared-data'");
                if (mysqli_num_rows($select_api_lists) == 1) {
                    $api_row = mysqli_fetch_assoc($select_api_lists);
                    $prev_api_status = (int)($api_row['status'] ?? 1);
                    mysqli_query($connection_server, "UPDATE sas_apis SET api_key='$apikey', status='$apistatus' WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && id='$api_id' && api_type='shared-data'");
                    bc_pricing_notify_api_status_change($connection_server, (int)$get_logged_admin_details["id"], 'shared-data', (string)($api_row['api_base_url'] ?? ''), $prev_api_status, (int)$apistatus);
                    //APIkey Updated Successfully
                    $json_response_array = array("desc" => "APIkey Updated Successfully");
                    $json_response_encode = json_encode($json_response_array, true);
                } else {
                    //API Doesnt Exists
                    $json_response_array = array("desc" => "API Doesnt Exists");
                    $json_response_encode = json_encode($json_response_array, true);
                }
            } else {
                //Invalid API Status
                $json_response_array = array("desc" => "Invalid API Status");
                $json_response_encode = json_encode($json_response_array, true);
            }
        } else {
            //Apikey Field Empty
            $json_response_array = array("desc" => "Apikey Field Empty");
            $json_response_encode = json_encode($json_response_array, true);
        }
    } else {
        //Invalid Apikey Website
        $json_response_array = array("desc" => "Invalid Apikey Website");
        $json_response_encode = json_encode($json_response_array, true);
    }
    $json_response_decode = json_decode($json_response_encode, true);
    $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

include_once("../func/bc-product-actions.php");
handle_product_actions($connection_server, $get_logged_admin_details);

if (isset($_POST["clear-all-plans"])) {
    $vid = $get_logged_admin_details["id"];
    $api_q = mysqli_query($connection_server, "SELECT id FROM sas_apis WHERE vendor_id='$vid' AND api_type='shared-data'");
    $api_ids = [];
    while ($r = mysqli_fetch_assoc($api_q))
        $api_ids[] = $r['id'];

    $cleared_any = false;
    if (!empty($api_ids)) {
        $api_list = implode(',', $api_ids);
        mysqli_query($connection_server, "DELETE FROM sas_smart_parameter_values WHERE vendor_id='$vid' AND api_id IN ($api_list)");
        if (mysqli_affected_rows($connection_server) > 0) $cleared_any = true;
        mysqli_query($connection_server, "DELETE FROM sas_agent_parameter_values WHERE vendor_id='$vid' AND api_id IN ($api_list)");
        if (mysqli_affected_rows($connection_server) > 0) $cleared_any = true;
        mysqli_query($connection_server, "DELETE FROM sas_api_parameter_values WHERE vendor_id='$vid' AND api_id IN ($api_list)");
        if (mysqli_affected_rows($connection_server) > 0) $cleared_any = true;
        $_SESSION["product_purchase_response"] = "All Shared Data plans cleared successfully.";
    } else {
        $item_name_array = array("mtn", "airtel", "glo", "9mobile");
        foreach ($item_name_array as $pname) {
            $pq = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vid' AND product_name='$pname' LIMIT 1");
            if ($row = mysqli_fetch_assoc($pq)) {
                $pid = $row['id'];
                mysqli_query($connection_server, "DELETE FROM sas_smart_parameter_values WHERE vendor_id='$vid' AND product_id='$pid' AND (val_1 LIKE '%mb%' OR val_1 LIKE '%gb%')");
                if (mysqli_affected_rows($connection_server) > 0) $cleared_any = true;
                mysqli_query($connection_server, "DELETE FROM sas_agent_parameter_values WHERE vendor_id='$vid' AND product_id='$pid' AND (val_1 LIKE '%mb%' OR val_1 LIKE '%gb%')");
                if (mysqli_affected_rows($connection_server) > 0) $cleared_any = true;
                mysqli_query($connection_server, "DELETE FROM sas_api_parameter_values WHERE vendor_id='$vid' AND product_id='$pid' AND (val_1 LIKE '%mb%' OR val_1 LIKE '%gb%')");
                if (mysqli_affected_rows($connection_server) > 0) $cleared_any = true;
            }
        }
        $_SESSION["product_purchase_response"] = "Shared Data plans cleared from pricing table.";
    }
    if ($cleared_any) {
        bc_pricing_notify_deleted($connection_server, (int)$vid, 'shared-data', 'Shared Data (All Plans)');
    }
    header("Location: SharedData.php");
    exit();
}

$shared_product_varieties = array(
    "mtn" => array("1gb", "2.5gb", "5gb", "10gb"),
    "airtel" => array(),
    "glo" => array("1gb", "3gb", "5gb"),
    "9mobile" => array()
);
bc_data_admin_handle_requests($connection_server, $get_logged_admin_details, "shared-data", "sas_shared_data_status", $shared_product_varieties, "SharedData.php");

if (isset($_POST["update-price"])) {
    $api_id_array = $_POST["api-id"];
    $product_id_array = $_POST["product-id"];
    $product_code_1_array = $_POST["product-code-1"];
    $product_name_array = $_POST["product-name"];
    $product_days_array = $_POST["product-days"];
    $smart_price_array = $_POST["smart-price"];
    $api_price_array = $_POST["api-price"];
    $account_level_table_name_arrays = array("sas_smart_parameter_values", "sas_agent_parameter_values", "sas_api_parameter_values");
    if (count($api_id_array) == count($product_id_array)) {
        $vid = (int)$get_logged_admin_details["id"];
        $all_type_apis = [];
        $aq_all = mysqli_query($connection_server, "SELECT id FROM sas_apis WHERE vendor_id='$vid' AND api_type='shared-data'");
        if ($aq_all) { while ($ar = mysqli_fetch_assoc($aq_all)) $all_type_apis[] = (int)$ar['id']; }
        $before_snap = bc_pricing_snapshot_params($connection_server, $vid, $all_type_apis, $product_id_array, 'plan_price');
        foreach ($api_id_array as $index => $api_id) {
            $api_id = $api_id_array[$index];
            $product_id = $product_id_array[$index];
            $product_code_1 = $product_code_1_array[$index];
            $product_name_4 = mysqli_real_escape_string($connection_server, $product_name_array[$index]);
            $product_days = $product_days_array[$index];
            $smart_price = $smart_price_array[$index];
            $agent_price = $smart_price;
            $api_price = $api_price_array[$index];
            $get_selected_api_list = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && id='$api_id'"));
            $select_api_list_with_api_type = mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && api_type='" . $get_selected_api_list["api_type"] . "'");
            if (mysqli_num_rows($select_api_list_with_api_type) > 0) {
                while ($refined_api_id = mysqli_fetch_assoc($select_api_list_with_api_type)) {
                    $smart_product_pricing_table = mysqli_query($connection_server, "SELECT * FROM " . $account_level_table_name_arrays[0] . " WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && api_id='" . $refined_api_id["id"] . "' && product_id='$product_id' && val_1='$product_code_1'");
                    if (mysqli_num_rows($smart_product_pricing_table) == 0) {
                        mysqli_query($connection_server, "INSERT INTO " . $account_level_table_name_arrays[0] . " (vendor_id, api_id, product_id, val_1, val_2, val_3, val_4) VALUES ('" . $get_logged_admin_details["id"] . "', '" . $refined_api_id["id"] . "', '$product_id', '$product_code_1', '$smart_price', '$product_days', '$product_name_4')");
                    } else {
                        mysqli_query($connection_server, "UPDATE " . $account_level_table_name_arrays[0] . " SET vendor_id='" . $get_logged_admin_details["id"] . "', api_id='" . $refined_api_id["id"] . "', product_id='$product_id', val_1='$product_code_1', val_2='$smart_price', val_3='$product_days', val_4='$product_name_4' WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && api_id='" . $refined_api_id["id"] . "' && product_id='$product_id' && val_1='$product_code_1'");
                    }

                    $agent_product_pricing_table = mysqli_query($connection_server, "SELECT * FROM " . $account_level_table_name_arrays[1] . " WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && api_id='" . $refined_api_id["id"] . "' && product_id='$product_id' && val_1='$product_code_1'");
                    if (mysqli_num_rows($agent_product_pricing_table) == 0) {
                        mysqli_query($connection_server, "INSERT INTO " . $account_level_table_name_arrays[1] . " (vendor_id, api_id, product_id, val_1, val_2, val_3, val_4) VALUES ('" . $get_logged_admin_details["id"] . "', '" . $refined_api_id["id"] . "', '$product_id', '$product_code_1', '$agent_price', '$product_days', '$product_name_4')");
                    } else {
                        mysqli_query($connection_server, "UPDATE " . $account_level_table_name_arrays[1] . " SET vendor_id='" . $get_logged_admin_details["id"] . "', api_id='" . $refined_api_id["id"] . "', product_id='$product_id', val_1='$product_code_1', val_2='$agent_price', val_3='$product_days', val_4='$product_name_4' WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && api_id='" . $refined_api_id["id"] . "' && product_id='$product_id' && val_1='$product_code_1'");
                    }

                    $api_product_pricing_table = mysqli_query($connection_server, "SELECT * FROM " . $account_level_table_name_arrays[2] . " WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && api_id='" . $refined_api_id["id"] . "' && product_id='$product_id' && val_1='$product_code_1'");
                    if (mysqli_num_rows($api_product_pricing_table) == 0) {
                        mysqli_query($connection_server, "INSERT INTO " . $account_level_table_name_arrays[2] . " (vendor_id, api_id, product_id, val_1, val_2, val_3, val_4) VALUES ('" . $get_logged_admin_details["id"] . "', '" . $refined_api_id["id"] . "', '$product_id', '$product_code_1', '$api_price', '$product_days', '$product_name_4')");
                    } else {
                        mysqli_query($connection_server, "UPDATE " . $account_level_table_name_arrays[2] . " SET vendor_id='" . $get_logged_admin_details["id"] . "', api_id='" . $refined_api_id["id"] . "', product_id='$product_id', val_1='$product_code_1', val_2='$api_price', val_3='$product_days', val_4='$product_name_4' WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && api_id='" . $refined_api_id["id"] . "' && product_id='$product_id' && val_1='$product_code_1'");
                    }
                }
            }
        }
        bc_pricing_diff_and_notify($connection_server, $vid, 'shared-data', $before_snap, $all_type_apis, $product_id_array, 'plan_price');
        //Price Updated Successfully
        $json_response_array = array("desc" => "Price Updated Successfully");
        $json_response_encode = json_encode($json_response_array, true);
    } else {
        //Product Connection Error
        $json_response_array = array("desc" => "Product Connection Error");
        $json_response_encode = json_encode($json_response_array, true);
    }
    $json_response_decode = json_decode($json_response_encode, true);
    $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

$csv_price_level_array = [];
$csv_price_level_array[] = "product_name,personal_level,business_level,days";

?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Shared Data API | " . ($get_all_super_admin_site_details["site_title"]), array("area" => "admin"));
?>

<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "SHARED DATA API", "crumb" => "Home / Shared Data")); ?><!-- End Page Title -->

    <section class="section dashboard">
        <div class="row g-4">
            <?php
            $is_fetcher_allowed = false;
            $current_api_type = 'shared-data';
            $installed_gateways = [];
            $check_fetcher_query = mysqli_query($connection_server, "SELECT id, api_base_url FROM sas_apis WHERE vendor_id='" . $get_logged_admin_details["id"] . "' AND api_type='$current_api_type'");
            while ($api_row = mysqli_fetch_assoc($check_fetcher_query)) {
                $url = $api_row['api_base_url'];
                $url_esc = mysqli_real_escape_string($connection_server, $url);
                $is_local = (mysqli_num_rows(mysqli_query($connection_server, "SELECT id FROM sas_vendors WHERE website_url='$url_esc'")) > 0);
                $is_external = (stripos($url, 'vtpass.com') !== false || stripos($url, 'clubkonnect.com') !== false || stripos($url, 'nellobytesystems.com') !== false || stripos($url, 'hdkdata') !== false || stripos($url, 'rpidatang') !== false);
                // Another DGV7 install (possibly on another server) is a fetchable provider too. It has
                // no $sas_vendors row in THIS database, so $is_local stayed false and the whole
                // Variation Fetcher card was never rendered for it.
                $is_dgv7 = bc_remote_vendor_is_candidate($url);

                if ($is_external || $is_local || $is_dgv7) {
                    $is_fetcher_allowed = true;
                    if (stripos($url, 'vtpass.com') !== false)
                        $installed_gateways['vtpass'] = ['label' => 'VTPASS', 'api_id' => (int)$api_row['id']];
                    elseif (stripos($url, 'clubkonnect.com') !== false || stripos($url, 'nellobytesystems.com') !== false)
                        $installed_gateways['clubkonnect'] = ['label' => 'CLUBKONNECT', 'api_id' => (int)$api_row['id']];
                    elseif (stripos($url, 'hdkdata') !== false)
                        $installed_gateways[$url] = ['label' => 'HDKDATA (Live Prices)', 'api_id' => (int)$api_row['id']];
                    elseif (stripos($url, 'rpidatang') !== false)
                        $installed_gateways[$url] = ['label' => 'RPIDATANG (Live Prices)', 'api_id' => (int)$api_row['id']];
                    elseif ($is_local)
                        $installed_gateways[$url] = ['label' => strtoupper($url), 'api_id' => (int)$api_row['id']];
                    elseif ($is_dgv7)
                        $installed_gateways[$url] = ['label' => strtoupper($url) . ' (DGV7)', 'api_id' => (int)$api_row['id']];
                }
            }
            ?>
            <?php if ($is_fetcher_allowed): ?>
                <!-- Variation Fetcher Card -->
                <div class="col-12">
                    <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
                        <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                            <h5 class="card-title mb-0"><i class="bi bi-cloud-arrow-down me-2 text-primary"></i>Shared Data
                                Package Plan Variation Fetcher</h5>
                            <button class="btn btn-sm btn-outline-info rounded-pill px-3" type="button"
                                data-bs-toggle="collapse" data-bs-target="#fetcherGuide">
                                <i class="bi bi-info-circle me-1"></i> How to use
                            </button>
                        </div>
                        <div class="card-body p-4">
                            <div class="collapse mb-3" id="fetcherGuide">
                                <div class="alert alert-info border-0 shadow-sm rounded-4 mb-0">
                                    <h6 class="fw-bold mb-2 text-dark"><i class="bi bi-lightbulb me-2"></i>Usage Guide:</h6>
                                    <ol class="small mb-0 text-dark">
                                        <li>Select the <strong>Network</strong> and <strong>Gateway</strong> provider.</li>
                                        <li>Enter your desired <strong>Markup</strong> percentages (e.g., set Personal % to 5
                                            to add a 5% markup).</li>
                                        <li>Click <strong>Fetch Plans</strong> to load the latest available packages from
                                            the provider.</li>
                                        <li>Click <strong>Apply</strong> on a single plan to preview it in the pricing table
                                            below, or click <strong>Apply All</strong> to save all fetched plans directly to
                                            your database.</li>
                                        <li><strong>Important:</strong> If you use "Apply" for individual plans, remember to
                                            click <strong>Save All Changes</strong> at the bottom of the pricing table to
                                            permanently save them.</li>
                                    </ol>
                                </div>
                            </div>
                            <div class="row g-3">
                                <div class="col-md-3">
                                    <label class="form-label small fw-bold">Select Network</label>
                                    <select id="fetch-network" class="form-select">
                                        <option value="mtn">MTN</option>
                                        <option value="airtel">AIRTEL</option>
                                        <option value="glo">GLO</option>
                                        <option value="9mobile">9MOBILE</option>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small fw-bold">Select Gateway</label>
                                    <select id="fetch-gateway" class="form-select">
                                        <?php foreach ($installed_gateways as $val => $gw_info): ?>
                                            <option value="<?php echo htmlspecialchars($val); ?>" data-api-id="<?php echo (int)$gw_info['api_id']; ?>"><?php echo htmlspecialchars($gw_info['label']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-1">
                                    <label class="form-label small fw-bold">Prov. %</label>
                                    <input type="number" id="provider-disc" class="form-control" value="0" step="any">
                                </div>
                                <div class="col-md-1">
                                    <label class="form-label small fw-bold">Personal %</label>
                                    <input type="number" id="smart-disc" class="form-control" value="0" step="any">
                                </div>
                                <div class="col-md-1">
                                    <label class="form-label small fw-bold">Business %</label>
                                    <input type="number" id="api-disc" class="form-control" value="0" step="any">
                                </div>
                                <div class="col-md-2 d-flex align-items-end">
                                    <button type="button" onclick="fetchVariations();"
                                        class="btn btn-primary w-100 fw-bold">Fetch Plans</button>
                                </div>
                            </div>

                            <div id="fetch-results" class="mt-4" style="display:none;">
                                <div class="table-responsive">
                                    <table class="table table-sm table-hover align-middle">
                                        <thead class="bg-light">
                                            <tr>
                                                <th>Plan Name</th>
                                                <th>Code</th>
                                                <th>Provider Price</th>
                                                <th>New Price</th>
                                                <th>Profit</th>
                                                <th>Validity</th>
                                                <th>Action</th>
                                            </tr>
                                        </thead>
                                        <tbody id="fetch-tbody"></tbody>
                                    </table>
                                </div>
                                <div class="mt-3 text-end">
                                    <button type="button" onclick="applyAllFetched();" class="btn btn-success fw-bold">Apply
                                        All to Pricing Table</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!-- API Setting & Installation Column -->
            <div class="col-lg-4">
                <div class="card shadow-sm border-0 rounded-4 mb-4">
                    <div class="card-header bg-white py-3 border-0">
                        <h5 class="card-title mb-0 text-danger"><i class="bi bi-trash me-2"></i>Danger Zone</h5>
                    </div>
                    <div class="card-body p-4 text-center">
                        <p class="small text-muted mb-4">Wipe all Shared Data plans from the pricing table. Use this
                            when switching API providers.</p>
                        <form method="post" action=""
                            onsubmit="return confirm('Are you sure you want to clear ALL Shared Data pricing plans? This cannot be undone.');">
                            <button name="clear-all-plans" type="submit"
                                class="btn btn-outline-danger w-100 rounded-3 fw-bold">
                                <i class="bi bi-eraser-fill me-2"></i>Clear All Shared Plans
                            </button>
                        </form>
                    </div>
                </div>
                <div class="card shadow-sm border-0 rounded-4 mb-4">
                    <div class="card-header bg-white py-3 border-0">
                        <h5 class="card-title mb-0"><i class="bi bi-gear-wide-connected me-2 text-primary"></i>API
                            Setting</h5>
                    </div>
                    <div class="card-body p-4">
              <?php if (function_exists('bc_adm_render_api_info_box')) bc_adm_render_api_info_box('shared-data'); ?>
                        <form method="post" action="">
                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">Gateway API</label>
                                <select id="" name="api-id" onchange="getWebApikey(this);" class="form-select rounded-3"
                                    required>
                                    <?php
                                    $get_api_lists = mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && api_type='shared-data'");
                                    if (mysqli_num_rows($get_api_lists) >= 1) {
                                        echo '<option value="" default hidden selected>Choose API</option>';
                                        while ($api_details = mysqli_fetch_assoc($get_api_lists)) {
                                            $apikey_status = empty(trim($api_details["api_key"])) ? "(Empty Key)" : "";
                                            echo '<option value="' . $api_details["id"] . '" api-key="' . $api_details["api_key"] . '" api-status="' . $api_details["status"] . '">' . strtoupper($api_details["api_base_url"]) . ' ' . $apikey_status . '</option>';
                                        }
                                    } else {
                                        echo '<option value="" disabled>No API available</option>';
                                    }
                                    ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">Status</label>
                                <select id="web-apikey-status" name="api-status" class="form-select rounded-3" required>
                                    <option value="" default hidden selected>Select Status</option>
                                    <option value="1">Enabled</option>
                                    <option value="0">Disabled</option>
                                </select>
                            </div>
                            <div class="mb-4">
                                <label class="form-label small fw-bold text-muted text-uppercase">Secret Key</label>
                                <input id="web-apikey-input" name="api-key" type="text" placeholder="Paste API Key here"
                                    class="form-control rounded-3" required />
                            </div>
                            <button name="update-key" type="submit"
                                class="btn btn-primary w-100 rounded-3 fw-bold py-2 shadow-sm">
                                <i class="bi bi-save me-2"></i>Update Key
                            </button>
                        </form>
                    </div>
                </div>

                <?php bc_data_admin_render_installation_card($connection_server, $get_logged_admin_details["id"], "shared-data"); ?>
            </div>

            <!-- Tables Column -->
            <div class="col-lg-8">
                <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
                    <div class="card-header bg-white py-3 border-bottom">
                        <h6 class="fw-bold mb-0 text-primary">Installed Carrier Status</h6>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="bg-light">
                                    <tr>
                                        <th class="ps-4">Carrier</th>
                                        <th>Gateway Route</th>
                                        <th>Status</th>
                                        <th class="pe-4 text-end">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $item_name_array = array("mtn", "airtel", "glo", "9mobile");
                                    $items_statement = "product_name IN ('" . implode("','", $item_name_array) . "')";
                                    $select_item_lists = mysqli_query($connection_server, "SELECT * FROM sas_shared_data_status WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && $items_statement");
                                    if (mysqli_num_rows($select_item_lists) >= 1) {
                                        while ($list_details = mysqli_fetch_assoc($select_item_lists)) {
                                            $api_q = mysqli_query($connection_server, "SELECT api_base_url FROM sas_apis WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && id='" . $list_details["api_id"] . "' LIMIT 1");
                                            $api_route = ($row = mysqli_fetch_assoc($api_q)) ? strtoupper($row["api_base_url"]) : "None";
                                            $status_badge = ($list_details["status"] == 1) ? '<span class="badge bg-success bg-opacity-10 text-success rounded-pill px-3">Active</span>' : '<span class="badge bg-secondary bg-opacity-10 text-secondary rounded-pill px-3">Inactive</span>';

                                            echo '
                                    <tr>
                                        <td class="ps-4 fw-bold">' . strtoupper($list_details["product_name"]) . '</td>
                                        <td class="small text-muted">' . $api_route . '</td>
                                        <td>' . $status_badge . '</td>
                                        <td class="pe-4 text-end">' . render_action_buttons($list_details["product_name"], "shared-data", $list_details["status"]) . '</td>
                                    </tr>';
                                        }
                                    }
                                    ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
                    <div
                        class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-primary">Shared Data Package Pricing (₦)</h6>
                        <button class="btn btn-sm btn-outline-primary rounded-pill px-3" type="button"
                            data-bs-toggle="collapse" data-bs-target="#bulkPriceCollapse">
                            <i class="bi bi-lightning me-1"></i> Bulk Update
                        </button>
                    </div>
                    <div class="card-body p-4">
                        <div class="collapse mb-4" id="bulkPriceCollapse">
                            <div class="bg-light p-3 rounded-3 border">
                                <div class="row g-2 align-items-center">
                                    <div class="col-md-5"><input id="price-upgrade-input" type="number"
                                            placeholder="Value" class="form-control"></div>
                                    <div class="col-md-5">
                                        <select id="price-upgrade-type" class="form-select">
                                            <option value="amount+">Increase By Amount</option>
                                            <option value="amount-">Decrease By Amount</option>
                                            <option value="percent+">Increase By %</option>
                                            <option value="percent-">Decrease By %</option>
                                        </select>
                                    </div>
                                    <div class="col-md-2"><button onclick="upgradeePriceDiscount();"
                                            class="btn btn-primary w-100">Apply</button></div>
                                </div>
                            </div>
                        </div>

                        <form method="post" action="">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                <span id="selected-plans-count" class="badge bg-light text-dark border">0 selected</span>
                                <button type="submit" id="delete-selected-plans-btn" name="delete-selected-plans" class="btn btn-sm btn-outline-danger rounded-pill px-3" disabled onclick="return confirmDeleteSelectedPlans();">
                                    <i class="bi bi-trash me-1"></i>Delete Selected
                                </button>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead class="bg-light">
                                        <tr>
                                            <th style="width:36px;"><input type="checkbox" class="form-check-input" id="select-all-plans" title="Select All Plans"></th>
                                            <th>Package Name</th>
                                            <th>Personal (₦)</th>
                                            <th>Business (₦)</th>
                                            <th>Days</th>
                                            <th>Status</th>
                                            <th class="text-end">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php
                                        foreach ($item_name_array as $products) {
                                            $get_item_status_details = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_shared_data_status WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_name='$products'"));
                                            $product_table = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_name='$products' LIMIT 1"));

                                            if (empty($get_item_status_details) || empty($product_table))
                                                continue;

                                            $product_smart_table = mysqli_query($connection_server, "SELECT * FROM sas_smart_parameter_values WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && api_id='" . $get_item_status_details["api_id"] . "' && product_id='" . $product_table["id"] . "'");
                                            $product_api_table = mysqli_query($connection_server, "SELECT * FROM sas_api_parameter_values WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && api_id='" . $get_item_status_details["api_id"] . "' && product_id='" . $product_table["id"] . "'");
                                            $api_rows_by_code = [];
                                            if ($product_api_table) {
                                                while ($api_r = mysqli_fetch_assoc($product_api_table)) {
                                                    $api_rows_by_code[$api_r["val_1"]] = $api_r;
                                                }
                                            }

                                            if ($product_smart_table && mysqli_num_rows($product_smart_table) > 0) {
                                                while ($product_smart_details = mysqli_fetch_assoc($product_smart_table)) {
                                                    $val_1_code = (string)$product_smart_details["val_1"];
                                                    $product_api_details = $api_rows_by_code[$val_1_code] ?? [
                                                        "val_2" => $product_smart_details["val_2"],
                                                        "val_3" => $product_smart_details["val_3"] ?? "30"
                                                    ];
                                                    $status_badge = ($product_smart_details['status'] == 1) ? '<span class="badge bg-success bg-opacity-10 text-success rounded-pill px-2">Active</span>' : '<span class="badge bg-secondary bg-opacity-10 text-secondary rounded-pill px-2">Inactive</span>';
                                                    $package_display_name = !empty($product_smart_details["val_4"]) ? $product_smart_details["val_4"] : strtoupper(str_replace(["_", "-"], " ", $val_1_code));
                                                    $plan_token = bc_data_plan_encode_token($product_smart_details["api_id"], $product_smart_details["product_id"], $val_1_code);
                                                    $esc_token = htmlspecialchars($plan_token, ENT_QUOTES, 'UTF-8');
                                                    $esc_name = htmlspecialchars((string)$package_display_name, ENT_QUOTES, 'UTF-8');
                                                    $esc_val4 = htmlspecialchars((string)$product_smart_details["val_4"], ENT_QUOTES, 'UTF-8');
                                                    $esc_val1 = htmlspecialchars($val_1_code, ENT_QUOTES, 'UTF-8');
                                                    $esc_smart_v = htmlspecialchars((string)$product_smart_details["val_2"], ENT_QUOTES, 'UTF-8');
                                                    $esc_api_v = htmlspecialchars((string)$product_api_details["val_2"], ENT_QUOTES, 'UTF-8');
                                                    $esc_days_v = htmlspecialchars((string)$product_api_details["val_3"], ENT_QUOTES, 'UTF-8');
                                                    $esc_status_v = ((int)$product_smart_details['status'] === 1) ? '1' : '0';
                                                    $safe_dom_id = strtolower($products) . '_shared_data_' . preg_replace('/[^a-z0-9_]/', '_', strtolower($val_1_code));
                                                    $promo_admin_badge = function_exists('bc_promo_render_admin_plan_badge') ? bc_promo_render_admin_plan_badge($connection_server, (int)$get_logged_admin_details["id"], 'shared-data', (string)$products, $val_1_code, (int)$product_smart_details["api_id"]) : '';
                                                    echo '
                                                <tr>
                                                    <td><input type="checkbox" class="form-check-input plan-row-checkbox" name="selected-plans[]" value="' . $esc_token . '"></td>
                                                    <td class="fw-bold">
                                                        <div class="small text-muted text-uppercase" style="font-size:0.65rem">' . strtoupper($products) . ' &bull; <code>Code: ' . $esc_val1 . '</code></div>
                                                        <span class="package-name-text">' . $esc_name . '</span>' . $promo_admin_badge . '
                                                        <input name="api-id[]" type="hidden" value="' . (int)$product_smart_details["api_id"] . '"/>
                                                        <input name="product-id[]" type="hidden" value="' . (int)$product_smart_details["product_id"] . '"/>
                                                        <input name="product-code-1[]" type="hidden" value="' . $esc_val1 . '"/>
                                                        <input name="product-name[]" type="hidden" class="product-name-val" value="' . $esc_val4 . '"/>
                                                    </td>
                                                    <td><input id="' . $safe_dom_id . '_smart_level" name="smart-price[]" type="number" step="any" value="' . $esc_smart_v . '" class="form-control form-control-sm text-center" style="max-width:90px"></td>
                                                    <td><input id="' . $safe_dom_id . '_api_level" name="api-price[]" type="number" step="any" value="' . $esc_api_v . '" class="form-control form-control-sm text-center" style="max-width:90px"></td>
                                                    <td><input id="' . $safe_dom_id . '_days" name="product-days[]" type="number" value="' . $esc_days_v . '" class="form-control form-control-sm text-center" style="max-width:60px"></td>
                                                    <td>' . $status_badge . '</td>
                                                    <td class="text-end pe-3">
                                                        <div class="btn-group btn-group-sm">
                                                            <button type="button" class="btn btn-outline-primary edit-plan-btn" title="Edit in Product Installation" onclick="toggleEditPlan(this)" data-network="' . htmlspecialchars($products, ENT_QUOTES, 'UTF-8') . '" data-api-id="' . (int)$product_smart_details["api_id"] . '" data-product-id="' . (int)$product_smart_details["product_id"] . '" data-plan-code="' . $esc_val1 . '" data-plan-name="' . $esc_name . '" data-smart-price="' . $esc_smart_v . '" data-api-price="' . $esc_api_v . '" data-days="' . $esc_days_v . '" data-status="' . $esc_status_v . '"><i class="bi bi-pencil-square"></i></button>
                                                            ' . (($product_smart_details['status'] == 1) ?
                                                        '<a href="SharedData.php?action=disable&product_id=' . $product_smart_details["product_id"] . '&val_1=' . urlencode($val_1_code) . '&api_id=' . $product_smart_details["api_id"] . '" class="btn btn-outline-warning" title="Disable"><i class="bi bi-pause-fill"></i></a>' :
                                                        '<a href="SharedData.php?action=enable&product_id=' . $product_smart_details["product_id"] . '&val_1=' . urlencode($val_1_code) . '&api_id=' . $product_smart_details["api_id"] . '" class="btn btn-outline-success" title="Enable"><i class="bi bi-play-fill"></i></a>'
                                                    ) . '
                                                            <button type="submit" name="delete-single-plan" value="' . $esc_token . '" class="btn btn-outline-danger" onclick="return confirm(\'Delete this package?\')" title="Delete"><i class="bi bi-trash"></i></button>
                                                        </div>
                                                    </td>
                                                </tr>';
                                                    $csv_price_level_array[] = strtolower($products) . '_shared_data_' . str_replace(["_", "-"], "_", $val_1_code) . "," . $product_smart_details["val_2"]  . "," . $product_api_details["val_2"] . "," . $product_api_details["val_3"];
                                                }
                                            }
                                        }
                                        ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="mt-4 pt-4 border-top">
                                <button name="update-price" type="submit"
                                    class="btn btn-primary btn-lg rounded-pill px-5 fw-bold shadow-sm">Save All
                                    Changes</button>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="card shadow-sm border-0 rounded-4 mb-4">
                    <div
                        class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-primary">Bulk Upload via CSV</h6>
                        <a href="javascript:void(0)"
                            onclick='downloadFile(`<?php echo implode("\n", $csv_price_level_array); ?>`, "shared-data.csv");'
                            class="btn btn-sm btn-light border"><i class="bi bi-download me-1"></i>Sample Template</a>
                    </div>
                    <div class="card-body p-4">
                        <form method="post" enctype="multipart/form-data">
                            <div class="input-group">
                                <input id="csv-chooser" type="file" class="form-control rounded-start-3" required />
                                <button data-no-lock onclick="getCSVDetails('4');" type="button"
                                    class="btn btn-primary px-4 fw-bold">Process CSV Upload</button>
                            </div>
                            <p class="small text-muted mt-2 mb-0"><i class="bi bi-info-circle me-1"></i>Ensure the
                                package names match exactly with the CSV header column.</p>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </section>
    

    <?php if ($is_fetcher_allowed): ?>
        <script>
            var fetchedPlans = [];
            function escHtml(str) {
                return String(str ?? '').replace(/[&<>"']/g, s => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[s]));
            }

            async function fetchVariations() {
                const network = document.getElementById('fetch-network').value;
                const gwEl = document.getElementById('fetch-gateway');
        const gateway = gwEl.value;
        const gwApiId = gwEl.selectedOptions[0] ? (gwEl.selectedOptions[0].dataset.apiId || '') : '';
                const pDisc = parseFloat(document.getElementById('provider-disc').value) || 0;
                const sDisc = parseFloat(document.getElementById('smart-disc').value) || 0;
                const apiDisc = parseFloat(document.getElementById('api-disc').value) || 0;

                const resultsDiv = document.getElementById('fetch-results');
                const tbody = document.getElementById('fetch-tbody');
                const oldNote = document.getElementById('fetch-note-banner');
                if (oldNote) oldNote.remove();
                tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4"><div class="spinner-border text-primary"></div><br>Fetching latest plans...</td></tr>';
                resultsDiv.style.display = 'block';

                try {
                    const response = await fetch(`ajax-fetch-plans.php?gateway=${encodeURIComponent(gateway)}&network=${encodeURIComponent(network)}&type=shared&api_id=${encodeURIComponent(gwApiId)}`);
                    const data = await response.json();

                    if (!data.success) throw new Error(data.message || 'Fetch failed');

                    if (data.note) {
                        resultsDiv.insertAdjacentHTML('afterbegin', `<div id="fetch-note-banner" class="alert alert-info py-2 small mb-3"><i class="bi bi-info-circle me-1"></i>${escHtml(data.note)}</div>`);
                    }

                    fetchedPlans = data.plans;
                    tbody.innerHTML = '';

                    fetchedPlans.forEach((plan, index) => {
                        const providerPrice = parseFloat(plan.price);
                        const costPrice = providerPrice * (1 + (pDisc / 100));

                        plan.smartPrice = providerPrice * (1 + (sDisc / 100));
                        plan.agentPrice = plan.smartPrice;
                        plan.apiPrice = providerPrice * (1 + (apiDisc / 100));

                        const profit = plan.smartPrice - costPrice;

                        const row = `
                    <tr>
                        <td class="fw-bold">${escHtml(plan.name)}</td>
                        <td><code>${escHtml(plan.code)}</code></td>
                        <td>₦${providerPrice.toLocaleString()}</td>
                        <td class="text-primary fw-bold">₦${plan.smartPrice.toFixed(2)}</td>
                        <td class="text-success fw-bold">₦${profit.toFixed(2)}</td>
                        <td class="fw-bold text-dark">${escHtml(plan.days)} Days</td>
                        <td>
                            <button onclick="applySinglePlan(${index})" class="btn btn-sm btn-outline-primary">Apply</button>
                        </td>
                    </tr>
                `;
                        tbody.insertAdjacentHTML('beforeend', row);
                    });

                } catch (err) {
                    tbody.innerHTML = `<tr><td colspan="7" class="text-center text-danger py-4"><i class="bi bi-exclamation-triangle fs-2"></i><br>${escHtml(err.message)}</td></tr>`;
                }
            }

            function applySinglePlan(index) {
                const plan = fetchedPlans[index];
                const network = document.getElementById('fetch-network').value;
                const inputId = `${network}_shared_data_${plan.code.toLowerCase().replace(/[^a-z0-9_]/g, '_')}_smart_level`;
                const input = document.getElementById(inputId);
                if (input) {
                    input.value = plan.smartPrice.toFixed(2);
                    const apiInput = document.getElementById(inputId.replace('smart_level', 'api_level'));
                    if (apiInput) apiInput.value = plan.apiPrice.toFixed(2);

                    const dayInput = document.getElementById(inputId.replace('smart_level', 'days'));
                    if (dayInput) dayInput.value = plan.days;

                    const row = input.closest('tr');
                    const nameText = row ? row.querySelector('.package-name-text') : null;
                    const nameInput = row ? row.querySelector('.product-name-val') : null;
                    if (nameText) nameText.innerText = plan.name;
                    if (nameInput) nameInput.value = plan.name;

                    alert(`Applied ${plan.name} with tiered pricing to pricing table. Remember to click Save All Changes.`);
                } else {
                    alert(`Plan code ${plan.code} not found in current installation for ${network.toUpperCase()}. Install it first.`);
                }
            }

            async function applyAllFetched() {
                const network = document.getElementById('fetch-network').value;
                const gwSelect = document.getElementById('fetch-gateway');
                const gwApiId = gwSelect && gwSelect.selectedOptions[0] ? gwSelect.selectedOptions[0].dataset.apiId : '';
                const apiSelect = document.querySelector('select[name="api-id"]');
                const api_id = (apiSelect ? apiSelect.value : '') || gwApiId;

                if (!api_id) {
                    alert("Please select an API Gateway first in the API Setting card.");
                    return;
                }

                if (!confirm(`This will save/update ${fetchedPlans.length} plans for ${network.toUpperCase()} to the database. Continue?`)) return;

                try {
                    const response = await fetch('ajax-save-plans.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            network: network,
                            api_id: api_id,
                            type: 'shared-data',
                            plans: fetchedPlans
                        })
                    });
                    const data = await response.json();
                    if (data.success) {
                        alert(data.message);
                        location.reload();
                    } else {
                        throw new Error(data.message);
                    }
                } catch (err) {
                    alert("Error saving plans: " + err.message);
                }
            }
        </script>
    <?php endif; ?>

<?php bc_data_admin_render_script(); ?>

<?php bc_adm_foot(array("area" => "admin")); ?>
