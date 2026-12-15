<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-config.php");
include_once(__DIR__ . "/../func/bc-intl-airtime.php");

if (!isset($_SESSION["user_session"]) || !isset($get_logged_user_details)) {
    header("Location: Login.php");
    exit();
}
if (function_exists('isServiceEnabled') && !isServiceEnabled('intl_airtime')) {
    header("Location: Dashboard.php");
    exit();
}

$vid = (int)$get_logged_user_details['vendor_id'];
$uname = (string)$get_logged_user_details['username'];
$account_level = (int)($get_logged_user_details['account_level'] ?? 1);
$active_provider = bc_intl_airtime_active_provider($connection_server, $vid);
$provider_cfg = bc_intl_airtime_get_provider_config($connection_server, $vid, $active_provider);
$providers_meta = bc_intl_airtime_providers();
$active_meta = $providers_meta[$active_provider] ?? $providers_meta['vtpass'];
$ga_brand = bc_intl_airtime_service_branding($connection_server, $vid, $active_provider);
$sample_quote = bc_intl_airtime_calculate_quote($provider_cfg, 10000.0, null, $account_level);
$tier_label = $account_level >= 3 ? 'Business' : 'Personal';

// Handle Purchase Submission
if (isset($_POST['buy-global-airtime'])) {
    bc_validate_csrf();

    $country = strtoupper(trim(strip_tags((string)($_POST['country_code'] ?? ''))));
    $country_name = trim(strip_tags((string)($_POST['country_name'] ?? $country)));
    $operator_key = trim(strip_tags((string)($_POST['operator_key'] ?? '')));
    $operator_name = trim(strip_tags((string)($_POST['operator_name'] ?? $operator_key)));
    $variation_code = trim(strip_tags((string)($_POST['variation_code'] ?? '')));
    $custom_send_amount = (float)($_POST['send_amount'] ?? 0);
    $raw_phone = preg_replace('/[^0-9]/', '', (string)($_POST['recipient_phone'] ?? ''));

    $__pin_error = '';
    if (!requireTransactionPin($get_vendor_details ?? [], $get_logged_user_details, $_POST, $__pin_error)) {
        $_SESSION['product_purchase_response'] = $__pin_error;
        $_SESSION['product_purchase_status'] = 'failed';
        header("Location: GlobalAirtime.php");
        exit();
    }

    if ($get_logged_user_details['status'] != 1 || !empty($get_logged_user_details['is_blocked'])) {
        $_SESSION['product_purchase_response'] = 'Your account is currently suspended. Please contact support.';
        $_SESSION['product_purchase_status'] = 'failed';
        header("Location: GlobalAirtime.php");
        exit();
    }

    if ($country === '' || $operator_key === '' || strlen($raw_phone) < 7 || strlen($raw_phone) > 16) {
        $_SESSION['product_purchase_response'] = 'Please select a valid country, network operator, and international phone number.';
        $_SESSION['product_purchase_status'] = 'failed';
        header("Location: GlobalAirtime.php");
        exit();
    }

    $c_list_res = bc_intl_airtime_fetch_countries($connection_server, $vid);
    $expected_prefix = '';
    if (!empty($c_list_res['countries']) && is_array($c_list_res['countries'])) {
        foreach ($c_list_res['countries'] as $c_item) {
            if (strtoupper((string)($c_item['code'] ?? '')) === $country) {
                $expected_prefix = preg_replace('/[^0-9]/', '', (string)($c_item['prefix'] ?? ''));
                break;
            }
        }
    }
    if ($expected_prefix !== '' && (strpos($raw_phone, $expected_prefix) !== 0 || strlen($raw_phone) < max(7, strlen($expected_prefix) + 5))) {
        $_SESSION['product_purchase_response'] = "Please enter the full international phone number starting with {$expected_prefix} (e.g. {$expected_prefix}...) for {$country_name}.";
        $_SESSION['product_purchase_status'] = 'failed';
        header("Location: GlobalAirtime.php");
        exit();
    }

    // Re-verify package & server-side NGN quote from provider catalog (never trust client price)
    $prod_res = bc_intl_airtime_fetch_products($connection_server, $vid, $country, $operator_key, $account_level);
    $selected_pkg = null;
    if (!empty($prod_res['ok']) && !empty($prod_res['packages'])) {
        foreach ($prod_res['packages'] as $p) {
            if ((string)$p['variation_code'] === $variation_code || (string)$p['id'] === $variation_code) {
                $selected_pkg = $p;
                break;
            }
        }
    }

    if (!$selected_pkg) {
        $_SESSION['product_purchase_response'] = 'Selected airtime package could not be verified. Please re-select and try again.';
        $_SESSION['product_purchase_status'] = 'failed';
        header("Location: GlobalAirtime.php");
        exit();
    }

    if (($selected_pkg['type'] ?? 'fixed') === 'range') {
        $min_s = (float)($selected_pkg['min_send'] ?? 1);
        $max_s = (float)($selected_pkg['max_send'] ?? 500);
        if ($custom_send_amount < $min_s || $custom_send_amount > $max_s) {
            $_SESSION['product_purchase_response'] = "Amount must be between {$min_s} and {$max_s} {$selected_pkg['send_currency']}.";
            $_SESSION['product_purchase_status'] = 'failed';
            header("Location: GlobalAirtime.php");
            exit();
        }
        $unit_ngn = (float)($selected_pkg['unit_ngn_rate'] ?? 1);
        $face_ngn = round($custom_send_amount * $unit_ngn, 2);
        $send_amount = $custom_send_amount;
    } else {
        $send_amount = (float)($selected_pkg['face_send'] ?? 0);
        $face_ngn = (float)($selected_pkg['face_ngn'] ?? 0);
    }

    $live_comm = isset($selected_pkg['live_commission_pct']) && $selected_pkg['live_commission_pct'] !== null
        ? (float)$selected_pkg['live_commission_pct']
        : null;
    $quote = bc_intl_airtime_calculate_quote($provider_cfg, $face_ngn, $live_comm, $account_level);
    $charge_ngn = (float)$quote['user_ngn'];

    if ($charge_ngn <= 0 || $face_ngn <= 0) {
        $_SESSION['product_purchase_response'] = 'Unable to calculate a valid NGN charge for this top-up.';
        $_SESSION['product_purchase_status'] = 'failed';
        header("Location: GlobalAirtime.php");
        exit();
    }

    $balance = (float)userBalance(1);
    if ($balance < $charge_ngn) {
        $_SESSION['product_purchase_response'] = 'Insufficient wallet balance. Required: ₦' . number_format($charge_ngn, 2) . ', Available: ₦' . number_format($balance, 2);
        $_SESSION['product_purchase_status'] = 'failed';
        header("Location: GlobalAirtime.php");
        exit();
    }

    $reference = 'GA' . date('YmdHis') . substr(str_shuffle('1234567890'), 0, 5);
    $type_alternative = 'Global Airtime (' . $country . ' - ' . $operator_name . ')';
    $desc = "Global Airtime top-up for +{$raw_phone} ({$country_name} · {$operator_name})";

    $debit = chargeUser("debit", '+' . $raw_phone, $type_alternative, $reference, "", $face_ngn, $charge_ngn, $desc, "WEB", $_SERVER["HTTP_HOST"] ?? '', 3);
    if ($debit !== 'success') {
        $_SESSION['product_purchase_response'] = 'Unable to debit wallet. Please check your balance and try again.';
        $_SESSION['product_purchase_status'] = 'failed';
        header("Location: GlobalAirtime.php");
        exit();
    }

    $result = bc_intl_airtime_purchase($connection_server, $vid, [
        'provider' => $active_provider,
        'phone' => $raw_phone,
        'country' => $country,
        'operator_id' => $selected_pkg['operator_id'],
        'operator_key' => $selected_pkg['operator_key'] ?? $operator_key,
        'product_type_id' => $selected_pkg['product_type_id'] ?? '1',
        'variation_code' => $selected_pkg['variation_code'],
        'send_amount' => $send_amount,
        'reference' => $reference,
        'email' => $get_logged_user_details['email'] ?? 'support@example.com',
    ]);

    if ($result['status'] === 'successful') {
        alterTransaction($reference, 'status', 1);
        alterTransaction($reference, 'api_reference', (string)($result['reference'] ?? ''));
        alterTransaction($reference, 'description', $desc . ' | ' . ($result['description'] ?? 'Delivered'));
        $_SESSION['product_purchase_response'] = "Global Airtime delivered to +{$raw_phone}! Charged: ₦" . number_format($charge_ngn, 2) . " (Ref: {$reference}).";
        $_SESSION['product_purchase_status'] = 'successful';
    } elseif ($result['status'] === 'pending') {
        alterTransaction($reference, 'status', 2);
        alterTransaction($reference, 'api_reference', (string)($result['reference'] ?? ''));
        alterTransaction($reference, 'description', $desc . ' | ' . ($result['description'] ?? 'Pending'));
        $_SESSION['product_purchase_response'] = "Order submitted & processing for +{$raw_phone} (Ref: {$reference}).";
        $_SESSION['product_purchase_status'] = 'pending';
    } else {
        // Automatic wallet refund on confirmed failure
        $refund_ref = 'RF' . substr($reference, 2);
        chargeUser("credit", '+' . $raw_phone, "Global Airtime Refund", $refund_ref, $reference, $charge_ngn, $charge_ngn, "Refund for failed Global Airtime ({$reference})", "WEB", $_SERVER["HTTP_HOST"] ?? '', 1);
        alterTransaction($reference, 'status', 3);
        alterTransaction($reference, 'description', $desc . ' | Failed: ' . ($result['description'] ?? 'Provider error'));
        $_SESSION['product_purchase_response'] = 'Top-up failed: ' . ($result['description'] ?? 'Upstream error') . '. Your wallet has been refunded.';
        $_SESSION['product_purchase_status'] = 'failed';
    }

    header("Location: GlobalAirtime.php");
    exit();
}

$my_txs = [];
$uname_e = mysqli_real_escape_string($connection_server, $uname);
$q_my = @mysqli_query($connection_server, "SELECT * FROM sas_transactions WHERE vendor_id='$vid' AND username='$uname_e' AND type_alternative LIKE '%Global Airtime%' ORDER BY id DESC LIMIT 15");
if ($q_my) {
    while ($r = mysqli_fetch_assoc($q_my)) {
        $my_txs[] = $r;
    }
}

include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head($ga_brand['title'] . " | " . ($get_all_site_details["site_title"] ?? "Platform"));
?>
<style data-pkx="page-redesign">
.pk-app__wrap .pk-bill{border-radius:22px!important}
.ga-op-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(145px,1fr));gap:.65rem}
.ga-op-card{border:1.5px solid #e2e8f0;border-radius:14px;padding:.75rem;text-align:center;cursor:pointer;background:#fff;transition:.16s ease}
.ga-op-card:hover{border-color:#0d6efd;transform:translateY(-1px)}
.ga-op-card.is-selected{border-color:#0d6efd;background:rgba(13,110,253,.06);box-shadow:0 6px 18px rgba(13,110,253,.12)}
.ga-op-card img{height:34px;max-width:90px;object-fit:contain;margin-bottom:.4rem}
.ga-pkg-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(175px,1fr));gap:.65rem}
.ga-pkg-card{border:1.5px solid #e2e8f0;border-radius:14px;padding:.8rem;cursor:pointer;background:#fff;transition:.16s ease}
.ga-pkg-card:hover{border-color:#0d6efd}
.ga-pkg-card.is-selected{border-color:#0d6efd;background:rgba(13,110,253,.06);box-shadow:0 6px 18px rgba(13,110,253,.12)}
.ga-corridor-chip{border:1px solid #dbeafe;background:#f8fafc;border-radius:999px;padding:.3rem .75rem;font-size:.78rem;font-weight:600;cursor:pointer;transition:.15s}
.ga-corridor-chip:hover,.ga-corridor-chip.active{background:#0d6efd;color:#fff;border-color:#0d6efd}
.ga-quote-box{background:linear-gradient(135deg,#0f172a,#1e3a8a);color:#fff;border-radius:18px;padding:1.15rem}
.ga-search-results{max-height:240px;overflow-y:auto;border-radius:12px;z-index:20}
.ga-search-results .list-group-item{cursor:pointer;font-size:.9rem;padding:.6rem .9rem;display:flex;justify-content:space-between;align-items:center}
.ga-search-results .list-group-item:hover{background:#eff6ff;color:#0d6efd}
.ga-phone-group.is-warning .input-group-text{border-color:#f59e0b;background:#fef3c7;color:#92400e}
.ga-phone-group.is-warning .form-control{border-color:#f59e0b;background:#fffbeb;box-shadow:0 0 0 .2rem rgba(245,158,11,.22)}
.ga-phone-group.is-valid .input-group-text{border-color:#16a34a;background:#dcfce7;color:#166534}
.ga-phone-group.is-valid .form-control{border-color:#16a34a;background:#f0fdf4;box-shadow:0 0 0 .15rem rgba(22,163,74,.18)}
</style>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => $ga_brand['topbar'], "crumb" => "Home / Pay Bills / " . $ga_brand['title'])); ?>

<section class="section dashboard">
    <?php include("../func/service-header.php"); ?>

    <div class="row justify-content-center">
        <div class="col-lg-9">
            <div class="card pk-bill shadow-sm border-0 overflow-hidden mb-4">
                <div class="pk-bill__head">
                    <span class="pk-bill__ic"><i class="bi bi-globe2"></i></span>
                    <div>
                        <h5><?php echo htmlspecialchars($ga_brand['heading'], ENT_QUOTES, 'UTF-8'); ?></h5>
                        <p><?php echo htmlspecialchars($ga_brand['subtitle'], ENT_QUOTES, 'UTF-8'); ?></p>
                    </div>
                    <div class="pk-bill__steps">
                        <span class="on" id="stepBadge1">1 · Country</span>
                        <span id="stepBadge2">2 · Network</span>
                        <span id="stepBadge3">3 · Confirm</span>
                    </div>
                </div>

                <div class="px-4 pt-3 pb-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span class="badge bg-primary bg-opacity-10 text-primary rounded-pill px-3 py-2">
                        <i class="bi bi-stars me-1"></i><?php echo htmlspecialchars($active_meta['coverage'], ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                    <span class="badge bg-success bg-opacity-10 text-success rounded-pill px-3 py-2">
                        <i class="bi bi-tag-fill me-1"></i>
                        <?php echo htmlspecialchars(bc_intl_airtime_format_discount_label((float)$sample_quote['user_discount_pct'], $tier_label), ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                </div>

                <form method="post" action="" class="p-4" id="globalAirtimeForm">
                    <?php echo bc_csrf_field(); ?>
                    <input type="hidden" name="country_name" id="countryNameInput" value="">
                    <input type="hidden" name="operator_key" id="operatorKeyInput" value="">
                    <input type="hidden" name="operator_name" id="operatorNameInput" value="">
                    <input type="hidden" name="variation_code" id="variationCodeInput" value="">

                    <!-- Step 1: Country -->
                    <div class="mb-4">
                        <label class="form-label small fw-bold text-uppercase mb-2">1. Destination Country</label>
                        <div class="input-group input-group-lg mb-2">
                            <span class="input-group-text bg-white"><i class="bi bi-search text-primary"></i></span>
                            <input type="search" id="countrySearchInput" class="form-control" placeholder="Search country name or +code (tap result below)..." autocomplete="off" oninput="filterCountries()" onfocus="filterCountries()">
                            <button type="button" class="btn btn-outline-secondary" id="clearCountrySearchBtn" style="display:none;" onclick="clearCountrySearch()" title="Clear search">&times;</button>
                        </div>
                        <div id="countrySearchResults" class="ga-search-results list-group shadow-sm mb-2" style="display:none;"></div>

                        <div id="popularCorridors" class="d-flex flex-wrap gap-2 mb-2" style="display:none!important;"></div>

                        <select id="countrySelect" name="country_code" class="form-select form-select-lg" onchange="onCountrySelected()" required>
                            <option value="">Loading supported countries...</option>
                        </select>
                        <div id="countryStatusMsg" class="form-text"></div>
                    </div>

                    <!-- Step 2: Operator -->
                    <div class="mb-4" id="operatorSection" style="display:none;">
                        <label class="form-label small fw-bold text-uppercase">2. <?php echo !empty($ga_brand['has_giftcards']) ? 'Select Network / Gift Card Provider' : 'Select Mobile Network'; ?></label>
                        <div id="operatorGrid" class="ga-op-grid mb-2"></div>
                        <select id="operatorFallbackSelect" class="form-select form-select-sm d-none" onchange="selectOperatorById(this.value)"></select>
                    </div>

                    <!-- Step 3: Recipient Number (shown immediately when country selected) -->
                    <div class="mb-4" id="recipientPhoneSection" style="display:none;">
                        <label class="form-label small fw-bold text-uppercase">3. Recipient International Phone Number <span class="text-danger">*</span></label>
                        <div class="input-group input-group-lg ga-phone-group is-warning" id="phoneInputGroup">
                            <span class="input-group-text fw-bold" id="dialPrefixBadge">+--</span>
                            <input type="tel" name="recipient_phone" id="recipientPhone" class="form-control" placeholder="Type full international number e.g. 233241234567" inputmode="numeric" required oninput="onPhoneInput()">
                        </div>
                        <div id="phoneHintBox" class="alert alert-warning py-2 px-3 small mt-2 mb-0">
                            <i class="bi bi-exclamation-triangle-fill me-1"></i>Enter the full international number starting with the country dial code.
                        </div>
                    </div>

                    <!-- Step 4: Amount / Package & Confirm -->
                    <div id="packageSection" style="display:none;">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-uppercase">4. Select Top-Up Package or Amount</label>
                            <div id="packageGrid" class="ga-pkg-grid mb-3"></div>

                            <div id="rangeAmountWrap" class="p-3 border rounded-4 bg-light mb-3" style="display:none;">
                                <label class="form-label small fw-bold text-uppercase mb-1">Enter Send Amount (<span id="rangeCurrencyLabel">USD</span>)</label>
                                <div class="d-flex flex-wrap gap-2 mb-2" id="suggestedChips"></div>
                                <input type="number" step="0.01" name="send_amount" id="rangeSendAmount" class="form-control form-control-lg" placeholder="Enter amount" oninput="recalcRangeQuote()">
                                <div class="form-text" id="rangeLimitHint"></div>
                            </div>
                        </div>

                        <!-- Live NGN Quote Box -->
                        <div class="ga-quote-box mb-4" id="liveQuoteBox" style="display:none;">
                            <div class="row align-items-center g-3">
                                <div class="col-sm-7">
                                    <div class="small opacity-75">You Pay (Wallet Debit)</div>
                                    <div class="fs-2 fw-bold" id="quotePayNgn">₦0.00</div>
                                    <div class="small text-info" id="quoteDiscountNote"></div>
                                </div>
                                <div class="col-sm-5 text-sm-end">
                                    <div class="small opacity-75">Standard Value</div>
                                    <div class="fw-semibold text-decoration-line-through opacity-75" id="quoteFaceNgn">₦0.00</div>
                                    <div class="small text-warning mt-1" id="quoteLocalEst"></div>
                                </div>
                            </div>
                        </div>

                        <?php if ($force_security_pin_for_users === 1): ?>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-uppercase" for="transaction-pin">Transaction PIN</label>
                            <input id="transaction-pin" name="pin" type="password" inputmode="numeric" autocomplete="off" maxlength="4" pattern="[0-9]{4}" class="form-control form-control-lg text-center" placeholder="Enter your 4-digit PIN" required />
                        </div>
                        <?php endif; ?>

                        <button type="submit" name="buy-global-airtime" id="submitGlobalAirtime" class="btn btn-primary btn-lg w-100 rounded-pill fw-bold shadow-sm" disabled>
                            <i class="bi bi-send-check me-2"></i><?php echo htmlspecialchars($ga_brand['button_label'], ENT_QUOTES, 'UTF-8'); ?>
                        </button>
                    </div>
                </form>
            </div>

            <!-- Recent Global Airtime History -->
            <div class="card shadow-sm border-0 rounded-4 overflow-hidden">
                <div class="card-header bg-white py-3 fw-bold">
                    <i class="bi bi-clock-history me-2 text-primary"></i>My Recent <?php echo htmlspecialchars($ga_brand['title'], ENT_QUOTES, 'UTF-8'); ?> Orders
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Reference</th>
                                    <th>Recipient</th>
                                    <th>Details</th>
                                    <th>Charged</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!$my_txs): ?>
                                    <tr><td colspan="5" class="text-center text-muted py-4 small">No Global Airtime orders yet. Send airtime abroad in seconds!</td></tr>
                                <?php else: foreach ($my_txs as $tx):
                                    $st = (int)($tx['status'] ?? 0);
                                    $badge = $st === 1 ? 'bg-success' : ($st === 2 ? 'bg-warning text-dark' : 'bg-danger');
                                    $st_txt = $st === 1 ? 'Delivered' : ($st === 2 ? 'Pending' : 'Failed');
                                ?>
                                    <tr>
                                        <td class="small fw-bold"><?php echo htmlspecialchars((string)$tx['reference'], ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td class="small"><?php echo htmlspecialchars((string)$tx['product_unique_id'], ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td class="small"><?php echo htmlspecialchars((string)$tx['type_alternative'], ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td class="small fw-bold">₦<?php echo number_format((float)$tx['discounted_amount'], 2); ?></td>
                                        <td><span class="badge <?php echo $badge; ?>"><?php echo $st_txt; ?></span></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<script>
let allCountries = [];
let currentOperators = [];
let currentPackages = [];
let activePkg = null;
let currentPrefix = '';
let currentCountryName = '';
let currentOperatorName = '';

async function loadCountries() {
    const sel = document.getElementById('countrySelect');
    const msg = document.getElementById('countryStatusMsg');
    try {
        const res = await fetch('ajax-global-airtime.php?action=countries');
        const data = await res.json();
        if (!data.ok || !data.countries || !data.countries.length) {
            sel.innerHTML = '<option value="">Service catalog temporarily unavailable</option>';
            msg.innerHTML = '<span class="text-danger">' + (data.error || 'Could not load country catalog.') + '</span>';
            return;
        }
        allCountries = data.countries;
        renderCountryOptions(allCountries);
        renderPopularCorridors(allCountries);
        msg.textContent = allCountries.length + ' destination countries ready. Search above and tap any country to select.';
    } catch (e) {
        sel.innerHTML = '<option value="">Network error loading countries</option>';
        msg.innerHTML = '<span class="text-danger">Failed to reach catalog server.</span>';
    }
}

function renderPopularCorridors(list) {
    const hot = ['GH', 'GB', 'US', 'KE', 'ZA', 'CA', 'AE', 'BJ', 'CM'];
    const wrap = document.getElementById('popularCorridors');
    const matched = list.filter(c => hot.includes(c.code));
    if (!matched.length) return;
    wrap.style.removeProperty('display');
    wrap.innerHTML = '';
    matched.forEach(c => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'ga-corridor-chip';
        btn.textContent = (c.emoji ? c.emoji + ' ' : '') + c.name;
        btn.addEventListener('click', () => quickPickCountry(c.code));
        wrap.appendChild(btn);
    });
}

function renderCountryOptions(list) {
    const sel = document.getElementById('countrySelect');
    const cur = sel.value;
    sel.innerHTML = '<option value="">-- Choose Destination Country --</option>';
    list.forEach(c => {
        const opt = document.createElement('option');
        opt.value = c.code;
        opt.dataset.name = c.name;
        opt.dataset.prefix = c.prefix || '';
        opt.textContent = (c.emoji ? c.emoji + ' ' : '') + c.name + (c.prefix ? ' (+' + c.prefix + ')' : '');
        sel.appendChild(opt);
    });
    if (cur) sel.value = cur;
}

function renderSearchResults(list, query) {
    const box = document.getElementById('countrySearchResults');
    if (!box) return;
    if (!query) {
        box.style.display = 'none';
        box.innerHTML = '';
        return;
    }
    box.innerHTML = '';
    if (!list.length) {
        const empty = document.createElement('div');
        empty.className = 'list-group-item text-muted small';
        empty.textContent = 'No matching countries found.';
        box.appendChild(empty);
        box.style.display = '';
        return;
    }
    list.slice(0, 25).forEach(c => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'list-group-item list-group-item-action';
        const left = document.createElement('span');
        left.className = 'fw-semibold';
        left.textContent = (c.emoji ? c.emoji + ' ' : '') + c.name;
        const right = document.createElement('span');
        right.className = 'badge bg-primary bg-opacity-10 text-primary';
        right.textContent = c.prefix ? '+' + c.prefix : c.code;
        btn.appendChild(left);
        btn.appendChild(right);
        btn.addEventListener('click', () => tapSearchCountry(c));
        box.appendChild(btn);
    });
    box.style.display = '';
}

function tapSearchCountry(c) {
    const searchEl = document.getElementById('countrySearchInput');
    const clearBtn = document.getElementById('clearCountrySearchBtn');
    const box = document.getElementById('countrySearchResults');
    if (searchEl) searchEl.value = c.name;
    if (clearBtn) clearBtn.style.display = '';
    if (box) {
        box.style.display = 'none';
        box.innerHTML = '';
    }
    renderCountryOptions(allCountries);
    document.getElementById('countrySelect').value = c.code;
    onCountrySelected();
}

function clearCountrySearch() {
    const searchEl = document.getElementById('countrySearchInput');
    const clearBtn = document.getElementById('clearCountrySearchBtn');
    const box = document.getElementById('countrySearchResults');
    if (searchEl) searchEl.value = '';
    if (clearBtn) clearBtn.style.display = 'none';
    if (box) {
        box.style.display = 'none';
        box.innerHTML = '';
    }
    renderCountryOptions(allCountries);
}

function filterCountries() {
    const raw = document.getElementById('countrySearchInput').value.trim();
    const q = raw.toLowerCase();
    const clearBtn = document.getElementById('clearCountrySearchBtn');
    if (clearBtn) clearBtn.style.display = raw ? '' : 'none';
    if (!q) {
        renderCountryOptions(allCountries);
        renderSearchResults([], '');
        return;
    }
    const qNoPlus = q.replace(/^\+/, '');
    const filtered = allCountries.filter(c =>
        c.name.toLowerCase().includes(q) ||
        c.code.toLowerCase().includes(q) ||
        (c.prefix && c.prefix.includes(qNoPlus))
    );
    renderCountryOptions(filtered);
    renderSearchResults(filtered, q);
}

function quickPickCountry(code) {
    const found = allCountries.find(c => c.code === code);
    if (found) {
        tapSearchCountry(found);
        return;
    }
    clearCountrySearch();
    document.getElementById('countrySelect').value = code;
    onCountrySelected();
}

function isPhoneIntlValid(digits) {
    if (!digits || digits.length < 7 || digits.length > 16) return false;
    if (currentPrefix) {
        if (!digits.startsWith(currentPrefix)) return false;
        if (digits.length < Math.max(7, currentPrefix.length + 5)) return false;
    }
    return true;
}

function updatePhoneValidationUI() {
    const grp = document.getElementById('phoneInputGroup');
    const hint = document.getElementById('phoneHintBox');
    const input = document.getElementById('recipientPhone');
    if (!grp || !hint || !input) return;

    const digits = (input.value || '').replace(/\D/g, '');
    const pfxTxt = currentPrefix ? currentPrefix : '';
    const netLabel = currentOperatorName ? (' for ' + currentOperatorName + ' (' + currentCountryName + ')') : (currentCountryName ? (' for ' + currentCountryName) : '');

    if (isPhoneIntlValid(digits)) {
        grp.classList.remove('is-warning');
        grp.classList.add('is-valid');
        hint.className = 'alert alert-success py-2 px-3 small mt-2 mb-0';
        hint.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i>Valid international format' + (pfxTxt ? ' (+' + pfxTxt + '...)' : '') + netLabel + '.';
    } else {
        grp.classList.remove('is-valid');
        grp.classList.add('is-warning');
        hint.className = 'alert alert-warning py-2 px-3 small mt-2 mb-0';
        if (pfxTxt) {
            hint.innerHTML = '<i class="bi bi-exclamation-triangle-fill me-1"></i><strong>Fill this space in full international format:</strong> Even though <strong>+' + pfxTxt + '</strong> is shown at the side, you <strong>must still type</strong> the number starting with <strong>' + pfxTxt + '</strong>' + netLabel + ' (e.g. <code>' + pfxTxt + '241234567</code>, without <code>+</code> or leading <code>0</code>).';
        } else {
            hint.innerHTML = '<i class="bi bi-exclamation-triangle-fill me-1"></i><strong>Fill this space in full international format:</strong> Include the full country dial code + subscriber number' + netLabel + '.';
        }
    }
}

function onPhoneInput() {
    updatePhoneValidationUI();
    validateReady();
}

async function onCountrySelected() {
    const sel = document.getElementById('countrySelect');
    const code = sel.value;
    const opt = sel.options[sel.selectedIndex];
    const cName = opt ? (opt.dataset.name || opt.textContent) : code;
    const prefix = opt ? (opt.dataset.prefix || '').replace(/\D/g, '') : '';

    currentCountryName = cName;
    currentPrefix = prefix;
    currentOperatorName = '';

    document.getElementById('countryNameInput').value = cName;
    document.getElementById('dialPrefixBadge').textContent = prefix ? '+' + prefix : '+';
    const phoneInput = document.getElementById('recipientPhone');
    if (phoneInput) {
        phoneInput.value = '';
        phoneInput.placeholder = prefix
            ? ('Type full international number e.g. ' + prefix + '241234567')
            : 'Type full international number with country code';
    }

    document.getElementById('operatorSection').style.display = code ? '' : 'none';
    document.getElementById('recipientPhoneSection').style.display = code ? '' : 'none';
    document.getElementById('packageSection').style.display = 'none';
    document.getElementById('operatorKeyInput').value = '';
    document.getElementById('variationCodeInput').value = '';
    activePkg = null;
    document.getElementById('stepBadge2').classList.toggle('on', !!code);
    document.getElementById('stepBadge3').classList.remove('on');

    if (code) {
        updatePhoneValidationUI();
        validateReady();
    }
    if (!code) return;

    const grid = document.getElementById('operatorGrid');
    grid.innerHTML = '<div class="text-muted small py-2">Loading mobile networks &amp; products...</div>';

    const res = await fetch('ajax-global-airtime.php?action=operators&country=' + encodeURIComponent(code));
    const data = await res.json();
    if (!data.ok || !data.operators || !data.operators.length) {
        grid.innerHTML = '<div class="alert alert-warning small mb-0">' + (data.error || 'No networks available for this country.') + '</div>';
        return;
    }
    currentOperators = data.operators;
    grid.innerHTML = currentOperators.map(op => `
        <div class="ga-op-card" data-op-id="${op.id}" onclick="selectOperator('${op.id.replace(/'/g, "\\'")}', '${op.name.replace(/'/g, "\\'")}')">
            ${op.logo ? `<img src="${op.logo}" alt="${op.name}">` : `<div class="fs-4 text-primary mb-1"><i class="bi bi-broadcast"></i></div>`}
            <div class="small fw-bold text-truncate">${op.name}</div>
        </div>
    `).join('');
}

async function selectOperator(opId, opName) {
    currentOperatorName = opName;
    document.querySelectorAll('.ga-op-card').forEach(el => {
        el.classList.toggle('is-selected', el.dataset.opId === opId);
    });
    document.getElementById('operatorKeyInput').value = opId;
    document.getElementById('operatorNameInput').value = opName;
    document.getElementById('packageSection').style.display = '';
    document.getElementById('stepBadge3').classList.add('on');
    updatePhoneValidationUI();
    const phoneInput = document.getElementById('recipientPhone');
    if (phoneInput && !isPhoneIntlValid((phoneInput.value || '').replace(/\D/g, ''))) {
        phoneInput.focus();
    }

    const country = document.getElementById('countrySelect').value;
    const pGrid = document.getElementById('packageGrid');
    pGrid.innerHTML = '<div class="text-muted small py-2">Fetching packages &amp; live FX rates...</div>';
    document.getElementById('rangeAmountWrap').style.display = 'none';
    document.getElementById('liveQuoteBox').style.display = 'none';
    activePkg = null;

    const res = await fetch('ajax-global-airtime.php?action=products&country=' + encodeURIComponent(country) + '&operator=' + encodeURIComponent(opId));
    const data = await res.json();
    if (!data.ok || !data.packages || !data.packages.length) {
        pGrid.innerHTML = '<div class="alert alert-warning small mb-0">' + (data.error || 'No top-up packages returned.') + '</div>';
        return;
    }
    currentPackages = data.packages;
    pGrid.innerHTML = currentPackages.map((pkg, idx) => {
        const q = pkg.quote || {};
        const priceHtml = pkg.type === 'range'
            ? `<div class="fw-bold text-primary small">Flexible Amount</div><div class="text-muted" style="font-size:.72rem;">${pkg.min_send} – ${pkg.max_send} ${pkg.send_currency}</div>`
            : `<div class="fw-bold text-primary">₦${Number(q.user_ngn || 0).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2})}</div>
               <div class="text-success" style="font-size:.72rem;">${Number(q.user_discount_pct || 0) > 0 ? Number(q.user_discount_pct) + '% Off' : 'Standard Rate'}</div>`;
        return `
            <div class="ga-pkg-card" data-pkg-idx="${idx}" onclick="selectPackage(${idx})">
                <div class="small fw-semibold mb-1">${pkg.name}</div>
                ${priceHtml}
            </div>
        `;
    }).join('');

    if (currentPackages.length === 1) {
        selectPackage(0);
    }
}

function selectPackage(idx) {
    activePkg = currentPackages[idx];
    document.querySelectorAll('.ga-pkg-card').forEach(el => {
        el.classList.toggle('is-selected', Number(el.dataset.pkgIdx) === idx);
    });
    document.getElementById('variationCodeInput').value = activePkg.variation_code;

    const rangeWrap = document.getElementById('rangeAmountWrap');
    if (activePkg.type === 'range') {
        rangeWrap.style.display = '';
        document.getElementById('rangeCurrencyLabel').textContent = activePkg.send_currency || 'USD';
        document.getElementById('rangeLimitHint').textContent = `Allowed range: ${activePkg.min_send} – ${activePkg.max_send} ${activePkg.send_currency || ''}`;
        const rInput = document.getElementById('rangeSendAmount');
        rInput.min = activePkg.min_send;
        rInput.max = activePkg.max_send;
        const sugg = activePkg.suggested_amounts && activePkg.suggested_amounts.length
            ? activePkg.suggested_amounts
            : [activePkg.min_send, Math.min(activePkg.max_send, activePkg.min_send * 2), Math.min(activePkg.max_send, activePkg.min_send * 5)];
        document.getElementById('suggestedChips').innerHTML = [...new Set(sugg)].slice(0, 5).map(val =>
            `<button type="button" class="btn btn-sm btn-outline-primary rounded-pill" onclick="setRangeAmount(${val})">${val} ${activePkg.send_currency || ''}</button>`
        ).join('');
        if (!rInput.value || Number(rInput.value) < activePkg.min_send) {
            rInput.value = sugg[0] || activePkg.min_send;
        }
        recalcRangeQuote();
    } else {
        rangeWrap.style.display = 'none';
        renderQuoteBox(activePkg.quote, activePkg);
    }
    validateReady();
}

function setRangeAmount(val) {
    document.getElementById('rangeSendAmount').value = val;
    recalcRangeQuote();
}

let quoteTimer = null;
function recalcRangeQuote() {
    if (!activePkg || activePkg.type !== 'range') return;
    const amt = parseFloat(document.getElementById('rangeSendAmount').value || 0);
    if (amt <= 0) {
        document.getElementById('liveQuoteBox').style.display = 'none';
        validateReady();
        return;
    }
    const faceNgn = amt * parseFloat(activePkg.unit_ngn_rate || 1);
    clearTimeout(quoteTimer);
    quoteTimer = setTimeout(async () => {
        const comm = activePkg.live_commission_pct !== null && activePkg.live_commission_pct !== undefined ? activePkg.live_commission_pct : '';
        const res = await fetch(`ajax-global-airtime.php?action=quote&face_ngn=${encodeURIComponent(faceNgn)}&live_commission=${encodeURIComponent(comm)}`);
        const data = await res.json();
        if (data.ok && data.quote) {
            renderQuoteBox(data.quote, activePkg, amt);
        }
        validateReady();
    }, 150);
}

function renderQuoteBox(quote, pkg, sendAmt) {
    const box = document.getElementById('liveQuoteBox');
    box.style.display = '';
    document.getElementById('quotePayNgn').textContent = '₦' + Number(quote.user_ngn || 0).toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
    document.getElementById('quoteFaceNgn').textContent = '₦' + Number(quote.face_ngn || 0).toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
    const disc = Number(quote.user_discount_pct || 0);
    document.getElementById('quoteDiscountNote').textContent = disc > 0
        ? `Includes ${disc}% ${quote.user_tier} discount`
        : (disc < 0 ? `Includes ${Math.abs(disc)}% processing fee` : 'Standard rate');

    const localEst = document.getElementById('quoteLocalEst');
    const amtVal = sendAmt || pkg.face_send || 0;
    if (pkg.local_fx_rate && pkg.local_currency && amtVal > 0) {
        localEst.textContent = `Est. Delivered: ${(amtVal * pkg.local_fx_rate).toFixed(2)} ${pkg.local_currency}`;
    } else {
        localEst.textContent = '';
    }
}

function validateReady() {
    const phone = (document.getElementById('recipientPhone').value || '').replace(/\D/g, '');
    const phoneOk = isPhoneIntlValid(phone);
    const hasPkg = !!activePkg;
    let amtOk = true;
    if (activePkg && activePkg.type === 'range') {
        const a = parseFloat(document.getElementById('rangeSendAmount').value || 0);
        amtOk = a >= activePkg.min_send && a <= activePkg.max_send;
    }
    document.getElementById('submitGlobalAirtime').disabled = !(hasPkg && phoneOk && amtOk);
}

document.addEventListener('click', function (e) {
    const box = document.getElementById('countrySearchResults');
    const inp = document.getElementById('countrySearchInput');
    if (box && inp && !box.contains(e.target) && e.target !== inp) {
        box.style.display = 'none';
    }
});

document.addEventListener('DOMContentLoaded', loadCountries);
</script>

<?php bc_app_foot(); ?>
