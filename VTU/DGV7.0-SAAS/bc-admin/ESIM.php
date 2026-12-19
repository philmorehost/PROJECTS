<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-admin-config.php");
include_once(__DIR__ . "/../func/bc-fintech-api-access.php");
include_once(__DIR__ . "/../func/bc-fintech-providers.php");
include_once(__DIR__ . "/../func/bc-fintech-platnova.php");
include_once(__DIR__ . "/../func/bc-fintech-services.php");
require_once __DIR__ . '/../func/bc-service-provider-routing.php';
require_once __DIR__ . '/../func/bc-paid-security.php';
include_once(__DIR__ . "/../func/bc-pricing-notifications.php");

$vid = (int)$get_logged_admin_details['id'];
bc_paid_otp_dispatch($get_logged_admin_details, 'admin', ['service_provider_route']);

if (isset($_POST['save-service-route'])) {
    $old_route = bc_service_route_provider($vid, 'esim');
    $_POST['route_service'] = 'esim';
    $error = bc_service_route_save($get_logged_admin_details, $_POST);
    if ($error === '') {
        $new_route = bc_service_route_provider($vid, 'esim');
        if ($old_route !== $new_route && ($old_route === '' || $new_route === '')) {
            bc_pricing_notify_status($connection_server, $vid, 'esim', 'Travel eSIM Service', ($new_route !== ''));
        }
    }
    $message = $error === '' ? 'eSIM request route saved. Existing orders are unchanged.' : $error;
    bc_paid_reply($error === '', $message);
    $_SESSION['product_purchase_response'] = $message;
    header('Location: ESIM.php');
    exit();
}

if (isset($_POST['toggle_esim_service'])) {
    $new_status = ((int)($_POST['status'] ?? 0) === 1) ? 1 : 0;
    mysqli_query($connection_server, "CREATE TABLE IF NOT EXISTS sas_service_control (
        id INT AUTO_INCREMENT PRIMARY KEY,
        vendor_id INT NOT NULL,
        service_name VARCHAR(50) NOT NULL,
        status TINYINT(1) DEFAULT 1,
        UNIQUE KEY vendor_service (vendor_id, service_name)
    )");
    $exists_q = mysqli_query($connection_server, "SELECT id, status FROM sas_service_control WHERE vendor_id='$vid' AND service_name='esim' LIMIT 1");
    $prev_status = null;
    if ($exists_q && mysqli_num_rows($exists_q) > 0) {
        $er = mysqli_fetch_assoc($exists_q);
        $prev_status = (int)$er['status'];
        mysqli_query($connection_server, "UPDATE sas_service_control SET status='$new_status' WHERE vendor_id='$vid' AND service_name='esim'");
    } else {
        mysqli_query($connection_server, "INSERT INTO sas_service_control (vendor_id, service_name, status) VALUES ('$vid', 'esim', '$new_status')");
    }
    if ($prev_status === null || $prev_status !== $new_status) {
        bc_pricing_notify_status($connection_server, $vid, 'esim', 'Travel eSIM Service', ($new_status === 1));
    }
    $_SESSION['product_purchase_response'] = $new_status === 1 ? 'Travel eSIM service enabled for users.' : 'Travel eSIM service disabled for users.';
    header('Location: ESIM.php');
    exit();
}

if (isset($_POST['save-esim-credentials'])) {
    $upsert_key = function ($gateway, $secret, $clear_requested = false) use ($connection_server, $vid) {
        $gateway_e = mysqli_real_escape_string($connection_server, $gateway);
        $existing = mysqli_query($connection_server, "SELECT vendor_id, secret_key FROM sas_payment_gateways WHERE vendor_id='$vid' && gateway_name='$gateway_e' LIMIT 1");
        $row = $existing ? mysqli_fetch_assoc($existing) : null;
        $secret = trim((string)$secret);
        if ($clear_requested) {
            $secret = '';
        } elseif ($secret === '' && $row) {
            $secret = (string)$row['secret_key'];
        }
        $secret_e = mysqli_real_escape_string($connection_server, $secret);
        $status = $secret !== '' ? 1 : 2;
        if ($row) {
            mysqli_query($connection_server, "UPDATE sas_payment_gateways SET secret_key='$secret_e', status='$status' WHERE vendor_id='$vid' && gateway_name='$gateway_e'");
        } else {
            mysqli_query($connection_server, "INSERT INTO sas_payment_gateways (vendor_id, gateway_name, public_key, secret_key, encrypt_key, percentage, status) VALUES ('$vid', '$gateway_e', '', '$secret_e', '', '0', '$status')");
        }
    };

    $notes = [];
    $upsert_key('oneglobal', $_POST['oneglobal_access_token'] ?? '', !empty($_POST['clear_oneglobal_token']));

    if (function_exists('bc_fintech_api_access') && !bc_fintech_api_access($vid, 'platnova')) {
        if (trim((string)($_POST['platnova_api_key'] ?? '')) !== '' || !empty($_POST['clear_platnova_key'])) {
            $notes[] = 'Platnova key was NOT updated: purchase Platnova API Access under Payment Gateways first.';
        }
    } else {
        $upsert_key('platnova', $_POST['platnova_api_key'] ?? '', !empty($_POST['clear_platnova_key']));
    }

    $_SESSION['product_purchase_response'] = 'Travel eSIM API credentials saved.' . ($notes ? ' ' . implode(' ', $notes) : '');
    header('Location: ESIM.php');
    exit();
}

$platnova_row = mysqli_fetch_assoc(mysqli_query($connection_server, "SELECT secret_key, status FROM sas_payment_gateways WHERE vendor_id='$vid' && gateway_name='platnova' LIMIT 1"));
$oneglobal_row = mysqli_fetch_assoc(mysqli_query($connection_server, "SELECT secret_key, status FROM sas_payment_gateways WHERE vendor_id='$vid' && gateway_name='oneglobal' LIMIT 1"));

$platnova_set = !empty($platnova_row['secret_key']);
$oneglobal_set = !empty($oneglobal_row['secret_key']);
$platnova_licensed = !function_exists('bc_fintech_api_access') || bc_fintech_api_access($vid, 'platnova');
$esim_route = bc_service_route_provider($vid, 'esim');
$esim_choices = bc_service_route_choices($vid, 'esim');

$esim_ctrl_q = mysqli_query($connection_server, "SELECT status FROM sas_service_control WHERE vendor_id='$vid' AND service_name='esim' LIMIT 1");
$esim_ctrl_row = $esim_ctrl_q ? mysqli_fetch_assoc($esim_ctrl_q) : null;
$esim_enabled = $esim_ctrl_row ? ((int)$esim_ctrl_row['status'] === 1) : (function_exists('isServiceEnabled') ? isServiceEnabled('esim', $vid) : true);

$esim_orders = [];
if (function_exists('bc_svc_ensure_schema') && bc_svc_ensure_schema()) {
    $q_orders = mysqli_query($connection_server, "SELECT * FROM sas_service_requests WHERE vendor_id='$vid' AND type='esim' ORDER BY id DESC LIMIT 50");
    if ($q_orders) {
        while ($orow = mysqli_fetch_assoc($q_orders)) {
            $esim_orders[] = $orow;
        }
    }
}

$platnova_plan_count = 0;
if ($platnova_set && $platnova_licensed && function_exists('bc_fintech_provider_configured') && bc_fintech_provider_configured($vid, 'platnova', 'esim_plans')['ready']) {
    $plans_res = bc_platnova_esim_plans($vid);
    if (!empty($plans_res['ok']) && is_array($plans_res['json'])) {
        $pdata = is_array($plans_res['json']['data'] ?? null) ? $plans_res['json']['data'] : $plans_res['json'];
        if (is_array($pdata)) {
            $platnova_plan_count = count($pdata);
        }
    }
}

include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Travel eSIM API Manager | " . ($get_all_super_admin_site_details["site_title"] ?? "Platform"), array("area" => "admin"));
?>
<style data-pkx="page-redesign">
.pk-app__wrap .card{border-radius:20px}
.pk-app__wrap .card-header{background:linear-gradient(135deg,color-mix(in srgb,var(--brand) 10%,var(--surface)),var(--surface));font-weight:800}
.pk-app__wrap .table thead th{letter-spacing:.04em;text-transform:uppercase;font-size:.72rem}
.pk-app__wrap .form-control,.pk-app__wrap .form-select{border-radius:12px}
.pk-app__wrap .btn{border-radius:12px;font-weight:700}
.pk-app__wrap .badge{border-radius:999px}
.pk-app__wrap .table td{vertical-align:middle}
</style>
<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "TRAVEL eSIM API MANAGER", "crumb" => "Home / API Manager / Travel eSIM")); ?>

    <section class="section dashboard">
        <?php if (function_exists('bc_adm_render_api_info_box')) bc_adm_render_api_info_box('esim'); ?>

        <div class="row g-4 mb-4">
            <div class="col-md-4">
                <div class="card shadow-sm border-0 rounded-4 h-100">
                    <div class="card-body p-4 d-flex flex-column justify-content-between">
                        <div>
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="small fw-bold text-uppercase text-muted">User Service Status</span>
                                <span class="badge <?php echo $esim_enabled ? 'bg-success' : 'bg-secondary'; ?>"><?php echo $esim_enabled ? 'Enabled' : 'Disabled'; ?></span>
                            </div>
                            <h5 class="fw-bold mb-1">Travel eSIM Visibility</h5>
                            <p class="small text-muted mb-3">Controls whether <code>/web/ESIM.php</code> is visible on the user dashboard and mobile catalogue.</p>
                        </div>
                        <form method="post" class="d-flex align-items-center justify-content-between border rounded-3 p-3 bg-light">
                            <span class="small fw-bold mb-0"><?php echo $esim_enabled ? 'Service is ON' : 'Service is OFF'; ?></span>
                            <input type="hidden" name="status" value="<?php echo $esim_enabled ? 0 : 1; ?>">
                            <input type="hidden" name="toggle_esim_service" value="1">
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input h4 mb-0 cursor-pointer" type="checkbox" role="switch" <?php echo $esim_enabled ? 'checked' : ''; ?> onchange="this.form.submit()">
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-md-4">
                <div class="card shadow-sm border-0 rounded-4 h-100">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="small fw-bold text-uppercase text-muted">Active Request Route</span>
                            <span class="badge <?php echo $esim_route !== '' ? 'bg-primary' : 'bg-warning text-dark'; ?>"><?php echo $esim_route !== '' ? strtoupper(htmlspecialchars($esim_route)) : 'Disabled'; ?></span>
                        </div>
                        <h5 class="fw-bold mb-1">eSIM Fulfilment Rail</h5>
                        <p class="small text-muted mb-3">Select which API route receives new eSIM orders (Platnova live plans or 1GLOBAL Connect).</p>
                        <form method="post" data-paid-save>
                            <input type="hidden" name="route_service" value="esim">
                            <div class="mb-2">
                                <select name="route_provider" class="form-select">
                                    <option value="">Disabled / unavailable</option>
                                    <?php foreach ($esim_choices as $slug => $label): ?>
                                        <option value="<?php echo htmlspecialchars($slug, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $esim_route === $slug ? 'selected' : ''; ?>><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php bc_paid_fields($get_logged_admin_details, 'service_provider_route'); ?>
                            <button type="submit" name="save-service-route" value="1" class="btn btn-primary w-100">Save eSIM Route</button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-md-4">
                <div class="card shadow-sm border-0 rounded-4 h-100">
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="small fw-bold text-uppercase text-muted">Provider Readiness</span>
                            <i class="bi bi-sim text-primary fs-5"></i>
                        </div>
                        <h5 class="fw-bold mb-3">Configured eSIM APIs</h5>
                        <div class="d-flex justify-content-between align-items-center py-2 border-bottom small">
                            <span><strong>1GLOBAL Connect</strong></span>
                            <span class="badge <?php echo $oneglobal_set ? 'bg-success' : 'bg-secondary'; ?>"><?php echo $oneglobal_set ? 'Token Saved' : 'Not Configured'; ?></span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center py-2 border-bottom small">
                            <span><strong>Platnova eSIM</strong></span>
                            <?php if (!$platnova_licensed): ?>
                                <a href="PaymentGateway.php#fintech-api-access" class="badge bg-warning text-dark text-decoration-none">License Required</a>
                            <?php else: ?>
                                <span class="badge <?php echo $platnova_set ? 'bg-success' : 'bg-secondary'; ?>"><?php echo $platnova_set ? 'Key Saved' : 'Not Configured'; ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex justify-content-between align-items-center pt-2 small">
                            <span><strong>Platnova Live Plans</strong></span>
                            <span class="fw-bold text-primary"><?php echo (int)$platnova_plan_count; ?> fetched</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <div class="col-lg-5">
                <div class="card shadow-sm border-0 rounded-4">
                    <div class="card-header bg-white border-0 py-3">
                        <h5 class="fw-bold mb-0 text-primary"><i class="bi bi-key me-2"></i>eSIM Provider API Keys</h5>
                    </div>
                    <div class="card-body p-4">
                        <p class="small text-muted mb-3">Leave any password input blank to preserve your currently saved token or API key. Check the clear option only when removing credentials.</p>
                        <form method="post">
                            <div class="p-3 border rounded-4 bg-light mb-3">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <label class="form-label fw-bold mb-0 small">1GLOBAL Connect Access Token (OAuth Bearer)</label>
                                    <span class="badge <?php echo $oneglobal_set ? 'bg-success' : 'bg-secondary'; ?>"><?php echo $oneglobal_set ? 'Saved' : 'Not set'; ?></span>
                                </div>
                                <input type="password" name="oneglobal_access_token" class="form-control mb-2" autocomplete="new-password" placeholder="Paste 1GLOBAL OAuth Bearer token">
                                <div class="form-text small mb-2">Endpoint base: <code>https://services.truphone.com/connect-api/v2</code></div>
                                <?php if ($oneglobal_set): ?>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="clear_oneglobal_token" value="1" id="clearOneglobal">
                                    <label class="form-check-label small text-danger" for="clearOneglobal">Clear stored 1GLOBAL token</label>
                                </div>
                                <?php endif; ?>
                            </div>

                            <div class="p-3 border rounded-4 bg-light mb-4">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <label class="form-label fw-bold mb-0 small">Platnova eSIM API Key (X-API-Key)</label>
                                    <span class="badge <?php echo $platnova_set ? 'bg-success' : 'bg-secondary'; ?>"><?php echo $platnova_set ? 'Saved' : 'Not set'; ?></span>
                                </div>
                                <?php if (!$platnova_licensed): ?>
                                    <div class="alert alert-warning small rounded-3 mb-2">Platnova API access has not been purchased. <a href="PaymentGateway.php#fintech-api-access" class="fw-bold">Buy API access</a></div>
                                <?php endif; ?>
                                <input type="password" name="platnova_api_key" class="form-control mb-2" autocomplete="new-password" placeholder="Paste Platnova X-API-Key" <?php echo !$platnova_licensed ? 'disabled' : ''; ?>>
                                <div class="form-text small mb-2">Powers live eSIM plans (<code>/v1/partner/esim/plans</code>) &amp; QR provisioning.</div>
                                <?php if ($platnova_set && $platnova_licensed): ?>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="clear_platnova_key" value="1" id="clearPlatnova">
                                    <label class="form-check-label small text-danger" for="clearPlatnova">Clear stored Platnova API key</label>
                                </div>
                                <?php endif; ?>
                            </div>

                            <button type="submit" name="save-esim-credentials" class="btn btn-primary w-100 rounded-pill py-2 fw-bold">
                                <i class="bi bi-save2 me-1"></i> Save eSIM API Configuration
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-lg-7">
                <div class="card shadow-sm border-0 rounded-4">
                    <div class="card-header bg-white border-0 py-3 d-flex justify-content-between align-items-center">
                        <h5 class="fw-bold mb-0 text-primary"><i class="bi bi-list-check me-2"></i>Recent eSIM Orders</h5>
                        <a href="../web/ESIM.php" target="_blank" class="btn btn-sm btn-outline-primary">Open User Page</a>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Reference</th>
                                        <th>User</th>
                                        <th>Plan &amp; Delivery Email</th>
                                        <th>Rail</th>
                                        <th>Status</th>
                                        <th>Date</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!$esim_orders): ?>
                                        <tr><td colspan="6" class="text-center text-muted py-4">No Travel eSIM orders recorded yet.</td></tr>
                                    <?php else: foreach ($esim_orders as $ord):
                                        $op = json_decode((string)($ord['payload'] ?? '{}'), true) ?: [];
                                        $st = strtolower((string)($ord['status'] ?? 'pending'));
                                        $badge_cls = in_array($st, ['completed', 'approved', 'success', 'settled'], true) ? 'bg-success' : (in_array($st, ['failed', 'declined', 'rejected'], true) ? 'bg-danger' : 'bg-warning text-dark');
                                    ?>
                                        <tr>
                                            <td class="fw-bold small"><?php echo htmlspecialchars((string)$ord['reference'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td class="small">@<?php echo htmlspecialchars((string)$ord['username'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td class="small">
                                                <div class="fw-semibold"><?php echo htmlspecialchars((string)($op['plan'] ?? $op['plan_id'] ?? 'Plan'), ENT_QUOTES, 'UTF-8'); ?></div>
                                                <div class="text-muted"><?php echo htmlspecialchars((string)($op['email'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div>
                                            </td>
                                            <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars((string)$ord['provider'], ENT_QUOTES, 'UTF-8'); ?></span></td>
                                            <td><span class="badge <?php echo $badge_cls; ?>"><?php echo htmlspecialchars(ucfirst($st), ENT_QUOTES, 'UTF-8'); ?></span></td>
                                            <td class="small text-muted"><?php echo htmlspecialchars((string)$ord['created_at'], ENT_QUOTES, 'UTF-8'); ?></td>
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

<?php bc_paid_otp_script(); bc_adm_foot(array("area" => "admin")); ?>
