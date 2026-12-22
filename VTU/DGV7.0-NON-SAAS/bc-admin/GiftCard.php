<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include("../func/bc-admin-config.php");
include("../func/bc-giftcard-func.php");
include_once(__DIR__ . "/../func/bc-pricing-notifications.php");

$vid = $get_logged_admin_details['id'];

// AJAX: Update Markup
if (isset($_POST['action']) && $_POST['action'] == 'update_markup') {
    header('Content-Type: application/json');
    $pid = (int)$_POST['product_id'];
    $markup = (float)$_POST['markup'];
    $old_q = @mysqli_query($connection_server, "SELECT product_name, vendor_markup FROM sas_vendor_giftcard_products WHERE vendor_id='$vid' AND reloadly_product_id='$pid' LIMIT 1");
    $old_r = $old_q ? mysqli_fetch_assoc($old_q) : null;
    $sql = "UPDATE `sas_vendor_giftcard_products` SET vendor_markup='$markup' WHERE vendor_id='$vid' AND reloadly_product_id='$pid'";
    if (mysqli_query($connection_server, $sql)) {
        if ($old_r && abs($markup - (float)$old_r['vendor_markup']) >= 0.005) {
            $old_m = (float)$old_r['vendor_markup'];
            $p_lbl = trim((string)($old_r['product_name'] ?? ('Gift Card #' . $pid)));
            bc_pricing_notify_changes($connection_server, (int)$vid, 'gift-card', [[
                'label' => $p_lbl . ' Markup',
                'old' => bc_pricing_fmt_pct($old_m),
                'new' => bc_pricing_fmt_pct($markup),
                'favorable' => ($markup < $old_m),
            ]]);
        }
        echo json_encode(['status' => 'success', 'message' => 'Markup updated successfully!', 'product_id' => $pid, 'markup' => $markup]);
    } else {
        echo json_encode(['status' => 'error', 'message' => mysqli_error($connection_server)]);
    }
    exit;
}

// AJAX: Toggle Product Status
if (isset($_POST['action']) && $_POST['action'] == 'toggle_status') {
    header('Content-Type: application/json');
    $pid = (int)($_POST['product_id'] ?? 0);
    $new_status = ((int)($_POST['status'] ?? 0) === 1) ? 1 : 0;
    $pq = @mysqli_query($connection_server, "SELECT product_name FROM sas_vendor_giftcard_products WHERE vendor_id='$vid' AND reloadly_product_id='$pid' LIMIT 1");
    $pr = $pq ? mysqli_fetch_assoc($pq) : null;
    if ($pid > 0 && mysqli_query($connection_server, "UPDATE `sas_vendor_giftcard_products` SET status=$new_status WHERE vendor_id='$vid' AND reloadly_product_id='$pid'")) {
        $p_lbl = $pr ? trim((string)$pr['product_name']) : ('Gift Card #' . $pid);
        bc_pricing_notify_status($connection_server, (int)$vid, 'gift-card', $p_lbl, ($new_status === 1));
        echo json_encode(['status' => 'success', 'product_id' => $pid, 'new_status' => $new_status]);
    } else {
        echo json_encode(['status' => 'error', 'message' => mysqli_error($connection_server) ?: 'Invalid product ID']);
    }
    exit;
}

// AJAX: Delete Product
if (isset($_POST['action']) && $_POST['action'] == 'delete_product') {
    header('Content-Type: application/json');
    $pid = (int)($_POST['product_id'] ?? 0);
    $pq = @mysqli_query($connection_server, "SELECT product_name FROM sas_vendor_giftcard_products WHERE vendor_id='$vid' AND reloadly_product_id='$pid' LIMIT 1");
    $pr = $pq ? mysqli_fetch_assoc($pq) : null;
    if ($pid > 0 && mysqli_query($connection_server, "DELETE FROM `sas_vendor_giftcard_products` WHERE vendor_id='$vid' AND reloadly_product_id='$pid'")) {
        $p_lbl = $pr ? trim((string)$pr['product_name']) : ('Gift Card #' . $pid);
        bc_pricing_notify_deleted($connection_server, (int)$vid, 'gift-card', $p_lbl);
        echo json_encode(['status' => 'success', 'product_id' => $pid]);
    } else {
        echo json_encode(['status' => 'error', 'message' => mysqli_error($connection_server) ?: 'Invalid product ID']);
    }
    exit;
}

// AJAX: Bulk Update Markup
if (isset($_POST['action']) && $_POST['action'] == 'bulk_update_markups') {
    header('Content-Type: application/json');
    $markup = (float)$_POST['markup'];
    $country = mysqli_real_escape_string($connection_server, $_POST['country'] ?? '');

    if (!empty($country)) {
        $sql = "UPDATE `sas_vendor_giftcard_products` v
                INNER JOIN `sas_global_giftcard_products` g ON v.reloadly_product_id = g.reloadly_product_id
                SET v.vendor_markup='$markup'
                WHERE v.vendor_id='$vid' AND UPPER(TRIM(g.country_code)) = UPPER(TRIM('$country'))";
    } else {
        $sql = "UPDATE `sas_vendor_giftcard_products` SET vendor_markup='$markup' WHERE vendor_id='$vid'";
    }

    if (mysqli_query($connection_server, $sql)) {
        $affected = mysqli_affected_rows($connection_server);
        if ($affected > 0) {
            $scope_lbl = !empty($country) ? (strtoupper(trim($country)) . ' Gift Cards Markup') : 'All Gift Cards Markup';
            bc_pricing_notify_changes($connection_server, (int)$vid, 'gift-card', [[
                'label' => $scope_lbl,
                'old' => 'Previous Markup',
                'new' => bc_pricing_fmt_pct($markup),
                'favorable' => false,
            ]]);
        }
        echo json_encode(['status' => 'success', 'message' => "Successfully updated $affected products.", 'markup' => $markup, 'country' => strtoupper(trim((string)($_POST['country'] ?? '')))]);
    } else {
        $err = mysqli_error($connection_server);
        echo json_encode(['status' => 'error', 'message' => $err]);
    }
    exit;
}

// Handle Processing Fee Update
if (isset($_POST["update-processing-fee"])) {
    $giftcard_fee = mysqli_real_escape_string($connection_server, (float)$_POST["giftcard_fee"]);
    $default_markup = mysqli_real_escape_string($connection_server, (float)$_POST["default_giftcard_markup"]);
    $conversion_spread = mysqli_real_escape_string($connection_server, (float)$_POST["gc_conversion_spread"]);

    $old_fee = (float)($get_logged_admin_details['giftcard_fee_percent'] ?? 0);
    $old_markup = (float)($get_logged_admin_details['default_giftcard_markup'] ?? 0);
    $sq_old = @mysqli_query($connection_server, "SELECT setting_value FROM sas_settings WHERE vendor_id='$vid' AND setting_name='gc_conversion_spread' LIMIT 1");
    $old_spread = ($sq_old && ($sr_old = mysqli_fetch_assoc($sq_old))) ? (float)$sr_old['setting_value'] : 0.0;

    mysqli_query($connection_server, "UPDATE sas_vendors SET giftcard_fee_percent='$giftcard_fee', default_giftcard_markup='$default_markup' WHERE id='$vid'");
    mysqli_query($connection_server, "INSERT INTO sas_settings (vendor_id, setting_name, setting_value) VALUES ('$vid', 'gc_conversion_spread', '$conversion_spread') ON DUPLICATE KEY UPDATE setting_value='$conversion_spread'");

    // Optionally update all installed products if requested
    if (isset($_POST['apply_to_all'])) {
        mysqli_query($connection_server, "UPDATE `sas_vendor_giftcard_products` SET vendor_markup='$default_markup' WHERE vendor_id='$vid'");
        $_SESSION["product_purchase_response"] = "Default settings saved and applied to all products!";
    } else {
        $_SESSION["product_purchase_response"] = "Gift Card Fees Updated Successfully";
    }

    $gc_changes = [];
    if (abs((float)$giftcard_fee - $old_fee) >= 0.005) {
        $gc_changes[] = ['label' => 'Gift Card Processing Fee', 'old' => bc_pricing_fmt_pct($old_fee), 'new' => bc_pricing_fmt_pct($giftcard_fee), 'favorable' => ((float)$giftcard_fee < $old_fee)];
    }
    if (abs((float)$default_markup - $old_markup) >= 0.005) {
        $gc_changes[] = ['label' => 'Gift Card Markup' . (isset($_POST['apply_to_all']) ? ' (All Products)' : ' (Default)'), 'old' => bc_pricing_fmt_pct($old_markup), 'new' => bc_pricing_fmt_pct($default_markup), 'favorable' => ((float)$default_markup < $old_markup)];
    }
    if (abs((float)$conversion_spread - $old_spread) >= 0.005) {
        $gc_changes[] = ['label' => 'Gift Card FX Rate Spread (per $1)', 'old' => bc_pricing_fmt_ngn($old_spread), 'new' => bc_pricing_fmt_ngn($conversion_spread), 'favorable' => ((float)$conversion_spread < $old_spread)];
    }
    if (!empty($gc_changes)) {
        bc_pricing_notify_changes($connection_server, (int)$vid, 'gift-card', $gc_changes);
    }

    header("Location: GiftCard.php");
    exit();
}

// AJAX: Sync Global Library
if (isset($_POST['action']) && $_POST['action'] == 'sync_global_library') {
    $token = getReloadlyAccessToken($vid);
    if (!$token) {
        @file_put_contents($log_f, "[$timestamp] ERROR: Failed to get Reloadly Token. Check API Credentials.\n", FILE_APPEND);
        echo json_encode(['status' => 'error', 'message' => 'Failed to get Reloadly Token. Check Credentials.']);
        exit;
    }

    $countries = ['US', 'NG', 'GB', 'CA', 'GH', 'KE', 'ZA', 'AE', 'FR', 'DE', 'IN', 'CN', 'AU', 'IE', 'NL', 'MX', 'ES', 'IT', 'BR', 'SG', 'PH', 'TR', 'MY', 'ID', 'TH', 'VN', 'JP', 'KR', 'CH', 'NO', 'SE', 'DK', 'BE', 'AT', 'PT', 'GR', 'PL', 'CZ', 'HU', 'RO', 'IL', 'SA', 'QA', 'KW'];
    $success_count = 0;
    $total_discovered = 0;

    foreach ($countries as $country) {
        $products = fetchReloadlyProducts($token, $country, 1, 200);
        if ($products && isset($products['content'])) {
            $c_count = count($products['content']);
            $total_discovered += $c_count;
            @file_put_contents($log_f, "[$timestamp] Processing $c_count products for $country...\n", FILE_APPEND);

            foreach ($products['content'] as $p) {
                $pid = (int)$p['productId'];
                $name = mysqli_real_escape_string($connection_server, $p['productName']);
                $logo = mysqli_real_escape_string($connection_server, $p['logoUrls'][0] ?? '');
                $min = (float)($p['minRecipientDenomination'] ?? 0);
                $max = (float)($p['maxRecipientDenomination'] ?? 0);
                $curr = mysqli_real_escape_string($connection_server, $p['recipientCurrencyCode'] ?? 'USD');
                $type = mysqli_real_escape_string($connection_server, $p['denominationType'] ?? 'FIXED');
                $fixed = mysqli_real_escape_string($connection_server, json_encode($p['fixedRecipientDenominations'] ?? []));
                $brand = $p['brand'] ?? [];
                $cat_id = (int)($brand['categoryId'] ?? 0);
                $cat_name = mysqli_real_escape_string($connection_server, $brand['categoryName'] ?? 'General');

                $sql = "INSERT INTO `sas_global_giftcard_products`
                        (reloadly_product_id, product_name, logo_url, min_value, max_value, fixed_values, denomination_type, currency_code, country_code, category_id, category_name)
                        VALUES ('$pid', '$name', '$logo', '$min', '$max', '$fixed', '$type', '$curr', '$country', '$cat_id', '$cat_name')
                        ON DUPLICATE KEY UPDATE product_name='$name', logo_url='$logo', min_value='$min', max_value='$max', fixed_values='$fixed', category_id='$cat_id', category_name='$cat_name', currency_code='$curr', country_code='$country', denomination_type='$type'";

                if (mysqli_query($connection_server, $sql)) {
                    $success_count++;
                    // Also sync back to vendor table if this product is installed but missing details
                    mysqli_query($connection_server, "UPDATE `sas_vendor_giftcard_products`
                        SET product_name='$name', logo_url='$logo', category_id='$cat_id', category_name='$cat_name', status=1, denomination_type='$type', fixed_values='$fixed', currency_code='$curr', country_code='$country'
                        WHERE vendor_id='$vid' AND reloadly_product_id='$pid'");
                } else {
                    $db_err = mysqli_error($connection_server);
                    @file_put_contents($log_f, "[$timestamp] DB ERROR [PID: $pid, NAME: $name]: $db_err | SQL: $sql\n", FILE_APPEND);
                }
            }
        } else {
            $p_err = $products['message'] ?? 'Unknown API Response';
            @file_put_contents($log_f, "[$timestamp] API ERROR/SKIP $country: $p_err\n", FILE_APPEND);
        }
    }

    @file_put_contents($log_f, "[$timestamp] FINISH: Discover=$total_discovered, Saved=$success_count\n", FILE_APPEND);
    echo json_encode(['status' => 'success', 'message' => "Successfully synced $success_count global products and updated your active inventory."]);
    exit;
}

// Handle Actions
if (isset($_GET['action']) && isset($_GET['product_id'])) {
    $action = mysqli_real_escape_string($connection_server, $_GET['action']);
    $pid = (int)$_GET['product_id'];
    $pq = @mysqli_query($connection_server, "SELECT product_name FROM sas_vendor_giftcard_products WHERE vendor_id='$vid' AND TRIM(CAST(reloadly_product_id AS CHAR))='$pid' LIMIT 1");
    $pr = $pq ? mysqli_fetch_assoc($pq) : null;
    $p_lbl = $pr ? trim((string)$pr['product_name']) : ('Gift Card #' . $pid);

    if ($action == 'enable' || $action == 'disable') {
        $status = ($action == 'enable') ? 1 : 0;
        mysqli_query($connection_server, "UPDATE `sas_vendor_giftcard_products` SET status=$status WHERE vendor_id='$vid' AND TRIM(CAST(reloadly_product_id AS CHAR))='$pid'");
        bc_pricing_notify_status($connection_server, (int)$vid, 'gift-card', $p_lbl, ($status === 1));
        $_SESSION["product_purchase_response"] = "Product status updated.";
    } elseif ($action == 'delete') {
        mysqli_query($connection_server, "DELETE FROM `sas_vendor_giftcard_products` WHERE vendor_id='$vid' AND TRIM(CAST(reloadly_product_id AS CHAR))='$pid'");
        bc_pricing_notify_deleted($connection_server, (int)$vid, 'gift-card', $p_lbl);
        $_SESSION["product_purchase_response"] = "Product removed from store.";
    }
    header("Location: GiftCard.php");
    exit();
}

// Handle Credentials Update
if (isset($_POST["update-key"])) {
    $api_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["api-id"])));
    $client_id = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["client-id"])));
    $client_secret = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["client-secret"])));
    $apistatus = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["api-status"])));

    $combined_key = $client_id . ":" . $client_secret;

    if (!empty($api_id) && is_numeric($api_id)) {
        if (!empty($client_id) && !empty($client_secret)) {
            if (is_numeric($apistatus) && in_array($apistatus, array("0", "1"))) {
                $select_api_lists = mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='$vid' && id='$api_id' && api_type='gift-card'");
                if (mysqli_num_rows($select_api_lists) == 1) {
                    $api_row = mysqli_fetch_assoc($select_api_lists);
                    $prev_api_status = (int)($api_row['status'] ?? 1);
                    mysqli_query($connection_server, "UPDATE sas_apis SET api_key='$combined_key', status='$apistatus' WHERE vendor_id='$vid' && id='$api_id' && api_type='gift-card'");
                    bc_pricing_notify_api_status_change($connection_server, (int)$vid, 'gift-card', (string)($api_row['api_base_url'] ?? ''), $prev_api_status, (int)$apistatus);
                    $json_response_array = array("desc" => "Reloadly API Credentials Updated Successfully");
                } else {
                    $json_response_array = array("desc" => "API Listing Not Found");
                }
            } else {
                $json_response_array = array("desc" => "Invalid API Status");
            }
        } else {
            $json_response_array = array("desc" => "Both Client ID and Secret are required");
        }
    } else {
        $json_response_array = array("desc" => "Invalid API Selection");
    }
    $_SESSION["product_purchase_response"] = $json_response_array["desc"];
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit();
}

$gc_cache_dir = __DIR__ . '/../asset/gift-card/';
$gc_resolve_adm_img = static function ($pid, $logo, $gLogo = '') use ($gc_cache_dir) {
    $pid = (int)$pid;
    if ($pid > 0 && is_file($gc_cache_dir . $pid . '.png')) {
        return '../asset/gift-card/' . $pid . '.png';
    }
    $cand = trim((string)($logo ?: $gLogo));
    if ($cand !== '' && preg_match('#^https?://#i', $cand)) {
        return $cand;
    }
    return '../asset/dash_unknown.jpg';
};

$q_inv = mysqli_query($connection_server, "SELECT v.id, v.reloadly_product_id, v.product_name, v.logo_url, v.vendor_markup, v.status,
        COALESCE(NULLIF(v.country_code, ''), g.country_code, '') AS country_code,
        g.product_name AS g_name, g.logo_url AS g_logo, g.reloadly_product_id AS g_rid
    FROM `sas_vendor_giftcard_products` v
    LEFT JOIN `sas_global_giftcard_products` g ON v.reloadly_product_id = g.reloadly_product_id
    WHERE v.vendor_id='$vid'
    ORDER BY v.product_name ASC");

$inventory_items = [];
$countries_map = [];
if ($q_inv) {
    while ($r = mysqli_fetch_assoc($q_inv)) {
        $pid = (int)($r['reloadly_product_id'] ?? 0);
        $cc = strtoupper(trim((string)($r['country_code'] ?? '')));
        if ($cc !== '') $countries_map[$cc] = true;
        $inventory_items[] = [
            'id' => (int)($r['id'] ?? 0),
            'pid' => $pid,
            'name' => (string)(($r['product_name'] ?? '') ?: (($r['g_name'] ?? '') ?: 'Unknown Product')),
            'img' => $gc_resolve_adm_img($pid, $r['logo_url'] ?? '', $r['g_logo'] ?? ''),
            'markup' => (float)($r['vendor_markup'] ?? 0),
            'status' => ((int)($r['status'] ?? 0) === 1) ? 1 : 0,
            'country' => $cc,
            'in_global' => !empty($r['g_rid']),
        ];
    }
}
$installed_countries = array_keys($countries_map);
sort($installed_countries);
$stats = ['total' => count($inventory_items)];
$inv_page_size = 20;
$inv_initial_slice = array_slice($inventory_items, 0, $inv_page_size);

$q_global_check = mysqli_query($connection_server, "SELECT 1 FROM `sas_global_giftcard_products` LIMIT 1");
$global_count = ($q_global_check && mysqli_num_rows($q_global_check) > 0) ? 1 : 0;

$q_spread = mysqli_query($connection_server, "SELECT setting_value FROM sas_settings WHERE vendor_id='$vid' AND setting_name='gc_conversion_spread' LIMIT 1");
$gc_conversion_spread = mysqli_fetch_assoc($q_spread)['setting_value'] ?? '0.00';
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Gift Card API Manager | " . ($get_all_super_admin_site_details["site_title"]), array("area" => "admin"));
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

.pk-app__wrap .table td{vertical-align:middle}
</style>
<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "GIFT CARD API MANAGER", "crumb" => "Home / Gift Card API")); ?>
      
      <?php if($global_count == 0): ?>
      <div class="alert alert-warning border-0 shadow-sm d-flex align-items-center mb-3">
          <i class="bi bi-exclamation-triangle-fill fs-4 me-3"></i>
          <div>
              <h6 class="fw-bold mb-1">Global Library is Empty!</h6>
              <p class="small mb-2">Users cannot see products because your local database hasn't synced with Reloadly yet.</p>
              <button id="btnSyncGlobal" class="btn btn-warning btn-sm fw-bold rounded-pill px-3">
                  <i class="bi bi-arrow-repeat me-1"></i> Sync Global Library Now
              </button>
          </div>
      </div>
      <?php endif; ?>

      <?php
      $gc_gate_on = (getenv('BC_GIFTCARD_WORKER_ENABLED') === '1');
      $gc_kms_ok = (strlen(trim((string)(getenv('BC_GIFTCARD_KMS_KEY') ?: ''))) >= 32)
          || (strlen(trim((string)($get_logged_admin_details['print_hub_secret'] ?? ''))) >= 16);
      $gc_ep_ok = (trim((string)(getenv('BC_GIFTCARD_PROVIDER_ENDPOINT') ?: '')) !== '')
          && (strlen((string)(getenv('BC_GIFTCARD_PROVIDER_HMAC_SECRET') ?: '')) >= 16);
      $gc_cron_cmd = 'php ' . (realpath(__DIR__ . '/../cron/process_giftcard_orders.php') ?: (__DIR__ . '/../cron/process_giftcard_orders.php')) . ' --vendor=' . (int)$vid . ' --limit=10';
      ?>
      <div class="card border-0 shadow-sm rounded-4 mb-4">
          <div class="card-body p-3 p-md-4 d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3">
              <div>
                  <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                      <span class="fw-bold small text-uppercase">Gift Card Worker &amp; Safety Gate</span>
                      <span class="badge <?php echo $gc_gate_on ? 'bg-success' : 'bg-warning text-dark'; ?>"><?php echo $gc_gate_on ? 'Active (BC_GIFTCARD_WORKER_ENABLED=1)' : 'Paused (BC_GIFTCARD_WORKER_ENABLED!=1)'; ?></span>
                      <span class="badge <?php echo $gc_kms_ok ? 'bg-success bg-opacity-10 text-success' : 'bg-danger bg-opacity-10 text-danger'; ?>">KMS: <?php echo $gc_kms_ok ? 'Ready' : 'Missing BC_GIFTCARD_KMS_KEY'; ?></span>
                      <span class="badge <?php echo $gc_ep_ok ? 'bg-success bg-opacity-10 text-success' : 'bg-secondary bg-opacity-10 text-secondary'; ?>">Worker Endpoint: <?php echo $gc_ep_ok ? 'Configured' : 'Not Set'; ?></span>
                  </div>
                  <p class="small text-muted mb-0">Users see the safety pause banner whenever <code>BC_GIFTCARD_WORKER_ENABLED=1</code> is not set in the server environment. Schedule this cron every 1 minute for order fulfillment:</p>
              </div>
              <div class="input-group input-group-sm" style="max-width: 540px;">
                  <input type="text" class="form-control bg-light font-monospace" value="<?php echo htmlspecialchars($gc_cron_cmd, ENT_QUOTES, 'UTF-8'); ?>" readonly>
                  <button class="btn btn-outline-secondary" type="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value)"><i class="bi bi-clipboard"></i></button>
              </div>
          </div>
      </div>
      
    

    <section class="section dashboard">
        <div class="row g-4">
            <div class="col-lg-4">
                <div class="card shadow-sm border-0 rounded-4 mb-4">
                    <div class="card-header bg-white py-3 border-0">
                        <h5 class="card-title mb-0"><i class="bi bi-gear me-2 text-primary"></i>Gift Card Fees</h5>
                    </div>
                    <div class="card-body p-4">
                        <form method="post">
                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">Default Vendor Markup (%)</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light border-0">%</span>
                                    <input name="default_giftcard_markup" type="number" step="any" value="<?php echo $get_logged_admin_details['default_giftcard_markup'] ?? 0; ?>" class="form-control rounded-3" placeholder="0.00" />
                                </div>
                                <small class="text-muted text-xs">Your profit margin. This will be automatically applied to every new gift card you install and can be synced to all active ones.</small>
                            </div>

                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">Processing Fee (%)</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light border-0">%</span>
                                    <input name="giftcard_fee" type="number" step="any" value="<?php echo $get_logged_admin_details['giftcard_fee_percent'] ?? 0; ?>" class="form-control rounded-3" placeholder="0.00" />
                                </div>
                                <small class="text-muted text-xs">A transactional processing fee applied separately at checkout (optional).</small>
                            </div>

                            <div class="mb-4">
                                <label class="form-label small fw-bold text-muted text-uppercase">Exchange Rate Spread (NGN)</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-light border-0">₦</span>
                                    <input name="gc_conversion_spread" type="number" min="0" max="100" step="any" value="<?php echo $gc_conversion_spread; ?>" class="form-control rounded-3" placeholder="0.00" />
                                </div>
                                <small class="text-muted text-xs">Added to the live conversion rate (e.g., ₦50 spread makes ₦1300/$ become ₦1350/$).</small>
                            </div>

                            <div class="form-check mb-4">
                                <input class="form-check-input" type="checkbox" name="apply_to_all" id="applyToAll">
                                <label class="form-check-label small fw-bold" for="applyToAll">
                                    Apply Default Markup to all currently installed products
                                </label>
                            </div>

                            <button name="update-processing-fee" type="submit" class="btn btn-primary w-100 rounded-pill fw-bold py-2 shadow-sm">
                                <i class="bi bi-save me-2"></i>Update Gift Card Settings
                            </button>
                        </form>
                    </div>
                </div>

                <div class="card shadow-sm border-0 rounded-4 mb-4">
                    <div class="card-header bg-white py-3 border-0">
                        <h5 class="card-title mb-0"><i class="bi bi-key me-2 text-primary"></i>Reloadly Credentials</h5>
                    </div>
                    <div class="card-body p-4">
              <?php if (function_exists('bc_adm_render_api_info_box')) bc_adm_render_api_info_box('gift-card'); ?>
                        <form method="post">
                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">Select API Gateway</label>
                                <select name="api-id" class="form-select rounded-3" required onchange="parseReloadlyKey(this)">
                                    <?php
                                    $get_api_lists = mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='$vid' && api_type='gift-card'");
                                    if(mysqli_num_rows($get_api_lists) >= 1){
                                        echo '<option value="" default hidden selected>Choose API</option>';
                                        while($api_details = mysqli_fetch_assoc($get_api_lists)){
                                            echo '<option value="'.$api_details["id"].'" data-key="'.$api_details["api_key"].'" data-status="'.$api_details["status"].'">'.strtoupper($api_details["api_base_url"]).'</option>';
                                        }
                                    } else {
                                        echo '<option value="" disabled>Purchase Gift Card API first</option>';
                                    }
                                    ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">Status</label>
                                <select id="api-status" name="api-status" class="form-select rounded-3" required>
                                    <option value="1">Enabled</option>
                                    <option value="0">Disabled</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold text-muted text-uppercase">Client ID</label>
                                <input type="text" id="client-id" name="client-id" class="form-control rounded-3" placeholder="Reloadly Client ID" required>
                            </div>
                            <div class="mb-4">
                                <label class="form-label small fw-bold text-muted text-uppercase">Client Secret</label>
                                <input type="password" id="client-secret" name="client-secret" class="form-control rounded-3" placeholder="Reloadly Client Secret" required>
                            </div>
                            <button name="update-key" type="submit" class="btn btn-primary w-100 rounded-pill fw-bold py-2 shadow-sm">
                                <i class="bi bi-save me-2"></i>Save Credentials
                            </button>
                        </form>
                    </div>
                </div>

                <div class="card shadow-sm border-0 rounded-4 text-center p-4">
                    <div class="bg-info bg-opacity-10 text-info rounded-circle d-flex align-items-center justify-content-center mx-auto mb-3" style="width: 60px; height: 60px;">
                        <i class="bi bi-info-circle fs-3"></i>
                    </div>
                    <h6 class="fw-bold">How it works</h6>
                    <p class="small text-muted">Enter your Reloadly API credentials to enable real-time gift card issuance. You can find these in your Reloadly Dashboard under API Settings.</p>
                    <a href="https://www.reloadly.com/" target="_blank" class="btn btn-link btn-sm">Visit Reloadly <i class="bi bi-box-arrow-up-right"></i></a>
                </div>
            </div>

            <div class="col-lg-8">
                <div class="row g-4">
                    <div class="col-md-6">
                        <div class="card shadow-sm border-0 rounded-4">
                            <div class="card-body p-4 text-center">
                                <h1 class="display-5 fw-bold text-primary mb-1" id="installedProductsCount"><?php echo $stats['total']; ?></h1>
                                <p class="text-muted mb-3">Installed Products</p>
                                <a href="GiftCardSetup.php" class="btn btn-outline-primary rounded-pill px-4 btn-sm">Discover Products</a>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="card shadow-sm border-0 rounded-4">
                            <div class="card-body p-4 text-center">
                                <div class="bg-success bg-opacity-10 text-success rounded-circle d-flex align-items-center justify-content-center mx-auto mb-3" style="width: 50px; height: 50px;">
                                    <i class="bi bi-shield-check fs-4"></i>
                                </div>
                                <h6 class="fw-bold">Escrow Protected</h6>
                                <p class="small text-muted mb-0">P2P trades are secured by our internal escrow engine.</p>
                            </div>
                        </div>
                    </div>

                    <div class="col-12">
                        <div class="card shadow-sm border-0 rounded-4 overflow-hidden">
                            <div class="card-header bg-white py-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <h6 class="fw-bold mb-0">My Active Inventory</h6>
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <input type="text" id="invSearchInput" class="form-control form-control-sm" style="width: 190px;" placeholder="Search product or ID...">
                                    <div class="input-group input-group-sm shadow-sm" style="width: 330px;">
                                        <select id="bulkCountry" class="form-select bg-light border-0">
                                            <option value="">All Countries</option>
                                            <?php foreach($installed_countries as $cc_code): ?>
                                                <option value="<?php echo htmlspecialchars($cc_code, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($cc_code, ENT_QUOTES, 'UTF-8'); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <input type="number" id="bulkMarkupInput" class="form-control" placeholder="Bulk Fee %" step="any">
                                        <button class="btn btn-warning fw-bold" type="button" id="btnBulkUpdateMarkup">Update All</button>
                                    </div>
                                </div>
                            </div>
                            <div class="card-body p-0">
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle mb-0">
                                        <thead class="bg-light">
                                            <tr class="small text-uppercase">
                                                    <th class="ps-4">Product</th><th>Vendor Markup (%)</th><th>Status</th><th class="pe-4 text-end">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody id="inventoryTableBody">
                                            <?php if(!empty($inv_initial_slice)):
                                            foreach($inv_initial_slice as $r): ?>
                                            <tr data-pid="<?php echo (int)$r['pid']; ?>">
                                                <td class="ps-4">
                                                    <div class="d-flex align-items-center">
                                                        <img src="<?php echo htmlspecialchars($r['img'], ENT_QUOTES, 'UTF-8'); ?>"
                                                             loading="lazy" decoding="async"
                                                             class="rounded-3 border"
                                                             style="width:50px; height:50px; margin-right:15px; object-fit:contain;"
                                                             onerror="this.onerror=null;this.src='../asset/dash_unknown.jpg';">
                                                            <div>
                                                                <span class="fw-bold small text-uppercase d-block"><?php echo htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8'); ?></span>
                                                                <?php if(!$r['pid']): ?>
                                                                    <span class="badge bg-danger text-white text-xs">Missing ID - Reinstall required</span>
                                                                <?php else: ?>
                                                                    <small class="text-muted text-xs">ID: <?php echo (int)$r['pid']; ?><?php echo $r['country'] ? ' · ' . htmlspecialchars($r['country'], ENT_QUOTES, 'UTF-8') : ''; ?></small>
                                                                    <?php if(!$r['in_global']): ?><span class="badge bg-warning text-dark text-xs">Not in Global Cache</span><?php endif; ?>
                                                                <?php endif; ?>
                                                            </div>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div class="input-group input-group-sm" style="width: 140px;">
                                                        <input type="number" step="any" value="<?php echo (float)$r['markup']; ?>" class="form-control markup-input" data-id="<?php echo (int)$r['pid']; ?>">
                                                        <button class="btn btn-outline-success btn-update-markup" type="button"><i class="bi bi-check-lg"></i></button>
                                                    </div>
                                                    <small class="text-muted text-xs">Profit margin added to each individual gift card product.</small>
                                                </td>
                                                <td class="inv-status-cell"><?php echo $r['status'] ? '<span class="badge bg-success bg-opacity-10 text-success rounded-pill px-3">Active</span>' : '<span class="badge bg-secondary bg-opacity-10 text-secondary rounded-pill px-3">Inactive</span>'; ?></td>
                                                <td class="pe-4 text-end">
                                                    <div class="d-flex gap-2 justify-content-end">
                                                        <button class="btn btn-sm btn-light border" onclick="openAdminChat(<?php echo (int)$r['id']; ?>)" title="Trade Chat"><i class="bi bi-chat-dots"></i></button>
                                                        <button type="button" class="btn btn-sm btn-light border btn-toggle-status <?php echo $r['status'] ? 'text-warning' : 'text-primary'; ?>" data-pid="<?php echo (int)$r['pid']; ?>" data-next-status="<?php echo $r['status'] ? 0 : 1; ?>" title="<?php echo $r['status'] ? 'Disable' : 'Enable'; ?>"><i class="bi bi-power"></i></button>
                                                        <button type="button" class="btn btn-sm btn-light border text-danger btn-delete-product" data-pid="<?php echo (int)$r['pid']; ?>" title="Delete"><i class="bi bi-trash"></i></button>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php endforeach; else: ?>
                                            <tr><td colspan="4" class="text-center py-4 text-muted">No products installed yet.</td></tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <div class="card-footer bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2" id="inventoryPagination"></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    

    <!-- Admin P2P Chat Modal -->
    <div class="modal fade" id="adminChatModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 rounded-4">
                <div class="modal-header border-0 pb-0">
                    <h5 class="fw-bold">Trade Support Chat</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <div id="adminChatWindow" style="height: 300px; overflow-y: auto; padding: 15px; border: 1px solid #e2e8f0; border-radius: 1rem; background: #fff;" class="mb-3"></div>
                    <form id="adminChatForm">
                        <input type="hidden" id="admin_chat_trade_id">
                        <div class="input-group">
                            <input type="text" id="adminChatInput" class="form-control rounded-start-pill" placeholder="Type a message..." required>
                            <button type="submit" class="btn btn-primary rounded-end-pill px-4"><i class="bi bi-send"></i></button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <style>
        .chat-msg { margin-bottom: 10px; padding: 10px; border-radius: 15px; max-width: 80%; font-size: 0.85rem; }
        .chat-msg.mine { background: #0d6efd; color: white; margin-left: auto; border-bottom-right-radius: 2px; }
        .chat-msg.theirs { background: #f1f5f9; color: #1e293b; margin-right: auto; border-bottom-left-radius: 2px; }
    </style>

    <script id="gcAdminInventoryData" type="application/json"><?php echo json_encode([
        'items' => $inventory_items,
        'pageSize' => $inv_page_size,
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES); ?></script>

    <script>
    const INV_BOOT = (() => {
        try {
            return JSON.parse(document.getElementById('gcAdminInventoryData').textContent || '{}');
        } catch (e) {
            return { items: [], pageSize: 20 };
        }
    })();

    let invItems = Array.isArray(INV_BOOT.items) ? INV_BOOT.items : [];
    const INV_PAGE_SIZE = Math.max(1, Number(INV_BOOT.pageSize || 20));
    let invCurrentPage = 1;

    function invEsc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function invPrefetchImages(items) {
        if (!items || !items.length) return;
        const run = () => items.forEach(r => {
            if (r && r.img && !r.img.endsWith('dash_unknown.jpg')) {
                const im = new Image();
                im.decoding = 'async';
                im.src = r.img;
            }
        });
        if (typeof window.requestIdleCallback === 'function') window.requestIdleCallback(run, { timeout: 600 });
        else setTimeout(run, 40);
    }

    function invGetFiltered() {
        const searchEl = document.getElementById('invSearchInput');
        const countryEl = document.getElementById('bulkCountry');
        const q = (searchEl ? searchEl.value : '').toLowerCase().trim();
        const cc = (countryEl ? countryEl.value : '').toUpperCase().trim();
        return invItems.filter(r => {
            if (cc && (r.country || '').toUpperCase() !== cc) return false;
            if (!q) return true;
            return (r.name || '').toLowerCase().indexOf(q) !== -1 || String(r.pid || '').indexOf(q) !== -1;
        });
    }

    function renderInventory(options = {}) {
        const { resetPage = false, renderRows = true } = options;
        const filtered = invGetFiltered();
        const totalCount = filtered.length;
        const totalPages = Math.max(1, Math.ceil(totalCount / INV_PAGE_SIZE));
        if (resetPage) invCurrentPage = 1;
        if (invCurrentPage > totalPages) invCurrentPage = totalPages;

        const startIdx = (invCurrentPage - 1) * INV_PAGE_SIZE;
        const pageRows = filtered.slice(startIdx, startIdx + INV_PAGE_SIZE);
        invPrefetchImages(filtered.slice(startIdx + INV_PAGE_SIZE, startIdx + (INV_PAGE_SIZE * 2)));

        if (renderRows) {
            const tbody = document.getElementById('inventoryTableBody');
            if (tbody) {
                if (!pageRows.length) {
                    tbody.innerHTML = '<tr><td colspan="4" class="text-center py-4 text-muted">No matching products found.</td></tr>';
                } else {
                    tbody.innerHTML = pageRows.map(r => {
                        const pid = Number(r.pid || 0);
                        const isActive = Number(r.status) === 1;
                        return `
                        <tr data-pid="${pid}">
                            <td class="ps-4">
                                <div class="d-flex align-items-center">
                                    <img src="${invEsc(r.img || '../asset/dash_unknown.jpg')}" loading="lazy" decoding="async"
                                         class="rounded-3 border" style="width:50px; height:50px; margin-right:15px; object-fit:contain;"
                                         onerror="this.onerror=null;this.src='../asset/dash_unknown.jpg';">
                                    <div>
                                        <span class="fw-bold small text-uppercase d-block">${invEsc(r.name)}</span>
                                        ${!pid
                                            ? '<span class="badge bg-danger text-white text-xs">Missing ID - Reinstall required</span>'
                                            : `<small class="text-muted text-xs">ID: ${pid}${r.country ? ' · ' + invEsc(r.country) : ''}</small>${!r.in_global ? ' <span class="badge bg-warning text-dark text-xs">Not in Global Cache</span>' : ''}`}
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div class="input-group input-group-sm" style="width: 140px;">
                                    <input type="number" step="any" value="${Number(r.markup || 0)}" class="form-control markup-input" data-id="${pid}">
                                    <button class="btn btn-outline-success btn-update-markup" type="button"><i class="bi bi-check-lg"></i></button>
                                </div>
                                <small class="text-muted text-xs">Profit margin added to each individual gift card product.</small>
                            </td>
                            <td class="inv-status-cell">${isActive ? '<span class="badge bg-success bg-opacity-10 text-success rounded-pill px-3">Active</span>' : '<span class="badge bg-secondary bg-opacity-10 text-secondary rounded-pill px-3">Inactive</span>'}</td>
                            <td class="pe-4 text-end">
                                <div class="d-flex gap-2 justify-content-end">
                                    <button class="btn btn-sm btn-light border" onclick="openAdminChat(${Number(r.id)})" title="Trade Chat"><i class="bi bi-chat-dots"></i></button>
                                    <button type="button" class="btn btn-sm btn-light border btn-toggle-status ${isActive ? 'text-warning' : 'text-primary'}" data-pid="${pid}" data-next-status="${isActive ? 0 : 1}" title="${isActive ? 'Disable' : 'Enable'}"><i class="bi bi-power"></i></button>
                                    <button type="button" class="btn btn-sm btn-light border text-danger btn-delete-product" data-pid="${pid}" title="Delete"><i class="bi bi-trash"></i></button>
                                </div>
                            </td>
                        </tr>`;
                    }).join('');
                }
            }
        }

        const countEl = document.getElementById('installedProductsCount');
        if (countEl) countEl.textContent = String(invItems.length);

        const pager = document.getElementById('inventoryPagination');
        if (pager) {
            const start = totalCount ? (startIdx + 1) : 0;
            const end = Math.min(totalCount, startIdx + INV_PAGE_SIZE);
            let btns = '';
            if (totalPages > 1) {
                btns += `<button type="button" class="btn btn-sm btn-outline-secondary" ${invCurrentPage <= 1 ? 'disabled' : ''} onclick="goInventoryPage(${invCurrentPage - 1})">&laquo; Prev</button>`;
                const pages = new Set([1, totalPages]);
                for (let i = Math.max(1, invCurrentPage - 2); i <= Math.min(totalPages, invCurrentPage + 2); i++) pages.add(i);
                const sorted = Array.from(pages).sort((a, b) => a - b);
                let prev = 0;
                for (const pg of sorted) {
                    if (prev && pg - prev > 1) btns += '<span class="px-1 text-muted">&hellip;</span>';
                    const active = pg === invCurrentPage;
                    btns += `<button type="button" class="btn btn-sm ${active ? 'btn-primary' : 'btn-outline-secondary'}" ${active ? 'disabled' : ''} onclick="goInventoryPage(${pg})">${pg}</button>`;
                    prev = pg;
                }
                btns += `<button type="button" class="btn btn-sm btn-outline-secondary" ${invCurrentPage >= totalPages ? 'disabled' : ''} onclick="goInventoryPage(${invCurrentPage + 1})">Next &raquo;</button>`;
            }
            pager.innerHTML = `
                <div class="small text-muted fw-semibold">Showing ${start}&ndash;${end} of ${totalCount} products</div>
                <div class="d-flex flex-wrap align-items-center gap-1">${btns} <a href="GiftCardSetup.php" class="btn btn-sm btn-link fw-bold text-decoration-none">Discover More</a></div>
            `;
        }
    }

    function goInventoryPage(pg) {
        invCurrentPage = Math.max(1, Number(pg) || 1);
        renderInventory({ renderRows: true });
    }

    let adminChatInterval = null;
    function openAdminChat(tradeId) {
        document.getElementById('admin_chat_trade_id').value = tradeId;
        fetchAdminMessages(tradeId);
        if(adminChatInterval) clearInterval(adminChatInterval);
        adminChatInterval = setInterval(() => fetchAdminMessages(tradeId), 3000);
        new bootstrap.Modal(document.getElementById('adminChatModal')).show();
    }

    function fetchAdminMessages(tradeId) {
        fetch('../web/p2p-chat-ajax.php?action=fetch_messages&trade_id=' + tradeId)
        .then(r => r.json()).then(res => {
            const win = document.getElementById('adminChatWindow');
            win.innerHTML = '';
            res.messages.forEach(m => {
                win.innerHTML += `<div class="chat-msg ${m.is_mine ? 'mine' : 'theirs'}">${m.message}</div>`;
            });
            win.scrollTop = win.scrollHeight;
        });
    }

    document.getElementById('adminChatForm').onsubmit = function(e) {
        e.preventDefault();
        const tid = document.getElementById('admin_chat_trade_id').value;
        const msg = document.getElementById('adminChatInput').value;
        const fd = new FormData(); fd.append('action', 'send_message'); fd.append('trade_id', tid); fd.append('message', msg);
        fetch('../web/p2p-chat-ajax.php', { method: 'POST', body: fd }).then(r => r.json()).then(res => {
            document.getElementById('adminChatInput').value = '';
            fetchAdminMessages(tid);
        });
    }

    document.getElementById('inventoryTableBody').addEventListener('click', function(e) {
        const markupBtn = e.target.closest('.btn-update-markup');
        if (markupBtn) {
            const input = markupBtn.parentElement.querySelector('.markup-input');
            const pid = Number(input.getAttribute('data-id'));
            const markup = input.value;
            markupBtn.disabled = true;

            const fd = new FormData();
            fd.append('action', 'update_markup');
            fd.append('product_id', pid);
            fd.append('markup', markup);

            fetch('GiftCard.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    markupBtn.disabled = false;
                    if (res.status === 'success') {
                        const found = invItems.find(item => Number(item.pid) === pid);
                        if (found) found.markup = Number(markup);
                        alert(res.message || 'Markup updated!');
                    } else {
                        alert('Error: ' + (res.message || 'Unknown error'));
                    }
                }).catch(() => {
                    markupBtn.disabled = false;
                    alert('A network error occurred.');
                });
            return;
        }

        const toggleBtn = e.target.closest('.btn-toggle-status');
        if (toggleBtn) {
            const pid = Number(toggleBtn.getAttribute('data-pid'));
            const nextStatus = Number(toggleBtn.getAttribute('data-next-status'));
            toggleBtn.disabled = true;

            const fd = new FormData();
            fd.append('action', 'toggle_status');
            fd.append('product_id', pid);
            fd.append('status', nextStatus);

            fetch('GiftCard.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    toggleBtn.disabled = false;
                    if (res.status === 'success') {
                        const found = invItems.find(item => Number(item.pid) === pid);
                        if (found) found.status = Number(res.new_status);
                        renderInventory({ renderRows: true });
                    } else {
                        alert('Error: ' + (res.message || 'Failed to update status'));
                    }
                }).catch(() => {
                    toggleBtn.disabled = false;
                    alert('A network error occurred.');
                });
            return;
        }

        const deleteBtn = e.target.closest('.btn-delete-product');
        if (deleteBtn) {
            const pid = Number(deleteBtn.getAttribute('data-pid'));
            if (!confirm('Remove this product from your store?')) return;
            deleteBtn.disabled = true;

            const fd = new FormData();
            fd.append('action', 'delete_product');
            fd.append('product_id', pid);

            fetch('GiftCard.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'success') {
                        invItems = invItems.filter(item => Number(item.pid) !== pid);
                        renderInventory({ renderRows: true });
                    } else {
                        deleteBtn.disabled = false;
                        alert('Error: ' + (res.message || 'Failed to delete product'));
                    }
                }).catch(() => {
                    deleteBtn.disabled = false;
                    alert('A network error occurred.');
                });
        }
    });

    const invSearchEl = document.getElementById('invSearchInput');
    if (invSearchEl) {
        invSearchEl.addEventListener('input', () => renderInventory({ resetPage: true, renderRows: true }));
    }
    const bulkCountryEl = document.getElementById('bulkCountry');
    if (bulkCountryEl) {
        bulkCountryEl.addEventListener('change', () => renderInventory({ resetPage: true, renderRows: true }));
    }

    const btnSync = document.getElementById('btnSyncGlobal');
    if(btnSync) {
        btnSync.onclick = function() {
            this.disabled = true;
            this.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Syncing Library...';

            const fd = new FormData();
            fd.append('action', 'sync_global_library');

            fetch('GiftCard.php', { method: 'POST', body: fd })
            .then(r => r.json()).then(res => {
                alert(res.message);
                location.reload();
            }).catch(err => {
                alert('An error occurred during sync.');
                this.disabled = false;
                this.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i> Sync Global Library Now';
            });
        };
    }

    document.getElementById('btnBulkUpdateMarkup').onclick = function() {
        const markup = document.getElementById('bulkMarkupInput').value;
        const country = document.getElementById('bulkCountry').value;

        if(markup === '') { alert('Please enter a markup percentage'); return; }
        if(!confirm('Update markup for all ' + (country || 'all countries') + ' installed gift cards to ' + markup + '%?')) return;

        const btn = this;
        btn.disabled = true;
        const fd = new FormData();
        fd.append('action', 'bulk_update_markups');
        fd.append('markup', markup);
        fd.append('country', country);

        fetch('GiftCard.php', { method: 'POST', body: fd })
        .then(r => r.json()).then(res => {
            btn.disabled = false;
            if(res.status === 'success') {
                const targetCountry = (country || '').toUpperCase().trim();
                invItems.forEach(item => {
                    if (!targetCountry || (item.country || '').toUpperCase() === targetCountry) {
                        item.markup = Number(markup);
                    }
                });
                renderInventory({ renderRows: true });
                alert(res.message || 'All markups updated successfully!');
            } else {
                alert('Error: ' + (res.message || 'Unknown error occurred'));
            }
        }).catch(err => {
            btn.disabled = false;
            alert('A network error occurred.');
        });
    };

    function parseReloadlyKey(select) {
        const option = select.options[select.selectedIndex];
        const combined = option.getAttribute('data-key') || '';
        const status = option.getAttribute('data-status');

        if (combined.includes(':')) {
            const parts = combined.split(':');
            document.getElementById('client-id').value = parts[0];
            document.getElementById('client-secret').value = parts[1];
        } else {
            document.getElementById('client-id').value = combined;
            document.getElementById('client-secret').value = '';
        }
        document.getElementById('api-status').value = status || '1';
    }

    renderInventory({ renderRows: false });
    </script>



<?php bc_adm_foot(array("area" => "admin")); ?>
