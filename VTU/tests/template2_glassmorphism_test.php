<?php
$root = dirname(__DIR__);

$n = 0;
function t2_check($ok, $label) {
    global $n;
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    $n++;
}

$GLOBALS['t2_test_disabled'] = array();
function isServiceEnabled($name, $vid = null) {
    return !in_array(strtolower(trim((string)$name)), $GLOBALS['t2_test_disabled'], true);
}

$_SERVER['HTTP_HOST'] = 'glass.example.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['HTTPS'] = 'on';
$connection_server = null;

// 1. Edition parity and syntax check
t2_check(
    file_get_contents($root . '/DGV7.0-SAAS/index-bc-style-template-2.php') ===
    file_get_contents($root . '/DGV7.0-NON-SAAS/index-bc-style-template-2.php'),
    'index-bc-style-template-2.php matches across SAAS and NON-SAAS'
);

// 2. Render offline with default all-enabled Service Control Center
ob_start();
require $root . '/DGV7.0-SAAS/index-bc-style-template-2.php';
$html = ob_get_clean();
while (ob_get_level() > 0) {
    $inner = ob_get_clean();
    if ($inner !== false) $html .= $inner;
}

t2_check(strpos($html, 'backdrop-filter: blur(24px)') !== false, 'uses modern glassmorphism styling');
t2_check(strpos($html, 'Warning:') === false && strpos($html, 'Undefined array key') === false && strpos($html, 'foreach() argument') === false, 'renders cleanly with zero PHP warnings');
t2_check(strpos($html, 'id="pswitch"') !== false && strpos($html, 'data-w="personal"') !== false && strpos($html, 'data-w="business"') !== false, 'includes Meridian-1 Personal/Business switcher');
t2_check(strpos($html, 'is a leading VTU and digital finance platform in Nigeria, offering the cheapest data bundles and instant airtime top-ups online. Whether you are looking to buy cheap MTN SME data, affordable Airtel and Glo gifting plans, or pay everyday bills, our automated platform delivers 24/7. Every personal service displayed on this page automatically reflects your live Service Control Center settings.') !== false, 'hero lede renders dynamic site title with updated platform copy');
t2_check(strpos($html, '<h1>Digital wallets, virtual cards, cheap data, and everyday bills—all in one place.</h1>') !== false, 'hero heading renders updated headline');
t2_check(strpos(file_get_contents($root . '/DGV7.0-SAAS/index-bc-style-template-2.php'), 'DataGifting') === false, 'does not hardcode DataGifting in template 2');

// Meridian-1 menu items
foreach (array(
    '>Home</a>',
    '>Services</a>',
    '>Business</a>',
    '>Refer &amp; Earn</a>',
    '>Security</a>',
    '>Support</a>',
    '>Personal Home</a>',
    '>All Services</a>',
    '>Developers &amp; API</a>',
    '>Merchant &amp; Resellers</a>',
    '>Get the App</a>',
) as $menu_needle) {
    t2_check(strpos($html, $menu_needle) !== false, 'menu includes Meridian-1 item: ' . $menu_needle);
}

// 3. Personal Features categories & items
foreach (array(
    'Personal Features',
    'Accounts &amp; Payments',
    'Everyday Services',
    'Cards &amp; Digital Assets',
    'Rewards &amp; Tools',
    'Security &amp; Support',
    'Personal wallet and account dashboard',
    'Wallet funding and payment receipts',
    'Local transfers and wallet-to-wallet transfers',
    'International transfer requests',
    'Virtual bank accounts',
    'Transaction history and payment tracking',
    'Live currency conversion and indicative FX rates',
    'Airtime purchase',
    'Mobile data purchase',
    'Electricity bill payments',
    'Cable TV subscriptions',
    'Betting account funding',
    'Examination PINs',
    'Travel eSIM services',
    'Tuition payment requests',
    'Virtual dollar cards',
    'Gift card services',
    'Crypto Buy/Sell and stablecoin services',
    'Referral programme',
    'Loyalty points and rewards',
    'Transaction calculator',
    'AI assistant and budgeting tools',
    'Identity verification—KYC',
    'Security PIN',
    'Google Authenticator and email OTP options',
    'Account recovery and security settings',
    'Customer support and dispute assistance',
) as $feature_needle) {
    t2_check(strpos($html, $feature_needle) !== false, 'renders Personal Feature text: ' . $feature_needle);
}

// Crypto service is active when enabled in Service Control Center (no Pending replacement integration)
t2_check(strpos($html, 'Pending replacement integration') === false && strpos($html, 'Crypto Buy/Sell and stablecoin services') !== false, 'crypto_hub is active when enabled in Service Control Center');

// All internal links exist in both SAAS and NON-SAAS
preg_match_all('/href="([^"]+)"/', $html, $matches);
foreach (array_unique($matches[1]) as $url) {
    $url = html_entity_decode($url, ENT_QUOTES, 'UTF-8');
    if (preg_match('~^(https://|#|mailto:|tel:)~', $url)) continue;
    $path = parse_url($url, PHP_URL_PATH);
    t2_check($path === '/' || (is_file($root . '/DGV7.0-SAAS' . $path) && is_file($root . '/DGV7.0-NON-SAAS' . $path)), 'destination exists in both editions: ' . $path);
}

// 4. Verify Service Control Center gating dynamically hides/moves disabled services into Coming Soon
$GLOBALS['t2_test_disabled'] = array('airtime', 'virtual_card', 'virtual_bank_display', 'ai_suite', 'password_reset', 'crypto_hub');
ob_start();
require $root . '/DGV7.0-SAAS/index-bc-style-template-2.php';
$gated_html = ob_get_clean();
while (ob_get_level() > 0) {
    $inner = ob_get_clean();
    if ($inner !== false) $gated_html .= $inner;
}

$cs_pos = strpos($gated_html, 'id="coming-soon"');
t2_check($cs_pos !== false, 'coming-soon section rendered for disabled services');
$active_section = substr($gated_html, 0, $cs_pos);
$cs_section = substr($gated_html, $cs_pos);
t2_check(strpos($active_section, 'Airtime purchase') === false && strpos($cs_section, 'Airtime purchase') !== false, 'disabled airtime moved from active pillars to Coming Soon');
t2_check(strpos($active_section, 'Virtual dollar cards') === false && strpos($cs_section, 'Virtual dollar cards') !== false, 'disabled virtual_card moved from active pillars to Coming Soon');
t2_check(strpos($active_section, 'Virtual bank accounts') === false && strpos($cs_section, 'Virtual bank accounts') !== false, 'disabled virtual_bank_display moved from active pillars to Coming Soon');
t2_check(strpos($active_section, 'AI assistant and budgeting tools') === false && strpos($cs_section, 'AI assistant and budgeting tools') !== false, 'disabled ai_suite moved from active pillars to Coming Soon');
t2_check(strpos($active_section, 'Crypto Buy/Sell and stablecoin services') === false && strpos($cs_section, 'Crypto Buy/Sell and stablecoin services') !== false, 'disabled crypto_hub moved from active pillars to Coming Soon');
t2_check(strpos($gated_html, 'id="t2FxCard"') !== false, 'currency_conversion preview stays active when enabled');

echo "$n template-2 glassmorphism & service control checks passed\n";
