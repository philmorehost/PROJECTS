<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-config.php");
include_once(__DIR__ . "/../func/bc-fintech-services.php");
include_once(__DIR__ . "/../func/bc-fintech-ledger.php");

if (!isset($_SESSION["user_session"]) || !isset($get_logged_user_details)) {
    header("Location: Login.php");
    exit();
}
$vid = (int)$get_logged_user_details['vendor_id'];
$svc_user = $get_logged_user_details;
$username = (string)($svc_user['username'] ?? '');
require_once __DIR__ . '/../func/bc-service-request-idempotency.php';
require_once __DIR__ . '/../func/bc-service-intake-bridge.php';
$svc_form_key = bc_svc_form_key($_POST['request_key'] ?? null);
require_once __DIR__ . '/../func/bc-service-provider-routing.php';
$route_provider = bc_service_route_provider($vid, 'tuition');

if (!isServiceEnabled('tuition')) {
    header("Location: Dashboard.php");
    exit();
}

$universities_by_region = [
    'United Kingdom' => [
        'University of Oxford (United Kingdom)',
        'University of Cambridge (United Kingdom)',
        'Imperial College London (United Kingdom)',
        'University College London — UCL (United Kingdom)',
        'University of Manchester (United Kingdom)',
        'University of Edinburgh (United Kingdom)',
        'King\'s College London (United Kingdom)',
        'University of Birmingham (United Kingdom)',
    ],
    'Canada' => [
        'University of Toronto (Canada)',
        'University of British Columbia (Canada)',
        'McGill University (Canada)',
        'University of Waterloo (Canada)',
        'University of Alberta (Canada)',
        'York University (Canada)',
    ],
    'United States' => [
        'Harvard University (USA)',
        'Stanford University (USA)',
        'MIT — Massachusetts Institute of Technology (USA)',
        'Columbia University (USA)',
        'New York University — NYU (USA)',
        'University of Texas at Austin (USA)',
    ],
    'Europe' => [
        'Trinity College Dublin (Ireland)',
        'University of Amsterdam (Netherlands)',
        'TU Munich (Germany)',
        'ETH Zurich (Switzerland)',
        'KU Leuven (Belgium)',
    ],
    'Australia & New Zealand' => [
        'University of Melbourne (Australia)',
        'University of Sydney (Australia)',
        'UNSW Sydney (Australia)',
        'University of Auckland (New Zealand)',
    ],
    'Asia & Middle East' => [
        'HIT — Harbin Institute of Technology (China)',
        'Tsinghua University (China)',
        'Peking University (China)',
        'University of Malaya (Malaysia)',
        'University of Dubai (UAE)',
        'American University in Dubai (UAE)',
    ],
    'Africa' => [
        'University of Cape Town (South Africa)',
        'University of the Witwatersrand (South Africa)',
        'University of Ghana (Ghana)',
        'Covenant University (Nigeria)',
    ],
];

$notice = '';
$notice_type = 'info';

if (isset($_POST['pay_tuition'])) {
    bc_validate_csrf();
    if (!is_string($_POST['route_snapshot'] ?? null) || !hash_equals($route_provider, $_POST['route_snapshot'])) {
        http_response_code(409);
        exit('Service routing changed. Reload this page before submitting a new request.');
    }
    $selected_uni = trim(strip_tags((string)($_POST['university_select'] ?? '')));
    $custom_uni = trim(strip_tags((string)($_POST['university_custom'] ?? '')));
    $final_uni = ($selected_uni === '__OTHER__')
        ? $custom_uni
        : ($selected_uni !== '' ? $selected_uni : trim(strip_tags((string)($_POST['university'] ?? ''))));

    $payload = [
        'university' => $final_uni,
        'student_name' => trim(strip_tags((string)($_POST['student_name'] ?? ''))),
        'student_id' => trim(strip_tags((string)($_POST['student_id'] ?? ''))),
        'fee_type' => trim(strip_tags((string)($_POST['fee_type'] ?? 'Tuition Fee'))),
        'settlement_currency' => strtoupper(trim(strip_tags((string)($_POST['settlement_currency'] ?? 'USD')))),
        'amount_usd' => (float)($_POST['amount_usd'] ?? 0),
    ];
    if ($payload['university'] === '' || $payload['student_id'] === '' || $payload['amount_usd'] <= 0) {
        $notice = 'Select a university from the dropdown, enter the student ID and a valid amount. The student ID is validated before settlement.';
        $notice_type = 'danger';
    } else {
        $svc_result = bc_svc_request_once($vid, $svc_user, 'tuition', $route_provider, $payload, $_POST['request_key'] ?? null);
        $ref = $svc_result['reference'];
        if ($ref !== '' && empty($svc_result['replayed'])) {
            bc_svc_enqueue_held_attempt($vid, $ref);
        }
        $notice = $ref !== '' ? "Tuition payment request received ($ref). Student ID validation runs before settlement." : bc_svc_retry_message($svc_result);
        $notice_type = $ref !== '' ? 'success' : 'danger';
    }
}
if (isset($svc_result) && $svc_result['ok'] && $svc_result['replayed']) {
    $notice = 'Existing request recovered; no new request was created. ' . $notice;
}
$my_requests = bc_svc_requests_for_user($vid, (int)$svc_user['id'], 'tuition');

// Wallet & stats calculation
$bal_ngn = (float)($svc_user['balance'] ?? 0);
$bal_usd = function_exists('bc_fintech_ledger_balance') ? (float)(bc_fintech_ledger_balance($vid, $username, 'USD') ?? 0) : 0.0;
$bal_ghs = function_exists('bc_fintech_ledger_balance') ? (float)(bc_fintech_ledger_balance($vid, $username, 'GHS') ?? 0) : 0.0;
$bal_usdc = function_exists('bc_fintech_ledger_balance') ? (float)(bc_fintech_ledger_balance($vid, $username, 'USDC') ?? 0) : 0.0;

$total_tuition_req = count($my_requests);
$total_tuition_usd = 0.0;
$settled_tuition = 0;
foreach ($my_requests as $r) {
    $rp = json_decode($r['payload'] ?? '{}', true) ?: [];
    $total_tuition_usd += (float)($rp['amount_usd'] ?? 0);
    if (in_array(strtolower((string)($r['status'] ?? '')), ['completed', 'approved', 'settled', 'success'], true)) {
        $settled_tuition++;
    }
}
$vendor_brand = trim((string)($get_all_site_details['site_title'] ?? ''));
if ($vendor_brand === '') {
    $vendor_brand = 'Platform';
}

include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("Pay Tuition Worldwide | " . $vendor_brand);
bc_app_sidebar();
bc_app_topbar(array("title" => "PAY TUITION WORLDWIDE", "crumb" => "Global & Fintech / Tuition"));
?>
<style>
    .ft-hero {
        position: relative; overflow: hidden; border-radius: 22px; padding: 28px; color: #fff;
        background: linear-gradient(135deg, #0b1220 0%, #172554 48%, var(--brand-dark, #0f766e) 100%);
        box-shadow: 0 20px 44px -22px rgba(11, 18, 32, 0.55);
    }
    .ft-pill {
        display: inline-flex; align-items: center; gap: 7px; padding: 5px 12px; border-radius: 999px;
        background: rgba(255,255,255,.12); border: 1px solid rgba(255,255,255,.22); font-size: 12px; font-weight: 700;
    }
    .ft-new-badge {
        display: inline-flex; align-items: center; padding: 2px 8px; border-radius: 999px;
        background: #10b981; color: #fff; font-size: 10.5px; font-weight: 800; letter-spacing: .05em; text-transform: uppercase;
    }
    .ft-dot { width: 7px; height: 7px; border-radius: 50%; background: #34d399; }
    .ft-wallet-grid {
        display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px;
    }
    .ft-wallet-card {
        background: #fff; border: 1px solid var(--line); border-radius: 18px; padding: 18px;
        box-shadow: 0 6px 18px rgba(15, 23, 42, .04); position: relative; overflow: hidden;
        transition: transform .18s ease, box-shadow .18s ease, border-color .18s ease;
    }
    .ft-wallet-card:hover {
        transform: translateY(-2px); border-color: rgba(var(--bs-primary-rgb), .35);
        box-shadow: 0 12px 26px rgba(15, 23, 42, .07);
    }
    .ft-wallet-top { display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px; }
    .ft-cur-pill { display: inline-flex; align-items: center; gap: 8px; font-weight: 700; font-size: 13px; color: var(--ink); }
    .ft-cur-ico {
        width: 32px; height: 32px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center;
        font-size: 12px; font-weight: 800;
    }
    .ft-wallet-bal { font-size: clamp(1.12rem, 3.6vw, 1.38rem); font-weight: 800; color: var(--ink); letter-spacing: -.02em; overflow-wrap: anywhere; }
    .ft-wallet-sub { font-size: 12px; color: var(--muted); margin-top: 4px; }
    .ft-stat {
        background: #fff; border: 1px solid var(--line); border-radius: 16px; padding: 18px; height: 100%;
        box-shadow: 0 4px 14px rgba(15, 23, 42, 0.03);
    }
    .ft-stat-val { font-size: clamp(1.1rem, 3.4vw, 1.4rem); font-weight: 800; color: var(--ink); line-height: 1.15; overflow-wrap: anywhere; }
    .ft-stat-lbl { font-size: 12.5px; color: var(--muted); margin-top: 3px; }
    .ft-amt-chip {
        border: 1px solid var(--line); background: #fff; color: var(--ink);
        padding: 7px 14px; border-radius: 999px; font-size: 12.5px; font-weight: 700; cursor: pointer;
        transition: all .15s ease;
    }
    .ft-amt-chip:hover, .ft-amt-chip.is-on {
        border-color: var(--brand); background: var(--brand); color: var(--brand-fg);
    }
    .ft-timeline-item {
        display: flex; gap: 12px; align-items: flex-start; padding-bottom: 14px;
        border-bottom: 1px dashed var(--line); margin-bottom: 14px;
    }
    .ft-timeline-item:last-child { border-bottom: 0; margin-bottom: 0; padding-bottom: 0; }
    .ft-num {
        width: 28px; height: 28px; border-radius: 9px; flex: none;
        display: inline-flex; align-items: center; justify-content: center;
        background: rgba(var(--bs-primary-rgb), .12); color: var(--brand-ink);
        font-size: 12px; font-weight: 800;
    }
    .ft-status-pill {
        display: inline-flex; align-items: center; padding: 4px 10px; border-radius: 999px;
        font-size: 11.5px; font-weight: 700; text-transform: capitalize;
    }
    .ft-status-pill.ok { background: rgba(var(--ok-rgb), .12); color: var(--ok); }
    .ft-status-pill.warn { background: rgba(var(--warn-rgb), .14); color: #92400e; }
    .ft-status-pill.muted { background: rgba(var(--muted-rgb), .14); color: var(--muted); }
    .ft-table th { font-size: 11.5px; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); border-bottom: 1px solid var(--line); padding: 10px 12px; white-space: nowrap; }
    .ft-table td { padding: 12px; border-bottom: 1px solid var(--line); font-size: 13.5px; vertical-align: middle; }
    @media (max-width: 1100px) { .ft-wallet-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 576px) {
        .ft-wallet-grid { grid-template-columns: 1fr; }
        .ft-hero { padding: 20px 18px; border-radius: 16px; }
        .ft-hero .btn { width: 100%; }
        .ft-stat { padding: 14px; }
        #tuition-request-form button[type="submit"] { width: 100%; }
    }
</style>

<section class="section dashboard">
    <?php include(__DIR__ . "/../func/bc-dashboard-accounts.php"); ?>

    <!-- Tuition Settlement Wallet Cards -->
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h6 class="fw-bold mb-0">Tuition Settlement Wallets <span class="ft-new-badge ms-2">NEW</span></h6>
            <span class="small text-muted">Fund in Naira, US Dollar, Ghanaian Cedi or USDC to settle institutional tuition invoices</span>
        </div>
        <div class="d-flex gap-2">
            <a href="Fund.php" class="btn btn-sm btn-outline-primary rounded-pill px-3 fw-bold">Fund Wallet</a>
            <a href="FinPay.php" class="btn btn-sm btn-outline-secondary rounded-pill px-3 fw-bold">Multi-Currency Desk</a>
        </div>
    </div>

    <div class="ft-wallet-grid mb-4">
        <div class="ft-wallet-card">
            <div class="ft-wallet-top">
                <span class="ft-cur-pill"><span class="ft-cur-ico" style="background:#ecfdf5;color:#047857;">₦</span> Naira Wallet</span>
                <span class="badge bg-success bg-opacity-10 text-success rounded-pill">Primary</span>
            </div>
            <div class="ft-wallet-bal">₦<?php echo number_format($bal_ngn, 2); ?></div>
            <div class="ft-wallet-sub">Auto-converts at live desk FX</div>
        </div>
        <div class="ft-wallet-card">
            <div class="ft-wallet-top">
                <span class="ft-cur-pill"><span class="ft-cur-ico" style="background:#eff6ff;color:#1d4ed8;">$</span> USD Wallet</span>
                <span class="badge bg-primary bg-opacity-10 text-primary rounded-pill">Direct USD</span>
            </div>
            <div class="ft-wallet-bal">$<?php echo number_format($bal_usd, 2); ?></div>
            <div class="ft-wallet-sub">Zero FX spread for US tuition</div>
        </div>
        <div class="ft-wallet-card">
            <div class="ft-wallet-top">
                <span class="ft-cur-pill"><span class="ft-cur-ico" style="background:#fefce8;color:#a16207;">₵</span> GHS Wallet</span>
                <span class="badge bg-warning bg-opacity-10 text-dark rounded-pill">Cedi</span>
            </div>
            <div class="ft-wallet-bal">₵<?php echo number_format($bal_ghs, 2); ?></div>
            <div class="ft-wallet-sub">Supported for Ghana &amp; global rails</div>
        </div>
        <div class="ft-wallet-card">
            <div class="ft-wallet-top">
                <span class="ft-cur-pill"><span class="ft-cur-ico" style="background:#f0fdf4;color:#15803d;">UC</span> USDC Wallet</span>
                <span class="ft-new-badge">NEW</span>
            </div>
            <div class="ft-wallet-bal"><?php echo number_format($bal_usdc, 2); ?> USDC</div>
            <div class="ft-wallet-sub">1:1 USD-pegged stablecoin reserve</div>
        </div>
    </div>

    <!-- Hero Banner -->
    <div class="ft-hero mb-4">
        <div class="row align-items-center g-4">
            <div class="col-lg-8">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                    <span class="ft-pill"><span class="ft-dot"></span> Global Tuition Payments</span>
                    <span class="ft-new-badge">NEW</span>
                    <span class="ft-pill">160+ Partner Universities</span>
                    <span class="ft-pill">Student ID Pre-Validation</span>
                </div>
                <h3 class="fw-bold mb-2">Pay tuition to 160+ universities worldwide</h3>
                <p class="opacity-75 mb-0" style="max-width:62ch">Pick your university from the dropdown, validate the student ID, and settle tuition or housing charges in the institution's local currency with verifiable bursar receipts.</p>
            </div>
            <div class="col-lg-4 text-lg-end">
                <button type="button" class="btn btn-light rounded-pill px-4 fw-bold" onclick="var f=document.getElementById('tuition-request-form');if(f){f.scrollIntoView({behavior:'smooth',block:'start'});}var u=document.getElementById('tuitionUniSelect');if(u){setTimeout(function(){u.focus({preventScroll:true});},350);}return false;">Start Tuition Payment</button>
            </div>
        </div>
    </div>

    <!-- 4 Compact Metrics -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-xl-3">
            <div class="ft-stat">
                <div class="ft-stat-val">160+</div>
                <div class="ft-stat-lbl">Verified universities worldwide</div>
            </div>
        </div>
        <div class="col-6 col-xl-3">
            <div class="ft-stat">
                <div class="ft-stat-val">$<?php echo number_format($total_tuition_usd, 2); ?></div>
                <div class="ft-stat-lbl">Total tuition requested</div>
            </div>
        </div>
        <div class="col-6 col-xl-3">
            <div class="ft-stat">
                <div class="ft-stat-val"><?php echo (int)$total_tuition_req; ?></div>
                <div class="ft-stat-lbl">Requests (<?php echo (int)$settled_tuition; ?> settled)</div>
            </div>
        </div>
        <div class="col-6 col-xl-3">
            <div class="ft-stat">
                <div class="ft-stat-val"><?php echo htmlspecialchars($route_provider !== '' ? $vendor_brand : 'Paused'); ?></div>
                <div class="ft-stat-lbl">Institutional settlement desk</div>
            </div>
        </div>
    </div>

    <!-- Main Form + Live Preview -->
    <div class="row g-4" id="tuition-request-form">
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm rounded-4 h-100">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0">Tuition payment request <span class="ft-new-badge ms-1">NEW</span></h6>
                        <a href="Tuition.php" class="small fw-semibold">New request</a>
                    </div>
                    <?php if ($notice !== ''): ?><div class="alert alert-<?php echo $notice_type; ?> rounded-3 small"><?php echo htmlspecialchars($notice); ?></div><?php endif; ?>
                    <?php if ($route_provider === ''): ?><p class="alert alert-warning small">Request routing is disabled or unavailable. No request can be submitted.</p><?php endif; ?>
                    <p class="small text-muted mb-3">Submitting records a request for review only. Student ID validation and rate confirmation run before funds are debited.</p>

                    <form method="post">
                        <input type="hidden" name="request_key" value="<?php echo htmlspecialchars($svc_form_key, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo bc_csrf_field(); ?>
                        <input type="hidden" name="route_snapshot" value="<?php echo htmlspecialchars($route_provider, ENT_QUOTES, 'UTF-8'); ?>">

                        <div class="mb-3">
                            <label class="form-label small fw-bold" for="tuitionUniSelect">University / Institution</label>
                            <select name="university_select" id="tuitionUniSelect" class="form-select form-select-lg rounded-3" required>
                                <option value="">— Select university or institution —</option>
                                <?php foreach ($universities_by_region as $region => $unis): ?>
                                    <optgroup label="<?php echo htmlspecialchars($region, ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php foreach ($unis as $u): ?>
                                            <option value="<?php echo htmlspecialchars($u, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($u); ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endforeach; ?>
                                <option value="__OTHER__">Other Institution (Type Name Below)</option>
                            </select>
                        </div>

                        <div class="mb-3 d-none" id="tuitionCustomUniWrap">
                            <label class="form-label small fw-bold" for="tuitionUniInput">Custom Institution Name</label>
                            <input type="text" name="university_custom" id="tuitionUniInput" class="form-control" placeholder="Enter full accredited university name & country">
                        </div>

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Fee Category</label>
                                <select name="fee_type" id="tuitionFeeType" class="form-select">
                                    <option value="Tuition Fee">Tuition Fee</option>
                                    <option value="Accommodation / Housing">Accommodation / Housing</option>
                                    <option value="Application / Acceptance Deposit">Application / Acceptance Deposit</option>
                                    <option value="Health Insurance / SEVIS">Health Insurance / Student Levy</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Source Settlement Wallet</label>
                                <select name="settlement_currency" id="tuitionWalletCur" class="form-select">
                                    <option value="USD">USD Wallet ($<?php echo number_format($bal_usd, 2); ?>)</option>
                                    <option value="NGN">NGN Wallet (₦<?php echo number_format($bal_ngn, 2); ?>)</option>
                                    <option value="GHS">GHS Wallet (₵<?php echo number_format($bal_ghs, 2); ?>)</option>
                                    <option value="USDC">USDC Wallet (<?php echo number_format($bal_usdc, 2); ?>)</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Student full name</label>
                                <input type="text" name="student_name" id="tuitionStudentName" class="form-control" placeholder="Name on admission letter" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Student ID</label>
                                <input type="text" name="student_id" id="tuitionStudentId" class="form-control" placeholder="e.g. STU-2026-9041" required>
                            </div>
                            <div class="col-md-12">
                                <label class="form-label small fw-bold">Amount (USD Equivalent)</label>
                                <div class="d-flex flex-wrap gap-2 mb-2" id="tuitionAmtChips">
                                    <button type="button" class="ft-amt-chip" data-amt="500">$500</button>
                                    <button type="button" class="ft-amt-chip" data-amt="1500">$1,500</button>
                                    <button type="button" class="ft-amt-chip" data-amt="3000">$3,000</button>
                                    <button type="button" class="ft-amt-chip" data-amt="5000">$5,000</button>
                                </div>
                                <input type="number" step="0.01" min="1" name="amount_usd" id="tuitionAmtInput" class="form-control" placeholder="Enter tuition amount in USD" required>
                            </div>
                        </div>
                        <button type="submit" name="pay_tuition" <?php echo $route_provider === '' ? 'disabled' : ''; ?> class="btn btn-primary rounded-pill px-4 fw-bold mt-4">Submit Tuition Request</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="card border-0 shadow-sm rounded-4 h-100">
                <div class="card-body p-4 d-flex flex-column justify-content-between gap-3">
                    <div>
                        <h6 class="fw-bold mb-3">How tuition settlement works</h6>
                        <div class="ft-timeline-item">
                            <span class="ft-num">01</span>
                            <div><strong class="d-block small">Choose University</strong><span class="small text-muted">Pick from 160+ supported universities in the dropdown or specify your institution.</span></div>
                        </div>
                        <div class="ft-timeline-item">
                            <span class="ft-num">02</span>
                            <div><strong class="d-block small">Validate Student ID</strong><span class="small text-muted">The student ID is matched against institutional records before settlement.</span></div>
                        </div>
                        <div class="ft-timeline-item">
                            <span class="ft-num">03</span>
                            <div><strong class="d-block small">Select Settlement Wallet</strong><span class="small text-muted">Use your NGN, USD, GHS or USDC wallet card balance seamlessly.</span></div>
                        </div>
                        <div class="ft-timeline-item">
                            <span class="ft-num">04</span>
                            <div><strong class="d-block small">Download Bursar Receipt</strong><span class="small text-muted">Track approval and settlement in your tuition history table below.</span></div>
                        </div>
                    </div>

                    <div class="p-3 rounded-4 bg-light border">
                        <div class="small fw-bold mb-2">Live Request Preview</div>
                        <div class="d-flex justify-content-between gap-3 small py-1"><span class="text-muted flex-shrink-0">Institution</span><strong id="sumUni" class="text-end" style="min-width:0;overflow-wrap:anywhere;">—</strong></div>
                        <div class="d-flex justify-content-between gap-3 small py-1"><span class="text-muted flex-shrink-0">Fee Type</span><strong id="sumFee" class="text-end" style="min-width:0;overflow-wrap:anywhere;">Tuition Fee</strong></div>
                        <div class="d-flex justify-content-between gap-3 small py-1"><span class="text-muted flex-shrink-0">Student ID</span><strong id="sumSid" class="text-end" style="min-width:0;overflow-wrap:anywhere;">—</strong></div>
                        <div class="d-flex justify-content-between gap-3 small py-1"><span class="text-muted flex-shrink-0">Wallet</span><strong id="sumWallet">USD</strong></div>
                        <div class="d-flex justify-content-between gap-3 small py-1 border-top mt-1 pt-2"><span class="text-muted flex-shrink-0">Amount</span><strong id="sumTuitAmt">$0.00</strong></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Tuition Request History Ledger -->
    <div class="card border-0 shadow-sm rounded-4 mt-4">
        <div class="card-body p-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                <div>
                    <h6 class="fw-bold mb-0">My Tuition Payment History</h6>
                    <span class="small text-muted">All recorded tuition requests and live validation statuses</span>
                </div>
                <span class="badge bg-secondary bg-opacity-10 text-dark"><?php echo (int)$total_tuition_req; ?> records</span>
            </div>
            <?php if ($my_requests): ?>
            <div class="table-responsive">
                <table class="table ft-table mb-0">
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Institution</th>
                            <th>Student Name</th>
                            <th>Student ID</th>
                            <th>Amount</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($my_requests as $r):
                            $p = json_decode($r['payload'] ?? '{}', true) ?: [];
                            $st = strtolower((string)($r['status'] ?? 'pending'));
                            $pill_cls = in_array($st, ['completed', 'approved', 'settled', 'success'], true) ? 'ok' : (in_array($st, ['pending', 'held', 'review'], true) ? 'warn' : 'muted');
                        ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($r['reference']); ?></strong></td>
                            <td><?php echo htmlspecialchars($p['university'] ?? '—'); ?></td>
                            <td><?php echo htmlspecialchars($p['student_name'] ?? '—'); ?></td>
                            <td><?php echo htmlspecialchars($p['student_id'] ?? '—'); ?></td>
                            <td><strong>$<?php echo number_format((float)($p['amount_usd'] ?? 0), 2); ?></strong></td>
                            <td><span class="ft-status-pill <?php echo $pill_cls; ?>"><?php echo htmlspecialchars($r['status']); ?></span></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
                <div class="p-4 text-center rounded-4 bg-light small text-muted">No tuition payment requests yet. Select an institution from the dropdown above to begin.</div>
            <?php endif; ?>
        </div>
    </div>
</section>

<script>
(function () {
    var uniSelect = document.getElementById('tuitionUniSelect');
    var customWrap = document.getElementById('tuitionCustomUniWrap');
    var customInput = document.getElementById('tuitionUniInput');
    var feeSelect = document.getElementById('tuitionFeeType');
    var walletSelect = document.getElementById('tuitionWalletCur');
    var sidInput = document.getElementById('tuitionStudentId');
    var amtInput = document.getElementById('tuitionAmtInput');
    var amtChips = document.querySelectorAll('#tuitionAmtChips [data-amt]');
    var sumUni = document.getElementById('sumUni');
    var sumFee = document.getElementById('sumFee');
    var sumSid = document.getElementById('sumSid');
    var sumWallet = document.getElementById('sumWallet');
    var sumAmt = document.getElementById('sumTuitAmt');

    function syncPreview() {
        var isOther = uniSelect && uniSelect.value === '__OTHER__';
        if (customWrap) customWrap.classList.toggle('d-none', !isOther);
        if (customInput) customInput.required = !!isOther;
        var uniVal = isOther
            ? (customInput ? customInput.value.trim() : '')
            : (uniSelect ? uniSelect.value.trim() : '');
        if (sumUni) sumUni.textContent = uniVal || '—';
        if (sumFee && feeSelect) sumFee.textContent = feeSelect.value || 'Tuition Fee';
        if (sumWallet && walletSelect) sumWallet.textContent = walletSelect.value || 'USD';
        if (sumSid && sidInput) sumSid.textContent = sidInput.value.trim() || '—';
        if (sumAmt && amtInput) {
            var v = parseFloat(amtInput.value) || 0;
            sumAmt.textContent = '$' + v.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
    }

    for (var j = 0; j < amtChips.length; j++) {
        amtChips[j].addEventListener('click', function () {
            if (amtInput) amtInput.value = this.getAttribute('data-amt');
            for (var k = 0; k < amtChips.length; k++) amtChips[k].classList.toggle('is-on', amtChips[k] === this);
            syncPreview();
        });
    }
    if (uniSelect) uniSelect.addEventListener('change', syncPreview);
    if (customInput) customInput.addEventListener('input', syncPreview);
    if (feeSelect) feeSelect.addEventListener('change', syncPreview);
    if (walletSelect) walletSelect.addEventListener('change', syncPreview);
    if (sidInput) sidInput.addEventListener('input', syncPreview);
    if (amtInput) amtInput.addEventListener('input', syncPreview);
    syncPreview();
})();
</script>
<?php bc_app_foot(); ?>
