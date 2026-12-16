<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-config.php");
    if (function_exists('isServiceEnabled') && !isServiceEnabled('electric')) {
        header("Location: Dashboard.php");
        exit();
    }
        
    if(isset($_POST["buy-electric"])){
        $purchase_method = "web";
        $action_function = 1;
		include_once("func/electric.php");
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
        unset($_SESSION["meter_amount"]);
        unset($_SESSION["meter_number"]);
        unset($_SESSION["meter_provider"]);
        unset($_SESSION["meter_type"]);
        unset($_SESSION["meter_name"]);
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit;
    }

    if(isset($_POST["verify-meter"])){
        $purchase_method = "web";
        $action_function = 3;
		include_once("func/electric.php");
        $json_response_decode = json_decode($json_response_encode,true);
        if($json_response_decode["status"] == "success"){
            $_SESSION["meter_amount"] = $amount;
            $_SESSION["meter_number"] = $meter_number;
            $_SESSION["meter_provider"] = $epp;
            $_SESSION["meter_type"] = $type;
            $_SESSION["meter_name"] = $json_response_decode["desc"];
        }

        if($json_response_decode["status"] == "failed"){
            $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
        }
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit;
    }

    if(isset($_POST["reset-electric"])){
        unset($_SESSION["meter_amount"]);
        unset($_SESSION["meter_number"]);
        unset($_SESSION["meter_provider"]);
        unset($_SESSION["meter_type"]);
        unset($_SESSION["meter_name"]);
        header("Location: ".$_SERVER["REQUEST_URI"]);
        exit;
    }
    
?>
<?php
// Plate app shell: one shared chrome for the signed-in console.
include_once(__DIR__ . "/../func/bc-plate-app.php");
include_once(__DIR__ . "/../func/bc-vtu-shell.php");
bc_app_head("Utility Bills | " . ($get_all_site_details["site_title"]));
?>
<style data-pkx="page-redesign">
/* Electric — fintech redesign (2026-11): shell bill card, carrier tiles, steps.
   Automation (network auto-detection, plan filtering, proceed gating) is
   jsfile/bc-custom-all.js, loaded by the shell; all ids/handlers are kept. */
.pk-app__wrap .pk-bill{border-radius:22px!important}
</style>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "BUY ELECTRIC", "crumb" => "Home / Buy Electric")); ?><!-- End Page Title -->

    <section class="section dashboard">
      <?php include("../func/service-header.php"); ?>
      <?php
      $vtu_recent_meters = bc_vtu_recent_targets($connection_server, $get_logged_user_details, ['electric'], false, 5);
      bc_vtu_shell_open('electric');
      ?>

      <div class="card pk-bill vtu-card shadow-sm border-0 overflow-hidden">
            <div class="vtu-mode-bar">
                <span class="small fw-bold text-muted"><i class="bi bi-plug text-primary me-1"></i>Electricity Token &amp; Postpaid</span>
                <?php bc_vtu_render_wallet_inline($get_logged_user_details); ?>
            </div>
            <div class="pk-bill__head">
                <span class="pk-bill__ic"><i class="bi bi-plug"></i></span>
                <div><h5>Buy Electricity</h5><p>Verify the meter first, then confirm the amount.</p></div>
                <div class="pk-bill__steps"><span class="">1 · Provider</span><span class="">2 · Verify Meter</span><span class="">3 · Confirm</span></div>
            </div>

        <form method="post" action="" class="p-4" autocomplete="off">
            <?php if(!isset($_SESSION["meter_name"])){ ?>
            <div class="carrier-grid d-flex flex-wrap justify-content-center gap-3 mb-4">
                <img alt="ekedc" id="ekedc-lg" product-status="enabled" src="/asset/ekedc.jpg" onclick="tickElectricCarrier('ekedc'); resetElectricQuantity();" class="rounded-4 border p-2"/>
                <img alt="eedc" id="eedc-lg" product-status="enabled" src="/asset/eedc.jpg" onclick="tickElectricCarrier('eedc'); resetElectricQuantity();" class="rounded-4 border p-2"/>
                <img alt="ikedc" id="ikedc-lg" product-status="enabled" src="/asset/ikedc.jpg" onclick="tickElectricCarrier('ikedc'); resetElectricQuantity();" class="rounded-4 border p-2"/>
                <img alt="jedc" id="jedc-lg" product-status="enabled" src="/asset/jedc.jpg" onclick="tickElectricCarrier('jedc'); resetElectricQuantity();" class="rounded-4 border p-2"/>
                <img alt="kedco" id="kedco-lg" product-status="enabled" src="/asset/kedco.jpg" onclick="tickElectricCarrier('kedco'); resetElectricQuantity();" class="rounded-4 border p-2"/>
                <img alt="ibedc" id="ibedc-lg" product-status="enabled" src="/asset/ibedc.jpg" onclick="tickElectricCarrier('ibedc'); resetElectricQuantity();" class="rounded-4 border p-2"/>
                <img alt="phed" id="phed-lg" product-status="enabled" src="/asset/phed.jpg" onclick="tickElectricCarrier('phed'); resetElectricQuantity();" class="rounded-4 border p-2"/>
                <img alt="aedc" id="aedc-lg" product-status="enabled" src="/asset/aedc.jpg" onclick="tickElectricCarrier('aedc'); resetElectricQuantity();" class="rounded-4 border p-2"/>
			<img alt="yedc" id="yedc-lg" product-status="enabled" src="/asset/yedc.jpg" onclick="tickElectricCarrier('yedc'); resetElectricQuantity();" class="rounded-4 border p-2"/>
			<img alt="bedc" id="bedc-lg" product-status="enabled" src="/asset/bedc.jpg" onclick="tickElectricCarrier('bedc'); resetElectricQuantity();" class="rounded-4 border p-2"/>
			<img alt="aba" id="aba-lg" product-status="enabled" src="/asset/aba.jpg" onclick="tickElectricCarrier('aba'); resetElectricQuantity();" class="rounded-4 border p-2"/>
			<img alt="kaedco" id="kaedco-lg" product-status="enabled" src="/asset/kaedco.jpg" onclick="tickElectricCarrier('kaedco'); resetElectricQuantity();" class="rounded-4 border p-2"/>
            </div>

            <input id="electricname" name="epp" type="text" placeholder="electric Name" hidden readonly required/>

            <div class="mb-3">
                <label class="form-label small fw-bold text-uppercase" for="meter-type">Meter Type</label>
                <select style="text-align: center;" id="meter-type" name="type" onchange="pickElectricQty();" class="form-select form-control-lg" required>
                    <option value="" default hidden selected>Select Type</option>
                    <option value="prepaid">Prepaid</option>
                    <option value="postpaid">Postpaid</option>
                </select>
            </div>

            <div class="mb-3">
                <label class="form-label small fw-bold text-uppercase" for="meter-number">Meter Number</label>
                <?php bc_vtu_render_target_chips($vtu_recent_meters, 'meter-number', false); ?>
                <div class="vtu-input-wrap">
                    <input style="text-align: center;" id="meter-number" name="meter-number" onkeyup="pickElectricQty();" type="text" placeholder="Enter Meter No." pattern="[0-9]{10,}" title="Charater must be atleast 10 digit" class="form-control form-control-lg fw-semibold" inputmode="numeric" autocomplete="one-time-code" data-lpignore="true" data-1p-ignore="true" data-form-type="other" data-vtu-antiautofill="1" readonly required/>
                    <div class="vtu-field-actions">
                        <button type="button" class="vtu-icon-btn" data-vtu-kp-open="meter-number" title="Open Digitize Keypad" aria-label="Open numeric keypad for Meter Number">
                            <i class="bi bi-grid-3x3-gap-fill"></i>
                        </button>
                    </div>
                </div>
            </div>

            <div class="mb-4">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1">
                    <label class="form-label small fw-bold text-uppercase mb-0" for="product-amount">Amount (NGN)</label>
                    <?php bc_vtu_render_wallet_inline($get_logged_user_details); ?>
                </div>
                <div class="vtu-input-wrap">
                    <input style="text-align: center;" id="product-amount" name="amount" onkeyup="pickElectricQty();" type="text" placeholder="Min 100" pattern="[0-9]{3,}" title="Charater must be atleast 3 digit" class="form-control form-control-lg fw-bold" inputmode="numeric" autocomplete="one-time-code" data-lpignore="true" data-1p-ignore="true" data-form-type="other" data-vtu-antiautofill="1" readonly required/>
                    <div class="vtu-field-actions">
                        <button type="button" class="vtu-icon-btn" data-vtu-kp-open="product-amount" title="Open Digitize Keypad" aria-label="Open numeric keypad for Amount">
                            <i class="bi bi-grid-3x3-gap-fill"></i>
                        </button>
                    </div>
                </div>
                <?php bc_vtu_render_amount_chips([1000, 2000, 5000, 10000, 20000]); ?>
                <div id="vtuPricePreview" class="vtu-price-preview"></div>
            </div>
            <?php }else{ ?>
            <div class="text-center mb-4">
              <img alt="<?php echo htmlspecialchars($_SESSION['meter_provider'], ENT_QUOTES, 'UTF-8'); ?>" id="<?php echo htmlspecialchars($_SESSION['meter_provider'], ENT_QUOTES, 'UTF-8'); ?>-lg" src="/asset/<?php echo htmlspecialchars($_SESSION['meter_provider'], ENT_QUOTES, 'UTF-8'); ?>.jpg" class="service-logo rounded-4 shadow-sm border mb-3" /><br/>
              <div class="pk-verify text-start">
                  <div class="row-line"><span class="k">Full Name</span><span class="v"><?php echo strtoupper($_SESSION['meter_name']); ?></span></div>
                  <div class="row-line"><span class="k">Meter Number</span><span class="v"><?php echo htmlspecialchars($_SESSION['meter_number'], ENT_QUOTES, 'UTF-8'); ?></span></div>
                  <div class="row-line"><span class="k">Meter Type</span><span class="v"><?php echo strtoupper($_SESSION['meter_type']); ?></span></div>
                  <div class="row-line"><span class="k">Amount To Pay</span><span class="v text-success">₦<?php echo number_format($_SESSION['meter_amount'], 2); ?></span></div>
              </div>
            </div>
            <?php } ?>

            <?php if(!isset($_SESSION["meter_name"])){ ?>
            <button id="proceedBtn" name="verify-meter" type="submit" style="pointer-events: none;" class="btn btn-secondary btn-lg w-100 shadow-sm rounded-pill fw-bold" disabled>
                VERIFY METER
            </button>
            <?php }else{ ?>
            <?php bc_vtu_render_pin_field($force_security_pin_for_users ?? 0, 'electricCompleteBtn'); ?>
            <button id="electricCompleteBtn" name="buy-electric" type="submit" data-vtu-confirm-limit-id="<?php echo htmlspecialchars(preg_replace('/\s+/', '', (string)($_SESSION['meter_number'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>" data-vtu-confirm-limit-type="electric" class="btn btn-primary btn-lg w-100 shadow-sm rounded-pill fw-bold mb-3" >
                COMPLETE PURCHASE
            </button>
            <button name="reset-electric" type="submit" formnovalidate class="btn btn-outline-secondary w-100 border-0" >
                Cancel and Start Over
            </button>
            <?php } ?>

            <div class="text-center mt-3">
                <span id="product-status-span" class="small text-danger fw-bold"></span>
            </div>
        </form>
      </div>

      <?php bc_vtu_shell_close('electric', false); ?>
    </section>

		<?php include("../func/short-trans.php"); ?>
	
	<?php bc_app_foot(); ?>
