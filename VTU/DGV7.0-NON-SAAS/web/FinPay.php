<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-config.php");
include_once(__DIR__ . "/../func/bc-fintech-services.php");
include_once(__DIR__ . "/../func/bc-fintech-klasha.php");
include_once(__DIR__ . "/../func/bc-fintech-ledger.php");
include_once(__DIR__ . "/../func/bc-payment-gateway-settlement.php");
require_once __DIR__ . '/../func/bc-service-request-idempotency.php';
require_once __DIR__ . '/../func/bc-service-intake-bridge.php';

if (!isset($_SESSION["user_session"]) || !isset($get_logged_user_details)) {
    header("Location: Login.php");
    exit();
}

$vid = (int)$get_logged_user_details['vendor_id'];
$svc_user = $get_logged_user_details;
$username = (string)($svc_user['username'] ?? '');
$username_esc = mysqli_real_escape_string($connection_server, $username);

if (!isServiceEnabled('finpay', $vid) || (!isServiceEnabled('intl_transfer', $vid) && !isServiceEnabled('virtual_bank_display', $vid))) {
    header("Location: Dashboard.php");
    exit();
}

$klasha_cfg = function_exists('bc_fintech_provider_configured') ? bc_fintech_provider_configured($vid, 'klasha') : ['ready' => false];
$klasha_ready = is_array($klasha_cfg) ? !empty($klasha_cfg['ready']) : (bool)$klasha_cfg;
$klasha_allowed = function_exists('bc_fintech_api_access') ? bc_fintech_api_access($vid, 'klasha') : true;
$svc_form_key = bc_svc_form_key($_POST['request_key'] ?? null);

$active_tab = trim((string)($_GET['tab'] ?? $_POST['active_tab'] ?? 'virtual_account'));
$allowed_tabs = ['virtual_account', 'klasha_wire', 'pay_to_china', 'klasha_pay', 'payment_link', 'exchange_rates', 'settlements'];
if (!in_array($active_tab, $allowed_tabs, true)) {
    $active_tab = 'virtual_account';
}

$notice = '';
$notice_type = 'info';
$fx_preview = null;
$cny_banks = [];
$klasha_wallets = [];
$created_payment_ref = '';

// Ensure local FinPay multi-currency virtual accounts table exists safely (for user-provisioned GHS/USD/NGN/ZAR accounts)
@mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_finpay_virtual_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NOT NULL,
    username VARCHAR(120) NOT NULL,
    currency VARCHAR(12) NOT NULL,
    account_name VARCHAR(180) NOT NULL,
    account_number VARCHAR(80) NOT NULL,
    bank_name VARCHAR(150) NOT NULL,
    provider_ref VARCHAR(160) NOT NULL DEFAULT '',
    status VARCHAR(32) NOT NULL DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_finpay_va (vendor_id, username, currency, account_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// ── Handle White-Label POST actions on FinPay ─────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bc_validate_csrf();

    // 1. Provision a Multi-Currency Virtual Account (GHS / USD / NGN / ZAR)
    if (isset($_POST['create_klasha_va'])) {
        $active_tab = 'virtual_account';
        $va_cur = strtoupper(trim(strip_tags((string)($_POST['va_currency'] ?? 'GHS'))));
        $va_bvn = trim(strip_tags((string)($_POST['va_bvn'] ?? '')));
        if (!in_array($va_cur, ['GHS', 'USD', 'NGN', 'ZAR'], true)) {
            $notice = 'Select a supported virtual account currency (GHS, USD, NGN, or ZAR).';
            $notice_type = 'danger';
        } elseif (!$klasha_allowed) {
            $notice = 'Multi-currency virtual account access is restricted for this vendor plan.';
            $notice_type = 'warning';
        } else {
            $va_payload = [
                'email' => (string)($svc_user['email'] ?? ''),
                'firstName' => (string)($svc_user['firstname'] ?? $username),
                'lastName' => (string)($svc_user['lastname'] ?? 'User'),
                'phoneNumber' => (string)($svc_user['phone_number'] ?? ''),
                'currency' => $va_cur,
            ];
            if ($va_bvn !== '') {
                $va_payload['bvn'] = $va_bvn;
            }
            $res = bc_klasha_create_virtual_account($vid, $va_payload);
            $d = is_array($res['json']['data'] ?? null) ? $res['json']['data'] : (is_array($res['json'] ?? null) ? $res['json'] : null);
            if (!empty($res['ok']) && is_array($d)) {
                $acct_no = trim((string)($d['accountNumber'] ?? $d['account_number'] ?? ''));
                $acct_name = trim((string)($d['accountName'] ?? $d['account_name'] ?? ($svc_user['firstname'] . ' ' . $svc_user['lastname'])));
                $bank_name = trim((string)($d['bankName'] ?? $d['bank_name'] ?? ('FinPay ' . $va_cur . ' Virtual Bank')));
                $pref = trim((string)($d['reference'] ?? $d['accountReference'] ?? ('FPVA-' . strtoupper(bin2hex(random_bytes(5))))));
                if ($acct_no !== '') {
                    $c_esc = mysqli_real_escape_string($connection_server, $va_cur);
                    $an_esc = mysqli_real_escape_string($connection_server, $acct_name);
                    $num_esc = mysqli_real_escape_string($connection_server, $acct_no);
                    $bn_esc = mysqli_real_escape_string($connection_server, $bank_name);
                    $pr_esc = mysqli_real_escape_string($connection_server, $pref);
                    @mysqli_query($connection_server, "INSERT IGNORE INTO sas_finpay_virtual_accounts (vendor_id, username, currency, account_name, account_number, bank_name, provider_ref)
                        VALUES ($vid, '$username_esc', '$c_esc', '$an_esc', '$num_esc', '$bn_esc', '$pr_esc')");
                    $notice = "$va_cur virtual account provisioned: $bank_name — $acct_no.";
                    $notice_type = 'success';
                } else {
                    $notice = 'Virtual account could not be issued right now. Check platform configuration or KYC status.';
                    $notice_type = 'warning';
                }
            } else {
                $err_msg = trim((string)($res['json']['message'] ?? $res['json']['error'] ?? ''));
                if ($err_msg === '') $err_msg = trim((string)($res['error'] ?? ''));
                if ($err_msg === '') $err_msg = 'Unable to provision virtual account right now.';
                $notice = 'Virtual account request response: ' . $err_msg;
                $notice_type = 'warning';
            }
        }
    }

    // 2. Verify & settle an incoming multi-currency collection reference (GHS / USD / NGN / ZAR)
    elseif (isset($_POST['verify_klasha_collection'])) {
        $active_tab = 'virtual_account';
        $ref = trim(strip_tags((string)($_POST['collection_reference'] ?? '')));
        $sync = bc_klasha_sync_virtual_collection($connection_server, $vid, $username, $ref);
        $notice = (string)($sync['message'] ?? 'Verification completed.');
        $notice_type = !empty($sync['ok']) ? 'success' : 'warning';
    }

    // 3. Global Wire (Create beneficiary + Wire Quote + Held Intake Request)
    elseif (isset($_POST['submit_klasha_wire'])) {
        $active_tab = 'klasha_wire';
        $ben_name = trim(strip_tags((string)($_POST['wire_recipient_name'] ?? '')));
        $ben_acct = trim(strip_tags((string)($_POST['wire_account_number'] ?? '')));
        $ben_bank = trim(strip_tags((string)($_POST['wire_bank_name'] ?? '')));
        $ben_country = strtoupper(trim(strip_tags((string)($_POST['wire_country'] ?? 'US'))));
        $wire_cur = strtoupper(trim(strip_tags((string)($_POST['wire_currency'] ?? 'USD'))));
        $wire_amt = (float)($_POST['wire_amount'] ?? 0);
        if ($ben_name === '' || $ben_acct === '' || $wire_amt <= 0) {
            $notice = 'Provide beneficiary name, account/IBAN, and a valid wire amount.';
            $notice_type = 'danger';
        } else {
            $quote = function_exists('bc_klasha_wire_quote') ? bc_klasha_wire_quote($vid, [
                'sourceCurrency' => 'NGN',
                'destinationCurrency' => $wire_cur,
                'amount' => number_format($wire_amt, 2, '.', ''),
            ]) : ['ok' => false];
            $payload = [
                'service' => 'klasha_wire',
                'recipient_name' => $ben_name,
                'recipient_account' => $ben_acct,
                'recipient_bank' => $ben_bank,
                'recipient_country' => $ben_country,
                'currency' => $wire_cur,
                'amount_usd' => $wire_amt,
                'quote_ok' => !empty($quote['ok']),
            ];
            $svc_result = bc_svc_request_once($vid, $svc_user, 'intl_transfer', 'klasha', $payload, $_POST['request_key'] ?? null);
            $ref = $svc_result['reference'];
            if ($ref !== '' && empty($svc_result['replayed'])) {
                bc_svc_enqueue_held_attempt($vid, $ref);
            }
            $notice = $ref !== ''
                ? "Global Wire request queued ($ref). Funds move only after settlement desk approval."
                : bc_svc_retry_message($svc_result);
            $notice_type = $ref !== '' ? 'success' : 'danger';
        }
    }

    // 4. Pay to China (CNY Payout request + Live CNY Quote)
    elseif (isset($_POST['submit_pay_to_china'])) {
        $active_tab = 'pay_to_china';
        $cny_name = trim(strip_tags((string)($_POST['china_recipient_name'] ?? '')));
        $cny_acct = trim(strip_tags((string)($_POST['china_account_id'] ?? '')));
        $cny_bank = trim(strip_tags((string)($_POST['china_bank_code'] ?? 'ALIPAY')));
        $cny_amt_usd = (float)($_POST['china_amount_usd'] ?? 0);
        if ($cny_name === '' || $cny_acct === '' || $cny_amt_usd <= 0) {
            $notice = 'Enter the Chinese beneficiary name, Alipay/WeChat/Bank account ID, and USD amount.';
            $notice_type = 'danger';
        } else {
            $q = bc_klasha_cny_quote($vid, [
                'sourceCurrency' => 'USD',
                'destinationCurrency' => 'CNY',
                'amount' => number_format($cny_amt_usd, 2, '.', ''),
            ]);
            $qd = is_array($q['json']['data'] ?? null) ? $q['json']['data'] : (is_array($q['json'] ?? null) ? $q['json'] : []);
            $payload = [
                'service' => 'china_payout',
                'recipient_name' => $cny_name,
                'recipient_account' => $cny_acct,
                'recipient_bank' => $cny_bank,
                'recipient_country' => 'China',
                'currency' => 'CNY',
                'amount_usd' => $cny_amt_usd,
            ];
            $svc_result = bc_svc_request_once($vid, $svc_user, 'intl_transfer', 'klasha', $payload, $_POST['request_key'] ?? null);
            $ref = $svc_result['reference'];
            if ($ref !== '' && empty($svc_result['replayed'])) {
                bc_svc_enqueue_held_attempt($vid, $ref);
            }
            $quote_note = (!empty($q['ok']) && isset($qd['destinationAmount']))
                ? ' Indicative CNY payout: ¥' . number_format((float)$qd['destinationAmount'], 2)
                : '';
            $notice = $ref !== ''
                ? "Pay to China request recorded ($ref).$quote_note"
                : bc_svc_retry_message($svc_result);
            $notice_type = $ref !== '' ? 'success' : 'danger';
        }
    }

    // 5. Stablecoin Pay (USDC / USDT Payout Request)
    elseif (isset($_POST['submit_klasha_pay'])) {
        $active_tab = 'klasha_pay';
        $coin = strtoupper(trim(strip_tags((string)($_POST['stablecoin_currency'] ?? 'USDC'))));
        $net = strtoupper(trim(strip_tags((string)($_POST['stablecoin_network'] ?? 'TRC20'))));
        $addr = trim(strip_tags((string)($_POST['stablecoin_address'] ?? '')));
        $amt = (float)($_POST['stablecoin_amount'] ?? 0);
        if (!in_array($coin, ['USDC', 'USDT'], true) || $addr === '' || $amt <= 0) {
            $notice = 'Enter a valid stablecoin (USDC/USDT), destination wallet address, and amount.';
            $notice_type = 'danger';
        } else {
            $payload = [
                'service' => 'klasha_pay_stablecoin',
                'recipient_name' => $coin . ' (' . $net . ')',
                'recipient_account' => $addr,
                'recipient_country' => $net,
                'currency' => $coin,
                'amount_usd' => $amt,
            ];
            $svc_result = bc_svc_request_once($vid, $svc_user, 'intl_transfer', 'klasha', $payload, $_POST['request_key'] ?? null);
            $ref = $svc_result['reference'];
            if ($ref !== '' && empty($svc_result['replayed'])) {
                bc_svc_enqueue_held_attempt($vid, $ref);
            }
            $notice = $ref !== ''
                ? "Stablecoin Pay ($coin/$net) request recorded ($ref)."
                : bc_svc_retry_message($svc_result);
            $notice_type = $ref !== '' ? 'success' : 'danger';
        }
    }

    // 6. Payment Link / Collection Intent
    elseif (isset($_POST['create_klasha_payment_link'])) {
        $active_tab = 'payment_link';
        $pl_cur = strtoupper(trim(strip_tags((string)($_POST['pl_currency'] ?? 'GHS'))));
        $pl_amt = (float)($_POST['pl_amount'] ?? 0);
        $pl_desc = trim(strip_tags((string)($_POST['pl_description'] ?? 'FinPay collection')));
        if (!in_array($pl_cur, ['NGN', 'GHS', 'USD', 'ZAR'], true) || $pl_amt <= 0) {
            $notice = 'Select a valid currency (NGN, GHS, USD, ZAR) and amount greater than zero.';
            $notice_type = 'danger';
        } else {
            $created_payment_ref = 'FPL-' . strtoupper(bin2hex(random_bytes(8)));
            $ref_esc = mysqli_real_escape_string($connection_server, $created_payment_ref);
            $cur_esc = mysqli_real_escape_string($connection_server, $pl_cur);
            $amt_sql = number_format($pl_amt, 2, '.', '');
            $saved_c = @mysqli_query($connection_server, "INSERT INTO sas_user_payment_checkouts (vendor_id, username, reference, status) VALUES ($vid, '$username_esc', '$ref_esc', '0')");
            $saved_i = function_exists('bc_q')
                ? (bc_q("INSERT INTO sas_secure_payment_intents (reference, vendor_id, username, provider, currency, amount) VALUES (?,?,?,'klasha',?,?)", [$created_payment_ref, $vid, $username, $pl_cur, $amt_sql]) === true)
                : @mysqli_query($connection_server, "INSERT INTO sas_secure_payment_intents (reference, vendor_id, username, provider, currency, amount) VALUES ('$ref_esc', $vid, '$username_esc', 'klasha', '$cur_esc', '$amt_sql')");
            if ($saved_c || $saved_i) {
                $notice = "Collection reference created ($created_payment_ref) for $pl_cur " . number_format($pl_amt, 2) . ". Once paid, verify it under Virtual Account to credit your balance.";
                $notice_type = 'success';
            } else {
                $notice = 'Could not register collection reference. Please try again.';
                $notice_type = 'danger';
            }
        }
    }

    // 7. Live FX Exchange Rates Quote
    elseif (isset($_POST['check_klasha_fx'])) {
        $active_tab = 'exchange_rates';
        $fx_src = strtoupper(trim(strip_tags((string)($_POST['fx_source'] ?? 'NGN'))));
        $fx_dst = strtoupper(trim(strip_tags((string)($_POST['fx_destination'] ?? 'GHS'))));
        $fx_amt = (float)($_POST['fx_amount'] ?? 100);
        if ($fx_amt > 0 && function_exists('bc_klasha_fx_quote')) {
            $q = bc_klasha_fx_quote($vid, [
                'sourceCurrency' => $fx_src,
                'sourceAmount' => number_format($fx_amt, 2, '.', ''),
                'destinationCurrency' => $fx_dst,
                'mode' => 'SOURCE',
            ]);
            $fx_err = trim((string)($q['json']['message'] ?? $q['json']['error'] ?? ''));
            if ($fx_err === '') $fx_err = trim((string)($q['error'] ?? ''));
            $fx_preview = [
                'ok' => !empty($q['ok']),
                'src' => $fx_src,
                'dst' => $fx_dst,
                'amount' => $fx_amt,
                'data' => is_array($q['json']['data'] ?? null) ? $q['json']['data'] : (is_array($q['json'] ?? null) ? $q['json'] : []),
                'error' => $fx_err,
            ];
            if (empty($fx_preview['ok'])) {
                $notice = 'Live FX quote unavailable: ' . ($fx_preview['error'] !== '' ? $fx_preview['error'] : 'Verify platform gateway configuration.');
                $notice_type = 'warning';
            }
        }
    }
}

// Fetch live multi-currency balances from single atomic ledger reader
$bal_ngn  = (float)(bc_fintech_ledger_balance($vid, $username, 'NGN') ?? 0);
$bal_ghs  = (float)(bc_fintech_ledger_balance($vid, $username, 'GHS') ?? 0);
$bal_usd  = (float)(bc_fintech_ledger_balance($vid, $username, 'USD') ?? 0);
$bal_zar  = (float)(bc_fintech_ledger_balance($vid, $username, 'ZAR') ?? 0);
$bal_usdc = (float)(bc_fintech_ledger_balance($vid, $username, 'USDC') ?? 0);
$bal_usdt = (float)(bc_fintech_ledger_balance($vid, $username, 'USDT') ?? 0);

// Fetch user's FinPay Virtual Accounts
$finpay_vas = [];
$q_va = @mysqli_query($connection_server, "SELECT currency, account_name, account_number, bank_name, provider_ref, status, created_at FROM sas_finpay_virtual_accounts WHERE vendor_id='$vid' AND username='$username_esc' ORDER BY id DESC");
if ($q_va) {
    while ($va_row = mysqli_fetch_assoc($q_va)) {
        $finpay_vas[] = $va_row;
    }
}

// Fetch FinPay ledger history (NGN/GHS/USD/ZAR/USDC/USDT from sas_fintech_ledger) + submitted payout requests
$finpay_history = [];
$q_led = @mysqli_query($connection_server, "SELECT currency_code, direction, amount, balance_before, balance_after, provider, reference, created_at FROM sas_fintech_ledger WHERE vendor_id='$vid' AND username='$username_esc' ORDER BY id DESC LIMIT 60");
if ($q_led) {
    while ($lr = mysqli_fetch_assoc($q_led)) {
        $finpay_history[] = $lr;
    }
}
$klasha_requests = bc_svc_requests_for_user($vid, (int)$svc_user['id'], 'intl_transfer');

// Optional read-only China bank list & stablecoin wallets when tab open
if ($active_tab === 'pay_to_china' && $klasha_ready && function_exists('bc_klasha_cny_banks')) {
    $cb = bc_klasha_cny_banks($vid);
    if (!empty($cb['ok']) && is_array($cb['json']['data'] ?? null)) {
        $cny_banks = $cb['json']['data'];
    }
}
if ($active_tab === 'klasha_pay' && $klasha_ready && function_exists('bc_klasha_wallets')) {
    $kw = bc_klasha_wallets($vid);
    if (!empty($kw['ok']) && is_array($kw['json']['data'] ?? null)) {
        $klasha_wallets = $kw['json']['data'];
    }
}

$vendor_brand = trim((string)($get_all_site_details['site_title'] ?? ''));
if ($vendor_brand === '') {
    $vendor_brand = 'Platform';
}

$fp_service_labels = [
    'klasha_wire' => 'Global Wire',
    'china_payout' => 'Pay to China',
    'klasha_pay_stablecoin' => 'Stablecoin Pay',
    'global_transfer' => 'Global Transfer',
    'stablecoins' => 'Stablecoin Transfer',
];

include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("FinPay Multi-Currency | " . $vendor_brand);
bc_app_sidebar();
bc_app_topbar(array("title" => "FINPAY MULTI-CURRENCY", "crumb" => "Wallet & Transfers / FinPay"));
?>
<style>
    .fp-shell { display: grid; grid-template-columns: 248px minmax(0, 1fr); gap: 20px; align-items: start; }
    .fp-shell > * { min-width: 0; }
    .fp-nav {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 14px;
        box-shadow: 0 4px 16px rgba(15, 23, 42, .04); position: sticky; top: 82px;
    }
    .fp-mobile-bar {
        display: none; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;
        background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 10px 14px;
        margin-bottom: 12px; box-shadow: 0 4px 12px rgba(15, 23, 42, .04);
    }
    .fp-nav-sec { font-size: .7rem; font-weight: 800; text-transform: uppercase; letter-spacing: .07em; color: #94a3b8; padding: 10px 10px 6px; }
    .fp-nav-btn {
        display: flex; align-items: center; justify-content: space-between; gap: 8px; width: 100%; text-align: left;
        padding: 9px 12px; border-radius: 10px; border: 0; background: transparent;
        color: #334155; font-size: .85rem; font-weight: 600; text-decoration: none;
        transition: all .15s ease; margin-bottom: 2px;
    }
    .fp-nav-btn:hover { background: #f8fafc; color: #0f172a; }
    .fp-nav-btn.is-active {
        background: rgba(var(--bs-primary-rgb), .12);
        color: var(--brand, #0f766e); font-weight: 800;
    }
    .fp-new-badge {
        display: inline-flex; align-items: center; padding: 2px 7px; border-radius: 999px;
        font-size: .62rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase;
        background: rgba(var(--bs-primary-rgb), .14); color: var(--brand, #0f766e); flex: none;
    }
    .fp-pill-btn.is-active .fp-new-badge {
        background: rgba(255, 255, 255, .24); color: #fff;
    }
    .fp-board-pills { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 18px; }
    .fp-pill-btn {
        display: inline-flex; align-items: center; gap: 7px;
        padding: 8px 14px; border-radius: 999px; font-size: .82rem; font-weight: 700;
        border: 1px solid #e2e8f0; background: #fff; color: #334155; text-decoration: none;
        transition: all .15s ease;
    }
    .fp-pill-btn:hover { border-color: var(--brand, #0f766e); color: var(--brand, #0f766e); }
    .fp-pill-btn.is-active { background: var(--brand, #0f766e); border-color: var(--brand, #0f766e); color: #fff; }
    .kl-header { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; margin-bottom: 16px; }
    .kl-header > div { min-width: 0; }
    .kl-title { font-size: 1.15rem; font-weight: 800; color: #0f172a; margin: 0; }
    .kl-sub { font-size: .84rem; color: #64748b; margin: 2px 0 0; }
    .kl-bal-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; margin-bottom: 22px; }
    .kl-bal-card {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 18px;
        box-shadow: 0 4px 16px rgba(15, 23, 42, .04); min-width: 0;
    }
    .kl-bal-top { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 12px; }
    .kl-bal-cur { display: flex; align-items: center; gap: 10px; font-weight: 700; font-size: .88rem; color: #334155; min-width: 0; }
    .kl-flag {
        width: 32px; height: 32px; flex: 0 0 32px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center;
        font-size: .74rem; font-weight: 800;
    }
    .kl-bal-val { font-size: clamp(1.15rem, 2.8vw, 1.45rem); font-weight: 800; color: #0f172a; letter-spacing: -.02em; overflow-wrap: anywhere; }
    .kl-bal-note { font-size: .76rem; color: #64748b; margin-top: 4px; }
    .fp-card {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 20px;
        box-shadow: 0 4px 16px rgba(15, 23, 42, .04); margin-bottom: 20px; min-width: 0;
    }
    .fp-va-numbox {
        display: flex; align-items: center; justify-content: space-between; gap: 10px;
        background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 10px 12px; margin-bottom: 8px;
    }
    .fp-va-num {
        font-weight: 800; font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
        font-size: clamp(1rem, 4vw, 1.25rem); min-width: 0; overflow-wrap: anywhere; word-break: break-all;
    }
    .fp-tx-tools { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
    .fp-tx-search { width: 210px; max-width: 100%; }
    .kl-tx-table th {
        font-size: .73rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em;
        color: #64748b; background: #f8fafc; padding: 12px 14px; border-bottom: 1px solid #e2e8f0; white-space: nowrap;
    }
    .kl-tx-table td { padding: 12px 14px; border-bottom: 1px solid #f1f5f9; font-size: .84rem; vertical-align: middle; }
    @media (max-width: 1200px) {
        .kl-bal-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 992px) {
        .fp-shell { grid-template-columns: 1fr; }
        .fp-nav { position: static; display: none; }
        .fp-mobile-bar { display: flex; }
        .fp-board-pills {
            flex-wrap: nowrap; overflow-x: auto; -webkit-overflow-scrolling: touch;
            scrollbar-width: none; padding-bottom: 4px; margin-bottom: 14px;
        }
        .fp-board-pills::-webkit-scrollbar { display: none; }
        .fp-pill-btn { flex: 0 0 auto; white-space: nowrap; }
    }
    @media (max-width: 640px) {
        .kl-bal-grid { grid-template-columns: 1fr; gap: 12px; }
        .kl-bal-card { padding: 15px; }
        .fp-card { padding: 15px; border-radius: 14px; }
        .fp-tx-tools { width: 100%; }
        .fp-tx-search { flex: 1 1 160px; width: 100%; }
        .kl-tx-table th, .kl-tx-table td { padding: 10px 10px; font-size: .8rem; }
        .fp-card form button[type="submit"] { width: 100%; }
    }
</style>

<section class="section dashboard">
    <div class="fp-shell">
        <!-- White-Label FinPay Left Service Menu -->
        <aside class="fp-nav">
            <div class="d-flex align-items-center justify-content-between px-2 pb-2 border-bottom mb-2">
                <div>
                    <strong class="d-block" style="font-size:.95rem;">FinPay Desk</strong>
                    <span class="small text-muted"><?php echo htmlspecialchars($vendor_brand, ENT_QUOTES, 'UTF-8'); ?> Multi-Currency</span>
                </div>
                <span class="badge <?php echo $klasha_ready ? 'bg-success bg-opacity-10 text-success' : 'bg-warning bg-opacity-10 text-warning'; ?> rounded-pill">
                    <?php echo $klasha_ready ? 'Active' : 'Setup'; ?>
                </span>
            </div>

            <div class="fp-nav-sec">Make Payments</div>
            <a href="FinPay.php?tab=klasha_wire" class="fp-nav-btn <?php echo $active_tab === 'klasha_wire' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-bank me-2"></i>Global Wire</span><span class="fp-new-badge">NEW</span>
            </a>
            <a href="FinPay.php?tab=pay_to_china" class="fp-nav-btn <?php echo $active_tab === 'pay_to_china' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-globe-asia-australia me-2"></i>Pay to China</span><span class="fp-new-badge">NEW</span>
            </a>

            <div class="fp-nav-sec">Send Payments</div>
            <a href="FinPay.php?tab=klasha_pay" class="fp-nav-btn <?php echo $active_tab === 'klasha_pay' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-coin me-2"></i>Stablecoin Pay</span><span class="fp-new-badge">NEW</span>
            </a>
            <a href="FinPay.php?tab=payment_link" class="fp-nav-btn <?php echo $active_tab === 'payment_link' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-link-45deg me-2"></i>Payment link</span><span class="fp-new-badge">NEW</span>
            </a>
            <a href="FinPay.php?tab=virtual_account" class="fp-nav-btn <?php echo $active_tab === 'virtual_account' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-wallet2 me-2"></i>Virtual account</span><span class="fp-new-badge">NEW</span>
            </a>
            <a href="FinPay.php?tab=settlements" class="fp-nav-btn <?php echo $active_tab === 'settlements' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-receipt me-2"></i>Settlements &amp; History</span>
            </a>
            <a href="FinPay.php?tab=exchange_rates" class="fp-nav-btn <?php echo $active_tab === 'exchange_rates' ? 'is-active' : ''; ?>">
                <span><i class="bi bi-currency-exchange me-2"></i>Exchange rates</span><span class="fp-new-badge">NEW</span>
            </a>

            <div class="fp-nav-sec">Global Desk</div>
            <a href="IntlTransfer.php" class="fp-nav-btn">
                <span><i class="bi bi-arrow-left-right me-2"></i>International Payments</span><span class="fp-new-badge">NEW</span>
            </a>
        </aside>

        <div>
            <div class="fp-mobile-bar">
                <div class="d-flex align-items-center gap-2 min-w-0">
                    <strong style="font-size:.92rem;">FinPay Desk</strong>
                    <span class="badge <?php echo $klasha_ready ? 'bg-success bg-opacity-10 text-success' : 'bg-warning bg-opacity-10 text-warning'; ?> rounded-pill">
                        <?php echo $klasha_ready ? 'Active' : 'Setup'; ?>
                    </span>
                </div>
                <a href="IntlTransfer.php" class="btn btn-sm btn-outline-primary rounded-pill px-3 fw-bold">
                    <i class="bi bi-arrow-left-right me-1"></i>Intl Payments
                </a>
            </div>
            <!-- Service Board Action Buttons -->
            <div class="fp-board-pills">
                <a href="FinPay.php?tab=virtual_account" class="fp-pill-btn <?php echo $active_tab === 'virtual_account' ? 'is-active' : ''; ?>"><i class="bi bi-wallet2"></i> Virtual account <span class="fp-new-badge">NEW</span></a>
                <a href="FinPay.php?tab=klasha_wire" class="fp-pill-btn <?php echo $active_tab === 'klasha_wire' ? 'is-active' : ''; ?>"><i class="bi bi-bank"></i> Global wire <span class="fp-new-badge">NEW</span></a>
                <a href="FinPay.php?tab=pay_to_china" class="fp-pill-btn <?php echo $active_tab === 'pay_to_china' ? 'is-active' : ''; ?>"><i class="bi bi-globe-asia-australia"></i> Pay to China <span class="fp-new-badge">NEW</span></a>
                <a href="FinPay.php?tab=klasha_pay" class="fp-pill-btn <?php echo $active_tab === 'klasha_pay' ? 'is-active' : ''; ?>"><i class="bi bi-coin"></i> Stablecoin pay (USDC/USDT) <span class="fp-new-badge">NEW</span></a>
                <a href="FinPay.php?tab=payment_link" class="fp-pill-btn <?php echo $active_tab === 'payment_link' ? 'is-active' : ''; ?>"><i class="bi bi-link-45deg"></i> Payment link <span class="fp-new-badge">NEW</span></a>
                <a href="FinPay.php?tab=exchange_rates" class="fp-pill-btn <?php echo $active_tab === 'exchange_rates' ? 'is-active' : ''; ?>"><i class="bi bi-currency-exchange"></i> Exchange rates <span class="fp-new-badge">NEW</span></a>
                <a href="FinPay.php?tab=settlements" class="fp-pill-btn <?php echo $active_tab === 'settlements' ? 'is-active' : ''; ?>"><i class="bi bi-clock-history"></i> Settlements &amp; History</a>
            </div>

            <?php if ($notice !== ''): ?>
                <div class="alert alert-<?php echo htmlspecialchars($notice_type, ENT_QUOTES, 'UTF-8'); ?> rounded-4 small mb-3">
                    <?php echo htmlspecialchars($notice, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <!-- Virtual Account Balance Cards -->
            <div class="kl-header">
                <div>
                    <h5 class="kl-title">Virtual account balance</h5>
                    <p class="kl-sub">Receive Naira, Ghanaian Cedi &amp; US Dollar via multi-currency virtual accounts — funds reflect here &amp; in general transaction history.</p>
                </div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3 fw-bold" onclick="fpToggleBalances()" id="fpEyeBtn">
                        <i class="bi bi-eye-slash me-1" id="fpEyeIcon"></i><span id="fpEyeText">Hide balances</span>
                    </button>
                    <a href="FinPay.php?tab=settlements" class="btn btn-sm btn-primary rounded-pill px-3 fw-bold">
                        <i class="bi bi-clock-history me-1"></i> FinPay History
                    </a>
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
                    <div class="kl-bal-val" data-fp-bal="1" data-fp-real="NGN <?php echo number_format($bal_ngn, 2); ?>" data-fp-mask="NGN ••••••">
                        NGN <?php echo number_format($bal_ngn, 2); ?>
                    </div>
                    <div class="kl-bal-note">Synced with main NGN wallet &amp; FinPay ledger</div>
                </div>

                <div class="kl-bal-card">
                    <div class="kl-bal-top">
                        <div class="kl-bal-cur">
                            <span class="kl-flag" style="background:#fefce8;color:#a16207;">GH</span>
                            <span>Ghanaian Cedi</span>
                        </div>
                        <span class="fp-new-badge">NEW</span>
                    </div>
                    <div class="kl-bal-val" data-fp-bal="1" data-fp-real="GHS <?php echo number_format($bal_ghs, 2); ?>" data-fp-mask="GHS ••••••">
                        GHS <?php echo number_format($bal_ghs, 2); ?>
                    </div>
                    <div class="kl-bal-note">GHS collections reflect in FinPay &amp; general history</div>
                </div>

                <div class="kl-bal-card">
                    <div class="kl-bal-top">
                        <div class="kl-bal-cur">
                            <span class="kl-flag" style="background:#eff6ff;color:#1d4ed8;">US</span>
                            <span>US Dollar</span>
                        </div>
                        <span class="badge bg-primary bg-opacity-10 text-primary rounded-pill">Global VA</span>
                    </div>
                    <div class="kl-bal-val" data-fp-bal="1" data-fp-real="USD <?php echo number_format($bal_usd, 2); ?>" data-fp-mask="USD ••••••">
                        USD <?php echo number_format($bal_usd, 2); ?>
                    </div>
                    <div class="kl-bal-note">USD collections reflect in FinPay &amp; general history · ZAR <?php echo number_format($bal_zar, 2); ?></div>
                </div>
            </div>

            <?php if ($active_tab === 'virtual_account'): ?>
            <div class="row g-4 mb-4">
                <div class="col-lg-6">
                    <div class="fp-card h-100 mb-0">
                        <h6 class="fw-bold mb-1">Open Ghanaian Cedi, USD, NGN or ZAR Virtual Account <span class="fp-new-badge ms-1">NEW</span></h6>
                        <p class="small text-muted mb-3">Provision a multi-currency virtual bank account tied to your profile.</p>
                        <form method="post" class="row g-3">
                            <?php echo bc_csrf_field(); ?>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Currency</label>
                                <select name="va_currency" class="form-select">
                                    <option value="GHS">Ghanaian Cedi (GHS)</option>
                                    <option value="USD">US Dollar (USD)</option>
                                    <option value="NGN">Nigerian Naira (NGN)</option>
                                    <option value="ZAR">South African Rand (ZAR)</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">BVN / Tax ID (if NGN)</label>
                                <input type="text" name="va_bvn" class="form-control" placeholder="Optional for GHS/USD">
                            </div>
                            <div class="col-12">
                                <button type="submit" name="create_klasha_va" class="btn btn-primary rounded-pill px-4 fw-bold">
                                    <i class="bi bi-plus-circle me-1"></i> Create Virtual Account
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="fp-card h-100 mb-0">
                        <h6 class="fw-bold mb-1">Verify &amp; Credit GHS / USD Receipt <span class="fp-new-badge ms-1">NEW</span></h6>
                        <p class="small text-muted mb-3">Confirm a settled collection reference to reflect funds in your balance, FinPay history, and general transaction history.</p>
                        <form method="post" class="row g-3">
                            <?php echo bc_csrf_field(); ?>
                            <div class="col-12">
                                <label class="form-label small fw-bold">Collection / Gate Reference</label>
                                <input type="text" name="collection_reference" class="form-control" placeholder="e.g. FPL-..." required>
                            </div>
                            <div class="col-12">
                                <button type="submit" name="verify_klasha_collection" class="btn btn-outline-primary rounded-pill px-4 fw-bold">
                                    <i class="bi bi-check2-circle me-1"></i> Verify &amp; Reflect Funds
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="fp-card">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <div>
                        <h6 class="fw-bold mb-0">My FinPay Multi-Currency Virtual Accounts</h6>
                        <span class="small text-muted">Copy account details to receive Ghana Cedi (GHS), USD, NGN &amp; ZAR transfers</span>
                    </div>
                    <a href="VirtualBanks.php" class="small fw-bold text-decoration-none">View NGN Local Virtual Banks →</a>
                </div>
                <?php if ($finpay_vas): ?>
                <div class="row g-3">
                    <?php foreach ($finpay_vas as $va): ?>
                    <div class="col-md-6">
                        <div class="border rounded-4 p-3 bg-light">
                            <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-2">
                                <strong><?php echo htmlspecialchars($va['bank_name'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                <span class="badge bg-primary bg-opacity-10 text-primary"><?php echo htmlspecialchars($va['currency'], ENT_QUOTES, 'UTF-8'); ?></span>
                            </div>
                            <div class="fp-va-numbox">
                                <span class="fp-va-num"><?php echo htmlspecialchars($va['account_number'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill flex-shrink-0" onclick="fpCopy('<?php echo htmlspecialchars($va['account_number'], ENT_QUOTES, 'UTF-8'); ?>', this)">Copy</button>
                            </div>
                            <div class="small text-muted">Account Name: <strong class="text-dark"><?php echo htmlspecialchars($va['account_name'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php else: ?>
                <div class="alert alert-light border small mb-0">No GHS/USD/ZAR FinPay virtual accounts provisioned yet. Use the form above to generate your dedicated multi-currency account.</div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if ($active_tab === 'klasha_wire'): ?>
            <div class="fp-card">
                <h6 class="fw-bold mb-1">Global Wire — International Bank Transfers <span class="fp-new-badge ms-1">NEW</span></h6>
                <p class="small text-muted mb-3">Send cross-border wires to USD, GBP, EUR, CAD and global bank accounts.</p>
                <form method="post" class="row g-3">
                    <?php echo bc_csrf_field(); ?>
                    <input type="hidden" name="request_key" value="<?php echo htmlspecialchars($svc_form_key, ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="col-md-6"><label class="form-label small fw-bold">Beneficiary Name</label><input type="text" name="wire_recipient_name" class="form-control" required></div>
                    <div class="col-md-6"><label class="form-label small fw-bold">Account / IBAN</label><input type="text" name="wire_account_number" class="form-control" required></div>
                    <div class="col-md-4"><label class="form-label small fw-bold">Bank Name / SWIFT</label><input type="text" name="wire_bank_name" class="form-control"></div>
                    <div class="col-md-4"><label class="form-label small fw-bold">Destination Currency</label>
                        <select name="wire_currency" class="form-select"><option value="USD">USD</option><option value="GBP">GBP</option><option value="EUR">EUR</option><option value="CAD">CAD</option></select>
                    </div>
                    <div class="col-md-4"><label class="form-label small fw-bold">Amount</label><input type="number" step="0.01" min="1" name="wire_amount" class="form-control" required></div>
                    <div class="col-12"><button type="submit" name="submit_klasha_wire" class="btn btn-primary rounded-pill px-4 fw-bold">Submit Global Wire Request</button></div>
                </form>
            </div>
            <?php endif; ?>

            <?php if ($active_tab === 'pay_to_china'): ?>
            <div class="fp-card">
                <h6 class="fw-bold mb-1">Pay to China in 3 Steps (CNY / RMB) <span class="fp-new-badge ms-1">NEW</span></h6>
                <p class="small text-muted mb-3">Send RMB/CNY payouts directly to Alipay, WeChat Pay, and Chinese bank accounts at live FX.</p>
                <form method="post" class="row g-3">
                    <?php echo bc_csrf_field(); ?>
                    <input type="hidden" name="request_key" value="<?php echo htmlspecialchars($svc_form_key, ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="col-md-6"><label class="form-label small fw-bold">Chinese Recipient Name</label><input type="text" name="china_recipient_name" class="form-control" required></div>
                    <div class="col-md-6"><label class="form-label small fw-bold">Alipay / WeChat / Bank Account ID</label><input type="text" name="china_account_id" class="form-control" required></div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">Settlement Channel / Bank</label>
                        <select name="china_bank_code" class="form-select">
                            <option value="ALIPAY">Alipay (CNY)</option>
                            <option value="WECHAT">WeChat Pay (CNY)</option>
                            <?php foreach ($cny_banks as $cb):
                                $bcode = (string)($cb['bankCode'] ?? $cb['code'] ?? '');
                                $bname = (string)($cb['bankName'] ?? $cb['name'] ?? $bcode);
                                if ($bcode !== ''): ?>
                                    <option value="<?php echo htmlspecialchars($bcode, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($bname, ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endif; endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6"><label class="form-label small fw-bold">Amount (USD Equivalent)</label><input type="number" step="0.01" min="1" name="china_amount_usd" class="form-control" required></div>
                    <div class="col-12"><button type="submit" name="submit_pay_to_china" class="btn btn-primary rounded-pill px-4 fw-bold">Submit Pay to China Request</button></div>
                </form>
            </div>
            <?php endif; ?>

            <?php if ($active_tab === 'klasha_pay'): ?>
            <div class="fp-card">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <div>
                        <h6 class="fw-bold mb-0">Stablecoin Pay — USDC &amp; USDT Multi-Currency Wallets <span class="fp-new-badge ms-1">NEW</span></h6>
                        <span class="small text-muted">Hold USDC (<?php echo number_format($bal_usdc, 2); ?>) &amp; USDT (<?php echo number_format($bal_usdt, 2); ?>) or submit stablecoin payouts</span>
                    </div>
                </div>
                <form method="post" class="row g-3">
                    <?php echo bc_csrf_field(); ?>
                    <input type="hidden" name="request_key" value="<?php echo htmlspecialchars($svc_form_key, ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="col-md-3"><label class="form-label small fw-bold">Token</label><select name="stablecoin_currency" class="form-select"><option value="USDC">USDC</option><option value="USDT">USDT</option></select></div>
                    <div class="col-md-3"><label class="form-label small fw-bold">Network</label><select name="stablecoin_network" class="form-select"><option value="TRC20">TRC20</option><option value="ERC20">ERC20</option><option value="BEP20">BEP20</option><option value="SOL">Solana</option></select></div>
                    <div class="col-md-3"><label class="form-label small fw-bold">Amount</label><input type="number" step="0.01" min="1" name="stablecoin_amount" class="form-control" required></div>
                    <div class="col-md-3"><label class="form-label small fw-bold">Destination Address</label><input type="text" name="stablecoin_address" class="form-control" required></div>
                    <div class="col-12"><button type="submit" name="submit_klasha_pay" class="btn btn-primary rounded-pill px-4 fw-bold">Submit Stablecoin Payout</button></div>
                </form>
            </div>
            <?php endif; ?>

            <?php if ($active_tab === 'payment_link'): ?>
            <div class="fp-card">
                <h6 class="fw-bold mb-1">FinPay Payment Link &amp; Collection Reference <span class="fp-new-badge ms-1">NEW</span></h6>
                <p class="small text-muted mb-3">Generate a tracked GHS, USD, NGN, or ZAR payment reference to collect funds and verify settlement on FinPay.</p>
                <form method="post" class="row g-3">
                    <?php echo bc_csrf_field(); ?>
                    <div class="col-md-4"><label class="form-label small fw-bold">Currency</label><select name="pl_currency" class="form-select"><option value="GHS">GHS</option><option value="USD">USD</option><option value="NGN">NGN</option><option value="ZAR">ZAR</option></select></div>
                    <div class="col-md-4"><label class="form-label small fw-bold">Amount</label><input type="number" step="0.01" min="1" name="pl_amount" class="form-control" required></div>
                    <div class="col-md-4"><label class="form-label small fw-bold">Description</label><input type="text" name="pl_description" class="form-control" placeholder="Invoice / Order"></div>
                    <div class="col-12"><button type="submit" name="create_klasha_payment_link" class="btn btn-primary rounded-pill px-4 fw-bold">Generate Collection Reference</button></div>
                </form>
                <?php if ($created_payment_ref !== ''): ?>
                    <div class="alert alert-success mt-3 mb-0 small">Reference: <strong><?php echo htmlspecialchars($created_payment_ref, ENT_QUOTES, 'UTF-8'); ?></strong></div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if ($active_tab === 'exchange_rates'): ?>
            <div class="fp-card">
                <h6 class="fw-bold mb-1">Live Exchange Rates <span class="fp-new-badge ms-1">NEW</span></h6>
                <p class="small text-muted mb-3">Fetch live read-only FX conversion quotes across NGN, GHS, USD, ZAR, and CNY.</p>
                <form method="post" class="row g-3">
                    <?php echo bc_csrf_field(); ?>
                    <div class="col-md-4"><label class="form-label small fw-bold">From Currency</label><select name="fx_source" class="form-select"><option value="NGN">NGN</option><option value="GHS">GHS</option><option value="USD">USD</option><option value="ZAR">ZAR</option></select></div>
                    <div class="col-md-4"><label class="form-label small fw-bold">To Currency</label><select name="fx_destination" class="form-select"><option value="GHS">GHS</option><option value="USD">USD</option><option value="CNY">CNY</option><option value="NGN">NGN</option></select></div>
                    <div class="col-md-4"><label class="form-label small fw-bold">Amount</label><input type="number" step="0.01" min="1" name="fx_amount" class="form-control" value="100"></div>
                    <div class="col-12"><button type="submit" name="check_klasha_fx" class="btn btn-primary rounded-pill px-4 fw-bold">Get Live FX Rate</button></div>
                </form>
                <?php if (is_array($fx_preview) && !empty($fx_preview['ok'])): ?>
                    <div class="alert alert-success mt-3 mb-0 small">
                        <strong><?php echo number_format((float)$fx_preview['amount'], 2) . ' ' . htmlspecialchars($fx_preview['src']); ?></strong>
                        = <strong><?php echo number_format((float)($fx_preview['data']['destinationAmount'] ?? 0), 2) . ' ' . htmlspecialchars($fx_preview['dst']); ?></strong>
                        <?php if (isset($fx_preview['data']['rate'])): ?> (Rate: <?php echo htmlspecialchars((string)$fx_preview['data']['rate']); ?>)<?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- FinPay History & Settlements -->
            <div class="fp-card">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <div>
                        <h6 class="fw-bold mb-0">FinPay Multi-Currency History &amp; Settlements</h6>
                        <span class="small text-muted">All GHS, USD, ZAR, NGN &amp; stablecoin virtual bank movements (also mirrored to <a href="Transactions.php">General Transaction History</a>)</span>
                    </div>
                    <div class="fp-tx-tools">
                        <input type="text" id="fpTxSearch" class="form-control form-control-sm fp-tx-search" placeholder="Search reference / currency...">
                        <button type="button" class="btn btn-sm btn-outline-secondary flex-shrink-0" onclick="fpExportCsv()"><i class="bi bi-download me-1"></i> Export</button>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table kl-tx-table mb-0" id="fpTxTable">
                        <thead>
                            <tr>
                                <th>Reference</th>
                                <th>Direction / Rail</th>
                                <th>Currency</th>
                                <th>Amount</th>
                                <th>Balance After</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($finpay_history): foreach ($finpay_history as $h):
                                $c = strtoupper((string)($h['currency_code'] ?? 'NGN'));
                                $dir = strtolower((string)($h['direction'] ?? 'credit'));
                                $row_txt = strtolower(($h['reference'] ?? '') . ' ' . $c . ' ' . $dir);
                            ?>
                            <tr data-fp-row="1" data-fp-text="<?php echo htmlspecialchars($row_txt, ENT_QUOTES, 'UTF-8'); ?>">
                                <td class="fw-bold font-monospace"><?php echo htmlspecialchars((string)$h['reference'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td>
                                    <span class="badge <?php echo $dir === 'credit' ? 'bg-success bg-opacity-10 text-success' : 'bg-danger bg-opacity-10 text-danger'; ?>">
                                        <?php echo strtoupper($dir); ?>
                                    </span>
                                    <span class="small text-muted ms-1">FinPay Rail</span>
                                </td>
                                <td class="fw-bold"><?php echo htmlspecialchars($c, ENT_QUOTES, 'UTF-8'); ?></td>
                                <td class="fw-bold"><?php echo htmlspecialchars($c) . ' ' . number_format((float)$h['amount'], 2); ?></td>
                                <td><?php echo htmlspecialchars($c) . ' ' . number_format((float)$h['balance_after'], 2); ?></td>
                                <td class="text-muted small"><?php echo htmlspecialchars((string)$h['created_at'], ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                            <?php endforeach; else: ?>
                            <tr><td colspan="6" class="text-center text-muted py-4">No FinPay multi-currency settlements yet. Credits to your GHS or USD virtual account will appear here and in general transaction history.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($klasha_requests): ?>
                <hr class="my-4">
                <h6 class="fw-bold mb-2">Submitted FinPay Payout Requests (Wire / China / Stablecoin)</h6>
                <div class="table-responsive">
                    <table class="table kl-tx-table mb-0">
                        <thead><tr><th>Reference</th><th>Service</th><th>Recipient</th><th>Amount</th><th>Status</th></tr></thead>
                        <tbody>
                            <?php foreach ($klasha_requests as $kr):
                                $kp = json_decode($kr['payload'] ?? '{}', true) ?: [];
                                $raw_svc = (string)($kp['service'] ?? 'global_transfer');
                                $lbl_svc = $fp_service_labels[$raw_svc] ?? ucwords(str_replace('_', ' ', $raw_svc));
                            ?>
                            <tr>
                                <td class="font-monospace fw-bold"><?php echo htmlspecialchars((string)$kr['reference'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($lbl_svc, ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars((string)($kp['recipient_name'] ?? '—'), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars((string)($kp['currency'] ?? 'USD')) . ' ' . number_format((float)($kp['amount_usd'] ?? 0), 2); ?></td>
                                <td><span class="badge bg-warning bg-opacity-10 text-dark"><?php echo htmlspecialchars((string)($kr['status'] ?? 'pending'), ENT_QUOTES, 'UTF-8'); ?></span></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<script>
(function(){
    var key = 'bc_fp_hide_balances';
    function applyFp(hidden){
        document.querySelectorAll('[data-fp-bal="1"]').forEach(function(el){
            el.textContent = hidden ? el.getAttribute('data-fp-mask') : el.getAttribute('data-fp-real');
        });
        var txt = document.getElementById('fpEyeText');
        var ico = document.getElementById('fpEyeIcon');
        if (txt) txt.textContent = hidden ? 'Show balances' : 'Hide balances';
        if (ico) ico.className = hidden ? 'bi bi-eye me-1' : 'bi bi-eye-slash me-1';
    }
    window.fpToggleBalances = function(){
        var hidden = false;
        try { hidden = localStorage.getItem(key) === '1'; localStorage.setItem(key, hidden ? '0' : '1'); hidden = !hidden; } catch(e){}
        applyFp(hidden);
    };
    try { if (localStorage.getItem(key) === '1') applyFp(true); } catch(e){}

    window.fpCopy = function(text, btn){
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function(){
                if (btn) { var p = btn.textContent; btn.textContent = 'Copied!'; setTimeout(function(){ btn.textContent = p; }, 1400); }
            });
        }
    };

    var searchEl = document.getElementById('fpTxSearch');
    if (searchEl) {
        searchEl.addEventListener('input', function(){
            var q = searchEl.value.trim().toLowerCase();
            document.querySelectorAll('#fpTxTable tbody tr[data-fp-row="1"]').forEach(function(tr){
                tr.style.display = (!q || (tr.getAttribute('data-fp-text') || '').indexOf(q) !== -1) ? '' : 'none';
            });
        });
    }

    window.fpExportCsv = function(){
        var rows = [['Reference','Direction / Rail','Currency','Amount','Balance After','Date']];
        document.querySelectorAll('#fpTxTable tbody tr[data-fp-row="1"]').forEach(function(tr){
            if (tr.style.display === 'none') return;
            var cols = Array.from(tr.querySelectorAll('td')).map(function(td){
                return '"' + (td.innerText || '').replace(/\s+/g, ' ').trim().replace(/"/g, '""') + '"';
            });
            if (cols.length) rows.push(cols);
        });
        var blob = new Blob([rows.map(function(r){ return r.join(','); }).join('\n')], { type: 'text/csv;charset=utf-8;' });
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'finpay-history.csv';
        a.click();
    };
    var activePill = document.querySelector('.fp-board-pills .fp-pill-btn.is-active');
    if (activePill && typeof activePill.scrollIntoView === 'function') {
        activePill.scrollIntoView({ inline: 'center', block: 'nearest' });
    }
})();
</script>
<?php bc_app_foot(); ?>
