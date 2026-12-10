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
    'privacy'    => 'Privacy Policy',
    'terms'      => 'Terms of Service',
    'aml'        => 'Anti-Money Laundering (AML) & Sanctions Policy',
    'refund'     => 'Cryptocurrency Refund & Cancellation Policy',
    'risk'       => 'Digital Asset Risk Disclosure Statement',
    'chargeback' => 'Chargeback & Dispute Policy (Zero Friendly Fraud)',
    'cookies'    => 'Cookie & Tracking Policy',
];

$pageTitle = $titles[$policyKey] ?? 'Legal & Compliance';

ob_start();
?>
<header class="bp-topbar bp-public-topbar">
  <div class="bp-container bp-topbar-inner">
    <a href="<?= bp_e(bp_url('')) ?>" class="bp-brand-row" aria-label="<?= bp_e($siteTitle) ?>">
      <?= DynamicBrand::renderLogoIcon($siteTitle) ?>
      <span class="bp-nav-brand-title"><?= bp_e($siteTitle) ?></span>
    </a>
    <nav class="bp-flex-gap bp-nav-desktop" aria-label="Main Navigation">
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
              <span>Get Started Now</span>
              <?= Icons::svg('arrow-right', 15) ?>
            </a>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</header>

<main class="bp-container" style="padding-top:36px;padding-bottom:80px;max-width:960px;">
  <!-- Compliance Navigation Tabs -->
  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:32px;padding-bottom:16px;border-bottom:1px solid var(--bp-border);">
    <a href="<?= bp_e(bp_url('privacy')) ?>" class="bp-btn <?= $policyKey === 'privacy' ? 'bp-btn-primary' : 'bp-btn-secondary' ?> bp-btn-sm">
      <?= Icons::svg('shield', 14) ?>
      <span>Privacy</span>
    </a>
    <a href="<?= bp_e(bp_url('terms')) ?>" class="bp-btn <?= $policyKey === 'terms' ? 'bp-btn-primary' : 'bp-btn-secondary' ?> bp-btn-sm">
      <?= Icons::svg('book', 14) ?>
      <span>Terms</span>
    </a>
    <a href="<?= bp_e(bp_url('aml')) ?>" class="bp-btn <?= $policyKey === 'aml' ? 'bp-btn-primary' : 'bp-btn-secondary' ?> bp-btn-sm">
      <?= Icons::svg('lock', 14) ?>
      <span>AML &amp; KYC</span>
    </a>
    <a href="<?= bp_e(bp_url('refund')) ?>" class="bp-btn <?= $policyKey === 'refund' ? 'bp-btn-primary' : 'bp-btn-secondary' ?> bp-btn-sm">
      <?= Icons::svg('rotate-ccw', 14) ?>
      <span>Refund Policy</span>
    </a>
    <a href="<?= bp_e(bp_url('risk-disclosure')) ?>" class="bp-btn <?= $policyKey === 'risk' ? 'bp-btn-primary' : 'bp-btn-secondary' ?> bp-btn-sm">
      <?= Icons::svg('alert-triangle', 14) ?>
      <span>Risk Disclosure</span>
    </a>
    <a href="<?= bp_e(bp_url('chargeback-policy')) ?>" class="bp-btn <?= $policyKey === 'chargeback' ? 'bp-btn-primary' : 'bp-btn-secondary' ?> bp-btn-sm">
      <?= Icons::svg('shield-alert', 14) ?>
      <span>Chargeback Policy</span>
    </a>
    <a href="<?= bp_e(bp_url('cookies')) ?>" class="bp-btn <?= $policyKey === 'cookies' ? 'bp-btn-primary' : 'bp-btn-secondary' ?> bp-btn-sm">
      <?= Icons::svg('sliders', 14) ?>
      <span>Cookie Policy</span>
    </a>
  </div>

  <article class="bp-card" style="padding:32px 36px;line-height:1.7;">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:20px;border-bottom:1px solid var(--bp-border);padding-bottom:16px;">
      <div>
        <span class="bp-badge bp-badge-info bp-mb-2">Official Regulatory Policy</span>
        <h1 style="font-size:26px;margin:4px 0 0;letter-spacing:-0.02em;"><?= bp_e($titles[$policyKey] ?? 'Policy') ?></h1>
      </div>
      <div class="bp-subtle" style="font-size:13px;">
        Last updated: <?= gmdate('F Y') ?> &middot; Version 2.5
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
        <h2>1. Scope of Software Services &amp; Custody Distinction</h2>
        <p><strong>Zero Platform Custody Across All Rails:</strong> <?= bp_e($siteTitle) ?> is a decentralized payment gateway infrastructure provider. <?= bp_e($siteTitle) ?> <strong>does not hold, pool, intercept, or custody merchants' or their customers' money for either payment rail</strong> ("Direct-to-Wallet Rail" and "Third-Party Processor / Custody Provider Rail").</p>
        <ul>
          <li><strong>Direct-to-Wallet Rail (100% Non-Custodial):</strong> <?= bp_e($siteTitle) ?> generates public deposit addresses strictly from the Merchant's watch-only extended public keys (<code class="bp-mono">xPub/zPub</code>). <?= bp_e($siteTitle) ?> never generates, accesses, stores, or transmits private spending keys or recovery seed phrases. Once a buyer broadcasts a transaction to the blockchain, 100% of the funds settle directly peer-to-peer into the Merchant's external private cold or hardware wallet. <?= bp_e($siteTitle) ?> has zero technical ability to reverse, freeze, or recover funds sent to an incorrect or compromised <code class="bp-mono">xPub/zPub</code> configured by the Merchant.</li>
          <li><strong>Custody / Provider Rail (Third-Party Processor BYOK via NOWPayments):</strong> Optional processed rail where the merchant connects their own external processor account (such as NOWPayments) using personal API credentials ("Bring Your Own Key"). Customer payments route directly into the <strong>Merchant's own external NOWPayments account</strong> and are settled under the provider's terms to the Merchant's designated payout address. <strong>BlockPayne never receives, touches, or holds the customer's funds at any time.</strong> BlockPayne acts purely as an API routing software connector between the checkout interface and the merchant's external provider account.</li>
        </ul>

        <h2>1.1 Payment Flow &amp; Fund Destination Transparency</h2>
        <p>For complete regulatory and commercial clarity regarding fund custody and revenue:</p>
        <ul>
          <li><strong>Where Does Customer Money Go?</strong> On the Direct Rail, customer funds go 100% directly to the merchant's private blockchain addresses. On the Third-Party Processor Rail, customer funds go 100% directly into the merchant's own external NOWPayments merchant account and payout address. At no point in either rail do customer or merchant funds flow through or get held in BlockPayne accounts or bank balances.</li>
          <li><strong>How BlockPayne Generates Revenue &amp; Profit:</strong> BlockPayne operates strictly as software-as-a-service (SaaS) infrastructure. BlockPayne <strong>never clips, skims, or intercepts funds from customer cryptocurrency payments</strong>. BlockPayne's profit is earned exclusively through transparent software platform fees (e.g. <?= bp_e(number_format(Settings::float('gateway_fee_percent', 1.0), 2)) ?>% for direct rail, or <?= bp_e(number_format(Settings::float('custody_fee_percent', 0.50), 2)) ?>% for provider routing) debited from the merchant's separate prepaid USD fee credit balance upon confirmed invoice settlement.</li>
        </ul>

        <h2>2. Nigerian VASP &amp; CBN Regulatory Statement</h2>
        <p><?= bp_e($siteTitle) ?> is developed and operated by <strong><?= bp_e(Settings::get('company_name', 'BlockPayne Technologies Limited')) ?></strong> (CAC <strong><?= bp_e(Settings::get('company_rc_number', 'RC 1894203')) ?></strong>), located at <?= bp_e(Settings::get('company_address', 'Plot 12, Admiralty Way, Lekki Phase 1, Lagos, Nigeria')) ?>, as the dedicated non-custodial cryptocurrency payments software rail of primary domain <a href="https://<?= bp_e(Settings::get('primary_domain', 'payhub.com.ng')) ?>" target="_blank" rel="noopener"><strong><?= bp_e(Settings::get('primary_domain', 'payhub.com.ng')) ?></strong></a>. In operating its decentralized non-custodial software, <?= bp_e($siteTitle) ?> adheres to the Securities and Exchange Commission (SEC) of Nigeria Rules on Digital Assets and Virtual Asset Service Providers (VASPs), as well as Central Bank of Nigeria (CBN) regulatory circulars. Across both payment rails (direct watch-only derivation and third-party NOWPayments BYOK integration), <?= bp_e($siteTitle) ?> provides non-custodial cryptographic software tools and does not hold merchant digital asset balances, customer payments, or execute custodial fiat currency remittances.</p>

        <h2>3. Merchant Prefund Balance &amp; 100% Refund Guarantee</h2>
        <p>A transparent <?= bp_e(number_format(Settings::float('gateway_fee_percent', 1.0), 2)) ?>% gateway fee is debited from the merchant's USD prefund fee credit balance upon confirmation of each invoice. The fee is charged once per confirmed invoice. For optional custody-processed checkouts (NOWPayments), a separate token <?= bp_e(number_format(Settings::float('custody_fee_percent', 0.50), 2)) ?>% custody fee applies, debited directly from the merchant's USD prefund wallet balance upon confirmation.</p>
        <p><strong>100% Refundability Guarantee:</strong> Unused prefund balances remain <strong>100% refundable on demand</strong> upon merchant request or account closure, minus applicable network miner or bank transfer fees, provided the account is not subject to an active AML/sanctions hold. There are zero cancellation penalties or forfeiture clauses.</p>

        <h2>3.1. Partner Referral Program &amp; Promotional Fee Credits</h2>
        <p>Referral program bonuses represent non-withdrawable promotional fee credits dedicated exclusively to offsetting software checkout fees on the platform. To prevent artificial prefund manipulation and Sybil attacks, referral rewards begin in a pending state and unlock to available status only after the invited merchant completes onboarding (email verification, security PIN enrollment, active receiving wallet) and processes at least $50.00 USD in settled customer checkouts. Any attempts at self-referral, circular referral, wallet overlap, wash trading, or bot registrations result in immediate disqualification and forfeiture of accrued promotional credits.</p>

        <h2>4. Merchant Address Verification Responsibilities</h2>
        <p>Before directing live commercial traffic, merchants are responsible for testing and verifying the first three child addresses derived by <?= bp_e($siteTitle) ?> from their <code class="bp-mono">xPub/zPub</code> against their external hardware or software wallet (e.g. Sparrow, Electrum, BlueWallet, Ledger). Merchants must also validate the <code class="bp-mono">X-BlockPayne-Signature</code> (HMAC-SHA256) header on every incoming webhook payload before order dispatch.</p>

        <h2>5. Prohibited Uses</h2>
        <p>The service may not be used for illegal narcotics, counterfeit goods, human exploitation, unauthorized firearms, terrorist financing, ransomware extortion, or any activity prohibited by international sanctions or local laws.</p>

        <h2>6. Limitation of Liability</h2>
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

    <?php elseif ($policyKey === 'refund'): ?>
      <section>
        <h2>1. Inherent Blockchain Finality &amp; Irreversibility</h2>
        <p>Transactions executed on decentralized public blockchains (including Bitcoin, Ethereum, Tron, Litecoin, and Bitcoin Cash) are cryptographically signed and permanent once broadcast. Neither <?= bp_e($siteTitle) ?>, network miners, validator nodes, nor payment gateways have the technical or operational capability to freeze, claw back, reverse, or cancel an on-chain cryptocurrency transfer.</p>

        <h2>2. Merchant-Directed Refund Authority</h2>
        <p>In direct-to-wallet non-custodial checkout mode, 100% of customer funds transfer peer-to-peer directly into the merchant's private receiving wallet. <?= bp_e($siteTitle) ?> never holds, escrows, or pools direct payments. Consequently, all refund requests, returns, product cancellations, or billing adjustments must be addressed to and issued by the merchant of record in accordance with their independent merchant return policy.</p>

        <h2>3. Underpayments and Overpayments</h2>
        <ul>
          <li><strong>Underpayment:</strong> Invoices paid below the quoted crypto amount do not confirm automatically. Invoices transition to <code class="bp-mono">manual_review</code>. The merchant can either contact the customer to submit the remaining balance or issue a refund for the partial amount received.</li>
          <li><strong>Overpayment:</strong> When a customer overpays, the invoice settles as confirmed. Any excess crypto overpayment may be refunded by the merchant directly to the customer’s specified refund address, less applicable blockchain network gas fees.</li>
        </ul>

        <h2>4. Non-Refundable Blockchain Mining &amp; Gas Fees</h2>
        <p>Network transaction fees (miner fees on Bitcoin or gas on Ethereum and Tron) are paid directly to decentralized network validators for block inclusion and are strictly non-refundable under all circumstances.</p>

        <h2>5. Custody Rail (Processed Mode) Refunds</h2>
        <p>For merchants operating under the optional Custody Processed Rail (NOWPayments provider), refund payouts can be initiated through the merchant's custody provider account or via API directly to the buyer's designated return crypto address.</p>

        <h2>6. Submitting a Refund Ingestion Request</h2>
        <p>Customers seeking refunds should contact the originating merchant store with their original invoice reference number, payment transaction hash (<code class="bp-mono">tx_hash</code>), and a verified recipient crypto wallet address matching the same blockchain network.</p>

        <h2 id="prefund-guarantee">7. Merchant USD Prefund Balance 100% Refund Guarantee</h2>
        <div style="background:rgba(16,185,129,0.08);border:1px solid rgba(16,185,129,0.3);border-radius:10px;padding:16px 20px;margin:14px 0;">
          <h3 style="margin:0 0 6px;color:#047857;font-size:16px;">100% Refundable Prefund Deposits Policy</h3>
          <p style="margin:0;font-size:13.5px;color:#334155;line-height:1.6;">
            Merchants may deposit fee credits into their USD prefund balance to cover the 0.50% &ndash; 1.00% gateway fee. In accordance with our financial transparency charter, <strong>100% of any unused prefund balance is fully refundable at any time on demand</strong>. When an account is closed or a prefund refund is submitted, the remaining balance is refunded to the merchant's designated bank account or crypto address within 1-2 business days with zero cancellation fees or penalties.
          </p>
        </div>
      </section>

    <?php elseif ($policyKey === 'risk'): ?>
      <section>
        <h2>1. Extreme Market Price Volatility &amp; Multi-Oracle Quote Locking</h2>
        <p>Digital assets and cryptocurrencies exhibit significant intraday price volatility. Fiat-to-crypto market exchange rates can fluctuate dramatically within short time horizons. Invoices generated through <?= bp_e($siteTitle) ?> pull real-time aggregated quotes from redundant exchange oracles (Coinbase, Binance, CoinGecko) and enforce a <strong>strict 15-minute quote lock</strong>. During this window, the exchange rate is guaranteed against market slippage. If a buyer broadcasts payment after the quote timer expires, the invoice enters manual reconciliation to protect the merchant against market divergence.</p>

        <h2>2. No Government Deposit Insurance Protection</h2>
        <p>Cryptocurrency assets, watch-only wallet balances, and merchant prefund credits are not bank deposits and are not insured by any governmental or regulatory deposit insurance scheme, including the Federal Deposit Insurance Corporation (FDIC), Financial Services Compensation Scheme (FSCS), Nigeria Deposit Insurance Corporation (NDIC), or Securities Investor Protection Corporation (SIPC).</p>

        <h2>3. Non-Custodial Key Security &amp; Sole Custody</h2>
        <p>In non-custodial mode, merchants retain exclusive ownership and custody of their private spending keys, seed phrases, and hardware wallets. <?= bp_e($siteTitle) ?> only requires watch-only extended public keys (<code class="bp-mono">zPub/xPub</code>) and receiving addresses. <em>If a merchant loses, exposes, or misplaces their private key or mnemonic seed, funds cannot be recovered by <?= bp_e($siteTitle) ?>.</em></p>

        <h2>4. Protocol Changes, Hard Forks &amp; Reorganizations</h2>
        <p>Underlying decentralized blockchain protocols are subject to sudden upgrades, consensus changes, network splits (hard forks), and chain reorganizations. While <?= bp_e($siteTitle) ?> enforces block confirmation thresholds before marking invoices confirmed, protocol-level anomalies are beyond gateway control.</p>

        <h2>5. Network Congestion &amp; Mempool Delays</h2>
        <p>During periods of peak blockchain demand, mempool backlogs and gas fee spikes can cause delayed block confirmations. Customers who submit insufficient network priority fees may experience confirmation delays that outlast standard invoice timers.</p>

        <h2>6. Third-Party Node &amp; RPC Availability</h2>
        <p>Automated confirmation checks utilize distributed block explorers and JSON-RPC nodes. Periodic node rate limits or network latency may temporarily defer automated status polling, necessitating administrative attestation or retry cycles.</p>
      </section>

    <?php elseif ($policyKey === 'chargeback'): ?>
      <section>
        <h2>1. Cryptographic Blockchain Immunity to Chargebacks</h2>
        <p>Decentralized public blockchain payments do not rely on centralized credit card networks, acquiring banks, or automated clearinghouses. Every transaction is authenticated with the sender’s cryptographic private key. As a result, <strong>traditional card payment chargebacks, unauthorized bank reversals, and friendly fraud clawbacks are technically impossible</strong> on confirmed cryptocurrency transactions.</p>

        <h2>2. Merchant Protection from Friendly Fraud</h2>
        <p>Merchants accepting payments via <?= bp_e($siteTitle) ?> enjoy complete immunity from abusive credit card chargebacks, retrospective bank clawbacks, and arbitrary card network dispute fees. Once a customer’s crypto transaction achieves required block confirmations, the funds are irrevocably settled.</p>

        <h2>3. Amicable Dispute Resolution Between Buyer and Merchant</h2>
        <p>The absence of bank-enforced chargebacks does not extinguish merchant obligations under commercial contracts and consumer protection laws. If a customer is dissatisfied with goods or services delivered, delivery delays, or defective merchandise, both parties are expected to resolve grievances in good faith through the merchant's customer support and return procedures.</p>

        <h2>4. Prevention of Stolen Funds &amp; Mixer Ingestion</h2>
        <p>While confirmed blockchain transfers cannot be reversed, <?= bp_e($siteTitle) ?> enforces automated transaction forensics and cPHulk security monitoring to identify addresses associated with known ransomware, darknet mixers, or sanctioned entities. Any merchant found laundering stolen digital assets or engaging in deceptive practices will have their API keys revoked, merchant accounts permanently banned, and incident dossiers forwarded to competent law enforcement authorities.</p>

        <h2>5. Payhub Fiat Top-Up Chargeback Policy</h2>
        <p>For USD prefund wallet top-ups funded via fiat payment channels (Payhub bank transfer or debit cards), any chargeback or reversal initiated through banking networks will result in an immediate debit of the corresponding amount from the merchant's fee balance. If the account enters an uncollateralized negative balance, API invoice generation is suspended pending manual review.</p>

        <h2>6. Merchant Code of Conduct &amp; Fair Dealing</h2>
        <p>All merchants utilizing <?= bp_e($siteTitle) ?> agree to provide accurate product descriptions, transparent fulfillment timelines, clear refund policies, and accessible customer contact channels on their public websites.</p>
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

<footer style="border-top:1px solid var(--bp-border);padding:32px 16px;text-align:center;" class="bp-subtle">
  <div class="bp-container" style="display:flex;flex-direction:column;gap:14px;">
    <div class="bp-row-between" style="font-size:13px;flex-wrap:wrap;gap:12px;">
      <span>&copy; <?= gmdate('Y') ?> <?= bp_e(Settings::get('company_name', $siteTitle)) ?> &middot; Legal &amp; Regulatory Compliance</span>
      <div class="bp-flex-gap" style="flex-wrap:wrap;gap:10px;">
        <a href="<?= bp_e(bp_url('status')) ?>" style="color:#047857;font-weight:600;">System Status (99.99%)</a>
        <span>&middot;</span>
        <a href="<?= bp_e(bp_url('privacy')) ?>">Privacy Policy</a>
        <span>&middot;</span>
        <a href="<?= bp_e(bp_url('terms')) ?>">Terms of Service</a>
        <span>&middot;</span>
        <a href="<?= bp_e(bp_url('aml')) ?>">AML Policy</a>
        <span>&middot;</span>
        <a href="<?= bp_e(bp_url('refund')) ?>">Refund Policy (100% Guarantee)</a>
        <span>&middot;</span>
        <a href="<?= bp_e(bp_url('risk-disclosure')) ?>">Risk Disclosure</a>
        <span>&middot;</span>
        <a href="<?= bp_e(bp_url('chargeback-policy')) ?>">Chargeback Policy</a>
        <span>&bull;</span>
        <a href="<?= bp_e(bp_url('cookies')) ?>">Cookie Policy</a>
      </div>
    </div>
    <div style="font-size:12px;color:#64748b;">
      <?= bp_e(Settings::get('company_name', 'BlockPayne Technologies Limited')) ?> &bull; CAC: <strong><?= bp_e(Settings::get('company_rc_number', 'RC 1894203')) ?></strong> &bull; Primary Domain: <a href="https://<?= bp_e(Settings::get('primary_domain', 'payhub.com.ng')) ?>" target="_blank" rel="noopener" style="color:#0284c7;font-weight:600;"><?= bp_e(Settings::get('primary_domain', 'payhub.com.ng')) ?></a> &bull; <?= bp_e(Settings::get('company_address', 'Plot 12, Admiralty Way, Lekki Phase 1, Lagos, Nigeria')) ?> &bull; Hotline: <?= bp_e(Settings::get('company_hotline', '+234 1 800 2562')) ?>
    </div>
  </div>
</footer>
<?php
$bodyContent = (string) ob_get_clean();
require __DIR__ . '/layout.php';
