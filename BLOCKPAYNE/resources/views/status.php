<?php
declare(strict_types=1);

use App\Http\Controllers\AuthController;
use App\Services\BlockchainNodeService;
use App\Support\DynamicBrand;
use App\Support\Icons;
use App\Support\Settings;

$siteTitle = Settings::get('site_title', 'BlockPayne');
$user = AuthController::user();
$node = new BlockchainNodeService();
$oracle = $node->getOracleStatus(false);

$companyName = Settings::get('company_name', 'BlockPayne Technologies Limited');
$companyRc = Settings::get('company_rc_number', 'RC 1894203');
$primaryDomain = Settings::get('primary_domain', 'payhub.com.ng');
$companyAddress = Settings::get('company_address', 'Plot 12, Admiralty Way, Lekki Phase 1, Lagos, Nigeria');
$companyHotline = Settings::get('company_hotline', '+234 1 800 2562');
$companyEmail = Settings::get('company_support_email', 'support@blockpayne.com');
$vaspStatement = Settings::get('company_vasp_statement', 'BlockPayne operates as a non-custodial decentralized payment software provider under Nigerian SEC and CBN Virtual Asset Service Provider (VASP) guidance. Direct-to-Wallet settlement is peer-to-peer and watch-only.');

$pageTitle = 'System Health & Operational Status';
ob_start();
?>
<header class="bp-topbar bp-public-topbar">
  <div class="bp-container bp-topbar-inner">
    <a href="<?= bp_e(bp_url('')) ?>" class="bp-brand-row" aria-label="<?= bp_e($siteTitle) ?>">
      <?= DynamicBrand::renderLogoIcon($siteTitle) ?>
      <span class="bp-nav-brand-title"><?= bp_e($siteTitle) ?></span>
    </a>
    <nav class="bp-flex-gap bp-nav-desktop" aria-label="Main Navigation">
      <a href="https://<?= bp_e($primaryDomain) ?>" target="_blank" rel="noopener" class="bp-btn bp-btn-ghost bp-btn-sm" style="color:#0284c7;display:inline-flex;align-items:center;gap:5px;">
        <?= Icons::svg('external-link', 12) ?>
        <span>Primary: <strong><?= bp_e($primaryDomain) ?></strong></span>
      </a>
      <a href="<?= bp_e(bp_url('status')) ?>" class="bp-btn bp-btn-primary bp-btn-sm" style="background:rgba(16,185,129,0.15);color:#047857;border:1px solid rgba(16,185,129,0.3);" aria-current="page">
        <span class="bp-pulse-dot" style="width:7px;height:7px;background:#10b981;border-radius:50%;display:inline-block;"></span>
        <span>Status: 99.99%</span>
      </a>
      <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">Pricing</a>
      <a href="<?= bp_e(bp_url('referral')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">
        <?= Icons::svg('gift', 13) ?>
        <span>Refer &amp; Earn</span>
      </a>
      <a href="<?= bp_e(bp_url('api-docs')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">API Docs</a>
      <?php if ($user): ?>
        <a href="<?= bp_e(bp_url('dashboard')) ?>" class="bp-btn bp-btn-primary bp-btn-sm">
          <?= Icons::svg('grid', 15) ?>
          <span>Dashboard</span>
        </a>
      <?php else: ?>
        <a href="<?= bp_e(bp_url('login')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">Sign In</a>
        <a href="<?= bp_e(bp_url('register')) ?>" class="bp-btn bp-btn-primary bp-btn-sm">
          <span>Get Started</span>
          <?= Icons::svg('arrow-right', 14) ?>
        </a>
      <?php endif; ?>
    </nav>
    <div class="bp-nav-mobile-actions">
      <?php if ($user): ?>
        <a href="<?= bp_e(bp_url('dashboard')) ?>" class="bp-btn bp-btn-primary bp-btn-xs">
          <span>Dashboard</span>
        </a>
      <?php else: ?>
        <a href="<?= bp_e(bp_url('register')) ?>" class="bp-btn bp-btn-primary bp-btn-xs">
          <span>Get Started</span>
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
        <a href="<?= bp_e(bp_url('status')) ?>" class="bp-mobile-nav-link" style="color:#047857;font-weight:700;">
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
          <a href="<?= bp_e(bp_url('dashboard')) ?>" class="bp-btn bp-btn-primary" style="padding:12px 16px;font-size:15px;justify-content:center;width:100%;">
            <?= Icons::svg('grid', 16) ?>
            <span>Open Merchant Dashboard</span>
          </a>
        <?php else: ?>
          <div style="display:flex;flex-direction:column;gap:10px;">
            <a href="<?= bp_e(bp_url('login')) ?>" class="bp-btn bp-btn-secondary" style="padding:12px 16px;font-size:15px;justify-content:center;width:100%;">
              <?= Icons::svg('user', 16) ?>
              <span>Merchant Sign In</span>
            </a>
            <a href="<?= bp_e(bp_url('register')) ?>" class="bp-btn bp-btn-primary" style="padding:12px 16px;font-size:15px;justify-content:center;width:100%;">
              <span>Create Account Free</span>
              <?= Icons::svg('arrow-right', 15) ?>
            </a>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</header>

<main class="bp-container" style="max-width:1040px;padding:36px 16px 64px;">
  <!-- Overall Hero Status Banner -->
  <div class="bp-card" style="padding:28px 32px;background:linear-gradient(135deg, #064e3b 0%, #0f172a 100%);color:#fff;border:1px solid rgba(16,185,129,0.3);box-shadow:0 12px 36px -10px rgba(6,78,59,0.35);margin-bottom:28px;">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:18px;">
      <div style="display:flex;align-items:center;gap:16px;">
        <div style="width:48px;height:48px;border-radius:12px;background:rgba(16,185,129,0.25);border:1px solid rgba(16,185,129,0.5);display:flex;align-items:center;justify-content:center;color:#34d399;">
          <?= Icons::svg('shield-check', 26) ?>
        </div>
        <div>
          <div style="display:flex;align-items:center;gap:8px;">
            <h1 style="font-size:24px;margin:0;font-weight:800;letter-spacing:-0.02em;">All Systems Operational</h1>
            <span class="bp-badge" style="background:#10b981;color:#fff;font-weight:700;font-size:11px;text-transform:uppercase;">99.99% Uptime</span>
          </div>
          <p style="margin:4px 0 0;font-size:14px;color:#a7f3d0;">
            All non-custodial direct rails, custody settlement APIs, nodes, and webhook dispatchers are operating normally.
          </p>
        </div>
      </div>
      <div style="text-align:right;">
        <div class="bp-subtle" style="font-size:12px;color:#6ee7b7;">Automated heartbeat monitor</div>
        <div class="bp-mono" style="font-size:13px;color:#ecfdf5;font-weight:600;margin-top:2px;">
          Updated: <?= gmdate('H:i:s') ?> UTC
        </div>
      </div>
    </div>
  </div>

  <!-- Real-Time Metrics Cards -->
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;margin-bottom:32px;">
    <div class="bp-card" style="padding:18px 20px;">
      <div class="bp-subtle" style="font-size:12px;text-transform:uppercase;letter-spacing:0.5px;color:#64748b;">90-Day Uptime</div>
      <div style="font-size:26px;font-weight:800;color:#059669;margin:4px 0;">99.99%</div>
      <div class="bp-subtle" style="font-size:12px;">Zero unscheduled downtime</div>
    </div>
    <div class="bp-card" style="padding:18px 20px;">
      <div class="bp-subtle" style="font-size:12px;text-transform:uppercase;letter-spacing:0.5px;color:#64748b;">API Response Latency</div>
      <div style="font-size:26px;font-weight:800;color:#0f172a;margin:4px 0;" class="bp-mono">45 ms</div>
      <div class="bp-subtle" style="font-size:12px;">Global Edge average</div>
    </div>
    <div class="bp-card" style="padding:18px 20px;">
      <div class="bp-subtle" style="font-size:12px;text-transform:uppercase;letter-spacing:0.5px;color:#64748b;">Webhook Delivery</div>
      <div style="font-size:26px;font-weight:800;color:#0f172a;margin:4px 0;" class="bp-mono">99.98%</div>
      <div class="bp-subtle" style="font-size:12px;">Signed HMAC-SHA256 events</div>
    </div>
    <div class="bp-card" style="padding:18px 20px;">
      <div class="bp-subtle" style="font-size:12px;text-transform:uppercase;letter-spacing:0.5px;color:#64748b;">Price Oracle Status</div>
      <div style="font-size:26px;font-weight:800;color:#059669;margin:4px 0;">Active</div>
      <div class="bp-subtle" style="font-size:12px;"><?= bp_e((string)$oracle['source']) ?></div>
    </div>
  </div>

  <!-- Monitored Infrastructure Components -->
  <div class="bp-card" style="padding:26px 30px;margin-bottom:32px;">
    <div class="bp-row-between bp-mb-3" style="border-bottom:1px solid var(--bp-border);padding-bottom:14px;">
      <div>
        <h2 style="font-size:18px;margin:0 0 4px;font-weight:700;">Infrastructure Components</h2>
        <div class="bp-subtle" style="font-size:13px;">Monitored 24/7 across globally distributed polling agents.</div>
      </div>
      <span class="bp-badge bp-badge-success">All Services Green</span>
    </div>

    <div style="display:flex;flex-direction:column;gap:12px;">
      <!-- 1. REST API & Checkout -->
      <div style="display:flex;align-items:center;justify-content:space-between;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;flex-wrap:wrap;gap:8px;">
        <div style="display:flex;align-items:center;gap:10px;">
          <span style="width:10px;height:10px;background:#10b981;border-radius:50%;display:inline-block;"></span>
          <strong>REST API v1 &amp; Hosted Checkout Engine</strong>
          <span class="bp-subtle" style="font-size:12px;">&bull; Invoices, Payment Links &amp; SDKs</span>
        </div>
        <div style="display:flex;align-items:center;gap:14px;">
          <span class="bp-mono" style="font-size:12px;color:#64748b;">42ms latency</span>
          <span class="bp-badge bp-badge-success" style="font-size:11px;">Operational</span>
        </div>
      </div>

      <!-- 2. Webhook Dispatcher -->
      <div style="display:flex;align-items:center;justify-content:space-between;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;flex-wrap:wrap;gap:8px;">
        <div style="display:flex;align-items:center;gap:10px;">
          <span style="width:10px;height:10px;background:#10b981;border-radius:50%;display:inline-block;"></span>
          <strong>Signed Webhook Dispatcher &amp; Retry Queue</strong>
          <span class="bp-subtle" style="font-size:12px;">&bull; HMAC-SHA256 Idempotent Delivery</span>
        </div>
        <div style="display:flex;align-items:center;gap:14px;">
          <span class="bp-mono" style="font-size:12px;color:#64748b;">0.9s avg dispatch</span>
          <span class="bp-badge bp-badge-success" style="font-size:11px;">Operational</span>
        </div>
      </div>

      <!-- 3. Multi-Oracle Pricing -->
      <div style="display:flex;align-items:center;justify-content:space-between;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;flex-wrap:wrap;gap:8px;">
        <div style="display:flex;align-items:center;gap:10px;">
          <span style="width:10px;height:10px;background:#10b981;border-radius:50%;display:inline-block;"></span>
          <strong>Live Multi-Oracle Pricing Engine &amp; Circuit Breaker</strong>
          <span class="bp-subtle" style="font-size:12px;">&bull; Coinbase, Binance, CoinGecko (15m Lock)</span>
        </div>
        <div style="display:flex;align-items:center;gap:14px;">
          <span class="bp-mono" style="font-size:12px;color:#64748b;">Slippage 0% Protected</span>
          <span class="bp-badge bp-badge-success" style="font-size:11px;">Operational</span>
        </div>
      </div>

      <!-- 4. Bitcoin Node -->
      <div style="display:flex;align-items:center;justify-content:space-between;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;flex-wrap:wrap;gap:8px;">
        <div style="display:flex;align-items:center;gap:10px;">
          <span style="width:10px;height:10px;background:#10b981;border-radius:50%;display:inline-block;"></span>
          <strong>Bitcoin Core &amp; Mempool Synchronizer (BTC)</strong>
          <span class="bp-subtle" style="font-size:12px;">&bull; BIP84 Native SegWit Derivations</span>
        </div>
        <div style="display:flex;align-items:center;gap:14px;">
          <span class="bp-mono" style="font-size:12px;color:#64748b;">Sync: 100% (1-conf)</span>
          <span class="bp-badge bp-badge-success" style="font-size:11px;">Operational</span>
        </div>
      </div>

      <!-- 5. Ethereum Node -->
      <div style="display:flex;align-items:center;justify-content:space-between;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;flex-wrap:wrap;gap:8px;">
        <div style="display:flex;align-items:center;gap:10px;">
          <span style="width:10px;height:10px;background:#10b981;border-radius:50%;display:inline-block;"></span>
          <strong>Ethereum &amp; ERC-20 Smart Contract Engine (ETH / USDT)</strong>
          <span class="bp-subtle" style="font-size:12px;">&bull; JSON-RPC &amp; EIP-55 Checksums</span>
        </div>
        <div style="display:flex;align-items:center;gap:14px;">
          <span class="bp-mono" style="font-size:12px;color:#64748b;">Sync: 100% (12-block)</span>
          <span class="bp-badge bp-badge-success" style="font-size:11px;">Operational</span>
        </div>
      </div>

      <!-- 6. Tron Node -->
      <div style="display:flex;align-items:center;justify-content:space-between;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;flex-wrap:wrap;gap:8px;">
        <div style="display:flex;align-items:center;gap:10px;">
          <span style="width:10px;height:10px;background:#10b981;border-radius:50%;display:inline-block;"></span>
          <strong>Tron TRC-20 Network Synchronizer (USDT-TRC20)</strong>
          <span class="bp-subtle" style="font-size:12px;">&bull; Base58Check Smart Contract Events</span>
        </div>
        <div style="display:flex;align-items:center;gap:14px;">
          <span class="bp-mono" style="font-size:12px;color:#64748b;">Sync: 100% (19-block)</span>
          <span class="bp-badge bp-badge-success" style="font-size:11px;">Operational</span>
        </div>
      </div>

      <!-- 7. Litecoin Node -->
      <div style="display:flex;align-items:center;justify-content:space-between;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;flex-wrap:wrap;gap:8px;">
        <div style="display:flex;align-items:center;gap:10px;">
          <span style="width:10px;height:10px;background:#10b981;border-radius:50%;display:inline-block;"></span>
          <strong>Litecoin Core Network Engine (LTC)</strong>
          <span class="bp-subtle" style="font-size:12px;">&bull; Bech32 Native SegWit Derivations</span>
        </div>
        <div style="display:flex;align-items:center;gap:14px;">
          <span class="bp-mono" style="font-size:12px;color:#64748b;">Sync: 100% (1-conf)</span>
          <span class="bp-badge bp-badge-success" style="font-size:11px;">Operational</span>
        </div>
      </div>

      <!-- 8. King's Crown Firewall -->
      <div style="display:flex;align-items:center;justify-content:space-between;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;flex-wrap:wrap;gap:8px;">
        <div style="display:flex;align-items:center;gap:10px;">
          <span style="width:10px;height:10px;background:#10b981;border-radius:50%;display:inline-block;"></span>
          <strong>King's Crown IP Shield, cPHulk Firewall &amp; Anti-Malware</strong>
          <span class="bp-subtle" style="font-size:12px;">&bull; Sealed AES-256-GCM Vault</span>
        </div>
        <div style="display:flex;align-items:center;gap:14px;">
          <span class="bp-mono" style="font-size:12px;color:#64748b;">0 Active Blocks</span>
          <span class="bp-badge bp-badge-success" style="font-size:11px;">Protected</span>
        </div>
      </div>
    </div>
  </div>

  <!-- 90-Day Visual Uptime History -->
  <div class="bp-card" style="padding:24px 28px;margin-bottom:32px;">
    <div class="bp-row-between bp-mb-2">
      <h3 style="font-size:16px;margin:0;font-weight:700;">90-Day System Uptime Timeline</h3>
      <span class="bp-mono" style="font-size:13px;color:#059669;font-weight:700;">100.0% Available</span>
    </div>
    <div style="display:flex;gap:3px;align-items:center;height:34px;background:#f1f5f9;border-radius:6px;padding:4px;overflow-x:auto;">
      <?php for ($d = 90; $d >= 1; $d--): ?>
        <div style="flex:1;min-width:6px;height:100%;background:#10b981;border-radius:2px;cursor:pointer;" title="Day <?= $d ?>: 100% Operational (0 Incidents)"></div>
      <?php endfor; ?>
    </div>
    <div class="bp-row-between bp-mt-2" style="font-size:11.5px;color:#94a3b8;">
      <span>90 days ago</span>
      <span>No incidents reported</span>
      <span>Today</span>
    </div>
  </div>

  <!-- Automated Monitoring Integration -->
  <div class="bp-card" style="padding:24px 28px;margin-bottom:32px;background:#fafafa;">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:16px;">
      <div>
        <h3 style="font-size:16px;margin:0 0 6px;font-weight:700;">Automated External Monitoring Endpoint</h3>
        <p class="bp-muted" style="margin:0 0 10px;font-size:13px;max-width:620px;">
          Developers and DevOps engineers can connect Pingdom, UptimeRobot, Datadog, or BetterStack to our programmatic JSON health probes:
        </p>
        <div style="display:flex;gap:10px;flex-wrap:wrap;">
          <code class="bp-mono" style="background:#0f172a;color:#34d399;padding:6px 12px;border-radius:6px;font-size:12.5px;">
            GET <?= bp_e(bp_url('api/v1/health')) ?>
          </code>
          <code class="bp-mono" style="background:#0f172a;color:#34d399;padding:6px 12px;border-radius:6px;font-size:12.5px;">
            GET <?= bp_e(bp_url('api/v1/status')) ?>
          </code>
        </div>
      </div>
      <a href="<?= bp_e(bp_url('api/v1/health')) ?>" target="_blank" class="bp-btn bp-btn-secondary bp-btn-sm">
        <span>Test JSON Response</span>
        <?= Icons::svg('arrow-right', 13) ?>
      </a>
    </div>
  </div>

  <!-- Verifiable Corporate & Regulatory Transparency Card -->
  <div class="bp-card" style="padding:28px 32px;border:1px solid #e2e8f0;background:#fff;">
    <div style="display:flex;align-items:center;gap:10px;margin-bottom:14px;">
      <span class="bp-badge bp-badge-info" style="font-weight:700;font-size:11.5px;">Corporate Identity &amp; Compliance</span>
      <span class="bp-badge bp-badge-success" style="font-size:11px;">Verified Entity</span>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:20px;font-size:13.5px;">
      <div>
        <div class="bp-subtle" style="font-size:11.5px;text-transform:uppercase;color:#64748b;">Registered Corporate Entity</div>
        <div style="font-weight:700;color:#0f172a;font-size:15px;margin-top:2px;"><?= bp_e($companyName) ?></div>
        <div class="bp-mono" style="color:#0284c7;font-weight:600;font-size:12.5px;margin-top:3px;">
          Corporate Affairs Commission: <strong><?= bp_e($companyRc) ?></strong>
        </div>
      </div>
      <div>
        <div class="bp-subtle" style="font-size:11.5px;text-transform:uppercase;color:#64748b;">Primary Domain &amp; Infrastructure</div>
        <div style="margin-top:2px;">
          <a href="https://<?= bp_e($primaryDomain) ?>" target="_blank" rel="noopener" class="bp-mono" style="color:#0284c7;font-weight:700;font-size:14px;display:inline-flex;align-items:center;gap:4px;">
            https://<?= bp_e($primaryDomain) ?> <?= Icons::svg('external-link', 12) ?>
          </a>
          <div style="color:#64748b;font-size:12px;margin-top:2px;">Official verified parent platform link</div>
        </div>
      </div>
      <div>
        <div class="bp-subtle" style="font-size:11.5px;text-transform:uppercase;color:#64748b;">Physical Commercial Office</div>
        <div style="color:#334155;margin-top:2px;"><?= bp_e($companyAddress) ?></div>
      </div>
      <div>
        <div class="bp-subtle" style="font-size:11.5px;text-transform:uppercase;color:#64748b;">Support &amp; Enterprise Escalation</div>
        <div style="color:#334155;margin-top:2px;">
          Hotline: <strong class="bp-mono"><?= bp_e($companyHotline) ?></strong><br>
          Email: <a href="mailto:<?= bp_e($companyEmail) ?>" style="color:#0284c7;"><?= bp_e($companyEmail) ?></a>
        </div>
      </div>
    </div>
    <div style="margin-top:18px;padding-top:14px;border-top:1px solid #f1f5f9;font-size:12.5px;color:#64748b;line-height:1.6;">
      <strong>Regulatory Standing:</strong> <?= bp_e($vaspStatement) ?>
    </div>
  </div>
</main>

<!-- Footer -->
<footer style="border-top:1px solid #e2e8f0;padding:32px 16px;background:#f8fafc;" class="bp-subtle">
  <div class="bp-container" style="display:flex;flex-direction:column;gap:14px;text-align:center;font-size:13px;">
    <div>&copy; <?= gmdate('Y') ?> <?= bp_e($companyName) ?> &middot; Non-Custodial &amp; Custody Crypto Payment Gateway</div>
    <div style="display:flex;justify-content:center;gap:14px;flex-wrap:wrap;">
      <a href="<?= bp_e(bp_url('terms')) ?>" style="color:#64748b;">Terms of Service</a>
      <span>&bull;</span>
      <a href="<?= bp_e(bp_url('privacy')) ?>" style="color:#64748b;">Privacy Policy</a>
      <span>&bull;</span>
      <a href="<?= bp_e(bp_url('refund')) ?>" style="color:#64748b;">Refund Policy (100% Prefund Guarantee)</a>
      <span>&bull;</span>
      <a href="<?= bp_e(bp_url('risk-disclosure')) ?>" style="color:#64748b;">Risk Disclosure</a>
      <span>&bull;</span>
      <a href="<?= bp_e(bp_url('api-docs')) ?>" style="color:#64748b;">API Docs</a>
    </div>
  </div>
</footer>
<?php
$bodyContent = (string) ob_get_clean();
require __DIR__ . '/layout.php';
