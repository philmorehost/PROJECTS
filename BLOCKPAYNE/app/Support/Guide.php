<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Step-by-Step Interactive Guides for Dashboard Merchant & Admin Sections.
 */
final class Guide
{
    /** @var array<string, array{title:string, steps:array<int, array{step:int, title:string, desc:string}>}> */
    private static array $guides = [
        'overview' => [
            'title' => 'Merchant Operations & Performance Hub',
            'steps' => [
                ['step' => 1, 'title' => 'Monitor Core KPIs', 'desc' => 'Track your 24h confirmed volume, active wallet derivation count, and pending crypto receipts.'],
                ['step' => 2, 'title' => 'Inspect Live Market Tickers', 'desc' => 'Watch live real-time market exchange rates (USD spot prices) across all supported cryptocurrencies.'],
                ['step' => 3, 'title' => 'Maintain Fee Credit', 'desc' => 'Ensure your USD prefund credit stays positive to prevent invoice settlement holds or pauses.'],
            ],
        ],
        'invoices' => [
            'title' => 'Invoice Lifecycle & Payment Settlement',
            'steps' => [
                ['step' => 1, 'title' => 'Generate Invoice', 'desc' => 'Click "+ Invoice" or POST to /api/v1/invoices from your online store, POS, or shopping cart.'],
                ['step' => 2, 'title' => 'Buyer Scans & Pays', 'desc' => 'Customers receive a fresh unique address or QR code with calculated crypto conversion rates.'],
                ['step' => 3, 'title' => 'Automated Confirmation', 'desc' => 'BlockPayne monitors mempools, verifies outputs, deducts the configured gateway fee, and signs webhooks.'],
            ],
        ],
        'wallets' => [
            'title' => 'Non-Custodial HD Extended Keys (zPub / xPub)',
            'steps' => [
                ['step' => 1, 'title' => 'Select Blockchain Network', 'desc' => 'Choose Bitcoin (Native SegWit BIP84 zpub), Litecoin (Bech32), Bitcoin Cash, Ethereum, or Tron (USDT).'],
                ['step' => 2, 'title' => 'Export Watch-Only Key', 'desc' => 'Export master watch-only key from Exodus Desktop, Sparrow Wallet, BlueWallet, Ledger Live, or Electrum.'],
                ['step' => 3, 'title' => 'Safe & Pure Watch-Only', 'desc' => 'Safe to share with tools. Never share or type your 12/24-word seed phrase into online tools or converters.'],
                ['step' => 4, 'title' => 'Automated Derivation', 'desc' => 'Every invoice derives a fresh child address (m/0/i) directly into your private wallet. Zero platform custody.'],
            ],
        ],
        'links' => [
            'title' => 'No-Code Multi-Coin Payment Links',
            'steps' => [
                ['step' => 1, 'title' => 'Create Payment Link', 'desc' => 'Define fixed or flexible fiat amounts, product titles, descriptions, and custom thank-you redirects.'],
                ['step' => 2, 'title' => 'Embed or Share', 'desc' => 'Copy the hosted checkout link, share on social channels, or integrate the pop-up Inline Checkout SDK.'],
                ['step' => 3, 'title' => 'Buyer Coin Selection', 'desc' => 'Customers pick their preferred asset (BTC, ETH, LTC, USDT) at live rates with instant QR codes.'],
            ],
        ],
        'prefund' => [
            'title' => 'Fee Prefund Credit & Overdraft Grace',
            'steps' => [
                ['step' => 1, 'title' => 'Deposit USD Fee Credit', 'desc' => 'Top up using instant Payhub (Nigerian Naira bank transfer / card) or Direct Cryptocurrency.'],
                ['step' => 2, 'title' => 'Transparent Fee Deductions', 'desc' => 'When customer orders confirm, the exact configured gateway fee is debited with a full transaction audit log.'],
                ['step' => 3, 'title' => 'Grace Overdraft Protection', 'desc' => 'Zero-balance accounts receive a 3-transaction grace buffer before payments require admin clearance.'],
            ],
        ],
        'api' => [
            'title' => 'REST API Keys & Webhook Integration',
            'steps' => [
                ['step' => 1, 'title' => 'Reveal Live Credentials', 'desc' => 'Unlock with your 6-digit Master PIN and OTP to reveal your Live API Key and Webhook Secret.'],
                ['step' => 2, 'title' => 'Configure Webhook Endpoint', 'desc' => 'Enter your store HTTPS URL to receive real-time JSON event notifications upon invoice settlement.'],
                ['step' => 3, 'title' => 'Verify HMAC Signatures', 'desc' => 'Validate the X-BlockPayne-Signature header using your webhook secret to prevent spoofed callbacks.'],
            ],
        ],
        'provider' => [
            'title' => 'Custody Rail Setup & Pilot Activation (NOWPayments)',
            'steps' => [
                ['step' => 1, 'title' => 'Create NOWPayments Account', 'desc' => 'Register merchant profile at nowpayments.io and generate your API key under Store Settings -> API Keys.'],
                ['step' => 2, 'title' => 'Configure Payout Settlement', 'desc' => 'Under Payout Settings in NOWPayments, configure your external destination crypto wallet address.'],
                ['step' => 3, 'title' => 'Setup IPN Callback Secret', 'desc' => 'Generate an IPN Secret key to enable cryptographic signature verification (x-nowpayments-sig HMAC-SHA512).'],
                ['step' => 4, 'title' => 'Maintain USD Prefund Credit', 'desc' => 'Keep positive USD prefund balance for token fee deductions billed upon invoice confirmation.'],
                ['step' => 5, 'title' => 'Connect & Pilot Enrollment', 'desc' => 'Enter credentials below and activate connection to automatically enroll in the live pilot allowlist.'],
            ],
        ],
        'referral' => [
            'title' => 'Refer & Earn ($5 Dual Bonus Program)',
            'steps' => [
                ['step' => 1, 'title' => 'Share Link or Embed Ads', 'desc' => 'Distribute your 8-character invite URL or copy one of 4 high-converting banner ads for your site.'],
                ['step' => 2, 'title' => 'Onboarding & Payment Qualification', 'desc' => 'When your invited merchant completes onboarding and accepts their first $50 in customer checkouts, both of you unlock a $5.00 reward.'],
                ['step' => 3, 'title' => 'One-Click Fee Credit', 'desc' => 'Convert unlocked rewards into prefund fee credits to offset checkout fees on your store with zero deductions.'],
            ],
        ],
        'settings' => [
            'title' => 'Merchant Profile, Security & Account Lifecycle',
            'steps' => [
                ['step' => 1, 'title' => 'Store & Contact Profile', 'desc' => 'Update your business name, contact email, and enable real-time login notification alerts.'],
                ['step' => 2, 'title' => 'Step-Up Security Settings', 'desc' => 'Manage email OTP or authenticator app TOTP and rotate your master 6-digit PIN anytime.'],
                ['step' => 3, 'title' => 'Danger Zone Deletion', 'desc' => 'Submit or revoke permanent account deletion requests under complete data privacy compliance.'],
            ],
        ],
        'admin_merchants' => [
            'title' => 'Merchant Directory & Account Auditing',
            'steps' => [
                ['step' => 1, 'title' => 'Directory Inspection', 'desc' => 'View all registered merchants, fee prefund balances, confirmed order counts, and security states.'],
                ['step' => 2, 'title' => 'Secure Login & Management', 'desc' => 'Securely log into merchant accounts, edit merchant profile details, reset passwords, and suspend or unsuspend access.'],
                ['step' => 3, 'title' => 'Pending Deletions Queue', 'desc' => 'Review formal account erasure requests and safely approve permanent merchant deletion.'],
            ],
        ],
        'admin_kyc' => [
            'title' => 'Identity Verification & Compliance Review',
            'steps' => [
                ['step' => 1, 'title' => 'Camera Nonce Auditing', 'desc' => 'Ensure selfie and document uploads originated from a signed, user-bound camera challenge.'],
                ['step' => 2, 'title' => 'Authenticated Decryption', 'desc' => 'Unlock admin step-up to decrypt and review merchant passport and liveness selfie captures.'],
                ['step' => 3, 'title' => 'Approve or Reject', 'desc' => 'Approve legitimate merchants to unlock live API keys or reject with specific compliance notes.'],
            ],
        ],
        'admin_security' => [
            'title' => 'cPHulk Brute-Force & Firewall Defense',
            'steps' => [
                ['step' => 1, 'title' => 'Real-Time Threat Logs', 'desc' => 'Audit failed sign-in attempts, account lock triggers, and suspicious network activities.'],
                ['step' => 2, 'title' => 'IP Whitelist & Blacklist', 'desc' => 'Deploy custom CIDR subnet firewall rules to permanently block malicious actors or allow offices.'],
                ['step' => 3, 'title' => 'King Crown Whitelist', 'desc' => 'Accounts with 5 clean consecutive logins automatically obtain green crown trusted status.'],
            ],
        ],
        'admin_countries' => [
            'title' => 'ISO Global Country Firewall',
            'steps' => [
                ['step' => 1, 'title' => '250 ISO Jurisdictions', 'desc' => 'Search all recognized ISO country codes and review active geo-blocking firewall policies.'],
                ['step' => 2, 'title' => 'Sanctions Enforcement', 'desc' => 'Toggle high-risk FATF or sanctioned jurisdictions to immediately block buyer checkouts.'],
                ['step' => 3, 'title' => 'Domestic Whitelisting', 'desc' => 'Ensure domestic merchant markets (e.g. Nigeria default whitelist) remain unimpeded.'],
            ],
        ],
        'admin_platform' => [
            'title' => 'Gateway Engine, Fees & Rate Markups',
            'steps' => [
                ['step' => 1, 'title' => 'Fee & Prefund Policies', 'desc' => 'Configure platform gateway fee %, custody rail fee %, and welcome credits for newly enrolled merchants.'],
                ['step' => 2, 'title' => 'Live Rate Markup %', 'desc' => 'Set custom exchange rate markup (0% to 20%) applied dynamically to market quotes and /api/rates.'],
                ['step' => 3, 'title' => 'Blockchain Providers', 'desc' => 'Select automatic public explorer mempool failover, custom full nodes, or BlockBee gateways.'],
            ],
        ],
        'admin_profile' => [
            'title' => 'Dedicated Administrator Profile & Branding',
            'steps' => [
                ['step' => 1, 'title' => 'Administrator Credentials', 'desc' => 'Update administrator name, primary login email, and emergency security alert inbox.'],
                ['step' => 2, 'title' => 'Site Logo Upload & Seeding', 'desc' => 'Upload a transparent PNG, SVG, or WebP logo file or reset to the default seeded 3D shield mark.'],
                ['step' => 3, 'title' => 'Security PIN & Payouts', 'desc' => 'Rotate your 6-digit Master Security PIN and configure platform fee revenue treasury addresses.'],
            ],
        ],
        'admin_antimalware' => [
            'title' => 'Deep Antivirus, Anti-Malware & Upload Quarantine',
            'steps' => [
                ['step' => 1, 'title' => 'Pre-Upload Inspection', 'desc' => 'Every file uploaded by merchants is scanned for viruses, webshells, PE/ELF executables, and polyglots.'],
                ['step' => 2, 'title' => 'Automated Quarantine', 'desc' => 'Infected files are neutralized and moved to isolated non-executable storage, logging forensic details.'],
                ['step' => 3, 'title' => '3-Strike Merchant Lockout', 'desc' => 'Three consecutive infected upload attempts automatically lock the merchant account and notify compliance.'],
            ],
        ],
    ];

    /**
     * Render the responsive, interactive step-by-step guide card for a dashboard section.
     */
    public static function render(string $sectionKey): string
    {
        $info = self::$guides[$sectionKey] ?? null;
        if ($info === null) {
            return '';
        }

        $title = htmlspecialchars($info['title'], ENT_QUOTES, 'UTF-8');
        $key = htmlspecialchars($sectionKey, ENT_QUOTES, 'UTF-8');

        $stepsHtml = '';
        foreach ($info['steps'] as $s) {
            $num = (int) $s['step'];
            $stTitle = htmlspecialchars($s['title'], ENT_QUOTES, 'UTF-8');
            $stDesc = htmlspecialchars($s['desc'], ENT_QUOTES, 'UTF-8');
            $stepsHtml .= <<<HTML
              <div class="bp-guide-step-card">
                <div class="bp-guide-step-num">{$num}</div>
                <div class="bp-guide-step-content">
                  <div class="bp-guide-step-title">{$stTitle}</div>
                  <div class="bp-guide-step-desc">{$stDesc}</div>
                </div>
              </div>
HTML;
        }

        $extraHtml = '';
        if ($sectionKey === 'wallets') {
            $extraHtml = self::renderWalletsGuideExtra();
        } elseif ($sectionKey === 'provider') {
            $extraHtml = self::renderProviderGuideExtra();
        }

        $helpIcon = Icons::svg('help-circle', 16);
        $chevronIcon = Icons::svg('chevron-down', 14, 'bp-guide-chevron');

        return <<<HTML
        <div class="bp-section-guide" data-guide-section="{$key}">
          <div class="bp-guide-header" onclick="BP.toggleGuide(this)">
            <div class="bp-guide-title">
              {$helpIcon}
              <span>Quick Guide &middot; {$title}</span>
            </div>
            <button type="button" class="bp-guide-toggle-btn" aria-label="Toggle section guide">
              <span class="bp-guide-toggle-text">Hide Guide</span>
              {$chevronIcon}
            </button>
          </div>
          <div class="bp-guide-steps-grid">
            {$stepsHtml}
          </div>
          {$extraHtml}
        </div>
HTML;
    }

    /**
     * Rich interactive setup guide, wallet export cheat sheet, video link & reference docs for Non-Custodial rail.
     */
    private static function renderWalletsGuideExtra(): string
    {
        $videoIcon = Icons::svg('video', 14);
        $downloadIcon = Icons::svg('download', 14);
        $bookIcon = Icons::svg('book', 14);
        $shieldIcon = Icons::svg('shield', 14);
        $externalIcon = Icons::svg('external', 12);

        $gatewayFee = number_format(Settings::float('gateway_fee_percent', 0.50), 2);

        return <<<HTML
          <div class="bp-guide-extra">
            <div class="bp-guide-action-bar">
              <div class="bp-guide-btn-group">
                <a href="https://www.youtube.com/results?search_query=how+to+export+xpub+zpub+wallet" target="_blank" rel="noopener noreferrer" class="bp-guide-video-btn" title="Watch video tutorials on YouTube">
                  {$videoIcon}
                  <span>Watch Video Tutorial &middot; Exporting xPub / zPub</span>
                  {$externalIcon}
                </a>
                <a href="/docs/how-to-get-xpub-zpub" class="bp-guide-doc-btn" download="HOW_TO_GET_XPUB_ZPUB.md" title="Download reference guide in Markdown format">
                  {$downloadIcon}
                  <span>Download Reference Note (.md)</span>
                </a>
              </div>
              <span class="bp-badge bp-badge-neutral" style="font-size:11.5px;color:#c27848;border-color:rgba(194,120,72,0.4);">
                Non-Custodial Fee: {$gatewayFee}% (USD Prefund)
              </span>
            </div>

            <div class="bp-card-compact" style="background:rgba(194,120,72,0.06);border-color:rgba(194,120,72,0.3);margin-bottom:12px;">
              <div style="display:flex;align-items:flex-start;gap:8px;">
                <span style="color:#c27848;margin-top:2px;">{$shieldIcon}</span>
                <div style="font-size:12px;line-height:1.5;color:var(--bp-text);">
                  <strong>Security &amp; Privacy Rule:</strong> Extended public keys (zpub/xpub) are pure watch-only. Anyone with your key can generate fresh receiving addresses and view transaction history, but <strong>cannot spend or move your funds</strong>. <em>Never enter your 12 or 24-word recovery seed phrase into online tools or converters.</em>
                </div>
              </div>
            </div>

            <div style="margin-bottom:8px;font-size:12.5px;font-weight:700;color:var(--bp-text);display:flex;align-items:center;gap:6px;">
              {$bookIcon}
              <span>Step-by-Step Wallet Export Instructions</span>
            </div>

            <div class="bp-wallet-instructions-grid">
              <!-- Exodus Desktop -->
              <div class="bp-wallet-instr-card" style="border-top:2.5px solid #8b5cf6;">
                <div class="bp-wallet-instr-header">
                  <span>Exodus (Desktop Only)</span>
                  <span class="bp-badge bp-badge-success" style="font-size:10px;">Recommended</span>
                </div>
                <ol style="margin:0;padding-left:16px;line-height:1.6;color:var(--bp-muted);">
                  <li>Open Bitcoin wallet in Exodus Desktop.</li>
                  <li>Click three dots (<strong>...</strong>) in top-right.</li>
                  <li>Select <strong>Export XPub</strong>.</li>
                  <li>Open <code>exodus-exports</code> folder on Desktop; copy <code>zpub</code> from the <code>.txt</code> file.</li>
                </ol>
                <div style="margin-top:8px;font-size:11px;">
                  <a href="https://www.exodus.com/support/en/articles/8598696-how-do-i-export-my-xpub-or-zpub" target="_blank" rel="noopener noreferrer" style="color:#8b5cf6;text-decoration:underline;display:inline-flex;align-items:center;gap:3px;">
                    Exodus KB Guide {$externalIcon}
                  </a>
                </div>
              </div>

              <!-- Sparrow Wallet -->
              <div class="bp-wallet-instr-card" style="border-top:2.5px solid #3b82f6;">
                <div class="bp-wallet-instr-header">
                  <span>Sparrow Wallet (Desktop)</span>
                  <span class="bp-badge bp-badge-info" style="font-size:10px;">Advanced</span>
                </div>
                <ol style="margin:0;padding-left:16px;line-height:1.6;color:var(--bp-muted);">
                  <li>Open Bitcoin wallet in Sparrow.</li>
                  <li>Go to <strong>Settings</strong> in left sidebar.</li>
                  <li>In <strong>Script Policy / Keystore</strong>, copy the <code>zpub</code> or <code>xpub</code> key.</li>
                </ol>
                <div style="margin-top:8px;font-size:11px;">
                  <a href="https://www.youtube.com/results?search_query=sparrow+wallet+export+xpub" target="_blank" rel="noopener noreferrer" style="color:#3b82f6;text-decoration:underline;display:inline-flex;align-items:center;gap:3px;">
                    Sparrow Video {$externalIcon}
                  </a>
                </div>
              </div>

              <!-- BlueWallet Mobile -->
              <div class="bp-wallet-instr-card" style="border-top:2.5px solid #06b6d4;">
                <div class="bp-wallet-instr-header">
                  <span>BlueWallet (Mobile App)</span>
                  <span class="bp-badge bp-badge-neutral" style="font-size:10px;">Mobile</span>
                </div>
                <ol style="margin:0;padding-left:16px;line-height:1.6;color:var(--bp-muted);">
                  <li>Open Bitcoin wallet on BlueWallet app.</li>
                  <li>Tap three dots (<strong>...</strong>) in top-right.</li>
                  <li>Tap <strong>Show Wallet XPUB</strong> to view or copy.</li>
                </ol>
                <div style="margin-top:8px;font-size:11px;">
                  <a href="https://www.youtube.com/results?search_query=bluewallet+show+wallet+xpub" target="_blank" rel="noopener noreferrer" style="color:#06b6d4;text-decoration:underline;display:inline-flex;align-items:center;gap:3px;">
                    BlueWallet Video {$externalIcon}
                  </a>
                </div>
              </div>

              <!-- Ledger Hardware -->
              <div class="bp-wallet-instr-card" style="border-top:2.5px solid #10b981;">
                <div class="bp-wallet-instr-header">
                  <span>Ledger (Hardware Wallet)</span>
                  <span class="bp-badge bp-badge-neutral" style="font-size:10px;">Cold Storage</span>
                </div>
                <ol style="margin:0;padding-left:16px;line-height:1.6;color:var(--bp-muted);">
                  <li>Open Bitcoin account in Ledger Live.</li>
                  <li>Click wrench icon (<strong>Edit Account</strong>).</li>
                  <li>Open <strong>Advanced Logs</strong> and copy the <code>"xpub..."</code> string inside quotation marks.</li>
                </ol>
                <div style="margin-top:8px;font-size:11px;">
                  <a href="https://support.ledger.com/article/4404388633489-zd" target="_blank" rel="noopener noreferrer" style="color:#10b981;text-decoration:underline;display:inline-flex;align-items:center;gap:3px;">
                    Ledger Support {$externalIcon}
                  </a>
                </div>
              </div>

              <!-- Electrum Desktop -->
              <div class="bp-wallet-instr-card" style="border-top:2.5px solid #f59e0b;">
                <div class="bp-wallet-instr-header">
                  <span>Electrum (Desktop)</span>
                  <span class="bp-badge bp-badge-neutral" style="font-size:10px;">Desktop</span>
                </div>
                <ol style="margin:0;padding-left:16px;line-height:1.6;color:var(--bp-muted);">
                  <li>Open Bitcoin wallet in Electrum.</li>
                  <li>Click <strong>Wallet</strong> in top menu bar.</li>
                  <li>Select <strong>Information</strong> to copy Master Public Key.</li>
                </ol>
                <div style="margin-top:8px;font-size:11px;">
                  <a href="https://help.coinpanda.io/en/articles/5512014-how-to-export-xpub-ypub-zpub-addresses-from-hd-wallets" target="_blank" rel="noopener noreferrer" style="color:#f59e0b;text-decoration:underline;display:inline-flex;align-items:center;gap:3px;">
                    Coinpanda HD Wallets Guide {$externalIcon}
                  </a>
                </div>
              </div>
            </div>
          </div>
HTML;
    }

    /**
     * Rich interactive setup guide, provider connection steps, video link & documentation for Custody rail.
     */
    private static function renderProviderGuideExtra(): string
    {
        $videoIcon = Icons::svg('video', 14);
        $codeIcon = Icons::svg('code', 14);
        $shieldIcon = Icons::svg('shield', 14);
        $externalIcon = Icons::svg('external', 12);

        $custodyFee = number_format(Settings::float('custody_fee_percent', 0.60), 2);

        return <<<HTML
          <div class="bp-guide-extra">
            <div class="bp-guide-action-bar">
              <div class="bp-guide-btn-group">
                <a href="https://www.youtube.com/results?search_query=nowpayments+api+key+ipn+setup" target="_blank" rel="noopener noreferrer" class="bp-guide-video-btn" title="Watch video tutorial on YouTube">
                  {$videoIcon}
                  <span>Watch Video Tutorial &middot; NOWPayments API &amp; IPN Setup</span>
                  {$externalIcon}
                </a>
                <a href="/api-docs#checkout-rails" class="bp-guide-doc-btn" title="View technical documentation for custody rails">
                  {$codeIcon}
                  <span>View Custody Rail API Docs</span>
                </a>
              </div>
              <span class="bp-badge bp-badge-info" style="font-size:11.5px;color:#0284c7;border-color:rgba(2,132,199,0.4);">
                Custody Token Fee: {$custodyFee}% (USD Prefund)
              </span>
            </div>

            <div class="bp-card-compact" style="background:rgba(2,132,199,0.06);border-color:rgba(2,132,199,0.3);margin-bottom:12px;">
              <div style="display:flex;align-items:flex-start;gap:8px;">
                <span style="color:#0284c7;margin-top:2px;">{$shieldIcon}</span>
                <div style="font-size:12px;line-height:1.5;color:var(--bp-text);">
                  <strong>Custody Rail Architecture (Zero Platform Custody):</strong> NOWPayments handles destination tags, multi-asset conversions, and liquidity settlement straight to your own provider account/payout wallet. <strong>BlockPayne NEVER holds, pools, or touches merchant or customer funds.</strong> BlockPayne encrypts your credentials using AES-256-GCM and verifies callbacks via sorted HMAC-SHA512. <strong>Activating your connection automatically enrolls your merchant account into the admin pilot allowlist.</strong>
                </div>
              </div>
            </div>

            <div class="bp-wallet-instructions-grid">
              <div class="bp-wallet-instr-card" style="border-top:2.5px solid #0284c7;">
                <div class="bp-wallet-instr-header">
                  <span>1. Generate NOWPayments API Key</span>
                  <span class="bp-badge bp-badge-neutral" style="font-size:10px;">Step 1</span>
                </div>
                <p style="margin:0;line-height:1.55;color:var(--bp-muted);">
                  Sign up or log in at <code>nowpayments.io</code>. Open <strong>Store Settings &rarr; API Keys</strong> and generate a live merchant API key.
                </p>
              </div>

              <div class="bp-wallet-instr-card" style="border-top:2.5px solid #0284c7;">
                <div class="bp-wallet-instr-header">
                  <span>2. Configure Payout Address</span>
                  <span class="bp-badge bp-badge-neutral" style="font-size:10px;">Step 2</span>
                </div>
                <p style="margin:0;line-height:1.55;color:var(--bp-muted);">
                  In your NOWPayments account under <strong>Payout Settings</strong>, specify your external destination cryptocurrency addresses to receive automated settlement.
                </p>
              </div>

              <div class="bp-wallet-instr-card" style="border-top:2.5px solid #0284c7;">
                <div class="bp-wallet-instr-header">
                  <span>3. Instant Payment Secret (IPN)</span>
                  <span class="bp-badge bp-badge-neutral" style="font-size:10px;">Step 3</span>
                </div>
                <p style="margin:0;line-height:1.55;color:var(--bp-muted);">
                  Under <strong>Store Settings &rarr; IPN</strong>, generate an IPN Secret key to enable cryptographic signature verification (<code>x-nowpayments-sig</code>).
                </p>
              </div>

              <div class="bp-wallet-instr-card" style="border-top:2.5px solid #0284c7;">
                <div class="bp-wallet-instr-header">
                  <span>4. Prefund Fee Credit Balance</span>
                  <span class="bp-badge bp-badge-neutral" style="font-size:10px;">Step 4</span>
                </div>
                <p style="margin:0;line-height:1.55;color:var(--bp-muted);">
                  Ensure your USD prefund fee credit wallet is funded. Platform custody fee is dynamically debited at <strong>{$custodyFee}%</strong> upon order confirmation.
                </p>
              </div>

              <div class="bp-wallet-instr-card" style="border-top:2.5px solid #0284c7;">
                <div class="bp-wallet-instr-header">
                  <span>5. Connect &amp; Auto Pilot Activation</span>
                  <span class="bp-badge bp-badge-success" style="font-size:10px;">Step 5</span>
                </div>
                <p style="margin:0;line-height:1.55;color:var(--bp-muted);">
                  Enter your API Key and IPN Secret in the form below and click <strong>Connect Provider Account</strong>. Activating instantly enrolls you in the pilot allowlist.
                </p>
              </div>
            </div>
          </div>
HTML;
    }
}
