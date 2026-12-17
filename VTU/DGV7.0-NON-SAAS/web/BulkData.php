<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include("../func/bc-config.php");
if (function_exists('isServiceEnabled') && (!isServiceEnabled('bulk_data') || !isServiceEnabled('data'))) {
    header("Location: Dashboard.php");
    exit();
}

if (isset($_POST["buy-data"])) {
    //Ilterate Bulk Phone
    $raw_bulk_phone_no = preg_replace('/[\r\n;]+/', ',', trim(strip_tags($_POST["bulk-phone-number"] ?? "")));
    $bulk_phone_no = array_filter(explode(",", $raw_bulk_phone_no));
    $bulk_phone_no = array_unique($bulk_phone_no);

    $all_isps = $_POST["isp"];
    $type = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["type"] ?? ""))));
    $allowed_data_types = array("sme-data", "cg-data", "dd-data", "shared-data");
    if (!in_array($type, $allowed_data_types, true) || !isServiceEnabled($type, $get_logged_user_details["vendor_id"])) {
        $_SESSION["product_purchase_response"] = "This data type is currently unavailable.";
        $_SESSION["product_purchase_status"] = "failed";
        header("Location: " . $_SERVER["REQUEST_URI"]);
        exit;
    }
    $quantity = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["quantity"] ?? "")));
    $multi_carrier = count(array_filter(explode(",", trim($all_isps)))) > 1;

    $queue_items = array();
    $limit_hit_numbers = array();
    $seen_clean = array();
    foreach ($bulk_phone_no as $each_phone_number) {
        $clean_phone = sanitize_phone_number(trim(strip_tags($each_phone_number)));
        if ($clean_phone === '' || isset($seen_clean[$clean_phone])) continue;
        $seen_clean[$clean_phone] = true;
        if (function_exists('productIDPurchaseChecker') && productIDPurchaseChecker($clean_phone, "data", "WEB") !== "success") {
            $limit_hit_numbers[] = $clean_phone;
            continue;
        }
        $queue_items[] = array(
            "phone"    => $clean_phone,
            "isp"      => $multi_carrier ? identifyISP($clean_phone) : $all_isps,
            "type"     => $type,
            "quantity" => $quantity,
        );
    }

    if (!empty($limit_hit_numbers)) {
        $_SESSION["product_purchase_response"] = "ABUSE LIMIT: Daily purchase limit reached for: " . implode(", ", $limit_hit_numbers) . ". Transaction not processed.";
        $_SESSION["product_purchase_status"] = "failed";
    } elseif (!empty($queue_items)) {
        $enqueue_result = bc_enqueue_bulk_batch($connection_server, $get_logged_user_details["vendor_id"], $get_logged_user_details["username"], $get_logged_user_details["id"], strtolower($type), "WEB", $queue_items);
        $_SESSION["product_purchase_response"] = "Your bulk data order (Batch #" . $enqueue_result["batch_number"] . ", " . $enqueue_result["total"] . " numbers) has been queued and is processing in the background. Check the Batch Details page for live progress — you don't need to keep this page open.";
        $_SESSION["product_purchase_status"] = "success";
    } else {
        $_SESSION["product_purchase_response"] = "No valid phone numbers submitted.";
        $_SESSION["product_purchase_status"] = "failed";
    }

    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

?>
<?php
// Plate app shell: one shared chrome for the signed-in console.
include_once(__DIR__ . "/../func/bc-plate-app.php");
include_once(__DIR__ . "/../func/bc-vtu-shell.php");
if (is_file(__DIR__ . "/../func/bc-promo-ads.php")) {
    include_once(__DIR__ . "/../func/bc-promo-ads.php");
}
bc_app_head("Bulk Shared Data, SME Data, Direct Data, Corporate Data | " . ($get_all_site_details["site_title"]));
?>

<style data-pkx="page-redesign">
/* BulkData — fintech redesign (2026-11): shell bill card, carrier tiles, steps.
   Automation (network auto-detection, plan filtering, proceed gating) is
   jsfile/bc-custom-all.js, loaded by the shell; all ids/handlers are kept. */
.pk-app__wrap .pk-bill{border-radius:22px!important}
</style>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "BULK DATA", "crumb" => "Home / Bulk Data")); ?><!-- End Page Title -->

    <section class="section dashboard">
      <?php include("../func/service-header.php"); ?>
      <?php
      $vtu_recent_phones = bc_vtu_recent_targets($connection_server, $get_logged_user_details, ['sme-data', 'cg-data', 'dd-data', 'shared-data'], true, 5);
      bc_vtu_shell_open('bulk_data');
      ?>

      <div class="card pk-bill vtu-card shadow-sm border-0 overflow-hidden">
            <?php bc_vtu_render_mode_switch('data', 'bulk'); ?>
            <div class="pk-bill__head">
                <span class="pk-bill__ic"><i class="bi bi-collection"></i></span>
                <div><h5>Buy Bulk Data</h5><p>One plan for many numbers — each network is matched automatically.</p></div>
                <div class="pk-bill__steps"><span class="on">1 · Numbers</span><span class="">2 · Plan</span><span class="">3 · Confirm</span></div>
            </div>

        <form method="post" action="" class="p-4" autocomplete="off">
            <div class="carrier-grid d-flex justify-content-center gap-3 mb-4">
                <img alt="MTN" id="mtn-lg" product-status="enabled" src="/asset/mtn.png" onclick="tickBulkDataCarrier('mtn');" class="rounded-4 border p-2"/>
                <img alt="Airtel" id="airtel-lg" product-status="enabled" src="/asset/airtel.png" onclick="tickBulkDataCarrier('airtel');" class="rounded-4 border p-2"/>
                <img alt="Glo" id="glo-lg" product-status="enabled" src="/asset/glo.png" onclick="tickBulkDataCarrier('glo');" class="rounded-4 border p-2"/>
                <img alt="9mobile" id="9mobile-lg" product-status="enabled" src="/asset/9mobile.png" onclick="tickBulkDataCarrier('9mobile');" class="rounded-4 border p-2"/>
            </div>

            <input id="isprovider" name="isp" type="text" placeholder="Isp" hidden readonly required />

            <div class="mb-3">
                <label class="form-label small fw-bold text-uppercase text-muted" for="phone-number">Recipient Phone Numbers</label>
                <?php bc_vtu_render_target_chips($vtu_recent_phones, 'phone-number', true); ?>
                <textarea id="phone-number" name="" onkeyup="tickBulkDataCarrier();" placeholder="Enter numbers separated by commas or new lines" class="form-control" style="min-height: 120px; border-radius: 12px;"></textarea>
                <textarea id="filtered-phone-number" name="bulk-phone-number" hidden readonly required></textarea>
                <div class="text-end mt-1">
                    <span id="phone-numbers-span" class="badge bg-primary rounded-pill">Numbers: 0</span>
                </div>
            </div>

            <div class="row g-2 mb-3">
                <div class="col-md-6">
                    <label class="form-label small fw-bold text-uppercase text-muted" for="internet-data-type">Data Type</label>
                    <select id="internet-data-type" name="type" onchange="tickBulkDataCarrier(); resetDataQuantity();" class="form-select form-control-lg" required>
                        <option value="" default hidden selected>Select Type</option>
                        <?php
                        $data_type_labels = [
                            'shared-data' => 'Shared Data',
                            'sme-data' => 'SME Data',
                            'cg-data' => 'Corporate Gifting',
                            'dd-data' => 'Direct Data',
                        ];
                        foreach ($data_type_labels as $data_type_key => $data_type_label):
                            if (!isServiceEnabled($data_type_key, $get_logged_user_details['vendor_id'])) continue;
                        ?>
                        <option value="<?php echo htmlspecialchars($data_type_key, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($data_type_label, ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1">
                        <label class="form-label small fw-bold text-uppercase text-muted mb-0" for="product-amount">Plan/Quantity</label>
                        <?php bc_vtu_render_wallet_inline($get_logged_user_details); ?>
                    </div>
                    <select id="product-amount" name="quantity" onchange="tickBulkDataCarrier();" class="form-select form-control-lg" required>
                        <option product-category="" value="" default hidden selected>Choose Plan</option>
                        <?php
                        $account_level_table_name_arrays = array(1 => "sas_smart_parameter_values", 2 => "sas_smart_parameter_values", 3 => "sas_api_parameter_values");
                        $acc_level_table_name = $account_level_table_name_arrays[$get_logged_user_details["account_level"]] ?? "sas_smart_parameter_values";
                        $vid = $get_logged_user_details["vendor_id"];

                        $plans_sql = "SELECT v.*, p.product_name, a.api_type
                            FROM $acc_level_table_name v
                            JOIN sas_products p ON v.product_id = p.id AND v.vendor_id = p.vendor_id
                            JOIN sas_apis a ON v.api_id = a.id AND v.vendor_id = a.vendor_id
                            WHERE v.vendor_id = '$vid' AND v.status = 1 AND p.status = 1 AND a.status = 1
                            AND a.api_type IN ('shared-data', 'sme-data', 'cg-data', 'dd-data')";

                        $plans_query = mysqli_query($connection_server, $plans_sql);
                        if ($plans_query) {
                            while($row = mysqli_fetch_assoc($plans_query)){
                                if (!isServiceEnabled($row['api_type'], $vid)) continue;
                                if($row["val_2"] > 0){
                                    $pname = $row['product_name'];
                                    $dtype = $row['api_type'];
                                    $cat = $pname . "-" . $dtype;
                                    $base_price = (float)$row["val_2"];
                                    $promo_res = function_exists('bc_promo_resolve_data_plan_price')
                                        ? bc_promo_resolve_data_plan_price($connection_server, (int)$vid, (string)$dtype, (string)$pname, (string)$row["val_1"], $base_price, (int)($get_logged_user_details["account_level"] ?? 1), (int)($row["api_id"] ?? 0))
                                        : ['is_promo' => false, 'effective_price' => $base_price, 'original_price' => $base_price];
                                    $eff_price = (float)$promo_res['effective_price'];
                                    $promo_savings = max(0.0, $base_price - $eff_price);
                                    $promo_suffix = !empty($promo_res['is_promo'])
                                        ? (' [PROMO · Was ₦' . number_format($base_price, 2) . ($promo_savings > 0 ? (' · Save ₦' . number_format($promo_savings, 2)) : '') . ']')
                                        : '';
                                    $label = strtoupper($pname) . " " . strtoupper(str_replace("-", " ", $dtype)) . " " . str_replace("_", " ", $row["val_1"]) . " @ ₦" . number_format($eff_price, 2) . $promo_suffix . " (" . $row["val_3"] . " days)";
                                    $extra_attrs = !empty($promo_res['is_promo']) ? ' data-promo="1" data-original-price="' . htmlspecialchars((string)$base_price, ENT_QUOTES, 'UTF-8') . '"' : '';
                                    echo '<option product-category="'.$cat.'" data-price="'.htmlspecialchars((string)$eff_price, ENT_QUOTES, 'UTF-8').'"'.$extra_attrs.' value="'.$row["val_1"].'" hidden>'.$label.'</option>';
                                }
                            }
                        } else {
                            error_log('[DGV-DB-ERROR] BulkData plans_query failed: ' . mysqli_error($connection_server));
                        }
                        ?>
                    </select>
                </div>
            </div>
            <div id="vtuPricePreview" class="vtu-price-preview mb-3"></div>

            <?php bc_vtu_render_bypass_control('tickBulkDataCarrier();', true); ?>

            <button id="proceedBtn" name="buy-data" type="submit" class="btn btn-secondary btn-lg w-100 shadow-sm py-3 fw-bold rounded-pill" style="pointer-events: none;" disabled>
                PROCESS BULK DATA
            </button>

            <div class="text-center mt-3">
                <span id="product-status-span" class="small fw-bold text-danger"></span>
            </div>
        </form>
      </div>

      <?php bc_vtu_shell_close('data', true); ?>
    </section>

    <?php include("../func/short-trans.php"); ?>
    
	<?php bc_app_foot(); ?>
