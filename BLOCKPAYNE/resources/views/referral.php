<?php
declare(strict_types=1);

use App\Http\Controllers\AuthController;
use App\Services\ReferralService;
use App\Support\DynamicBrand;
use App\Support\Icons;
use App\Support\Settings;

$user = AuthController::user();
$siteTitle = Settings::get('site_title', 'BlockPayne');
$feePct = number_format(max(0.0, Settings::float('gateway_fee_percent', 0.50)), 2, '.', '');
$sampleCode = $user ? ReferralService::ensureCode($user) : 'BPPARTNER';
$adBanners = ReferralService::adBanners($sampleCode);

ob_start();
?>
<div class="bp-glass-canvas">
  <div class="bp-glass-glow-1" aria-hidden="true"></div>
  <div class="bp-glass-glow-2" aria-hidden="true"></div>
  <div class="bp-glass-glow-3" aria-hidden="true"></div>

  <!-- Header / Navigation -->
  <header class="bp-topbar bp-public-topbar">
    <div class="bp-container bp-topbar-inner">
      <a href="<?= bp_e(bp_url('')) ?>" class="bp-brand-row" aria-label="<?= bp_e($siteTitle) ?>">
        <?= DynamicBrand::renderLogoIcon($siteTitle) ?>
        <span class="bp-nav-brand-title"><?= bp_e($siteTitle) ?></span>
      </a>
      <nav class="bp-flex-gap bp-nav-desktop" aria-label="Main Navigation">
        <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-btn bp-glass-btn-secondary bp-btn-sm">Pricing</a>
        <a href="<?= bp_e(bp_url('referral')) ?>" class="bp-btn bp-glass-btn-primary bp-btn-sm" style="font-weight:700;">
          <?= Icons::svg('gift', 14) ?>
          <span>Refer &amp; Earn</span>
        </a>
        <a href="<?= bp_e(bp_url('api-docs')) ?>" class="bp-btn bp-glass-btn-secondary bp-btn-sm">
          <?= Icons::svg('code', 15) ?>
          <span>API Docs</span>
        </a>
        <?php if ($user): ?>
          <a href="<?= bp_e(bp_url('dashboard?tab=referral')) ?>" class="bp-btn bp-glass-btn-primary bp-btn-sm">
            <?= Icons::svg('grid', 15) ?>
            <span>My Referral Portal</span>
          </a>
        <?php else: ?>
          <a href="<?= bp_e(bp_url('login')) ?>" class="bp-btn bp-glass-btn-secondary bp-btn-sm">Sign In</a>
          <a href="<?= bp_e(bp_url('register')) ?>" class="bp-btn bp-glass-btn-primary bp-btn-sm">
            <span>Get Started</span>
            <?= Icons::svg('arrow-right', 14) ?>
          </a>
        <?php endif; ?>
      </nav>
      <div class="bp-nav-mobile-actions">
        <?php if ($user): ?>
          <a href="<?= bp_e(bp_url('dashboard?tab=referral')) ?>" class="bp-btn bp-glass-btn-primary bp-btn-xs">
            <span>Referral Portal</span>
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

    <div class="bp-mobile-nav-panel bp-hidden" aria-hidden="true">
      <div class="bp-container" style="padding:16px;">
        <div class="bp-mobile-nav-links">
          <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-mobile-nav-link">
            <?= Icons::svg('coins', 18) ?>
            <span>Pricing &amp; Low Fees</span>
          </a>
          <a href="<?= bp_e(bp_url('referral')) ?>" class="bp-mobile-nav-link" style="color:#c27848;font-weight:700;">
            <?= Icons::svg('gift', 18) ?>
            <span>Refer &amp; Earn Program</span>
            <span class="bp-badge bp-badge-success" style="font-size:11px;margin-left:auto;">Earn $5</span>
          </a>
          <a href="<?= bp_e(bp_url('api-docs')) ?>" class="bp-mobile-nav-link">
            <?= Icons::svg('code', 18) ?>
            <span>API Docs &amp; Integration</span>
          </a>
          <hr style="border:none;border-top:1px solid #e2e8f0;margin:8px 0;">
          <?php if ($user): ?>
            <a href="<?= bp_e(bp_url('dashboard?tab=referral')) ?>" class="bp-btn bp-glass-btn-primary" style="padding:12px 16px;font-size:15px;justify-content:center;width:100%;">
              <?= Icons::svg('grid', 16) ?>
              <span>Open Referral Portal</span>
            </a>
          <?php else: ?>
            <div style="display:flex;flex-direction:column;gap:10px;">
              <a href="<?= bp_e(bp_url('login')) ?>" class="bp-btn bp-glass-btn-secondary" style="padding:12px 16px;font-size:15px;justify-content:center;width:100%;">
                <?= Icons::svg('user', 16) ?>
                <span>Sign In to Merchant Account</span>
              </a>
              <a href="<?= bp_e(bp_url('register')) ?>" class="bp-btn bp-glass-btn-primary" style="padding:12px 16px;font-size:15px;justify-content:center;width:100%;">
                <span>Join &amp; Start Earning $5</span>
                <?= Icons::svg('arrow-right', 15) ?>
              </a>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </header>

  <main class="bp-container" style="position:relative;z-index:1;padding-top:48px;padding-bottom:80px;">
    <!-- Hero Section -->
    <section style="max-width:880px;margin:0 auto;text-align:center;">
      <div style="display:flex;justify-content:center;margin-bottom:20px;">
        <picture>
          <source srcset="<?= bp_e(bp_url('assets/logo.webp')) ?>" type="image/webp">
          <img src="<?= bp_e(bp_url('assets/logo.png')) ?>" alt="BlockPayne Referral Program" width="130" height="124" decoding="async" fetchpriority="high" style="max-height:130px;width:auto;filter:drop-shadow(0 14px 28px rgba(194,120,72,0.18)) drop-shadow(0 4px 12px rgba(15,23,42,0.1));">
        </picture>
      </div>

      <div style="display:inline-flex;margin-bottom:18px;">
        <div class="bp-glass-pill" style="border-color:rgba(194,120,72,0.3);background:#ffffff;">
          <span class="bp-pulse-dot"></span>
          <span style="color:#b45309;font-weight:700;">Dual $5.00 Incentive Program</span>
          <span style="opacity:0.4;">&bull;</span>
          <span style="color:#334155;font-weight:600;">Instant Fee Offset Credits</span>
        </div>
      </div>

      <h1 class="bp-gradient-title" style="font-size:clamp(30px, 5.2vw, 50px);line-height:1.1;margin:0 0 16px;letter-spacing:-0.03em;font-weight:800;">
        Invite Merchants. Earn $5.00 on Every Connection.
      </h1>

      <p style="font-size:clamp(16px, 2vw, 18px);margin:0 auto 28px;max-width:700px;line-height:1.6;color:#334155;">
        Give your merchant peers $5.00 in welcome fee credits, and receive $5.00 for every merchant who signs up with your link. Convert rewards anytime with 1-click to offset checkout gateway fees completely.
      </p>

      <div class="bp-flex-gap" style="justify-content:center;gap:14px;flex-wrap:wrap;margin-bottom:44px;">
        <a href="<?= bp_e($user ? bp_url('dashboard?tab=referral') : bp_url('register')) ?>" class="bp-btn bp-glass-btn-primary" style="padding:0 26px;min-height:50px;font-size:16px;">
          <?= Icons::svg('gift', 18) ?>
          <span><?= $user ? 'Go to My Referral Dashboard' : 'Join Partner Program Free' ?></span>
          <?= Icons::svg('arrow-right', 16) ?>
        </a>
        <a href="#diagram" class="bp-btn bp-glass-btn-secondary" style="padding:0 22px;min-height:50px;font-size:16px;">
          <?= Icons::svg('layers', 17) ?>
          <span>How It Works</span>
        </a>
        <a href="#banners" class="bp-btn bp-glass-btn-secondary" style="padding:0 22px;min-height:50px;font-size:16px;">
          <?= Icons::svg('layout', 17) ?>
          <span>View Ad Banners</span>
        </a>
      </div>
    </section>

    <!-- Embedded Diagram: How the Referral System Works -->
    <section id="diagram" style="margin-top:24px;scroll-margin-top:80px;">
      <div class="bp-glass-panel" style="padding:36px 28px;">
        <div style="text-align:center;max-width:680px;margin:0 auto 36px;">
          <div class="bp-glass-pill bp-mb-2" style="border-color:rgba(194,120,72,0.3);color:#b45309;">
            <?= Icons::svg('git-commit', 14) ?>
            <span>Architecture &amp; Flow</span>
          </div>
          <h2 style="font-size:28px;margin:6px 0 8px;color:#0f172a;font-weight:800;letter-spacing:-0.02em;">
            How the BlockPayne Referral Engine Works
          </h2>
          <p style="font-size:15px;color:#334155;line-height:1.55;margin:0;">
            A deterministic, tamper-proof 4-stage lifecycle that credits rewards directly into merchant wallets without third-party delay.
          </p>
        </div>

        <!-- Embedded Interactive Visual Diagram -->
        <div style="position:relative;margin:24px auto 36px;max-width:960px;">
          <!-- SVG Connecting Rail (Desktop) -->
          <div class="bp-hide-xs" style="position:absolute;top:44px;left:8%;right:8%;height:4px;background:linear-gradient(90deg,#c27848 0%,#0284c7 35%,#7c3aed 70%,#059669 100%);border-radius:4px;z-index:0;opacity:0.45;"></div>

          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:20px;position:relative;z-index:1;">
            <!-- Node 1 -->
            <div class="bp-card" style="background:#ffffff;border:1.5px solid #e2e8f0;border-top:4px solid #c27848;text-align:center;padding:22px 16px;box-shadow:0 8px 20px rgba(15,23,42,0.05);">
              <div style="width:48px;height:48px;border-radius:50%;background:#fff7ed;border:2px solid #fdba74;color:#c27848;display:flex;align-items:center;justify-content:center;margin:0 auto 12px;font-weight:800;font-size:16px;">
                1
              </div>
              <h3 style="font-size:16px;margin:0 0 6px;color:#0f172a;font-weight:700;">Share Link / Embed Ads</h3>
              <p style="font-size:12.8px;color:#475569;margin:0;line-height:1.5;">
                Copy your unique 8-character invite URL or choose from 4 ready-made responsive ad banners to paste onto your website or blog.
              </p>
              <div style="margin-top:12px;display:inline-block;padding:2px 8px;border-radius:6px;background:#f8fafc;border:1px solid #e2e8f0;font-size:11px;font-family:ui-monospace,monospace;color:#b45309;">
                /register?ref=CODE
              </div>
            </div>

            <!-- Node 2 -->
            <div class="bp-card" style="background:#ffffff;border:1.5px solid #e2e8f0;border-top:4px solid #0284c7;text-align:center;padding:22px 16px;box-shadow:0 8px 20px rgba(15,23,42,0.05);">
              <div style="width:48px;height:48px;border-radius:50%;background:#f0f9ff;border:2px solid #7dd3fc;color:#0284c7;display:flex;align-items:center;justify-content:center;margin:0 auto 12px;font-weight:800;font-size:16px;">
                2
              </div>
              <h3 style="font-size:16px;margin:0 0 6px;color:#0f172a;font-weight:700;">Merchant Registers</h3>
              <p style="font-size:12.8px;color:#475569;margin:0;line-height:1.5;">
                Visitor signs up with your link; attribution is captured in the database ledger with rewards held in pending status.
              </p>
              <div style="margin-top:12px;display:inline-block;padding:2px 8px;border-radius:6px;background:#f0f9ff;border:1px solid #bae6fd;font-size:11px;color:#0369a1;font-weight:600;">
                Attribution Recorded (Pending)
              </div>
            </div>

            <!-- Node 3 -->
            <div class="bp-card" style="background:#ffffff;border:1.5px solid #e2e8f0;border-top:4px solid #7c3aed;text-align:center;padding:22px 16px;box-shadow:0 8px 20px rgba(15,23,42,0.05);">
              <div style="width:48px;height:48px;border-radius:50%;background:#f5f3ff;border:2px solid #c4b5fd;color:#7c3aed;display:flex;align-items:center;justify-content:center;margin:0 auto 12px;font-weight:800;font-size:16px;">
                3
              </div>
              <h3 style="font-size:16px;margin:0 0 6px;color:#0f172a;font-weight:700;">Onboarding &amp; $50 Volume</h3>
              <p style="font-size:12.8px;color:#475569;margin:0;line-height:1.5;">
                Referred merchant verifies email, sets PIN, configures a receiving wallet, and processes $50 in confirmed customer checkouts.
              </p>
              <div style="margin-top:12px;display:inline-block;padding:2px 8px;border-radius:6px;background:#f5f3ff;border:1px solid #ddd6fe;font-size:11px;color:#6d28d9;font-weight:600;">
                Milestone Qualified
              </div>
            </div>

            <!-- Node 4 -->
            <div class="bp-card" style="background:#ffffff;border:1.5px solid #e2e8f0;border-top:4px solid #059669;text-align:center;padding:22px 16px;box-shadow:0 8px 20px rgba(15,23,42,0.05);">
              <div style="width:48px;height:48px;border-radius:50%;background:#ecfdf5;border:2px solid #6ee7b7;color:#059669;display:flex;align-items:center;justify-content:center;margin:0 auto 12px;font-weight:800;font-size:16px;">
                4
              </div>
              <h3 style="font-size:16px;margin:0 0 6px;color:#0f172a;font-weight:700;">Dual $5 Payout &amp; Offset</h3>
              <p style="font-size:12.8px;color:#475569;margin:0;line-height:1.5;">
                Both accounts unlock $5.00 in fee credits. Convert anytime with 1 click straight into your USD prefund fee balance with 0 deductions!
              </p>
              <div style="margin-top:12px;display:inline-block;padding:2px 8px;border-radius:6px;background:#ecfdf5;border:1px solid #a7f3d0;font-size:11px;color:#047857;font-weight:700;">
                +$5.00 USD Credit Each
              </div>
            </div>
          </div>
        </div>

        <!-- Architecture Flow Details Box -->
        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:14px;padding:20px 24px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:16px;">
          <div style="display:flex;align-items:center;gap:14px;">
            <div style="width:42px;height:42px;border-radius:10px;background:#fff7ed;color:#c27848;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
              <?= Icons::svg('shield', 22) ?>
            </div>
            <div>
              <div style="font-weight:700;font-size:14.5px;color:#0f172a;">100% Anti-Sybil &amp; Transparent Payout Settlement</div>
              <div style="font-size:13px;color:#475569;">Rewards unlock automatically when referred merchants complete onboarding and process $50.00 in customer checkouts. Complete immunity to bot registrations and prefund manipulation.</div>
            </div>
          </div>
          <a href="<?= bp_e(bp_url('api-docs#checkout-rails')) ?>" class="bp-btn bp-btn-secondary bp-btn-sm" style="background:#ffffff;">
            <span>Read Protocol Spec</span>
            <?= Icons::svg('arrow-right', 13) ?>
          </a>
        </div>
      </div>
    </section>

    <!-- Referral Calculator Section -->
    <?php
    $rewardUnit = ReferralService::rewardPerReferral();
    $gwFeePct = ReferralService::dynamicGatewayFeePercent();
    $calc5Reward = 5 * $rewardUnit;
    $calc5Vol = $gwFeePct > 0 ? ($calc5Reward / ($gwFeePct / 100.0)) : ($calc5Reward * 100);
    $calc20Reward = 20 * $rewardUnit;
    $calc20Vol = $gwFeePct > 0 ? ($calc20Reward / ($gwFeePct / 100.0)) : ($calc20Reward * 100);
    $calc50Reward = 50 * $rewardUnit;
    $calc50Vol = $gwFeePct > 0 ? ($calc50Reward / ($gwFeePct / 100.0)) : ($calc50Reward * 100);
    $calc200Reward = 200 * $rewardUnit;
    $calc200Vol = $gwFeePct > 0 ? ($calc200Reward / ($gwFeePct / 100.0)) : ($calc200Reward * 100);
    ?>
    <section style="margin-top:56px;">
      <div style="text-align:center;margin-bottom:30px;">
        <h2 style="font-size:26px;color:#0f172a;font-weight:800;letter-spacing:-0.02em;margin:0 0 8px;">
          Calculate Your Fee Savings
        </h2>
        <p style="font-size:15px;color:#475569;margin:0;">
          See how referral credits cover your processing costs completely so you keep 100% of your checkout volume.
        </p>
      </div>

      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px;">
        <div class="bp-glass-panel" style="padding:24px 20px;text-align:center;">
          <div style="font-size:12px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:0.04em;">5 Merchant Invites</div>
          <div style="font-size:32px;font-weight:800;color:#c27848;margin:6px 0;">$<?= number_format($calc5Reward, 2) ?></div>
          <div style="font-size:12.5px;color:#047857;font-weight:600;margin-bottom:8px;">Zero Fees on First $<?= number_format($calc5Vol, 0) ?> Volume</div>
          <p style="font-size:12px;color:#64748b;margin:0;">Covers all gateway fees for ~<?= max(5, round($calc5Vol / 100)) ?> checkouts at <?= bp_e($feePct) ?>% fee.</p>
        </div>

        <div class="bp-glass-panel" style="padding:24px 20px;text-align:center;border-top:3.5px solid var(--bp-accent, #c27848);">
          <div style="font-size:12px;font-weight:700;color:#b45309;text-transform:uppercase;letter-spacing:0.04em;">20 Merchant Invites</div>
          <div style="font-size:32px;font-weight:800;color:#c27848;margin:6px 0;">$<?= number_format($calc20Reward, 2) ?></div>
          <div style="font-size:12.5px;color:#047857;font-weight:600;margin-bottom:8px;">Zero Fees on First $<?= number_format($calc20Vol, 0) ?> Volume</div>
          <p style="font-size:12px;color:#64748b;margin:0;">Ideal for active community managers &amp; agencies.</p>
        </div>

        <div class="bp-glass-panel" style="padding:24px 20px;text-align:center;">
          <div style="font-size:12px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:0.04em;">50 Merchant Invites</div>
          <div style="font-size:32px;font-weight:800;color:#0284c7;margin:6px 0;">$<?= number_format($calc50Reward, 2) ?></div>
          <div style="font-size:12.5px;color:#047857;font-weight:600;margin-bottom:8px;">Zero Fees on First $<?= number_format($calc50Vol, 0) ?> Volume</div>
          <p style="font-size:12px;color:#64748b;margin:0;">Perfect for e-commerce developers &amp; hosts.</p>
        </div>

        <div class="bp-glass-panel" style="padding:24px 20px;text-align:center;">
          <div style="font-size:12px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:0.04em;">200 Merchant Invites</div>
          <div style="font-size:32px;font-weight:800;color:#059669;margin:6px 0;">$<?= number_format($calc200Reward, 2) ?></div>
          <div style="font-size:12.5px;color:#047857;font-weight:600;margin-bottom:8px;">Zero Fees on $<?= number_format($calc200Vol, 0) ?> Volume</div>
          <p style="font-size:12px;color:#64748b;margin:0;">Enterprise &amp; SaaS ecosystem partners.</p>
        </div>
      </div>
    </section>

    <!-- Ready-Made Website Ad Banners Section -->
    <section id="banners" style="margin-top:56px;scroll-margin-top:80px;">
      <div style="text-align:center;margin-bottom:32px;">
        <div class="bp-glass-pill bp-mb-2" style="border-color:rgba(194,120,72,0.3);color:#b45309;">
          <?= Icons::svg('layout', 14) ?>
          <span>Ready-Made Website Ad Banners</span>
        </div>
        <h2 style="font-size:28px;color:#0f172a;font-weight:800;letter-spacing:-0.02em;margin:6px 0 8px;">
          4 High-Converting Promotional Ad Designs
        </h2>
        <p style="font-size:15px;color:#334155;max-width:680px;margin:0 auto;">
          Merchants can embed any of these designs onto their websites or blogs with one line of HTML. Every registration through the banner is automatically credited to your referral balance.
        </p>
      </div>

      <div style="display:flex;flex-direction:column;gap:24px;">
        <?php foreach ($adBanners as $b): ?>
          <div class="bp-glass-panel" style="padding:24px;">
            <div class="bp-row-between" style="margin-bottom:14px;flex-wrap:wrap;gap:10px;">
              <div>
                <span class="bp-badge bp-badge-neutral" style="font-size:11px;margin-right:8px;"><?= bp_e((string)$b['dimensions']) ?></span>
                <strong style="font-size:16px;color:#0f172a;"><?= bp_e((string)$b['name']) ?></strong>
              </div>
              <div style="font-size:13px;color:#64748b;"><?= bp_e((string)$b['description']) ?></div>
            </div>

            <!-- Live Banner Render Container -->
            <div style="padding:18px;background:#f1f5f9;border:1px dashed #cbd5e1;border-radius:14px;display:flex;align-items:center;justify-content:center;overflow-x:auto;">
              <?= $b['html'] ?>
            </div>

            <!-- Embed Code Snippet -->
            <div style="margin-top:14px;">
              <div class="bp-row-between" style="margin-bottom:6px;">
                <label class="bp-label" style="font-size:12px;margin:0;color:#475569;">Responsive HTML Embed Code (with Referral Link)</label>
                <button type="button" class="bp-btn bp-btn-secondary bp-btn-sm" data-copy-code="<?= bp_e((string)$b['html']) ?>">
                  <?= Icons::svg('copy', 13) ?>
                  <span>Copy Embed Code</span>
                </button>
              </div>
              <textarea class="bp-textarea bp-mono" readonly rows="2" style="font-size:11.5px;background:#ffffff;"><?= bp_e((string)$b['html']) ?></textarea>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </section>

    <!-- FAQ Section -->
    <section style="margin-top:56px;max-width:800px;margin-left:auto;margin-right:auto;">
      <div style="text-align:center;margin-bottom:30px;">
        <h2 style="font-size:26px;color:#0f172a;font-weight:800;letter-spacing:-0.02em;margin:0 0 8px;">
          Frequently Asked Questions
        </h2>
        <p style="font-size:15px;color:#475569;margin:0;">
          Everything you need to know about participating in the BlockPayne partner network.
        </p>
      </div>

      <div style="display:flex;flex-direction:column;gap:12px;">
        <div class="bp-card">
          <h3 style="font-size:16px;margin:0 0 6px;color:#0f172a;font-weight:700;">Who is eligible to participate in Refer &amp; Earn?</h3>
          <p style="font-size:13.5px;color:#334155;margin:0;line-height:1.6;">All active BlockPayne merchant accounts receive an automatic, unique referral code upon registration. Anyone can share their link or embed banner ads.</p>
        </div>
        <div class="bp-card">
          <h3 style="font-size:16px;margin:0 0 6px;color:#0f172a;font-weight:700;">When do the $5.00 rewards unlock and become available?</h3>
          <p style="font-size:13.5px;color:#334155;margin:0;line-height:1.6;">Referral rewards start in <strong>Pending</strong> status as soon as your invited merchant signs up. The reward automatically unlocks to <strong>Available</strong> once the referred merchant completes basic onboarding (email verification, 6-digit security PIN, active receiving wallet) and successfully processes at least <strong>$50.00</strong> in confirmed customer checkouts.</p>
        </div>
        <div class="bp-card">
          <h3 style="font-size:16px;margin:0 0 6px;color:#0f172a;font-weight:700;">Why is there an onboarding and $50 payment volume threshold?</h3>
          <p style="font-size:13.5px;color:#334155;margin:0;line-height:1.6;">This anti-abuse safeguard protects the platform from automated bot registrations, duplicate throwaway accounts, and artificial prefund manipulation. It ensures promotional fee credits are reserved for genuine commercial merchants actively accepting payments.</p>
        </div>
        <div class="bp-card">
          <h3 style="font-size:16px;margin:0 0 6px;color:#0f172a;font-weight:700;">Can I refer my own alternate accounts or share receiving wallets?</h3>
          <p style="font-size:13.5px;color:#334155;margin:0;line-height:1.6;">No. Self-referrals, circular referrals, and accounts sharing identical xPub keys, receiving wallet addresses, or common network fingerprints are automatically detected and disqualified by our anti-abuse system.</p>
        </div>
        <div class="bp-card">
          <h3 style="font-size:16px;margin:0 0 6px;color:#0f172a;font-weight:700;">How do I convert referral coin into processing credits?</h3>
          <p style="font-size:13.5px;color:#334155;margin:0;line-height:1.6;">In your merchant dashboard under the <strong>Referral</strong> tab, simply click <strong>"Convert All Available Rewards"</strong>. The balance transfers straight into your USD fee credit ledger instantly with zero deduction to offset invoice processing fees.</p>
        </div>
        <div class="bp-card">
          <h3 style="font-size:16px;margin:0 0 6px;color:#0f172a;font-weight:700;">Is there a cap or expiration on referral rewards?</h3>
          <p style="font-size:13.5px;color:#334155;margin:0;line-height:1.6;">No. There is zero cap on how many merchants you can refer and your fee credits never expire.</p>
        </div>
      </div>
    </section>

    <!-- Bottom CTA Bar -->
    <section class="bp-glass-panel" style="margin-top:56px;padding:36px;text-align:center;background:linear-gradient(135deg,#ffffff 0%,#f8fafc 100%);border:2px solid #e2e8f0;">
      <h2 style="font-size:26px;color:#0f172a;font-weight:800;letter-spacing:-0.02em;margin:0 0 10px;">
        Start Referring Today and Eliminate Checkout Fees
      </h2>
      <p style="font-size:15px;color:#334155;max-width:580px;margin:0 auto 24px;">
        Sign in to your merchant portal to grab your referral link, track your earnings, and copy website banner ads.
      </p>
      <div class="bp-flex-gap" style="justify-content:center;gap:12px;flex-wrap:wrap;">
        <a href="<?= bp_e($user ? bp_url('dashboard?tab=referral') : bp_url('register')) ?>" class="bp-btn bp-glass-btn-primary" style="padding:0 26px;min-height:48px;font-size:15.5px;">
          <span><?= $user ? 'Open Referral Tab in Dashboard' : 'Create Merchant Account' ?></span>
          <?= Icons::svg('arrow-right', 15) ?>
        </a>
        <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-btn bp-glass-btn-secondary" style="padding:0 20px;min-height:48px;font-size:15.5px;">
          <span>View Gateway Fees</span>
        </a>
      </div>
    </section>
  </main>

  <!-- Footer -->
  <footer style="border-top:1px solid #e2e8f0;padding:36px 16px;background:rgba(255,255,255,0.92);backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px);" class="bp-subtle">
    <div class="bp-container" style="display:flex;flex-direction:column;gap:18px;">
      <div class="bp-row-between" style="font-size:13.5px;flex-wrap:wrap;gap:14px;">
        <span style="color:#475569;">&copy; <?= gmdate('Y') ?> <?= bp_e($siteTitle) ?> &middot; Partner &amp; Referral Program</span>
        <div class="bp-flex-gap" style="gap:16px;">
          <a href="<?= bp_e(bp_url('api-docs')) ?>" style="color:#334155;font-weight:500;">API Docs</a>
          <span style="color:#cbd5e1;">&middot;</span>
          <a href="<?= bp_e(bp_url('pricing')) ?>" style="color:#334155;font-weight:500;">Pricing</a>
          <span style="color:#cbd5e1;">&middot;</span>
          <a href="<?= bp_e(bp_url('referral')) ?>" style="color:#c27848;font-weight:700;">Refer &amp; Earn</a>
          <span style="color:#cbd5e1;">&middot;</span>
          <a href="<?= bp_e(bp_url('login')) ?>" style="color:#334155;font-weight:500;">Merchant Login</a>
          <span style="color:#cbd5e1;">&middot;</span>
          <a href="<?= bp_e(bp_url('register')) ?>" style="color:#334155;font-weight:500;">Register</a>
        </div>
      </div>
      <div style="display:flex;justify-content:center;gap:14px;flex-wrap:wrap;font-size:12.5px;padding-top:12px;border-top:1px solid #e2e8f0;color:#64748b;">
        <a href="<?= bp_e(bp_url('privacy')) ?>" style="color:#64748b;">Privacy Policy</a>
        <span>&bull;</span>
        <a href="<?= bp_e(bp_url('terms')) ?>" style="color:#64748b;">Terms of Service</a>
        <span>&bull;</span>
        <a href="<?= bp_e(bp_url('aml')) ?>" style="color:#64748b;">AML Policy</a>
        <span>&bull;</span>
        <a href="<?= bp_e(bp_url('refund')) ?>" style="color:#64748b;">Refund Policy</a>
        <span>&bull;</span>
        <a href="<?= bp_e(bp_url('risk-disclosure')) ?>" style="color:#64748b;">Risk Disclosure</a>
        <span>&bull;</span>
        <a href="<?= bp_e(bp_url('chargeback-policy')) ?>" style="color:#64748b;">Charge Back Policy</a>
        <span>&bull;</span>
        <a href="<?= bp_e(bp_url('cookies')) ?>" style="color:#64748b;">Cookie Policy</a>
      </div>
    </div>
  </footer>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('[data-copy-code]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var code = btn.getAttribute('data-copy-code') || '';
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(code).then(function () {
          var orig = btn.innerHTML;
          btn.innerHTML = '<span>&check; Copied!</span>';
          setTimeout(function () { btn.innerHTML = orig; }, 2000);
        });
      }
    });
  });
});
</script>
<?php
$bodyContent = (string) ob_get_clean();
$pageTitle = 'Refer & Earn Partner Program · Dual $5 Rewards';
require __DIR__ . '/layout.php';
