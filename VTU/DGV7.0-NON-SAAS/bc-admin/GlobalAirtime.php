<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-admin-config.php");
include_once(__DIR__ . "/../func/bc-intl-airtime.php");

$vid = (int)$get_logged_admin_details['id'];
$providers = bc_intl_airtime_providers();

// 1. Toggle Service Control
if (isset($_POST['toggle_intl_airtime_service'])) {
    $new_status = ((int)($_POST['status'] ?? 0) === 1) ? 1 : 0;
    mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_service_control (
        id INT AUTO_INCREMENT PRIMARY KEY,
        vendor_id INT NOT NULL,
        service_name VARCHAR(50) NOT NULL,
        status TINYINT(1) DEFAULT 1,
        UNIQUE KEY vendor_service (vendor_id, service_name)
    )");
    $exists_q = mysqli_query($connection_server, "SELECT id FROM sas_service_control WHERE vendor_id='$vid' AND service_name='intl_airtime' LIMIT 1");
    if ($exists_q && mysqli_num_rows($exists_q) > 0) {
        mysqli_query($connection_server, "UPDATE sas_service_control SET status='$new_status' WHERE vendor_id='$vid' AND service_name='intl_airtime'");
    } else {
        mysqli_query($connection_server, "INSERT INTO sas_service_control (vendor_id, service_name, status) VALUES ('$vid', 'intl_airtime', '$new_status')");
    }
    $_SESSION['product_purchase_response'] = $new_status === 1
        ? 'Global Airtime (International Top-Up) enabled for users.'
        : 'Global Airtime disabled for users.';
    header('Location: GlobalAirtime.php');
    exit();
}

// 2. Save Active Provider Route & Global FX Rate
if (isset($_POST['save_global_airtime_route'])) {
    $chosen = strtolower(trim((string)($_POST['active_provider'] ?? 'vtpass')));
    $usd_ngn = max(100.0, (float)($_POST['usd_ngn_rate'] ?? 1650));
    $use_live_fx = !empty($_POST['use_live_fx']) ? '1' : '0';

    $ok1 = bc_intl_airtime_set_active_provider($connection_server, $vid, $chosen);
    $ok2 = bc_intl_airtime_set_setting($connection_server, $vid, 'intl_airtime_usd_ngn_rate', (string)$usd_ngn);
    $ok3 = bc_intl_airtime_set_setting($connection_server, $vid, 'intl_airtime_use_live_fx', $use_live_fx);
    bc_intl_airtime_clear_cache();

    $p_name = $providers[$chosen]['name'] ?? strtoupper($chosen);
    if ($ok1 && $ok2 && $ok3) {
        $_SESSION['product_purchase_response'] = "Active Global Airtime route switched to {$p_name}. Catalog cache refreshed.";
    } else {
        $db_err = ($connection_server instanceof mysqli) ? mysqli_error($connection_server) : '';
        $_SESSION['product_purchase_response'] = "Error: Could not persist Global Airtime routing/FX settings" . ($db_err !== '' ? " ({$db_err})" : ".");
    }
    header('Location: GlobalAirtime.php?tab=' . urlencode($chosen));
    exit();
}

// 3. Save Individual Provider Credentials & Pricing / Discount Rules
if (isset($_POST['save_provider_config'])) {
    $slug = strtolower(trim((string)($_POST['provider_slug'] ?? '')));
    if (isset($providers[$slug])) {
        $saved = bc_intl_airtime_save_provider_config($connection_server, $vid, $slug, $_POST);
        bc_intl_airtime_clear_cache();
        if ($saved) {
            $_SESSION['product_purchase_response'] = $providers[$slug]['name'] . ' credentials & pricing rules saved.';
        } else {
            $db_err = ($connection_server instanceof mysqli) ? mysqli_error($connection_server) : '';
            $_SESSION['product_purchase_response'] = 'Error: Failed to save ' . $providers[$slug]['name'] . ' settings' . ($db_err !== '' ? ' (' . $db_err . ')' : '.');
        }
    }
    header('Location: GlobalAirtime.php?tab=' . urlencode($slug));
    exit();
}

$active_provider = bc_intl_airtime_active_provider($connection_server, $vid);
$selected_tab = strtolower(trim((string)($_GET['tab'] ?? $active_provider)));
if (!isset($providers[$selected_tab])) {
    $selected_tab = $active_provider;
}

$usd_ngn_rate = (float)bc_intl_airtime_get_setting($connection_server, $vid, 'intl_airtime_usd_ngn_rate', '1650');
if ($usd_ngn_rate <= 0) {
    $usd_ngn_rate = 1650.0;
}
$use_live_fx = bc_intl_airtime_get_setting($connection_server, $vid, 'intl_airtime_use_live_fx', '0') === '1';
$fx_details = $use_live_fx
    ? bc_intl_airtime_get_fx_details($connection_server, $vid, false)
    : ['live_rate' => null, 'live_ok' => false, 'effective_rate' => $usd_ngn_rate, 'manual_rate' => $usd_ngn_rate, 'use_live_fx' => false, 'source' => 'Manual', 'as_of' => '', 'error' => ''];

$ctrl_q = mysqli_query($connection_server, "SELECT status FROM sas_service_control WHERE vendor_id='$vid' AND service_name='intl_airtime' LIMIT 1");
$ctrl_row = $ctrl_q ? mysqli_fetch_assoc($ctrl_q) : null;
$intl_enabled = $ctrl_row ? ((int)$ctrl_row['status'] === 1) : (function_exists('isServiceEnabled') ? isServiceEnabled('intl_airtime', $vid) : true);

$provider_configs = [];
foreach ($providers as $slug => $meta) {
    $provider_configs[$slug] = bc_intl_airtime_get_provider_config($connection_server, $vid, $slug);
}

$recent_txs = [];
$q_tx = @mysqli_query($connection_server, "SELECT * FROM sas_transactions WHERE vendor_id='$vid' AND type_alternative LIKE '%Global Airtime%' ORDER BY id DESC LIMIT 25");
if ($q_tx) {
    while ($r = mysqli_fetch_assoc($q_tx)) {
        $recent_txs[] = $r;
    }
}

include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Global Airtime API Manager | " . ($get_all_super_admin_site_details["site_title"] ?? "Platform"), array("area" => "admin"));
?>
<style data-pkx="page-redesign">
.pk-app__wrap .card{border-radius:20px}
.pk-app__wrap .card-header{background:linear-gradient(135deg,color-mix(in srgb,var(--brand) 10%,var(--surface)),var(--surface));font-weight:800}
.pk-app__wrap .table thead th{letter-spacing:.04em;text-transform:uppercase;font-size:.72rem}
.pk-app__wrap .form-control,.pk-app__wrap .form-select{border-radius:12px}
.pk-app__wrap .btn{border-radius:12px;font-weight:700}
.pk-app__wrap .badge{border-radius:999px}
.ga-provider-pill{border:1px solid #e2e8f0;border-radius:14px;padding:.75rem 1rem;background:#fff;transition:.18s ease;cursor:pointer;text-decoration:none;color:inherit;display:block}
.ga-provider-pill:hover{border-color:#0d6efd;transform:translateY(-1px)}
.ga-provider-pill.is-tab{border-color:#0d6efd;background:rgba(13,110,253,.05);box-shadow:0 4px 14px rgba(13,110,253,.1)}
.ga-sim-box{background:linear-gradient(135deg,#f8fafc,#eef2ff);border:1px solid #dbeafe;border-radius:16px;padding:1rem}
</style>
<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "GLOBAL AIRTIME API MANAGER", "crumb" => "Home / API Manager / Global Airtime")); ?>

<section class="section dashboard">
    <?php if (function_exists('bc_adm_render_api_info_box')) bc_adm_render_api_info_box('intl-airtime'); ?>

    <!-- Top Control Row: Service Status + Route + FX Rate -->
    <div class="row g-4 mb-4">
        <div class="col-lg-4">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header py-3 d-flex align-items-center justify-content-between">
                    <span><i class="bi bi-toggle-on me-2 text-primary"></i>Service Visibility</span>
                    <span class="badge <?php echo $intl_enabled ? 'bg-success' : 'bg-secondary'; ?>"><?php echo $intl_enabled ? 'ACTIVE' : 'OFF'; ?></span>
                </div>
                <div class="card-body p-4 d-flex flex-column justify-content-between">
                    <div>
                        <p class="small text-muted mb-3">Controls whether <code>/web/GlobalAirtime.php</code> appears in user menus, Dashboard, and Service Control.</p>
                        <div class="p-3 rounded-3 bg-light border small mb-3">
                            <div class="fw-bold text-dark">Active Customer Route</div>
                            <div class="text-primary fw-bold fs-6 mt-1">
                                <i class="bi bi-globe2 me-1"></i><?php echo htmlspecialchars($providers[$active_provider]['name'], ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                            <div class="text-muted mt-1"><?php echo htmlspecialchars($providers[$active_provider]['coverage'], ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                    </div>
                    <form method="post" class="d-grid gap-2">
                        <input type="hidden" name="toggle_intl_airtime_service" value="1">
                        <input type="hidden" name="status" value="<?php echo $intl_enabled ? 0 : 1; ?>">
                        <button type="submit" class="btn <?php echo $intl_enabled ? 'btn-outline-danger' : 'btn-success'; ?>">
                            <i class="bi <?php echo $intl_enabled ? 'bi-power' : 'bi-check-circle'; ?> me-1"></i>
                            <?php echo $intl_enabled ? 'Disable Global Airtime' : 'Enable Global Airtime'; ?>
                        </button>
                        <a href="../web/GlobalAirtime.php" target="_blank" class="btn btn-outline-primary btn-sm">
                            <i class="bi bi-box-arrow-up-right me-1"></i>Preview Customer Page
                        </a>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header py-3 d-flex align-items-center justify-content-between">
                    <span><i class="bi bi-signpost-split me-2 text-primary"></i>Global Routing &amp; NGN/USD Exchange Rate</span>
                    <span class="badge bg-primary bg-opacity-10 text-primary">8 Providers Supported</span>
                </div>
                <div class="card-body p-4">
                    <form method="post" action="GlobalAirtime.php" class="row g-3 align-items-end">
                        <input type="hidden" name="save_global_airtime_route" value="1">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-uppercase">Active Provider Route</label>
                            <select name="active_provider" class="form-select">
                                <?php foreach ($providers as $slug => $meta):
                                    $is_cfg = bc_intl_airtime_provider_is_configured($provider_configs[$slug]);
                                ?>
                                    <option value="<?php echo $slug; ?>" <?php echo $active_provider === $slug ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($meta['name'] . ' (' . $meta['settlement'] . ') — ' . ($is_cfg ? 'Ready' : 'Needs Key'), ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">Both the customer page and Pricing page dynamically pull countries, operators, and rates from this provider.</div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold text-uppercase">USD → NGN Rate (₦)</label>
                            <input type="number" step="0.01" min="100" name="usd_ngn_rate" id="manualUsdNgnInput" class="form-control" value="<?php echo htmlspecialchars((string)$usd_ngn_rate, ENT_QUOTES, 'UTF-8'); ?>" oninput="updateSimPreview();" required>
                            <div class="form-text">Fallback / manual USD rate.</div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="use_live_fx" id="useLiveFx" value="1" <?php echo $use_live_fx ? 'checked' : ''; ?> onchange="onLiveFxToggle();">
                                <label class="form-check-label small fw-semibold" for="useLiveFx">Prefer Live FX API</label>
                            </div>
                            <button type="submit" class="btn btn-primary w-100">
                                <i class="bi bi-check2-circle me-1"></i>Apply Route
                            </button>
                        </div>
                        <div class="col-12" id="liveFxPreviewBox" style="<?php echo $use_live_fx ? '' : 'display:none;'; ?>">
                            <div class="p-3 rounded-3 border bg-light d-flex flex-wrap align-items-center justify-content-between gap-2">
                                <div>
                                    <div class="small fw-bold text-uppercase text-primary"><i class="bi bi-currency-exchange me-1"></i>Live Realtime USD → NGN Rate</div>
                                    <div class="d-flex flex-wrap align-items-baseline gap-2 mt-1">
                                        <span class="fs-5 fw-bold text-dark" id="liveFxRateValue">
                                            <?php echo !empty($fx_details['live_ok']) && !empty($fx_details['live_rate']) ? '₦' . number_format((float)$fx_details['live_rate'], 2) . ' / $1' : 'Fetching live rate...'; ?>
                                        </span>
                                        <span class="small text-muted" id="liveFxMetaText">
                                            <?php if (!empty($fx_details['live_ok'])): ?>
                                                <?php echo htmlspecialchars((string)$fx_details['source'], ENT_QUOTES, 'UTF-8'); ?><?php echo !empty($fx_details['as_of']) ? ' · ' . htmlspecialchars((string)$fx_details['as_of'], ENT_QUOTES, 'UTF-8') : ''; ?>
                                            <?php elseif ($use_live_fx): ?>
                                                <?php echo htmlspecialchars('Using manual fallback ₦' . number_format($usd_ngn_rate, 2) . (!empty($fx_details['error']) ? ' (' . $fx_details['error'] . ')' : ''), ENT_QUOTES, 'UTF-8'); ?>
                                            <?php endif; ?>
                                        </span>
                                    </div>
                                </div>
                                <button type="button" class="btn btn-sm btn-outline-primary" id="refreshLiveFxBtn" onclick="admFetchLiveFx(true);">
                                    <i class="bi bi-arrow-clockwise me-1"></i>Refresh Live FX
                                </button>
                            </div>
                        </div>
                    </form>

                    <hr class="my-4">
                    <div class="small fw-bold text-uppercase text-muted mb-2">Select a Provider to Configure Keys &amp; Discounts</div>
                    <div class="row g-2">
                        <?php foreach ($providers as $slug => $meta):
                            $cfg = $provider_configs[$slug];
                            $is_cfg = bc_intl_airtime_provider_is_configured($cfg);
                            $is_active = ($active_provider === $slug);
                        ?>
                        <div class="col-6 col-md-4 col-xl-3">
                            <a href="GlobalAirtime.php?tab=<?php echo urlencode($slug); ?>" class="ga-provider-pill <?php echo $selected_tab === $slug ? 'is-tab' : ''; ?>">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="fw-bold small"><?php echo htmlspecialchars($meta['short_name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php if ($is_active): ?>
                                        <span class="badge bg-primary" style="font-size:.62rem;">LIVE ROUTE</span>
                                    <?php elseif ($is_cfg): ?>
                                        <span class="badge bg-success bg-opacity-10 text-success" style="font-size:.62rem;">READY</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary bg-opacity-10 text-secondary" style="font-size:.62rem;">SETUP</span>
                                    <?php endif; ?>
                                </div>
                                <div class="text-muted" style="font-size:.7rem;"><?php echo htmlspecialchars($meta['settlement'], ENT_QUOTES, 'UTF-8'); ?> · <?php echo strtoupper($cfg['mode']); ?></div>
                            </a>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Selected Provider Configuration + Discount Rules -->
    <?php
        $sel_meta = $providers[$selected_tab];
        $sel_cfg = $provider_configs[$selected_tab];
        $sim_quote = bc_intl_airtime_calculate_quote($sel_cfg, 10000.0, null, 1);
    ?>
    <div class="row g-4 mb-4">
        <div class="col-lg-7">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span><i class="bi bi-sliders me-2 text-primary"></i><?php echo htmlspecialchars($sel_meta['name'], ENT_QUOTES, 'UTF-8'); ?> — Keys &amp; Pricing Rules</span>
                    <span class="badge <?php echo bc_intl_airtime_provider_is_configured($sel_cfg) ? 'bg-success' : 'bg-warning text-dark'; ?>">
                        <?php echo bc_intl_airtime_provider_is_configured($sel_cfg) ? 'Credentials Saved' : 'Credentials Missing'; ?>
                    </span>
                </div>
                <div class="card-body p-4">
                    <div class="alert alert-info small py-2 mb-3">
                        <i class="bi bi-info-circle me-1"></i><?php echo htmlspecialchars($sel_meta['docs_hint'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>

                    <form method="post" action="GlobalAirtime.php?tab=<?php echo urlencode($selected_tab); ?>" class="row g-3" id="providerConfigForm">
                        <input type="hidden" name="save_provider_config" value="1">
                        <input type="hidden" name="provider_slug" value="<?php echo htmlspecialchars($selected_tab, ENT_QUOTES, 'UTF-8'); ?>">

                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-uppercase">Environment Mode</label>
                            <select name="mode" class="form-select">
                                <option value="live" <?php echo ($sel_cfg['mode'] ?? 'live') === 'live' ? 'selected' : ''; ?>>Live (Production)</option>
                                <option value="sandbox" <?php echo ($sel_cfg['mode'] ?? '') === 'sandbox' ? 'selected' : ''; ?>>Sandbox / Test</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-uppercase">Settlement Currency</label>
                            <select name="settlement" class="form-select">
                                <option value="NGN" <?php echo ($sel_cfg['settlement'] ?? '') === 'NGN' ? 'selected' : ''; ?>>NGN (Direct Naira)</option>
                                <option value="USD" <?php echo ($sel_cfg['settlement'] ?? '') === 'USD' ? 'selected' : ''; ?>>USD (Converted via USD→NGN Rate)</option>
                            </select>
                        </div>

                        <?php foreach ($sel_meta['fields'] as $fkey => $finfo):
                            $cur_val = (string)($sel_cfg[$fkey] ?? '');
                            $is_secret = !empty($finfo['secret']);
                        ?>
                        <div class="col-12">
                            <label class="form-label small fw-bold text-uppercase"><?php echo htmlspecialchars($finfo['label'], ENT_QUOTES, 'UTF-8'); ?></label>
                            <input
                                type="<?php echo $is_secret ? 'password' : 'text'; ?>"
                                name="<?php echo htmlspecialchars($fkey, ENT_QUOTES, 'UTF-8'); ?>"
                                class="form-control"
                                value="<?php echo $is_secret ? '' : htmlspecialchars($cur_val, ENT_QUOTES, 'UTF-8'); ?>"
                                placeholder="<?php echo $is_secret && $cur_val !== '' ? 'Saved (leave blank to keep existing)' : htmlspecialchars($finfo['placeholder'], ENT_QUOTES, 'UTF-8'); ?>"
                                autocomplete="off"
                            >
                        </div>
                        <?php endforeach; ?>

                        <div class="col-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="clear_credentials" value="1" id="clearCreds">
                                <label class="form-check-label small text-danger" for="clearCreds">Clear saved API credentials for this provider</label>
                            </div>
                        </div>

                        <div class="col-12"><hr class="my-2"><h6 class="fw-bold text-primary mb-0"><i class="bi bi-percent me-1"></i>Pricing &amp; Margin Rules</h6></div>

                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-uppercase">Pricing Mode</label>
                            <select name="discount_mode" id="discountModeSelect" class="form-select" onchange="toggleDiscountModeUI(); updateSimPreview();">
                                <option value="fixed" <?php echo ($sel_cfg['discount_mode'] ?? 'fixed') === 'fixed' ? 'selected' : ''; ?>>Fixed Tier Discounts (e.g. 1.5% / 2.5% Off)</option>
                                <option value="margin_keep" <?php echo ($sel_cfg['discount_mode'] ?? '') === 'margin_keep' ? 'selected' : ''; ?>>Auto Margin Share (Keep X% Profit)</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-uppercase">Provider Base Discount (%)</label>
                            <input type="number" step="0.1" min="0" max="50" name="provider_discount_pct" id="provDisc" class="form-control" value="<?php echo htmlspecialchars((string)$sel_cfg['provider_discount_pct'], ENT_QUOTES, 'UTF-8'); ?>" oninput="updateSimPreview();">
                            <div class="form-text">Fallback/baseline % when API doesn't return live discount.</div>
                        </div>

                        <div class="col-md-4 fixed-only">
                            <label class="form-label small fw-bold text-uppercase">Personal Discount (%)</label>
                            <input type="number" step="0.1" min="-25" max="40" name="personal_discount_pct" id="persDisc" class="form-control" value="<?php echo htmlspecialchars((string)$sel_cfg['personal_discount_pct'], ENT_QUOTES, 'UTF-8'); ?>" oninput="updateSimPreview();">
                            <div class="form-text">Positive = Off, Negative = Markup.</div>
                        </div>
                        <div class="col-md-4 fixed-only">
                            <label class="form-label small fw-bold text-uppercase">Business Discount (%)</label>
                            <input type="number" step="0.1" min="-25" max="40" name="business_discount_pct" id="busDisc" class="form-control" value="<?php echo htmlspecialchars((string)$sel_cfg['business_discount_pct'], ENT_QUOTES, 'UTF-8'); ?>" oninput="updateSimPreview();">
                            <div class="form-text">Higher tier discount for Business accounts.</div>
                        </div>
                        <div class="col-md-4 fixed-only">
                            <label class="form-label small fw-bold text-uppercase">Min Profit Floor (%)</label>
                            <input type="number" step="0.1" min="0" max="20" name="min_margin_pct" id="minMargin" class="form-control" value="<?php echo htmlspecialchars((string)$sel_cfg['min_margin_pct'], ENT_QUOTES, 'UTF-8'); ?>" oninput="updateSimPreview();">
                            <div class="form-text">Auto-caps customer discount if corridor commission is tight.</div>
                        </div>

                        <div class="col-md-6 keep-only" style="display:none;">
                            <label class="form-label small fw-bold text-uppercase">Admin Profit Keep — Personal (%)</label>
                            <input type="number" step="0.1" min="0" max="30" name="personal_keep_pct" id="persKeep" class="form-control" value="<?php echo htmlspecialchars((string)$sel_cfg['personal_keep_pct'], ENT_QUOTES, 'UTF-8'); ?>" oninput="updateSimPreview();">
                            <div class="form-text">Customer gets (Live Commission − Keep %).</div>
                        </div>
                        <div class="col-md-6 keep-only" style="display:none;">
                            <label class="form-label small fw-bold text-uppercase">Admin Profit Keep — Business (%)</label>
                            <input type="number" step="0.1" min="0" max="30" name="business_keep_pct" id="busKeep" class="form-control" value="<?php echo htmlspecialchars((string)$sel_cfg['business_keep_pct'], ENT_QUOTES, 'UTF-8'); ?>" oninput="updateSimPreview();">
                            <div class="form-text">Customer gets (Live Commission − Keep %).</div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-uppercase">FX Spread / Markup (%)</label>
                            <input type="number" step="0.1" min="0" max="20" name="fx_buffer_pct" id="fxBuffer" class="form-control" value="<?php echo htmlspecialchars((string)$sel_cfg['fx_buffer_pct'], ENT_QUOTES, 'UTF-8'); ?>" oninput="updateSimPreview();">
                            <div class="form-text">Extra markup cushion added on USD→NGN conversion (e.g. 1.5%).</div>
                        </div>
                        <div class="col-md-6 d-flex align-items-end">
                            <button type="submit" class="btn btn-primary w-100 py-2">
                                <i class="bi bi-save me-1"></i>Save <?php echo htmlspecialchars($sel_meta['short_name'], ENT_QUOTES, 'UTF-8'); ?> Settings
                            </button>
                        </div>
                    </form>

                    <!-- Live ₦10,000 Simulation -->
                    <div class="ga-sim-box mt-4">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <span class="small fw-bold text-uppercase text-primary"><i class="bi bi-calculator me-1"></i>Live Margin Simulator (₦10,000 Face Value)</span>
                            <div class="d-flex flex-wrap gap-1">
                                <span class="badge bg-white text-dark border" id="simFxRateBadge"></span>
                                <span class="badge bg-white text-dark border" id="simModeBadge"></span>
                            </div>
                        </div>
                        <div class="row g-2 text-center">
                            <div class="col-4">
                                <div class="bg-white rounded-3 p-2 border">
                                    <div class="text-muted" style="font-size:.7rem;">Provider Cost</div>
                                    <div class="fw-bold text-dark" id="simCost">₦<?php echo number_format($sim_quote['provider_cost_ngn'], 2); ?></div>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="bg-white rounded-3 p-2 border">
                                    <div class="text-muted" style="font-size:.7rem;">Personal Pays</div>
                                    <div class="fw-bold text-primary" id="simPersonal">₦<?php echo number_format($sim_quote['personal_ngn'], 2); ?></div>
                                    <div class="text-success" style="font-size:.7rem;" id="simPersonalProfit">+₦<?php echo number_format($sim_quote['personal_profit_ngn'], 2); ?> profit</div>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="bg-white rounded-3 p-2 border">
                                    <div class="text-muted" style="font-size:.7rem;">Business Pays</div>
                                    <div class="fw-bold text-indigo" id="simBusiness">₦<?php echo number_format($sim_quote['business_ngn'], 2); ?></div>
                                    <div class="text-success" style="font-size:.7rem;" id="simBusinessProfit">+₦<?php echo number_format($sim_quote['business_profit_ngn'], 2); ?> profit</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Automated Live Catalog Fetcher & Test Preview -->
        <div class="col-lg-5">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header py-3 d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-cloud-download me-2 text-primary"></i>Live Catalog Auto-Fetcher</span>
                    <button type="button" class="btn btn-sm btn-primary" onclick="admFetchCountries(true)">
                        <i class="bi bi-arrow-clockwise me-1"></i>Fetch Now
                    </button>
                </div>
                <div class="card-body p-4">
                    <p class="small text-muted mb-3">
                        Test-fetch countries, operators, and live discounted NGN packages directly from <strong><?php echo htmlspecialchars($sel_meta['name'], ENT_QUOTES, 'UTF-8'); ?></strong>.
                    </p>
                    <div id="admFetchStatus" class="alert alert-light border small py-2 mb-3">
                        Click <strong>Fetch Now</strong> to pull live catalog data from <?php echo htmlspecialchars($sel_meta['short_name'], ENT_QUOTES, 'UTF-8'); ?>.
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-uppercase">1. Country (<span id="admCountryCount">0</span>)</label>
                        <select id="admCountrySelect" class="form-select" onchange="admFetchOperators()" disabled>
                            <option value="">-- Fetch countries first --</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-uppercase">2. Network Operator (<span id="admOperatorCount">0</span>)</label>
                        <select id="admOperatorSelect" class="form-select" onchange="admFetchProducts()" disabled>
                            <option value="">-- Select country first --</option>
                        </select>
                    </div>
                    <div class="small fw-bold text-uppercase mb-2">3. Live Packages &amp; Tier Quotes</div>
                    <div class="table-responsive border rounded-3" style="max-height:290px;overflow:auto;">
                        <table class="table table-sm table-hover mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Package</th>
                                    <th>Personal</th>
                                    <th>Business</th>
                                </tr>
                            </thead>
                            <tbody id="admPackagesBody">
                                <tr><td colspan="3" class="text-center text-muted py-4 small">Select an operator to preview live rates.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Recent Orders -->
    <div class="card shadow-sm border-0">
        <div class="card-header py-3">
            <i class="bi bi-receipt-cutoff me-2 text-primary"></i>Recent Global Airtime Transactions
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Reference</th>
                            <th>Username</th>
                            <th>Recipient</th>
                            <th>Service</th>
                            <th>Amount Charged</th>
                            <th>Status</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$recent_txs): ?>
                            <tr><td colspan="7" class="text-center text-muted py-4">No Global Airtime orders recorded yet.</td></tr>
                        <?php else: foreach ($recent_txs as $tx):
                            $st = (int)($tx['status'] ?? 0);
                            $badge = $st === 1 ? 'bg-success' : ($st === 2 ? 'bg-warning text-dark' : 'bg-danger');
                            $st_txt = $st === 1 ? 'Successful' : ($st === 2 ? 'Pending' : 'Failed');
                        ?>
                            <tr>
                                <td class="small fw-bold"><?php echo htmlspecialchars((string)$tx['reference'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td class="small">@<?php echo htmlspecialchars((string)$tx['username'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td class="small"><?php echo htmlspecialchars((string)$tx['product_unique_id'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td class="small"><?php echo htmlspecialchars((string)$tx['type_alternative'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td class="small fw-bold">₦<?php echo number_format((float)$tx['discounted_amount'], 2); ?></td>
                                <td><span class="badge <?php echo $badge; ?>"><?php echo $st_txt; ?></span></td>
                                <td class="small text-muted"><?php echo htmlspecialchars((string)($tx['date'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</section>

<script>
var admProvider = <?php echo json_encode($selected_tab); ?>;
var admLiveUsdRate = <?php echo !empty($fx_details['live_ok']) && !empty($fx_details['live_rate']) ? json_encode((float)$fx_details['live_rate']) : 'null'; ?>;

function onLiveFxToggle() {
    var cb = document.getElementById('useLiveFx');
    var box = document.getElementById('liveFxPreviewBox');
    if (!cb || !box) return;
    if (cb.checked) {
        box.style.display = '';
        if (!admLiveUsdRate) {
            admFetchLiveFx(false);
        }
    } else {
        box.style.display = 'none';
    }
    updateSimPreview();
}

async function admFetchLiveFx(forceRefresh) {
    var rateEl = document.getElementById('liveFxRateValue');
    var metaEl = document.getElementById('liveFxMetaText');
    var btn = document.getElementById('refreshLiveFxBtn');
    if (rateEl) rateEl.textContent = 'Fetching live rate...';
    if (metaEl) metaEl.textContent = 'Connecting to ExchangeRate-API...';
    if (btn) btn.disabled = true;
    try {
        var res = await fetch('ajax-global-airtime.php?action=live_fx' + (forceRefresh ? '&refresh=1' : ''));
        var data = await res.json();
        if (data && data.ok && Number(data.live_rate) > 100) {
            admLiveUsdRate = Number(data.live_rate);
            if (rateEl) rateEl.textContent = '₦' + admLiveUsdRate.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2}) + ' / $1';
            if (metaEl) metaEl.textContent = (data.source || 'Live FX') + (data.as_of ? ' · ' + data.as_of : '');
        } else {
            admLiveUsdRate = null;
            var man = Number((data && data.manual_rate) || document.getElementById('manualUsdNgnInput').value || 1650);
            if (rateEl) rateEl.textContent = 'Unavailable (Fallback: ₦' + man.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2}) + ')';
            if (metaEl) metaEl.textContent = (data && data.error) ? data.error : 'Could not reach live FX API';
        }
    } catch (e) {
        if (rateEl) rateEl.textContent = 'Unavailable';
        if (metaEl) metaEl.textContent = 'Error: ' + e.message;
    } finally {
        if (btn) btn.disabled = false;
        updateSimPreview();
    }
}

function toggleDiscountModeUI() {
    const mode = document.getElementById('discountModeSelect').value;
    document.querySelectorAll('.fixed-only').forEach(el => el.style.display = mode === 'fixed' ? '' : 'none');
    document.querySelectorAll('.keep-only').forEach(el => el.style.display = mode === 'margin_keep' ? '' : 'none');
}

function updateSimPreview() {
    const mode = document.getElementById('discountModeSelect').value;
    const comm = Math.max(0, parseFloat(document.getElementById('provDisc').value || 0));
    const minMargin = Math.max(0, parseFloat(document.getElementById('minMargin').value || 0));
    let pDisc = parseFloat(document.getElementById('persDisc').value || 0);
    let bDisc = parseFloat(document.getElementById('busDisc').value || 0);
    const pKeep = Math.max(0, parseFloat(document.getElementById('persKeep').value || 0));
    const bKeep = Math.max(0, parseFloat(document.getElementById('busKeep').value || 0));
    const fxMarkup = Math.max(0, parseFloat((document.getElementById('fxBuffer') && document.getElementById('fxBuffer').value) || 0));
    const useLive = !!(document.getElementById('useLiveFx') && document.getElementById('useLiveFx').checked);
    const manualFx = Math.max(100, parseFloat((document.getElementById('manualUsdNgnInput') && document.getElementById('manualUsdNgnInput').value) || 1650));
    const baseFx = (useLive && admLiveUsdRate && admLiveUsdRate > 100) ? admLiveUsdRate : manualFx;
    const effFx = baseFx * (1 + fxMarkup / 100);
    let capped = false;

    if (mode === 'margin_keep') {
        pDisc = comm - pKeep;
        bDisc = comm - bKeep;
    } else if (minMargin > 0) {
        const maxAllowed = comm - minMargin;
        if (pDisc > maxAllowed) { pDisc = maxAllowed; capped = true; }
        if (bDisc > maxAllowed) { bDisc = maxAllowed; capped = true; }
    }

    const face = 10000;
    const cost = face * (1 - comm / 100);
    const pPay = face * (1 - pDisc / 100);
    const bPay = face * (1 - bDisc / 100);

    document.getElementById('simCost').textContent = '₦' + cost.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
    document.getElementById('simPersonal').textContent = '₦' + pPay.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
    document.getElementById('simBusiness').textContent = '₦' + bPay.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
    document.getElementById('simPersonalProfit').textContent = '+₦' + (pPay - cost).toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2}) + ' profit';
    document.getElementById('simBusinessProfit').textContent = '+₦' + (bPay - cost).toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2}) + ' profit';
    var fxBadge = document.getElementById('simFxRateBadge');
    if (fxBadge) {
        fxBadge.textContent = 'FX: ₦' + effFx.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2}) + '/$1' + (fxMarkup > 0 ? ' (+' + fxMarkup + '%)' : '');
    }
    document.getElementById('simModeBadge').textContent = mode === 'margin_keep'
        ? 'Auto Margin Share'
        : (capped ? 'Fixed + Safety Floor Applied' : 'Fixed Tier Rate');
}

async function admFetchCountries(refresh) {
    const status = document.getElementById('admFetchStatus');
    const cSel = document.getElementById('admCountrySelect');
    const oSel = document.getElementById('admOperatorSelect');
    status.className = 'alert alert-info small py-2 mb-3';
    status.textContent = 'Connecting to ' + admProvider.toUpperCase() + ' API...';
    cSel.disabled = true;
    oSel.disabled = true;
    try {
        const res = await fetch('ajax-global-airtime.php?action=countries&provider=' + encodeURIComponent(admProvider) + (refresh ? '&refresh=1' : ''));
        const data = await res.json();
        if (!data.ok || !data.countries || !data.countries.length) {
            status.className = 'alert alert-warning small py-2 mb-3';
            status.textContent = data.error || 'No countries returned.';
            return;
        }
        document.getElementById('admCountryCount').textContent = data.countries.length;
        cSel.innerHTML = '<option value="">-- Choose Country --</option>';
        data.countries.forEach(c => {
            const opt = document.createElement('option');
            opt.value = c.code;
            opt.textContent = (c.emoji ? c.emoji + ' ' : '') + c.name + (c.prefix ? ' (+' + c.prefix + ')' : '');
            cSel.appendChild(opt);
        });
        cSel.disabled = false;
        status.className = 'alert alert-success small py-2 mb-3';
        status.textContent = 'Loaded ' + data.countries.length + ' countries from ' + admProvider.toUpperCase() + '.';
    } catch (e) {
        status.className = 'alert alert-danger small py-2 mb-3';
        status.textContent = 'Failed to fetch countries: ' + e.message;
    }
}

async function admFetchOperators() {
    const country = document.getElementById('admCountrySelect').value;
    const oSel = document.getElementById('admOperatorSelect');
    const status = document.getElementById('admFetchStatus');
    if (!country) return;
    oSel.disabled = true;
    oSel.innerHTML = '<option value="">Loading operators...</option>';
    try {
        const res = await fetch('ajax-global-airtime.php?action=operators&provider=' + encodeURIComponent(admProvider) + '&country=' + encodeURIComponent(country));
        const data = await res.json();
        if (!data.ok || !data.operators || !data.operators.length) {
            oSel.innerHTML = '<option value="">No operators found</option>';
            status.className = 'alert alert-warning small py-2 mb-3';
            status.textContent = data.error || 'No operators returned.';
            return;
        }
        document.getElementById('admOperatorCount').textContent = data.operators.length;
        oSel.innerHTML = '<option value="">-- Choose Operator --</option>';
        data.operators.forEach(op => {
            const opt = document.createElement('option');
            opt.value = op.id;
            const commStr = op.live_commission_pct !== null && op.live_commission_pct !== undefined ? ' [' + op.live_commission_pct + '% comm]' : '';
            opt.textContent = op.name + commStr;
            oSel.appendChild(opt);
        });
        oSel.disabled = false;
    } catch (e) {
        status.className = 'alert alert-danger small py-2 mb-3';
        status.textContent = 'Failed to load operators: ' + e.message;
    }
}

async function admFetchProducts() {
    const country = document.getElementById('admCountrySelect').value;
    const op = document.getElementById('admOperatorSelect').value;
    const tbody = document.getElementById('admPackagesBody');
    if (!country || !op) return;
    tbody.innerHTML = '<tr><td colspan="3" class="text-center text-muted py-4 small">Loading live packages...</td></tr>';
    try {
        const res = await fetch('ajax-global-airtime.php?action=products&provider=' + encodeURIComponent(admProvider) + '&country=' + encodeURIComponent(country) + '&operator=' + encodeURIComponent(op));
        const data = await res.json();
        if (!data.ok || !data.packages || !data.packages.length) {
            tbody.innerHTML = '<tr><td colspan="3" class="text-center text-warning py-4 small">' + (data.error || 'No packages found') + '</td></tr>';
            return;
        }
        tbody.innerHTML = '';
        data.packages.slice(0, 25).forEach(pkg => {
            const q = pkg.quote || {};
            const tr = document.createElement('tr');
            tr.innerHTML = '<td class="small"><div class="fw-semibold">' + pkg.name + '</div><div class="text-muted" style="font-size:.7rem;">Cost: ₦' + Number(q.provider_cost_ngn || 0).toLocaleString() + '</div></td>'
                + '<td class="small fw-bold text-primary">₦' + Number(q.personal_ngn || 0).toLocaleString() + '<div class="text-success fw-normal" style="font-size:.7rem;">' + Number(q.personal_discount_pct || 0) + '% off</div></td>'
                + '<td class="small fw-bold text-dark">₦' + Number(q.business_ngn || 0).toLocaleString() + '<div class="text-success fw-normal" style="font-size:.7rem;">' + Number(q.business_discount_pct || 0) + '% off</div></td>';
            tbody.appendChild(tr);
        });
    } catch (e) {
        tbody.innerHTML = '<tr><td colspan="3" class="text-center text-danger py-4 small">Error: ' + e.message + '</td></tr>';
    }
}

document.addEventListener('DOMContentLoaded', () => {
    toggleDiscountModeUI();
    updateSimPreview();
});
</script>

<?php bc_adm_foot(array("area" => "admin")); ?>
