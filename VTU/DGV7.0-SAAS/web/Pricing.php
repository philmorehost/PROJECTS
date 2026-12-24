<?php
require_once __DIR__ . '/../func/bc-secure-session.php';

if (session_status() === PHP_SESSION_NONE) {
    bc_secure_session_start();
}
require_once("../func/bc-config.php");
include_once(__DIR__ . "/../func/bc-intl-airtime.php");
if (is_file(__DIR__ . "/../func/bc-promo-ads.php")) {
    include_once(__DIR__ . "/../func/bc-promo-ads.php");
}

// Resolve Vendor ID for public or logged in access
$vendor_id = resolveVendorID();

// If not logged in, we still need site details which are already loaded in bc-config.php
// $get_all_site_details is available

$is_logged_in = isset($_SESSION["user_session"]) && isset($get_logged_user_details);
?>
<?php
// Plate app shell: one shared chrome for the signed-in console.
include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("Service Pricing | " . ($get_all_site_details["site_title"] ?? 'Platform'));
?>
<style data-pkx="page-redesign">
/* Pricing — modern fintech redesign layer (2026-11) */
.pk-app__wrap .card{border-radius:20px!important}
.pk-app__wrap .table td,.pk-app__wrap .table th{vertical-align:middle}
.pk-app__wrap .badge{padding:.4rem .7rem}
.pk-app__wrap .text-primary{color:var(--brand)!important}
.pk-app__wrap .d-inline-flex.align-items-center.gap-1{font-weight:700}
#pricingAccordion .accordion-collapse{display:none}
#pricingAccordion .accordion-collapse.show{display:block}
</style>

<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "Service Pricing & Discounts", "crumb" => "Home / Pricing")); ?>

        <div class="alert alert-info border-0 rounded-4 shadow-sm mb-4 d-flex align-items-center">
            <i class="bi bi-info-circle-fill fs-4 me-3"></i>
            <div>
                <small class="fw-bold d-block">Pricing Transparency</small>
                <span class="small">Our prices are tiered by account type. Personal accounts get standard discounts, while Business accounts enjoy higher profit margins and Developer API access.</span>
            </div>
        </div>

        <div class="accordion shadow-none" id="pricingAccordion">

            <!-- AIRTIME SECTION -->
            <div class="accordion-item shadow-sm">
                <h2 class="accordion-header">
                    <button class="accordion-button" type="button" data-pricing-target="#airtimeCollapse" onclick="return window.pkPricingToggle ? window.pkPricingToggle(this) : false;" aria-expanded="true" aria-controls="airtimeCollapse" data-no-lock>
                        <i class="bi bi-telephone-fill me-3 text-success"></i> Airtime Top-up Discounts
                    </button>
                </h2>
                <div id="airtimeCollapse" class="accordion-collapse collapse show" data-bs-parent="#pricingAccordion">
                    <div class="accordion-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Network</th><th>Personal (%)</th><th>Business (%)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    // Two-tier pricing: Personal uses sas_smart_parameter_values, Business uses sas_api_parameter_values.
                                    $has_data = false;
                                    $product_names = array("mtn", "airtel", "9mobile", "glo");
                                    foreach($product_names as $pname) {
                                        $status_q = mysqli_query($connection_server, "SELECT api_id FROM sas_airtime_status WHERE vendor_id='$vendor_id' AND product_name='$pname' AND status=1 LIMIT 1");
                                        if($status_q && $status = mysqli_fetch_assoc($status_q)) {
                                            $api_id = $status['api_id'];
                                            $prod_q = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vendor_id' AND product_name='$pname' AND status=1 LIMIT 1");
                                            if($prod_q && $prod = mysqli_fetch_assoc($prod_q)) {
                                                $pid = $prod['id'];
                                                $__bc_q = mysqli_query($connection_server, "SELECT val_1 FROM sas_smart_parameter_values WHERE vendor_id='$vendor_id' AND api_id='$api_id' AND product_id='$pid' AND status=1 LIMIT 1"); $d1 = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_assoc($__bc_q) : null;
                                                $__bc_q = mysqli_query($connection_server, "SELECT val_1 FROM sas_api_parameter_values WHERE vendor_id='$vendor_id' AND api_id='$api_id' AND product_id='$pid' AND status=1 LIMIT 1"); $d3 = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_assoc($__bc_q) : null;

                                                if($d1) {
                                                    $has_data = true;
                                                    echo '<tr>
                                                        <td><span class="badge network-badge bg-dark">'.strtoupper($pname).'</span></td>
                                                        <td class="fw-bold text-primary">'.toDecimal($d1["val_1"], 2).'%</td>
                                                        <td class="fw-bold text-indigo">'.toDecimal(($d3 ?: $d1)["val_1"], 2).'%</td>
                                                    </tr>';
                                                }
                                            }
                                        }
                                    }
                                    if(!$has_data) echo '<tr><td colspan="3" class="empty-state"><i class="bi bi-exclamation-circle"></i><br>Airtime pricing not yet configured. Please contact admin.</td></tr>';
                                    ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- DATA PLANS SECTION -->
            <div class="accordion-item shadow-sm">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-pricing-target="#dataCollapse" onclick="return window.pkPricingToggle ? window.pkPricingToggle(this) : false;" aria-expanded="false" aria-controls="dataCollapse" data-no-lock>
                        <i class="bi bi-wifi me-3 text-primary"></i> Mobile Data Bundle Prices
                    </button>
                </h2>
                <div id="dataCollapse" class="accordion-collapse collapse" data-bs-parent="#pricingAccordion">
                    <div class="accordion-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Network</th><th>Plan</th><th>Type</th><th>Personal</th><th>Business</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $has_data = false;
                                    $product_names = array("mtn", "airtel", "9mobile", "glo");
                                    foreach($product_names as $pname) {
                                        $enabled_types = [];
                                        $types = ['shared' => 'shared-data', 'sme' => 'sme-data', 'cg' => 'cg-data'];
                                        foreach($types as $t => $api_type_slug) {
                                            $__bc_q = mysqli_query($connection_server, "SELECT api_id FROM sas_{$t}_data_status WHERE vendor_id='$vendor_id' AND product_name='$pname' AND status=1 LIMIT 1");
                                            $res = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_assoc($__bc_q) : null;
                                            if($res) $enabled_types[] = $api_type_slug;
                                        }
                                        if(empty($enabled_types)) continue;

                                        $type_list = "'" . implode("','", $enabled_types) . "'";
                                        $__bc_q = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vendor_id' AND product_name='$pname' AND status=1 LIMIT 1"); $prod_res = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_assoc($__bc_q) : null;
                                        if(!$prod_res) continue;
                                        $pid = $prod_res['id'];

                                        $q = mysqli_query($connection_server, "SELECT s.api_id, s.val_1, s.val_2 as p1, s.val_4, i.val_2 as p3, api.api_type
                                            FROM sas_smart_parameter_values s
                                            LEFT JOIN sas_api_parameter_values i ON s.vendor_id=i.vendor_id AND s.product_id=i.product_id AND s.val_1=i.val_1 AND s.api_id=i.api_id
                                            JOIN sas_apis api ON s.api_id=api.id AND s.vendor_id=api.vendor_id
                                            WHERE s.vendor_id='$vendor_id' AND s.product_id='$pid' AND api.api_type IN ($type_list) AND api.status=1 AND s.status=1
                                            ORDER BY api.api_type, CAST(s.val_2 AS UNSIGNED) ASC");

                                        while($q && ($row = mysqli_fetch_assoc($q))) {
                                            $has_data = true;
                                            $name = !empty($row['val_4']) ? $row['val_4'] : $row['val_1'];
                                            $p1_base = (float)$row['p1'];
                                            $p3_base = (float)(($row['p3'] !== null && $row['p3'] !== '') ? $row['p3'] : $row['p1']);
                                            $p1_res = function_exists('bc_promo_resolve_data_plan_price') ? bc_promo_resolve_data_plan_price($connection_server, (int)$vendor_id, (string)$row['api_type'], (string)$pname, (string)$row['val_1'], $p1_base, 1, (int)$row['api_id']) : ['is_promo' => false, 'effective_price' => $p1_base];
                                            $p3_res = function_exists('bc_promo_resolve_data_plan_price') ? bc_promo_resolve_data_plan_price($connection_server, (int)$vendor_id, (string)$row['api_type'], (string)$pname, (string)$row['val_1'], $p3_base, 3, (int)$row['api_id']) : ['is_promo' => false, 'effective_price' => $p3_base];
                                            $p1_sav = max(0.0, $p1_base - (float)$p1_res['effective_price']);
                                            $p3_sav = max(0.0, $p3_base - (float)$p3_res['effective_price']);
                                            $p1_html = !empty($p1_res['is_promo'])
                                                ? ('₦'.number_format((float)$p1_res['effective_price'], 2).' <span class="badge bg-success ms-1">PROMO</span> <del class="text-muted small fw-normal">₦'.number_format($p1_base, 2).'</del>'.($p1_sav > 0 ? '<div class="small text-success fw-normal">Save ₦'.number_format($p1_sav, 2).' (-'.(int)($p1_res['discount_percent'] ?? 0).'%)</div>' : ''))
                                                : ('₦'.number_format($p1_base));
                                            $p3_html = !empty($p3_res['is_promo'])
                                                ? ('₦'.number_format((float)$p3_res['effective_price'], 2).' <span class="badge bg-success ms-1">PROMO</span> <del class="text-muted small fw-normal">₦'.number_format($p3_base, 2).'</del>'.($p3_sav > 0 ? '<div class="small text-success fw-normal">Save ₦'.number_format($p3_sav, 2).' (-'.(int)($p3_res['discount_percent'] ?? 0).'%)</div>' : ''))
                                                : ('₦'.number_format($p3_base));
                                            echo '<tr>
                                                <td><small class="fw-bold">'.strtoupper($pname).'</small></td>
                                                <td>'.$name.'</td>
                                                <td><span class="badge bg-light text-dark border">'.strtoupper(str_replace('-data','',$row['api_type'])).'</span></td>
                                                <td class="fw-bold">'.$p1_html.'</td>
                                                <td class="fw-bold">'.$p3_html.'</td>
                                            </tr>';
                                        }
                                    }
                                    if(!$has_data) echo '<tr><td colspan="5" class="empty-state"><i class="bi bi-exclamation-circle"></i><br>Data pricing not yet configured. Please contact admin.</td></tr>';
                                    ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- DIRECT DATA PLANS SECTION -->
            <div class="accordion-item shadow-sm">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-pricing-target="#directDataCollapse" onclick="return window.pkPricingToggle ? window.pkPricingToggle(this) : false;" aria-expanded="false" aria-controls="directDataCollapse" data-no-lock>
                        <i class="bi bi-lightning-charge me-3 text-info"></i> Direct Data Bundle Prices
                    </button>
                </h2>
                <div id="directDataCollapse" class="accordion-collapse collapse" data-bs-parent="#pricingAccordion">
                    <div class="accordion-body p-0">
                        <?php if (function_exists('bc_render_dd_discount_strip')) echo bc_render_dd_discount_strip($connection_server, (int)$vendor_id); ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Network</th><th>Plan</th><th>Personal</th><th>Business</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $has_dd_data = false;
                                    $product_names = array("mtn", "airtel", "9mobile", "glo");
                                    foreach($product_names as $pname) {
                                        $__bc_q = mysqli_query($connection_server, "SELECT api_id FROM sas_dd_data_status WHERE vendor_id='$vendor_id' AND product_name='$pname' AND status=1 LIMIT 1"); $dd_res = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_assoc($__bc_q) : null;
                                        if(!$dd_res) continue;

                                        $__bc_q = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vendor_id' AND product_name='$pname' AND status=1 LIMIT 1"); $prod_res = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_assoc($__bc_q) : null;
                                        if(!$prod_res) continue;
                                        $pid = $prod_res['id'];

                                        $q = mysqli_query($connection_server, "SELECT s.api_id, s.val_1, s.val_2 as p1, s.val_4, i.val_2 as p3
                                            FROM sas_smart_parameter_values s
                                            LEFT JOIN sas_api_parameter_values i ON s.vendor_id=i.vendor_id AND s.product_id=i.product_id AND s.val_1=i.val_1 AND s.api_id=i.api_id
                                            JOIN sas_apis api ON s.api_id=api.id AND s.vendor_id=api.vendor_id
                                            WHERE s.vendor_id='$vendor_id' AND s.product_id='$pid' AND api.api_type='dd-data' AND api.status=1 AND s.status=1
                                            ORDER BY CAST(s.val_2 AS UNSIGNED) ASC");

                                        while($q && ($row = mysqli_fetch_assoc($q))) {
                                            $has_dd_data = true;
                                            $row_dd_api_id = (int)($row['api_id'] ?? 0);
                                            $name = !empty($row['val_4']) ? $row['val_4'] : $row['val_1'];
                                            $p1_base = (float)$row['p1'];
                                            $p3_base = (float)(($row['p3'] !== null && $row['p3'] !== '') ? $row['p3'] : $row['p1']);
                                            $p1_res = function_exists('bc_promo_resolve_data_plan_price') ? bc_promo_resolve_data_plan_price($connection_server, (int)$vendor_id, 'dd-data', (string)$pname, (string)$row['val_1'], $p1_base, 1, $row_dd_api_id) : ['is_promo' => false, 'effective_price' => $p1_base];
                                            $p3_res = function_exists('bc_promo_resolve_data_plan_price') ? bc_promo_resolve_data_plan_price($connection_server, (int)$vendor_id, 'dd-data', (string)$pname, (string)$row['val_1'], $p3_base, 3, $row_dd_api_id) : ['is_promo' => false, 'effective_price' => $p3_base];
                                            $p1_sav = max(0.0, $p1_base - (float)$p1_res['effective_price']);
                                            $p3_sav = max(0.0, $p3_base - (float)$p3_res['effective_price']);
                                            $p1_html = !empty($p1_res['is_promo'])
                                                ? ('₦'.number_format((float)$p1_res['effective_price'], 2).' <span class="badge bg-success ms-1">PROMO</span> <del class="text-muted small fw-normal">₦'.number_format($p1_base, 2).'</del>'.($p1_sav > 0 ? '<div class="small text-success fw-normal">Save ₦'.number_format($p1_sav, 2).' (-'.(int)($p1_res['discount_percent'] ?? 0).'%)</div>' : ''))
                                                : ('₦'.number_format($p1_base));
                                            $p3_html = !empty($p3_res['is_promo'])
                                                ? ('₦'.number_format((float)$p3_res['effective_price'], 2).' <span class="badge bg-success ms-1">PROMO</span> <del class="text-muted small fw-normal">₦'.number_format($p3_base, 2).'</del>'.($p3_sav > 0 ? '<div class="small text-success fw-normal">Save ₦'.number_format($p3_sav, 2).' (-'.(int)($p3_res['discount_percent'] ?? 0).'%)</div>' : ''))
                                                : ('₦'.number_format($p3_base));
                                            echo '<tr>
                                                <td><small class="fw-bold">'.strtoupper($pname).'</small></td>
                                                <td>'.htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8').'</td>
                                                <td class="fw-bold">'.$p1_html.'</td>
                                                <td class="fw-bold">'.$p3_html.'</td>
                                            </tr>';
                                        }
                                    }
                                    if(!$has_dd_data) echo '<tr><td colspan="4" class="empty-state"><i class="bi bi-exclamation-circle"></i><br>Direct data pricing not yet configured. Please contact admin.</td></tr>';
                                    ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- CABLE TV SECTION -->
            <div class="accordion-item shadow-sm">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-pricing-target="#cableCollapse" onclick="return window.pkPricingToggle ? window.pkPricingToggle(this) : false;" aria-expanded="false" aria-controls="cableCollapse" data-no-lock>
                        <i class="bi bi-tv me-3 text-danger"></i> Cable TV Subscriptions
                    </button>
                </h2>
                <div id="cableCollapse" class="accordion-collapse collapse" data-bs-parent="#pricingAccordion">
                    <div class="accordion-body p-0">
                        <?php if (function_exists('bc_render_cable_discount_strip')) echo bc_render_cable_discount_strip($connection_server, (int)$vendor_id); ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Provider</th><th>Package</th><th>Personal</th><th>Business</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $has_data = false;
                                    $providers = ["dstv", "gotv", "startimes"];
                                    foreach($providers as $pname) {
                                        $status_q = mysqli_query($connection_server, "SELECT api_id FROM sas_cable_status WHERE vendor_id='$vendor_id' AND product_name='$pname' AND status=1 LIMIT 1");
                                        if($status_q && $status = mysqli_fetch_assoc($status_q)) {
                                            $api_id = $status['api_id'];
                                            $prod_q = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vendor_id' AND product_name='$pname' AND status=1 LIMIT 1");
                                            if($prod_q && $prod = mysqli_fetch_assoc($prod_q)) {
                                                $pid = $prod['id'];
                                                $q = mysqli_query($connection_server, "SELECT s.val_1, s.val_2 as p1, s.val_4, i.val_2 as p3
                                                    FROM sas_smart_parameter_values s
                                                    JOIN sas_api_parameter_values i ON s.vendor_id=i.vendor_id AND s.product_id=i.product_id AND s.val_1=i.val_1 AND s.api_id=i.api_id
                                                    WHERE s.vendor_id='$vendor_id' AND s.product_id='$pid' AND s.api_id='$api_id' AND s.status=1");

                                                while($row = mysqli_fetch_assoc($q)) {
                                                    $has_data = true;
                                                    $name = !empty($row['val_4']) ? $row['val_4'] : $row['val_1'];
                                                    echo '<tr>
                                                        <td><small class="fw-bold">'.strtoupper($pname).'</small></td>
                                                        <td>'.$name.'</td>
                                                        <td class="fw-bold">₦'.number_format($row['p1']).'</td>
                                                        <td class="fw-bold">₦'.number_format($row['p3']).'</td>
                                                    </tr>';
                                                }
                                            }
                                        }
                                    }
                                    if(!$has_data) echo '<tr><td colspan="4" class="empty-state"><i class="bi bi-exclamation-circle"></i><br>Cable TV pricing not yet configured. Please contact admin.</td></tr>';
                                    ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- EXAM PIN SECTION -->
            <div class="accordion-item shadow-sm">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-pricing-target="#examCollapse" onclick="return window.pkPricingToggle ? window.pkPricingToggle(this) : false;" aria-expanded="false" aria-controls="examCollapse" data-no-lock>
                        <i class="bi bi-mortarboard-fill me-3 text-primary"></i> Exam PIN Prices &amp; Discounts
                    </button>
                </h2>
                <div id="examCollapse" class="accordion-collapse collapse" data-bs-parent="#pricingAccordion">
                    <div class="accordion-body p-0">
                        <?php if (function_exists('bc_render_exam_discount_strip')) echo bc_render_exam_discount_strip($connection_server, (int)$vendor_id); ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Exam Board</th><th>Package</th><th>Personal</th><th>Business</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $has_exam_data = false;
                                    $exam_boards = ["waec", "neco", "nabteb", "jamb", "nbais", "examinify"];
                                    foreach($exam_boards as $pname) {
                                        $status_q = mysqli_query($connection_server, "SELECT api_id FROM sas_exam_status WHERE vendor_id='$vendor_id' AND product_name='$pname' AND status=1 LIMIT 1");
                                        if($status_q && $status = mysqli_fetch_assoc($status_q)) {
                                            $api_id = $status['api_id'];
                                            $prod_q = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vendor_id' AND product_name='$pname' AND status=1 LIMIT 1");
                                            if($prod_q && $prod = mysqli_fetch_assoc($prod_q)) {
                                                $pid = $prod['id'];
                                                $q = mysqli_query($connection_server, "SELECT s.val_1, s.val_2 as p1, s.val_4, i.val_2 as p3
                                                    FROM sas_smart_parameter_values s
                                                    LEFT JOIN sas_api_parameter_values i ON s.vendor_id=i.vendor_id AND s.product_id=i.product_id AND s.val_1=i.val_1 AND s.api_id=i.api_id
                                                    WHERE s.vendor_id='$vendor_id' AND s.product_id='$pid' AND s.api_id='$api_id' AND s.status=1 AND s.val_2 > 0
                                                    ORDER BY CAST(s.val_2 AS UNSIGNED) ASC");

                                                while($q && ($row = mysqli_fetch_assoc($q))) {
                                                    $has_exam_data = true;
                                                    $name = !empty($row['val_4']) ? $row['val_4'] : ucwords(str_replace(["_", "-"], " ", $row['val_1']));
                                                    $p3 = ($row['p3'] !== null && $row['p3'] !== '') ? $row['p3'] : $row['p1'];
                                                    echo '<tr>
                                                        <td><small class="fw-bold">'.strtoupper($pname).'</small></td>
                                                        <td>'.htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8').'</td>
                                                        <td class="fw-bold">₦'.number_format((float)$row['p1']).'</td>
                                                        <td class="fw-bold">₦'.number_format((float)$p3).'</td>
                                                    </tr>';
                                                }
                                            }
                                        }
                                    }
                                    if(!$has_exam_data) echo '<tr><td colspan="4" class="empty-state"><i class="bi bi-exclamation-circle"></i><br>Exam PIN pricing not yet configured. Please contact admin.</td></tr>';
                                    ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- UTILITY SECTION -->
            <div class="accordion-item shadow-sm">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-pricing-target="#utilityCollapse" onclick="return window.pkPricingToggle ? window.pkPricingToggle(this) : false;" aria-expanded="false" aria-controls="utilityCollapse" data-no-lock>
                        <i class="bi bi-lightning-charge-fill me-3 text-warning"></i> Utility Bill Commissions
                    </button>
                </h2>
                <div id="utilityCollapse" class="accordion-collapse collapse" data-bs-parent="#pricingAccordion">
                    <div class="accordion-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Provider</th><th>Personal (%)</th><th>Business (%)</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $has_data = false;
                                    $providers = ["ekedc", "eedc", "ikedc", "jedc", "kedco", "ibedc", "phed", "aedc", "yedc", "bedc"];
                                    foreach($providers as $pname) {
                                        $status_q = mysqli_query($connection_server, "SELECT api_id FROM sas_electric_status WHERE vendor_id='$vendor_id' AND product_name='$pname' AND status=1 LIMIT 1");
                                        if($status_q && $status = mysqli_fetch_assoc($status_q)) {
                                            $api_id = $status['api_id'];
                                            $prod_q = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='$vendor_id' AND product_name='$pname' AND status=1 LIMIT 1");
                                            if($prod_q && $prod = mysqli_fetch_assoc($prod_q)) {
                                                $pid = $prod['id'];
                                                $__bc_q = mysqli_query($connection_server, "SELECT val_1 FROM sas_smart_parameter_values WHERE vendor_id='$vendor_id' AND api_id='$api_id' AND product_id='$pid' AND status=1 LIMIT 1"); $d1 = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_assoc($__bc_q) : null;
                                                $__bc_q = mysqli_query($connection_server, "SELECT val_1 FROM sas_api_parameter_values WHERE vendor_id='$vendor_id' AND api_id='$api_id' AND product_id='$pid' AND status=1 LIMIT 1"); $d3 = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_assoc($__bc_q) : null;

                                                if($d1) {
                                                    $has_data = true;
                                                    echo '<tr>
                                                        <td><small class="fw-bold">'.strtoupper($pname).'</small></td>
                                                        <td class="text-primary fw-bold">'.toDecimal($d1["val_1"], 2).'%</td>
                                                        <td class="text-indigo fw-bold">'.toDecimal(($d3 ?: $d1)["val_1"], 2).'%</td>
                                                    </tr>';
                                                }
                                            }
                                        }
                                    }
                                    if(!$has_data) echo '<tr><td colspan="3" class="empty-state"><i class="bi bi-exclamation-circle"></i><br>Utility pricing not yet configured. Please contact admin.</td></tr>';
                                    ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- GLOBAL AIRTIME SECTION -->
            <?php if (!function_exists('isServiceEnabled') || isServiceEnabled('intl_airtime')):
                $ga_active = bc_intl_airtime_active_provider($connection_server, (int)$vendor_id);
                $ga_cfg = bc_intl_airtime_get_provider_config($connection_server, (int)$vendor_id, $ga_active);
                $ga_providers = bc_intl_airtime_providers();
                $ga_meta = $ga_providers[$ga_active] ?? $ga_providers['vtpass'];
                $ga_sample_10k = bc_intl_airtime_calculate_quote($ga_cfg, 10000.0, null, 1);
                $ga_sample_5k = bc_intl_airtime_calculate_quote($ga_cfg, 5000.0, null, 1);
                $ga_sample_25k = bc_intl_airtime_calculate_quote($ga_cfg, 25000.0, null, 1);
            ?>
            <div class="accordion-item shadow-sm">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-pricing-target="#globalAirtimeCollapse" onclick="return window.pkPricingToggle ? window.pkPricingToggle(this) : false;" aria-expanded="false" aria-controls="globalAirtimeCollapse" data-no-lock>
                        <i class="bi bi-globe2 me-3 text-info"></i> Global Airtime (International Top-Up)
                    </button>
                </h2>
                <div id="globalAirtimeCollapse" class="accordion-collapse collapse" data-bs-parent="#pricingAccordion">
                    <div class="accordion-body p-0">
                        <?php echo bc_render_intl_airtime_discount_strip($connection_server, (int)$vendor_id); ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Corridor / Sample Value</th>
                                        <th>Coverage</th>
                                        <th>Personal</th>
                                        <th>Business</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        <td class="fw-bold">₦5,000 Equivalent Top-Up</td>
                                        <td><small class="text-muted"><?php echo htmlspecialchars($ga_meta['coverage'], ENT_QUOTES, 'UTF-8'); ?></small></td>
                                        <td class="text-primary fw-bold">₦<?php echo number_format((float)$ga_sample_5k['personal_ngn'], 2); ?> <small class="text-success d-block fw-normal"><?php echo htmlspecialchars(bc_intl_airtime_format_discount_label((float)$ga_sample_5k['personal_discount_pct'], 'Rate'), ENT_QUOTES, 'UTF-8'); ?></small></td>
                                        <td class="text-indigo fw-bold">₦<?php echo number_format((float)$ga_sample_5k['business_ngn'], 2); ?> <small class="text-success d-block fw-normal"><?php echo htmlspecialchars(bc_intl_airtime_format_discount_label((float)$ga_sample_5k['business_discount_pct'], 'Rate'), ENT_QUOTES, 'UTF-8'); ?></small></td>
                                    </tr>
                                    <tr>
                                        <td class="fw-bold">₦10,000 Equivalent Top-Up</td>
                                        <td><small class="text-muted">Africa, UK, US, Europe, Asia &amp; Middle East</small></td>
                                        <td class="text-primary fw-bold">₦<?php echo number_format((float)$ga_sample_10k['personal_ngn'], 2); ?></td>
                                        <td class="text-indigo fw-bold">₦<?php echo number_format((float)$ga_sample_10k['business_ngn'], 2); ?></td>
                                    </tr>
                                    <tr>
                                        <td class="fw-bold">₦25,000 Equivalent Top-Up</td>
                                        <td><small class="text-muted">Instant delivery · Zero hidden convenience fee</small></td>
                                        <td class="text-primary fw-bold">₦<?php echo number_format((float)$ga_sample_25k['personal_ngn'], 2); ?></td>
                                        <td class="text-indigo fw-bold">₦<?php echo number_format((float)$ga_sample_25k['business_ngn'], 2); ?></td>
                                    </tr>
                                    <tr>
                                        <td class="fw-bold">Developer &amp; Mobile API</td>
                                        <td><small class="text-muted">Automated country, operator, rate &amp; top-up endpoints</small></td>
                                        <td colspan="2"><code class="small">POST /web/api/global-airtime.php</code> <span class="badge bg-light text-dark border ms-1">Business Tier Discount</span></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

        </div> <!-- End Accordion -->

        <div class="card mt-5 bg-dark text-white border-0 shadow-lg overflow-hidden">
            <div class="card-body p-4 p-md-5 d-flex align-items-center justify-content-between flex-wrap gap-4 position-relative">
                <div class="position-absolute end-0 top-0 opacity-10" style="font-size: 10rem; transform: translate(20%, -20%); pointer-events: none;">
                    <i class="bi bi-graph-up-arrow"></i>
                </div>
                <div style="position: relative; z-index: 1;">
                    <h3 class="fw-bold mb-2">Ready to start earning?</h3>
                    <p class="opacity-75 mb-0">Join thousands of vendors already making profit through our platform.</p>
                </div>
                <div style="position: relative; z-index: 1;">
                    <?php if($is_logged_in): ?>
                        <a href="Dashboard.php" class="btn btn-primary btn-lg rounded-pill px-5 fw-bold shadow">Go to Dashboard</a>
                    <?php else: ?>
                        <?php if (!function_exists('bc_registration_enabled') || bc_registration_enabled((int)($select_vendor_table["id"] ?? 0))): ?><a href="Register.php" class="btn btn-primary btn-lg rounded-pill px-5 fw-bold shadow">Create Free Account</a><?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <script>
        (function () {
            window.pkPricingToggle = function (btn) {
                if (!btn) return false;
                var sel = btn.getAttribute('data-pricing-target');
                var pane = sel ? document.querySelector(sel) : null;
                var acc = document.getElementById('pricingAccordion');
                if (!pane) return false;
                var willShow = !pane.classList.contains('show');
                if (acc && willShow) {
                    acc.querySelectorAll('.accordion-collapse').forEach(function (p) {
                        if (p !== pane) {
                            p.classList.remove('show');
                            p.style.display = 'none';
                        }
                    });
                    acc.querySelectorAll('[data-pricing-target]').forEach(function (b) {
                        if (b !== btn) {
                            b.classList.add('collapsed');
                            b.setAttribute('aria-expanded', 'false');
                        }
                    });
                }
                pane.classList.toggle('show', willShow);
                pane.style.display = willShow ? 'block' : 'none';
                btn.classList.toggle('collapsed', !willShow);
                btn.setAttribute('aria-expanded', willShow ? 'true' : 'false');
                return false;
            };
        })();
        </script>
	<?php bc_app_foot(); ?>
