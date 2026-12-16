<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include("../func/bc-config.php");
if (function_exists('isServiceEnabled') && (!isServiceEnabled('bulk_airtime') || !isServiceEnabled('airtime'))) {
    header("Location: Dashboard.php");
    exit();
}

if (isset($_POST["buy-airtime"])) {
    //Ilterate Bulk Phone
    $raw_bulk_phone_no = preg_replace('/[\r\n;]+/', ',', trim(strip_tags($_POST["bulk-phone-number"] ?? "")));
    $bulk_phone_no = array_filter(explode(",", $raw_bulk_phone_no));
    $bulk_phone_no = array_unique($bulk_phone_no);

    $all_isps = $_POST["isp"];
    $amount = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9.]+/", "", trim(strip_tags($_POST["amount"] ?? ""))));
    $multi_carrier = count(array_filter(explode(",", trim($all_isps)))) > 1;

    $queue_items = array();
    $limit_hit_numbers = array();
    $seen_clean = array();
    foreach ($bulk_phone_no as $each_phone_number) {
        $clean_phone = sanitize_phone_number(trim(strip_tags($each_phone_number)));
        if ($clean_phone === '' || isset($seen_clean[$clean_phone])) continue;
        $seen_clean[$clean_phone] = true;
        if (function_exists('productIDPurchaseChecker') && productIDPurchaseChecker($clean_phone, "airtime", "WEB") !== "success") {
            $limit_hit_numbers[] = $clean_phone;
            continue;
        }
        $queue_items[] = array(
            "phone"  => $clean_phone,
            "isp"    => $multi_carrier ? identifyISP($clean_phone) : $all_isps,
            "amount" => $amount,
        );
    }

    if (!empty($limit_hit_numbers)) {
        $_SESSION["product_purchase_response"] = "ABUSE LIMIT: Daily purchase limit reached for: " . implode(", ", $limit_hit_numbers) . ". Transaction not processed.";
        $_SESSION["product_purchase_status"] = "failed";
    } elseif (!empty($queue_items)) {
        $enqueue_result = bc_enqueue_bulk_batch($connection_server, $get_logged_user_details["vendor_id"], $get_logged_user_details["username"], $get_logged_user_details["id"], "airtime", "WEB", $queue_items);
        $_SESSION["product_purchase_response"] = "Your bulk airtime order (Batch #" . $enqueue_result["batch_number"] . ", " . $enqueue_result["total"] . " numbers) has been queued and is processing in the background. Check the Batch Details page for live progress — you don't need to keep this page open.";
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
bc_app_head("Bulk Airtime | " . ($get_all_site_details["site_title"]));
?>

<style data-pkx="page-redesign">
/* BulkAirtime — fintech redesign (2026-11): shell bill card, carrier tiles, steps.
   Automation (network auto-detection, plan filtering, proceed gating) is
   jsfile/bc-custom-all.js, loaded by the shell; all ids/handlers are kept. */
.pk-app__wrap .pk-bill{border-radius:22px!important}
</style>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "BULK AIRTIME", "crumb" => "Home / Bulk Airtime")); ?><!-- End Page Title -->

    <section class="section dashboard">
      <?php include("../func/service-header.php"); ?>
      <?php
      $vtu_recent_phones = bc_vtu_recent_targets($connection_server, $get_logged_user_details, ['airtime'], true, 5);
      bc_vtu_shell_open('bulk_airtime');
      ?>

      <div class="card pk-bill vtu-card shadow-sm border-0 overflow-hidden">
            <?php bc_vtu_render_mode_switch('airtime', 'bulk'); ?>
            <div class="pk-bill__head">
                <span class="pk-bill__ic"><i class="bi bi-collection-play"></i></span>
                <div><h5>Buy Bulk Airtime</h5><p>One amount for many numbers — each network is matched automatically.</p></div>
                <div class="pk-bill__steps"><span class="on">1 · Numbers</span><span class="">2 · Amount</span><span class="">3 · Confirm</span></div>
            </div>

        <form method="post" action="" class="p-4" autocomplete="off">
            <div class="carrier-grid d-flex justify-content-center gap-3 mb-4">
                <img alt="MTN" id="mtn-lg" product-status="enabled" src="/asset/mtn.png" onclick="tickBulkAirtimeCarrier('mtn');" class="rounded-4 border p-2"/>
                <img alt="Airtel" id="airtel-lg" product-status="enabled" src="/asset/airtel.png" onclick="tickBulkAirtimeCarrier('airtel');" class="rounded-4 border p-2"/>
                <img alt="Glo" id="glo-lg" product-status="enabled" src="/asset/glo.png" onclick="tickBulkAirtimeCarrier('glo');" class="rounded-4 border p-2"/>
                <img alt="9mobile" id="9mobile-lg" product-status="enabled" src="/asset/9mobile.png" onclick="tickBulkAirtimeCarrier('9mobile');" class="rounded-4 border p-2"/>
            </div>

            <input id="isprovider" name="isp" type="text" placeholder="Isp" hidden readonly required />

            <div class="mb-3">
                <label class="form-label small fw-bold text-uppercase text-muted" for="phone-number">Recipient Phone Numbers</label>
                <?php bc_vtu_render_target_chips($vtu_recent_phones, 'phone-number', true); ?>
                <textarea id="phone-number" name="" onkeyup="tickBulkAirtimeCarrier();" placeholder="Enter numbers separated by commas or new lines" class="form-control" style="min-height: 120px; border-radius: 12px;"></textarea>
                <textarea id="filtered-phone-number" name="bulk-phone-number" hidden readonly required></textarea>
                <div class="text-end mt-1">
                    <span id="phone-numbers-span" class="badge bg-primary rounded-pill">Numbers: 0</span>
                </div>
            </div>

            <div class="mb-3">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1">
                    <label class="form-label small fw-bold text-uppercase text-muted mb-0" for="product-amount">Amount per Number (NGN)</label>
                    <?php bc_vtu_render_wallet_inline($get_logged_user_details); ?>
                </div>
                <div class="vtu-input-wrap">
                    <input id="product-amount" name="amount" onkeyup="tickBulkAirtimeCarrier();" type="text" inputmode="numeric" placeholder="Min 100" class="form-control form-control-lg fw-bold text-center" autocomplete="one-time-code" data-lpignore="true" data-1p-ignore="true" data-form-type="other" data-vtu-antiautofill="1" readonly required />
                    <div class="vtu-field-actions">
                        <button type="button" class="vtu-icon-btn" data-vtu-kp-open="product-amount" title="Open Digitize Keypad" aria-label="Open numeric keypad for Amount">
                            <i class="bi bi-grid-3x3-gap-fill"></i>
                        </button>
                    </div>
                </div>
                <?php bc_vtu_render_amount_chips([100, 200, 500, 1000, 2000, 5000]); ?>
                <div id="vtuPricePreview" class="vtu-price-preview"></div>
            </div>

            <?php bc_vtu_render_bypass_control('tickBulkAirtimeCarrier();', true); ?>

            <button id="proceedBtn" name="buy-airtime" type="submit" class="btn btn-secondary btn-lg w-100 shadow-sm py-3 fw-bold rounded-pill" style="pointer-events: none;" disabled>
                PROCESS BULK AIRTIME
            </button>

            <div class="text-center mt-3">
                <span id="product-status-span" class="small fw-bold text-danger"></span>
            </div>
        </form>
      </div>

      <?php bc_vtu_shell_close('airtime', true); ?>
    </section>

    <?php include("../func/short-trans.php"); ?>
    
	<?php bc_app_foot(); ?>
