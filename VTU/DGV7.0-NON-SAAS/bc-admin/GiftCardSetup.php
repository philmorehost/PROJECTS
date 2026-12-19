<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-admin-config.php");
include("../func/bc-giftcard-func.php");
include_once(__DIR__ . "/../func/bc-pricing-notifications.php");

$vid = (int)$get_logged_admin_details['id'];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') bc_validate_csrf(true);

$gc_cache_dir = __DIR__ . '/../asset/gift-card/';
$gc_resolve_setup_img = static function ($pid, $logoUrl = '') use ($gc_cache_dir) {
    $pid = (int)$pid;
    if ($pid > 0 && is_file($gc_cache_dir . $pid . '.png')) {
        return '../asset/gift-card/' . $pid . '.png';
    }
    $cand = trim((string)$logoUrl);
    if ($cand !== '' && preg_match('#^https?://#i', $cand)) {
        return $cand;
    }
    return '../asset/dash_unknown.jpg';
};

$gc_format_global_row = static function (array $r) use ($gc_resolve_setup_img) {
    $pid = (int)$r['reloadly_product_id'];
    $logo = (string)($r['logo_url'] ?? '');
    return [
        'productId' => $pid,
        'productName' => (string)($r['product_name'] ?? ''),
        'logoUrls' => $logo !== '' ? [$logo] : [],
        'img' => $gc_resolve_setup_img($pid, $logo),
        'minRecipientDenomination' => (float)($r['min_value'] ?? 0),
        'maxRecipientDenomination' => (float)($r['max_value'] ?? 0),
        'recipientCurrencyCode' => (string)(($r['currency_code'] ?? '') ?: 'USD'),
        'brand' => [
            'categoryId' => (int)($r['category_id'] ?? 0),
            'categoryName' => (string)(($r['category_name'] ?? '') ?: 'General')
        ],
        'denominationType' => (string)(($r['denomination_type'] ?? '') ?: 'FIXED'),
        'fixedRecipientDenominations' => json_decode((string)($r['fixed_values'] ?? '[]'), true) ?: [],
        'country' => ['isoName' => (string)($r['country_code'] ?? '')],
        'redeemInstruction' => [
            'concise' => (string)($r['description'] ?? ''),
            'verbose' => (string)($r['redemption_instructions'] ?? '')
        ]
    ];
};

$gc_format_reloadly_row = static function (array $p) use ($gc_resolve_setup_img) {
    $pid = (int)($p['productId'] ?? 0);
    $logo = (string)($p['logoUrls'][0] ?? '');
    $p['productId'] = $pid;
    $p['img'] = $gc_resolve_setup_img($pid, $logo);
    return $p;
};

// AJAX: Bulk Install
if (isset($_POST['action']) && $_POST['action'] == 'bulk_install') {
    $products = json_decode($_POST['products_json'], true);
    $success_count = 0;
    $installed_pids = [];
    $errors = [];

    if (is_array($products)) {
        foreach ($products as $product) {
            $pid = (int)($product['productId'] ?? $product['reloadly_product_id'] ?? 0);
            if ($pid <= 0) continue;
            $name = mysqli_real_escape_string($connection_server, $product['productName'] ?? $product['product_name'] ?? 'Unknown Product');
            $logo = mysqli_real_escape_string($connection_server, ($product['logoUrls'][0] ?? $product['logo_url'] ?? ''));

            $brand = $product['brand'] ?? [];
            $cat_id = (int)($brand['categoryId'] ?? 0);
            $cat_name = mysqli_real_escape_string($connection_server, $brand['categoryName'] ?? 'General');

            $redeem = $product['redeemInstruction'] ?? [];
            $desc = mysqli_real_escape_string($connection_server, $redeem['concise'] ?? '');
            $instr = mysqli_real_escape_string($connection_server, $redeem['verbose'] ?? '');

            $default_markup = (float)($get_logged_admin_details['default_giftcard_markup'] ?? 0);
            $sql = "INSERT INTO `sas_vendor_giftcard_products` (vendor_id, reloadly_product_id, product_name, logo_url, category_id, category_name, description, redemption_instructions, vendor_markup, status)
                    VALUES ('$vid', '$pid', '$name', '$logo', '$cat_id', '$cat_name', '$desc', '$instr', '$default_markup', 1)
                    ON DUPLICATE KEY UPDATE product_name='$name', logo_url='$logo', category_id='$cat_id', category_name='$cat_name', description='$desc', redemption_instructions='$instr', status=1";

            if (mysqli_query($connection_server, $sql)) {
                $success_count++;
                $installed_pids[] = $pid;
            } else {
                $errors[] = "$name: " . mysqli_error($connection_server);
            }
        }
    }

    if ($success_count > 0) {
        bc_pricing_notify_status($connection_server, $vid, 'gift-card', $success_count . ' Gift Card Product(s)', true);
    }
    header('Content-Type: application/json');
    echo json_encode(['status' => ($success_count > 0 ? 'success' : 'error'), 'count' => $success_count, 'installed_ids' => $installed_pids, 'errors' => $errors]);
    exit;
}

// AJAX: Install Product
if (isset($_POST['action']) && $_POST['action'] == 'install') {
    header('Content-Type: application/json');
    $product = json_decode($_POST['product_data'], true);
    if ($product) {
        $pid = (int)($product['productId'] ?? $product['reloadly_product_id'] ?? 0);
        if ($pid <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid Product ID from source.']);
            exit;
        }
        $name = mysqli_real_escape_string($connection_server, $product['productName'] ?? $product['product_name'] ?? 'Unknown Product');
        $logo = mysqli_real_escape_string($connection_server, ($product['logoUrls'][0] ?? $product['logo_url'] ?? ''));

        $brand = $product['brand'] ?? [];
        $cat_id = (int)($brand['categoryId'] ?? 0);
        $cat_name = mysqli_real_escape_string($connection_server, $brand['categoryName'] ?? 'General');

        $redeem = $product['redeemInstruction'] ?? [];
        $desc = mysqli_real_escape_string($connection_server, $redeem['concise'] ?? '');
        $instr = mysqli_real_escape_string($connection_server, $redeem['verbose'] ?? '');

        $default_markup = (float)($get_logged_admin_details['default_giftcard_markup'] ?? 0);
        $sql = "INSERT INTO `sas_vendor_giftcard_products` (vendor_id, reloadly_product_id, product_name, logo_url, category_id, category_name, description, redemption_instructions, vendor_markup, status)
                VALUES ('$vid', '$pid', '$name', '$logo', '$cat_id', '$cat_name', '$desc', '$instr', '$default_markup', 1)
                ON DUPLICATE KEY UPDATE product_name='$name', logo_url='$logo', category_id='$cat_id', category_name='$cat_name', description='$desc', redemption_instructions='$instr', status=1";

        if (mysqli_query($connection_server, $sql)) {
            $raw_name = trim((string)($product['productName'] ?? $product['product_name'] ?? ('Gift Card #' . $pid)));
            bc_pricing_notify_status($connection_server, $vid, 'gift-card', $raw_name, true);
            echo json_encode(['status' => 'success', 'product_id' => $pid]);
        } else {
            echo json_encode(['status' => 'error', 'message' => mysqli_error($connection_server)]);
        }
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Invalid product payload.']);
    }
    exit;
}

$gc_load_country_payload = static function ($country, $search, $page, $source) use ($connection_server, $vid, $gc_format_global_row, $gc_format_reloadly_row) {
    $page = max(1, (int)$page);
    $livePageSize = 48;

    $installed_ids = [];
    $q_inst = mysqli_query($connection_server, "SELECT reloadly_product_id FROM `sas_vendor_giftcard_products` WHERE vendor_id='$vid'");
    if ($q_inst) {
        while ($r = mysqli_fetch_assoc($q_inst)) {
            $installed_ids[] = (int)$r['reloadly_product_id'];
        }
    }

    if ($source !== 'live') {
        $q_cached = bc_q("SELECT * FROM sas_global_giftcard_products WHERE country_code=? ORDER BY product_name ASC", [$country]);
        $cached_items = [];
        if ($q_cached) {
            while ($r = mysqli_fetch_assoc($q_cached)) {
                $cached_items[] = $gc_format_global_row($r);
            }
        }
        if (!empty($cached_items)) {
            return [
                'mode' => 'cache',
                'country' => $country,
                'page' => $page,
                'totalPages' => max(1, (int)ceil(count($cached_items) / 24)),
                'totalElements' => count($cached_items),
                'items' => $cached_items,
                'installedIds' => $installed_ids,
            ];
        }
    }

    // Fallback to live Reloadly API when global cache for this country is empty or live requested
    $token = getReloadlyAccessToken($vid);
    $live_items = [];
    $totalPages = 1;
    $totalElements = 0;
    if ($token && $token != "MOCK_TOKEN") {
        $resp = fetchReloadlyProducts($token, $country, $page, $livePageSize, $search);
        if (is_array($resp) && !empty($resp['content']) && is_array($resp['content'])) {
            foreach ($resp['content'] as $p) {
                $live_items[] = $gc_format_reloadly_row($p);
            }
            $totalPages = max(1, (int)($resp['totalPages'] ?? 1));
            $totalElements = (int)($resp['totalElements'] ?? count($live_items));
        }
    }

    return [
        'mode' => 'live',
        'country' => $country,
        'page' => $page,
        'totalPages' => $totalPages,
        'totalElements' => $totalElements,
        'items' => $live_items,
        'installedIds' => $installed_ids,
    ];
};

// Search & Filter Params
$country = strtoupper((string)($_GET['country'] ?? 'US'));
if (!preg_match('/^[A-Z]{2}$/D', $country)) $country = 'US';
$search = substr((string)($_GET['search'] ?? ''), 0, 150);
$page = max(1, (int)($_GET['page'] ?? 1));
$source = (($_GET['source'] ?? '') === 'live') ? 'live' : 'cache';

// Fast AJAX JSON endpoint for 0-reload country/page switching & prefetching
if (isset($_GET['ajax']) && $_GET['ajax'] === 'list') {
    if (ob_get_length()) ob_clean();
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($gc_load_country_payload($country, $search, $page, $source), JSON_UNESCAPED_SLASHES);
    exit;
}

// Diagnostic: Check if global library is empty
$q_global_check = mysqli_query($connection_server, "SELECT id FROM `sas_global_giftcard_products` LIMIT 1");
$global_is_empty = (!$q_global_check || mysqli_num_rows($q_global_check) == 0);

$initial_payload = $gc_load_country_payload($country, $search, $page, $source);
$installed_lookup = array_flip($initial_payload['installedIds']);
$page_size = 24;

$initial_items = $initial_payload['items'];
if ($initial_payload['mode'] === 'cache' && $search !== '') {
    $qLower = strtolower($search);
    $initial_items = array_values(array_filter($initial_items, static function ($p) use ($qLower) {
        return strpos(strtolower((string)($p['productName'] ?? '')), $qLower) !== false;
    }));
}
$initial_slice = ($initial_payload['mode'] === 'cache')
    ? array_slice($initial_items, ($page - 1) * $page_size, $page_size)
    : array_slice($initial_items, 0, $page_size);
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Gift Card Setup | " . ($get_all_super_admin_site_details["site_title"]), array("area" => "admin"));
?>
<style>
        .product-card { transition: all 0.25s; border: 1px solid #eee; }
        .product-card:hover { transform: translateY(-4px); box-shadow: 0 10px 20px rgba(0,0,0,0.05); }
        .logo-placeholder { width: 60px; height: 60px; object-fit: contain; }
        .gc-setup-pager .btn { border-radius: 0.75rem; font-weight: 600; min-width: 38px; }
    </style>
<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "GIFT CARD SETUP", "crumb" => "Home / Gift Card Setup")); ?>
      
      <?php if($global_is_empty): ?>
      <div class="alert alert-danger border-0 shadow-sm mb-3">
          <i class="bi bi-exclamation-octagon-fill me-2"></i>
          <strong>Global Library Empty:</strong> Please go to <a href="GiftCard.php" class="fw-bold text-decoration-underline">API Manager</a> and click "Sync Global Library" to populate product details.
      </div>
      <?php endif; ?>

    <section class="section">
        <div class="card shadow-sm border-0 rounded-4 mb-4">
            <div class="card-body p-4">
                <form method="get" id="filterForm" class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Country</label>
                        <select name="country" id="countrySelect" class="form-select">
                            <option value="US" <?php echo $country=='US'?'selected':''; ?>>United States</option>
                            <option value="NG" <?php echo $country=='NG'?'selected':''; ?>>Nigeria</option>
                            <option value="GB" <?php echo $country=='GB'?'selected':''; ?>>United Kingdom</option>
                            <option value="CA" <?php echo $country=='CA'?'selected':''; ?>>Canada</option>
                            <option value="GH" <?php echo $country=='GH'?'selected':''; ?>>Ghana</option>
                            <option value="KE" <?php echo $country=='KE'?'selected':''; ?>>Kenya</option>
                            <option value="ZA" <?php echo $country=='ZA'?'selected':''; ?>>South Africa</option>
                            <option value="AE" <?php echo $country=='AE'?'selected':''; ?>>United Arab Emirates</option>
                            <option value="FR" <?php echo $country=='FR'?'selected':''; ?>>France</option>
                            <option value="DE" <?php echo $country=='DE'?'selected':''; ?>>Germany</option>
                            <option value="IN" <?php echo $country=='IN'?'selected':''; ?>>India</option>
                            <option value="CN" <?php echo $country=='CN'?'selected':''; ?>>China</option>
                            <option value="AU" <?php echo $country=='AU'?'selected':''; ?>>Australia</option>
                            <option value="IE" <?php echo $country=='IE'?'selected':''; ?>>Ireland</option>
                            <option value="NL" <?php echo $country=='NL'?'selected':''; ?>>Netherlands</option>
                            <option value="MX" <?php echo $country=='MX'?'selected':''; ?>>Mexico</option>
                            <option value="ES" <?php echo $country=='ES'?'selected':''; ?>>Spain</option>
                            <option value="IT" <?php echo $country=='IT'?'selected':''; ?>>Italy</option>
                            <option value="BR" <?php echo $country=='BR'?'selected':''; ?>>Brazil</option>
                            <option value="SG" <?php echo $country=='SG'?'selected':''; ?>>Singapore</option>
                            <option value="PH" <?php echo $country=='PH'?'selected':''; ?>>Philippines</option>
                            <option value="TR" <?php echo $country=='TR'?'selected':''; ?>>Turkey</option>
                            <option value="MY" <?php echo $country=='MY'?'selected':''; ?>>Malaysia</option>
                            <option value="ID" <?php echo $country=='ID'?'selected':''; ?>>Indonesia</option>
                            <option value="TH" <?php echo $country=='TH'?'selected':''; ?>>Thailand</option>
                            <option value="VN" <?php echo $country=='VN'?'selected':''; ?>>Vietnam</option>
                            <option value="JP" <?php echo $country=='JP'?'selected':''; ?>>Japan</option>
                            <option value="KR" <?php echo $country=='KR'?'selected':''; ?>>South Korea</option>
                            <option value="CH" <?php echo $country=='CH'?'selected':''; ?>>Switzerland</option>
                            <option value="NO" <?php echo $country=='NO'?'selected':''; ?>>Norway</option>
                            <option value="SE" <?php echo $country=='SE'?'selected':''; ?>>Sweden</option>
                            <option value="DK" <?php echo $country=='DK'?'selected':''; ?>>Denmark</option>
                            <option value="BE" <?php echo $country=='BE'?'selected':''; ?>>Belgium</option>
                            <option value="AT" <?php echo $country=='AT'?'selected':''; ?>>Austria</option>
                            <option value="PT" <?php echo $country=='PT'?'selected':''; ?>>Portugal</option>
                            <option value="GR" <?php echo $country=='GR'?'selected':''; ?>>Greece</option>
                            <option value="PL" <?php echo $country=='PL'?'selected':''; ?>>Poland</option>
                            <option value="CZ" <?php echo $country=='CZ'?'selected':''; ?>>Czech Republic</option>
                            <option value="HU" <?php echo $country=='HU'?'selected':''; ?>>Hungary</option>
                            <option value="RO" <?php echo $country=='RO'?'selected':''; ?>>Romania</option>
                            <option value="IL" <?php echo $country=='IL'?'selected':''; ?>>Israel</option>
                            <option value="SA" <?php echo $country=='SA'?'selected':''; ?>>Saudi Arabia</option>
                            <option value="QA" <?php echo $country=='QA'?'selected':''; ?>>Qatar</option>
                            <option value="KW" <?php echo $country=='KW'?'selected':''; ?>>Kuwait</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold">Search Product</label>
                        <input type="text" name="search" id="searchInput" value="<?php echo htmlspecialchars($search); ?>" class="form-control" placeholder="Amazon, iTunes, Steam...">
                    </div>
                    <div class="col-md-3 d-flex align-items-end gap-2">
                        <button type="submit" class="btn btn-primary flex-fill">Filter</button>
                        <button type="button" id="btnLiveReloadly" class="btn btn-outline-secondary" title="Fetch latest directly from Reloadly API">Live Sync</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
            <div class="d-flex align-items-center gap-3">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="selectAll">
                    <label class="form-check-label fw-bold" for="selectAll">Select All (Page)</label>
                </div>
                <button id="btnBulkInstall" class="btn btn-success rounded-pill px-4 shadow-sm" style="display:none;">
                    <i class="bi bi-download me-2"></i>Install Selected (<span id="selectedCount">0</span>)
                </button>
            </div>
            <div id="setupStatusText" class="small text-muted fw-semibold"></div>
        </div>

        <div class="row g-3" id="setupGrid">
            <?php if(!empty($initial_slice)): foreach($initial_slice as $p):
                $pid = (int)$p['productId'];
                $is_installed = isset($installed_lookup[$pid]);
                $img = $p['img'] ?? $gc_resolve_setup_img($pid, $p['logoUrls'][0] ?? '');
            ?>
            <div class="col-lg-4 col-md-6 gc-setup-card" data-pid="<?php echo $pid; ?>">
                <div class="card product-card h-100 rounded-4 overflow-hidden position-relative">
                    <?php if(!$is_installed): ?>
                    <div class="position-absolute top-0 end-0 p-3 gc-check-wrap" style="z-index:10;">
                        <input class="form-check-input product-check" type="checkbox" data-pid="<?php echo $pid; ?>">
                    </div>
                    <?php endif; ?>
                    <div class="card-body p-4">
                        <div class="d-flex align-items-center mb-3">
                            <img src="<?php echo htmlspecialchars($img, ENT_QUOTES, 'UTF-8'); ?>" loading="lazy" decoding="async" class="logo-placeholder me-3 rounded" onerror="this.onerror=null;this.src='../asset/dash_unknown.jpg'">
                            <div>
                                <h6 class="fw-bold mb-0"><?php echo htmlspecialchars((string)$p['productName'], ENT_QUOTES, 'UTF-8'); ?></h6>
                                <small class="text-muted"><?php echo htmlspecialchars((string)($p['recipientCurrencyCode'] ?? 'USD'), ENT_QUOTES, 'UTF-8'); ?> <?php echo (float)($p['minRecipientDenomination'] ?? 0); ?> - <?php echo (float)($p['maxRecipientDenomination'] ?? 0); ?></small>
                            </div>
                        </div>

                        <div class="gc-install-action">
                        <?php if($is_installed): ?>
                            <button class="btn btn-success w-100 rounded-pill disabled"><i class="bi bi-check-circle-fill me-2"></i>Installed</button>
                        <?php else: ?>
                            <button type="button" class="btn btn-outline-primary w-100 rounded-pill btn-install" data-pid="<?php echo $pid; ?>">Install Product</button>
                        <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php endforeach; else: ?>
            <div class="col-12 text-center py-5">
                <i class="bi bi-search fs-1 text-muted opacity-25"></i>
                <p class="mt-3">No products found. Make sure your Reloadly API keys are configured.</p>
            </div>
            <?php endif; ?>
        </div>

        <div id="setupPagination" class="gc-setup-pager d-flex flex-wrap justify-content-between align-items-center gap-3 mt-4"></div>
    </section>

    <script id="gcSetupData" type="application/json"><?php echo json_encode([
        'payload' => $initial_payload,
        'search' => $search,
        'pageSize' => $page_size,
        'csrf' => bc_generate_csrf_token(),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES); ?></script>

    <script>
    const SETUP_BOOT = (() => {
        try {
            return JSON.parse(document.getElementById('gcSetupData').textContent || '{}');
        } catch (e) {
            return { payload: { mode: 'cache', country: 'US', page: 1, totalPages: 1, items: [], installedIds: [] }, search: '', pageSize: 24, csrf: '' };
        }
    })();

    const CSRF_TOKEN = SETUP_BOOT.csrf || '';
    const PAGE_SIZE = Number(SETUP_BOOT.pageSize || 24);
    const installedSet = new Set((SETUP_BOOT.payload.installedIds || []).map(Number));
    const productById = new Map();
    const countryCache = new Map();
    const livePageCache = new Map();

    let state = {
        mode: SETUP_BOOT.payload.mode || 'cache',
        country: SETUP_BOOT.payload.country || 'US',
        page: Number(SETUP_BOOT.payload.page || 1),
        totalPages: Number(SETUP_BOOT.payload.totalPages || 1),
        items: SETUP_BOOT.payload.items || [],
        search: SETUP_BOOT.search || ''
    };

    function indexProducts(items) {
        (items || []).forEach(p => productById.set(Number(p.productId), p));
    }

    if (state.mode === 'cache') {
        countryCache.set(state.country, { ...SETUP_BOOT.payload });
    } else {
        livePageCache.set(`${state.country}|${state.search}|${state.page}`, { ...SETUP_BOOT.payload });
    }
    indexProducts(state.items);

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function prefetchSetupImages(items) {
        if (!items || !items.length) return;
        const run = () => items.forEach(p => {
            if (p && p.img && !p.img.endsWith('dash_unknown.jpg')) {
                const im = new Image();
                im.decoding = 'async';
                im.src = p.img;
            }
        });
        if (typeof window.requestIdleCallback === 'function') window.requestIdleCallback(run, { timeout: 600 });
        else setTimeout(run, 40);
    }

    function getVisibleCacheItems() {
        const q = (state.search || '').toLowerCase().trim();
        if (!q) return state.items;
        return state.items.filter(p => (p.productName || '').toLowerCase().indexOf(q) !== -1);
    }

    function prefetchNextLivePage() {
        if (state.mode !== 'live' || state.page >= state.totalPages) return;
        const nextPage = state.page + 1;
        const key = `${state.country}|${state.search}|${nextPage}`;
        if (livePageCache.has(key)) return;
        fetch(`GiftCardSetup.php?ajax=list&source=live&country=${encodeURIComponent(state.country)}&search=${encodeURIComponent(state.search)}&page=${nextPage}`)
            .then(r => r.json())
            .then(res => {
                if (res && Array.isArray(res.items)) {
                    livePageCache.set(key, res);
                    indexProducts(res.items);
                    prefetchSetupImages(res.items.slice(0, PAGE_SIZE));
                }
            }).catch(() => {});
    }

    function renderSetup(options = {}) {
        const { renderGrid = true, scrollTop = false } = options;
        let pageItems = [];
        let totalCount = 0;
        let totalPages = 1;

        if (state.mode === 'cache') {
            const filtered = getVisibleCacheItems();
            totalCount = filtered.length;
            totalPages = Math.max(1, Math.ceil(totalCount / PAGE_SIZE));
            if (state.page > totalPages) state.page = totalPages;
            const start = (state.page - 1) * PAGE_SIZE;
            pageItems = filtered.slice(start, start + PAGE_SIZE);
            prefetchSetupImages(filtered.slice(start + PAGE_SIZE, start + (PAGE_SIZE * 2)));
        } else {
            totalCount = Number(SETUP_BOOT.payload.totalElements || state.items.length);
            totalPages = Math.max(1, Number(state.totalPages || 1));
            pageItems = state.items;
            prefetchNextLivePage();
        }

        if (renderGrid) {
            const grid = document.getElementById('setupGrid');
            if (grid) {
                if (!pageItems.length) {
                    grid.innerHTML = `
                        <div class="col-12 text-center py-5">
                            <i class="bi bi-search fs-1 text-muted opacity-25"></i>
                            <p class="mt-3">No products found. Make sure your Reloadly API keys are configured.</p>
                        </div>`;
                } else {
                    grid.innerHTML = pageItems.map(p => {
                        const pid = Number(p.productId);
                        const isInst = installedSet.has(pid);
                        const curr = esc(p.recipientCurrencyCode || 'USD');
                        const minV = Number(p.minRecipientDenomination || 0);
                        const maxV = Number(p.maxRecipientDenomination || 0);
                        return `
                        <div class="col-lg-4 col-md-6 gc-setup-card" data-pid="${pid}">
                            <div class="card product-card h-100 rounded-4 overflow-hidden position-relative">
                                ${isInst ? '' : `<div class="position-absolute top-0 end-0 p-3 gc-check-wrap" style="z-index:10;"><input class="form-check-input product-check" type="checkbox" data-pid="${pid}"></div>`}
                                <div class="card-body p-4">
                                    <div class="d-flex align-items-center mb-3">
                                        <img src="${esc(p.img || '../asset/dash_unknown.jpg')}" loading="lazy" decoding="async" class="logo-placeholder me-3 rounded" onerror="this.onerror=null;this.src='../asset/dash_unknown.jpg'">
                                        <div>
                                            <h6 class="fw-bold mb-0">${esc(p.productName)}</h6>
                                            <small class="text-muted">${curr} ${minV} - ${maxV}</small>
                                        </div>
                                    </div>
                                    <div class="gc-install-action">
                                        ${isInst
                                            ? '<button class="btn btn-success w-100 rounded-pill disabled"><i class="bi bi-check-circle-fill me-2"></i>Installed</button>'
                                            : `<button type="button" class="btn btn-outline-primary w-100 rounded-pill btn-install" data-pid="${pid}">Install Product</button>`}
                                    </div>
                                </div>
                            </div>
                        </div>`;
                    }).join('');
                }
            }
            const selectAll = document.getElementById('selectAll');
            if (selectAll) selectAll.checked = false;
            updateBulkUI();
            if (scrollTop) window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        const statusEl = document.getElementById('setupStatusText');
        if (statusEl) {
            statusEl.textContent = totalCount > 0
                ? `${totalCount} products (${state.mode === 'cache' ? 'Instant Cache' : 'Live Reloadly'})`
                : '0 products';
        }

        const pager = document.getElementById('setupPagination');
        if (pager) {
            if (totalPages <= 1 && totalCount === 0) {
                pager.innerHTML = '';
            } else {
                let btns = '';
                if (totalPages > 1) {
                    btns += `<button type="button" class="btn btn-sm btn-outline-secondary" ${state.page <= 1 ? 'disabled' : ''} onclick="goSetupPage(${state.page - 1})">&laquo; Prev</button>`;
                    const pages = new Set([1, totalPages]);
                    for (let i = Math.max(1, state.page - 2); i <= Math.min(totalPages, state.page + 2); i++) pages.add(i);
                    const sorted = Array.from(pages).sort((a, b) => a - b);
                    let prev = 0;
                    for (const pg of sorted) {
                        if (prev && pg - prev > 1) btns += '<span class="px-1 text-muted">&hellip;</span>';
                        const active = pg === state.page;
                        btns += `<button type="button" class="btn btn-sm ${active ? 'btn-primary' : 'btn-outline-secondary'}" ${active ? 'disabled' : ''} onclick="goSetupPage(${pg})">${pg}</button>`;
                        prev = pg;
                    }
                    btns += `<button type="button" class="btn btn-sm btn-outline-secondary" ${state.page >= totalPages ? 'disabled' : ''} onclick="goSetupPage(${state.page + 1})">Next &raquo;</button>`;
                }
                pager.innerHTML = `
                    <div class="small text-muted fw-semibold">Page ${state.page} of ${totalPages}</div>
                    <div class="d-flex flex-wrap align-items-center gap-1">${btns}</div>
                `;
            }
        }

        if (window.history && window.history.replaceState) {
            const qs = `?country=${encodeURIComponent(state.country)}&search=${encodeURIComponent(state.search)}&page=${state.page}` + (state.mode === 'live' ? '&source=live' : '');
            window.history.replaceState(null, '', 'GiftCardSetup.php' + qs);
        }
    }

    async function loadSetupCountryOrPage(country, search, page, source = 'cache') {
        if (source === 'cache' && countryCache.has(country)) {
            const cached = countryCache.get(country);
            state = { mode: 'cache', country, page, totalPages: cached.totalPages, items: cached.items, search };
            renderSetup({ renderGrid: true, scrollTop: page > 1 });
            return;
        }
        const liveKey = `${country}|${search}|${page}`;
        if (source === 'live' && livePageCache.has(liveKey)) {
            const cachedLive = livePageCache.get(liveKey);
            state = { mode: 'live', country, page, totalPages: cachedLive.totalPages, items: cachedLive.items, search };
            SETUP_BOOT.payload.totalElements = cachedLive.totalElements;
            renderSetup({ renderGrid: true, scrollTop: page > 1 });
            return;
        }

        const grid = document.getElementById('setupGrid');
        if (grid) grid.style.opacity = '0.6';
        try {
            const res = await fetch(`GiftCardSetup.php?ajax=list&country=${encodeURIComponent(country)}&search=${encodeURIComponent(search)}&page=${page}&source=${encodeURIComponent(source)}`).then(r => r.json());
            if (Array.isArray(res.installedIds)) res.installedIds.forEach(id => installedSet.add(Number(id)));
            indexProducts(res.items || []);
            if (res.mode === 'cache') {
                countryCache.set(country, res);
            } else {
                livePageCache.set(liveKey, res);
                SETUP_BOOT.payload.totalElements = res.totalElements;
            }
            state = {
                mode: res.mode || source,
                country,
                page: Number(res.page || page),
                totalPages: Number(res.totalPages || 1),
                items: res.items || [],
                search
            };
            renderSetup({ renderGrid: true, scrollTop: page > 1 });
        } catch (e) {
            alert('Failed to load products.');
        } finally {
            if (grid) grid.style.opacity = '1';
        }
    }

    function goSetupPage(pg) {
        pg = Math.max(1, Number(pg) || 1);
        if (state.mode === 'cache') {
            state.page = pg;
            renderSetup({ renderGrid: true, scrollTop: true });
        } else {
            loadSetupCountryOrPage(state.country, state.search, pg, 'live');
        }
    }

    function markCardsInstalledInDom(pids) {
        pids.forEach(pid => {
            pid = Number(pid);
            installedSet.add(pid);
            const card = document.querySelector(`.gc-setup-card[data-pid="${pid}"]`);
            if (!card) return;
            const checkWrap = card.querySelector('.gc-check-wrap');
            if (checkWrap) checkWrap.remove();
            const actionWrap = card.querySelector('.gc-install-action');
            if (actionWrap) {
                actionWrap.innerHTML = '<button class="btn btn-success w-100 rounded-pill disabled"><i class="bi bi-check-circle-fill me-2"></i>Installed</button>';
            }
        });
        updateBulkUI();
    }

    function updateBulkUI() {
        const checked = document.querySelectorAll('#setupGrid .product-check:checked');
        const selectedCount = document.getElementById('selectedCount');
        const bulkBtn = document.getElementById('btnBulkInstall');
        if (selectedCount) selectedCount.innerText = checked.length;
        if (bulkBtn) bulkBtn.style.display = checked.length > 0 ? 'block' : 'none';
    }

    document.getElementById('setupGrid').addEventListener('click', function(e) {
        const btn = e.target.closest('.btn-install');
        if (!btn) return;
        const pid = Number(btn.getAttribute('data-pid'));
        const product = productById.get(pid);
        if (!product) return;

        btn.disabled = true;
        btn.innerText = 'Installing...';
        const fd = new FormData();
        fd.append('_csrf_token', CSRF_TOKEN);
        fd.append('action', 'install');
        fd.append('product_data', JSON.stringify(product));

        fetch('GiftCardSetup.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success') {
                    markCardsInstalledInDom([pid]);
                } else {
                    alert('Error: ' + (res.message || 'Install failed'));
                    btn.disabled = false;
                    btn.innerText = 'Install Product';
                }
            }).catch(() => {
                btn.disabled = false;
                btn.innerText = 'Install Product';
                alert('A network error occurred.');
            });
    });

    document.getElementById('setupGrid').addEventListener('change', function(e) {
        if (e.target.classList.contains('product-check')) updateBulkUI();
    });

    document.getElementById('selectAll').onchange = function() {
        document.querySelectorAll('#setupGrid .product-check').forEach(cb => { cb.checked = this.checked; });
        updateBulkUI();
    };

    document.getElementById('countrySelect').onchange = function() {
        const searchVal = document.getElementById('searchInput').value.trim();
        loadSetupCountryOrPage(this.value, searchVal, 1, 'cache');
    };

    document.getElementById('searchInput').addEventListener('input', function() {
        state.search = this.value;
        if (state.mode === 'cache') {
            state.page = 1;
            renderSetup({ renderGrid: true });
        }
    });

    document.getElementById('filterForm').onsubmit = function(e) {
        e.preventDefault();
        const country = document.getElementById('countrySelect').value;
        const searchVal = document.getElementById('searchInput').value.trim();
        if (state.mode === 'cache' && country === state.country) {
            state.search = searchVal;
            state.page = 1;
            renderSetup({ renderGrid: true });
        } else {
            loadSetupCountryOrPage(country, searchVal, 1, state.mode);
        }
    };

    document.getElementById('btnLiveReloadly').onclick = function() {
        const country = document.getElementById('countrySelect').value;
        const searchVal = document.getElementById('searchInput').value.trim();
        loadSetupCountryOrPage(country, searchVal, 1, 'live');
    };

    document.getElementById('btnBulkInstall').onclick = async function() {
        const checked = document.querySelectorAll('#setupGrid .product-check:checked');
        if (!checked.length || !confirm(`Install ${checked.length} selected products?`)) return;

        this.disabled = true;
        this.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Installing...';

        const products = [];
        checked.forEach(cb => {
            const p = productById.get(Number(cb.getAttribute('data-pid')));
            if (p) products.push(p);
        });

        const fd = new FormData();
        fd.append('_csrf_token', CSRF_TOKEN);
        fd.append('action', 'bulk_install');
        fd.append('products_json', JSON.stringify(products));

        try {
            const res = await fetch('GiftCardSetup.php', { method: 'POST', body: fd }).then(r => r.json());
            if (Array.isArray(res.installed_ids) && res.installed_ids.length) {
                markCardsInstalledInDom(res.installed_ids);
            }
            if (res.status !== 'success') {
                alert('Installation completed with errors: ' + ((res.errors || []).join('\n') || 'Unknown error'));
            }
        } catch (e) {
            console.error(e);
            alert('A network error occurred.');
        } finally {
            this.disabled = false;
            this.innerHTML = '<i class="bi bi-download me-2"></i>Install Selected (<span id="selectedCount">0</span>)';
            updateBulkUI();
        }
    };

    renderSetup({ renderGrid: false });
    </script>

<?php bc_adm_foot(array("area" => "admin")); ?>
