<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include("../func/bc-spadmin-config.php");
// Separate vendor signup switch; customer registration control below is unchanged.


// Migration: Create table if not exists (redundant but safe)
mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_global_service_control (
    id INT AUTO_INCREMENT PRIMARY KEY,
    service_name VARCHAR(50) NOT NULL UNIQUE,
    status TINYINT(1) DEFAULT 1
)");

// Migration: Add auto-incrementing id column as primary key to sas_user_banks if missing
$check_user_id = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_user_banks` LIKE 'id'");
if ($check_user_id && mysqli_num_rows($check_user_id) == 0) {
    mysqli_query($connection_server, "ALTER TABLE sas_user_banks ADD COLUMN id INT AUTO_INCREMENT PRIMARY KEY FIRST");
}

// Migration: Add auto-incrementing id column as primary key to sas_vendor_banks if missing
$check_vendor_id = mysqli_query($connection_server, "SHOW COLUMNS FROM `sas_vendor_banks` LIKE 'id'");
if ($check_vendor_id && mysqli_num_rows($check_vendor_id) == 0) {
    mysqli_query($connection_server, "ALTER TABLE sas_vendor_banks ADD COLUMN id INT AUTO_INCREMENT PRIMARY KEY FIRST");
}

// Migration: Re-classify existing bank accounts to correct gateways to prevent bulk override overlap
// 1. PayHub (Bank code is 'PayHub' or reference has PH_ prefix or contains 'payhub')
mysqli_query($connection_server, "UPDATE sas_user_banks SET gateway_name='payhub' WHERE bank_code='PayHub' OR reference LIKE 'PH_%' OR bank_name LIKE '%PAYHUB%'");
mysqli_query($connection_server, "UPDATE sas_vendor_banks SET gateway_name='payhub' WHERE bank_code='PayHub' OR reference LIKE 'PH_%' OR bank_name LIKE '%PAYHUB%'");

// 2. Beewave (reference has hyphen '-' and bank_code is 110072 or name contains BEEWAVE)
mysqli_query($connection_server, "UPDATE sas_user_banks SET gateway_name='beewave' WHERE (reference LIKE '%-%' AND bank_code='110072') OR bank_name LIKE '%BEEWAVE%'");
mysqli_query($connection_server, "UPDATE sas_vendor_banks SET gateway_name='beewave' WHERE (reference LIKE '%-%' AND bank_code='110072') OR bank_name LIKE '%BEEWAVE%'");

// 3. Payvessel (reference has hyphen '-' and bank_code in 101, 120001, or name contains GLOBUS/TITAN/PAYVESSEL)
mysqli_query($connection_server, "UPDATE sas_user_banks SET gateway_name='payvessel' WHERE (reference LIKE '%-%' AND bank_code IN ('101', '120001')) OR bank_name LIKE '%GLOBUS%' OR bank_name LIKE '%TITAN%' OR bank_name LIKE '%PAYVESSEL%'");
mysqli_query($connection_server, "UPDATE sas_vendor_banks SET gateway_name='payvessel' WHERE (reference LIKE '%-%' AND bank_code IN ('101', '120001')) OR bank_name LIKE '%GLOBUS%' OR bank_name LIKE '%TITAN%' OR bank_name LIKE '%PAYVESSEL%'");

// 4. Monnify (reference length is 32 - MD5 hash)
mysqli_query($connection_server, "UPDATE sas_user_banks SET gateway_name='monnify' WHERE LENGTH(reference) = 32 AND reference REGEXP '^[0-9a-fA-F]+$'");
mysqli_query($connection_server, "UPDATE sas_vendor_banks SET gateway_name='monnify' WHERE LENGTH(reference) = 32 AND reference REGEXP '^[0-9a-fA-F]+$'");

// 5. Paystack (fallback if it is not Monnify, Payvessel, Beewave, or PayHub)
mysqli_query($connection_server, "UPDATE sas_user_banks SET gateway_name='paystack' WHERE bank_code='Paystack' OR (gateway_name != 'monnify' AND gateway_name != 'payvessel' AND gateway_name != 'beewave' AND gateway_name != 'payhub' AND gateway_name != 'paystack') OR gateway_name IS NULL OR gateway_name = ''");
mysqli_query($connection_server, "UPDATE sas_vendor_banks SET gateway_name='paystack' WHERE bank_code='Paystack' OR (gateway_name != 'monnify' AND gateway_name != 'payvessel' AND gateway_name != 'beewave' AND gateway_name != 'payhub' AND gateway_name != 'paystack') OR gateway_name IS NULL OR gateway_name = ''");

mysqli_query($connection_server, "UPDATE sas_user_banks SET status=1 WHERE status IS NULL");
mysqli_query($connection_server, "UPDATE sas_vendor_banks SET status=1 WHERE status IS NULL");

$service_categories = [
    'bills' => [
        'title' => 'Telecoms & Utility Bills',
        'icon' => 'bi-lightning-charge',
        'items' => [
            'data' => 'Buy Data Bundle',
            'sme-data' => 'Data Type — SME DATA',
            'cg-data' => 'Data Type — CORPORATE DATA',
            'shared-data' => 'Data Type — SHARED DATA',
            'dd-data' => 'Data Type — DIRECT DATA',
            'bulk_data' => 'Bulk Data Bundle Purchase',
            'airtime' => 'Buy Airtime VTU',
            'bulk_airtime' => 'Bulk Airtime VTU Purchase',
            'intl_airtime' => 'Global Airtime (International Top-Up)',
            'cable' => 'Buy CableTv Sub',
            'electric' => 'Buy Electric Token',
            'betting' => 'Fund Betting',
            'exam' => 'Buy Exam PIN',
            'bulk_sms' => 'Bulk SMS',
        ],
    ],
    'printhub' => [
        'title' => 'Print Hub & PIN Cards',
        'icon' => 'bi-printer',
        'items' => [
            'data_card' => 'Print Hub (Master Switch)',
            'print_data' => 'Print Hub — Data Cards',
            'print_airtime' => 'Print Hub — Airtime Cards',
            'print_cable' => 'Print Hub — Cable Cards',
            'print_electric' => 'Print Hub — Electric Cards',
            'print_exam' => 'Print Hub — Exam Pin Cards',
            'print_betting' => 'Print Hub — Betting Cards',
            'recharge_card' => 'Recharge Card Printing',
        ],
    ],
    'fintech' => [
        'title' => 'Wallet, Transfers & Global Fintech',
        'icon' => 'bi-globe2',
        'items' => [
            'wallet_funding_card' => 'Fund Wallet with ATM Card',
            'virtual_bank_display' => 'Virtual Bank Button (Off by Default)',
            'receive_payment' => 'Receive Payment / Payment Links',
            'bank_transfer' => 'Bank Transfer Service',
            'payout' => 'Payout (API & Web)',
            'withdraw' => 'Wallet to Bank (W2B)',
            'share_fund' => 'Share Funds (User-to-User Transfer)',
            'virtual_card' => 'Virtual Card System',
            'gift_card' => 'Gift Cards',
            'crypto_hub' => 'Crypto Service',
            'crypto_invoices' => 'Crypto Invoices & Checkout',
            'finpay' => 'FinPay Multi-Currency Wallet',
            'intl_transfer' => 'Send Money Abroad (International Transfer)',
            'tuition' => 'Pay Tuition Worldwide',
            'esim' => 'Travel eSIM',
            'pos_request' => 'POS Device Requests',
            'currency_conversion' => 'Currency Conversion (Live FX Rates)',
            'live_rates' => 'Live Exchange & Crypto Rates Page',
        ],
    ],
    'identity' => [
        'title' => 'Identity, Security & Accounts',
        'icon' => 'bi-shield-check',
        'items' => [
            'nin_card' => 'Digital NIN Slip',
            'bvn_verify' => 'BVN Verification',
            'kyc_verification' => 'KYC Identity Verification',
            'business_upgrade' => 'Business Account Upgrade Requests',
            'registration' => 'User Registration - Platform-wide (Website & Mobile App)',
            'password_reset' => 'Password Reset',
            'biometric_auth' => 'Biometric / Passkey Login',
            'developer_api' => 'Developer API & Documentation',
        ],
    ],
    'tools' => [
        'title' => 'AI, Loyalty, Tools & Growth',
        'icon' => 'bi-stars',
        'items' => [
            'ai_suite' => 'AI Business Suite',
            'ai_budgeting' => 'AI Budgeting & Spend Insights',
            'vtu_coins' => 'VTU Coins & Loyalty Program',
            'referral' => 'Refer & Earn (Referral Program)',
            'batch_transactions' => 'Batch Transaction History',
            'transaction_calculator' => 'Transaction Fee Calculator',
            'number_checker' => 'Number Credit / Carrier Checker',
            'number_filter' => 'Phone Number List Filter',
            'support_chat' => 'Live Support Chat & Widget',
            'website_order_request' => 'Website Order Request Form',
            'festive_celebrations' => 'Global Festive Celebrations (Auto Landing Themes)',
        ],
    ],
];

$services = [];
foreach ($service_categories as $cat) {
    foreach ($cat['items'] as $k => $v) {
        $services[$k] = $v;
    }
}

$gateways = [
    'paystack' => 'Paystack',
    'flutterwave' => 'Flutterwave',
    'monnify' => 'Monnify',
    'payvessel' => 'PayVessel',
    'beewave' => 'BeeWave',
    'payhub' => 'PayHub',
    'blockpayne' => 'BlockPayne (Crypto)',
    // 'plisio' => 'Plisio (Crypto)', // DGV7: retired, provider defunct
    'manual_funding' => 'Manual Bank Funding'
];

if (isset($_POST['toggle_global_service'])) {
    $service_name = mysqli_real_escape_string($connection_server, trim((string)($_POST['service_name'] ?? '')));
    $status = ((int)($_POST['status'] ?? 0) === 1) ? 1 : 0;

    $existing = mysqli_query($connection_server, "SELECT id FROM sas_global_service_control WHERE service_name='$service_name' LIMIT 1");
    if ($existing && mysqli_num_rows($existing) > 0) {
        mysqli_query($connection_server, "UPDATE sas_global_service_control SET status=$status WHERE service_name='$service_name'");
    } else {
        mysqli_query($connection_server, "INSERT INTO sas_global_service_control (service_name, status) VALUES ('$service_name', $status)");
    }

    $_SESSION["product_purchase_response"] = "Global setting updated successfully.";
    header("Location: ServiceControl.php");
    exit();
}

if (isset($_POST['bulk_update_vendor_banks'])) {
    $bulk_gw = mysqli_real_escape_string($connection_server, $_POST['bulk_gateway']);
    $bulk_status = (int)$_POST['bulk_status'];
    
    mysqli_query($connection_server, "UPDATE sas_vendor_banks SET status = $bulk_status WHERE gateway_name='$bulk_gw'");
    
    $_SESSION["product_purchase_response"] = "Bulk update applied successfully to all vendors' " . strtoupper($bulk_gw) . " accounts.";
    header("Location: ServiceControl.php");
    exit();
}

// Fetch current global settings
$global_settings = [];
$q = mysqli_query($connection_server, "SELECT service_name, status FROM sas_global_service_control ORDER BY id ASC");
if ($q) { while($r = mysqli_fetch_assoc($q)) $global_settings[$r['service_name']] = $r['status']; }

// Fetch vendor virtual accounts for management
$vendor_banks = [];
$qvb = mysqli_query($connection_server, "SELECT vb.*, v.website_url, v.email, v.firstname, v.lastname FROM sas_vendor_banks vb LEFT JOIN sas_vendors v ON vb.vendor_id = v.id ORDER BY v.website_url ASC");
if ($qvb) {
    while($rvb = mysqli_fetch_assoc($qvb)) $vendor_banks[] = $rvb;
}

$available_gateways = ['monnify', 'payvessel', 'payhub', 'paystack', 'beewave'];
// DGV7: per-tier service matrix. This console manages EVERY tenant, so the operator picks one
// and the choice is validated in the shared controller before any write.
$matrix_selectable = true;
$matrix_vendor_id = 0;
$matrix_return_url = 'ServiceControl.php';
include(__DIR__ . "/../func/bc-service-matrix.php");
include(__DIR__ . "/../func/bc-account-backfill.php");

$total_services = count($services);
$active_services_count = 0;
foreach ($services as $k => $_lbl) {
    $st = isset($global_settings[$k]) ? (int)$global_settings[$k] : 1;
    if ($st) $active_services_count++;
}
$active_gateways_count = 0;
foreach ($gateways as $gk => $_gl) {
    $gst = isset($global_settings[$gk]) ? (int)$global_settings[$gk] : 1;
    if ($gst) $active_gateways_count++;
}
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Global Service Control | Super Admin", array("area" => "spadmin"));
?>
<style data-pkx="page-redesign">
/* Modern fintech redesign layer (2026-11) */
.pk-app__wrap .card{border-radius:20px}
.pk-app__wrap .card-header{background:linear-gradient(135deg,color-mix(in srgb,var(--brand) 10%,var(--surface)),var(--surface));font-weight:800}
.pk-app__wrap .table thead th{letter-spacing:.04em;text-transform:uppercase;font-size:.72rem}
.pk-app__wrap .form-control,.pk-app__wrap .form-select{border-radius:12px}
.pk-app__wrap .form-label{letter-spacing:.05em}
.pk-app__wrap .btn{border-radius:12px;font-weight:700}
.pk-app__wrap .badge{border-radius:999px}
.pk-app__wrap .nav-pills .nav-link{border-radius:999px;font-weight:700}
.pk-app__wrap .modal-content{border-radius:20px;overflow:hidden}

.pk-app__wrap .form-check-input{width:2.6rem;height:1.4rem;border-radius:999px}
.pk-app__wrap .form-switch .form-check-input:checked{background-color:var(--brand);border-color:var(--brand)}
</style>
<style>
    .sc-stat-card {
        border: 1px solid rgba(15, 23, 42, 0.08);
        border-radius: 18px;
        padding: 1rem 1.25rem;
        background: #fff;
        box-shadow: 0 4px 14px rgba(15, 23, 42, 0.03);
    }
    .sc-cat-pill.active {
        background: var(--bs-primary);
        color: #fff !important;
        border-color: var(--bs-primary);
    }
    .sc-service-item {
        transition: background-color 0.15s ease;
    }
    .sc-service-item:hover {
        background-color: rgba(13, 110, 253, 0.03);
    }
    .sc-code-pill {
        font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
        font-size: 0.72rem;
        padding: 2px 8px;
        border-radius: 999px;
        background: #f1f5f9;
        color: #475569;
    }
</style>
<?php bc_adm_sidebar(array("area" => "spadmin")); ?>
<?php bc_adm_topbar(array("area" => "spadmin", "title" => "GLOBAL SERVICE CONTROL", "crumb" => "Home / Global Service Control")); ?>

    <section class="section dashboard">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <a class="btn btn-outline-primary" href="VendorRegistrationSettings.php">Vendor registration ON/OFF &amp; security</a>
            <div class="d-flex flex-wrap gap-2">
                <a href="#sp-matrix-section" class="btn btn-sm btn-outline-primary rounded-pill px-3"><i class="bi bi-diagram-3 me-1"></i>Tenant Tier Matrix</a>
                <a href="#sp-services-section" class="btn btn-sm btn-outline-primary rounded-pill px-3"><i class="bi bi-cpu me-1"></i>Global Services</a>
                <a href="#sp-gateways-section" class="btn btn-sm btn-outline-primary rounded-pill px-3"><i class="bi bi-credit-card me-1"></i>Global Gateways</a>
                <a href="#sp-banks-section" class="btn btn-sm btn-outline-primary rounded-pill px-3"><i class="bi bi-bank me-1"></i>Vendor Accounts</a>
            </div>
        </div>

        <div class="row mb-4">
            <div class="col-12">
                <div class="card bg-primary bg-opacity-10 border-primary border-start border-4 rounded-4 shadow-sm">
                    <div class="card-body py-3 d-flex align-items-center">
                        <i class="bi bi-info-circle-fill text-primary fs-3 me-3"></i>
                        <div>
                            <h6 class="mb-0 fw-bold">Master Control Center</h6>
                            <p class="mb-0 small opacity-75">Disabling a service here will hide it for <b>ALL VENDORS</b> across the entire platform, regardless of their local settings.</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Summary Metrics -->
        <div class="row g-3 mb-4">
            <div class="col-md-4">
                <div class="sc-stat-card d-flex align-items-center justify-content-between">
                    <div>
                        <div class="small text-muted fw-bold text-uppercase">Global Services</div>
                        <div class="fs-4 fw-bold text-dark mt-1"><?php echo $active_services_count; ?> <span class="fs-6 text-muted fw-normal">/ <?php echo $total_services; ?> ON</span></div>
                    </div>
                    <div class="bg-primary bg-opacity-10 text-primary rounded-circle d-flex align-items-center justify-content-center" style="width:46px;height:46px;">
                        <i class="bi bi-toggles fs-5"></i>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="sc-stat-card d-flex align-items-center justify-content-between">
                    <div>
                        <div class="small text-muted fw-bold text-uppercase">Global Payment Gateways</div>
                        <div class="fs-4 fw-bold text-dark mt-1"><?php echo $active_gateways_count; ?> <span class="fs-6 text-muted fw-normal">/ <?php echo count($gateways); ?> ON</span></div>
                    </div>
                    <div class="bg-success bg-opacity-10 text-success rounded-circle d-flex align-items-center justify-content-center" style="width:46px;height:46px;">
                        <i class="bi bi-credit-card-2-front fs-5"></i>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="sc-stat-card d-flex align-items-center justify-content-between">
                    <div>
                        <div class="small text-muted fw-bold text-uppercase">Vendor Bank Accounts</div>
                        <div class="fs-4 fw-bold text-dark mt-1"><?php echo count($vendor_banks); ?> <span class="fs-6 text-muted fw-normal">tracked</span></div>
                    </div>
                    <div class="bg-info bg-opacity-10 text-info rounded-circle d-flex align-items-center justify-content-center" style="width:46px;height:46px;">
                        <i class="bi bi-bank fs-5"></i>
                    </div>
                </div>
            </div>
        </div>

        <div id="sp-matrix-section" class="mb-4">
            <?php include(__DIR__ . "/../func/bc-service-matrix-render.php"); ?>
            <?php include(__DIR__ . "/../func/bc-account-backfill-render.php"); ?>
        </div>

        <div class="row g-4">
            <!-- Core Services (Categorized + Searchable) -->
            <div class="col-lg-7" id="sp-services-section">
                <div class="card shadow-sm border-0 rounded-4">
                    <div class="card-header bg-white py-3 border-0">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                            <div>
                                <h5 class="fw-bold mb-0 text-primary"><i class="bi bi-cpu me-2"></i>Global Service Visibility</h5>
                                <p class="small text-muted mb-0">Platform-wide defaults for all tenants.</p>
                            </div>
                            <span class="badge bg-primary bg-opacity-10 text-primary px-3 py-2"><?php echo $active_services_count; ?> / <?php echo $total_services; ?> Active</span>
                        </div>
                        <div class="input-group input-group-sm mb-3">
                            <span class="input-group-text bg-light border-end-0"><i class="bi bi-search text-muted"></i></span>
                            <input type="search" id="sc-search-input" class="form-control bg-light border-start-0" placeholder="Search global service name or ID...">
                        </div>
                        <div class="d-flex flex-wrap gap-1" id="sc-cat-pills">
                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill sc-cat-pill active" data-cat="all">All (<?php echo $total_services; ?>)</button>
                            <?php foreach ($service_categories as $cat_slug => $cat_meta): ?>
                                <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill sc-cat-pill" data-cat="<?php echo htmlspecialchars($cat_slug); ?>">
                                    <i class="bi <?php echo htmlspecialchars($cat_meta['icon']); ?> me-1"></i><?php echo htmlspecialchars($cat_meta['title']); ?> (<?php echo count($cat_meta['items']); ?>)
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="card-body p-0">
                        <?php foreach ($service_categories as $cat_slug => $cat_meta):
                            $cat_on = 0;
                            foreach ($cat_meta['items'] as $k => $_lbl) {
                                $st = isset($global_settings[$k]) ? (int)$global_settings[$k] : 1;
                                if ($st) $cat_on++;
                            }
                        ?>
                        <div class="sc-category-block border-top" data-cat="<?php echo htmlspecialchars($cat_slug); ?>">
                            <div class="d-flex justify-content-between align-items-center px-4 py-2 bg-light">
                                <span class="small fw-bold text-uppercase text-secondary">
                                    <i class="bi <?php echo htmlspecialchars($cat_meta['icon']); ?> me-2 text-primary"></i><?php echo htmlspecialchars($cat_meta['title']); ?>
                                </span>
                                <span class="badge bg-white text-dark border"><?php echo $cat_on; ?> / <?php echo count($cat_meta['items']); ?> ON</span>
                            </div>
                            <div class="list-group list-group-flush">
                                <?php foreach ($cat_meta['items'] as $key => $label):
                                    $status = isset($global_settings[$key]) ? $global_settings[$key] : 1;
                                ?>
                                <div class="list-group-item sc-service-item d-flex justify-content-between align-items-center py-3 px-4" data-search="<?php echo htmlspecialchars(strtolower($label . ' ' . $key)); ?>">
                                    <div class="pe-3">
                                        <h6 class="mb-1 fw-bold"><?php echo $label; ?></h6>
                                        <div class="d-flex flex-wrap align-items-center gap-2">
                                            <span class="sc-code-pill">ID: <?php echo $key; ?></span>
                                            <?php if ($key === 'festive_celebrations'): ?>
                                                <a href="FestiveCelebrations.php" class="btn btn-outline-primary btn-sm py-0 px-2"><i class="bi bi-stars me-1"></i>Configure Festive Designs</a>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <form method="post" action="">
                                        <input type="hidden" name="service_name" value="<?php echo $key; ?>">
                                        <input type="hidden" name="status" value="<?php echo $status ? 0 : 1; ?>">
                                        <div class="form-check form-switch">
                                            <input class="form-check-input h4 mb-0 cursor-pointer" type="checkbox" role="switch"
                                                <?php echo $status ? 'checked' : ''; ?>
                                                onchange="this.form.submit()">
                                            <input type="hidden" name="toggle_global_service" value="1">
                                        </div>
                                    </form>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                        <div id="sc-search-empty" class="text-center text-muted py-4 d-none">
                            No services match your search filter.
                        </div>
                    </div>
                </div>
            </div>

            <!-- Payment Gateways -->
            <div class="col-lg-5" id="sp-gateways-section">
                <div class="card shadow-sm border-0 rounded-4">
                    <div class="card-header bg-white py-3 border-0">
                        <h5 class="fw-bold mb-0 text-primary"><i class="bi bi-credit-card-2-front me-2"></i>Global Payment Gateways</h5>
                    </div>
                    <div class="card-body p-0">
                        <div class="list-group list-group-flush">
                            <?php foreach($gateways as $key => $label):
                                $status = isset($global_settings[$key]) ? $global_settings[$key] : 1;
                            ?>
                            <div class="list-group-item d-flex justify-content-between align-items-center py-3 px-4">
                                <div>
                                    <h6 class="mb-0 fw-bold"><?php echo $label; ?></h6>
                                    <span class="sc-code-pill">ID: <?php echo $key; ?></span>
                                </div>
                                <form method="post" action="">
                                    <input type="hidden" name="service_name" value="<?php echo $key; ?>">
                                    <input type="hidden" name="status" value="<?php echo $status ? 0 : 1; ?>">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input h4 mb-0 cursor-pointer" type="checkbox" role="switch"
                                            <?php echo $status ? 'checked' : ''; ?>
                                            onchange="this.form.submit()">
                                        <input type="hidden" name="toggle_global_service" value="1">
                                    </div>
                                </form>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="row mt-4" id="sp-banks-section">
            <!-- Vendor Virtual Accounts Management -->
            <div class="col-12">
                <div class="card shadow-sm border-0 rounded-4">
                    <div class="card-header bg-white py-3 border-0">
                        <h5 class="fw-bold mb-0 text-primary"><i class="bi bi-bank me-2"></i>Manage Vendor Virtual Accounts</h5>
                        <p class="small text-muted mb-0">Toggle individual bank accounts for specific vendors across the platform.</p>
                    </div>
                    <div class="card-body">
                        <?php if(!empty($available_gateways)): ?>
                        <form method="post" class="mb-3 mt-2 p-3 bg-light rounded d-flex flex-wrap align-items-center gap-2">
                            <span class="small fw-bold text-muted me-2"><i class="bi bi-lightning-charge-fill text-warning me-1"></i>Bulk Action:</span>
                            <select name="bulk_gateway" class="form-select form-select-sm w-auto" required>
                                <option value="">Select Gateway</option>
                                <?php foreach($available_gateways as $ag): ?>
                                    <option value="<?php echo htmlspecialchars($ag); ?>"><?php echo strtoupper($ag); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <select name="bulk_status" class="form-select form-select-sm w-auto" required>
                                <option value="0">Turn OFF for ALL Vendors</option>
                                <option value="1">Turn ON for ALL Vendors</option>
                            </select>
                            <button type="submit" name="bulk_update_vendor_banks" class="btn btn-sm btn-dark">Apply Platform-Wide</button>
                        </form>
                        <?php endif; ?>
                        <div style="max-height: 400px; overflow-y: auto;">
                            <?php if(empty($vendor_banks)): ?>
                                <p class="text-center text-muted py-4">No vendor virtual accounts found.</p>
                            <?php else: ?>
                                <?php foreach($vendor_banks as $bank): ?>
                                <div class="list-group-item d-flex justify-content-between align-items-center py-2 px-3 mb-2 bg-light rounded border-0">
                                    <div>
                                        <h6 class="mb-0 fw-bold"><?php echo htmlspecialchars($bank['bank_name'] ?? ''); ?> (<?php echo htmlspecialchars($bank['account_number'] ?? ''); ?>)</h6>
                                        <div class="small text-muted d-flex gap-3 mt-1">
                                            <span><i class="bi bi-shop me-1"></i><?php echo htmlspecialchars(!empty($bank['website_url']) ? $bank['website_url'] : (!empty($bank['email']) ? $bank['email'] : 'Vendor #'.$bank['vendor_id'])); ?></span>
                                            <span><i class="bi bi-person me-1"></i><?php echo htmlspecialchars($bank['account_name'] ?? ''); ?></span>
                                            <span><i class="bi bi-shield-lock me-1"></i><?php echo strtoupper($bank['gateway_name'] ?? ''); ?></span>
                                        </div>
                                    </div>
                                    <div class="form-check form-switch ms-3">
                                        <input class="form-check-input h4 mb-0 cursor-pointer toggle-bank" type="checkbox" role="switch"
                                            data-reference="<?php echo htmlspecialchars($bank['reference'] ?? ''); ?>"
                                            <?php echo (isset($bank['status']) && $bank['status'] == 1) ? 'checked' : ''; ?>>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <script>
    (function () {
        var searchEl = document.getElementById('sc-search-input');
        var pills = document.querySelectorAll('.sc-cat-pill');
        var blocks = document.querySelectorAll('.sc-category-block');
        var emptyEl = document.getElementById('sc-search-empty');
        var activeCat = 'all';

        function filterServices() {
            var q = (searchEl ? searchEl.value : '').trim().toLowerCase();
            var visibleTotal = 0;
            blocks.forEach(function (block) {
                var catMatch = (activeCat === 'all' || block.dataset.cat === activeCat);
                var items = block.querySelectorAll('.sc-service-item');
                var blockVisible = 0;
                items.forEach(function (item) {
                    var textMatch = !q || (item.dataset.search || '').indexOf(q) !== -1;
                    var show = catMatch && textMatch;
                    item.classList.toggle('d-none', !show);
                    if (show) {
                        blockVisible++;
                        visibleTotal++;
                    }
                });
                block.classList.toggle('d-none', blockVisible === 0);
            });
            if (emptyEl) emptyEl.classList.toggle('d-none', visibleTotal > 0);
        }

        if (searchEl) searchEl.addEventListener('input', filterServices);
        pills.forEach(function (pill) {
            pill.addEventListener('click', function () {
                pills.forEach(function (p) { p.classList.remove('active'); });
                pill.classList.add('active');
                activeCat = pill.dataset.cat || 'all';
                filterServices();
            });
        });
    })();

    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('.toggle-bank').forEach(toggle => {
            toggle.addEventListener('change', function() {
                const reference = this.getAttribute('data-reference');
                const status = this.checked ? 1 : 0;
                
                fetch('ajax-vendor-banks.php', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: 'toggle_bank_status=1&reference=' + encodeURIComponent(reference) + '&status=' + status
                })
                .then(response => response.json())
                .then(data => {
                    if(!data.success) {
                        alert('Failed to update bank status. Please try again.');
                        this.checked = !this.checked;
                    }
                })
                .catch(err => {
                    console.error(err);
                    alert('Network error. Please try again.');
                    this.checked = !this.checked;
                });
            });
        });
    });
    </script>

<?php bc_adm_foot(array("area" => "spadmin")); ?>
