<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-config.php");
include("../func/bc-crypto-func.php");
include_once(__DIR__ . "/../func/bc-fintech-services.php");
require_once __DIR__ . "/../func/bc-crypto-a2p.php";
require_once __DIR__ . "/../func/bc-blockpayne.php";

if (!isset($_SESSION["user_session"]) || !isset($get_logged_user_details)) {
    header("Location: Login.php");
    exit();
}

$vid = (int)$get_logged_user_details['vendor_id'];
$username = (string)$get_logged_user_details['username'];

if (!isServiceEnabled('crypto_hub')) {
    header("Location: Dashboard.php");
    exit();
}

// §28: legacy provider mode gate — retired external API endpoints remain disabled.
$crypto_provider = bc_svc_active_provider($vid);
$crypto_provider_mode = true;
$crypto_provider_label = bc_svc_provider_label($crypto_provider);
if ($crypto_provider_mode && (isset($_POST['action']) || isset($_GET['get_rate']))) {
    echo json_encode(['status' => 'error', 'message' => 'Crypto services are being provisioned for this platform. No trade was executed.']);
    exit();
}

$kycBlocked = (function_exists('isKYCEnforced') && isKYCEnforced() && (int)($get_logged_user_details['kyc_status'] ?? 0) !== 2);
$activeTab = in_array(($_GET['tab'] ?? 'buy'), ['buy', 'sell', 'swap'], true) ? $_GET['tab'] : 'buy';
$bpCfg = bc_bp_get_config($vid);

$bpScheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) ? 'https' : 'http';
$bpHost = (string)($_SERVER['HTTP_HOST'] ?? '');
$bpCallbackUrl = ($bpHost !== '') ? ('https://' . $bpHost . '/users-blockpayne.php') : '';
$bpReturnBase = ($bpHost !== '') ? ($bpScheme . '://' . $bpHost . '/web/CryptoHub.php') : '';

// AJAX status verification & settlement for BlockPayne Inline Checkout
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['bp_action'] ?? '') === 'verify_invoice') {
    if (function_exists('bc_validate_csrf')) {
        bc_validate_csrf(true);
    }
    header('Content-Type: application/json');
    $ref = trim((string)($_POST['reference'] ?? ''));
    if ($ref === '') {
        echo json_encode(['ok' => false, 'message' => 'Missing reference.']);
        exit();
    }
    $chk = $connection_server->prepare('SELECT id FROM sas_crypto_transactions WHERE vendor_id=? AND username=? AND (reference=? OR plisio_tx_id=?) LIMIT 1');
    $owned = false;
    if ($chk) {
        $chk->bind_param('isss', $vid, $username, $ref, $ref);
        $chk->execute();
        $owned = (bool)$chk->get_result()->fetch_assoc();
        $chk->close();
    }
    if (!$owned) {
        echo json_encode(['ok' => false, 'message' => 'Invoice not found for your account.']);
        exit();
    }
    $sync = bc_bp_sync_and_settle_transaction($connection_server, $vid, $ref);
    $u_bal_q = mysqli_query($connection_server, "SELECT balance FROM sas_users WHERE id='" . (int)$get_logged_user_details['id'] . "' AND vendor_id='$vid' LIMIT 1");
    $newNgn = ($u_bal_q && ($ur = mysqli_fetch_assoc($u_bal_q))) ? (float)$ur['balance'] : (float)($get_logged_user_details['balance'] ?? 0);
    $sync['ngn_balance'] = $newNgn;
    echo json_encode($sync);
    exit();
}

// BlockPayne direct CryptoHub wallet deposit checkout
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['bp_action'] ?? '') === 'bp_deposit') {
    $isAjax = !empty($_POST['bp_ajax']);
    if (function_exists('bc_validate_csrf')) {
        bc_validate_csrf($isAjax);
    }
    $pin = (string)($_POST['pin'] ?? '');
    if ($kycBlocked) {
        $res = ['ok' => false, 'message' => 'Complete KYC verification before depositing on CryptoHub.'];
    } elseif (!bc_verify_pin_secure($pin, $get_logged_user_details, 'crypto_a2p')) {
        $res = ['ok' => false, 'message' => 'Invalid Transaction PIN. Please verify and try again.'];
    } else {
        $res = bc_bp_start_deposit_checkout($connection_server, $vid, $get_logged_user_details, $_POST, $bpCallbackUrl, $bpReturnBase ? ($bpReturnBase . '?tab=buy') : '');
    }
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode($res);
        exit();
    }
    if (!empty($res['ok']) && !empty($res['reference'])) {
        header("Location: ViewCryptoInvoice.php?ref=" . urlencode((string)$res['reference']) . "&open=1");
        exit();
    }
    $_SESSION['crypto_a2p_flash'] = ['ok' => false, 'tab' => 'buy', 'message' => (string)($res['message'] ?? 'Unable to initialize deposit checkout.')];
    header("Location: CryptoHub.php?tab=buy");
    exit();
}

// Handle A2P / P2A Desk actions (with automatic BlockPayne routing for supported P2A Sell orders)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['a2p_action'])) {
    $isAjax = !empty($_POST['bp_ajax']);
    if (function_exists('bc_validate_csrf')) {
        bc_validate_csrf($isAjax);
    }
    $a2pAction = (string)$_POST['a2p_action'];
    $pin = (string)($_POST['pin'] ?? '');
    $redirectTab = 'buy';
    if ($a2pAction === 'p2a_sell') $redirectTab = 'sell';
    elseif ($a2pAction === 'a2p_swap') $redirectTab = 'swap';

    if ($kycBlocked) {
        $flashRes = ['ok' => false, 'tab' => $redirectTab, 'message' => 'Complete KYC verification before trading on CryptoHub.'];
    } elseif (!bc_verify_pin_secure($pin, $get_logged_user_details, 'crypto_a2p')) {
        $flashRes = ['ok' => false, 'tab' => $redirectTab, 'message' => 'Invalid Transaction PIN. Please verify and try again.'];
    } else {
        if ($a2pAction === 'a2p_buy') {
            $res = bc_crypto_a2p_submit_buy($connection_server, $vid, $get_logged_user_details, $_POST);
            $flashRes = ['ok' => $res['ok'], 'tab' => 'buy', 'message' => $res['message']];
        } elseif ($a2pAction === 'p2a_sell') {
            $sellSource = (string)($_POST['sell_source'] ?? 'external');
            $sellAsset = strtoupper(trim((string)($_POST['asset'] ?? '')));
            if ($sellSource === 'external' && bc_bp_supports_asset($bpCfg, $sellAsset)) {
                $bpSell = bc_bp_start_sell_checkout($connection_server, $vid, $get_logged_user_details, $_POST, $bpCallbackUrl, $bpReturnBase ? ($bpReturnBase . '?tab=sell') : '');
                if ($isAjax) {
                    header('Content-Type: application/json');
                    echo json_encode(array_merge(['blockpayne' => true], $bpSell));
                    exit();
                }
                if (!empty($bpSell['ok']) && !empty($bpSell['reference'])) {
                    header("Location: ViewCryptoInvoice.php?ref=" . urlencode((string)$bpSell['reference']) . "&open=1");
                    exit();
                }
                $flashRes = ['ok' => false, 'tab' => 'sell', 'message' => (string)($bpSell['message'] ?? 'Unable to initialize BlockPayne checkout.')];
            } else {
                $res = bc_crypto_a2p_submit_sell($connection_server, $vid, $get_logged_user_details, $_POST);
                $flashRes = ['ok' => $res['ok'], 'tab' => 'sell', 'message' => $res['message']];
            }
        } elseif ($a2pAction === 'a2p_swap') {
            $res = bc_crypto_a2p_execute_swap($connection_server, $vid, $get_logged_user_details, $_POST);
            $flashRes = ['ok' => $res['ok'], 'tab' => 'swap', 'to_is_ngn' => !empty($res['to_is_ngn']), 'message' => $res['message']];
        } else {
            $flashRes = ['ok' => false, 'tab' => 'buy', 'message' => 'Unknown CryptoHub action.'];
        }
    }
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => !empty($flashRes['ok']), 'message' => (string)($flashRes['message'] ?? 'Unable to process request.')]);
        exit();
    }
    $_SESSION['crypto_a2p_flash'] = $flashRes;
    header("Location: CryptoHub.php?tab=" . urlencode($redirectTab));
    exit();
}

$flash = $_SESSION['crypto_a2p_flash'] ?? null;
unset($_SESSION['crypto_a2p_flash']);
if (is_array($flash) && !empty($flash['tab']) && in_array($flash['tab'], ['buy', 'sell', 'swap'], true)) {
    $activeTab = $flash['tab'];
}

// Refresh user balance after any redirect
$u_bal_q = mysqli_query($connection_server, "SELECT balance FROM sas_users WHERE id='" . (int)$get_logged_user_details['id'] . "' AND vendor_id='$vid' LIMIT 1");
if ($u_bal_q && $u_bal_r = mysqli_fetch_assoc($u_bal_q)) {
    $get_logged_user_details['balance'] = $u_bal_r['balance'];
}
$ngnBalance = (float)($get_logged_user_details['balance'] ?? 0);

$currencies = []; // Legacy provider catalogue disabled
$userWallets = getUserCryptoWallets($vid, $username);
$a2pBundle = bc_crypto_a2p_all_quotes($vid, false);
$a2pCfg = $a2pBundle['config'];
$a2pRates = $a2pBundle['rates'];
$a2pQuotes = $a2pBundle['quotes'];

$enabledQuotes = [];
foreach ($a2pQuotes as $code => $q) {
    if (!empty($q['enabled'])) {
        $enabledQuotes[$code] = $q;
    }
}
$catalogue = bc_crypto_a2p_catalogue();

// Compute portfolio NGN value across user's crypto wallets
$portfolioNgn = 0.0;
$walletCards = [];
foreach ($a2pQuotes as $code => $q) {
    $bal = (float)($userWallets[$code]['balance'] ?? 0);
    if ($q['enabled'] || $bal > 0) {
        $valNgn = $bal * (float)$q['base_ngn'];
        $portfolioNgn += $valNgn;
        $walletCards[$code] = [
            'code' => $code,
            'symbol' => $q['symbol'],
            'name' => $q['name'],
            'network_label' => $q['network_label'],
            'icon' => $q['icon'],
            'balance' => $bal,
            'val_ngn' => $valNgn,
            'quote' => $q,
        ];
    }
}
// Include any non-zero legacy wallet code (e.g. USDT_TRX)
foreach ($userWallets as $wCode => $wRow) {
    $wBal = (float)($wRow['balance'] ?? 0);
    if ($wBal > 0 && !isset($walletCards[$wCode])) {
        $fallbackRate = ($wCode === 'USDT_TRX') ? ($a2pQuotes['USDT_TRC20']['base_ngn'] ?? 0) : 0;
        $portfolioNgn += ($wBal * $fallbackRate);
        $walletCards[$wCode] = [
            'code' => $wCode,
            'symbol' => ($wCode === 'USDT_TRX') ? 'USDT' : $wCode,
            'name' => ($wCode === 'USDT_TRX') ? 'Tether (Legacy TRC-20)' : $wCode,
            'network_label' => 'Legacy Wallet',
            'icon' => strtolower(str_replace('_', '-', $wCode)) . '.png',
            'balance' => $wBal,
            'val_ngn' => $wBal * $fallbackRate,
            'quote' => null,
        ];
    }
}

$supported = array_keys($enabledQuotes);
$csrfFieldHtml = function_exists('bc_csrf_field') ? bc_csrf_field() : '';
$rateSourceBadge = ($a2pRates['source'] === 'manual' || $a2pRates['source'] === 'manual_fallback')
    ? 'Admin Fixed Rate'
    : 'Live Market + Markup';

include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("CryptoHub | " . ($get_all_site_details["site_title"]));
?>
<style data-pkx="page-redesign">
/* CryptoHub A2P/P2A Desk — modern responsive layout using --brand tokens */
.pk-app__wrap .ch-hero {
    background: linear-gradient(135deg, var(--brand) 0%, var(--brand-ink) 100%);
    color: var(--brand-fg, #fff);
    border-radius: 22px;
    padding: 1.5rem 1.65rem;
    position: relative;
    overflow: hidden;
    box-shadow: 0 18px 38px -22px color-mix(in srgb, var(--brand) 65%, #000);
}
.pk-app__wrap .ch-hero::after {
    content: "";
    position: absolute;
    width: 240px;
    height: 240px;
    border-radius: 50%;
    background: rgba(255, 255, 255, .08);
    top: -80px;
    right: -60px;
    pointer-events: none;
}
.pk-app__wrap .ch-hero__bal {
    font-size: clamp(1.55rem, 4vw, 2.25rem);
    font-weight: 800;
    letter-spacing: -.02em;
    line-height: 1.15;
    overflow-wrap: anywhere;
}
.pk-app__wrap .ch-hero__pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 12px;
    border-radius: 999px;
    font-size: .74rem;
    font-weight: 700;
    background: rgba(255, 255, 255, .16);
    border: 1px solid rgba(255, 255, 255, .24);
    color: #fff;
}
.pk-app__wrap .coin-icons-row { display: flex; align-items: center; flex-wrap: wrap; }
.pk-app__wrap .coin-icons-row img {
    width: 34px; height: 34px; border-radius: 50%; object-fit: contain; background: #fff; padding: 3px;
    border: 2px solid rgba(255,255,255,.8); box-shadow: 0 4px 10px rgba(2,6,23,.28); margin-left: -8px;
}
.pk-app__wrap .coin-icons-row img:first-child { margin-left: 0; }
.pk-app__wrap .ch-withdraw-strip {
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: 18px;
    padding: 1rem 1.2rem;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.pk-app__wrap .ch-wallet-strip {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(155px, 100%), 1fr));
    gap: 12px;
}
.pk-app__wrap .cw-card {
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: 16px;
    padding: .95rem 1rem;
    transition: transform .15s ease, box-shadow .15s ease, border-color .15s ease;
    cursor: pointer;
}
.pk-app__wrap .cw-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 14px 26px -18px rgba(11, 18, 32, .3);
    border-color: color-mix(in srgb, var(--brand) 45%, var(--line));
}
.pk-app__wrap .cw-icon {
    width: 38px; height: 38px; border-radius: 12px; background: var(--wash); border: 1px solid var(--line);
    display: flex; align-items: center; justify-content: center; flex-shrink: 0;
}
.pk-app__wrap .cw-icon img { width: 22px; height: 22px; object-fit: contain; }
.pk-app__wrap .ch-desk-card {
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: 20px;
    box-shadow: 0 12px 28px -20px rgba(11, 18, 32, .25);
    overflow: hidden;
}
.pk-app__wrap .ch-tabs {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 6px;
    background: var(--wash);
    padding: 6px;
    border-radius: 14px;
    border: 1px solid var(--line);
}
.pk-app__wrap .ch-tab {
    border: 0;
    background: transparent;
    color: var(--muted);
    font-weight: 700;
    font-size: .88rem;
    padding: 10px 8px;
    border-radius: 10px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    transition: background .15s ease, color .15s ease, box-shadow .15s ease;
}
.pk-app__wrap .ch-tab.is-active {
    background: var(--brand);
    color: var(--brand-fg, #fff);
    box-shadow: 0 6px 14px -8px color-mix(in srgb, var(--brand) 75%, #000);
}
.pk-app__wrap .ch-panel[hidden] { display: none !important; }
.pk-app__wrap .ch-quote-box {
    background: var(--wash);
    border: 1px solid var(--line);
    border-radius: 14px;
    padding: .95rem 1.05rem;
}
.pk-app__wrap .ch-addr-box {
    background: color-mix(in srgb, var(--brand) 10%, var(--surface));
    border: 2px solid var(--brand);
    border-radius: 16px;
    padding: 1.15rem 1.25rem;
    box-shadow: 0 14px 30px -18px color-mix(in srgb, var(--brand) 55%, #000);
}
.pk-app__wrap .ch-addr-box.is-unconfigured {
    background: #fffbeb;
    border-color: #d97706;
    box-shadow: 0 14px 30px -18px rgba(217, 119, 6, .45);
}
.pk-app__wrap .ch-addr-box__title {
    font-size: .95rem;
    font-weight: 800;
    color: var(--ink);
    letter-spacing: .01em;
}
.pk-app__wrap .ch-addr-box__input {
    font-size: 1rem;
    font-weight: 800;
    letter-spacing: .015em;
    color: #0b1220;
    background: #ffffff;
    border: 2px solid color-mix(in srgb, var(--brand) 45%, var(--line));
    border-radius: 12px;
    padding: .75rem 1rem;
}
.pk-app__wrap .ch-addr-box.is-unconfigured .ch-addr-box__input {
    color: #92400e;
    border-color: #f59e0b;
    background: #ffffff;
}
.pk-app__wrap .ch-source-block {
    background: color-mix(in srgb, var(--brand) 5%, var(--wash));
    border: 2px solid color-mix(in srgb, var(--brand) 30%, var(--line));
    border-radius: 14px;
    padding: .75rem .9rem;
}
.pk-app__wrap .ch-source-block .form-label {
    font-weight: 800;
    letter-spacing: .03em;
    text-transform: uppercase;
    color: var(--ink);
}
.pk-app__wrap .ch-source-block .form-select {
    font-weight: 700;
    border: 1.5px solid color-mix(in srgb, var(--brand) 35%, var(--line));
}
.pk-app__wrap .ch-quick-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}
.pk-app__wrap .ch-chip {
    border: 1px solid var(--line);
    background: var(--surface);
    color: var(--ink);
    font-size: .75rem;
    font-weight: 700;
    padding: 4px 10px;
    border-radius: 999px;
    cursor: pointer;
}
.pk-app__wrap .ch-chip:hover {
    border-color: var(--brand);
    color: var(--brand-ink);
}
.pk-app__wrap .ch-side-card {
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: 18px;
    padding: 1.2rem;
}
.pk-app__wrap .ch-route-btn {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 12px 14px;
    border-radius: 14px;
    border: 1px solid var(--line);
    background: var(--wash);
    color: var(--ink);
    text-decoration: none;
    transition: border-color .15s ease, transform .15s ease;
}
.pk-app__wrap .ch-route-btn:hover {
    border-color: var(--brand);
    transform: translateY(-1px);
    color: var(--brand-ink);
}
.pk-app__wrap .ch-guide-toggle {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    border: 1.5px solid color-mix(in srgb, var(--brand) 38%, var(--line));
    background: color-mix(in srgb, var(--brand) 8%, var(--surface));
    color: var(--brand-ink, var(--ink));
    font-size: .8rem;
    font-weight: 700;
    padding: 7px 14px;
    border-radius: 999px;
    cursor: pointer;
    transition: background .15s ease, border-color .15s ease, color .15s ease;
}
.pk-app__wrap .ch-guide-toggle:hover,
.pk-app__wrap .ch-guide-toggle[aria-expanded="true"] {
    background: var(--brand);
    border-color: var(--brand);
    color: var(--brand-fg, #fff);
}
.pk-app__wrap .ch-guide-toggle .ch-guide-chev {
    transition: transform .18s ease;
}
.pk-app__wrap .ch-guide-toggle[aria-expanded="true"] .ch-guide-chev {
    transform: rotate(180deg);
}
.pk-app__wrap .ch-guide-panel {
    background: var(--wash);
    border: 1.5px solid color-mix(in srgb, var(--brand) 28%, var(--line));
    border-radius: 16px;
    padding: 1rem 1.15rem;
}
.pk-app__wrap .ch-guide-panel[hidden] { display: none !important; }
.pk-app__wrap .ch-guide-step {
    background: var(--surface);
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: .8rem .95rem;
    transition: border-color .2s ease, box-shadow .2s ease;
}
.pk-app__wrap .ch-guide-step.is-highlighted {
    border-color: var(--brand);
    box-shadow: 0 0 0 3px color-mix(in srgb, var(--brand) 16%, transparent);
}
.pk-app__wrap .ch-tx-helper {
    margin-top: .45rem;
    padding: .6rem .75rem;
    border-radius: 10px;
    background: color-mix(in srgb, var(--brand) 7%, var(--wash));
    border: 1px solid color-mix(in srgb, var(--brand) 26%, var(--line));
    font-size: .76rem;
    line-height: 1.42;
    color: var(--ink);
}
@media (max-width: 575.98px) {
    .pk-app__wrap .ch-hero { padding: 1.2rem; border-radius: 18px; }
    .pk-app__wrap .ch-tabs { flex: 1 0 100%; width: 100%; }
    .pk-app__wrap .ch-tab { font-size: .8rem; padding: 9px 4px; }
    .pk-app__wrap .ch-guide-toggle { width: 100%; justify-content: center; }
    .pk-app__wrap .ch-addr-box { padding: .95rem; }
}
</style>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "CRYPTO HUB", "crumb" => "Home / Crypto Hub")); ?>

<section class="section dashboard">
    <?php if (is_array($flash) && !empty($flash['message'])): ?>
        <div class="alert alert-<?php echo !empty($flash['ok']) ? 'success' : 'danger'; ?> border-0 rounded-4 shadow-sm mb-3 d-flex align-items-center justify-content-between flex-wrap gap-2">
            <div>
                <i class="bi <?php echo !empty($flash['ok']) ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill'; ?> me-2"></i>
                <?php echo htmlspecialchars((string)$flash['message'], ENT_QUOTES, 'UTF-8'); ?>
            </div>
            <?php if (!empty($flash['ok']) && !empty($flash['to_is_ngn'])): ?>
                <div class="d-flex gap-2">
                    <a href="SendFund.php" class="btn btn-sm btn-success rounded-pill px-3 fw-bold">Send Fund (Bank)</a>
                    <a href="IntlTransfer.php" class="btn btn-sm btn-outline-success rounded-pill px-3 fw-bold">Intl Transfer</a>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- Modern Hero -->
    <div class="ch-hero mb-4">
        <div class="row align-items-center g-3 position-relative" style="z-index: 2;">
            <div class="col-lg-7">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                    <span class="ch-hero__pill"><i class="bi bi-shield-check"></i> Admin ↔ User Desk (A2P / P2A)</span>
                    <span class="ch-hero__pill"><i class="bi bi-graph-up-arrow"></i> <?php echo htmlspecialchars($rateSourceBadge, ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php if (!empty($bpCfg['enabled'])): ?>
                    <span class="ch-hero__pill"><i class="bi bi-lightning-charge-fill"></i> BlockPayne Inline (<?php echo htmlspecialchars(strtoupper((string)$bpCfg['rail']), ENT_QUOTES, 'UTF-8'); ?>)</span>
                    <?php endif; ?>
                </div>
                <div class="small opacity-75 fw-semibold">NAIRA WALLET BALANCE (FOR BUY, SWAP &amp; WITHDRAWAL)</div>
                <div class="ch-hero__bal mb-2">₦<?php echo number_format($ngnBalance, 2); ?></div>
                <div class="small opacity-90 mb-3">
                    Crypto Portfolio Value: <strong>≈ ₦<?php echo number_format($portfolioNgn, 2); ?></strong>
                </div>
                <div class="coin-icons-row">
                    <img src="../asset/ngn-icon.png" alt="NGN" title="Naira">
                    <img src="../asset/crypto/btc.png" alt="BTC" title="Bitcoin">
                    <img src="../asset/crypto/eth.png" alt="ETH" title="Ethereum">
                    <img src="../asset/crypto/ltc.png" alt="LTC" title="Litecoin">
                    <img src="../asset/crypto/trx.png" alt="TRX" title="Tron">
                    <img src="../asset/crypto/usdt-trx.png" alt="USDT" title="Tether TRC-20">
                    <img src="../asset/crypto/usdc.png" alt="USDC" title="USD Coin">
                    <img src="../asset/crypto/bch.png" alt="BCH" title="Bitcoin Cash">
                    <img src="../asset/crypto/doge.png" alt="DOGE" title="Dogecoin">
                </div>
            </div>
            <div class="col-lg-5 text-lg-end">
                <div class="bg-white bg-opacity-10 p-3 rounded-4 border border-white border-opacity-20 text-start d-inline-block w-100" style="max-width: 360px;">
                    <div class="small fw-bold mb-1"><i class="bi bi-arrow-right-circle me-1"></i> How Withdrawals Work</div>
                    <div class="small opacity-90 mb-3">Sell or swap your crypto into Naira (NGN), then withdraw locally or abroad in one click:</div>
                    <div class="d-flex flex-wrap gap-2">
                        <a href="SendFund.php" class="btn btn-light btn-sm rounded-pill px-3 fw-bold text-primary">
                            <i class="bi bi-bank me-1"></i> Local Bank (Send Fund)
                        </a>
                        <a href="IntlTransfer.php" class="btn btn-outline-light btn-sm rounded-pill px-3 fw-bold">
                            <i class="bi bi-globe2 me-1"></i> Intl Transfer
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php if (!empty($a2pCfg['desk_notice'])): ?>
    <div class="ch-withdraw-strip mb-4">
        <div class="d-flex align-items-center gap-2 small">
            <i class="bi bi-info-circle-fill text-primary fs-5"></i>
            <span><?php echo htmlspecialchars((string)$a2pCfg['desk_notice'], ENT_QUOTES, 'UTF-8'); ?></span>
        </div>
        <div class="d-flex gap-2 flex-shrink-0">
            <a href="CryptoOverview.php" class="btn btn-sm btn-outline-secondary rounded-pill px-3">Overview</a>
            <a href="CryptoInvoices.php" class="btn btn-sm btn-outline-primary rounded-pill px-3">Invoices</a>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($kycBlocked): ?>
    <div class="alert alert-danger border-0 rounded-4 shadow-sm mb-4 d-flex align-items-center justify-content-between flex-wrap gap-3 p-4">
        <div class="d-flex align-items-center">
            <div class="bg-danger bg-opacity-10 text-danger rounded-circle p-3 me-3">
                <i class="bi bi-shield-lock-fill fs-3"></i>
            </div>
            <div>
                <h6 class="fw-bold mb-1">KYC Verification Required</h6>
                <p class="small mb-0 text-muted">CryptoHub Buy, Sell, and Swap actions are locked until your identity is verified.</p>
            </div>
        </div>
        <a href="KYCVerification.php" class="btn btn-danger rounded-pill px-4 fw-bold shadow-sm">Complete KYC</a>
    </div>
    <?php endif; ?>

    <!-- My Crypto Wallets -->
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
        <h6 class="fw-bold mb-0">My Crypto Wallets</h6>
        <div class="d-flex align-items-center gap-2">
            <?php if (!empty($bpCfg['enabled'])): ?>
            <button type="button" class="btn btn-sm btn-primary rounded-pill px-3 fw-bold" onclick="openBpDepositModal()" <?php echo $kycBlocked ? 'disabled' : ''; ?>>
                <i class="bi bi-plus-circle me-1"></i> Deposit Crypto
            </button>
            <?php endif; ?>
            <span class="text-muted small">Click any asset to trade</span>
        </div>
    </div>
    <div class="ch-wallet-strip mb-4">
        <?php foreach ($walletCards as $wc): ?>
        <div class="cw-card" onclick="selectCryptoAsset('<?php echo htmlspecialchars($wc['code'], ENT_QUOTES, 'UTF-8'); ?>')">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <div class="d-flex align-items-center gap-2">
                    <div class="cw-icon">
                        <img src="../asset/crypto/<?php echo htmlspecialchars($wc['icon'], ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($wc['symbol'], ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div>
                        <div class="fw-bold small lh-sm"><?php echo htmlspecialchars($wc['symbol'], ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="text-muted" style="font-size:.68rem;"><?php echo htmlspecialchars($wc['network_label'], ENT_QUOTES, 'UTF-8'); ?></div>
                    </div>
                </div>
                <?php if ($wc['quote']): ?>
                <span class="badge bg-light text-dark rounded-pill" style="font-size:.65rem;">$<?php echo number_format((float)$wc['quote']['usd_price'], $wc['quote']['usd_price'] >= 10 ? 2 : 4); ?></span>
                <?php endif; ?>
            </div>
            <div class="h6 fw-bold mb-0"><?php echo rtrim(rtrim(sprintf('%.8f', (float)$wc['balance']), '0'), '.') ?: '0'; ?> <?php echo htmlspecialchars($wc['symbol'], ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="text-muted" style="font-size:.72rem;">≈ ₦<?php echo number_format((float)$wc['val_ngn'], 2); ?></div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- Main 3-Tab Desk + Side Withdrawal / Rates Guide -->
    <div class="row g-4">
        <div class="col-lg-8">
            <div class="ch-desk-card p-3 p-md-4 mb-4">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                    <div class="ch-tabs flex-grow-1" role="tablist" aria-label="CryptoHub Desk">
                        <button type="button" class="ch-tab <?php echo $activeTab === 'buy' ? 'is-active' : ''; ?>" data-ch-tab="buy" onclick="switchDeskTab('buy')">
                            <i class="bi bi-bag-plus"></i> Buy
                        </button>
                        <button type="button" class="ch-tab <?php echo $activeTab === 'sell' ? 'is-active' : ''; ?>" data-ch-tab="sell" onclick="switchDeskTab('sell')">
                            <i class="bi bi-cash-coin"></i> Sell
                        </button>
                        <button type="button" class="ch-tab <?php echo $activeTab === 'swap' ? 'is-active' : ''; ?>" data-ch-tab="swap" onclick="switchDeskTab('swap')">
                            <i class="bi bi-arrow-left-right"></i> Swap
                        </button>
                    </div>
                    <button type="button" class="ch-guide-toggle" id="chGuideToggleBtn" aria-expanded="false" aria-controls="chGuidePanel" onclick="toggleTransactionGuide()">
                        <i class="bi bi-journal-text"></i>
                        <span id="chGuideToggleLabel">Read Transaction Guide</span>
                        <i class="bi bi-chevron-down ch-guide-chev"></i>
                    </button>
                </div>

                <!-- Collapsible Transaction Guide & Instructions -->
                <div class="ch-guide-panel mb-4" id="chGuidePanel" hidden>
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <div>
                            <h6 class="fw-bold mb-0"><i class="bi bi-compass text-primary me-1"></i> CryptoHub Transaction Guide &amp; Instructions</h6>
                            <small class="text-muted">Follow these steps carefully before submitting a Buy, Sell, or Swap order.</small>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3" onclick="toggleTransactionGuide(false)">Hide Guide</button>
                    </div>

                    <div class="row g-2">
                        <div class="col-12">
                            <div class="ch-guide-step" id="chGuideSellStep">
                                <div class="fw-bold small text-success mb-1"><i class="bi bi-cash-coin me-1"></i> How to Sell Crypto &amp; Copy Your Blockchain TX Hash</div>
                                <ol class="small mb-1 ps-3">
                                    <li>Select the <strong>Cryptocurrency &amp; Network</strong> you want to sell and choose <strong>External Wallet</strong> (or choose <em>My CryptoHub Wallet Balance</em> if selling coin already stored here).</li>
                                    <li>Copy the <strong>Admin Receiving Address</strong> shown in the Sell box and send your coin to that address using the <strong>exact matching network</strong> (e.g. TRC-20, BEP-20, BTC).</li>
                                    <li>Open the <strong>sending wallet or exchange</strong> you transferred the coin from (such as Binance, Trust Wallet, Coinbase, MetaMask, or OKX), open your transfer/withdrawal history, and <strong>copy the Transaction Hash / TXID</strong>.</li>
                                    <li>Return here, <strong>paste that copied TX Hash / TXID</strong> into the <strong>Blockchain TX Hash / Reference</strong> field, enter your Transaction PIN, and click <strong>Submit Sell Order</strong>.</li>
                                </ol>
                                <div class="small text-muted">
                                    <strong>Important:</strong> Do <em>not</em> paste your wallet address in the TX Hash field. If you sell from your internal CryptoHub wallet balance, no TX Hash is required.
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="ch-guide-step h-100" id="chGuideBuyStep">
                                <div class="fw-bold small text-primary mb-1"><i class="bi bi-bag-plus me-1"></i> How to Buy Crypto</div>
                                <ul class="small mb-0 ps-3">
                                    <li>Ensure your Naira (NGN) wallet is funded.</li>
                                    <li>Pick your coin/network and choose <strong>External Wallet Address</strong> (paste your exact receiving address) or <strong>My CryptoHub Wallet</strong>.</li>
                                    <li>Enter amount &amp; Transaction PIN, then submit. Admin verifies and delivers your crypto.</li>
                                </ul>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="ch-guide-step h-100" id="chGuideSwapStep">
                                <div class="fw-bold small text-info mb-1"><i class="bi bi-arrow-left-right me-1"></i> Swap &amp; Naira Withdrawals</div>
                                <ul class="small mb-0 ps-3">
                                    <li><strong>Instant Swap</strong> converts between your CryptoHub wallet and Naira (NGN) immediately.</li>
                                    <li>Once credited in Naira, withdraw anytime via <strong>Send Fund</strong> (Local Bank) or <strong>Intl Transfer</strong>.</li>
                                    <li>Cancelled orders are securely refunded to your Naira or CryptoHub wallet.</li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- TAB 1: BUY CRYPTO (A2P) -->
                <div class="ch-panel" id="chPanelBuy" <?php echo $activeTab !== 'buy' ? 'hidden' : ''; ?>>
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <div>
                            <h6 class="fw-bold mb-0">Buy Crypto from Admin (A2P)</h6>
                            <small class="text-muted">Pay from your Naira balance; admin fulfills to your wallet or internal balance.</small>
                        </div>
                        <span class="badge bg-primary bg-opacity-10 text-primary rounded-pill px-3 py-2">
                            <?php echo $a2pCfg['rate_mode'] === 'live' ? 'Live Rate' : 'Fixed Rate'; ?>
                        </span>
                    </div>

                    <form method="post" id="a2pBuyForm">
                        <?php echo $csrfFieldHtml; ?>
                        <input type="hidden" name="a2p_action" value="a2p_buy">
                        <input type="hidden" name="amount_unit" id="buyUnitInput" value="NGN">

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Cryptocurrency &amp; Network</label>
                                <select name="asset" id="buyAsset" class="form-select" required onchange="recalcBuy()">
                                    <?php foreach ($enabledQuotes as $code => $q): if (!$q['buy_enabled']) continue; ?>
                                    <option value="<?php echo htmlspecialchars($code, ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php echo htmlspecialchars($q['name'], ENT_QUOTES, 'UTF-8'); ?> — ₦<?php echo number_format((float)$q['buy_rate_ngn'], 2); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Delivery Destination</label>
                                <select name="delivery_mode" id="buyDelivery" class="form-select" onchange="toggleBuyAddress()">
                                    <option value="external">External Wallet Address</option>
                                    <option value="internal">My CryptoHub Wallet (Internal)</option>
                                </select>
                            </div>

                            <div class="col-12">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <label class="form-label small fw-bold mb-0" id="buyAmtLabel">Amount to Spend (NGN)</label>
                                    <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none fw-bold" onclick="toggleBuyUnit()">Switch to <span id="buyAltUnit">Crypto</span></button>
                                </div>
                                <div class="input-group">
                                    <span class="input-group-text fw-bold" id="buyUnitBadge">NGN</span>
                                    <input type="number" step="any" min="0" name="amount" id="buyAmount" class="form-control" placeholder="e.g. 20000" required oninput="recalcBuy()">
                                </div>
                                <div class="ch-quick-chips mt-2">
                                    <button type="button" class="ch-chip" onclick="setBuyQuick(5000)">₦5,000</button>
                                    <button type="button" class="ch-chip" onclick="setBuyQuick(20000)">₦20,000</button>
                                    <button type="button" class="ch-chip" onclick="setBuyQuick(50000)">₦50,000</button>
                                    <button type="button" class="ch-chip" onclick="setBuyQuick(100000)">₦100,000</button>
                                </div>
                            </div>

                            <div class="col-12" id="buyAddrWrap">
                                <label class="form-label small fw-bold">Receiving Wallet Address</label>
                                <input type="text" name="destination_address" id="buyDestAddr" class="form-control font-monospace" placeholder="Enter your wallet address">
                                <div class="form-text" id="buyAddrHint">Match the exact network above to avoid loss of funds.</div>
                            </div>

                            <div class="col-12">
                                <div class="ch-quote-box">
                                    <div class="d-flex justify-content-between small mb-1">
                                        <span class="text-muted">Buy Rate</span>
                                        <strong id="buyRatePreview">—</strong>
                                    </div>
                                    <div class="d-flex justify-content-between small mb-1">
                                        <span class="text-muted">Total Debited (NGN Wallet)</span>
                                        <strong id="buyNgnPreview">₦0.00</strong>
                                    </div>
                                    <div class="d-flex justify-content-between pt-2 border-top">
                                        <span class="small fw-bold">Estimated You Receive</span>
                                        <strong class="text-primary" id="buyCryptoPreview">0.00</strong>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Transaction PIN</label>
                                <input type="password" name="pin" class="form-control" maxlength="8" inputmode="numeric" placeholder="Enter PIN" required <?php echo $kycBlocked ? 'disabled' : ''; ?>>
                            </div>
                            <div class="col-md-6 d-flex align-items-end">
                                <button type="submit" class="btn btn-primary w-100 py-2 rounded-3 fw-bold" <?php echo ($kycBlocked || empty($enabledQuotes)) ? 'disabled' : ''; ?>>
                                    <i class="bi bi-check2-circle me-1"></i> Place Buy Order
                                </button>
                            </div>
                        </div>
                    </form>
                </div>

                <!-- TAB 2: SELL CRYPTO (P2A) -->
                <div class="ch-panel" id="chPanelSell" <?php echo $activeTab !== 'sell' ? 'hidden' : ''; ?>>
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <div>
                            <h6 class="fw-bold mb-0">Sell Crypto to Admin (P2A)</h6>
                            <small class="text-muted">Send crypto to the admin wallet (or sell from your CryptoHub wallet) to receive Naira.</small>
                        </div>
                        <span class="badge bg-success bg-opacity-10 text-success rounded-pill px-3 py-2">
                            <?php echo $a2pCfg['rate_mode'] === 'live' ? 'Live Rate' : 'Fixed Rate'; ?>
                        </span>
                    </div>

                    <form method="post" id="p2aSellForm">
                        <?php echo $csrfFieldHtml; ?>
                        <input type="hidden" name="a2p_action" value="p2a_sell">

                        <div class="row g-3">
                            <div class="col-md-6">
                                <div class="ch-source-block h-100">
                                    <label class="form-label small mb-1">Cryptocurrency &amp; Network</label>
                                    <select name="asset" id="sellAsset" class="form-select" required onchange="recalcSell()">
                                        <?php foreach ($enabledQuotes as $code => $q): if (!$q['sell_enabled']) continue; ?>
                                        <option value="<?php echo htmlspecialchars($code, ENT_QUOTES, 'UTF-8'); ?>">
                                            <?php echo htmlspecialchars($q['name'], ENT_QUOTES, 'UTF-8'); ?> — ₦<?php echo number_format((float)$q['sell_rate_ngn'], 2); ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="ch-source-block h-100">
                                    <label class="form-label small mb-1">Source of Funds</label>
                                    <select name="sell_source" id="sellSource" class="form-select" onchange="toggleSellSource()">
                                        <option value="external">External Wallet (Send to Admin Address)</option>
                                        <option value="internal">My CryptoHub Wallet Balance</option>
                                    </select>
                                </div>
                            </div>

                            <div class="col-12" id="sellBlockPayneBox" style="display:none;">
                                <div class="ch-addr-box">
                                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1">
                                        <span class="ch-addr-box__title d-inline-flex align-items-center flex-wrap gap-2">
                                            <i class="bi bi-lightning-charge-fill text-primary"></i>
                                            <span>Automated BlockPayne Inline Checkout</span>
                                            <span class="badge bg-primary rounded-pill px-2 py-1" id="sellBpNetBadge">—</span>
                                        </span>
                                        <span class="badge bg-success bg-opacity-10 text-success rounded-pill px-2 py-1" id="sellBpRailBadge"><?php echo htmlspecialchars(strtoupper((string)$bpCfg['rail']), ENT_QUOTES, 'UTF-8'); ?> RAIL</span>
                                    </div>
                                    <div class="small" style="color: var(--ink);">
                                        No manual address copying or TX hash needed. Submit below to open <strong>BlockPayne Inline Checkout</strong>—your Naira wallet is credited automatically once confirmed on-chain.
                                    </div>
                                </div>
                            </div>

                            <div class="col-12" id="sellExternalWrap">
                                <div class="ch-addr-box" id="sellAddrBox">
                                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                                        <span class="ch-addr-box__title d-inline-flex align-items-center flex-wrap gap-2">
                                            <i class="bi bi-wallet2 text-primary"></i>
                                            <span>Admin Receiving Address</span>
                                            <span class="badge bg-primary rounded-pill px-2 py-1" id="sellNetBadge">—</span>
                                        </span>
                                        <button type="button" id="sellCopyBtn" class="btn btn-sm btn-primary rounded-pill px-3 fw-bold" onclick="copySellAdminAddr()">
                                            <i class="bi bi-clipboard-check me-1"></i> Copy Address
                                        </button>
                                    </div>
                                    <div class="input-group mb-2">
                                        <input type="text" id="sellAdminAddr" class="form-control font-monospace ch-addr-box__input" readonly value="">
                                    </div>
                                    <div class="small fw-bold d-flex align-items-center gap-1" style="color: var(--ink);" id="sellAdminNote"></div>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Crypto Amount to Sell</label>
                                <input type="number" step="any" min="0" name="amount" id="sellAmount" class="form-control" placeholder="e.g. 50" required oninput="recalcSell()">
                                <div class="form-text" id="sellWalletAvail"></div>
                            </div>
                            <div class="col-md-6" id="sellTxWrap">
                                <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                                    <label class="form-label small fw-bold mb-0">Blockchain TX Hash / Reference</label>
                                    <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none fw-bold" style="font-size:.74rem;" onclick="openTransactionGuide('sell')">
                                        <i class="bi bi-question-circle me-1"></i>How to get TX Hash?
                                    </button>
                                </div>
                                <input type="text" name="tx_hash" id="sellTxHash" class="form-control font-monospace" placeholder="Copy TX Hash / TXID from your sending wallet &amp; paste here">
                                <div class="ch-tx-helper" id="sellTxGuideHint">
                                    <i class="bi bi-info-circle-fill text-primary me-1"></i>
                                    <strong>Copy from where you sent the coin:</strong> After sending to the Admin Address above, open your transfer details in your sending wallet/exchange (e.g. Binance, Trust Wallet, MetaMask, Coinbase), copy the <strong>TX Hash / TXID</strong>, and paste it here.
                                </div>
                            </div>

                            <div class="col-12">
                                <label class="form-label small fw-bold">Note for Admin (Optional)</label>
                                <input type="text" name="sender_note" class="form-control" maxlength="180" placeholder="Optional sender wallet or memo">
                            </div>

                            <div class="col-12">
                                <div class="ch-quote-box">
                                    <div class="d-flex justify-content-between small mb-1">
                                        <span class="text-muted">Sell Rate</span>
                                        <strong id="sellRatePreview">—</strong>
                                    </div>
                                    <div class="d-flex justify-content-between pt-2 border-top">
                                        <span class="small fw-bold">Payout to Your Naira (NGN) Wallet</span>
                                        <strong class="text-success" id="sellNgnPreview">₦0.00</strong>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Transaction PIN</label>
                                <input type="password" name="pin" class="form-control" maxlength="8" inputmode="numeric" placeholder="Enter PIN" required <?php echo $kycBlocked ? 'disabled' : ''; ?>>
                            </div>
                            <div class="col-md-6 d-flex align-items-end">
                                <button type="submit" id="sellSubmitBtn" class="btn btn-success w-100 py-2 rounded-3 fw-bold" <?php echo ($kycBlocked || empty($enabledQuotes)) ? 'disabled' : ''; ?>>
                                    <i class="bi bi-send-check me-1"></i> <span id="sellSubmitBtnLabel">Submit Sell Order</span>
                                </button>
                            </div>
                        </div>
                    </form>

                    <!-- Active BlockPayne Checkout Status & Embedded Inline Host -->
                    <div id="bpActiveCheckoutBanner" class="alert alert-info border-0 rounded-4 mt-3" style="display:none;">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <div>
                                <div class="fw-bold small" id="bpStatusTitle"><i class="bi bi-hourglass-split me-1"></i> BlockPayne Checkout Active</div>
                                <div class="small" id="bpStatusDetail">Awaiting payment confirmation...</div>
                            </div>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="button" class="btn btn-sm btn-primary rounded-pill px-3 fw-bold" id="bpReopenBtn" onclick="reopenActiveBpCheckout()">Open Checkout</button>
                                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3 fw-bold" id="bpCheckNowBtn" onclick="verifyActiveBpCheckout()">Verify Payment</button>
                                <a href="#" target="_blank" class="btn btn-sm btn-outline-secondary rounded-pill px-3" id="bpInvoiceLink">Invoice Page</a>
                            </div>
                        </div>
                    </div>
                    <div id="bpInlineCheckoutHost" class="mt-3" style="display:none;"></div>
                </div>

                <!-- TAB 3: SWAP (INSTANT BOOK-ENTRY) -->
                <div class="ch-panel" id="chPanelSwap" <?php echo $activeTab !== 'swap' ? 'hidden' : ''; ?>>
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <div>
                            <h6 class="fw-bold mb-0">Instant Wallet Swap</h6>
                            <small class="text-muted">Convert between your CryptoHub wallets and your Naira (NGN) wallet instantaneously.</small>
                        </div>
                        <span class="badge bg-info bg-opacity-10 text-info rounded-pill px-3 py-2">
                            Swap Fee: <?php echo number_format((float)$a2pCfg['swap_fee_pct'], 2); ?>%
                        </span>
                    </div>

                    <form method="post" id="a2pSwapForm">
                        <?php echo $csrfFieldHtml; ?>
                        <input type="hidden" name="a2p_action" value="a2p_swap">

                        <div class="row g-3 align-items-end">
                            <div class="col-md-5">
                                <label class="form-label small fw-bold">From Wallet</label>
                                <select name="swap_from" id="swapFrom" class="form-select" onchange="recalcSwap()">
                                    <?php foreach ($enabledQuotes as $code => $q): if (!$q['swap_enabled']) continue; $wBal = (float)($userWallets[$code]['balance'] ?? 0); ?>
                                    <option value="<?php echo htmlspecialchars($code, ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php echo htmlspecialchars($q['name'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo rtrim(rtrim(sprintf('%.8f', $wBal), '0'), '.') ?: '0'; ?>)
                                    </option>
                                    <?php endforeach; ?>
                                    <option value="NGN">Naira Wallet (₦<?php echo number_format($ngnBalance, 2); ?>)</option>
                                </select>
                            </div>
                            <div class="col-md-2 text-center">
                                <button type="button" class="btn btn-outline-secondary rounded-circle" title="Flip Swap Direction" onclick="flipSwapPair()">
                                    <i class="bi bi-arrow-left-right"></i>
                                </button>
                            </div>
                            <div class="col-md-5">
                                <label class="form-label small fw-bold">To Wallet</label>
                                <select name="swap_to" id="swapTo" class="form-select" onchange="recalcSwap()">
                                    <option value="NGN" selected>Naira Wallet (NGN — Withdraw via Send Fund / Intl Transfer)</option>
                                    <?php foreach ($enabledQuotes as $code => $q): if (!$q['swap_enabled']) continue; ?>
                                    <option value="<?php echo htmlspecialchars($code, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($q['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-12">
                                <label class="form-label small fw-bold">Amount to Swap</label>
                                <input type="number" step="any" min="0" name="amount" id="a2pSwapAmount" class="form-control" placeholder="0.00" required oninput="recalcSwap()">
                            </div>

                            <div class="col-12">
                                <div class="ch-quote-box">
                                    <div class="d-flex justify-content-between small mb-1">
                                        <span class="text-muted">Gross NGN Equivalent</span>
                                        <strong id="swapGrossPreview">₦0.00</strong>
                                    </div>
                                    <div class="d-flex justify-content-between small mb-1">
                                        <span class="text-muted">Swap Fee (<?php echo number_format((float)$a2pCfg['swap_fee_pct'], 2); ?>%)</span>
                                        <strong class="text-danger" id="swapFeePreview">₦0.00</strong>
                                    </div>
                                    <div class="d-flex justify-content-between pt-2 border-top">
                                        <span class="small fw-bold">Estimated You Receive</span>
                                        <strong class="text-success" id="swapOutPreview">0.00</strong>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Transaction PIN</label>
                                <input type="password" name="pin" class="form-control" maxlength="8" inputmode="numeric" placeholder="Enter PIN" required <?php echo $kycBlocked ? 'disabled' : ''; ?>>
                            </div>
                            <div class="col-md-6">
                                <button type="submit" class="btn btn-primary w-100 py-2 rounded-3 fw-bold" <?php echo ($kycBlocked || empty($enabledQuotes)) ? 'disabled' : ''; ?>>
                                    <i class="bi bi-lightning-charge me-1"></i> Convert Now
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Orders & Activity History -->
            <div class="card crypto-card shadow-sm border-0 rounded-4 mb-4">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <h6 class="fw-bold mb-0">CryptoHub Orders &amp; Activity</h6>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3" onclick="openSelfHelpModal()">Check Invoice</button>
                        <a href="CryptoInvoices.php" class="btn btn-sm btn-outline-primary rounded-pill px-3">All Invoices</a>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover small mb-0">
                            <thead class="bg-light">
                                <tr>
                                    <th class="ps-4 border-0">Order / Date</th>
                                    <th class="border-0">Type</th>
                                    <th class="border-0">Asset &amp; NGN</th>
                                    <th class="pe-4 border-0">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $res_orders = mysqli_query($connection_server, "SELECT * FROM `sas_crypto_transactions` WHERE `vendor_id`='$vid' AND `username`='" . mysqli_real_escape_string($connection_server, $username) . "' ORDER BY `id` DESC LIMIT 12");
                                if ($res_orders && mysqli_num_rows($res_orders) > 0):
                                    while ($row = mysqli_fetch_assoc($res_orders)):
                                        $meta = json_decode((string)$row['metadata'], true);
                                        if (!is_array($meta)) $meta = [];
                                        $s = (string)$row['status'];
                                        $c = ($s === '1') ? 'success' : (($s === '2') ? 'warning' : 'danger');
                                        $txt = ($s === '1')
                                            ? 'Completed'
                                            : (($s === '2')
                                                ? 'Pending Review'
                                                : (!empty($meta['crypto_refunded'])
                                                    ? 'Cancelled · Crypto Refunded'
                                                    : (!empty($meta['refunded']) ? 'Cancelled · NGN Refunded' : 'Cancelled')));
                                        $ngnVal = (float)($meta['ngn_amount'] ?? $meta['net_ngn'] ?? 0);
                                        $typeLabel = strtoupper(str_replace('_', ' ', (string)$row['type']));
                                ?>
                                <tr>
                                    <td class="ps-4">
                                        <div class="fw-bold font-monospace" style="font-size:.76rem;"><?php echo htmlspecialchars((string)$row['reference'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        <div class="text-muted" style="font-size:.7rem;"><?php echo date('M d, H:i', strtotime($row['created_at'])); ?></div>
                                    </td>
                                    <td>
                                        <span class="fw-bold"><?php echo htmlspecialchars($typeLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                                        <?php if (!empty($row['blockchain_txid'])): ?>
                                        <div class="text-muted text-truncate" style="max-width:130px; font-size:.68rem;">TX: <?php echo htmlspecialchars((string)$row['blockchain_txid'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="fw-bold"><?php echo rtrim(rtrim(sprintf('%.8f', (float)$row['amount']), '0'), '.'); ?> <?php echo htmlspecialchars((string)$row['currency_code'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        <?php if ($ngnVal > 0): ?><div class="text-muted" style="font-size:.72rem;">₦<?php echo number_format($ngnVal, 2); ?></div><?php endif; ?>
                                    </td>
                                    <td class="pe-4">
                                        <?php $isBpRow = (($meta['gateway'] ?? '') === 'blockpayne'); ?>
                                        <span class="badge bg-<?php echo $c; ?> bg-opacity-10 text-<?php echo $c; ?> rounded-pill"><?php echo $txt; ?></span>
                                        <?php if ($isBpRow && $s === '2' && !empty($meta['bp_invoice_id'])): ?>
                                            <div class="d-flex flex-wrap gap-1 mt-1">
                                                <button type="button" class="btn btn-xs btn-primary rounded-pill px-2 py-0" style="font-size:.68rem;" onclick="launchBlockPayneInline(<?php echo htmlspecialchars(json_encode([
                                                    'reference' => (string)$row['reference'],
                                                    'invoice_id' => (string)$meta['bp_invoice_id'],
                                                    'base_url' => (string)$bpCfg['base_url'],
                                                    'inline_script_url' => (string)$bpCfg['inline_script_url'],
                                                    'display_mode' => 'modal',
                                                    'checkout_url' => (string)($row['invoice_url'] ?? ''),
                                                    'rail' => (string)($meta['bp_rail'] ?? 'direct'),
                                                ], JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8'); ?>)">Pay Now</button>
                                                <button type="button" class="btn btn-xs btn-outline-primary rounded-pill px-2 py-0" style="font-size:.68rem;" onclick="bpVerifyInvoice('<?php echo htmlspecialchars((string)$row['reference'], ENT_QUOTES, 'UTF-8'); ?>', this)">Verify</button>
                                                <a href="ViewCryptoInvoice.php?ref=<?php echo urlencode((string)$row['reference']); ?>" class="btn btn-xs btn-outline-secondary rounded-pill px-2 py-0" style="font-size:.68rem;">Details</a>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($meta['reject_reason'])): ?>
                                        <div class="text-danger mt-1" style="font-size:.68rem;"><?php echo htmlspecialchars((string)$meta['reject_reason'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endwhile; else: ?>
                                <tr><td colspan="4" class="text-center py-4 text-muted">No CryptoHub orders yet. Start with Buy, Sell, or Swap above.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Legacy Invoice & Activity Compatibility Feed (for existing history window) -->
            <?php
            $res_other = mysqli_query($connection_server, "SELECT * FROM `sas_crypto_transactions` WHERE `vendor_id`='$vid' AND `username`='" . mysqli_real_escape_string($connection_server, $username) . "' ORDER BY `id` DESC LIMIT 3, 7");
            if ($res_other && mysqli_num_rows($res_other) > 0):
            ?>
            <div class="card crypto-card shadow-sm border-0 rounded-4">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold mb-0">Older Activity &amp; Legacy Invoices</h6>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover small mb-0">
                            <tbody>
                                <?php while ($row = mysqli_fetch_assoc($res_other)):
                                    $s = (string)$row['status'];
                                    $c = ($s === '1') ? 'success' : (($s === '2') ? 'warning' : 'danger');
                                    $txt = ($s === '1') ? 'Paid' : (($s === '2') ? 'Pending' : 'Failed');
                                ?>
                                <tr>
                                    <td class="ps-4">
                                        <span class="text-uppercase small fw-bold"><?php echo htmlspecialchars(str_replace('_', ' ', (string)$row['type']), ENT_QUOTES, 'UTF-8'); ?></span>
                                        <div class="text-muted" style="font-size:0.7rem;"><?php echo date('M d, H:i', strtotime($row['created_at'])); ?></div>
                                    </td>
                                    <td><?php echo htmlspecialchars((string)$row['currency_code'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td class="fw-bold"><?php echo (float)$row['amount']; ?></td>
                                    <td class="pe-4">
                                        <a href="ViewCryptoInvoice.php?ref=<?php echo urlencode((string)$row['reference']); ?>" class="badge bg-<?php echo $c; ?> bg-opacity-10 text-<?php echo $c; ?> rounded-pill text-decoration-none"><?php echo $txt; ?></a>
                                    </td>
                                </tr>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Right Column: Withdrawal Routes & Live Rate Board -->
        <div class="col-lg-4">
            <div class="ch-side-card mb-4">
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="badge bg-primary bg-opacity-10 text-primary p-2 rounded-3"><i class="bi bi-cash-stack fs-5"></i></span>
                    <div>
                        <h6 class="fw-bold mb-0">Withdraw Swapped Funds</h6>
                        <small class="text-muted">Settles to your Naira (NGN) Wallet</small>
                    </div>
                </div>
                <p class="small text-muted mb-3">
                    Once you <strong>Sell</strong> or <strong>Swap</strong> crypto to Naira, your money is available in your NGN Wallet (<strong>₦<?php echo number_format($ngnBalance, 2); ?></strong>) and can be withdrawn anywhere:
                </p>
                <div class="d-grid gap-2">
                    <a href="SendFund.php" class="ch-route-btn">
                        <div>
                            <div class="fw-bold small"><i class="bi bi-bank text-primary me-1"></i> Local Bank Withdrawal</div>
                            <div class="text-muted" style="font-size:.73rem;">Transfer NGN to any Nigerian bank via Send Fund</div>
                        </div>
                        <i class="bi bi-chevron-right text-muted"></i>
                    </a>
                    <a href="IntlTransfer.php" class="ch-route-btn">
                        <div>
                            <div class="fw-bold small"><i class="bi bi-globe2 text-success me-1"></i> International Transfer</div>
                            <div class="text-muted" style="font-size:.73rem;">Spend NGN for USD, GBP, EUR &amp; CNY transfers</div>
                        </div>
                        <i class="bi bi-chevron-right text-muted"></i>
                    </a>
                </div>
            </div>

            <div class="ch-side-card mb-4">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-bold mb-0">Desk Rates (NGN)</h6>
                    <span class="badge bg-light text-dark rounded-pill" style="font-size:.68rem;"><?php echo htmlspecialchars($rateSourceBadge, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
                <div class="d-flex flex-column gap-2">
                    <?php foreach ($enabledQuotes as $code => $q): ?>
                    <div class="d-flex justify-content-between align-items-center py-2 border-bottom small">
                        <div>
                            <div class="fw-bold"><?php echo htmlspecialchars($q['symbol'], ENT_QUOTES, 'UTF-8'); ?> <span class="text-muted fw-normal" style="font-size:.72rem;">(<?php echo htmlspecialchars($q['network'], ENT_QUOTES, 'UTF-8'); ?>)</span></div>
                            <div class="text-muted" style="font-size:.7rem;">$<?php echo number_format((float)$q['usd_price'], $q['usd_price'] >= 10 ? 2 : 4); ?></div>
                        </div>
                        <div class="text-end" style="font-size:.74rem;">
                            <div>Buy: <strong class="text-primary">₦<?php echo number_format((float)$q['buy_rate_ngn'], 2); ?></strong></div>
                            <div>Sell: <strong class="text-success">₦<?php echo number_format((float)$q['sell_rate_ngn'], 2); ?></strong></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div class="text-muted mt-2" style="font-size:.7rem;">
                    Limits: ₦<?php echo number_format((float)$a2pCfg['min_trade_ngn'], 0); ?> – ₦<?php echo number_format((float)$a2pCfg['max_trade_ngn'], 0); ?> · Updated: <?php echo htmlspecialchars((string)$a2pRates['updated_at'], ENT_QUOTES, 'UTF-8'); ?>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- BlockPayne Crypto Wallet Deposit Modal -->
<div class="modal fade" id="bpDepositModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4">
            <div class="modal-header border-0 pb-0">
                <div>
                    <h5 class="fw-bold mb-0"><i class="bi bi-plus-circle text-primary me-1"></i> Deposit to CryptoHub Wallet</h5>
                    <small class="text-muted">Powered by BlockPayne Inline Checkout (<?php echo htmlspecialchars(strtoupper((string)$bpCfg['rail']), ENT_QUOTES, 'UTF-8'); ?>)</small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <form method="post" id="bpDepositForm">
                    <?php echo $csrfFieldHtml; ?>
                    <input type="hidden" name="bp_action" value="bp_deposit">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Cryptocurrency</label>
                        <select name="asset" id="bpDepositAsset" class="form-select" required>
                            <?php foreach ($enabledQuotes as $code => $q):
                                if (!in_array($code, $bpCfg['supported_assets'], true)) continue;
                            ?>
                            <option value="<?php echo htmlspecialchars($code, ENT_QUOTES, 'UTF-8'); ?>">
                                <?php echo htmlspecialchars($q['name'], ENT_QUOTES, 'UTF-8'); ?> ($<?php echo number_format((float)$q['usd_price'], $q['usd_price'] >= 10 ? 2 : 4); ?>)
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Crypto Amount to Deposit</label>
                        <input type="number" step="any" min="0" name="amount" id="bpDepositAmount" class="form-control" placeholder="e.g. 25" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Transaction PIN</label>
                        <input type="password" name="pin" id="bpDepositPin" class="form-control" maxlength="8" inputmode="numeric" placeholder="Enter PIN" required <?php echo $kycBlocked ? 'disabled' : ''; ?>>
                    </div>
                    <button type="submit" id="bpDepositSubmitBtn" class="btn btn-primary w-100 py-2 rounded-3 fw-bold" <?php echo $kycBlocked ? 'disabled' : ''; ?>>
                        <i class="bi bi-lightning-charge me-1"></i> Open BlockPayne Checkout
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Legacy Self-Help & Compatibility Modals (retained for legacy invoice sync / regression guards) -->
<div class="modal fade" id="selfHelpModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4">
            <div class="modal-header border-0 pb-0">
                <h5 class="fw-bold">Check Legacy Invoice</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <p class="text-muted small">Have a legacy invoice reference? Enter it below to open its details or check status.</p>
                <input type="text" id="syncRef" class="form-control mb-3" placeholder="Invoice Reference">
                <button class="btn btn-warning w-100 py-2 rounded-3 fw-bold" onclick="triggerManualSync(this)">Open Invoice</button>
            </div>
        </div>
    </div>
</div>

<div class="d-none" aria-hidden="true">
    <div id="depositModal"></div>
    <div id="swapModal"><form id="swapForm"></form></div>
    <div id="withdrawModal">
        <form id="withdrawForm">
            <input type="hidden" name="currency" id="withdrawCid">
            <button type="button" class="btn btn-outline-primary" disabled title="Crypto services are not provisioned; no code will be sent">Unavailable</button>
        </form>
    </div>
</div>

<script>
const CH_QUOTES = <?php
$publicQuotes = [];
foreach ($enabledQuotes as $qCode => $qRow) {
    unset($qRow['buy_markup_pct'], $qRow['sell_markdown_pct']);
    $publicQuotes[$qCode] = $qRow;
}
echo json_encode($publicQuotes, JSON_UNESCAPED_SLASHES);
?>;
const CH_WALLETS = <?php echo json_encode(array_map(function($w) { return (float)($w['balance'] ?? 0); }, $userWallets), JSON_UNESCAPED_SLASHES); ?>;
const CH_SWAP_FEE_PCT = <?php echo json_encode((float)$a2pCfg['swap_fee_pct']); ?>;
const CH_NGN_BAL = <?php echo json_encode((float)$ngnBalance); ?>;
const CH_CSRF_TOKEN = <?php echo json_encode((string)($_SESSION['_csrf_token'] ?? '')); ?>;
const CH_BLOCKPAYNE = <?php echo json_encode([
    'enabled' => !empty($bpCfg['enabled']),
    'rail' => (string)$bpCfg['rail'],
    'display_mode' => (string)$bpCfg['display_mode'],
    'base_url' => (string)$bpCfg['base_url'],
    'inline_script_url' => (string)$bpCfg['inline_script_url'],
    'supported_assets' => array_values((array)$bpCfg['supported_assets']),
], JSON_UNESCAPED_SLASHES); ?>;
let activeBpSession = null;
let activeBpTimer = null;

function isBpSellAutomated(assetCode) {
    const src = document.getElementById('sellSource')?.value || 'external';
    return Boolean(CH_BLOCKPAYNE.enabled && src === 'external' && CH_BLOCKPAYNE.supported_assets.includes(assetCode));
}

function switchDeskTab(tab) {
    ['buy', 'sell', 'swap'].forEach(t => {
        const btn = document.querySelector(`[data-ch-tab="${t}"]`);
        const panel = document.getElementById('chPanel' + t.charAt(0).toUpperCase() + t.slice(1));
        if (btn) btn.classList.toggle('is-active', t === tab);
        if (panel) panel.hidden = (t !== tab);
    });
}

function toggleTransactionGuide(forceOpen) {
    const panel = document.getElementById('chGuidePanel');
    const btn = document.getElementById('chGuideToggleBtn');
    const lbl = document.getElementById('chGuideToggleLabel');
    if (!panel || !btn) return;
    const isOpen = (typeof forceOpen === 'boolean') ? forceOpen : panel.hidden;
    panel.hidden = !isOpen;
    btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    if (lbl) lbl.textContent = isOpen ? 'Hide Transaction Guide' : 'Read Transaction Guide';
}

function openTransactionGuide(section) {
    toggleTransactionGuide(true);
    const map = { sell: 'chGuideSellStep', buy: 'chGuideBuyStep', swap: 'chGuideSwapStep' };
    document.querySelectorAll('.ch-guide-step').forEach(el => el.classList.remove('is-highlighted'));
    const target = document.getElementById(map[section] || 'chGuidePanel');
    if (target) {
        if (target.classList.contains('ch-guide-step')) target.classList.add('is-highlighted');
        target.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }
}

function selectCryptoAsset(code) {
    if (CH_QUOTES[code]) {
        const buySel = document.getElementById('buyAsset');
        const sellSel = document.getElementById('sellAsset');
        const swapFrom = document.getElementById('swapFrom');
        if (buySel && buySel.querySelector(`option[value="${code}"]`)) buySel.value = code;
        if (sellSel && sellSel.querySelector(`option[value="${code}"]`)) sellSel.value = code;
        if (swapFrom && swapFrom.querySelector(`option[value="${code}"]`)) swapFrom.value = code;
        recalcBuy();
        recalcSell();
        recalcSwap();
        document.querySelector('.ch-desk-card')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
}

function formatNgn(v) {
    return '₦' + Number(v || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function formatCrypto(v, sym) {
    if (!v || v <= 0) return '0.00 ' + (sym || '');
    return Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 8 }) + ' ' + (sym || '');
}

function toggleBuyUnit() {
    const unitEl = document.getElementById('buyUnitInput');
    const next = (unitEl.value === 'NGN') ? 'CRYPTO' : 'NGN';
    unitEl.value = next;
    const code = document.getElementById('buyAsset')?.value;
    const sym = CH_QUOTES[code]?.symbol || 'Crypto';
    document.getElementById('buyUnitBadge').textContent = (next === 'NGN') ? 'NGN' : sym;
    document.getElementById('buyAmtLabel').textContent = (next === 'NGN') ? 'Amount to Spend (NGN)' : `Crypto Quantity to Buy (${sym})`;
    document.getElementById('buyAltUnit').textContent = (next === 'NGN') ? sym : 'NGN';
    recalcBuy();
}

function setBuyQuick(ngn) {
    const unitEl = document.getElementById('buyUnitInput');
    if (unitEl.value !== 'NGN') toggleBuyUnit();
    document.getElementById('buyAmount').value = ngn;
    recalcBuy();
}

function toggleBuyAddress() {
    const mode = document.getElementById('buyDelivery')?.value || 'external';
    const wrap = document.getElementById('buyAddrWrap');
    const inp = document.getElementById('buyDestAddr');
    if (wrap) wrap.style.display = (mode === 'external') ? 'block' : 'none';
    if (inp) inp.required = (mode === 'external');
}

function recalcBuy() {
    const code = document.getElementById('buyAsset')?.value;
    const q = CH_QUOTES[code];
    if (!q) return;
    document.getElementById('buyAddrHint').textContent = q.address_hint || 'Match the exact network above.';
    if (document.getElementById('buyUnitInput').value === 'CRYPTO') {
        document.getElementById('buyUnitBadge').textContent = q.symbol;
    }
    const amt = parseFloat(document.getElementById('buyAmount')?.value || '0') || 0;
    const rate = parseFloat(q.buy_rate_ngn || '0') || 0;
    const unit = document.getElementById('buyUnitInput').value;
    let ngnTotal = 0, cryptoAmt = 0;
    if (amt > 0 && rate > 0) {
        if (unit === 'NGN') {
            ngnTotal = amt;
            cryptoAmt = amt / rate;
        } else {
            cryptoAmt = amt;
            ngnTotal = amt * rate;
        }
    }
    document.getElementById('buyRatePreview').textContent = formatNgn(rate) + ' / ' + q.symbol;
    document.getElementById('buyNgnPreview').textContent = formatNgn(ngnTotal);
    document.getElementById('buyCryptoPreview').textContent = formatCrypto(cryptoAmt, q.symbol);
}

function toggleSellSource() {
    const src = document.getElementById('sellSource')?.value || 'external';
    const code = document.getElementById('sellAsset')?.value || '';
    const useBp = isBpSellAutomated(code);
    const bpBox = document.getElementById('sellBlockPayneBox');
    const extWrap = document.getElementById('sellExternalWrap');
    const txWrap = document.getElementById('sellTxWrap');
    const txInp = document.getElementById('sellTxHash');
    const btnLbl = document.getElementById('sellSubmitBtnLabel');

    if (bpBox) bpBox.style.display = useBp ? 'block' : 'none';
    if (extWrap) extWrap.style.display = (!useBp && src === 'external') ? 'block' : 'none';
    if (txWrap) txWrap.style.display = (!useBp && src === 'external') ? 'block' : 'none';
    if (txInp) txInp.required = (!useBp && src === 'external');
    if (btnLbl) btnLbl.textContent = useBp ? 'Sell via BlockPayne Checkout' : 'Submit Sell Order';
    recalcSell();
}

function recalcSell() {
    const code = document.getElementById('sellAsset')?.value;
    const q = CH_QUOTES[code];
    if (!q) return;
    const useBp = isBpSellAutomated(code);
    const bpBox = document.getElementById('sellBlockPayneBox');
    const extWrap = document.getElementById('sellExternalWrap');
    const txWrap = document.getElementById('sellTxWrap');
    const txInp = document.getElementById('sellTxHash');
    const btnLbl = document.getElementById('sellSubmitBtnLabel');
    const src = document.getElementById('sellSource')?.value || 'external';
    if (bpBox) bpBox.style.display = useBp ? 'block' : 'none';
    if (extWrap) extWrap.style.display = (!useBp && src === 'external') ? 'block' : 'none';
    if (txWrap) txWrap.style.display = (!useBp && src === 'external') ? 'block' : 'none';
    if (txInp) txInp.required = (!useBp && src === 'external');
    if (btnLbl) btnLbl.textContent = useBp ? 'Sell via BlockPayne Checkout' : 'Submit Sell Order';

    const bpNetBadge = document.getElementById('sellBpNetBadge');
    if (bpNetBadge) bpNetBadge.textContent = q.network_label;
    const bpRailBadge = document.getElementById('sellBpRailBadge');
    if (bpRailBadge) {
        const npCoin = (code === 'BTC' || code === 'USDT_TRC20');
        if (npCoin && CH_BLOCKPAYNE.rail === 'nowpayments') {
            bpRailBadge.textContent = 'CUSTODIAL (NOWPAYMENTS)';
        } else if (npCoin) {
            bpRailBadge.textContent = 'AUTO → CUSTODIAL (NOWPAYMENTS)';
        } else {
            bpRailBadge.textContent = 'DIRECT NON-CUSTODIAL';
        }
    }

    const hasAddr = Boolean((q.deposit_address || '').trim());
    document.getElementById('sellNetBadge').textContent = q.network_label;
    document.getElementById('sellAdminAddr').value = hasAddr ? q.deposit_address : 'Not configured by admin yet';
    const addrBox = document.getElementById('sellAddrBox');
    if (addrBox) addrBox.classList.toggle('is-unconfigured', !hasAddr);
    const copyBtn = document.getElementById('sellCopyBtn');
    if (copyBtn) copyBtn.disabled = !hasAddr;
    document.getElementById('sellAdminNote').textContent = q.network_note || ('Send only ' + q.name + ' on ' + q.network_label + '.');
    const wBal = parseFloat(CH_WALLETS[code] || '0') || 0;
    document.getElementById('sellWalletAvail').textContent = (src === 'internal')
        ? ('Available CryptoHub balance: ' + formatCrypto(wBal, q.symbol))
        : (useBp ? ('Pay automatically via BlockPayne (' + q.network_label + ')') : ('Send ' + q.symbol + ' on ' + q.network_label));

    const amt = parseFloat(document.getElementById('sellAmount')?.value || '0') || 0;
    const rate = parseFloat(q.sell_rate_ngn || '0') || 0;
    const payout = amt * rate;
    document.getElementById('sellRatePreview').textContent = formatNgn(rate) + ' / ' + q.symbol;
    document.getElementById('sellNgnPreview').textContent = formatNgn(payout);
}

function copySellAdminAddr() {
    const addr = document.getElementById('sellAdminAddr')?.value || '';
    if (!addr || addr.startsWith('Not configured')) return;
    navigator.clipboard?.writeText(addr);
    if (window.Swal) {
        Swal.fire({ title: 'Copied', text: 'Admin deposit address copied.', icon: 'success', timer: 1600, showConfirmButton: false });
    }
}

function flipSwapPair() {
    const fromEl = document.getElementById('swapFrom');
    const toEl = document.getElementById('swapTo');
    const f = fromEl.value;
    const t = toEl.value;
    if (fromEl.querySelector(`option[value="${t}"]`) && toEl.querySelector(`option[value="${f}"]`)) {
        fromEl.value = t;
        toEl.value = f;
        recalcSwap();
    }
}

function recalcSwap() {
    const from = document.getElementById('swapFrom')?.value || '';
    const to = document.getElementById('swapTo')?.value || '';
    const amt = parseFloat(document.getElementById('a2pSwapAmount')?.value || '0') || 0;
    let grossNgn = 0;
    if (amt > 0) {
        if (from === 'NGN') grossNgn = amt;
        else if (CH_QUOTES[from]) grossNgn = amt * (parseFloat(CH_QUOTES[from].base_ngn || '0') || 0);
    }
    const feeNgn = grossNgn * (CH_SWAP_FEE_PCT / 100);
    const netNgn = Math.max(0, grossNgn - feeNgn);
    let outText = '0.00';
    if (from === to) {
        outText = 'Choose different wallets';
    } else if (to === 'NGN') {
        outText = formatNgn(netNgn);
    } else if (CH_QUOTES[to] && CH_QUOTES[to].base_ngn > 0) {
        outText = formatCrypto(netNgn / CH_QUOTES[to].base_ngn, CH_QUOTES[to].symbol);
    }
    document.getElementById('swapGrossPreview').textContent = formatNgn(grossNgn);
    document.getElementById('swapFeePreview').textContent = formatNgn(feeNgn);
    document.getElementById('swapOutPreview').textContent = outText;
}

function openSelfHelpModal(ref = '') {
    document.getElementById('syncRef').value = ref;
    new bootstrap.Modal(document.getElementById('selfHelpModal')).show();
}

function triggerManualSync() {
    const ref = (document.getElementById('syncRef')?.value || '').trim();
    if (!ref) return;
    window.location.href = 'ViewCryptoInvoice.php?ref=' + encodeURIComponent(ref);
}

function openBpDepositModal() {
    const el = document.getElementById('bpDepositModal');
    if (el) new bootstrap.Modal(el).show();
}

function loadBlockPayneScript(scriptUrl) {
    return new Promise((resolve, reject) => {
        if (window.BlockPayne && typeof window.BlockPayne.setup === 'function') {
            return resolve(window.BlockPayne);
        }
        const url = scriptUrl || CH_BLOCKPAYNE.inline_script_url || (CH_BLOCKPAYNE.base_url.replace(/\/+$/, '') + '/assets/inline.js');
        const existing = document.querySelector('script[data-bp-inline="1"]');
        if (existing) {
            existing.addEventListener('load', () => resolve(window.BlockPayne));
            existing.addEventListener('error', reject);
            return;
        }
        const s = document.createElement('script');
        s.src = url;
        s.async = true;
        s.dataset.bpInline = '1';
        s.onload = () => resolve(window.BlockPayne);
        s.onerror = () => reject(new Error('Unable to load BlockPayne Inline SDK.'));
        document.head.appendChild(s);
    });
}

function updateBpStatusBanner(title, detail, tone = 'info') {
    const banner = document.getElementById('bpActiveCheckoutBanner');
    const titleEl = document.getElementById('bpStatusTitle');
    const detailEl = document.getElementById('bpStatusDetail');
    const invLink = document.getElementById('bpInvoiceLink');
    if (!banner) return;
    banner.className = 'alert alert-' + tone + ' border-0 rounded-4 mt-3';
    banner.style.display = 'block';
    if (titleEl) titleEl.textContent = title;
    if (detailEl) detailEl.textContent = detail;
    if (invLink && activeBpSession?.reference) {
        invLink.href = 'ViewCryptoInvoice.php?ref=' + encodeURIComponent(activeBpSession.reference);
    }
}

function stopBpPolling() {
    if (activeBpTimer) {
        clearInterval(activeBpTimer);
        activeBpTimer = null;
    }
}

async function bpVerifyInvoice(reference, btnEl = null) {
    if (!reference) return { ok: false };
    const origHtml = btnEl ? btnEl.innerHTML : '';
    if (btnEl) {
        btnEl.disabled = true;
        btnEl.innerHTML = 'Checking...';
    }
    try {
        const fd = new FormData();
        fd.append('bp_action', 'verify_invoice');
        fd.append('reference', reference);
        if (CH_CSRF_TOKEN) fd.append('_csrf_token', CH_CSRF_TOKEN);
        const res = await fetch('CryptoHub.php', { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await res.json();
        if (data.settled || data.status === 'confirmed') {
            stopBpPolling();
            updateBpStatusBanner('Payment Confirmed & Credited', data.message || 'Your CryptoHub balance has been credited.', 'success');
            if (window.Swal) {
                await Swal.fire({
                    title: 'Payment Confirmed',
                    text: data.message || 'Your wallet has been credited.',
                    icon: 'success',
                });
                window.location.reload();
            } else {
                window.location.reload();
            }
        } else if (data.manual_review) {
            updateBpStatusBanner('Under Verification', data.message || 'Payment received and queued for review.', 'warning');
        } else if (data.status === 'detected') {
            updateBpStatusBanner('Deposit Detected on Chain', data.message || 'Waiting for blockchain confirmations...', 'warning');
        } else if (data.ok === false && btnEl) {
            updateBpStatusBanner('Verification Check', data.message || 'Could not verify status right now.', 'danger');
        }
        return data;
    } catch (err) {
        if (btnEl) updateBpStatusBanner('Network Error', 'Unable to verify payment status right now.', 'danger');
        return { ok: false };
    } finally {
        if (btnEl) {
            btnEl.disabled = false;
            btnEl.innerHTML = origHtml;
        }
    }
}

function verifyActiveBpCheckout() {
    if (activeBpSession?.reference) {
        bpVerifyInvoice(activeBpSession.reference, document.getElementById('bpCheckNowBtn'));
    }
}

function reopenActiveBpCheckout() {
    if (activeBpSession) launchBlockPayneInline(activeBpSession);
}

async function launchBlockPayneInline(session) {
    if (!session || !session.invoice_id) return;
    activeBpSession = session;
    const mode = (session.display_mode === 'inline' && document.getElementById('bpInlineCheckoutHost')) ? 'inline' : 'modal';
    const hostEl = document.getElementById('bpInlineCheckoutHost');
    if (mode === 'inline' && hostEl) {
        hostEl.innerHTML = '';
        hostEl.style.display = 'block';
    }
    updateBpStatusBanner(
        'BlockPayne Checkout Ready (' + String(session.reference || session.invoice_id) + ')',
        'Send the exact crypto amount shown in the checkout window. Settlement happens automatically upon blockchain confirmation.',
        'info'
    );

    stopBpPolling();
    activeBpTimer = setInterval(() => {
        if (activeBpSession?.reference) bpVerifyInvoice(activeBpSession.reference);
    }, 8000);

    try {
        const bp = await loadBlockPayneScript(session.inline_script_url);
        if (!bp || typeof bp.setup !== 'function') throw new Error('BlockPayne SDK unavailable.');
        const cfg = {
            baseUrl: session.base_url || CH_BLOCKPAYNE.base_url,
            invoice_id: session.invoice_id,
            mode: mode,
            onDetected: function () {
                updateBpStatusBanner('Deposit Detected!', 'Transaction detected on the blockchain. Waiting for confirmations...', 'warning');
            },
            onSuccess: function () {
                updateBpStatusBanner('Confirming Settlement...', 'Verifying confirmation securely with CryptoHub server...', 'info');
                bpVerifyInvoice(session.reference);
            },
            onClose: function () {
                if (activeBpSession?.reference) bpVerifyInvoice(activeBpSession.reference);
            },
            onError: function (err) {
                updateBpStatusBanner('Checkout Notice', (err && err.message) ? err.message : 'Checkout encountered an issue. You can use the Invoice Page button.', 'warning');
            }
        };
        if (mode === 'inline') cfg.container = '#bpInlineCheckoutHost';
        bp.setup(cfg).open();
    } catch (e) {
        if (session.checkout_url) {
            window.open(session.checkout_url, '_blank', 'noopener');
        } else if (session.reference) {
            window.location.href = 'ViewCryptoInvoice.php?ref=' + encodeURIComponent(session.reference);
        }
    }
}

document.addEventListener('DOMContentLoaded', () => {
    toggleBuyAddress();
    recalcBuy();
    toggleSellSource();
    recalcSell();
    recalcSwap();

    const sellForm = document.getElementById('p2aSellForm');
    if (sellForm) {
        sellForm.addEventListener('submit', async (ev) => {
            const code = document.getElementById('sellAsset')?.value || '';
            if (!isBpSellAutomated(code)) return;
            ev.preventDefault();
            const btn = document.getElementById('sellSubmitBtn');
            if (btn) btn.disabled = true;
            try {
                const fd = new FormData(sellForm);
                fd.append('bp_ajax', '1');
                const res = await fetch('CryptoHub.php', { method: 'POST', body: fd, credentials: 'same-origin' });
                const data = await res.json();
                if (!data.ok) {
                    if (window.Swal) Swal.fire({ title: 'Unable to Start Checkout', text: data.message || 'Check your inputs and PIN.', icon: 'error' });
                    else alert(data.message || 'Unable to start checkout.');
                    return;
                }
                launchBlockPayneInline(data);
            } catch (err) {
                if (window.Swal) Swal.fire({ title: 'Error', text: 'Network error starting BlockPayne checkout.', icon: 'error' });
            } finally {
                if (btn) btn.disabled = false;
            }
        });
    }

    const depForm = document.getElementById('bpDepositForm');
    if (depForm) {
        depForm.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const btn = document.getElementById('bpDepositSubmitBtn');
            if (btn) btn.disabled = true;
            try {
                const fd = new FormData(depForm);
                fd.append('bp_ajax', '1');
                const res = await fetch('CryptoHub.php', { method: 'POST', body: fd, credentials: 'same-origin' });
                const data = await res.json();
                if (!data.ok) {
                    if (window.Swal) Swal.fire({ title: 'Unable to Start Deposit', text: data.message || 'Check amount and PIN.', icon: 'error' });
                    else alert(data.message || 'Unable to start deposit.');
                    return;
                }
                const modalEl = document.getElementById('bpDepositModal');
                const modalInst = modalEl ? bootstrap.Modal.getInstance(modalEl) : null;
                if (modalInst) modalInst.hide();
                switchDeskTab('sell');
                launchBlockPayneInline(Object.assign({}, data, { display_mode: 'modal' }));
            } catch (err) {
                if (window.Swal) Swal.fire({ title: 'Error', text: 'Network error starting BlockPayne deposit.', icon: 'error' });
            } finally {
                if (btn) btn.disabled = false;
            }
        });
    }
});
</script>

<?php bc_app_foot(); ?>
