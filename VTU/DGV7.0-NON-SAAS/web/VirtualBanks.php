<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-config.php");
require_once(__DIR__ . "/../func/bc-payment-gateway-settlement.php");

$username = mysqli_real_escape_string($connection_server, $get_logged_user_details["username"]);
$vendor_id = (int)$get_logged_user_details["vendor_id"];

// Check if Virtual Bank is enabled globally or for this vendor
if(!isServiceEnabled('virtual_bank_display', $vendor_id)){
    header("Location: Dashboard.php");
    exit();
}

// Master KYC Compliance Check for Virtual Bank Generation (Always required regardless of global force_kyc for security)
$is_kyc_compliant = ($get_logged_user_details['kyc_status'] == 2);

$payhub_enabled = bc_pg_is_gateway_enabled($connection_server, $vendor_id, 'payhub');
$keys = $payhub_enabled ? getGatewayDetails('payhub', $vendor_id) : [];

// Virtual account generation
$registered_virtual_bank_arr_3 = array();
$user_banks_3 = getUserVirtualBank();
if (is_array($user_banks_3)) {
    foreach ($user_banks_3 as $bank_json) {
        $bank_json = json_decode($bank_json, true);
        array_push($registered_virtual_bank_arr_3, $bank_json["bank_code"]);
    }
}

$server_sync_result = null;
$has_payhub_account = in_array("PayHub", $registered_virtual_bank_arr_3);

if ($payhub_enabled && !$has_payhub_account && !empty($keys['secret_key'])) {
    $last_vb_payhub_sync = $_SESSION['last_vb_payhub_sync'] ?? 0;
    if (time() - $last_vb_payhub_sync >= 60) {
        $_SESSION['last_vb_payhub_sync'] = time();
        $server_sync_result = syncPayhubVirtualAccounts($vendor_id, $get_logged_user_details['email'], false, $username);
        if (!empty($server_sync_result['success'])) {
            $registered_virtual_bank_arr_3 = [];
            $user_banks_3 = getUserVirtualBank();
            if (is_array($user_banks_3)) {
                foreach ($user_banks_3 as $bank_json) {
                    $bank_json = json_decode($bank_json, true);
                    $registered_virtual_bank_arr_3[] = $bank_json["bank_code"];
                }
            }
            $has_payhub_account = in_array("PayHub", $registered_virtual_bank_arr_3);
        }
    }
}

$manual_funding_enabled = isServiceEnabled('manual_funding', $vendor_id);

if(isset($_POST['notify-deposit'])){
    if (function_exists('bc_validate_csrf')) bc_validate_csrf();
    if (!$manual_funding_enabled) {
        $_SESSION["product_purchase_response"] = "Manual bank funding is currently disabled.";
        header("Location: VirtualBanks.php");
        exit();
    }
    $bank_name = mysqli_real_escape_string($connection_server, trim(strip_tags((string)($_POST['bank_name'] ?? ''))));
    $amount = (float)($_POST['amount'] ?? 0);
    $desc = mysqli_real_escape_string($connection_server, trim(strip_tags((string)($_POST['description'] ?? ''))));
    if ($bank_name === '' || !is_finite($amount) || $amount < 100) {
        $_SESSION["product_purchase_response"] = "Enter a valid bank and amount (minimum NGN 100).";
        header("Location: VirtualBanks.php");
        exit();
    }
    $ref = "MDEP-".substr(str_shuffle("ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789"), 0, 10);

    // Insert into submitted_payments
    mysqli_query($connection_server, "INSERT INTO sas_submitted_payments (vendor_id, username, reference, amount, discounted_amount, description, mode, api_website, status) VALUES ('$vendor_id', '$username', '$ref', '$amount', '$amount', 'Manual Deposit: $bank_name. $desc', 'Manual', 'WEB', 2)");

    $_SESSION["product_purchase_response"] = "Deposit notification sent. Please wait for admin approval.";
    header("Location: VirtualBanks.php");
    exit();
}

// Fetch virtual account deposit transactions for Klasha-style transactions table
$va_transactions = [];
$deposit_sql = "SELECT reference, amount, discounted_amount, description, mode, status, date FROM sas_transactions WHERE vendor_id='$vendor_id' AND username='$username' AND (LOWER(COALESCE(type_alternative,'')) LIKE '%credit%' OR LOWER(COALESCE(type_alternative,'')) LIKE '%deposit%' OR LOWER(COALESCE(description,'')) LIKE '%virtual%' OR LOWER(COALESCE(description,'')) LIKE '%wallet funding%' OR LOWER(COALESCE(mode,'')) IN ('monnify','paystack','payvessel','payhub','beewave','flutterwave','klasha','manual')) ORDER BY date DESC LIMIT 50";
$q_va_tx = @mysqli_query($connection_server, $deposit_sql);
if ($q_va_tx) {
    while ($txrow = mysqli_fetch_assoc($q_va_tx)) {
        $va_transactions[] = $txrow;
    }
}

$ngn_balance = (float)($get_logged_user_details['balance'] ?? 0);
$intl_enabled = isServiceEnabled('intl_transfer', $vendor_id);

// Plate app shell: one shared chrome for the signed-in console.
include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("Virtual Accounts | " . ($get_all_site_details["site_title"]));
?>
<style>
    .kl-header {
        display: flex; align-items: center; justify-content: space-between;
        flex-wrap: wrap; gap: 12px; margin-bottom: 18px;
    }
    .kl-title { font-size: 1.15rem; font-weight: 800; color: #0f172a; margin: 0; }
    .kl-sub { font-size: .84rem; color: #64748b; margin: 2px 0 0; }
    .kl-bal-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; margin-bottom: 24px; }
    .kl-bal-card {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 20px;
        box-shadow: 0 4px 16px rgba(15, 23, 42, .04);
    }
    .kl-bal-top { display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px; }
    .kl-bal-cur { display: flex; align-items: center; gap: 10px; font-weight: 700; font-size: .88rem; color: #334155; }
    .kl-flag {
        width: 32px; height: 32px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center;
        font-size: .74rem; font-weight: 800;
    }
    .kl-bal-val { font-size: 1.5rem; font-weight: 800; color: #0f172a; letter-spacing: -.02em; }
    .kl-bal-note { font-size: .76rem; color: #64748b; margin-top: 4px; }

    .kl-va-card {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 18px; padding: 20px;
        height: 100%; display: flex; flex-direction: column; justify-content: space-between; gap: 14px;
        box-shadow: 0 6px 20px rgba(15, 23, 42, .04);
        transition: transform .15s ease, box-shadow .15s ease;
    }
    .kl-va-card:hover { transform: translateY(-2px); box-shadow: 0 12px 26px rgba(15, 23, 42, .07); }
    .kl-va-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
    .kl-va-bank { font-weight: 800; font-size: .92rem; color: #0f172a; }
    .kl-va-gw {
        font-size: .7rem; font-weight: 700; padding: 3px 10px; border-radius: 999px;
        background: #f1f5f9; color: #334155; text-transform: uppercase;
    }
    .kl-va-numbox {
        background: #f8fafc; border: 1px dashed #cbd5e1; border-radius: 12px;
        padding: 12px 14px; display: flex; align-items: center; justify-content: space-between; gap: 10px;
    }
    .kl-va-num {
        font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
        font-size: 1.25rem; font-weight: 800; letter-spacing: .05em; color: #0f172a;
    }
    .kl-tx-card {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 18px;
        box-shadow: 0 6px 20px rgba(15, 23, 42, .04); overflow: hidden; margin-top: 24px;
    }
    .kl-tx-toolbar {
        padding: 16px 20px; border-bottom: 1px solid #e2e8f0;
        display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;
    }
    .kl-tx-table th {
        font-size: .73rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em;
        color: #64748b; background: #f8fafc; padding: 12px 16px; border-bottom: 1px solid #e2e8f0;
    }
    .kl-tx-table td { padding: 13px 16px; border-bottom: 1px solid #f1f5f9; font-size: .85rem; vertical-align: middle; }
    @media (max-width: 992px) { .kl-bal-grid { grid-template-columns: 1fr; } }
</style>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "VIRTUAL ACCOUNT", "crumb" => "Home / Virtual Account")); ?>

    <section class="section">
        <?php if(!$is_kyc_compliant && $get_logged_user_details["kyc_status"] != 1 && isKYCEnforced()): ?>
        <div class="alert alert-warning border-0 rounded-4 shadow-sm mb-4 d-flex align-items-center justify-content-between p-4" style="background: linear-gradient(45deg, #fff3cd, #fff8e1);">
            <div class="d-flex align-items-center">
                <div class="bg-warning bg-opacity-25 text-warning rounded-circle p-3 me-3 shadow-sm">
                    <i class="bi bi-exclamation-triangle-fill fs-3"></i>
                </div>
                <div>
                    <h6 class="fw-bold mb-1 text-dark">Identity Verification Required</h6>
                    <p class="small mb-0 text-muted">Some bank accounts are restricted. Complete your KYC to unlock all virtual bank options.</p>
                </div>
            </div>
            <a href="KYCVerification.php" class="btn btn-warning rounded-pill px-4 fw-bold shadow-sm border-0 text-dark">Start KYC Now</a>
        </div>
        <?php endif; ?>

        <?php if($get_logged_user_details["kyc_status"] == 1): ?>
        <div class="alert alert-warning border-0 rounded-4 shadow-sm mb-4 d-flex align-items-center p-4">
            <div class="bg-warning bg-opacity-10 text-warning rounded-circle p-3 me-3">
                <i class="bi bi-clock-history fs-3"></i>
            </div>
            <div>
                <h6 class="fw-bold mb-1">Verification in Progress</h6>
                <p class="small mb-0 text-muted">Your identity documents are currently being reviewed. We will notify you once approved.</p>
            </div>
        </div>
        <?php endif; ?>

        <!-- Klasha-style Virtual Account Balance Section -->
        <div class="kl-header">
            <div>
                <h5 class="kl-title">Virtual account balance</h5>
                <p class="kl-sub">Fund your wallet by transferring to any dedicated virtual account below — copy details in one click.</p>
            </div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3 fw-bold" onclick="klToggleBalances()" id="klEyeBtn">
                    <i class="bi bi-eye-slash me-1" id="klEyeIcon"></i><span id="klEyeText">Hide balances</span>
                </button>
                <button id="syncBtn" class="btn btn-sm btn-primary rounded-pill px-3 fw-bold" onclick="triggerManualSync()">
                    <i class="bi bi-arrow-repeat me-1"></i> RE-SYNC ACCOUNTS
                </button>
            </div>
        </div>

        <div class="kl-bal-grid">
            <div class="kl-bal-card">
                <div class="kl-bal-top">
                    <div class="kl-bal-cur">
                        <span class="kl-flag" style="background:#ecfdf5;color:#047857;">NG</span>
                        <span>NG Naira</span>
                    </div>
                    <span class="badge bg-success bg-opacity-10 text-success rounded-pill">Active</span>
                </div>
                <div class="kl-bal-val" data-kl-bal="1" data-kl-real="NGN <?php echo number_format($ngn_balance, 2); ?>" data-kl-mask="NGN ••••••">
                    NGN <?php echo number_format($ngn_balance, 2); ?>
                </div>
                <div class="kl-bal-note">Auto-credited via dedicated Nigerian bank virtual accounts</div>
            </div>

            <div class="kl-bal-card">
                <div class="kl-bal-top">
                    <div class="kl-bal-cur">
                        <span class="kl-flag" style="background:#fefce8;color:#a16207;">GH</span>
                        <span>Ghanaian Cedi</span>
                    </div>
                    <span class="badge bg-light text-secondary border rounded-pill">Klasha VA</span>
                </div>
                <div class="kl-bal-val text-muted" data-kl-bal="1" data-kl-real="GHS 0.00" data-kl-mask="GHS ••••••">
                    GHS 0.00
                </div>
                <div class="kl-bal-note">Multi-currency collection account · <a href="IntlTransfer.php" class="text-decoration-none fw-semibold">Request access</a></div>
            </div>

            <div class="kl-bal-card">
                <div class="kl-bal-top">
                    <div class="kl-bal-cur">
                        <span class="kl-flag" style="background:#eff6ff;color:#1d4ed8;">US</span>
                        <span>US Dollar</span>
                    </div>
                    <span class="badge bg-light text-secondary border rounded-pill"><?php echo $intl_enabled ? 'Global Rail' : 'Unavailable'; ?></span>
                </div>
                <div class="kl-bal-val text-muted" data-kl-bal="1" data-kl-real="USD 0.00" data-kl-mask="USD ••••••">
                    USD 0.00
                </div>
                <div class="kl-bal-note">Cross-border &amp; virtual card settlement · <a href="IntlTransfer.php" class="text-decoration-none fw-semibold">Open desk</a></div>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-lg-8">
                <div class="row g-3">
                    <?php
                    $ussd_codes = [
                        "FIRST BANK" => "*894*Amount*{acc}#",
                        "FIDELITY BANK" => "*770*{acc}*Amount#",
                        "GTBANK" => "*737*2*Amount*{acc}#",
                        "ACCESS BANK" => "*901*Amount*{acc}#",
                        "PALMPAY" => "",
                        "OPAY" => "",
                        "WEMA BANK" => "*945*Amount*{acc}#",
                        "GLOBUS BANK" => "*989*Amount*{acc}#",
                        "VFD MICROFINANCE BANK" => "*5037*Amount*{acc}#",
                        "STERLING BANK" => "*822*Amount*{acc}#",
                        "PROVIDUS BANK" => "*601*Amount*{acc}#"
                    ];

                    $get_banks = mysqli_query($connection_server, "SELECT * FROM sas_user_banks WHERE vendor_id='$vendor_id' AND username='$username' AND (status = 1 OR status IS NULL)");
                    $visible_banks = [];
                    if ($get_banks) {
                        while ($bank = mysqli_fetch_assoc($get_banks)) {
                            if (!bc_pg_bank_account_allowed($connection_server, $vendor_id, $bank)) {
                                continue;
                            }
                            $visible_banks[] = $bank;
                        }
                    }
                    if(!empty($visible_banks)){
                        $aggregator_labels = [
                            'payhub'      => 'PayHub',
                            'paystack'    => 'Paystack',
                            'monnify'     => 'Monnify',
                            'payvessel'   => 'Payvessel',
                            'beewave'     => 'BeeWave',
                            'flutterwave' => 'Flutterwave',
                            'klasha'      => 'Klasha',
                        ];
                        foreach($visible_banks as $bank){
                            $bank_name_upper = strtoupper((string)$bank['bank_name']);
                            $acc_num = (string)$bank['account_number'];
                            $acc_name = (string)$bank['account_name'];
                            $gateway_slug = function_exists('bc_pg_infer_bank_gateway')
                                ? bc_pg_infer_bank_gateway($bank)
                                : strtolower(trim((string)($bank['gateway_name'] ?? '')));
                            $aggregator_name = $aggregator_labels[$gateway_slug]
                                ?? ($gateway_slug !== '' ? ucwords(str_replace(['_', '-'], ' ', $gateway_slug)) : 'Virtual');
                            $full_details = "Bank Name: $bank_name_upper\nAccount Number: $acc_num\nAccount Name: $acc_name";
                            $ussd_info = "";
                            foreach($ussd_codes as $name => $code) {
                                if($code !== "" && stripos($bank_name_upper, $name) !== false) {
                                    $formatted_ussd = str_replace("{acc}", $acc_num, $code);
                                    $ussd_info = "<div class='p-2 bg-light rounded-3 small d-flex align-items-center justify-content-between'>
                                        <div><span class='text-muted'>USSD:</span> <strong class='text-primary'>".htmlspecialchars($formatted_ussd, ENT_QUOTES, 'UTF-8')."</strong></div>
                                        <button type='button' class='btn btn-sm btn-link p-0 text-decoration-none fw-bold' onclick='copyToClipboard(".htmlspecialchars(json_encode($formatted_ussd), ENT_QUOTES, 'UTF-8').", this)'>Copy</button>
                                    </div>";
                                    break;
                                }
                            }
                            ?>
                            <div class="col-md-6">
                                <div class="kl-va-card">
                                    <div>
                                        <div class="kl-va-head mb-3">
                                            <span class="kl-va-bank"><i class="bi bi-bank me-1 text-primary"></i><?php echo htmlspecialchars($bank_name_upper, ENT_QUOTES, 'UTF-8'); ?></span>
                                            <span class="kl-va-gw">Aggregator: <?php echo htmlspecialchars($aggregator_name, ENT_QUOTES, 'UTF-8'); ?></span>
                                        </div>

                                        <div class="small text-muted mb-1">Account Number</div>
                                        <div class="kl-va-numbox mb-3">
                                            <span class="kl-va-num" id="acc_<?php echo htmlspecialchars($acc_num, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($acc_num, ENT_QUOTES, 'UTF-8'); ?></span>
                                            <button type="button" class="btn btn-sm btn-primary rounded-pill px-3 fw-bold" onclick="copyToClipboard(<?php echo htmlspecialchars(json_encode($acc_num), ENT_QUOTES, 'UTF-8'); ?>, this)">
                                                <i class="bi bi-clipboard me-1"></i>Copy
                                            </button>
                                        </div>

                                        <div class="small text-muted">Account Name</div>
                                        <div class="fw-bold text-dark mb-2"><?php echo htmlspecialchars($acc_name, ENT_QUOTES, 'UTF-8'); ?></div>
                                        <?php echo $ussd_info; ?>
                                    </div>

                                    <div class="pt-2 border-top d-flex gap-2">
                                        <button type="button" class="btn btn-sm btn-outline-primary w-100 rounded-pill fw-bold" onclick="copyToClipboard(<?php echo htmlspecialchars(json_encode($full_details), ENT_QUOTES, 'UTF-8'); ?>, this)">
                                            <i class="bi bi-files me-1"></i> Copy Full Account Details
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <?php
                        }
                    }else{
                        $no_acct_heading   = "No virtual accounts found";
                        $no_acct_detail    = "Please contact support or ensure your KYC is complete.";
                        $should_auto_reload = false;

                        if ($server_sync_result !== null) {
                            if (!empty($server_sync_result['success'])) {
                                $no_acct_heading = "Accounts detected — refreshing…";
                                $no_acct_detail  = "Your account details were just retrieved. The page will reload automatically.";
                                $should_auto_reload = true;
                            } else {
                                $no_acct_heading = "Account retrieval in progress";
                                $no_acct_detail  = "We attempted to fetch your PayHub virtual account but received: \""
                                    . htmlspecialchars(strip_tags($server_sync_result['message']), ENT_QUOTES, 'UTF-8')
                                    . "\". Please click RE-SYNC ACCOUNTS to try again, or contact support.";
                            }
                        } elseif (!empty($keys['secret_key'])) {
                            $no_acct_heading = "Checking for your accounts…";
                            $no_acct_detail  = "We are looking up your virtual bank account via PayHub. If nothing appears after a few seconds, click RE-SYNC ACCOUNTS.";
                        }
                        ?>
                        <div class="col-12">
                            <div class="card border-0 shadow-sm rounded-4 p-5 text-center">
                                <i class="bi bi-bank2 fs-1 text-primary mb-3 opacity-50"></i>
                                <h5><?php echo $no_acct_heading; ?></h5>
                                <p class="text-muted"><?php echo $no_acct_detail; ?></p>
                                <?php if(!empty($keys['secret_key'])): ?>
                                <button class="btn btn-outline-primary rounded-pill px-4 mt-2" onclick="triggerManualSync()">
                                    <i class="bi bi-arrow-repeat me-1"></i> RE-SYNC ACCOUNTS
                                </button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php
                    }
                    ?>
                </div>

                <!-- Klasha-style Virtual Account Transactions Table -->
                <div class="kl-tx-card">
                    <div class="kl-tx-toolbar">
                        <div>
                            <h6 class="fw-bold mb-0">Transactions</h6>
                            <span class="small text-muted">Virtual account inflows &amp; manual funding notifications</span>
                        </div>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <input type="search" id="klTxSearch" class="form-control form-control-sm" style="min-width:210px;" placeholder="Search reference or description...">
                            <select id="klTxFilter" class="form-select form-select-sm w-auto">
                                <option value="">All statuses</option>
                                <option value="completed">Completed</option>
                                <option value="pending">Pending</option>
                                <option value="failed">Failed</option>
                            </select>
                            <button type="button" class="btn btn-sm btn-outline-secondary fw-bold" onclick="klExportCsv()">
                                <i class="bi bi-download me-1"></i> Export
                            </button>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 kl-tx-table" id="klTxTable">
                            <thead>
                                <tr>
                                    <th>Transaction ID</th>
                                    <th>Channel / Description</th>
                                    <th>Currency</th>
                                    <th>Amount received</th>
                                    <th>Status</th>
                                    <th>Date</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($va_transactions)): ?>
                                    <tr><td colspan="6" class="text-center text-muted py-4">No virtual account funding transactions recorded yet.</td></tr>
                                <?php else: foreach ($va_transactions as $vtx):
                                    $st_code = (int)($vtx['status'] ?? 0);
                                    $st_label = ($st_code === 1) ? 'completed' : (($st_code === 2) ? 'pending' : 'failed');
                                    $st_badge = ($st_code === 1) ? 'bg-success bg-opacity-10 text-success' : (($st_code === 2) ? 'bg-warning bg-opacity-10 text-warning' : 'bg-danger bg-opacity-10 text-danger');
                                    $amt_show = (float)($vtx['discounted_amount'] > 0 ? $vtx['discounted_amount'] : ($vtx['amount'] ?? 0));
                                ?>
                                    <tr data-kl-status="<?php echo $st_label; ?>" data-kl-text="<?php echo htmlspecialchars(strtolower(($vtx['reference'] ?? '') . ' ' . ($vtx['description'] ?? '') . ' ' . ($vtx['mode'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>">
                                        <td class="fw-bold small"><?php echo htmlspecialchars((string)$vtx['reference'], ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td class="small">
                                            <div class="fw-semibold text-dark"><?php echo htmlspecialchars((string)($vtx['mode'] ?: 'Virtual Account'), ENT_QUOTES, 'UTF-8'); ?></div>
                                            <div class="text-muted"><?php echo htmlspecialchars(mb_strimwidth((string)($vtx['description'] ?? ''), 0, 56, '...'), ENT_QUOTES, 'UTF-8'); ?></div>
                                        </td>
                                        <td><span class="badge bg-light text-dark border">NGN</span></td>
                                        <td class="fw-bold">₦<?php echo number_format($amt_show, 2); ?></td>
                                        <td><span class="badge <?php echo $st_badge; ?> text-capitalize"><?php echo $st_label; ?></span></td>
                                        <td class="small text-muted"><?php echo htmlspecialchars((string)$vtx['date'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <?php if ($manual_funding_enabled): ?>
                <div class="card mt-4 p-4 kl-va-card">
                    <h5 class="fw-bold mb-2">Manual Bank Deposit</h5>
                    <p class="text-muted small mb-3">If you made a transfer to our official bank account, please notify us here.</p>
                    <form method="post">
                        <?php if (function_exists('bc_csrf_field')) echo bc_csrf_field(); ?>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">Bank You Paid To</label>
                                <select name="bank_name" class="form-select" required>
                                    <option value="">Select Bank</option>
                                    <?php
                                    $get_admin_banks = mysqli_query($connection_server, "SELECT * FROM sas_admin_payments WHERE vendor_id='$vendor_id'");
                                    while($ab = mysqli_fetch_assoc($get_admin_banks)){
                                        echo "<option value='".htmlspecialchars($ab['bank_name'], ENT_QUOTES, 'UTF-8')."'>".htmlspecialchars($ab['bank_name'].' - '.$ab['account_number'], ENT_QUOTES, 'UTF-8')."</option>";
                                    }
                                    ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Amount Paid</label>
                                <input type="number" name="amount" min="100" step="0.01" class="form-control" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label">Additional Info (Date, Sender Name, etc.)</label>
                                <textarea name="description" class="form-control" rows="2" required></textarea>
                            </div>
                            <div class="col-12">
                                <button type="submit" name="notify-deposit" class="btn btn-primary px-5 rounded-pill">Notify Admin</button>
                            </div>
                        </div>
                    </form>
                </div>
                <?php endif; ?>
            </div>

            <div class="col-lg-4">
                <?php if ($manual_funding_enabled): ?>
                <div class="card p-4 border-0 shadow-sm rounded-4">
                    <h6 class="fw-bold mb-3">Admin Bank Details</h6>
                    <?php
                    $get_admin_banks = mysqli_query($connection_server, "SELECT * FROM sas_admin_payments WHERE vendor_id='$vendor_id'");
                    if(mysqli_num_rows($get_admin_banks) > 0){
                        while($ab = mysqli_fetch_assoc($get_admin_banks)){
                            $ab_full = "Bank: " . $ab['bank_name'] . " | Account: " . $ab['account_number'] . " | Name: " . $ab['account_name'];
                            echo "<div class='mb-3 border-bottom pb-2'>
                                <div class='d-flex justify-content-between align-items-center'>
                                    <span class='fw-bold text-primary'>".htmlspecialchars($ab['bank_name'], ENT_QUOTES, 'UTF-8')."</span>
                                    <button type='button' class='btn btn-sm btn-link p-0 text-decoration-none fw-bold' onclick='copyToClipboard(".htmlspecialchars(json_encode($ab_full), ENT_QUOTES, 'UTF-8').", this)'>Copy</button>
                                </div>
                                <div>Account: <strong>".htmlspecialchars($ab['account_number'], ENT_QUOTES, 'UTF-8')."</strong></div>
                                <div class='small text-muted'>".htmlspecialchars($ab['account_name'], ENT_QUOTES, 'UTF-8')."</div>
                            </div>";
                        }
                    }else{
                        echo "<p class='small text-muted'>No admin bank details configured.</p>";
                    }
                    ?>
                </div>
                <?php endif; ?>

                <div class="card p-4 border-0 shadow-sm rounded-4 mt-4">
                    <h6 class="fw-bold mb-3">Recent Notifications</h6>
                    <div class="table-responsive">
                        <table class="table table-sm small">
                            <thead><tr><th>Ref</th><th>Amount</th><th>Status</th></tr></thead>
                            <tbody>
                                <?php
                                $get_recent = mysqli_query($connection_server, "SELECT * FROM sas_submitted_payments WHERE vendor_id='$vendor_id' AND username='$username' ORDER BY date DESC LIMIT 5");
                                while($rp = mysqli_fetch_assoc($get_recent)){
                                    $st = ($rp['status'] == 1) ? 'text-success' : (($rp['status'] == 3) ? 'text-danger' : 'text-warning');
                                    $st_t = ($rp['status'] == 1) ? 'Approved' : (($rp['status'] == 3) ? 'Declined' : 'Pending');
                                    echo "<tr><td>".htmlspecialchars((string)$rp['reference'], ENT_QUOTES, 'UTF-8')."</td><td>₦".number_format((float)$rp['amount'])."</td><td class='$st'>$st_t</td></tr>";
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <script>
        (function(){
            var key = 'bc_kl_hide_balances';
            function applyKl(hidden){
                document.querySelectorAll('[data-kl-bal="1"]').forEach(function(el){
                    el.textContent = hidden ? el.getAttribute('data-kl-mask') : el.getAttribute('data-kl-real');
                });
                var txt = document.getElementById('klEyeText');
                var ico = document.getElementById('klEyeIcon');
                if (txt) txt.textContent = hidden ? 'Show balances' : 'Hide balances';
                if (ico) ico.className = hidden ? 'bi bi-eye me-1' : 'bi bi-eye-slash me-1';
            }
            window.klToggleBalances = function(){
                var hidden = false;
                try { hidden = localStorage.getItem(key) === '1'; localStorage.setItem(key, hidden ? '0' : '1'); hidden = !hidden; } catch(e){}
                applyKl(hidden);
            };
            try { if (localStorage.getItem(key) === '1') applyKl(true); } catch(e){}

            var searchEl = document.getElementById('klTxSearch');
            var filterEl = document.getElementById('klTxFilter');
            function filterRows(){
                var q = (searchEl ? searchEl.value : '').trim().toLowerCase();
                var st = (filterEl ? filterEl.value : '').trim().toLowerCase();
                document.querySelectorAll('#klTxTable tbody tr[data-kl-status]').forEach(function(tr){
                    var matchQ = !q || (tr.getAttribute('data-kl-text') || '').indexOf(q) !== -1;
                    var matchS = !st || tr.getAttribute('data-kl-status') === st;
                    tr.style.display = (matchQ && matchS) ? '' : 'none';
                });
            }
            if (searchEl) searchEl.addEventListener('input', filterRows);
            if (filterEl) filterEl.addEventListener('change', filterRows);

            window.klExportCsv = function(){
                var rows = [['Transaction ID','Channel / Description','Currency','Amount','Status','Date']];
                document.querySelectorAll('#klTxTable tbody tr[data-kl-status]').forEach(function(tr){
                    if (tr.style.display === 'none') return;
                    var cols = Array.from(tr.querySelectorAll('td')).map(function(td){
                        return '"' + (td.innerText || '').replace(/\s+/g, ' ').trim().replace(/"/g, '""') + '"';
                    });
                    if (cols.length) rows.push(cols);
                });
                var csv = rows.map(function(r){ return r.join(','); }).join('\n');
                var blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
                var a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = 'virtual-account-transactions.csv';
                a.click();
            };
        })();

        function copyToClipboardFallback(text) {
            var textArea = document.createElement("textarea");
            textArea.value = text;
            textArea.style.position = "fixed";
            textArea.style.top = "0";
            textArea.style.left = "0";
            textArea.style.opacity = "0";
            document.body.appendChild(textArea);
            textArea.focus();
            textArea.select();
            var successful = false;
            try {
                successful = document.execCommand('copy');
            } catch (err) {
                console.error('Fallback copy failed', err);
            }
            document.body.removeChild(textArea);
            return successful;
        }

        function showCopyFeedback(text, btn) {
            if (btn) {
                var prev = btn.innerHTML;
                btn.innerHTML = '<i class="bi bi-check2 me-1"></i>Copied!';
                setTimeout(function(){ btn.innerHTML = prev; }, 1600);
            }
            if (window.Swal) {
                Swal.fire({ icon: 'success', title: 'Copied!', text: text, timer: 1600, showConfirmButton: false, toast: true, position: 'top-end' });
            } else {
                alert('Copied to clipboard!');
            }
        }

        function copyToClipboard(text, btn) {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(() => {
                    showCopyFeedback(text, btn);
                }).catch(err => {
                    if (copyToClipboardFallback(text)) {
                        showCopyFeedback(text, btn);
                    } else {
                        alert('Failed to copy: ' + err);
                    }
                });
            } else {
                if (copyToClipboardFallback(text)) {
                    showCopyFeedback(text, btn);
                } else {
                    alert('Clipboard copying is not supported in this browser.');
                }
            }
        }
    </script>

    <script>
        function triggerManualSync() {
            const btn = document.getElementById('syncBtn');
            const originalText = btn.innerHTML;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>SYNCING...';
            btn.disabled = true;

            fetch('ajax-sync-accounts.php?manual=1&source=virtual_banks')
                .then(response => response.json())
                .then(data => {
                    let messages = [];
                    if(data.payhub)    messages.push("PayHub: " + data.payhub.message);
                    if(data.paystack)  messages.push("Paystack: " + data.paystack.message);
                    if(data.monnify)   messages.push("Monnify: " + data.monnify.message);
                    if(data.payvessel) messages.push("Payvessel: " + data.payvessel.message);

                    const anySuccess = ['payhub','paystack','monnify','payvessel']
                        .some(gw => data[gw] && data[gw].status === 'success');

                    Swal.fire({
                        title: anySuccess ? 'Accounts Found!' : 'Sync Result',
                        html: '<div class="text-start small">' + (messages.length ? messages.join('<br>') : 'No updates at this time.') + '</div>',
                        icon: anySuccess ? 'success' : 'info'
                    }).then(() => {
                        window.location.reload();
                    });
                })
                .catch(error => {
                    console.error('Sync error:', error);
                    Swal.fire('Error', 'Failed to communicate with sync server.', 'error');
                })
                .finally(() => {
                    btn.innerHTML = originalText;
                    btn.disabled = false;
                });
        }

        <?php if(empty($server_sync_result['success'])): ?>
        fetch('ajax-sync-accounts.php?source=virtual_banks')
            .then(response => response.json())
            .then(data => {
                const hasNew = ['payhub', 'paystack', 'monnify', 'payvessel']
                    .some(gw => data[gw] && data[gw].status === 'success');
                if (hasNew) {
                    setTimeout(() => { window.location.reload(); }, 1500);
                }
            })
            .catch(err => console.warn('Background sync failed:', err));
        <?php endif; ?>
        <?php if(!empty($should_auto_reload)): ?>
        setTimeout(function() { window.location.reload(); }, 1500);
        <?php endif; ?>
    </script>
	<?php bc_app_foot(); ?>
