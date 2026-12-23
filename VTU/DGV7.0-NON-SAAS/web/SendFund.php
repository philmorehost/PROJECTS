<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include("../func/bc-config.php");
require_once __DIR__.'/../func/bc-feature-email-otp.php';
require_once __DIR__.'/../func/bc-feature-action-security.php';
bc_feature_action_post_guard('withdrawal');

// Wallet to Bank service toggle (Service Control Center)
if (!isServiceEnabled('withdraw')) {
    header("Location: Dashboard.php");
    exit();
}

// Optimized bank list loading (Cache within request)
$banks_json_path = $_SERVER["DOCUMENT_ROOT"] . "/func/banks.json";
$retrieve_bank_list = [];
if (file_exists($banks_json_path)) {
    $banks_raw = file_get_contents($banks_json_path);
    $retrieve_bank_list = json_decode($banks_raw, true) ?: [];
}

$u_name = $get_logged_user_details['username'] ?? '';
$v_id = $get_logged_user_details['vendor_id'] ?? 0;

require_once __DIR__ . '/../func/bc-withdrawal-eligibility.php';
$withdrawal_eligibility = bc_withdrawal_get_user_eligibility($connection_server, (int)$v_id, (string)$u_name);
$withdrawal_eligible = !empty($withdrawal_eligibility['eligible']);

if (isset($_POST["initiate-transfer"]) || isset($_POST["process-transfer"])) {
    if (!$withdrawal_eligible) {
        unset($_SESSION["amount"], $_SESSION["transfer_fee"], $_SESSION["account_number"], $_SESSION["transfer_enquiry_id"], $_SESSION["bank_code"], $_SESSION["bank_name"], $_SESSION["account_name"], $_SESSION["narration"]);
        $error_data = [
            "status" => "error",
            "title" => "Withdrawal Not Unlocked",
            "message" => bc_withdrawal_ineligible_message($withdrawal_eligibility)
        ];
        if (isset($_POST['is_ajax'])) {
            header('Content-Type: application/json');
            echo json_encode($error_data);
            exit();
        }
        $_SESSION["transfer_result"] = $error_data;
        header("Location: SendFund.php");
        exit();
    }
    $purchase_method = "web";
    $action_function = 1;

    $pin = $_POST['pin'] ?? '';
    $otp = $_POST['otp'] ?? '';

    // Verify PIN
    if (!verifyUserPIN($pin, $get_logged_user_details)) {
        $error_data = [
            "status" => "error",
            "title" => "Verification Failed",
            "message" => "Invalid Transaction PIN"
        ];
        if (isset($_POST['is_ajax'])) {
            echo json_encode($error_data);
            exit();
        }
        $_SESSION["transfer_result"] = $error_data;
        header("Location: SendFund.php");
        exit();
    }

    $email_error=bc_feature_action_code_check($get_logged_user_details,'withdrawal',$otp);
    if($email_error!==''){
        $error_data=['status'=>'error','title'=>'Verification Failed','message'=>$email_error];
        if(isset($_POST['is_ajax'])){header('Content-Type: application/json');echo json_encode($error_data);exit;}
        $_SESSION['transfer_result']=$error_data;header('Location: SendFund.php');exit;
    }

    // §29: customers who enrolled an authenticator app must also prove it.
    // (Email OTP above stays mandatory for everyone; TOTP is additive.)
    if (function_exists('bc_stepup_actor_second_factor') && (($get_logged_user_details['two_factor_type'] ?? 'none') === 'totp')) {
        $totp_err = bc_stepup_actor_second_factor('sas_users', $get_logged_user_details, (string)$get_logged_user_details['username'], $_POST, 'withdrawal');
        if ($totp_err !== '') {
            $error_data = [
                "status" => "error",
                "title" => "Verification Failed",
                "message" => $totp_err
            ];
            if (isset($_POST['is_ajax'])) {
                echo json_encode($error_data);
                exit();
            }
            $_SESSION["transfer_result"] = $error_data;
            header("Location: SendFund.php");
            exit();
        }
    }

    bc_feature_action_code_consume('withdrawal');
    include("func/bank-transfer.php");
    $json_response_decode = json_decode($json_response_encode, true);
    $status = $json_response_decode["status"] ?? "failed";
    $desc = $json_response_decode["desc"] ?? "An error occurred";

    if ($status == "success") {
        // Save Beneficiary logic
        if (isset($_POST['save-beneficiary'])) {
            $u_name = mysqli_real_escape_string($connection_server, $get_logged_user_details['username']);
            $v_id = $get_logged_user_details['vendor_id'];
            $b_code = mysqli_real_escape_string($connection_server, $_SESSION["bank_code"]);
            $b_name = mysqli_real_escape_string($connection_server, $_SESSION["bank_name"]);
            $a_num = mysqli_real_escape_string($connection_server, $_SESSION["account_number"]);
            $a_name = mysqli_real_escape_string($connection_server, $_SESSION["account_name"]);
            $overwrite_id = (int)($_POST['overwrite_id'] ?? 0);

            // First check if this EXACT account already exists for this user to avoid duplicates
            $check_dup = mysqli_query($connection_server, "SELECT id FROM sas_withdrawal_beneficiaries WHERE vendor_id='$v_id' AND username='$u_name' AND bank_code='$b_code' AND account_number='$a_num' LIMIT 1");
            if ($row_dup = mysqli_fetch_assoc($check_dup)) {
                $overwrite_id = $row_dup['id'];
            }

            if ($overwrite_id > 0) {
                mysqli_query($connection_server, "UPDATE sas_withdrawal_beneficiaries SET bank_code='$b_code', bank_name='$b_name', account_name='$a_name', account_number='$a_num' WHERE id='$overwrite_id' AND vendor_id='$v_id' AND username='$u_name'");
            } else {
                // Check limit of 4
                $count_q = mysqli_query($connection_server, "SELECT COUNT(*) as total FROM sas_withdrawal_beneficiaries WHERE vendor_id='$v_id' AND username='$u_name'");
                $count_r = mysqli_fetch_assoc($count_q);
                if (($count_r['total'] ?? 0) < 4) {
                    mysqli_query($connection_server, "INSERT IGNORE INTO sas_withdrawal_beneficiaries (vendor_id, username, bank_code, bank_name, account_name, account_number) VALUES ('$v_id', '$u_name', '$b_code', '$b_name', '$a_name', '$a_num')");
                }
            }
        }

        $_SESSION["transfer_result"] = [
            "status" => "success",
            "title" => (strpos(strtolower($desc), 'approval') !== false) ? "Request Submitted" : "Transfer Successful!",
            "message" => $desc,
            "details" => [
                "amount" => $_SESSION["amount"],
                "bank" => $_SESSION["bank_name"],
                "account" => $_SESSION["account_number"],
                "recipient" => $_SESSION["account_name"],
                "ref" => $json_response_decode["ref"] ?? "N/A"
            ]
        ];
    } else {
        $_SESSION["transfer_result"] = [
            "status" => "error",
            "title" => "Transfer Failed",
            "message" => $desc
        ];
    }
    unset($_SESSION["amount"]);
    unset($_SESSION["transfer_fee"]);
    unset($_SESSION["account_number"]);
    unset($_SESSION["transfer_enquiry_id"]);
    unset($_SESSION["bank_code"]);
    unset($_SESSION["bank_name"]);
    unset($_SESSION["account_name"]);
    unset($_SESSION["narration"]);

    if (isset($_POST['is_ajax'])) {
        echo json_encode($_SESSION["transfer_result"]);
        unset($_SESSION["transfer_result"]);
        exit();
    }

    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit();
}

if (isset($_POST["verify-bank"])) {
    if (!$withdrawal_eligible) {
        unset($_SESSION["amount"], $_SESSION["transfer_fee"], $_SESSION["account_number"], $_SESSION["transfer_enquiry_id"], $_SESSION["bank_code"], $_SESSION["bank_name"], $_SESSION["account_name"], $_SESSION["narration"]);
        $_SESSION["product_purchase_response"] = bc_withdrawal_ineligible_message($withdrawal_eligibility);
        header("Location: " . $_SERVER["REQUEST_URI"]);
        exit();
    }
    $purchase_method = "web";
    $action_function = 3;

    $bank_code = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["bank-code"]))));
    $amount = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9.]+/", "", trim(strip_tags($_POST["amount"]))));
    $account_number = mysqli_real_escape_string($connection_server, preg_replace("/[^0-9.]+/", "", trim(strip_tags($_POST["account-number"]))));
    $narration = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["narration"])));

    include("func/bank-transfer.php");
    $json_response_decode = json_decode($json_response_encode, true);
    if (($json_response_decode["status"] ?? "") == "success") {
        $_SESSION["amount"] = $amount;
        $_SESSION["transfer_fee"] = $json_response_decode["transfer_fee"];
        $_SESSION["account_number"] = $account_number;
        $_SESSION["transfer_enquiry_id"] = $json_response_decode["enquiry_id"];
        $_SESSION["bank_code"] = $json_response_decode["bank_code"] ?? $bank_code;
        $_SESSION["bank_name"] = $json_response_decode["bank_name"];

        // Fallback to AJAX-resolved name if server-side resolution returned empty
        $customer_name = $json_response_decode["customer_name"] ?? "";
        if (empty($customer_name) && !empty($_POST["resolved-account-name"])) {
            $customer_name = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["resolved-account-name"])));
        }

        $_SESSION["account_name"] = $customer_name;
        $_SESSION["narration"] = $json_response_decode["narration"];
    }

    if (($json_response_decode["status"] ?? "") == "failed") {
        $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
    }
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit();
}

// Handle OTP Sending
if (isset($_POST["send_otp"])) {
    require_once __DIR__.'/../func/bc-feature-email-otp.php';
    header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
    if (!$withdrawal_eligible) {
        echo json_encode(['status' => 'error', 'message' => bc_withdrawal_ineligible_message($withdrawal_eligibility)]);
        exit;
    }
    echo json_encode(bc_feature_email_otp($get_logged_user_details,'withdrawal'));exit;
}

// Handle AJAX Beneficiary Deletion
if (isset($_POST["delete_beneficiary"])) {
    $ben_id = (int)$_POST["delete_beneficiary"];
    $u_name = mysqli_real_escape_string($connection_server, $get_logged_user_details['username']);
    $v_id = $get_logged_user_details['vendor_id'];

    $delete = mysqli_query($connection_server, "DELETE FROM sas_withdrawal_beneficiaries WHERE id='$ben_id' AND vendor_id='$v_id' AND username='$u_name'");
    if ($delete) {
        echo json_encode(['status' => 'success', 'message' => 'Beneficiary deleted']);
    } else {
        echo json_encode(['status' => 'failed', 'message' => 'Failed to delete beneficiary']);
    }
    exit();
}

// Handle AJAX Account Resolution
if (isset($_POST["resolve_account"])) {
    if (!$withdrawal_eligible) {
        echo json_encode(['status' => 'failed', 'message' => bc_withdrawal_ineligible_message($withdrawal_eligibility)]);
        exit();
    }
    $bank_code = mysqli_real_escape_string($connection_server, trim($_POST["bank_code"]));
    $account_number = mysqli_real_escape_string($connection_server, trim($_POST["account_number"]));

    $log = function($m) {};

    if (strlen($account_number) == 10 && !empty($bank_code)) {
        $vid = $get_logged_user_details["vendor_id"];
        $select_v = mysqli_query($connection_server, "SELECT payout_provider FROM sas_vendors WHERE id='$vid' LIMIT 1");
        $rv = mysqli_fetch_assoc($select_v);
        $payout_provider = $rv['payout_provider'] ?? '';
        $log("Provider: $payout_provider");

        if ($payout_provider == 'payhub') {
            $raw = payhubResolveBank($account_number, $bank_code, $vid);
            $log("PayHub RAW: " . json_encode($raw));
            if (($raw['status'] ?? '') == 'success' && !empty($raw['account_name'])) {
                echo json_encode([
                    'status' => 'success',
                    'account_name' => $raw['account_name'],
                    'mapped_bank_code' => $raw['mapped_bank_code'] ?? $bank_code
                ]);
            } else {
                echo json_encode(['status' => 'failed', 'message' => $raw['message'] ?? 'Account name not found']);
            }
        } else if ($payout_provider == 'paystack') {
            $raw = paystackResolveAccount($account_number, $bank_code, $vid);
            $log("Paystack RAW: " . json_encode($raw));
            if (($raw['status'] ?? '') == 'success' && !empty($raw['account_name'])) {
                echo json_encode([
                    'status' => 'success',
                    'account_name' => $raw['account_name'],
                    'mapped_bank_code' => $raw['mapped_bank_code'] ?? $bank_code
                ]);
            } else {
                echo json_encode(['status' => 'failed', 'message' => $raw['message'] ?? 'Account name not found']);
            }
        } else {
            $log("Error: Payout provider '$payout_provider' not configured");
            echo json_encode(['status' => 'failed', 'message' => 'Payout provider not configured']);
        }
    } else {
        echo json_encode(['status' => 'failed', 'message' => 'Invalid account details']);
    }
    exit();
}

if (isset($_POST["reset-bank"])) {
    unset($_SESSION["amount"]);
    unset($_SESSION["transfer_fee"]);
    unset($_SESSION["account_number"]);
    unset($_SESSION["transfer_enquiry_id"]);
    unset($_SESSION["bank_code"]);
    unset($_SESSION["bank_name"]);
    unset($_SESSION["account_name"]);
    unset($_SESSION["narration"]);
    header("Location: " . $_SERVER["REQUEST_URI"]);
}

?>
<?php
// Plate app shell: one shared chrome for the signed-in console.
include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("Withdraw Funds | " . ($get_all_site_details["site_title"]));
?>
<style data-pkx="page-redesign">
/* SendFund — modern fintech redesign (2026-11): hero, step pills and a
   search-as-you-type bank picker (the bank list ships with the page, so
   results are instant; picking one fills the hidden bank-code field). */
.sf-shell{border-radius:26px!important;box-shadow:0 24px 48px -24px rgba(2,6,23,.35)!important}
.sf-hero{display:flex;align-items:center;gap:18px;flex-wrap:wrap;padding:26px 28px;color:#fff;
    background:radial-gradient(600px 220px at 85% -10%,color-mix(in srgb,var(--brand) 55%,transparent),transparent 60%),linear-gradient(135deg,#0b1220,#101c33 55%,color-mix(in srgb,var(--brand-dark) 55%,#0b1220))}
.sf-hero__icon{width:58px;height:58px;border-radius:18px;background:rgba(255,255,255,.1);border:1px solid rgba(255,255,255,.18);display:grid;place-items:center;font-size:1.5rem;flex:0 0 auto}
.sf-hero__text{flex:1 1 220px}
.sf-hero__text h4{margin:0;font-weight:900;letter-spacing:-.01em}
.sf-hero__text p{margin:2px 0 0;opacity:.72;font-size:.86rem}
.sf-hero__bal{background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.16);border-radius:16px;padding:10px 16px;text-align:right}
.sf-hero__bal small{display:block;font-size:.64rem;font-weight:800;letter-spacing:.1em;text-transform:uppercase;opacity:.65}
.sf-hero__bal b{font-size:1.12rem}
.sf-steps{display:flex;gap:8px;padding:16px 28px 0;flex-wrap:wrap}
.sf-steps span{display:inline-flex;align-items:center;gap:7px;font-size:.76rem;font-weight:800;letter-spacing:.03em;border-radius:999px;padding:.45rem .95rem;background:var(--wash,#f1f5f9);color:var(--muted,#64748b);border:1px solid var(--line,#e2e8f0)}
.sf-steps span.on{background:var(--brand);border-color:var(--brand);color:#fff}
.sf-steps span.done{background:#e8f9ee;border-color:#bbe7c6;color:#15803d}
.pk-app__wrap .modern-input{border-radius:14px!important;padding:.8rem 1rem;font-weight:600}
.sf-bank{position:relative}
.sf-bank__box{position:relative}
.sf-bank__box>i{position:absolute;left:16px;top:50%;transform:translateY(-50%);color:var(--muted,#64748b);z-index:2}
.sf-bank__box .modern-input{padding-left:2.7rem!important}
.sf-bank__results{position:absolute;left:0;right:0;top:100%;margin-top:8px;background:var(--surface,#fff);border:1px solid var(--line,#e2e8f0);border-radius:18px;box-shadow:0 24px 44px -18px rgba(2,6,23,.35);overflow:hidden;z-index:50;max-height:330px;overflow-y:auto}
.sf-bank__item{display:flex;align-items:center;gap:12px;width:100%;text-align:left;background:none;border:0;border-bottom:1px solid var(--line,#eef2f7);padding:12px 16px;cursor:pointer;color:var(--ink,#0f172a)}
.sf-bank__item:last-child{border-bottom:0}
.sf-bank__item:hover,.sf-bank__item.is-active{background:color-mix(in srgb,var(--brand) 8%,#fff)}
.sf-bank__item>i{margin-left:auto;color:var(--muted,#94a3b8)}
.sf-bank__mark{width:38px;height:38px;border-radius:12px;background:color-mix(in srgb,var(--brand) 12%,#fff);color:var(--brand);display:grid;place-items:center;font-weight:900;flex:0 0 auto}
.sf-bank__meta{display:flex;flex-direction:column;line-height:1.25;min-width:0}
.sf-bank__meta b{font-size:.9rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.sf-bank__meta small{color:var(--muted,#64748b);font-size:.72rem}
.sf-bank__empty{padding:16px;color:var(--muted,#64748b);font-size:.88rem}
.sf-shell .btn-lg{border-radius:14px;font-weight:800;letter-spacing:.01em}
.sf-shell .form-label.text-uppercase{letter-spacing:.07em;font-size:.72rem}
.sf-shell .alert{border-radius:16px}
</style>

<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "WITHDRAW FUNDS", "crumb" => "Home / Withdraw Funds")); ?><!-- End Page Title -->
<?php
// Transfer outcome flashed by the non-AJAX transfer/verify redirects above.
// It used to never be read into the variable the result script below expects,
// so the outcome modal never appeared and the flash was never cleared.
// Read it once here and clear it.
$sf_result = $_SESSION["transfer_result"] ?? null;
if ($sf_result !== null) unset($_SESSION["transfer_result"]);
?>

    <section class="section dashboard">
        <?php include("../func/service-header.php"); ?>

        <div class="row justify-content-center">
            <div class="col-lg-7">
                <div class="card sf-shell shadow-sm border-0 rounded-4 overflow-hidden mb-4">
                    <div class="sf-hero">
                        <div class="sf-hero__icon"><i class="bi bi-bank"></i></div>
                        <div class="sf-hero__text">
                            <h4>Request Withdrawal</h4>
                            <p>Move funds from your wallet to any local bank account instantly.</p>
                        </div>
                        <?php if (isset($get_logged_user_details['balance'])) { ?>
                        <div class="sf-hero__bal"><small>Wallet balance</small><b>&#8358;<?php echo number_format((float)$get_logged_user_details['balance'], 2); ?></b></div>
                        <?php } ?>
                    </div>
                    <?php if ($withdrawal_eligible) { ?>
                    <div class="sf-steps">
                        <span class="<?php echo isset($_SESSION["transfer_enquiry_id"]) ? 'done' : 'on'; ?>"><i class="bi bi-1-circle"></i> Verify account</span>
                        <span class="<?php echo isset($_SESSION["transfer_enquiry_id"]) ? 'on' : ''; ?>"><i class="bi bi-2-circle"></i> Confirm &amp; send</span>
                    </div>
                    <?php } ?>
                    <div class="card-body p-4 p-md-5 pt-2">
                    <?php
                    // Prevent default footer modal from showing if we have a transfer result
                    if ($sf_result !== null) unset($_SESSION["product_purchase_response"]);

                    if (isset($_SESSION["product_purchase_response"])) { ?>
                        <div class="alert alert-info alert-dismissible fade show rounded-3 mb-4" role="alert">
                            <i class="bi bi-info-circle me-2"></i>
                            <?php echo htmlspecialchars($_SESSION["product_purchase_response"], ENT_QUOTES, 'UTF-8'); ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    <?php unset($_SESSION["product_purchase_response"]); } ?>

                    <?php if (!$withdrawal_eligible) {
                        $el_amt = (float)$withdrawal_eligibility['tx_amount'];
                        $el_min_amt = (float)$withdrawal_eligibility['min_tx_amount'];
                        $el_rem_amt = (float)$withdrawal_eligibility['remaining_amount'];
                        $el_amt_pct = (int)$withdrawal_eligibility['amount_percent'];
                        $el_amt_met = !empty($withdrawal_eligibility['amount_met']);

                        $el_cnt = (int)$withdrawal_eligibility['tx_count'];
                        $el_min_cnt = (int)$withdrawal_eligibility['min_tx_count'];
                        $el_rem_cnt = (int)$withdrawal_eligibility['remaining_count'];
                        $el_cnt_pct = (int)$withdrawal_eligibility['count_percent'];
                        $el_cnt_met = !empty($withdrawal_eligibility['count_met']);

                        $el_overall_pct = (int)$withdrawal_eligibility['overall_percent'];
                    ?>
                        <div id="withdrawal-eligibility-panel" class="py-2">
                            <div class="alert alert-warning border-0 rounded-4 p-4 mb-4">
                                <div class="d-flex align-items-start gap-3">
                                    <div class="bg-warning bg-opacity-25 text-warning-emphasis rounded-circle d-flex align-items-center justify-content-center flex-shrink-0" style="width: 48px; height: 48px;">
                                        <i class="bi bi-shield-lock-fill fs-4"></i>
                                    </div>
                                    <div>
                                        <h5 class="fw-bold mb-1 text-dark">Withdrawal Eligibility Required</h5>
                                        <p class="small text-muted mb-0">
                                            To unlock bank withdrawals, you must complete both
                                            <?php if ($el_min_amt > 0) { ?>at least <strong>₦<?php echo number_format($el_min_amt, 2); ?></strong> in cumulative qualifying transactions<?php } ?>
                                            <?php if ($el_min_amt > 0 && $el_min_cnt > 0) { ?> and <?php } ?>
                                            <?php if ($el_min_cnt > 0) { ?>at least <strong><?php echo number_format($el_min_cnt); ?> separate completed transactions</strong><?php } ?>.
                                            Wallet deposits, refunds, and transfers do not count toward eligibility.
                                        </p>
                                    </div>
                                </div>
                            </div>

                            <div class="row g-3 mb-4">
                                <div class="col-sm-4">
                                    <div class="p-3 bg-light rounded-4 border text-center h-100">
                                        <small class="text-muted text-uppercase fw-bold d-block mb-1" style="font-size: 10px;">Completed Volume</small>
                                        <span class="h6 fw-bold text-dark mb-0">₦<?php echo number_format($el_amt, 2); ?></span>
                                        <small class="text-muted d-block mt-1">of ₦<?php echo number_format($el_min_amt, 2); ?></small>
                                    </div>
                                </div>
                                <div class="col-sm-4">
                                    <div class="p-3 bg-light rounded-4 border text-center h-100">
                                        <small class="text-muted text-uppercase fw-bold d-block mb-1" style="font-size: 10px;">Completed Count</small>
                                        <span class="h6 fw-bold text-dark mb-0"><?php echo number_format($el_cnt); ?> txns</span>
                                        <small class="text-muted d-block mt-1">of <?php echo number_format($el_min_cnt); ?> required</small>
                                    </div>
                                </div>
                                <div class="col-sm-4">
                                    <div class="p-3 bg-light rounded-4 border text-center h-100">
                                        <small class="text-muted text-uppercase fw-bold d-block mb-1" style="font-size: 10px;">Overall Progress</small>
                                        <span class="h6 fw-bold text-primary mb-0"><?php echo $el_overall_pct; ?>%</span>
                                        <small class="text-muted d-block mt-1">Toward unlock</small>
                                    </div>
                                </div>
                            </div>

                            <?php if ($el_min_amt > 0) { ?>
                            <div class="p-3 rounded-4 border mb-3 bg-white">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="small fw-bold text-dark"><i class="bi bi-cash-stack me-2 text-primary"></i>Transaction Volume Threshold</span>
                                    <span class="badge <?php echo $el_amt_met ? 'bg-success' : 'bg-primary'; ?> rounded-pill"><?php echo $el_amt_pct; ?>%</span>
                                </div>
                                <div class="progress bg-light mb-2" style="height: 10px; border-radius: 999px;" role="progressbar" aria-label="Transaction volume eligibility progress" aria-valuenow="<?php echo $el_amt_pct; ?>" aria-valuemin="0" aria-valuemax="100">
                                    <div class="progress-bar <?php echo $el_amt_met ? 'bg-success' : 'bg-primary'; ?>" style="width: <?php echo $el_amt_pct; ?>%;"></div>
                                </div>
                                <div class="d-flex justify-content-between small text-muted">
                                    <span>₦<?php echo number_format($el_amt, 2); ?> / ₦<?php echo number_format($el_min_amt, 2); ?></span>
                                    <span><?php echo $el_amt_met ? 'Volume threshold met' : ('₦' . number_format($el_rem_amt, 2) . ' remaining'); ?></span>
                                </div>
                            </div>
                            <?php } ?>

                            <?php if ($el_min_cnt > 0) { ?>
                            <div class="p-3 rounded-4 border mb-4 bg-white">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="small fw-bold text-dark"><i class="bi bi-repeat me-2 text-info"></i>Transaction Count Threshold</span>
                                    <span class="badge <?php echo $el_cnt_met ? 'bg-success' : 'bg-info text-dark'; ?> rounded-pill"><?php echo $el_cnt_pct; ?>%</span>
                                </div>
                                <div class="progress bg-light mb-2" style="height: 10px; border-radius: 999px;" role="progressbar" aria-label="Transaction count eligibility progress" aria-valuenow="<?php echo $el_cnt_pct; ?>" aria-valuemin="0" aria-valuemax="100">
                                    <div class="progress-bar <?php echo $el_cnt_met ? 'bg-success' : 'bg-info'; ?>" style="width: <?php echo $el_cnt_pct; ?>%;"></div>
                                </div>
                                <div class="d-flex justify-content-between small text-muted">
                                    <span><?php echo number_format($el_cnt); ?> / <?php echo number_format($el_min_cnt); ?> transactions</span>
                                    <span><?php echo $el_cnt_met ? 'Count threshold met' : (number_format($el_rem_cnt) . ' more transaction(s) needed'); ?></span>
                                </div>
                            </div>
                            <?php } ?>

                            <div class="d-flex flex-wrap gap-2">
                                <a href="Dashboard.php" class="btn btn-primary rounded-pill fw-bold px-4">
                                    <i class="bi bi-grid me-2"></i>Back to Dashboard
                                </a>
                                <a href="Transactions.php" class="btn btn-outline-secondary rounded-pill fw-bold px-4">
                                    <i class="bi bi-receipt me-2"></i>View Transactions
                                </a>
                            </div>
                        </div>
                    <?php } else {
                        if ((float)$withdrawal_eligibility['min_tx_amount'] > 0 || (int)$withdrawal_eligibility['min_tx_count'] > 0) { ?>
                        <div id="withdrawal-eligibility-unlocked" class="alert alert-success border-0 rounded-4 py-2 px-3 mb-4 small d-flex align-items-center justify-content-between flex-wrap gap-2">
                            <span><i class="bi bi-check-circle-fill me-2"></i><strong>Withdrawal Unlocked:</strong> <?php echo number_format((int)$withdrawal_eligibility['tx_count']); ?> completed transactions (₦<?php echo number_format((float)$withdrawal_eligibility['tx_amount'], 2); ?>) verified.</span>
                        </div>
                    <?php }
                    if (!isset($_SESSION["transfer_enquiry_id"])) {
                        $u_name = $get_logged_user_details['username'];
                        $v_id = $get_logged_user_details['vendor_id'];
                        $get_beneficiaries = mysqli_query($connection_server, "SELECT * FROM sas_withdrawal_beneficiaries WHERE vendor_id='$v_id' AND username='$u_name' ORDER BY id DESC LIMIT 4");
                        if ($get_beneficiaries && mysqli_num_rows($get_beneficiaries) > 0) {
                        ?>
                        <div class="mb-4">
                            <label class="form-label small fw-bold text-muted text-uppercase mb-2"><i class="bi bi-people me-2"></i>Saved Accounts (Max 4)</label>
                            <div class="list-group list-group-flush rounded-4 overflow-hidden border">
                                <?php while($ben = mysqli_fetch_assoc($get_beneficiaries)) { ?>
                                <div class="list-group-item list-group-item-action d-flex align-items-center justify-content-between p-0 border-0 border-bottom last-border-0" id="ben-row-<?php echo $ben['id']; ?>">
                                    <div class="d-flex align-items-center gap-3 overflow-hidden a-cursor p-3 w-100" onclick="fillBeneficiary(<?php echo htmlspecialchars(json_encode($ben), ENT_QUOTES, 'UTF-8'); ?>)">
                                        <div class="bg-primary bg-opacity-10 text-primary rounded-circle d-flex align-items-center justify-content-center flex-shrink-0" style="width: 40px; height: 40px;">
                                            <i class="bi bi-bank2"></i>
                                        </div>
                                        <div class="text-truncate">
                                            <h6 class="fw-bold text-dark mb-0 small text-truncate"><?php echo strtoupper($ben['account_name']); ?></h6>
                                            <small class="text-muted" style="font-size: 11px;"><?php echo $ben['bank_name']; ?> • <?php echo $ben['account_number']; ?></small>
                                        </div>
                                    </div>
                                    <div class="p-2 pe-3">
                                        <button type="button" class="btn btn-sm text-danger shadow-none" onclick="event.stopPropagation(); deleteBeneficiary(<?php echo $ben['id']; ?>, this)">
                                            <i class="bi bi-trash3 fs-5"></i>
                                        </button>
                                    </div>
                                </div>
                                <?php } ?>
                            </div>
                        </div>
                        <style>.last-border-0:last-child { border-bottom: 0 !important; }</style>
                        <?php } ?>

                        <form method="post" action=""><?php echo bc_csrf_field(); ?>
                            <div class="mb-4 sf-bank">
                                <label class="form-label small fw-bold text-muted text-uppercase mb-2" for="bank-search"><i class="bi bi-building me-2"></i>Select Bank</label>
                                <div class="sf-bank__box">
                                    <i class="bi bi-search"></i>
                                    <input id="bank-search" type="text" class="form-control form-control-lg modern-input" placeholder="Start typing bank name..." autocomplete="off" role="combobox" aria-expanded="false" aria-controls="bank-results" aria-autocomplete="list" />
                                </div>
                                <div id="bank-results" class="sf-bank__results" role="listbox" hidden></div>
                                <input id="bank-code" name="bank-code" type="hidden" value="" />
                                <small class="text-muted d-block mt-2"><i class="bi bi-lightning-charge me-1"></i>Banks appear as you type — tap a result to select it.</small>
                            </div>

                            <div class="mb-4">
                                <label class="form-label small fw-bold text-muted text-uppercase mb-2"><i class="bi bi-hash me-2"></i>Account Number</label>
                                <input id="account-number" name="account-number" type="text" pattern="[0-9]{10}" maxlength="10" placeholder="0123456789" class="form-control form-control-lg modern-input" required />
                            </div>

                            <?php $min_with_amount = (float)($select_vendor_table['min_withdrawal_amount'] ?? getSuperAdminOption('default_min_withdrawal', 1000)); ?>
                            <div class="mb-4">
                                <label class="form-label small fw-bold text-muted text-uppercase mb-2"><i class="bi bi-wallet2 me-2"></i>Amount (NGN) <span class="ms-2 text-primary">(Min: <?php echo number_format($min_with_amount); ?>)</span></label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light border-0 fw-bold fs-5 pe-2 rounded-start-3" style="border-radius: 0.75rem 0 0 0.75rem !important;">₦</span>
                                    <input name="amount" type="number" min="<?php echo $min_with_amount; ?>" placeholder="<?php echo number_format($min_with_amount, 0); ?>" class="form-control form-control-lg modern-input" style="border-radius: 0 0.75rem 0.75rem 0 !important;" required />
                                </div>
                            </div>

                            <div class="mb-4 pb-2">
                                <label class="form-label small fw-bold text-muted text-uppercase mb-2"><i class="bi bi-chat-left-dots me-2"></i>Narration</label>
                                <input name="narration" type="text" placeholder="e.g Savings, Rent, Data Gifting..." class="form-control form-control-lg modern-input" required />
                            </div>

                            <input type="hidden" id="resolved-account-name" name="resolved-account-name" value="" />
                            <input type="hidden" id="resolved-bank-code" name="resolved-bank-code" value="" />

                            <button name="verify-bank" type="submit" class="btn btn-primary btn-lg w-100 rounded-pill fw-bold py-3 shadow-sm transition-all hover-up">
                                <i class="bi bi-shield-check me-2"></i> VERIFY ACCOUNT
                            </button>
                        </form>
                    <?php } else { ?>
                        <div class="text-center mb-4">
                            <div class="bg-primary bg-opacity-10 rounded-4 p-4 text-start border border-primary border-opacity-25">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <div class="w-100">
                                        <small class="text-muted text-uppercase fw-bold ls-1 d-block mb-1" style="font-size: 10px;">Recipient Account Name</small>
                                        <h4 class="fw-bold text-primary mb-2"><?php echo strtoupper($_SESSION["account_name"] ?? "RECIPIENT"); ?></h4>
                                        <div class="bg-white d-inline-block px-3 py-1 rounded-pill shadow-sm border">
                                            <span class="small fw-bold text-dark"><?php echo ($_SESSION["bank_name"] ?? "BANK"); ?> • <?php echo ($_SESSION["account_number"] ?? "0000000000"); ?></span>
                                        </div>
                                    </div>
                                    <div class="bg-white rounded-circle p-3 shadow-sm d-none d-md-flex">
                                        <i class="bi bi-person-check-fill text-primary fs-2"></i>
                                    </div>
                                </div>

                                <div class="row g-3">
                                    <div class="col-6">
                                        <div class="bg-white bg-opacity-50 p-3 rounded-3 border">
                                            <small class="text-muted d-block mb-1 fw-bold text-uppercase" style="font-size: 9px;">Withdrawal Amount</small>
                                            <span class="h6 fw-bold mb-0">₦<?php echo number_format($_SESSION["amount"], 2); ?></span>
                                        </div>
                                    </div>
                                    <div class="col-6">
                                        <div class="bg-white bg-opacity-50 p-3 rounded-3 border">
                                            <small class="text-muted d-block mb-1 fw-bold text-uppercase" style="font-size: 9px;">Processing Fee</small>
                                            <span class="h6 fw-bold mb-0">₦<?php echo number_format($_SESSION["transfer_fee"], 2); ?></span>
                                        </div>
                                    </div>
                                </div>

                                <div class="mt-3 pt-3 border-top border-primary border-opacity-10 d-flex justify-content-between align-items-center">
                                    <span class="small fw-bold text-muted text-uppercase">Total Debit</span>
                                    <span class="h4 fw-bold text-success mb-0">₦<?php echo number_format(floatval($_SESSION["amount"]) + floatval($_SESSION["transfer_fee"]), 2); ?></span>
                                </div>
                            </div>
                        </div>

                        <form method="post" action="" onsubmit="event.preventDefault(); handleTransferSubmit(this);"><?php echo bc_csrf_field(); ?>
                            <input type="hidden" name="process-transfer" value="1" />
                            <input type="hidden" name="overwrite_id" id="overwrite_id" value="0" />
                            <input type="hidden" name="is_ajax" value="1" />
                            <div class="mb-4">
                                <label class="form-label small fw-bold text-muted text-uppercase mb-2"><i class="bi bi-shield-lock me-2"></i>Transaction PIN</label>
                                <input type="password" name="pin" class="form-control form-control-lg modern-input text-center" maxlength="4" placeholder="****" inputmode="numeric" style="letter-spacing: 10px; font-size: 24px;" required />
                            </div>

                            <div class="mb-4">
                                <label class="form-label small fw-bold text-muted text-uppercase mb-2"><i class="bi bi-envelope-at me-2"></i>Email OTP Verification</label>
                                <div class="input-group">
                                    <input type="text" name="otp" class="form-control form-control-lg modern-input" style="border-radius: 0.75rem 0 0 0.75rem !important;" placeholder="Enter 6-digit code" required />
                                    <button type="button" class="btn btn-dark px-4 fw-bold" style="border-radius: 0 0.75rem 0.75rem 0 !important;" data-feature-otp="withdrawal" data-otp-endpoint="SendFund.php" data-csrf="<?php echo htmlspecialchars(bc_generate_csrf_token(),ENT_QUOTES,'UTF-8'); ?>">GET CODE</button>
                                </div>
                                <small class="text-muted mt-2 d-block"><i class="bi bi-info-circle me-1"></i> Check your registered email for the code.</small>
                            </div>
                            <?php if (($get_logged_user_details['two_factor_type'] ?? 'none') === 'totp'): ?>
                            <div class="mb-4">
                                <label class="form-label small fw-bold text-muted text-uppercase mb-2"><i class="bi bi-phone me-2"></i>Authenticator Code</label>
                                <input type="text" name="totp_code" class="form-control form-control-lg modern-input text-center" maxlength="6" placeholder="6-digit code" inputmode="numeric" required />
                                <small class="text-muted mt-2 d-block">Enter the code from your authenticator app.</small>
                            </div>
                            <?php endif; ?>


                            <div class="form-check form-switch mb-4">
                                <input class="form-check-input" type="checkbox" name="save-beneficiary" id="save-beneficiary" checked>
                                <label class="form-check-label small fw-bold text-muted" for="save-beneficiary">SAVE AS BENEFICIARY</label>
                            </div>

                            <button id="btn-complete-transfer" name="initiate-transfer" type="submit" class="btn btn-primary btn-lg w-100 rounded-pill fw-bold py-3 shadow-sm mb-3">
                                <i class="bi bi-arrow-right-circle me-2"></i> COMPLETE TRANSFER
                            </button>
                        </form>

                        <form method="post" action=""><?php echo bc_csrf_field(); ?>
                            <button name="reset-bank" type="submit" class="btn btn-link text-danger w-100 fw-bold text-decoration-none small">
                                <i class="bi bi-x-circle me-1"></i> Cancel and Change Details
                            </button>
                        </form>
                    <?php } } ?>
                </div>
            </div>
        </div>
    </section>

    <meta name="feature-action-csrf" content="<?php echo htmlspecialchars(bc_generate_csrf_token(),ENT_QUOTES,'UTF-8'); ?>">
    <script src="../asset/bc-feature-action.js" defer></script>
    <?php if ($sf_result !== null) { ?>
<script>
        document.addEventListener('DOMContentLoaded', function() {
            if (typeof Swal === 'undefined') {
                console.error('SweetAlert2 not loaded');
                return;
            }

            const resData = <?php echo json_encode($sf_result); ?>;
            const status = resData.status;
            const title = resData.title;
            const message = resData.message;

            let htmlContent = `<div class="text-center">`;

            if (status === 'success') {
                const details = resData.details || {};
                htmlContent += `
                    <div class="mb-3"><i class="bi bi-check-circle-fill text-success" style="font-size: 3.5rem;"></i></div>
                    <h3 class="fw-bold mb-2">₦${Number(details.amount).toLocaleString(undefined, {minimumFractionDigits: 2})}</h3>
                    <p class="text-muted small mb-4">${message}</p>
                    <div class="bg-light p-3 rounded-4 text-start mb-0 border">
                        <div class="d-flex justify-content-between mb-2 pb-2 border-bottom border-white">
                            <span class="text-muted small">Recipient</span>
                            <span class="fw-bold small text-end">${details.recipient}</span>
                        </div>
                        <div class="d-flex justify-content-between mb-2 pb-2 border-bottom border-white">
                            <span class="text-muted small">Bank</span>
                            <span class="fw-bold small text-end">${details.bank}</span>
                        </div>
                        <div class="d-flex justify-content-between mb-2 pb-2 border-bottom border-white">
                            <span class="text-muted small">Account</span>
                            <span class="fw-bold small text-end">${details.account}</span>
                        </div>
                        <div class="d-flex justify-content-between">
                            <span class="text-muted small">Reference</span>
                            <span class="fw-bold small text-end">${details.ref}</span>
                        </div>
                    </div>
                `;
            } else {
                htmlContent += `
                    <div class="mb-3"><i class="bi bi-exclamation-octagon-fill text-danger" style="font-size: 3.5rem;"></i></div>
                    <h4 class="fw-bold mb-2">${title}</h4>
                    <p class="text-muted mb-0">${message}</p>
                `;
            }

            htmlContent += `</div>`;

            Swal.fire({
                title: '',
                html: htmlContent,
                showConfirmButton: true,
                confirmButtonText: status === 'success' ? 'DONE' : 'TRY AGAIN',
                confirmButtonColor: status === 'success' ? '#28a745' : '#dc3545',
                customClass: {
                    popup: 'rounded-4 border-0 shadow-lg',
                    confirmButton: 'rounded-pill px-5 py-2 fw-bold'
                }
            });
        });
    </script>
    <?php } ?>
<script>
    function fillBeneficiary(data) {
        const bankSelect = document.getElementById('bank-code');
        const accountInput = document.getElementById('account-number');

        if (bankSelect) bankSelect.value = data.bank_code || '';
        const bankSearch = document.getElementById('bank-search');
        if (bankSearch) bankSearch.value = data.bank_name || '';

        if (accountInput) {
            accountInput.value = data.account_number;
            // Trigger verification
            accountInput.dispatchEvent(new Event('input'));
        }

        // Scroll back to top of card
        const hero = document.querySelector('.sf-hero');
        if (hero) hero.scrollIntoView({ behavior: 'smooth' });
    }

    const SAVED_BENEFICIARIES = <?php
        $u_name = $get_logged_user_details['username'];
        $v_id = $get_logged_user_details['vendor_id'];
        $q = mysqli_query($connection_server, "SELECT id, bank_name, account_number, account_name FROM sas_withdrawal_beneficiaries WHERE vendor_id='$v_id' AND username='$u_name' ORDER BY id DESC");
        $bens = [];
        while($r = mysqli_fetch_assoc($q)) $bens[] = $r;
        echo json_encode($bens);
    ?>;

    async function handleTransferSubmit(form) {
        const saveCheck = document.getElementById('save-beneficiary');
        const overwriteInput = document.getElementById('overwrite_id');

        if (saveCheck && saveCheck.checked && SAVED_BENEFICIARIES.length >= 4) {
            // Check if current account is already saved
            const currentAcc = "<?php echo htmlspecialchars($_SESSION['account_number'] ?? '', ENT_QUOTES, 'UTF-8'); ?>";
            const isAlreadySaved = SAVED_BENEFICIARIES.some(b => b.account_number === currentAcc);

            if (!isAlreadySaved) {
                const { value: overwriteId } = await Swal.fire({
                    title: 'Beneficiary Limit Reached',
                    text: 'You can only save up to 4 accounts. Would you like to overwrite an existing one to keep this new one?',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Yes, Overwrite',
                    cancelButtonText: 'No, Just Transfer',
                    input: 'select',
                    inputOptions: SAVED_BENEFICIARIES.reduce((obj, b) => {
                        obj[b.id] = `${b.bank_name} - ${b.account_number} (${b.account_name})`;
                        return obj;
                    }, {}),
                    inputPlaceholder: 'Select account to replace',
                    inputValidator: (value) => {
                        if (!value) return 'You need to select an account to overwrite';
                    }
                });

                if (overwriteId) {
                    overwriteInput.value = overwriteId;
                } else {
                    // User cancelled or chose "No, Just Transfer"
                    saveCheck.checked = false;
                }
            }
        }

        const btn = document.getElementById('btn-complete-transfer');
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>PROCESSING...';
        }

        const formData = new FormData(form);
        fetch('SendFund.php', {
            method: 'POST',
            body: formData
        })
        .then(r => r.json())
        .then(res => {
            let htmlContent = `<div class="text-center">`;

            if (res.status === 'success') {
                const details = res.details || {};
                htmlContent += `
                    <div class="mb-3"><i class="bi bi-check-circle-fill text-success" style="font-size: 3.5rem;"></i></div>
                    <h3 class="fw-bold mb-2">₦${Number(details.amount).toLocaleString(undefined, {minimumFractionDigits: 2})}</h3>
                    <p class="text-muted small mb-4">${res.message}</p>
                    <div class="bg-light p-3 rounded-4 text-start mb-0 border">
                        <div class="d-flex justify-content-between mb-2 pb-2 border-bottom border-white">
                            <span class="text-muted small">Recipient</span>
                            <span class="fw-bold small text-end">${details.recipient}</span>
                        </div>
                        <div class="d-flex justify-content-between mb-2 pb-2 border-bottom border-white">
                            <span class="text-muted small">Bank</span>
                            <span class="fw-bold small text-end">${details.bank}</span>
                        </div>
                        <div class="d-flex justify-content-between mb-2 pb-2 border-bottom border-white">
                            <span class="text-muted small">Account</span>
                            <span class="fw-bold small text-end">${details.account}</span>
                        </div>
                        <div class="d-flex justify-content-between">
                            <span class="text-muted small">Reference</span>
                            <span class="fw-bold small text-end">${details.ref}</span>
                        </div>
                    </div>
                `;
            } else {
                htmlContent += `
                    <div class="mb-3"><i class="bi bi-exclamation-octagon-fill text-danger" style="font-size: 3.5rem;"></i></div>
                    <h4 class="fw-bold mb-2">${res.title}</h4>
                    <p class="text-muted mb-0">${res.message}</p>
                `;
            }

            htmlContent += `</div>`;

            Swal.fire({
                title: '',
                html: htmlContent,
                showConfirmButton: true,
                confirmButtonText: res.status === 'success' ? 'DONE' : 'TRY AGAIN',
                confirmButtonColor: res.status === 'success' ? '#28a745' : '#dc3545',
                allowOutsideClick: false,
                customClass: {
                    popup: 'rounded-4 border-0 shadow-lg',
                    confirmButton: 'rounded-pill px-5 py-2 fw-bold'
                }
            }).then(() => {
                if (res.status === 'success') {
                    window.location.href = 'SendFund.php';
                } else {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-arrow-right-circle me-2"></i> COMPLETE TRANSFER';
                }
            });
        })
        .catch(err => {
            console.error(err);
            Swal.fire('Error', 'A system error occurred. Please check your network.', 'error');
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-arrow-right-circle me-2"></i> COMPLETE TRANSFER';
        });

        return false;
    }

    // Bank search-as-you-type. The full bank list ships with the page (from
    // func/banks.json), so results filter instantly as the user types with no
    // extra request. Picking a result fills the hidden bank-code field the
    // transfer form posts, then account-name resolution runs as before.
    const SF_BANKS = <?php echo json_encode(array_values(array_map(function ($b) { return array('code' => (string)($b['bankCode'] ?? ''), 'name' => (string)($b['bankName'] ?? '')); }, $retrieve_bank_list))); ?>;

    document.addEventListener('DOMContentLoaded', function() {
        const bankSelect = document.getElementById('bank-code');
        const bankSearch = document.getElementById('bank-search');
        const bankResults = document.getElementById('bank-results');
        const accountInput = document.getElementById('account-number');

        let activeIndex = -1;
        let currentMatches = [];

        function closeResults() {
            if (!bankResults) return;
            bankResults.hidden = true;
            bankSearch.setAttribute('aria-expanded', 'false');
            activeIndex = -1;
        }
        function selectBank(bank) {
            bankSelect.value = bank.code;
            bankSearch.value = bank.name;
            closeResults();
            verifyAccount();
        }
        function renderResults(matches) {
            currentMatches = matches;
            if (activeIndex >= matches.length) activeIndex = matches.length - 1;
            if (!matches.length) {
                bankResults.innerHTML = '<div class="sf-bank__empty">No banks found for &ldquo;' + bankSearch.value.replace(/</g, '&lt;') + '&rdquo;</div>';
            } else {
                bankResults.innerHTML = matches.map(function (b, i) {
                    return '<button type="button" class="sf-bank__item' + (i === activeIndex ? ' is-active' : '') + '" role="option" data-idx="' + i + '">' +
                        '<span class="sf-bank__mark">' + b.name.charAt(0) + '</span>' +
                        '<span class="sf-bank__meta"><b>' + b.name.replace(/</g, '&lt;') + '</b><small>Bank code ' + b.code + '</small></span>' +
                        '<i class="bi bi-chevron-right"></i></button>';
                }).join('');
            }
            bankResults.hidden = false;
            bankSearch.setAttribute('aria-expanded', 'true');
        }
        function searchBanks() {
            const q = bankSearch.value.trim().toLowerCase();
            // Typing over a chosen bank invalidates its code: the user must
            // pick from the results, so bank-code can never go stale.
            if (bankSelect.value) {
                const chosen = SF_BANKS.find(function (b) { return b.code === bankSelect.value; });
                if (!chosen || chosen.name.toLowerCase() !== q) bankSelect.value = '';
            }
            if (!q) { activeIndex = -1; renderResults(SF_BANKS.slice(0, 12)); return; }
            const starts = [], contains = [];
            SF_BANKS.forEach(function (b) {
                const n = b.name.toLowerCase();
                if (n.indexOf(q) === 0) starts.push(b);
                else if (n.indexOf(q) !== -1) contains.push(b);
            });
            activeIndex = starts.concat(contains).length ? 0 : -1;
            renderResults(starts.concat(contains).slice(0, 12));
        }

        if (bankSearch && bankSelect && bankResults) {
            bankSearch.addEventListener('input', searchBanks);
            bankSearch.addEventListener('focus', searchBanks);
            bankSearch.addEventListener('keydown', function (e) {
                if (bankResults.hidden) return;
                if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    if (!currentMatches.length) return;
                    activeIndex = (activeIndex + (e.key === 'ArrowDown' ? 1 : -1) + currentMatches.length) % currentMatches.length;
                    renderResults(currentMatches);
                } else if (e.key === 'Enter') {
                    if (currentMatches[activeIndex]) { e.preventDefault(); selectBank(currentMatches[activeIndex]); }
                } else if (e.key === 'Escape') {
                    closeResults();
                }
            });
            bankResults.addEventListener('mousedown', function (e) {
                const item = e.target.closest('.sf-bank__item');
                if (item) selectBank(currentMatches[Number(item.dataset.idx)]);
            });
            document.addEventListener('click', function (e) {
                if (!e.target.closest('.sf-bank')) closeResults();
            });
            const verifyBtn = document.querySelector('button[name="verify-bank"]');
            if (verifyBtn) {
                verifyBtn.closest('form').addEventListener('submit', function (e) {
                    if (!bankSelect.value) {
                        e.preventDefault();
                        bankSearch.focus();
                        searchBanks();
                    }
                });
            }
        }

        let verifyAccount = function () {};
        if (bankSelect && accountInput) {
            const nameStatus = document.createElement('div');
            nameStatus.id = 'account-name-status';
            nameStatus.className = 'small fw-bold mt-1';
            accountInput.parentNode.appendChild(nameStatus);

            let lastVerified = "";
            let resolutionCache = {};
            let debounceTimer;

            verifyAccount = function () {
                const bankCode = bankSelect.value;
                const accountNo = accountInput.value.trim();
                const currentKey = bankCode + accountNo;

                if (bankCode && accountNo.length === 10) {
                    if (lastVerified === currentKey) return;
                    lastVerified = currentKey;

                    if (resolutionCache[currentKey]) {
                        displayAccountName(resolutionCache[currentKey]);
                        return;
                    }

                    nameStatus.innerHTML = '<span class="text-primary"><i class="spinner-border spinner-border-sm me-1"></i> Verifying...</span>';

                    clearTimeout(debounceTimer);
                    debounceTimer = setTimeout(() => {
                        const formData = (typeof bcFeatureActionParams === 'function')
                            ? bcFeatureActionParams()
                            : (() => {
                                const d = new URLSearchParams();
                                const m = document.querySelector('meta[name="feature-action-csrf"]');
                                if (m) d.set('_csrf_token', m.content);
                                return d;
                            })();
                        formData.append('resolve_account', '1');
                        formData.append('bank_code', bankCode);
                        formData.append('account_number', accountNo);

                        fetch('SendFund.php', {
                            method: 'POST',
                            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                            body: formData.toString()
                        })
                        .then(r => r.json())
                        .then(res => {
                            if (res.status === 'success') {
                                resolutionCache[currentKey] = res;
                                displayAccountName(res);
                            } else {
                                const errorMsg = res.message || 'Unable to verify account';
                                nameStatus.innerHTML = `<span class="text-danger animated headShake"><i class="bi bi-exclamation-triangle-fill me-1"></i> ${errorMsg}</span>`;
                            }
                        })
                        .catch(err => {
                            nameStatus.innerHTML = '<span class="text-danger">Error verifying account</span>';
                        });
                    }, 500);
                } else {
                    nameStatus.innerHTML = '';
                }
            };

            function displayAccountName(res) {
                const accountName = (res.account_name || "").toUpperCase();
                if (accountName && !["NULL", "NONE", "N/A", "UNDEFINED"].includes(accountName)) {
                    nameStatus.innerHTML = `<span class="text-success animated fadeIn"><i class="bi bi-check-circle-fill me-1"></i> ${accountName}</span>`;

                    // Populate hidden fields if they exist for fast POST
                    const hn = document.getElementById('resolved-account-name');
                    const hc = document.getElementById('resolved-bank-code');
                    if (hn) hn.value = accountName;
                    if (hc) hc.value = res.mapped_bank_code || bankSelect.value;
                } else {
                    nameStatus.innerHTML = `<span class="text-danger animated headShake"><i class="bi bi-exclamation-triangle-fill me-1"></i> Verification failed: Name not returned</span>`;
                }
            }

            accountInput.addEventListener('input', verifyAccount);
        }
    });

    function deleteBeneficiary(id, btn) {
        if (!confirm('Are you sure you want to delete this saved account?')) return;

        const row = document.getElementById(`ben-row-${id}`);
        if (row) {
            row.style.transition = 'all 0.5s ease';
            row.style.opacity = '0.5';
            row.style.pointerEvents = 'none';
        }

        const formData = (typeof bcFeatureActionParams === 'function')
            ? bcFeatureActionParams()
            : (() => {
                const d = new URLSearchParams();
                const m = document.querySelector('meta[name="feature-action-csrf"]');
                if (m) d.set('_csrf_token', m.content);
                return d;
            })();
        formData.append('delete_beneficiary', id);

        fetch('SendFund.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: formData.toString()
        })
        .then(r => r.json())
        .then(res => {
            if (res.status === 'success') {
                if (row) {
                    row.style.opacity = '0';
                    row.style.transform = 'translateX(20px)';
                    setTimeout(() => {
                        row.remove();
                        // Check if list is empty
                        const list = document.querySelector('.list-group');
                        if (list && list.children.length === 0) {
                            list.closest('.mb-4').remove();
                        }
                    }, 500);
                }
            } else {
                alert(res.message);
                if (row) {
                    row.style.opacity = '1';
                    row.style.pointerEvents = 'auto';
                }
            }
        })
        .catch(err => {
            console.error(err);
            if (row) {
                row.style.opacity = '1';
                row.style.pointerEvents = 'auto';
            }
        });
    }

    </script>
	<?php bc_app_foot(); ?>

<script src="../asset/bc-feature-email-otp.js" defer></script>
