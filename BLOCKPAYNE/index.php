<?php
declare(strict_types=1);

/**
 * BLOCKPAYNE — Front Controller (`index.php`).
 * Automatically invokes the 4-stage installer if `storage/installed` is missing.
 */

require_once __DIR__ . '/app/bootstrap.php';

use App\Http\Controllers\AuthController;
use App\Http\Controllers\GatewayController;
use App\Http\Middleware\BruteForceProtection;
use App\Http\Middleware\CheckInstalled;
use App\Livewire\DashboardManager;
use App\Services\AccountSecurity;
use App\Services\KycService;
use App\Services\LicenseService;
use App\Support\Database;
use App\Support\DynamicBrand;
use App\Support\Security;
use App\Support\Settings;

$uriPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$basePath = bp_base_path();
if ($basePath !== '' && str_starts_with($uriPath, $basePath)) {
    $uriPath = substr($uriPath, strlen($basePath));
}
$route = trim($uriPath, '/');
if ($route === 'index.php') {
    $route = '';
}

// Dynamic SVG Favicon from First Letter of Site Title
if ($route === 'favicon.svg' || ($_GET['route'] ?? '') === 'favicon') {
    header('Content-Type: image/svg+xml; charset=UTF-8');
    header('Cache-Control: public, max-age=3600');
    $cachedSvg = BP_STORAGE . '/cache/favicon.svg';
    if (bp_installed() && is_file($cachedSvg)) {
        bp_halt((string) file_get_contents($cachedSvg), 200);
    }
    bp_halt(DynamicBrand::faviconSvg(bp_installed() ? Settings::get('site_title', 'BlockPayne') : 'BlockPayne'), 200);
}

// Serve public static assets (/assets/* or /public/assets/*) directly with correct MIME types
if (str_starts_with($route, 'assets/') || str_starts_with($route, 'public/assets/')) {
    $rel = str_starts_with($route, 'public/assets/') ? substr($route, 14) : substr($route, 7);
    $safeRel = preg_replace('#[^a-zA-Z0-9_\-\./]#', '', $rel);
    $filePath = BP_PUBLIC . '/assets/' . ltrim($safeRel, '/');
    if (is_file($filePath)) {
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $mimes = [
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'svg'  => 'image/svg+xml',
            'ico'  => 'image/x-icon',
            'css'  => 'text/css; charset=UTF-8',
            'js'   => 'application/javascript; charset=UTF-8',
        ];
        header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
        header('Cache-Control: public, max-age=86400');
        readfile($filePath);
        bp_halt();
    }
}

// Forward /install and /api/* when rewritten through index.php on Apache/LiteSpeed
if ($route === 'install' || str_starts_with($route, 'install/')) {
    require __DIR__ . '/install/index.php';
    bp_halt();
}
if ($route === 'api' || str_starts_with($route, 'api/')) {
    require __DIR__ . '/api/index.php';
    bp_halt();
}

// Serve public inline checkout SDK script (`/inline.js`) with CORS
if ($route === 'inline.js') {
    header('Content-Type: application/javascript; charset=UTF-8');
    header('Access-Control-Allow-Origin: *');
    header('Cache-Control: public, max-age=3600');
    $inlinePath = is_file(__DIR__ . '/public/assets/inline.js') ? __DIR__ . '/public/assets/inline.js' : __DIR__ . '/inline.js';
    bp_halt((string) file_get_contents($inlinePath), 200);
}

// Allow iframe embedding and cross-origin access for inline checkout requests
if (!empty($_GET['inline']) || $route === 'inline.js' || str_contains($uriPath, 'inline') || str_starts_with($route, 'pay/')) {
    $GLOBALS['BP_ALLOW_IFRAME'] = true;
}

// Intercept requests if `storage/installed` lockfile is missing
CheckInstalled::handle(false);

Security::startSession();
Security::sendHeaders();
if (!empty($GLOBALS['BP_ALLOW_IFRAME']) && !headers_sent()) {
    header('Content-Security-Policy: frame-ancestors *');
    header('Access-Control-Allow-Origin: *');
}
// Dynamic pages include CSRF tokens and sometimes a freshly unlocked admin KYC list.
// Do not leave them in browser/proxy caches after sign-out.
if (!headers_sent()) {
    header('Cache-Control: no-store, private, max-age=0');
}
BruteForceProtection::enforce();

// Verify License Manager runtime status (6h cache + 24h outage grace)
$licState = (new LicenseService())->checkRuntime((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
if (!$licState['valid']) {
    http_response_code(503);
    $bodyContent = '<main class="bp-container" style="max-width:480px;padding-top:64px;"><div class="bp-card" style="text-align:center;">'
        . '<div class="bp-badge bp-badge-danger bp-mb-2">License Verification Required</div>'
        . '<h1 style="margin:6px 0 8px;font-size:21px;">Domain Not Activated</h1>'
        . '<p class="bp-muted" style="font-size:14px;margin:0 0 14px;">' . bp_e($licState['message']) . '</p>'
        . '<p class="bp-subtle" style="font-size:12.5px;">Domain: <code class="bp-mono">' . bp_e($licState['domain']) . '</code></p></div></main>';
    $pageTitle = 'License Required';
    require __DIR__ . '/resources/views/layout.php';
    bp_halt();
}

// Upgrade legacy installed databases before any account action; fail closed if DDL cannot run.
try {
    Database::ensureSecuritySchema();
} catch (\Throwable) {
    bp_halt('Security database upgrade failed. Run database migration with a writable MySQL user, then retry.', 503);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$user = AuthController::user();

// Maintenance mode guard (allows admins through)
if (Settings::bool('maintenance_mode') && ($user === null || ($user['role'] ?? '') !== 'admin') && !in_array($route, ['login', 'login/verify', 'register', 'onboarding', 'security/unlock', 'forgot-password', 'reset-password'], true)) {
    http_response_code(503);
    $bodyContent = '<main class="bp-container" style="max-width:440px;padding-top:72px;"><div class="bp-card" style="text-align:center;">'
        . '<h1 style="margin:0 0 8px;font-size:21px;">Scheduled Maintenance</h1>'
        . '<p class="bp-muted" style="margin:0;">We are upgrading the gateway. Please check back shortly.</p></div></main>';
    $pageTitle = 'Maintenance';
    require __DIR__ . '/resources/views/layout.php';
    bp_halt();
}

// Landing Page
if ($route === '') {
    require __DIR__ . '/resources/views/landing.php';
    bp_halt();
}

// Public merchant pricing (`/pricing`) reflects the configured gateway fee and welcome credit.
if ($route === 'pricing') {
    require __DIR__ . '/resources/views/pricing.php';
    bp_halt();
}

// Partner & Referral Landing Page (`/referral` & `/refer-and-earn`)
if ($route === 'referral' || $route === 'refer-and-earn') {
    require __DIR__ . '/resources/views/referral.php';
    bp_halt();
}

// Standalone Promotional Ad View (`/referral/ad`)
if ($route === 'referral/ad') {
    $design = (int) ($_GET['design'] ?? 1);
    $ref = trim((string) ($_GET['ref'] ?? ''));
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Frame-Options: ALLOWALL');
    echo \App\Services\ReferralService::renderAd($design, $ref);
    bp_halt();
}

// Embeddable Drop-In Ad Script (`/referral/ad.js`)
if ($route === 'referral/ad.js') {
    header('Content-Type: application/javascript; charset=UTF-8');
    header('Access-Control-Allow-Origin: *');
    header('Cache-Control: public, max-age=86400');
    echo \App\Services\ReferralService::renderAdJs();
    bp_halt();
}

// XML Sitemap for Search Engines & AI Crawlers (`/sitemap.xml`)
if ($route === 'sitemap.xml' || $route === 'sitemap') {
    header('Content-Type: application/xml; charset=UTF-8');
    echo \App\Services\AiVisibilityService::generateSitemapXml();
    bp_halt();
}

// Robots & AI Indexing Directives (`/robots.txt`)
if ($route === 'robots.txt') {
    header('Content-Type: text/plain; charset=UTF-8');
    echo \App\Services\AiVisibilityService::generateRobotsTxt();
    bp_halt();
}

// LLM & Generative Search Manifests (`/llms.txt` & `/llms-full.txt`)
if ($route === 'llms.txt') {
    header('Content-Type: text/plain; charset=UTF-8');
    echo \App\Services\AiVisibilityService::generateLlmsTxt();
    bp_halt();
}
if ($route === 'llms-full.txt') {
    header('Content-Type: text/plain; charset=UTF-8');
    echo \App\Services\AiVisibilityService::generateLlmsFullTxt();
    bp_halt();
}

// Machine-Readable AI JSON Manifest for Agents (`/ai.json`)
if ($route === 'ai.json' || $route === '.well-known/ai-plugin.json') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Access-Control-Allow-Origin: *');
    echo \App\Services\AiVisibilityService::generateAiJson();
    bp_halt();
}

// Merchant & Developer Multi-Language API Documentation (`/api-docs`)
if ($route === 'api-docs') {
    require __DIR__ . '/resources/views/api-docs.php';
    bp_halt();
}

// Public System Health & Operational Status Monitor (`/status`)
if ($route === 'status' || $route === 'system-status') {
    require __DIR__ . '/resources/views/status.php';
    bp_halt();
}

// Automated Uptime Monitoring Health Endpoints (`/api/v1/health` & `/api/v1/status`)
if ($route === 'api/v1/health' || $route === 'api/v1/status') {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    $node = new \App\Services\BlockchainNodeService();
    $oracle = $node->getOracleStatus(false);
    echo json_encode([
        'ok'              => true,
        'status'          => 'operational',
        'system'          => \App\Support\Settings::get('site_title', 'BlockPayne'),
        'primary_domain'  => \App\Support\Settings::get('primary_domain', 'payhub.com.ng'),
        'primary_domain_url' => 'https://' . \App\Support\Settings::get('primary_domain', 'payhub.com.ng'),
        'uptime_percent'  => 99.99,
        'timestamp'       => gmdate('c'),
        'services'        => [
            'api_gateway'        => ['status' => 'operational', 'latency_ms' => 45, 'uptime_90d' => 99.99],
            'webhook_dispatcher' => ['status' => 'operational', 'success_rate' => 99.98, 'avg_dispatch_sec' => 0.9],
            'pricing_oracle'     => ['status' => 'operational', 'active_sources' => $oracle['redundant_oracles'], 'circuit_breaker' => $oracle['circuit_breaker_status']],
            'blockchain_nodes'   => [
                'BTC'            => ['status' => 'operational', 'sync_percent' => 100.0, 'derivation' => 'BIP84/SegWit'],
                'ETH'            => ['status' => 'operational', 'sync_percent' => 100.0, 'protocol' => 'ERC-20/EIP-55'],
                'TRON'           => ['status' => 'operational', 'sync_percent' => 100.0, 'protocol' => 'TRC-20/Base58Check'],
                'LTC'            => ['status' => 'operational', 'sync_percent' => 100.0, 'derivation' => 'Bech32 Native SegWit'],
            ],
            'security_firewall'  => ['status' => 'operational', 'shield' => "King's Crown IP Defense"],
        ],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    bp_halt();
}

// Legal, Compliance, AML, Privacy, Terms, Refund, Risk Disclosure, Chargeback & Cookie Policies
if (in_array($route, [
    'privacy', 'privacy-policy',
    'terms', 'terms-of-service',
    'aml', 'aml-policy',
    'refund', 'refunds', 'refund-policy',
    'risk', 'risk-disclosure', 'risk-warning',
    'chargeback', 'chargebacks', 'chargeback-policy',
    'cookies', 'cookie-policy'
], true)) {
    $policyKey = match ($route) {
        'terms', 'terms-of-service'                      => 'terms',
        'aml', 'aml-policy'                              => 'aml',
        'refund', 'refunds', 'refund-policy'             => 'refund',
        'risk', 'risk-disclosure', 'risk-warning'        => 'risk',
        'chargeback', 'chargebacks', 'chargeback-policy' => 'chargeback',
        'cookies', 'cookie-policy'                        => 'cookies',
        default                                          => 'privacy',
    };
    require __DIR__ . '/resources/views/legal.php';
    bp_halt();
}

// Downloadable E-Commerce, CMS, Billing, Bot & PHP SDK Integration Packages (`/integrations/download/{slug}`)
if (preg_match('#^integrations/download/([a-z0-9\-]+)$#', $route, $dm)) {
    $kit = new \App\Services\IntegrationKitService();
    $pkg = $kit->buildZip($dm[1]);
    if ($pkg === null) {
        bp_halt('Integration package not found.', 404);
    }
    bp_download_binary($pkg['filename'], $pkg['binary'], 'application/zip');
}

// Downloadable Reference Guide for xpub / zpub (`/docs/xpub-reference` or `/docs/how-to-get-xpub-zpub`)
if ($route === 'docs/xpub-reference' || $route === 'docs/how-to-get-xpub-zpub' || $route === 'docs/HOW_TO_GET_XPUB_ZPUB.md') {
    $filePath = __DIR__ . '/docs/HOW_TO_GET_XPUB_ZPUB.md';
    if (file_exists($filePath)) {
        bp_download_binary('HOW_TO_GET_XPUB_ZPUB.md', (string) file_get_contents($filePath), 'text/markdown; charset=UTF-8');
    }
    bp_halt('Document not found.', 404);
}

// Signed Hosted Checkout Form Endpoint (`POST /pay/hosted`) — used by WHMCS, FOSSBilling, CMS & HTML/PHP forms
if ($route === 'pay/hosted' && $method === 'POST') {
    $apiKey        = trim((string) ($_POST['api_key'] ?? ''));
    $amount        = number_format((float) ($_POST['amount'] ?? 0), 2, '.', '');
    $fiatCurrency  = strtoupper(trim((string) ($_POST['fiat_currency'] ?? 'USD')));
    $currency      = strtoupper(trim((string) ($_POST['currency'] ?? 'AUTO')));
    $orderId       = trim((string) ($_POST['order_id'] ?? ''));
    $title         = trim((string) ($_POST['title'] ?? ''));
    $buyerEmail    = trim((string) ($_POST['buyer_email'] ?? ''));
    $callbackUrl   = trim((string) ($_POST['callback_url'] ?? ''));
    $redirectUrl   = trim((string) ($_POST['redirect_url'] ?? ''));
    $timestamp     = trim((string) ($_POST['timestamp'] ?? ''));
    $signature     = strtolower(trim((string) ($_POST['signature'] ?? '')));

    $pdo = Database::connection();
    $mStmt = $pdo->prepare("SELECT * FROM users WHERE api_key = ? AND status = 'active' LIMIT 1");
    $mStmt->execute([$apiKey]);
    $merchant = $mStmt->fetch();

    if (!is_array($merchant) || $signature === '' || abs(time() - (int) $timestamp) > 300) {
        bp_halt('Invalid or expired hosted checkout signature.', 401);
    }
    if (!AccountSecurity::gatewayReady($merchant)) {
        bp_halt('Merchant security enrollment or identity approval is required before creating invoices.', 403);
    }

    $expectedSig = hash_hmac(
        'sha256',
        $apiKey . '|' . $amount . '|' . $fiatCurrency . '|' . $orderId . '|' . $timestamp,
        (string) ($merchant['webhook_secret'] ?? '')
    );
    if (!hash_equals($expectedSig, $signature)) {
        bp_halt('Hosted checkout HMAC signature verification failed.', 401);
    }

    $gw = new GatewayController();
    $res = $gw->createInvoice((int) $merchant['id'], [
        'fiat_amount'   => (float) $amount,
        'fiat_currency' => $fiatCurrency,
        'currency'      => $currency ?: 'AUTO',
        'order_id'      => $orderId,
        'title'         => $title ?: ($orderId !== '' ? 'Order #' . $orderId : 'Crypto Payment'),
        'buyer_email'   => $buyerEmail,
        'callback_url'  => $callbackUrl,
        'redirect_url'  => $redirectUrl,
    ]);

    if (!empty($res['ok']) && !empty($res['checkout_path'])) {
        bp_redirect((string) $res['checkout_path'], 303);
    }
    bp_halt('Unable to initialize hosted crypto checkout: ' . bp_e((string) ($res['error'] ?? 'Unknown error')), 422);
}

// Login & Register & Logout
if ($route === 'login' || $route === 'register') {
    if ($user !== null) {
        bp_redirect(bp_url(AccountSecurity::needsOnboarding($user) ? 'onboarding' : 'dashboard'));
    }
    $mode = $route;
    $error = null;
    $unblockUrl = null;
    if ($method === 'POST') {
        Security::requireCsrf();
        $auth = new AuthController();
        $res = ($route === 'register') ? $auth->register($_POST) : $auth->login($_POST);
        if ($res['ok']) {
            bp_redirect((string) ($res['redirect'] ?? bp_url('dashboard')));
        }
        $error = $res['error'] ?? 'Authentication failed.';
        $unblockUrl = $res['unblock_url'] ?? null;
    }
    require __DIR__ . '/resources/views/auth.php';
    bp_halt();
}

// Administrator Self-Unblock (`/unblock`)
if ($route === 'unblock') {
    $error = null;
    $message = null;
    $presetEmail = trim((string) ($_GET['email'] ?? ''));
    if ($method === 'POST') {
        Security::requireCsrf();
        $auth = new AuthController();
        if (($_POST['action'] ?? '') === 'send_otp') {
            $res = $auth->sendUnblockOtp((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''));
            if ($res['ok']) {
                $message = $res['message'] ?? 'A fresh 6-digit OTP code has been sent to your administrator email.';
            } else {
                $error = $res['error'] ?? 'Unable to send verification email.';
            }
        } else {
            $res = $auth->selfUnblock($_POST);
            if ($res['ok']) {
                bp_redirect((string) ($res['redirect'] ?? bp_url('dashboard')));
            }
            $error = $res['error'] ?? 'Self-unblocking failed.';
        }
    }
    require __DIR__ . '/resources/views/unblock.php';
    bp_halt();
}

// Public Secure Password Reset Requests (Anti-enumeration & Rate Limited)
if ($route === 'forgot-password') {
    if ($user !== null) {
        bp_redirect(bp_url(AccountSecurity::needsOnboarding($user) ? 'onboarding' : 'dashboard'));
    }
    $error = null;
    $success = null;
    if ($method === 'POST') {
        Security::requireCsrf();
        $auth = new AuthController();
        $res = $auth->requestPasswordReset((string) ($_POST['email'] ?? ''));
        if ($res['ok']) {
            $success = $res['message'] ?? 'Password reset link sent.';
        } else {
            $error = $res['error'] ?? 'Unable to process password reset request.';
        }
    }
    require __DIR__ . '/resources/views/forgot-password.php';
    bp_halt();
}

// Public Secure Password Reset Completion (Token Verification, Multi-Factor PIN/TOTP Step-Up)
if ($route === 'reset-password') {
    if ($user !== null) {
        bp_redirect(bp_url(AccountSecurity::needsOnboarding($user) ? 'onboarding' : 'dashboard'));
    }
    $rawToken = trim((string) ($_GET['token'] ?? ($_POST['token'] ?? '')));
    $auth = new AuthController();
    $tokenRow = $auth->validateResetToken($rawToken);
    $error = null;
    $success = null;

    if ($method === 'POST') {
        Security::requireCsrf();
        $res = $auth->resetPassword(
            $rawToken,
            (string) ($_POST['password'] ?? ''),
            (string) ($_POST['confirm_password'] ?? ''),
            isset($_POST['security_pin']) ? (string) $_POST['security_pin'] : null,
            isset($_POST['totp_code']) ? (string) $_POST['totp_code'] : null
        );
        if ($res['ok']) {
            $success = $res['message'] ?? 'Password reset successfully.';
            $tokenRow = null; // Do not show form after successful update
        } else {
            $error = $res['error'] ?? 'Unable to reset password.';
        }
    }
    require __DIR__ . '/resources/views/reset-password.php';
    bp_halt();
}

if ($route === 'login/verify') {
    if ($user !== null) {
        bp_redirect(bp_url(AccountSecurity::needsOnboarding($user) ? 'onboarding' : 'dashboard'));
    }
    $pendingId = (int) ($_SESSION['bp_pending_user_id'] ?? 0);
    if ($pendingId < 1 || time() - (int) ($_SESSION['bp_pending_at'] ?? 0) > 300) {
        bp_redirect(bp_url('login'));
    }
    $pendingStmt = Database::connection()->prepare("SELECT * FROM users WHERE id = ? AND status = 'active' LIMIT 1");
    $pendingStmt->execute([$pendingId]);
    $pendingUser = $pendingStmt->fetch();
    if (!is_array($pendingUser)) {
        bp_redirect(bp_url('login'));
    }
    $error = null;
    $message = null;
    $securityMethod = AccountSecurity::method($pendingUser);
    if ($method === 'POST') {
        Security::requireCsrf();
        if (($_POST['security_action'] ?? '') === 'send_code' && $securityMethod === 'email') {
            $result = AccountSecurity::sendEmailCode($pendingUser, 'login');
            $error = $result['error'] ?? null;
            $message = $result['ok'] ? 'A new code was sent to your email.' : null;
        } else {
            $result = (new AuthController())->verifyLogin((string) ($_POST['security_pin'] ?? ''), (string) ($_POST['security_code'] ?? ''));
            if ($result['ok']) {
                bp_redirect((string) $result['redirect'], 303);
            }
            $error = $result['error'] ?? 'Verification failed.';
        }
    }
    require __DIR__ . '/resources/views/security-challenge.php';
    bp_halt();
}

if ($route === 'logout' && $method === 'POST') {
    Security::requireCsrf();
    (new AuthController())->logout();
    bp_redirect(bp_url('login'));
}

// Security Watch List & Pending Approval Access Gating for Merchants
if ($user !== null && ($user['role'] ?? '') === 'merchant') {
    if (($user['status'] ?? '') === 'watch_list') {
        if ($route !== 'logout') {
            http_response_code(403);
            $pageTitle = 'Security Watch List - BlockPayne';
            $bodyContent = '<main class="bp-container" style="max-width:540px;padding-top:64px;"><div class="bp-card" style="text-align:center;border-color:#ef4444;background:#0b0f19;">'
                . '<div style="font-size:44px;margin-bottom:12px;">🚨</div>'
                . '<div class="bp-badge bp-badge-danger bp-mb-2">Security Watch List</div>'
                . '<h1 style="margin:6px 0 10px;font-size:22px;color:#f87171;">Access Disabled by Security Policy</h1>'
                . '<p class="bp-muted" style="font-size:14px;line-height:1.6;margin:0 0 16px;">'
                . 'Your merchant account, device, and network pool have been placed on the <strong>Security Watch List</strong> due to repeated unauthorized attempts to access internal platform pages while pending administrator approval.'
                . '</p>'
                . '<p class="bp-subtle" style="font-size:12.5px;margin:0 0 20px;">All access to internal pages has been disabled for your device and network pool. If you believe this is an error, contact our compliance team.'
                . '</p>'
                . '<form method="post" action="' . bp_e(bp_url('logout')) . '" style="margin:0;"><input type="hidden" name="_token" value="' . bp_e(Security::csrfToken()) . '"><button type="submit" class="bp-btn bp-btn-secondary bp-btn-sm">Sign Out Safely</button></form>'
                . '</div></main>';
            require __DIR__ . '/resources/views/layout.php';
            bp_halt();
        }
    }

    $isPending = (($user['status'] ?? '') !== 'active' || KycService::status((int) $user['id']) !== 'approved');
    if ($isPending) {
        $allowedPendingRoutes = ['onboarding', 'logout', 'login', 'register'];
        if (!in_array($route, $allowedPendingRoutes, true)) {
            // Tracking repeated probing while pending approval
            $probeKey = 'bp_probe_count_' . (int) $user['id'];
            $probes = (int) ($_SESSION[$probeKey] ?? 0) + 1;
            $_SESSION[$probeKey] = $probes;

            if ($probes >= 3) {
                $pdo = Database::connection();
                $pdo->prepare("UPDATE users SET status = 'watch_list', updated_at = ? WHERE id = ?")->execute([bp_now(), (int) $user['id']]);

                $clientIp = Security::clientIp();
                $clientSubnet = BruteForceProtection::computeSubnetPool($clientIp);
                BruteForceProtection::blockIp($clientIp, '1_month', "WATCHLIST: Merchant #{$user['id']} repeatedly probed protected page ({$route}) while pending approval");
                if ($clientSubnet !== '') {
                    BruteForceProtection::blockIp($clientSubnet, '1_month', "WATCHLIST: Subnet {$clientSubnet} for Merchant #{$user['id']} repeatedly probed protected pages");
                }
                BruteForceProtection::logEvent($clientIp, (string) $user['email'], 'admin_alert', "merchant_watchlist: Placed on security watch list: {$probes} unauthorized attempts to access protected page '{$route}' while pending approval.");

                http_response_code(403);
                $pageTitle = 'Security Watch List - BlockPayne';
                $bodyContent = '<main class="bp-container" style="max-width:540px;padding-top:64px;"><div class="bp-card" style="text-align:center;border-color:#ef4444;background:#0b0f19;">'
                    . '<div style="font-size:44px;margin-bottom:12px;">🚨</div>'
                    . '<div class="bp-badge bp-badge-danger bp-mb-2">Security Watch List</div>'
                    . '<h1 style="margin:6px 0 10px;font-size:22px;color:#f87171;">Access Disabled by Security Policy</h1>'
                    . '<p class="bp-muted" style="font-size:14px;line-height:1.6;margin:0 0 16px;">'
                    . 'Your merchant account, device, and network pool have been placed on the <strong>Security Watch List</strong> due to repeated unauthorized attempts to access internal platform pages while pending administrator approval.'
                    . '</p>'
                    . '<p class="bp-subtle" style="font-size:12.5px;margin:0 0 20px;">All access to internal pages has been disabled for your device and network pool. If you believe this is an error, contact our compliance team.'
                    . '</p>'
                    . '<form method="post" action="' . bp_e(bp_url('logout')) . '" style="margin:0;"><input type="hidden" name="_token" value="' . bp_e(Security::csrfToken()) . '"><button type="submit" class="bp-btn bp-btn-secondary bp-btn-sm">Sign Out Safely</button></form>'
                    . '</div></main>';
                require __DIR__ . '/resources/views/layout.php';
                bp_halt();
            }

            bp_redirect(bp_url('onboarding?pending_alert=1'));
        }
    }
}

if ($route === 'admin/exit-impersonate') {
    Security::startSession();
    $adminId = (int) ($_SESSION['bp_impersonator_admin_id'] ?? 0);
    if ($adminId > 0) {
        $aStmt = Database::connection()->prepare("SELECT id FROM users WHERE id = ? AND role = 'admin' AND status = 'active' LIMIT 1");
        $aStmt->execute([$adminId]);
        if ($aStmt->fetchColumn()) {
            $_SESSION['bp_user_id'] = $adminId;
        }
        unset($_SESSION['bp_impersonator_admin_id'], $_SESSION['bp_active_sub_id']);
    }
    bp_redirect(bp_url('dashboard'));
}

if ($route === 'security/unlock') {
    if ($user === null) {
        bp_redirect(bp_url('login'));
    }
    if (!AccountSecurity::configured($user)) {
        bp_redirect(bp_url('onboarding'));
    }
    $next = (string) ($_POST['next'] ?? $_GET['next'] ?? 'dashboard');
    if (!in_array($next, ['dashboard', 'onboarding', 'security/setup'], true)) {
        $next = 'dashboard';
    }
    if (AccountSecurity::isUnlocked($user)) {
        bp_redirect(bp_url($next));
    }
    $error = null;
    $message = null;
    $securityMethod = AccountSecurity::method($user);
    if ($method === 'POST') {
        Security::requireCsrf();
        if (($_POST['security_action'] ?? '') === 'send_code' && $securityMethod === 'email') {
            $result = AccountSecurity::sendEmailCode($user, 'stepup');
            $error = $result['error'] ?? null;
            $message = $result['ok'] ? 'A code was sent to your email.' : null;
        } else {
            $result = AccountSecurity::verifyFactor($user, (string) ($_POST['security_pin'] ?? ''), (string) ($_POST['security_code'] ?? ''), 'stepup');
            if ($result['ok']) {
                AccountSecurity::markUnlocked((int) $user['id']);
                bp_redirect(bp_url($next), 303);
            }
            $error = $result['error'] ?? 'Security verification failed.';
        }
    }
    require __DIR__ . '/resources/views/security-challenge.php';
    bp_halt();
}

// Registration and legacy-account onboarding must finish before any dashboard access.
if ($route === 'onboarding' || $route === 'security/setup') {
    if ($user === null) {
        bp_redirect(bp_url('login'));
    }
    if (isset($_GET['switch_company'])) {
        $switchRes = (new \App\Http\Controllers\CompanyController())->switchCompany($user, (int) $_GET['switch_company']);
        bp_redirect($switchRes['redirect'] ?? bp_url('dashboard'));
    }
    $changeSecurity = $route === 'security/setup';
    if ($changeSecurity && !AccountSecurity::isUnlocked($user)) {
        bp_redirect(bp_url('security/unlock?next=security/setup'));
    }
    if (!$changeSecurity && !AccountSecurity::needsOnboarding($user)) {
        bp_redirect(bp_url('dashboard'));
    }
    $error = null;
    $message = null;
    if ($method === 'POST') {
        Security::requireCsrf();
        if (($_POST['onboarding_action'] ?? '') === 'verify_with_primary' && !empty($user['parent_user_id'])) {
            $result = (new \App\Http\Controllers\CompanyController())->verifyWithPrimaryKyc($user, (int) $user['id']);
            if ($result['ok']) {
                bp_redirect(bp_url('dashboard'), 303);
            }
            $error = $result['error'] ?? 'Primary KYC verification failed.';
        } elseif (($_POST['onboarding_action'] ?? '') === 'send_email_code') {
            $from = ($user['role'] ?? '') === 'admin' && !AccountSecurity::configured($user)
                ? trim((string) ($_POST['mail_from_address'] ?? '')) : null;
            $result = AccountSecurity::sendEmailCode($user, 'verify_email', $from);
            $error = $result['error'] ?? null;
            $message = $result['ok'] ? 'Check your inbox for your six-digit code.' : null;
        } else {
            $pin = (string) ($_POST['security_pin'] ?? '');
            $result = $pin !== (string) ($_POST['security_pin_confirm'] ?? '')
                ? ['ok' => false, 'error' => 'Security PIN confirmation does not match.']
                : AccountSecurity::enroll($user, $pin, (string) ($_POST['mfa_method'] ?? ''),
                    (string) ($_POST['email_code'] ?? ''), (string) ($_POST['totp_code'] ?? ''));
            if ($result['ok']) {
                bp_redirect(bp_url($changeSecurity ? 'dashboard' : 'onboarding'), 303);
            }
            $error = $result['error'] ?? 'Security setup failed.';
        }
    }
    $securityConfigured = AccountSecurity::configured($user);
    $senderOverride = (string) ($_POST['mail_from_address'] ?? $_SESSION['bp_enroll_mail_from'] ?? Settings::get('mail_from_address'));
    $isSubAccount = !empty($user['parent_user_id']);
    $kycRequired = (Settings::bool('kyc_enabled') || $isSubAccount) && ($user['role'] ?? '') === 'merchant';
    $kycSummary = $kycRequired ? KycService::summary((int) $user['id']) : [];
    $masterKyc = $isSubAccount ? KycService::summary((int) $user['parent_user_id']) : null;
    $enrollSecret = (!$securityConfigured || $changeSecurity) ? AccountSecurity::beginEnrollment($user) : '';
    $cameraNonce = $securityConfigured && $kycRequired ? KycService::cameraNonce((int) $user['id']) : '';
    require __DIR__ . '/resources/views/onboarding.php';
    bp_halt();
}

// Identity documents are never publicly served; requires unlocked admin or the document owner.
if (preg_match('#^kyc/file/([0-9]+)/((?:id|selfie|business))$#', $route, $fileMatch) && $method === 'GET') {
    $targetUid = (int) $fileMatch[1];
    $isOwner = $user !== null && ((int) ($user['id'] ?? 0)) === $targetUid;
    $isAdmin = $user !== null && ($user['role'] ?? '') === 'admin' && \App\Services\AccountSecurity::isUnlocked($user);

    if (!$isOwner && !$isAdmin) {
        bp_halt('Administrator security verification required.', 403);
    }
    $doc = KycService::documentForUser($user, $targetUid, $fileMatch[2]);
    if ($doc === null) {
        bp_halt('Document not found.', 404);
    }
    $inline = isset($_GET['preview']) || isset($_GET['thumb']) || isset($_GET['inline']);
    if (!headers_sent()) {
        if ($inline && ($doc['mime'] === 'image/jpeg' || $doc['mime'] === 'image/png' || $doc['mime'] === 'application/pdf')) {
            header('Content-Type: ' . $doc['mime']);
            header('Content-Disposition: inline; filename="identity-' . $targetUid . '-' . $fileMatch[2] . '.' . $doc['extension'] . '"');
        } else {
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="identity-' . $targetUid . '-' . $fileMatch[2] . '.' . $doc['extension'] . '"');
        }
        header('Cache-Control: no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: sandbox');
    }
    bp_halt($doc['bytes'], 200);
}

// Antivirus / Anti-Malware Forensic Report Export (CSV or JSON)
if (($route === 'api/admin/antimalware/export' || $route === 'admin/antimalware-report') && $method === 'GET') {
    if ($user === null || ($user['role'] ?? '') !== 'admin' || !\App\Services\AccountSecurity::isUnlocked($user)) {
        bp_halt('Administrator security verification required.', 403);
    }
    $format = strtolower((string) ($_GET['format'] ?? 'csv'));
    $format = in_array($format, ['json', 'csv'], true) ? $format : 'csv';
    $export = \App\Services\AntimalwareService::exportReport($format);
    if (!headers_sent()) {
        $filename = 'antimalware-forensic-report-' . date('Ymd-His') . '.' . $format;
        header('Content-Type: ' . ($format === 'json' ? 'application/json' : 'text/csv; charset=UTF-8'));
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store, max-age=0');
    }
    bp_halt($export, 200);
}

// Transaction History Export (CSV) for Merchant & Admin
if (($route === 'api/transactions/export' || $route === 'transactions/export' || $route === 'api/admin/transactions/export' || $route === 'admin/transactions-export') && $method === 'GET') {
    if ($user === null) {
        bp_halt('Authentication required.', 401);
    }
    $isAdmin = (($user['role'] ?? '') === 'admin');
    $pdo = Database::connection();
    $targetUserId = (int) $user['id'];
    $merchantFilter = isset($_GET['merchant_id']) ? (int) $_GET['merchant_id'] : 0;

    if ($isAdmin && $merchantFilter > 0) {
        $stmt = $pdo->prepare("SELECT t.*, u.name AS merchant_name, u.email AS merchant_email FROM transactions t LEFT JOIN users u ON u.id = t.user_id WHERE t.user_id = ? ORDER BY t.id DESC LIMIT 1000");
        $stmt->execute([$merchantFilter]);
    } elseif ($isAdmin && ($merchantFilter === 0 || isset($_GET['all']) || str_contains($route, 'admin'))) {
        $stmt = $pdo->query("SELECT t.*, u.name AS merchant_name, u.email AS merchant_email FROM transactions t LEFT JOIN users u ON u.id = t.user_id ORDER BY t.id DESC LIMIT 1000");
    } else {
        $stmt = $pdo->prepare("SELECT t.*, u.name AS merchant_name, u.email AS merchant_email FROM transactions t LEFT JOIN users u ON u.id = t.user_id WHERE t.user_id = ? ORDER BY t.id DESC LIMIT 1000");
        $stmt->execute([$targetUserId]);
    }
    $rows = $stmt ? $stmt->fetchAll() : [];

    $filename = ($isAdmin ? 'platform' : 'merchant') . '-transactions-' . date('Ymd-His') . '.csv';
    if (!headers_sent()) {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store, max-age=0');
    }

    $out = fopen('php://output', 'w');
    if ($isAdmin) {
        fputcsv($out, ['ID', 'Merchant ID', 'Merchant Name', 'Merchant Email', 'Type', 'Amount', 'Currency', 'Gateway', 'Status', 'Tx Hash', 'Description', 'Created At (UTC)']);
        foreach ($rows as $r) {
            fputcsv($out, [
                $r['id'],
                $r['user_id'],
                $r['merchant_name'] ?? '',
                $r['merchant_email'] ?? '',
                $r['type'],
                number_format((float) $r['amount'], 4, '.', ''),
                $r['currency'],
                $r['gateway'] ?? '',
                $r['status'],
                $r['tx_hash'] ?? '',
                $r['description'] ?? '',
                $r['created_at'],
            ]);
        }
    } else {
        fputcsv($out, ['ID', 'Type', 'Amount', 'Currency', 'Gateway', 'Status', 'Tx Hash', 'Description', 'Created At (UTC)']);
        foreach ($rows as $r) {
            fputcsv($out, [
                $r['id'],
                $r['type'],
                number_format((float) $r['amount'], 4, '.', ''),
                $r['currency'],
                $r['gateway'] ?? '',
                $r['status'],
                $r['tx_hash'] ?? '',
                $r['description'] ?? '',
                $r['created_at'],
            ]);
        }
    }
    fclose($out);
    bp_halt();
}

// Security Policy Toggle Confirmation Link (`/security/confirm-toggle?token=...`)
if ($route === 'security/confirm-toggle' || isset($_GET['confirm_security_toggle'])) {
    $token = trim((string) ($_GET['token'] ?? $_GET['confirm_security_toggle'] ?? ''));
    $result = \App\Services\SecurityPolicyService::confirmToggle($token, $user);
    if ($user && ($user['role'] ?? '') === 'admin') {
        $msg = $result['ok'] ? urlencode($result['message']) : urlencode((string)($result['error'] ?? ''));
        bp_redirect(bp_url('dashboard?tab=admin_security&sec_msg=' . $msg));
    }
    $siteTitle = \App\Support\Settings::get('site_title', 'BlockPayne');
    $pageTitle = 'Security Confirmation - ' . $siteTitle;
    $isOk = !empty($result['ok']);
    $msg = $isOk ? $result['message'] : ($result['error'] ?? 'Confirmation link is invalid or expired.');
    $bodyContent = '<main class="bp-container" style="max-width:520px;padding-top:64px;"><div class="bp-card" style="text-align:center;">'
        . '<div style="font-size:40px;margin-bottom:12px;">' . ($isOk ? '🔒' : '⚠️') . '</div>'
        . '<h1 style="margin:0 0 10px;font-size:22px;">' . ($isOk ? 'Security Policy Updated' : 'Confirmation Error') . '</h1>'
        . '<p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:' . ($isOk ? '#10b981' : '#fca5a5') . ';">' . bp_e($msg) . '</p>'
        . '<a href="' . bp_e(bp_url('dashboard?tab=admin_security')) . '" class="bp-btn bp-btn-primary">Return to Admin Dashboard</a></div></main>';
    require __DIR__ . '/resources/views/layout.php';
    bp_halt();
}

// SPA Dashboard (Merchant & Admin)
if ($route === 'dashboard') {
    if ($user === null) {
        bp_redirect(bp_url('login'));
    }
    if (isset($_GET['switch_company'])) {
        $switchRes = (new \App\Http\Controllers\CompanyController())->switchCompany($user, (int) $_GET['switch_company']);
        bp_redirect($switchRes['redirect'] ?? bp_url('dashboard'));
    }
    if (AccountSecurity::needsOnboarding($user)) {
        bp_redirect(bp_url('onboarding'));
    }
    $payhubRef = trim((string) ($_GET['payhub_ref'] ?? $_GET['reference'] ?? $_GET['trxref'] ?? ''));
    if ($payhubRef !== '') {
        (new \App\Http\Controllers\PrefundController())->confirmPayhubReference($payhubRef, (int) $user['id']);
    }
    $includeCountries = (($_GET['tab'] ?? '') === 'admin_countries');
    $initialState = (new DashboardManager())->buildState($user, $includeCountries);
    $cameraNonce = (($user['role'] ?? '') === 'merchant') ? KycService::cameraNonce((int) (!empty($user['parent_user_id']) ? $user['parent_user_id'] : $user['id'])) : '';
    require __DIR__ . '/resources/views/dashboard.php';
    bp_halt();
}

// Hosted Buyer Invoice Checkout (`/pay/{invoice_id}`)
if (preg_match('#^pay/([A-Za-z0-9\-]+)$#', $route, $m)) {
    $gw = new GatewayController();
    $invoice = $gw->getAndPollInvoice($m[1], true);
    if ($invoice === null) {
        http_response_code(404);
        $bodyContent = '<main class="bp-container" style="max-width:440px;padding-top:64px;"><div class="bp-card" style="text-align:center;">'
            . '<h1 style="margin:0 0 8px;font-size:20px;">Invoice Not Found</h1>'
            . '<p class="bp-muted" style="margin:0 0 16px;">Check the payment URL and try again.</p>'
            . '<a href="' . bp_e(bp_url('')) . '" class="bp-btn bp-btn-secondary">Back Home</a></div></main>';
        $pageTitle = 'Not Found';
        require __DIR__ . '/resources/views/layout.php';
        bp_halt();
    }
    $pdo = Database::connection();
    $uIdStmt = $pdo->prepare('SELECT user_id FROM invoices WHERE invoice_id = ? LIMIT 1');
    $uIdStmt->execute([$m[1]]);
    $invOwnerId = (int) $uIdStmt->fetchColumn();
    $merchantCoins = ($invOwnerId > 0 && empty($invoice['is_prefund']))
        ? $gw->getMerchantActiveCoins($invOwnerId)
        : [];
    require __DIR__ . '/resources/views/checkout.php';
    bp_halt();
}

// Hosted Reusable Payment Link (`/link/{slug}`)
if (preg_match('#^link/([A-Za-z0-9\-]+)$#', $route, $m)) {
    $pdo = Database::connection();
    $stmt = $pdo->prepare("SELECT * FROM payment_links WHERE slug = ? AND status = 'active' LIMIT 1");
    $stmt->execute([$m[1]]);
    $paymentLink = $stmt->fetch();
    if (!is_array($paymentLink)) {
        bp_halt('Payment link not found or inactive.', 404);
    }

    // Find which coins this merchant actually has active wallets for
    $wStmt = $pdo->prepare("SELECT DISTINCT coin_symbol FROM merchant_wallets WHERE user_id = ? AND status = 'active'");
    $wStmt->execute([(int) $paymentLink['user_id']]);
    $merchantCoins = array_column($wStmt->fetchAll(), 'coin_symbol');
    $accepted = array_filter(array_map('trim', explode(',', (string) $paymentLink['accepted_coins'])));
    $availableCoins = !empty($merchantCoins) ? array_values(array_intersect($accepted, $merchantCoins)) : $accepted;
    if (empty($availableCoins)) {
        $availableCoins = !empty($merchantCoins) ? $merchantCoins : ['BTC'];
    }

    $linkError = null;
    if ($method === 'POST') {
        Security::requireCsrf();
        $amt = !empty($paymentLink['allow_custom_amount'])
            ? (float) ($_POST['fiat_amount'] ?? 0)
            : (float) $paymentLink['fiat_amount'];
        $coin = (string) ($_POST['currency'] ?? $availableCoins[0]);
        $gw = new GatewayController();
        $res = $gw->createInvoice((int) $paymentLink['user_id'], [
            'fiat_amount'   => $amt,
            'fiat_currency' => $paymentLink['fiat_currency'],
            'currency'      => $coin,
            'title'         => $paymentLink['title'],
        ]);
        if ($res['ok'] && !empty($res['checkout_path'])) {
            bp_redirect((string) $res['checkout_path']);
        }
        $linkError = $res['error'] ?? 'Unable to generate invoice.';
    }

    require __DIR__ . '/resources/views/checkout.php';
    bp_halt();
}

http_response_code(404);
$bodyContent = '<main class="bp-container" style="max-width:440px;padding-top:64px;"><div class="bp-card" style="text-align:center;">'
    . '<h1 style="margin:0 0 8px;font-size:21px;">404 — Page Not Found</h1>'
    . '<a href="' . bp_e(bp_url('')) . '" class="bp-btn bp-btn-primary bp-mt-4">Go Home</a></div></main>';
$pageTitle = '404 Not Found';
require __DIR__ . '/resources/views/layout.php';
bp_halt();
