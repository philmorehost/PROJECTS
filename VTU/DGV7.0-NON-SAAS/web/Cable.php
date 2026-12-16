<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-config.php");
    if (function_exists('isServiceEnabled') && !isServiceEnabled('cable')) {
        header("Location: Dashboard.php");
        exit();
    }
        
    if(isset($_POST["buy-cable"])){
        $purchase_method = "web";
        $action_function = 1;
		include_once("func/cable.php");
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
        unset($_SESSION["iuc_number"]);
        unset($_SESSION["cable_provider"]);
        unset($_SESSION["cable_package"]);
        unset($_SESSION["cable_name"]);
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit;
    }

    if(isset($_POST["verify-cable"])){
        $purchase_method = "web";
        $action_function = 3;
		include_once("func/cable.php");
        $json_response_decode = json_decode($json_response_encode,true);
        if($json_response_decode["status"] == "success"){
            $_SESSION["iuc_number"] = $iuc_no;
            $_SESSION["cable_provider"] = $isp;
            $_SESSION["cable_package"] = $quantity;
            $_SESSION["cable_name"] = $json_response_decode["desc"];
        }
        
        if($json_response_decode["status"] == "failed"){
            $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        }
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit;
    }

    if(isset($_POST["reset-cable"])){
        unset($_SESSION["iuc_number"]);
        unset($_SESSION["cable_provider"]);
        unset($_SESSION["cable_package"]);
        unset($_SESSION["cable_name"]);
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit;
    }
    
?>
<?php
// Plate app shell: one shared chrome for the signed-in console.
include_once(__DIR__ . "/../func/bc-plate-app.php");
include_once(__DIR__ . "/../func/bc-vtu-shell.php");
bc_app_head("Cable | " . ($get_all_site_details["site_title"]));
?>
<style data-pkx="page-redesign">
/* Cable — fintech redesign (2026-11): shell bill card, carrier tiles, steps.
   Automation (network auto-detection, plan filtering, proceed gating) is
   jsfile/bc-custom-all.js, loaded by the shell; all ids/handlers are kept. */
.pk-app__wrap .pk-bill{border-radius:22px!important}
</style>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "BUY CABLE", "crumb" => "Home / Buy Cable")); ?><!-- End Page Title -->

    <section class="section dashboard">
      <?php include("../func/service-header.php"); ?>
      <?php
      $vtu_recent_iucs = bc_vtu_recent_targets($connection_server, $get_logged_user_details, ['cable'], false, 5);
      $repeat_iuc_prefill = preg_replace('/[^0-9]/', '', (string)($_GET['repeat_iuc'] ?? ''));
      bc_vtu_shell_open('cable');
      ?>

      <div class="card pk-bill vtu-card shadow-sm border-0 overflow-hidden">
            <div class="vtu-mode-bar">
                <span class="small fw-bold text-muted"><i class="bi bi-tv text-primary me-1"></i>Cable TV Renewal</span>
                <?php bc_vtu_render_wallet_inline($get_logged_user_details); ?>
            </div>
            <div class="pk-bill__head">
                <span class="pk-bill__ic"><i class="bi bi-tv"></i></span>
                <div><h5>Buy Cable TV</h5><p>Verify the decoder first, then confirm the package.</p></div>
                <div class="pk-bill__steps"><span class="">1 · Provider</span><span class="">2 · Verify Decoder</span><span class="">3 · Confirm</span></div>
            </div>


        <form method="post" action="" class="p-4" autocomplete="off">
            <?php if(!isset($_SESSION["cable_name"])){ ?>
            <div class="carrier-grid d-flex justify-content-center gap-3 mb-4">
                <img alt="Startimes" id="startimes-lg" product-status="enabled" src="/asset/startimes.jpg" onclick="tickCableCarrier('startimes');" class="rounded-4 border p-2"/>
                <img alt="DSTV" id="dstv-lg" product-status="enabled" src="/asset/dstv.jpg" onclick="tickCableCarrier('dstv');" class="rounded-4 border p-2"/>
                <img alt="GOTV" id="gotv-lg" product-status="enabled" src="/asset/gotv.jpg" onclick="tickCableCarrier('gotv');" class="rounded-4 border p-2"/>
                <?php
                    $showmax_active_q = mysqli_query($connection_server, "SELECT s.id FROM sas_cable_status s JOIN sas_products p ON s.vendor_id=p.vendor_id AND s.product_name=p.product_name JOIN sas_smart_parameter_values v ON v.vendor_id=p.vendor_id AND v.product_id=p.id AND v.api_id=s.api_id WHERE s.vendor_id='" . (int)$get_logged_user_details["vendor_id"] . "' AND s.product_name='showmax' AND s.status=1 AND p.status=1 AND v.status=1 AND v.val_2 > 0 LIMIT 1");
                    if ($showmax_active_q && mysqli_num_rows($showmax_active_q) > 0):
                ?>
                <img alt="ShowMax" id="showmax-lg" product-status="enabled" src="/asset/showmax.jpg" onclick="tickCableCarrier('showmax');" class="rounded-4 border p-2"/>
                <?php endif; ?>
            </div>

            <input id="isprovider" name="isp" type="text" placeholder="Isp" hidden readonly required/>

            <div class="mb-3">
                <label class="form-label small fw-bold text-uppercase" for="iuc-number">IUC Number</label>
                <?php bc_vtu_render_target_chips($vtu_recent_iucs, 'iuc-number', false); ?>
                <div class="vtu-input-wrap">
                    <input style="text-align: center;" id="iuc-number" name="iuc-number" onkeyup="tickCableCarrier(); resetCableQuantity();" type="text" value="<?php echo htmlspecialchars($repeat_iuc_prefill, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $repeat_iuc_prefill !== '' ? 'data-vtu-preval="1"' : ''; ?> placeholder="Decoder IUC No." pattern="[0-9]{10,}" title="Charater must be atleast 10 digit long" class="form-control form-control-lg fw-semibold" inputmode="numeric" autocomplete="one-time-code" data-lpignore="true" data-1p-ignore="true" data-form-type="other" data-vtu-antiautofill="1" readonly required/>
                    <div class="vtu-field-actions">
                        <button type="button" class="vtu-icon-btn" data-vtu-kp-open="iuc-number" title="Open Digitize Keypad" aria-label="Open numeric keypad for IUC Number">
                            <i class="bi bi-grid-3x3-gap-fill"></i>
                        </button>
                    </div>
                </div>
            </div>

            <div class="mb-3">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1">
                    <label class="form-label small fw-bold text-uppercase mb-0" for="product-amount">Package</label>
                    <?php bc_vtu_render_wallet_inline($get_logged_user_details); ?>
                </div>
                <select style="text-align: center;" id="product-amount" name="quantity" onchange="tickCableCarrier();" class="form-select form-control-lg" required>
                    <option product-category="" value="" default hidden selected>Select Package</option>
                <?php
                    $account_level_table_name_arrays = array(1 => "sas_smart_parameter_values", 2 => "sas_smart_parameter_values", 3 => "sas_api_parameter_values");
                    $acc_level_table_name = $account_level_table_name_arrays[$get_logged_user_details["account_level"]] ?? "sas_smart_parameter_values";
                    $vid = $get_logged_user_details["vendor_id"];

                    $plans_sql = "SELECT v.*, p.product_name, a.api_type
                        FROM $acc_level_table_name v
                        JOIN sas_products p ON v.product_id = p.id AND v.vendor_id = p.vendor_id
                        JOIN sas_apis a ON v.api_id = a.id AND v.vendor_id = a.vendor_id
                        WHERE v.vendor_id = '$vid' AND v.status = 1 AND p.status = 1 AND a.status = 1
                        AND a.api_type = 'cable'";

                    $plans_query = mysqli_query($connection_server, $plans_sql);
                    if ($plans_query) {
                        while($row = mysqli_fetch_assoc($plans_query)){
                            if($row["val_2"] > 0){
                                $pname = $row['product_name'];
                                $cat = $pname . "-cable";
                                $display_name = !empty($row["val_4"]) ? $row["val_4"] : ucwords(trim(str_replace(["-", "_"], " ", $row["val_1"])));
                                $label = ucwords($pname) . " " . $display_name . " ₦" . number_format($row["val_2"], 2);
                                echo '<option product-category="'.$cat.'" data-price="'.htmlspecialchars((string)$row["val_2"], ENT_QUOTES, 'UTF-8').'" value="'.$row["val_1"].'" hidden>'.$label.'</option>';
                            }
                        }
                    } else {
                        error_log('[DGV-DB-ERROR] Cable plans_query failed: ' . mysqli_error($connection_server));
                    }
                ?>
                </select>
                <div id="vtuPricePreview" class="vtu-price-preview"></div>
            </div>
            <?php }else{ ?>
            <div class="text-center mb-4">
              <img alt="<?php echo htmlspecialchars($_SESSION['cable_provider'], ENT_QUOTES, 'UTF-8'); ?>" id="<?php echo htmlspecialchars($_SESSION['cable_provider'], ENT_QUOTES, 'UTF-8'); ?>-lg" src="/asset/<?php echo htmlspecialchars($_SESSION['cable_provider'], ENT_QUOTES, 'UTF-8'); ?>.jpg" class="service-logo rounded-4 shadow-sm border mb-3" /><br/>
              <div class="pk-verify text-start">
                  <div class="row-line"><span class="k">Full Name</span><span class="v"><?php echo strtoupper($_SESSION['cable_name']); ?></span></div>
                  <div class="row-line"><span class="k">IUC Number</span><span class="v"><?php echo htmlspecialchars($_SESSION['iuc_number'], ENT_QUOTES, 'UTF-8'); ?></span></div>
                  <div class="row-line"><span class="k">Package</span><span class="v"><?php echo ucwords(trim(str_replace(["-", "_"], " ", strtoupper($_SESSION['cable_package'])))); ?></span></div>
              </div>
            </div>
            <?php } ?>

            <?php if(!isset($_SESSION["cable_name"])){ ?>
            <button id="proceedBtn" name="verify-cable" type="submit" style="pointer-events: none;" class="btn btn-primary btn-lg w-100 shadow-sm rounded-pill fw-bold" >
                VERIFY DECODER
            </button>
            <?php }else{ ?>
            <?php bc_vtu_render_pin_field($force_security_pin_for_users ?? 0, 'cableCompleteBtn'); ?>
            <button id="cableCompleteBtn" name="buy-cable" type="submit" class="btn btn-primary btn-lg w-100 shadow-sm rounded-pill fw-bold mb-3" >
                COMPLETE PURCHASE
            </button>
            <button name="reset-cable" type="submit" formnovalidate class="btn btn-outline-secondary w-100 border-0" >
                Cancel and Start Over
            </button>
            <?php } ?>

            <div class="text-center mt-3">
                <span id="product-status-span" class="small text-danger fw-bold"></span>
            </div>
        </form>
      </div>

      <?php bc_vtu_shell_close('cable', false); ?>
    </section>

		<?php include("../func/short-trans.php"); ?>
	
	<?php bc_app_foot(); ?>
