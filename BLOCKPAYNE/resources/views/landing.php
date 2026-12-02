<?php
declare(strict_types=1);

use App\Http\Controllers\AuthController;
use App\Services\BlockchainNodeService;
use App\Support\DynamicBrand;
use App\Support\Icons;
use App\Support\Settings;

$user = AuthController::user();
$siteTitle = Settings::get('site_title', 'BlockPayne');
$feePct = number_format(max(0.0, Settings::float('gateway_fee_percent', 1.0)), 2, '.', '');
$welcomeCredit = max(0.0, Settings::float('welcome_credit_usd', 2.0));
$rates = (new BlockchainNodeService())->getUsdRates(true);

ob_start();
?>
<header class="bp-topbar bp-public-topbar">
  <div class="bp-container bp-topbar-inner">
    <a href="<?= bp_e(bp_url('')) ?>" class="bp-brand-row">
      <?= DynamicBrand::renderLogoBadge($siteTitle) ?>
      <span><?= bp_e($siteTitle) ?></span>
    </a>
    <nav class="bp-flex-gap" aria-label="Main Navigation">
      <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">Pricing</a>
      <a href="<?= bp_e(bp_url('api-docs')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm bp-hide-xs">
        <?= Icons::svg('code', 16) ?>
        <span>API Docs</span>
      </a>
      <?php if ($user): ?>
        <a href="<?= bp_e(bp_url('dashboard')) ?>" class="bp-btn bp-btn-primary bp-btn-sm">
          <?= Icons::svg('grid', 16) ?>
          <span>Dashboard</span>
        </a>
      <?php else: ?>
        <a href="<?= bp_e(bp_url('login')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">Sign In</a>
        <a href="<?= bp_e(bp_url('register')) ?>" class="bp-btn bp-btn-primary bp-btn-sm">
          <span>Get Started</span>
          <?= Icons::svg('arrow-right', 15) ?>
        </a>
      <?php endif; ?>
    </nav>
  </div>
</header>

<main class="bp-container" style="padding-top:44px;padding-bottom:64px;">
  <!-- Modern Clean Hero -->
  <section style="max-width:760px;margin:0 auto;text-align:center;">
    <div style="display:inline-flex;gap:8px;flex-wrap:wrap;justify-content:center;margin-bottom:14px;">
      <span class="bp-badge bp-badge-success">
        <?= Icons::svg('shield', 13) ?>
        <span>Direct Watch-Only Wallet</span>
      </span>
      <span class="bp-badge bp-badge-info">
        <?= Icons::svg('zap', 13) ?>
        <span>Opt-in NOWPayments Rail</span>
      </span>
      <span class="bp-badge bp-badge-neutral">
        <?= Icons::svg('maximize', 13) ?>
        <span>Inline Modal Checkout</span>
      </span>
    </div>

    <h1 style="font-size:clamp(30px, 5.2vw, 48px);line-height:1.12;margin:0 0 14px;letter-spacing:-0.03em;">
      Crypto Checkout, Your Way.
    </h1>
    <p class="bp-muted" style="font-size:16.5px;margin:0 auto 24px;max-width:580px;line-height:1.55;">
      Deploy direct non-custodial crypto payments straight to your external wallet, or connect the opt-in NOWPayments processing rail. Embed seamless inline checkout popups with zero buyer redirects. Current gateway fee: <?= bp_e($feePct) ?>% on confirmed invoices.
    </p>

    <div class="bp-flex-gap" style="justify-content:center;margin-bottom:28px;">
      <a href="<?= bp_e($user ? bp_url('dashboard') : bp_url('register')) ?>" class="bp-btn bp-btn-primary">
        <?= Icons::svg('wallet', 17) ?>
        <span><?= $user ? 'Open Merchant Dashboard' : 'Create Merchant Account' ?></span>
      </a>
      <a href="<?= bp_e(bp_url('api-docs#inline-checkout')) ?>" class="bp-btn bp-btn-secondary">
        <?= Icons::svg('maximize', 17) ?>
        <span>Try Inline Checkout</span>
      </a>
      <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-btn bp-btn-ghost">
        <span>View Pricing</span>
      </a>
    </div>

    <!-- Live Blockchain Wallet / xPub / Invoice Watcher Bar -->
    <div class="bp-card" style="text-align:left;padding:14px;">
      <form id="bp-lookup-form" style="display:flex;gap:8px;flex-wrap:wrap;">
        <input
          id="bp-lookup-input"
          type="text"
          class="bp-input bp-mono"
          style="flex:1;min-width:200px;"
          placeholder="Paste BTC/LTC/BCH/ETH/USDT address, xPub/zPub, or Invoice ID…"
          aria-label="Lookup crypto address, xPub, or invoice"
        >
        <button type="submit" class="bp-btn bp-btn-secondary">
          <?= Icons::svg('search', 16) ?>
          <span>Inspect</span>
        </button>
      </form>
      <div id="bp-lookup-result" class="bp-hidden bp-mt-4" style="padding-top:10px;border-top:1px solid #1e293b;"></div>
    </div>
  </section>

  <!-- Supported symbols & live rates -->
  <section style="max-width:880px;margin:32px auto 0;">
    <p class="bp-subtle" style="font-size:12px;text-align:center;margin:0 0 10px;">Indicative USD rates may be cached or offline fallbacks. Verify live quotes before accepting payments.</p>
    <div class="bp-grid-3" style="grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;">
      <?php foreach ([
          ['BTC', '$' . number_format($rates['BTC'] ?? 88500, 0)],
          ['LTC', '$' . number_format($rates['LTC'] ?? 96, 2)],
          ['BCH', '$' . number_format($rates['BCH'] ?? 460, 2)],
          ['ETH', '$' . number_format($rates['ETH'] ?? 3150, 0)],
          ['USDT-TRC20', '$' . number_format($rates['USDT-TRC20'] ?? 1.0, 2)],
          ['USDT-ERC20', '$' . number_format($rates['USDT-ERC20'] ?? 1.0, 2)],
      ] as [$sym, $price]): ?>
        <div class="bp-card-compact" style="text-align:center;">
          <div style="font-weight:700;font-size:14px;"><?= bp_e($sym) ?></div>
          <div class="bp-subtle bp-mono" style="font-size:12px;"><?= bp_e($price) ?></div>
        </div>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- Two Distinct Checkout Rails Section -->
  <section style="margin-top:42px;">
    <div style="text-align:center;margin-bottom:20px;">
      <span class="bp-badge bp-badge-neutral bp-mb-2">Architecture Showcase</span>
      <h2 style="font-size:24px;margin:6px 0 6px;">Two Flexible Checkout Rails</h2>
      <p class="bp-muted" style="font-size:14.5px;max-width:580px;margin:0 auto;">Choose direct-to-wallet custody or processed provider settlement depending on your business model.</p>
    </div>

    <div class="bp-grid-2" style="gap:16px;">
      <!-- Rail 1 -->
      <div class="bp-card" style="border-left:3px solid #10b981;">
        <div class="bp-row-between bp-mb-2">
          <div class="bp-badge bp-badge-success"><?= Icons::svg('shield', 13) ?><span>Direct-to-Wallet Rail</span></div>
          <span class="bp-subtle" style="font-size:12px;">Active by default</span>
        </div>
        <h3 style="margin:4px 0 8px;font-size:18px;">Zero-Custody Wallet Pay</h3>
        <p class="bp-muted" style="font-size:14px;line-height:1.55;margin:0 0 14px;">
          Payments route directly from buyers into your external wallets via deterministic public extended key derivation (<code class="bp-mono">zPub/xPub</code>). BLOCKPAYNE holds no private spending keys and zero customer balances.
        </p>
        <ul class="bp-muted" style="font-size:13px;margin:0 0 16px 18px;padding:0;line-height:1.7;">
          <li>Deterministic child address derivation per invoice</li>
          <li>Direct on-chain confirmation &amp; explorer verification</li>
          <li>BTC, LTC, BCH, ETH, USDT-TRC20, USDT-ERC20</li>
        </ul>
        <a href="<?= bp_e(bp_url('api-docs#wallet-setup')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm" style="color:#34d399;">
          <span>Wallet setup guide</span>
          <?= Icons::svg('arrow-right', 13) ?>
        </a>
      </div>

      <!-- Rail 2 -->
      <div class="bp-card" style="border-left:3px solid #38bdf8;">
        <div class="bp-row-between bp-mb-2">
          <div class="bp-badge bp-badge-info"><?= Icons::svg('zap', 13) ?><span>NOWPayments Processed Rail</span></div>
          <span class="bp-subtle" style="font-size:12px;">Opt-in / Pilot gated</span>
        </div>
        <h3 style="margin:4px 0 8px;font-size:18px;">Processed Provider Rail</h3>
        <p class="bp-muted" style="font-size:14px;line-height:1.55;margin:0 0 14px;">
          Optional managed gateway rail: NOWPayments generates addresses, handles memo/destination tags, and settles funds under provider account terms. Gated by admin approval and pilot allowlists.
        </p>
        <ul class="bp-muted" style="font-size:13px;margin:0 0 16px 18px;padding:0;line-height:1.7;">
          <li>AES-256-GCM sealed credentials bound to account rows</li>
          <li>HMAC-SHA512 canonical IPN signatures &amp; reconciliation</li>
          <li>Dedicated provider dashboard &amp; merchant outbox queue</li>
        </ul>
        <a href="<?= bp_e(bp_url('api-docs#checkout-rails')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm" style="color:#38bdf8;">
          <span>Provider rail docs</span>
          <?= Icons::svg('arrow-right', 13) ?>
        </a>
      </div>
    </div>
  </section>

  <!-- Feature Spotlight: Inline Checkout Widget -->
  <section class="bp-card bp-mt-4" style="background:linear-gradient(135deg, rgba(15,23,42,0.8), rgba(2,6,23,0.9));border-color:#1e293b;padding:24px;">
    <div class="bp-row-between" style="flex-wrap:wrap;gap:16px;">
      <div style="max-width:540px;">
        <span class="bp-badge bp-badge-success bp-mb-2">SDK Feature Spotlight</span>
        <h2 style="font-size:21px;margin:6px 0 8px;">Inline Checkout: Keep Buyers on Your Site</h2>
        <p class="bp-muted" style="font-size:14px;line-height:1.55;margin:0 0 12px;">
          Embed responsive crypto checkout modals or in-page payment frames with one script tag: <code class="bp-mono">&lt;script src="/inline.js"&gt;&lt;/script&gt;</code>. Built-in <code class="bp-mono">postMessage</code> listeners deliver instant detection and confirmation events to your frontend without full-page reloads.
        </p>
        <div class="bp-flex-gap">
          <a href="<?= bp_e(bp_url('api-docs#inline-checkout')) ?>" class="bp-btn bp-btn-primary bp-btn-sm">
            <?= Icons::svg('maximize', 15) ?>
            <span>Inline SDK Guide &amp; Demo</span>
          </a>
          <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">
            <span>Fee details</span>
          </a>
        </div>
      </div>
      <div style="background:#020617;border:1px solid #1e293b;border-radius:12px;padding:12px 16px;font-family:ui-monospace, monospace;font-size:12px;color:#94a3b8;min-width:260px;">
        <div style="color:#34d399;font-weight:700;margin-bottom:6px;">// 1-line modal launch</div>
        <div>BlockPayne.setup({</div>
        <div style="padding-left:14px;">invoice_id: "bp_inv_...",</div>
        <div style="padding-left:14px;">onSuccess: (inv) =&gt; { ... }</div>
        <div>}).open();</div>
      </div>
    </div>
  </section>

  <!-- 4-Step "How It Works" Flow -->
  <section style="margin-top:42px;">
    <div style="text-align:center;margin-bottom:20px;">
      <h2 style="font-size:22px;margin:0 0 6px;">How BLOCKPAYNE Works</h2>
      <p class="bp-muted" style="font-size:14px;margin:0;">From registration to live blockchain settlement in 4 simple steps.</p>
    </div>

    <div class="bp-grid-4" style="grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px;">
      <div class="bp-card">
        <div class="bp-badge bp-badge-info bp-mb-2">1. Secure Account</div>
        <h3 style="margin:4px 0 6px;font-size:16px;">Enroll Factors</h3>
        <p class="bp-muted" style="font-size:13.5px;margin:0;">
          Create your account with a non-trivial PIN plus email OTP or TOTP authenticator. Optional encrypted KYC keeps credentials safe.
        </p>
      </div>

      <div class="bp-card">
        <div class="bp-badge bp-badge-success bp-mb-2">2. Connect Wallet</div>
        <h3 style="margin:4px 0 6px;font-size:16px;">Set Destinations</h3>
        <p class="bp-muted" style="font-size:13.5px;margin:0;">
          Add public <code class="bp-mono">zPub/xPub</code> keys for automatic address derivation, or configure an approved NOWPayments account.
        </p>
      </div>

      <div class="bp-card">
        <div class="bp-badge bp-badge-neutral bp-mb-2">3. Integrate</div>
        <h3 style="margin:4px 0 6px;font-size:16px;">Modal, API or CMS</h3>
        <p class="bp-muted" style="font-size:13.5px;margin:0;">
          Use the Inline Checkout modal, REST API v1, signed hosted forms, or 10 ready-made integration plugins (WooCommerce, WHMCS, etc.).
        </p>
      </div>

      <div class="bp-card">
        <div class="bp-badge bp-badge-warn bp-mb-2">4. Settle &amp; Reconcile</div>
        <h3 style="margin:4px 0 6px;font-size:16px;"><?= bp_e($feePct) ?>% Prefund Fee</h3>
        <p class="bp-muted" style="font-size:13.5px;margin:0;">
          <?php if ($welcomeCredit > 0): ?>New accounts receive $<?= bp_e(number_format($welcomeCredit, 2)) ?> fee credit. <?php endif; ?>
          Signed HMAC webhooks notify your server idempotently upon confirmed receipt.
        </p>
      </div>
    </div>
  </section>
</main>

<footer style="border-top:1px solid #1e293b;padding:24px 16px;text-align:center;" class="bp-subtle">
  <div class="bp-container bp-row-between" style="font-size:13px;flex-wrap:wrap;gap:12px;">
    <span>&copy; <?= gmdate('Y') ?> <?= bp_e($siteTitle) ?> &middot; Non-Custodial &amp; Processed Crypto Gateway</span>
    <div class="bp-flex-gap">
      <a href="<?= bp_e(bp_url('api-docs')) ?>">API Documentation</a>
      <span>&middot;</span>
      <a href="<?= bp_e(bp_url('pricing')) ?>">Pricing</a>
      <span>&middot;</span>
      <a href="<?= bp_e(bp_url('login')) ?>">Merchant Login</a>
      <span>&middot;</span>
      <a href="<?= bp_e(bp_url('register')) ?>">Create Account</a>
    </div>
  </div>
</footer>
<?php
$bodyContent = (string) ob_get_clean();
$pageTitle = 'Direct-to-Wallet & Processed Crypto Payments';
require __DIR__ . '/layout.php';
