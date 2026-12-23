<?php
$n = 0;
function dcheck($ok, $msg) {
    global $n;
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $msg);
    }
    $n++;
}

$root = dirname(__DIR__);
$saasSrc = file_get_contents($root . '/DGV7.0-SAAS/web/Dashboard.php');
$nonSaasSrc = file_get_contents($root . '/DGV7.0-NON-SAAS/web/Dashboard.php');

dcheck($saasSrc !== false && $nonSaasSrc !== false, 'Both Dashboard.php files exist');
dcheck($saasSrc === $nonSaasSrc, 'Edition parity: web/Dashboard.php is identical in SAAS and NON-SAAS');

foreach (['SAAS', 'NON-SAAS'] as $edition) {
    $src = file_get_contents($root . '/DGV7.0-' . $edition . '/web/Dashboard.php');
    try {
        token_get_all($src, TOKEN_PARSE);
        dcheck(true, "$edition Dashboard.php parses cleanly");
    } catch (ParseError $e) {
        dcheck(false, "$edition Dashboard.php parse error: " . $e->getMessage());
    }

    // Core functional & integration markers
    foreach ([
        'bc-secure-session.php',
        'bc-config.php',
        'SecurityPIN.php',
        'sas_vendor_status_messages',
        'HTTP_X_PK_PREFETCH',
        'bc-plate-app.php',
        'bc_app_head(',
        'bc_app_sidebar(',
        'bc_app_topbar(',
        'bc_sql_successful_deposit()',
        'bc_sql_successful_sale()',
        'sas_dashboard_cache',
        'user_stats_v2',
        'get_user_vtu_details',
        'bc_loyalty_get_user_spend_progress',
        'bc-dashboard-accounts.php',
        'bc_intl_airtime_service_branding',
        'bc_app_group_has_visible',
        'short-trans.php',
        '.dgd-tx-host > .card > .card-header',
        'dgdToggleBalance',
        'biometric-handler.js" defer',
        'ajax-sync-accounts.php?source=dashboard',
        'biometric-ajax.php?action=status',
        'bc_promo_resolve_active_ad',
        'bc_promo_ad_render_web_modal',
        'bc_app_foot(',
    ] as $marker) {
        dcheck(strpos($src, $marker) !== false, "$edition Dashboard.php preserves $marker");
    }
}

// Render-execute the body/template logic of Dashboard.php (from line after bc_app_topbar)
// using a sandboxed closure to verify zero runtime PHP errors across both editions.
$bodyStart = strpos($saasSrc, '$dash_account_type');
$bodyEnd = strpos($saasSrc, '<?php bc_app_foot(); ?>');
dcheck($bodyStart !== false && $bodyEnd !== false, 'Dashboard body boundaries located');
$dashBody = substr($saasSrc, $bodyStart, $bodyEnd - $bodyStart);

// Stub runtime environment
$connection_server = new stdClass();
$get_logged_user_details = [
    'id' => 42,
    'vendor_id' => 7,
    'username' => 'alice',
    'balance' => 12500.50,
    'account_level' => 1,
    'kyc_status' => 0,
    'transaction_pin' => '1234',
];
$get_all_site_details = ['site_title' => 'DemoVTU'];
$needs_media_kyc = false;
$_SESSION = ['user_session' => 'alice', 'promo_ad_login_seq' => 'seq123'];

class DashMockResult {
    public $rows;
    public function __construct($rows) { $this->rows = $rows; }
}
function mysqli_query($conn, $sql) {
    if (strpos($sql, 'sas_dashboard_cache') !== false && strpos($sql, 'SELECT') !== false) {
        return new DashMockResult([['cache_value' => json_encode(['deposit' => 50000, 'spent' => 37499.50])]]);
    }
    return new DashMockResult([]);
}
function mysqli_num_rows($res) { return is_object($res) ? count($res->rows) : 0; }
function mysqli_fetch_assoc($res) { return is_object($res) && !empty($res->rows) ? array_shift($res->rows) : null; }
function mysqli_real_escape_string($conn, $val) { return addslashes((string)$val); }
function mysqli_prepare($conn, $sql) { return false; }
function bc_sql_successful_deposit() { return 'status=1'; }
function bc_sql_successful_sale() { return 'status=1'; }
function bc_fintech_account_type($u) { return 'personal'; }
function accountLevel($lvl) { return 'Tier ' . $lvl; }
function isServiceEnabled($name, $vid = null) { return true; }
function isKYCEnforced() { return true; }
function toDecimal($val, $dp) { return number_format((float)$val, (int)$dp); }
function get_user_vtu_details($u) { return ['total_points' => 450, 'streak_day' => 3, 'is_eligible' => true]; }
function bc_loyalty_get_user_spend_progress($c, $vid, $u) {
    return ['enabled' => true, 'target_amount' => 10000, 'reward_coins' => 250, 'percent' => 65, 'current_cycle_spend' => 6500, 'remaining_amount' => 3500];
}
function bc_intl_airtime_service_branding($c, $vid) { return ['title' => 'Global Airtime', 'has_giftcards' => true]; }
function bc_app_group_has_visible($g) { return true; }
function bc_promo_resolve_active_ad($c, $vid) { return ['id' => 9, 'title' => 'Promo']; }
function bc_promo_ad_render_web_modal($ad, $seq) { return '<div id="mockPromoModal" data-seq="' . htmlspecialchars($seq, ENT_QUOTES, 'UTF-8') . '"></div>'; }

// Replace the two relative file includes in the extracted snippet with no-ops for isolated render verification
$testBody = str_replace(
    [
        'include(__DIR__ . "/../func/bc-dashboard-accounts.php");',
        'include("../func/short-trans.php");',
        '__DIR__ . \'/../func/bc-intl-airtime.php\'',
        '__DIR__ . \'/../func/bc-spend-milestone.php\'',
        '__DIR__ . \'/../func/bc-promo-ads.php\'',
    ],
    [
        'echo "<!-- mock-accounts-block -->";',
        'echo "<div class=\"card\"><div class=\"card-header\">Dup</div><div class=\"px-4 pt-3\">Dup</div><div class=\"table-responsive\"><table><tr><td>tx-row</td></tr></table></div></div>";',
        '\'/nonexistent-intl-airtime.php\'',
        '\'/nonexistent-spend-milestone.php\'',
        '\'/nonexistent-promo-ads.php\'',
    ],
    $dashBody
);

ob_start();
eval($testBody);
$html = ob_get_clean();

foreach ([
    'Identity Verification Required',
    'Start KYC Now',
    '₦12,500.50',
    '₦50,000.00',
    '₦37,499.50',
    '450 <small>Coins</small>',
    '3 day streak',
    '<!-- mock-accounts-block -->',
    'Global &amp; Fintech Services',
    '8 Live Services',
    'All Services',
    'Identity Services',
    'Recent Transactions',
    'tx-row',
    'Share Link',
    'Submit Payment',
    'id="mockPromoModal" data-seq="seq123"',
] as $rendered) {
    dcheck(strpos($html, $rendered) !== false, "Rendered HTML includes '$rendered'");
}
$sharePos = strpos($html, 'href="ShareFund.php"');
$submitPos = strpos($html, '<i class="bi bi-cash-stack"></i><span>Submit Payment</span>');
dcheck($sharePos !== false && $submitPos !== false && $sharePos < $submitPos, 'Submit Payment button is positioned beside Share Link');

echo "$n web Dashboard redesign checks passed\n";
