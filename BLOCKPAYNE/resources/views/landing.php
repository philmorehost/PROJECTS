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

$primaryDomain = Settings::get('primary_domain', 'payhub.com.ng');
$companyName = Settings::get('company_name', 'BlockPayne Technologies Limited');
$companyRc = Settings::get('company_rc_number', 'RC 1894203');
$companyAddress = Settings::get('company_address', 'Plot 12, Admiralty Way, Lekki Phase 1, Lagos, Nigeria');
$companyHotline = Settings::get('company_hotline', '+234 1 800 2562');
$companySupport = Settings::get('company_support_email', 'support@blockpayne.com');
$companyCompliance = Settings::get('company_compliance_email', 'compliance@blockpayne.com');
$companyVasp = Settings::get('company_vasp_statement', 'BlockPayne operates as a non-custodial decentralized payment software provider under Nigerian SEC and CBN Virtual Asset Service Provider (VASP) guidance. Direct-to-Wallet settlement is peer-to-peer and watch-only.');

ob_start();
?>
<div class="bp-glass-canvas">
  <!-- Glowing Ambient Mesh Orbs -->
  <div class="bp-glass-glow-1" aria-hidden="true"></div>
  <div class="bp-glass-glow-2" aria-hidden="true"></div>
  <div class="bp-glass-glow-3" aria-hidden="true"></div>

  <!-- Glassmorphic Responsive Header -->
  <header class="bp-topbar bp-public-topbar">
    <div class="bp-container bp-topbar-inner">
      <a href="<?= bp_e(bp_url('')) ?>" class="bp-brand-row" aria-label="<?= bp_e($siteTitle) ?>">
        <?= DynamicBrand::renderLogoIcon($siteTitle) ?>
        <span class="bp-nav-brand-title"><?= bp_e($siteTitle) ?></span>
      </a>

      <!-- Desktop Navigation Menu -->
      <nav class="bp-flex-gap bp-nav-desktop" aria-label="Main Navigation">
        <a href="https://<?= bp_e($primaryDomain) ?>" target="_blank" rel="noopener" class="bp-btn bp-glass-btn-secondary bp-btn-sm" style="color:#0284c7;border-color:rgba(2,132,199,0.3);display:inline-flex;align-items:center;gap:5px;" title="Official Product of <?= bp_e($primaryDomain) ?>">
          <?= Icons::svg('external-link', 12) ?>
          <span>Primary: <strong><?= bp_e($primaryDomain) ?></strong></span>
        </a>
        <a href="<?= bp_e(bp_url('status')) ?>" class="bp-btn bp-glass-btn-secondary bp-btn-sm" style="color:#047857;border-color:rgba(16,185,129,0.3);">
          <span class="bp-pulse-dot" style="width:7px;height:7px;background:#10b981;border-radius:50%;display:inline-block;"></span>
          <span>Status: 99.99%</span>
        </a>
        <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-btn bp-glass-btn-secondary bp-btn-sm">Pricing</a>
        <a href="<?= bp_e(bp_url('referral')) ?>" class="bp-btn bp-glass-btn-secondary bp-btn-sm">
          <?= Icons::svg('gift', 14) ?>
          <span>Refer &amp; Earn</span>
        </a>
        <a href="<?= bp_e(bp_url('api-docs')) ?>" class="bp-btn bp-glass-btn-secondary bp-btn-sm">
          <?= Icons::svg('code', 15) ?>
          <span>API Docs</span>
        </a>
        <?php if ($user): ?>
          <a href="<?= bp_e(bp_url('dashboard')) ?>" class="bp-btn bp-glass-btn-primary bp-btn-sm">
            <?= Icons::svg('grid', 15) ?>
            <span>Dashboard</span>
          </a>
        <?php else: ?>
          <a href="<?= bp_e(bp_url('login')) ?>" class="bp-btn bp-glass-btn-secondary bp-btn-sm">Sign In</a>
          <a href="<?= bp_e(bp_url('register')) ?>" class="bp-btn bp-glass-btn-primary bp-btn-sm">
            <span>Get Started</span>
            <?= Icons::svg('arrow-right', 14) ?>
          </a>
        <?php endif; ?>
      </nav>

      <!-- Mobile Navigation Actions & Hamburger Toggle -->
      <div class="bp-nav-mobile-actions">
        <?php if ($user): ?>
          <a href="<?= bp_e(bp_url('dashboard')) ?>" class="bp-btn bp-glass-btn-primary bp-btn-xs">
            <span>Dashboard</span>
          </a>
        <?php else: ?>
          <a href="<?= bp_e(bp_url('register')) ?>" class="bp-btn bp-glass-btn-primary bp-btn-xs">
            <span>Get Started</span>
          </a>
        <?php endif; ?>
        <button type="button" class="bp-mobile-menu-toggle" aria-label="Toggle navigation menu" aria-expanded="false">
          <span class="bp-hamburger-icon"><?= Icons::svg('menu', 22) ?></span>
          <span class="bp-close-icon bp-hidden"><?= Icons::svg('close', 22) ?></span>
        </button>
      </div>
    </div>

    <!-- Mobile Navigation Drawer / Dropdown Panel -->
    <div class="bp-mobile-nav-panel bp-hidden" aria-hidden="true">
      <div class="bp-container" style="padding:16px;">
        <div class="bp-mobile-nav-links">
          <a href="<?= bp_e(bp_url('status')) ?>" class="bp-mobile-nav-link" style="color:#047857;">
            <?= Icons::svg('shield-check', 18) ?>
            <span>System Status &amp; Uptime</span>
            <span class="bp-badge bp-badge-success" style="font-size:11px;margin-left:auto;">99.99%</span>
          </a>
          <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-mobile-nav-link">
            <?= Icons::svg('coins', 18) ?>
            <span>Pricing &amp; Low Fees</span>
          </a>
          <a href="<?= bp_e(bp_url('referral')) ?>" class="bp-mobile-nav-link">
            <?= Icons::svg('gift', 18) ?>
            <span>Refer &amp; Earn Program</span>
            <span class="bp-badge bp-badge-success" style="font-size:11px;margin-left:auto;">Earn $5</span>
          </a>
          <a href="<?= bp_e(bp_url('api-docs')) ?>" class="bp-mobile-nav-link">
            <?= Icons::svg('code', 18) ?>
            <span>API Docs &amp; Integration</span>
          </a>
          <a href="https://<?= bp_e($primaryDomain) ?>" target="_blank" rel="noopener" class="bp-mobile-nav-link" style="color:#0284c7;">
            <?= Icons::svg('external-link', 18) ?>
            <span>Primary Domain (<?= bp_e($primaryDomain) ?>)</span>
          </a>
          <hr style="border:none;border-top:1px solid #e2e8f0;margin:8px 0;">
          <?php if ($user): ?>
            <a href="<?= bp_e(bp_url('dashboard')) ?>" class="bp-btn bp-glass-btn-primary" style="padding:12px 16px;font-size:15px;justify-content:center;width:100%;">
              <?= Icons::svg('grid', 16) ?>
              <span>Open Merchant Dashboard</span>
            </a>
          <?php else: ?>
            <div style="display:flex;flex-direction:column;gap:10px;">
              <a href="<?= bp_e(bp_url('login')) ?>" class="bp-btn bp-glass-btn-secondary" style="padding:12px 16px;font-size:15px;justify-content:center;width:100%;">
                <?= Icons::svg('user', 16) ?>
                <span>Merchant Sign In</span>
              </a>
              <a href="<?= bp_e(bp_url('register')) ?>" class="bp-btn bp-glass-btn-primary" style="padding:12px 16px;font-size:15px;justify-content:center;width:100%;">
                <span>Get Started Now</span>
                <?= Icons::svg('arrow-right', 15) ?>
              </a>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </header>

  <main class="bp-container" style="position:relative;z-index:1;padding-top:56px;padding-bottom:80px;">
    <!-- Hero Section -->
    <section style="max-width:860px;margin:0 auto;text-align:center;">
      <div style="display:flex;justify-content:center;margin-bottom:22px;">
        <picture>
          <source srcset="<?= bp_e(bp_url('assets/logo.webp')) ?>" type="image/webp">
          <img src="<?= bp_e(bp_url('assets/logo.png')) ?>" alt="BlockPayne Crypto Payment Gateway" width="140" height="134" decoding="async" fetchpriority="high" style="max-height:140px;width:auto;filter:drop-shadow(0 14px 28px rgba(194,120,72,0.18)) drop-shadow(0 4px 12px rgba(15,23,42,0.1));">
        </picture>
      </div>

      <div style="display:inline-flex;margin-bottom:20px;">
        <div class="bp-glass-pill">
          <span class="bp-pulse-dot"></span>
          <span style="color:#334155;font-weight:600;">Next-Gen Crypto Checkout Infrastructure</span>
          <span style="opacity:0.4;">&bull;</span>
          <span class="bp-gradient-accent" style="font-weight:700;">Direct &amp; Custody Rails</span>
        </div>
      </div>

      <h1 class="bp-gradient-title" style="font-size:clamp(32px, 5.8vw, 54px);line-height:1.08;margin:0 0 18px;letter-spacing:-0.035em;font-weight:800;">
        Crypto Payments Engineered for Modern Fintech.
      </h1>

      <p style="font-size:clamp(16px, 2.2vw, 18.5px);margin:0 auto 28px;max-width:720px;line-height:1.6;color:#334155;">
        Accept Bitcoin, Ethereum, Tron, and digital assets straight into your watch-only external wallet, or connect your personal external processor account (NOWPayments BYOK). <strong>BlockPayne never holds, pools, or touches customer funds on either rail</strong> &mdash; 100% of customer payments settle directly into your wallet or your external provider account.
      </p>

      <!-- Key Value Metric Pills -->
      <div style="display:flex;justify-content:center;gap:10px;flex-wrap:wrap;margin-bottom:32px;">
        <span class="bp-glass-pill" style="font-size:12.5px;padding:5px 12px;">
          <?= Icons::svg('shield', 14) ?>
          <span>Zero Platform Custody Across All Rails</span>
        </span>
        <span class="bp-glass-pill" style="font-size:12.5px;padding:5px 12px;">
          <?= Icons::svg('zap', 14) ?>
          <span>Deterministic BIP84 / BIP44</span>
        </span>
        <span class="bp-glass-pill" style="font-size:12.5px;padding:5px 12px;">
          <?= Icons::svg('wallet', 14) ?>
          <span>100% Direct Settlement</span>
        </span>
        <span class="bp-glass-pill" style="font-size:12.5px;padding:5px 12px;">
          <?= Icons::svg('check-circle', 14) ?>
          <span><?= bp_e($feePct) ?>% Transparent Prefund Fee (Zero Skimming)</span>
        </span>
        <?php if ($welcomeCredit > 0): ?>
          <span class="bp-glass-pill" style="font-size:12.5px;padding:5px 12px;border-color:rgba(194,120,72,0.3);color:#b45309;background:#fffbeb;">
            <?= Icons::svg('zap', 14) ?>
            <span>$<?= bp_e(number_format($welcomeCredit, 2)) ?> Welcome Credit</span>
          </span>
        <?php endif; ?>
      </div>

      <!-- Action Buttons -->
      <div class="bp-flex-gap" style="justify-content:center;margin-bottom:38px;gap:14px;flex-wrap:wrap;">
        <a href="<?= bp_e($user ? bp_url('dashboard') : bp_url('register')) ?>" class="bp-btn bp-glass-btn-primary" style="padding:0 24px;min-height:48px;font-size:15.5px;">
          <?= Icons::svg('wallet', 18) ?>
          <span><?= $user ? 'Open Merchant Dashboard' : 'Create Merchant Account' ?></span>
          <?= Icons::svg('arrow-right', 16) ?>
        </a>
        <a href="<?= bp_e(bp_url('api-docs#inline-checkout')) ?>" class="bp-btn bp-glass-btn-secondary" style="padding:0 22px;min-height:48px;font-size:15.5px;">
          <?= Icons::svg('maximize', 17) ?>
          <span>Test Inline Checkout</span>
        </a>
        <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-btn bp-glass-btn-secondary" style="padding:0 20px;min-height:48px;font-size:15.5px;">
          <span>View Pricing</span>
        </a>
      </div>

      <!-- Live Blockchain Wallet / xPub / Invoice Watcher Glass Bar -->
      <div class="bp-glass-panel" style="text-align:left;padding:16px 18px;max-width:740px;margin:0 auto;">
        <div style="font-size:12.5px;font-weight:600;color:#475569;margin-bottom:8px;display:flex;align-items:center;gap:6px;">
          <?= Icons::svg('search', 14) ?>
          <span>Live Blockchain Inspector &middot; Paste any address, xPub/zPub, or Invoice ID</span>
        </div>
        <form id="bp-lookup-form" style="display:flex;gap:10px;flex-wrap:wrap;">
          <input
            id="bp-lookup-input"
            type="text"
            class="bp-input bp-glass-input bp-mono"
            style="flex:1;min-width:220px;"
            placeholder="e.g. bc1q..., zpub..., 0x..., or INV-..."
            aria-label="Lookup crypto address, xPub, or invoice"
          >
          <button type="submit" class="bp-btn bp-glass-btn-secondary" style="padding:0 18px;">
            <?= Icons::svg('search', 16) ?>
            <span>Inspect</span>
          </button>
        </form>
        <div id="bp-lookup-result" class="bp-hidden bp-mt-4" style="padding-top:12px;border-top:1px solid #e2e8f0;"></div>
      </div>
    </section>

    <!-- Supported Symbols & Live Rates (Glass Grid) -->
    <section style="max-width:960px;margin:42px auto 0;">
      <div style="display:flex;align-items:center;justify-content:center;gap:8px;margin-bottom:8px;">
        <span class="bp-pulse-dot"></span>
        <span style="font-size:12px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;color:#047857;">Live Market Tickers</span>
        <?php $markupActive = (new BlockchainNodeService())->getMarkupPercent(); if ($markupActive > 0): ?>
          <span class="bp-badge bp-badge-info" style="font-size:11px;padding:2px 8px;">+<?= bp_e(number_format($markupActive, 1)) ?>% markup applied</span>
        <?php endif; ?>
      </div>
      <div style="background:rgba(16,185,129,0.06);border:1px solid rgba(16,185,129,0.25);border-radius:10px;padding:10px 18px;margin:0 0 10px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;font-size:12.5px;">
        <div style="display:flex;align-items:center;gap:8px;">
          <span class="bp-pulse-dot" style="width:8px;height:8px;background:#10b981;border-radius:50%;display:inline-block;"></span>
          <strong style="color:#047857;">Live Multi-Oracle Price Feeds</strong>
          <span class="bp-badge bp-badge-success" style="font-size:10.5px;padding:1px 6px;">Active &amp; Protected</span>
        </div>
        <div style="color:#475569;">
          Coinbase, Binance &amp; CoinGecko aggregated &bull; 15-Minute Locked Checkout Window &bull; 0.0% Slippage Protected
        </div>
      </div>
      <p id="bp-rates-disclaimer" style="font-size:11.5px;text-align:center;margin:0 0 12px;color:#64748b;display:flex;align-items:center;justify-content:center;gap:6px;flex-wrap:wrap;">
        <span id="bp-rates-live-badge" class="bp-badge bp-badge-success bp-hidden" style="font-size:10px;padding:1px 6px;">
          <span class="bp-pulse-dot" style="width:5px;height:5px;background:#10b981;border-radius:50%;display:inline-block;margin-right:3px;"></span>LIVE FEED ACTIVE
        </span>
        <span id="bp-rates-disclaimer-text">Indicative USD rates may be cached or offline fallbacks. Live checkout locks real-time multi-oracle rates for 15 minutes.</span>
      </p>
      <div id="bp-rates-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px;">
        <?php foreach ([
            ['BTC', '$' . number_format($rates['BTC'] ?? 88500, 2), 'Bitcoin · SegWit', '#f59e0b'],
            ['LTC', '$' . number_format($rates['LTC'] ?? 96, 2), 'Litecoin · Bech32', '#94a3b8'],
            ['BCH', '$' . number_format($rates['BCH'] ?? 460, 2), 'Bitcoin Cash', '#10b981'],
            ['ETH', '$' . number_format($rates['ETH'] ?? 3150, 2), 'Ethereum · EIP-55', '#6366f1'],
            ['USDT-TRC20', '$' . number_format($rates['USDT-TRC20'] ?? 1.0, 2), 'Tether · Tron TRC20', '#10b981'],
            ['USDT-ERC20', '$' . number_format($rates['USDT-ERC20'] ?? 1.0, 2), 'Tether · Ethereum', '#38bdf8'],
        ] as [$sym, $price, $network, $color]): ?>
          <div class="bp-glass-panel bp-rate-card" data-rate-coin="<?= bp_e($sym) ?>" style="padding:14px 16px;text-align:center;">
            <div style="font-weight:800;font-size:15px;color:#0f172a;margin-bottom:6px;display:flex;align-items:center;justify-content:center;gap:7px;">
              <?= Icons::cryptoLogo($sym, 20) ?>
              <span><?= bp_e($sym) ?></span>
            </div>
            <div class="bp-mono bp-rate-val" style="font-size:13px;font-weight:700;color:#047857;margin-bottom:3px;"><?= bp_e($price) ?></div>
            <div style="font-size:11px;color:#64748b;"><?= bp_e($network) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    </section>

    <!-- Two Flexible Checkout Rails Section (Glassmorphism Cards) -->
    <section style="margin-top:56px;">
      <div style="text-align:center;margin-bottom:28px;">
        <div class="bp-glass-pill bp-mb-2">
          <span>Architecture Showcase</span>
        </div>
        <h2 style="font-size:28px;margin:8px 0 8px;letter-spacing:-0.025em;color:#0f172a;font-weight:800;">
          Two Complementary Checkout Rails
        </h2>
        <p style="font-size:15px;max-width:620px;margin:0 auto;color:#334155;line-height:1.55;">
          Select direct-to-wallet non-custodial settlement or opt into Custody managed conversion according to your treasury requirements.
        </p>
      </div>

      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:20px;">
        <!-- Rail 1: Non-Custodial Direct -->
        <div class="bp-glass-panel" style="padding:28px;border-top:3.5px solid var(--bp-accent, #c27848);">
          <div class="bp-row-between bp-mb-3">
            <span class="bp-glass-pill" style="border-color:rgba(194,120,72,0.3);color:#b45309;font-size:12px;">
              <?= Icons::svg('shield', 14) ?>
              <span>Direct Non-Custodial Rail</span>
            </span>
            <span style="font-size:12px;color:#b45309;font-weight:600;background:rgba(194,120,72,0.12);padding:2px 8px;border-radius:6px;">Default &middot; Zero-Custody</span>
          </div>
          <h3 style="margin:0 0 10px;font-size:20px;color:#0f172a;font-weight:700;">Direct-to-Wallet Pay</h3>
          <p style="font-size:14.5px;line-height:1.6;margin:0 0 18px;color:#334155;">
            Payments route directly from buyers into your private external cold/hot wallets via deterministic public extended key derivation (<code class="bp-mono" style="background:#f1f5f9;color:#0f172a;padding:2px 6px;border-radius:4px;">zPub/xPub</code>). BLOCKPAYNE holds no private spending keys and zero customer balances.
          </p>
          <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px;margin-bottom:20px;">
            <ul style="font-size:13.5px;margin:0;padding-left:18px;color:#334155;line-height:1.75;">
              <li>Fresh deterministic child address per checkout invoice</li>
              <li>Direct on-chain confirmation &amp; blockchain explorer proof</li>
              <li>Supports BTC SegWit, LTC, BCH, ETH, USDT (TRC20 &amp; ERC20)</li>
              <li>Zero payout delays &mdash; funds settle straight into your wallet</li>
              <li><?= bp_e($feePct) ?>% transparent platform fee (debited from USD prefund balance)</li>
            </ul>
          </div>
          <a href="<?= bp_e(bp_url('api-docs#wallet-setup')) ?>" class="bp-btn bp-glass-btn-secondary bp-btn-sm" style="color:#b45309;border-color:rgba(194,120,72,0.3);">
            <span>Wallet setup guide</span>
            <?= Icons::svg('arrow-right', 13) ?>
          </a>
        </div>

        <!-- Rail 2: Processed Custody -->
        <div class="bp-glass-panel" style="padding:28px;border-top:3.5px solid #0284c7;">
          <div class="bp-row-between bp-mb-3">
            <span class="bp-glass-pill" style="border-color:rgba(2,132,199,0.3);color:#0284c7;font-size:12px;">
              <?= Icons::svg('zap', 14) ?>
              <span>Custody Processed Rail &middot; BYOK</span>
            </span>
            <span style="font-size:12px;color:#0284c7;font-weight:600;background:rgba(2,132,199,0.1);padding:2px 8px;border-radius:6px;">Opt-In &middot; Zero Platform Custody</span>
          </div>
          <h3 style="margin:0 0 10px;font-size:20px;color:#0f172a;font-weight:700;">Custody Provider Rail (NOWPayments BYOK)</h3>
          <p style="font-size:14.5px;line-height:1.6;margin:0 0 18px;color:#334155;">
            Connect your own external payment processor account (such as <strong>NOWPayments</strong>) using your personal API credentials. Funds settle directly into your own external processor account &mdash; <strong>BlockPayne never holds, touches, or pools customer funds on any rail</strong>, charging only a <?= bp_e(number_format(Settings::float('custody_fee_percent', 0.50), 2)) ?>% routing token fee debited from your prefund balance. Gated by admin pilot allowlist.
          </p>
          <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px;margin-bottom:20px;">
            <ul style="font-size:13.5px;margin:0;padding-left:18px;color:#334155;line-height:1.75;">
              <li><strong>Zero Platform Custody:</strong> BlockPayne never touches, holds, or pools customer funds</li>
              <li>Funds settle directly into your merchant NOWPayments account and payout wallet</li>
              <li>Merchant Bring-Your-Own-Key (BYOK) architecture with AES-256-GCM sealed credentials</li>
              <li>Canonical sorted-JSON HMAC-SHA512 IPN webhook verification</li>
              <li><?= bp_e(number_format(Settings::float('custody_fee_percent', 0.50), 2)) ?>% custody rate (debited from USD prefund balance)</li>
            </ul>
          </div>
          <a href="<?= bp_e(bp_url('api-docs#checkout-rails')) ?>" class="bp-btn bp-glass-btn-secondary bp-btn-sm" style="color:#0284c7;border-color:rgba(2,132,199,0.3);">
            <span>Custody rail docs</span>
            <?= Icons::svg('arrow-right', 13) ?>
          </a>
        </div>
      </div>
    </section>

    <!-- Comprehensive Payment Flow & Profit Model Showcase -->
    <section style="margin-top:56px;">
      <div style="text-align:center;margin-bottom:28px;">
        <div class="bp-glass-pill bp-mb-2" style="border-color:rgba(16,185,129,0.3);color:#047857;background:rgba(16,185,129,0.06);">
          <?= Icons::svg('shield-check', 14) ?>
          <span>100% Zero-Custody Architecture &amp; Financial Transparency</span>
        </div>
        <h2 style="font-size:28px;margin:8px 0 8px;letter-spacing:-0.025em;color:#0f172a;font-weight:800;">
          Where Does the Money Go? How Does BlockPayne Make a Profit?
        </h2>
        <p style="font-size:15px;max-width:680px;margin:0 auto;color:#334155;line-height:1.55;">
          BlockPayne is pure software infrastructure. We never hold, pool, or intercept merchant or customer funds on either payment rail. Here is exactly how payments flow and how our business model works.
        </p>
      </div>

      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:20px;">
        <!-- Card 1: Direct Non-Custodial Flow -->
        <div class="bp-glass-panel" style="padding:26px;display:flex;flex-direction:column;justify-content:space-between;">
          <div>
            <div class="bp-row-between bp-mb-3">
              <span class="bp-badge bp-badge-neutral" style="color:#c27848;background:rgba(194,120,72,0.12);font-weight:700;font-size:11.5px;">Rail 1: Direct-to-Wallet</span>
              <span class="bp-badge bp-badge-success" style="font-size:11px;">100% Self-Custody</span>
            </div>
            <h3 style="margin:0 0 10px;font-size:18px;color:#0f172a;font-weight:700;">Direct On-Chain Settlement</h3>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px;margin-bottom:14px;font-size:13px;line-height:1.6;">
              <div style="font-weight:700;color:#0f172a;margin-bottom:4px;">Where does the money go?</div>
              <div style="color:#334155;">
                <strong>100% of the customer's crypto</strong> moves peer-to-peer across the public blockchain directly into the merchant's private hardware or cold wallet (e.g. Ledger, Trezor, Sparrow, Electrum).
              </div>
            </div>
            <ul style="font-size:13px;color:#475569;margin:0;padding-left:18px;line-height:1.65;">
              <li>Address derived via watch-only BIP84/BIP44 <code class="bp-mono">zPub/xPub</code>.</li>
              <li><strong>BlockPayne holds 0 private keys and 0 customer funds.</strong></li>
              <li>No intermediary payout delays, reserves, or freeze risk.</li>
            </ul>
          </div>
          <div style="margin-top:16px;padding-top:12px;border-top:1px solid #e2e8f0;font-size:12.5px;color:#047857;font-weight:600;">
            <?= Icons::svg('check-circle', 14) ?> Customer &rarr; Blockchain &rarr; Merchant Wallet
          </div>
        </div>

        <!-- Card 2: External Processor BYOK Flow -->
        <div class="bp-glass-panel" style="padding:26px;display:flex;flex-direction:column;justify-content:space-between;">
          <div>
            <div class="bp-row-between bp-mb-3">
              <span class="bp-badge bp-badge-neutral" style="color:#0284c7;background:rgba(2,132,199,0.12);font-weight:700;font-size:11.5px;">Rail 2: Third-Party BYOK</span>
              <span class="bp-badge bp-badge-info" style="font-size:11px;">Merchant Provider Account</span>
            </div>
            <h3 style="margin:0 0 10px;font-size:18px;color:#0f172a;font-weight:700;">NOWPayments Merchant Rail</h3>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px;margin-bottom:14px;font-size:13px;line-height:1.6;">
              <div style="font-weight:700;color:#0f172a;margin-bottom:4px;">Where does the money go?</div>
              <div style="color:#334155;">
                Customer payments settle directly into the <strong>merchant's own external NOWPayments account</strong> and are paid out to the merchant's external payout wallet.
              </div>
            </div>
            <ul style="font-size:13px;color:#475569;margin:0;padding-left:18px;line-height:1.65;">
              <li>Merchant connects their personal NOWPayments API credentials.</li>
              <li><strong>BlockPayne NEVER receives or holds the funds.</strong></li>
              <li>NOWPayments manages the conversion &amp; provider custody on behalf of the merchant.</li>
            </ul>
          </div>
          <div style="margin-top:16px;padding-top:12px;border-top:1px solid #e2e8f0;font-size:12.5px;color:#0284c7;font-weight:600;">
            <?= Icons::svg('check-circle', 14) ?> Customer &rarr; NOWPayments &rarr; Merchant Payout
          </div>
        </div>

        <!-- Card 3: Transparent Revenue & Profit Model -->
        <div class="bp-glass-panel" style="padding:26px;display:flex;flex-direction:column;justify-content:space-between;border-top:3.5px solid #10b981;">
          <div>
            <div class="bp-row-between bp-mb-3">
              <span class="bp-badge bp-badge-success" style="font-size:11.5px;font-weight:700;">Revenue Model</span>
              <span class="bp-badge bp-badge-neutral" style="font-size:11px;">Zero Fund Skimming</span>
            </div>
            <h3 style="margin:0 0 10px;font-size:18px;color:#0f172a;font-weight:700;">How BlockPayne Makes Profit</h3>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px;margin-bottom:14px;font-size:13px;line-height:1.6;">
              <div style="font-weight:700;color:#0f172a;margin-bottom:4px;">Software Fee Debited from Prefund</div>
              <div style="color:#334155;">
                BlockPayne <strong>never clips or intercepts customer crypto</strong>. Our profit comes strictly from a tiny software routing fee debited from your separate <strong>USD Prefund Balance</strong>.
              </div>
            </div>
            <ul style="font-size:13px;color:#475569;margin:0;padding-left:18px;line-height:1.65;">
              <li>Direct Rail: <strong><?= bp_e($feePct) ?>%</strong> software fee per confirmed invoice.</li>
              <li>NOWPayments Rail: <strong><?= bp_e(number_format(Settings::float('custody_fee_percent', 0.50), 2)) ?>%</strong> API connector token fee.</li>
              <li><strong>100% Refund Guarantee:</strong> Unused prefund balance is refundable on demand with $0 penalty.</li>
            </ul>
          </div>
          <div style="margin-top:16px;padding-top:12px;border-top:1px solid #e2e8f0;font-size:12.5px;color:#047857;font-weight:600;">
            <?= Icons::svg('shield', 14) ?> 100% Transparent SaaS Billing &bull; Zero Custody
          </div>
        </div>
      </div>
    </section>

    <!-- Feature Spotlight: Universal Inline Checkout SDK -->
    <section class="bp-glass-panel" style="margin-top:48px;padding:32px;">
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:28px;align-items:center;">
        <div>
          <div class="bp-glass-pill bp-mb-2" style="border-color:rgba(194,120,72,0.3);color:#b45309;">
            <?= Icons::svg('maximize', 13) ?>
            <span>Universal Inline Checkout SDK</span>
          </div>
          <h2 style="font-size:24px;margin:10px 0 12px;color:#0f172a;font-weight:800;letter-spacing:-0.02em;">
            Keep Buyers on Your Website. Zero Redirects.
          </h2>
          <p style="font-size:15px;line-height:1.65;margin:0 0 20px;color:#334155;">
            Embed a high-converting pop-up crypto payment modal or in-page payment frame on any website with a single JavaScript drop-in tag: <code class="bp-mono" style="color:#b45309;background:#fff7ed;border:1px solid #ffedd5;padding:3px 8px;border-radius:6px;">&lt;script src="/inline.js"&gt;&lt;/script&gt;</code>. Secure <code class="bp-mono" style="background:#f1f5f9;color:#0f172a;padding:2px 6px;border-radius:4px;">postMessage</code> events emit real-time detection and confirmation callbacks to your frontend.
          </p>
          <div class="bp-flex-gap" style="gap:12px;flex-wrap:wrap;">
            <a href="<?= bp_e(bp_url('api-docs#inline-checkout')) ?>" class="bp-btn bp-glass-btn-primary bp-btn-sm">
              <?= Icons::svg('book', 15) ?>
              <span>Inline SDK Docs &amp; Demo</span>
            </a>
            <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-btn bp-glass-btn-secondary bp-btn-sm">
              <span>Fee Details</span>
            </a>
          </div>
        </div>

        <!-- Glass Code Sandbox Showcase (IDE Dark Box for Maximum Contrast) -->
        <div style="background:#0f172a;border:1px solid #334155;border-radius:14px;padding:18px 20px;font-family:ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;font-size:12.5px;color:#cbd5e1;box-shadow:0 12px 30px -5px rgba(15,23,42,0.18);">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;padding-bottom:10px;border-bottom:1px solid #1e293b;">
            <div style="display:flex;gap:6px;">
              <span style="width:10px;height:10px;border-radius:50%;background:#ef4444;display:inline-block;"></span>
              <span style="width:10px;height:10px;border-radius:50%;background:#f59e0b;display:inline-block;"></span>
              <span style="width:10px;height:10px;border-radius:50%;background:#10b981;display:inline-block;"></span>
            </div>
            <span style="font-size:11px;color:#94a3b8;">merchant-checkout.js</span>
          </div>
          <div style="color:#34d399;font-weight:700;margin-bottom:8px;">// Initialize inline modal checkout</div>
          <div><span style="color:#38bdf8;">const</span> checkout = <span style="color:#f59e0b;">BlockPayne</span>.<span style="color:#a78bfa;">setup</span>({</div>
          <div style="padding-left:16px;"><span style="color:#94a3b8;">invoice_id:</span> <span style="color:#34d399;">"INV-9418..."</span>,</div>
          <div style="padding-left:16px;"><span style="color:#94a3b8;">theme:</span> <span style="color:#34d399;">"light"</span>,</div>
          <div style="padding-left:16px;"><span style="color:#94a3b8;">onSuccess:</span> (<span style="color:#f59e0b;">inv</span>) =&gt; {</div>
          <div style="padding-left:32px;"><span style="color:#38bdf8;">console</span>.<span style="color:#a78bfa;">log</span>(<span style="color:#34d399;">"Paid!"</span>, inv.<span style="color:#cbd5e1;">tx_hash</span>);</div>
          <div style="padding-left:32px;">window.location.<span style="color:#cbd5e1;">href</span> = <span style="color:#34d399;">"/order/success"</span>;</div>
          <div style="padding-left:16px;">},</div>
          <div style="padding-left:16px;"><span style="color:#94a3b8;">onClose:</span> () =&gt; { ... }</div>
          <div>});</div>
          <div style="margin-top:8px;"><span style="color:#f59e0b;">checkout</span>.<span style="color:#a78bfa;">open</span>();</div>
        </div>
      </div>
    </section>

    <!-- 4-Step Interactive Fintech Workflow (Glass Step Cards) -->
    <section style="margin-top:56px;">
      <div style="text-align:center;margin-bottom:28px;">
        <h2 style="font-size:26px;margin:0 0 8px;color:#0f172a;font-weight:800;letter-spacing:-0.02em;">
          How <?= bp_e($siteTitle) ?> Works
        </h2>
        <p style="font-size:15px;margin:0;color:#334155;">
          From registration to live blockchain settlement in 4 transparent steps.
        </p>
      </div>

      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;">
        <div class="bp-glass-panel" style="padding:22px;">
          <div class="bp-glass-pill bp-mb-2" style="font-size:11.5px;color:#0284c7;border-color:rgba(2,132,199,0.25);">1. Secure Account</div>
          <h3 style="margin:6px 0 8px;font-size:17px;color:#0f172a;font-weight:700;">Enroll Factors</h3>
          <p style="font-size:13.5px;margin:0;color:#334155;line-height:1.55;">
            Register with a non-trivial security PIN plus email OTP or TOTP authenticator. Optional client-encrypted KYC keeps account privileges safe.
          </p>
        </div>

        <div class="bp-glass-panel" style="padding:22px;">
          <div class="bp-glass-pill bp-mb-2" style="font-size:11.5px;color:#047857;border-color:rgba(4,120,87,0.25);">2. Connect Wallet</div>
          <h3 style="margin:6px 0 8px;font-size:17px;color:#0f172a;font-weight:700;">Set Destinations</h3>
          <p style="font-size:13.5px;margin:0;color:#334155;line-height:1.55;">
            Add public <code class="bp-mono" style="background:#f1f5f9;color:#0f172a;padding:2px 6px;border-radius:4px;">zPub/xPub</code> extended keys for automatic watch-only derivation, or connect an approved Custody provider account.
          </p>
        </div>

        <div class="bp-glass-panel" style="padding:22px;">
          <div class="bp-glass-pill bp-mb-2" style="font-size:11.5px;color:#7c3aed;border-color:rgba(124,58,237,0.25);">3. Integrate</div>
          <h3 style="margin:6px 0 8px;font-size:17px;color:#0f172a;font-weight:700;">Modal, API or CMS</h3>
          <p style="font-size:13.5px;margin:0;color:#334155;line-height:1.55;">
            Use the Inline Checkout modal, REST API v1, hosted payment links, or 10 downloadable ready-made integration plugins (WooCommerce, WHMCS, OpenCart, etc.).
          </p>
        </div>

        <div class="bp-glass-panel" style="padding:22px;">
          <div class="bp-glass-pill bp-mb-2" style="font-size:11.5px;color:#b45309;border-color:rgba(194,120,72,0.25);">4. Settle &amp; Reconcile</div>
          <h3 style="margin:6px 0 8px;font-size:17px;color:#0f172a;font-weight:700;"><?= bp_e($feePct) ?>% Prefund Fee</h3>
          <p style="font-size:13.5px;margin:0;color:#334155;line-height:1.55;">
            <?php if ($welcomeCredit > 0): ?>New accounts receive $<?= bp_e(number_format($welcomeCredit, 2)) ?> fee credit. <?php endif; ?>
            Signed HMAC-SHA256 webhooks notify your server idempotently upon confirmed transaction receipt.
          </p>
        </div>
      </div>
    </section>

    <!-- Enterprise Trust & Security Highlights (Glass Panels) -->
    <section style="margin-top:56px;">
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;">
        <div class="bp-glass-panel" style="padding:20px;">
          <div style="color:var(--bp-accent, #c27848);margin-bottom:8px;"><?= Icons::svg('shield', 22) ?></div>
          <h4 style="margin:0 0 6px;font-size:16px;color:#0f172a;font-weight:700;">King's Crown IP Firewall</h4>
          <p style="font-size:13px;margin:0;color:#334155;line-height:1.5;">Automated brute-force shielding with clean-session recognition and smart privilege exception.</p>
        </div>

        <div class="bp-glass-panel" style="padding:20px;">
          <div style="color:#0284c7;margin-bottom:8px;"><?= Icons::svg('globe', 22) ?></div>
          <h4 style="margin:0 0 6px;font-size:16px;color:#0f172a;font-weight:700;">250+ ISO Country Geo-Rules</h4>
          <p style="font-size:13px;margin:0;color:#334155;line-height:1.5;">Configurable country-level whitelisting and blacklisting enforced before payment link access.</p>
        </div>

        <div class="bp-glass-panel" style="padding:20px;">
          <div style="color:#7c3aed;margin-bottom:8px;"><?= Icons::svg('lock', 22) ?></div>
          <h4 style="margin:0 0 6px;font-size:16px;color:#0f172a;font-weight:700;">Sealed AES-256-GCM Vault</h4>
          <p style="font-size:13px;margin:0;color:#334155;line-height:1.5;">API secrets, TOTP seeds, provider credentials, and KYC files encrypted at rest with per-record bindings.</p>
        </div>
      </div>
    </section>

    <!-- 100% Prefund Refund Guarantee & Open-Source Cryptographic Verification -->
    <section style="margin-top:48px;">
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:20px;">
        <!-- Card 1: 100% Refundable Prefund Balance Guarantee -->
        <div class="bp-glass-panel" style="padding:26px;border-left:4px solid #10b981;">
          <div style="display:flex;align-items:center;gap:10px;margin-bottom:12px;">
            <div style="color:#059669;"><?= Icons::svg('shield-check', 24) ?></div>
            <div>
              <h3 style="margin:0;font-size:17.5px;color:#0f172a;font-weight:700;">100% Prefund Balance Refund Guarantee</h3>
              <div class="bp-subtle" style="font-size:12px;color:#059669;font-weight:600;">Zero Custody Risk &bull; $0 Minimum Balance Commitment</div>
            </div>
          </div>
          <p style="font-size:13.5px;color:#334155;line-height:1.6;margin:0 0 14px;">
            Start immediately with <strong>$0 minimum commitment</strong> using our complimentary $<?= bp_e(number_format($welcomeCredit, 2)) ?> welcome credit. Any fee prefund balance you deposit remains <strong>100% refundable on demand</strong> upon account closure or request, disbursed to your verified payout wallet or bank within 1-2 business days with zero cancellation penalty.
          </p>
          <div style="display:flex;gap:12px;align-items:center;">
            <a href="<?= bp_e(bp_url('refund#prefund-guarantee')) ?>" class="bp-btn bp-glass-btn-secondary bp-btn-sm" style="font-size:12px;">
              <?= Icons::svg('shield', 13) ?>
              <span>Read Refund Guarantee</span>
            </a>
          </div>
        </div>

        <!-- Card 2: Open-Source Code Proof & Checksum Verification -->
        <div class="bp-glass-panel" style="padding:26px;border-left:4px solid #0284c7;">
          <div style="display:flex;align-items:center;gap:10px;margin-bottom:12px;">
            <div style="color:#0284c7;"><?= Icons::svg('code', 24) ?></div>
            <div>
              <h3 style="margin:0;font-size:17.5px;color:#0f172a;font-weight:700;">Open-Source Client Verification &amp; Checksums</h3>
              <div class="bp-subtle" style="font-size:12px;color:#0284c7;font-weight:600;">Verifiable Source Code &bull; BIP84 / BIP44 Watch-Only</div>
            </div>
          </div>
          <p style="font-size:13.5px;color:#334155;line-height:1.6;margin:0 0 14px;">
            Our client-side integration script <code class="bp-mono" style="background:#f1f5f9;color:#0f172a;padding:2px 6px;border-radius:4px;">inline.js</code> and 10 ready-made CMS plugins (WooCommerce, WHMCS, OpenCart) are published with official <strong>SHA-256 release checksums</strong>. Merchants can cryptographically verify that derived addresses match external hardware/software wallets without private key exposure.
          </p>
          <div style="display:flex;gap:12px;align-items:center;">
            <a href="<?= bp_e(bp_url('api-docs#code-verification')) ?>" class="bp-btn bp-glass-btn-secondary bp-btn-sm" style="font-size:12px;">
              <?= Icons::svg('check-circle', 13) ?>
              <span>View SHA-256 Checksums</span>
            </a>
          </div>
        </div>
      </div>
    </section>

    <!-- Primary Domain & Website Information Section -->
    <section id="bp-primary-domain-section" style="max-width:1100px;margin:38px auto 0;">
      <div style="background:linear-gradient(135deg, rgba(2,132,199,0.06) 0%, rgba(248,250,252,0.98) 100%);border:1px solid rgba(2,132,199,0.22);border-radius:16px;padding:28px 32px;box-shadow:0 4px 20px -2px rgba(2,132,199,0.08);">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:16px;margin-bottom:18px;border-bottom:1px solid #e2e8f0;padding-bottom:16px;">
          <div style="display:flex;align-items:center;gap:12px;">
            <div style="width:42px;height:42px;border-radius:10px;background:rgba(2,132,199,0.12);color:#0284c7;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
              <?= Icons::svg('shield-check', 24) ?>
            </div>
            <div>
              <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <h2 style="font-size:18px;font-weight:700;color:#0f172a;margin:0;">Website Information &amp; Primary Domain Link</h2>
                <span class="bp-badge bp-badge-success" style="font-size:11px;">Verified Platform Relationship</span>
              </div>
              <p style="font-size:13px;color:#64748b;margin:2px 0 0;">Official decentralized cryptocurrency payment infrastructure for <?= bp_e($primaryDomain) ?></p>
            </div>
          </div>
          <a href="https://<?= bp_e($primaryDomain) ?>" target="_blank" rel="noopener" class="bp-btn bp-glass-btn-primary" style="display:inline-flex;align-items:center;gap:7px;padding:8px 16px;font-size:13px;text-decoration:none;">
            <span>Visit Primary Domain (<?= bp_e($primaryDomain) ?>)</span>
            <?= Icons::svg('external-link', 14) ?>
          </a>
        </div>

        <p style="font-size:13.5px;line-height:1.65;color:#334155;margin:0 0 18px;">
          <?= bp_e($siteTitle) ?> is deployed and operated as the dedicated direct-to-wallet cryptocurrency payment gateway of <a href="https://<?= bp_e($primaryDomain) ?>" target="_blank" rel="noopener" style="color:#0284c7;font-weight:600;text-decoration:underline;"><strong><?= bp_e($primaryDomain) ?></strong></a> under corporate entity <strong><?= bp_e($companyName) ?></strong> (CAC: <strong><?= bp_e($companyRc) ?></strong>). This bidirectional link confirms domain authenticity, protects against unauthorized third-party mirrors, and establishes verifiable brand alignment across our payments ecosystem.
        </p>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:14px;font-size:12.5px;">
          <div style="background:#ffffff;border:1px solid #e2e8f0;border-radius:10px;padding:14px 16px;">
            <div style="color:#64748b;font-size:11px;text-transform:uppercase;letter-spacing:0.04em;font-weight:700;margin-bottom:4px;">Primary Parent Domain</div>
            <div style="display:flex;align-items:center;gap:6px;">
              <span class="bp-pulse-dot" style="width:7px;height:7px;background:#10b981;border-radius:50%;display:inline-block;"></span>
              <a href="https://<?= bp_e($primaryDomain) ?>" target="_blank" rel="noopener" class="bp-mono" style="color:#0284c7;font-weight:700;font-size:13.5px;text-decoration:none;">https://<?= bp_e($primaryDomain) ?></a>
            </div>
            <div style="color:#64748b;font-size:11.5px;margin-top:3px;">Official backlink &amp; parent ecosystem hub</div>
          </div>

          <div style="background:#ffffff;border:1px solid #e2e8f0;border-radius:10px;padding:14px 16px;">
            <div style="color:#64748b;font-size:11px;text-transform:uppercase;letter-spacing:0.04em;font-weight:700;margin-bottom:4px;">Operating Corporate Entity</div>
            <div style="color:#0f172a;font-weight:700;font-size:13.5px;"><?= bp_e($companyName) ?></div>
            <div style="color:#0284c7;font-size:11.5px;margin-top:3px;font-weight:600;">CAC: <?= bp_e($companyRc) ?></div>
          </div>

          <div style="background:#ffffff;border:1px solid #e2e8f0;border-radius:10px;padding:14px 16px;">
            <div style="color:#64748b;font-size:11px;text-transform:uppercase;letter-spacing:0.04em;font-weight:700;margin-bottom:4px;">Cryptographic Custody Rail</div>
            <div style="color:#0f172a;font-weight:700;font-size:13.5px;">Non-Custodial (Watch-Only)</div>
            <div style="color:#10b981;font-size:11.5px;margin-top:3px;">Zero merchant private key exposure</div>
          </div>

          <div style="background:#ffffff;border:1px solid #e2e8f0;border-radius:10px;padding:14px 16px;">
            <div style="color:#64748b;font-size:11px;text-transform:uppercase;letter-spacing:0.04em;font-weight:700;margin-bottom:4px;">Merchant Guarantee</div>
            <div style="color:#0f172a;font-weight:700;font-size:13.5px;">100% Refundable Prefund</div>
            <div style="color:#64748b;font-size:11.5px;margin-top:3px;">$0 minimum balance &bull; 1-2 day refund</div>
          </div>
        </div>
      </div>
    </section>
  </main>

  <!-- Glassmorphic Footer -->
  <footer style="border-top:1px solid #e2e8f0;padding:42px 16px 36px;background:rgba(255,255,255,0.95);backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px);" class="bp-subtle">
    <div class="bp-container" style="display:flex;flex-direction:column;gap:22px;">
      <!-- Main Nav Row -->
      <div class="bp-row-between" style="font-size:13.5px;flex-wrap:wrap;gap:14px;">
        <div style="display:flex;align-items:center;gap:10px;">
          <?= DynamicBrand::renderLogoIcon($siteTitle, 'style="width:28px;height:28px;"') ?>
          <span style="color:#0f172a;font-weight:700;font-size:15px;"><?= bp_e($siteTitle) ?></span>
          <span class="bp-badge bp-badge-success" style="font-size:11px;">Operational (99.99%)</span>
        </div>
        <div class="bp-flex-gap" style="gap:16px;flex-wrap:wrap;">
          <a href="<?= bp_e(bp_url('status')) ?>" style="color:#047857;font-weight:600;display:flex;align-items:center;gap:5px;">
            <span class="bp-pulse-dot" style="width:6px;height:6px;background:#10b981;border-radius:50%;display:inline-block;"></span>
            <span>System Status</span>
          </a>
          <span style="color:#cbd5e1;">&middot;</span>
          <a href="<?= bp_e(bp_url('api-docs')) ?>" style="color:#334155;font-weight:500;">API Documentation</a>
          <span style="color:#cbd5e1;">&middot;</span>
          <a href="<?= bp_e(bp_url('pricing')) ?>" style="color:#334155;font-weight:500;">Pricing</a>
          <span style="color:#cbd5e1;">&middot;</span>
          <a href="<?= bp_e(bp_url('referral')) ?>" style="color:#334155;font-weight:500;">Refer &amp; Earn</a>
          <span style="color:#cbd5e1;">&middot;</span>
          <a href="<?= bp_e(bp_url('login')) ?>" style="color:#334155;font-weight:500;">Merchant Login</a>
          <span style="color:#cbd5e1;">&middot;</span>
          <a href="<?= bp_e(bp_url('register')) ?>" style="color:#334155;font-weight:500;">Create Account</a>
        </div>
      </div>

      <!-- Verifiable Corporate Registration & Compliance Block -->
      <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:18px 22px;display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:16px;font-size:12.5px;color:#334155;">
        <div>
          <div style="font-weight:700;color:#0f172a;font-size:13.5px;margin-bottom:2px;">
            <?= bp_e($companyName) ?>
          </div>
          <div class="bp-mono" style="color:#0284c7;font-weight:600;margin-bottom:4px;">
            Corporate Affairs Commission: <strong><?= bp_e($companyRc) ?></strong>
          </div>
          <div style="color:#64748b;"><?= bp_e($companyAddress) ?></div>
        </div>
        <div>
          <div style="font-weight:700;color:#0f172a;font-size:13px;margin-bottom:4px;">Primary Domain &amp; Brand Alignment</div>
          <div>Primary Domain: <a href="https://<?= bp_e($primaryDomain) ?>" target="_blank" rel="noopener" class="bp-mono" style="color:#0284c7;font-weight:700;">https://<?= bp_e($primaryDomain) ?></a></div>
          <div style="color:#64748b;margin-top:2px;">Official cryptocurrency gateway product of <?= bp_e($primaryDomain) ?>.</div>
        </div>
        <div>
          <div style="font-weight:700;color:#0f172a;font-size:13px;margin-bottom:4px;">Enterprise Support &amp; Compliance</div>
          <div>Hotline: <strong class="bp-mono"><?= bp_e($companyHotline) ?></strong></div>
          <div>Support: <a href="mailto:<?= bp_e($companySupport) ?>" style="color:#0284c7;"><?= bp_e($companySupport) ?></a></div>
          <div>Compliance: <a href="mailto:<?= bp_e($companyCompliance) ?>" style="color:#0284c7;"><?= bp_e($companyCompliance) ?></a></div>
        </div>
        <div>
          <div style="font-weight:700;color:#0f172a;font-size:13px;margin-bottom:4px;">Regulatory Standing &amp; VASP Model</div>
          <div style="color:#64748b;line-height:1.5;">
            <?= bp_e($companyVasp) ?>
          </div>
        </div>
      </div>

      <!-- Legal Links -->
      <div style="display:flex;justify-content:center;gap:16px;flex-wrap:wrap;font-size:12.5px;padding-top:10px;border-top:1px solid #e2e8f0;color:#64748b;">
        <a href="<?= bp_e(bp_url('privacy')) ?>" style="color:#64748b;">Privacy Policy</a>
        <span>&bull;</span>
        <a href="<?= bp_e(bp_url('terms')) ?>" style="color:#64748b;">Terms of Service</a>
        <span>&bull;</span>
        <a href="<?= bp_e(bp_url('aml')) ?>" style="color:#64748b;">AML &amp; Sanctions Policy</a>
        <span>&bull;</span>
        <a href="<?= bp_e(bp_url('refund')) ?>" style="color:#64748b;">Refund Policy (100% Prefund Guarantee)</a>
        <span>&bull;</span>
        <a href="<?= bp_e(bp_url('risk-disclosure')) ?>" style="color:#64748b;">Risk Disclosure</a>
        <span>&bull;</span>
        <a href="<?= bp_e(bp_url('chargeback-policy')) ?>" style="color:#64748b;">Charge Back Policy</a>
        <span>&bull;</span>
        <a href="<?= bp_e(bp_url('cookies')) ?>" style="color:#64748b;">Cookie Policy</a>
        <span>&bull;</span>
        <a href="<?= bp_e(bp_url('status')) ?>" style="color:#047857;font-weight:600;">System Status (99.99%)</a>
      </div>
    </div>
  </footer>
</div>
<?php
$bodyContent = (string) ob_get_clean();
$pageTitle = 'Direct-to-Wallet & Processed Crypto Payments';
require __DIR__ . '/layout.php';
