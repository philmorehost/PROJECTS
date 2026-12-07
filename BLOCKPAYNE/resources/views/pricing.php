<?php
declare(strict_types=1);

use App\Http\Controllers\AuthController;
use App\Services\BitcoinHDWalletService;
use App\Support\DynamicBrand;
use App\Support\Icons;
use App\Support\Settings;

/** Public pricing reflects the same settings used by the fee ledger, not a hard-coded plan. */
$siteTitle = Settings::get('site_title', 'BlockPayne');
$user = AuthController::user();
$feePercent = max(0.0, Settings::float('gateway_fee_percent', 0.50));
$feeLabel = number_format($feePercent, 2, '.', '');
$custodyFeePercent = max(0.0, Settings::float('custody_fee_percent', 0.60));
$custodyFeeLabel = number_format($custodyFeePercent, 2, '.', '');
$custodyMode = Settings::get('custody_fee_mode', 'prefund');
$welcomeCredit = max(0.0, Settings::float('welcome_credit_usd', 2.0));
$exampleFee = round(100.0 * $feePercent / 100.0, 8);
$custodyExampleFee = round(100.0 * $custodyFeePercent / 100.0, 8);
$coins = BitcoinHDWalletService::supportedCoins();

ob_start();
?>
<header class="bp-topbar bp-public-topbar">
  <div class="bp-container bp-topbar-inner">
    <a href="<?= bp_e(bp_url('')) ?>" class="bp-brand-row" aria-label="<?= bp_e($siteTitle) ?>">
      <?= DynamicBrand::renderLogoIcon($siteTitle) ?>
      <span class="bp-nav-brand-title"><?= bp_e($siteTitle) ?></span>
    </a>
    <nav class="bp-flex-gap bp-nav-desktop" aria-label="Main Navigation">
      <a href="https://<?= bp_e(Settings::get('primary_domain', 'payhub.com.ng')) ?>" target="_blank" rel="noopener" class="bp-btn bp-btn-ghost bp-btn-sm" style="color:#0284c7;display:inline-flex;align-items:center;gap:5px;">
        <?= Icons::svg('external-link', 12) ?>
        <span>Primary: <strong><?= bp_e(Settings::get('primary_domain', 'payhub.com.ng')) ?></strong></span>
      </a>
      <a href="<?= bp_e(bp_url('status')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm" style="color:#047857;">
        <span class="bp-pulse-dot" style="width:7px;height:7px;background:#10b981;border-radius:50%;display:inline-block;"></span>
        <span>Status</span>
      </a>
      <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-btn bp-btn-secondary bp-btn-sm" aria-current="page">Pricing</a>
      <a href="<?= bp_e(bp_url('referral')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">
        <?= Icons::svg('gift', 13) ?>
        <span>Refer &amp; Earn</span>
      </a>
      <a href="<?= bp_e(bp_url('api-docs')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">API Docs</a>
      <a href="<?= bp_e(bp_url($user ? 'dashboard' : 'register')) ?>" class="bp-btn bp-btn-primary bp-btn-sm">
        <?= Icons::svg($user ? 'grid' : 'arrow-right', 15) ?>
        <span><?= $user ? 'Dashboard' : 'Get Started' ?></span>
      </a>
    </nav>
    <div class="bp-nav-mobile-actions">
      <a href="<?= bp_e(bp_url($user ? 'dashboard' : 'register')) ?>" class="bp-btn bp-btn-primary bp-btn-xs">
        <span><?= $user ? 'Dashboard' : 'Get Started' ?></span>
      </a>
      <button type="button" class="bp-mobile-menu-toggle" aria-label="Toggle navigation menu" aria-expanded="false">
        <span class="bp-hamburger-icon"><?= Icons::svg('menu', 22) ?></span>
        <span class="bp-close-icon bp-hidden"><?= Icons::svg('close', 22) ?></span>
      </button>
    </div>
  </div>

  <div class="bp-mobile-nav-panel bp-hidden" aria-hidden="true">
    <div class="bp-container" style="padding:16px;">
      <div class="bp-mobile-nav-links">
        <a href="<?= bp_e(bp_url('status')) ?>" class="bp-mobile-nav-link" style="color:#047857;">
          <?= Icons::svg('shield-check', 18) ?>
          <span>System Status &amp; Uptime</span>
          <span class="bp-badge bp-badge-success" style="font-size:11px;margin-left:auto;">99.99%</span>
        </a>
        <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-mobile-nav-link" style="color:var(--bp-accent);font-weight:700;">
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
        <a href="https://<?= bp_e(Settings::get('primary_domain', 'payhub.com.ng')) ?>" target="_blank" rel="noopener" class="bp-mobile-nav-link" style="color:#0284c7;">
          <?= Icons::svg('external-link', 18) ?>
          <span>Primary Domain (<?= bp_e(Settings::get('primary_domain', 'payhub.com.ng')) ?>)</span>
        </a>
        <hr style="border:none;border-top:1px solid #e2e8f0;margin:8px 0;">
        <a href="<?= bp_e(bp_url($user ? 'dashboard' : 'register')) ?>" class="bp-btn bp-btn-primary" style="padding:12px 16px;font-size:15px;justify-content:center;width:100%;">
          <?= Icons::svg($user ? 'grid' : 'arrow-right', 15) ?>
          <span><?= $user ? 'Open Dashboard' : 'Get Started Free' ?></span>
        </a>
      </div>
    </div>
  </div>
</header>

<main class="bp-container bp-pricing" id="main-content">
  <div class="bp-pricing-hero">
    <span class="bp-badge bp-badge-success">Merchant pricing · Direct-to-wallet checkout · 100% Zero-Custody</span>
    <h1>One gateway rate. Your wallet receives the payment.</h1>
    <p class="bp-muted">Buyers send crypto to the address shown on the invoice. <strong><?= bp_e($siteTitle) ?> never holds, pools, or touches customer funds on either payment rail</strong> (Direct-to-Wallet or NOWPayments BYOK). <?= bp_e($siteTitle) ?> tracks the checkout and debits its transparent software fee from your separate USD fee-credit balance, never from the buyer’s on-chain transfer.</p>
  </div>

  <section class="bp-pricing-grid bp-mb-6" aria-label="Current fee and worked example">
    <div class="bp-card bp-pricing-rate">
      <span class="bp-pricing-kicker">Current gateway rate</span>
      <div class="bp-pricing-value"><?= bp_e($feeLabel) ?><span>%</span></div>
      <p>of the USD value of a <strong>confirmed merchant invoice</strong>. No gateway fee is posted for an invoice that stays pending, detected, or expired.</p>
      <p class="bp-subtle" style="font-size:12.5px;margin:12px 0 0;">This is the operator’s current setting. The rate is applied when the invoice is confirmed and may change before then.</p>
    </div>
    <div class="bp-card bp-pricing-example">
      <span class="bp-pricing-kicker">What does that look like?</span>
      <h2>Example: $100 USD checkout</h2>
      <div class="bp-pricing-line"><span>Buyer sends</span><strong>Quoted crypto to your wallet</strong></div>
      <div class="bp-pricing-line"><span>Gateway fee</span><strong>$<?= bp_e(number_format($exampleFee, 2, '.', '')) ?> USD</strong></div>
      <div class="bp-pricing-line"><span>Where the fee goes</span><strong>Debited from fee credit</strong></div>
      <p class="bp-subtle" style="font-size:12.5px;margin:14px 0 0;">Example only. Non-USD invoices are converted to USD for the ledger; NGN uses the operator’s configured rate and EUR/GBP currently use built-in conversion factors, not guaranteed live FX.</p>
    </div>
  </section>

  <!-- Side-by-side Rails Pricing Comparison -->
  <section class="bp-grid-2 bp-mb-6" aria-label="Dual rail pricing comparison">
    <div class="bp-card" style="border-top:3.5px solid #c27848;">
      <div class="bp-row-between bp-mb-2">
        <span class="bp-badge bp-badge-neutral" style="color:#c27848;font-weight:700;">Direct-to-Wallet Rail</span>
        <strong class="bp-mono" style="font-size:18px;color:#c27848;"><?= bp_e($feeLabel) ?>%</strong>
      </div>
      <h3 style="margin:4px 0 8px;font-size:16.5px;">Pure Non-Custodial Derivation</h3>
      <p class="bp-muted" style="font-size:13.5px;line-height:1.55;margin:0 0 12px;">
        100% of customer crypto goes straight into your private BIP84 watch-only xPub address. Platform fee (<?= bp_e($feeLabel) ?>%) is charged atomically from your USD prefund credit balance without touching buyer crypto.
      </p>
      <div class="bp-pricing-line" style="font-size:12.5px;"><span>Fee collection</span><strong>USD Prefund Wallet Debit</strong></div>
      <div class="bp-pricing-line" style="font-size:12.5px;"><span>$100 example fee</span><strong>$<?= bp_e(number_format($exampleFee, 2, '.', '')) ?> USD</strong></div>
      <div class="bp-pricing-line" style="font-size:12.5px;"><span>Custody risk</span><strong>Zero (Non-custodial)</strong></div>
    </div>
    <div class="bp-card" style="border-top:3.5px solid #0284c7;">
      <div class="bp-row-between bp-mb-2">
        <span class="bp-badge bp-badge-neutral" style="color:#0284c7;font-weight:700;">Custody Processed Rail</span>
        <strong class="bp-mono" style="font-size:18px;color:#0284c7;"><?= bp_e($custodyFeeLabel) ?>%</strong>
      </div>
      <h3 style="margin:4px 0 8px;font-size:16.5px;">Third-Party Processor Rail (NOWPayments BYOK)</h3>
      <p class="bp-muted" style="font-size:13.5px;line-height:1.55;margin:0 0 12px;">
        Connect your own external NOWPayments merchant account. Customer payments settle directly into your own NOWPayments account or payout wallet. <strong>BlockPayne holds 0% customer funds</strong> and charges only a <?= bp_e($custodyFeeLabel) ?>% routing token fee debited from your prefund balance.
      </p>
      <div class="bp-pricing-line" style="font-size:12.5px;"><span>Fee collection</span><strong>USD Prefund Wallet Debit</strong></div>
      <div class="bp-pricing-line" style="font-size:12.5px;"><span>$100 example fee</span><strong>$<?= bp_e(number_format($custodyExampleFee, 2, '.', '')) ?> USD</strong></div>
      <div class="bp-pricing-line" style="font-size:12.5px;"><span>BlockPayne Custody</span><strong>Zero &middot; Pure API Routing</strong></div>
    </div>
  </section>

  <!-- Payment Flow & Profit Transparency (Zero-Custody Architecture) -->
  <section class="bp-card bp-mb-6" style="border-top:3.5px solid #10b981;">
    <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px;">
      <span class="bp-badge bp-badge-success" style="font-size:11px;">100% Zero-Custody Architecture</span>
      <h2 style="margin:0;font-size:20px;">Where Does the Money Go? &amp; How Does BlockPayne Make a Profit?</h2>
    </div>
    <p class="bp-muted" style="margin:0 0 16px;font-size:13.5px;line-height:1.6;">
      BlockPayne does not act as a bank, custodian, or fund depository. We never touch, pool, or custody merchant or customer money across either payment rail.
    </p>
    <div class="bp-grid-3" style="gap:14px;">
      <div class="bp-card-compact" style="background:var(--bp-bg);border:1px solid var(--bp-border);">
        <strong style="font-size:13.5px;color:#c27848;display:block;margin-bottom:6px;">Rail 1: Direct-to-Wallet Pay</strong>
        <p class="bp-muted" style="font-size:12.5px;margin:0 0 8px;line-height:1.55;">
          <strong>Where money goes:</strong> 100% of customer crypto goes straight peer-to-peer into your private cold or hardware wallet (BIP84/zPub).
        </p>
        <span class="bp-badge bp-badge-neutral" style="font-size:10px;">BlockPayne Custody: 0%</span>
      </div>
      <div class="bp-card-compact" style="background:var(--bp-bg);border:1px solid var(--bp-border);">
        <strong style="font-size:13.5px;color:#0284c7;display:block;margin-bottom:6px;">Rail 2: NOWPayments BYOK</strong>
        <p class="bp-muted" style="font-size:12.5px;margin:0 0 8px;line-height:1.55;">
          <strong>Where money goes:</strong> Customer funds settle directly into your own external NOWPayments merchant account and payout address.
        </p>
        <span class="bp-badge bp-badge-neutral" style="font-size:10px;">BlockPayne Custody: 0%</span>
      </div>
      <div class="bp-card-compact" style="background:var(--bp-bg);border:1px solid var(--bp-border);">
        <strong style="font-size:13.5px;color:#10b981;display:block;margin-bottom:6px;">How BlockPayne Profits</strong>
        <p class="bp-muted" style="font-size:12.5px;margin:0 0 8px;line-height:1.55;">
          <strong>Zero Fund Skimming:</strong> Profit is earned via a tiny software routing fee (<?= bp_e($feeLabel) ?>% direct, <?= bp_e($custodyFeeLabel) ?>% BYOK) debited from your separate <strong>USD Prefund Fee Balance</strong>.
        </p>
        <span class="bp-badge bp-badge-success" style="font-size:10px;">100% Refundable Prefund</span>
      </div>
    </div>
  </section>

  <section class="bp-grid-3 bp-mb-6" aria-label="Other costs and credit">
    <div class="bp-card">
      <?= Icons::svg('zap', 20) ?>
      <h2 class="bp-pricing-card-title">Fee credit</h2>
      <?php if ($welcomeCredit > 0): ?>
        <p class="bp-muted">New merchant registrations receive <strong>$<?= bp_e(number_format($welcomeCredit, 2, '.', '')) ?> USD</strong> in fee credit at signup. This is ledger credit for gateway fees, not a cash payout.</p>
      <?php else: ?>
        <p class="bp-muted">No welcome fee credit is currently configured. Add credit before creating invoices when the gateway fee is enabled.</p>
      <?php endif; ?>
      <p class="bp-muted">Top up through Payhub if the operator has configured it, or via a configured treasury crypto deposit. Shared/direct deposits require manual admin review before crediting.</p>
    </div>
    <div class="bp-card">
      <?= Icons::svg('wallet', 20) ?>
      <h2 class="bp-pricing-card-title">Network &amp; provider costs</h2>
      <p class="bp-muted">Blockchain network charges and any optional forwarding or fiat top-up provider charges are separate from this gateway rate. They depend on the network and provider; no third-party rate is promised here.</p>
    </div>
    <div class="bp-card">
      <?= Icons::svg('receipt', 20) ?>
      <h2 class="bp-pricing-card-title">When you can invoice</h2>
      <p class="bp-muted">Connect an active receiving wallet and complete account security and any required identity review. With a nonzero gateway fee, merchant invoice creation requires a fee-credit balance above the configured minimum. A fee can exceed the remaining credit; replenish before issuing more invoices.</p>
    </div>
  </section>

  <section class="bp-card bp-mb-6" id="networks">
    <h2 style="margin:0 0 6px;font-size:20px;">Supported payment assets &amp; networks</h2>
    <p class="bp-muted" style="margin:0 0 16px;font-size:13.5px;">These symbols are implemented in the gateway. A merchant can accept a symbol only after connecting an active matching wallet; availability and automatic verification depend on the operator’s live node/provider setup.</p>
    <div class="bp-table-wrap">
      <table class="bp-table">
        <thead><tr><th>Asset</th><th>Network</th><th>Receiving setup</th></tr></thead>
        <tbody>
          <?php foreach ($coins as $coin): ?>
            <tr>
              <td><strong><?= bp_e($coin['symbol']) ?></strong></td>
              <td><?= bp_e($coin['network']) ?></td>
              <td>Public extended key or matching receiving address</td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="bp-subtle" style="font-size:12.5px;margin:12px 0 0;">BTC and LTC can be checked against transaction outputs on unique derived addresses; USDT-TRC20 can be checked against the token transfer. ETH, ERC-20 USDT and BCH need transaction-specific evidence or manual review. A static or reused address is never automatically attributed by balance alone.</p>
  </section>

  <section class="bp-pricing-faq bp-mb-6" aria-label="Pricing and product questions">
    <h2>Before you go live</h2>
    <div class="bp-grid-2">
      <div class="bp-card-compact">
        <h3>Does BlockPayne hold merchants' or customers' money?</h3>
        <p><strong>No.</strong> BlockPayne operates with 100% zero custody across both payment rails. On the Direct rail, funds land directly in your private cold/hardware wallet on-chain. On the Custody rail, payments settle directly into your own external NOWPayments merchant account. BlockPayne never touches, pools, or custodies customer payments.</p>
      </div>
      <div class="bp-card-compact">
        <h3>How does BlockPayne make its profit?</h3>
        <p>BlockPayne is pure software infrastructure. We never skim or intercept funds from customer cryptocurrency payments. Profit is earned strictly through a small platform software fee debited from your separate prepaid USD fee credit balance upon confirmed invoice checkout.</p>
      </div>
      <div class="bp-card-compact">
        <h3>Can I buy, swap or send crypto?</h3>
        <p>No. This is a receiving gateway, not an exchange or payout service. Public extended keys and receiving addresses cannot sign outgoing transfers; no Buy, Swap or payout API is provided.</p>
      </div>
      <div class="bp-card-compact">
        <h3>Are callbacks a payment guarantee?</h3>
        <p>No. Signed merchant callbacks are best-effort, without durable retry delivery. Verify the signature and use the authenticated invoice API to reconcile; <code class="bp-mono">detected</code> is not <code class="bp-mono">confirmed</code>.</p>
      </div>
      <div class="bp-card-compact">
        <h3>What about direct addresses and late payments?</h3>
        <p>Shared/static addresses and some chain deposits need admin-reviewed attribution. Expired invoice addresses are not recycled. Reconcile late payments with their transaction hash; never infer a paid order from a balance change or tiny matching amount.</p>
      </div>
      <div class="bp-card-compact">
        <h3>Are quoted rates always live?</h3>
        <p>No. Crypto quotes can fall back to cached or offline rates, and non-USD conversions are not live FX guarantees. The operator should validate rates and live node responses before accepting real customer payments.</p>
      </div>
    </div>
  </section>

  <div class="bp-card bp-pricing-cta">
    <div>
      <h2 style="margin:0 0 6px;font-size:18px;">Ready to integrate?</h2>
      <p class="bp-muted" style="margin:0;">Start with a verified receiving wallet, then follow the API quick start and checkout lifecycle.</p>
    </div>
    <div class="bp-flex-gap">
      <a class="bp-btn bp-btn-secondary" href="<?= bp_e(bp_url('api-docs')) ?>">Read API docs</a>
      <a class="bp-btn bp-btn-primary" href="<?= bp_e(bp_url($user ? 'dashboard' : 'register')) ?>"><?= $user ? 'Open dashboard' : 'Create account' ?></a>
    </div>
  </div>
</main>

<footer class="bp-pricing-footer bp-subtle" style="padding:36px 16px;">
  <div class="bp-container" style="display:flex;flex-direction:column;gap:18px;">
    <div class="bp-row-between" style="flex-wrap:wrap;gap:12px;">
      <div style="display:flex;align-items:center;gap:10px;">
        <span>&copy; <?= gmdate('Y') ?> <?= bp_e(Settings::get('company_name', $siteTitle)) ?> &middot; Merchant pricing</span>
        <span class="bp-badge bp-badge-success" style="font-size:11px;">100% Refundable Prefunds</span>
      </div>
      <div class="bp-flex-gap">
        <a href="<?= bp_e(bp_url('status')) ?>" style="color:#047857;font-weight:600;">System Status (99.99%)</a>
        <a href="<?= bp_e(bp_url('')) ?>">Home</a>
        <a href="<?= bp_e(bp_url('referral')) ?>">Refer &amp; Earn</a>
        <a href="<?= bp_e(bp_url('api-docs')) ?>">API documentation</a>
      </div>
    </div>
    <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px 16px;font-size:12px;color:#64748b;line-height:1.5;">
      <?= bp_e(Settings::get('company_name', 'BlockPayne Technologies Limited')) ?> &bull; CAC: <strong><?= bp_e(Settings::get('company_rc_number', 'RC 1894203')) ?></strong> &bull; Primary Domain: <a href="https://<?= bp_e(Settings::get('primary_domain', 'payhub.com.ng')) ?>" target="_blank" rel="noopener" style="color:#0284c7;font-weight:600;"><?= bp_e(Settings::get('primary_domain', 'payhub.com.ng')) ?></a> &bull; <?= bp_e(Settings::get('company_address', 'Plot 12, Admiralty Way, Lekki Phase 1, Lagos, Nigeria')) ?> &bull; Hotline: <?= bp_e(Settings::get('company_hotline', '+234 1 800 2562')) ?>
    </div>
    <div style="display:flex;justify-content:center;gap:14px;flex-wrap:wrap;font-size:12.5px;padding-top:12px;border-top:1px solid var(--bp-border);color:var(--bp-subtle);">
      <a href="<?= bp_e(bp_url('privacy')) ?>">Privacy Policy</a>
      <span>&bull;</span>
      <a href="<?= bp_e(bp_url('terms')) ?>">Terms of Service</a>
      <span>&bull;</span>
      <a href="<?= bp_e(bp_url('aml')) ?>">AML Policy</a>
      <span>&bull;</span>
      <a href="<?= bp_e(bp_url('refund')) ?>">Refund Policy (100% Guarantee)</a>
      <span>&bull;</span>
      <a href="<?= bp_e(bp_url('risk-disclosure')) ?>">Risk Disclosure</a>
      <span>&bull;</span>
      <a href="<?= bp_e(bp_url('chargeback-policy')) ?>">Charge Back Policy</a>
      <span>&bull;</span>
      <a href="<?= bp_e(bp_url('cookies')) ?>">Cookie Policy</a>
      <span>&bull;</span>
      <a href="<?= bp_e(bp_url('status')) ?>">System Status</a>
    </div>
  </div>
</footer>
<?php
$bodyContent = (string) ob_get_clean();
$pageTitle = 'Pricing';
require __DIR__ . '/layout.php';
