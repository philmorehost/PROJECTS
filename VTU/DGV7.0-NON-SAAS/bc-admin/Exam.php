<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-admin-config.php");
    include_once(__DIR__ . "/../func/bc-pricing-notifications.php");

    if(isset($_GET["action"]) && isset($_GET["product_id"]) && isset($_GET["api_id"])){
        $action = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["action"])));
        $product_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["product_id"])));
        $api_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_GET["api_id"])));
        $val_1_raw = trim(strip_tags((string)($_GET["val_1"] ?? "")));
        $val_1 = mysqli_real_escape_string($connection_server, $val_1_raw);
        $val_filter = ($val_1_raw !== "") ? " && val_1='$val_1'" : "";
        $pricing_tables = ['sas_smart_parameter_values', 'sas_agent_parameter_values', 'sas_api_parameter_values'];
        $vid = (int)$get_logged_admin_details["id"];
        $info_q = @mysqli_query($connection_server, "SELECT s.val_4, p.product_name FROM sas_smart_parameter_values s LEFT JOIN sas_products p ON p.id=s.product_id WHERE s.vendor_id='$vid' AND s.product_id='$product_id' AND s.api_id='$api_id'" . ($val_1_raw !== "" ? " AND s.val_1='$val_1'" : "") . " LIMIT 1");
        $info_r = $info_q ? mysqli_fetch_assoc($info_q) : null;
        $pname_lbl = strtoupper(trim((string)($info_r['product_name'] ?? '')));
        $pkg_lbl = trim((string)($info_r['val_4'] ?? ''));
        if ($pkg_lbl === '' && $val_1_raw !== '') $pkg_lbl = strtoupper(str_replace(['_', '-'], ' ', $val_1_raw));
        $item_lbl = 'Exam Pins — ' . trim($pname_lbl . ' ' . $pkg_lbl);

        if($action == "enable" || $action == "disable"){
            $new_status = ($action == "enable") ? 1 : 0;
            foreach($pricing_tables as $table){
                mysqli_query($connection_server, "UPDATE $table SET status='$new_status' WHERE vendor_id='$vid' && product_id='$product_id' && api_id='$api_id'$val_filter");
            }
            bc_pricing_notify_status($connection_server, $vid, 'exam', $item_lbl, ($new_status === 1));
            $_SESSION["product_purchase_response"] = "Package status updated successfully.";

        } elseif($action == "delete"){
            foreach($pricing_tables as $table){
                mysqli_query($connection_server, "DELETE FROM $table WHERE vendor_id='$vid' && product_id='$product_id' && api_id='$api_id'$val_filter");
            }
            bc_pricing_notify_deleted($connection_server, $vid, 'exam', $item_lbl);
            $_SESSION["product_purchase_response"] = "Package deleted successfully.";

        } else {
            $_SESSION["product_purchase_response"] = "Invalid action.";
        }
        header("Location: Exam.php");
        exit();
    }
        
    if(isset($_POST["update-key"])){
        $api_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["api-id"])));
        $apikey = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["api-key"])));
        $apistatus = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["api-status"])));
        
        if(!empty($api_id) && is_numeric($api_id)){
            if(!empty($apikey)){
                if(is_numeric($apistatus) && in_array($apistatus, array("0", "1"))){
                    $select_api_lists = mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='".$get_logged_admin_details["id"]."' && id='$api_id' && api_type='exam'");
                    if(mysqli_num_rows($select_api_lists) == 1){
                        $api_row = mysqli_fetch_assoc($select_api_lists);
                        $prev_api_status = (int)($api_row['status'] ?? 1);
                        mysqli_query($connection_server, "UPDATE sas_apis SET api_key='$apikey', status='$apistatus' WHERE vendor_id='".$get_logged_admin_details["id"]."' && id='$api_id' && api_type='exam'");
                        bc_pricing_notify_api_status_change($connection_server, (int)$get_logged_admin_details["id"], 'exam', (string)($api_row['api_base_url'] ?? ''), $prev_api_status, (int)$apistatus);
                        //APIkey Updated Successfully
                        $json_response_array = array("desc" => "APIkey Updated Successfully");
                        $json_response_encode = json_encode($json_response_array,true);
                    }else{
                        //API Doesnt Exists
                        $json_response_array = array("desc" => "API Doesnt Exists");
                        $json_response_encode = json_encode($json_response_array,true);
                    }
                }else{
                    //Invalid API Status
                    $json_response_array = array("desc" => "Invalid API Status");
                    $json_response_encode = json_encode($json_response_array,true);
                }
            }else{
                //Apikey Field Empty
                $json_response_array = array("desc" => "Apikey Field Empty");
                $json_response_encode = json_encode($json_response_array,true);
            }
        }else{
            //Invalid Apikey Website
            $json_response_array = array("desc" => "Invalid Apikey Website");
            $json_response_encode = json_encode($json_response_array,true);
        }
        $json_response_decode = json_decode($json_response_encode,true);
        $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit;
    }

    include_once("../func/bc-product-actions.php");
    handle_product_actions($connection_server, $get_logged_admin_details);

    if(isset($_POST["clear-all-plans"])){
        $vid = $get_logged_admin_details["id"];
        $api_q = mysqli_query($connection_server, "SELECT id FROM sas_apis WHERE vendor_id='$vid' AND api_type='exam'");
        $api_ids = [];
        while($r = mysqli_fetch_assoc($api_q)) $api_ids[] = $r['id'];

        if(!empty($api_ids)){
            $api_list = implode(',', $api_ids);
            $cleared_any = false;
            mysqli_query($connection_server, "DELETE FROM sas_smart_parameter_values WHERE vendor_id='$vid' AND api_id IN ($api_list)");
            if (mysqli_affected_rows($connection_server) > 0) $cleared_any = true;
            mysqli_query($connection_server, "DELETE FROM sas_agent_parameter_values WHERE vendor_id='$vid' AND api_id IN ($api_list)");
            if (mysqli_affected_rows($connection_server) > 0) $cleared_any = true;
            mysqli_query($connection_server, "DELETE FROM sas_api_parameter_values WHERE vendor_id='$vid' AND api_id IN ($api_list)");
            if (mysqli_affected_rows($connection_server) > 0) $cleared_any = true;
            if ($cleared_any) {
                bc_pricing_notify_deleted($connection_server, (int)$vid, 'exam', 'Exam Pins (All Plans)');
            }
            $_SESSION["product_purchase_response"] = "All Exam plans cleared successfully.";
        } else {
            $_SESSION["product_purchase_response"] = "No Exam API configured to clear plans for.";
        }
        header("Location: Exam.php");
        exit();
    }

    if(isset($_POST["install-product"])){
        $products_array = array("waec", "neco", "nabteb", "jamb", "nbais", "examinify");
        $product_varieties = array(
            "waec" => array("result_checker", "verification_pin", "gce_pin"),
            "neco" => array("result_checker", "verification_pin", "admission_verification_pin"),
            "nabteb" => array("result_checker"),
            "jamb" => array("direct_entry", "utme_with_mock", "utme_without_mock"),
            "nbais" => array("result_checker"),
            "examinify" => array("biometric_token")
        );
        $account_level_table_name_arrays = array("sas_smart_parameter_values", "sas_agent_parameter_values", "sas_api_parameter_values");
        install_product($connection_server, $get_logged_admin_details, "exam", "sas_exam_status", $products_array, $product_varieties, $account_level_table_name_arrays);
    }

    if(isset($_POST["update-price"])){
        $api_id_array = (array)($_POST["api-id"] ?? []);
        $product_id_array = (array)($_POST["product-id"] ?? []);
        $product_code_1_array = (array)($_POST["product-code-1"] ?? []);
        $product_name_array = (array)($_POST["product-name"] ?? []);
        $smart_price_array = (array)($_POST["smart-price"] ?? []);
        $api_price_array = (array)($_POST["api-price"] ?? []);
        $account_level_table_name_arrays = array("sas_smart_parameter_values", "sas_agent_parameter_values", "sas_api_parameter_values");
        if(count($api_id_array) == count($product_id_array)){
            $vid = (int)$get_logged_admin_details["id"];
            $all_type_apis = [];
            $aq_all = mysqli_query($connection_server, "SELECT id FROM sas_apis WHERE vendor_id='$vid' AND api_type='exam'");
            if ($aq_all) { while ($ar = mysqli_fetch_assoc($aq_all)) $all_type_apis[] = (int)$ar['id']; }
            $before_snap = bc_pricing_snapshot_params($connection_server, $vid, $all_type_apis, $product_id_array, 'plan_price');
            $before_e_disc = [];
            if (function_exists('bc_exam_get_fetch_discounts')) {
                foreach (['waec', 'neco', 'nabteb', 'jamb', 'nbais', 'examinify'] as $e_board) {
                    $before_e_disc[$e_board] = bc_exam_get_fetch_discounts($connection_server, $vid, $e_board);
                }
            }
            foreach($api_id_array as $index => $api_id){
                $api_id = $api_id_array[$index];
                $product_id = $product_id_array[$index];
                $product_code_1 = $product_code_1_array[$index];
                $product_name_4 = mysqli_real_escape_string($connection_server, $product_name_array[$index]);
                $smart_price = $smart_price_array[$index];
                $agent_price = $smart_price;
                $api_price = $api_price_array[$index];
                $get_selected_api_list = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='".$get_logged_admin_details["id"]."' && id='$api_id'"));
                $select_api_list_with_api_type = mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='".$get_logged_admin_details["id"]."' && api_type='".$get_selected_api_list["api_type"]."'");
                if(mysqli_num_rows($select_api_list_with_api_type) > 0){
                    while($refined_api_id = mysqli_fetch_assoc($select_api_list_with_api_type)){
                        $smart_product_pricing_table = mysqli_query($connection_server, "SELECT * FROM ".$account_level_table_name_arrays[0]." WHERE vendor_id='".$get_logged_admin_details["id"]."' && api_id='".$refined_api_id["id"]."' && product_id='$product_id' && val_1='$product_code_1'");                          
                        if(mysqli_num_rows($smart_product_pricing_table) == 0){
                            mysqli_query($connection_server, "INSERT INTO ".$account_level_table_name_arrays[0]." (vendor_id, api_id, product_id, val_1, val_2, val_4) VALUES ('".$get_logged_admin_details["id"]."', '".$refined_api_id["id"]."', '$product_id', '$product_code_1', '$smart_price', '$product_name_4')");
                        }else{
                            mysqli_query($connection_server, "UPDATE ".$account_level_table_name_arrays[0]." SET vendor_id='".$get_logged_admin_details["id"]."', api_id='".$refined_api_id["id"]."', product_id='$product_id', val_1='$product_code_1', val_2='$smart_price', val_4='$product_name_4' WHERE vendor_id='".$get_logged_admin_details["id"]."' && api_id='".$refined_api_id["id"]."' && product_id='$product_id' && val_1='$product_code_1'");
                        }
                        
                        $agent_product_pricing_table = mysqli_query($connection_server, "SELECT * FROM ".$account_level_table_name_arrays[1]." WHERE vendor_id='".$get_logged_admin_details["id"]."' && api_id='".$refined_api_id["id"]."' && product_id='$product_id' && val_1='$product_code_1'");                          
                        if(mysqli_num_rows($agent_product_pricing_table) == 0){
                            mysqli_query($connection_server, "INSERT INTO ".$account_level_table_name_arrays[1]." (vendor_id, api_id, product_id, val_1, val_2, val_4) VALUES ('".$get_logged_admin_details["id"]."', '".$refined_api_id["id"]."', '$product_id', '$product_code_1', '$agent_price', '$product_name_4')");
                        }else{
                            mysqli_query($connection_server, "UPDATE ".$account_level_table_name_arrays[1]." SET vendor_id='".$get_logged_admin_details["id"]."', api_id='".$refined_api_id["id"]."', product_id='$product_id', val_1='$product_code_1', val_2='$agent_price', val_4='$product_name_4' WHERE vendor_id='".$get_logged_admin_details["id"]."' && api_id='".$refined_api_id["id"]."' && product_id='$product_id' && val_1='$product_code_1'");
                        }
                        
                        $api_product_pricing_table = mysqli_query($connection_server, "SELECT * FROM ".$account_level_table_name_arrays[2]." WHERE vendor_id='".$get_logged_admin_details["id"]."' && api_id='".$refined_api_id["id"]."' && product_id='$product_id' && val_1='$product_code_1'");                            
                        if(mysqli_num_rows($api_product_pricing_table) == 0){
                            mysqli_query($connection_server, "INSERT INTO ".$account_level_table_name_arrays[2]." (vendor_id, api_id, product_id, val_1, val_2, val_4) VALUES ('".$get_logged_admin_details["id"]."', '".$refined_api_id["id"]."', '$product_id', '$product_code_1', '$api_price', '$product_name_4')");
                        }else{
                            mysqli_query($connection_server, "UPDATE ".$account_level_table_name_arrays[2]." SET vendor_id='".$get_logged_admin_details["id"]."', api_id='".$refined_api_id["id"]."', product_id='$product_id', val_1='$product_code_1', val_2='$api_price', val_4='$product_name_4' WHERE vendor_id='".$get_logged_admin_details["id"]."' && api_id='".$refined_api_id["id"]."' && product_id='$product_id' && val_1='$product_code_1'");
                        }
                    }
                }
            }
            //Price Updated Successfully
            $extra_disc_changes = [];
            if (function_exists('bc_exam_save_fetch_discounts') && isset($_POST['exam_smart_disc']) && is_array($_POST['exam_smart_disc'])) {
                $posted_smart_disc = $_POST['exam_smart_disc'];
                $posted_api_disc = (isset($_POST['exam_api_disc']) && is_array($_POST['exam_api_disc'])) ? $_POST['exam_api_disc'] : [];
                foreach (['waec', 'neco', 'nabteb', 'jamb', 'nbais', 'examinify'] as $e_board) {
                    if (isset($posted_smart_disc[$e_board]) || isset($posted_api_disc[$e_board])) {
                        bc_exam_save_fetch_discounts(
                            $connection_server,
                            $vid,
                            $e_board,
                            $posted_smart_disc[$e_board] ?? 0,
                            $posted_api_disc[$e_board] ?? 0
                        );
                        if (isset($before_e_disc[$e_board]) && function_exists('bc_exam_get_fetch_discounts')) {
                            $after_ed = bc_exam_get_fetch_discounts($connection_server, $vid, $e_board);
                            if (abs((float)$after_ed['smart'] - (float)$before_e_disc[$e_board]['smart']) >= 0.005) {
                                $extra_disc_changes[] = ['label' => strtoupper($e_board) . ' Exam Discount (Personal)', 'old' => bc_pricing_fmt_pct($before_e_disc[$e_board]['smart']), 'new' => bc_pricing_fmt_pct($after_ed['smart']), 'favorable' => ($after_ed['smart'] > $before_e_disc[$e_board]['smart'])];
                            }
                            if (abs((float)$after_ed['api'] - (float)$before_e_disc[$e_board]['api']) >= 0.005) {
                                $extra_disc_changes[] = ['label' => strtoupper($e_board) . ' Exam Discount (Business)', 'old' => bc_pricing_fmt_pct($before_e_disc[$e_board]['api']), 'new' => bc_pricing_fmt_pct($after_ed['api']), 'favorable' => ($after_ed['api'] > $before_e_disc[$e_board]['api'])];
                            }
                        }
                    }
                }
            }
            bc_pricing_diff_and_notify($connection_server, $vid, 'exam', $before_snap, $all_type_apis, $product_id_array, 'plan_price', $extra_disc_changes);
            $json_response_array = array("desc" => "Price Updated Successfully");
            $json_response_encode = json_encode($json_response_array,true);
        }else{
            //Product Connection Error
            $json_response_array = array("desc" => "Product Connection Error");
            $json_response_encode = json_encode($json_response_array,true);
        }
        $json_response_decode = json_decode($json_response_encode,true);
        $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit;
    }
    
    $csv_price_level_array = [];
    $csv_price_level_array[] = "product_name,personal_level,business_level";
    
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Exam API | " . ($get_all_super_admin_site_details["site_title"]), array("area" => "admin"));
?>
<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "EXAM PIN API", "crumb" => "Home / Exam")); ?><!-- End Page Title -->

    <section class="section dashboard">
      <div class="row g-4">
        <?php
            $is_fetcher_allowed = false;
            $current_api_type = 'exam';
            $installed_gateways = [];
            $has_any_exam_api = false;
            $check_fetcher_query = mysqli_query($connection_server, "SELECT id, api_base_url FROM sas_apis WHERE vendor_id='".$get_logged_admin_details["id"]."' AND api_type='$current_api_type'");
            while($api_row = mysqli_fetch_assoc($check_fetcher_query)){
                $has_any_exam_api = true;
                $url = $api_row['api_base_url'];
                $url_esc = mysqli_real_escape_string($connection_server, $url);
                $is_local = (mysqli_num_rows(mysqli_query($connection_server, "SELECT id FROM sas_vendors WHERE website_url='$url_esc'")) > 0);
                $is_dgv7 = function_exists('bc_remote_vendor_is_candidate') && bc_remote_vendor_is_candidate($url);

                if(stripos($url, 'naijaresultpins') !== false) {
                    $installed_gateways['naijaresultpins'] = array('label' => 'NAIJARESULTPINS (Live Prices)', 'api_id' => $api_row['id']);
                    $is_fetcher_allowed = true;
                } elseif(stripos($url, 'vtpass') !== false) {
                    $installed_gateways['vtpass'] = array('label' => 'VTPASS (Live Prices)', 'api_id' => $api_row['id']);
                    $is_fetcher_allowed = true;
                } elseif(stripos($url, 'clubkonnect.com') !== false || stripos($url, 'nellobytesystems.com') !== false) {
                    $installed_gateways['clubkonnect'] = array('label' => 'CLUBKONNECT (Plan Codes)', 'api_id' => $api_row['id']);
                    $is_fetcher_allowed = true;
                } elseif(stripos($url, 'abumpay') !== false) {
                    $installed_gateways[$url] = array('label' => strtoupper($url) . ' (Plan Codes)', 'api_id' => $api_row['id']);
                    $is_fetcher_allowed = true;
                } elseif($is_local || $is_dgv7) {
                    $installed_gateways[$url] = array('label' => strtoupper($url) . ($is_dgv7 ? ' (DGV7)' : ''), 'api_id' => $api_row['id']);
                    $is_fetcher_allowed = true;
                }
            }
            if (!isset($installed_gateways['vtpass'])) {
                $is_fetcher_allowed = true;
                $installed_gateways['vtpass'] = array('label' => 'VTPASS (Live JAMB / WAEC Prices)', 'api_id' => 0);
            }
        ?>
        <?php if($is_fetcher_allowed): ?>
        <!-- Variation Fetcher Card -->
        <div class="col-12">
            <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
                <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
                    <h5 class="card-title mb-0"><i class="bi bi-cloud-arrow-down me-2 text-primary"></i>Exam Plan Variation Fetcher</h5>
                    <button class="btn btn-sm btn-outline-info rounded-pill px-3" type="button" data-bs-toggle="collapse" data-bs-target="#fetcherGuide">
                        <i class="bi bi-info-circle me-1"></i> How to use
                    </button>
                </div>
                <div class="card-body p-4">
                    <div class="collapse mb-3" id="fetcherGuide">
                        <div class="alert alert-info border-0 shadow-sm rounded-4 mb-0">
                            <h6 class="fw-bold mb-2 text-dark"><i class="bi bi-lightbulb me-2"></i>Usage Guide:</h6>
                            <ol class="small mb-0 text-dark">
                                <li>Select the <strong>Exam Body</strong> (or <strong>All Exam Boards</strong>) and <strong>Gateway</strong> provider.</li>
                                <li>Enter your desired <strong>Markup</strong> percentages (e.g., set Personal % to 5 to add a 5% markup).</li>
                                <li>Click <strong>Fetch Plans</strong> to load the latest available exam card packages and prices from the provider.</li>
                                <li>Click <strong>Apply</strong> on a single plan to preview it in the pricing table below, or click <strong>Apply All</strong> to save all fetched plans directly to your database under their matching exam boards.</li>
                                <li><strong>Important:</strong> If you use "Apply" for individual plans, remember to click <strong>Save All Changes</strong> at the bottom of the pricing table to permanently save them.</li>
                            </ol>
                        </div>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Select Exam Body</label>
                            <select id="fetch-network" class="form-select">
                                <option value="all">ALL EXAM BOARDS</option>
                                <option value="waec">WAEC</option>
                                <option value="neco">NECO</option>
                                <option value="nabteb">NABTEB</option>
                                <option value="jamb">JAMB</option>
                                <option value="nbais">NBAIS</option>
                                <option value="examinify">EXAMINIFY</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Select Gateway</label>
                            <select id="fetch-gateway" class="form-select">
                                <?php foreach($installed_gateways as $val => $gw_info): ?>
                                    <option value="<?php echo htmlspecialchars($val, ENT_QUOTES, 'UTF-8'); ?>" data-api-id="<?php echo (int)$gw_info['api_id']; ?>"><?php echo htmlspecialchars($gw_info['label'], ENT_QUOTES, 'UTF-8'); ?></option>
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
                            <button type="button" onclick="fetchVariations();" class="btn btn-primary w-100 fw-bold">Fetch Plans</button>
                        </div>
                    </div>

                    <div id="fetch-results" class="mt-4" style="display:none;">
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle">
                                <thead class="bg-light">
                                    <tr>
                                        <th>Plan Name</th><th>Code</th><th>Provider Price</th><th>New Price</th><th>Profit</th><th>Action</th>
                                    </tr>
                                </thead>
                                <tbody id="fetch-tbody"></tbody>
                            </table>
                        </div>
                        <div class="mt-3 text-end">
                            <button type="button" onclick="applyAllFetched();" class="btn btn-success fw-bold">Apply All to Pricing Table</button>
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
                <p class="small text-muted mb-4">Wipe all Exam plans from the pricing table. Use this when switching API providers.</p>
                <form method="post" action="" onsubmit="return confirm('Are you sure you want to clear ALL Exam pricing plans? This cannot be undone.');">
                    <button name="clear-all-plans" type="submit" class="btn btn-outline-danger w-100 rounded-3 fw-bold">
                        <i class="bi bi-eraser-fill me-2"></i>Clear All Exam Plans
                    </button>
                </form>
            </div>
          </div>
          <div class="card shadow-sm border-0 rounded-4 mb-4">
            <div class="card-header bg-white py-3 border-0">
                <h5 class="card-title mb-0"><i class="bi bi-gear-wide-connected me-2 text-primary"></i>API Setting</h5>
            </div>
            <div class="card-body p-4">
              <?php if (function_exists('bc_adm_render_api_info_box')) bc_adm_render_api_info_box('exam'); ?>
              <form method="post" action="">
                  <div class="mb-3">
                    <label class="form-label small fw-bold text-muted text-uppercase">Gateway API</label>
                    <select id="" name="api-id" onchange="getWebApikey(this);" class="form-select rounded-3" required>
                        <?php
                            $get_api_lists = mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='".$get_logged_admin_details["id"]."' && api_type='exam'");
                            if(mysqli_num_rows($get_api_lists) >= 1){
                                echo '<option value="" default hidden selected>Choose API</option>';
                                while($api_details = mysqli_fetch_assoc($get_api_lists)){
                                    $apikey_status = empty(trim($api_details["api_key"])) ? "(Empty Key)" : "";
                                    echo '<option value="'.$api_details["id"].'" api-key="'.$api_details["api_key"].'" api-status="'.$api_details["status"].'">'.strtoupper($api_details["api_base_url"]).' '.$apikey_status.'</option>';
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
                    <input id="web-apikey-input" name="api-key" type="text" placeholder="Paste API Key here" class="form-control rounded-3" required/>
                  </div>
                  <button name="update-key" type="submit" class="btn btn-primary w-100 rounded-3 fw-bold py-2 shadow-sm">
                      <i class="bi bi-save me-2"></i>Update Key
                  </button>
              </form>
            </div>
          </div>

          <div class="card shadow-sm border-0 rounded-4">
            <div class="card-header bg-white py-3 border-0">
                <h5 class="card-title mb-0"><i class="bi bi-box-seam me-2 text-primary"></i>Product Installation</h5>
            </div>
            <div class="card-body p-4 text-center">
              <div class="mb-4">
                <button type="button" class="btn btn-info btn-sm w-100 mb-3 rounded-pill text-white fw-bold" onclick="tickProduct(this, 'all', 'api-product-name', 'install-product', 'jpg');">Select All Exam Boards</button>
                <div class="d-flex flex-wrap justify-content-center gap-2">
                    <img alt="Waec" id="waec-lg" src="/asset/waec.jpg" onclick="tickProduct(this, 'waec', 'api-product-name', 'install-product', 'jpg');" class="rounded-3 border p-1 cursor-pointer" style="width: 60px; height: 60px; object-fit: contain;"/>
                    <img alt="Neco" id="neco-lg" src="/asset/neco.jpg" onclick="tickProduct(this, 'neco', 'api-product-name', 'install-product', 'jpg');" class="rounded-3 border p-1 cursor-pointer" style="width: 60px; height: 60px; object-fit: contain;"/>
                    <img alt="Nabteb" id="nabteb-lg" src="/asset/nabteb.jpg" onclick="tickProduct(this, 'nabteb', 'api-product-name', 'install-product', 'jpg');" class="rounded-3 border p-1 cursor-pointer" style="width: 60px; height: 60px; object-fit: contain;"/>
                    <img alt="Jamb" id="jamb-lg" src="/asset/jamb.jpg" onclick="tickProduct(this, 'jamb', 'api-product-name', 'install-product', 'jpg');" class="rounded-3 border p-1 cursor-pointer" style="width: 60px; height: 60px; object-fit: contain;"/>
                    <img alt="Nbais" id="nbais-lg" src="/asset/nbais.jpg" onclick="tickProduct(this, 'nbais', 'api-product-name', 'install-product', 'jpg');" class="rounded-3 border p-1 cursor-pointer" style="width: 60px; height: 60px; object-fit: contain;"/>
                    <img alt="Examinify" id="examinify-lg" src="/asset/examinify.jpg" onclick="tickProduct(this, 'examinify', 'api-product-name', 'install-product', 'jpg');" class="rounded-3 border p-1 cursor-pointer" style="width: 60px; height: 60px; object-fit: contain;"/>
                </div>
              </div>
              <form method="post" action="">
                  <input id="api-product-name" name="product-name" type="text" hidden required/>
                  <div class="mb-3">
                    <label class="form-label small fw-bold text-muted text-uppercase">Assign to Gateway</label>
                    <select name="api-id" class="form-select rounded-3" required>
                        <?php
                            $get_api_lists = mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='".$get_logged_admin_details["id"]."' && api_type='exam'");
                            if(mysqli_num_rows($get_api_lists) >= 1){
                                echo '<option value="" default hidden selected>Choose API</option>';
                                while($api_details = mysqli_fetch_assoc($get_api_lists)) echo '<option value="'.$api_details["id"].'">'.strtoupper($api_details["api_base_url"]).'</option>';
                            }
                        ?>
                    </select>
                  </div>
                  <div class="mb-4">
                    <label class="form-label small fw-bold text-muted text-uppercase">Initial Status</label>
                    <select name="item-status" class="form-select rounded-3" required>
                        <option value="1">Enabled</option>
                        <option value="0">Disabled</option>
                    </select>
                  </div>
                  <button id="install-product" name="install-product" type="submit" class="btn btn-outline-primary w-100 rounded-3 fw-bold border-2" style="pointer-events: none; opacity: 0.6;">
                      <i class="bi bi-cloud-download me-2"></i>Install Service
                  </button>
              </form>
            </div>
          </div>
        </div>

        <!-- Tables Column -->
        <div class="col-lg-8">
            <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
                <div class="card-header bg-white py-3 border-bottom">
                    <h6 class="fw-bold mb-0 text-primary">Installed Exam Status</h6>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="bg-light">
                        <tr>
                            <th class="ps-4">Provider</th><th>Gateway Route</th><th>Status</th><th class="pe-4 text-end">Action</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php
                            $item_name_array = array("waec", "neco", "nabteb", "jamb", "nbais", "examinify");
                            $items_statement = "product_name IN ('" . implode("','", $item_name_array) . "')";
                            $select_item_lists = mysqli_query($connection_server, "SELECT * FROM sas_exam_status WHERE vendor_id='".$get_logged_admin_details["id"]."' && $items_statement");
                            if(mysqli_num_rows($select_item_lists) >= 1){
                                while($list_details = mysqli_fetch_assoc($select_item_lists)){
                                    $api_q = mysqli_query($connection_server, "SELECT api_base_url FROM sas_apis WHERE vendor_id='".$get_logged_admin_details["id"]."' && id='".$list_details["api_id"]."' LIMIT 1");
                                    $api_route = ($row = mysqli_fetch_assoc($api_q)) ? strtoupper($row["api_base_url"]) : "None";
                                    $status_badge = ($list_details["status"] == 1) ? '<span class="badge bg-success bg-opacity-10 text-success rounded-pill px-3">Active</span>' : '<span class="badge bg-secondary bg-opacity-10 text-secondary rounded-pill px-3">Inactive</span>';
                                    
                                    echo '
                                    <tr>
                                        <td class="ps-4 fw-bold">'.strtoupper($list_details["product_name"]).'</td>
                                        <td class="small text-muted">'.$api_route.'</td>
                                        <td>'.$status_badge.'</td>
                                        <td class="pe-4 text-end">'.render_action_buttons($list_details["product_name"], "exam", $list_details["status"]).'</td>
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
                <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0 text-primary">Exam PIN Package Pricing (₦)</h6>
                    <button class="btn btn-sm btn-outline-primary rounded-pill px-3" type="button" data-bs-toggle="collapse" data-bs-target="#bulkPriceCollapse">
                        <i class="bi bi-lightning me-1"></i> Bulk Update
                    </button>
                </div>
                <div class="card-body p-4">
                    <div class="collapse mb-4" id="bulkPriceCollapse">
                        <div class="bg-light p-3 rounded-3 border">
                            <div class="row g-2 align-items-center">
                                <div class="col-md-5"><input id="price-upgrade-input" type="number" placeholder="Value" class="form-control"></div>
                                <div class="col-md-5">
                                    <select id="price-upgrade-type" class="form-select">
                                        <option value="amount+">Increase By Amount</option>
                                        <option value="amount-">Decrease By Amount</option>
                                        <option value="percent+">Increase By %</option>
                                        <option value="percent-">Decrease By %</option>
                                    </select>
                                </div>
                                <div class="col-md-2"><button onclick="upgradeePriceDiscount();" class="btn btn-primary w-100">Apply</button></div>
                            </div>
                        </div>
                    </div>

                    <form method="post" action="">
                        <?php
                            $saved_exam_discounts = function_exists('bc_exam_get_fetch_discounts')
                                ? bc_exam_get_fetch_discounts($connection_server, (int)$get_logged_admin_details["id"])
                                : [];
                            foreach (['waec', 'neco', 'nabteb', 'jamb', 'nbais', 'examinify'] as $e_board) {
                                $s_val = isset($saved_exam_discounts[$e_board]['smart']) ? $saved_exam_discounts[$e_board]['smart'] : 0;
                                $a_val = isset($saved_exam_discounts[$e_board]['api']) ? $saved_exam_discounts[$e_board]['api'] : 0;
                                echo '<input type="hidden" name="exam_smart_disc['.$e_board.']" id="exam_smart_disc_'.$e_board.'" value="'.htmlspecialchars((string)$s_val, ENT_QUOTES, 'UTF-8').'">';
                                echo '<input type="hidden" name="exam_api_disc['.$e_board.']" id="exam_api_disc_'.$e_board.'" value="'.htmlspecialchars((string)$a_val, ENT_QUOTES, 'UTF-8').'">';
                            }
                        ?>
                        <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="bg-light">
                            <tr>
                                <th>Package Name</th><th>Personal (₦)</th><th>Business (₦)</th><th>Status</th><th class="text-end">Actions</th>
                            </tr>
                            </thead>
                            <tbody>
                                <?php
                                    foreach($item_name_array as $products){
                                        $get_item_status_details = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_exam_status WHERE vendor_id='".$get_logged_admin_details["id"]."' && product_name='$products'"));
                                        $product_table = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='".$get_logged_admin_details["id"]."' && product_name='$products' LIMIT 1"));

                                        if(empty($get_item_status_details) || empty($product_table)) continue;

                                        $product_smart_table = mysqli_query($connection_server, "SELECT * FROM sas_smart_parameter_values WHERE vendor_id='".$get_logged_admin_details["id"]."' && api_id='".$get_item_status_details["api_id"]."' && product_id='".$product_table["id"]."'");
                                        $product_agent_table = mysqli_query($connection_server, "SELECT * FROM sas_agent_parameter_values WHERE vendor_id='".$get_logged_admin_details["id"]."' && api_id='".$get_item_status_details["api_id"]."' && product_id='".$product_table["id"]."'");
                                        $product_api_table = mysqli_query($connection_server, "SELECT * FROM sas_api_parameter_values WHERE vendor_id='".$get_logged_admin_details["id"]."' && api_id='".$get_item_status_details["api_id"]."' && product_id='".$product_table["id"]."'");

                                        if(mysqli_num_rows($product_smart_table) > 0){
                                            while(($product_smart_details = mysqli_fetch_assoc($product_smart_table)) && ($product_agent_details = mysqli_fetch_assoc($product_agent_table)) && ($product_api_details = mysqli_fetch_assoc($product_api_table))){
                                                $status_badge = ($product_smart_details['status'] == 1) ? '<span class="text-success small fw-bold">Active</span>' : '<span class="text-muted small fw-bold">Hidden</span>';
                                                $action_link = ($product_smart_details['status'] == 1) ? 'disable' : 'enable';
                                                $action_btn_class = ($product_smart_details['status'] == 1) ? 'text-warning' : 'text-primary';
                                                $package_display_name = !empty($product_smart_details["val_4"]) ? $product_smart_details["val_4"] : strtoupper(str_replace(["_","-"]," ",$product_smart_details["val_1"]));
                                                echo '
                                                <tr>
                                                    <td class="fw-bold">
                                                        <div class="small text-muted text-uppercase" style="font-size:0.65rem">'.strtoupper($products).'</div>
                                                        <span class="package-name-text">'.$package_display_name.'</span>
                                                        <input name="api-id[]" type="hidden" value="'.$product_smart_details["api_id"].'"/>
                                                        <input name="product-id[]" type="hidden" value="'.$product_smart_details["product_id"].'"/>
                                                        <input name="product-code-1[]" type="hidden" value="'.$product_smart_details["val_1"].'"/>
                                                        <input name="product-name[]" type="hidden" class="product-name-val" value="'.$product_smart_details["val_4"].'"/>
                                                    </td>
                                                    <td><input id="'.strtolower($products).'_'.str_replace(["_","-"],"_",$product_smart_details["val_1"]).'_smart_level" name="smart-price[]" type="number" step="any" value="'.$product_smart_details["val_2"].'" class="form-control form-control-sm text-center" style="max-width:100px"></td>
                                                    <td><input id="'.strtolower($products).'_'.str_replace(["_","-"],"_",$product_smart_details["val_1"]).'_api_level" name="api-price[]" type="number" step="any" value="'.$product_api_details["val_2"].'" class="form-control form-control-sm text-center" style="max-width:100px"></td>
                                                    <td>'.$status_badge.'</td>
                                                    <td class="text-end pe-3">
                                                        <a href="Exam.php?action='.$action_link.'&product_id='.$product_smart_details["product_id"].'&val_1='.urlencode($product_smart_details["val_1"]).'&api_id='.$product_smart_details["api_id"].'" class="btn btn-sm btn-light border '.$action_btn_class.'" title="'.ucfirst($action_link).'"><i class="bi bi-power"></i></a>
                                                        <a href="Exam.php?action=delete&product_id='.$product_smart_details["product_id"].'&val_1='.urlencode($product_smart_details["val_1"]).'&api_id='.$product_smart_details["api_id"].'" class="btn btn-sm btn-light border text-danger" onclick="return confirm(\'Delete this package?\')"><i class="bi bi-trash"></i></a>
                                                    </td>
                                                </tr>';
                                                $csv_price_level_array[] = strtolower($products).'_'.str_replace(["_","-"],"_",$product_smart_details["val_1"]).",".$product_smart_details["val_2"].",".$product_api_details["val_2"];
                                            }
                                        }
                                    }
                                ?>
                            </tbody>
                        </table>
                        </div>
                        <div class="mt-4 pt-4 border-top">
                            <button name="update-price" type="submit" class="btn btn-primary btn-lg rounded-pill px-5 fw-bold shadow-sm">Save All Changes</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card shadow-sm border-0 rounded-4 mb-4">
                <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0 text-primary">Bulk Upload via CSV</h6>
                    <a href="javascript:void(0)" onclick='downloadFile(`<?php echo implode("\n",$csv_price_level_array); ?>`, "exam.csv");' class="btn btn-sm btn-light border"><i class="bi bi-download me-1"></i>Sample Template</a>
                </div>
                <div class="card-body p-4">
                    <form method="post" enctype="multipart/form-data">
                        <div class="input-group">
                            <input id="csv-chooser" type="file" class="form-control rounded-start-3" required/>
                            <button data-no-lock onclick="getCSVDetails('3');" type="button" class="btn btn-primary px-4 fw-bold">Process CSV Upload</button>
                        </div>
                        <p class="small text-muted mt-2 mb-0"><i class="bi bi-info-circle me-1"></i>Ensure the package names match exactly with the CSV header column.</p>
                    </form>
                </div>
            </div>
        </div>
      </div>
    </section>
    

    <?php if($is_fetcher_allowed): ?>
    <script>
    let fetchedPlans = [];
    const savedExamDiscounts = <?php echo json_encode(
        function_exists('bc_exam_get_fetch_discounts')
            ? bc_exam_get_fetch_discounts($connection_server, (int)$get_logged_admin_details["id"])
            : [],
        JSON_HEX_TAG | JSON_HEX_AMP
    ); ?>;
    function syncFetcherDiscountsForBoard() {
        const netEl = document.getElementById('fetch-network');
        const smartEl = document.getElementById('smart-disc');
        const apiEl = document.getElementById('api-disc');
        if (!netEl || !smartEl || !apiEl) return;
        const board = netEl.value;
        const entry = savedExamDiscounts[board];
        if (entry) {
            if (typeof entry.smart !== 'undefined') smartEl.value = entry.smart;
            if (typeof entry.api !== 'undefined') apiEl.value = entry.api;
        } else {
            smartEl.value = 0;
            apiEl.value = 0;
        }
    }
    document.addEventListener('DOMContentLoaded', () => {
        const netEl = document.getElementById('fetch-network');
        if (netEl) {
            netEl.addEventListener('change', syncFetcherDiscountsForBoard);
            syncFetcherDiscountsForBoard();
        }
    });

    function escExamHtml(val) {
        return String(val ?? '').replace(/[&<>"']/g, function(c) {
            return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
        });
    }

    async function fetchVariations() {
        const network = document.getElementById('fetch-network').value;
        const gwSelect = document.getElementById('fetch-gateway');
        const gateway = gwSelect.value;
        const gwApiId = gwSelect && gwSelect.selectedOptions && gwSelect.selectedOptions[0] ? (gwSelect.selectedOptions[0].dataset.apiId || '') : '';
        const pDisc = parseFloat(document.getElementById('provider-disc').value) || 0;
        const sDisc = parseFloat(document.getElementById('smart-disc').value) || 0;
        const apiDisc = parseFloat(document.getElementById('api-disc').value) || 0;

        const resultsDiv = document.getElementById('fetch-results');
        const tbody = document.getElementById('fetch-tbody');
        const existingNote = resultsDiv.querySelector('.fetch-note-alert');
        if(existingNote) existingNote.remove();
        tbody.innerHTML = '<tr><td colspan="6" class="text-center py-4"><div class="spinner-border text-primary"></div><br>Fetching latest plans...</td></tr>';
        resultsDiv.style.display = 'block';

        try {
            const response = await fetch(`ajax-fetch-plans.php?gateway=${encodeURIComponent(gateway)}&network=${encodeURIComponent(network)}&type=exam&api_id=${encodeURIComponent(gwApiId)}`);
            const data = await response.json();

            if(!data.success) throw new Error(data.message || 'Fetch failed');

            fetchedPlans = data.plans;
            tbody.innerHTML = '';

            if(data.note) {
                const noteDiv = document.createElement('div');
                noteDiv.className = 'alert alert-warning small mb-2 fetch-note-alert';
                noteDiv.textContent = data.note;
                resultsDiv.insertBefore(noteDiv, resultsDiv.firstChild);
            }

            fetchedPlans.forEach((plan, index) => {
                const providerPrice = parseFloat(plan.price) || 0;
                const costPrice = providerPrice * (1 + (pDisc / 100));

                plan.smartPrice = providerPrice * (1 + (sDisc / 100));
                plan.agentPrice = plan.smartPrice;
                plan.apiPrice = providerPrice * (1 + (apiDisc / 100));

                const profit = plan.smartPrice - costPrice;
                const boardBadge = plan.exam_type ? `<span class="badge bg-light text-dark border me-1">${escExamHtml(String(plan.exam_type).toUpperCase())}</span>` : '';

                const row = `
                    <tr>
                        <td class="fw-bold">${boardBadge}${escExamHtml(plan.name)}</td>
                        <td><code>${escExamHtml(plan.code)}</code></td>
                        <td>₦${providerPrice.toLocaleString()}</td>
                        <td class="text-primary fw-bold">₦${plan.smartPrice.toFixed(2)}</td>
                        <td class="text-success fw-bold">₦${profit.toFixed(2)}</td>
                        <td>
                            <button type="button" onclick="applySinglePlan(${index})" class="btn btn-sm btn-outline-primary">Apply</button>
                        </td>
                    </tr>
                `;
                tbody.insertAdjacentHTML('beforeend', row);
            });

        } catch (err) {
            fetchedPlans = [];
            tbody.innerHTML = `<tr><td colspan="6" class="text-center text-danger py-4"><i class="bi bi-exclamation-triangle fs-2"></i><br>${escExamHtml(err.message)}</td></tr>`;
        }
    }

    function applySinglePlan(index) {
        const plan = fetchedPlans[index];
        if(!plan) return;
        const selectedNetwork = document.getElementById('fetch-network').value;
        const board = (plan.exam_type || selectedNetwork).toLowerCase();
        const inputId = `${board}_${plan.code.toLowerCase().replace(/[\s\-]/g, '_')}_smart_level`;
        const input = document.getElementById(inputId);
        if(input) {
            input.value = plan.smartPrice.toFixed(2);
            const apiInput = document.getElementById(inputId.replace('smart_level', 'api_level'));
            if(apiInput) apiInput.value = plan.apiPrice.toFixed(2);

            const row = input.closest('tr');
            const nameText = row ? row.querySelector('.package-name-text') : null;
            const nameInput = row ? row.querySelector('.product-name-val') : null;
            if(nameText) nameText.innerText = plan.name;
            if(nameInput) nameInput.value = plan.name;

            const sDiscVal = parseFloat(document.getElementById('smart-disc').value) || 0;
            const aDiscVal = parseFloat(document.getElementById('api-disc').value) || 0;
            const sHidden = document.getElementById('exam_smart_disc_' + board);
            const aHidden = document.getElementById('exam_api_disc_' + board);
            if (sHidden) sHidden.value = sDiscVal;
            if (aHidden) aHidden.value = aDiscVal;

            alert(`Applied ${plan.name} with tiered pricing to pricing table. Remember to click Save All Changes.`);
        } else {
            alert(`Plan code ${plan.code} not found in current installation for ${board.toUpperCase()}. Click "Apply All to Pricing Table" or install it first.`);
        }
    }

    async function applyAllFetched() {
        if(!fetchedPlans || fetchedPlans.length === 0) {
            alert("Please fetch plans first.");
            return;
        }
        const network = document.getElementById('fetch-network').value;
        const sDiscVal = parseFloat(document.getElementById('smart-disc').value) || 0;
        const aDiscVal = parseFloat(document.getElementById('api-disc').value) || 0;
        const gwSelect = document.getElementById('fetch-gateway');
        const gwApiId = gwSelect && gwSelect.selectedOptions && gwSelect.selectedOptions[0] ? gwSelect.selectedOptions[0].dataset.apiId : '';
        const settingSelect = document.querySelector('select[name="api-id"]');
        let api_id = settingSelect ? settingSelect.value : '';
        if (!api_id && Number(gwApiId) > 0) api_id = gwApiId;
        if (!api_id && settingSelect) {
            const realOpts = Array.from(settingSelect.options).filter(o => o.value && !o.disabled);
            if (realOpts.length === 1) api_id = realOpts[0].value;
        }

        if(!api_id) {
            alert("Please select an Exam API Gateway in the API Setting card on the left before saving.");
            return;
        }

        const targetDesc = network === 'all' ? 'ALL EXAM BOARDS' : network.toUpperCase();
        if(!confirm(`This will save/update ${fetchedPlans.length} plan(s) for ${targetDesc} to the database. Continue?`)) return;

        try {
            const response = await fetch('ajax-save-plans.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    network: network,
                    api_id: api_id,
                    type: 'exam',
                    smart_disc: sDiscVal,
                    api_disc: aDiscVal,
                    plans: fetchedPlans
                })
            });
            const data = await response.json();
            if(data.success) {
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



<?php bc_adm_foot(array("area" => "admin")); ?>
