<?php
require_once __DIR__ . '/../func/bc-secure-session.php';

ob_start();
bc_secure_session_start();
include("../func/bc-config.php");
require_once __DIR__.'/../func/bc-feature-email-otp.php';
require_once __DIR__.'/../func/bc-feature-action-security.php';
bc_feature_action_post_guard('giftcard');
include("../func/bc-giftcard-func.php");
require_once __DIR__ . '/../func/bc-giftcard-execution.php';

if (!isset($_SESSION["user_session"]) || !isset($get_logged_user_details)) {
    header("Location: Login.php");
    exit();
}

$vid = $get_logged_user_details['vendor_id'];
$username = $get_logged_user_details['username'];
$user_id = $get_logged_user_details['id'];

if(!isServiceEnabled('gift_card')){
    header("Location: Dashboard.php");
    exit();
}

// Handle AJAX Actions
if (isset($_POST['action'])) {
    $action = $_POST['action'];
    if(bc_giftcard_action_held($action))bc_giftcard_safety_reply();
    $response = ['status' => 'error', 'message' => 'Unknown action'];

    if ($action == 'purchase_card') {
        $product_id = (int)$_POST['product_id'];
        $amount = (float)$_POST['amount'];
        $pin = $_POST['pin'] ?? '';
        $otp = $_POST['otp'] ?? '';

        if($product_id<1 || !is_finite($amount) || $amount<=0){
            $response=['status'=>'error','message'=>'Invalid product or positive purchase amount required.'];
        } elseif (!bc_verify_pin_secure($pin, $get_logged_user_details)) {
            $response = ['status' => 'error', 'message' => 'Invalid Transaction PIN'];
        } elseif (($email_error=bc_feature_action_code_check($get_logged_user_details,'giftcard',$otp))!=='') {
            $response=['status'=>'error','message'=>$email_error];
        } else {
            bc_feature_action_code_consume('giftcard');
            $gcRes = bc_gc_execute_purchase((int)$vid, $get_logged_user_details, $product_id, $amount, (string)($_POST['request_key'] ?? ''));
            if (!empty($gcRes['ok'])) {
                unset($_SESSION["giftcard_otp"]);
                $response = ['status' => 'success', 'message' => 'Gift card order queued (' . $gcRes['reference'] . '). Check "My Cards" once fulfilled.', 'reference' => $gcRes['reference']];
            } else {
                $code = (string)($gcRes['code'] ?? 'unavailable');
                $response = ['status' => 'error', 'code' => strtoupper($code), 'message' => 'Gift card purchase refused (' . $code . ').'];
            }
        }
    } elseif ($action == 'send_otp') {
        require_once __DIR__.'/../func/bc-feature-email-otp.php';
        header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
        echo json_encode(bc_feature_email_otp($get_logged_user_details,'giftcard'));exit;
    } elseif ($action == 'list_for_sale') {
        $card_id = (int)$_POST['card_id'];
        $price = (float)$_POST['price'];
        if($card_id<1 || !is_finite($price) || $price<=0){header('Content-Type: application/json');echo json_encode(['status'=>'error','message'=>'A positive sale price is required.']);exit;}
        mysqli_query($connection_server, "UPDATE `sas_giftcard_inventory` SET is_for_sale=1, sale_price_ngn='$price' WHERE id='$card_id' AND current_owner_id='$user_id' AND vendor_id='$vid'");
        $response = ['status' => 'success', 'message' => 'Card listed on marketplace.'];
    } elseif ($action == 'cancel_listing') {
        $card_id = (int)$_POST['card_id'];
        mysqli_query($connection_server, "UPDATE `sas_giftcard_inventory` SET is_for_sale=0 WHERE id='$card_id' AND current_owner_id='$user_id' AND vendor_id='$vid'");
        $response = ['status' => 'success', 'message' => 'Card removed from marketplace.'];
    } elseif ($action == 'transfer_card') {
        $card_id = (int)$_POST['card_id'];
        $recipient_user = mysqli_real_escape_string($connection_server, $_POST['recipient']);
        $pin = $_POST['pin'] ?? '';

        if (!bc_verify_pin_secure($pin, $get_logged_user_details)) {
            $response = ['status' => 'error', 'message' => 'Invalid Transaction PIN'];
        } else {
            $q_r = mysqli_query($connection_server, "SELECT id FROM sas_users WHERE (username='$recipient_user' OR email='$recipient_user') AND vendor_id='$vid' LIMIT 1");
            $recipient = mysqli_fetch_assoc($q_r);

            if (!$recipient) {
                $response = ['status' => 'error', 'message' => 'Recipient user not found.'];
            } elseif ($recipient['id'] == $user_id) {
                $response = ['status' => 'error', 'message' => 'Cannot transfer to yourself.'];
            } else {
                mysqli_query($connection_server, "UPDATE `sas_giftcard_inventory` SET current_owner_id='".$recipient['id']."', is_for_sale=0 WHERE id='$card_id' AND current_owner_id='$user_id' AND vendor_id='$vid'");
                $response = ['status' => 'success', 'message' => 'Card transferred successfully!'];
            }
        }
    } elseif ($action == 'buy_p2p') {
        $card_id = (int)$_POST['card_id'];
        $pin = $_POST['pin'] ?? '';

        if (!bc_verify_pin_secure($pin, $get_logged_user_details)) {
            $response = ['status' => 'error', 'message' => 'Invalid Transaction PIN'];
        } else {
            $p2pRes = bc_gc_execute_p2p_buy((int)$vid, $get_logged_user_details, $card_id, (string)($_POST['request_key'] ?? ''));
            if (!empty($p2pRes['ok'])) {
                $response = ['status' => 'success', 'message' => 'P2P Trade completed! The card is now in your wallet.', 'reference' => $p2pRes['reference'] ?? ''];
            } else {
                $code = (string)($p2pRes['code'] ?? 'unavailable');
                $response = ['status' => 'error', 'code' => strtoupper($code), 'message' => 'P2P trade failed (' . $code . ').'];
            }
        }
    }

    if(ob_get_length()) ob_clean();
    header('Content-Type: application/json');
    echo json_encode($response);
    exit;
}

// Fetch Data for UI
$selected_category = trim((string)($_GET['category'] ?? 'all'));
if ($selected_category === '') $selected_category = 'all';
$current_page = max(1, (int)($_GET['page'] ?? 1));
$page_size = 24;
$gc_exec_enabled = bc_giftcard_execution_enabled();

$gc_cache_dir = __DIR__ . '/../asset/gift-card/';
$gc_resolve_img = static function ($pid, $logo, $globalLogo = '') use ($gc_cache_dir) {
    $pid = (int)$pid;
    if ($pid > 0 && is_file($gc_cache_dir . $pid . '.png')) {
        return '../asset/gift-card/' . $pid . '.png';
    }
    $cand = trim((string)($logo ?: $globalLogo));
    if ($cand !== '' && preg_match('#^https?://#i', $cand)) {
        return $cand;
    }
    return '../asset/dash_unknown.jpg';
};

$sql_products = "SELECT v.reloadly_product_id, v.product_name, v.logo_url, v.category_name, v.currency_code, v.vendor_markup,
        g.min_value, g.max_value, g.denomination_type, g.fixed_values, g.logo_url AS global_logo, g.country_code
    FROM `sas_vendor_giftcard_products` v
    LEFT JOIN `sas_global_giftcard_products` g ON v.reloadly_product_id = g.reloadly_product_id
    WHERE v.vendor_id='$vid' AND v.status=1
    ORDER BY v.product_name ASC";
$installed_products = mysqli_query($connection_server, $sql_products);

$all_catalog = [];
$categories_map = [];
if ($installed_products) {
    while ($p = mysqli_fetch_assoc($installed_products)) {
        $pid = (int)($p['reloadly_product_id'] ?? 0);
        $cat = trim((string)($p['category_name'] ?? ''));
        if ($cat === '') $cat = 'General';
        $categories_map[$cat] = true;
        $c_name = getCountryNameByCode($p['country_code'] ?? '');
        $all_catalog[] = [
            'id' => $pid,
            'name' => (string)($p['product_name'] ?? ''),
            'country' => (string)$c_name,
            'currency' => (string)(($p['currency_code'] ?? '') ?: 'USD'),
            'markup' => (float)($p['vendor_markup'] ?? 0),
            'category' => $cat,
            'img' => $gc_resolve_img($pid, $p['logo_url'] ?? '', $p['global_logo'] ?? ''),
            'min_value' => (float)($p['min_value'] ?? 0),
            'max_value' => (float)($p['max_value'] ?? 999999),
            'denomination_type' => (string)(($p['denomination_type'] ?? '') ?: 'FIXED'),
            'fixed_values' => $p['fixed_values'] ?? '[]',
        ];
    }
}
$categories_list = array_keys($categories_map);
sort($categories_list, SORT_NATURAL | SORT_FLAG_CASE);

$initial_filtered = ($selected_category === 'all')
    ? $all_catalog
    : array_values(array_filter($all_catalog, static function ($item) use ($selected_category) {
        return $item['category'] === $selected_category;
    }));
$total_filtered = count($initial_filtered);
$total_pages = max(1, (int)ceil($total_filtered / $page_size));
if ($current_page > $total_pages) $current_page = $total_pages;
$initial_slice = array_slice($initial_filtered, ($current_page - 1) * $page_size, $page_size);

$my_cards = mysqli_query($connection_server, "SELECT * FROM `sas_giftcard_inventory` WHERE vendor_id='$vid' AND current_owner_id='$user_id' ORDER BY id DESC");
$p2p_listings = mysqli_query($connection_server, "SELECT i.*, u.username as seller_name FROM `sas_giftcard_inventory` i JOIN sas_users u ON i.current_owner_id = u.id WHERE i.vendor_id='$vid' AND i.is_for_sale=1 AND i.current_owner_id != '$user_id'");
?>
<?php
// Plate app shell: one shared chrome for the signed-in console.
include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("Gift Card Hub | " . ($get_all_site_details["site_title"]));
?>
    <style>
        :root { --primary: <?php echo $vendor_primary_color; ?>; --primary-soft: <?php echo $vendor_primary_color; ?>15; }
        body { background-color: #f4f7f6; font-family: 'Inter', sans-serif; }

        .balance-hero {
            background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
            border-radius: 2.5rem; color: white; padding: 4rem 3rem; position: relative; overflow: hidden;
            box-shadow: 0 20px 50px rgba(0,0,0,0.2); border: 1px solid rgba(255,255,255,0.05);
        }
        .balance-hero::before {
            content: ''; position: absolute; top: -50%; right: -20%; width: 500px; height: 500px;
            background: radial-gradient(circle, var(--primary) 0%, transparent 70%); opacity: 0.15; filter: blur(60px);
        }
        .balance-hero::after {
            content: ''; position: absolute; bottom: -20%; left: -10%; width: 300px; height: 300px;
            background: radial-gradient(circle, var(--brand) 0%, transparent 70%); opacity: 0.1; filter: blur(50px);
        }
        .glass-pill {
            background: rgba(255,255,255,0.05); backdrop-filter: blur(10px);
            border: 1px solid rgba(255,255,255,0.1); border-radius: 2rem; padding: 0.5rem 1.2rem;
        }

        .nav-pills-modern { background: #fff; padding: 0.5rem; border-radius: 1.25rem; display: inline-flex; gap: 5px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); }
        .nav-pills-modern .nav-link {
            border-radius: 1rem; padding: 0.6rem 1.5rem; font-weight: 600; color: #64748b; transition: 0.3s;
        }
        .nav-pills-modern .nav-link.active { background: var(--brand); color: var(--brand-fg); box-shadow: 0 4px 12px var(--primary-soft); }

        .card-modern { border: none; border-radius: 1.5rem; transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1); background: #fff; }
        .card-modern:hover { transform: translateY(-5px); box-shadow: 0 15px 35px rgba(0,0,0,0.1); }

        .search-wrapper { position: relative; }
        .search-wrapper i { position: absolute; left: 1.5rem; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 1.2rem; }
        .search-input-modern {
            padding: 1.2rem 1.2rem 1.2rem 3.5rem !important; border-radius: 1.5rem; border: 2px solid #e2e8f0;
            font-weight: 500; transition: 0.3s;
        }
        .search-input-modern:focus { border-color: var(--primary); box-shadow: 0 0 0 5px var(--primary-soft); }

        .category-chip {
            padding: 0.5rem 1.2rem; border-radius: 2rem; background: #fff; color: #64748b;
            text-decoration: none; font-weight: 500; border: 1px solid #e2e8f0; transition: 0.2s; white-space: nowrap; cursor: pointer;
        }
        .category-chip.active { background: var(--primary); color: #fff; border-color: var(--primary); }

        .btn-modern { padding: 0.8rem 1.5rem; border-radius: 1.25rem; font-weight: 700; transition: 0.3s; }
        .badge-modern { padding: 0.5rem 1rem; border-radius: 0.75rem; font-weight: 600; }

        .asset-card { border-left: 5px solid var(--primary); }
        .code-box { background: #f8fafc; border: 1px dashed #cbd5e1; padding: 1rem; border-radius: 1rem; font-family: monospace; position: relative; }
        .gc-pager .btn { border-radius: 0.9rem; font-weight: 600; min-width: 40px; }

        .balance-hero h1 { font-size: clamp(1.85rem, 6.5vw, 3.2rem); overflow-wrap: anywhere; }
        .code-box .fs-5 { overflow-wrap: anywhere; word-break: break-all; }
        @media (max-width: 768px) {
            .balance-hero { padding: 1.75rem 1.25rem; border-radius: 1.5rem; }
            .nav-pills-modern { display: flex; flex-wrap: wrap; justify-content: center; width: 100%; }
            .nav-pills-modern .nav-link { flex: 1 1 auto; padding: 0.5rem 0.9rem; font-size: 0.85rem; }
            .asset-card .btn-modern { padding: 0.65rem 0.75rem; font-size: 0.85rem; }
        }
    </style>
<?php if (!$gc_exec_enabled): ?>
<div class="alert alert-warning m-3" role="status">Gift-card purchases and P2P settlement are temporarily paused for safety. Existing cards and history remain available. Do not retry or manually refund existing trades.</div>
<?php endif; ?>
<?php bc_app_sidebar(); ?>
<?php bc_app_topbar(array("title" => "GIFT CARD HUB", "crumb" => "Home / Gift Card")); ?>

    <div class="container-fluid py-4">
        <div class="balance-hero mb-5 shadow-lg">
            <div class="row align-items-center">
                <div class="col-md-7">
                    <div class="d-inline-flex align-items-center glass-pill mb-3">
                        <span class="status-dot on me-2"></span>
                        <span class="text-uppercase x-small fw-bold tracking-widest opacity-75">Secure Fintech Wallet</span>
                    </div>
                    <h1 class="display-3 fw-bold mb-2">₦<?php echo number_format($get_logged_user_details['balance'], 2); ?></h1>
                    <p class="text-white opacity-50 small mb-4"><i class="bi bi-shield-check me-1"></i> Assets protected by multi-layer encryption</p>
                    <div class="d-flex flex-wrap gap-2 gap-sm-3">
                        <button class="btn btn-primary btn-modern px-4 px-md-5 shadow-lg border-0" style="background: var(--primary) !important;" onclick="document.getElementById('buy-tab-btn').click()">Purchase Cards</button>
                        <button class="btn btn-outline-light btn-modern px-4 border-opacity-25" onclick="document.getElementById('my-cards-tab-btn').click()">View Assets</button>
                    </div>
                </div>
                <div class="col-md-5 d-none d-md-flex justify-content-end">
                    <div class="text-end">
                        <div class="d-flex gap-2 mb-3 justify-content-end">
                            <div class="glass-pill"><i class="bi bi-cpu me-1"></i> AI Engine</div>
                            <div class="glass-pill"><i class="bi bi-lightning-charge me-1"></i> Instant</div>
                        </div>
                        <h4 class="fw-bold mb-0 opacity-75">Global GiftCard<br>Ecosystem</h4>
                    </div>
                </div>
            </div>
        </div>

        <div class="text-center mb-5">
            <div class="nav nav-pills nav-pills-modern shadow-sm" id="gcTab" role="tablist">
                <button class="nav-link active" id="buy-tab-btn" data-bs-toggle="tab" data-bs-target="#buy-pane">Global Store</button>
                <button class="nav-link" id="my-cards-tab-btn" data-bs-toggle="tab" data-bs-target="#my-cards-pane">My Assets</button>
                <button class="nav-link" id="p2p-tab-btn" data-bs-toggle="tab" data-bs-target="#p2p-pane">P2P Market</button>
            </div>
        </div>

        <div class="tab-content">
            <!-- Global Store -->
            <div class="tab-pane fade show active" id="buy-pane">
                <div class="row mb-4 align-items-center">
                    <div class="col-lg-6 mb-3 mb-lg-0">
                        <div class="search-wrapper">
                            <i class="bi bi-search"></i>
                            <input type="text" id="gcSearch" class="form-control form-control-lg search-input-modern" placeholder="Search card, country, or currency...">
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <div class="d-flex gap-2 overflow-auto pb-2 px-1 no-scrollbar" id="gcCategoryChips">
                            <a href="GiftCard.php?category=all" data-category="all" onclick="return selectGcCategory(event, 'all')" class="category-chip <?php echo ($selected_category == 'all') ? 'active' : ''; ?>">All Brands</a>
                            <?php foreach ($categories_list as $c_name): ?>
                                <a href="GiftCard.php?category=<?php echo urlencode($c_name); ?>" data-category="<?php echo htmlspecialchars($c_name, ENT_QUOTES, 'UTF-8'); ?>" onclick="return selectGcCategory(event, this.getAttribute('data-category'))" class="category-chip <?php echo ($selected_category == $c_name) ? 'active' : ''; ?>"><?php echo htmlspecialchars($c_name, ENT_QUOTES, 'UTF-8'); ?></a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <div class="row g-4" id="productGrid">
                    <?php if (empty($initial_slice)): ?>
                    <div id="noResults" class="col-12 text-center py-5">
                        <i class="bi bi-search display-1 text-muted opacity-25"></i>
                        <p class="mt-3 text-muted lead">No matching gift cards found.</p>
                    </div>
                    <?php else: foreach ($initial_slice as $p): ?>
                    <div class="col-xl-3 col-lg-4 col-md-6 gc-item">
                        <div class="card card-modern h-100 shadow-sm border-0 p-3"<?php echo $gc_exec_enabled ? '' : ' title="Purchases are paused"'; ?>>
                            <div class="text-center mb-3">
                                <img src="<?php echo htmlspecialchars($p['img'], ENT_QUOTES, 'UTF-8'); ?>"
                                     loading="lazy" decoding="async"
                                     class="img-fluid rounded-4" style="height: 140px; object-fit: contain;"
                                     onerror="this.onerror=null;this.src='../asset/dash_unknown.jpg'">
                            </div>
                            <div class="card-body p-0">
                                <h6 class="fw-bold text-dark mb-1"><?php echo htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8'); ?></h6>
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <span class="badge bg-light text-dark border"><?php echo htmlspecialchars($p['currency'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    <small class="text-muted fw-bold">Fee: <?php echo (float)$p['markup']; ?>%</small>
                                </div>
                                <?php if ($gc_exec_enabled): ?>
                                <button type="button" class="btn btn-primary btn-modern w-100 rounded-pill" onclick="openPurchaseModalById(<?php echo (int)$p['id']; ?>)">Buy Gift Card</button>
                                <?php else: ?>
                                <button class="btn btn-primary btn-modern w-100 rounded-pill" data-no-lock disabled>Purchases paused</button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; endif; ?>
                </div>

                <div id="gcPagination" class="gc-pager d-flex flex-wrap justify-content-between align-items-center gap-3 mt-4"></div>
            </div>

            <!-- My Assets -->
            <div class="tab-pane fade" id="my-cards-pane">
                <div class="row g-4">
                    <?php if($my_cards && mysqli_num_rows($my_cards) > 0): while($c = mysqli_fetch_assoc($my_cards)): ?>
                    <div class="col-xl-4 col-md-6">
                        <div class="card card-modern asset-card shadow-sm border-0 h-100">
                            <div class="card-body p-4">
                                <div class="d-flex justify-content-between mb-4">
                                    <div class="d-flex align-items-center">
                                        <img src="<?php echo htmlspecialchars($gc_resolve_img($c['reloadly_product_id'], '', ''), ENT_QUOTES, 'UTF-8'); ?>" loading="lazy" decoding="async" class="rounded-3 me-3" width="50" height="50" style="object-fit: contain;" onerror="this.onerror=null;this.src='../asset/dash_unknown.jpg'">
                                        <div>
                                            <h6 class="fw-bold mb-0"><?php echo $c['product_name']; ?></h6>
                                            <small class="text-muted"><?php echo date('d M Y', strtotime($c['created_at'])); ?></small>
                                        </div>
                                    </div>
                                    <span class="badge bg-success-subtle text-success badge-modern h-50">Active</span>
                                </div>

                                <div class="code-box mb-4">
                                    <?php $code = decryptGiftCode($c['card_code'], $vid); ?>
                                    <div class="d-flex justify-content-between align-items-center">
                                        <span class="fs-5 fw-bold text-dark tracking-widest"><?php echo $code; ?></span>
                                        <button class="btn btn-link p-0" onclick="copyText('Code copied!', '<?php echo $code; ?>')"><i class="bi bi-clipboard text-primary fs-5"></i></button>
                                    </div>
                                    <?php if($c['card_pin']): ?><small class="text-muted d-block mt-1">PIN: <?php echo $c['card_pin']; ?></small><?php endif; ?>
                                </div>

                                <div class="row g-2">
                                    <?php if($c['is_for_sale']): ?>
                                        <div class="col-6"><button class="btn btn-warning btn-modern w-100 py-2" onclick="cancelListing(<?php echo $c['id']; ?>)">Delist</button></div>
                                    <?php else: ?>
                                        <?php
                                        $q_sell_rate = mysqli_query($connection_server, "SELECT credit_amount FROM sas_dollar_exchange_rates WHERE vendor_id='$vid' AND product_type='gift-card' AND currency='ngn' LIMIT 1");
                                        $sell_rate = (float)(mysqli_fetch_assoc($q_sell_rate)['credit_amount'] ?? 1450);
                                        ?>
                                        <div class="col-6"><button class="btn btn-outline-primary btn-modern w-100 py-2" data-no-lock onclick="listCard(<?php echo $c['id']; ?>, <?php echo $c['face_value'] * $sell_rate; ?>)">Sell Asset</button></div>
                                    <?php endif; ?>
                                    <div class="col-6"><button class="btn btn-light btn-modern w-100 py-2" data-no-lock onclick='openTransferModal(<?php echo (int)$c["id"]; ?>, <?php echo htmlspecialchars(json_encode($c["product_name"], JSON_HEX_APOS), ENT_QUOTES); ?>)'>Transfer</button></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endwhile; else: ?>
                    <div class="col-12 text-center py-5"><p class="text-muted lead">No assets in your wallet yet.</p></div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- P2P Market -->
            <div class="tab-pane fade" id="p2p-pane">
                <div class="card card-modern shadow-sm border-0 overflow-hidden">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="bg-light">
                                <tr class="text-uppercase small fw-bold text-muted">
                                    <th class="px-4 py-3">Seller</th>
                                    <th class="py-3">Card Item</th>
                                    <th class="py-3 text-center">Value</th>
                                    <th class="py-3 text-end">Market Price</th>
                                    <th class="px-4 py-3 text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if($p2p_listings && mysqli_num_rows($p2p_listings) > 0): while($l = mysqli_fetch_assoc($p2p_listings)): ?>
                                <tr>
                                    <td class="px-4"><div class="d-flex align-items-center"><div class="avatar-sm me-2 bg-primary-soft text-primary rounded-circle p-2 fw-bold"><?php echo strtoupper($l['seller_name'][0]); ?></div> @<?php echo $l['seller_name']; ?></div></td>
                                    <td>
                                        <div class="d-flex align-items-center">
                                            <img src="<?php echo htmlspecialchars($gc_resolve_img($l['reloadly_product_id'], '', ''), ENT_QUOTES, 'UTF-8'); ?>" loading="lazy" decoding="async" class="rounded me-2" width="30" height="30" style="object-fit: contain;" onerror="this.onerror=null;this.src='../asset/dash_unknown.jpg'">
                                            <span class="fw-600"><?php echo $l['product_name']; ?></span>
                                        </div>
                                    </td>
                                    <td class="text-center fw-bold"><?php echo $l['currency_code'] . ' ' . (float)$l['face_value']; ?></td>
                                    <td class="text-end fw-bold text-success">₦<?php echo number_format($l['sale_price_ngn'], 2); ?></td>
                                    <td class="px-4 text-end">
                                        <?php if ($gc_exec_enabled): ?>
                                        <button class="btn btn-primary btn-sm rounded-pill px-4 fw-bold" onclick="buyP2PCard(<?php echo (int)$l['id']; ?>, <?php echo (float)$l['sale_price_ngn']; ?>)">Buy Now</button>
                                        <?php else: ?>
                                        <button class="btn btn-primary btn-sm rounded-pill px-4 fw-bold" data-no-lock disabled title="P2P settlement is paused">P2P paused</button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endwhile; else: ?>
                                <tr><td colspan="5" class="text-center py-5 text-muted lead">No active listings in the market.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modals (Purchase, Transfer, PIN) -->
    <div class="modal fade" id="purchaseModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content card-modern shadow-lg">
                <div class="modal-header border-0 pb-0 px-4 pt-4">
                    <h5 class="fw-bold" id="modalTitle">Complete Purchase</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <form id="purchaseForm"><?php echo bc_csrf_field(); ?>
                        <input type="hidden" name="action" value="purchase_card">
                        <input type="hidden" id="p_id" name="product_id">
                        <div class="mb-4">
                            <label class="form-label small fw-bold text-muted text-uppercase">Select Denomination</label>
                            <select name="amount" class="form-select form-select-lg rounded-4 border-2" required></select>
                        </div>
                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-muted text-uppercase">Transaction PIN</label>
                                <input type="password" name="pin" class="form-control form-control-lg rounded-4 border-2 text-center" maxlength="4" placeholder="****" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-muted text-uppercase">Email OTP</label>
                                <div class="input-group">
                                    <input type="text" name="otp" class="form-control form-control-lg rounded-start-4 border-2 text-center" placeholder="6-digit" required>
                                    <button type="button" class="btn btn-outline-primary rounded-end-4 border-2" <?php echo $gc_exec_enabled ? '' : 'disabled title="Gift-card purchases are paused"'; ?> data-feature-otp="giftcard" data-otp-endpoint="GiftCard.php" data-csrf="<?php echo htmlspecialchars(bc_generate_csrf_token(),ENT_QUOTES,'UTF-8'); ?>">Get</button>
                                </div>
                            </div>
                        </div>
                        <div id="calcDisplay"></div>
                        <?php if ($gc_exec_enabled): ?>
                        <button type="submit" class="btn btn-primary w-100 btn-modern py-3 shadow-sm mt-4">Complete Purchase</button>
                        <?php else: ?>
                        <button type="submit" class="btn btn-primary w-100 btn-modern py-3 shadow-sm mt-4" data-no-lock disabled>Purchase paused</button>
                        <?php endif; ?>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="transferModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content card-modern">
                <div class="modal-header border-0 pb-0 px-4 pt-4">
                    <h5 class="fw-bold">Transfer Card</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <form id="transferForm"><?php echo bc_csrf_field(); ?>
                        <input type="hidden" id="t_card_id" name="card_id">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-muted">Recipient (Username or Email)</label>
                            <input type="text" name="recipient" class="form-control form-control-lg rounded-4" placeholder="e.g. user123" required>
                        </div>
                        <div class="mb-4">
                            <label class="form-label small fw-bold text-muted">Transaction PIN</label>
                            <input type="password" name="pin" class="form-control form-control-lg rounded-4" maxlength="4" placeholder="****" required>
                        </div>
                        <button type="submit" class="btn btn-primary w-100 btn-modern py-3" data-no-lock>Secure Transfer</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <?php bc_app_foot(); ?>

    <script id="gcCatalogData" type="application/json"><?php echo json_encode([
        'items' => $all_catalog,
        'pageSize' => $page_size,
        'page' => $current_page,
        'category' => $selected_category,
        'execEnabled' => $gc_exec_enabled,
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES); ?></script>
    <meta name="feature-action-csrf" content="<?php echo htmlspecialchars(bc_generate_csrf_token(),ENT_QUOTES,'UTF-8'); ?>">
<script src="../asset/bc-feature-action.js" defer></script>
<script>
    const VENDOR_FEE = <?php echo (float)($vendor_fee_percent ?? 0); ?>;
    let currentRate = 1.0;
    let currentCurrency = 'USD';

    const GC_CATALOG = (() => {
        try {
            const el = document.getElementById('gcCatalogData');
            return el ? JSON.parse(el.textContent || '{}') : { items: [], pageSize: 24, page: 1, category: 'all', execEnabled: false };
        } catch (e) {
            return { items: [], pageSize: 24, page: 1, category: 'all', execEnabled: false };
        }
    })();

    const GC_BY_ID = new Map();
    (GC_CATALOG.items || []).forEach(p => GC_BY_ID.set(Number(p.id), p));
    let gcActiveCategory = GC_CATALOG.category || 'all';
    let gcCurrentPage = Math.max(1, Number(GC_CATALOG.page || 1));
    const GC_PAGE_SIZE = Math.max(1, Number(GC_CATALOG.pageSize || 24));
    let gcFilteredCache = [];

    function gcEscapeHtml(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function gcPrefetchImages(items) {
        if (!items || !items.length) return;
        const run = () => {
            items.forEach(item => {
                if (item && item.img && !item.img.endsWith('dash_unknown.jpg')) {
                    const im = new Image();
                    im.decoding = 'async';
                    im.src = item.img;
                }
            });
        };
        if (typeof window.requestIdleCallback === 'function') {
            window.requestIdleCallback(run, { timeout: 600 });
        } else {
            setTimeout(run, 40);
        }
    }

    function gcGetFiltered() {
        const searchInput = document.getElementById('gcSearch');
        const query = (searchInput ? searchInput.value : '').toLowerCase().trim();
        const items = GC_CATALOG.items || [];
        return items.filter(p => {
            if (gcActiveCategory !== 'all' && p.category !== gcActiveCategory) return false;
            if (!query) return true;
            return (p.name || '').toLowerCase().indexOf(query) !== -1
                || (p.country || '').toLowerCase().indexOf(query) !== -1
                || (p.currency || '').toLowerCase().indexOf(query) !== -1
                || (p.category || '').toLowerCase().indexOf(query) !== -1;
        });
    }

    function renderGcPagination(totalCount, totalPages) {
        const pager = document.getElementById('gcPagination');
        if (!pager) return;
        if (totalCount === 0) {
            pager.innerHTML = '';
            return;
        }
        const start = ((gcCurrentPage - 1) * GC_PAGE_SIZE) + 1;
        const end = Math.min(totalCount, gcCurrentPage * GC_PAGE_SIZE);
        let btns = '';
        if (totalPages > 1) {
            btns += `<button type="button" class="btn btn-sm btn-outline-secondary" ${gcCurrentPage <= 1 ? 'disabled' : ''} onclick="goGcPage(${gcCurrentPage - 1})">&laquo; Prev</button>`;
            const pages = new Set([1, totalPages]);
            for (let i = Math.max(1, gcCurrentPage - 2); i <= Math.min(totalPages, gcCurrentPage + 2); i++) pages.add(i);
            const sorted = Array.from(pages).sort((a, b) => a - b);
            let prev = 0;
            for (const pg of sorted) {
                if (prev && pg - prev > 1) btns += '<span class="px-1 text-muted">&hellip;</span>';
                const active = pg === gcCurrentPage;
                btns += `<button type="button" class="btn btn-sm ${active ? 'btn-primary' : 'btn-outline-secondary'}" ${active ? 'disabled' : ''} onclick="goGcPage(${pg})">${pg}</button>`;
                prev = pg;
            }
            btns += `<button type="button" class="btn btn-sm btn-outline-secondary" ${gcCurrentPage >= totalPages ? 'disabled' : ''} onclick="goGcPage(${gcCurrentPage + 1})">Next &raquo;</button>`;
        }
        pager.innerHTML = `
            <div class="small text-muted fw-semibold">Showing ${start}&ndash;${end} of ${totalCount} gift cards</div>
            <div class="d-flex flex-wrap align-items-center gap-1">${btns}</div>
        `;
    }

    function renderGcCatalog(options = {}) {
        const { resetPage = false, renderGrid = true, scrollTop = false } = options;
        gcFilteredCache = gcGetFiltered();
        const totalCount = gcFilteredCache.length;
        const totalPages = Math.max(1, Math.ceil(totalCount / GC_PAGE_SIZE));
        if (resetPage) gcCurrentPage = 1;
        if (gcCurrentPage > totalPages) gcCurrentPage = totalPages;

        const startIdx = (gcCurrentPage - 1) * GC_PAGE_SIZE;
        const pageItems = gcFilteredCache.slice(startIdx, startIdx + GC_PAGE_SIZE);
        const nextPageItems = gcFilteredCache.slice(startIdx + GC_PAGE_SIZE, startIdx + (GC_PAGE_SIZE * 2));

        if (renderGrid) {
            const grid = document.getElementById('productGrid');
            if (grid) {
                if (!pageItems.length) {
                    grid.innerHTML = `
                        <div id="noResults" class="col-12 text-center py-5">
                            <i class="bi bi-search display-1 text-muted opacity-25"></i>
                            <p class="mt-3 text-muted lead">No matching gift cards found.</p>
                        </div>`;
                } else {
                    const execEnabled = !!GC_CATALOG.execEnabled;
                    grid.innerHTML = pageItems.map(p => `
                        <div class="col-xl-3 col-lg-4 col-md-6 gc-item">
                            <div class="card card-modern h-100 shadow-sm border-0 p-3"${execEnabled ? '' : ' title="Purchases are paused"'}>
                                <div class="text-center mb-3">
                                    <img src="${gcEscapeHtml(p.img)}" loading="lazy" decoding="async"
                                         class="img-fluid rounded-4" style="height: 140px; object-fit: contain;"
                                         onerror="this.onerror=null;this.src='../asset/dash_unknown.jpg'">
                                </div>
                                <div class="card-body p-0">
                                    <h6 class="fw-bold text-dark mb-1">${gcEscapeHtml(p.name)}</h6>
                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                        <span class="badge bg-light text-dark border">${gcEscapeHtml(p.currency || 'USD')}</span>
                                        <small class="text-muted fw-bold">Fee: ${Number(p.markup || 0)}%</small>
                                    </div>
                                    ${execEnabled
                                        ? `<button type="button" class="btn btn-primary btn-modern w-100 rounded-pill" onclick="openPurchaseModalById(${Number(p.id)})">Buy Gift Card</button>`
                                        : `<button class="btn btn-primary btn-modern w-100 rounded-pill" data-no-lock disabled>Purchases paused</button>`}
                                </div>
                            </div>
                        </div>
                    `).join('');
                }
            }
            if (scrollTop) {
                const pane = document.getElementById('buy-pane');
                if (pane) pane.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }

        renderGcPagination(totalCount, totalPages);
        gcPrefetchImages(nextPageItems);

        if (window.history && window.history.replaceState) {
            const qs = '?category=' + encodeURIComponent(gcActiveCategory) + (gcCurrentPage > 1 ? '&page=' + gcCurrentPage : '');
            window.history.replaceState(null, '', 'GiftCard.php' + qs);
        }
    }

    function goGcPage(page) {
        gcCurrentPage = Math.max(1, Number(page) || 1);
        renderGcCatalog({ renderGrid: true, scrollTop: true });
    }

    function selectGcCategory(ev, cat) {
        if (ev) ev.preventDefault();
        gcActiveCategory = cat || 'all';
        document.querySelectorAll('#gcCategoryChips .category-chip').forEach(chip => {
            chip.classList.toggle('active', chip.getAttribute('data-category') === gcActiveCategory);
        });
        renderGcCatalog({ resetPage: true, renderGrid: true });
        return false;
    }

    (function() {
        const initCatalog = () => {
            const searchInput = document.getElementById('gcSearch');
            if (searchInput) {
                const onFilter = () => renderGcCatalog({ resetPage: true, renderGrid: true });
                searchInput.addEventListener('input', onFilter);
                searchInput.addEventListener('keyup', onFilter);
            }
            renderGcCatalog({ renderGrid: false });
        };
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initCatalog);
        } else {
            initCatalog();
        }
    })();

    function openPurchaseModalById(pid) {
        const p = GC_BY_ID.get(Number(pid));
        if (!p) return;
        openPurchaseModal({
            reloadly_product_id: p.id,
            product_name: p.name,
            currency_code: p.currency,
            vendor_markup: p.markup,
            min_value: p.min_value,
            max_value: p.max_value,
            denomination_type: p.denomination_type,
            fixed_values: p.fixed_values
        });
    }

    async function openPurchaseModal(p) {
        document.getElementById('p_id').value = p.reloadly_product_id;
        document.getElementById('modalTitle').innerText = 'Buy ' + p.product_name;
        const select = document.querySelector('#purchaseForm select[name="amount"]');
        const calcArea = document.getElementById('calcDisplay');
        
        select.innerHTML = '<option value="">Loading amounts...</option>';
        calcArea.innerHTML = '<div class="text-center py-3"><div class="spinner-border spinner-border-sm text-primary"></div> Calculating...</div>';
        new bootstrap.Modal(document.getElementById('purchaseModal')).show();

        const currency = p.currency_code || 'USD';
        try {
            const res = await fetch(`func/get-rate-ajax.php?from=${currency}&type=gift-card`).then(r => r.json());
            currentRate = res.rate || 1.0;
            currentCurrency = currency;

            let amounts = [];
            try {
                const fixed = (typeof p.fixed_values === 'string') ? JSON.parse(p.fixed_values) : p.fixed_values;
                const minV = parseFloat(p.min_value || 0);
                const maxV = parseFloat(p.max_value || 999999);
                amounts = (p.denomination_type === 'FIXED' && Array.isArray(fixed) && fixed.length) ? fixed : [10, 25, 50, 100, 200, 500].filter(v => v >= minV && v <= maxV);
                if (!amounts.length) amounts = [10, 25, 50, 100];
            } catch(e) { amounts = [10, 25, 50, 100]; }

            select.innerHTML = '';
            amounts.forEach(v => {
                const opt = new Option(`${v} ${currency}`, v);
                opt.dataset.markup = p.vendor_markup || 0;
                select.add(opt);
            });
            select.onchange = () => updateCalculation(select);
            updateCalculation(select);
        } catch(e) { calcArea.innerHTML = '<div class="alert alert-danger py-1 small">Connection failed</div>'; }
    }

    function updateCalculation(select) {
        if (!select || !select.value || select.selectedIndex === -1) return;
        const amount = parseFloat(select.value);
        const markup = parseFloat(select.options[select.selectedIndex].dataset.markup || 0) + VENDOR_FEE;
        const totalNaira = (amount * currentRate) * (1 + (markup / 100));

        document.getElementById('calcDisplay').innerHTML = `
            <div class="bg-primary-soft p-3 rounded-4 mt-3 small">
                <div class="d-flex justify-content-between mb-1"><span>Rate:</span><span class="fw-bold">₦${currentRate.toLocaleString()}/${currentCurrency}1</span></div>
                <div class="d-flex justify-content-between mb-1"><span>Platform Fee:</span><span class="fw-bold text-primary">${markup.toFixed(1)}%</span></div>
                <hr class="my-2 opacity-10">
                <div class="d-flex justify-content-between"><span class="fw-bold">Total Cost:</span><h4 class="fw-bold text-success mb-0">₦${totalNaira.toLocaleString(undefined, {minimumFractionDigits: 2})}</h4></div>
            </div>
        `;
    }

    function listCard(id, defPrice) {
        const price = prompt("Enter Selling Price (NGN):", defPrice);
        if(price) {
            const fd = bcFeatureActionBody(); fd.append('action', 'list_for_sale'); fd.append('card_id', id); fd.append('price', price);
            fetch('GiftCard.php', { method: 'POST', body: fd }).then(r => r.json()).then(res => { alert(res.message); if(res.status=='success') location.reload(); });
        }
    }

    function cancelListing(id) {
        if(!confirm('Delist this card?')) return;
        const fd = bcFeatureActionBody(); fd.append('action', 'cancel_listing'); fd.append('card_id', id);
        fetch('GiftCard.php', { method: 'POST', body: fd }).then(r => r.json()).then(res => { alert(res.message); if(res.status=='success') location.reload(); });
    }

    function buyP2PCard(id, price, name) {
        const label = name ? ` of ${name}` : '';
        if(!confirm(`Confirm P2P Purchase${label} for ₦${Number(price).toLocaleString()}?`)) return;
        const pin = prompt("Enter Transaction PIN:");
        if(pin) {
            const fd = bcFeatureActionBody(); fd.append('action', 'buy_p2p'); fd.append('card_id', id); fd.append('pin', pin);
            fetch('GiftCard.php', { method: 'POST', body: fd }).then(r => r.json()).then(res => { alert(res.message); if(res.status=='success') location.reload(); });
        }
    }

    function buyP2P(id, price, name) {
        return buyP2PCard(id, price, name);
    }

    function openTransferModal(id, name) {
        document.getElementById('t_card_id').value = id;
        new bootstrap.Modal(document.getElementById('transferModal')).show();
    }

    document.getElementById('purchaseForm').onsubmit = function(e) {
        e.preventDefault();
        const btn = this.querySelector('button[type="submit"]');
        const prevText = btn.innerText;
        btn.disabled = true; btn.innerText = 'Processing...';
        fetch('GiftCard.php', { method: 'POST', body: new FormData(this) }).then(r => r.json()).then(res => {
            alert(res.message);
            if(res.status === 'success') location.reload();
            else { btn.disabled = false; btn.innerText = prevText; }
        }).catch(() => {
            btn.disabled = false; btn.innerText = prevText;
            alert('Network error occurred.');
        });
    };

    document.getElementById('transferForm').onsubmit = function(e) {
        e.preventDefault();
        const fd = new FormData(this); fd.append('action', 'transfer_card');
        fetch('GiftCard.php', { method: 'POST', body: fd }).then(r => r.json()).then(res => {
            alert(res.message); if(res.status === 'success') location.reload();
        });
    };

    function copyText(msg, val) { navigator.clipboard.writeText(val); alert(msg); }
    </script>
</body>
</html>

<script src="../asset/bc-feature-email-otp.js" defer></script>
