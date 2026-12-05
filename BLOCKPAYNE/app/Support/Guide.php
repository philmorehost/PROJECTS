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
                ['step' => 1, 'title' => 'Select Blockchain Network', 'desc' => 'Choose Bitcoin (SegWit), Litecoin (Bech32), Bitcoin Cash, Ethereum, or Tron (USDT).'],
                ['step' => 2, 'title' => 'Connect Watch-Only Key', 'desc' => 'Paste your BIP84 zPub or static receiving address. Never enter private spending keys.'],
                ['step' => 3, 'title' => 'Automated Derivation', 'desc' => 'Every invoice derives a fresh child address (m/0/i) directly into your private hardware/app wallet.'],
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
            'title' => 'Custody Rail (NOWPayments Processor)',
            'steps' => [
                ['step' => 1, 'title' => 'Connect Provider Account', 'desc' => 'Enter your merchant NOWPayments API key and IPN secret for automated custodial settlement.'],
                ['step' => 2, 'title' => 'Automatic Pilot Activation', 'desc' => 'Confirming and activating your connection automatically enrolls your merchant account into the admin pilot allowlist.'],
                ['step' => 3, 'title' => 'Outbox Queue Health', 'desc' => 'Monitor automated IPN delivery health, destination tags/memos, and signed merchant webhooks.'],
            ],
        ],
        'referral' => [
            'title' => 'Refer & Earn ($5 Dual Bonus Program)',
            'steps' => [
                ['step' => 1, 'title' => 'Share Link or Embed Ads', 'desc' => 'Distribute your 8-character invite URL or copy one of 4 high-converting banner ads for your site.'],
                ['step' => 2, 'title' => 'Dual $5 Reward Credit', 'desc' => 'When your invited merchant completes security enrollment, both of you earn a $5.00 USD reward.'],
                ['step' => 3, 'title' => 'One-Click Balance Boost', 'desc' => 'Convert accumulated referral rewards directly into prefund fee credits with zero deductions.'],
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
                ['step' => 2, 'title' => 'Lockouts & Brute-Force', 'desc' => 'Inspect failed login attempts; assist legitimate merchants locked by automated cPHulk defenses.'],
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
                ['step' => 1, 'title' => 'Fee & Prefund Policies', 'desc' => 'Configure platform gateway fee % (default 1.0%) and welcome credits for newly enrolled merchants.'],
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
        </div>
HTML;
    }
}
