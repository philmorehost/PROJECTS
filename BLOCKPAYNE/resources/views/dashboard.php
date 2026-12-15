<?php
declare(strict_types=1);

use App\Http\Controllers\PrefundController;
use App\Services\BitcoinHDWalletService;
use App\Services\IntegrationKitService;
use App\Services\Providers\NowPaymentsClient;
use App\Services\Providers\ProviderAccounts;
use App\Services\ReferralService;
use App\Support\DynamicBrand;
use App\Support\Guide;
use App\Support\Icons;
use App\Support\Security;
use App\Support\Settings;

/**
 * Zero-Reload SPA Merchant & Admin Dashboard View
 * Expects: $user (array), $initialState (array)
 */
$siteTitle = Settings::get('site_title', 'BlockPayne');
$isAdmin = (($user['role'] ?? '') === 'admin');
$coins = BitcoinHDWalletService::supportedCoins();
$admSettings = $initialState['admin']['settings'] ?? [];
$apiCreateEndpoint = bp_abs_url('api/v1/invoices');
$liveApiKey = 'bp_live_YOUR_API_KEY'; // Real credentials are revealed only after PIN + OTP step-up.

ob_start();
?>
<?php if (!empty($_SESSION['bp_impersonator_admin_id'])): ?>
<div class="bp-impersonator-bar" id="bp-impersonator-bar" style="background:linear-gradient(90deg, #1e3a8a, #2563eb);color:#fff;padding:8px 16px;display:flex;justify-content:space-between;align-items:center;font-size:13px;position:relative;z-index:9999;box-shadow:0 2px 8px rgba(0,0,0,0.25);">
  <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
    <span class="bp-badge" style="background:#f59e0b;color:#000;font-weight:700;font-size:11px;text-transform:uppercase;letter-spacing:0.5px;">Super Admin Mode</span>
    <span>Viewing merchant account: <strong><?= bp_e((string)($user['name'] ?? '')) ?></strong> (<?= bp_e((string)($user['email'] ?? '')) ?>)</span>
  </div>
  <a href="<?= bp_e(bp_url('admin/exit-impersonate')) ?>" class="bp-btn bp-btn-sm" style="background:#ffffff;color:#1e3a8a;font-weight:700;border:none;text-decoration:none;" data-exit-impersonation>
    <?= Icons::svg('logout', 14) ?> <span>Return to Super Admin Account</span>
  </a>
</div>
<?php endif; ?>
<header class="bp-topbar">
  <div class="bp-topbar-inner" style="padding:0 16px;max-width:1280px;margin:0 auto;">
    <div class="bp-flex-gap" style="align-items:center;">
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm bp-mobile-menu-btn" data-toggle-drawer aria-label="Open Navigation Menu" title="Open Navigation Menu">
        <?= Icons::svg('menu', 18) ?>
      </button>
      <a href="<?= bp_e(bp_url('')) ?>" class="bp-brand-row" aria-label="<?= bp_e($siteTitle) ?>">
        <?= DynamicBrand::renderLogoIcon($siteTitle) ?>
        <span class="bp-nav-brand-title"><?= bp_e($siteTitle) ?></span>
      </a>
      <?php if ($isAdmin): ?>
        <span class="bp-badge bp-badge-danger bp-hide-xs" style="font-size:10px;padding:2px 7px;">Super Admin</span>
      <?php endif; ?>
    </div>

    <div class="bp-flex-gap" style="align-items:center;">
      <?php if (!empty($initialState['pending_deletion'])): ?>
        <span class="bp-badge bp-badge-danger" style="font-size:12px;padding:4px 10px;">
          <?= Icons::svg('trash', 14) ?>
          <span>Deletion Pending</span>
        </span>
      <?php else: ?>
        <?php $compList = $initialState['companies']['companies'] ?? []; ?>
        <?php if (!$isAdmin && (!empty($compList) || !empty($initialState['user']['parent_user_id']))): ?>
          <div class="bp-company-dropdown" style="position:relative;display:inline-block;">
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" id="bp-btn-company-dropdown" onclick="BP.toggleCompanyDropdown()" title="Switch Company / Branch Context">
              <?= Icons::svg('briefcase', 14) ?>
              <span class="bp-hide-xs"><?= bp_e($initialState['user']['name']) ?></span>
              <span class="bp-badge <?= !empty($initialState['user']['parent_user_id']) ? 'bp-badge-info' : 'bp-badge-neutral' ?>" style="font-size:10px;padding:1px 5px;">
                <?= !empty($initialState['user']['parent_user_id']) ? 'Sub-Account' : 'Master' ?>
              </span>
              <?= Icons::svg('chevron-down', 11) ?>
            </button>
            <div id="bp-company-dropdown-menu" class="bp-card bp-hidden" style="position:absolute;top:100%;left:0;min-width:260px;z-index:999;margin-top:6px;padding:8px;box-shadow:0 10px 25px rgba(0,0,0,0.4);">
              <div class="bp-subtle" style="font-size:11px;padding:4px 8px;font-weight:600;text-transform:uppercase;">Companies &amp; Branches</div>
              <a href="<?= bp_e(bp_url('dashboard?switch_company=0')) ?>" class="bp-row-between" style="padding:7px 8px;border-radius:4px;display:flex;text-decoration:none;color:var(--bp-text);font-size:12.5px;<?= empty($initialState['user']['parent_user_id']) ? 'background:rgba(255,255,255,0.06);font-weight:600;' : '' ?>">
                <span><?= bp_e($initialState['companies']['master_account']['name'] ?? 'Primary Master Account') ?></span>
                <span class="bp-badge bp-badge-neutral" style="font-size:9.5px;padding:1px 5px;">Master</span>
              </a>
              <?php foreach ($compList as $c): ?>
                <a href="<?= bp_e(bp_url('dashboard?switch_company=' . $c['id'])) ?>" class="bp-row-between" style="padding:7px 8px;border-radius:4px;display:flex;text-decoration:none;color:var(--bp-text);font-size:12.5px;<?= ((int)($initialState['user']['id']) === (int)$c['id']) ? 'background:rgba(59,130,246,0.12);color:#38bdf8;font-weight:600;' : '' ?>">
                  <span><?= bp_e($c['name']) ?></span>
                  <span class="bp-badge <?= $c['kyc_approved'] ? 'bp-badge-success' : 'bp-badge-warn' ?>" style="font-size:9.5px;padding:1px 5px;">
                    <?= $c['kyc_approved'] ? 'Verified' : 'KYC Needed' ?>
                  </span>
                </a>
              <?php endforeach; ?>
              <hr style="border:none;border-top:1px solid var(--bp-border);margin:6px 0;">
              <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" style="width:100%;justify-content:center;font-size:11.5px;" data-spa-tab="companies">
                <?= Icons::svg('plus', 12) ?><span>Manage / Add Company</span>
              </button>
            </div>
          </div>
        <?php endif; ?>

        <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-open-cmd title="Command Palette (Ctrl+K)">
          <?= Icons::svg('search', 15) ?>
          <span class="bp-hide-sm">Search</span>
          <span class="bp-kbd bp-hide-sm">Ctrl+K</span>
        </button>

        <button type="button" class="bp-btn bp-btn-secondary bp-btn-sm" data-spa-tab="prefund" title="Prefund Fee Credit">
          <?= Icons::svg('zap', 15) ?>
          <span class="bp-hide-xs">Credit:</span>
          <strong data-bind="prefund_balance" style="color:var(--bp-accent);">$<?= bp_e($initialState['prefund_balance']) ?></strong>
        </button>

        <a href="<?= bp_e(bp_url('status')) ?>" target="_blank" class="bp-btn bp-btn-ghost bp-btn-sm bp-hide-sm" style="color:#10b981;" title="System Status: 99.99% Operational">
          <span class="bp-pulse-dot" style="width:6px;height:6px;background:#10b981;border-radius:50%;display:inline-block;"></span>
          <span>Status</span>
        </a>

        <a href="<?= bp_e(bp_url('api-docs')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm bp-hide-sm" title="Developer API Documentation">
          <?= Icons::svg('book', 15) ?>
          <span>API Docs</span>
        </a>

        <button type="button" class="bp-btn bp-btn-primary bp-btn-sm" data-open-modal="bp-modal-new-invoice" title="Create Crypto Invoice">
          <?= Icons::svg('plus', 16) ?>
          <span class="bp-hide-xs">Invoice</span>
        </button>
      <?php endif; ?>

      <form method="post" action="<?= bp_e(bp_url('logout')) ?>" style="margin:0;">
        <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">
        <button type="submit" class="bp-btn bp-btn-ghost bp-btn-sm" title="Sign Out">
          <?= Icons::svg('logout', 16) ?>
          <span class="bp-hide-xs">Sign Out</span>
        </button>
      </form>
    </div>
  </div>
</header>

<div id="bp-drawer-overlay" class="bp-drawer-overlay bp-hidden" data-close-drawer></div>

<div class="bp-app-shell">
  <!-- Desktop Sidebar + Mobile Slide-Out Navigation Drawer -->
  <aside id="bp-sidebar-drawer" class="bp-sidebar" aria-label="Dashboard Navigation">
    <div class="bp-drawer-head">
      <div style="display:flex;align-items:center;gap:8px;">
        <?= DynamicBrand::renderLogoIcon($siteTitle, 'style="width:24px;height:24px;"') ?>
        <span style="font-weight:700;font-size:15px;"><?= bp_e($siteTitle) ?></span>
      </div>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-drawer aria-label="Close Menu" title="Close Menu">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>

    <?php if (!empty($initialState['pending_deletion'])): ?>
      <div class="bp-nav-section-label" style="color:#ef4444;">Account Locked</div>
      <div style="padding:12px 14px;color:#ef4444;font-size:12.5px;line-height:1.5;">
        Account is pending permanent deletion review. Revoke your request to unlock navigation.
      </div>
    <?php else: ?>
      <div class="bp-nav-section-label">Merchant</div>
      <button type="button" class="bp-nav-item active" data-spa-tab="overview">
        <?= Icons::svg('grid', 18) ?><span>Overview</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="invoices">
        <?= Icons::svg('receipt', 18) ?><span>Invoices</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="wallets">
        <?= Icons::svg('wallet', 18) ?><span>Receiving Wallets</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="links">
        <?= Icons::svg('link', 18) ?><span>Payment Links</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="prefund">
        <?= Icons::svg('zap', 18) ?><span>Prefund Credit</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="transactions">
        <?= Icons::svg('history', 18) ?><span>Transaction History</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="api">
        <?= Icons::svg('code', 18) ?><span>API &amp; Webhooks</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="provider">
        <?= Icons::svg('shield', 18) ?><span>Custody Rail</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="referral">
        <?= Icons::svg('gift', 18) ?><span>Refer &amp; Earn ($5)</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="companies">
        <?= Icons::svg('briefcase', 18) ?><span>Companies &amp; Branches</span>
      </button>
      <a href="<?= bp_e(bp_url('api-docs')) ?>" class="bp-nav-item">
        <?= Icons::svg('book', 18) ?><span>API Documentation</span>
      </a>
      <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-nav-item">
        <?= Icons::svg('zap', 18) ?><span>Pricing &amp; Fees</span>
      </a>
      <button type="button" class="bp-nav-item" data-spa-tab="settings">
        <?= Icons::svg('sliders', 18) ?><span>Account Settings</span>
      </button>
    <?php endif; ?>

    <?php if ($isAdmin): ?>
      <div class="bp-nav-section-label">Admin &amp; Security</div>
      <button type="button" class="bp-nav-item" data-spa-tab="admin_merchants">
        <?= Icons::svg('users', 18) ?><span>Merchants</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="admin_transactions">
        <?= Icons::svg('history', 18) ?><span>Transaction History</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="admin_kyc">
        <?= Icons::svg('shield', 18) ?><span>KYC / KYB Review</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="admin_security">
        <?= Icons::svg('shield', 18) ?><span>Security &amp; cPHulk</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="admin_antimalware">
        <?= Icons::svg('shield', 18) ?><span>Anti-Malware &amp; Scans</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="admin_countries">
        <?= Icons::svg('globe', 18) ?><span>Country Firewall</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="admin_platform">
        <?= Icons::svg('server', 18) ?><span>Gateway Setup</span>
      </button>
      <button type="button" class="bp-nav-item" data-spa-tab="admin_profile">
        <?= Icons::svg('user', 18) ?><span>Admin Profile</span>
      </button>
    <?php endif; ?>

    <!-- Drawer Footer for Mobile / Responsive Drawer -->
    <div class="bp-drawer-footer" style="margin-top:auto;padding-top:16px;border-top:1px solid var(--bp-border);">
      <div style="display:flex;align-items:center;justify-content:space-between;padding:10px 12px;background:rgba(255,255,255,0.04);border:1px solid var(--bp-border);border-radius:10px;margin-bottom:10px;">
        <div style="min-width:0;flex:1;">
          <div style="font-size:13px;font-weight:700;color:var(--bp-text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
            <?= bp_e($initialState['user']['name']) ?>
          </div>
          <div class="bp-subtle" style="font-size:11px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
            <?= bp_e($initialState['user']['email']) ?>
          </div>
        </div>
        <span class="bp-badge <?= $isAdmin ? 'bp-badge-danger' : 'bp-badge-success' ?>" style="font-size:10px;padding:2px 6px;margin-left:8px;">
          <?= $isAdmin ? 'Admin' : 'Merchant' ?>
        </span>
      </div>
      <form method="post" action="<?= bp_e(bp_url('logout')) ?>" style="margin:0;">
        <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">
        <button type="submit" class="bp-btn bp-btn-ghost bp-btn-sm" style="width:100%;justify-content:center;color:#ef4444;">
          <?= Icons::svg('logout', 16) ?>
          <span>Sign Out</span>
        </button>
      </form>
    </div>
  </aside>

  <!-- Main SPA Workspace -->
  <main class="bp-main">
  <?php if (!empty($initialState['pending_deletion'])): ?>
    <div style="max-width:640px;margin:40px auto;padding:20px;">
      <div class="bp-card" style="border:2px solid #ef4444;padding:36px;text-align:center;box-shadow:0 12px 30px rgba(239,68,68,0.12);">
        <div style="width:64px;height:64px;border-radius:50%;background:rgba(239,68,68,0.12);color:#ef4444;display:inline-flex;align-items:center;justify-content:center;margin:0 auto 20px;">
          <?= Icons::svg('trash', 32) ?>
        </div>
        <h1 style="font-size:24px;margin:0 0 12px;color:var(--bp-text);">Account Pending Permanent Deletion</h1>
        <p style="color:var(--bp-muted);font-size:14.5px;line-height:1.6;margin:0 0 20px;">
          You submitted a formal deletion request for this account on <strong><?= bp_e((string)($initialState['deletion_requested_at'] ?? 'recently')) ?></strong>.
          Your account is currently locked pending administrator approval.
        </p>
        <div class="bp-card-compact bp-mb-4" style="text-align:left;background:var(--bp-bg);border:1px solid var(--bp-border);font-size:13px;padding:16px;">
          <strong>Enforced Restrictions:</strong>
          <ul style="margin:8px 0 0;padding-left:20px;color:var(--bp-muted);line-height:1.6;">
            <li>REST API keys and webhook dispatches are blocked.</li>
            <li>New invoice generation and checkout links are disabled.</li>
            <li>Wallet derivations and configuration changes are frozen.</li>
          </ul>
        </div>
        <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap;">
          <button type="button" class="bp-btn bp-btn-primary" id="bp-btn-revoke-delete" style="background:#10b981;border-color:#10b981;">
            <?= Icons::svg('refresh', 16) ?>
            <span>Revoke Deletion Request &amp; Resume Access</span>
          </button>
        </div>
      </div>
    </div>
  <?php else: ?>

    <?php if (!empty($initialState['user']['parent_user_id'])): ?>
      <div class="bp-subaccount-banner bp-row-between bp-mb-4" style="background:rgba(59,130,246,0.08);border:1px solid rgba(59,130,246,0.25);border-radius:8px;padding:12px 16px;">
        <div style="display:flex;align-items:center;gap:12px;">
          <span class="bp-badge bp-badge-info" style="font-size:11px;padding:3px 8px;">Sub-Account Company</span>
          <div>
            <div style="font-size:13.5px;font-weight:600;">Viewing: <?= bp_e($initialState['user']['name']) ?> (Sub-account of <?= bp_e($initialState['companies']['master_account']['name'] ?? 'Primary Master Account') ?>)</div>
            <div class="bp-subtle" style="font-size:11.5px;margin-top:2px;">Revenue Cut to Main: <strong><?= bp_e($initialState['user']['parent_cut_percent']) ?>%</strong> &middot; Settlement: <strong><?= bp_e(str_replace('_', ' ', $initialState['user']['parent_cut_mode'])) ?></strong></div>
          </div>
        </div>
        <a href="<?= bp_e(bp_url('dashboard?switch_company=0')) ?>" class="bp-btn bp-btn-secondary bp-btn-sm">
          <?= Icons::svg('chevron-up', 12) ?><span>Switch to Master Account</span>
        </a>
      </div>
    <?php endif; ?>

    <!-- 1. OVERVIEW PANEL -->
    <section data-spa-panel="overview">
      <?= Guide::render('overview') ?>

      <div class="bp-row-between bp-mb-4">
        <div>
          <h1 style="margin:0;font-size:22px;">Hi, <?= bp_e($user['name']) ?></h1>
          <div class="bp-muted" style="font-size:13.5px;">Direct-to-wallet payments &middot; <?= bp_e($initialState['fee_percent']) ?>% fee</div>
        </div>
        <div class="bp-flex-gap">
          <button type="button" class="bp-btn bp-btn-secondary bp-btn-sm" data-open-modal="bp-modal-add-wallet">
            <?= Icons::svg('wallet', 15) ?><span>Connect Wallet</span>
          </button>
          <button type="button" class="bp-btn bp-btn-primary bp-btn-sm" data-open-modal="bp-modal-new-invoice">
            <?= Icons::svg('plus', 15) ?><span>New Invoice</span>
          </button>
        </div>
      </div>

      <?php if ((int)($initialState['kpis']['wallets_count'] ?? 0) === 0): ?>
        <div class="bp-card bp-mb-4" style="background:linear-gradient(135deg, rgba(16,185,129,0.08) 0%, rgba(56,189,248,0.08) 100%);border:1.5px solid rgba(16,185,129,0.35);padding:14px 18px;">
          <div class="bp-row-between" style="gap:12px;flex-wrap:wrap;">
            <div style="display:flex;align-items:center;gap:12px;">
              <div style="width:38px;height:38px;border-radius:10px;background:var(--bp-accent);color:#022c22;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                <?= Icons::svg('wallet', 20) ?>
              </div>
              <div>
                <strong style="font-size:14.5px;color:var(--bp-text);">Connect Non-Custodial Wallet to Receive Crypto</strong>
                <div class="bp-muted" style="font-size:12.5px;margin-top:2px;">Add your BIP84 watch-only key (zPub/xPub). Payments route directly into your private wallet with zero platform custody.</div>
              </div>
            </div>
            <div class="bp-flex-gap">
              <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-open-modal="bp-modal-wallets-guide" style="border:1px solid var(--bp-border);">
                <?= Icons::svg('book', 14) ?><span>Follow Full Guide</span>
              </button>
              <button type="button" class="bp-btn bp-btn-primary bp-btn-sm" data-open-modal="bp-modal-add-wallet">
                <?= Icons::svg('plus', 14) ?><span>Connect Wallet</span>
              </button>
            </div>
          </div>
        </div>
      <?php endif; ?>

      <!-- Live Real-Time Market Ticker with Coin Logos (Zero Markup Spot Rates) -->
      <div class="bp-card-compact bp-mb-4" style="background:var(--bp-card-bg);border:1px solid var(--bp-border);">
        <div class="bp-row-between bp-mb-2">
          <div style="font-size:12px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;color:var(--bp-accent);display:flex;align-items:center;gap:6px;">
            <span class="bp-pulse-dot" style="background:#10b981;box-shadow:0 0 10px #10b981;"></span>
            <span>Live Crypto Market Rates (USD)</span>
            <span class="bp-badge bp-badge-success" style="font-size:10px;padding:1px 6px;letter-spacing:0.02em;text-transform:none;">Live Stream</span>
          </div>
          <span class="bp-subtle" style="font-size:11px;">Real-time market spot rates &middot; Zero markup</span>
        </div>
        <div id="bp-dash-rates-bar" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;">
          <?php foreach ($initialState['supported_coins'] ?? [] as $c): $sym = $c['symbol']; $p = $initialState['rates'][$sym] ?? 1.0; ?>
            <div class="bp-rate-chip" data-rate-coin="<?= bp_e($sym) ?>" style="background:var(--bp-bg);padding:8px 12px;border-radius:8px;border:1px solid var(--bp-border);display:flex;align-items:center;gap:8px;">
              <?= Icons::cryptoLogo($sym, 20) ?>
              <div style="line-height:1.2;">
                <div style="font-size:12px;font-weight:700;color:var(--bp-text);"><?= bp_e($sym) ?></div>
                <div class="bp-mono bp-rate-val" style="font-size:12px;font-weight:700;color:var(--bp-accent);">$<?= bp_e(number_format((float)$p, 2)) ?></div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="bp-grid-4 bp-mb-4">
        <div class="bp-card-compact">
          <div class="bp-subtle" style="font-size:12px;">Volume Received</div>
          <div class="bp-kpi-val" data-bind="confirmed_volume">$<?= bp_e($initialState['kpis']['confirmed_volume_usd']) ?></div>
        </div>
        <div class="bp-card-compact">
          <div class="bp-subtle" style="font-size:12px;">Paid Invoices</div>
          <div class="bp-kpi-val" data-bind="confirmed_count"><?= (int) $initialState['kpis']['confirmed_count'] ?></div>
        </div>
        <div class="bp-card-compact">
          <div class="bp-subtle" style="font-size:12px;">Active Wallets</div>
          <div class="bp-kpi-val" data-bind="wallets_count"><?= (int) $initialState['kpis']['wallets_count'] ?></div>
        </div>
        <div class="bp-card-compact">
          <div class="bp-subtle" style="font-size:12px;">Fee Credit</div>
          <div class="bp-kpi-val" style="color:var(--bp-accent);" data-bind="prefund_balance">$<?= bp_e($initialState['prefund_balance']) ?></div>
        </div>
      </div>

      <?php if ($isAdmin): ?>
        <div class="bp-card-compact bp-mb-4 bp-row-between" style="border-color:rgba(56,189,248,0.35);">
          <div style="font-size:13.5px;"><strong>Admin Controls:</strong> Manage merchants, cPHulk brute-force rules &amp; country firewall.</div>
          <div class="bp-flex-gap">
            <button type="button" class="bp-btn bp-btn-secondary bp-btn-sm" data-spa-tab="admin_security">
              <?= Icons::svg('shield', 14) ?><span>cPHulk Security</span>
            </button>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-spa-tab="admin_countries">
              <?= Icons::svg('globe', 14) ?><span>Country Firewall</span>
            </button>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-spa-tab="admin_platform">
              <?= Icons::svg('server', 14) ?><span>Gateway Setup</span>
            </button>
          </div>
        </div>
      <?php endif; ?>

      <div class="bp-card">
        <div class="bp-row-between bp-mb-2">
          <div>
            <h2 style="margin:0;font-size:16px;">Recent Invoices</h2>
            <div class="bp-subtle" style="font-size:11.5px;margin-top:2px;">30-minute rate lock window &bull; Unpaid invoices expire automatically</div>
          </div>
          <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-spa-tab="invoices">View All</button>
        </div>
        <div class="bp-table-wrap">
          <table class="bp-table">
            <thead>
              <tr><th>Invoice</th><th>Amount</th><th>Crypto</th><th>Status</th><th></th></tr>
            </thead>
            <tbody id="bp-recent-invoices-tbody"></tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- 2. INVOICES PANEL -->
    <section data-spa-panel="invoices" class="bp-hidden">
      <?= Guide::render('invoices') ?>
      <div class="bp-row-between bp-mb-4">
        <div>
          <h1 style="margin:0;font-size:21px;">Invoices</h1>
          <div class="bp-subtle" style="font-size:12px;margin-top:2px;">Pending transactions automatically expire after 30 minutes &bull; Recurring reminder alerts sent every 10 minutes</div>
        </div>
        <button type="button" class="bp-btn bp-btn-primary bp-btn-sm" data-open-modal="bp-modal-new-invoice">
          <?= Icons::svg('plus', 15) ?><span>New Invoice</span>
        </button>
      </div>
      <div class="bp-card">
        <div class="bp-table-wrap">
          <table class="bp-table">
            <thead>
              <tr><th>Invoice / Order</th><th>Fiat</th><th>Crypto</th><th>Status</th><th></th></tr>
            </thead>
            <tbody id="bp-all-invoices-tbody"></tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- 3. WALLETS (xPub / Address) PANEL -->
    <section data-spa-panel="wallets" class="bp-hidden">
      <!-- TOP ACTION & HEADER BAR (Positioned at top for merchants to immediately see) -->
      <div class="bp-row-between bp-mb-4" style="align-items:flex-start;">
        <div>
          <div style="display:flex;align-items:center;gap:8px;">
            <h1 style="margin:0;font-size:22px;">Non-Custodial Wallets</h1>
            <span class="bp-badge bp-badge-success" style="font-size:11px;padding:2px 7px;">Direct-to-Wallet</span>
          </div>
          <div class="bp-muted" style="font-size:13.5px;margin-top:3px;">
            Connect your BIP84 watch-only Extended Public Key (<code class="bp-mono">zPub</code>/<code class="bp-mono">xPub</code>) or receiving address. Direct payments settle straight to your custody.
          </div>
        </div>
        <div class="bp-flex-gap" style="flex-wrap:wrap;justify-content:flex-end;">
          <button type="button" class="bp-btn bp-btn-secondary bp-btn-sm" data-open-modal="bp-modal-wallets-guide" title="Open complete interactive tutorial and wallet export guide">
            <?= Icons::svg('book', 14) ?><span>Follow Full Guide</span>
          </button>
          <a href="/docs/how-to-get-xpub-zpub" download="HOW_TO_GET_XPUB_ZPUB.md" class="bp-btn bp-btn-ghost bp-btn-sm" style="border:1px solid var(--bp-border);" title="Download the reference guide for obtaining your xPub or zPub keys">
            <?= Icons::svg('download', 14) ?><span>Reference Note (.md)</span>
          </a>
          <button type="button" class="bp-btn bp-btn-primary bp-btn-sm" data-open-modal="bp-modal-add-wallet">
            <?= Icons::svg('plus', 15) ?><span>Connect Wallet</span>
          </button>
        </div>
      </div>

      <!-- Prominent Quick Connect Card directly at the top -->
      <div class="bp-card bp-mb-4" style="background:linear-gradient(135deg, rgba(16,185,129,0.06) 0%, rgba(56,189,248,0.06) 100%);border:1.5px solid rgba(16,185,129,0.3);padding:18px 20px;">
        <div class="bp-row-between" style="gap:14px;flex-wrap:wrap;">
          <div style="display:flex;align-items:center;gap:14px;">
            <div style="width:44px;height:44px;border-radius:12px;background:var(--bp-accent);color:#022c22;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
              <?= Icons::svg('wallet', 22) ?>
            </div>
            <div>
              <div style="font-size:15.5px;font-weight:700;color:var(--bp-text);margin-bottom:2px;">
                Connect Your External Non-Custodial Wallet
              </div>
              <div class="bp-muted" style="font-size:13px;line-height:1.45;">
                Zero platform custody. BlockPayne generates fresh child addresses directly from your master watch-only key (<code class="bp-mono">zPub</code>/<code class="bp-mono">xPub</code>). Funds settle instantly to your private wallet.
              </div>
            </div>
          </div>
          <div class="bp-flex-gap">
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-open-modal="bp-modal-wallets-guide" style="border:1px solid var(--bp-border);">
              <?= Icons::svg('video', 14) ?><span>Follow Full Guide</span>
            </button>
            <button type="button" class="bp-btn bp-btn-primary bp-btn-sm" data-open-modal="bp-modal-add-wallet">
              <?= Icons::svg('plus', 14) ?><span>+ Connect Wallet</span>
            </button>
          </div>
        </div>
      </div>

      <div class="bp-card-compact bp-mb-4" role="note" style="border-color:rgba(56,189,248,0.35);">
        <strong style="font-size:13.5px;">Verify the destination before sharing an invoice.</strong>
        <p class="bp-muted" style="font-size:13px;margin:6px 0 0;">Use a public, coin-specific account key and match the first three derived addresses with your wallet. Static/direct addresses require manual admin review; never rely on a shared address or micro-amount alone. Unpaid invoices still consume new HD indexes: check your wallet’s address gap limit instead of recycling addresses. This receiving service cannot sign outgoing payouts. <a href="<?= bp_e(bp_url('api-docs#wallet-setup')) ?>" style="color:#34d399;text-decoration:underline;">Wallet integration guidance</a></p>
      </div>

      <!-- Cryptographic Derivation Integrity Check Card -->
      <div class="bp-card bp-mb-4" id="bp-derivation-audit-card" style="border:1px solid #e2e8f0;background:#f8fafc;padding:18px 20px;">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:8px;">
          <div style="display:flex;align-items:center;gap:8px;">
            <div style="color:#0284c7;"><?= Icons::svg('shield-check', 20) ?></div>
            <strong style="font-size:14.5px;">Cryptographic Address Derivation Integrity Checker</strong>
            <span class="bp-badge bp-badge-success" style="font-size:10.5px;">100% Non-Custodial</span>
          </div>
          <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" id="bp-toggle-derivation-tool" style="font-size:11.5px;">
            <?= Icons::svg('check-circle', 13) ?> <span>Verify Custom Key On-Demand</span>
          </button>
        </div>
        <p class="bp-muted" style="font-size:12.5px;margin:0 0 12px;line-height:1.5;">
          Compare derived child addresses (index #0, #1, #2) with your software or hardware wallet (Sparrow, Electrum, BlueWallet, Ledger). Matching addresses confirms 100% address integrity and guarantees direct-to-wallet customer settlement.
        </p>
        <div id="bp-manual-derivation-tool" class="bp-hidden" style="margin-top:10px;padding:12px;background:#fff;border:1px solid #e2e8f0;border-radius:8px;">
          <div class="bp-grid-3 bp-mb-2">
            <div class="bp-field" style="margin:0;">
              <input type="text" id="bp-test-xpub-input" class="bp-input bp-mono" placeholder="Paste xPub / zPub to test derivation..." style="font-size:12px;">
            </div>
            <div class="bp-field" style="margin:0;">
              <select id="bp-test-coin-select" class="bp-input" style="font-size:12px;">
                <option value="BTC">Bitcoin (BTC BIP84)</option>
                <option value="LTC">Litecoin (LTC Bech32)</option>
                <option value="ETH">Ethereum (ETH EIP-55)</option>
                <option value="USDT-TRC20">Tron (USDT-TRC20)</option>
              </select>
            </div>
            <div>
              <button type="button" class="bp-btn bp-btn-primary bp-btn-sm" id="bp-run-test-derivation-btn" style="height:42px;width:100%;">
                <span>Derive &amp; Verify</span>
              </button>
            </div>
          </div>
          <div id="bp-test-derivation-results" class="bp-hidden bp-mt-2"></div>
        </div>
      </div>

      <div id="bp-wallets-list" style="display:flex;flex-direction:column;gap:10px;"></div>
    </section>

    <!-- 4. PAYMENT LINKS PANEL -->
    <section data-spa-panel="links" class="bp-hidden">
      <?= Guide::render('links') ?>
      <h1 style="margin:0 0 14px;font-size:21px;">Payment Links &amp; Buttons</h1>
      <div class="bp-card bp-mb-4">
        <h3 style="margin:0 0 12px;font-size:15.5px;">Create Shareable Checkout Link</h3>
        <form id="bp-form-new-link">
          <div class="bp-grid-3">
            <div class="bp-field">
              <label class="bp-label">Product / Service Title</label>
              <input type="text" name="title" class="bp-input" placeholder="Pro Plan Subscription" required>
            </div>
            <div class="bp-field">
              <label class="bp-label">Amount (USD, 0 = Buyer Decides)</label>
              <input type="number" step="0.01" min="0" name="fiat_amount" class="bp-input" value="29.00">
            </div>
            <div class="bp-field" style="display:flex;align-items:flex-end;">
              <button type="submit" class="bp-btn bp-btn-primary bp-btn-block">
                <?= Icons::svg('link', 15) ?><span>Create Link</span>
              </button>
            </div>
          </div>
        </form>
      </div>
      <div id="bp-links-list"></div>
    </section>

    <!-- 5. PREFUND CREDIT PANEL (Live Payhub + Crypto Address) -->
    <section data-spa-panel="prefund" class="bp-hidden">
      <?= Guide::render('prefund') ?>
      <div class="bp-row-between bp-mb-4">
        <div>
          <h1 style="margin:0;font-size:21px;">Prefund Fee Credit</h1>
          <div class="bp-muted" style="font-size:13.5px;">
            When a customer invoice is confirmed, the <?= bp_e($initialState['fee_percent']) ?>% gateway fee is debited from this USD credit balance, not the buyer’s crypto transfer.
            <a href="<?= bp_e(bp_url('pricing')) ?>" style="color:#34d399;text-decoration:underline;">Pricing &amp; other costs</a>
          </div>
        </div>
        <div class="bp-badge bp-badge-success" style="font-size:15px;padding:6px 14px;">
          Balance: <span data-bind="prefund_balance">$<?= bp_e($initialState['prefund_balance']) ?></span>
        </div>
      </div>

      <!-- 100% Refund Guarantee & Trust Card -->
      <div class="bp-card bp-mb-4" style="background:rgba(16,185,129,0.06);border:1px solid rgba(16,185,129,0.25);border-radius:12px;padding:16px 20px;">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
          <div style="display:flex;align-items:center;gap:12px;">
            <div style="color:#059669;"><?= Icons::svg('shield-check', 24) ?></div>
            <div>
              <div style="font-weight:700;color:#0f172a;font-size:15px;display:flex;align-items:center;gap:6px;">
                <span>100% Prefund Balance Refund Guarantee</span>
                <span class="bp-badge bp-badge-success" style="font-size:10.5px;">Zero Custody Risk</span>
              </div>
              <div class="bp-subtle" style="font-size:12.5px;color:#475569;margin-top:2px;">
                Any fee credit you deposit remains 100% your money. Unused balances are refundable on demand with zero penalty fees.
              </div>
            </div>
          </div>
          <button type="button" class="bp-btn bp-btn-secondary bp-btn-sm" id="bp-btn-open-refund-modal">
            <?= Icons::svg('rotate-ccw', 13) ?>
            <span>Request Prefund Refund</span>
          </button>
        </div>
      </div>

      <div class="bp-grid-2 bp-mb-4">
        <!-- Option A: Payhub Top-Up (requires live operator configuration) -->
        <div class="bp-card">
          <div class="bp-badge bp-badge-info bp-mb-2">NGN checkout · PayHub Inline</div>
          <h3 style="margin:4px 0 6px;font-size:16.5px;">Top Up with Payhub</h3>
          <p class="bp-muted" style="margin:0 0 10px;font-size:13px;">
            Fund USD fee credit via instant PayHub checkout (rate: <strong id="bp-prefund-fx-rate">&#8358;<?= number_format((float)($initialState['usd_ngn_rate'] ?? 1600), 2) ?></strong>/$1). PayHub fee is automatically calculated and applied.
          </p>
          <div class="bp-subtle" style="font-size:11.5px;margin-bottom:12px;">
            Deposit limits: Min <strong id="bp-prefund-min-label">$<?= number_format((float)($initialState['min_prefund_deposit'] ?? 1.00), 2) ?></strong> &middot; Max <strong id="bp-prefund-max-label">$<?= number_format((float)($initialState['max_prefund_deposit'] ?? 10000.00), 2) ?></strong> USD
          </div>
          <form id="bp-form-payhub-topup">
            <div class="bp-field">
              <label class="bp-label">Credit Amount (USD)</label>
              <input type="number" step="any" min="<?= bp_e($initialState['min_prefund_deposit'] ?? 0.01) ?>" max="<?= bp_e($initialState['max_prefund_deposit'] ?? 10000) ?>" id="bp-payhub-usd-input" name="usd_amount" class="bp-input" value="<?= bp_e(number_format((float)($initialState['min_prefund_deposit'] ?? 1.00), 2, '.', '')) ?>" placeholder="e.g. 10.00" required>
            </div>
            <!-- Live Real-Time Rate & Wallet Credit Display -->
            <div id="bp-payhub-quote-card" class="bp-card-compact bp-mb-3" style="background:#090d16;border:1px solid #1e293b;border-radius:10px;padding:10px 12px;">
              <div class="bp-row-between" style="font-size:12px;margin-bottom:4px;">
                <span class="bp-subtle" style="display:inline-flex;align-items:center;gap:5px;">
                  <span class="bp-pulse-dot" style="width:6px;height:6px;"></span>
                  <span>Live Real-Time Rate:</span>
                </span>
                <strong class="bp-mono" id="bp-payhub-live-rate" style="color:#f8fafc;">$1.00 = &#8358;<?= number_format((float)($initialState['usd_ngn_rate'] ?? 1600), 2) ?></strong>
              </div>
              <div class="bp-row-between" style="font-size:12px;margin-bottom:4px;">
                <span class="bp-subtle">Deposit Subtotal:</span>
                <strong class="bp-mono" id="bp-payhub-calc-base" style="color:#cbd5e1;">&#8358;<?= number_format((float)($initialState['min_prefund_deposit'] ?? 1) * (float)($initialState['usd_ngn_rate'] ?? 1600), 2) ?> NGN</strong>
              </div>
              <div class="bp-row-between" style="font-size:12px;margin-bottom:4px;">
                <span class="bp-subtle" style="display:inline-flex;align-items:center;gap:4px;">
                  <span>PayHub Gateway Fee:</span>
                  <span class="bp-badge bp-badge-neutral" style="font-size:9.5px;padding:0 4px;" id="bp-payhub-fee-bearer-badge"><?= ($initialState['payhub_fee_bearer'] ?? 'merchant') === 'merchant' ? 'Standard' : 'Absorbed' ?></span>
                </span>
                <strong class="bp-mono" id="bp-payhub-calc-fee" style="color:#f59e0b;">+ &#8358;0.00 NGN</strong>
              </div>
              <div class="bp-row-between" style="font-size:12px;margin-bottom:4px;border-top:1px solid #1e293b;padding-top:4px;">
                <span class="bp-subtle" style="font-weight:600;">Total Billed via PayHub:</span>
                <strong class="bp-mono" id="bp-payhub-calc-pay" style="color:#38bdf8;font-size:13px;">&#8358;<?= number_format((float)($initialState['min_prefund_deposit'] ?? 1) * (float)($initialState['usd_ngn_rate'] ?? 1600), 2) ?> NGN</strong>
              </div>
              <div class="bp-row-between" style="font-size:12px;margin-bottom:4px;">
                <span class="bp-subtle">You Get in Prefund Wallet:</span>
                <strong class="bp-mono" id="bp-payhub-calc-get" style="color:#10b981;font-size:13px;">$<?= number_format((float)($initialState['min_prefund_deposit'] ?? 1), 2) ?> USD</strong>
              </div>
              <div style="font-size:11px;color:#94a3b8;border-top:1px dashed #1e293b;padding-top:4px;margin-top:4px;">
                Seamless inline checkout pops up directly. Credited into your USD balance immediately upon payment.
              </div>
            </div>
            <button type="submit" class="bp-btn bp-btn-primary bp-btn-block">
              <span>Pay via Payhub (Inline Popup)</span>
              <?= Icons::svg('arrow-right', 15) ?>
            </button>
          </form>
        </div>

        <!-- Option B: Live Crypto Address Top-Up -->
        <div class="bp-card">
          <div class="bp-badge bp-badge-success bp-mb-2">On-Chain Crypto</div>
          <h3 style="margin:4px 0 6px;font-size:16.5px;">Top Up with Crypto</h3>
          <?php
            $prefundCryptoCoins = $initialState['prefund_crypto_coins'] ?? \App\Http\Controllers\PrefundController::getConfiguredCryptoCoins();
            $hasConfiguredCoins = !empty($prefundCryptoCoins);
          ?>
          <p class="bp-muted" style="margin:0 0 14px;font-size:13px;" id="bp-crypto-topup-desc">
            <?php if ($hasConfiguredCoins): ?>
              Send <?= bp_e(implode(', ', array_column($prefundCryptoCoins, 'symbol'))) ?> to a configured treasury destination. Automatic credit requires unique address and matching on-chain evidence; static/shared addresses and some networks need admin verification with a transaction hash.
            <?php else: ?>
              Live on-chain crypto treasury destinations are currently being configured by the administrator. Use Payhub or contact support.
            <?php endif; ?>
          </p>
          <form id="bp-form-crypto-topup">
            <div class="bp-grid-2">
              <div class="bp-field">
                <label class="bp-label">USD Value</label>
                <input type="number" step="any" min="<?= bp_e($initialState['min_prefund_deposit'] ?? 0.01) ?>" max="<?= bp_e($initialState['max_prefund_deposit'] ?? 10000) ?>" id="bp-crypto-usd-input" name="usd_amount" class="bp-input" value="<?= bp_e(number_format((float)($initialState['min_prefund_deposit'] ?? 1.00), 2, '.', '')) ?>" placeholder="e.g. 10.00" required>
              </div>
              <div class="bp-field">
                <label class="bp-label">Coin</label>
                <select id="bp-crypto-coin-select" name="coin_symbol" class="bp-select" <?= !$hasConfiguredCoins ? 'disabled' : '' ?>>
                  <?php if ($hasConfiguredCoins): ?>
                    <?php foreach ($prefundCryptoCoins as $c): ?>
                      <option value="<?= bp_e($c['symbol']) ?>"><?= bp_e(($c['name'] ?? $c['symbol']) . ' (' . $c['symbol'] . ')') ?></option>
                    <?php endforeach; ?>
                  <?php else: ?>
                    <option value="" disabled selected>No crypto rails configured</option>
                  <?php endif; ?>
                </select>
              </div>
            </div>
            <!-- Live Real-Time Rate & Wallet Credit Display -->
            <div id="bp-crypto-quote-card" class="bp-card-compact bp-mb-3" style="background:#090d16;border:1px solid #1e293b;border-radius:10px;padding:10px 12px;">
              <div class="bp-row-between" style="font-size:12px;margin-bottom:4px;">
                <span class="bp-subtle" style="display:inline-flex;align-items:center;gap:5px;">
                  <span class="bp-pulse-dot" style="width:6px;height:6px;"></span>
                  <span>Live Spot Rate:</span>
                </span>
                <strong class="bp-mono" id="bp-crypto-live-rate" style="color:#f8fafc;">1 <?= bp_e($hasConfiguredCoins ? $prefundCryptoCoins[0]['symbol'] : 'USDT') ?> = $1.00 USD</strong>
              </div>
              <div class="bp-row-between" style="font-size:12px;margin-bottom:4px;">
                <span class="bp-subtle">Exact Crypto to Send:</span>
                <strong class="bp-mono" id="bp-crypto-calc-pay" style="color:#38bdf8;"><?= $hasConfiguredCoins ? '--' : 'N/A' ?></strong>
              </div>
              <div class="bp-row-between" style="font-size:12px;margin-bottom:4px;">
                <span class="bp-subtle">You Get in Prefund Wallet:</span>
                <strong class="bp-mono" id="bp-crypto-calc-get" style="color:#10b981;font-size:13px;">$<?= number_format((float)($initialState['min_prefund_deposit'] ?? 1.00), 2) ?> USD</strong>
              </div>
              <div style="font-size:11px;color:#94a3b8;border-top:1px dashed #1e293b;padding-top:4px;margin-top:4px;">
                Rate is locked for 30 minutes once invoice is generated. Processed into wallet upon verification.
              </div>
            </div>
            <button type="submit" class="bp-btn bp-btn-secondary bp-btn-block" id="bp-btn-crypto-topup" <?= !$hasConfiguredCoins ? 'disabled style="opacity:0.5;cursor:not-allowed;"' : '' ?>>
              <span>Create Deposit Invoice</span>
              <?= Icons::svg('arrow-right', 15) ?>
            </button>
          </form>
          <div id="bp-crypto-topup-empty" class="bp-card-compact bp-mt-3 <?= $hasConfiguredCoins ? 'bp-hidden' : '' ?>" style="background:#0f172a;border:1px dashed #334155;border-radius:10px;padding:12px 14px;text-align:center;">
            <div class="bp-muted" style="font-size:12.5px;">No on-chain crypto treasury addresses are currently configured by the administrator.</div>
            <div class="bp-subtle bp-mt-1" style="font-size:11.5px;">Top up instantly using PayHub on the left, or configure treasury addresses in Admin Settings.</div>
          </div>
        </div>
      </div>

      <div class="bp-card">
        <div class="bp-row-between" style="margin-bottom:10px;">
          <h3 style="margin:0;font-size:15.5px;">Credit &amp; Fee Ledger</h3>
          <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-spa-tab="transactions">
            <span>View Full History</span>
            <?= Icons::svg('arrow-right', 14) ?>
          </button>
        </div>
        <div class="bp-table-wrap">
          <table class="bp-table">
            <thead><tr><th>Description</th><th>Source</th><th>Amount</th><th>Status</th><th>Time</th></tr></thead>
            <tbody id="bp-transactions-tbody"></tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- TRANSACTION HISTORY PANEL (MERCHANT) -->
    <section data-spa-panel="transactions" class="bp-hidden">
      <div class="bp-row-between bp-mb-4" style="flex-wrap:wrap;gap:12px;">
        <div>
          <h1 style="margin:0;font-size:21px;">Transaction History</h1>
          <div class="bp-muted" style="font-size:13.5px;">
            Full financial ledger of fee debits, prefund top-ups, referral bonuses, and custody payouts.
          </div>
        </div>
        <div class="bp-flex-gap">
          <a href="<?= bp_e(bp_url('api/transactions/export?format=csv')) ?>" class="bp-btn bp-btn-secondary bp-btn-sm" id="bp-btn-export-tx-csv" download>
            <?= Icons::svg('download', 14) ?><span>Export CSV</span>
          </a>
          <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" id="bp-btn-print-tx-statement">
            <?= Icons::svg('receipt', 14) ?><span>Print Statement</span>
          </button>
        </div>
      </div>

      <!-- Financial KPI Metrics -->
      <div class="bp-grid-4 bp-mb-4">
        <div class="bp-card bp-stat-card">
          <div class="bp-subtle" style="font-size:11.5px;font-weight:600;text-transform:uppercase;">Total Transactions</div>
          <div class="bp-stat-val bp-mono" id="bp-kpi-tx-count">0</div>
          <div class="bp-subtle" style="font-size:11px;">All recorded entries</div>
        </div>
        <div class="bp-card bp-stat-card">
          <div class="bp-subtle" style="font-size:11.5px;font-weight:600;text-transform:uppercase;">Total Credits</div>
          <div class="bp-stat-val bp-mono" style="color:#10b981;" id="bp-kpi-tx-credits">$0.00</div>
          <div class="bp-subtle" style="font-size:11px;">Top-ups &amp; rewards</div>
        </div>
        <div class="bp-card bp-stat-card">
          <div class="bp-subtle" style="font-size:11.5px;font-weight:600;text-transform:uppercase;">Total Debits</div>
          <div class="bp-stat-val bp-mono" style="color:#f43f5e;" id="bp-kpi-tx-debits">$0.00</div>
          <div class="bp-subtle" style="font-size:11px;">Gateway fees &amp; payouts</div>
        </div>
        <div class="bp-card bp-stat-card">
          <div class="bp-subtle" style="font-size:11.5px;font-weight:600;text-transform:uppercase;">Prefund Balance</div>
          <div class="bp-stat-val bp-mono" style="color:var(--bp-accent);" data-bind="prefund_balance">$<?= bp_e($initialState['prefund_balance']) ?></div>
          <div class="bp-subtle" style="font-size:11px;">Current fee credit</div>
        </div>
      </div>

      <!-- Filters & Search Toolbar -->
      <div class="bp-card bp-mb-4" style="padding:14px 16px;">
        <div class="bp-row-between" style="gap:12px;flex-wrap:wrap;">
          <div style="flex:1;min-width:220px;">
            <input type="text" id="bp-tx-search-input" class="bp-input" placeholder="Search reference, description, tx hash, or gateway..." style="width:100%;">
          </div>
          <div class="bp-flex-gap" style="flex-wrap:wrap;">
            <select id="bp-tx-type-filter" class="bp-select" style="min-width:140px;">
              <option value="">All Types</option>
              <option value="fee_debit">Fee Debits</option>
              <option value="prefund">Prefund Credits</option>
              <option value="referral">Referral Rewards</option>
              <option value="withdrawal">Payouts / Withdrawals</option>
              <option value="subaccount">Sub-account Cuts</option>
            </select>
            <select id="bp-tx-status-filter" class="bp-select" style="min-width:130px;">
              <option value="">All Statuses</option>
              <option value="confirmed">Confirmed</option>
              <option value="pending">Pending</option>
              <option value="failed">Failed</option>
            </select>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" id="bp-btn-tx-reset-filters">
              <?= Icons::svg('rotate-ccw', 14) ?><span>Reset</span>
            </button>
          </div>
        </div>
      </div>

      <!-- Transactions Ledger Table -->
      <div class="bp-card">
        <div class="bp-row-between bp-mb-2">
          <div class="bp-subtle" style="font-size:12px;">
            Showing <strong id="bp-tx-visible-count">0</strong> of <strong id="bp-tx-total-count">0</strong> transactions
          </div>
        </div>
        <div class="bp-table-wrap">
          <table class="bp-table" id="bp-tx-full-table">
            <thead>
              <tr>
                <th>Description &amp; Reference</th>
                <th>Category</th>
                <th>Gateway / Rail</th>
                <th>Amount (USD)</th>
                <th>Status</th>
                <th>Time (UTC)</th>
                <th style="text-align:right;">Details</th>
              </tr>
            </thead>
            <tbody id="bp-tx-history-tbody"></tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- 6. API & WEBHOOKS PANEL -->
    <section data-spa-panel="api" class="bp-hidden">
      <?= Guide::render('api') ?>
      <div class="bp-row-between bp-mb-4">
        <div>
          <h1 style="margin:0;font-size:21px;">API, Plugins &amp; Webhooks</h1>
          <div class="bp-muted" style="font-size:13.5px;">Integrate direct-to-wallet crypto payments on any website, CMS, billing system, or Telegram bot.</div>
        </div>
        <div class="bp-flex-gap">
          <a href="<?= bp_e(bp_url('api-docs')) ?>" class="bp-btn bp-btn-primary bp-btn-sm">
            <?= Icons::svg('book', 15) ?><span>Full API &amp; Plugin Docs</span>
          </a>
          <button type="button" id="bp-btn-regen-apikey" class="bp-btn bp-btn-ghost bp-btn-sm">
            <?= Icons::svg('refresh', 14) ?><span>Rotate Keys</span>
          </button>
        </div>
      </div>

      <div class="bp-card bp-mb-4">
        <p class="bp-muted" style="font-size:12.5px;margin:0 0 14px;">Keys are hidden behind step-up security. Confirm your PIN and one-time code to reveal them. Never share keys in public or screenshots.</p>
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:16px;flex-wrap:wrap;">
          <button id="bp-btn-reveal-api" type="button" class="bp-btn bp-btn-secondary bp-btn-sm"><?= Icons::svg('key', 15) ?><span>Verify &amp; Reveal Credentials</span></button>
          <button id="bp-btn-hide-api" type="button" class="bp-btn bp-btn-ghost bp-btn-sm bp-hidden"><?= Icons::svg('close', 14) ?><span>Hide Credentials</span></button>
          <span id="bp-api-timer" class="bp-badge bp-badge-warn bp-hidden" style="font-size:11.5px;padding:3px 8px;">Auto-masking in 60s</span>
        </div>
        <div class="bp-field">
          <label class="bp-label">Live Merchant API Key (<code class="bp-mono">Authorization: Bearer ...</code>)</label>
          <div style="display:flex;gap:8px;">
            <input id="bp-api-key-inp" type="password" readonly class="bp-input bp-mono" value="" placeholder="Verify to reveal">
            <button type="button" class="bp-btn bp-btn-secondary" data-copy-target="bp-api-key-inp">
              <?= Icons::svg('copy', 15) ?><span>Copy</span>
            </button>
          </div>
        </div>

        <div class="bp-field" style="margin-bottom:0;">
          <label class="bp-label">Webhook Signing Secret (<code class="bp-mono">X-BlockPayne-Signature</code> HMAC-SHA256)</label>
          <div style="display:flex;gap:8px;">
            <input id="bp-wh-sec-inp" type="password" readonly class="bp-input bp-mono" value="" placeholder="Verify to reveal">
            <button type="button" class="bp-btn bp-btn-secondary" data-copy-target="bp-wh-sec-inp">
              <?= Icons::svg('copy', 15) ?><span>Copy</span>
            </button>
          </div>
        </div>
      </div>

      <!-- Ready-to-Install Platform Plugins & SDKs -->
      <div class="bp-card bp-mb-4">
        <div class="bp-row-between bp-mb-2">
          <div>
            <h3 style="margin:0;font-size:15.5px;">Official Plugins, Bridges &amp; PHP SDK (1-Click Download)</h3>
            <div class="bp-subtle" style="font-size:12.5px;">Pre-configured with your gateway URL (<code class="bp-mono"><?= bp_e(rtrim(bp_abs_url(''), '/')) ?></code>).</div>
          </div>
          <a href="<?= bp_e(bp_url('api-docs#plugins')) ?>" style="color:#34d399;font-size:13px;font-weight:600;">Setup Guides &rarr;</a>
        </div>
        <div class="bp-grid-2" style="gap:10px;">
          <?php foreach (\App\Services\IntegrationKitService::catalog() as $kitItem): ?>
            <div class="bp-card-compact bp-row-between" style="gap:10px;">
              <div>
                <div style="font-weight:700;font-size:13.5px;"><?= bp_e($kitItem['name']) ?></div>
                <div class="bp-subtle" style="font-size:11.5px;"><?= bp_e($kitItem['category']) ?></div>
              </div>
              <a href="<?= bp_e(bp_url('integrations/download/' . $kitItem['slug'])) ?>" class="bp-btn bp-btn-secondary bp-btn-sm">
                <?= Icons::svg('download', 14) ?><span>.zip</span>
              </a>
            </div>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- Quick Multi-Language Snippet Switcher right inside Dashboard -->
      <div class="bp-card">
        <div class="bp-row-between bp-mb-2">
          <h3 style="margin:0;font-size:15.5px;">Quick Integration Snippet</h3>
          <a href="<?= bp_e(bp_url('api-docs#webhooks')) ?>" style="color:#34d399;font-size:13px;font-weight:600;">Webhook Verification Guide &rarr;</a>
        </div>

        <div class="bp-code-tabs" data-code-group="dash-api">
          <div class="bp-code-tabbar" role="tablist">
            <button type="button" class="bp-code-tab active" data-lang="d-php">PHP</button>
            <button type="button" class="bp-code-tab" data-lang="d-node">Node.js</button>
            <button type="button" class="bp-code-tab" data-lang="d-python">Python</button>
            <button type="button" class="bp-code-tab" data-lang="d-curl">cURL</button>
          </div>

          <div class="bp-code-pane" data-pane="d-php">
            <div class="bp-code-header">
              <span>Create Invoice (PHP cURL)</span>
              <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
            </div>
            <pre class="bp-code-pre"><code>&lt;?php
$ch = curl_init('<?= bp_e($apiCreateEndpoint) ?>');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => json_encode([
        'amount'        => 49.99,
        'fiat_currency' => 'USD',
        'currency'      => 'BTC',
        'order_id'      => 'ORD-1001',
        'redirect_url'  => 'https://yourwebsite.com/thank-you',
    ]),
    CURLOPT_HTTPHEADER     => [
        'Authorization: Bearer <?= bp_e($liveApiKey) ?>',
        'Content-Type: application/json',
    ],
]);
$res = json_decode((string) curl_exec($ch), true);
header('Location: ' . $res['checkout_url']);</code></pre>
          </div>

          <div class="bp-code-pane bp-hidden" data-pane="d-node">
            <div class="bp-code-header">
              <span>Create Invoice (Node.js / Fetch)</span>
              <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
            </div>
            <pre class="bp-code-pre"><code>const res = await fetch('<?= bp_e($apiCreateEndpoint) ?>', {
  method: 'POST',
  headers: {
    'Authorization': 'Bearer <?= bp_e($liveApiKey) ?>',
    'Content-Type': 'application/json'
  },
  body: JSON.stringify({
    amount: 49.99,
    fiat_currency: 'USD',
    currency: 'USDT-TRC20',
    order_id: 'ORD-1001'
  })
});
const { checkout_url } = await res.json();</code></pre>
          </div>

          <div class="bp-code-pane bp-hidden" data-pane="d-python">
            <div class="bp-code-header">
              <span>Create Invoice (Python requests)</span>
              <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
            </div>
            <pre class="bp-code-pre"><code>import requests

res = requests.post(
    "<?= bp_e($apiCreateEndpoint) ?>",
    headers={"Authorization": "Bearer <?= bp_e($liveApiKey) ?>"},
    json={"amount": 49.99, "fiat_currency": "USD", "currency": "BTC", "order_id": "ORD-1001"},
    timeout=15,
).json()
print(res["checkout_url"])</code></pre>
          </div>

          <div class="bp-code-pane bp-hidden" data-pane="d-curl">
            <div class="bp-code-header">
              <span>Create Invoice (cURL)</span>
              <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-copy-code><?= Icons::svg('copy', 14) ?><span>Copy</span></button>
            </div>
            <pre class="bp-code-pre"><code>curl -X POST "<?= bp_e($apiCreateEndpoint) ?>" \
  -H "Authorization: Bearer <?= bp_e($liveApiKey) ?>" \
  -H "Content-Type: application/json" \
  -d '{"amount": 49.99, "fiat_currency": "USD", "currency": "BTC", "order_id": "ORD-1001"}'</code></pre>
          </div>
        </div>
      </div>
    </section>

    <!-- 6b. PROCESSED PROVIDER RAIL (Custody) -->
    <section data-spa-panel="provider" class="bp-hidden">
      <?= Guide::render('provider') ?>
      <?php $prov = $initialState['provider'] ?? []; $pAcct = $prov['account'] ?? []; $pRails = $prov['rails'] ?? []; ?>
      <div class="bp-row-between bp-mb-4">
        <div>
          <h1 style="margin:0;font-size:21px;">Custody Processed Checkout</h1>
          <div class="bp-muted" style="font-size:13.5px;">
            A second, opt-in rail for buyers who prefer a managed custody provider. Your direct-to-wallet invoices keep working unchanged.
          </div>
        </div>
        <span class="bp-badge <?= !empty($pRails['nowpayments']) ? 'bp-badge-success' : 'bp-badge-neutral' ?>">
          <?= !empty($pRails['nowpayments']) ? 'Enabled for new invoices' : 'Not enabled' ?>
        </span>
      </div>

      <div class="bp-card bp-mb-4" role="note">
        <strong style="font-size:13.5px;">Zero Platform Custody Across Both Rails: How the two rails differ</strong>
        <div class="bp-grid-2 bp-mt-2" style="gap:10px;">
          <div class="bp-card-compact">
            <div class="bp-badge bp-badge-neutral bp-mb-2">Direct wallet (100% Non-Custodial)</div>
            <p class="bp-muted" style="font-size:12.5px;margin:0;">
              Buyers pay an address your wallet controls on-chain. BLOCKPAYNE holds no keys and no merchant or customer balance.
            </p>
          </div>
          <div class="bp-card-compact">
            <div class="bp-badge bp-badge-info bp-mb-2">Custody processed (NOWPayments BYOK)</div>
            <p class="bp-muted" style="font-size:12.5px;margin:0;">
              Connect your own external NOWPayments merchant account. Customer payments settle directly into your own external NOWPayments account or payout wallet. <strong>BLOCKPAYNE holds 0% customer funds.</strong>
            </p>
          </div>
        </div>
      </div>

      <form id="bp-form-provider" class="bp-card bp-mb-4">
        <h3 style="margin:0 0 6px;font-size:15.5px;">Connect your approved Custody provider account</h3>
        <p class="bp-subtle" style="font-size:12px;margin:0 0 14px;">
          BLOCKPAYNE stores these server-side, sealed with the site's private key, and never shows them again.
          Never paste a master key into a plugin, a browser field on someone else's site, or a support chat.
        </p>
        <div class="bp-grid-2">
          <div class="bp-field">
            <label class="bp-label">Account API key</label>
            <input type="password" name="provider_api_key" class="bp-input bp-mono" autocomplete="off"
                   placeholder="<?= !empty($pAcct['has_credential']) ? 'Stored — enter a new key to rotate' : 'x-api-key from your Custody provider dashboard' ?>">
          </div>
          <div class="bp-field">
            <label class="bp-label">IPN secret</label>
            <input type="password" name="provider_ipn_secret" class="bp-input bp-mono" autocomplete="off"
                   placeholder="<?= !empty($pAcct['has_ipn_secret']) ? 'Stored — enter a new secret to rotate' : 'IPN secret from account settings' ?>">
          </div>
        </div>
        <div class="bp-grid-2">
          <div class="bp-field">
            <label class="bp-label">Outcome wallet (optional)</label>
            <input type="text" name="provider_payout_address" class="bp-input bp-mono"
                   value="<?= bp_e((string) ($pAcct['payout_address'] ?? '')) ?>"
                   placeholder="Address Custody provider should settle this account to">
          </div>
          <div class="bp-field">
            <label class="bp-label">Enabled Custody Assets</label>
            <div class="bp-subtle" style="font-size:11.5px;margin-bottom:8px;">Choose which cryptocurrencies customers can pay with on your connected NOWPayments rail:</div>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:8px;padding-top:4px;">
              <?php
                $supportedCustody = \App\Services\Providers\NowPaymentsClient::supportedSymbols();
                $curAllowed = !empty($pAcct['allowed_assets']) ? (array) $pAcct['allowed_assets'] : ['BTC', 'USDT-TRC20'];
                $curAllowedMap = [];
                foreach ($curAllowed as $ca) {
                    $cSym = \App\Services\Providers\NowPaymentsClient::canonicalSymbolFor((string) $ca);
                    if ($cSym !== null) { $curAllowedMap[$cSym] = true; }
                }
                foreach ($supportedCustody as $code => $meta):
                  $isChecked = isset($curAllowedMap[$code]);
              ?>
                <label style="display:flex;align-items:center;gap:8px;font-size:12.5px;padding:7px 10px;background:rgba(255,255,255,0.03);border:1px solid var(--bp-border);border-radius:8px;cursor:pointer;">
                  <input type="checkbox" name="provider_assets[]" value="<?= bp_e($code) ?>" <?= $isChecked ? 'checked' : '' ?>>
                  <span style="display:flex;align-items:center;gap:6px;min-width:0;overflow:hidden;">
                    <?= Icons::cryptoLogo($code, 16) ?>
                    <strong style="font-size:12px;"><?= bp_e($code) ?></strong>
                    <span class="bp-subtle" style="font-size:11px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">(<?= bp_e($meta['name']) ?>)</span>
                  </span>
                </label>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
        <div class="bp-field bp-mb-3">
          <label style="display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;">
            <input type="checkbox" name="provider_activate_now" value="1" checked>
            <span><strong>Activate &amp; enroll in pilot immediately:</strong> Securely activate your account and automatically add your merchant ID to the admin pilot allowlist upon saving.</span>
          </label>
        </div>
        <div class="bp-flex-gap">
          <button type="submit" class="bp-btn bp-btn-primary bp-btn-sm">
            <?= Icons::svg('shield', 15) ?><span>Save provider connection</span>
          </button>
          <?php if (!empty($pAcct['configured'])): ?>
            <button type="button" id="bp-btn-provider-revoke" class="bp-btn bp-btn-ghost bp-btn-sm">Revoke connection</button>
          <?php endif; ?>
        </div>
      </form>

      <div class="bp-card bp-mb-4">
        <h3 style="margin:0 0 10px;font-size:15.5px;">Connection status</h3>
        <div class="bp-grid-3">
          <div><div class="bp-subtle" style="font-size:11.5px;">Lifecycle</div><div style="font-weight:700;"><?= bp_e((string) ($pAcct['status'] ?? 'unconfigured')) ?></div></div>
          <div><div class="bp-subtle" style="font-size:11.5px;">Account ownership</div><div style="font-weight:700;"><?= bp_e((string) ($pAcct['ownership'] ?? 'merchant_owned')) ?></div></div>
          <div><div class="bp-subtle" style="font-size:11.5px;">Health</div><div style="font-weight:700;"><?= bp_e((string) ($pAcct['health'] ?? 'unknown')) ?></div></div>
        </div>
        <div class="bp-card-compact bp-mt-4">
          <div class="bp-subtle" style="font-size:12px;">
            IPN callback URL: <code class="bp-mono"><?= bp_e(bp_abs_url('api/webhooks/nowpayments')) ?></code><br>
            Pilot eligibility: <strong><?= !empty($prov['pilot_eligible']) ? 'approved by the administrator (enrolled in allowlist)' : 'not yet approved' ?></strong><br>
            Custody rail fee: <strong><?= bp_e(number_format((float)($initialState['custody_fee_percent'] ?? '0.60'), 2)) ?>%</strong> (Billed from your USD Prefund balance upon confirmation)
          </div>
          <?php if (!empty($pAcct['last_error'])): ?>
            <div class="bp-muted bp-mt-2" style="font-size:12px;color:#fca5a5;">Last provider error: <?= bp_e((string) $pAcct['last_error']) ?></div>
          <?php endif; ?>
        </div>
        <?php if (!empty($pAcct['has_credential']) && (empty($prov['pilot_eligible']) || ($pAcct['status'] ?? '') !== 'active')): ?>
          <div class="bp-card-compact bp-mt-3 bp-row-between" style="background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.35);padding:12px 16px;">
            <div>
              <div style="font-weight:700;color:var(--bp-text);font-size:13px;">Ready for Activation</div>
              <div class="bp-subtle" style="font-size:11.5px;">Click to securely activate this connection and automatically add your merchant account to the admin pilot allowlist.</div>
            </div>
            <button type="button" id="bp-btn-provider-activate" class="bp-btn bp-btn-primary bp-btn-sm" style="background:#059669;border-color:#059669;">
              <?= Icons::svg('check-circle', 14) ?><span>Confirm &amp; Activate Now</span>
            </button>
          </div>
        <?php elseif (!empty($prov['pilot_eligible']) && ($pAcct['status'] ?? '') === 'active'): ?>
          <div class="bp-card-compact bp-mt-3" style="background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.35);padding:12px 16px;display:flex;align-items:center;gap:10px;">
            <span style="color:#10b981;display:flex;"><?= Icons::svg('check-circle', 20) ?></span>
            <div>
              <div style="font-weight:700;color:#047857;font-size:13px;">Active &amp; Enrolled in Admin Pilot Allowlist</div>
              <div class="bp-subtle" style="font-size:11.5px;">Your merchant account is securely activated and enrolled in the pilot allowlist. Processed Custody invoices can be generated.</div>
            </div>
          </div>
        <?php endif; ?>
      </div>

      <div class="bp-card">
        <h3 style="margin:0 0 10px;font-size:15.5px;">Merchant notification outbox</h3>
        <?php $entries = (array) ($prov['outbox_recent'] ?? []); ?>
        <?php if ($entries === []): ?>
          <p class="bp-muted" style="font-size:12.5px;margin:0;">No provider notifications yet. Settlement events are delivered to your webhook URL and retried automatically.</p>
        <?php else: ?>
          <div class="bp-table-wrap">
            <table class="bp-table">
              <thead><tr><th>Event</th><th>Invoice row</th><th>Status</th><th>Attempts</th><th>Last error</th></tr></thead>
              <tbody>
              <?php foreach ($entries as $e): ?>
                <tr>
                  <td class="bp-mono" style="font-size:12px;"><?= bp_e((string) $e['event']) ?></td>
                  <td><?= (int) $e['invoice_id'] ?></td>
                  <td><span class="bp-badge <?= $e['status'] === 'delivered' ? 'bp-badge-success' : ($e['status'] === 'failed' ? 'bp-badge-danger' : 'bp-badge-warn') ?>"><?= bp_e((string) $e['status']) ?></span></td>
                  <td><?= (int) $e['attempts'] ?></td>
                  <td class="bp-subtle" style="font-size:11.5px;"><?= bp_e((string) $e['last_error']) ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </section>

    <!-- 6c. REFER & EARN PANEL -->
    <section data-spa-panel="referral" class="bp-hidden">
      <?= Guide::render('referral') ?>
      <div class="bp-row-between bp-mb-4">
        <div>
          <h1 style="margin:0;font-size:21px;">Refer &amp; Earn Program</h1>
          <div class="bp-muted" style="font-size:13.5px;">Invite fellow merchants and developers. Both you and your invited friend earn $5.00 wallet coin!</div>
        </div>
        <div>
          <span class="bp-badge bp-badge-success" style="font-size:13px;padding:6px 12px;">$5.00 Reward / Referral</span>
        </div>
      </div>

      <div class="bp-card bp-mb-4" style="border:1px solid rgba(16,185,129,0.3);">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:16px;">
          <div style="max-width:540px;">
            <div class="bp-badge bp-badge-success bp-mb-2">Dual $5.00 Incentive</div>
            <h2 style="margin:4px 0 8px;font-size:19px;">Share Your Unique Merchant Invitation Link</h2>
            <p style="margin:0;color:var(--bp-muted);font-size:13.5px;line-height:1.6;">
              When a new merchant registers with your referral code or link, you both receive <strong>$5.00</strong> in referral wallet coin. You can convert your rewards anytime into USD gateway fee credit!
            </p>
          </div>
          <div class="bp-card-compact" style="background:var(--bp-card-bg);border:1px solid var(--bp-border);padding:16px 20px;text-align:center;min-width:200px;">
            <div class="bp-subtle" style="font-size:12px;margin-bottom:4px;">Your Referral Code</div>
            <div class="bp-mono" style="font-size:22px;font-weight:800;color:var(--bp-accent);letter-spacing:0.05em;" id="bp-ref-code-display"><?= bp_e((string)($initialState['referrals']['code'] ?? 'BLOCKPAYNE')) ?></div>
          </div>
        </div>

        <div style="margin-top:20px;">
          <label class="bp-label" style="font-weight:600;">Your Dedicated Referral URL</label>
          <div style="display:flex;gap:8px;">
        <div style="margin-top:20px;">
          <div class="bp-row-between" style="margin-bottom:6px;">
            <label class="bp-label" style="font-weight:600;margin:0;">Your Dedicated Referral URL</label>
            <a href="<?= bp_e(bp_url('referral')) ?>" target="_blank" style="font-size:12.5px;color:var(--bp-accent);font-weight:600;text-decoration:underline;">View Referral Program Page &amp; System Diagram &rarr;</a>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <input id="bp-ref-url-inp" type="text" readonly class="bp-input bp-mono" value="<?= bp_e((string)($initialState['referrals']['link'] ?? '')) ?>" style="background:var(--bp-bg);flex:1;min-width:240px;">
            <button type="button" class="bp-btn bp-btn-primary" id="bp-btn-copy-ref-link" data-copy-target="bp-ref-url-inp">
              <?= Icons::svg('copy', 15) ?><span>Copy Referral Link</span>
            </button>
          </div>
          <!-- Quick Social Share Links -->
          <?php $refUrlEncoded = rawurlencode((string)($initialState['referrals']['link'] ?? '')); $refShareMsg = rawurlencode('Accept crypto payments with 0% platform custody on BlockPayne! Sign up with my link to claim $5.00 in welcome fee credits:'); ?>
          <div style="display:flex;align-items:center;gap:10px;margin-top:14px;flex-wrap:wrap;">
            <span style="font-size:12px;color:var(--bp-muted);font-weight:600;margin-right:2px;">Share link:</span>
            <a id="bp-ref-share-tw" href="https://twitter.com/intent/tweet?text=<?= $refShareMsg ?>&url=<?= $refUrlEncoded ?>" target="_blank" rel="noopener noreferrer" class="bp-social-share-btn" title="Share on X / Twitter" aria-label="Share on X / Twitter" style="width:34px;height:34px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;background:#000000;color:#ffffff;border:1px solid rgba(255,255,255,0.18);box-shadow:0 2px 6px rgba(0,0,0,0.2);text-decoration:none;">
              <?= Icons::svg('twitter', 16) ?>
            </a>
            <a id="bp-ref-share-tg" href="https://t.me/share/url?url=<?= $refUrlEncoded ?>&text=<?= $refShareMsg ?>" target="_blank" rel="noopener noreferrer" class="bp-social-share-btn" title="Share on Telegram" aria-label="Share on Telegram" style="width:34px;height:34px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;background:#229ed9;color:#ffffff;box-shadow:0 2px 6px rgba(34,158,217,0.3);text-decoration:none;">
              <?= Icons::svg('telegram', 16) ?>
            </a>
            <a id="bp-ref-share-wa" href="https://api.whatsapp.com/send?text=<?= $refShareMsg ?>%20<?= $refUrlEncoded ?>" target="_blank" rel="noopener noreferrer" class="bp-social-share-btn" title="Share on WhatsApp" aria-label="Share on WhatsApp" style="width:34px;height:34px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;background:#25d366;color:#ffffff;box-shadow:0 2px 6px rgba(37,211,102,0.3);text-decoration:none;">
              <?= Icons::svg('whatsapp', 16) ?>
            </a>
            <a id="bp-ref-share-li" href="https://www.linkedin.com/sharing/share-offsite/?url=<?= $refUrlEncoded ?>" target="_blank" rel="noopener noreferrer" class="bp-social-share-btn" title="Share on LinkedIn" aria-label="Share on LinkedIn" style="width:34px;height:34px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;background:#0a66c2;color:#ffffff;box-shadow:0 2px 6px rgba(10,102,194,0.3);text-decoration:none;">
              <?= Icons::svg('linkedin', 16) ?>
            </a>
            <a id="bp-ref-share-fb" href="https://www.facebook.com/sharer/sharer.php?u=<?= $refUrlEncoded ?>" target="_blank" rel="noopener noreferrer" class="bp-social-share-btn" title="Share on Facebook" aria-label="Share on Facebook" style="width:34px;height:34px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;background:#1877f2;color:#ffffff;box-shadow:0 2px 6px rgba(24,119,242,0.3);text-decoration:none;">
              <?= Icons::svg('facebook', 16) ?>
            </a>
          </div>
        </div>
      </div>

      <!-- Referral Metrics Grid -->
      <div class="bp-grid-4 bp-mb-4">
        <div class="bp-card-compact">
          <div class="bp-subtle" style="font-size:12px;">Total Referred Friends</div>
          <div class="bp-kpi-val" id="bp-ref-count"><?= (int)($initialState['referrals']['total_referred'] ?? 0) ?></div>
        </div>
        <div class="bp-card-compact">
          <div class="bp-subtle" style="font-size:12px;">Available to Convert</div>
          <div class="bp-kpi-val" style="color:#10b981;" id="bp-ref-available">$<?= bp_e((string)($initialState['referrals']['available_usd'] ?? '0.00')) ?></div>
        </div>
        <div class="bp-card-compact">
          <div class="bp-subtle" style="font-size:12px;">Pending Qualification</div>
          <div class="bp-kpi-val" style="color:#f59e0b;" id="bp-ref-pending">$<?= bp_e((string)($initialState['referrals']['pending_usd'] ?? '0.00')) ?></div>
        </div>
        <div class="bp-card-compact">
          <div class="bp-subtle" style="font-size:12px;">Converted to Fee Credit</div>
          <div class="bp-kpi-val" id="bp-ref-converted">$<?= bp_e((string)($initialState['referrals']['converted_usd'] ?? '0.00')) ?></div>
        </div>
      </div>

      <!-- Website Promotional Ads & Embed Code Generator (4 Designs) -->
      <div class="bp-card bp-mb-4">
        <div class="bp-row-between bp-mb-3" style="flex-wrap:wrap;gap:10px;">
          <div>
            <div class="bp-badge bp-badge-info bp-mb-1">Embeddable Banners &amp; Widgets</div>
            <h3 style="margin:4px 0 2px;font-size:18px;">Website Ad Banners &amp; Embed Code Generator</h3>
            <p class="bp-muted" style="margin:0;font-size:13px;">Paste these 4 conversion-tested ad designs on your website, blog, or store. Any visitor who clicks and registers will automatically be attributed to your account, earning you $5.00!</p>
          </div>
        </div>

        <?php $adDesigns = (array)($initialState['referrals']['ad_banners'] ?? \App\Services\ReferralService::adBanners((string)($initialState['referrals']['code'] ?? 'BLOCKPAYNE'))); ?>

        <!-- Ad Design Selector Buttons -->
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;border-bottom:1px solid var(--bp-border);padding-bottom:12px;" role="tablist">
          <?php foreach ($adDesigns as $idx => $ad): ?>
            <button type="button" class="bp-btn bp-btn-sm <?= $idx === 0 ? 'bp-btn-primary' : 'bp-btn-secondary' ?> bp-ad-design-btn" data-ad-idx="<?= $idx ?>" style="font-size:12.5px;">
              <span><?= bp_e((string)$ad['name']) ?></span>
            </button>
          <?php endforeach; ?>
        </div>

        <!-- Ad Preview Container -->
        <div style="background:var(--bp-bg);border:1.5px dashed var(--bp-border);border-radius:14px;padding:24px 16px;display:flex;align-items:center;justify-content:center;min-height:160px;margin-bottom:18px;overflow-x:auto;" id="bp-ad-preview-wrap">
          <div id="bp-ad-preview-inner" style="max-width:100%;display:flex;justify-content:center;">
            <?= (string)($adDesigns[0]['html'] ?? '') ?>
          </div>
        </div>

        <!-- Embed Code Format Tabs & Snippet Box -->
        <div>
          <div class="bp-row-between" style="margin-bottom:8px;flex-wrap:wrap;gap:8px;">
            <div style="display:flex;gap:6px;">
              <button type="button" class="bp-btn bp-btn-sm bp-btn-secondary bp-ad-fmt-btn active" data-ad-fmt="html" style="font-size:12px;font-weight:700;">Responsive HTML</button>
              <button type="button" class="bp-btn bp-btn-sm bp-btn-secondary bp-ad-fmt-btn" data-ad-fmt="iframe" style="font-size:12px;">iFrame Embed</button>
              <button type="button" class="bp-btn bp-btn-sm bp-btn-secondary bp-ad-fmt-btn" data-ad-fmt="script" style="font-size:12px;">Drop-in Script</button>
            </div>
            <div style="display:flex;gap:8px;">
              <a id="bp-ad-standalone-link" href="<?= bp_e(bp_url('referral/ad?design=1&ref=' . rawurlencode((string)($initialState['referrals']['code'] ?? '')))) ?>" target="_blank" class="bp-btn bp-btn-ghost bp-btn-sm" style="font-size:12px;">
                <?= Icons::svg('maximize', 13) ?><span>Test Standalone</span>
              </a>
              <button type="button" class="bp-btn bp-btn-primary bp-btn-sm" id="bp-btn-copy-ad-code">
                <?= Icons::svg('copy', 13) ?><span id="bp-copy-ad-code-label">Copy Embed Code</span>
              </button>
            </div>
          </div>
          <textarea id="bp-ad-code-snippet" class="bp-textarea bp-mono" readonly rows="3" style="font-size:11.8px;background:var(--bp-surface);"><?= bp_e((string)($adDesigns[0]['html'] ?? '')) ?></textarea>
        </div>
      </div>

      <!-- Conversion Action Card -->
      <div class="bp-card bp-mb-4">
        <div class="bp-row-between" style="flex-wrap:wrap;gap:12px;">
          <div>
            <h3 style="margin:0 0 4px;font-size:16px;">Convert Referral Coin to Fee Credit</h3>
            <p class="bp-muted" style="margin:0;font-size:13px;">Transfer your earned referral balance straight into your USD prefund fee balance to offset checkout fees.</p>
          </div>
          <button type="button" class="bp-btn bp-btn-primary" id="bp-btn-convert-referral">
            <?= Icons::svg('zap', 15) ?><span>Convert All Available Rewards</span>
          </button>
        </div>
      </div>

      <!-- Referral Ledger Table -->
      <div class="bp-card">
        <h3 style="margin:0 0 12px;font-size:16px;">Referral Activity Ledger</h3>
        <div class="bp-table-wrap">
          <table class="bp-table">
            <thead>
              <tr>
                <th>Referred Merchant</th>
                <th>Reward</th>
                <th>Progress &amp; Volume</th>
                <th>Status</th>
                <th>Attribution Date</th>
              </tr>
            </thead>
            <tbody id="bp-referrals-tbody">
              <?php $refList = (array)($initialState['referrals']['recent'] ?? []); ?>
              <?php if ($refList === []): ?>
                <tr><td colspan="5" class="bp-subtle" style="text-align:center;padding:24px;">No referrals yet. Share your referral link above to start earning $5.00 rewards!</td></tr>
              <?php else: ?>
                <?php foreach ($refList as $rf): ?>
                  <?php
                  $badgeCls = match ($rf['status']) {
                      'converted' => 'bp-badge-info',
                      'available' => 'bp-badge-success',
                      'flagged'   => 'bp-badge-danger',
                      default     => 'bp-badge-warning',
                  };
                  ?>
                  <tr>
                    <td><strong><?= bp_e((string)$rf['referee_name']) ?></strong></td>
                    <td class="bp-mono" style="color:#10b981;font-weight:700;">+$<?= bp_e((string)$rf['reward_amount']) ?></td>
                    <td style="font-size:12.5px;color:var(--bp-text);"><?= bp_e((string)($rf['progress_text'] ?? 'Pending')) ?></td>
                    <td><span class="bp-badge <?= $badgeCls ?>"><?= bp_e(ucfirst((string)$rf['status'])) ?></span></td>
                    <td class="bp-subtle" style="font-size:12px;"><?= bp_e((string)$rf['created_at']) ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- COMPANIES & BRANCHES PANEL (Multi-Company Sub-Accounts) -->
    <section data-spa-panel="companies" class="bp-hidden">
      <div class="bp-row-between bp-mb-4">
        <div>
          <h1 style="margin:0 0 6px;font-size:21px;">Companies &amp; Branches</h1>
          <p class="bp-subtle" style="font-size:13px;margin:0;">
            Manage separate companies under your master account with isolated wallets, invoices, and separate KYC/KYB. Set automatic revenue share cuts credited to your main balance.
          </p>
        </div>
        <?php if (empty($initialState['user']['parent_user_id'])): ?>
          <button type="button" class="bp-btn bp-btn-primary" data-open-modal="bp-modal-new-company">
            <?= Icons::svg('plus', 16) ?><span>New Company</span>
          </button>
        <?php else: ?>
          <a href="<?= bp_e(bp_url('dashboard?switch_company=0')) ?>" class="bp-btn bp-btn-secondary">
            <?= Icons::svg('chevron-up', 14) ?><span>Return to Master Account</span>
          </a>
        <?php endif; ?>
      </div>

      <!-- KPI Summary Cards -->
      <div class="bp-grid-4 bp-mb-4">
        <div class="bp-card-compact">
          <div class="bp-subtle" style="font-size:12px;">Active Sub-Accounts</div>
          <div class="bp-kpi-val"><?= (int) ($initialState['companies']['kpis']['total_companies'] ?? 0) ?></div>
        </div>
        <div class="bp-card-compact">
          <div class="bp-subtle" style="font-size:12px;">Sub-Account Volume</div>
          <div class="bp-kpi-val" style="color:var(--bp-text);">$<?= bp_e($initialState['companies']['kpis']['total_volume_usd'] ?? '0.00') ?></div>
        </div>
        <div class="bp-card-compact">
          <div class="bp-subtle" style="font-size:12px;">Revenue Cuts Credited</div>
          <div class="bp-kpi-val" style="color:var(--bp-accent);">$<?= bp_e($initialState['companies']['kpis']['total_cuts_earned'] ?? '0.00') ?></div>
        </div>
        <div class="bp-card-compact">
          <div class="bp-subtle" style="font-size:12px;">Master Login Authority</div>
          <div style="font-size:13px;font-weight:600;margin-top:6px;">
            <span class="bp-badge bp-badge-success">Sole Login Account</span>
          </div>
        </div>
      </div>

      <!-- Master Company Card -->
      <div class="bp-card bp-mb-4" style="border-left:4px solid var(--bp-accent);">
        <div class="bp-row-between">
          <div>
            <div style="display:flex;align-items:center;gap:8px;">
              <h3 style="margin:0;font-size:16px;"><?= bp_e($initialState['companies']['master_account']['name'] ?? $initialState['user']['name']) ?></h3>
              <span class="bp-badge bp-badge-neutral" style="font-size:10px;padding:2px 6px;">Primary Master Account</span>
            </div>
            <div class="bp-subtle" style="font-size:12px;margin-top:4px;">
              Master Email: <strong><?= bp_e($initialState['companies']['master_account']['email'] ?? $initialState['user']['email']) ?></strong> &middot; Direct Login Authority
            </div>
          </div>
          <?php if (!empty($initialState['user']['parent_user_id'])): ?>
            <a href="<?= bp_e(bp_url('dashboard?switch_company=0')) ?>" class="bp-btn bp-btn-secondary bp-btn-sm">
              <?= Icons::svg('corner-up-left', 13) ?><span>Switch to Master</span>
            </a>
          <?php else: ?>
            <span class="bp-badge bp-badge-success" style="font-size:11px;padding:3px 8px;">Active Context</span>
          <?php endif; ?>
        </div>
      </div>

      <!-- Companies List Table -->
      <div class="bp-card">
        <div class="bp-row-between bp-mb-3">
          <h2 style="margin:0;font-size:16px;">Registered Sub-Account Companies</h2>
          <span class="bp-subtle" style="font-size:12px;">Each company requires separate KYC/KYB before live checkouts</span>
        </div>
        <div class="bp-table-wrap">
          <table class="bp-table">
            <thead>
              <tr>
                <th>Company Name</th>
                <th>Contact Email</th>
                <th>KYC / KYB Status</th>
                <th>Cut to Main</th>
                <th>Settlement</th>
                <th>Total Volume</th>
                <th>Cuts Paid</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php $subComps = $initialState['companies']['companies'] ?? []; ?>
              <?php if (empty($subComps)): ?>
                <tr>
                  <td colspan="8" class="bp-muted" style="text-align:center;padding:28px;">
                    No company sub-accounts created yet. Click <strong>+ New Company</strong> to create your first sub-account with an automatic revenue cut.
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($subComps as $sc): ?>
                  <tr>
                    <td>
                      <strong><?= bp_e($sc['company_name']) ?></strong>
                      <?php if ($sc['is_current']): ?>
                        <span class="bp-badge bp-badge-info" style="font-size:9.5px;margin-left:6px;">Viewing</span>
                      <?php endif; ?>
                    </td>
                    <td class="bp-mono" style="font-size:12px;"><?= bp_e($sc['email']) ?></td>
                    <td>
                      <?php if ($sc['kyc_approved']): ?>
                        <span class="bp-badge bp-badge-success" style="font-size:11px;padding:2px 7px;">Approved</span>
                      <?php elseif ($sc['kyc_status'] === 'pending'): ?>
                        <span class="bp-badge bp-badge-warn" style="font-size:11px;padding:2px 7px;">Under Review</span>
                      <?php else: ?>
                        <span class="bp-badge bp-badge-neutral" style="font-size:11px;padding:2px 7px;">Needs KYC/KYB</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <strong style="color:var(--bp-accent);"><?= bp_e($sc['parent_cut_percent']) ?>%</strong>
                    </td>
                    <td style="font-size:12px;text-transform:capitalize;"><?= bp_e(str_replace('_', ' ', $sc['parent_cut_mode'])) ?></td>
                    <td>$<?= bp_e($sc['total_volume_usd']) ?></td>
                    <td style="color:var(--bp-accent);">$<?= bp_e($sc['total_cuts_paid_usd']) ?></td>
                    <td>
                      <div class="bp-flex-gap" style="gap:6px;">
                        <?php if ($sc['is_current']): ?>
                          <span class="bp-badge bp-badge-neutral" style="font-size:11px;padding:3px 7px;">Active</span>
                        <?php elseif ($sc['kyc_approved']): ?>
                          <a href="<?= bp_e(bp_url('dashboard?switch_company=' . $sc['id'])) ?>" class="bp-btn bp-btn-secondary bp-btn-sm" style="font-size:11.5px;padding:3px 8px;">
                            Switch
                          </a>
                        <?php else: ?>
                          <button type="button" class="bp-btn bp-btn-primary bp-btn-sm" style="font-size:11.5px;padding:3px 8px;" onclick="BP.openCompanyKycModal(<?= htmlspecialchars(json_encode($sc), ENT_QUOTES, 'UTF-8') ?>)">
                            Complete KYC/KYB
                          </button>
                        <?php endif; ?>
                        <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" style="font-size:11.5px;padding:3px 8px;" onclick="BP.openEditCompanyModal(<?= htmlspecialchars(json_encode($sc), ENT_QUOTES, 'UTF-8') ?>)">
                          Edit Cut
                        </button>
                        <button type="button" class="bp-btn bp-btn-danger bp-btn-sm" style="font-size:11.5px;padding:3px 8px;background:rgba(239,68,68,0.12);color:#ef4444;border:1px solid rgba(239,68,68,0.3);" onclick="BP.openTerminateCompanyModal(<?= htmlspecialchars(json_encode($sc), ENT_QUOTES, 'UTF-8') ?>)" title="Permanently terminate this sub-account">
                          <?= Icons::svg('trash', 12) ?><span>Terminate</span>
                        </button>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </section>

    <!-- 7. PERSONAL SETTINGS PANEL -->
    <section data-spa-panel="settings" class="bp-hidden">
      <?= Guide::render('settings') ?>
      <h1 style="margin:0 0 14px;font-size:21px;">Account Settings</h1>
      <div class="bp-card" style="max-width:560px;">
        <form id="bp-form-profile">
          <div class="bp-field">
            <label class="bp-label">Merchant / Store Name</label>
            <input type="text" name="name" class="bp-input" value="<?= bp_e($user['name']) ?>" required>
          </div>

          <div class="bp-field">
            <label class="bp-label">Default Webhook Callback URL</label>
            <input type="url" name="callback_url" class="bp-input bp-mono" value="<?= bp_e($user['callback_url'] ?? '') ?>" placeholder="https://yourwebsite.com/webhooks/blockpayne">
          </div>

          <div class="bp-field">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
              <label class="bp-label" style="margin:0;">Exchange Rate Markup (%)</label>
              <div style="display:flex;align-items:center;gap:6px;">
                <button type="button" id="bp-btn-reset-merchant-markup" class="bp-btn bp-btn-ghost bp-btn-sm" style="font-size:10.5px;padding:1px 6px;height:auto;line-height:1.4;" title="Reset to default 0.00% spot rate">Reset 0%</button>
                <span class="bp-badge bp-badge-neutral" style="font-size:11px;padding:2px 7px;">0.0% &ndash; 1.0% max</span>
              </div>
            </div>
            <input type="number" step="0.05" min="0" max="1" name="exchange_markup_percent" id="bp-merchant-markup-input" class="bp-input" value="<?= bp_e((string)($user['exchange_markup_percent'] ?? '0.00')) ?>" placeholder="0.00">
            <div id="bp-merchant-auto-fx" class="bp-subtle" style="font-size:11px;margin-top:5px;display:flex;flex-direction:column;gap:3px;">
              <div style="display:flex;align-items:center;gap:6px;">
                <span class="bp-pulse-dot" style="width:6px;height:6px;"></span>
                <span>Global FX: <strong id="bp-merchant-fx-global-val">&#8358;<?= number_format((new \App\Services\BlockchainNodeService())->getLiveGlobalUsdNgnRate(false), 2) ?></strong> / $1</span>
                <span id="bp-merchant-fx-live-badge" class="bp-badge bp-badge-success" style="font-size:9.5px;padding:1px 5px;">Live</span>
              </div>
              <div style="display:flex;align-items:center;gap:6px;color:#cbd5e1;">
                <span>New / Effective Rate: <strong id="bp-merchant-fx-effective-val" style="color:var(--bp-accent, #10b981);">&#8358;<?= number_format((new \App\Services\BlockchainNodeService())->getEffectiveUsdNgnRate(false, (float)($user['exchange_markup_percent'] ?? 0.0)), 2) ?></strong> / $1</span>
                <span id="bp-merchant-fx-status-badge" class="bp-badge <?= ((float)($user['exchange_markup_percent'] ?? 0.0) > 0) ? 'bp-badge-info' : 'bp-badge-neutral' ?>" style="font-size:9.5px;padding:1px 5px;"><?= ((float)($user['exchange_markup_percent'] ?? 0.0) > 0) ? ('Auto FX +' . number_format((float)($user['exchange_markup_percent'] ?? 0.0), 2) . '%') : 'Spot Rate (0.0% Markup)' ?></span>
              </div>
            </div>
            <p class="bp-subtle" style="font-size:12px;margin:5px 0 0;line-height:1.5;">
              Optional markup buffer (0.0% to 1.0%) applied to customer checkouts and payment invoices. This buffer protects your business against cryptocurrency market volatility and price fluctuations while buyers complete payments. Default is 0.0% (exact global market spot rates with zero markup).
            </p>
          </div>

          <div class="bp-field">
            <label style="display:flex;align-items:center;gap:10px;cursor:pointer;">
              <input type="checkbox" name="enable_login_notifications" value="1" <?= !empty($user['enable_login_notifications']) ? 'checked' : '' ?>>
              <span>Email me security alerts on unrecognized IP logins</span>
            </label>
          </div>

          <hr style="border:none;border-top:1px solid var(--bp-border);margin:16px 0;">
          <div class="bp-subtle bp-mb-2" style="font-size:12.5px;">Optional Password Change</div>
          <div class="bp-grid-2">
            <div class="bp-field">
              <label class="bp-label">Current Password</label>
              <input type="password" name="current_password" class="bp-input">
            </div>
            <div class="bp-field">
              <label class="bp-label">New Password</label>
              <input type="password" name="new_password" class="bp-input" minlength="8">
            </div>
          </div>

          <button type="submit" class="bp-btn bp-btn-primary">Save Settings</button>
        </form>

        <?php if (!empty($user['parent_user_id'])): ?>
          <div class="bp-card-compact bp-mt-4" style="background:rgba(16,185,129,0.06);border:1px solid rgba(16,185,129,0.3);border-radius:8px;">
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;color:var(--bp-accent, #10b981);font-weight:600;font-size:13px;">
              <?= Icons::svg('shield', 16) ?>
              <span>Unified Master Account Security</span>
            </div>
            <p class="bp-subtle" style="font-size:12px;margin:0;line-height:1.5;">
              The security settings of your Primary Master Account cover all your sub-accounts. One Security PIN, Email OTP, or Google Authenticator from your Primary Account protects this company and all other companies created under your account.
            </p>
          </div>
        <?php else: ?>
          <a class="bp-btn bp-btn-secondary bp-mt-4" href="<?= bp_e(bp_url('security/setup')) ?>"><?= Icons::svg('shield', 15) ?><span>Change PIN or Authenticator</span></a>
          <p class="bp-subtle" style="font-size:11.5px;margin:8px 0 0;">Changing security requires your existing PIN and code first.</p>
        <?php endif; ?>
      </div>

      <?php if (!$isAdmin): ?>
        <!-- Danger Zone / Delete Account -->
        <div class="bp-card bp-mt-4" style="border:1px solid #ef4444;max-width:560px;">
          <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">
            <div style="color:#ef4444;"><?= Icons::svg('trash', 20) ?></div>
            <h3 style="margin:0;font-size:16px;color:#ef4444;">Danger Zone: Delete My Account</h3>
          </div>
          <p class="bp-muted" style="font-size:13px;line-height:1.6;margin:0 0 16px;">
            Submitting an account deletion request will immediately lock your merchant account and block all REST API keys and payment checkouts. An administrator will review and permanently delete your account records. You may revoke this request prior to administrative approval.
          </p>
          <button type="button" class="bp-btn bp-btn-danger" id="bp-btn-request-delete" style="background:#ef4444;border-color:#ef4444;color:#ffffff;">
            <?= Icons::svg('trash', 14) ?>
            <span>Request Account Deletion</span>
          </button>
        </div>
      <?php endif; ?>
    </section>

    <?php if ($isAdmin): ?>
      <!-- 8. ADMIN: MERCHANTS PANEL -->
      <section data-spa-panel="admin_merchants" class="bp-hidden">
        <?= Guide::render('admin_merchants') ?>
        <div class="bp-row-between bp-mb-4">
          <h1 style="margin:0;font-size:21px;">Platform Merchants</h1>
        </div>
        <div class="bp-grid-4 bp-mb-4">
          <div class="bp-card-compact"><div class="bp-subtle" style="font-size:12px;">Merchants</div><div class="bp-kpi-val" data-bind="adm_merchants">0</div></div>
          <div class="bp-card-compact"><div class="bp-subtle" style="font-size:12px;">Platform Volume</div><div class="bp-kpi-val" data-bind="adm_volume">$0.00</div></div>
          <div class="bp-card-compact"><div class="bp-subtle" style="font-size:12px;">Fees Earned</div><div class="bp-kpi-val" data-bind="adm_fees">$0.00</div></div>
          <div class="bp-card-compact"><div class="bp-subtle" style="font-size:12px;">Blocked Countries</div><div class="bp-kpi-val" data-bind="adm_blocked_countries">0</div></div>
        </div>
        <div class="bp-card">
          <div class="bp-table-wrap">
            <table class="bp-table">
              <thead><tr><th>Merchant</th><th>Prefund Credit</th><th>Paid</th><th>Status</th><th></th></tr></thead>
              <tbody id="bp-admin-merchants-tbody"></tbody>
            </table>
          </div>
        </div>

        <!-- Admin: Pending Account Deletion Requests -->
        <div class="bp-card bp-mt-4" id="bp-admin-deletions-card">
          <div class="bp-row-between bp-mb-2">
            <div>
              <h2 style="margin:0;font-size:17px;color:#ef4444;">Pending Account Deletion Requests</h2>
              <div class="bp-subtle" style="font-size:12.5px;">Merchants requesting permanent account and record erasure.</div>
            </div>
            <span class="bp-badge bp-badge-danger" id="bp-admin-deletions-badge">
              <?= count($initialState['admin']['pending_deletions'] ?? []) ?> Pending
            </span>
          </div>
          <div class="bp-table-wrap">
            <table class="bp-table">
              <thead><tr><th>Merchant</th><th>Email</th><th>Prefund</th><th>Requested At</th><th>Actions</th></tr></thead>
              <tbody id="bp-admin-deletions-tbody">
                <?php $pDels = (array)($initialState['admin']['pending_deletions'] ?? []); ?>
                <?php if ($pDels === []): ?>
                  <tr><td colspan="5" class="bp-muted" style="text-align:center;padding:16px;">No merchants pending account deletion.</td></tr>
                <?php else: ?>
                  <?php foreach ($pDels as $pd): ?>
                    <tr>
                      <td><strong><?= bp_e((string)$pd['name']) ?></strong></td>
                      <td><span class="bp-mono" style="font-size:12.5px;"><?= bp_e((string)$pd['email']) ?></span></td>
                      <td class="bp-mono">$<?= bp_e((string)$pd['prefund_balance']) ?></td>
                      <td class="bp-subtle" style="font-size:12px;"><?= bp_e((string)$pd['deletion_requested_at']) ?></td>
                      <td style="text-align:right;">
                        <button type="button" class="bp-btn bp-btn-danger bp-btn-sm" data-admin-approve-delete="<?= (int)$pd['id'] ?>" data-merchant-name="<?= bp_e((string)$pd['name']) ?>">Approve Permanent Delete</button>
                        <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-admin-reject-delete="<?= (int)$pd['id'] ?>">Reject / Restore</button>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
        <div class="bp-card bp-mt-4">
          <div class="bp-row-between bp-mb-2"><h2 style="margin:0;font-size:17px;">Crypto Payments Awaiting Manual Review</h2>
            <button type="button" class="bp-btn bp-btn-secondary bp-btn-sm" data-unlock-admin-private>Verify Security &amp; Load</button></div>
          <p class="bp-muted" style="font-size:12.5px;">Direct/reused addresses and networks without transaction-level polling are not auto-confirmed. Before approving a top-up or merchant checkout, independently inspect the correct chain, token, destination, amount, timestamp and confirmations on the blockchain explorer. One on-chain transaction may settle only one invoice.</p>
          <div class="bp-table-wrap"><table class="bp-table"><thead><tr><th>Merchant / Invoice</th><th>Deposit</th><th>Address / Explorer</th><th>Action</th></tr></thead>
            <tbody id="bp-admin-manual-payments-tbody"></tbody>
          </table></div>
        </div>
      </section>

      <!-- ADMIN: PLATFORM TRANSACTION HISTORY PANEL -->
      <section data-spa-panel="admin_transactions" class="bp-hidden">
        <div class="bp-row-between bp-mb-4" style="flex-wrap:wrap;gap:12px;">
          <div>
            <h1 style="margin:0;font-size:21px;">Platform Transaction History</h1>
            <div class="bp-muted" style="font-size:13.5px;">
              Global ledger across all merchants, clearing fees, crypto top-ups, and settlement operations.
            </div>
          </div>
          <div class="bp-flex-gap">
            <a href="<?= bp_e(bp_url('api/admin/transactions/export?format=csv&all=1')) ?>" class="bp-btn bp-btn-secondary bp-btn-sm" id="bp-btn-admin-export-tx-csv" download>
              <?= Icons::svg('download', 14) ?><span>Export All CSV</span>
            </a>
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" id="bp-btn-admin-print-statement">
              <?= Icons::svg('receipt', 14) ?><span>Print Report</span>
            </button>
          </div>
        </div>

        <!-- Admin Platform Financial KPIs -->
        <div class="bp-grid-4 bp-mb-4">
          <div class="bp-card bp-stat-card">
            <div class="bp-subtle" style="font-size:11.5px;font-weight:600;text-transform:uppercase;">Total Volume</div>
            <div class="bp-stat-val bp-mono" style="color:#10b981;" id="bp-adm-kpi-volume">$<?= bp_e($initialState['admin']['stats']['platform_volume_usd'] ?? '0.00') ?></div>
            <div class="bp-subtle" style="font-size:11px;">Confirmed buyer checkout</div>
          </div>
          <div class="bp-card bp-stat-card">
            <div class="bp-subtle" style="font-size:11.5px;font-weight:600;text-transform:uppercase;">Platform Fees Earned</div>
            <div class="bp-stat-val bp-mono" style="color:var(--bp-accent);" id="bp-adm-kpi-fees">$<?= bp_e($initialState['admin']['stats']['total_fees_usd'] ?? '0.00') ?></div>
            <div class="bp-subtle" style="font-size:11px;">Fee revenue debited</div>
          </div>
          <div class="bp-card bp-stat-card">
            <div class="bp-subtle" style="font-size:11.5px;font-weight:600;text-transform:uppercase;">Total Transactions</div>
            <div class="bp-stat-val bp-mono" id="bp-adm-kpi-count">0</div>
            <div class="bp-subtle" style="font-size:11px;">All platform records</div>
          </div>
          <div class="bp-card bp-stat-card">
            <div class="bp-subtle" style="font-size:11.5px;font-weight:600;text-transform:uppercase;">Active Merchants</div>
            <div class="bp-stat-val bp-mono" id="bp-adm-kpi-merchants"><?= count($initialState['admin']['merchants'] ?? []) ?></div>
            <div class="bp-subtle" style="font-size:11px;">Registered accounts</div>
          </div>
        </div>

        <!-- Admin Filters & Search Toolbar -->
        <div class="bp-card bp-mb-4" style="padding:14px 16px;">
          <div class="bp-row-between" style="gap:12px;flex-wrap:wrap;">
            <div style="flex:1;min-width:200px;">
              <input type="text" id="bp-admin-tx-search-input" class="bp-input" placeholder="Search merchant, email, reference, tx hash..." style="width:100%;">
            </div>
            <div class="bp-flex-gap" style="flex-wrap:wrap;">
              <select id="bp-admin-tx-merchant-filter" class="bp-select" style="min-width:180px;">
                <option value="">All Merchants</option>
              </select>
              <select id="bp-admin-tx-type-filter" class="bp-select" style="min-width:140px;">
                <option value="">All Types</option>
                <option value="fee_debit">Fee Debits</option>
                <option value="prefund">Prefund Credits</option>
                <option value="referral">Referral Rewards</option>
                <option value="withdrawal">Payouts / Withdrawals</option>
                <option value="subaccount">Sub-account Cuts</option>
              </select>
              <select id="bp-admin-tx-status-filter" class="bp-select" style="min-width:130px;">
                <option value="">All Statuses</option>
                <option value="confirmed">Confirmed</option>
                <option value="pending">Pending</option>
                <option value="failed">Failed</option>
              </select>
              <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" id="bp-btn-admin-tx-reset">
                <?= Icons::svg('rotate-ccw', 14) ?><span>Reset</span>
              </button>
            </div>
          </div>
        </div>

        <!-- Admin Transactions Ledger Table -->
        <div class="bp-card">
          <div class="bp-row-between bp-mb-2">
            <div class="bp-subtle" style="font-size:12px;">
              Showing <strong id="bp-admin-tx-visible-count">0</strong> of <strong id="bp-admin-tx-total-count">0</strong> platform transactions
            </div>
          </div>
          <div class="bp-table-wrap">
            <table class="bp-table" id="bp-admin-tx-full-table">
              <thead>
                <tr>
                  <th>Merchant</th>
                  <th>Description &amp; Reference</th>
                  <th>Category</th>
                  <th>Gateway / Rail</th>
                  <th>Amount</th>
                  <th>Status</th>
                  <th>Time (UTC)</th>
                  <th style="text-align:right;">Details</th>
                </tr>
              </thead>
              <tbody id="bp-admin-tx-history-tbody"></tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- Admin: Private identity review (KYC/KYB) -->
      <section data-spa-panel="admin_kyc" class="bp-hidden">
        <?= Guide::render('admin_kyc') ?>
        <h1 style="margin:0 0 9px;font-size:21px;">Merchant KYC / KYB</h1>
        <p class="bp-muted" style="font-size:13px;margin:0 0 16px;">Review encrypted government ID, camera selfie and business registration. Documents are hosted in private encrypted storage outside public web access. You can click any thumbnail to preview documents, run an on-demand Antivirus scan if you want to verify the files, or proceed to approve/reject the merchant directly.</p>
        <button id="bp-btn-unlock-kyc" type="button" class="bp-btn bp-btn-secondary bp-btn-sm bp-mb-4" data-unlock-admin-private>Verify Security &amp; Load Submissions</button>
        <div class="bp-card"><div class="bp-table-wrap"><table class="bp-table">
          <thead><tr><th>Merchant</th><th>Type / ID</th><th>Document Previews (Click to Expand)</th><th>File Security Scan</th><th>Status</th><th>Actions</th></tr></thead>
          <tbody id="bp-admin-kyc-tbody"></tbody>
        </table></div></div>
      </section>

      <!-- 9. ADMIN: cPHulk SECURITY & BRUTE-FORCE MONITOR -->
      <section data-spa-panel="admin_security" class="bp-hidden">
        <?= Guide::render('admin_security') ?>
        <h1 style="margin:0 0 14px;font-size:21px;">cPHulk Brute-Force &amp; Firewall Engine</h1>

        <div class="bp-grid-2 bp-mb-4">
          <div class="bp-card">
            <h3 style="margin:0 0 12px;font-size:15.5px;">Brute-Force Protection Policy</h3>
            <form id="bp-form-bf-settings">
              <div class="bp-grid-2">
                <div class="bp-field">
                  <label class="bp-label">Window (Minutes)</label>
                  <input type="number" name="bf_period_minutes" class="bp-input" value="<?= bp_e($admSettings['bf_period_minutes'] ?? '15') ?>" required>
                </div>
                <div class="bp-field">
                  <label class="bp-label">IP Block Duration</label>
                  <select name="bf_ip_block_duration" class="bp-select">
                    <?php foreach (['1_day' => '1 Day Block', '1_week' => '1 Week Block', '1_month' => '1 Month Block', '1_year' => '1 Year Block'] as $dk => $dl): ?>
                      <option value="<?= bp_e($dk) ?>" <?= ($admSettings['bf_ip_block_duration'] ?? '1_day') === $dk ? 'selected' : '' ?>><?= bp_e($dl) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>
              <div class="bp-grid-2">
                <div class="bp-field">
                  <label class="bp-label">Max Account Failures</label>
                  <input type="number" name="bf_max_failures_account" class="bp-input" value="<?= bp_e($admSettings['bf_max_failures_account'] ?? '5') ?>" required>
                </div>
                <div class="bp-field">
                  <label class="bp-label">Max IP Failures</label>
                  <input type="number" name="bf_max_failures_ip" class="bp-input" value="<?= bp_e($admSettings['bf_max_failures_ip'] ?? '10') ?>" required>
                </div>
              </div>

              <div class="bp-field">
                <label style="display:flex;align-items:center;gap:8px;font-size:13.5px;">
                  <input type="checkbox" name="firewall_enabled" value="1" <?= ($admSettings['firewall_enabled'] ?? '1') === '1' ? 'checked' : '' ?>>
                  <span>Enable Active Firewall &amp; Brute-Force Engine</span>
                </label>
              </div>
              <div class="bp-field">
                <label style="display:flex;align-items:center;gap:8px;font-size:13.5px;">
                  <input type="checkbox" name="bf_lock_account_on_fail" value="1" <?= ($admSettings['bf_lock_account_on_fail'] ?? '1') === '1' ? 'checked' : '' ?>>
                  <span>Lock merchant accounts on repeated login failures</span>
                </label>
              </div>
              <div class="bp-field">
                <label style="display:flex;align-items:center;gap:8px;font-size:13.5px;">
                  <input type="checkbox" name="bf_protect_default_admin" value="1" <?= ($admSettings['bf_protect_default_admin'] ?? '0') === '1' ? 'checked' : '' ?>>
                  <span>Lock default <code class="bp-mono">admin</code>/<code class="bp-mono">administrator</code> accounts too (Privilege Exception off)</span>
                </label>
              </div>

              <button type="submit" class="bp-btn bp-btn-primary bp-btn-sm">Save Protection Rules</button>
            </form>
          </div>

          <div class="bp-card">
            <h3 style="margin:0 0 12px;font-size:15.5px;">Manual IP Block / King Whitelist</h3>
            <form id="bp-form-ip-rule" class="bp-mb-4">
              <div class="bp-grid-2">
                <div class="bp-field">
                  <label class="bp-label">IP Address</label>
                  <input type="text" name="ip_address" class="bp-input bp-mono" placeholder="203.0.113.42" required>
                </div>
                <div class="bp-field">
                  <label class="bp-label">Action</label>
                  <select name="operation" class="bp-select">
                    <option value="block">Block IP</option>
                    <option value="whitelist">Whitelist (Trusted King Badge)</option>
                  </select>
                </div>
              </div>
              <div class="bp-grid-2">
                <div class="bp-field">
                  <label class="bp-label">Duration</label>
                  <select name="duration" class="bp-select">
                    <option value="1_day">1 Day</option>
                    <option value="1_week">1 Week</option>
                    <option value="1_month">1 Month</option>
                    <option value="1_year">1 Year</option>
                  </select>
                </div>
                <div class="bp-field" style="display:flex;align-items:flex-end;">
                  <button type="submit" class="bp-btn bp-btn-secondary bp-btn-block">Apply IP Rule</button>
                </div>
              </div>
            </form>

            <div class="bp-table-wrap" style="max-height:200px;overflow-y:auto;">
              <table class="bp-table">
                <thead><tr><th>IP</th><th>Status</th><th>Reason</th><th></th></tr></thead>
                <tbody id="bp-admin-iprules-tbody"></tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- Security Policy & Granular Factor Controls -->
        <?php if (!empty($_GET['sec_msg'])): ?>
          <div class="bp-card-compact bp-mb-4" style="background:rgba(16,185,129,0.1);border:1px solid #10b981;color:#10b981;border-radius:8px;">
            <?= Icons::svg('check', 16) ?> <strong><?= bp_e($_GET['sec_msg']) ?></strong>
          </div>
        <?php endif; ?>

        <div class="bp-card bp-mb-4" id="bp-admin-security-policies-card">
          <div class="bp-row-between bp-mb-3">
            <div>
              <h2 style="margin:0;font-size:17px;display:flex;align-items:center;gap:8px;">
                <?= Icons::svg('shield', 18) ?>
                <span>Multi-Factor Security Policy &amp; Toggle Controls</span>
              </h2>
              <div class="bp-subtle" style="font-size:12.5px;margin-top:2px;">
                Toggle individual security factors ON or OFF for Super Admin, All Merchants, or specific individual merchants.
              </div>
            </div>
            <div style="font-size:11.5px;background:rgba(56,189,248,0.1);border:1px solid rgba(56,189,248,0.3);color:#38bdf8;padding:4px 10px;border-radius:6px;">
              <strong>Policy Rules:</strong> Turn ON: PIN + Email Link &bull; Turn OFF: PIN + Email OTP + Google Auth + Email Link
            </div>
          </div>

          <!-- Scope Switcher Tabs -->
          <div class="bp-flex-gap bp-mb-3" style="border-bottom:1px solid var(--bp-border);padding-bottom:10px;">
            <button type="button" class="bp-btn bp-btn-sm bp-policy-tab active" data-policy-scope="admin" onclick="BP.switchPolicyScope('admin');">Super Admin Account</button>
            <button type="button" class="bp-btn bp-btn-sm bp-btn-ghost bp-policy-tab" data-policy-scope="all_merchants" onclick="BP.switchPolicyScope('all_merchants');">All Merchants (Global Policy)</button>
            <button type="button" class="bp-btn bp-btn-sm bp-btn-ghost bp-policy-tab" data-policy-scope="merchant" onclick="BP.switchPolicyScope('merchant');">Individual Merchant Override</button>
          </div>

          <!-- Scope: Merchant Selection Dropdown (visible only on 'merchant' tab) -->
          <div id="bp-policy-merchant-select-wrap" class="bp-mb-3 bp-hidden">
            <label class="bp-label">Select Merchant to Configure</label>
            <select id="bp-policy-merchant-select" class="bp-select" onchange="BP.onMerchantPolicySelect(this.value);">
              <option value="">-- Choose a Merchant --</option>
              <?php foreach (($initialState['admin']['merchants'] ?? []) as $pm): ?>
                <option value="<?= (int)$pm['id'] ?>"><?= bp_e($pm['name']) ?> (<?= bp_e($pm['email']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>

          <!-- Policy Cards Grid -->
          <div id="bp-policy-controls-grid" class="bp-grid-2">
            <!-- Rendered by JavaScript dynamically -->
          </div>

          <!-- Pending Security Toggle Requests Table -->
          <div id="bp-policy-pending-wrap" class="bp-mt-4 bp-hidden">
            <h4 style="margin:0 0 8px;font-size:14px;color:#fbbf24;display:flex;align-items:center;gap:6px;">
              <?= Icons::svg('help-circle', 14) ?>
              <span>Pending Security Change Confirmation Links</span>
            </h4>
            <div class="bp-table-wrap">
              <table class="bp-table" style="font-size:12px;">
                <thead><tr><th>Feature</th><th>Scope</th><th>Action</th><th>Token</th><th>Expires</th><th>Action</th></tr></thead>
                <tbody id="bp-policy-pending-tbody"></tbody>
              </table>
            </div>
          </div>
        </div>

        <div class="bp-card">
          <div class="bp-row-between bp-mb-2">
            <div>
              <h3 style="margin:0;font-size:16px;">Security Monitor &amp; Login History</h3>
              <div class="bp-subtle" style="font-size:12.5px;">IPs with 5+ clean sessions automatically earn the green King Crown trusted badge.</div>
            </div>
          </div>
          <div class="bp-table-wrap">
            <table class="bp-table">
              <thead><tr><th>IP Address</th><th>Account</th><th>Event</th><th>Details</th><th>Time</th></tr></thead>
              <tbody id="bp-admin-seclogs-tbody"></tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- 9b. ADMIN: ANTIVIRUS & ANTI-MALWARE FORENSIC DEFENSE -->
      <section data-spa-panel="admin_antimalware" class="bp-hidden">
        <?= Guide::render('admin_antimalware') ?>
        <div class="bp-row-between bp-mb-4">
          <div>
            <h1 style="margin:0 0 4px;font-size:21px;">Antivirus, Anti-Malware &amp; Threat Defense</h1>
            <div class="bp-muted" style="font-size:13.5px;">Real-time pre-upload scanning, automatic quarantine, 3-strike merchant account lockouts, and scheduled background file inspection.</div>
          </div>
          <div class="bp-flex-gap">
            <button id="bp-btn-run-scan" type="button" class="bp-btn bp-btn-primary bp-btn-sm">
              <?= Icons::svg('shield', 14) ?> <span>Run Full System Scan Now</span>
            </button>
            <a href="<?= bp_e(bp_url('api/admin/antimalware/export?format=csv')) ?>" class="bp-btn bp-btn-secondary bp-btn-sm" download>CSV Report</a>
            <a href="<?= bp_e(bp_url('api/admin/antimalware/export?format=json')) ?>" class="bp-btn bp-btn-secondary bp-btn-sm" download>JSON Report</a>
          </div>
        </div>

        <!-- Metrics Overview Grid -->
        <div class="bp-grid-4 bp-mb-4">
          <div class="bp-card" style="padding:16px;">
            <div class="bp-subtle" style="font-size:11.5px;font-weight:700;text-transform:uppercase;">Shield Status</div>
            <div style="font-size:20px;font-weight:800;color:#10b981;margin-top:4px;">Active &amp; Defending</div>
            <div class="bp-subtle" style="font-size:11px;margin-top:2px;">Real-time pre-upload hooks</div>
          </div>
          <div class="bp-card" style="padding:16px;">
            <div class="bp-subtle" style="font-size:11.5px;font-weight:700;text-transform:uppercase;">Files Inspected</div>
            <div id="bp-am-files-count" style="font-size:22px;font-weight:800;color:var(--bp-text);margin-top:4px;"><?= (int)($initialState['admin']['antimalware']['metrics']['files_scanned'] ?? 0) ?></div>
            <div class="bp-subtle" style="font-size:11px;margin-top:2px;">Across <?= (int)($initialState['admin']['antimalware']['metrics']['total_scans'] ?? 0) ?> scan runs</div>
          </div>
          <div class="bp-card" style="padding:16px;">
            <div class="bp-subtle" style="font-size:11.5px;font-weight:700;text-transform:uppercase;">Threats Quarantined</div>
            <div id="bp-am-quarantine-count" style="font-size:22px;font-weight:800;color:#ef4444;margin-top:4px;"><?= (int)($initialState['admin']['antimalware']['metrics']['quarantined_files'] ?? 0) ?></div>
            <div class="bp-subtle" style="font-size:11px;margin-top:2px;">Isolated in non-executable storage</div>
          </div>
          <div class="bp-card" style="padding:16px;">
            <div class="bp-subtle" style="font-size:11.5px;font-weight:700;text-transform:uppercase;">Locked Accounts</div>
            <div id="bp-am-locked-count" style="font-size:22px;font-weight:800;color:#f59e0b;margin-top:4px;"><?= (int)($initialState['admin']['antimalware']['metrics']['locked_merchants'] ?? 0) ?></div>
            <div class="bp-subtle" style="font-size:11px;margin-top:2px;">3-strike lockout threshold</div>
          </div>
        </div>

        <!-- Automated Full Scanning Schedule Policy -->
        <div class="bp-card bp-mb-4">
          <div class="bp-row-between">
            <div>
              <h3 style="margin:0 0 4px;font-size:15.5px;">Automated Background Full Scanning Frequency</h3>
              <p class="bp-muted" style="margin:0;font-size:13px;">Set how frequently the system automatically scans all server uploads and KYC storage in background cron.</p>
            </div>
            <div style="display:flex;align-items:center;gap:10px;">
              <select id="bp-am-frequency-select" class="bp-select bp-select-sm" style="width:200px;">
                <option value="1" <?= ($initialState['admin']['antimalware']['metrics']['scan_frequency'] ?? '6') === '1' ? 'selected' : '' ?>>Every 1 Hour</option>
                <option value="6" <?= ($initialState['admin']['antimalware']['metrics']['scan_frequency'] ?? '6') === '6' ? 'selected' : '' ?>>Every 6 Hours (Default)</option>
                <option value="12" <?= ($initialState['admin']['antimalware']['metrics']['scan_frequency'] ?? '6') === '12' ? 'selected' : '' ?>>Every 12 Hours</option>
                <option value="24" <?= ($initialState['admin']['antimalware']['metrics']['scan_frequency'] ?? '6') === '24' ? 'selected' : '' ?>>Every 24 Hours (Daily)</option>
                <option value="0" <?= ($initialState['admin']['antimalware']['metrics']['scan_frequency'] ?? '6') === '0' ? 'selected' : '' ?>>Disabled (Manual Only)</option>
              </select>
              <button id="bp-am-save-freq-btn" type="button" class="bp-btn bp-btn-primary bp-btn-sm">Save Schedule</button>
            </div>
          </div>
        </div>

        <!-- Quarantined Threat Findings Table -->
        <div class="bp-card bp-mb-4">
          <div class="bp-row-between bp-mb-3">
            <div>
              <h3 style="margin:0;font-size:15.5px;">Forensic Threat Findings &amp; Quarantined Files</h3>
              <div class="bp-subtle" style="font-size:12px;">Files flagged by deep byte signatures and isolated immediately</div>
            </div>
          </div>
          <div class="bp-table-wrap">
            <table class="bp-table">
              <thead><tr><th>Threat ID</th><th>File Name &amp; Signature</th><th>Merchant Account</th><th>Threat Level</th><th>Status</th><th>Quarantine Path</th><th>Date</th></tr></thead>
              <tbody id="bp-am-findings-tbody"></tbody>
            </table>
          </div>
        </div>

        <!-- Scan History Table -->
        <div class="bp-card">
          <div class="bp-row-between bp-mb-3">
            <div>
              <h3 style="margin:0;font-size:15.5px;">Automated &amp; Manual Scan History</h3>
              <div class="bp-subtle" style="font-size:12px;">Audit trail of executed system scans</div>
            </div>
          </div>
          <div class="bp-table-wrap">
            <table class="bp-table">
              <thead><tr><th>Scan ID</th><th>Type</th><th>Started</th><th>Completed</th><th>Files</th><th>Threats</th><th>Status</th><th>Summary</th></tr></thead>
              <tbody id="bp-am-scans-tbody"></tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- 10. ADMIN: COUNTRY FIREWALL -->
      <section data-spa-panel="admin_countries" class="bp-hidden">
        <?= Guide::render('admin_countries') ?>
        <div class="bp-row-between bp-mb-4">
          <div>
            <h1 style="margin:0;font-size:21px;">Global Country Firewall</h1>
            <div class="bp-muted" style="font-size:13.5px;">Instant filter across 250 ISO countries. Blacklisted regions are blocked immediately.</div>
          </div>
          <span id="bp-country-match-count" class="bp-badge bp-badge-neutral">250 countries</span>
        </div>

        <div class="bp-card bp-mb-4">
          <div class="bp-grid-3">
            <div style="grid-column: span 2;">
              <input id="bp-country-search" type="text" class="bp-input" placeholder="Search country name or ISO code (e.g. Nigeria, US, GB)…">
            </div>
            <div>
              <select id="bp-country-filter-action" class="bp-select">
                <option value="ALL">All Statuses</option>
                <option value="Whitelisted">Whitelisted Only</option>
                <option value="Blacklisted">Blacklisted Only</option>
                <option value="Not Specified">Not Specified</option>
              </select>
            </div>
          </div>
        </div>

        <div class="bp-card">
          <div class="bp-table-wrap" style="max-height:540px;overflow-y:auto;">
            <table class="bp-table">
              <thead><tr><th>ISO</th><th>Country</th><th style="text-align:right;">Firewall Rule</th></tr></thead>
              <tbody id="bp-countries-tbody"></tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- 11. ADMIN: LIVE GATEWAY, PAYHUB & BLOCKCHAIN NODES -->
      <section data-spa-panel="admin_platform" class="bp-hidden">
        <?= Guide::render('admin_platform') ?>
        <h1 style="margin:0 0 14px;font-size:21px;">Gateway, Payhub &amp; Live Blockchain APIs</h1>
        <form id="bp-form-platform-settings" class="bp-card">
          <h3 style="margin:0 0 12px;font-size:15.5px;">Branding &amp; Operational Fee</h3>
          <div class="bp-grid-3">
            <div class="bp-field">
              <label class="bp-label">Site Title</label>
              <input type="text" name="site_title" class="bp-input" value="<?= bp_e($admSettings['site_title'] ?? 'BlockPayne') ?>" required>
            </div>
            <div class="bp-field">
              <label class="bp-label">Gateway Fee (%)</label>
              <input type="number" step="0.01" name="gateway_fee_percent" class="bp-input" value="<?= bp_e($admSettings['gateway_fee_percent'] ?? '0.50') ?>">
            </div>
            <div class="bp-field">
              <label class="bp-label">Starter Welcome Credit ($)</label>
              <input type="number" step="0.50" name="welcome_credit_usd" class="bp-input" value="<?= bp_e($admSettings['welcome_credit_usd'] ?? '2.00') ?>">
            </div>
          </div>

          <div class="bp-grid-4">
            <div class="bp-field">
              <label class="bp-label">Custom Logo URL (blank = Badge)</label>
              <input type="text" name="custom_logo_url" class="bp-input" value="<?= bp_e($admSettings['custom_logo_url'] ?? '') ?>" placeholder="Leave blank for dynamic badge">
            </div>
            <div class="bp-field">
              <label class="bp-label">Accent Color</label>
              <input type="color" name="brand_color" class="bp-input" value="<?= bp_e($admSettings['brand_color'] ?? '#10b981') ?>" style="height:44px;padding:4px;">
            </div>
            <div class="bp-field">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">
                <label class="bp-label" style="margin:0;">USD / NGN Rate</label>
                <button type="button" id="bp-btn-clear-auto-fx" class="bp-btn bp-btn-ghost bp-btn-sm" style="font-size:10.5px;padding:1px 6px;height:auto;line-height:1.4;" title="Clear manual input to use automated global rate + markup">Use Auto</button>
              </div>
              <input type="number" step="0.01" name="usd_ngn_rate" id="bp-admin-usd-ngn-input" class="bp-input" value="<?= (!empty($admSettings['usd_ngn_mode']) && $admSettings['usd_ngn_mode'] === 'manual') || (!empty($admSettings['usd_ngn_rate']) && $admSettings['usd_ngn_rate'] !== 'auto' && ($admSettings['usd_ngn_mode'] ?? '') !== 'auto') ? bp_e($admSettings['usd_ngn_rate']) : '' ?>" placeholder="Auto (Global Rate + Markup)">
              <div id="bp-admin-auto-fx" class="bp-subtle" style="font-size:11px;margin-top:5px;display:flex;flex-direction:column;gap:3px;">
                <div style="display:flex;align-items:center;gap:6px;">
                  <span class="bp-pulse-dot" style="width:6px;height:6px;"></span>
                  <span>Global FX: <strong id="bp-fx-global-val">&#8358;<?= number_format((new \App\Services\BlockchainNodeService())->getLiveGlobalUsdNgnRate(false), 2) ?></strong> / $1</span>
                  <span id="bp-fx-live-badge" class="bp-badge bp-badge-success" style="font-size:9.5px;padding:1px 5px;">Live</span>
                </div>
                <div style="display:flex;align-items:center;gap:6px;color:#cbd5e1;">
                  <span>Effective: <strong id="bp-fx-effective-val" style="color:var(--bp-accent, #10b981);">&#8358;<?= number_format((new \App\Services\BlockchainNodeService())->getEffectiveUsdNgnRate(false), 2) ?></strong> / $1</span>
                  <span id="bp-fx-status-badge" class="bp-badge <?= (new \App\Services\BlockchainNodeService())->isUsdNgnManual() ? 'bp-badge-warn' : 'bp-badge-info' ?>" style="font-size:9.5px;padding:1px 5px;"><?= (new \App\Services\BlockchainNodeService())->isUsdNgnManual() ? 'Manual Override' : ('Auto FX +' . number_format((new \App\Services\BlockchainNodeService())->getMarkupPercent(), 1) . '%') ?></span>
                </div>
              </div>
            </div>
            <div class="bp-field">
              <label class="bp-label">Exchange Markup (%)</label>
              <input type="number" step="0.1" min="0" max="25" name="exchange_rate_markup_percent" id="bp-admin-markup-input" class="bp-input" value="<?= bp_e((string)($admSettings['exchange_rate_markup_percent'] ?? '0.0')) ?>" placeholder="e.g. 1.5">
            </div>
          </div>

          <div class="bp-field"><label style="display:flex;align-items:flex-start;gap:9px;font-size:13px;">
            <input type="checkbox" name="kyc_enabled" value="1" <?= ($admSettings['kyc_enabled'] ?? '0') === '1' ? 'checked' : '' ?>>
            Require approved KYC/KYB for ALL merchants before payments, including existing accounts. Admin reviews IDs and camera selfies.
          </label></div>

          <hr style="border:none;border-top:1px solid var(--bp-border);margin:16px 0;">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
            <div>
              <h3 style="margin:0;font-size:15.5px;">Corporate Identity &amp; Regulatory Transparency (Nigeria &amp; Global)</h3>
              <div class="bp-subtle" style="font-size:12px;">Verifiable details displayed in all public footers, legal policies, and the public status page.</div>
            </div>
            <span class="bp-badge bp-badge-info">Trust &amp; Compliance</span>
          </div>

          <div class="bp-grid-3 bp-mb-3">
            <div class="bp-field">
              <label class="bp-label">Registered Corporate Name</label>
              <input type="text" name="company_name" class="bp-input" value="<?= bp_e($admSettings['company_name'] ?? 'BlockPayne Technologies Limited') ?>" placeholder="e.g. BlockPayne Technologies Limited" required>
            </div>
            <div class="bp-field">
              <label class="bp-label">CAC Registration / Business No. (RC / BN)</label>
              <input type="text" name="company_rc_number" class="bp-input" value="<?= bp_e($admSettings['company_rc_number'] ?? 'RC 1894203') ?>" placeholder="e.g. RC 1894203" required>
            </div>
            <div class="bp-field">
              <label class="bp-label">Official Support Hotline</label>
              <input type="text" name="company_hotline" class="bp-input" value="<?= bp_e($admSettings['company_hotline'] ?? '+234 1 800 2562') ?>" placeholder="e.g. +234 1 800 2562">
            </div>
          </div>

          <div class="bp-grid-3 bp-mb-3">
            <div class="bp-field">
              <label class="bp-label">Physical Commercial Address</label>
              <input type="text" name="company_address" class="bp-input" value="<?= bp_e($admSettings['company_address'] ?? 'Plot 12, Admiralty Way, Lekki Phase 1, Lagos, Nigeria') ?>" placeholder="Office address in Nigeria / Global">
            </div>
            <div class="bp-field">
              <label class="bp-label">Support Email Address</label>
              <input type="email" name="company_support_email" class="bp-input" value="<?= bp_e($admSettings['company_support_email'] ?? 'support@blockpayne.com') ?>" placeholder="support@yourdomain.com">
            </div>
            <div class="bp-field">
              <label class="bp-label">Compliance / Legal Email</label>
              <input type="email" name="company_compliance_email" class="bp-input" value="<?= bp_e($admSettings['company_compliance_email'] ?? 'compliance@blockpayne.com') ?>" placeholder="compliance@yourdomain.com">
            </div>
          </div>

          <div class="bp-grid-3 bp-mb-3">
            <div class="bp-field">
              <label class="bp-label">Primary Domain Name (Parent Website)</label>
              <input type="text" name="primary_domain" class="bp-input" value="<?= bp_e($admSettings['primary_domain'] ?? 'payhub.com.ng') ?>" placeholder="e.g. payhub.com.ng">
              <small class="bp-subtle" style="font-size:11px;">Parent platform domain featured across public footers and website information blocks as the verified official infrastructure link.</small>
            </div>
            <div class="bp-field">
              <label class="bp-label">Canonical Custom Subdomain / Host</label>
              <input type="text" name="custom_domain" class="bp-input" value="<?= bp_e($admSettings['custom_domain'] ?? '') ?>" placeholder="e.g. blockpayne.payhub.com.ng">
              <small class="bp-subtle" style="font-size:11px;">Leave blank to use the active web host.</small>
            </div>
            <div class="bp-field">
              <label class="bp-label">VASP &amp; Regulatory Statement</label>
              <input type="text" name="company_vasp_statement" class="bp-input" value="<?= bp_e($admSettings['company_vasp_statement'] ?? 'BlockPayne operates as a non-custodial decentralized payment software provider under Nigerian SEC and CBN Virtual Asset Service Provider (VASP) guidance. Direct-to-Wallet settlement is peer-to-peer and watch-only.') ?>" placeholder="Regulatory status statement">
            </div>
          </div>

          <hr style="border:none;border-top:1px solid var(--bp-border);margin:16px 0;">
          <h3 style="margin:0 0 6px;font-size:15.5px;">Checkout rails</h3>
          <p class="bp-subtle" style="font-size:12px;margin:0 0 12px;">
            These switches affect <strong>new invoices only</strong>. Existing invoices keep their rail, provider
            account, destination, callbacks and reconciliation. A global switch never overrides an account hold.
          </p>
          <div class="bp-grid-2 bp-mb-3">
            <div class="bp-field">
              <label class="bp-label">Custody Rail Fee (%)</label>
              <input type="number" step="0.01" min="0" max="15" name="custody_fee_percent" class="bp-input" value="<?= bp_e($admSettings['custody_fee_percent'] ?? '0.60') ?>" placeholder="e.g. 0.60">
              <div class="bp-subtle" style="font-size:11px;margin-top:3px;">Separate fee for processed custody checkouts. Since NOWPayments charges its own transaction fee, BLOCKPAYNE charges a low <?= bp_e($admSettings['custody_fee_percent'] ?? '0.60') ?>% token fee.</div>
            </div>
            <div class="bp-field">
              <label class="bp-label">Custody Fee Collection Mode</label>
              <select name="custody_fee_mode" class="bp-select">
                <option value="prefund" <?= ($admSettings['custody_fee_mode'] ?? 'prefund') === 'prefund' ? 'selected' : '' ?>>Debit from Merchant Prefund Wallet (Standard)</option>
              </select>
              <div class="bp-subtle" style="font-size:11px;margin-top:3px;">Billed directly from the merchant's USD prefund wallet balance upon confirmation to guarantee platform revenue. Currency conversion rate markup applies separately to prefund deposits and top-ups.</div>
            </div>
          </div>
          <div class="bp-grid-2">
            <div class="bp-field"><label style="display:flex;align-items:flex-start;gap:9px;font-size:13px;">
              <input type="checkbox" name="direct_new_invoices" value="1" <?= ($admSettings['direct_new_invoices'] ?? '1') === '1' ? 'checked' : '' ?>>
              Allow new <strong>direct-to-wallet</strong> invoices.
            </label></div>
            <div class="bp-field"><label style="display:flex;align-items:flex-start;gap:9px;font-size:13px;">
              <input type="checkbox" name="nowpayments_new_invoices" value="1" <?= ($admSettings['nowpayments_new_invoices'] ?? '0') === '1' ? 'checked' : '' ?>>
              Allow new <strong>Custody processed</strong> invoices (still limited to the pilot allowlist).
            </label></div>
          </div>
          <div class="bp-grid-2">
            <div class="bp-field">
              <label class="bp-label">Provider account model</label>
              <select name="provider_account_model" class="bp-select">
                <option value="merchant_owned" <?= ($admSettings['provider_account_model'] ?? 'merchant_owned') === 'merchant_owned' ? 'selected' : '' ?>>Merchant-owned (approved delegation)</option>
                <option value="operator_owned" <?= ($admSettings['provider_account_model'] ?? 'merchant_owned') === 'operator_owned' ? 'selected' : '' ?>>Operator-owned (needs a signed-off arrangement)</option>
              </select>
            </div>
            <div class="bp-field">
              <label class="bp-label">Pilot allowlist (merchant IDs, comma separated)</label>
              <input type="text" name="provider_pilot_allowlist" class="bp-input bp-mono" value="<?= bp_e($admSettings['provider_pilot_allowlist'] ?? '') ?>" placeholder="e.g. 12,14">
              <div class="bp-subtle" style="font-size:11px;margin-top:4px;">
                <strong>Auto-managed:</strong> Merchants are automatically added here when they confirm and activate their account.
              </div>
            </div>
          </div>
          <div class="bp-card-compact bp-mb-4">
            <strong style="font-size:13px;">Provider connections</strong>
            <?php $provAccounts = $initialState['admin']['provider']['accounts'] ?? []; ?>
            <?php if ($provAccounts === []): ?>
              <p class="bp-muted" style="font-size:12.5px;margin:6px 0 0;">No merchant has connected a provider account yet.</p>
            <?php else: ?>
              <div class="bp-table-wrap" style="margin-top:8px;">
                <table class="bp-table">
                  <thead><tr><th>Merchant</th><th>Status</th><th>Pilot Allowlist</th><th>Health</th><th>Assets</th><th>Last check</th></tr></thead>
                  <tbody>
                  <?php foreach ($provAccounts as $pa):
                    $isAllow = \App\Services\Providers\ProviderAccounts::isPilotEligible((int) $pa['user_id']);
                  ?>
                    <tr>
                      <td><?= bp_e($pa['name']) ?><br><span class="bp-subtle" style="font-size:11.5px;">ID #<?= (int) $pa['user_id'] ?> &middot; <?= bp_e($pa['email']) ?></span></td>
                      <td><span class="bp-badge <?= $pa['status'] === 'active' ? 'bp-badge-success' : 'bp-badge-neutral' ?>"><?= bp_e($pa['status']) ?></span></td>
                      <td>
                        <?php if ($isAllow): ?>
                          <span class="bp-badge bp-badge-success">Allowlisted</span>
                        <?php else: ?>
                          <span class="bp-badge bp-badge-warn">Pending Allowlist</span>
                        <?php endif; ?>
                      </td>
                      <td><?= bp_e($pa['health']) ?></td>
                      <td class="bp-mono" style="font-size:11.5px;"><?= bp_e(implode(', ', $pa['allowed_assets'])) ?></td>
                      <td class="bp-subtle" style="font-size:11.5px;"><?= bp_e($pa['last_checked_at'] !== '' ? $pa['last_checked_at'] : 'never') ?></td>
                    </tr>
                  <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
            <?php $oh = $initialState['admin']['provider']['outbox_health'] ?? ['queued' => 0, 'failed' => 0, 'delivered' => 0]; ?>
            <p class="bp-subtle" style="font-size:12px;margin:8px 0 0;">
              Merchant notification outbox: <?= (int) $oh['queued'] ?> queued, <?= (int) $oh['delivered'] ?> delivered,
              <?= (int) $oh['failed'] ?> failed. Provider credentials are sealed server-side and never shown here.
            </p>
          </div>

          <hr style="border:none;border-top:1px solid var(--bp-border);margin:16px 0;">
          <h3 style="margin:0 0 6px;font-size:15.5px;">Prefund Deposit Limits &amp; Fee Handling</h3>
          <p class="bp-subtle" style="font-size:12px;margin:0 0 12px;">
            Set global minimum and maximum allowed deposit thresholds for merchant prefund wallet top-ups, and configure how PayHub payment gateway fees are processed.
          </p>
          <div class="bp-grid-3 bp-mb-3">
            <div class="bp-field">
              <label class="bp-label">Minimum Deposit (USD)</label>
              <input type="number" step="any" min="0.01" name="min_prefund_deposit_usd" class="bp-input" value="<?= bp_e($admSettings['min_prefund_deposit_usd'] ?? '1.00') ?>" placeholder="e.g. 10.00" required>
              <div class="bp-subtle" style="font-size:11px;margin-top:3px;">Smallest allowed deposit (e.g. $1.00). Applies to PayHub and Crypto top-ups.</div>
            </div>
            <div class="bp-field">
              <label class="bp-label">Maximum Deposit (USD)</label>
              <input type="number" step="any" min="0.01" name="max_prefund_deposit_usd" class="bp-input" value="<?= bp_e($admSettings['max_prefund_deposit_usd'] ?? '10000.00') ?>" placeholder="e.g. 10000.00" required>
              <div class="bp-subtle" style="font-size:11px;margin-top:3px;">Largest single deposit cap (e.g. $10,000.00). Protects against out-of-band exposure.</div>
            </div>
            <div class="bp-field">
              <label class="bp-label">PayHub Gateway Fee Handling</label>
              <select name="payhub_fee_bearer" class="bp-select">
                <option value="merchant" <?= ($admSettings['payhub_fee_bearer'] ?? 'merchant') === 'merchant' ? 'selected' : '' ?>>Merchant pays PayHub fee (added to deposit checkout; credits full USD)</option>
                <option value="platform" <?= ($admSettings['payhub_fee_bearer'] ?? 'merchant') === 'platform' ? 'selected' : '' ?>>Platform absorbs PayHub fee (bills only base NGN)</option>
              </select>
              <div class="bp-subtle" style="font-size:11px;margin-top:3px;">Automatically calculated from PayHub's fee API / published rates.</div>
            </div>
          </div>

          <hr style="border:none;border-top:1px solid var(--bp-border);margin:16px 0;">
          <h3 style="margin:0 0 12px;font-size:15.5px;">Live Payhub Fiat Top-Up Integration</h3>
          <p class="bp-subtle" style="font-size:12px;margin:-6px 0 12px;">
            Default endpoint: <code class="bp-mono">https://merchant.payhub.com.ng</code>. Enter your live Payhub API credentials below.
          </p>
          <div class="bp-grid-2">
            <div class="bp-field">
              <label class="bp-label">Payhub Live Public Key</label>
              <input type="text" name="payhub_public_key" class="bp-input bp-mono" value="<?= bp_e($admSettings['payhub_public_key'] ?? '') ?>" placeholder="pk_live_...">
            </div>
            <div class="bp-field">
              <label class="bp-label">Payhub Live Secret Key</label>
              <input type="password" name="payhub_secret_key" class="bp-input bp-mono" value="" placeholder="Stored privately; enter a new key to replace">
            </div>
          </div>
          <div class="bp-subtle bp-mb-4" style="font-size:12px;">
            Payhub Webhook URL: <code class="bp-mono"><?= bp_e(bp_abs_url('api/webhooks/payhub')) ?></code>
          </div>

          <hr style="border:none;border-top:1px solid var(--bp-border);margin:16px 0;">
          <h3 style="margin:0 0 12px;font-size:15.5px;">Admin Live Crypto Treasury Addresses (for Merchant Prefund Deposits)</h3>
          <div class="bp-grid-2">
            <div class="bp-field">
              <label class="bp-label">Admin USDT (TRC-20) Address</label>
              <input type="text" name="admin_usdt_trc20_address" class="bp-input bp-mono" value="<?= bp_e($admSettings['admin_usdt_trc20_address'] ?? '') ?>" placeholder="T...">
            </div>
            <div class="bp-field">
              <label class="bp-label">Admin Bitcoin (BTC) Address</label>
              <input type="text" name="admin_btc_address" class="bp-input bp-mono" value="<?= bp_e($admSettings['admin_btc_address'] ?? '') ?>" placeholder="bc1q...">
            </div>
            <div class="bp-field">
              <label class="bp-label">Admin Litecoin (LTC) Address</label>
              <input type="text" name="admin_ltc_address" class="bp-input bp-mono" value="<?= bp_e($admSettings['admin_ltc_address'] ?? '') ?>" placeholder="ltc1q...">
            </div>
            <div class="bp-field">
              <label class="bp-label">Admin Bitcoin Cash (BCH) Address</label>
              <input type="text" name="admin_bch_address" class="bp-input bp-mono" value="<?= bp_e($admSettings['admin_bch_address'] ?? '') ?>" placeholder="bitcoincash:q...">
            </div>
            <div class="bp-field">
              <label class="bp-label">Admin Ethereum / ERC-20 Address</label>
              <input type="text" name="admin_eth_address" class="bp-input bp-mono" value="<?= bp_e($admSettings['admin_eth_address'] ?? '') ?>" placeholder="0x...">
            </div>
            <div class="bp-field">
              <label class="bp-label">BlockBee API Key (Optional Live Forwarding)</label>
              <input type="password" name="blockbee_api_key" class="bp-input bp-mono" value="" placeholder="Stored privately; enter a new key to replace">
            </div>
          </div>

          <hr style="border:none;border-top:1px solid var(--bp-border);margin:16px 0;">
          <h3 style="margin:0 0 6px;font-size:15.5px;">Live Blockchain RPC / Explorer Endpoints &amp; Alerts</h3>
          <p class="bp-subtle" style="font-size:12px;margin:0 0 12px;">
            Pre-configured and active by default out of the box. You do not need to paste or configure anything manually unless you prefer to connect your own private node.
          </p>
          <div class="bp-grid-2">
            <div class="bp-field">
              <label class="bp-label">BTC Esplora / Mempool API</label>
              <input type="url" name="btc_rpc_or_api_url" class="bp-input bp-mono" value="" placeholder="Default active: https://mempool.space/api">
              <div class="bp-subtle" style="font-size:11px;margin-top:3px;">Active default: <code class="bp-mono">https://mempool.space/api</code> (with automatic Blockstream Esplora failover). Leave blank to keep default.</div>
            </div>
            <div class="bp-field">
              <label class="bp-label">Ethereum JSON-RPC URL</label>
              <input type="url" name="eth_rpc_url" class="bp-input bp-mono" value="" placeholder="Default active: https://cloudflare-eth.com">
              <div class="bp-subtle" style="font-size:11px;margin-top:3px;">Active default: <code class="bp-mono">https://cloudflare-eth.com</code>. Leave blank to keep default, or enter custom RPC (Infura, Alchemy, etc.).</div>
            </div>
            <div class="bp-field">
              <label class="bp-label">Sender Email (Mail From)</label>
              <input type="email" name="mail_from_address" class="bp-input bp-mono" value="<?= bp_e($admSettings['mail_from_address'] ?? '') ?>" placeholder="security@yourdomain.com">
            </div>
            <div class="bp-field">
              <label class="bp-label">Admin Security Alert Email</label>
              <input type="email" name="admin_alert_email" class="bp-input bp-mono" value="<?= bp_e($admSettings['admin_alert_email'] ?? '') ?>" placeholder="alerts@yourdomain.com">
            </div>
          </div>

          <h3 style="font-size:14px;margin:20px 0 10px;color:var(--bp-text-primary, #fff);">SMTP Outbound Email Server (Optional)</h3>
          <p class="bp-subtle" style="font-size:12px;margin:0 0 12px;">Configure direct SMTP to reliably deliver password reset links and security alerts without relying on server PHP mail().</p>
          <div class="bp-grid-2">
            <div class="bp-field">
              <label class="bp-label">SMTP Host</label>
              <input type="text" name="smtp_host" class="bp-input bp-mono" value="<?= bp_e($admSettings['smtp_host'] ?? '') ?>" placeholder="smtp.gmail.com or mail.yourdomain.com">
            </div>
            <div class="bp-field">
              <label class="bp-label">SMTP Port</label>
              <input type="number" name="smtp_port" class="bp-input bp-mono" value="<?= bp_e($admSettings['smtp_port'] ?? '587') ?>" placeholder="587">
            </div>
            <div class="bp-field">
              <label class="bp-label">SMTP Username</label>
              <input type="text" name="smtp_user" class="bp-input bp-mono" value="<?= bp_e($admSettings['smtp_user'] ?? '') ?>" placeholder="user@yourdomain.com">
            </div>
            <div class="bp-field">
              <label class="bp-label">SMTP Password</label>
              <input type="password" name="smtp_pass" class="bp-input bp-mono" value="" placeholder="Leave blank to keep current password">
            </div>
            <div class="bp-field">
              <label class="bp-label">Encryption (TLS / SSL / None)</label>
              <select name="smtp_secure" class="bp-input">
                <option value="tls" <?= ($admSettings['smtp_secure'] ?? 'tls') === 'tls' ? 'selected' : '' ?>>TLS (STARTTLS - Port 587)</option>
                <option value="ssl" <?= ($admSettings['smtp_secure'] ?? '') === 'ssl' ? 'selected' : '' ?>>SSL (Port 465)</option>
                <option value="none" <?= ($admSettings['smtp_secure'] ?? '') === 'none' ? 'selected' : '' ?>>None (Plain - Port 25)</option>
              </select>
            </div>
          </div>

          <button type="submit" class="bp-btn bp-btn-primary" style="margin-top:16px;">Save Live Gateway Settings</button>
        </form>
      </section>

      <!-- 12. ADMIN: DEDICATED PROFILE & SITE LOGO MANAGEMENT -->
      <section data-spa-panel="admin_profile" class="bp-hidden">
        <?= Guide::render('admin_profile') ?>

        <div class="bp-row-between bp-mb-4">
          <div>
            <h1 style="margin:0;font-size:22px;">Administrator Profile &amp; Brand Settings</h1>
            <div class="bp-muted" style="font-size:13.5px;">Manage your dedicated admin account, security credentials, and site logo</div>
          </div>
          <span class="bp-badge bp-badge-success">Super Admin Role</span>
        </div>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:20px;">
          <!-- Card 1: Site Logo & Brand Identity Upload -->
          <div class="bp-card">
            <h2 style="margin:0 0 12px;font-size:16px;display:flex;align-items:center;gap:8px;">
              <?= Icons::svg('server', 16) ?>
              <span>Site Logo &amp; Visual Branding</span>
            </h2>
            <p class="bp-muted" style="font-size:12.5px;margin:0 0 16px;">
              Upload your official platform logo (transparent PNG, WebP, SVG, or JPG). The logo is rendered dynamically across landing, dashboard, and checkout.
            </p>

            <div style="background:var(--bp-bg);border:1px dashed var(--bp-border);border-radius:12px;padding:20px;text-align:center;margin-bottom:16px;">
              <div style="margin-bottom:12px;">
                <img id="bp-admin-logo-preview" src="<?= bp_e(Settings::get('custom_logo_url') ? bp_url(ltrim(Settings::get('custom_logo_url'), '/')) : bp_url('assets/logo.png')) ?>" alt="Site Logo Preview" style="max-height:85px;max-width:240px;object-fit:contain;background:transparent;filter:drop-shadow(0 4px 12px rgba(0,0,0,0.15));" onerror="this.onerror=null;this.src='<?= bp_e(bp_url('assets/logo.png')) ?>';">
              </div>
              <div class="bp-subtle" style="font-size:12px;margin-bottom:12px;">Current Active Site Logo (Transparent Background)</div>
              <div class="bp-flex-gap" style="justify-content:center;gap:10px;">
                <label class="bp-btn bp-btn-primary bp-btn-sm" style="cursor:pointer;margin:0;">
                  <?= Icons::svg('plus', 14) ?><span>Upload New Logo</span>
                  <input type="file" id="bp-admin-logo-file" accept="image/png,image/jpeg,image/webp,image/svg+xml" style="display:none;" onchange="BP.handleLogoUpload(this)">
                </label>
                <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" onclick="BP.resetLogoToDefault()">
                  <?= Icons::svg('refresh', 14) ?><span>Reset to Seeded Logo</span>
                </button>
              </div>
            </div>

            <form id="bp-form-admin-logo-url" onsubmit="event.preventDefault(); BP.saveLogoUrl(this);">
              <div class="bp-field">
                <label class="bp-label">Custom Logo Image URL (Optional Direct Link)</label>
                <div style="display:flex;gap:8px;">
                  <input type="text" name="custom_logo_url" id="bp-admin-logo-url-input" class="bp-input" value="<?= bp_e(Settings::get('custom_logo_url') ?: bp_url('assets/logo.png')) ?>" placeholder="/assets/logo.png or https://...">
                  <button type="submit" class="bp-btn bp-btn-secondary">Save URL</button>
                </div>
                <div class="bp-subtle" style="font-size:11.5px;margin-top:4px;">Supported: Transparent PNG, WebP, SVG, JPG (Max 3MB).</div>
              </div>
            </form>
          </div>

          <!-- Card 2: Administrator Profile & Account Info -->
          <div class="bp-card">
            <h2 style="margin:0 0 12px;font-size:16px;display:flex;align-items:center;gap:8px;">
              <?= Icons::svg('user', 16) ?>
              <span>Administrator Account</span>
            </h2>
            <form id="bp-form-admin-profile" onsubmit="event.preventDefault(); BP.saveAdminProfile(this);">
              <div class="bp-field">
                <label class="bp-label">Super Admin Display Name</label>
                <input type="text" name="name" class="bp-input" value="<?= bp_e($user['name']) ?>" required>
              </div>
              <div class="bp-field">
                <label class="bp-label">Primary Login Email</label>
                <input type="email" name="email" class="bp-input" value="<?= bp_e($user['email']) ?>" required>
              </div>
              <div class="bp-field">
                <label class="bp-label">Security &amp; Emergency Alert Email</label>
                <input type="email" name="admin_alert_email" class="bp-input" value="<?= bp_e($admSettings['admin_alert_email'] ?? '') ?>" placeholder="security-alerts@yourdomain.com">
                <div class="bp-subtle" style="font-size:11.5px;margin-top:4px;">Receives critical cPHulk lockouts, brute-force alerts, and deletion request notifications.</div>
              </div>
              <button type="submit" class="bp-btn bp-btn-primary bp-btn-block bp-mt-3">
                <?= Icons::svg('check', 15) ?><span>Save Profile Details</span>
              </button>
            </form>
          </div>

          <!-- Card 3: Password & Security PIN Management -->
          <div class="bp-card">
            <h2 style="margin:0 0 12px;font-size:16px;display:flex;align-items:center;gap:8px;">
              <?= Icons::svg('key', 16) ?>
              <span>Security Credentials &amp; Master PIN</span>
            </h2>
            <form id="bp-form-admin-security" onsubmit="event.preventDefault(); BP.saveAdminSecurity(this);">
              <div class="bp-card-compact bp-mb-3" style="background:var(--bp-bg);border:1px solid var(--bp-border);">
                <div style="font-weight:700;font-size:12.5px;margin-bottom:6px;">Change Administrator Password</div>
                <div class="bp-field" style="margin-bottom:8px;">
                  <input type="password" name="current_password" class="bp-input" placeholder="Current Admin Password">
                </div>
                <div class="bp-field" style="margin-bottom:0;">
                  <input type="password" name="new_password" class="bp-input" placeholder="New Password (min 8 chars)">
                </div>
              </div>

              <div class="bp-card-compact bp-mb-3" style="background:var(--bp-bg);border:1px solid var(--bp-border);">
                <div style="font-weight:700;font-size:12.5px;margin-bottom:6px;">Rotate 6-Digit Master Security PIN</div>
                <div class="bp-field" style="margin-bottom:8px;">
                  <input type="password" name="current_pin" maxlength="6" class="bp-input bp-mono" placeholder="Current 6-Digit PIN">
                </div>
                <div class="bp-field" style="margin-bottom:0;">
                  <input type="password" name="new_pin" maxlength="6" class="bp-input bp-mono" placeholder="New 6-Digit PIN">
                </div>
              </div>

              <button type="submit" class="bp-btn bp-btn-secondary bp-btn-block">
                <?= Icons::svg('shield', 15) ?><span>Update Credentials</span>
              </button>
            </form>
          </div>

          <!-- Card 4: Platform Fee Treasury Payout Wallets -->
          <div class="bp-card">
            <h2 style="margin:0 0 12px;font-size:16px;display:flex;align-items:center;gap:8px;">
              <?= Icons::svg('wallet', 16) ?>
              <span>Platform Fee Treasury Wallets</span>
            </h2>
            <p class="bp-muted" style="font-size:12.5px;margin:0 0 14px;">
              Receiving addresses for collecting platform fee revenue sweeps and merchant manual deposit sweeps.
            </p>
            <form id="bp-form-admin-treasury" onsubmit="event.preventDefault(); BP.saveAdminTreasury(this);">
              <div class="bp-field" style="margin-bottom:8px;">
                <label class="bp-label" style="font-size:11.5px;">Bitcoin Treasury (SegWit / Bech32)</label>
                <input type="text" name="admin_btc_address" class="bp-input bp-mono" style="font-size:12px;" value="<?= bp_e($admSettings['admin_btc_address'] ?? '') ?>" placeholder="bc1q...">
              </div>
              <div class="bp-field" style="margin-bottom:8px;">
                <label class="bp-label" style="font-size:11.5px;">Litecoin Treasury (Bech32)</label>
                <input type="text" name="admin_ltc_address" class="bp-input bp-mono" style="font-size:12px;" value="<?= bp_e($admSettings['admin_ltc_address'] ?? '') ?>" placeholder="ltc1q...">
              </div>
              <div class="bp-field" style="margin-bottom:8px;">
                <label class="bp-label" style="font-size:11.5px;">Ethereum Treasury (EIP-55)</label>
                <input type="text" name="admin_eth_address" class="bp-input bp-mono" style="font-size:12px;" value="<?= bp_e($admSettings['admin_eth_address'] ?? '') ?>" placeholder="0x...">
              </div>
              <div class="bp-field" style="margin-bottom:8px;">
                <label class="bp-label" style="font-size:11.5px;">Tron USDT-TRC20 Treasury (Base58Check)</label>
                <input type="text" name="admin_usdt_trc20_address" class="bp-input bp-mono" style="font-size:12px;" value="<?= bp_e($admSettings['admin_usdt_trc20_address'] ?? '') ?>" placeholder="T...">
              </div>
              <button type="submit" class="bp-btn bp-btn-primary bp-btn-block bp-mt-2">
                <?= Icons::svg('check', 15) ?><span>Save Treasury Addresses</span>
              </button>
            </form>
          </div>
        </div>
      </section>
    <?php endif; ?>

  <?php endif; ?>
  </main>
</div>

<?php if (empty($initialState['pending_deletion'])): ?>
<!-- Mobile-First Sticky Bottom Navigation Bar (Crisp Vector Icons) -->
<nav class="bp-mobile-nav" aria-label="Primary Mobile Navigation">
  <?php if ($isAdmin): ?>
    <button type="button" class="bp-mobile-tab active" data-spa-tab="admin_merchants">
      <?= Icons::svg('users', 20) ?><span>Merchants</span>
    </button>
    <button type="button" class="bp-mobile-tab" data-spa-tab="admin_transactions">
      <?= Icons::svg('history', 20) ?><span>Ledger</span>
    </button>
    <button type="button" class="bp-mobile-fab" data-open-modal="bp-modal-new-invoice" aria-label="New Invoice" title="New Invoice">
      <?= Icons::svg('plus', 22) ?>
    </button>
    <button type="button" class="bp-mobile-tab" data-spa-tab="admin_kyc">
      <?= Icons::svg('shield', 20) ?><span>KYC</span>
    </button>
    <button type="button" class="bp-mobile-tab" data-toggle-drawer aria-label="More Navigation Menu" title="More Navigation Menu">
      <?= Icons::svg('menu', 20) ?><span>Menu</span>
    </button>
  <?php else: ?>
    <button type="button" class="bp-mobile-tab active" data-spa-tab="overview">
      <?= Icons::svg('grid', 20) ?><span>Overview</span>
    </button>
    <button type="button" class="bp-mobile-tab" data-spa-tab="invoices">
      <?= Icons::svg('receipt', 20) ?><span>Invoices</span>
    </button>
    <button type="button" class="bp-mobile-fab" data-open-modal="bp-modal-new-invoice" aria-label="New Invoice" title="New Invoice">
      <?= Icons::svg('plus', 22) ?>
    </button>
    <button type="button" class="bp-mobile-tab" data-spa-tab="wallets">
      <?= Icons::svg('wallet', 20) ?><span>Wallets</span>
    </button>
    <button type="button" class="bp-mobile-tab" data-toggle-drawer aria-label="More Navigation Menu" title="More Navigation Menu">
      <?= Icons::svg('menu', 20) ?><span>Menu</span>
    </button>
  <?php endif; ?>
</nav>
<?php endif; ?>

<!-- MODAL: + New Invoice -->
<div id="bp-modal-new-invoice" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="padding:22px;">
    <div class="bp-row-between bp-mb-4">
      <h3 style="margin:0;font-size:18px;">Create Crypto Invoice</h3>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal aria-label="Close">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>
    <form id="bp-form-new-invoice">
      <div class="bp-grid-2">
        <div class="bp-field">
          <label class="bp-label">Amount</label>
          <input type="number" step="0.01" min="0.50" name="fiat_amount" class="bp-input" value="25.00" required>
        </div>
        <div class="bp-field">
          <label class="bp-label">Fiat Currency</label>
          <select name="fiat_currency" class="bp-select">
            <option value="USD">USD ($)</option>
            <option value="NGN">NGN (&#8358;)</option>
            <option value="EUR">EUR (&euro;)</option>
            <option value="GBP">GBP (&pound;)</option>
          </select>
        </div>
      </div>

      <div class="bp-field">
        <label class="bp-label">Accept Coin</label>
        <select name="currency" class="bp-select">
          <?php foreach ($coins as $sym => $meta): ?>
            <option value="<?= bp_e($sym) ?>"><?= bp_e($meta['name']) ?> (<?= bp_e($sym) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="bp-grid-2">
        <div class="bp-field">
          <label class="bp-label">Order ID (Optional)</label>
          <input type="text" name="order_id" class="bp-input" placeholder="ORD-1024">
        </div>
        <div class="bp-field">
          <label class="bp-label">Title / Item</label>
          <input type="text" name="title" class="bp-input" placeholder="Order Payment">
        </div>
      </div>

      <div class="bp-subtle" style="font-size:11.5px;margin-bottom:14px;color:#94a3b8;display:flex;align-items:center;gap:6px;">
        <?= Icons::svg('clock', 14) ?>
        <span>Invoices include a guaranteed 30-minute rate lock and automatically expire after 30 minutes if unpaid.</span>
      </div>

      <button type="submit" class="bp-btn bp-btn-primary bp-btn-block">
        <span>Generate Payment Page</span>
        <?= Icons::svg('arrow-right', 16) ?>
      </button>
    </form>
  </div>
</div>

<!-- MODAL: Request Prefund Balance Refund -->
<div id="bp-modal-request-prefund-refund" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="padding:24px;max-width:480px;">
    <div class="bp-row-between bp-mb-3">
      <div>
        <h3 style="margin:0;font-size:18px;">Request Prefund Refund</h3>
        <div class="bp-subtle" style="font-size:12px;">100% Refund Guarantee &bull; Disbursed within 1-2 business days</div>
      </div>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal aria-label="Close">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>
    <form id="bp-form-request-prefund-refund">
      <div class="bp-field">
        <label class="bp-label">Refund Amount (USD)</label>
        <input type="number" step="0.01" min="0.10" id="bp-refund-usd-amount" name="amount" class="bp-input" value="<?= bp_e($initialState['prefund_balance'] ?? '0.00') ?>" required>
        <small class="bp-subtle" style="font-size:11.5px;">Current available balance: $<span data-bind="prefund_balance"><?= bp_e($initialState['prefund_balance']) ?></span> USD</small>
      </div>
      <div class="bp-field">
        <label class="bp-label">Payout Method</label>
        <select name="payout_method" class="bp-input" id="bp-refund-method-select">
          <option value="crypto">Cryptocurrency (USDT-TRC20, BTC, LTC)</option>
          <option value="bank">Nigerian Bank Account (NGN Instant Transfer)</option>
        </select>
      </div>
      <div class="bp-field">
        <label class="bp-label" id="bp-refund-dest-label">Recipient Payout Destination</label>
        <input type="text" name="destination" class="bp-input" placeholder="e.g. USDT-TRC20 Address or Bank Name & Account Number" required>
        <small class="bp-subtle" style="font-size:11px;">Enter your crypto wallet address or Bank Name, Account Name and Account Number.</small>
      </div>
      <div class="bp-row-between bp-mt-4">
        <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal>Cancel</button>
        <button type="submit" class="bp-btn bp-btn-primary">Submit Refund Request</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: + Connect Wallet (xPub / Address) -->
<div id="bp-modal-add-wallet" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="padding:22px;">
    <div class="bp-row-between bp-mb-4">
      <h3 style="margin:0;font-size:18px;">Connect Non-Custodial Wallet</h3>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal aria-label="Close">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>
    <form id="bp-form-add-wallet">
      <div class="bp-grid-2">
        <div class="bp-field">
          <label class="bp-label">Cryptocurrency</label>
          <select id="bp-wallet-coin-select" name="coin_symbol" class="bp-select">
            <?php foreach ($coins as $sym => $meta): ?>
              <option value="<?= bp_e($sym) ?>"><?= bp_e($sym) ?> — <?= bp_e($meta['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="bp-field">
          <label class="bp-label">Label</label>
          <input type="text" name="wallet_label" class="bp-input" placeholder="Ledger / Electrum / Trust Wallet">
        </div>
      </div>

      <div class="bp-field">
        <div class="bp-row-between bp-mb-1">
          <label class="bp-label" style="margin:0;">Account Extended Public Key (<code class="bp-mono">zpub</code>/<code class="bp-mono">xpub</code>) or Receiving Address</label>
          <div class="bp-flex-gap">
            <button type="button" class="bp-btn bp-btn-ghost bp-btn-xs" data-open-modal="bp-modal-wallets-guide" style="font-size:11px;padding:2px 6px;color:var(--bp-accent);text-decoration:underline;">Follow Full Guide</button>
            <a href="/docs/how-to-get-xpub-zpub" download="HOW_TO_GET_XPUB_ZPUB.md" style="font-size:11.5px;color:#c27848;text-decoration:underline;" title="Download step-by-step export guide for Exodus, Sparrow, BlueWallet, Ledger, Electrum">Where do I get my xPub/zPub?</a>
          </div>
        </div>
        <textarea id="bp-wallet-xpub-input" name="xpub_key" rows="3" class="bp-textarea bp-mono" style="font-size:12.5px;" placeholder="Paste a coin-specific public account key OR matching receiving address (bc1q..., ltc1q..., 0x..., T...)" required></textarea>
        <p class="bp-subtle" style="font-size:12px;margin:6px 0 0;">Public keys derive m/0/index. Preview and compare them in your wallet before saving. A direct/static address needs manual invoice review unless a provider creates a verified unique forwarding address. Never paste a seed or private key.</p>
      </div>

      <div id="bp-wallet-preview-box" class="bp-card-compact bp-hidden bp-mb-4" style="background:var(--bp-surface-elevated);"></div>

      <div class="bp-grid-2">
        <button type="button" id="bp-btn-preview-derivation" class="bp-btn bp-btn-secondary">Verify Derived Addresses</button>
        <button type="submit" class="bp-btn bp-btn-primary">Save Live Wallet</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: Follow Full Guide (Non-Custodial xPub / zPub Tutorial Popup) -->
<div id="bp-modal-wallets-guide" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="max-width:880px;max-height:90vh;overflow-y:auto;padding:22px;">
    <div class="bp-row-between bp-mb-3" style="border-bottom:1px solid var(--bp-border);padding-bottom:12px;">
      <div style="display:flex;align-items:center;gap:10px;">
        <div style="width:38px;height:38px;border-radius:10px;background:rgba(16,185,129,0.12);color:var(--bp-accent);display:flex;align-items:center;justify-content:center;flex-shrink:0;">
          <?= Icons::svg('wallet', 20) ?>
        </div>
        <div>
          <h3 style="margin:0;font-size:18px;">Non-Custodial Wallet Setup &middot; Full Guide</h3>
          <div class="bp-muted" style="font-size:12.5px;">Step-by-step instructions for exporting and connecting your watch-only master keys</div>
        </div>
      </div>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal aria-label="Close">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>

    <?= Guide::render('wallets') ?>

    <div class="bp-row-between bp-mt-4" style="border-top:1px solid var(--bp-border);padding-top:14px;">
      <a href="/docs/how-to-get-xpub-zpub" download="HOW_TO_GET_XPUB_ZPUB.md" class="bp-btn bp-btn-ghost bp-btn-sm" style="border:1px solid var(--bp-border);">
        <?= Icons::svg('download', 14) ?><span>Download Reference Guide (.md)</span>
      </a>
      <div class="bp-flex-gap">
        <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal>Close</button>
        <button type="button" class="bp-btn bp-btn-primary bp-btn-sm" data-close-modal data-open-modal="bp-modal-add-wallet">
          <?= Icons::svg('plus', 14) ?><span>+ Connect Wallet Now</span>
        </button>
      </div>
    </div>
  </div>
</div>

<!-- MODAL: Admin Credit Adjustment -->
<?php if ($isAdmin): ?>
<div id="bp-modal-admin-credit" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="padding:22px;max-width:400px;">
    <div class="bp-row-between bp-mb-4">
      <h3 style="margin:0;font-size:17px;">Credit <span id="bp-adm-credit-name">Merchant</span></h3>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal aria-label="Close">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>
    <form id="bp-form-admin-credit">
      <input type="hidden" id="bp-adm-credit-uid" name="user_id" value="">
      <div class="bp-field">
        <label class="bp-label">USD Amount (negative to debit)</label>
        <input type="number" step="0.50" name="amount" class="bp-input" value="20.00" required>
      </div>
      <div class="bp-field">
        <label class="bp-label">Note</label>
        <input type="text" name="note" class="bp-input" value="Manual admin credit top-up">
      </div>
      <button type="submit" class="bp-btn bp-btn-primary bp-btn-block">Apply Credit</button>
    </form>
  </div>
</div>

<!-- MODAL: Admin Edit Merchant Details -->
<div id="bp-modal-admin-edit-merchant" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="padding:22px;max-width:520px;">
    <div class="bp-row-between bp-mb-4">
      <div>
        <h3 style="margin:0;font-size:18px;">Edit Merchant Details</h3>
        <div class="bp-subtle" style="font-size:12px;">Update profile, business name, and gateway settings.</div>
      </div>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal aria-label="Close">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>
    <form id="bp-form-admin-edit-merchant">
      <input type="hidden" id="bp-adm-edit-uid" name="user_id" value="">
      <div class="bp-field">
        <label class="bp-label">Full Name</label>
        <input type="text" id="bp-adm-edit-name" name="name" class="bp-input" required>
      </div>
      <div class="bp-field">
        <label class="bp-label">Email Address</label>
        <input type="email" id="bp-adm-edit-email" name="email" class="bp-input" required>
      </div>
      <div class="bp-field">
        <label class="bp-label">Company / Business Name (Optional)</label>
        <input type="text" id="bp-adm-edit-company" name="company_name" class="bp-input" placeholder="e.g. Acme Payments Ltd">
      </div>
      <div class="bp-field">
        <label class="bp-label">Webhook Callback URL (Optional)</label>
        <input type="url" id="bp-adm-edit-callback" name="callback_url" class="bp-input" placeholder="https://merchant.example.com/webhook">
      </div>
      <div class="bp-grid-2">
        <div class="bp-field">
          <label class="bp-label">Account Status</label>
          <select id="bp-adm-edit-status" name="status" class="bp-input">
            <option value="active">Active</option>
            <option value="suspended">Suspended</option>
            <option value="locked">Locked</option>
          </select>
        </div>
        <div class="bp-field">
          <label class="bp-label">Custom FX Markup %</label>
          <input type="number" step="0.05" min="0.00" max="1.00" id="bp-adm-edit-markup" name="exchange_markup_percent" class="bp-input" value="0.00">
          <small class="bp-subtle" style="font-size:11px;">Max 1.00% markup</small>
        </div>
      </div>
      <div class="bp-field bp-mt-2">
        <label style="display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;">
          <input type="checkbox" id="bp-adm-edit-notifications" name="enable_login_notifications" value="1">
          <span>Enable login security email notifications</span>
        </label>
      </div>
      <div class="bp-row-between bp-mt-4">
        <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal>Cancel</button>
        <button type="submit" class="bp-btn bp-btn-primary">Save Merchant Details</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: Admin Reset Merchant Password -->
<div id="bp-modal-admin-reset-pwd" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="padding:22px;max-width:440px;">
    <div class="bp-row-between bp-mb-3">
      <div>
        <h3 style="margin:0;font-size:18px;">Reset Merchant Password</h3>
        <div class="bp-subtle" style="font-size:12px;">Merchant: <strong id="bp-adm-reset-pwd-name"></strong></div>
      </div>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal aria-label="Close">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>
    <form id="bp-form-admin-reset-pwd">
      <input type="hidden" id="bp-adm-reset-pwd-uid" name="user_id" value="">
      <p class="bp-muted" style="font-size:12.5px;margin-bottom:14px;">
        Leave blank to auto-generate a secure random 16-character password, or enter a custom new password (minimum 8 characters).
      </p>
      <div class="bp-field">
        <div class="bp-row-between bp-mb-1">
          <label class="bp-label" style="margin:0;">New Password</label>
          <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" id="bp-adm-gen-pwd-btn" style="padding:2px 8px;font-size:11.5px;">
            <?= Icons::svg('zap', 12) ?> <span>Generate Random</span>
          </button>
        </div>
        <div style="position:relative;">
          <input type="text" id="bp-adm-reset-new-password" name="new_password" class="bp-input bp-mono" placeholder="Auto-generate or enter custom password" style="padding-right:70px;">
          <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" id="bp-adm-copy-pwd-btn" style="position:absolute;right:4px;top:4px;bottom:4px;padding:2px 8px;font-size:11.5px;" title="Copy to clipboard">
            <?= Icons::svg('copy', 13) ?>
          </button>
        </div>
      </div>
      <div id="bp-adm-reset-pwd-result" class="bp-hidden bp-card-compact bp-mb-3" style="background:#090d16;border:1px solid #10b981;border-radius:8px;padding:10px 12px;">
        <span class="bp-badge bp-badge-success bp-mb-1">Password Reset Successful</span>
        <div class="bp-subtle" style="font-size:12px;">Copy this temporary password and deliver it to the merchant securely:</div>
        <div class="bp-mono" id="bp-adm-reset-pwd-display" style="font-size:13.5px;color:#10b981;font-weight:700;word-break:break-all;margin-top:4px;"></div>
      </div>
      <div class="bp-row-between bp-mt-4">
        <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal>Close</button>
        <button type="submit" id="bp-adm-reset-pwd-submit" class="bp-btn bp-btn-primary">Confirm Password Reset</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- MODAL: + New Company Sub-Account -->
<div id="bp-modal-new-company" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="padding:22px;max-width:540px;">
    <div class="bp-row-between bp-mb-4">
      <h3 style="margin:0;font-size:18px;">Create New Company Sub-Account</h3>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal aria-label="Close">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>
    <form id="bp-form-new-company" onsubmit="event.preventDefault(); BP.createCompany(this);">
      <div class="bp-field">
        <label class="bp-label">Company Legal / Trading Name</label>
        <input type="text" name="company_name" class="bp-input" placeholder="e.g. Acme Logistics Ltd" required minlength="2" maxlength="100">
      </div>
      <div class="bp-field">
        <label class="bp-label">Company Contact Email (Unique)</label>
        <input type="email" name="email" class="bp-input" placeholder="e.g. billing@acme-logistics.com" required>
        <p class="bp-subtle" style="font-size:11.5px;margin:4px 0 0;">
          Used for company communications and billing. No password required: sub-accounts are locked with an automated internal cryptographic hash and accessed exclusively via your authenticated master account.
        </p>
      </div>
      <div class="bp-grid-2">
        <div class="bp-field">
          <label class="bp-label">Revenue Cut to Main Account (%)</label>
          <input type="number" step="0.1" min="0" max="50" name="parent_cut_percent" class="bp-input" value="5.0" placeholder="5.00">
          <p class="bp-subtle" style="font-size:11.5px;margin:4px 0 0;">
            Percentage (0%–50%) automatically credited to your master balance on each confirmed customer transaction.
          </p>
        </div>
        <div class="bp-field">
          <label class="bp-label">Settlement Mode</label>
          <select name="parent_cut_mode" class="bp-input">
            <option value="balance_credit">Instant Balance Credit</option>
            <option value="payout_ledger">Consolidated Revenue Ledger</option>
          </select>
          <p class="bp-subtle" style="font-size:11.5px;margin:4px 0 0;">
            Instant credit deposits USD revenue straight into your primary prefund balance.
          </p>
        </div>
      </div>
      <div class="bp-card-compact bp-mb-4" style="background:rgba(59,130,246,0.06);border:1px solid rgba(59,130,246,0.2);">
        <div style="font-size:12px;color:var(--bp-text);line-height:1.5;">
          <strong>Immediate Compliance Setup:</strong> Once created, you will be redirected to complete KYC/KYB compliance verification immediately. Sub-accounts cannot access the dashboard or accept payments until identity review is approved.
        </div>
      </div>
      <button type="submit" class="bp-btn bp-btn-primary bp-btn-block">
        <?= Icons::svg('plus', 15) ?><span>Create Company Sub-Account</span>
      </button>
    </form>
  </div>
</div>

<!-- MODAL: Edit Company Cut & Settings -->
<div id="bp-modal-edit-company" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="padding:22px;max-width:480px;">
    <div class="bp-row-between bp-mb-4">
      <h3 style="margin:0;font-size:18px;">Configure Company Revenue Cut</h3>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal aria-label="Close">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>
    <form id="bp-form-edit-company" onsubmit="event.preventDefault(); BP.updateCompany(this);">
      <input type="hidden" name="company_id" id="bp-edit-company-id">
      <div class="bp-field">
        <label class="bp-label">Company Name</label>
        <input type="text" name="company_name" id="bp-edit-company-name" class="bp-input" required minlength="2" maxlength="100">
      </div>
      <div class="bp-field">
        <label class="bp-label">Percentage Cut to Main Account (%)</label>
        <input type="number" step="0.1" min="0" max="50" name="parent_cut_percent" id="bp-edit-company-cut" class="bp-input" required>
        <p class="bp-subtle" style="font-size:12px;margin:5px 0 0;">
          Configured percentage (0% to 50%) credited to your primary master balance on every future customer transaction.
        </p>
      </div>
      <div class="bp-field">
        <label class="bp-label">Settlement Mode</label>
        <select name="parent_cut_mode" id="bp-edit-company-mode" class="bp-input">
          <option value="balance_credit">Instant Balance Credit</option>
          <option value="payout_ledger">Consolidated Revenue Ledger</option>
        </select>
      </div>
      <button type="submit" class="bp-btn bp-btn-primary bp-btn-block bp-mt-3">
        <?= Icons::svg('check', 15) ?><span>Save Company Settings</span>
      </button>
    </form>
  </div>
</div>

<!-- MODAL: Sub-Account KYC/KYB Options -->
<div id="bp-modal-company-kyc" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="padding:24px;max-width:580px;max-height:90vh;overflow-y:auto;">
    <div class="bp-row-between bp-mb-3">
      <div style="display:flex;align-items:center;gap:10px;">
        <span style="display:inline-flex;align-items:center;justify-content:center;width:34px;height:34px;border-radius:8px;background:rgba(59,130,246,0.12);color:#3b82f6;">
          <?= Icons::svg('shield', 18) ?>
        </span>
        <h3 style="margin:0;font-size:18px;">Complete KYC / KYB Verification</h3>
      </div>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal aria-label="Close">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>
    
    <p class="bp-muted" style="font-size:13px;margin:0 0 16px;line-height:1.5;">
      Verify <strong id="bp-kyc-modal-company-name" style="color:var(--bp-text);">Sub-Account</strong> to unlock payment links, invoices, API gateway credentials, and live operations.
    </p>

    <!-- State A: Primary Master KYC is APPROVED -->
    <div id="bp-kyc-master-approved-section" class="bp-hidden">
      <!-- Option A1: Fast-track with Primary Master KYC -->
      <div class="bp-card-compact bp-mb-3" style="border:1.5px solid rgba(16,185,129,0.35);background:rgba(16,185,129,0.04);padding:16px;border-radius:10px;">
        <div style="display:flex;align-items:flex-start;gap:12px;">
          <div style="width:28px;height:28px;border-radius:50%;background:rgba(16,185,129,0.15);display:flex;align-items:center;justify-content:center;color:#10b981;flex-shrink:0;margin-top:2px;">
            <?= Icons::svg('check', 16) ?>
          </div>
          <div style="flex:1;">
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:3px;flex-wrap:wrap;">
              <span style="font-weight:600;font-size:14px;color:var(--bp-text);">Fast-Track with Primary Master Account KYC</span>
              <span class="bp-badge bp-badge-success" style="font-size:10px;padding:1px 6px;">Master Approved</span>
            </div>
            <div class="bp-subtle" style="font-size:12px;line-height:1.45;margin-bottom:12px;">
              Use your approved Primary Master KYC / KYB identity credentials. Sub-company verification will be approved <strong>instantly</strong> without manual compliance queue delays.
            </div>
            <button type="button" id="bp-btn-verify-master" class="bp-btn bp-btn-primary bp-btn-sm" onclick="BP.submitCompanyKycChoice('primary')">
              <?= Icons::svg('shield', 13) ?><span>Verify Instantly with Master KYC</span>
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- State B: Primary Master KYC is NOT YET APPROVED -->
    <div id="bp-kyc-master-unapproved-section" class="bp-hidden">
      <div class="bp-card-compact bp-mb-3" style="border:1.5px solid rgba(245,158,11,0.35);background:rgba(245,158,11,0.04);padding:16px;border-radius:10px;">
        <div style="display:flex;align-items:flex-start;gap:12px;">
          <div style="width:28px;height:28px;border-radius:50%;background:rgba(245,158,11,0.15);display:flex;align-items:center;justify-content:center;color:#f59e0b;flex-shrink:0;margin-top:2px;">
            <?= Icons::svg('info', 16) ?>
          </div>
          <div style="flex:1;">
            <div style="font-weight:600;font-size:14px;color:var(--bp-text);margin-bottom:3px;">
              Complete Primary Master Account KYC / KYB
            </div>
            <div class="bp-subtle" style="font-size:12px;line-height:1.45;margin-bottom:12px;">
              Your Primary Master Account has not completed KYC/KYB approval yet. You can complete your master account verification directly in this view, or open your master compliance onboarding page. Once verified, all current and future sub-accounts can be instantly approved.
            </div>
            <div class="bp-flex-gap" style="gap:8px;flex-wrap:wrap;">
              <button type="button" class="bp-btn bp-btn-primary bp-btn-sm" onclick="BP.toggleMasterKycInlineForm()">
                <?= Icons::svg('shield', 13) ?><span>Complete Master KYC in this view</span>
              </button>
              <a href="<?= bp_e(bp_url('dashboard?switch_company=0&goto=onboarding')) ?>" class="bp-btn bp-btn-secondary bp-btn-sm" onclick="BP.goToMasterOnboarding(); return false;">
                <span>Open Master Onboarding</span>
              </a>
            </div>
          </div>
        </div>
      </div>

      <!-- INLINE Master KYC Form (revealed when 'Complete Master KYC in this view' is toggled) -->
      <div id="bp-master-kyc-inline-wrap" class="bp-card bp-mb-3 bp-hidden" style="background:var(--bp-card,#0f172a);border:1px solid var(--bp-border);border-radius:10px;padding:16px;">
        <div class="bp-row-between bp-mb-3">
          <strong style="font-size:13.5px;color:var(--bp-text);">Submit Primary Master Account Verification</strong>
          <button type="button" class="bp-btn bp-btn-ghost bp-btn-xs" onclick="BP.toggleMasterKycInlineForm()">Hide</button>
        </div>
        <form id="bp-modal-master-kyc-form" onsubmit="event.preventDefault(); BP.submitModalMasterKyc(this);">
          <input type="hidden" name="_token" value="<?= bp_e(Security::csrfToken()) ?>">
          <input type="hidden" name="camera_nonce" id="bp-modal-camera-nonce" value="<?= bp_e($cameraNonce ?? '') ?>">
          <input type="hidden" name="for_master" value="1">
          <div class="bp-grid-2 bp-mb-2">
            <div class="bp-field">
              <label class="bp-label" style="font-size:11px;">Account Type</label>
              <select name="entity_type" id="bp-modal-kyc-entity" class="bp-select bp-select-sm" onchange="BP.syncModalKycEntity(this)">
                <option value="individual">Individual (KYC)</option>
                <option value="business">Registered Business (KYB)</option>
              </select>
            </div>
            <div class="bp-field">
              <label class="bp-label" style="font-size:11px;">Full Legal Name</label>
              <input type="text" name="legal_name" class="bp-input bp-input-sm" required maxlength="160" placeholder="Full Legal Name">
            </div>
          </div>
          <div id="bp-modal-kyc-business-fields" class="bp-hidden bp-mb-2">
            <div class="bp-field bp-mb-2">
              <label class="bp-label" style="font-size:11px;">Business Registration Number</label>
              <input type="text" name="registration_number" class="bp-input bp-input-sm" maxlength="100" placeholder="RC-123456">
            </div>
            <div class="bp-field bp-mb-2">
              <label class="bp-label" style="font-size:11px;">Registration Certificate (Max 5MB: JPG, PNG, PDF)</label>
              <input type="file" name="business_document" class="bp-input bp-input-sm" accept="image/jpeg,image/png,application/pdf">
            </div>
          </div>
          <div class="bp-grid-2 bp-mb-2">
            <div class="bp-field">
              <label class="bp-label" style="font-size:11px;">Government ID Type</label>
              <select name="document_type" class="bp-select bp-select-sm">
                <option value="drivers_license">Driver's License</option>
                <option value="passport">International Passport</option>
                <option value="government_id">National / Government ID</option>
              </select>
            </div>
            <div class="bp-field">
              <label class="bp-label" style="font-size:11px;">Upload Government ID (Max 5MB)</label>
              <input type="file" name="identity_document" class="bp-input bp-input-sm" accept="image/jpeg,image/png,application/pdf" required>
            </div>
          </div>
          <div class="bp-field bp-mb-2">
            <label class="bp-label" style="font-size:11px;">Camera Selfie Snapshot</label>
            <div class="bp-flex-gap" style="gap:8px;margin-bottom:6px;">
              <button type="button" id="bp-modal-cam-toggle" class="bp-btn bp-btn-secondary bp-btn-sm" onclick="BP.toggleModalCamera()">
                Turn On Camera
              </button>
              <button type="button" id="bp-modal-cam-snap" class="bp-btn bp-btn-primary bp-btn-sm" disabled onclick="BP.takeModalSelfieSnapshot()">
                Take Snapshot
              </button>
            </div>
            <video id="bp-modal-cam-video" autoplay muted playsinline class="bp-hidden" style="width:100%;max-width:240px;aspect-ratio:4/3;object-fit:cover;border-radius:8px;background:#000;"></video>
            <div id="bp-modal-cam-preview-wrap" class="bp-hidden bp-mt-2" style="display:flex;align-items:center;gap:10px;">
              <img id="bp-modal-cam-preview" style="width:60px;height:60px;border-radius:50%;object-fit:cover;border:2px solid #10b981;">
              <span class="bp-subtle" style="font-size:11.5px;color:#10b981;">✓ Live selfie captured</span>
            </div>
            <div id="bp-modal-cam-status" class="bp-subtle" style="font-size:11px;margin-top:4px;">Camera access requires HTTPS and device permission.</div>
          </div>
          <div class="bp-field bp-mb-3">
            <label style="display:flex;align-items:flex-start;gap:8px;font-size:11.5px;">
              <input type="checkbox" name="identity_consent" value="1" required>
              <span>I consent to identity review and automated antivirus scanning for Primary Master KYC verification.</span>
            </label>
          </div>
          <button type="submit" id="bp-btn-modal-submit-master-kyc" class="bp-btn bp-btn-primary bp-btn-block">
            <span>Submit Master Account Identity for Review</span>
          </button>
        </form>
      </div>
    </div>

    <!-- Option: Switch to start a fresh KYC/KYB for the new company -->
    <div class="bp-card-compact" style="border:1px solid var(--bp-border);background:var(--bp-card, #0f172a);padding:16px;border-radius:10px;">
      <div style="display:flex;align-items:flex-start;gap:12px;">
        <div style="width:28px;height:28px;border-radius:50%;background:rgba(59,130,246,0.12);display:flex;align-items:center;justify-content:center;color:#3b82f6;flex-shrink:0;margin-top:2px;">
          <?= Icons::svg('chevron-right', 16) ?>
        </div>
        <div style="flex:1;">
          <div style="font-weight:600;font-size:14px;color:var(--bp-text);margin-bottom:3px;">
            Switch to start a fresh KYC/KYB for the new company
          </div>
          <div class="bp-subtle" style="font-size:12px;line-height:1.45;margin-bottom:12px;">
            Switch into this sub-company to submit dedicated legal entity documents, registration certificates, or director IDs for review.
          </div>
          <button type="button" class="bp-btn bp-btn-secondary bp-btn-sm" onclick="BP.submitCompanyKycChoice('separate')">
            <span>Switch to start a fresh KYC/KYB for the new company</span>
          </button>
        </div>
      </div>
    </div>

  </div>
</div>

<!-- MODAL: Terminate Sub-Account Permanently -->
<div id="bp-modal-terminate-company" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="padding:24px;max-width:500px;border-color:rgba(239,68,68,0.4);">
    <div class="bp-row-between bp-mb-3">
      <div style="display:flex;align-items:center;gap:10px;">
        <span style="display:inline-flex;align-items:center;justify-content:center;width:34px;height:34px;border-radius:8px;background:rgba(239,68,68,0.14);color:#ef4444;">
          <?= Icons::svg('trash', 18) ?>
        </span>
        <h3 style="margin:0;font-size:18px;color:#ef4444;">Terminate Sub-Account</h3>
      </div>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal aria-label="Close">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>

    <div class="bp-card-compact bp-mb-3" style="background:rgba(239,68,68,0.08);border:1px solid rgba(239,68,68,0.3);padding:14px;border-radius:10px;">
      <div style="font-weight:600;color:#ef4444;font-size:13.5px;margin-bottom:5px;">
        ⚠️ Warning: This action is permanent and completely unrecoverable!
      </div>
      <div class="bp-subtle" style="font-size:12px;line-height:1.5;color:var(--bp-text);">
        You are terminating <strong id="bp-term-company-name" style="color:#ef4444;">Sub-Account</strong>.
        All sub-account transaction history, invoices, payment links, merchant wallets, API keys, balance records, and encrypted KYC files will be <strong>permanently destroyed and wiped</strong> from the database and disk storage.
      </div>
    </div>

    <form id="bp-form-terminate-company" onsubmit="event.preventDefault(); BP.terminateCompany(this);">
      <input type="hidden" name="company_id" id="bp-term-company-id">
      <div class="bp-field bp-mb-3">
        <label class="bp-label" style="font-size:12.5px;">To confirm termination, type <strong style="color:#ef4444;letter-spacing:1px;">TERMINATE</strong> in all caps:</label>
        <input type="text" id="bp-term-confirm-text" class="bp-input" required placeholder="TERMINATE" autocomplete="off" style="border-color:rgba(239,68,68,0.4);">
      </div>
      <div class="bp-field bp-mb-3">
        <label class="bp-label" style="font-size:12.5px;">Security PIN (required to authorize account deletion):</label>
        <input type="password" name="security_pin" id="bp-term-security-pin" class="bp-input" required maxlength="12" placeholder="Your Security PIN" autocomplete="off">
      </div>
      <div class="bp-flex-gap bp-mt-4" style="gap:10px;justify-content:flex-end;">
        <button type="button" class="bp-btn bp-btn-ghost" data-close-modal>
          Cancel
        </button>
        <button type="submit" id="bp-btn-confirm-terminate" class="bp-btn bp-btn-danger" style="background:#ef4444;color:#fff;">
          <?= Icons::svg('trash', 15) ?><span>Permanently Terminate Company</span>
        </button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: Security Factor Toggle ON -->
<div id="bp-modal-sec-turn-on" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="padding:22px;max-width:440px;">
    <div class="bp-row-between bp-mb-3">
      <h3 style="margin:0;font-size:17px;display:flex;align-items:center;gap:8px;">
        <span style="color:#10b981;"><?= Icons::svg('check', 18) ?></span>
        <span>Enable Security Factor</span>
      </h3>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal aria-label="Close">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>
    <div class="bp-card-compact bp-mb-3" style="background:var(--bp-bg);border:1px solid var(--bp-border);">
      <div style="font-size:12px;color:var(--bp-muted);">Target: <strong id="bp-toggle-on-target" style="color:#fff;">Admin</strong></div>
      <div style="font-size:12px;color:var(--bp-muted);margin-top:2px;">Feature: <strong id="bp-toggle-on-feature" style="color:var(--bp-accent, #10b981);">Security PIN</strong></div>
    </div>
    <p class="bp-subtle" style="font-size:12.5px;margin:0 0 14px;line-height:1.5;">
      To turn <strong>ON</strong> this security feature, enter your Administrator Security PIN. An email confirmation link will be sent to complete activation.
    </p>
    <form id="bp-form-sec-turn-on" onsubmit="event.preventDefault(); BP.submitToggleTurnOn(this);">
      <input type="hidden" name="target_scope" id="bp-toggle-on-scope" value="admin">
      <input type="hidden" name="target_user_id" id="bp-toggle-on-uid" value="">
      <input type="hidden" name="feature" id="bp-toggle-on-feat-key" value="">
      <input type="hidden" name="action_type" value="turn_on">
      <div class="bp-field">
        <label class="bp-label">Administrator Security PIN</label>
        <input type="password" name="security_pin" id="bp-toggle-on-pin" class="bp-input bp-mono" inputmode="numeric" pattern="[0-9]{6,12}" maxlength="12" autocomplete="off" placeholder="Enter your Security PIN" required>
      </div>
      <div class="bp-flex-gap">
        <button type="submit" class="bp-btn bp-btn-primary" style="flex:1;">
          <?= Icons::svg('shield', 15) ?><span>Verify PIN &amp; Send Confirmation Link</span>
        </button>
        <button type="button" class="bp-btn bp-btn-ghost" data-close-modal>Cancel</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: Security Factor Toggle OFF -->
<div id="bp-modal-sec-turn-off" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="padding:22px;max-width:480px;">
    <div class="bp-row-between bp-mb-3">
      <h3 style="margin:0;font-size:17px;display:flex;align-items:center;gap:8px;">
        <span style="color:#ef4444;"><?= Icons::svg('lock', 18) ?></span>
        <span>Disable Security Factor</span>
      </h3>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal aria-label="Close">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>
    <div class="bp-card-compact bp-mb-3" style="background:rgba(239,68,68,0.06);border:1px solid rgba(239,68,68,0.3);">
      <div style="font-size:12px;color:#fca5a5;">Target: <strong id="bp-toggle-off-target" style="color:#fff;">Admin</strong></div>
      <div style="font-size:12px;color:#fca5a5;margin-top:2px;">Disabling: <strong id="bp-toggle-off-feature" style="color:#ef4444;">Security PIN</strong></div>
    </div>
    <p class="bp-subtle" style="font-size:12px;margin:0 0 14px;line-height:1.5;">
      To turn <strong>OFF</strong> this security feature, authorization requires your <strong>Security PIN</strong>, <strong>Email OTP</strong>, and <strong>Google Authenticator</strong> code, plus an <strong>Email Confirmation Link</strong>.
    </p>
    <div id="bp-toggle-off-otp-notice" class="bp-alert bp-alert-info bp-mb-3 bp-hidden" style="font-size:12px;background:rgba(16,185,129,0.1);border:1px solid rgba(16,185,129,0.3);color:#a7f3d0;padding:10px 14px;border-radius:10px;line-height:1.4;">
      <div style="font-weight:700;margin-bottom:2px;">📬 Please check your email</div>
      <div style="font-size:11px;color:#d1fae5;">An OTP verification code was sent right away to your administrator email. Enter the code below to authorize this update.</div>
    </div>
    <form id="bp-form-sec-turn-off" onsubmit="event.preventDefault(); BP.submitToggleTurnOff(this);">
      <input type="hidden" name="target_scope" id="bp-toggle-off-scope" value="admin">
      <input type="hidden" name="target_user_id" id="bp-toggle-off-uid" value="">
      <input type="hidden" name="feature" id="bp-toggle-off-feat-key" value="">
      <input type="hidden" name="action_type" value="turn_off">
      <div class="bp-field">
        <label class="bp-label">1. Administrator Security PIN</label>
        <input type="password" name="security_pin" id="bp-toggle-off-pin" class="bp-input bp-mono" inputmode="numeric" pattern="[0-9]{6,12}" maxlength="12" autocomplete="off" placeholder="Enter Administrator PIN" required>
      </div>
      <div class="bp-field">
        <label class="bp-label">2. Administrator Email OTP</label>
        <div class="bp-flex-gap">
          <input type="text" name="email_otp" id="bp-toggle-off-otp" class="bp-input bp-mono" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="off" placeholder="6-digit Email OTP" required style="flex:1;">
          <button type="button" class="bp-btn bp-btn-secondary bp-btn-sm" id="bp-btn-send-toggle-otp" onclick="BP.sendToggleOtp();">Send OTP Code</button>
        </div>
      </div>
      <div class="bp-field">
        <label class="bp-label">3. Google Authenticator Code</label>
        <input type="text" name="google_auth" id="bp-toggle-off-ga" class="bp-input bp-mono" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="off" placeholder="6-digit Google Auth Code" required>
      </div>
      <div class="bp-flex-gap bp-mt-4">
        <button type="submit" class="bp-btn bp-btn-danger" style="flex:1;background:#ef4444;border-color:#ef4444;">
          <?= Icons::svg('shield', 15) ?><span>Verify 3 Factors &amp; Send Confirmation Link</span>
        </button>
        <button type="button" class="bp-btn bp-btn-ghost" data-close-modal>Cancel</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL: KYC Document & Selfie Lightbox Preview -->
<div id="bp-modal-kyc-lightbox" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="padding:22px;max-width:820px;width:95%;">
    <div class="bp-row-between bp-mb-3">
      <div>
        <h3 id="bp-kyc-lightbox-title" style="margin:0;font-size:17.5px;">Document Inspection Preview</h3>
        <div id="bp-kyc-lightbox-sub" class="bp-subtle" style="font-size:12px;">Authenticated Decrypted KYC Preview</div>
      </div>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal>&times;</button>
    </div>
    <div id="bp-kyc-lightbox-body" style="background:#020617;border:1px solid var(--bp-border);border-radius:12px;min-height:360px;max-height:70vh;display:flex;align-items:center;justify-content:center;overflow:hidden;margin-bottom:16px;">
      <img id="bp-kyc-lightbox-img" src="" alt="KYC Document Preview" style="max-width:100%;max-height:68vh;object-fit:contain;border-radius:8px;">
      <iframe id="bp-kyc-lightbox-frame" src="" class="bp-hidden" style="width:100%;height:68vh;border:none;border-radius:8px;background:#fff;"></iframe>
    </div>
    <div class="bp-row-between">
      <span class="bp-badge bp-badge-success" style="font-size:11px;">Encrypted At Rest · Verified Admin Access</span>
      <div class="bp-flex-gap">
        <a id="bp-kyc-lightbox-download" href="#" class="bp-btn bp-btn-secondary bp-btn-sm" download>Download File (Optional)</a>
        <button type="button" class="bp-btn bp-btn-primary bp-btn-sm" data-close-modal>Close</button>
      </div>
    </div>
  </div>
</div>

<!-- MODAL: Transaction Details -->
<div id="bp-modal-tx-detail" class="bp-backdrop bp-hidden">
  <div class="bp-modal" style="padding:22px;max-width:540px;">
    <div class="bp-row-between bp-mb-3">
      <div style="display:flex;align-items:center;gap:8px;">
        <div style="width:34px;height:34px;border-radius:8px;background:rgba(56,189,248,0.12);color:#38bdf8;display:flex;align-items:center;justify-content:center;">
          <?= Icons::svg('history', 18) ?>
        </div>
        <div>
          <h3 style="margin:0;font-size:17.5px;">Transaction Details</h3>
          <div class="bp-subtle" style="font-size:11.5px;">Financial ledger entry &amp; audit trail</div>
        </div>
      </div>
      <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-close-modal aria-label="Close">
        <?= Icons::svg('close', 17) ?>
      </button>
    </div>

    <div class="bp-card-compact bp-mb-3" style="background:var(--bp-bg);border:1px solid var(--bp-border);">
      <div class="bp-row-between bp-mb-2">
        <span class="bp-subtle" style="font-size:12px;">Transaction Reference</span>
        <strong class="bp-mono" id="bp-tx-detail-ref" style="font-size:12px;color:var(--bp-text);">--</strong>
      </div>
      <div class="bp-row-between bp-mb-2">
        <span class="bp-subtle" style="font-size:12px;">Category / Type</span>
        <span id="bp-tx-detail-type" class="bp-badge bp-badge-neutral">--</span>
      </div>
      <div class="bp-row-between bp-mb-2">
        <span class="bp-subtle" style="font-size:12px;">Payment Gateway / Rail</span>
        <span id="bp-tx-detail-gateway" class="bp-badge bp-badge-info">--</span>
      </div>
      <div class="bp-row-between bp-mb-2">
        <span class="bp-subtle" style="font-size:12px;">Amount</span>
        <strong class="bp-mono" id="bp-tx-detail-amount" style="font-size:15px;">--</strong>
      </div>
      <div class="bp-row-between bp-mb-2">
        <span class="bp-subtle" style="font-size:12px;">Settlement Status</span>
        <span id="bp-tx-detail-status">--</span>
      </div>
      <div class="bp-row-between bp-mb-2">
        <span class="bp-subtle" style="font-size:12px;">Timestamp</span>
        <span class="bp-subtle" id="bp-tx-detail-time" style="font-size:12px;">--</span>
      </div>
      <div id="bp-tx-detail-merchant-row" class="bp-row-between bp-mb-2 bp-hidden">
        <span class="bp-subtle" style="font-size:12px;">Merchant</span>
        <span id="bp-tx-detail-merchant" style="font-size:12px;font-weight:600;">--</span>
      </div>
      <div class="bp-mt-2" style="border-top:1px solid var(--bp-border);padding-top:8px;">
        <span class="bp-subtle" style="font-size:11.5px;">Description / Memo:</span>
        <div id="bp-tx-detail-desc" style="font-size:12.5px;color:var(--bp-text);margin-top:2px;word-break:break-word;">--</div>
      </div>
      <div id="bp-tx-detail-hash-row" class="bp-mt-2 bp-hidden" style="border-top:1px solid var(--bp-border);padding-top:8px;">
        <span class="bp-subtle" style="font-size:11.5px;">On-Chain Hash / Transaction ID:</span>
        <div class="bp-row-between" style="gap:8px;margin-top:2px;">
          <code class="bp-mono" id="bp-tx-detail-hash" style="font-size:11px;word-break:break-all;color:#38bdf8;">--</code>
          <button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" id="bp-btn-copy-tx-hash" title="Copy Hash">
            <?= Icons::svg('copy', 13) ?>
          </button>
        </div>
      </div>
    </div>

    <div style="display:flex;justify-content:flex-end;">
      <button type="button" class="bp-btn bp-btn-secondary bp-btn-sm" data-close-modal>Close</button>
    </div>
  </div>
</div>

<!-- MODAL: Command Palette (Ctrl+K) -->
<div id="bp-cmd-palette" class="bp-backdrop bp-hidden">
  <div class="bp-modal">
    <div style="padding:12px 14px;border-bottom:1px solid var(--bp-border);display:flex;align-items:center;gap:10px;">
      <?= Icons::svg('search', 17) ?>
      <input id="bp-cmd-input" type="text" class="bp-input" style="border:none;padding:4px 0;min-height:32px;box-shadow:none;" placeholder="Search tabs, actions, API docs, or invoice ID… (Esc to close)">
    </div>
    <div id="bp-cmd-list" style="max-height:340px;overflow-y:auto;"></div>
  </div>
</div>

<script>
  window.BP_SPA_STATE = <?= json_encode($initialState, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<?php
$bodyContent = (string) ob_get_clean();
$pageTitle = 'Dashboard';
$bodyClass = 'bp-theme-light';
require __DIR__ . '/layout.php';
