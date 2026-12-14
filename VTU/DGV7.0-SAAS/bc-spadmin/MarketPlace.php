<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-spadmin-config.php");

require_once __DIR__ . '/../func/bc-marketplace-catalog.php';
require_once __DIR__ . '/../func/bc-price-input.php';
$catalog_synced = bc_marketplace_sync_bundled($connection_server);

$category_labels = [
    '' => 'All Categories',
    'airtime' => 'Airtime',
    'intl-airtime' => 'Global Airtime',
    'shared-data' => 'Shared Data',
    'sme-data' => 'SME Data',
    'cg-data' => 'Corporate Data',
    'dd-data' => 'Direct Data',
    'cable' => 'Cable TV',
    'electric' => 'Electricity',
    'exam' => 'Exam PINs',
    'betting' => 'Betting',
    'bulk-sms' => 'Bulk SMS',
    'datacard' => 'Data Card',
    'rechargecard' => 'Recharge Card',
    'esim' => 'Travel eSIM',
    'virtual-card' => 'Virtual Card',
    'intl-transfer' => 'Intl Transfer',
    'gift-card' => 'Gift Card',
    'identity-verification' => 'Identity Verification',
    'payment-gateway' => 'Payment Gateway',
];

$redirect_query = [];
foreach (['searchq', 'cat', 'vis', 'page'] as $qk) {
    if (isset($_GET[$qk]) && $_GET[$qk] !== '') {
        $redirect_query[$qk] = (string)$_GET[$qk];
    }
}
$redirect_url = 'MarketPlace.php' . ($redirect_query ? ('?' . http_build_query($redirect_query)) : '');

// 1. Single Toggle Public / Private
if (isset($_POST['toggle_status']) && is_numeric($_POST['listing_id'] ?? null)) {
    if (!function_exists('bc_validate_csrf')) { http_response_code(503); exit('Verification unavailable.'); }
    bc_validate_csrf();
    $lid = (int)$_POST['listing_id'];
    $new_status = ((int)($_POST['new_status'] ?? 2) === 1) ? 1 : 2;
    if (mysqli_query($connection_server, "UPDATE sas_api_marketplace_listings SET status='$new_status' WHERE id='$lid'")) {
        $_SESSION['product_purchase_response'] = $new_status === 1
            ? "Listing #$lid set to Public."
            : "Listing #$lid set to Private.";
    } else {
        $_SESSION['product_purchase_response'] = "Error: Could not update listing status.";
    }
    header("Location: " . $redirect_url);
    exit();
}

// 2. Single Inline Price Update
if (isset($_POST['update_single_price']) && is_numeric($_POST['listing_id'] ?? null)) {
    if (!function_exists('bc_validate_csrf')) { http_response_code(503); exit('Verification unavailable.'); }
    bc_validate_csrf();
    $lid = (int)$_POST['listing_id'];
    $price = bc_price_input($_POST['single_price'] ?? null);
    if ($price === null) {
        $_SESSION['product_purchase_response'] = "Error: Enter a valid non-negative price.";
    } elseif (mysqli_query($connection_server, "UPDATE sas_api_marketplace_listings SET price='$price' WHERE id='$lid'")) {
        $_SESSION['product_purchase_response'] = "Listing #$lid price updated to ₦" . number_format((float)$price, 2) . ".";
    } else {
        $_SESSION['product_purchase_response'] = "Error: Could not update price.";
    }
    header("Location: " . $redirect_url);
    exit();
}

// 3. Bulk Actions (Make Public, Make Private, Bulk Price Update, Save All Inline Prices, Bulk Delete)
if (!empty($_POST['bulk_action'])) {
    if (!function_exists('bc_validate_csrf')) { http_response_code(503); exit('Verification unavailable.'); }
    bc_validate_csrf();
    $bulk_action = trim((string)$_POST['bulk_action']);
    $selected_ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['selected_ids'] ?? [])), function ($v) {
        return $v > 0;
    })));

    if ($bulk_action === 'save_inline_prices') {
        $inline_prices = (array)($_POST['inline_prices'] ?? []);
        $updated = 0;
        $invalid = 0;
        foreach ($inline_prices as $raw_id => $raw_price) {
            $id = (int)$raw_id;
            if ($id <= 0) continue;
            $price = bc_price_input($raw_price);
            if ($price === null) {
                $invalid++;
                continue;
            }
            if (mysqli_query($connection_server, "UPDATE sas_api_marketplace_listings SET price='$price' WHERE id='$id'")) {
                $updated++;
            }
        }
        $_SESSION['product_purchase_response'] = "Saved prices for $updated API listing(s)." . ($invalid > 0 ? " ($invalid invalid skipped)" : "");
        header("Location: " . $redirect_url);
        exit();
    }

    if (empty($selected_ids)) {
        $_SESSION['product_purchase_response'] = "Select at least one API listing first.";
        header("Location: " . $redirect_url);
        exit();
    }

    $id_list = implode(',', $selected_ids);
    $count = count($selected_ids);

    if ($bulk_action === 'make_public') {
        mysqli_query($connection_server, "UPDATE sas_api_marketplace_listings SET status='1' WHERE id IN ($id_list)");
        $_SESSION['product_purchase_response'] = "$count API listing(s) set to Public.";
    } elseif ($bulk_action === 'make_private') {
        mysqli_query($connection_server, "UPDATE sas_api_marketplace_listings SET status='2' WHERE id IN ($id_list)");
        $_SESSION['product_purchase_response'] = "$count API listing(s) set to Private.";
    } elseif ($bulk_action === 'bulk_price') {
        $price = bc_price_input($_POST['bulk_price'] ?? null);
        if ($price === null) {
            $_SESSION['product_purchase_response'] = "Error: Enter a valid non-negative bulk price.";
        } else {
            mysqli_query($connection_server, "UPDATE sas_api_marketplace_listings SET price='$price' WHERE id IN ($id_list)");
            $_SESSION['product_purchase_response'] = "Updated price to ₦" . number_format((float)$price, 2) . " for $count selected API listing(s).";
        }
    } elseif ($bulk_action === 'bulk_delete') {
        mysqli_query($connection_server, "DELETE FROM sas_api_marketplace_listings WHERE id IN ($id_list)");
        $_SESSION['product_purchase_response'] = "Removed $count API listing(s).";
    }
    header("Location: " . $redirect_url);
    exit();
}

// 4. Single Delete Action
if (isset($_POST['deleteID']) && is_numeric($_POST['deleteID'])) {
    if (!function_exists('bc_validate_csrf')) { http_response_code(503); exit('Verification unavailable.'); }
    bc_validate_csrf();
    $did = (int)$_POST['deleteID'];
    if (mysqli_query($connection_server, "DELETE FROM sas_api_marketplace_listings WHERE id='$did'")) {
        $_SESSION['product_purchase_response'] = "Marketplace listing removed successfully.";
    } else {
        $_SESSION['product_purchase_response'] = "Error: Could not remove listing.";
    }
    header("Location: " . $redirect_url);
    exit();
}
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head('', array("area" => "spadmin"));
?>
<link href="../assets-2/vendor/quill/quill.snow.css" rel="stylesheet">
<link href="../assets-2/vendor/quill/quill.bubble.css" rel="stylesheet">
<?php bc_adm_sidebar(array("area" => "spadmin")); ?>
<?php bc_adm_topbar(array("area" => "spadmin", "title" => "MARKETPLACE", "crumb" => "Home / MarketPlace")); ?>

<section class="section dashboard">
    <div class="row g-4">
        <div class="col-12">
            <?php
                $page_num = (isset($_GET["page"]) && is_numeric($_GET["page"]) && $_GET["page"] >= 1) ? (int)$_GET["page"] : 1;
                $limit = 40;
                $offset = ($page_num - 1) * $limit;

                $searchq = isset($_GET["searchq"]) ? trim(strip_tags($_GET["searchq"])) : "";
                $cat_filter = isset($_GET["cat"]) ? trim(strip_tags(strtolower($_GET["cat"]))) : "";
                if (!array_key_exists($cat_filter, $category_labels)) $cat_filter = "";
                $vis_filter = isset($_GET["vis"]) ? trim(strip_tags($_GET["vis"])) : "";
                if (!in_array($vis_filter, ["", "1", "2"], true)) $vis_filter = "";

                $where_parts = ["1=1"];
                if ($searchq !== "") {
                    $search_esc = mysqli_real_escape_string($connection_server, $searchq);
                    $where_parts[] = "(api_website LIKE '%$search_esc%' OR api_type LIKE '%$search_esc%' OR description LIKE '%$search_esc%' OR price LIKE '%$search_esc%')";
                }
                if ($cat_filter !== "") {
                    $cat_esc = mysqli_real_escape_string($connection_server, $cat_filter);
                    $where_parts[] = "api_type='$cat_esc'";
                }
                if ($vis_filter !== "") {
                    $where_parts[] = "status='$vis_filter'";
                }
                $search_statement = " WHERE " . implode(" AND ", $where_parts);

                $summary_q = mysqli_query($connection_server, "SELECT COUNT(*) AS total, SUM(CASE WHEN status=1 THEN 1 ELSE 0 END) AS pub_cnt, SUM(CASE WHEN status!=1 THEN 1 ELSE 0 END) AS priv_cnt FROM sas_api_marketplace_listings");
                $summary_row = $summary_q ? mysqli_fetch_assoc($summary_q) : ['total' => 0, 'pub_cnt' => 0, 'priv_cnt' => 0];

                $total_filtered_q = mysqli_query($connection_server, "SELECT COUNT(*) AS cnt FROM sas_api_marketplace_listings $search_statement");
                $total_filtered = (int)(($total_filtered_q ? mysqli_fetch_assoc($total_filtered_q)['cnt'] : 0) ?? 0);
                $total_pages = max(1, (int)ceil($total_filtered / $limit));

                $get_listings = mysqli_query($connection_server, "SELECT * FROM sas_api_marketplace_listings $search_statement ORDER BY api_type ASC, id DESC LIMIT $limit OFFSET $offset");

                $base_params = [];
                if ($searchq !== "") $base_params['searchq'] = $searchq;
                if ($cat_filter !== "") $base_params['cat'] = $cat_filter;
                if ($vis_filter !== "") $base_params['vis'] = $vis_filter;
            ?>

            <style>
                .product-card { transition: all 0.25s cubic-bezier(.25,.8,.25,1); border: 1px solid #edf2f7; position: relative; }
                .product-card:hover { transform: translateY(-3px); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.08) !important; }
                .product-card.is-selected { border-color: #0d6efd; box-shadow: 0 0 0 2px rgba(13,110,253,.2) !important; }
                .module-icon { width: 48px; height: 48px; background: color-mix(in srgb, var(--brand, #0f766e) 12%, transparent); color: var(--brand-ink, var(--brand, #0f766e)); display: flex; align-items: center; justify-content: center; border-radius: 12px; }
                .price-tag { font-size: 1.15rem; font-weight: 800; color: #1a202c; }
                .card-select-wrap { position: absolute; top: 16px; left: 16px; z-index: 2; }
                .status-badge { position: absolute; top: 16px; right: 16px; }
            </style>

            <div class="card shadow-sm border-0 rounded-4 mb-4">
                <div class="card-body p-4">
                    <div class="row align-items-center g-3 mb-3">
                        <div class="col-lg-6">
                            <h5 class="fw-bold mb-1 text-primary">Marketplace Management</h5>
                            <p class="small text-muted mb-2">
                                All bundled &amp; platform APIs are automatically seeded (Private by default). Make single or multiple listings Public/Private and update prices individually or in bulk.
                            </p>
                            <div class="d-flex flex-wrap gap-2">
                                <span class="badge bg-dark rounded-pill px-3 py-2">Total: <?php echo (int)$summary_row['total']; ?></span>
                                <span class="badge bg-success rounded-pill px-3 py-2">Public: <?php echo (int)$summary_row['pub_cnt']; ?></span>
                                <span class="badge bg-secondary rounded-pill px-3 py-2">Private: <?php echo (int)$summary_row['priv_cnt']; ?></span>
                            </div>
                            <?php if (!$catalog_synced): ?>
                                <p role="alert" class="text-danger small mt-2 mb-0">Catalogue sync skipped/locked; existing listings unchanged.</p>
                            <?php endif; ?>
                        </div>
                        <div class="col-lg-6 text-lg-end d-flex flex-wrap justify-content-lg-end gap-2">
                            <a href="CreateAPI.php" class="btn btn-primary rounded-pill px-4 fw-bold"><i class="bi bi-plus-lg me-1"></i>Add Custom API</a>
                            <a href="MarketPlace.php" class="btn btn-light rounded-pill px-4 border"><i class="bi bi-arrow-clockwise me-1"></i>Sync &amp; Refresh</a>
                        </div>
                    </div>

                    <form method="get" action="MarketPlace.php" class="row g-2 align-items-center">
                        <div class="col-md-4">
                            <input name="searchq" type="text" value="<?php echo htmlspecialchars($searchq, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Search provider domain, type, price..." class="form-control rounded-pill px-3" />
                        </div>
                        <div class="col-md-3">
                            <select name="cat" class="form-select rounded-pill px-3">
                                <?php foreach ($category_labels as $ck => $cl): ?>
                                    <option value="<?php echo htmlspecialchars($ck, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $cat_filter === $ck ? 'selected' : ''; ?>><?php echo htmlspecialchars($cl, ENT_QUOTES, 'UTF-8'); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <select name="vis" class="form-select rounded-pill px-3">
                                <option value="" <?php echo $vis_filter === '' ? 'selected' : ''; ?>>All Visibility</option>
                                <option value="1" <?php echo $vis_filter === '1' ? 'selected' : ''; ?>>Public Only</option>
                                <option value="2" <?php echo $vis_filter === '2' ? 'selected' : ''; ?>>Private Only</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-primary w-100 rounded-pill fw-bold">Filter</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Bulk Actions Bar -->
            <form method="post" action="<?php echo htmlspecialchars($redirect_url, ENT_QUOTES, 'UTF-8'); ?>" id="bulkMarketplaceForm">
                <?php echo bc_csrf_field(); ?>
                <div class="card shadow-sm border-0 rounded-4 mb-4 bg-light">
                    <div class="card-body p-3 d-flex flex-wrap align-items-center justify-content-between gap-3">
                        <div class="d-flex align-items-center gap-3">
                            <div class="form-check mb-0">
                                <input class="form-check-input" type="checkbox" id="selectAllListings" onchange="toggleSelectAllListings(this)">
                                <label class="form-check-label fw-bold small" for="selectAllListings">Select All on Page (<span id="selectedCount">0</span>)</label>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <button type="submit" name="bulk_action" value="make_public" class="btn btn-success btn-sm rounded-pill px-3 fw-bold">
                                <i class="bi bi-eye me-1"></i>Make Selected Public
                            </button>
                            <button type="submit" name="bulk_action" value="make_private" class="btn btn-secondary btn-sm rounded-pill px-3 fw-bold">
                                <i class="bi bi-eye-slash me-1"></i>Make Selected Private
                            </button>
                            <div class="input-group input-group-sm" style="width: 230px;">
                                <span class="input-group-text bg-white">₦</span>
                                <input type="number" step="0.01" min="0" name="bulk_price" class="form-control" placeholder="Bulk price">
                                <button type="submit" name="bulk_action" value="bulk_price" class="btn btn-primary fw-bold">Set Price</button>
                            </div>
                            <button type="submit" name="bulk_action" value="save_inline_prices" class="btn btn-outline-primary btn-sm rounded-pill px-3 fw-bold">
                                <i class="bi bi-check2-all me-1"></i>Save All Edited Prices
                            </button>
                            <button type="submit" name="bulk_action" value="bulk_delete" class="btn btn-outline-danger btn-sm rounded-pill px-3 fw-bold" onclick="return confirm('Delete all selected listings? Bundled adapters are rediscovered on next sync.');">
                                <i class="bi bi-trash me-1"></i>Delete Selected
                            </button>
                        </div>
                    </div>
                </div>
            </form>

            <div class="row g-4 mb-5">
                <?php if ($get_listings && mysqli_num_rows($get_listings) > 0):
                    while ($listing = mysqli_fetch_assoc($get_listings)):
                        $lid = (int)$listing['id'];
                        $api_website = str_replace(["//www.","/","http:","https:"],"",$listing["api_website"]);
                        $api_type = strtoupper(str_replace(["_","-"]," ",$listing["api_type"]));
                        $is_public = ((int)$listing["status"] === 1);
                        $status_label = $is_public
                            ? '<span class="badge bg-success rounded-pill">Public</span>'
                            : '<span class="badge bg-secondary rounded-pill">Private</span>';
                ?>
                <div class="col-md-6 col-lg-4 col-xl-3">
                    <div class="card h-100 shadow-sm rounded-4 p-2 product-card bg-white" id="listingCard-<?php echo $lid; ?>">
                        <div class="card-select-wrap">
                            <input class="form-check-input listing-checkbox" type="checkbox" form="bulkMarketplaceForm" name="selected_ids[]" value="<?php echo $lid; ?>" onchange="updateSelectedCount()" style="width:1.15rem;height:1.15rem;">
                        </div>
                        <div class="status-badge"><?php echo $status_label; ?></div>

                        <div class="card-body d-flex flex-column p-4 pt-5">
                            <div class="d-flex align-items-center gap-3 mb-2">
                                <div class="module-icon flex-shrink-0">
                                    <i class="bi bi-cpu-fill fs-4"></i>
                                </div>
                                <div class="min-w-0">
                                    <span class="badge bg-primary bg-opacity-10 text-primary rounded-pill px-2 py-1 small fw-bold mb-1 d-inline-block"><?php echo htmlspecialchars($api_type, ENT_QUOTES, 'UTF-8'); ?></span>
                                    <h6 class="fw-bold mb-0 text-dark text-truncate" title="https://<?php echo htmlspecialchars($api_website, ENT_QUOTES, 'UTF-8'); ?>">https://<?php echo htmlspecialchars($api_website, ENT_QUOTES, 'UTF-8'); ?></h6>
                                </div>
                            </div>

                            <div class="price-tag mb-2">₦<?php echo number_format((float)$listing["price"], 2); ?></div>

                            <p class="small text-muted mb-3 flex-grow-1" style="display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; line-height: 1.5;">
                                <?php echo htmlspecialchars(strip_tags((string)$listing["description"]), ENT_QUOTES, 'UTF-8'); ?>
                            </p>

                            <!-- Single Inline Price Update -->
                            <form method="post" action="<?php echo htmlspecialchars($redirect_url, ENT_QUOTES, 'UTF-8'); ?>" class="mb-2">
                                <?php echo bc_csrf_field(); ?>
                                <input type="hidden" name="listing_id" value="<?php echo $lid; ?>">
                                <div class="input-group input-group-sm">
                                    <span class="input-group-text bg-light">₦</span>
                                    <input type="number" step="0.01" min="0" name="single_price" value="<?php echo htmlspecialchars((string)$listing['price'], ENT_QUOTES, 'UTF-8'); ?>" class="form-control inline-price-mirror" data-listing-id="<?php echo $lid; ?>" aria-label="Price for listing <?php echo $lid; ?>">
                                    <button type="submit" name="update_single_price" value="1" class="btn btn-outline-primary fw-bold">Save</button>
                                </div>
                            </form>
                            <input type="hidden" form="bulkMarketplaceForm" name="inline_prices[<?php echo $lid; ?>]" id="inlinePriceHidden-<?php echo $lid; ?>" value="<?php echo htmlspecialchars((string)$listing['price'], ENT_QUOTES, 'UTF-8'); ?>">

                            <div class="mt-auto pt-2 border-top d-grid gap-2">
                                <!-- Single Toggle Public / Private -->
                                <form method="post" action="<?php echo htmlspecialchars($redirect_url, ENT_QUOTES, 'UTF-8'); ?>">
                                    <?php echo bc_csrf_field(); ?>
                                    <input type="hidden" name="listing_id" value="<?php echo $lid; ?>">
                                    <input type="hidden" name="new_status" value="<?php echo $is_public ? 2 : 1; ?>">
                                    <button type="submit" name="toggle_status" value="1" class="btn <?php echo $is_public ? 'btn-outline-secondary' : 'btn-success'; ?> btn-sm w-100 rounded-pill fw-bold">
                                        <i class="bi <?php echo $is_public ? 'bi-eye-slash' : 'bi-eye'; ?> me-1"></i>
                                        <?php echo $is_public ? 'Make Private' : 'Make Public'; ?>
                                    </button>
                                </form>

                                <div class="d-flex gap-2">
                                    <a href="/bc-spadmin/ApiEdit.php?apiID=<?php echo $lid; ?>" class="btn btn-primary btn-sm flex-grow-1 rounded-pill fw-bold"><i class="bi bi-pencil me-1"></i>EDIT</a>
                                    <a href="/bc-spadmin/ApiUpload.php?apiID=<?php echo $lid; ?>" class="btn btn-outline-info btn-sm flex-grow-1 rounded-pill fw-bold"><i class="bi bi-upload me-1"></i>FILES</a>
                                    <form method="post" action="<?php echo htmlspecialchars($redirect_url, ENT_QUOTES, 'UTF-8'); ?>" onsubmit="return confirm('Remove listing? Bundled adapters are rediscovered automatically; use Private to keep them inactive.');">
                                        <?php echo bc_csrf_field(); ?>
                                        <button name="deleteID" value="<?php echo $lid; ?>" class="btn btn-outline-danger btn-sm rounded-pill fw-bold"><i class="bi bi-trash"></i></button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endwhile; else: ?>
                <div class="col-12 text-center py-5">
                    <img src="../asset/ooops.gif" class="img-fluid mb-4" style="max-height: 200px;">
                    <h4 class="text-muted fw-bold">No Listings Found</h4>
                    <p class="text-muted">Your filter did not return any API listings.</p>
                </div>
                <?php endif; ?>
            </div>

            <div class="card-footer bg-white py-4 border-0 rounded-4">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 px-3">
                    <div class="small text-muted">Page <?php echo $page_num; ?> of <?php echo $total_pages; ?> (<?php echo $total_filtered; ?> listings)</div>
                    <div class="d-flex gap-2">
                        <?php if ($page_num > 1): ?>
                            <a href="MarketPlace.php?<?php echo http_build_query(array_merge($base_params, ['page' => $page_num - 1])); ?>" class="btn btn-outline-primary btn-sm px-4 rounded-pill">Previous</a>
                        <?php endif; ?>
                        <?php if ($page_num < $total_pages): ?>
                            <a href="MarketPlace.php?<?php echo http_build_query(array_merge($base_params, ['page' => $page_num + 1])); ?>" class="btn btn-primary btn-sm px-4 rounded-pill shadow-sm">Next Page</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<script>
function updateSelectedCount() {
    var boxes = document.querySelectorAll('.listing-checkbox');
    var count = 0;
    boxes.forEach(function (cb) {
        var card = document.getElementById('listingCard-' + cb.value);
        if (cb.checked) {
            count++;
            if (card) card.classList.add('is-selected');
        } else {
            if (card) card.classList.remove('is-selected');
        }
    });
    var el = document.getElementById('selectedCount');
    if (el) el.textContent = count;
}
function toggleSelectAllListings(master) {
    document.querySelectorAll('.listing-checkbox').forEach(function (cb) {
        cb.checked = master.checked;
    });
    updateSelectedCount();
}
document.querySelectorAll('.inline-price-mirror').forEach(function (inp) {
    inp.addEventListener('input', function () {
        var id = this.getAttribute('data-listing-id');
        var hidden = document.getElementById('inlinePriceHidden-' + id);
        if (hidden) hidden.value = this.value;
    });
});
</script>

<?php bc_adm_foot(array("area" => "spadmin")); ?>
