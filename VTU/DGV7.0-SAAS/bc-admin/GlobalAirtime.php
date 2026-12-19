<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-admin-config.php");
include_once(__DIR__ . "/../func/bc-intl-airtime.php");
include_once(__DIR__ . "/../func/bc-pricing-notifications.php");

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
    $exists_q = mysqli_query($connection_server, "SELECT id, status FROM sas_service_control WHERE vendor_id='$vid' AND service_name='intl_airtime' LIMIT 1");
    $prev_status = 1;
    if ($exists_q && mysqli_num_rows($exists_q) > 0) {
        $prev_row = mysqli_fetch_assoc($exists_q);
        $prev_status = (int)($prev_row['status'] ?? 1);
        mysqli_query($connection_server, "UPDATE sas_service_control SET status='$new_status' WHERE vendor_id='$vid' AND service_name='intl_airtime'");
    } else {
        mysqli_query($connection_server, "INSERT INTO sas_service_control (vendor_id, service_name, status) VALUES ('$vid', 'intl_airtime', '$new_status')");
    }
    $_SESSION['product_purchase_response'] = $new_status === 1
        ? 'Global Airtime (International Top-Up) enabled for users.'
        : 'Global Airtime disabled for users.';
    if ($prev_status !== $new_status) {
        bc_pricing_notify_status($connection_server, $vid, 'intl_airtime', 'Global Airtime (International Top-Up)', ($new_status === 1));
    }
    header('Location: GlobalAirtime.php');
    exit();
}

// 2. Save Active Provider Route & Global FX Rate
if (isset($_POST['save_global_airtime_route'])) {
    $chosen = strtolower(trim((string)($_POST['active_provider'] ?? 'vtpass')));
    $usd_ngn = max(100.0, (float)($_POST['usd_ngn_rate'] ?? 1650));
    $use_live_fx = !empty($_POST['use_live_fx']) ? '1' : '0';

    $old_usd_ngn = (float)bc_intl_airtime_get_setting($connection_server, $vid, 'intl_airtime_usd_ngn_rate', '1650');
    $old_live_fx = bc_intl_airtime_get_setting($connection_server, $vid, 'intl_airtime_use_live_fx', '0') === '1' ? 'Live FX' : 'Manual FX';

    $ok1 = bc_intl_airtime_set_active_provider($connection_server, $vid, $chosen);
    $ok2 = bc_intl_airtime_set_setting($connection_server, $vid, 'intl_airtime_usd_ngn_rate', (string)$usd_ngn);
    $ok3 = bc_intl_airtime_set_setting($connection_server, $vid, 'intl_airtime_use_live_fx', $use_live_fx);
    bc_intl_airtime_clear_cache();

    $p_name = $providers[$chosen]['name'] ?? strtoupper($chosen);
    if ($ok1 && $ok2 && $ok3) {
        $_SESSION['product_purchase_response'] = "Active Global Airtime route switched to {$p_name}. Catalog cache refreshed.";
        $fx_changes = [];
        if ($use_live_fx === '0' && abs($usd_ngn - $old_usd_ngn) >= 0.01) {
            $fx_changes[] = [
                'label' => 'Global Airtime USD/NGN Exchange Rate',
                'old' => bc_pricing_fmt_ngn($old_usd_ngn),
                'new' => bc_pricing_fmt_ngn($usd_ngn),
                'favorable' => ($usd_ngn < $old_usd_ngn),
            ];
        }
        $new_live_fx_lbl = ($use_live_fx === '1') ? 'Live FX' : 'Manual FX';
        if ($new_live_fx_lbl !== $old_live_fx) {
            $fx_changes[] = [
                'label' => 'FX Pricing Mode',
                'old' => $old_live_fx,
                'new' => $new_live_fx_lbl,
                'favorable' => true,
            ];
        }
        if (!empty($fx_changes)) {
            bc_pricing_notify_changes($connection_server, $vid, 'intl_airtime', $fx_changes, "Global Airtime ({$p_name})");
        }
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
        $old_cfg = bc_intl_airtime_get_provider_config($connection_server, $vid, $slug);
        $saved = bc_intl_airtime_save_provider_config($connection_server, $vid, $slug, $_POST);
        bc_intl_airtime_clear_cache();
        if ($saved) {
            $_SESSION['product_purchase_response'] = $providers[$slug]['name'] . ' credentials & pricing rules saved.';
            $new_cfg = bc_intl_airtime_get_provider_config($connection_server, $vid, $slug);
            $p_label = $providers[$slug]['name'] ?? ucfirst($slug);
            $cfg_changes = [];
            $fields = [
                'personal_discount_pct' => 'Personal Tier Discount / Markup',
                'business_discount_pct' => 'Business Tier Discount / Markup',
                'personal_keep_pct' => 'Personal Margin Share',
                'business_keep_pct' => 'Business Margin Share',
                'fx_buffer_pct' => 'FX Buffer Fee',
            ];
            foreach ($fields as $fk => $flabel) {
                $ov = (float)($old_cfg[$fk] ?? 0);
                $nv = (float)($new_cfg[$fk] ?? 0);
                if (abs($nv - $ov) >= 0.005) {
                    $cfg_changes[] = [
                        'label' => $p_label . ' — ' . $flabel,
                        'old' => bc_pricing_fmt_pct($ov),
                        'new' => bc_pricing_fmt_pct($nv),
                        'favorable' => false,
                    ];
                }
            }
            if (($old_cfg['discount_mode'] ?? '') !== ($new_cfg['discount_mode'] ?? '')) {
                $cfg_changes[] = [
                    'label' => $p_label . ' — Pricing Mode',
                    'old' => ucwords(str_replace('_', ' ', (string)($old_cfg['discount_mode'] ?? 'fixed'))),
                    'new' => ucwords(str_replace('_', ' ', (string)($new_cfg['discount_mode'] ?? 'fixed'))),
                    'favorable' => false,
                ];
            }
            if (!empty($cfg_changes)) {
                bc_pricing_notify_changes($connection_server, $vid, 'intl_airtime', $cfg_changes, "Global Airtime ({$p_label})");
            }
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
$installed_catalog = bc_intl_airtime_get_installed_catalog($connection_server, $vid, $selected_tab);
$active_bg_job = bc_intl_airtime_job_public_view(bc_intl_airtime_job_get($connection_server, $vid, $selected_tab));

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
.ga-checklist-box{border:1px solid #e2e8f0;border-radius:12px;background:#fff;max-height:200px;overflow-y:auto;padding:.35rem}
.ga-check-row{display:flex;align-items:center;justify-content:space-between;gap:.5rem;padding:.35rem .5rem;border-radius:8px;font-size:.82rem;transition:background .12s ease}
.ga-check-row:hover{background:#f8fafc}
.ga-check-label{display:flex;align-items:center;gap:.45rem;cursor:pointer;flex:1;min-width:0;margin:0}
.ga-check-label span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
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

        <!-- Automated Live Catalog Fetcher & Bulk Installer -->
        <div class="col-lg-5">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span><i class="bi bi-cloud-download me-2 text-primary"></i>Live Catalog Auto-Fetcher</span>
                    <button type="button" class="btn btn-sm btn-primary" onclick="admFetchCountries(true)">
                        <i class="bi bi-arrow-clockwise me-1"></i>Fetch Now
                    </button>
                </div>
                <div class="card-body p-4">
                    <p class="small text-muted mb-2">
                        Fetch countries and network operators from <strong><?php echo htmlspecialchars($sel_meta['name'], ENT_QUOTES, 'UTF-8'); ?></strong>, select single, multiple, or all items, and install them all at once.
                    </p>

                    <div class="p-2 px-3 rounded-3 border bg-light d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3 small">
                        <div>
                            <span class="fw-bold text-dark">Installed Catalog:</span>
                            <span id="admInstalledBadge" class="badge <?php echo !empty($installed_catalog['installed']) ? 'bg-success' : 'bg-secondary'; ?> ms-1">
                                <?php if (!empty($installed_catalog['installed'])): ?>
                                    <?php echo (int)$installed_catalog['country_count']; ?> Countries · <?php echo (int)$installed_catalog['operator_count']; ?> Operators
                                <?php else: ?>
                                    All Live (Unfiltered)
                                <?php endif; ?>
                            </span>
                        </div>
                        <button type="button" id="admUninstallBtn" class="btn btn-outline-danger btn-sm py-0 px-2" style="<?php echo !empty($installed_catalog['installed']) ? '' : 'display:none;'; ?>" onclick="admUninstallCatalog()">
                            Reset to All Live
                        </button>
                    </div>

                    <div id="admFetchStatus" class="alert alert-light border small py-2 mb-3">
                        Click <strong>Fetch Now</strong> to pull live catalog data from <?php echo htmlspecialchars($sel_meta['short_name'], ENT_QUOTES, 'UTF-8'); ?>.
                    </div>

                    <div id="admBulkProgressWrap" class="mb-3 p-2 px-3 rounded-3 border bg-light" style="display:none;">
                        <div class="d-flex justify-content-between align-items-center small text-dark fw-semibold mb-1">
                            <span id="admBulkProgressText">Installing in background...</span>
                            <div class="d-flex align-items-center gap-2">
                                <span id="admBulkProgressPct">0%</span>
                                <button type="button" id="admCancelBgJobBtn" class="btn btn-outline-danger btn-sm py-0 px-2" style="display:none;font-size:.7rem;" onclick="admCancelBackgroundJob()">Stop</button>
                            </div>
                        </div>
                        <div class="progress" style="height:7px;">
                            <div id="admBulkProgressBar" class="progress-bar progress-bar-striped progress-bar-animated bg-success" style="width:0%"></div>
                        </div>
                    </div>

                    <!-- 1. Countries Multi-Select -->
                    <div class="mb-3">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-1">
                            <label class="form-label small fw-bold text-uppercase mb-0">
                                1. Countries (<span id="admCountrySelCount">0</span>/<span id="admCountryCount">0</span>)
                            </label>
                            <div class="btn-group btn-group-sm" role="group">
                                <button type="button" class="btn btn-outline-primary py-0 px-2" onclick="admSelectCountries('all')" id="admBtnCountryAll" disabled>All</button>
                                <button type="button" class="btn btn-outline-secondary py-0 px-2" onclick="admSelectCountries('installed')" id="admBtnCountryInst" disabled>Installed</button>
                                <button type="button" class="btn btn-outline-secondary py-0 px-2" onclick="admSelectCountries('none')" id="admBtnCountryNone" disabled>None</button>
                            </div>
                        </div>
                        <input type="text" id="admCountrySearch" class="form-control form-control-sm mb-2" placeholder="Filter countries (name, ISO, prefix)..." oninput="admRenderCountries()" disabled>
                        <div id="admCountryList" class="ga-checklist-box mb-2">
                            <div class="text-center text-muted py-3 small">-- Click Fetch Now to load countries --</div>
                        </div>
                        <button type="button" id="admLoadOpsBtn" class="btn btn-outline-primary btn-sm w-100" onclick="admFetchOperatorsForSelected()" disabled>
                            <i class="bi bi-diagram-3 me-1"></i>Load Network Operators for Selected Countries
                        </button>
                    </div>

                    <!-- 2. Network Operators Multi-Select -->
                    <div class="mb-3">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-1 mb-1">
                            <label class="form-label small fw-bold text-uppercase mb-0">
                                2. Network Operators (<span id="admOperatorSelCount">0</span>/<span id="admOperatorCount">0</span>)
                            </label>
                            <div class="btn-group btn-group-sm" role="group">
                                <button type="button" class="btn btn-outline-primary py-0 px-2" onclick="admSelectOperators('all')" id="admBtnOpAll" disabled>All</button>
                                <button type="button" class="btn btn-outline-secondary py-0 px-2" onclick="admSelectOperators('none')" id="admBtnOpNone" disabled>None</button>
                            </div>
                        </div>
                        <input type="text" id="admOperatorSearch" class="form-control form-control-sm mb-2" placeholder="Filter operators or country code..." oninput="admRenderOperators()" disabled>
                        <div id="admOperatorList" class="ga-checklist-box mb-2">
                            <div class="text-center text-muted py-3 small">-- Select countries &amp; load operators --</div>
                        </div>
                        <button type="button" id="admInstallAllBtn" class="btn btn-success w-100 py-2" onclick="admInstallCatalog()" disabled>
                            <i class="bi bi-box-arrow-in-down me-1"></i>Install Selected Countries &amp; Operators (Fast Background)
                        </button>
                    </div>

                    <!-- 3. Live Package Preview -->
                    <div class="small fw-bold text-uppercase mb-2">3. Live Packages &amp; Tier Quotes <span id="admPreviewLabel" class="text-muted fw-normal"></span></div>
                    <div class="table-responsive border rounded-3" style="max-height:220px;overflow:auto;">
                        <table class="table table-sm table-hover mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Package</th>
                                    <th>Personal</th>
                                    <th>Business</th>
                                </tr>
                            </thead>
                            <tbody id="admPackagesBody">
                                <tr><td colspan="3" class="text-center text-muted py-4 small">Click <strong>Preview</strong> on any operator to inspect live rates.</td></tr>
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
var admInstalledCountries = <?php echo json_encode(array_keys($installed_catalog['countries'] ?? [])); ?>;
var admInstalledOpsByCountry = <?php echo json_encode(!empty($installed_catalog['operators']) ? $installed_catalog['operators'] : new stdClass()); ?>;
var admActiveBgJob = <?php echo json_encode($active_bg_job); ?>;
var admAllCountries = [];
var admSelectedCountrySet = new Set();
var admLoadedOpsByCountry = {};
var admSelectedOpSet = new Set();
var admBgLoopRunning = false;

async function admFetchJson(url, options) {
    var res = await fetch(url, Object.assign({ credentials: 'same-origin' }, options || {}));
    var raw = await res.text();
    var trimmed = (raw || '').trim();
    if (!trimmed) {
        return { ok: false, httpStatus: res.status, nonJson: true, error: 'Empty server response (HTTP ' + res.status + ').' };
    }
    try {
        var parsed = JSON.parse(trimmed);
        if (parsed && typeof parsed === 'object') {
            parsed.httpStatus = res.status;
            return parsed;
        }
        return { ok: false, httpStatus: res.status, nonJson: true, error: 'Unexpected response format.' };
    } catch (e) {
        var lower = trimmed.toLowerCase();
        var isLogin = lower.indexOf('/bc-admin/login') !== -1 || lower.indexOf('sign in') !== -1;
        return {
            ok: false,
            httpStatus: res.status,
            nonJson: true,
            auth_expired: isLogin || res.status === 401,
            error: isLogin
                ? 'Admin session expired. Please refresh and sign in again.'
                : 'Server returned HTML instead of JSON (HTTP ' + res.status + ', likely a proxy/timeout limit).'
        };
    }
}

function admOpCompositeKey(cc, opId) {
    return String(cc).toUpperCase() + '::' + String(opId);
}

function admSetProgress(visible, pct, text, showCancel) {
    var wrap = document.getElementById('admBulkProgressWrap');
    var bar = document.getElementById('admBulkProgressBar');
    var txt = document.getElementById('admBulkProgressText');
    var pctEl = document.getElementById('admBulkProgressPct');
    var cancelBtn = document.getElementById('admCancelBgJobBtn');
    if (!wrap) return;
    wrap.style.display = visible ? '' : 'none';
    if (bar) bar.style.width = Math.max(0, Math.min(100, pct)) + '%';
    if (txt) txt.textContent = text || '';
    if (pctEl) pctEl.textContent = Math.round(pct) + '%';
    if (cancelBtn) cancelBtn.style.display = showCancel ? '' : 'none';
}

function admUpdateCounts() {
    var cCountEl = document.getElementById('admCountryCount');
    var cSelEl = document.getElementById('admCountrySelCount');
    var oCountEl = document.getElementById('admOperatorCount');
    var oSelEl = document.getElementById('admOperatorSelCount');
    var totalOps = 0;
    Object.keys(admLoadedOpsByCountry).forEach(function (cc) {
        totalOps += (admLoadedOpsByCountry[cc] || []).length;
    });
    if (cCountEl) cCountEl.textContent = String(admAllCountries.length);
    if (cSelEl) cSelEl.textContent = String(admSelectedCountrySet.size);
    if (oCountEl) oCountEl.textContent = String(totalOps);
    if (oSelEl) oSelEl.textContent = String(admSelectedOpSet.size);

    var loadOpsBtn = document.getElementById('admLoadOpsBtn');
    var installBtn = document.getElementById('admInstallAllBtn');
    if (loadOpsBtn) loadOpsBtn.disabled = admSelectedCountrySet.size === 0;
    if (installBtn) installBtn.disabled = admSelectedCountrySet.size === 0;
}

function admRenderCountries() {
    var listEl = document.getElementById('admCountryList');
    var q = (document.getElementById('admCountrySearch') ? document.getElementById('admCountrySearch').value : '').trim().toLowerCase();
    if (!listEl) return;
    if (!admAllCountries.length) {
        listEl.innerHTML = '<div class="text-center text-muted py-3 small">-- Click Fetch Now to load countries --</div>';
        admUpdateCounts();
        return;
    }
    var instSet = new Set(admInstalledCountries || []);
    var filtered = admAllCountries.filter(function (c) {
        if (!q) return true;
        var hay = ((c.name || '') + ' ' + (c.code || '') + ' ' + (c.prefix || '')).toLowerCase();
        return hay.indexOf(q) !== -1;
    });
    listEl.innerHTML = '';
    if (!filtered.length) {
        listEl.innerHTML = '<div class="text-center text-muted py-3 small">No matching countries.</div>';
        admUpdateCounts();
        return;
    }
    var maxRender = 150;
    var slice = filtered.slice(0, maxRender);
    slice.forEach(function (c) {
        var row = document.createElement('div');
        row.className = 'ga-check-row';
        var label = document.createElement('label');
        label.className = 'ga-check-label';
        var cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.className = 'form-check-input mt-0';
        cb.checked = admSelectedCountrySet.has(c.code);
        cb.addEventListener('change', function () {
            if (cb.checked) {
                admSelectedCountrySet.add(c.code);
            } else {
                admSelectedCountrySet.delete(c.code);
            }
            admUpdateCounts();
        });
        var span = document.createElement('span');
        span.textContent = (c.emoji ? c.emoji + ' ' : '') + (c.name || c.code) + (c.prefix ? ' (+' + c.prefix + ')' : '') + ' [' + c.code + ']';
        label.appendChild(cb);
        label.appendChild(span);
        row.appendChild(label);
        if (instSet.has(c.code)) {
            var badge = document.createElement('span');
            badge.className = 'badge bg-success bg-opacity-10 text-success';
            badge.style.fontSize = '.65rem';
            badge.textContent = 'Installed';
            row.appendChild(badge);
        }
        listEl.appendChild(row);
    });
    if (filtered.length > maxRender) {
        var moreEl = document.createElement('div');
        moreEl.className = 'text-center text-muted py-1 small';
        moreEl.textContent = 'Showing first ' + maxRender + ' of ' + filtered.length + ' countries (use filter above to narrow; Select All still includes all ' + filtered.length + ').';
        listEl.appendChild(moreEl);
    }
    admUpdateCounts();
}

function admSelectCountries(mode) {
    var q = (document.getElementById('admCountrySearch') ? document.getElementById('admCountrySearch').value : '').trim().toLowerCase();
    var targetList = admAllCountries.filter(function (c) {
        if (!q) return true;
        var hay = ((c.name || '') + ' ' + (c.code || '') + ' ' + (c.prefix || '')).toLowerCase();
        return hay.indexOf(q) !== -1;
    });
    if (mode === 'all') {
        targetList.forEach(function (c) { admSelectedCountrySet.add(c.code); });
    } else if (mode === 'none') {
        if (q) {
            targetList.forEach(function (c) { admSelectedCountrySet.delete(c.code); });
        } else {
            admSelectedCountrySet.clear();
        }
    } else if (mode === 'installed') {
        admSelectedCountrySet.clear();
        var instSet = new Set(admInstalledCountries || []);
        admAllCountries.forEach(function (c) {
            if (instSet.has(c.code)) admSelectedCountrySet.add(c.code);
        });
    }
    admRenderCountries();
}

function admRenderOperators() {
    var listEl = document.getElementById('admOperatorList');
    var q = (document.getElementById('admOperatorSearch') ? document.getElementById('admOperatorSearch').value : '').trim().toLowerCase();
    if (!listEl) return;
    var entries = [];
    Object.keys(admLoadedOpsByCountry).sort().forEach(function (cc) {
        (admLoadedOpsByCountry[cc] || []).forEach(function (op) {
            entries.push({ cc: cc, op: op });
        });
    });
    if (!entries.length) {
        listEl.innerHTML = '<div class="text-center text-muted py-3 small">-- Select countries &amp; load operators --</div>';
        admUpdateCounts();
        return;
    }
    var filtered = entries.filter(function (item) {
        if (!q) return true;
        var hay = (item.cc + ' ' + (item.op.name || '') + ' ' + (item.op.product_type_name || '')).toLowerCase();
        return hay.indexOf(q) !== -1;
    });
    listEl.innerHTML = '';
    if (!filtered.length) {
        listEl.innerHTML = '<div class="text-center text-muted py-3 small">No matching operators.</div>';
        admUpdateCounts();
        return;
    }
    var maxRender = 150;
    var slice = filtered.slice(0, maxRender);
    slice.forEach(function (item) {
        var cc = item.cc;
        var op = item.op;
        var key = admOpCompositeKey(cc, op.id);
        var row = document.createElement('div');
        row.className = 'ga-check-row';
        var label = document.createElement('label');
        label.className = 'ga-check-label';
        var cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.className = 'form-check-input mt-0';
        cb.checked = admSelectedOpSet.has(key);
        cb.addEventListener('change', function () {
            if (cb.checked) {
                admSelectedOpSet.add(key);
            } else {
                admSelectedOpSet.delete(key);
            }
            admUpdateCounts();
        });
        var span = document.createElement('span');
        var commStr = (op.live_commission_pct !== null && op.live_commission_pct !== undefined) ? ' [' + op.live_commission_pct + '%]' : '';
        span.textContent = '[' + cc + '] ' + (op.name || op.id) + commStr;
        label.appendChild(cb);
        label.appendChild(span);
        var prevBtn = document.createElement('button');
        prevBtn.type = 'button';
        prevBtn.className = 'btn btn-outline-secondary btn-sm py-0 px-2';
        prevBtn.style.fontSize = '.7rem';
        prevBtn.textContent = 'Preview';
        prevBtn.addEventListener('click', function () {
            admFetchProducts(cc, op.id, op.name || op.id);
        });
        row.appendChild(label);
        row.appendChild(prevBtn);
        listEl.appendChild(row);
    });
    if (filtered.length > maxRender) {
        var moreOpEl = document.createElement('div');
        moreOpEl.className = 'text-center text-muted py-1 small';
        moreOpEl.textContent = 'Showing first ' + maxRender + ' of ' + filtered.length + ' operators (use filter above to narrow; Select All still includes all ' + filtered.length + ').';
        listEl.appendChild(moreOpEl);
    }
    admUpdateCounts();
}

function admSelectOperators(mode) {
    var q = (document.getElementById('admOperatorSearch') ? document.getElementById('admOperatorSearch').value : '').trim().toLowerCase();
    var keys = [];
    Object.keys(admLoadedOpsByCountry).forEach(function (cc) {
        (admLoadedOpsByCountry[cc] || []).forEach(function (op) {
            if (q) {
                var hay = (cc + ' ' + (op.name || '') + ' ' + (op.product_type_name || '')).toLowerCase();
                if (hay.indexOf(q) === -1) return;
            }
            keys.push(admOpCompositeKey(cc, op.id));
        });
    });
    if (mode === 'all') {
        keys.forEach(function (k) { admSelectedOpSet.add(k); });
    } else if (mode === 'none') {
        if (q) {
            keys.forEach(function (k) { admSelectedOpSet.delete(k); });
        } else {
            admSelectedOpSet.clear();
        }
    }
    admRenderOperators();
}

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
        var data = await admFetchJson('ajax-global-airtime.php?action=live_fx' + (forceRefresh ? '&refresh=1' : ''));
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
    var status = document.getElementById('admFetchStatus');
    status.className = 'alert alert-info small py-2 mb-3';
    status.textContent = 'Connecting to ' + admProvider.toUpperCase() + ' API...';
    try {
        var data = await admFetchJson('ajax-global-airtime.php?action=countries&provider=' + encodeURIComponent(admProvider) + (refresh ? '&refresh=1' : ''));
        if (!data.ok || !data.countries || !data.countries.length) {
            status.className = 'alert alert-warning small py-2 mb-3';
            status.textContent = data.error || 'No countries returned.';
            return;
        }
        admAllCountries = data.countries;
        if (refresh) {
            admLoadedOpsByCountry = {};
            admSelectedOpSet.clear();
            admRenderOperators();
        }
        if (admInstalledCountries && admInstalledCountries.length) {
            admInstalledCountries.forEach(function (cc) {
                if (admAllCountries.some(function (c) { return c.code === cc; })) {
                    admSelectedCountrySet.add(cc);
                }
            });
        }
        ['admCountrySearch', 'admBtnCountryAll', 'admBtnCountryInst', 'admBtnCountryNone'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) el.disabled = false;
        });
        admRenderCountries();
        status.className = 'alert alert-success small py-2 mb-3';
        status.textContent = 'Loaded ' + data.countries.length + ' countries from ' + admProvider.toUpperCase() + '. Select single, multiple, or all countries below.';
    } catch (e) {
        status.className = 'alert alert-danger small py-2 mb-3';
        status.textContent = 'Failed to fetch countries: ' + e.message;
    }
}

async function admBatchLoadOperators(countryCodes) {
    var status = document.getElementById('admFetchStatus');
    var batchSize = 10;
    var loadedOpsCount = 0;
    var failedCountries = [];
    var idx = 0;
    while (idx < countryCodes.length) {
        var chunk = countryCodes.slice(idx, idx + batchSize);
        var pct = Math.round((idx / countryCodes.length) * 100);
        admSetProgress(true, pct, 'Loading operators (' + idx + '/' + countryCodes.length + ' countries)...', false);
        var data = await admFetchJson('ajax-global-airtime.php?action=bulk_operators&provider=' + encodeURIComponent(admProvider), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ provider: admProvider, countries: chunk })
        });
        if (data && data.auth_expired) {
            throw new Error(data.error || 'Admin session expired.');
        }
        if (data && data.nonJson) {
            if (batchSize > 1) {
                batchSize = Math.max(1, Math.floor(batchSize / 2));
                continue;
            }
            chunk.forEach(function (cc) {
                admLoadedOpsByCountry[cc] = [];
                failedCountries.push(cc);
            });
            idx += chunk.length;
            continue;
        }
        if (data && data.results) {
            chunk.forEach(function (cc) {
                var r = data.results[cc];
                if (r && r.ok && Array.isArray(r.operators)) {
                    admLoadedOpsByCountry[cc] = r.operators;
                    loadedOpsCount += r.operators.length;
                    var preInstalled = admInstalledOpsByCountry && Array.isArray(admInstalledOpsByCountry[cc]) ? admInstalledOpsByCountry[cc] : null;
                    var instOpIds = preInstalled ? new Set(preInstalled.map(function (o) { return String(o.id); })) : null;
                    r.operators.forEach(function (op) {
                        var k = admOpCompositeKey(cc, op.id);
                        if (!instOpIds || instOpIds.has(String(op.id))) {
                            admSelectedOpSet.add(k);
                        }
                    });
                } else {
                    admLoadedOpsByCountry[cc] = [];
                    failedCountries.push(cc);
                }
            });
        } else {
            chunk.forEach(function (cc) {
                admLoadedOpsByCountry[cc] = [];
                failedCountries.push(cc);
            });
        }
        idx += chunk.length;
        // Yield briefly to keep UI responsive when loading 150+ countries
        await new Promise(function (resolve) { setTimeout(resolve, 25); });
    }
    admSetProgress(true, 100, 'Finished loading operators for ' + countryCodes.length + ' countries.', false);
    setTimeout(function () { admSetProgress(false, 0, '', false); }, 1200);
    ['admOperatorSearch', 'admBtnOpAll', 'admBtnOpNone'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) el.disabled = false;
    });
    admRenderOperators();
    return { loadedOpsCount: loadedOpsCount, failedCountries: failedCountries, statusEl: status };
}

async function admFetchOperatorsForSelected() {
    var selected = Array.from(admSelectedCountrySet);
    var status = document.getElementById('admFetchStatus');
    if (!selected.length) {
        status.className = 'alert alert-warning small py-2 mb-3';
        status.textContent = 'Select at least one country first.';
        return;
    }
    var loadBtn = document.getElementById('admLoadOpsBtn');
    if (loadBtn) loadBtn.disabled = true;
    status.className = 'alert alert-info small py-2 mb-3';
    status.textContent = 'Fetching network operators in parallel for ' + selected.length + ' selected countr' + (selected.length === 1 ? 'y' : 'ies') + '...';
    try {
        var out = await admBatchLoadOperators(selected);
        var totalOps = 0;
        selected.forEach(function (cc) {
            totalOps += (admLoadedOpsByCountry[cc] || []).length;
        });
        status.className = out.failedCountries.length && totalOps === 0 ? 'alert alert-warning small py-2 mb-3' : 'alert alert-success small py-2 mb-3';
        status.textContent = 'Loaded ' + totalOps + ' network operators across ' + selected.length + ' countr' + (selected.length === 1 ? 'y' : 'ies') + (out.failedCountries.length ? ' (' + out.failedCountries.length + ' had no operators).' : '.');
        if (selected.length === 1 && admLoadedOpsByCountry[selected[0]] && admLoadedOpsByCountry[selected[0]].length) {
            var firstOp = admLoadedOpsByCountry[selected[0]][0];
            admFetchProducts(selected[0], firstOp.id, firstOp.name || firstOp.id);
        }
    } catch (e) {
        admSetProgress(false, 0, '', false);
        status.className = 'alert alert-danger small py-2 mb-3';
        status.textContent = 'Failed to load operators: ' + e.message;
    } finally {
        admUpdateCounts();
    }
}

function admApplyJobUpdateUI(job) {
    var status = document.getElementById('admFetchStatus');
    if (!job || !job.exists) return;
    if (job.status === 'running') {
        admSetProgress(
            true,
            job.pct || 0,
            'Background install: ' + job.processed_countries + '/' + job.total_countries + ' countries (' + job.operator_count + ' operators synced)...',
            true
        );
        if (status) {
            status.className = 'alert alert-info small py-2 mb-3';
            status.textContent = 'Installing in the background (' + job.processed_countries + '/' + job.total_countries + ' countries). You can keep using the dashboard while this completes.';
        }
    } else if (job.status === 'completed') {
        admSetProgress(true, 100, 'Background install complete (' + job.ok_countries + ' active countries · ' + job.operator_count + ' operators).', false);
        setTimeout(function () { admSetProgress(false, 0, '', false); }, 2500);
        var badge = document.getElementById('admInstalledBadge');
        var resetBtn = document.getElementById('admUninstallBtn');
        if (badge) {
            badge.className = 'badge bg-success ms-1';
            badge.textContent = job.total_countries + ' Countries · ' + job.operator_count + ' Operators';
        }
        if (resetBtn) resetBtn.style.display = '';
        if (status) {
            status.className = 'alert alert-success small py-2 mb-3';
            status.textContent = 'Installed ' + job.total_countries + ' countries & ' + job.operator_count + ' network operators for ' + admProvider.toUpperCase() + '!';
        }
    } else if (job.status === 'cancelled') {
        admSetProgress(false, 0, '', false);
        if (status) {
            status.className = 'alert alert-warning small py-2 mb-3';
            status.textContent = 'Background installation stopped at ' + job.processed_countries + '/' + job.total_countries + ' countries.';
        }
    } else if (job.status === 'error') {
        admSetProgress(false, 0, '', false);
        if (status) {
            status.className = 'alert alert-danger small py-2 mb-3';
            status.textContent = 'Background install error: ' + (job.last_error || 'Unknown error');
        }
    }
}

async function admRunBackgroundJobLoop() {
    if (admBgLoopRunning) return;
    admBgLoopRunning = true;
    var batchSize = 10;
    try {
        while (admBgLoopRunning) {
            var data = await admFetchJson('ajax-global-airtime.php?action=job_step&provider=' + encodeURIComponent(admProvider) + '&batch_size=' + batchSize, {
                method: 'POST'
            });
            if (data && data.auth_expired) {
                admApplyJobUpdateUI({ exists: true, status: 'error', last_error: data.error });
                break;
            }
            if (data && data.nonJson) {
                if (batchSize > 1) {
                    batchSize = Math.max(1, Math.floor(batchSize / 2));
                    continue;
                }
                admApplyJobUpdateUI({ exists: true, status: 'error', last_error: data.error });
                break;
            }
            if (!data || !data.ok) {
                admApplyJobUpdateUI({ exists: true, status: 'error', last_error: (data && data.error) || 'Step failed.' });
                break;
            }
            admApplyJobUpdateUI(data);
            if (data.status !== 'running') {
                if (data.status === 'completed') {
                    var summary = await admFetchJson('ajax-global-airtime.php?action=installed_summary&provider=' + encodeURIComponent(admProvider));
                    if (summary && summary.ok && Array.isArray(summary.countries)) {
                        admInstalledCountries = summary.countries;
                        admInstalledOpsByCountry = summary.operators || {};
                        admRenderCountries();
                    }
                }
                break;
            }
            await new Promise(function (resolve) { setTimeout(resolve, 60); });
        }
    } finally {
        admBgLoopRunning = false;
        admUpdateCounts();
    }
}

async function admCancelBackgroundJob() {
    admBgLoopRunning = false;
    var data = await admFetchJson('ajax-global-airtime.php?action=cancel_install_job&provider=' + encodeURIComponent(admProvider), { method: 'POST' });
    admApplyJobUpdateUI(data);
}

async function admInstallCatalog() {
    var status = document.getElementById('admFetchStatus');
    var btn = document.getElementById('admInstallAllBtn');
    var selectedCountries = Array.from(admSelectedCountrySet);
    if (!selectedCountries.length) {
        status.className = 'alert alert-warning small py-2 mb-3';
        status.textContent = 'Select at least one country before installing.';
        return;
    }
    if (btn) btn.disabled = true;
    try {
        var countriesPayload = admAllCountries.filter(function (c) {
            return admSelectedCountrySet.has(c.code);
        });
        var preloadedOps = {};
        countriesPayload.forEach(function (c) {
            var cc = c.code;
            if (Object.prototype.hasOwnProperty.call(admLoadedOpsByCountry, cc)) {
                preloadedOps[cc] = (admLoadedOpsByCountry[cc] || []).filter(function (op) {
                    return admSelectedOpSet.has(admOpCompositeKey(cc, op.id));
                });
            }
        });

        status.className = 'alert alert-info small py-2 mb-3';
        status.textContent = 'Starting fast background install for ' + countriesPayload.length + ' countries...';
        admSetProgress(true, 5, 'Starting background install for ' + countriesPayload.length + ' countries...', true);

        var data = await admFetchJson('ajax-global-airtime.php?action=start_install_job&provider=' + encodeURIComponent(admProvider), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                provider: admProvider,
                countries: countriesPayload,
                operators: preloadedOps
            })
        });
        if (!data || !data.ok) {
            admSetProgress(false, 0, '', false);
            status.className = 'alert alert-danger small py-2 mb-3';
            status.textContent = (data && data.error) || 'Failed to start catalog installer.';
            return;
        }
        admApplyJobUpdateUI(data);
        if (data.status === 'running') {
            admRunBackgroundJobLoop();
        } else if (data.status === 'completed') {
            admInstalledCountries = countriesPayload.map(function (c) { return c.code; });
            admRenderCountries();
        }
    } catch (e) {
        admSetProgress(false, 0, '', false);
        status.className = 'alert alert-danger small py-2 mb-3';
        status.textContent = 'Install failed: ' + e.message;
    } finally {
        admUpdateCounts();
    }
}

async function admUninstallCatalog() {
    var status = document.getElementById('admFetchStatus');
    try {
        var data = await admFetchJson('ajax-global-airtime.php?action=uninstall_catalog&provider=' + encodeURIComponent(admProvider), { method: 'POST' });
        if (data && data.ok) {
            admInstalledCountries = [];
            admInstalledOpsByCountry = {};
            var badge = document.getElementById('admInstalledBadge');
            var resetBtn = document.getElementById('admUninstallBtn');
            if (badge) {
                badge.className = 'badge bg-secondary ms-1';
                badge.textContent = 'All Live (Unfiltered)';
            }
            if (resetBtn) resetBtn.style.display = 'none';
            admRenderCountries();
            status.className = 'alert alert-info small py-2 mb-3';
            status.textContent = 'Installed filter cleared — customer catalog now serves all live countries & operators.';
        }
    } catch (e) {
        status.className = 'alert alert-danger small py-2 mb-3';
        status.textContent = 'Reset failed: ' + e.message;
    }
}

async function admFetchProducts(country, op, opName) {
    var tbody = document.getElementById('admPackagesBody');
    var lbl = document.getElementById('admPreviewLabel');
    if (!country || !op) return;
    if (lbl) lbl.textContent = '— [' + country + '] ' + (opName || op);
    tbody.innerHTML = '<tr><td colspan="3" class="text-center text-muted py-4 small">Loading live packages...</td></tr>';
    try {
        var data = await admFetchJson('ajax-global-airtime.php?action=products&provider=' + encodeURIComponent(admProvider) + '&country=' + encodeURIComponent(country) + '&operator=' + encodeURIComponent(op));
        if (!data.ok || !data.packages || !data.packages.length) {
            tbody.innerHTML = '<tr><td colspan="3" class="text-center text-warning py-4 small">' + (data.error || 'No packages found') + '</td></tr>';
            return;
        }
        tbody.innerHTML = '';
        data.packages.slice(0, 25).forEach(function (pkg) {
            var q = pkg.quote || {};
            var tr = document.createElement('tr');
            var td1 = document.createElement('td');
            td1.className = 'small';
            var d1 = document.createElement('div');
            d1.className = 'fw-semibold';
            d1.textContent = pkg.name || '';
            var d2 = document.createElement('div');
            d2.className = 'text-muted';
            d2.style.fontSize = '.7rem';
            d2.textContent = 'Cost: ₦' + Number(q.provider_cost_ngn || 0).toLocaleString();
            td1.appendChild(d1);
            td1.appendChild(d2);

            var td2 = document.createElement('td');
            td2.className = 'small fw-bold text-primary';
            td2.textContent = '₦' + Number(q.personal_ngn || 0).toLocaleString();
            var s2 = document.createElement('div');
            s2.className = 'text-success fw-normal';
            s2.style.fontSize = '.7rem';
            s2.textContent = Number(q.personal_discount_pct || 0) + '% off';
            td2.appendChild(s2);

            var td3 = document.createElement('td');
            td3.className = 'small fw-bold text-dark';
            td3.textContent = '₦' + Number(q.business_ngn || 0).toLocaleString();
            var s3 = document.createElement('div');
            s3.className = 'text-success fw-normal';
            s3.style.fontSize = '.7rem';
            s3.textContent = Number(q.business_discount_pct || 0) + '% off';
            td3.appendChild(s3);

            tr.appendChild(td1);
            tr.appendChild(td2);
            tr.appendChild(td3);
            tbody.appendChild(tr);
        });
    } catch (e) {
        tbody.innerHTML = '<tr><td colspan="3" class="text-center text-danger py-4 small">Error: ' + e.message + '</td></tr>';
    }
}

document.addEventListener('DOMContentLoaded', () => {
    toggleDiscountModeUI();
    updateSimPreview();
    if (admActiveBgJob && admActiveBgJob.exists && admActiveBgJob.status === 'running') {
        admApplyJobUpdateUI(admActiveBgJob);
        admRunBackgroundJobLoop();
    }
});
</script>

<?php bc_adm_foot(array("area" => "admin")); ?>
