<?php
declare(strict_types=1);

use App\Http\Controllers\AuthController;
use App\Support\DynamicBrand;
use App\Support\Icons;
use App\Support\Settings;

/**
 * Legal, Compliance, AML, Privacy, Terms & Cookie Policy View.
 * Expects $policyKey ('privacy', 'terms', 'aml', 'cookies')
 */
$siteTitle = Settings::get('site_title', 'BlockPayne');
$user = AuthController::user();
$policyKey = $policyKey ?? 'privacy';

$titles = [
    'privacy' => 'Privacy Policy',
    'terms'   => 'Terms of Service',
    'aml'     => 'Anti-Money Laundering (AML) & Sanctions Policy',
    'cookies' => 'Cookie & Tracking Policy',
];

$pageTitle = $titles[$policyKey] ?? 'Legal & Compliance';

ob_start();
?>
<header class="bp-topbar bp-public-topbar">
  <div class="bp-container bp-topbar-inner">
    <a href="<?= bp_e(bp_url('')) ?>" class="bp-brand-row bp-brand-has-logo" aria-label="<?= bp_e($siteTitle) ?>">
      <?= DynamicBrand::renderLogoBadge($siteTitle) ?>
      <span class="<?= DynamicBrand::titleClass() ?>"><?= bp_e($siteTitle) ?></span>
    </a>
    <nav class="bp-flex-gap" aria-label="Main Navigation">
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
  </div>
</header>

<main class="bp-container" style="padding-top:36px;padding-bottom:80px;max-width:960px;">
  <!-- Compliance Navigation Tabs -->
  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:32px;padding-bottom:16px;border-bottom:1px solid var(--bp-border);">
    <a href="<?= bp_e(bp_url('privacy')) ?>" class="bp-btn <?= $policyKey === 'privacy' ? 'bp-btn-primary' : 'bp-btn-secondary' ?> bp-btn-sm">
      <?= Icons::svg('shield', 14) ?>
      <span>Privacy Policy</span>
    </a>
    <a href="<?= bp_e(bp_url('terms')) ?>" class="bp-btn <?= $policyKey === 'terms' ? 'bp-btn-primary' : 'bp-btn-secondary' ?> bp-btn-sm">
      <?= Icons::svg('book', 14) ?>
      <span>Terms of Service</span>
    </a>
    <a href="<?= bp_e(bp_url('aml')) ?>" class="bp-btn <?= $policyKey === 'aml' ? 'bp-btn-primary' : 'bp-btn-secondary' ?> bp-btn-sm">
      <?= Icons::svg('lock', 14) ?>
      <span>AML &amp; KYC Policy</span>
    </a>
    <a href="<?= bp_e(bp_url('cookies')) ?>" class="bp-btn <?= $policyKey === 'cookies' ? 'bp-btn-primary' : 'bp-btn-secondary' ?> bp-btn-sm">
      <?= Icons::svg('sliders', 14) ?>
      <span>Cookie Policy</span>
    </a>
  </div>

  <article class="bp-card" style="padding:32px 36px;line-height:1.7;">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:20px;border-bottom:1px solid var(--bp-border);padding-bottom:16px;">
      <div>
        <span class="bp-badge bp-badge-info bp-mb-2">Official Policy</span>
        <h1 style="font-size:26px;margin:4px 0 0;letter-spacing:-0.02em;"><?= bp_e($titles[$policyKey] ?? 'Policy') ?></h1>
      </div>
      <div class="bp-subtle" style="font-size:13px;">
        Last updated: <?= gmdate('F Y') ?> &middot; Version 2.4
      </div>
    </div>

    <?php if ($policyKey === 'privacy'): ?>
      <section>
        <h2>1. Scope &amp; Commitment</h2>
        <p><?= bp_e($siteTitle) ?> is committed to safeguarding personal, financial, and operational data. As a dual-rail payment infrastructure providing direct non-custodial watch-only derivation and opt-in custody provider rails, our platform is engineered around data minimization, encryption at rest, and zero exposure of spending keys.</p>

        <h2>2. Data We Collect &amp; Store</h2>
        <ul>
          <li><strong>Merchant Profile:</strong> Name, verified email address, encrypted security PIN, and multi-factor authentication enrollment seeds.</li>
          <li><strong>Watch-Only Public Keys:</strong> Public extended account keys (<code class="bp-mono">zPub/xPub</code>) and receiving addresses. <em>We never request, store, or transmit private keys or seed phrases.</em></li>
          <li><strong>Identity &amp; KYC Records:</strong> Identity documents and camera selfies are encrypted client-side using authenticated AES-256-GCM sealed envelopes, stored in inaccessible storage outside web roots, and accessible only by authenticated administrators undergoing step-up security verification.</li>
          <li><strong>Network Logs:</strong> IP addresses and user agents are logged strictly for anti-brute force defense (King's Crown IP firewall) and security auditing. Clean sessions automatically rotate and purge.</li>
        </ul>

        <h2>3. Data Protection &amp; AES-256-GCM Encryption</h2>
        <p>All sensitive credentials, including API keys, webhook secrets, provider access tokens, and TOTP seeds, are sealed using authenticated AES-256-GCM cryptographic vaults bound uniquely to merchant records. Plaintext credentials are never stored in databases or included in unauthenticated browser responses.</p>

        <h2>4. Your Rights (GDPR &amp; CCPA)</h2>
        <p>Merchants possess the right to access, rectify, export, and delete their account data. Merchants can initiate an account deletion request directly within Account Settings. Deletion locks account actions and revokes API keys pending administrator approval, with immediate revocation available at any time prior to approval.</p>

        <h2>5. Contact Information</h2>
        <p>Inquiries regarding privacy or security matters may be directed to our compliance team at <code class="bp-mono"><?= bp_e(Settings::get('admin_alert_email', 'security@' . ($_SERVER['HTTP_HOST'] ?? 'blockpayne.com'))) ?></code>.</p>
      </section>

    <?php elseif ($policyKey === 'terms'): ?>
      <section>
        <h2>1. Nature of the Service</h2>
        <p><?= bp_e($siteTitle) ?> provides non-custodial software and gateway routing interfaces enabling merchants to accept cryptocurrency transactions. In non-custodial direct mode, blockchain transactions transfer value directly from buyers into merchant-controlled wallets. <?= bp_e($siteTitle) ?> does not custody, escrow, or execute spending transactions on behalf of direct users.</p>

        <h2>2. Dual Checkout Rails</h2>
        <ul>
          <li><strong>Direct-to-Wallet Rail:</strong> Zero-custody watch-only child address generation. Merchants retain full responsibility for securing their private recovery phrases and verifying address derivation.</li>
          <li><strong>Custody / Provider Rail:</strong> Optional processed rail where approved provider accounts receive buyer payments and settle under provider liquidity terms. Gated by administrator approval and allowlists.</li>
        </ul>

        <h2>3. Merchant Prefund Account &amp; Fees</h2>
        <p>A transparent <?= bp_e(number_format(Settings::float('gateway_fee_percent', 1.0), 2)) ?>% gateway fee is debited from the merchant's USD prefund fee credit balance upon confirmation of each invoice. The fee is charged once per confirmed invoice. For optional custody-processed checkouts, a separate <?= bp_e(number_format(Settings::float('custody_fee_percent', Settings::float('gateway_fee_percent', 1.0)), 2)) ?>% custody fee applies (configured by the operator to debit from prefund balance or collected seamlessly via conversion markup). Merchants are responsible for maintaining a positive prefund balance to avoid checkout disruption.</p>

        <h2>4. Prohibited Uses</h2>
        <p>The service may not be used for illegal narcotics, counterfeit goods, human exploitation, unauthorized firearms, terrorist financing, ransomware extortion, or any activity prohibited by international sanctions or local laws.</p>

        <h2>5. Limitation of Liability</h2>
        <p><?= bp_e($siteTitle) ?> is provided on an "as-is" and "as-available" basis. We are not liable for blockchain protocol forks, network reorganizations, network gas fee volatility, or merchant loss resulting from compromised private keys.</p>
      </section>

    <?php elseif ($policyKey === 'aml'): ?>
      <section>
        <h2>1. Regulatory Compliance Framework</h2>
        <p><?= bp_e($siteTitle) ?> enforces a risk-based Anti-Money Laundering (AML) and Counter-Terrorist Financing (CTF) program aligned with FATF recommendations, FinCEN guidance, and international financial crime standards.</p>

        <h2>2. Know Your Customer (KYC / KYB)</h2>
        <ul>
          <li><strong>Tier 1 Onboarding:</strong> Multi-factor verification (verified email OTP + security PIN or TOTP authenticator).</li>
          <li><strong>Tier 2 Identity Verification:</strong> Government-issued photo identification and live camera selfie verification with tamper-proof cryptographic nonces to prevent synthetic identity fraud and deepfakes.</li>
          <li><strong>Tier 3 Enhanced Due Diligence (EDD):</strong> Commercial registry documentation and beneficial ownership verification for high-volume merchants.</li>
        </ul>

        <h2>3. Sanctions Screening &amp; Prohibited Jurisdictions</h2>
        <p>We actively screen against OFAC, United Nations, European Union, and UK HM Treasury sanctions lists. Our real-time ISO country geo-firewall blocks incoming connections and checkout access originating from comprehensively sanctioned jurisdictions.</p>

        <h2>4. Blockchain Forensics &amp; Transaction Monitoring</h2>
        <p>Incoming crypto deposits are monitored for high-risk flags including mixer hops, darknet marketplace linkages, ransomware attributions, and sanctioned cluster addresses. Flagged transactions trigger immediate manual review and administrative escrow hold.</p>

        <h2>5. Suspicious Activity Reporting (SAR)</h2>
        <p>Where mandated by applicable regulatory authorities, suspicious transactions and evasion attempts are documented and reported to appropriate Financial Intelligence Units (FIUs).</p>
      </section>

    <?php elseif ($policyKey === 'cookies'): ?>
      <section>
        <h2>1. Strictly Necessary Cookies Only</h2>
        <p><?= bp_e($siteTitle) ?> operates with a zero-tracking philosophy. We do not use third-party analytics cookies, advertising pixels, or cross-site behavioral tracking scripts.</p>

        <h2>2. Cookies Deployed by This Platform</h2>
        <table class="bp-table" style="margin:16px 0;">
          <thead>
            <tr>
              <th>Cookie Name</th>
              <th>Purpose</th>
              <th>Duration</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td><code class="bp-mono">BP_SESSION</code></td>
              <td>Maintains encrypted session state for authenticated merchants and administrators.</td>
              <td>Session / 24 hours</td>
            </tr>
            <tr>
              <td><code class="bp-mono">XSRF-TOKEN</code></td>
              <td>Cryptographic CSRF token preventing cross-site request forgery attacks.</td>
              <td>Session</td>
            </tr>
            <tr>
              <td><code class="bp-mono">bp_theme</code></td>
              <td>Stores local dashboard theme preference (Light / Dark mode).</td>
              <td>Persistent (1 year)</td>
            </tr>
          </tbody>
        </table>

        <h2>3. Managing Cookie Settings</h2>
        <p>You can configure your browser to block or alert you about cookies. Because our cookies are strictly technical and necessary for cryptographic authentication and CSRF defense, disabling them will prevent you from signing in or operating your merchant dashboard.</p>
      </section>
    <?php endif; ?>

    <div style="margin-top:32px;padding-top:20px;border-top:1px solid var(--bp-border);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
      <a href="<?= bp_e(bp_url('')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">&larr; Return to Home</a>
      <div class="bp-flex-gap">
        <a href="<?= bp_e(bp_url('api-docs')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">API Docs</a>
        <a href="<?= bp_e(bp_url('pricing')) ?>" class="bp-btn bp-btn-ghost bp-btn-sm">Pricing</a>
      </div>
    </div>
  </article>
</main>

<footer style="border-top:1px solid var(--bp-border);padding:24px 16px;text-align:center;" class="bp-subtle">
  <div class="bp-container bp-row-between" style="font-size:13px;flex-wrap:wrap;gap:12px;">
    <span>&copy; <?= gmdate('Y') ?> <?= bp_e($siteTitle) ?> &middot; Legal &amp; Regulatory Compliance</span>
    <div class="bp-flex-gap">
      <a href="<?= bp_e(bp_url('privacy')) ?>">Privacy Policy</a>
      <span>&middot;</span>
      <a href="<?= bp_e(bp_url('terms')) ?>">Terms of Service</a>
      <span>&middot;</span>
      <a href="<?= bp_e(bp_url('aml')) ?>">AML Policy</a>
      <span>&middot;</span>
      <a href="<?= bp_e(bp_url('cookies')) ?>">Cookie Policy</a>
    </div>
  </div>
</footer>
<?php
$bodyContent = (string) ob_get_clean();
require __DIR__ . '/layout.php';
