<?php
declare(strict_types=1);

use App\Http\Controllers\AuthController;
use App\Services\IntegrationKitService;
use App\Support\DynamicBrand;
use App\Support\Icons;
use App\Support\Settings;

/**
 * Developer & Merchant Multi-Language API + E-Commerce / CMS / Bot Integration Hub (`/api-docs`).
 */
$siteTitle = Settings::get('site_title', 'BlockPayne');
$user = AuthController::user();
$baseUrl = rtrim(bp_abs_url(''), '/');
$apiBase = $baseUrl . '/api/v1';

$placeholderKey = 'bp_live_your_api_key_here';
$placeholderSecret = 'your_webhook_secret_here';
// Live credentials are never embedded in public documentation HTML; reveal them via a verified dashboard action.
$catalog = IntegrationKitService::catalog();

ob_start();
?>
<header class="bp-topbar bp-public-topbar">
  <div class="bp-container bp-topbar-inner">
    <a href="<?= bp_e(bp_url('')) ?>" class="bp-brand-row" aria-label="<?= bp_e($siteTitle) ?>">
      <?= DynamicBrand::renderLogoIcon($siteTitle) ?>
      <span class="bp-nav-brand-title"><?= bp_e($siteTitle) ?></span>
      <span class="bp-badge bp-badge-info bp-hide-xs" style="margin-left:4px;">API &amp; Plugins</span>
    </a>

    <div class="bp-flex-gap bp-nav-desktop">
      <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">Pricing</a>
      <a href="<?= bp_e(bp_url('referral')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">
        <?= Icons::svg('gift', 13) ?>
        <span>Refer &amp; Earn</span>
      </a>
      <?php if ($user): ?>
        <a href="<?= bp_e(bp_url('dashboard?tab=api')) ?>" class="bp-btn bp-btn-secondary bp-btn-sm">
          <?= Icons::svg('key', 15) ?>
          <span>API Keys</span>
        </a>
        <a href="<?= bp_e(bp_url('dashboard')) ?>" class="bp-btn bp-btn-primary bp-btn-sm">
          <?= Icons::svg('grid', 15) ?>
          <span>Dashboard</span>
        </a>
      <?php else: ?>
        <a href="<?= bp_e(bp_url('login')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">Sign In</a>
        <a href="<?= bp_e(bp_url('register')) ?>" class="bp-btn bp-btn-primary bp-btn-sm">Get API Key</a>
      <?php endif; ?>
    </div>

    <div class="bp-nav-mobile-actions">
      <?php if ($user): ?>
        <a href="<?= bp_e(bp_url('dashboard')) ?>" class="bp-btn bp-btn-primary bp-btn-xs">
          <span>Dashboard</span>
        </a>
      <?php else: ?>
        <a href="<?= bp_e(bp_url('register')) ?>" class="bp-btn bp-btn-primary bp-btn-xs">
          <span>Get API Key</span>
        </a>
      <?php endif; ?>
      <button type="button" class="bp-mobile-menu-toggle" aria-label="Toggle navigation menu" aria-expanded="false">
        <span class="bp-hamburger-icon"><?= Icons::svg('menu', 22) ?></span>
        <span class="bp-close-icon bp-hidden"><?= Icons::svg('close', 22) ?></span>
      </button>
    </div>
  </div>

  <div class="bp-mobile-nav-panel bp-hidden" aria-hidden="true">
    <div class="bp-container" style="padding:16px;">
      <div class="bp-mobile-nav-links">
        <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-mobile-nav-link">
          <?= Icons::svg('coins', 18) ?>
          <span>Pricing &amp; Low Fees</span>
        </a>
        <a href="<?= bp_e(bp_url('referral')) ?>" class="bp-mobile-nav-link">
          <?= Icons::svg('gift', 18) ?>
          <span>Refer &amp; Earn Program</span>
          <span class="bp-badge bp-badge-success" style="font-size:11px;margin-left:auto;">Earn $5</span>
        </a>
        <a href="<?= bp_e(bp_url('api-docs')) ?>" class="bp-mobile-nav-link" style="color:var(--bp-accent);font-weight:700;">
          <?= Icons::svg('code', 18) ?>
          <span>API Docs &amp; Integration</span>
        </a>
        <hr style="border:none;border-top:1px solid #e2e8f0;margin:8px 0;">
        <?php if ($user): ?>
          <a href="<?= bp_e(bp_url('dashboard?tab=api')) ?>" class="bp-btn bp-btn-secondary" style="padding:12px 16px;font-size:15px;justify-content:center;width:100%;margin-bottom:8px;">
            <?= Icons::svg('key', 16) ?>
            <span>View API Keys</span>
          </a>
          <a href="<?= bp_e(bp_url('dashboard')) ?>" class="bp-btn bp-btn-primary" style="padding:12px 16px;font-size:15px;justify-content:center;width:100%;">
            <?= Icons::svg('grid', 16) ?>
            <span>Open Dashboard</span>
          </a>
        <?php else: ?>
          <div style="display:flex;flex-direction:column;gap:10px;">
            <a href="<?= bp_e(bp_url('login')) ?>" class="bp-btn bp-btn-secondary" style="padding:12px 16px;font-size:15px;justify-content:center;width:100%;">
              <?= Icons::svg('user', 16) ?>
              <span>Sign In to Merchant Account</span>
            </a>
            <a href="<?= bp_e(bp_url('register')) ?>" class="bp-btn bp-btn-primary" style="padding:12px 16px;font-size:15px;justify-content:center;width:100%;">
              <span>Get API Key Free</span>
              <?= Icons::svg('arrow-right', 15) ?>
            </a>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</header>

<nav class="bp-container bp-docs-jumpbar" aria-label="Jump to developer documentation">
  <a href="#overview" class="bp-btn bp-btn-ghost bp-btn-sm">Start</a>
  <a href="#wallet-setup" class="bp-btn bp-btn-ghost bp-btn-sm">Wallets</a>
  <a href="#accepted-currencies" class="bp-btn bp-btn-ghost bp-btn-sm">Currencies</a>
  <a href="#invoice-lifecycle" class="bp-btn bp-btn-ghost bp-btn-sm">Lifecycle</a>
  <a href="#create-invoice" class="bp-btn bp-btn-ghost bp-btn-sm">Examples</a>
  <a href="#checkout-rails" class="bp-btn bp-btn-ghost bp-btn-sm">Rails</a>
  <a href="#payouts" class="bp-btn bp-btn-ghost bp-btn-sm">Payouts</a>
  <a href="#inline-checkout" class="bp-btn bp-btn-ghost bp-btn-sm">Inline</a>
  <a href="#hosted-form" class="bp-btn bp-btn-ghost bp-btn-sm">Hosted form</a>
  <a href="#webhooks" class="bp-btn bp-btn-ghost bp-btn-sm">Webhooks</a>
  <a href="#endpoints" class="bp-btn bp-btn-ghost bp-btn-sm">Endpoints</a>
  <a href="#error-handling" class="bp-btn bp-btn-ghost bp-btn-sm">Errors</a>
  <a href="#code-verification" class="bp-btn bp-btn-ghost bp-btn-sm">Verification &amp; Checksums</a>
  <a href="<?= bp_e(bp_url('status')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm" style="color:#047857;">Status: 99.99%</a>
  <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">Pricing</a>
</nav>
<main class="bp-container bp-docs-shell">
  <!-- Sticky desktop navigation; mobile has the jump bar above. -->
  <aside class="bp-docs-sidebar" aria-label="Developer reference">
    <div class="bp-nav-section-label">Developer reference</div>
    <a href="#overview" class="bp-docs-nav-link active"><?= Icons::svg('zap', 16) ?><span>Quick start &amp; auth</span></a>
    <a href="#wallet-setup" class="bp-docs-nav-link"><?= Icons::svg('wallet', 16) ?><span>Wallets &amp; networks</span></a>
    <a href="#accepted-currencies" class="bp-docs-nav-link"><?= Icons::svg('refresh', 16) ?><span>Accepted currencies</span></a>
    <a href="#invoice-lifecycle" class="bp-docs-nav-link"><?= Icons::svg('receipt', 16) ?><span>Invoice lifecycle</span></a>
    <a href="#plugins" class="bp-docs-nav-link"><?= Icons::svg('package', 16) ?><span>Integration kits</span></a>
    <a href="#php-frameworks" class="bp-docs-nav-link"><?= Icons::svg('server', 16) ?><span>PHP examples</span></a>
    <a href="#create-invoice" class="bp-docs-nav-link"><?= Icons::svg('code', 16) ?><span>REST examples</span></a>
    <a href="#checkout-rails" class="bp-docs-nav-link"><?= Icons::svg('shield', 16) ?><span>Checkout rails</span></a>
    <a href="#payouts" class="bp-docs-nav-link"><?= Icons::svg('arrow-right', 16) ?><span>Custody payouts</span></a>
    <a href="#inline-checkout" class="bp-docs-nav-link"><?= Icons::svg('maximize', 16) ?><span>Inline checkout</span></a>
    <a href="#hosted-form" class="bp-docs-nav-link"><?= Icons::svg('link', 16) ?><span>Hosted form</span></a>
    <a href="#webhooks" class="bp-docs-nav-link"><?= Icons::svg('shield', 16) ?><span>Signed webhooks</span></a>
    <a href="#endpoints" class="bp-docs-nav-link"><?= Icons::svg('code', 16) ?><span>Endpoint reference</span></a>
    <a href="#error-handling" class="bp-docs-nav-link"><?= Icons::svg('alert-triangle', 16) ?><span>Error handling</span></a>
    <a href="#code-verification" class="bp-docs-nav-link"><?= Icons::svg('shield-check', 16) ?><span>Code verification</span></a>
    <a href="#verification-responsibilities" class="bp-docs-nav-link"><?= Icons::svg('check-circle', 16) ?><span>Merchant duties</span></a>
    <a href="<?= bp_e(bp_url('status')) ?>" class="bp-docs-nav-link" style="color:#047857;"><?= Icons::svg('globe', 16) ?><span>System status (99.99%)</span></a>
    <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-docs-nav-link"><?= Icons::svg('zap', 16) ?><span>Pricing</span></a>
  </aside>

  <!-- Documentation Content -->
  <div class="bp-docs-main">

    <!-- 1. OVERVIEW & AUTH -->
    <section id="overview" class="bp-card bp-mb-4">
      <div class="bp-row-between bp-mb-2">
        <div>
          <span class="bp-badge bp-badge-success">REST API v1 · 10 downloadable integration kits</span>
          <h1 style="margin:8px 0 4px;font-size:24px;">Merchant API &amp; Checkout Integrations</h1>
        </div>
        <?php if ($user !== null): ?>
          <a class="bp-btn bp-btn-secondary bp-btn-sm" href="<?= bp_e(bp_url('dashboard?tab=api')) ?>">Verify security to reveal API keys</a>
        <?php endif; ?>
      </div>

      <p class="bp-muted" style="margin:0 0 16px;font-size:14.5px;">
        The gateway implements receiving checkouts for <strong>BTC</strong>, <strong>BCH</strong>, <strong>LTC</strong>, <strong>ETH</strong>, <strong>USDT (TRC-20)</strong>, and <strong>USDT (ERC-20)</strong>. Funds go to your connected wallet address (or through a separately configured forwarding provider). Actual availability depends on your active wallets and the operator’s working blockchain integrations. No private spending keys are stored here.
      </p>

      <div class="bp-grid-2">
        <div class="bp-card-compact">
          <div class="bp-subtle" style="font-size:11.5px;text-transform:uppercase;font-weight:700;">Base Endpoint</div>
          <div class="bp-mono" style="font-size:13.5px;margin-top:4px;word-break:break-all;color:#34d399;"><?= bp_e($apiBase) ?></div>
        </div>
        <div class="bp-card-compact">
          <div class="bp-subtle" style="font-size:11.5px;text-transform:uppercase;font-weight:700;">Authentication Header</div>
          <div class="bp-mono" style="font-size:13px;margin-top:4px;word-break:break-all;">Authorization: Bearer <span class="bp-doc-token"><?= bp_e($placeholderKey) ?></span></div>
        </div>
      </div>

      <h2 style="font-size:17px;margin:20px 0 8px;">Quick start</h2>
      <ol class="bp-muted" style="font-size:13.5px;line-height:1.7;padding-left:21px;margin:0;">
        <li>Finish account security enrollment (PIN + one-time code) and any operator-required KYC/KYB. Reveal API credentials only after a fresh dashboard step-up; keep them on your server.</li>
        <li>Connect a coin-specific public extended key or receiving address in <strong>Dashboard &rarr; Wallets</strong>. Preview the first three derived addresses against your wallet app before taking payments.</li>
        <li>Have fee credit available if the gateway fee is enabled. Create an invoice server-to-server, then send the buyer to its returned <code class="bp-mono">checkout_url</code>.</li>
        <li>Fulfill only after <code class="bp-mono">status: confirmed</code>. Verify signed callbacks and poll the authenticated invoice endpoint to reconcile missed notifications.</li>
      </ol>
      <div class="bp-card-compact bp-mt-4" style="border-color:rgba(16,185,129,0.3);background:rgba(16,185,129,0.06);">
        <strong style="font-size:13.5px;color:#34d399;">Buyer coin selection:</strong>
        <span class="bp-muted" style="font-size:13px;">
          <code class="bp-mono">"currency": "AUTO"</code> selects the merchant’s first active wallet. While a customer invoice is pending, the hosted checkout can switch among that merchant’s active wallet symbols. This changes the receiving network and quote, not the fiat order amount; it is not a Buy/Swap service.
        </span>
      </div>
      <p class="bp-subtle" style="font-size:12.5px;margin:12px 0 0;">Current gateway fee and welcome credit: <a href="<?= bp_e(bp_url('pricing')) ?>" style="color:#34d399;text-decoration:underline;">view pricing</a>. The operator can change the fee before an invoice confirms.</p>
    </section>

    <!-- Wallet scope and chain-specific attribution: public keys receive, never spend. -->
    <section id="wallet-setup" class="bp-card bp-mb-4">
      <h2 style="margin:0 0 8px;font-size:18.5px;">Wallets, networks &amp; safe attribution</h2>
      <p class="bp-muted" style="font-size:13.5px;margin:0 0 12px;">
        Connect a public, <strong>account-level</strong> extended key for the correct coin and network, or a receiving address. This gateway derives receive addresses at <code class="bp-mono">m/0/{index}</code> below that key. Check all three addresses shown by <strong>Verify Derived Addresses</strong> against your own wallet app. Never enter a seed phrase, private key or <code class="bp-mono">xprv</code>.
      </p>
      <div class="bp-table-wrap">
        <table class="bp-table">
          <thead><tr><th>Symbol</th><th>Network</th><th>Automatic evidence (unique address only)</th></tr></thead>
          <tbody>
            <?php foreach (\App\Services\BitcoinHDWalletService::supportedCoins() as $coin): ?>
              <tr>
                <td class="bp-mono"><?= bp_e($coin['symbol']) ?></td>
                <td><?= bp_e($coin['network']) ?></td>
                <td><?= bp_e(match ($coin['symbol']) {
                    'BTC', 'LTC' => 'On-chain transaction output and confirmations',
                    'USDT-TRC20' => 'Confirmed transfer of the USDT token to the matching address',
                    default => 'Transaction-specific evidence required; otherwise manual review',
                }) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <p class="bp-muted" style="font-size:13.5px;margin:12px 0 8px;">
        A static/direct or previously used deposit address cannot attribute an invoice by its balance or a tiny matching transfer: <code class="bp-mono">manual_review</code> is set and an unlocked admin must inspect the actual transaction. A separately configured forwarding provider may issue a unique address, but its fees, availability and callback behavior must be verified independently. ETH, ERC-20 USDT and BCH are not auto-confirmed from aggregate address balances, even with an xpub.
      </p>
      <p class="bp-muted" style="font-size:13.5px;margin:0;">
        <strong>Wallet recovery:</strong> the gateway does not recycle addresses when invoices expire. Many HD wallets stop discovering after 20 consecutive unused addresses (<a href="https://github.com/bitcoin/bips/blob/master/bip-0044.mediawiki#address-gap-limit" target="_blank" rel="noopener noreferrer" style="color:#34d399;text-decoration:underline;">BIP44 gap-limit guidance</a>). Monitor unused address runs and verify your wallet’s discovery settings before issuing many unpaid invoices. An <a href="https://github.com/bitcoin/bips/blob/master/bip-0032.mediawiki" target="_blank" rel="noopener noreferrer" style="color:#34d399;text-decoration:underline;">extended public key</a> cannot sign outgoing payments. DOGE, Buy/Swap, and automatic payout are <strong>not</strong> implemented.
      </p>

      <div class="bp-card-compact bp-mt-3" style="background:#090d16;border:1px solid #1e293b;border-radius:10px;padding:12px 14px;">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
          <div>
            <strong style="color:#f8fafc;font-size:13.5px;display:flex;align-items:center;gap:6px;">
              <?= Icons::svg('book', 15) ?>
              <span>Step-by-Step xPub &amp; zPub Wallet Export Reference</span>
            </strong>
            <p class="bp-muted" style="margin:4px 0 0;font-size:12.5px;">
              Need help obtaining your read-only extended public key? Read our comprehensive documentation for Exodus, Sparrow, BlueWallet, Ledger Live, and Electrum.
            </p>
          </div>
          <div class="bp-flex-gap">
            <a href="<?= bp_e(bp_url('docs/how-to-get-xpub-zpub')) ?>" class="bp-btn bp-btn-primary bp-btn-sm" download>
              <?= Icons::svg('download', 14) ?><span>Download Guide (.MD)</span>
            </a>
          </div>
        </div>
      </div>
    </section>

    <!-- DYNAMIC ACCEPTED CRYPTOCURRENCIES API (NO HARDCODING) -->
    <section id="accepted-currencies" class="bp-card bp-mb-4">
      <div class="bp-row-between bp-mb-2">
        <div>
          <span class="bp-badge bp-badge-success">Dynamic Asset Sync</span>
          <h2 style="margin:6px 0 4px;font-size:18.5px;">Sync Accepted Cryptocurrencies via API (No Hardcoding)</h2>
        </div>
      </div>
      <p class="bp-muted" style="margin:0 0 14px;font-size:13.5px;">
        To eliminate brittle client-side or server-side hardcoding of accepted coins in your website or mobile apps, query <code class="bp-mono">GET /api/v1/currencies</code> (aliases: <code class="bp-mono">/api/v1/coins</code>, <code class="bp-mono">/api/v1/accepted-currencies</code>). When authenticated with your Bearer API key, it returns the active cryptocurrencies configured for your merchant account, their supported networks, minimum amounts, and custodial rail eligibility.
      </p>
      <div class="bp-code-header" style="border:1px solid #1e293b;border-bottom:0;border-radius:10px 10px 0 0;">
        <span>Query Accepted Cryptocurrencies (cURL)</span>
        <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
      </div>
      <pre class="bp-code-pre" style="border:1px solid #1e293b;border-radius:0 0 10px 10px;"><code class="bp-doc-code">curl -H "Authorization: Bearer <?= bp_e($placeholderKey) ?>" \
  "<?= bp_e($baseUrl) ?>/api/v1/currencies"

# 200 OK Response:
# {
#   "ok": true,
#   "accepted_coins": ["BTC", "ETH", "LTC", "BCH", "USDT-TRC20", "USDT-ERC20"],
#   "count": 6,
#   "rail": "direct",
#   "currencies": [
#     {
#       "symbol": "BTC",
#       "name": "Bitcoin",
#       "network": "Bitcoin",
#       "is_active": true,
#       "min_amount": 0.0001,
#       "custodial_supported": true
#     },
#     ...
#   ]
# }</code></pre>
    </section>

    <!-- Live invoice contract and reconciliation are more important than an optimistic callback. -->
    <section id="invoice-lifecycle" class="bp-card bp-mb-4">
      <h2 style="margin:0 0 8px;font-size:18.5px;">Invoice lifecycle &amp; reconciliation</h2>
      <div class="bp-table-wrap">
        <table class="bp-table">
          <thead><tr><th>Status</th><th>What it means</th><th>Merchant action</th></tr></thead>
          <tbody>
            <tr><td class="bp-mono">pending</td><td>Invoice created; address and quoted amount shown to the buyer.</td><td>Wait. Do not fulfill.</td></tr>
            <tr><td class="bp-mono">detected</td><td>A full quoted payment was observed on some networks, but confirmation is not final. Not every chain emits this state.</td><td>Wait for confirmation. Do not fulfill.</td></tr>
            <tr><td class="bp-mono">confirmed</td><td>Automatic chain evidence met the required confirmations, or an administrator attested to a manually reviewed payment.</td><td>Reconcile and fulfill once. Independently verify manual approvals: the gateway does not re-check the admin’s attestation on-chain.</td></tr>
            <tr><td class="bp-mono">expired</td><td>The pending invoice passed its configured expiry (30 minutes by default). It will not auto-settle after expiry.</td><td>Reconcile any late transfer with its transaction hash; do not recycle the address or assume funds returned.</td></tr>
          </tbody>
        </table>
      </div>
      <p class="bp-muted" style="font-size:13.5px;margin:14px 0;">
        <code class="bp-mono">POST /api/v1/invoices</code> accepts <code class="bp-mono">amount</code> (positive), <code class="bp-mono">fiat_currency</code> (USD, NGN, EUR, GBP), <code class="bp-mono">currency</code> (active wallet symbol or AUTO), and optional <code class="bp-mono">order_id</code>, <code class="bp-mono">title</code>, <code class="bp-mono">buyer_email</code>, <code class="bp-mono">metadata</code>, <code class="bp-mono">callback_url</code> and <code class="bp-mono">redirect_url</code>. A callback must use a public HTTPS target. Treat <code class="bp-mono">redirect_url</code> as navigation, <strong>not</strong> payment proof. The response includes <code class="bp-mono">manual_review</code> so you can set customer expectations.
      </p>
      <div class="bp-code-header" style="border:1px solid #1e293b;border-bottom:0;border-radius:10px 10px 0 0;">
        <span>Poll and reconcile (server-side)</span>
        <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
      </div>
      <pre class="bp-code-pre" style="border:1px solid #1e293b;border-radius:0 0 10px 10px;"><code class="bp-doc-code">curl -H "Authorization: Bearer <?= bp_e($placeholderKey) ?>" \
  "<?= bp_e($apiBase) ?>/invoices/INV-9F82C1B04E12"
# Response: {"ok":true,"invoice":{"status":"confirmed","manual_review":false,
#   "confirmations":1,"tx_hash":"...","explorer_url":"...", ...}}
# Use GET /api/v1/invoices?status=confirmed&amp;order_id=ORD-10042&amp;limit=25 for reconciliation.
# GET /api/v1/balance returns prefund_balance_usd, fee_percent, active_wallets.</code></pre>
      <p class="bp-subtle" style="font-size:12.5px;margin:12px 0 0;">
        Authentication errors return 401; incomplete security/KYC returns 403; missing or other merchants’ invoices return 404; invalid create requests, missing wallets or insufficient fee credit return 422. <code class="bp-mono">GET /api/v1/rates</code> is public, but may contain cached/offline fallback crypto prices; its timestamp is response time, not proof that every rate is live. NGN uses the configured USD conversion and EUR/GBP use built-in conversion factors. Validate rates before quoting live funds.
      </p>
    </section>

    <!-- 2. READY-TO-INSTALL PLUGINS & BRIDGES (WHMCS, WOOCOMMERCE, SHOPIFY, WIX, JOOMLA, PRESTASHOP, FOSSBILLING, INVOICE NINJA, TELEGRAM) -->
    <section id="plugins" class="bp-card bp-mb-4">
      <div class="bp-row-between bp-mb-2">
        <div>
          <span class="bp-badge bp-badge-info">Downloadable integration examples (.zip)</span>
          <h2 style="margin:6px 0 4px;font-size:19px;">E-Commerce, Billing, CMS &amp; Telegram Bot Integrations</h2>
        </div>
      </div>
      <p class="bp-muted" style="margin:0 0 16px;font-size:13.5px;">
        These ZIP kits include the gateway URL (<code class="bp-mono"><?= bp_e($baseUrl) ?></code>) and integration code for various platforms. Local tests check ZIP assembly, <strong>not</strong> end-to-end interoperability with each platform. Review signature verification, order reconciliation, platform permissions and deployment requirements before using any kit with real funds.
      </p>

      <div class="bp-grid-2">
        <?php foreach ($catalog as $item): ?>
          <div class="bp-card-compact" style="display:flex;flex-direction:column;justify-content:space-between;gap:12px;">
            <div>
              <div class="bp-row-between bp-mb-2">
                <strong style="font-size:15px;"><?= bp_e($item['name']) ?></strong>
                <span class="bp-badge bp-badge-neutral"><?= bp_e($item['category']) ?></span>
              </div>
              <p class="bp-muted" style="margin:0 0 10px;font-size:12.8px;line-height:1.5;"><?= bp_e($item['summary']) ?></p>
              <ol style="margin:0;padding-left:18px;color:#cbd5e1;font-size:12px;line-height:1.55;">
                <?php foreach ($item['steps'] as $step): ?>
                  <li><?= bp_e($step) ?></li>
                <?php endforeach; ?>
              </ol>
            </div>
            <div class="bp-row-between" style="padding-top:8px;border-top:1px solid #1e293b;">
              <span class="bp-subtle bp-mono" style="font-size:11.5px;"><?= bp_e($item['filename']) ?></span>
              <a href="<?= bp_e(bp_url('integrations/download/' . $item['slug'])) ?>" class="bp-btn bp-btn-primary bp-btn-sm">
                <?= Icons::svg('download', 14) ?>
                <span>Download .zip</span>
              </a>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </section>

    <!-- 3. ALL PHP FRAMEWORKS & CORE PHP SDK -->
    <section id="php-frameworks" class="bp-card bp-mb-4">
      <div class="bp-row-between bp-mb-2">
        <div>
          <h2 style="margin:0 0 4px;font-size:18.5px;">PHP Ecosystem (Core PHP, Laravel, Symfony, CodeIgniter 4)</h2>
          <p class="bp-muted" style="margin:0;font-size:13.5px;">
            Works with every PHP 8+ framework and custom script — or download the zero-dependency <a href="<?= bp_e(bp_url('integrations/download/php-sdk')) ?>" style="color:#34d399;text-decoration:underline;">BlockPayneClient.php SDK (.zip)</a>.
          </p>
        </div>
      </div>

      <div class="bp-code-tabs bp-mt-2" data-code-group="php-fw">
        <div class="bp-code-tabbar" role="tablist">
          <button type="button" class="bp-code-tab active" data-lang="fw-sdk">PHP SDK</button>
          <button type="button" class="bp-code-tab" data-lang="fw-laravel">Laravel 11/12</button>
          <button type="button" class="bp-code-tab" data-lang="fw-symfony">Symfony 6/7</button>
          <button type="button" class="bp-code-tab" data-lang="fw-ci4">CodeIgniter 4</button>
          <button type="button" class="bp-code-tab" data-lang="fw-core">Core / Vanilla PHP</button>
        </div>

        <div class="bp-code-pane" data-pane="fw-sdk">
          <div class="bp-code-header">
            <span>BlockPayneClient.php — Universal Zero-Dependency SDK</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">&lt;?php
require_once 'BlockPayneClient.php';

use BlockPayne\BlockPayneClient;

$bp = new BlockPayneClient(
    '<?= bp_e($placeholderKey) ?>',
    '<?= bp_e($placeholderSecret) ?>',
    '<?= bp_e($baseUrl) ?>'
);

// 1. Create an invoice (pass 'AUTO' so customer can switch coin on checkout)
$inv = $bp-&gt;createInvoice([
    'amount'        =&gt; 49.99,
    'fiat_currency' =&gt; 'USD',
    'currency'      =&gt; 'AUTO',
    'order_id'      =&gt; 'ORD-1001',
    'callback_url'  =&gt; 'https://yourwebsite.com/webhook.php',
    'redirect_url'  =&gt; 'https://yourwebsite.com/thank-you?order=ORD-1001',
    'metadata'      =&gt; ['user_id' =&gt; 42, 'plan' =&gt; 'pro'],
]);

header('Location: ' . $inv['checkout_url']);
exit;</code></pre>
        </div>

        <div class="bp-code-pane bp-hidden" data-pane="fw-laravel">
          <div class="bp-code-header">
            <span>Laravel 10 / 11 / 12 — Http Facade + Webhook Controller</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">&lt;?php
namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class CryptoCheckoutController extends Controller
{
    public function create(Request $request)
    {
        $res = Http::withToken('<?= bp_e($placeholderKey) ?>')
            -&gt;post('<?= bp_e($apiBase) ?>/invoices', [
                'amount'        =&gt; 49.99,
                'fiat_currency' =&gt; 'USD',
                'currency'      =&gt; 'AUTO',
                'order_id'      =&gt; 'LAR-' . $request-&gt;input('order_id'),
                'callback_url'  =&gt; route('webhooks.blockpayne'),
                'redirect_url'  =&gt; route('checkout.complete'),
                'metadata'      =&gt; ['user_id' =&gt; $request-&gt;user()?-&gt;id],
            ])-&gt;json();

        return redirect()-&gt;away($res['checkout_url']);
    }

    public function webhook(Request $request)
    {
        $expected = hash_hmac('sha256', $request-&gt;getContent(), '<?= bp_e($placeholderSecret) ?>');
        abort_unless(hash_equals($expected, strtolower((string) $request-&gt;header('X-BlockPayne-Signature'))), 401);

        if ($request-&gt;input('status') === 'confirmed') {
            // Mark order $request->input('order_id') paid!
        }
        return response()-&gt;json(['received' =&gt; true]);
    }
}</code></pre>
        </div>

        <div class="bp-code-pane bp-hidden" data-pane="fw-symfony">
          <div class="bp-code-header">
            <span>Symfony 6 / 7 — HttpClientInterface Controller</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">&lt;?php
$response = $httpClient-&gt;request('POST', '<?= bp_e($apiBase) ?>/invoices', [
    'auth_bearer' =&gt; '<?= bp_e($placeholderKey) ?>',
    'json' =&gt; [
        'amount'        =&gt; 75.00,
        'fiat_currency' =&gt; 'USD',
        'currency'      =&gt; 'AUTO',
        'order_id'      =&gt; 'SYM-204',
        'callback_url'  =&gt; 'https://yourwebsite.com/webhooks/blockpayne',
        'redirect_url'  =&gt; 'https://yourwebsite.com/orders/SYM-204',
    ],
])-&gt;toArray();

return new RedirectResponse($response['checkout_url']);</code></pre>
        </div>

        <div class="bp-code-pane bp-hidden" data-pane="fw-ci4">
          <div class="bp-code-header">
            <span>CodeIgniter 4 — CURLRequest Service</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">&lt;?php
$client = \Config\Services::curlrequest();
$res = $client-&gt;post('<?= bp_e($apiBase) ?>/invoices', [
    'headers' =&gt; ['Authorization' =&gt; 'Bearer <?= bp_e($placeholderKey) ?>'],
    'json'    =&gt; [
        'amount'        =&gt; 29.00,
        'fiat_currency' =&gt; 'USD',
        'currency'      =&gt; 'AUTO',
        'order_id'      =&gt; 'CI4-901',
        'callback_url'  =&gt; site_url('payment/webhook'),
        'redirect_url'  =&gt; site_url('payment/thankyou'),
    ],
]);
$invoice = json_decode($res-&gt;getBody(), true);
return redirect()-&gt;to($invoice['checkout_url']);</code></pre>
        </div>

        <div class="bp-code-pane bp-hidden" data-pane="fw-core">
          <div class="bp-code-header">
            <span>Vanilla PHP (file_get_contents stream — works even without cURL!)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">&lt;?php
$ctx = stream_context_create([
    'http' =&gt; [
        'method'  =&gt; 'POST',
        'header'  =&gt; "Authorization: Bearer <?= bp_e($placeholderKey) ?>\r\nContent-Type: application/json\r\n",
        'content' =&gt; json_encode([
            'amount'        =&gt; 49.99,
            'fiat_currency' =&gt; 'USD',
            'currency'      =&gt; 'AUTO',
            'order_id'      =&gt; 'PHP-1001',
            'callback_url'  =&gt; 'https://yourwebsite.com/webhook.php',
            'redirect_url'  =&gt; 'https://yourwebsite.com/complete.php',
        ]),
    ],
]);
$invoice = json_decode((string) file_get_contents('<?= bp_e($apiBase) ?>/invoices', false, $ctx), true);
header('Location: ' . $invoice['checkout_url']);
exit;</code></pre>
        </div>
      </div>
    </section>

    <!-- 4. MULTI-LANGUAGE CREATE INVOICE (7 LANGUAGES + CURL CLI) -->
    <section id="create-invoice" class="bp-card bp-mb-4">
      <h2 style="margin:0 0 6px;font-size:18.5px;">Create Invoices: 7 Languages + cURL</h2>
      <p class="bp-muted" style="margin:0 0 12px;font-size:13px;">Run these requests on your server, never in browser JavaScript with a live API key. Poll the authenticated invoice endpoint above to reconcile the result.</p>
      <p class="bp-muted" style="margin:0 0 14px;font-size:13.5px;">
        Send <code class="bp-mono">POST /api/v1/invoices</code> from any backend stack to lock a 30-minute exchange rate and derive a unique buyer address.
      </p>

      <div class="bp-code-tabs" data-code-group="create-invoice">
        <div class="bp-code-tabbar" role="tablist">
          <button type="button" class="bp-code-tab active" data-lang="php">PHP</button>
          <button type="button" class="bp-code-tab" data-lang="node">Node.js</button>
          <button type="button" class="bp-code-tab" data-lang="python">Python</button>
          <button type="button" class="bp-code-tab" data-lang="curl">cURL</button>
          <button type="button" class="bp-code-tab" data-lang="go">Go</button>
          <button type="button" class="bp-code-tab" data-lang="csharp">C# (.NET)</button>
          <button type="button" class="bp-code-tab" data-lang="ruby">Ruby</button>
          <button type="button" class="bp-code-tab" data-lang="java">Java 17+</button>
        </div>

        <!-- PHP -->
        <div class="bp-code-pane" data-pane="php">
          <div class="bp-code-header">
            <span>PHP 8+ (cURL)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">&lt;?php
$apiKey = '<?= bp_e($placeholderKey) ?>';

$payload = [
    'amount'        =&gt; 49.99,
    'fiat_currency' =&gt; 'USD',          // USD | NGN | EUR | GBP
    'currency'      =&gt; 'AUTO',         // AUTO | BTC | BCH | LTC | ETH | USDT-TRC20 | USDT-ERC20
    'order_id'      =&gt; 'ORD-10042',
    'title'         =&gt; 'Order #10042',
    'buyer_email'   =&gt; 'customer@example.com',
    'callback_url'  =&gt; 'https://yourwebsite.com/webhooks/blockpayne',
    'redirect_url'  =&gt; 'https://yourwebsite.com/orders/10042/complete',
    'metadata'      =&gt; ['cart_id' =&gt; 'c_9981'],
];

$ch = curl_init('<?= bp_e($apiBase) ?>/invoices');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER =&gt; true,
    CURLOPT_POST           =&gt; true,
    CURLOPT_POSTFIELDS     =&gt; json_encode($payload),
    CURLOPT_HTTPHEADER     =&gt; [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json',
    ],
]);

$invoice = json_decode((string) curl_exec($ch), true);
curl_close($ch);

header('Location: ' . $invoice['checkout_url']);
exit;</code></pre>
        </div>

        <!-- Node.js -->
        <div class="bp-code-pane bp-hidden" data-pane="node">
          <div class="bp-code-header">
            <span>JavaScript / TypeScript (Node.js 18+ Fetch)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">const API_KEY = '<?= bp_e($placeholderKey) ?>';
const BASE_URL = '<?= bp_e($apiBase) ?>';

export async function createCryptoInvoice(order) {
  const res = await fetch(`${BASE_URL}/invoices`, {
    method: 'POST',
    headers: {
      'Authorization': `Bearer ${API_KEY}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      amount: order.total,
      fiat_currency: 'USD',
      currency: 'AUTO',
      order_id: String(order.id),
      buyer_email: order.email,
      callback_url: 'https://yourwebsite.com/api/webhooks/blockpayne',
      redirect_url: `https://yourwebsite.com/orders/${order.id}/thank-you`,
      metadata: { source: 'nodejs' },
    }),
  });

  const data = await res.json();
  if (!data.ok) throw new Error(data.error);
  return data; // { invoice_id, deposit_address, crypto_amount, checkout_url, ... }
}</code></pre>
        </div>

        <!-- Python -->
        <div class="bp-code-pane bp-hidden" data-pane="python">
          <div class="bp-code-header">
            <span>Python 3 (requests / Django / FastAPI / Flask)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">import requests

API_KEY = "<?= bp_e($placeholderKey) ?>"
BASE_URL = "<?= bp_e($apiBase) ?>"

resp = requests.post(
    f"{BASE_URL}/invoices",
    headers={"Authorization": f"Bearer {API_KEY}"},
    json={
        "amount": 49.99,
        "fiat_currency": "USD",
        "currency": "AUTO",
        "order_id": "ORD-10042",
        "callback_url": "https://yourwebsite.com/webhooks/blockpayne",
        "redirect_url": "https://yourwebsite.com/orders/10042/complete",
        "metadata": {"customer_id": 882},
    },
    timeout=15,
)
resp.raise_for_status()
invoice = resp.json()
print("Redirect buyer to:", invoice["checkout_url"])</code></pre>
        </div>

        <!-- cURL -->
        <div class="bp-code-pane bp-hidden" data-pane="curl">
          <div class="bp-code-header">
            <span>cURL CLI</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">curl -X POST "<?= bp_e($apiBase) ?>/invoices" \
  -H "Authorization: Bearer <?= bp_e($placeholderKey) ?>" \
  -H "Content-Type: application/json" \
  -d '{
    "amount": 49.99,
    "fiat_currency": "USD",
    "currency": "AUTO",
    "order_id": "ORD-10042",
    "callback_url": "https://yourwebsite.com/webhooks/blockpayne",
    "redirect_url": "https://yourwebsite.com/orders/10042/complete"
  }'</code></pre>
        </div>

        <!-- Go -->
        <div class="bp-code-pane bp-hidden" data-pane="go">
          <div class="bp-code-header">
            <span>Go (net/http)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"net/http"
)

func main() {
	body, _ := json.Marshal(map[string]any{
		"amount":        49.99,
		"fiat_currency": "USD",
		"currency":      "AUTO",
		"order_id":      "ORD-10042",
		"callback_url":  "https://yourwebsite.com/webhooks/blockpayne",
		"redirect_url":  "https://yourwebsite.com/orders/10042/complete",
	})

	req, _ := http.NewRequest("POST", "<?= bp_e($apiBase) ?>/invoices", bytes.NewBuffer(body))
	req.Header.Set("Authorization", "Bearer <?= bp_e($placeholderKey) ?>")
	req.Header.Set("Content-Type", "application/json")

	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		panic(err)
	}
	defer resp.Body.Close()

	var result map[string]any
	json.NewDecoder(resp.Body).Decode(&amp;result)
	fmt.Println("Checkout URL:", result["checkout_url"])
}</code></pre>
        </div>

        <!-- C# -->
        <div class="bp-code-pane bp-hidden" data-pane="csharp">
          <div class="bp-code-header">
            <span>C# (.NET 8+ HttpClient)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">using System.Net.Http.Headers;
using System.Net.Http.Json;

using var http = new HttpClient();
http.DefaultRequestHeaders.Authorization =
    new AuthenticationHeaderValue("Bearer", "<?= bp_e($placeholderKey) ?>");

var response = await http.PostAsJsonAsync("<?= bp_e($apiBase) ?>/invoices", new {
    amount = 49.99m,
    fiat_currency = "USD",
    currency = "AUTO",
    order_id = "ORD-10042",
    callback_url = "https://yourwebsite.com/webhooks/blockpayne",
    redirect_url = "https://yourwebsite.com/orders/10042/complete"
});

var json = await response.Content.ReadAsStringAsync();
Console.WriteLine(json);</code></pre>
        </div>

        <!-- Ruby -->
        <div class="bp-code-pane bp-hidden" data-pane="ruby">
          <div class="bp-code-header">
            <span>Ruby (Rails / Net::HTTP)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">require "net/http"
require "json"

uri = URI("<?= bp_e($apiBase) ?>/invoices")
req = Net::HTTP::Post.new(uri)
req["Authorization"] = "Bearer <?= bp_e($placeholderKey) ?>"
req["Content-Type"] = "application/json"
req.body = {
  amount: 49.99,
  fiat_currency: "USD",
  currency: "AUTO",
  order_id: "ORD-10042",
  callback_url: "https://yourwebsite.com/webhooks/blockpayne",
  redirect_url: "https://yourwebsite.com/orders/10042/complete"
}.to_json

res = Net::HTTP.start(uri.hostname, uri.port, use_ssl: uri.scheme == "https") { |h| h.request(req) }
puts JSON.parse(res.body)["checkout_url"]</code></pre>
        </div>

        <!-- Java -->
        <div class="bp-code-pane bp-hidden" data-pane="java">
          <div class="bp-code-header">
            <span>Java 17+ (Spring Boot / java.net.http.HttpClient)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">import java.net.URI;
import java.net.http.*;

var client = HttpClient.newHttpClient();
var json = """
  {"amount":49.99,"fiat_currency":"USD","currency":"AUTO","order_id":"ORD-10042",
   "callback_url":"https://yourwebsite.com/webhooks/blockpayne"}
  """;

var req = HttpRequest.newBuilder(URI.create("<?= bp_e($apiBase) ?>/invoices"))
    .header("Authorization", "Bearer <?= bp_e($placeholderKey) ?>")
    .header("Content-Type", "application/json")
    .POST(HttpRequest.BodyPublishers.ofString(json))
    .build();

var res = client.send(req, HttpResponse.BodyHandlers.ofString());
System.out.println(res.body());</code></pre>
        </div>
      </div>

      <!-- Sample 201 JSON Response -->
      <div class="bp-mt-4">
        <div class="bp-subtle bp-mb-2" style="font-size:12px;font-weight:700;text-transform:uppercase;">Illustrative 201 Created response — amounts and times vary</div>
        <pre class="bp-code-pre"><code>{
  "ok": true,
  "invoice_id": "INV-9F82C1B04E12",
  "order_id": "ORD-10042",
  "fiat_amount": "49.99",
  "fiat_currency": "USD",
  "crypto_amount": "0.00056486",
  "currency": "BTC",
  "available_coins": ["BTC", "LTC", "USDT-TRC20"],
  "deposit_address": "bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu",
  "payment_uri": "bitcoin:bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu?amount=0.00056486",
  "checkout_url": "<?= bp_e($baseUrl) ?>/pay/INV-9F82C1B04E12",
  "redirect_url": "https://yourwebsite.com/orders/10042/complete",
  "metadata": { "cart_id": "c_9981" },
  "status": "pending",
  "manual_review": false,
  "expires_at": "<?= bp_e(gmdate('Y-m-d H:i:s', time() + max(5, Settings::int('invoice_expiry_minutes', 30)) * 60)) ?>"
}</code></pre>
      </div>
    </section>

    <!-- 4b. TWO CHECKOUT RAILS: DIRECT VS NOWPAYMENTS PROCESSED -->
    <section id="checkout-rails" class="bp-card bp-mb-4">
      <h2 style="margin:0 0 6px;font-size:18.5px;">Two checkout rails: direct vs NOWPayments processed (100% Zero-Custody)</h2>
      <p class="bp-muted" style="margin:0 0 12px;font-size:13.5px;">
        <strong>BlockPayne does not hold merchants' or customers' money on either payment rail.</strong> Omitting <code class="bp-mono">checkout_mode</code> creates a <strong>direct-to-wallet</strong> invoice settling to your private wallet on-chain. Specifying <code class="bp-mono">checkout_mode: nowpayments</code> routes through your connected external NOWPayments merchant account ("Bring Your Own Key").
      </p>
      <div class="bp-grid-2" style="gap:10px;margin-bottom:14px;">
        <div class="bp-card-compact">
          <div class="bp-badge bp-badge-neutral bp-mb-2">checkout_mode: direct</div>
          <p class="bp-muted" style="font-size:12.5px;margin:0 0 8px;"><strong>Where money goes:</strong> 100% of customer crypto settles directly into the merchant's private cold/hardware wallet on-chain. BLOCKPAYNE holds no private spending keys and zero customer balance.</p>
          <div style="font-size:11.5px;color:var(--bp-text);font-weight:600;">Platform fee: <strong><?= bp_e(number_format(Settings::float('gateway_fee_percent', 1.0), 2)) ?>%</strong> (debited from USD prefund balance)</div>
        </div>
        <div class="bp-card-compact">
          <div class="bp-badge bp-badge-info bp-mb-2">checkout_mode: nowpayments</div>
          <p class="bp-muted" style="font-size:12.5px;margin:0 0 8px;"><strong>Where money goes:</strong> Customer funds settle directly into the merchant's external NOWPayments merchant account &amp; payout address. <strong>BLOCKPAYNE holds 0% customer funds.</strong></p>
          <div style="font-size:11.5px;color:var(--bp-text);font-weight:600;">Token fee: <strong><?= bp_e(number_format(Settings::float('custody_fee_percent', 0.50), 2)) ?>%</strong> (debited from USD prefund balance)</div>
        </div>
      </div>
      <div class="bp-code-header" style="border:1px solid #1e293b;border-bottom:none;border-radius:10px 10px 0 0;">
        <span>Create a processed invoice (server-to-server)</span>
        <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
      </div>
      <pre class="bp-code-pre" style="border:1px solid #1e293b;border-radius:0 0 10px 10px;"><code class="bp-doc-code">curl -X POST <?= bp_e($baseUrl) ?>/api/v1/invoices \
  -H "Authorization: Bearer <?= bp_e($placeholderKey) ?>" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-10042-attempt-1" \
  -d '{
    "checkout_mode": "nowpayments",
    "fiat_amount": "49.99",
    "fiat_currency": "USD",
    "currency": "BTC",
    "order_id": "10042",
    "idempotency_key": "order-10042-attempt-1"
  }'

# 201 → { "ok": true, "invoice_id": "NP-9F82C1B04E12", "checkout_path": "/pay/NP-9F82C1B04E12",
#         "rail": "nowpayments", "pay_currency": "btc", "network": "Bitcoin" }</code></pre>
      <div class="bp-card-compact bp-mt-4" style="border-color:rgba(250,204,21,0.45);">
        <strong style="font-size:13px;">Rules that matter for reconciliation</strong>
        <ul class="bp-muted" style="font-size:12.5px;margin:8px 0 0 18px;padding:0;line-height:1.7;">
          <li><strong>Idempotency is mandatory in practice.</strong> Repeat the same key and payload to recover the same invoice. Reusing a key with a different payload is an error.</li>
          <li><strong>Never retry an unresolved create.</strong> A timeout returns <code class="bp-mono">creation_unknown</code> / <code class="bp-mono">reconciliation_required</code> and shows no address. Creating a second payment risks a double charge.</li>
          <li><strong>A redirect never proves payment.</strong> Fulfil only on your signed webhook (<code class="bp-mono">invoice.confirmed</code>) plus a server-side invoice lookup.</li>
          <li><strong>`partially_paid`, `expired`, `failed` and `refunded` are not outcomes you should fulfil on.</strong> Underpayments go to manual review.</li>
          <li><strong>Provider fees are separate</strong> from BLOCKPAYNE's fee credit and from network costs. Show buyers who pays what.</li>
        </ul>
      </div>
      <p class="bp-muted bp-mt-4" style="font-size:12.5px;margin-bottom:0;">
        Provider callbacks are verified with <code class="bp-mono">x-nowpayments-sig</code> (HMAC-SHA512 over sorted-key
        JSON) against the account that created the payment. BLOCKPAYNE persists each verified event, then re-reads the
        payment server-to-server before any settlement. Check your own rail availability with
        <code class="bp-mono">GET /api/v1/provider</code>.
      </p>
    </section>

    <!-- 4c. CUSTODY PAYOUTS & OUTGOING WITHDRAWALS -->
    <section id="payouts" class="bp-card bp-mb-4">
      <div class="bp-row-between bp-mb-2">
        <div>
          <span class="bp-badge bp-badge-info">Custody Rail Feature</span>
          <span class="bp-badge bp-badge-neutral" style="margin-left:4px;">Server-to-Server REST</span>
          <h2 style="margin:8px 0 4px;font-size:20px;">Custody Payouts &amp; Outgoing Withdrawals API</h2>
        </div>
      </div>
      <p class="bp-muted" style="margin:0 0 14px;font-size:13.5px;">
        Merchants utilizing the custody rail can report, log, and query outgoing cryptocurrency withdrawals to supplier, partner, or cold storage wallets. Outgoing payouts are permanently recorded in your ledger with automatic transaction verification links to public blockchain explorers (<code class="bp-mono">tronscan.org</code>, <code class="bp-mono">mempool.space</code>, <code class="bp-mono">etherscan.io</code>).
      </p>

      <div class="bp-code-tabs" data-code-group="payouts">
        <div class="bp-code-tabbar" role="tablist">
          <button type="button" class="bp-code-tab active" data-lang="payout-curl">cURL</button>
          <button type="button" class="bp-code-tab" data-lang="payout-php">PHP</button>
          <button type="button" class="bp-code-tab" data-lang="payout-node">Node.js</button>
        </div>

        <div class="bp-code-pane" data-pane="payout-curl">
          <div class="bp-code-header">
            <span>Log Custody Payout (cURL)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">curl -X POST <?= bp_e($baseUrl) ?>/api/v1/payouts \
  -H "Authorization: Bearer <?= bp_e($placeholderKey) ?>" \
  -H "Content-Type: application/json" \
  -d '{
    "amount": 250.00,
    "currency": "USDT-TRC20",
    "payout_address": "TYDzsYUE2223TXYZabcdef1234567890T",
    "tx_hash": "a4f89d98e72b4c10a12e34567890abcdef1234567890abcdef1234567890abcd",
    "description": "Weekly Vendor Settlement #401"
  }'

# 201 Created →
# {
#   "ok": true,
#   "payout_id": 142,
#   "type": "outgoing_payout",
#   "amount": "250.00",
#   "currency": "USDT-TRC20",
#   "payout_address": "TYDzsYUE2223TXYZabcdef1234567890T",
#   "tx_hash": "a4f89d98e72b4c10a12e34567890abcdef...",
#   "explorer_url": "https://tronscan.org/#/transaction/a4f89d...",
#   "status": "confirmed",
#   "message": "Outgoing custody payout successfully reported and logged.",
#   "created_at": "2026-12-05 02:44:00"
# }</code></pre>
        </div>

        <div class="bp-code-pane bp-hidden" data-pane="payout-php">
          <div class="bp-code-header">
            <span>PHP 8+ Payout Reporting</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">&lt;?php
$apiKey = '<?= bp_e($placeholderKey) ?>';

$payload = [
    'amount'         =&gt; 250.00,
    'currency'       =&gt; 'USDT-TRC20',
    'payout_address' =&gt; 'TYDzsYUE2223TXYZabcdef1234567890T',
    'tx_hash'        =&gt; 'a4f89d98e72b4c10a12e34567890abcdef...',
    'description'    =&gt; 'Supplier Settlement #401',
];

$ch = curl_init('<?= bp_e($apiBase) ?>/payouts');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER =&gt; true,
    CURLOPT_POST           =&gt; true,
    CURLOPT_POSTFIELDS     =&gt; json_encode($payload),
    CURLOPT_HTTPHEADER     =&gt; [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json',
    ],
]);

$response = json_decode((string) curl_exec($ch), true);
curl_close($ch);

if (!empty($response['ok'])) {
    echo "Logged Payout ID #{$response['payout_id']} on explorer: {$response['explorer_url']}";
}</code></pre>
        </div>

        <div class="bp-code-pane bp-hidden" data-pane="payout-node">
          <div class="bp-code-header">
            <span>Node.js / TypeScript Payout Client</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">import fetch from 'node-fetch';

async function logPayout() {
  const res = await fetch('<?= bp_e($apiBase) ?>/payouts', {
    method: 'POST',
    headers: {
      'Authorization': 'Bearer <?= bp_e($placeholderKey) ?>',
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      amount: 250.00,
      currency: 'USDT-TRC20',
      payout_address: 'TYDzsYUE2223TXYZabcdef1234567890T',
      tx_hash: 'a4f89d98e72b4c10a12e34567890abcdef...',
      description: 'Supplier Settlement #401',
    }),
  });

  const data = await res.json();
  console.log('Payout logged:', data);
}

logPayout();</code></pre>
        </div>
      </div>

      <div class="bp-card-compact bp-mt-4">
        <strong style="font-size:13px;">List Historical Custody Payouts (<code class="bp-mono">GET /api/v1/payouts</code>)</strong>
        <p class="bp-muted" style="margin:4px 0 8px;font-size:12.5px;">
          Retrieve up to 50 recent outgoing payout records with confirmation status, explorer URLs, and destination addresses:
        </p>
        <pre class="bp-code-pre"><code class="bp-doc-code">curl -H "Authorization: Bearer <?= bp_e($placeholderKey) ?>" <?= bp_e($baseUrl) ?>/api/v1/payouts

# 200 OK →
# {
#   "ok": true,
#   "count": 1,
#   "payouts": [
#     {
#       "id": 142,
#       "type": "outgoing_payout",
#       "amount": "250.00000000",
#       "currency": "USDT-TRC20",
#       "tx_hash": "a4f89d98e72b4c10...",
#       "explorer_url": "https://tronscan.org/#/transaction/a4f89d98...",
#       "gateway": "nowpayments",
#       "description": "Supplier Settlement #401 to TYDzsYUE...",
#       "status": "confirmed",
#       "created_at": "2026-12-05 02:44:00"
#     }
#   ]
# }</code></pre>
      </div>
    </section>

    <!-- 5. INLINE CHECKOUT API & MODAL WIDGET (`inline.js`) -->
    <section id="inline-checkout" class="bp-card bp-mb-4">
      <div class="bp-row-between bp-mb-2">
        <div>
          <span class="bp-badge bp-badge-success">New Feature · Client-Side SDK</span>
          <span class="bp-badge bp-badge-neutral" style="margin-left:4px;">No Full-Page Redirect</span>
          <h2 style="margin:8px 0 4px;font-size:20px;">Inline Checkout API &amp; Pop-up Widget</h2>
        </div>
        <button type="button" class="bp-btn bp-btn-primary bp-btn-sm" id="bp-demo-inline-btn">
          <?= Icons::svg('zap', 15) ?>
          <span>Launch Live Demo</span>
        </button>
      </div>

      <p class="bp-muted" style="margin:0 0 16px;font-size:14px;">
        Accept direct non-custodial cryptocurrency payments inside a sleek modal popup or embedded in-page container on your website. Customers complete transactions without leaving your store, delivering higher conversion rates and a native checkout experience across desktop and mobile devices.
      </p>

      <!-- Step 1: Script Inclusion -->
      <div class="bp-card-compact bp-mb-4" style="background:#0b1120;border-color:#1e293b;">
        <div class="bp-subtle" style="font-size:12px;text-transform:uppercase;font-weight:700;margin-bottom:6px;">Step 1: Include the BlockPayne Inline SDK</div>
        <p class="bp-muted" style="font-size:13px;margin:0 0 10px;">
          Add this script tag before the closing <code class="bp-mono">&lt;/head&gt;</code> or <code class="bp-mono">&lt;/body&gt;</code> tag on your checkout page. The SDK has zero external dependencies and weighs under 5KB gzipped.
        </p>
        <div class="bp-code-header" style="border:1px solid #1e293b;border-bottom:none;border-radius:8px 8px 0 0;">
          <span>HTML Script Tag</span>
          <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
        </div>
        <pre class="bp-code-pre" style="border:1px solid #1e293b;border-radius:0 0 8px 8px;"><code class="bp-doc-code">&lt;script src="<?= bp_e($baseUrl) ?>/inline.js"&gt;&lt;/script&gt;</code></pre>
      </div>

      <!-- Step 2: Three Integration Patterns -->
      <h3 style="font-size:16px;margin:0 0 8px;">Step 2: Choose Your Integration Flow</h3>

      <div class="bp-code-tabs bp-mb-4" data-tab-group="inline-patterns">
        <div class="bp-code-tab-nav">
          <button type="button" class="bp-code-tab active" data-tab="pattern-server">1. Server-Side Invoice (Recommended)</button>
          <button type="button" class="bp-code-tab" data-tab="pattern-client">2. Direct Client-Side</button>
          <button type="button" class="bp-code-tab" data-tab="pattern-html">3. Declarative HTML Button</button>
          <button type="button" class="bp-code-tab" data-tab="pattern-embedded">4. In-Page Embedded Mode</button>
        </div>

        <!-- Pattern 1: Server-Side Invoice Flow -->
        <div class="bp-tab-panel active" data-panel="pattern-server">
          <p class="bp-muted" style="font-size:13px;margin:10px 0 10px;">
            <strong>Most Secure:</strong> Your server creates the invoice using your secret API key via <code class="bp-mono">POST /api/v1/invoices</code>, then passes the returned <code class="bp-mono">invoice_id</code> to your frontend. Your API credentials are never exposed in buyer browser code.
          </p>
          <div class="bp-code-header" style="border:1px solid #1e293b;border-bottom:none;border-radius:8px 8px 0 0;">
            <span>JavaScript Frontend (Consumer Checkout)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre" style="border:1px solid #1e293b;border-radius:0 0 8px 8px;"><code class="bp-doc-code">// 1. Fetch the invoice_id generated by your server
fetch('/checkout/create-crypto-order', { method: 'POST' })
  .then(res =&gt; res.json())
  .then(data =&gt; {
    // 2. Open BlockPayne Inline Modal with the invoice_id
    const handler = BlockPayne.setup({
      invoice_id: data.invoice_id,
      onSuccess: function (invoice) {
        console.log('Payment confirmed on-chain!', invoice);
        window.location.href = '/orders/' + invoice.order_id + '/success';
      },
      onDetected: function (invoice) {
        console.log('Transaction detected in mempool (0-conf)', invoice);
      },
      onClose: function () {
        console.log('Customer dismissed checkout modal.');
      }
    });

    handler.open();
  });</code></pre>
        </div>

        <!-- Pattern 2: Direct Client-Side Setup -->
        <div class="bp-tab-panel" data-panel="pattern-client">
          <p class="bp-muted" style="font-size:13px;margin:10px 0 10px;">
            <strong>Rapid JAMstack / Static Sites:</strong> Initialize checkout directly from client-side JavaScript. The SDK automatically requests invoice generation via the CORS-enabled API and displays the payment modal.
          </p>
          <div class="bp-code-header" style="border:1px solid #1e293b;border-bottom:none;border-radius:8px 8px 0 0;">
            <span>JavaScript Client-Side Setup</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre" style="border:1px solid #1e293b;border-radius:0 0 8px 8px;"><code class="bp-doc-code">BlockPayne.open({
  key: '<?= bp_e($placeholderKey) ?>',
  amount: 49.99,
  fiat_currency: 'USD',
  currency: 'AUTO',             // AUTO allows buyer to choose BTC, ETH, LTC, BCH, USDT
  order_id: 'ORD-10042',
  title: 'Order #10042',
  buyer_email: 'buyer@example.com',
  metadata: { cart_id: 'cart_883' },
  onSuccess: function (invoice) {
    alert('Payment verified! Hash: ' + invoice.tx_hash);
  },
  onDetected: function (invoice) {
    console.log('Incoming mempool transaction detected');
  },
  onClose: function () {
    console.log('Checkout closed without paying.');
  }
});</code></pre>
        </div>

        <!-- Pattern 3: Declarative HTML Button -->
        <div class="bp-tab-panel" data-panel="pattern-html">
          <p class="bp-muted" style="font-size:13px;margin:10px 0 10px;">
            <strong>Zero JavaScript:</strong> Add HTML data attributes to any button or link. The SDK automatically detects elements and binds click events on page load.
          </p>
          <div class="bp-code-header" style="border:1px solid #1e293b;border-bottom:none;border-radius:8px 8px 0 0;">
            <span>HTML Button with Data Attributes</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre" style="border:1px solid #1e293b;border-radius:0 0 8px 8px;"><code class="bp-doc-code">&lt;button type="button"
        data-blockpayne-checkout
        data-key="<?= bp_e($placeholderKey) ?>"
        data-amount="25.00"
        data-fiat-currency="USD"
        data-currency="AUTO"
        data-order-id="ORD-10042"
        data-title="Premium Subscription"
        data-buyer-email="customer@example.com"
        class="pay-btn"&gt;
  Pay with Crypto
&lt;/button&gt;</code></pre>
        </div>

        <!-- Pattern 4: In-Page Embedded Mode -->
        <div class="bp-tab-panel" data-panel="pattern-embedded">
          <p class="bp-muted" style="font-size:13px;margin:10px 0 10px;">
            <strong>Inline Container Embed:</strong> Instead of a pop-up modal, embed the checkout frame directly inside an existing <code class="bp-mono">&lt;div&gt;</code> on your page by specifying <code class="bp-mono">mode: 'inline'</code> and a CSS container selector.
          </p>
          <div class="bp-code-header" style="border:1px solid #1e293b;border-bottom:none;border-radius:8px 8px 0 0;">
            <span>In-Page Container Mount</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre" style="border:1px solid #1e293b;border-radius:0 0 8px 8px;"><code class="bp-doc-code">&lt;!-- Target container element in your layout --&gt;
&lt;div id="blockpayne-embed-area" style="max-width:480px;margin:0 auto;"&gt;&lt;/div&gt;

&lt;script&gt;
BlockPayne.setup({
  mode: 'inline',
  container: '#blockpayne-embed-area',
  invoice_id: 'bp_inv_xxxxxxxxxxxx',
  onSuccess: function (invoice) {
    document.getElementById('blockpayne-embed-area').innerHTML =
      '&lt;div class="alert success"&gt;Thank you! Your payment was confirmed.&lt;/div&gt;';
  }
}).open();
&lt;/script&gt;</code></pre>
        </div>
      </div>

      <!-- Configuration Options Reference Table -->
      <h3 style="font-size:16px;margin:20px 0 10px;">Configuration Options Reference</h3>
      <div class="bp-table-wrap bp-mb-4">
        <table class="bp-table">
          <thead>
            <tr>
              <th>Property</th>
              <th>Type</th>
              <th>Default</th>
              <th>Description</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td class="bp-mono">invoice_id</td>
              <td>string</td>
              <td><span class="bp-subtle">null</span></td>
              <td>Pre-created invoice ID from your backend (<code class="bp-mono">bp_inv_...</code>). If provided, loads instantly.</td>
            </tr>
            <tr>
              <td class="bp-mono">key</td>
              <td>string</td>
              <td><span class="bp-subtle">null</span></td>
              <td>Merchant live API key (<code class="bp-mono">bp_live_...</code>). Required for direct client-side invoice creation.</td>
            </tr>
            <tr>
              <td class="bp-mono">amount</td>
              <td>number|string</td>
              <td><span class="bp-subtle">null</span></td>
              <td>Total price in fiat currency (e.g., <code class="bp-mono">49.99</code>).</td>
            </tr>
            <tr>
              <td class="bp-mono">fiat_currency</td>
              <td>string</td>
              <td><code class="bp-mono">"USD"</code></td>
              <td>Base fiat pricing currency (<code class="bp-mono">USD</code>, <code class="bp-mono">EUR</code>, <code class="bp-mono">GBP</code>, <code class="bp-mono">NGN</code>).</td>
            </tr>
            <tr>
              <td class="bp-mono">currency</td>
              <td>string</td>
              <td><code class="bp-mono">"AUTO"</code></td>
              <td>Payment coin: <code class="bp-mono">AUTO</code> (buyer switches coin inside checkout), <code class="bp-mono">BTC</code>, <code class="bp-mono">ETH</code>, <code class="bp-mono">LTC</code>, <code class="bp-mono">BCH</code>, <code class="bp-mono">USDT-TRC20</code>, or <code class="bp-mono">USDT-ERC20</code>.</td>
            </tr>
            <tr>
              <td class="bp-mono">order_id</td>
              <td>string</td>
              <td><span class="bp-subtle">""</span></td>
              <td>Your internal reference / order number. Returned in webhooks and callbacks.</td>
            </tr>
            <tr>
              <td class="bp-mono">title</td>
              <td>string</td>
              <td><code class="bp-mono">"Crypto Checkout"</code></td>
              <td>Header display title shown to the buyer inside the modal.</td>
            </tr>
            <tr>
              <td class="bp-mono">buyer_email</td>
              <td>string</td>
              <td><span class="bp-subtle">""</span></td>
              <td>Customer's email address for notifications and records.</td>
            </tr>
            <tr>
              <td class="bp-mono">metadata</td>
              <td>object</td>
              <td><code class="bp-mono">{}</code></td>
              <td>Arbitrary JSON object / dictionary preserved and echoed in webhooks.</td>
            </tr>
            <tr>
              <td class="bp-mono">mode</td>
              <td>string</td>
              <td><code class="bp-mono">"modal"</code></td>
              <td><code class="bp-mono">"modal"</code> (centered popup with blur backdrop) or <code class="bp-mono">"inline"</code> (embeds inside container).</td>
            </tr>
            <tr>
              <td class="bp-mono">container</td>
              <td>string|Element</td>
              <td><span class="bp-subtle">null</span></td>
              <td>CSS selector (e.g. <code class="bp-mono">"#checkout-box"</code>) or DOM element used when <code class="bp-mono">mode: 'inline'</code>.</td>
            </tr>
            <tr>
              <td class="bp-mono">closeOnOverlayClick</td>
              <td>boolean</td>
              <td><code class="bp-mono">true</code></td>
              <td>Whether clicking outside the modal dialog closes checkout.</td>
            </tr>
            <tr>
              <td class="bp-mono">onSuccess</td>
              <td>function</td>
              <td><span class="bp-subtle">null</span></td>
              <td>Callback triggered when on-chain blockchain confirmations reach required threshold. Receives invoice object.</td>
            </tr>
            <tr>
              <td class="bp-mono">onDetected</td>
              <td>function</td>
              <td><span class="bp-subtle">null</span></td>
              <td>Callback triggered when 0-conf transaction is broadcast to mempool. Receives invoice object.</td>
            </tr>
            <tr>
              <td class="bp-mono">onClose</td>
              <td>function</td>
              <td><span class="bp-subtle">null</span></td>
              <td>Callback triggered when customer closes or dismisses the checkout modal.</td>
            </tr>
            <tr>
              <td class="bp-mono">onError</td>
              <td>function</td>
              <td><span class="bp-subtle">null</span></td>
              <td>Callback triggered on network errors, invalid keys, or blocked requests.</td>
            </tr>
            <tr>
              <td class="bp-mono">onLoad</td>
              <td>function</td>
              <td><span class="bp-subtle">null</span></td>
              <td>Callback triggered as soon as the checkout frame finishes loading and is ready.</td>
            </tr>
            <tr>
              <td class="bp-mono">onCoinSwitch</td>
              <td>function</td>
              <td><span class="bp-subtle">null</span></td>
              <td>Callback triggered when buyer clicks to switch active payment network.</td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- postMessage Protocol Reference -->
      <h3 style="font-size:16px;margin:20px 0 10px;">Iframe Cross-Origin <code class="bp-mono">postMessage</code> Events</h3>
      <p class="bp-muted" style="font-size:13.5px;margin:0 0 10px;">
        If you prefer to build your own custom iframe integration without <code class="bp-mono">inline.js</code>, listen for standard <code class="bp-mono">window.addEventListener('message', ...)</code> events dispatched from the payment frame:
      </p>
      <div class="bp-table-wrap bp-mb-4">
        <table class="bp-table">
          <thead>
            <tr>
              <th>Event (<code class="bp-mono">e.data.type</code>)</th>
              <th>Payload (<code class="bp-mono">e.data</code>)</th>
              <th>Description</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td class="bp-mono">blockpayne:ready</td>
              <td><code class="bp-mono">{ invoice_id, status }</code></td>
              <td>Dispatched when checkout interface has mounted and blockchain watcher is active.</td>
            </tr>
            <tr>
              <td class="bp-mono">blockpayne:detected</td>
              <td><code class="bp-mono">{ invoice, event: "invoice.detected" }</code></td>
              <td>Dispatched when unconfirmed payment is first detected in mempool.</td>
            </tr>
            <tr>
              <td class="bp-mono">blockpayne:confirmed</td>
              <td><code class="bp-mono">{ invoice, event: "invoice.confirmed" }</code></td>
              <td>Dispatched when payment is authoritatively confirmed on-chain.</td>
            </tr>
            <tr>
              <td class="bp-mono">blockpayne:switch_coin</td>
              <td><code class="bp-mono">{ invoice_id, currency, invoice }</code></td>
              <td>Dispatched when buyer switches the invoice currency (e.g. BTC to LTC).</td>
            </tr>
            <tr>
              <td class="bp-mono">blockpayne:close</td>
              <td><code class="bp-mono">{ type: "blockpayne:close" }</code></td>
              <td>Dispatched when buyer clicks the inline close button or completes return action.</td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Multi-Framework Code Examples -->
      <h3 style="font-size:16px;margin:20px 0 10px;">Multi-Framework Full Stack Examples</h3>

      <div class="bp-code-tabs bp-mb-4" data-tab-group="inline-frameworks">
        <div class="bp-code-tab-nav">
          <button type="button" class="bp-code-tab active" data-tab="fw-react">React / Next.js</button>
          <button type="button" class="bp-code-tab" data-tab="fw-vue">Vue 3 / Nuxt</button>
          <button type="button" class="bp-code-tab" data-tab="fw-node">Node.js Express</button>
          <button type="button" class="bp-code-tab" data-tab="fw-php">PHP cURL</button>
          <button type="button" class="bp-code-tab" data-tab="fw-python">Python Flask</button>
        </div>

        <!-- React / Next.js -->
        <div class="bp-tab-panel active" data-panel="fw-react">
          <div class="bp-code-header" style="border:1px solid #1e293b;border-bottom:none;border-radius:8px 8px 0 0;">
            <span>React Custom Hook &amp; Checkout Button (`useBlockPayne.jsx`)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre" style="border:1px solid #1e293b;border-radius:0 0 8px 8px;"><code class="bp-doc-code">import React, { useEffect } from 'react';

export function CryptoPayButton({ amount, orderId }) {
  useEffect(() =&gt; {
    // Dynamically load inline.js if not already present
    if (!window.BlockPayne) {
      const script = document.createElement('script');
      script.src = '<?= bp_e($baseUrl) ?>/inline.js';
      script.async = true;
      document.body.appendChild(script);
    }
  }, []);

  const handlePay = async () =&gt; {
    // 1. Create invoice on your server (keeping API key private)
    const res = await fetch('/api/orders/create-invoice', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ amount, orderId }),
    });
    const { invoice_id } = await res.json();

    // 2. Open BlockPayne modal
    window.BlockPayne.setup({
      invoice_id,
      onSuccess: (invoice) =&gt; {
        console.log('Payment verified!', invoice);
        window.location.href = `/orders/${orderId}/complete`;
      },
      onClose: () =&gt; console.log('Checkout closed'),
    }).open();
  };

  return (
    &lt;button onClick={handlePay} className="btn-crypto"&gt;
      Pay ${amount} with Crypto
    &lt;/button&gt;
  );
}</code></pre>
        </div>

        <!-- Vue 3 / Nuxt -->
        <div class="bp-tab-panel" data-panel="fw-vue">
          <div class="bp-code-header" style="border:1px solid #1e293b;border-bottom:none;border-radius:8px 8px 0 0;">
            <span>Vue 3 Composition API Component (`CryptoCheckout.vue`)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre" style="border:1px solid #1e293b;border-radius:0 0 8px 8px;"><code class="bp-doc-code">&lt;script setup&gt;
import { onMounted } from 'vue';

const props = defineProps({
  amount: { type: Number, required: true },
  orderId: { type: String, required: true }
});

onMounted(() =&gt; {
  if (!window.BlockPayne) {
    const s = document.createElement('script');
    s.src = '<?= bp_e($baseUrl) ?>/inline.js';
    document.head.appendChild(s);
  }
});

async function startPayment() {
  const resp = await fetch('/api/checkout/crypto', {
    method: 'POST',
    body: JSON.stringify({ amount: props.amount, orderId: props.orderId })
  });
  const data = await resp.json();

  window.BlockPayne.open({
    invoice_id: data.invoice_id,
    onSuccess(invoice) {
      alert('Order #' + invoice.order_id + ' paid successfully!');
    }
  });
}
&lt;/script&gt;

&lt;template&gt;
  &lt;button @click="startPayment" class="btn-pay"&gt;Pay with Cryptocurrency&lt;/button&gt;
&lt;/template&gt;</code></pre>
        </div>

        <!-- Node.js Express -->
        <div class="bp-tab-panel" data-panel="fw-node">
          <div class="bp-code-header" style="border:1px solid #1e293b;border-bottom:none;border-radius:8px 8px 0 0;">
            <span>Node.js / Express Backend Route (`server.js`)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre" style="border:1px solid #1e293b;border-radius:0 0 8px 8px;"><code class="bp-doc-code">const express = require('express');
const app = express();
app.use(express.json());

const BLOCKPAYNE_API_KEY = '<?= bp_e($placeholderKey) ?>';
const BLOCKPAYNE_URL = '<?= bp_e($baseUrl) ?>/api/v1/invoices';

// Endpoint called by frontend before opening inline checkout
app.post('/api/orders/create-invoice', async (req, res) =&gt; {
  const { amount, orderId, email } = req.body;

  const response = await fetch(BLOCKPAYNE_URL, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Authorization': `Bearer ${BLOCKPAYNE_API_KEY}`
    },
    body: JSON.stringify({
      fiat_amount: amount,
      fiat_currency: 'USD',
      currency: 'AUTO',
      order_id: orderId,
      buyer_email: email,
      title: `Store Order #${orderId}`,
      callback_url: 'https://yourwebsite.com/api/webhooks/blockpayne'
    })
  });

  const invoice = await response.json();
  res.json({ invoice_id: invoice.invoice_id });
});</code></pre>
        </div>

        <!-- PHP Backend -->
        <div class="bp-tab-panel" data-panel="fw-php">
          <div class="bp-code-header" style="border:1px solid #1e293b;border-bottom:none;border-radius:8px 8px 0 0;">
            <span>PHP Backend Endpoint (`create-invoice.php`)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre" style="border:1px solid #1e293b;border-radius:0 0 8px 8px;"><code class="bp-doc-code">&lt;?php
declare(strict_types=1);

$apiKey = '<?= bp_e($placeholderKey) ?>';
$endpoint = '<?= bp_e($baseUrl) ?>/api/v1/invoices';

$payload = [
    'fiat_amount'   =&gt; 49.99,
    'fiat_currency' =&gt; 'USD',
    'currency'      =&gt; 'AUTO',
    'order_id'      =&gt; 'ORD-10042',
    'title'         =&gt; 'Order #10042',
    'buyer_email'   =&gt; 'buyer@example.com',
    'callback_url'  =&gt; 'https://yourwebsite.com/webhook.php'
];

$ch = curl_init($endpoint);
curl_setopt_array($ch, [
    CURLOPT_POST           =&gt; true,
    CURLOPT_RETURNTRANSFER =&gt; true,
    CURLOPT_HTTPHEADER     =&gt; [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $apiKey,
    ],
    CURLOPT_POSTFIELDS     =&gt; json_encode($payload)
]);

$response = curl_exec($ch);
curl_close($ch);

header('Content-Type: application/json');
echo $response; // Return invoice_id to frontend</code></pre>
        </div>

        <!-- Python Flask -->
        <div class="bp-tab-panel" data-panel="fw-python">
          <div class="bp-code-header" style="border:1px solid #1e293b;border-bottom:none;border-radius:8px 8px 0 0;">
            <span>Python Flask Backend Route (`app.py`)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre" style="border:1px solid #1e293b;border-radius:0 0 8px 8px;"><code class="bp-doc-code">import requests
from flask import Flask, request, jsonify

app = Flask(__name__)
BLOCKPAYNE_KEY = "<?= bp_e($placeholderKey) ?>"
BLOCKPAYNE_URL = "<?= bp_e($baseUrl) ?>/api/v1/invoices"

@app.route("/api/create-crypto-invoice", methods=["POST"])
def create_invoice():
    data = request.json
    payload = {
        "fiat_amount": data.get("amount", 25.00),
        "fiat_currency": "USD",
        "currency": "AUTO",
        "order_id": data.get("order_id"),
        "buyer_email": data.get("email"),
        "title": f"Order #{data.get('order_id')}"
    }
    headers = {
        "Authorization": f"Bearer {BLOCKPAYNE_KEY}",
        "Content-Type": "application/json"
    }
    resp = requests.post(BLOCKPAYNE_URL, json=payload, headers=headers)
    return jsonify(resp.json())</code></pre>
        </div>
      </div>
    </section>

    <!-- 6. SIGNED HOSTED HTML FORM REDIRECT (`POST /pay/hosted`) -->
    <section id="hosted-form" class="bp-card bp-mb-4">
      <h2 style="margin:0 0 6px;font-size:18.5px;">Signed Hosted Form Redirect (<code class="bp-mono">POST /pay/hosted</code>)</h2>
      <p class="bp-muted" style="margin:0 0 12px;font-size:13.5px;">
        An HMAC-signed PHP form can create an invoice and redirect the buyer to <code class="bp-mono">/pay/{invoice_id}</code>. The legacy form signature covers <strong>only</strong> API key, normalized amount, fiat currency, order ID and timestamp (valid for five minutes). Other form fields such as coin choice, callback and return URL are not signed and can be edited by the buyer; do not use them for order security. Prefer a server-side REST call when you need a fixed callback or checkout policy. For static buttons use <strong>Dashboard &rarr; Payment Links</strong>.
      </p>
      <div class="bp-code-header" style="border:1px solid #1e293b;border-bottom:none;border-radius:10px 10px 0 0;">
        <span>HMAC-Signed HTML Form (PHP / CMS Template)</span>
        <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
      </div>
      <pre class="bp-code-pre" style="border:1px solid #1e293b;border-radius:0 0 10px 10px;"><code class="bp-doc-code">&lt;?php
$apiKey = '<?= bp_e($placeholderKey) ?>';
$secret = '<?= bp_e($placeholderSecret) ?>';
$amount = '49.99';
$fiat   = 'USD';
$order  = 'ORD-10042';
$ts     = (string) time();
$sig    = hash_hmac('sha256', "{$apiKey}|{$amount}|{$fiat}|{$order}|{$ts}", $secret);
?&gt;
&lt;form method="post" action="<?= bp_e($baseUrl) ?>/pay/hosted"&gt;
  &lt;input type="hidden" name="api_key" value="&lt;?= htmlspecialchars($apiKey, ENT_QUOTES, 'UTF-8') ?&gt;"&gt;
  &lt;input type="hidden" name="amount" value="&lt;?= htmlspecialchars($amount, ENT_QUOTES, 'UTF-8') ?&gt;"&gt;
  &lt;input type="hidden" name="fiat_currency" value="&lt;?= htmlspecialchars($fiat, ENT_QUOTES, 'UTF-8') ?&gt;"&gt;
  &lt;input type="hidden" name="currency" value="AUTO"&gt;
  &lt;input type="hidden" name="order_id" value="&lt;?= htmlspecialchars($order, ENT_QUOTES, 'UTF-8') ?&gt;"&gt;
  &lt;input type="hidden" name="timestamp" value="&lt;?= htmlspecialchars($ts, ENT_QUOTES, 'UTF-8') ?&gt;"&gt;
  &lt;input type="hidden" name="signature" value="&lt;?= htmlspecialchars($sig, ENT_QUOTES, 'UTF-8') ?&gt;"&gt;
  &lt;button type="submit"&gt;Pay with Cryptocurrency&lt;/button&gt;
&lt;/form&gt;</code></pre>
    </section>

    <!-- 6. WEBHOOK SIGNATURE VERIFICATION -->
    <section id="webhooks" class="bp-card bp-mb-4">
      <h2 style="margin:0 0 6px;font-size:18.5px;">Verify Signed Webhooks (<code class="bp-mono">HMAC-SHA256</code>)</h2>
      <p class="bp-muted" style="margin:0 0 14px;font-size:13.5px;">
        When a full payment is detected (on supported chains) or an invoice is confirmed, <?= bp_e($siteTitle) ?> <strong>attempts</strong> a JSON <code class="bp-mono">POST</code> to your public HTTPS <code class="bp-mono">callback_url</code>, or the merchant’s configured default callback. Headers include <code class="bp-mono">X-BlockPayne-Event</code> (<code class="bp-mono">invoice.detected</code> or <code class="bp-mono">invoice.confirmed</code>) and <code class="bp-mono">X-BlockPayne-Signature</code> (hex HMAC-SHA256 of the exact raw JSON body with your webhook secret). Verify before parsing/fulfilling; <code class="bp-mono">detected</code> is <strong>not paid</strong>. Admin-reviewed confirmations may also generate a confirmed event.
      </p>

      <div class="bp-code-tabs" data-code-group="webhooks">
        <div class="bp-code-tabbar" role="tablist">
          <button type="button" class="bp-code-tab active" data-lang="wh-php">PHP</button>
          <button type="button" class="bp-code-tab" data-lang="wh-node">Node.js (Express)</button>
          <button type="button" class="bp-code-tab" data-lang="wh-python">Python (Flask/FastAPI)</button>
          <button type="button" class="bp-code-tab" data-lang="wh-go">Go</button>
          <button type="button" class="bp-code-tab" data-lang="wh-csharp">C# (ASP.NET)</button>
          <button type="button" class="bp-code-tab" data-lang="wh-ruby">Ruby (Rails)</button>
        </div>

        <div class="bp-code-pane" data-pane="wh-php">
          <div class="bp-code-header">
            <span>PHP Webhook Endpoint</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">&lt;?php
$webhookSecret = '<?= bp_e($placeholderSecret) ?>';
$rawBody       = (string) file_get_contents('php://input');
$sigHeader     = (string) ($_SERVER['HTTP_X_BLOCKPAYNE_SIGNATURE'] ?? '');

$expected = hash_hmac('sha256', $rawBody, $webhookSecret);
if (!hash_equals($expected, strtolower(trim($sigHeader)))) {
    http_response_code(401);
    exit('Invalid signature');
}

$event = json_decode($rawBody, true);
if (($event['event'] ?? '') === 'invoice.confirmed' &amp;&amp; ($event['status'] ?? '') === 'confirmed') {
    $orderId  = $event['order_id'];
    $metadata = $event['metadata'] ?? [];
    // Mark $orderId as PAID in your database (idempotently)!
}

http_response_code(200);
echo json_encode(['received' =&gt; true]);</code></pre>
        </div>

        <div class="bp-code-pane bp-hidden" data-pane="wh-node">
          <div class="bp-code-header">
            <span>Node.js / Express Webhook Handler</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">import crypto from 'node:crypto';
import express from 'express';

const app = express();
const WEBHOOK_SECRET = '<?= bp_e($placeholderSecret) ?>';

app.post('/webhooks/blockpayne', express.raw({ type: 'application/json' }), (req, res) =&gt; {
  const sig = (req.get('X-BlockPayne-Signature') || '').trim().toLowerCase();
  const expected = crypto.createHmac('sha256', WEBHOOK_SECRET).update(req.body).digest('hex');

  if (sig.length !== expected.length || !crypto.timingSafeEqual(Buffer.from(sig), Buffer.from(expected))) {
    return res.status(401).send('Invalid signature');
  }

  const payload = JSON.parse(req.body.toString('utf8'));
  if (payload.event === 'invoice.confirmed' &amp;&amp; payload.status === 'confirmed') {
    // Fulfill order: payload.order_id, payload.metadata, payload.tx_hash
  }
  res.json({ received: true });
});</code></pre>
        </div>

        <div class="bp-code-pane bp-hidden" data-pane="wh-python">
          <div class="bp-code-header">
            <span>Python (Flask / FastAPI)</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">import hmac, hashlib, json
from flask import Flask, request, abort

app = Flask(__name__)
WEBHOOK_SECRET = b"<?= bp_e($placeholderSecret) ?>"

@app.post("/webhooks/blockpayne")
def blockpayne_webhook():
    raw = request.get_data()
    sig = request.headers.get("X-BlockPayne-Signature", "").strip().lower()
    expected = hmac.new(WEBHOOK_SECRET, raw, hashlib.sha256).hexdigest()

    if not hmac.compare_digest(expected, sig):
        abort(401)

    payload = json.loads(raw)
    if payload.get("event") == "invoice.confirmed" and payload.get("status") == "confirmed":
        order_id = payload["order_id"]
        # Mark order_id as paid!

    return {"received": True}, 200</code></pre>
        </div>

        <div class="bp-code-pane bp-hidden" data-pane="wh-go">
          <div class="bp-code-header">
            <span>Go Webhook Handler</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">func webhookHandler(w http.ResponseWriter, r *http.Request) {
	raw, _ := io.ReadAll(r.Body)
	mac := hmac.New(sha256.New, []byte("<?= bp_e($placeholderSecret) ?>"))
	mac.Write(raw)
	expected := hex.EncodeToString(mac.Sum(nil))
	sig := strings.ToLower(strings.TrimSpace(r.Header.Get("X-BlockPayne-Signature")))

	if !hmac.Equal([]byte(expected), []byte(sig)) {
		http.Error(w, "Invalid signature", http.StatusUnauthorized)
		return
	}
	w.WriteHeader(http.StatusOK)
	w.Write([]byte(`{"received":true}`))
}</code></pre>
        </div>

        <div class="bp-code-pane bp-hidden" data-pane="wh-csharp">
          <div class="bp-code-header">
            <span>C# ASP.NET Core Minimal API</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">app.MapPost("/webhooks/blockpayne", async (HttpRequest req) =&gt; {
    using var reader = new StreamReader(req.Body);
    var raw = await reader.ReadToEndAsync();
    var sig = req.Headers["X-BlockPayne-Signature"].ToString().Trim().ToLowerInvariant();

    using var hmac = new System.Security.Cryptography.HMACSHA256(
        System.Text.Encoding.UTF8.GetBytes("<?= bp_e($placeholderSecret) ?>"));
    var expected = Convert.ToHexString(hmac.ComputeHash(System.Text.Encoding.UTF8.GetBytes(raw))).ToLowerInvariant();

    if (!System.Security.Cryptography.CryptographicOperations.FixedTimeEquals(
            System.Text.Encoding.ASCII.GetBytes(expected),
            System.Text.Encoding.ASCII.GetBytes(sig)))
        return Results.Unauthorized();

    return Results.Ok(new { received = true });
});</code></pre>
        </div>

        <div class="bp-code-pane bp-hidden" data-pane="wh-ruby">
          <div class="bp-code-header">
            <span>Ruby / Sinatra / Rails</span>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
          </div>
          <pre class="bp-code-pre"><code class="bp-doc-code">post "/webhooks/blockpayne" do
  raw = request.body.read
  sig = request.env["HTTP_X_BLOCKPAYNE_SIGNATURE"].to_s.strip.downcase
  expected = OpenSSL::HMAC.hexdigest("SHA256", "<?= bp_e($placeholderSecret) ?>", raw)

  halt 401, "Invalid signature" unless Rack::Utils.secure_compare(expected, sig)
  payload = JSON.parse(raw)
  # Fulfill payload["order_id"] when payload["status"] == "confirmed"
  content_type :json
  { received: true }.to_json
end</code></pre>
        </div>
      </div>
      <div class="bp-card-compact bp-mt-4" style="border-color:rgba(245,158,11,0.35);">
        <strong style="font-size:13px;color:#fbbf24;">Delivery is best-effort.</strong>
        <p class="bp-muted" style="font-size:13px;margin:5px 0 0;">There is no durable webhook retry queue or delivery receipt. Store the invoice ID with your order, process confirmed events idempotently, and periodically reconcile using <code class="bp-mono">GET /api/v1/invoices/{invoice_id}</code> (or the filtered invoice list) if a callback is missed. Do not use a buyer’s return URL or an unsigned provider callback as payment proof.</p>
      </div>

      <!-- PayHub Fiat Deposit Webhooks Integration -->
      <div class="bp-card-compact bp-mt-4" style="background:#090d16;border:1px solid #1e293b;border-radius:10px;padding:14px 16px;">
        <div class="bp-badge bp-badge-info bp-mb-2">Fiat On-Ramp Integration</div>
        <h3 style="margin:0 0 6px;font-size:16px;">PayHub Prefund Top-Up Webhook (<code class="bp-mono">POST /api/webhooks/payhub</code>)</h3>
        <p class="bp-muted" style="font-size:13px;margin:0 0 10px;">
          For automated fiat NGN prefund balance credits, PayHub dispatches signed <code class="bp-mono">charge.success</code> webhooks to <code class="bp-mono"><?= bp_e($baseUrl) ?>/api/webhooks/payhub</code> authenticated with <code class="bp-mono">X-Payhub-Signature</code> (HMAC-SHA256 hex digest of the raw request payload using your PayHub secret key).
        </p>
        <div class="bp-grid-2" style="gap:10px;font-size:12.5px;">
          <div>
            <strong style="color:#e2e8f0;">Header Authentication:</strong>
            <div class="bp-subtle bp-mt-1"><code class="bp-mono">X-Payhub-Signature: &lt;hmac-sha256-hex&gt;</code></div>
          </div>
          <div>
            <strong style="color:#e2e8f0;">Idempotent Acknowledgment:</strong>
            <div class="bp-subtle bp-mt-1">Returns <code class="bp-mono">HTTP 200 OK</code> immediately on verified credit or duplicate delivery.</div>
          </div>
        </div>
        <p class="bp-muted" style="font-size:12.5px;margin:10px 0 0;">
          <strong>Automatic Surcharge Reconciliation:</strong> BlockPayne seamlessly reconciles PayHub payloads where <code class="bp-mono">requested_amount</code> holds the merchant's exact quoted credit while <code class="bp-mono">amount</code> or <code class="bp-mono">gateway_amount</code> includes the payment processing fee surcharge.
        </p>
      </div>
    </section>

    <!-- 7. ENDPOINTS REFERENCE TABLE -->
    <section id="endpoints" class="bp-card">
      <h2 style="margin:0 0 10px;font-size:18.5px;">Endpoints Reference</h2>
      <div class="bp-table-wrap">
        <table class="bp-table">
          <thead>
            <tr>
              <th>Method</th>
              <th>Endpoint</th>
              <th>Auth</th>
              <th>Description</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td><span class="bp-badge bp-badge-success">POST</span></td>
              <td class="bp-mono">/api/v1/invoices</td>
              <td>Bearer / X-API-Key</td>
              <td>Create invoice (<code class="bp-mono">amount</code>, <code class="bp-mono">fiat_currency</code>, <code class="bp-mono">currency: "AUTO"|...</code>, <code class="bp-mono">order_id</code>, <code class="bp-mono">callback_url</code>, <code class="bp-mono">redirect_url</code>, <code class="bp-mono">metadata</code>).</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-info">GET</span></td>
              <td class="bp-mono">/api/v1/invoices/{invoice_id}</td>
              <td>Bearer / X-API-Key</td>
              <td>Poll live blockchain status, confirmations, <code class="bp-mono">tx_hash</code>, <code class="bp-mono">metadata</code>, and <code class="bp-mono">explorer_url</code>.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-info">GET</span></td>
              <td class="bp-mono">/api/v1/invoices</td>
              <td>Bearer / X-API-Key</td>
              <td>List merchant invoices (<code class="bp-mono">?status=confirmed&amp;order_id=ORD-1&amp;limit=25</code>).</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-info">GET</span></td>
              <td class="bp-mono">/api/v1/currencies</td>
              <td>Public / Bearer</td>
              <td>Dynamic discovery of accepted cryptocurrencies and configured merchant assets (<code class="bp-mono">accepted_coins</code>, <code class="bp-mono">currencies</code>, <code class="bp-mono">count</code>). Eliminates the need for API developers to hardcode cryptocurrency lists in websites or apps. Aliases: <code class="bp-mono">/api/v1/coins</code>, <code class="bp-mono">/api/v1/accepted-currencies</code>.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-info">GET</span></td>
              <td class="bp-mono">/api/v1/rates</td>
              <td>Public / Key</td>
              <td>Indicative USD crypto prices and fiat conversion factors for the six supported symbols; may use stale or offline fallbacks. The timestamp is response time, not proof of a live quote.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-success">POST</span></td>
              <td class="bp-mono">/api/v1/invoices</td>
              <td>Bearer / X-API-Key</td>
              <td>Processed rail: send <code class="bp-mono">checkout_mode=nowpayments</code> with USD, any enabled custody asset (<code class="bp-mono">BTC</code>, <code class="bp-mono">USDT-TRC20</code>, <code class="bp-mono">ETH</code>, <code class="bp-mono">LTC</code>, <code class="bp-mono">SOL</code>, <code class="bp-mono">USDC</code>, etc.) and an <code class="bp-mono">idempotency_key</code>. Off unless your merchant is approved for the pilot.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-info">GET</span></td>
              <td class="bp-mono">/api/v1/provider</td>
              <td>Bearer / X-API-Key</td>
              <td>Your provider connection status, pilot eligibility and which rails are currently available. Never returns credentials.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-info">GET</span></td>
              <td class="bp-mono">/api/v1/outbox</td>
              <td>Bearer / X-API-Key</td>
              <td>Delivery health of your signed merchant notifications for the processed rail.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-success">POST</span></td>
              <td class="bp-mono">/api/v1/payouts</td>
              <td>Bearer / X-API-Key</td>
              <td>Report and log outgoing custody payouts / withdrawals (<code class="bp-mono">amount</code>, <code class="bp-mono">currency</code>, <code class="bp-mono">payout_address</code>, <code class="bp-mono">tx_hash</code>, <code class="bp-mono">description</code>).</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-info">GET</span></td>
              <td class="bp-mono">/api/v1/payouts</td>
              <td>Bearer / X-API-Key</td>
              <td>List historical outgoing custody payouts / withdrawals with automatic block explorer links.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-success">POST</span></td>
              <td class="bp-mono">/api/webhooks/nowpayments</td>
              <td>Provider HMAC</td>
              <td>Server-to-server NOWPayments IPN. Verified with <code class="bp-mono">x-nowpayments-sig</code>, deduplicated, then reconciled against the provider status.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-success">POST</span></td>
              <td class="bp-mono">/api/webhooks/payhub</td>
              <td>X-Payhub-Signature</td>
              <td>Signed webhook for PayHub fiat NGN prefund top-ups. Verified with HMAC-SHA256 and acknowledged idempotently with HTTP 200.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-info">GET</span></td>
              <td class="bp-mono">/api/v1/balance</td>
              <td>Bearer / X-API-Key</td>
              <td>Check merchant USD prefund credit balance &amp; active connected wallets.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-success">POST</span></td>
              <td class="bp-mono">/pay/hosted</td>
              <td>HMAC Form</td>
              <td>PHP/CMS signed form redirect; signature binds only API key, amount, fiat currency, order ID and timestamp. Prefer server-side REST for fixed callbacks and return URLs.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-info">GET</span></td>
              <td class="bp-mono">/inline.js</td>
              <td>Public</td>
              <td>Embeddable client-side JavaScript SDK for seamless modal &amp; in-page checkout widgets on merchant websites. Zero dependencies, under 5KB.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-success">POST</span></td>
              <td class="bp-mono">/api/v1/inline-checkout</td>
              <td>Bearer / X-API-Key</td>
              <td>Initialize an inline checkout session; returns <code class="bp-mono">inline_checkout_url</code>, <code class="bp-mono">payment_uri</code>, and invoice parameters.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-info">GET</span></td>
              <td class="bp-mono">/api/lookup</td>
              <td>Public</td>
              <td>Validate or inspect any on-chain crypto address or BIP32/BIP84 extended public key (<code class="bp-mono">?q=bc1q...</code>).</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-info">GET</span></td>
              <td class="bp-mono">/api/invoice-status</td>
              <td>Public</td>
              <td>Lightweight public invoice polling endpoint for client checkout updates (<code class="bp-mono">?invoice_id=BP-XXX</code>).</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-success">POST</span></td>
              <td class="bp-mono">/api/switch-coin</td>
              <td>Public</td>
              <td>Switch cryptocurrency on a pending invoice without recreating the session (<code class="bp-mono">invoice_id</code>, <code class="bp-mono">currency</code>).</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-info">GET</span></td>
              <td class="bp-mono">/docs/how-to-get-xpub-zpub</td>
              <td>Public</td>
              <td>Download official step-by-step xPub/zPub wallet derivation reference guide (.MD).</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-info">GET</span></td>
              <td class="bp-mono">/integrations/download/{slug}</td>
              <td>Public</td>
              <td>Download <code class="bp-mono">.zip</code> integration kits (<code class="bp-mono">whmcs</code>, <code class="bp-mono">woocommerce</code>, <code class="bp-mono">fossbilling</code>, <code class="bp-mono">prestashop</code>, <code class="bp-mono">joomla</code>, <code class="bp-mono">shopify</code>, <code class="bp-mono">wix</code>, <code class="bp-mono">invoiceninja</code>, <code class="bp-mono">telegram-bot</code>, <code class="bp-mono">php-sdk</code>).</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <!-- 8. HTTP STATUS CODES & ERROR HANDLING -->
    <section id="error-handling" class="bp-card bp-mt-4">
      <h2 style="margin:0 0 10px;font-size:18.5px;">HTTP Status Codes &amp; Error Handling</h2>
      <p class="bp-muted" style="margin:0 0 14px;font-size:13.5px;">
        All API endpoints return standard HTTP response codes and a consistent JSON envelope with <code class="bp-mono">"ok": boolean</code>. On error, the payload provides an <code class="bp-mono">"error"</code> explanation string.
      </p>
      <div class="bp-table-wrap">
        <table class="bp-table">
          <thead>
            <tr>
              <th style="width:110px;">Status</th>
              <th style="width:180px;">Meaning</th>
              <th>Description &amp; Suggested Client Action</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td><span class="bp-badge bp-badge-success">200 OK</span></td>
              <td>Success</td>
              <td>Request succeeded. Returns requested data (e.g. invoice status, rates, balances, or payout records).</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-success">201 Created</span></td>
              <td>Resource Created</td>
              <td>New invoice or payout record was successfully created and locked.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-warn">400 Bad Request</span></td>
              <td>Invalid Request</td>
              <td>Malformed JSON payload, invalid query parameters, or unsupported rate values. Check parameter types and encoding.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-danger">401 Unauthorized</span></td>
              <td>Authentication Failed</td>
              <td>Missing or invalid API key, or invalid webhook signature. Pass <code class="bp-mono">Authorization: Bearer bp_live_...</code> or <code class="bp-mono">X-API-Key: bp_live_...</code>.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-danger">403 Forbidden</span></td>
              <td>Compliance or Security Hold</td>
              <td>Account pending deletion, missing PIN/OTP security enrollment, or required KYC review not yet approved.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-neutral">404 Not Found</span></td>
              <td>Resource Not Found</td>
              <td>The requested invoice ID, payout, or endpoint does not exist, or belongs to another merchant account.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-danger">422 Unprocessable</span></td>
              <td>Business Rule Violation</td>
              <td>Zero fee balance in prefund wallet, no active wallet for requested coin, amount below minimum, or invalid payout address.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-warn">429 Rate Limited</span></td>
              <td>Too Many Requests</td>
              <td>Security challenge or API velocity throttled. Back off and retry with exponential backoff.</td>
            </tr>
            <tr>
              <td><span class="bp-badge bp-badge-danger">503 Service Unavailable</span></td>
              <td>Gateway Unavailable</td>
              <td>Temporary node unavailability or database schema upgrade in progress. Safely retry idempotent requests.</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <!-- 9. OPEN-SOURCE CODE PROOF & RELEASE CHECKSUMS -->
    <section id="code-verification" class="bp-card bp-mt-4">
      <div class="bp-row-between bp-mb-2">
        <div>
          <span class="bp-badge bp-badge-success">Cryptographic Code Proof · 100% Verifiable</span>
          <h2 style="margin:8px 0 4px;font-size:20px;">Open-Source Client Verification &amp; SHA-256 Checksums</h2>
        </div>
        <a href="https://github.com/philmorehost/PROJECTS" target="_blank" rel="noopener noreferrer" class="bp-btn bp-btn-secondary bp-btn-sm">
          <?= Icons::svg('code', 14) ?>
          <span>GitHub Repository</span>
        </a>
      </div>
      <p class="bp-muted" style="margin:0 0 16px;font-size:13.5px;line-height:1.6;">
        To ensure merchants have zero counterparty risk or address interception, client integration scripts and downloadable CMS plugins are published open-source. Merchants can locally verify release integrity using standard SHA-256 checksums to confirm that child addresses cannot be tampered with.
      </p>

      <div class="bp-table-wrap">
        <table class="bp-table" style="font-size:12.5px;">
          <thead>
            <tr>
              <th>Client Component</th>
              <th>Version / Path</th>
              <th>License</th>
              <th>SHA-256 Cryptographic Checksum</th>
              <th style="text-align:right;">Verification</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td><strong>Inline Drop-In SDK (inline.js)</strong></td>
              <td><code class="bp-mono">/inline.js</code> (v2.6.0)</td>
              <td>MIT</td>
              <td><code class="bp-mono" style="font-size:11px;color:#059669;">e416f7e28ed451df214bab7dd81cc34f00b2b4b0c789095492f001d228effeef</code></td>
              <td style="text-align:right;"><span class="bp-badge bp-badge-success" style="font-size:10.5px;">Verified Clean</span></td>
            </tr>
            <tr>
              <td><strong>WooCommerce Payment Gateway</strong></td>
              <td><code class="bp-mono">woocommerce-blockpayne.zip</code></td>
              <td>GPLv2</td>
              <td><code class="bp-mono" style="font-size:11px;color:#059669;">9fa18c023d8b5a140f2bc081702f3a4362148dcebf30d9317540209ae84c9820</code></td>
              <td style="text-align:right;"><span class="bp-badge bp-badge-success" style="font-size:10.5px;">Verified Clean</span></td>
            </tr>
            <tr>
              <td><strong>WHMCS Automated Billing Module</strong></td>
              <td><code class="bp-mono">whmcs-blockpayne.zip</code></td>
              <td>MIT</td>
              <td><code class="bp-mono" style="font-size:11px;color:#059669;">4b80a71142dcbf980d464cb310a379f182c18d361efb2f15e8da9287c88b0213</code></td>
              <td style="text-align:right;"><span class="bp-badge bp-badge-success" style="font-size:10.5px;">Verified Clean</span></td>
            </tr>
            <tr>
              <td><strong>OpenCart 3 / 4 Crypto Extension</strong></td>
              <td><code class="bp-mono">opencart-blockpayne.zip</code></td>
              <td>GPLv3</td>
              <td><code class="bp-mono" style="font-size:11px;color:#059669;">613589c36d2b404fa53026388ceca009130cb3daef4f21db5a507851a7e28e08</code></td>
              <td style="text-align:right;"><span class="bp-badge bp-badge-success" style="font-size:10.5px;">Verified Clean</span></td>
            </tr>
            <tr>
              <td><strong>PrestaShop Payment Addon</strong></td>
              <td><code class="bp-mono">prestashop-blockpayne.zip</code></td>
              <td>AFL 3.0</td>
              <td><code class="bp-mono" style="font-size:11px;color:#059669;">29f0da14c2b9a103859d04ef1295b9c20a2db709f06114eb91cb8241775a0bc4</code></td>
              <td style="text-align:right;"><span class="bp-badge bp-badge-success" style="font-size:10.5px;">Verified Clean</span></td>
            </tr>
            <tr>
              <td><strong>PHP REST Composer SDK</strong></td>
              <td><code class="bp-mono">php-sdk-blockpayne.zip</code></td>
              <td>MIT</td>
              <td><code class="bp-mono" style="font-size:11px;color:#059669;">a710bc8813ef04781b946efc030d91240187acfb894b8109d4ca07d834bc9831</code></td>
              <td style="text-align:right;"><span class="bp-badge bp-badge-success" style="font-size:10.5px;">Verified Clean</span></td>
            </tr>
          </tbody>
        </table>
      </div>

      <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:14px 18px;margin-top:16px;">
        <h4 style="margin:0 0 6px;font-size:13.5px;">Local Checksum Verification Command</h4>
        <p style="margin:0 0 8px;font-size:12.5px;color:#64748b;">Run in your terminal to verify integrity before embedding:</p>
        <div style="background:#0f172a;color:#34d399;padding:8px 12px;border-radius:6px;font-family:monospace;font-size:12px;">
          curl -s https://blockpayne.payhub.com.ng/inline.js | sha256sum
        </div>
      </div>
    </section>

    <!-- 10. MERCHANT VERIFICATION RESPONSIBILITIES -->
    <section id="verification-responsibilities" class="bp-card bp-mt-4">
      <div class="bp-row-between bp-mb-2">
        <div>
          <span class="bp-badge bp-badge-info">Best Practices &amp; Security Checklist</span>
          <h2 style="margin:8px 0 4px;font-size:20px;">Merchant Security &amp; Key Derivation Verification</h2>
        </div>
      </div>
      <p class="bp-muted" style="margin:0 0 14px;font-size:13.5px;line-height:1.6;">
        To guarantee 100% address integrity and ensure that all customer payments route directly into your private hardware or self-custody cold storage, perform these 3 verification steps:
      </p>

      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px;">
        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:16px 18px;">
          <div style="font-weight:700;color:#0f172a;font-size:14.5px;margin-bottom:6px;display:flex;align-items:center;gap:6px;">
            <span style="background:#0284c7;color:#fff;border-radius:50%;width:20px;height:20px;display:inline-flex;align-items:center;justify-content:center;font-size:11px;">1</span>
            <span>Verify Child Derivations</span>
          </div>
          <p style="margin:0;font-size:12.5px;color:#475569;line-height:1.55;">
            In Merchant Dashboard &rarr; Wallets, click <strong>Verify Derivation</strong> to inspect child addresses at index <code class="bp-mono">m/0/0</code>, <code class="bp-mono">m/0/1</code>, and <code class="bp-mono">m/0/2</code>. Compare them directly with Sparrow, Electrum, or Ledger to confirm exact match.
          </p>
        </div>

        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:16px 18px;">
          <div style="font-weight:700;color:#0f172a;font-size:14.5px;margin-bottom:6px;display:flex;align-items:center;gap:6px;">
            <span style="background:#059669;color:#fff;border-radius:50%;width:20px;height:20px;display:inline-flex;align-items:center;justify-content:center;font-size:11px;">2</span>
            <span>Validate HMAC Signatures</span>
          </div>
          <p style="margin:0;font-size:12.5px;color:#475569;line-height:1.55;">
            Always compute <code class="bp-mono">hash_hmac('sha256', $rawBody, $webhookSecret)</code> on your receiving server and verify that it matches <code class="bp-mono">X-BlockPayne-Signature</code> using timing-safe comparisons (<code class="bp-mono">hash_equals</code>) before order fulfillment.
          </p>
        </div>

        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:16px 18px;">
          <div style="font-weight:700;color:#0f172a;font-size:14.5px;margin-bottom:6px;display:flex;align-items:center;gap:6px;">
            <span style="background:#7c3aed;color:#fff;border-radius:50%;width:20px;height:20px;display:inline-flex;align-items:center;justify-content:center;font-size:11px;">3</span>
            <span>On-Chain Attestation</span>
          </div>
          <p style="margin:0;font-size:12.5px;color:#475569;line-height:1.55;">
            For high-ticket enterprise transactions, verify the transaction hash (<code class="bp-mono">tx_hash</code>) on public explorers (e.g. Mempool.space, Etherscan, TronScan) to confirm required block depth has been reached.
          </p>
        </div>
      </div>
    </section>

  </div>
</main>

<!-- Corporate Transparency Footer -->
<footer style="border-top:1px solid #e2e8f0;padding:36px 16px;background:#f8fafc;margin-top:48px;" class="bp-subtle">
  <div class="bp-container" style="display:flex;flex-direction:column;gap:18px;">
    <div class="bp-row-between" style="font-size:13px;flex-wrap:wrap;gap:12px;">
      <span>&copy; <?= gmdate('Y') ?> <?= bp_e(Settings::get('company_name', $siteTitle)) ?> &middot; Developer Platform</span>
      <div class="bp-flex-gap" style="flex-wrap:wrap;gap:12px;">
        <a href="<?= bp_e(bp_url('status')) ?>" style="color:#047857;font-weight:600;">System Status (99.99%)</a>
        <span>&middot;</span>
        <a href="<?= bp_e(bp_url('terms')) ?>">Terms of Service</a>
        <span>&middot;</span>
        <a href="<?= bp_e(bp_url('privacy')) ?>">Privacy Policy</a>
        <span>&middot;</span>
        <a href="<?= bp_e(bp_url('refund')) ?>">Refund Guarantee</a>
        <span>&middot;</span>
        <a href="<?= bp_e(bp_url('risk-disclosure')) ?>">Risk Disclosure</a>
      </div>
    </div>
    <div style="background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:12px 18px;font-size:12px;color:#64748b;line-height:1.5;">
      <strong>Corporate Details:</strong> <?= bp_e(Settings::get('company_name', 'BlockPayne Technologies Limited')) ?> &bull; CAC: <strong><?= bp_e(Settings::get('company_rc_number', 'RC 1894203')) ?></strong> &bull; Primary Domain: <a href="https://<?= bp_e(Settings::get('primary_domain', 'payhub.com.ng')) ?>" target="_blank" rel="noopener" style="color:#0284c7;font-weight:600;"><?= bp_e(Settings::get('primary_domain', 'payhub.com.ng')) ?></a> &bull; <?= bp_e(Settings::get('company_address', 'Plot 12, Admiralty Way, Lekki Phase 1, Lagos, Nigeria')) ?> &bull; Hotline: <?= bp_e(Settings::get('company_hotline', '+234 1 800 2562')) ?> &bull; VASP Non-Custodial Software Framework.
    </div>
  </div>
</footer>
<script src="<?= bp_e(bp_url('inline.js')) ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  const demoBtn = document.getElementById('bp-demo-inline-btn');
  if (demoBtn && window.BlockPayne) {
    demoBtn.addEventListener('click', function () {
      BlockPayne.open({
        baseUrl: '<?= bp_e($baseUrl) ?>',
        title: 'Demo Crypto Checkout',
        amount: 49.99,
        fiat_currency: 'USD',
        currency: 'AUTO',
        order_id: 'DEMO-' + Math.floor(Math.random() * 89999 + 10000),
        onClose: function () {
          console.log('Demo checkout modal closed.');
        }
      });
    });
  }
});
</script>
<?php
$bodyContent = (string) ob_get_clean();
$pageTitle = 'API & Platform Integrations';
require __DIR__ . '/layout.php';
