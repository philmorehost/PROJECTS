<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-config.php");
    //alterTransaction("6176424889","status","2");
    if(isset($_POST["buy-data"])){
        $purchase_method = "web";
		include_once("func/data.php");
        $json_response_decode = json_decode($json_response_encode,true);
        $response_message = $json_response_decode["desc"];
        if (isset($json_response_decode["bonus_message"])) {
            $response_message .= "<br>" . $json_response_decode["bonus_message"];
        }
        $_SESSION["product_purchase_response"] = $response_message;
        $_SESSION["product_purchase_status"] = $json_response_decode["status"] ?? null;
        if (isset($json_response_decode["ref"])) {
            $_SESSION["last_transaction_ref"] = $json_response_decode["ref"];
        }
        header("Location: ".$_SERVER["REQUEST_URI"]);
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
bc_app_head("Shared Data, SME Data, Direct Data, Corporate Data | " . ($get_all_site_details["site_title"]));
?>
<style data-pkx="page-redesign">
/* Data — fintech redesign (2026-11): shell bill card, carrier tiles, steps.
   Automation (network auto-detection, plan filtering, proceed gating) is
   jsfile/bc-custom-all.js, loaded by the shell; all ids/handlers are kept. */
.pk-app__wrap .pk-bill{border-radius:22px!important}
</style>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "BUY DATA", "crumb" => "Home / Buy Data")); ?><!-- End Page Title -->

    <section class="section dashboard">
      <?php include("../func/service-header.php"); ?>
      <?php
      $vtu_recent_phones = bc_vtu_recent_targets($connection_server, $get_logged_user_details, ['sme-data', 'cg-data', 'dd-data', 'shared-data'], true, 5);
      $repeat_phone_prefill = preg_replace('/[^0-9]/', '', (string)($_GET['repeat_phone'] ?? ''));
      bc_vtu_shell_open('data');
      ?>

      <div class="card pk-bill vtu-card shadow-sm border-0 overflow-hidden">
            <?php bc_vtu_render_mode_switch('data', 'single'); ?>
            <div class="pk-bill__head">
                <span class="pk-bill__ic"><i class="bi bi-diagram-3"></i></span>
                <div><h5>Buy Data Bundle</h5><p>The network is detected automatically from the phone number.</p></div>
                <div class="pk-bill__steps"><span class="on">1 · Network</span><span class="">2 · Plan</span><span class="">3 · Confirm</span></div>
            </div>

          <form method="post" action="" class="p-4" autocomplete="off">
            <div class="carrier-grid d-flex justify-content-center gap-3 mb-4">
                <img alt="Airtel" id="airtel-lg" product-status="enabled" src="/asset/airtel.png" onclick="tickDataCarrier('airtel');" class="rounded-4 border p-2"/>
                <img alt="MTN" id="mtn-lg" product-status="enabled" src="/asset/mtn.png" onclick="tickDataCarrier('mtn');" class="rounded-4 border p-2"/>
                <img alt="Glo" id="glo-lg" product-status="enabled" src="/asset/glo.png" onclick="tickDataCarrier('glo');" class="rounded-4 border p-2"/>
                <img alt="9mobile" id="9mobile-lg" product-status="enabled" src="/asset/9mobile.png" onclick="tickDataCarrier('9mobile');" class="rounded-4 border p-2"/>
            </div>

            <input id="isprovider" name="isp" type="text" placeholder="Isp" hidden readonly required/>
            <input id="selected-api-id" name="api-id" type="hidden" value=""/>

            <div class="mb-3">
                <label class="form-label small fw-bold text-uppercase" for="phone-number">Phone Number</label>
                <?php bc_vtu_render_target_chips($vtu_recent_phones, 'phone-number', false); ?>
                <div class="vtu-input-wrap">
                    <input style="text-align: center;" id="phone-number" name="phone-number" onkeyup="tickDataCarrier(); resetDataQuantity();" type="text" value="<?php echo htmlspecialchars($repeat_phone_prefill, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $repeat_phone_prefill !== '' ? 'data-vtu-preval="1"' : ''; ?> placeholder="e.g 08124232128" pattern="[0-9]{11}" title="Charater must be an 11 digit" maxlength="24" class="form-control form-control-lg fw-semibold" inputmode="numeric" autocomplete="one-time-code" data-lpignore="true" data-1p-ignore="true" data-form-type="other" data-vtu-antiautofill="1" readonly required/>
                    <div class="vtu-field-actions">
                        <button type="button" class="vtu-icon-btn" data-vtu-kp-open="phone-number" title="Open Digitize Keypad" aria-label="Open numeric keypad for Phone Number">
                            <i class="bi bi-grid-3x3-gap-fill"></i>
                        </button>
                    </div>
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label small fw-bold text-uppercase" for="internet-data-type">Data Type</label>
                <select style="text-align: center;" id="internet-data-type" name="type" onchange="tickDataCarrier(); resetDataQuantity();" class="form-select form-control-lg" required>
                    <option value="" default hidden selected>Select Type</option>
                    <?php
                    $data_type_labels = [
                        'shared-data' => 'Shared Data',
                        'sme-data' => 'SME Data',
                        'cg-data' => 'Corporate Gifting Data',
                        'dd-data' => 'Direct Data',
                    ];
                    foreach ($data_type_labels as $data_type_key => $data_type_label):
                        if (!isServiceEnabled($data_type_key, $get_logged_user_details['vendor_id'])) continue;
                    ?>
                    <option value="<?php echo htmlspecialchars($data_type_key, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($data_type_label, ENT_QUOTES, 'UTF-8'); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="mb-3">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1">
                    <label class="form-label small fw-bold text-uppercase mb-0" for="product-amount">Plan</label>
                    <?php bc_vtu_render_wallet_inline($get_logged_user_details); ?>
                </div>
                <select style="text-align: center;" id="product-amount" name="quantity" onchange="tickDataCarrier(); syncSelectedDataApiId();" class="form-select form-control-lg" required>
                    <option product-category="" value="" default hidden selected>Select Plan</option>
                <?php
                    $account_level_table_name_arrays = array(1 => "sas_smart_parameter_values", 2 => "sas_smart_parameter_values", 3 => "sas_api_parameter_values");
                    $acc_level_table_name = $account_level_table_name_arrays[$get_logged_user_details["account_level"]] ?? "sas_smart_parameter_values";
                    $vid = $get_logged_user_details["vendor_id"];

                    $data_type_status_tables = array(
                        "shared-data" => "sas_shared_data_status",
                        "sme-data"    => "sas_sme_data_status",
                        "cg-data"     => "sas_cg_data_status",
                        "dd-data"     => "sas_dd_data_status",
                    );
                    $plans_sql_parts = array();
                    foreach ($data_type_status_tables as $dtype => $status_table) {
                        if (!isServiceEnabled($dtype, $vid)) continue;
                        $plans_sql_parts[] = "SELECT v.*, p.product_name, a.api_type, (st.api_id = v.api_id) AS is_primary_gw
                            FROM $acc_level_table_name v
                            JOIN sas_products p ON v.product_id = p.id AND v.vendor_id = p.vendor_id
                            JOIN sas_apis a ON v.api_id = a.id AND v.vendor_id = a.vendor_id
                            JOIN $status_table st ON st.vendor_id = v.vendor_id AND st.product_name = p.product_name AND st.status = 1
                            WHERE v.vendor_id = '$vid' AND v.status = 1 AND p.status = 1 AND a.status = 1 AND a.api_type = '$dtype'";
                    }
                    $plans_sql = !empty($plans_sql_parts) ? (implode(" UNION ALL ", $plans_sql_parts) . " ORDER BY is_primary_gw DESC, CAST(val_2 AS DECIMAL(12,2)) ASC, api_id ASC") : "";

                    $plans_query = !empty($plans_sql) ? mysqli_query($connection_server, $plans_sql) : false;
                    if ($plans_query) {
                        while($row = mysqli_fetch_assoc($plans_query)){
                            if($row["val_2"] > 0){
                                $pname = $row['product_name'];
                                $dtype = $row['api_type'];
                                $cat = $pname . "-" . $dtype;
                                $descriptive_name = !empty($row["val_4"]) ? $row["val_4"] : str_replace("_", " ", $row["val_1"]);
                                $base_price = (float)$row["val_2"];
                                $promo_res = function_exists('bc_promo_resolve_data_plan_price')
                                    ? bc_promo_resolve_data_plan_price($connection_server, (int)$vid, (string)$dtype, (string)$pname, (string)$row["val_1"], $base_price, (int)($get_logged_user_details["account_level"] ?? 1), (int)($row["api_id"] ?? 0))
                                    : ['is_promo' => false, 'effective_price' => $base_price, 'original_price' => $base_price];
                                $eff_price = (float)$promo_res['effective_price'];
                                $promo_savings = max(0.0, $base_price - $eff_price);
                                $promo_suffix = !empty($promo_res['is_promo'])
                                    ? (' [PROMO · Was ₦' . number_format($base_price, 2) . ($promo_savings > 0 ? (' · Save ₦' . number_format($promo_savings, 2)) : '') . ']')
                                    : '';
                                $label = strtoupper($pname) . " " . strtoupper(str_replace("-", " ", $dtype)) . " " . $descriptive_name . " @ ₦" . number_format($eff_price, 2) . $promo_suffix . " (" . $row["val_3"] . " days)";
                                $extra_attrs = !empty($promo_res['is_promo']) ? ' data-promo="1" data-original-price="' . htmlspecialchars((string)$base_price, ENT_QUOTES, 'UTF-8') . '"' : '';
                                echo '<option product-category="'.$cat.'" data-api-id="'.(int)($row["api_id"] ?? 0).'" data-price="'.htmlspecialchars((string)$eff_price, ENT_QUOTES, 'UTF-8').'"'.$extra_attrs.' value="'.$row["val_1"].'" hidden>'.$label.'</option>';
                            }
                        }
                    } elseif (!empty($plans_sql_parts)) {
                        error_log('[DGV-DB-ERROR] plans_query failed: ' . mysqli_error($connection_server));
                    }
                ?>
            </select>
                <div id="vtuPricePreview" class="vtu-price-preview"></div>
            </div>

            <?php bc_vtu_render_bypass_control("tickDataCarrier('airtel');", false); ?>

            <?php bc_vtu_render_pin_field($force_security_pin_for_users ?? 0, 'proceedBtn'); ?>

            <button id="proceedBtn" name="buy-data" type="submit" style="pointer-events: none;" class="btn btn-secondary btn-lg w-100 shadow-sm rounded-pill fw-bold" disabled>
                BUY DATA
            </button>

            <div class="text-center mt-3">
                <span id="product-status-span" class="small text-danger fw-bold"></span>
            </div>
        </form>    
      </div>

      <script>
      function syncSelectedDataApiId() {
          var amtEl = document.getElementById('product-amount');
          var apiEl = document.getElementById('selected-api-id');
          if (!amtEl || !apiEl) return;
          var opt = amtEl.options[amtEl.selectedIndex];
          apiEl.value = (opt && opt.getAttribute('data-api-id')) ? opt.getAttribute('data-api-id') : '';
      }
      document.addEventListener('DOMContentLoaded', function() {
          var amtEl = document.getElementById('product-amount');
          if (amtEl) {
              amtEl.addEventListener('change', syncSelectedDataApiId);
              if (amtEl.form) amtEl.form.addEventListener('submit', syncSelectedDataApiId);
          }
          syncSelectedDataApiId();
      });
      </script>
      <?php
      $__promo_type_prefill = trim(strip_tags((string)($_GET['promo_type'] ?? '')));
      $__promo_plan_prefill = trim(strip_tags((string)($_GET['promo_plan'] ?? '')));
      if ($repeat_phone_prefill !== '' || $__promo_type_prefill !== ''): ?>
      <script>
      setTimeout(function(){
          var pType = <?php echo json_encode($__promo_type_prefill); ?>;
          var pPlan = <?php echo json_encode($__promo_plan_prefill); ?>;
          if (pType) {
              var dtEl = document.getElementById('internet-data-type');
              if (dtEl) {
                  for (var i = 0; i < dtEl.options.length; i++) {
                      if (dtEl.options[i].value === pType) { dtEl.selectedIndex = i; break; }
                  }
              }
          }
          if (typeof tickDataCarrier === 'function') tickDataCarrier();
          if (pPlan) {
              var amtEl = document.getElementById('product-amount');
              if (amtEl) {
                  for (var j = 0; j < amtEl.options.length; j++) {
                      if (amtEl.options[j].value.toLowerCase() === pPlan.toLowerCase()) {
                          amtEl.selectedIndex = j;
                          break;
                      }
                  }
              }
              if (typeof tickDataCarrier === 'function') tickDataCarrier();
              if (typeof syncSelectedDataApiId === 'function') syncSelectedDataApiId();
              if (typeof window.vtuUpdatePricePreview === 'function') window.vtuUpdatePricePreview();
          }
      }, 60);
      </script>
      <?php endif; ?>
      <?php bc_vtu_shell_close('data', false); ?>
</section>
		<?php include("../func/short-trans.php"); ?>
	
	<?php bc_app_foot(); ?>
