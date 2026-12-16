<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-config.php");
    if (function_exists('isServiceEnabled') && !isServiceEnabled('airtime')) {
        header("Location: Dashboard.php");
        exit();
    }
    
    if(isset($_POST["buy-airtime"])){
        $purchase_method = "web";
		include_once("func/airtime.php");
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
bc_app_head("Airtime | " . ($get_all_site_details["site_title"]));
?>
<style data-pkx="page-redesign">
/* Airtime — fintech redesign (2026-11): shell bill card, carrier tiles, steps.
   Automation (network auto-detection, plan filtering, proceed gating) is
   jsfile/bc-custom-all.js, loaded by the shell; all ids/handlers are kept. */
.pk-app__wrap .pk-bill{border-radius:22px!important}
</style>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "BUY AIRTIME", "crumb" => "Home / Buy Airtime")); ?><!-- End Page Title -->

    <section class="section dashboard">
      <?php include("../func/service-header.php"); ?>
      <?php
      $vtu_recent_phones = bc_vtu_recent_targets($connection_server, $get_logged_user_details, ['airtime'], true, 5);
      bc_vtu_shell_open('airtime');
      ?>

      <div class="card pk-bill vtu-card shadow-sm border-0 overflow-hidden">
            <?php bc_vtu_render_mode_switch('airtime', 'single'); ?>
            <div class="pk-bill__head">
                <span class="pk-bill__ic"><i class="bi bi-phone"></i></span>
                <div><h5>Buy Airtime VTU</h5><p>The network is detected automatically from the phone number.</p></div>
                <div class="pk-bill__steps"><span class="on">1 · Network</span><span class="">2 · Amount</span><span class="">3 · Confirm</span></div>
            </div>

        <form method="post" action="" class="p-4" autocomplete="off">
            <div class="carrier-grid d-flex justify-content-center gap-3 mb-4">
                <img alt="Airtel" id="airtel-lg" product-status="enabled" src="/asset/airtel.png" onclick="tickAirtimeCarrier('airtel');" class="rounded-4 border p-2"/>
                <img alt="MTN" id="mtn-lg" product-status="enabled" src="/asset/mtn.png" onclick="tickAirtimeCarrier('mtn');" class="rounded-4 border p-2"/>
                <img alt="Glo" id="glo-lg" product-status="enabled" src="/asset/glo.png" onclick="tickAirtimeCarrier('glo');" class="rounded-4 border p-2"/>
                <img alt="9mobile" id="9mobile-lg" product-status="enabled" src="/asset/9mobile.png" onclick="tickAirtimeCarrier('9mobile');" class="rounded-4 border p-2"/>
            </div>

            <input id="isprovider" name="isp" type="text" placeholder="Isp" hidden readonly required/>

            <div class="mb-3">
                <label class="form-label small fw-bold text-uppercase" for="phone-number">Phone Number</label>
                <?php bc_vtu_render_target_chips($vtu_recent_phones, 'phone-number', false); ?>
                <div class="vtu-input-wrap">
                    <input style="text-align: center;" id="phone-number" name="phone-number" onkeyup="tickAirtimeCarrier();" type="text" value="" placeholder="e.g 08124232128" pattern="[0-9]{11}" title="Charater must be an 11 digit" maxlength="24" class="form-control form-control-lg fw-semibold" inputmode="numeric" autocomplete="one-time-code" data-lpignore="true" data-1p-ignore="true" data-form-type="other" data-vtu-antiautofill="1" readonly required/>
                    <div class="vtu-field-actions">
                        <button type="button" class="vtu-icon-btn" data-vtu-kp-open="phone-number" title="Open Digitize Keypad" aria-label="Open numeric keypad for Phone Number">
                            <i class="bi bi-grid-3x3-gap-fill"></i>
                        </button>
                    </div>
                </div>
            </div>

            <div class="mb-3">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1">
                    <label class="form-label small fw-bold text-uppercase mb-0" for="product-amount">Amount (NGN)</label>
                    <?php bc_vtu_render_wallet_inline($get_logged_user_details); ?>
                </div>
                <div class="vtu-input-wrap">
                    <input style="text-align: center;" id="product-amount" name="amount" onkeyup="tickAirtimeCarrier();" type="text" value="" placeholder="Min 100" pattern="[0-9]{3,}" title="Charater must be atleast 3 digit" class="form-control form-control-lg fw-bold" inputmode="numeric" autocomplete="one-time-code" data-lpignore="true" data-1p-ignore="true" data-form-type="other" data-vtu-antiautofill="1" readonly required/>
                    <div class="vtu-field-actions">
                        <button type="button" class="vtu-icon-btn" data-vtu-kp-open="product-amount" title="Open Digitize Keypad" aria-label="Open numeric keypad for Amount">
                            <i class="bi bi-grid-3x3-gap-fill"></i>
                        </button>
                    </div>
                </div>
                <?php bc_vtu_render_amount_chips([100, 200, 500, 1000, 2000, 5000]); ?>
                <div id="vtuPricePreview" class="vtu-price-preview"></div>
            </div>

            <?php bc_vtu_render_bypass_control("tickAirtimeCarrier('airtel');", false); ?>

            <?php bc_vtu_render_pin_field($force_security_pin_for_users ?? 0, 'proceedBtn'); ?>

            <button id="proceedBtn" name="buy-airtime" type="submit" style="pointer-events: none;" class="btn btn-secondary btn-lg w-100 shadow-sm rounded-pill fw-bold" disabled>
                BUY AIRTIME
            </button>

            <div class="text-center mt-3">
                <span id="product-status-span" class="small text-danger fw-bold"></span>
            </div>
        </form>
      </div>

      <?php bc_vtu_shell_close('airtime', false); ?>
    </section>
		<?php include("../func/short-trans.php"); ?>
	
	<?php bc_app_foot(); ?>
