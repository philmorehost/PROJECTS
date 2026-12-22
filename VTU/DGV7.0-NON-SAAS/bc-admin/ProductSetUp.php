<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
include("../func/bc-admin-config.php");
include_once(__DIR__ . "/../func/bc-pricing-notifications.php");

$crypto_array = array("ngn", "usd", "gbp", "cad", "eur", "btc", "eth", "doge", "usdt", "usdc", "sol", "ada", "trx");
$telecoms_array = array("mtn", "airtel", "glo", "9mobile");
$cable_array = array("startimes", "dstv", "gotv", "showmax");
$exam_array = array("waec", "neco", "nabteb", "jamb", "nbais", "examinify");
$electric_array = array("ekedc", "eedc", "ikedc", "jedc", "kedco", "ibedc", "phed", "aedc", "yedc", "bedc", "kaedco", "aba");
$betting_array = array("msport", "naijabet", "nairabet", "bet9ja-agent", "betland", "betlion", "supabet", "bet9ja", "bangbet", "betking", "1xbet", "betway", "merrybet", "mlotto", "western-lotto", "hallabet", "green-lotto");
$products_array = array_merge($crypto_array, $telecoms_array, $cable_array, $exam_array, $electric_array, $betting_array);

// Auto-Installation: Ensure every known product is initialized to 'Enabled' for this vendor.
// Checked per-product (not just "vendor has zero rows") so products added after the vendor's
// first visit here, or installed piecemeal from individual service pages, still get seeded.
foreach ($products_array as $product_name) {
    $check_product = mysqli_query($connection_server, "SELECT id FROM sas_products WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_name='$product_name' LIMIT 1");
    if (mysqli_num_rows($check_product) == 0) {
        mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('" . $get_logged_admin_details["id"] . "', '$product_name', '1')");
    }
}

if (isset($_POST["install-all-product"])) {
    $all_product_status = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["all-product-status"])));
    $target_status = (is_numeric($all_product_status) && in_array($all_product_status, array("0", "1"))) ? $all_product_status : "1";
    $any_status_changed = false;
    foreach ($products_array as $product_name) {
        $product_status = $target_status;

        $select_product_lists = mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_name='$product_name'");
        if (mysqli_num_rows($select_product_lists) == 0) {
            mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('" . $get_logged_admin_details["id"] . "', '$product_name', '$product_status')");
            $any_status_changed = true;
        } else {
            $pr_old = mysqli_fetch_assoc($select_product_lists);
            if ((string)($pr_old['status'] ?? '') !== (string)$product_status) {
                $any_status_changed = true;
            }
            mysqli_query($connection_server, "UPDATE sas_products SET status='$product_status' WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_name='$product_name'");
        }
    }
    if ($any_status_changed) {
        bc_pricing_notify_status($connection_server, (int)$get_logged_admin_details["id"], 'all', 'All Catalog Products', ($target_status === '1'));
    }
    //All Product Installed Successfully
    $json_response_array = array("desc" => "All Product Installed Successfully");
    $_SESSION["product_purchase_response"] = $json_response_array["desc"];
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}


if (isset($_POST["update-product"])) {
    $product_status = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["product-status"])));
    $product_name = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($_POST["product-name"]))));
    $account_level_table_name_arrays = array("sas_smart_parameter_values", "sas_agent_parameter_values", "sas_api_parameter_values");
    $product_variety = array();
    if (!empty($product_name)) {
        if (in_array($product_name, $products_array)) {
            if (is_numeric($product_status) && in_array($product_status, array("0", "1"))) {
                $select_product_lists = mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_name='$product_name'");
                $prev_p_status = null;
                if (mysqli_num_rows($select_product_lists) == 0) {
                    mysqli_query($connection_server, "INSERT INTO sas_products (vendor_id, product_name, status) VALUES ('" . $get_logged_admin_details["id"] . "', '$product_name', '$product_status')");
                } else {
                    $pr_row = mysqli_fetch_assoc($select_product_lists);
                    $prev_p_status = (string)($pr_row['status'] ?? '');
                    mysqli_query($connection_server, "UPDATE sas_products SET status='$product_status' WHERE vendor_id='" . $get_logged_admin_details["id"] . "' && product_name='$product_name'");
                }
                if ($prev_p_status === null || $prev_p_status !== (string)$product_status) {
                    bc_pricing_notify_status($connection_server, (int)$get_logged_admin_details["id"], 'all', strtoupper($product_name) . ' Product', ((string)$product_status === '1'));
                }
                //Product Status Updated Successfully
                $json_response_array = array("desc" => "Product Status Updated Successfully");
                $json_response_encode = json_encode($json_response_array, true);
            } else {
                //Invalid Product Status
                $json_response_array = array("desc" => "Invalid Product Status");
                $json_response_encode = json_encode($json_response_array, true);
            }
        } else {
            //Invalid Product Name
            $json_response_array = array("desc" => "Invalid Product Name");
            $json_response_encode = json_encode($json_response_array, true);
        }
    } else {
        //Product Name Field Empty
        $json_response_array = array("desc" => "Product Name Field Empty");
        $json_response_encode = json_encode($json_response_array, true);
    }

    $json_response_decode = json_decode($json_response_encode, true);
    $_SESSION["product_purchase_response"] = $json_response_decode["desc"];
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}

$direct_dgv7_service_types = array(
    'airtime' => 'Airtime',
    'shared-data' => 'Shared Data',
    'sme-data' => 'SME Data',
    'cg-data' => 'Corporate Data',
    'dd-data' => 'Direct Data',
    'cable' => 'Cable TV',
    'electric' => 'Electricity',
    'exam' => 'Exam PINs (incl. NBAIS & Examinify)',
    'betting' => 'Betting',
    'bulk-sms' => 'Bulk SMS',
    'identity-verification' => 'Identity Verification (NIN/BVN)',
);

if (isset($_POST["add-direct-dgv7-vendor"])) {
    if (function_exists('bc_validate_csrf')) bc_validate_csrf();
    require_once __DIR__ . '/../func/bc-vtu-runtime.php';
    $raw_host = trim((string)($_POST["dgv7_vendor_url"] ?? ""));
    $api_key_val = trim((string)($_POST["dgv7_vendor_api_key"] ?? ""));
    $selected_services = array_values(array_intersect(
        array_keys($direct_dgv7_service_types),
        array_map('strval', (array)($_POST["dgv7_services"] ?? array()))
    ));
    $parts = bc_vtu_base_parts($raw_host);
    $clean_host = $parts ? preg_replace('/^www\./', '', $parts['host']) : '';
    $self_host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    $self_host = preg_replace('/^www\./', '', $self_host);

    if ($clean_host === '' || $clean_host === $self_host || (function_exists('bc_retired_vtu_provider') && bc_retired_vtu_provider($clean_host))) {
        $_SESSION["product_purchase_response"] = "Error: Enter a valid external DGV7 parent vendor domain (not your own domain).";
    } elseif (empty($selected_services)) {
        $_SESSION["product_purchase_response"] = "Error: Select at least one service to bind to this DGV7 vendor.";
    } else {
        $vid = (int)$get_logged_admin_details["id"];
        $host_esc = mysqli_real_escape_string($connection_server, $clean_host);
        $key_esc = mysqli_real_escape_string($connection_server, $api_key_val);
        $status_val = ($api_key_val !== '') ? '1' : '0';
        $added = 0;
        $updated = 0;
        foreach ($selected_services as $srv) {
            $srv_esc = mysqli_real_escape_string($connection_server, $srv);
            $chk = mysqli_query($connection_server, "SELECT id FROM sas_apis WHERE vendor_id='$vid' AND api_type='$srv_esc' AND api_base_url='$host_esc' LIMIT 1");
            if ($chk && mysqli_num_rows($chk) > 0) {
                $row = mysqli_fetch_assoc($chk);
                if ($key_esc !== '') {
                    mysqli_query($connection_server, "UPDATE sas_apis SET api_key='$key_esc', status='1' WHERE id='" . (int)$row['id'] . "'");
                }
                $updated++;
            } else {
                mysqli_query($connection_server, "INSERT INTO sas_apis (vendor_id, api_type, api_base_url, api_key, status) VALUES ('$vid', '$srv_esc', '$host_esc', '$key_esc', '$status_val')");
                $added++;
            }
        }
        $_SESSION["product_purchase_response"] = "DGV7 Parent Vendor ($clean_host) configured: $added added, $updated updated. Note: Global Airtime uses GlobalAirtime.php -> DGV7 Vendor / Reseller API.";
    }
    header("Location: " . $_SERVER["REQUEST_URI"]);
    exit;
}
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Product Function | " . ($get_all_super_admin_site_details["site_title"]), array("area" => "admin"));
?>

<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "PRODUCT SETTINGS", "crumb" => "Home / Product Settings")); ?><!-- End Page Title -->

    <section class="section dashboard">
        <div class="row g-4">
            <!-- Global Setup -->
            <div class="col-12">
                <div class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
                    <div class="card-header bg-white py-4 border-0 text-center">
                        <div class="bg-primary bg-opacity-10 text-dark-primary rounded-circle d-flex align-items-center justify-content-center mx-auto mb-3" style="width: 80px; height: 80px;">
                        <i class="bi bi-gear-fill fs-1"></i>
                        </div>
                        <h4 class="fw-bold text-dark mb-1">Global Product Setup</h4>
                        <p class="text-muted small">Bulk manage service installations across the entire portal</p>
                    </div>
                    <div class="card-body p-4 p-md-5 bg-light bg-opacity-50">
                        <div class="row justify-content-center">
                            <div class="col-lg-6">
                                <div class="bg-white p-4 rounded-4 shadow-sm border">
                                    <form method="post" action="">
                                        <label class="form-label small fw-bold text-muted mb-3">SET INITIAL STATUS FOR ALL PRODUCTS</label>
                                        <select name="all-product-status" class="form-select form-select-lg rounded-3 mb-4" required>
                                            <option value="" hidden>Choose Status...</option>
                                            <option value="1">Enable All Services</option>
                                            <option value="0">Disable All Services</option>
                                        </select>
                                        <button id="install-all-product" name="install-all-product"
                                            onclick="return confirm('This will reset/install all products to the selected status. Continue?')"
                                            type="submit" class="btn btn-primary btn-lg w-100 rounded-pill fw-bold shadow-sm py-3">
                                            Apply Global Setup
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Connect DGV7 Parent Vendor / Same-Script Reseller API (NON-SAAS Direct Listing) -->
            <div class="col-12">
                <div class="card shadow-sm border-0 rounded-4 overflow-hidden">
                    <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="fw-bold text-dark mb-0"><i class="bi bi-hdd-network me-2 text-primary"></i>Connect DGV7 Parent Vendor / Same-Script API</h5>
                            <p class="text-muted small mb-0">All third-party APIs are already listed directly on each service page. Use this to add another DGV7 vendor domain (on SAAS or another server) directly.</p>
                        </div>
                        <a href="GlobalAirtime.php" class="btn btn-outline-primary btn-sm rounded-pill px-3 fw-bold">Global Airtime DGV7 Setup</a>
                    </div>
                    <div class="card-body p-4 bg-light bg-opacity-50">
                        <form method="post" action="" class="row g-3">
                            <?php if (function_exists('bc_csrf_field')) echo bc_csrf_field(); ?>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-muted">PARENT VENDOR DOMAIN (DGV7 SAAS OR STANDALONE)</label>
                                <input type="text" name="dgv7_vendor_url" class="form-control rounded-3" placeholder="e.g. v6.datagifting.com.ng or partner-vtu.com" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-muted">PARENT VENDOR API KEY (OPTIONAL NOW)</label>
                                <input type="text" name="dgv7_vendor_api_key" class="form-control rounded-3" placeholder="Paste reseller API key from parent vendor">
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-bold text-muted d-block mb-2">SERVICES TO BIND</label>
                                <div class="d-flex flex-wrap gap-3">
                                    <?php foreach ($direct_dgv7_service_types as $srv_slug => $srv_label): ?>
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" name="dgv7_services[]" value="<?php echo htmlspecialchars($srv_slug, ENT_QUOTES, 'UTF-8'); ?>" id="dgv7_srv_<?php echo htmlspecialchars($srv_slug, ENT_QUOTES, 'UTF-8'); ?>" checked>
                                            <label class="form-check-label small fw-semibold" for="dgv7_srv_<?php echo htmlspecialchars($srv_slug, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($srv_label, ENT_QUOTES, 'UTF-8'); ?></label>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div class="col-12">
                                <button type="submit" name="add-direct-dgv7-vendor" class="btn btn-primary rounded-pill px-4 fw-bold">
                                    <i class="bi bi-plug me-1"></i>Add / Update DGV7 Vendor APIs
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <!-- Category Specific Setup -->
            <?php
            $categories = [
                ['name' => 'Telecoms', 'id' => 'telecoms', 'products' => $telecoms_array, 'icon' => 'bi-reception-4', 'type' => 'telecoms', 'ext' => 'png', 'filter' => 'none'],
                ['name' => 'Cable TV', 'id' => 'cable', 'products' => $cable_array, 'icon' => 'bi-tv', 'type' => 'cable', 'ext' => 'jpg', 'filter' => 'none'],
                ['name' => 'Exam PINs', 'id' => 'exam', 'products' => $exam_array, 'icon' => 'bi-mortarboard', 'type' => 'exam', 'ext' => 'jpg', 'filter' => 'none'],
                ['name' => 'Electricity', 'id' => 'electric', 'products' => $electric_array, 'icon' => 'bi-lightning-charge', 'type' => 'electric', 'ext' => 'jpg', 'filter' => 'none'],
                ['name' => 'Betting', 'id' => 'betting', 'products' => $betting_array, 'icon' => 'bi-controller', 'type' => 'betting', 'ext' => 'jpg', 'filter' => 'none']
            ];

            // Special handling for Gift Cards since it has a dedicated setup page
            ?>
            <div class="col-lg-6">
                <div class="card shadow-sm border-0 rounded-4 h-100 border-primary border-opacity-25">
                    <div class="card-body p-4 text-center d-flex flex-column justify-content-center">
                        <div class="bg-primary bg-opacity-10 text-primary rounded-circle d-flex align-items-center justify-content-center mx-auto mb-3" style="width: 80px; height: 80px;">
                            <i class="bi bi-gift fs-1"></i>
                        </div>
                        <h4 class="fw-bold">Gift Card Marketplace</h4>
                        <p class="text-muted small">Access and manage thousands of global gift cards (Amazon, iTunes, etc.) from Reloadly.</p>
                        <a href="GiftCardSetup.php" class="btn btn-primary rounded-pill px-4 fw-bold">Open Gift Card Store</a>
                    </div>
                </div>
            </div>
            <?php

            foreach($categories as $cat):
            ?>
            <div class="col-lg-6">
                <div class="card shadow-sm border-0 rounded-4 h-100">
                    <div class="card-header bg-white py-3 border-0">
                        <h5 class="card-title mb-0 d-flex align-items-center">
                            <i class="bi <?php echo $cat['icon']; ?> me-2 text-primary"></i>
                            <?php echo $cat['name']; ?>
                        </h5>
                    </div>
                    <div class="card-body p-4">
                        <div class="d-flex flex-wrap justify-content-center gap-2 mb-4 p-3 bg-light rounded-4">
                            <?php foreach($cat['products'] as $p): ?>
                                <img alt="<?php echo $p; ?>" id="<?php echo $p; ?>-lg"
                                     src="/asset/<?php echo $p; ?>.<?php echo $cat['ext']; ?>"
                                     onclick="tickProduct(this, '<?php echo $p; ?>', 'api-<?php echo $cat['id']; ?>-name', 'install-<?php echo $cat['id']; ?>', '<?php echo $cat['ext']; ?>');"
                                     class="rounded-3 border cursor-pointer"
                                     style="width: 50px; height: 50px; object-fit: contain; <?php echo $cat['filter']; ?>"/>
                            <?php endforeach; ?>
                        </div>

                        <form method="post" action="">
                            <input id="api-<?php echo $cat['id']; ?>-name" name="product-name" type="text" hidden required />
                            <div class="row g-2">
                                <div class="col-md-8">
                                    <select name="product-status" class="form-select rounded-3" required>
                                        <option value="" hidden>Status...</option>
                                        <option value="1">Enable</option>
                                        <option value="0">Disable</option>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <button id="install-<?php echo $cat['id']; ?>" name="update-product" type="submit"
                                            class="btn btn-primary w-100 rounded-3 fw-bold border-2" style="pointer-events: none; opacity: 0.6;">Update</button>
                                </div>
                            </div>
                        </form>

                        <div class="mt-4 table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0 small">
                                <thead class="bg-light">
                                    <tr><th>Product</th><th class="text-end">Status</th></tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $p_list = "'" . implode("','", $cat['products']) . "'";
                                    $q = mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='".$get_logged_admin_details["id"]."' && product_name IN ($p_list)");
                                    if(mysqli_num_rows($q) > 0){
                                        while($r = mysqli_fetch_assoc($q)){
                                            $s_badge = ($r["status"] == 1) ? '<span class="badge bg-success bg-opacity-10 text-success rounded-pill px-2">Active</span>' : '<span class="badge bg-secondary bg-opacity-10 text-secondary rounded-pill px-2">Inactive</span>';
                                            echo '<tr><td class="fw-bold text-uppercase">'.str_replace("-"," ",$r["product_name"]).'</td><td class="text-end">'.$s_badge.'</td></tr>';
                                        }
                                    } else {
                                        echo '<tr><td colspan="2" class="text-center text-muted py-3">No products installed in this category</td></tr>';
                                    }
                                    ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </section>
    





<?php bc_adm_foot(array("area" => "admin")); ?>
