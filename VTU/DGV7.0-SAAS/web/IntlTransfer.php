<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-config.php");
include_once(__DIR__ . "/../func/bc-fintech-services.php");
include_once(__DIR__ . "/../func/bc-fintech-klasha.php");
include_once(__DIR__ . "/../func/bc-fintech-flutterwave.php");
include_once(__DIR__ . "/../func/bc-fintech-ledger.php");

if (!isset($_SESSION["user_session"]) || !isset($get_logged_user_details)) {
    header("Location: Login.php");
    exit();
}
$vid = (int)$get_logged_user_details['vendor_id'];
$svc_user = $get_logged_user_details;
$username = (string)($svc_user['username'] ?? '');
$username_esc = mysqli_real_escape_string($connection_server, $username);

require_once __DIR__ . '/../func/bc-service-request-idempotency.php';
require_once __DIR__ . '/../func/bc-service-intake-bridge.php';
$svc_form_key = bc_svc_form_key($_POST['request_key'] ?? null);

if (!isServiceEnabled('intl_transfer')) {
    header("Location: Dashboard.php");
    exit();
}
require_once __DIR__ . '/../func/bc-service-provider-routing.php';
$provider = bc_service_route_provider($vid,'intl_transfer');
$services = bc_service_route_services($vid,'intl_transfer',$provider);
$flw_configured = function_exists('bc_fintech_provider_configured') ? bc_fintech_provider_configured($vid, 'flutterwave') : false;
$rlusd_enabled = function_exists('bc_fintech_provider_asset_enabled')
    ? bc_fintech_provider_asset_enabled($vid, 'flutterwave', 'RLUSD')
    : false;

// Ensure local multi-currency fixed virtual accounts table exists
@mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_flw_virtual_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NOT NULL,
    username VARCHAR(120) NOT NULL,
    currency VARCHAR(12) NOT NULL,
    account_name VARCHAR(180) NOT NULL,
    account_number VARCHAR(80) NOT NULL,
    bank_name VARCHAR(150) NOT NULL,
    order_ref VARCHAR(160) NOT NULL DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_flw_va (vendor_id, username, currency, account_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$active_flw_tab = trim((string)($_GET['tab'] ?? $_POST['flw_tab'] ?? 'transfers'));
$allowed_flw_tabs = ['transfers', 'stablecoins', 'invoices', 'payment_links', 'payment_plans', 'bill_payment', 'fixed_va', 'pos', 'history'];
if (!in_array($active_flw_tab, $allowed_flw_tabs, true)) {
    $active_flw_tab = 'transfers';
}

$notice = '';
$notice_type = 'info';
$generated_link = '';
$generated_invoice_email = '';
$generated_plan = null;
$flw_bill_cats = [];

// ── Handle White-Label International Payments Actions ──────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bc_validate_csrf();

    // 1. Single, Bulk, or Stablecoin (USDC / RLUSD / USDT) Cross-Border Transfer
    if (isset($_POST['send_transfer']) || isset($_POST['send_stablecoin_transfer'])) {
        $is_stable = isset($_POST['send_stablecoin_transfer']);
        $active_flw_tab = $is_stable ? 'stablecoins' : 'transfers';
        $transfer_mode = (($_POST['transfer_mode'] ?? 'single') === 'bulk') ? 'bulk' : 'single';
        $flw_route = $provider !== '' ? $provider : 'flutterwave';
        if ($provider !== '' && (!is_string($_POST['route_snapshot'] ?? null) || !hash_equals($provider, $_POST['route_snapshot']))) {
            http_response_code(409);
            exit('Service routing changed. Reload this page before submitting a new request.');
        }
        $amount_usd = (float)($_POST['amount_usd'] ?? 0);
        $dest_cur = strtoupper(trim(strip_tags((string)($_POST['currency'] ?? ($is_stable ? 'USDC' : 'USD')))));
        $network = strtoupper(trim(strip_tags((string)($_POST['stablecoin_network'] ?? ''))));
        $payload = [
            'transfer_mode' => $transfer_mode,
            'recipient_name' => trim(strip_tags((string)($_POST['recipient_name'] ?? ''))),
            'recipient_country' => trim(strip_tags((string)($_POST['recipient_country'] ?? ($network !== '' ? $network : '')))),
            'recipient_account' => trim(strip_tags((string)($_POST['recipient_account'] ?? ''))),
            'currency' => $dest_cur,
            'network' => $network,
            'amount_usd' => $amount_usd,
            'service' => trim(strip_tags((string)($_POST['service'] ?? 'global_transfer'))),
        ];
        if ($amount_usd <= 0 || $payload['recipient_name'] === '' || $payload['recipient_account'] === '') {
            $notice = 'Please complete the recipient name, account/IBAN/wallet address, and a valid amount.';
            $notice_type = 'danger';
        } else {
            $svc_result = bc_svc_request_once($vid, $svc_user, 'intl_transfer', $flw_route, $payload, $_POST['request_key'] ?? null);
            $ref = $svc_result['reference'];
            if ($ref !== '' && empty($svc_result['replayed'])) {
                bc_svc_enqueue_held_attempt($vid, $ref);
            }
            $quote_note = '';
            if ($ref !== '' && empty($svc_result['replayed'])) {
                if (in_array($payload['currency'], ['USDC', 'RLUSD', 'USDT'], true)) {
                    $quote_note = ' Indicative stablecoin parity: 1 USD ≈ 1.00 ' . $payload['currency'] . ($network !== '' ? ' (' . $network . ')' : '') . ' (fees confirmed at settlement).';
                } elseif (function_exists('bc_flw_endpoint')) {
                    $q = bc_flw_endpoint($vid, 'transfer_rates', 'GET', [
                        'source_currency' => 'USD',
                        'destination_currency' => $payload['currency'],
                        'amount' => $amount_usd,
                    ]);
                    $qd = (isset($q['json']['data']) && is_array($q['json']['data'])) ? $q['json']['data'] : [];
                    if (!empty($q['ok']) && isset($qd['rate']) && is_numeric($qd['rate'])) {
                        $quote_note = ' Indicative live rate: 1 USD = ' . $qd['rate'] . ' ' . $payload['currency'] . ' (fees confirmed at settlement).';
                    }
                } elseif ($flw_route === 'klasha' && function_exists('bc_klasha_fx_quote')) {
                    $q = bc_klasha_fx_quote($vid, ['sourceCurrency' => 'USD', 'sourceAmount' => number_format($amount_usd, 2, '.', ''), 'destinationCurrency' => $payload['currency'], 'mode' => 'SOURCE']);
                    $qd = (isset($q['json']['data']) && is_array($q['json']['data'])) ? $q['json']['data'] : [];
                    if (!empty($q['ok']) && isset($qd['destinationAmount'])) {
                        $quote_note = ' Indicative live quote: $' . number_format($amount_usd, 2) . ' ≈ ' . number_format((float)$qd['destinationAmount'], 2) . ' ' . $payload['currency'];
                    }
                }
            }
            $notice = $ref !== ''
                ? ($is_stable ? $payload['currency'] . ' transfer' : ucfirst($transfer_mode) . ' transfer') . " request received ($ref).$quote_note"
                : bc_svc_retry_message($svc_result);
            $notice_type = $ref !== '' ? 'success' : 'danger';
            if (isset($svc_result) && !empty($svc_result['ok']) && !empty($svc_result['replayed'])) {
                $notice = 'Existing request recovered; no new request was created. ' . $notice;
            }
        }
    }

    // 2. Invoice / Payment Link creation
    elseif (isset($_POST['create_flw_link']) || isset($_POST['create_flw_invoice'])) {
        $is_inv = isset($_POST['create_flw_invoice']);
        $active_flw_tab = $is_inv ? 'invoices' : 'payment_links';
        $link_amt = (float)($_POST['link_amount'] ?? 0);
        $link_cur = strtoupper(trim(strip_tags((string)($_POST['link_currency'] ?? 'NGN'))));
        $payer_email = trim((string)($_POST['payer_email'] ?? ($svc_user['email'] ?? '')));
        $link_title = trim(strip_tags((string)($_POST['link_title'] ?? ($is_inv ? 'Payment Invoice' : 'Payment Link'))));
        if ($link_amt < 1 || !in_array($link_cur, ['NGN', 'USD', 'GBP', 'EUR'], true) || !filter_var($payer_email, FILTER_VALIDATE_EMAIL)) {
            $notice = 'Enter a valid amount (>= 1), supported currency (NGN/USD/GBP/EUR), and payer email.';
            $notice_type = 'danger';
        } elseif (!isServiceEnabled('flutterwave', $vid) && !$flw_configured) {
            $notice = 'Payment-link collection is not configured on this platform yet.';
            $notice_type = 'warning';
        } else {
            $ref = ($is_inv ? 'INV-' : 'FLWL-') . bin2hex(random_bytes(12));
            $ref_esc = mysqli_real_escape_string($connection_server, $ref);
            $saved_c = @mysqli_query($connection_server, "INSERT INTO sas_user_payment_checkouts (vendor_id, username, reference, status) VALUES ($vid, '$username_esc', '$ref_esc', '1')");
            $saved_i = function_exists('bc_q')
                ? (bc_q("INSERT INTO sas_secure_payment_intents (reference, vendor_id, username, provider, currency, amount) VALUES (?,?,?,'flutterwave',?,?)", [$ref, $vid, $username, $link_cur, number_format($link_amt, 2, '.', '')]) === true)
                : false;
            if ($saved_c && $saved_i) {
                $resp = bc_flw_create_payment_link($vid, [
                    'tx_ref' => $ref,
                    'amount' => number_format($link_amt, 2, '.', ''),
                    'currency' => $link_cur,
                    'redirect_url' => 'https://' . bc_safe_host() . '/web/InvoiceReturn.php',
                    'customer' => ['email' => $payer_email, 'name' => trim(($svc_user['firstname'] ?? '') . ' ' . ($svc_user['lastname'] ?? ''))],
                    'customizations' => ['title' => $link_title, 'description' => ($is_inv ? 'Invoice ' : 'Payment ') . $ref],
                    'meta' => ['vendor_id' => $vid, 'reference' => $ref],
                ]);
                $candidate = (string)($resp['json']['data']['link'] ?? '');
                $parts = parse_url($candidate);
                if (!empty($resp['ok']) && is_array($parts) && ($parts['scheme'] ?? '') === 'https') {
                    $generated_link = $candidate;
                    $generated_invoice_email = $payer_email;
                    $notice = ($is_inv ? 'Invoice' : 'Payment link') . " generated ($ref). Funds credit only after verified settlement confirmation.";
                    $notice_type = 'success';
                } else {
                    $notice = 'Could not generate checkout link right now (' . ($resp['json']['message'] ?? $resp['error'] ?? 'Gateway error') . ').';
                    $notice_type = 'warning';
                }
            } else {
                $notice = 'Could not register payment intent. Please try again.';
                $notice_type = 'danger';
            }
        }
    }

    // 3. Payment Plans (Recurring Billing)
    elseif (isset($_POST['create_flw_plan'])) {
        $active_flw_tab = 'payment_plans';
        $plan_name = trim(strip_tags((string)($_POST['plan_name'] ?? '')));
        $plan_amt = (float)($_POST['plan_amount'] ?? 0);
        $plan_int = strtolower(trim(strip_tags((string)($_POST['plan_interval'] ?? 'monthly'))));
        $plan_cur = strtoupper(trim(strip_tags((string)($_POST['plan_currency'] ?? 'NGN'))));
        if ($plan_name === '' || $plan_amt <= 0 || !in_array($plan_int, ['daily', 'weekly', 'monthly', 'quarterly', 'yearly'], true)) {
            $notice = 'Provide a plan name, valid amount, and billing interval.';
            $notice_type = 'danger';
        } else {
            $resp = bc_flw_create_payment_plan($vid, [
                'amount' => number_format($plan_amt, 2, '.', ''),
                'name' => $plan_name,
                'interval' => $plan_int,
                'currency' => $plan_cur,
            ]);
            if (!empty($resp['ok']) && is_array($resp['json']['data'] ?? null)) {
                $generated_plan = $resp['json']['data'];
                $notice = "Recurring payment plan \"$plan_name\" created successfully.";
                $notice_type = 'success';
            } else {
                $notice = 'Payment plan response: ' . (string)($resp['json']['message'] ?? $resp['error'] ?? 'Check payment gateway configuration.');
                $notice_type = 'warning';
            }
        }
    }

    // 4. Fixed Virtual Account Creation (Supported Flutterwave VA currencies: NGN, GHS, KES, EGP)
    elseif (isset($_POST['create_flw_va'])) {
        $active_flw_tab = 'fixed_va';
        $va_cur = strtoupper(trim(strip_tags((string)($_POST['flw_va_currency'] ?? 'NGN'))));
        $va_bvn = trim(strip_tags((string)($_POST['flw_va_bvn'] ?? '')));
        $supported_va_currencies = ['NGN', 'GHS', 'KES', 'EGP'];
        if (!in_array($va_cur, $supported_va_currencies, true)) {
            $notice = 'Fixed virtual accounts on this rail support NGN, GHS, KES, or EGP. USD, GBP, and EUR virtual accounts are not issued via this endpoint.';
            $notice_type = 'danger';
        } elseif ($va_cur === 'NGN' && !preg_match('/^\d{11}$/', $va_bvn)) {
            $notice = 'Enter a valid 11-digit BVN to provision a permanent NGN virtual account.';
            $notice_type = 'danger';
        } else {
            $tx_ref = 'VA-' . strtoupper(bin2hex(random_bytes(6)));
            $va_first = trim((string)($svc_user['firstname'] ?? ''));
            $va_last = trim((string)($svc_user['lastname'] ?? ''));
            if ($va_first === '') $va_first = $username !== '' ? $username : 'Customer';
            if ($va_last === '') $va_last = 'User';
            $va_narration = substr(trim($va_first . ' ' . $va_last), 0, 35);
            $va_payload = [
                'email' => (string)($svc_user['email'] ?? ''),
                'is_permanent' => true,
                'tx_ref' => $tx_ref,
                'currency' => $va_cur,
                'firstname' => $va_first,
                'lastname' => $va_last,
                'narration' => $va_narration,
            ];
            if ($va_cur === 'NGN' && $va_bvn !== '') {
                $va_payload['bvn'] = $va_bvn;
            }
            $va_phone = trim((string)($svc_user['phone_number'] ?? ''));
            if ($va_phone !== '') {
                $va_payload['phonenumber'] = $va_phone;
            }
            $resp = bc_flw_create_virtual_account($vid, $va_payload);
            if (!empty($resp['ok']) && is_array($resp['json']['data'] ?? null)) {
                $d = $resp['json']['data'];
                $acct_no = trim((string)($d['account_number'] ?? ''));
                $bank_name = trim((string)($d['bank_name'] ?? ($va_cur . ' Virtual Bank')));
                $acct_name = trim((string)($d['account_name'] ?? ($va_first . ' ' . $va_last)));
                $oref = trim((string)($d['order_ref'] ?? $tx_ref));
                if ($acct_no !== '') {
                    $c_e = mysqli_real_escape_string($connection_server, $va_cur);
                    $an_e = mysqli_real_escape_string($connection_server, $acct_name);
                    $num_e = mysqli_real_escape_string($connection_server, $acct_no);
                    $bn_e = mysqli_real_escape_string($connection_server, $bank_name);
                    $or_e = mysqli_real_escape_string($connection_server, $oref);
                    @mysqli_query($connection_server, "INSERT IGNORE INTO sas_flw_virtual_accounts (vendor_id, username, currency, account_name, account_number, bank_name, order_ref)
                        VALUES ($vid, '$username_esc', '$c_e', '$an_e', '$num_e', '$bn_e', '$or_e')");
                    $notice = "Fixed $va_cur virtual account provisioned: $bank_name — $acct_no.";
                    $notice_type = 'success';
                } else {
                    $notice = 'No account number returned. Verify KYC/BVN or merchant currency activation.';
                    $notice_type = 'warning';
                }
            } else {
                $notice = 'Fixed virtual account response: ' . (string)($resp['json']['message'] ?? $resp['error'] ?? 'Check payment gateway configuration.');
                $notice_type = 'warning';
            }
        }
    }
}

// Fetch live bill categories when viewing bill payment tab
if ($active_flw_tab === 'bill_payment' && $flw_configured && function_exists('bc_flw_bills_categories')) {
    $cats = bc_flw_bills_categories($vid);
    if (!empty($cats['ok']) && is_array($cats['json']['data'] ?? null)) {
        $flw_bill_cats = array_slice($cats['json']['data'], 0, 8);
    }
}

// Live balances + virtual accounts + transaction history
$bal_ngn = (float)(bc_fintech_ledger_balance($vid, $username, 'NGN') ?? 0);
$bal_usd = (float)(bc_fintech_ledger_balance($vid, $username, 'USD') ?? 0);
$bal_usdc = (float)(bc_fintech_ledger_balance($vid, $username, 'USDC') ?? 0);
$bal_usdt = (float)(bc_fintech_ledger_balance($vid, $username, 'USDT') ?? 0);

$flw_vas = [];
$q_fva = @mysqli_query($connection_server, "SELECT currency, account_name, account_number, bank_name, order_ref, created_at FROM sas_flw_virtual_accounts WHERE vendor_id='$vid' AND username='$username_esc' ORDER BY id DESC");
if ($q_fva) {
    while ($r = mysqli_fetch_assoc($q_fva)) $flw_vas[] = $r;
}
$local_ngn_banks = function_exists('getUserVirtualBank') ? getUserVirtualBank() : [];

$my_requests = bc_svc_requests_for_user($vid, (int)$svc_user['id'], 'intl_transfer');
$flw_ledger_txs = [];
$q_ftx = @mysqli_query($connection_server, "SELECT currency_code, direction, amount, balance_after, provider, reference, created_at FROM sas_fintech_ledger WHERE vendor_id='$vid' AND username='$username_esc' AND provider='flutterwave' ORDER BY id DESC LIMIT 40");
if ($q_ftx) {
    while ($r = mysqli_fetch_assoc($q_ftx)) $flw_ledger_txs[] = $r;
}

$vendor_brand = trim((string)($get_all_site_details['site_title'] ?? ''));
if ($vendor_brand === '') {
    $vendor_brand = 'Platform';
}

include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("International Payments | " . $vendor_brand);
bc_app_sidebar();
bc_app_topbar(array("title" => "INTERNATIONAL PAYMENTS", "crumb" => "Wallet & Transfers / International Payments"));
?>
<style>
    .flw-shell { display: grid; grid-template-columns: 252px minmax(0, 1fr); gap: 20px; align-items: start; }
    .flw-shell > * { min-width: 0; }
    .flw-nav {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 14px;
        box-shadow: 0 4px 16px rgba(15, 23, 42, .04); position: sticky; top: 82px;
    }
    .flw-mobile-bar {
        display: none; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;
        background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 10px 14px;
        margin-bottom: 12px; box-shadow: 0 4px 12px rgba(15, 23, 42, .04);
    }
    .flw-nav-head { font-size: .72rem; font-weight: 800; text-transform: uppercase; letter-spacing: .07em; color: #94a3b8; padding: 8px 10px 6px; }
    .flw-nav-link {
        display: flex; align-items: center; justify-content: space-between; width: 100%; gap: 8px;
        padding: 9px 12px; border-radius: 10px; color: #334155; font-size: .85rem; font-weight: 600;
        text-decoration: none; transition: all .15s ease; margin-bottom: 2px;
    }
    .flw-nav-link:hover { background: #f8fafc; color: #0f172a; }
    .flw-nav-link.is-active { background: rgba(var(--bs-primary-rgb), .12); color: var(--brand, #0f766e); font-weight: 800; }
    .flw-sublist { padding-left: 16px; border-left: 2px solid #e2e8f0; margin: 4px 0 8px 14px; }
    .flw-subitem {
        display: block; padding: 6px 10px; border-radius: 8px; font-size: .81rem; font-weight: 600;
        color: #475569; text-decoration: none;
    }
    .flw-subitem:hover { background: #f1f5f9; color: var(--brand, #0f766e); }

    .wl-new-badge {
        display: inline-flex; align-items: center; padding: 2px 7px; border-radius: 999px;
        font-size: .62rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase;
        background: rgba(var(--bs-primary-rgb), .14); color: var(--brand, #0f766e); flex: none;
    }
    .flw-pill-btn.is-active .wl-new-badge {
        background: rgba(255, 255, 255, .24); color: #fff;
    }

    .flw-board-pills { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 18px; }
    .flw-pill-btn {
        display: inline-flex; align-items: center; gap: 7px;
        padding: 8px 14px; border-radius: 999px; font-size: .82rem; font-weight: 700;
        border: 1px solid #e2e8f0; background: #fff; color: #334155; text-decoration: none;
        transition: all .15s ease;
    }
    .flw-pill-btn:hover { border-color: var(--brand, #0f766e); color: var(--brand, #0f766e); }
    .flw-pill-btn.is-active { background: var(--brand, #0f766e); border-color: var(--brand, #0f766e); color: #fff; }

    .flw-acct-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; margin-bottom: 22px; }
    .flw-acct-card {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 16px;
        box-shadow: 0 4px 16px rgba(15, 23, 42, .04); display: flex; flex-direction: column; justify-content: space-between; gap: 10px;
        min-width: 0;
    }
    .flw-cur-pill { display: flex; align-items: center; justify-content: space-between; gap: 8px; width: 100%; font-weight: 800; font-size: .84rem; color: #334155; }
    .flw-cur-left { display: inline-flex; align-items: center; gap: 8px; min-width: 0; }
    .flw-flag {
        width: 28px; height: 28px; flex: 0 0 28px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center;
        font-size: .72rem; font-weight: 800;
    }
    .flw-bal { font-size: clamp(1.1rem, 2.6vw, 1.3rem); font-weight: 800; color: #0f172a; letter-spacing: -.02em; overflow-wrap: anywhere; }
    .flw-card {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 20px;
        box-shadow: 0 4px 16px rgba(15, 23, 42, .04); margin-bottom: 20px; min-width: 0;
    }
    .flw-va-num {
        font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-weight: 800;
        font-size: clamp(1rem, 4vw, 1.25rem); overflow-wrap: anywhere; word-break: break-all;
    }
    .flw-tx-search { width: 220px; max-width: 100%; }
    .flw-table th {
        font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em;
        color: #64748b; background: #f8fafc; padding: 11px 14px; border-bottom: 1px solid #e2e8f0; white-space: nowrap;
    }
    .flw-table td { padding: 12px 14px; border-bottom: 1px solid #f1f5f9; font-size: .84rem; vertical-align: middle; }
    @media (max-width: 1199px) { .flw-acct-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 992px) {
        .flw-shell { grid-template-columns: 1fr; }
        .flw-nav { position: static; display: none; }
        .flw-mobile-bar { display: flex; }
        .flw-board-pills {
            flex-wrap: nowrap; overflow-x: auto; -webkit-overflow-scrolling: touch;
            scrollbar-width: none; padding-bottom: 4px; margin-bottom: 14px;
        }
        .flw-board-pills::-webkit-scrollbar { display: none; }
        .flw-pill-btn { flex: 0 0 auto; white-space: nowrap; }
    }
    @media (max-width: 576px) {
        .flw-acct-grid { grid-template-columns: 1fr; gap: 12px; }
        .flw-acct-card { padding: 14px; }
        .flw-card { padding: 15px; border-radius: 14px; }
        .flw-tx-search { width: 100%; }
        .flw-table th, .flw-table td { padding: 10px 10px; font-size: .8rem; }
        .flw-card form button[type="submit"] { width: 100%; }
    }
</style>

<section class="section dashboard">
    <div class="flw-shell">
        <!-- White-Label International Payments Left Sidebar Menu -->
        <aside class="flw-nav">
            <div class="d-flex align-items-center justify-content-between px-2 pb-2 border-bottom mb-2">
                <div>
                    <strong class="d-block" style="font-size:.95rem;">Global Payments</strong>
                    <span class="small text-muted"><?php echo htmlspecialchars($vendor_brand, ENT_QUOTES, 'UTF-8'); ?> International</span>
                </div>
                <span class="badge <?php echo $flw_configured ? 'bg-success bg-opacity-10 text-success' : 'bg-warning bg-opacity-10 text-warning'; ?> rounded-pill">
                    <?php echo $flw_configured ? 'Active' : 'Setup'; ?>
                </span>
            </div>

            <div class="flw-nav-head">Payment Services</div>
            <a href="IntlTransfer.php?tab=transfers" class="flw-nav-link <?php echo $active_flw_tab === 'transfers' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-arrow-left-right me-2"></i>Transfers</span><span class="wl-new-badge">NEW</span>
            </a>
            <a href="IntlTransfer.php?tab=stablecoins" class="flw-nav-link <?php echo $active_flw_tab === 'stablecoins' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-coin me-2"></i>USDC &amp; RLUSD</span><span class="wl-new-badge">NEW</span>
            </a>
            <a href="IntlTransfer.php?tab=invoices" class="flw-nav-link <?php echo $active_flw_tab === 'invoices' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-file-earmark-text me-2"></i>Invoices</span><span class="wl-new-badge">NEW</span>
            </a>
            <a href="IntlTransfer.php?tab=payment_links" class="flw-nav-link <?php echo $active_flw_tab === 'payment_links' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-link-45deg me-2"></i>Payment links</span><span class="wl-new-badge">NEW</span>
            </a>
            <a href="IntlTransfer.php?tab=payment_plans" class="flw-nav-link <?php echo $active_flw_tab === 'payment_plans' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-calendar2-check me-2"></i>Payment plans</span><span class="wl-new-badge">NEW</span>
            </a>

            <a href="IntlTransfer.php?tab=bill_payment" class="flw-nav-link <?php echo $active_flw_tab === 'bill_payment' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-receipt-cutoff me-2"></i>Bill payment</span>
                <i class="bi bi-chevron-down small"></i>
            </a>
            <div class="flw-sublist">
                <a href="Airtime.php" class="flw-subitem">Airtime</a>
                <a href="Data.php" class="flw-subitem">Mobile data service</a>
                <a href="Electric.php" class="flw-subitem">Utility bill payment</a>
                <a href="Cable.php" class="flw-subitem">Cable bill payment</a>
            </div>

            <a href="IntlTransfer.php?tab=fixed_va" class="flw-nav-link <?php echo $active_flw_tab === 'fixed_va' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-bank me-2"></i>Fixed virtual accounts</span><span class="wl-new-badge">NEW</span>
            </a>
            <a href="IntlTransfer.php?tab=pos" class="flw-nav-link <?php echo $active_flw_tab === 'pos' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-calculator me-2"></i>Point of Sale (POS)</span><span class="wl-new-badge">NEW</span>
            </a>
            <a href="IntlTransfer.php?tab=history" class="flw-nav-link <?php echo $active_flw_tab === 'history' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-clock-history me-2"></i>Transactions</span>
            </a>

            <div class="flw-nav-head mt-2">Multi-Currency Desk</div>
            <a href="FinPay.php" class="flw-nav-link">
                <span><i class="bi bi-globe2 me-2"></i>FinPay Multi-Currency</span><span class="wl-new-badge">NEW</span>
            </a>
        </aside>

        <div>
            <div class="flw-mobile-bar">
                <div class="d-flex align-items-center gap-2 min-w-0">
                    <strong style="font-size:.92rem;">Global Payments</strong>
                    <span class="badge <?php echo $flw_configured ? 'bg-success bg-opacity-10 text-success' : 'bg-warning bg-opacity-10 text-warning'; ?> rounded-pill">
                        <?php echo $flw_configured ? 'Active' : 'Setup'; ?>
                    </span>
                </div>
                <a href="FinPay.php" class="btn btn-sm btn-outline-primary rounded-pill px-3 fw-bold">
                    <i class="bi bi-globe2 me-1"></i>FinPay Desk
                </a>
            </div>
            <!-- Service Board Action Pills -->
            <div class="flw-board-pills">
                <a href="IntlTransfer.php?tab=transfers" class="flw-pill-btn <?php echo $active_flw_tab === 'transfers' ? 'is-active' : ''; ?>"><i class="bi bi-arrow-left-right"></i> Transfers <span class="wl-new-badge">NEW</span></a>
                <a href="IntlTransfer.php?tab=stablecoins" class="flw-pill-btn <?php echo $active_flw_tab === 'stablecoins' ? 'is-active' : ''; ?>"><i class="bi bi-coin"></i> USDC &amp; RLUSD <span class="wl-new-badge">NEW</span></a>
                <a href="IntlTransfer.php?tab=invoices" class="flw-pill-btn <?php echo $active_flw_tab === 'invoices' ? 'is-active' : ''; ?>"><i class="bi bi-file-earmark-text"></i> Invoices <span class="wl-new-badge">NEW</span></a>
                <a href="IntlTransfer.php?tab=payment_links" class="flw-pill-btn <?php echo $active_flw_tab === 'payment_links' ? 'is-active' : ''; ?>"><i class="bi bi-link-45deg"></i> Payment links <span class="wl-new-badge">NEW</span></a>
                <a href="IntlTransfer.php?tab=payment_plans" class="flw-pill-btn <?php echo $active_flw_tab === 'payment_plans' ? 'is-active' : ''; ?>"><i class="bi bi-calendar2-check"></i> Payment plans <span class="wl-new-badge">NEW</span></a>
                <a href="IntlTransfer.php?tab=bill_payment" class="flw-pill-btn <?php echo $active_flw_tab === 'bill_payment' ? 'is-active' : ''; ?>"><i class="bi bi-receipt-cutoff"></i> Bill payment</a>
                <a href="IntlTransfer.php?tab=fixed_va" class="flw-pill-btn <?php echo $active_flw_tab === 'fixed_va' ? 'is-active' : ''; ?>"><i class="bi bi-bank"></i> Fixed virtual accounts <span class="wl-new-badge">NEW</span></a>
                <a href="IntlTransfer.php?tab=pos" class="flw-pill-btn <?php echo $active_flw_tab === 'pos' ? 'is-active' : ''; ?>"><i class="bi bi-calculator"></i> Point of Sale (POS) <span class="wl-new-badge">NEW</span></a>
            </div>

            <?php if ($notice !== ''): ?>
                <div class="alert alert-<?php echo htmlspecialchars($notice_type, ENT_QUOTES, 'UTF-8'); ?> rounded-4 small mb-3">
                    <?php echo htmlspecialchars($notice, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <!-- Major-Country Virtual Bank Accounts & Stablecoin Cards -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <div>
                    <h5 class="fw-bold mb-0">My Virtual Bank &amp; Stablecoin Accounts</h5>
                    <span class="small text-muted">Major-country multi-currency balances, dedicated virtual accounts, USDC &amp; RLUSD</span>
                </div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3 fw-bold" onclick="flwToggleBalances()">
                        <i class="bi bi-eye-slash me-1" id="flwEyeIco"></i><span id="flwEyeTxt">Hide balances</span>
                    </button>
                    <button type="button" class="btn btn-sm btn-primary rounded-pill px-3 fw-bold" onclick="var f=document.getElementById('flwActionBoard');if(f){f.scrollIntoView({behavior:'smooth',block:'start'});}">
                        <i class="bi bi-plus-lg me-1"></i> New Transfer
                    </button>
                </div>
            </div>

            <div class="flw-acct-grid">
                <div class="flw-acct-card">
                    <div>
                        <div class="flw-cur-pill mb-2">
                            <span class="flw-cur-left"><span class="flw-flag" style="background:#ecfdf5;color:#047857;">NG</span> NGN balance</span>
                            <span class="badge bg-success bg-opacity-10 text-success rounded-pill">Active</span>
                        </div>
                        <div class="flw-bal" data-flw-bal="1" data-flw-real="NGN <?php echo number_format($bal_ngn, 2); ?>" data-flw-mask="NGN ••••••">NGN <?php echo number_format($bal_ngn, 2); ?></div>
                    </div>
                    <a href="IntlTransfer.php?tab=fixed_va" class="btn btn-sm btn-outline-secondary rounded-3 fw-semibold">View account details</a>
                </div>

                <div class="flw-acct-card">
                    <div>
                        <div class="flw-cur-pill mb-2">
                            <span class="flw-cur-left"><span class="flw-flag" style="background:#eff6ff;color:#1d4ed8;">US</span> USD balance</span>
                            <span class="badge bg-primary bg-opacity-10 text-primary rounded-pill">Transfers</span>
                        </div>
                        <div class="flw-bal" data-flw-bal="1" data-flw-real="USD <?php echo number_format($bal_usd, 2); ?>" data-flw-mask="USD ••••••">USD <?php echo number_format($bal_usd, 2); ?></div>
                    </div>
                    <a href="IntlTransfer.php?tab=transfers" class="btn btn-sm btn-outline-secondary rounded-3 fw-semibold">Send USD transfer</a>
                </div>

                <div class="flw-acct-card">
                    <div>
                        <div class="flw-cur-pill mb-2">
                            <span class="flw-cur-left"><span class="flw-flag" style="background:#f5f3ff;color:#5b21b6;">GB</span> GBP balance</span>
                            <span class="badge bg-light text-dark border rounded-pill">Transfers</span>
                        </div>
                        <div class="flw-bal" data-flw-bal="1" data-flw-real="GBP 0.00" data-flw-mask="GBP ••••••">GBP 0.00</div>
                    </div>
                    <a href="IntlTransfer.php?tab=transfers" class="btn btn-sm btn-outline-secondary rounded-3 fw-semibold">Send GBP transfer</a>
                </div>

                <div class="flw-acct-card">
                    <div>
                        <div class="flw-cur-pill mb-2">
                            <span class="flw-cur-left"><span class="flw-flag" style="background:#fef3c7;color:#92400e;">EU</span> EUR balance</span>
                            <span class="badge bg-light text-dark border rounded-pill">Transfers</span>
                        </div>
                        <div class="flw-bal" data-flw-bal="1" data-flw-real="EUR 0.00" data-flw-mask="EUR ••••••">EUR 0.00</div>
                    </div>
                    <a href="IntlTransfer.php?tab=transfers" class="btn btn-sm btn-outline-secondary rounded-3 fw-semibold">Send EUR transfer</a>
                </div>

                <div class="flw-acct-card">
                    <div>
                        <div class="flw-cur-pill mb-2">
                            <span class="flw-cur-left"><span class="flw-flag" style="background:#eff6ff;color:#2563eb;">$</span> USDC balance</span>
                            <span class="wl-new-badge">NEW</span>
                        </div>
                        <div class="flw-bal" data-flw-bal="1" data-flw-real="USDC <?php echo number_format($bal_usdc, 2); ?>" data-flw-mask="USDC ••••••">USDC <?php echo number_format($bal_usdc, 2); ?></div>
                    </div>
                    <a href="IntlTransfer.php?tab=stablecoins" class="btn btn-sm btn-outline-secondary rounded-3 fw-semibold">Send / Receive USDC</a>
                </div>

                <div class="flw-acct-card">
                    <div>
                        <div class="flw-cur-pill mb-2">
                            <span class="flw-cur-left"><span class="flw-flag" style="background:#f0fdfa;color:#0f766e;">R</span> RLUSD (Ripple USD)</span>
                            <span class="wl-new-badge"><?php echo $rlusd_enabled ? 'ACTIVE' : 'NEW'; ?></span>
                        </div>
                        <div class="flw-bal" data-flw-bal="1" data-flw-real="RLUSD 0.00" data-flw-mask="RLUSD ••••••">RLUSD 0.00</div>
                    </div>
                    <a href="IntlTransfer.php?tab=stablecoins" class="btn btn-sm btn-outline-secondary rounded-3 fw-semibold">Send / Request RLUSD</a>
                </div>
            </div>

            <!-- Interactive White-Label Service Board -->
            <div id="flwActionBoard">
                <?php if ($active_flw_tab === 'transfers'): ?>
                <div class="flw-card">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <div>
                            <h6 class="fw-bold mb-0">Transfers (Single &amp; Bulk Cross-Border) <span class="wl-new-badge ms-1">NEW</span></h6>
                            <span class="small text-muted">Initiate single or bulk international fiat &amp; stablecoin (USDC / RLUSD) transfers</span>
                        </div>
                        <span class="badge bg-primary bg-opacity-10 text-primary">Global Transfers</span>
                    </div>
                    <form method="post" class="row g-3">
                        <input type="hidden" name="request_key" value="<?php echo htmlspecialchars($svc_form_key, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="route_snapshot" value="<?php echo htmlspecialchars($provider, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo bc_csrf_field(); ?>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Transfer Mode</label>
                            <select name="transfer_mode" class="form-select">
                                <option value="single">Single Transfer</option>
                                <option value="bulk">Bulk Transfer Batch</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Service Corridor</label>
                            <select name="service" class="form-select">
                                <?php if ($services): foreach ($services as $slug => $svc): ?>
                                    <option value="<?php echo htmlspecialchars($slug, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($svc['label'], ENT_QUOTES, 'UTF-8'); ?></option>
                                <?php endforeach; else: ?>
                                    <option value="global_transfer">Global International Transfer</option>
                                <?php endif; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Destination Currency / Stablecoin</label>
                            <select name="currency" id="intlDestCurrency" class="form-select">
                                <option value="USD">USD — US Dollar</option>
                                <option value="GBP">GBP — British Pound</option>
                                <option value="EUR">EUR — Euro</option>
                                <option value="NGN">NGN — Nigerian Naira</option>
                                <option value="KES">KES — Kenyan Shilling</option>
                                <option value="USDC">USDC — USD Coin (Stablecoin)</option>
                                <option value="RLUSD">RLUSD — Ripple USD (Stablecoin)</option>
                                <option value="USDT">USDT — Tether USD (Stablecoin)</option>
                            </select>
                        </div>
                        <div class="col-md-4" id="intlNetworkWrap" style="display:none;">
                            <label class="form-label small fw-bold">Stablecoin Network</label>
                            <select name="stablecoin_network" class="form-select">
                                <option value="">Select network...</option>
                                <option value="ERC20">Ethereum (ERC20)</option>
                                <option value="XRPL">XRP Ledger (XRPL · RLUSD)</option>
                                <option value="SOL">Solana (SPL)</option>
                                <option value="BASE">Base</option>
                                <option value="TRC20">TRON (TRC20)</option>
                                <option value="STELLAR">Stellar</option>
                            </select>
                        </div>
                        <div class="col-md-4"><label class="form-label small fw-bold">Recipient Name</label><input type="text" name="recipient_name" class="form-control" required></div>
                        <div class="col-md-4"><label class="form-label small fw-bold">Account / IBAN / Wallet Address</label><input type="text" name="recipient_account" class="form-control" placeholder="Bank account, IBAN, or USDC/RLUSD address" required></div>
                        <div class="col-md-4"><label class="form-label small fw-bold">Recipient Country / Network</label><input type="text" name="recipient_country" class="form-control" placeholder="e.g. United States, UK, XRPL"></div>
                        <div class="col-md-4"><label class="form-label small fw-bold">Amount (USD Equivalent)</label><input type="number" step="0.01" min="1" name="amount_usd" class="form-control" required></div>
                        <div class="col-12">
                            <button type="submit" name="send_transfer" class="btn btn-primary rounded-pill px-4 fw-bold">Submit International Transfer</button>
                        </div>
                    </form>
                </div>
                <?php endif; ?>

                <?php if ($active_flw_tab === 'stablecoins'): ?>
                <div class="flw-card">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <div>
                            <h6 class="fw-bold mb-0">Stablecoin Transfers (USDC &amp; RLUSD) <span class="wl-new-badge ms-1">NEW</span></h6>
                            <span class="small text-muted">Send cross-border stablecoin settlements in USDC, RLUSD (Ripple USD), or USDT. Current USDC: <?php echo number_format($bal_usdc, 2); ?> · USDT: <?php echo number_format($bal_usdt, 2); ?></span>
                        </div>
                        <span class="badge bg-success bg-opacity-10 text-success"><?php echo $rlusd_enabled ? 'RLUSD Enabled' : 'USDC / RLUSD Ready'; ?></span>
                    </div>
                    <form method="post" class="row g-3">
                        <input type="hidden" name="request_key" value="<?php echo htmlspecialchars($svc_form_key, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="route_snapshot" value="<?php echo htmlspecialchars($provider, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="service" value="<?php echo htmlspecialchars(isset($services['stablecoins']) ? 'stablecoins' : (array_key_first($services) ?: 'global_transfer'), ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo bc_csrf_field(); ?>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Stablecoin Asset</label>
                            <select name="currency" class="form-select">
                                <option value="USDC">USDC — USD Coin</option>
                                <option value="RLUSD">RLUSD — Ripple USD</option>
                                <option value="USDT">USDT — Tether USD</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Settlement Network</label>
                            <select name="stablecoin_network" class="form-select">
                                <option value="XRPL">XRP Ledger (XRPL · RLUSD)</option>
                                <option value="ERC20">Ethereum (ERC20)</option>
                                <option value="SOL">Solana (SPL)</option>
                                <option value="BASE">Base</option>
                                <option value="TRC20">TRON (TRC20)</option>
                                <option value="STELLAR">Stellar</option>
                            </select>
                        </div>
                        <div class="col-md-4"><label class="form-label small fw-bold">Amount (USD)</label><input type="number" step="0.01" min="1" name="amount_usd" class="form-control" required></div>
                        <div class="col-md-6"><label class="form-label small fw-bold">Recipient Name / Desk</label><input type="text" name="recipient_name" class="form-control" required></div>
                        <div class="col-md-6"><label class="form-label small fw-bold">Destination Wallet Address (USDC / RLUSD)</label><input type="text" name="recipient_account" class="form-control" placeholder="0x... or r... (XRPL)" required></div>
                        <div class="col-12">
                            <button type="submit" name="send_stablecoin_transfer" class="btn btn-primary rounded-pill px-4 fw-bold">Submit Stablecoin Transfer</button>
                        </div>
                    </form>
                </div>
                <?php endif; ?>

                <?php if ($active_flw_tab === 'invoices' || $active_flw_tab === 'payment_links'): $is_inv = ($active_flw_tab === 'invoices'); ?>
                <div class="flw-card">
                    <h6 class="fw-bold mb-1"><?php echo $is_inv ? 'Payment Invoices' : 'Payment Links'; ?> <span class="wl-new-badge ms-1">NEW</span></h6>
                    <p class="small text-muted mb-3">Create a secure shareable <?php echo $is_inv ? 'invoice' : 'payment link'; ?> in NGN, USD, GBP, or EUR. Funds credit only after verified settlement.</p>
                    <form method="post" class="row g-3">
                        <?php echo bc_csrf_field(); ?>
                        <div class="col-md-3"><label class="form-label small fw-bold">Currency</label><select name="link_currency" class="form-select"><option value="NGN">NGN</option><option value="USD">USD</option><option value="GBP">GBP</option><option value="EUR">EUR</option></select></div>
                        <div class="col-md-3"><label class="form-label small fw-bold">Amount</label><input type="number" step="0.01" min="1" name="link_amount" class="form-control" required></div>
                        <div class="col-md-3"><label class="form-label small fw-bold">Payer Email</label><input type="email" name="payer_email" class="form-control" value="<?php echo htmlspecialchars((string)($svc_user['email'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" required></div>
                        <div class="col-md-3"><label class="form-label small fw-bold">Title</label><input type="text" name="link_title" class="form-control" value="<?php echo $is_inv ? 'Service Invoice' : 'Checkout Payment'; ?>"></div>
                        <div class="col-12">
                            <button type="submit" name="<?php echo $is_inv ? 'create_flw_invoice' : 'create_flw_link'; ?>" class="btn btn-primary rounded-pill px-4 fw-bold">
                                Generate <?php echo $is_inv ? 'Invoice Link' : 'Payment Link'; ?>
                            </button>
                        </div>
                    </form>
                    <?php if ($generated_link !== ''): ?>
                        <div class="alert alert-success mt-3 mb-0">
                            <label class="form-label small fw-bold">Shareable Checkout URL</label>
                            <div class="input-group">
                                <input type="text" class="form-control" readonly value="<?php echo htmlspecialchars($generated_link, ENT_QUOTES, 'UTF-8'); ?>">
                                <a class="btn btn-primary" href="<?php echo htmlspecialchars($generated_link, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener">Open</a>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if ($active_flw_tab === 'payment_plans'): ?>
                <div class="flw-card">
                    <h6 class="fw-bold mb-1">Recurring Payment Plans <span class="wl-new-badge ms-1">NEW</span></h6>
                    <p class="small text-muted mb-3">Create recurring subscription payment plans for global customers.</p>
                    <form method="post" class="row g-3">
                        <?php echo bc_csrf_field(); ?>
                        <div class="col-md-4"><label class="form-label small fw-bold">Plan Name</label><input type="text" name="plan_name" class="form-control" placeholder="e.g. Monthly Retainer" required></div>
                        <div class="col-md-3"><label class="form-label small fw-bold">Amount</label><input type="number" step="0.01" min="1" name="plan_amount" class="form-control" required></div>
                        <div class="col-md-3"><label class="form-label small fw-bold">Interval</label><select name="plan_interval" class="form-select"><option value="monthly">Monthly</option><option value="weekly">Weekly</option><option value="daily">Daily</option><option value="quarterly">Quarterly</option><option value="yearly">Yearly</option></select></div>
                        <div class="col-md-2"><label class="form-label small fw-bold">Currency</label><select name="plan_currency" class="form-select"><option value="NGN">NGN</option><option value="USD">USD</option><option value="GBP">GBP</option><option value="EUR">EUR</option></select></div>
                        <div class="col-12"><button type="submit" name="create_flw_plan" class="btn btn-primary rounded-pill px-4 fw-bold">Create Payment Plan</button></div>
                    </form>
                    <?php if (is_array($generated_plan)): ?>
                        <div class="alert alert-success mt-3 mb-0 small">Plan Token: <strong><?php echo htmlspecialchars((string)($generated_plan['plan_token'] ?? $generated_plan['id'] ?? 'Created'), ENT_QUOTES, 'UTF-8'); ?></strong></div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if ($active_flw_tab === 'bill_payment'): ?>
                <div class="flw-card">
                    <h6 class="fw-bold mb-1">Bill Payment (Instant Utility Services)</h6>
                    <p class="small text-muted mb-3">Pay Airtime, Mobile data service, Utility bill payment, and Cable bill payment instantly.</p>
                    <div class="row g-3 mb-3">
                        <div class="col-sm-6 col-xl-3"><a href="Airtime.php" class="btn btn-outline-primary w-100 rounded-4 py-3 fw-bold"><i class="bi bi-phone d-block fs-4 mb-1"></i>Airtime</a></div>
                        <div class="col-sm-6 col-xl-3"><a href="Data.php" class="btn btn-outline-primary w-100 rounded-4 py-3 fw-bold"><i class="bi bi-wifi d-block fs-4 mb-1"></i>Mobile data service</a></div>
                        <div class="col-sm-6 col-xl-3"><a href="Electric.php" class="btn btn-outline-primary w-100 rounded-4 py-3 fw-bold"><i class="bi bi-lightning-charge d-block fs-4 mb-1"></i>Utility bill payment</a></div>
                        <div class="col-sm-6 col-xl-3"><a href="Cable.php" class="btn btn-outline-primary w-100 rounded-4 py-3 fw-bold"><i class="bi bi-tv d-block fs-4 mb-1"></i>Cable bill payment</a></div>
                    </div>
                    <?php if ($flw_bill_cats): ?>
                    <div class="small text-muted mb-2 fw-bold">Supported Bill Categories Sample:</div>
                    <div class="d-flex flex-wrap gap-2">
                        <?php foreach ($flw_bill_cats as $bc): ?>
                            <span class="badge bg-light text-dark border px-3 py-2"><?php echo htmlspecialchars((string)($bc['biller_name'] ?? $bc['name'] ?? 'Bill'), ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if ($active_flw_tab === 'fixed_va'): ?>
                <div class="flw-card">
                    <h6 class="fw-bold mb-1">Fixed Virtual Accounts (NGN, GHS, KES, EGP) <span class="wl-new-badge ms-1">NEW</span></h6>
                    <p class="small text-muted mb-3">Provision permanent local-currency receiving accounts (NGN available by default; GHS, KES, and EGP require merchant activation on the gateway). USD, GBP, and EUR virtual accounts are not issued on this rail.</p>
                    <form method="post" class="row g-3 mb-4">
                        <?php echo bc_csrf_field(); ?>
                        <div class="col-md-4"><label class="form-label small fw-bold">Currency</label><select name="flw_va_currency" id="flwVaCurrency" class="form-select" onchange="var b=document.getElementById('flwVaBvnWrap');var i=document.getElementById('flwVaBvnInput');if(b&&i){var isNgn=this.value==='NGN';b.style.opacity=isNgn?'1':'0.6';i.disabled=!isNgn;i.required=isNgn;i.placeholder=isNgn?'11-digit BVN':'Not required for '+this.value;}"><option value="NGN">NGN — Nigerian Naira (BVN required)</option><option value="GHS">GHS — Ghanaian Cedi (Merchant activation)</option><option value="KES">KES — Kenyan Shilling (Merchant activation)</option><option value="EGP">EGP — Egyptian Pound (Merchant activation)</option></select></div>
                        <div class="col-md-4" id="flwVaBvnWrap"><label class="form-label small fw-bold">BVN (Required for NGN permanent VA)</label><input type="text" name="flw_va_bvn" id="flwVaBvnInput" class="form-control" maxlength="11" inputmode="numeric" pattern="\d{11}" required placeholder="11-digit BVN"></div>
                        <div class="col-md-4 d-flex align-items-end"><button type="submit" name="create_flw_va" class="btn btn-primary rounded-pill px-4 fw-bold w-100">Create Fixed Virtual Account</button></div>
                    </form>
                    <div class="row g-3">
                        <?php foreach ($flw_vas as $va): ?>
                        <div class="col-md-6">
                            <div class="border rounded-4 p-3 bg-light">
                                <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-1"><strong><?php echo htmlspecialchars($va['bank_name'], ENT_QUOTES, 'UTF-8'); ?></strong><span class="badge bg-primary bg-opacity-10 text-primary"><?php echo htmlspecialchars($va['currency'], ENT_QUOTES, 'UTF-8'); ?></span></div>
                                <div class="flw-va-num"><?php echo htmlspecialchars($va['account_number'], ENT_QUOTES, 'UTF-8'); ?></div>
                                <div class="small text-muted"><?php echo htmlspecialchars($va['account_name'], ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                        <?php foreach ($local_ngn_banks as $bj): $b = json_decode($bj, true); if (!is_array($b) || empty($b['account_number'])) continue; ?>
                        <div class="col-md-6">
                            <div class="border rounded-4 p-3 bg-light">
                                <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-1"><strong><?php echo htmlspecialchars((string)($b['bank_name'] ?? 'NGN Bank'), ENT_QUOTES, 'UTF-8'); ?></strong><span class="badge bg-success bg-opacity-10 text-success">NGN</span></div>
                                <div class="flw-va-num"><?php echo htmlspecialchars((string)$b['account_number'], ENT_QUOTES, 'UTF-8'); ?></div>
                                <div class="small text-muted"><?php echo htmlspecialchars((string)($b['account_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($active_flw_tab === 'pos'): ?>
                <div class="flw-card">
                    <h6 class="fw-bold mb-1">Point of Sale (POS) <span class="wl-new-badge ms-1">NEW</span></h6>
                    <p class="small text-muted mb-3">Request physical Android/MPOS card terminals synced directly with your settlement wallet.</p>
                    <a href="POSRequest.php" class="btn btn-primary rounded-pill px-4 fw-bold"><i class="bi bi-calculator me-1"></i> Open POS Terminal Request</a>
                </div>
                <?php endif; ?>
            </div>

            <!-- Simultaneous FinPay Multi-Currency Cross-Link Card -->
            <div class="flw-card d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <h6 class="fw-bold mb-1">Looking for Payout to China in 3 steps, Global Wire, or Ghanaian Cedi (GHS) Virtual Accounts? <span class="wl-new-badge ms-1">NEW</span></h6>
                    <p class="small text-muted mb-0">FinPay operates simultaneously with International Payments so you can access all global payout corridors side by side.</p>
                </div>
                <a href="FinPay.php" class="btn btn-outline-primary rounded-pill px-4 fw-bold">Open FinPay →</a>
            </div>

            <!-- White-Label Transactions & Request History -->
            <div class="flw-card">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <div>
                        <h6 class="fw-bold mb-0">International Payments &amp; Transfer History</h6>
                        <span class="small text-muted">International transfer requests and verified multi-currency ledger settlements</span>
                    </div>
                    <input type="text" id="flwTxSearch" class="form-control form-control-sm flw-tx-search" placeholder="Search reference / recipient...">
                </div>
                <div class="table-responsive">
                    <table class="table flw-table mb-0" id="flwTxTable">
                        <thead>
                            <tr>
                                <th>Reference</th>
                                <th>Type / Recipient</th>
                                <th>Currency</th>
                                <th>Amount</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($my_requests || $flw_ledger_txs):
                                foreach ($flw_ledger_txs as $lt):
                                    $row_t = strtolower(($lt['reference'] ?? '') . ' ' . ($lt['currency_code'] ?? ''));
                            ?>
                                <tr data-flw-row="1" data-flw-text="<?php echo htmlspecialchars($row_t, ENT_QUOTES, 'UTF-8'); ?>">
                                    <td class="font-monospace fw-bold"><?php echo htmlspecialchars((string)$lt['reference'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td>Settlement <?php echo htmlspecialchars((string)$lt['direction'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars((string)$lt['currency_code'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td class="fw-bold"><?php echo number_format((float)$lt['amount'], 2); ?></td>
                                    <td><span class="badge bg-success bg-opacity-10 text-success">Settled</span></td>
                                </tr>
                            <?php endforeach;
                                foreach ($my_requests as $r):
                                    $p = json_decode($r['payload'] ?? '{}', true) ?: [];
                                    $row_t = strtolower(($r['reference'] ?? '') . ' ' . ($p['recipient_name'] ?? '') . ' ' . ($p['currency'] ?? ''));
                            ?>
                                <tr data-flw-row="1" data-flw-text="<?php echo htmlspecialchars($row_t, ENT_QUOTES, 'UTF-8'); ?>">
                                    <td class="font-monospace fw-bold"><?php echo htmlspecialchars((string)$r['reference'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars((string)($p['recipient_name'] ?? 'Transfer'), ENT_QUOTES, 'UTF-8'); ?> · <span class="small text-muted"><?php echo htmlspecialchars((string)($p['service'] ?? 'intl'), ENT_QUOTES, 'UTF-8'); ?></span></td>
                                    <td><?php echo htmlspecialchars((string)($p['currency'] ?? 'USD'), ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td class="fw-bold"><?php echo number_format((float)($p['amount_usd'] ?? 0), 2); ?></td>
                                    <td><span class="badge bg-warning bg-opacity-10 text-dark"><?php echo htmlspecialchars((string)($r['status'] ?? 'pending'), ENT_QUOTES, 'UTF-8'); ?></span></td>
                                </tr>
                            <?php endforeach; else: ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">No international payments or transfers yet.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</section>

<script>
(function(){
    var key = 'bc_flw_hide_balances';
    function applyFlw(hidden){
        document.querySelectorAll('[data-flw-bal="1"]').forEach(function(el){
            el.textContent = hidden ? el.getAttribute('data-flw-mask') : el.getAttribute('data-flw-real');
        });
        var t = document.getElementById('flwEyeTxt'), i = document.getElementById('flwEyeIco');
        if (t) t.textContent = hidden ? 'Show balances' : 'Hide balances';
        if (i) i.className = hidden ? 'bi bi-eye me-1' : 'bi bi-eye-slash me-1';
    }
    window.flwToggleBalances = function(){
        var h = false;
        try { h = localStorage.getItem(key) === '1'; localStorage.setItem(key, h ? '0' : '1'); h = !h; } catch(e){}
        applyFlw(h);
    };
    try { if (localStorage.getItem(key) === '1') applyFlw(true); } catch(e){}

    var curSel = document.getElementById('intlDestCurrency');
    var netWrap = document.getElementById('intlNetworkWrap');
    if (curSel && netWrap) {
        var syncNet = function(){
            var v = (curSel.value || '').toUpperCase();
            netWrap.style.display = (v === 'USDC' || v === 'RLUSD' || v === 'USDT') ? '' : 'none';
        };
        curSel.addEventListener('change', syncNet);
        syncNet();
    }

    var s = document.getElementById('flwTxSearch');
    if (s) s.addEventListener('input', function(){
        var q = s.value.trim().toLowerCase();
        document.querySelectorAll('#flwTxTable tbody tr[data-flw-row="1"]').forEach(function(tr){
            tr.style.display = (!q || (tr.getAttribute('data-flw-text') || '').indexOf(q) !== -1) ? '' : 'none';
        });
    });
    var activePill = document.querySelector('.flw-board-pills .flw-pill-btn.is-active');
    if (activePill && typeof activePill.scrollIntoView === 'function') {
        activePill.scrollIntoView({ inline: 'center', block: 'nearest' });
    }
})();
</script>
<?php bc_app_foot(); ?>
