<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-config.php");
    include_once(__DIR__ . "/../func/bc-intl-airtime.php");
    if (is_file(__DIR__ . "/../func/bc-promo-ads.php")) {
        include_once(__DIR__ . "/../func/bc-promo-ads.php");
    }
    $vid = $get_logged_user_details["vendor_id"] ?? resolveVendorID();

    if(isset($_POST["regenerate"]) && isset($_SESSION["user_session"])){
        $api_key = substr(str_shuffle("abdcefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ12345678901234567890"), 0, 50);
		mysqli_query($connection_server, "UPDATE sas_users SET api_key='$api_key' WHERE vendor_id='$vid' && username='".$get_logged_user_details["username"]."'");
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit();
    }
?>
<?php
// Plate app shell: one shared chrome for the signed-in console.
include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("Product Pricing & Discounts | " . ($get_all_site_details["site_title"]));
?>
<style data-pkx="page-redesign">
/* Pricing — modern fintech redesign layer (2026-11) */
.pk-app__wrap .card{border-radius:20px!important}
.pk-app__wrap .table td,.pk-app__wrap .table th{vertical-align:middle}
.pk-app__wrap .badge{padding:.4rem .7rem}
.pk-app__wrap .text-primary{color:var(--brand)!important}
.pk-app__wrap .d-inline-flex.align-items-center.gap-1{font-weight:700}
</style>
    <style>
        :root {
            --primary-gradient: linear-gradient(135deg, #1e3c72 0%, #2a5298 100%);
            --glass-bg: rgba(255, 255, 255, 0.85);
            --card-shadow: 0 10px 30px rgba(0, 0, 0, 0.05);
            --border-radius: 16px;
        }

        body.public-pricing {
            background-color: #f4f6f9;
            color: #333;
            min-height: 100vh;
        }

        .public-navbar {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            border-bottom: 1px solid rgba(0,0,0,0.05);
            padding: 15px 0;
            position: sticky;
            top: 0;
            z-index: 1000;
        }

        .pricing-header-card {
            background: var(--primary-gradient);
            border: none;
            border-radius: var(--border-radius);
            color: white;
            padding: 40px;
            box-shadow: 0 15px 35px rgba(30, 60, 114, 0.2);
            position: relative;
            overflow: hidden;
        }

        .pricing-header-card::before {
            content: '';
            position: absolute;
            top: -50%;
            right: -20%;
            width: 300px;
            height: 300px;
            background: rgba(255, 255, 255, 0.05);
            border-radius: 50%;
            pointer-events: none;
        }

        .nav-pricing {
            border: none;
            gap: 10px;
            margin-bottom: 25px;
        }

        .nav-pricing .nav-link {
            border: 1px solid rgba(0,0,0,0.06);
            border-radius: 50px;
            color: #495057;
            font-weight: 600;
            padding: 12px 24px;
            background: white;
            transition: all 0.3s ease;
            box-shadow: 0 2px 5px rgba(0,0,0,0.02);
        }

        .nav-pricing .nav-link.active {
            background: var(--primary-gradient) !important;
            color: white !important;
            border-color: transparent;
            box-shadow: 0 5px 15px rgba(30, 60, 114, 0.25);
        }

        .pricing-table-card {
            background: var(--glass-bg);
            border: none;
            border-radius: var(--border-radius);
            box-shadow: var(--card-shadow);
            backdrop-filter: blur(5px);
            overflow: hidden;
            transition: transform 0.3s ease;
        }

        .table-responsive {
            border-radius: var(--border-radius);
        }

        .table th {
            background: #f8f9fa;
            font-weight: 700;
            color: #2a5298;
            border-bottom: 2px solid #eef2f6;
            text-transform: uppercase;
            font-size: 0.8rem;
            letter-spacing: 0.5px;
            padding: 15px;
        }

        .table td {
            padding: 14px 15px;
            border-bottom: 1px solid #eef2f6;
            font-size: 0.9rem;
            color: #495057;
        }

        .table-striped tbody tr:nth-of-type(odd) {
            background-color: rgba(42, 82, 152, 0.015);
        }

        .search-box-wrap {
            position: relative;
            max-width: 400px;
        }

        .search-box-wrap i {
            position: absolute;
            left: 16px;
            top: 50%;
            transform: translateY(-50%);
            color: #999;
        }

        .search-input {
            border: 1px solid rgba(0,0,0,0.08);
            border-radius: 50px;
            padding: 12px 20px 12px 45px;
            font-size: 0.9rem;
            width: 100%;
            box-shadow: inset 0 2px 4px rgba(0,0,0,0.02);
            transition: all 0.3s;
        }

        .search-input:focus {
            outline: none;
            border-color: #2a5298;
            box-shadow: 0 0 0 3px rgba(42, 82, 152, 0.15);
        }

        .empty-pricing-card {
            border: 2px dashed rgba(0,0,0,0.08);
            border-radius: var(--border-radius);
            padding: 60px 40px;
            background: white;
        }

        .badge-discount {
            background: rgba(40, 167, 69, 0.1);
            color: #28a745;
            font-weight: 700;
            padding: 5px 12px;
            border-radius: 50px;
            font-size: 0.82rem;
        }

        .badge-tier {
            font-size: 0.75rem;
            font-weight: 700;
            padding: 4px 8px;
            border-radius: 4px;
        }

        .badge-tier-smart { background: rgba(0, 123, 255, 0.1); color: #007bff; }
        .badge-tier-agent { background: rgba(253, 126, 20, 0.1); color: #fd7e14; }
        .badge-tier-api { background: rgba(111, 66, 193, 0.1); color: #6f42c1; }
    </style>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "Service Pricing & Discounts", "crumb" => "Home / Pricing")); ?>

    <?php
        // ── Pricing Generator Helper Functions ──
        function airtimeAPIDoc(){
            global $connection_server, $vid;
            $product_name_arrays = array(1 => "mtn", 2 => "airtel", 3 => "9mobile", 4 => "glo");
            $acc_smart_level_table_name = "sas_smart_parameter_values";
            $acc_api_level_table_name = "sas_api_parameter_values";

            $product_tr_list = "";
            foreach($product_name_arrays as $pname){
                $__bc_q = mysqli_query($connection_server, "SELECT * FROM sas_airtime_status WHERE vendor_id='$vid' && product_name='$pname' && status=1"); $status = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                if(!$status) continue;
                $api_id = $status['api_id'];
                $__bc_q = mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='$vid' && product_name='$pname' && status=1 LIMIT 1"); $product_table = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                if(!empty($product_table["id"])){
                    $q1 = mysqli_query($connection_server, "SELECT * FROM $acc_smart_level_table_name WHERE vendor_id='$vid' && api_id='$api_id' && product_id='".$product_table["id"]."' && status=1");
                    $q3 = mysqli_query($connection_server, "SELECT * FROM $acc_api_level_table_name WHERE vendor_id='$vid' && api_id='$api_id' && product_id='".$product_table["id"]."' && status=1");

                    if($q1 && mysqli_num_rows($q1) > 0){
                        while(($d1 = mysqli_fetch_assoc($q1)) && ($d3 = mysqli_fetch_assoc($q3))){
                            $product_tr_list .= '<tr>
                                    <td class="fw-bold"><i class="bi bi-telephone text-primary me-2"></i>Airtime</td>
                                    <td><span class="badge bg-secondary">'.strtoupper($pname).'</span></td>
                                    <td class="text-muted font-monospace small">'.$product_table["product_name"].'</td>
                                    <td class="text-muted small">VTU Discount</td>
                                    <td><span class="badge-discount">'.toDecimal($d1["val_1"], 2).'% Off</span></td>
                                    <td><span class="badge-discount bg-success bg-opacity-10 text-success">'.toDecimal($d3["val_1"], 2).'% Off</span></td>
                                </tr>';
                        }
                    }
                }
            }
            return $product_tr_list;
        }

        function dataAPIDoc(){
            global $connection_server, $vid;
            $product_name_arrays = array(1 => "mtn", 2 => "airtel", 3 => "9mobile", 4 => "glo");

            $product_tr_list = "";
            foreach($product_name_arrays as $pname){
                $__bc_q = mysqli_query($connection_server, "SELECT api_id FROM sas_shared_data_status WHERE vendor_id='$vid' && product_name='$pname' && status=1"); $shared = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                $__bc_q = mysqli_query($connection_server, "SELECT api_id FROM sas_sme_data_status WHERE vendor_id='$vid' && product_name='$pname' && status=1"); $sme = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                $__bc_q = mysqli_query($connection_server, "SELECT api_id FROM sas_cg_data_status WHERE vendor_id='$vid' && product_name='$pname' && status=1"); $cg = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;

                $enabled_types = [];
                if ($shared) $enabled_types[] = 'shared-data';
                if ($sme) $enabled_types[] = 'sme-data';
                if ($cg) $enabled_types[] = 'cg-data';
                if(empty($enabled_types)) continue;

                $type_list = "'" . implode("','", $enabled_types) . "'";
                $__bc_q = mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='$vid' && product_name='$pname' && status=1 LIMIT 1"); $product_table = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;

                if($product_table){
                    $q = mysqli_query($connection_server, "SELECT s.api_id, s.val_1, s.val_2 as p1, s.val_4, i.val_2 as p3, api.api_type
                        FROM sas_smart_parameter_values s
                        LEFT JOIN sas_api_parameter_values i ON s.vendor_id=i.vendor_id AND s.product_id=i.product_id AND s.val_1=i.val_1 AND s.api_id=i.api_id
                        JOIN sas_apis api ON s.api_id=api.id AND s.vendor_id=api.vendor_id
                        WHERE s.vendor_id='$vid' AND s.product_id='".$product_table["id"]."' AND api.api_type IN ($type_list) AND api.status=1 AND s.status=1
                        ORDER BY api.api_type, CAST(s.val_2 AS UNSIGNED) ASC");

                    while($q && ($row = mysqli_fetch_assoc($q))){
                        $descriptive_name = !empty($row["val_4"]) ? $row["val_4"] : $row["val_1"];
                        $dtype_slug = (string)($row["api_type"] ?? '');
                        $type_display = strtoupper(str_replace("-", " ", $dtype_slug ?: 'DATA'));
                        $p1_base = (float)$row["p1"];
                        $p3_base = (float)(($row["p3"] !== null && $row["p3"] !== '') ? $row["p3"] : $row["p1"]);
                        $p1_res = ($dtype_slug !== '' && function_exists('bc_promo_resolve_data_plan_price')) ? bc_promo_resolve_data_plan_price($connection_server, (int)$vid, $dtype_slug, (string)$pname, (string)$row["val_1"], $p1_base, 1, (int)$row["api_id"]) : ['is_promo' => false, 'effective_price' => $p1_base];
                        $p3_res = ($dtype_slug !== '' && function_exists('bc_promo_resolve_data_plan_price')) ? bc_promo_resolve_data_plan_price($connection_server, (int)$vid, $dtype_slug, (string)$pname, (string)$row["val_1"], $p3_base, 3, (int)$row["api_id"]) : ['is_promo' => false, 'effective_price' => $p3_base];
                        $p1_sav = max(0.0, $p1_base - (float)$p1_res['effective_price']);
                        $p3_sav = max(0.0, $p3_base - (float)$p3_res['effective_price']);
                        $p1_cell = !empty($p1_res['is_promo'])
                            ? ('₦'.number_format((float)$p1_res['effective_price'], 2).' <span class="badge bg-success ms-1">PROMO</span> <del class="text-muted small fw-normal">₦'.number_format($p1_base, 2).'</del>'.($p1_sav > 0 ? '<div class="small text-success fw-normal">Save ₦'.number_format($p1_sav, 2).' (-'.(int)($p1_res['discount_percent'] ?? 0).'%)</div>' : ''))
                            : ('₦'.number_format($p1_base, 2));
                        $p3_cell = !empty($p3_res['is_promo'])
                            ? ('₦'.number_format((float)$p3_res['effective_price'], 2).' <span class="badge bg-success ms-1">PROMO</span> <del class="text-muted small fw-normal">₦'.number_format($p3_base, 2).'</del>'.($p3_sav > 0 ? '<div class="small text-success fw-normal">Save ₦'.number_format($p3_sav, 2).' (-'.(int)($p3_res['discount_percent'] ?? 0).'%)</div>' : ''))
                            : ('₦'.number_format($p3_base, 2));
                        $product_tr_list .= '<tr>
                                <td class="fw-bold"><i class="bi bi-wifi text-success me-2"></i>Internet Data</td>
                                <td><span class="badge bg-secondary">'.strtoupper($pname).'</span></td>
                                <td class="small fw-semibold text-muted">'.$type_display.'</td>
                                <td class="fw-bold text-dark">'.str_replace("_", " ", $descriptive_name).'</td>
                                <td class="fw-bold text-primary">'.$p1_cell.'</td>
                                <td class="fw-bold text-success">'.$p3_cell.'</td>
                            </tr>';
                    }
                }
            }
            return $product_tr_list;
        }

        function directDataAPIDoc(){
            global $connection_server, $vid;
            $product_name_arrays = array(1 => "mtn", 2 => "airtel", 3 => "9mobile", 4 => "glo");

            $product_tr_list = "";
            foreach($product_name_arrays as $pname){
                $__bc_q = mysqli_query($connection_server, "SELECT api_id FROM sas_dd_data_status WHERE vendor_id='$vid' && product_name='$pname' && status=1 LIMIT 1"); $dd = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                if(!$dd) continue;

                $__bc_q = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vid' && product_name='$pname' && status=1 LIMIT 1"); $product_table = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                if(!$product_table || empty($product_table["id"])) continue;

                $pid = $product_table["id"];
                $q = mysqli_query($connection_server, "SELECT s.api_id, s.val_1, s.val_2 as p1, s.val_3, s.val_4, i.val_2 as p3
                    FROM sas_smart_parameter_values s
                    LEFT JOIN sas_api_parameter_values i ON s.vendor_id=i.vendor_id AND s.product_id=i.product_id AND s.val_1=i.val_1 AND s.api_id=i.api_id
                    JOIN sas_apis api ON s.api_id=api.id AND s.vendor_id=api.vendor_id
                    WHERE s.vendor_id='$vid' && s.product_id='$pid' && api.api_type='dd-data' && api.status=1 && s.status=1
                    ORDER BY CAST(s.val_2 AS UNSIGNED) ASC");

                while($q && ($row = mysqli_fetch_assoc($q))){
                    $row_dd_api_id = (int)($row["api_id"] ?? 0);
                    $descriptive_name = !empty($row["val_4"]) ? $row["val_4"] : $row["val_1"];
                    $p1_base = (float)$row["p1"];
                    $p3_base = (float)(($row["p3"] !== null && $row["p3"] !== '') ? $row["p3"] : $row["p1"]);
                    $validity = !empty($row["val_3"]) ? $row["val_3"] . ' Days' : 'Direct Data';
                    $p1_res = function_exists('bc_promo_resolve_data_plan_price') ? bc_promo_resolve_data_plan_price($connection_server, (int)$vid, 'dd-data', (string)$pname, (string)$row["val_1"], $p1_base, 1, $row_dd_api_id) : ['is_promo' => false, 'effective_price' => $p1_base];
                    $p3_res = function_exists('bc_promo_resolve_data_plan_price') ? bc_promo_resolve_data_plan_price($connection_server, (int)$vid, 'dd-data', (string)$pname, (string)$row["val_1"], $p3_base, 3, $row_dd_api_id) : ['is_promo' => false, 'effective_price' => $p3_base];
                    $p1_sav = max(0.0, $p1_base - (float)$p1_res['effective_price']);
                    $p3_sav = max(0.0, $p3_base - (float)$p3_res['effective_price']);
                    $p1_cell = !empty($p1_res['is_promo'])
                        ? ('₦'.number_format((float)$p1_res['effective_price'], 2).' <span class="badge bg-success ms-1">PROMO</span> <del class="text-muted small fw-normal">₦'.number_format($p1_base, 2).'</del>'.($p1_sav > 0 ? '<div class="small text-success fw-normal">Save ₦'.number_format($p1_sav, 2).' (-'.(int)($p1_res['discount_percent'] ?? 0).'%)</div>' : ''))
                        : ('₦'.number_format($p1_base, 2));
                    $p3_cell = !empty($p3_res['is_promo'])
                        ? ('₦'.number_format((float)$p3_res['effective_price'], 2).' <span class="badge bg-success ms-1">PROMO</span> <del class="text-muted small fw-normal">₦'.number_format($p3_base, 2).'</del>'.($p3_sav > 0 ? '<div class="small text-success fw-normal">Save ₦'.number_format($p3_sav, 2).' (-'.(int)($p3_res['discount_percent'] ?? 0).'%)</div>' : ''))
                        : ('₦'.number_format($p3_base, 2));
                    $product_tr_list .= '<tr>
                            <td class="fw-bold"><i class="bi bi-lightning-charge text-info me-2"></i>Direct Data</td>
                            <td><span class="badge bg-secondary">'.strtoupper($pname).'</span></td>
                            <td class="fw-bold text-dark">'.htmlspecialchars(str_replace("_", " ", $descriptive_name), ENT_QUOTES, 'UTF-8').'</td>
                            <td class="text-muted small">'.htmlspecialchars($validity, ENT_QUOTES, 'UTF-8').'</td>
                            <td class="fw-bold text-primary">'.$p1_cell.'</td>
                            <td class="fw-bold text-success">'.$p3_cell.'</td>
                        </tr>';
                }
            }
            return $product_tr_list;
        }

        function cableAPIDoc(){
            global $connection_server, $vid;
            $product_name_arrays = ["startimes", "dstv", "gotv"];
            $product_tr_list = "";
            foreach($product_name_arrays as $pname){
                $__bc_q = mysqli_query($connection_server, "SELECT api_id FROM sas_cable_status WHERE vendor_id='$vid' && product_name='$pname' && status=1"); $status = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                if(!$status) continue;
                $api_id = $status['api_id'];
                $__bc_q = mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='$vid' && product_name='$pname' && status=1 LIMIT 1"); $product_table = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                if($product_table){
                    $q1 = mysqli_query($connection_server, "SELECT * FROM sas_smart_parameter_values WHERE vendor_id='$vid' && api_id='$api_id' && product_id='".$product_table["id"]."' && status=1");
                    $q3 = mysqli_query($connection_server, "SELECT * FROM sas_api_parameter_values WHERE vendor_id='$vid' && api_id='$api_id' && product_id='".$product_table["id"]."' && status=1");
                    while(($d1 = mysqli_fetch_assoc($q1)) && ($d3 = mysqli_fetch_assoc($q3))){
                        $descriptive_name = !empty($d1["val_4"]) ? $d1["val_4"] : $d1["val_1"];
                        $product_tr_list .= '<tr>
                                <td class="fw-bold"><i class="bi bi-tv text-warning me-2"></i>Cable TV</td>
                                <td><span class="badge bg-dark">'.strtoupper($pname).'</span></td>
                                <td class="small fw-semibold text-muted">'.str_replace("_", " ", $descriptive_name).'</td>
                                <td class="text-muted small">Subscription</td>
                                <td class="fw-bold text-primary">₦'.number_format($d1["val_2"], 2).'</td>
                                <td class="fw-bold text-success">₦'.number_format($d3["val_2"], 2).'</td>
                            </tr>';
                    }
                }
            }
            return $product_tr_list;
        }

        function examAPIDoc(){
            global $connection_server, $vid;
            $product_name_arrays = ["waec", "neco", "nabteb", "jamb", "nbais", "examinify"];
            $product_tr_list = "";
            foreach($product_name_arrays as $pname){
                $__bc_q = mysqli_query($connection_server, "SELECT api_id FROM sas_exam_status WHERE vendor_id='$vid' && product_name='$pname' && status=1"); $status = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                if(!$status) continue;
                $api_id = $status['api_id'];
                $__bc_q = mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='$vid' && product_name='$pname' && status=1 LIMIT 1"); $product_table = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                if($product_table){
                    $pid = $product_table["id"];
                    $q = mysqli_query($connection_server, "SELECT s.val_1, s.val_2 as p1, s.val_4, i.val_2 as p3
                        FROM sas_smart_parameter_values s
                        LEFT JOIN sas_api_parameter_values i ON s.vendor_id=i.vendor_id AND s.product_id=i.product_id AND s.val_1=i.val_1 AND s.api_id=i.api_id
                        WHERE s.vendor_id='$vid' && s.api_id='$api_id' && s.product_id='$pid' && s.status=1 && s.val_2 > 0
                        ORDER BY CAST(s.val_2 AS UNSIGNED) ASC");
                    while($q && ($row = mysqli_fetch_assoc($q))){
                        $descriptive_name = !empty($row["val_4"]) ? $row["val_4"] : ucwords(str_replace(["_", "-"], " ", $row["val_1"]));
                        $p3 = ($row["p3"] !== null && $row["p3"] !== '') ? $row["p3"] : $row["p1"];
                        $product_tr_list .= '<tr>
                                <td class="fw-bold"><i class="bi bi-mortarboard text-danger me-2"></i>Exam Pin</td>
                                <td><span class="badge bg-danger">'.strtoupper($pname).'</span></td>
                                <td class="small fw-semibold text-muted">'.htmlspecialchars(str_replace("_", " ", $descriptive_name), ENT_QUOTES, 'UTF-8').'</td>
                                <td class="text-muted small">EPIN</td>
                                <td class="fw-bold text-primary">₦'.number_format((float)$row["p1"], 2).'</td>
                                <td class="fw-bold text-success">₦'.number_format((float)$p3, 2).'</td>
                            </tr>';
                    }
                }
            }
            return $product_tr_list;
        }

        function electricAPIDoc(){
            global $connection_server, $vid;
            $product_name_arrays = ["ekedc", "eedc", "ikedc", "jedc", "kedco", "ibedc", "phed", "aedc", "yedc"];
            $product_tr_list = "";
            foreach($product_name_arrays as $pname){
                $__bc_q = mysqli_query($connection_server, "SELECT api_id FROM sas_electric_status WHERE vendor_id='$vid' && product_name='$pname' && status=1"); $status = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                if(!$status) continue;
                $api_id = $status['api_id'];
                $__bc_q = mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='$vid' && product_name='$pname' && status=1 LIMIT 1"); $product_table = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                if($product_table){
                    $q1 = mysqli_query($connection_server, "SELECT * FROM sas_smart_parameter_values WHERE vendor_id='$vid' && api_id='$api_id' && product_id='".$product_table["id"]."' && status=1");
                    $q3 = mysqli_query($connection_server, "SELECT * FROM sas_api_parameter_values WHERE vendor_id='$vid' && api_id='$api_id' && product_id='".$product_table["id"]."' && status=1");
                    while(($d1 = mysqli_fetch_assoc($q1)) && ($d3 = mysqli_fetch_assoc($q3))){
                        $product_tr_list .= '<tr>
                                <td class="fw-bold"><i class="bi bi-lightning text-info me-2"></i>Electricity</td>
                                <td><span class="badge bg-info text-dark">'.strtoupper($pname).'</span></td>
                                <td class="small fw-semibold text-muted">PREPAID / POSTPAID</td>
                                <td class="text-muted small">Utility Fee</td>
                                <td><span class="badge-discount bg-primary bg-opacity-10 text-primary">'.toDecimal($d1["val_1"], 2).'% Fee</span></td>
                                <td><span class="badge-discount bg-success bg-opacity-10 text-success">'.toDecimal($d3["val_1"], 2).'% Fee</span></td>
                            </tr>';
                    }
                }
            }
            return $product_tr_list;
        }

        function dataRechargeAPIDoc(){
            global $connection_server, $vid;
            $product_name_arrays = ["mtn", "airtel", "9mobile", "glo"];
            $product_tr_list = "";
            foreach($product_name_arrays as $pname){
                $__bc_q = mysqli_query($connection_server, "SELECT api_id FROM sas_datacard_status WHERE vendor_id='$vid' && product_name='$pname' && status=1"); $dc = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                $__bc_q = mysqli_query($connection_server, "SELECT api_id FROM sas_rechargecard_status WHERE vendor_id='$vid' && product_name='$pname' && status=1"); $rc = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                $api_ids = array_unique(array_filter([$dc['api_id'] ?? null, $rc['api_id'] ?? null]));
                if(empty($api_ids)) continue;
                $api_id_stmt = "api_id IN ('" . implode("','", $api_ids) . "')";
                $__bc_q = mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='$vid' && product_name='$pname' && status=1 LIMIT 1"); $product_table = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                if($product_table){
                    $q1 = mysqli_query($connection_server, "SELECT * FROM sas_smart_parameter_values WHERE vendor_id='$vid' && $api_id_stmt && product_id='".$product_table["id"]."' && status=1");
                    $q3 = mysqli_query($connection_server, "SELECT * FROM sas_api_parameter_values WHERE vendor_id='$vid' && $api_id_stmt && product_id='".$product_table["id"]."' && status=1");
                    while(($d1 = mysqli_fetch_assoc($q1)) && ($d3 = mysqli_fetch_assoc($q3))){
                        $__bc_q = mysqli_query($connection_server, "SELECT api_type FROM sas_apis WHERE id='".$d1["api_id"]."' LIMIT 1"); $api_info = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                        $product_tr_list .= '<tr>
                                <td class="fw-bold"><i class="bi bi-printer text-secondary me-2"></i>Recharge Card</td>
                                <td><span class="badge bg-secondary">'.strtoupper($pname).'</span></td>
                                <td class="small fw-semibold text-muted">'.strtoupper($api_info["api_type"] ?? 'CARD').'</td>
                                <td class="text-muted small">Qty: '.$d1["val_1"].'</td>
                                <td class="fw-bold text-primary">₦'.number_format($d1["val_2"], 2).'</td>
                                <td class="fw-bold text-success">₦'.number_format($d3["val_2"], 2).'</td>
                            </tr>';
                    }
                }
            }
            return $product_tr_list;
        }

        function bulksmsAPIDoc(){
            global $connection_server, $vid;
            $product_name_arrays = ["mtn", "airtel", "9mobile", "glo"];
            $product_tr_list = "";
            foreach($product_name_arrays as $pname){
                $__bc_q = mysqli_query($connection_server, "SELECT api_id FROM sas_bulk_sms_status WHERE vendor_id='$vid' && product_name='$pname' && status=1"); $status = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                if(!$status) continue;
                $api_id = $status['api_id'];
                $__bc_q = mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='$vid' && product_name='$pname' && status=1 LIMIT 1"); $product_table = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                if($product_table){
                    $q1 = mysqli_query($connection_server, "SELECT * FROM sas_smart_parameter_values WHERE vendor_id='$vid' && api_id='$api_id' && product_id='".$product_table["id"]."' && status=1");
                    $q3 = mysqli_query($connection_server, "SELECT * FROM sas_api_parameter_values WHERE vendor_id='$vid' && api_id='$api_id' && product_id='".$product_table["id"]."' && status=1");
                    while(($d1 = mysqli_fetch_assoc($q1)) && ($d3 = mysqli_fetch_assoc($q3))){
                        $product_tr_list .= '<tr>
                                <td class="fw-bold"><i class="bi bi-chat-dots text-dark me-2"></i>Bulk SMS</td>
                                <td><span class="badge bg-secondary">'.strtoupper($pname).'</span></td>
                                <td class="small fw-semibold text-muted">PER UNIT</td>
                                <td class="text-muted small">SMS</td>
                                <td class="fw-bold text-primary">₦'.number_format($d1["val_2"], 2).'</td>
                                <td class="fw-bold text-success">₦'.number_format($d3["val_2"], 2).'</td>
                            </tr>';
                    }
                }
            }
            return $product_tr_list;
        }

        function bundleCardAPIDoc(){
            global $connection_server, $vid;
            $product_tr_list = "";
            $q = mysqli_query($connection_server, "SELECT p.*, prod.product_name FROM sas_databundle_plans p JOIN sas_products prod ON p.product_id = prod.id WHERE p.vendor_id='$vid' && p.status=1");

            while($plan = mysqli_fetch_assoc($q)){
                $dtype = $plan['data_type'];
                $pname = $plan['product_name'];
                $pid = $plan['product_id'];
                $pcode = $plan['plan_code'];

                $type_tables = ["sme-data" => "sas_sme_data_status", "shared-data" => "sas_shared_data_status", "cg-data" => "sas_cg_data_status", "dd-data" => "sas_dd_data_status"];
                $__bc_q = mysqli_query($connection_server, "SELECT api_id FROM ".$type_tables[$dtype]." WHERE vendor_id='$vid' && product_name='$pname' && status=1"); $status_res = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_assoc($__bc_q) : null;
                if(!$status_res) continue;

                $api_id = $status_res['api_id'];

                $__bc_q = mysqli_query($connection_server, "SELECT val_2 FROM sas_smart_parameter_values WHERE vendor_id='$vid' AND api_id='$api_id' AND product_id='$pid' AND val_1='$pcode' AND status=1"); $d1 = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_assoc($__bc_q) : null;
                $__bc_q = mysqli_query($connection_server, "SELECT val_2 FROM sas_api_parameter_values WHERE vendor_id='$vid' AND api_id='$api_id' AND product_id='$pid' AND val_1='$pcode' AND status=1"); $d3 = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_assoc($__bc_q) : null;

                if($d1){
                    $product_tr_list .= '<tr>
                        <td class="fw-bold"><i class="bi bi-phone text-muted me-2"></i>Bundle Card</td>
                        <td><span class="badge bg-secondary">'.strtoupper($pname).'</span></td>
                        <td class="small fw-semibold text-muted">'.strtoupper(str_replace("-"," ",$dtype)).'</td>
                        <td class="fw-bold text-dark">Code: '.$pcode.'</td>
                        <td class="fw-bold text-primary">₦'.number_format($d1["val_2"], 2).'</td>
                        <td class="fw-bold text-success">₦'.number_format(($d3 ?: $d1)["val_2"], 2).'</td>
                    </tr>';
                }
            }
            return $product_tr_list;
        }

        // Fetch All pricing data synchronously
        $airtime_html = airtimeAPIDoc();
        $data_html = dataAPIDoc();
        $direct_data_html = directDataAPIDoc();
        $cable_html = cableAPIDoc();
        $exam_html = examAPIDoc();
        $electric_html = electricAPIDoc();
        $recharge_html = dataRechargeAPIDoc();
        $sms_html = bulksmsAPIDoc();
        $bundle_card_html = bundleCardAPIDoc();
        $global_airtime_html = '';
        if (!function_exists('isServiceEnabled') || isServiceEnabled('intl_airtime')) {
            $ga_active = bc_intl_airtime_active_provider($connection_server, (int)$vid);
            $ga_cfg = bc_intl_airtime_get_provider_config($connection_server, (int)$vid, $ga_active);
            $ga_providers = bc_intl_airtime_providers();
            $ga_meta = $ga_providers[$ga_active] ?? $ga_providers['vtpass'];
            foreach ([5000.0, 10000.0, 25000.0] as $sample_amt) {
                $gq = bc_intl_airtime_calculate_quote($ga_cfg, $sample_amt, null, 1);
                $global_airtime_html .= '<tr>
                    <td class="fw-bold"><i class="bi bi-globe2 text-info me-2"></i>Global Airtime</td>
                    <td><span class="badge bg-info text-dark">INTERNATIONAL</span></td>
                    <td class="small fw-semibold text-muted">' . htmlspecialchars($ga_meta['coverage'], ENT_QUOTES, 'UTF-8') . '</td>
                    <td class="fw-bold text-dark">₦' . number_format($sample_amt, 0) . ' Value</td>
                    <td class="fw-bold text-primary">₦' . number_format((float)$gq['personal_ngn'], 2) . ' <small class="text-success d-block fw-normal">' . htmlspecialchars(bc_intl_airtime_format_discount_label((float)$gq['personal_discount_pct'], 'Personal'), ENT_QUOTES, 'UTF-8') . '</small></td>
                    <td class="fw-bold text-success">₦' . number_format((float)$gq['business_ngn'], 2) . ' <small class="text-success d-block fw-normal">' . htmlspecialchars(bc_intl_airtime_format_discount_label((float)$gq['business_discount_pct'], 'Business'), ENT_QUOTES, 'UTF-8') . '</small></td>
                </tr>';
            }
            $global_airtime_html .= '<tr>
                <td class="fw-bold"><i class="bi bi-braces text-primary me-2"></i>Global Airtime API</td>
                <td><span class="badge bg-dark">API</span></td>
                <td class="small fw-semibold text-muted">Countries, Operators, Rates &amp; Purchase</td>
                <td><code>POST /web/api/global-airtime.php</code></td>
                <td class="text-muted small">Web / App</td>
                <td class="fw-bold text-success">Business Tier Active</td>
            </tr>';
        }

        // Empty state check
        $total_items = strlen($airtime_html) + strlen($data_html) + strlen($direct_data_html) + strlen($cable_html) + strlen($exam_html) + strlen($electric_html) + strlen($recharge_html) + strlen($sms_html) + strlen($bundle_card_html) + strlen($global_airtime_html);
        $is_pricing_empty = ($total_items === 0);
    ?>

    <div class="container py-4 <?php echo !isset($_SESSION['user_session']) ? '' : 'main-content-vtu'; ?>">
        
        <!-- Header Banner Card -->
        <div class="card pricing-header-card mb-4 text-center text-sm-start">
            <div class="row align-items-center g-4">
                <div class="col-sm-8">
                    <h2 class="fw-bold mb-2">Service Pricing & Discounts</h2>
                    <p class="mb-0 opacity-75">Explore our transparent pricing tiers for Personal accounts and verified Business accounts using our high-speed APIs.</p>
                </div>
                <div class="col-sm-4 text-sm-end text-center">
                    <span class="badge bg-light text-primary py-2 px-3 fw-bold rounded-pill shadow-sm"><i class="bi bi-shield-check me-1"></i> Best VTU Rates</span>
                </div>
            </div>
        </div>

        <?php if($is_pricing_empty): ?>
            <!-- Fallback Empty State if Admin hasn't setup prices yet -->
            <?php $__v_email_q = mysqli_query($connection_server, "SELECT email FROM sas_vendors WHERE id='$vid' LIMIT 1"); $vendor_contact_email = ($__v_email_q instanceof mysqli_result) ? (mysqli_fetch_assoc($__v_email_q)['email'] ?? '') : ''; ?>
            <div class="empty-pricing-card text-center my-5 bg-white shadow-sm border rounded-4 py-5">
                <i class="bi bi-tags-fill text-muted mb-3 opacity-50" style="font-size: 4rem;"></i>
                <h4 class="fw-bold text-dark mb-2">Pricing Currently Unavailable</h4>
                <p class="text-muted mx-auto mb-4" style="max-width: 500px;">The administrator is currently configuring the pricing and discount tables for this portal. Please contact our support team or try again later.</p>
                <a href="mailto:<?php echo htmlspecialchars($vendor_contact_email); ?>" class="btn btn-primary rounded-pill px-4 fw-bold shadow"><i class="bi bi-envelope-fill me-2"></i>Contact Administrator</a>
            </div>
        <?php else: ?>
            
            <!-- Modern Responsive Search and Navigation Tabs -->
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4">
                <div class="search-box-wrap w-100">
                    <i class="bi bi-search"></i>
                    <input type="text" id="pricingSearch" onkeyup="filterPricingTable()" placeholder="Search networks, services, or plans..." class="search-input">
                </div>
                
                <!-- Pricing Tier Key Legend -->
                <div class="d-flex flex-wrap gap-2 text-muted small">
                    <span class="d-inline-flex align-items-center gap-1"><span class="badge-tier badge-tier-smart">Personal</span> Personal Account</span>
                    <span class="d-inline-flex align-items-center gap-1"><span class="badge-tier badge-tier-api">Business</span> Business Account</span>
                </div>
            </div>

            <!-- Tab Buttons -->
            <ul class="nav nav-pricing flex-wrap justify-content-center justify-content-md-start" id="pricingTabs" role="tablist">
                <?php
                    $tab_index = 0;
                    $tabs = [
                        ['id' => 'airtime', 'title' => 'Airtime', 'icon' => 'bi-telephone', 'html' => $airtime_html],
                        ['id' => 'data', 'title' => 'Data Bundle', 'icon' => 'bi-wifi', 'html' => $data_html],
                        ['id' => 'direct-data', 'title' => 'Direct Data', 'icon' => 'bi-lightning-charge', 'html' => $direct_data_html],
                        ['id' => 'cable', 'title' => 'Cable TV', 'icon' => 'bi-tv', 'html' => $cable_html],
                        ['id' => 'electric', 'title' => 'Electricity', 'icon' => 'bi-lightning', 'html' => $electric_html],
                        ['id' => 'exam', 'title' => 'Exam Pin', 'icon' => 'bi-mortarboard', 'html' => $exam_html],
                        ['id' => 'recharge', 'title' => 'Recharge Card', 'icon' => 'bi-printer', 'html' => $recharge_html],
                        ['id' => 'sms', 'title' => 'Bulk SMS', 'icon' => 'bi-chat-dots', 'html' => $sms_html],
                        ['id' => 'bundle-card', 'title' => 'Bundle Card', 'icon' => 'bi-phone', 'html' => $bundle_card_html],
                        ['id' => 'global-airtime', 'title' => 'Global Airtime', 'icon' => 'bi-globe2', 'html' => $global_airtime_html]
                    ];

                    foreach($tabs as $tab) {
                        if(empty($tab['html'])) continue;
                        $active_class = ($tab_index === 0) ? 'active' : '';
                        echo '<li class="nav-item" role="presentation">
                            <button class="nav-link '.$active_class.'" id="'.$tab['id'].'-tab" data-bs-toggle="tab" data-bs-target="#'.$tab['id'].'" type="button" role="tab" aria-selected="'.($tab_index === 0 ? 'true' : 'false').'" data-no-lock>
                                <i class="bi '.$tab['icon'].' me-1"></i> '.$tab['title'].'
                            </button>
                        </li>';
                        $tab_index++;
                    }
                ?>
            </ul>

            <!-- Tab Contents -->
            <div class="tab-content" id="pricingTabContent">
                <?php
                    $tab_index = 0;
                    foreach($tabs as $tab) {
                        if(empty($tab['html'])) continue;
                        $active_class = ($tab_index === 0) ? 'show active' : '';
                        ?>
                        <div class="tab-pane fade <?php echo $active_class; ?>" id="<?php echo $tab['id']; ?>" role="tabpanel" aria-labelledby="<?php echo $tab['id']; ?>-tab">
                            <div class="card pricing-table-card">
                                <?php if ($tab['id'] === 'direct-data' && function_exists('bc_render_dd_discount_strip')) echo bc_render_dd_discount_strip($connection_server, (int)$vid); ?>
                                <?php if ($tab['id'] === 'cable' && function_exists('bc_render_cable_discount_strip')) echo bc_render_cable_discount_strip($connection_server, (int)$vid); ?>
                                <?php if ($tab['id'] === 'exam' && function_exists('bc_render_exam_discount_strip')) echo bc_render_exam_discount_strip($connection_server, (int)$vid); ?>
                                <?php if ($tab['id'] === 'global-airtime' && function_exists('bc_render_intl_airtime_discount_strip')) echo bc_render_intl_airtime_discount_strip($connection_server, (int)$vid); ?>
                                <div class="table-responsive">
                                    <table class="table table-hover table-striped align-middle mb-0" id="<?php echo $tab['id']; ?>-table">
                                        <thead>
                                            <tr>
                                                <th>Service</th>
                                                <th>Brand</th>
                                                <th>Plan / Desc</th>
                                                <th>Detail</th>
                                                <th>Personal</th>
                                                <th>Business</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php echo $tab['html']; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                        <?php
                        $tab_index++;
                    }
                ?>
            </div>

        <?php endif; ?>

        <!-- Secure Pricing Information Footer -->
        <div class="text-center mt-5 text-muted small pb-4">
            <p><i class="bi bi-shield-lock me-1"></i> All prices are standard and automatically converted inside our database. Secure connections powered by SSL.</p>
        </div>

    </div>

    <!-- Pricing Filter and Search Script -->
    <script>
        function filterPricingTable() {
            const input = document.getElementById("pricingSearch");
            const filter = input.value.toUpperCase();
            
            // Get all visible tab panes
            const activeTab = document.querySelector(".tab-pane.active");
            if (!activeTab) return;

            const table = activeTab.querySelector("table");
            if (!table) return;

            const tr = table.getElementsByTagName("tr");

            // Loop through all table rows in the active tab (skip header row 0)
            for (let i = 1; i < tr.length; i++) {
                let showRow = false;
                const tds = tr[i].getElementsByTagName("td");
                
                // Search across all text fields in the row
                for (let j = 0; j < tds.length; j++) {
                    const td = tds[j];
                    if (td) {
                        const txtValue = td.textContent || td.innerText;
                        if (txtValue.toUpperCase().indexOf(filter) > -1) {
                            showRow = true;
                            break;
                        }
                    }
                }
                
                tr[i].style.display = showRow ? "" : "none";
            }
        }

        // Reset search filter on tab change
        document.addEventListener('shown.bs.tab', function (e) {
            document.getElementById("pricingSearch").value = "";
            const activeTab = document.querySelector(".tab-pane.active");
            if(activeTab) {
                const table = activeTab.querySelector("table");
                if(table) {
                    const tr = table.getElementsByTagName("tr");
                    for (let i = 1; i < tr.length; i++) {
                        tr[i].style.display = "";
                    }
                }
            }
        });
    </script>

    <?php bc_app_foot(); ?>
</body>
</html>