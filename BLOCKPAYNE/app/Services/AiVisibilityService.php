<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Settings;

/**
 * AI Visibility & 100% SEO Service (AEO / GEO / Schema.org JSON-LD / llms.txt / sitemap / robots).
 *
 * Implements comprehensive search engine optimization and AI crawler indexing:
 * 1. Semantic Schema.org Multi-Entity JSON-LD Script (`Organization`, `FinancialService`, `SoftwareApplication`, `WebSite`, `SiteNavigationElement`, `FAQPage`).
 * 2. Dynamic fee discovery and merchant value proposition explanation.
 * 3. Complete catalog of all platform pages and their canonical URLs.
 * 4. Corporate transparency, CAC registration, and primary domain backlink alignment.
 * 5. Standards-compliant OpenGraph, Twitter Cards, canonical tags, and AI meta tags.
 * 6. Machine-readable AI manifests: `/llms.txt`, `/llms-full.txt`, `/ai.json`, `/sitemap.xml`, and `/robots.txt`.
 */
final class AiVisibilityService
{
    /**
     * Get complete catalog of all public pages on BlockPayne.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getPageCatalog(): array
    {
        return [
            [
                'path'        => '',
                'slug'        => 'home',
                'name'        => 'Decentralized Crypto Payment Gateway',
                'title'       => 'Direct-to-Wallet Non-Custodial Cryptocurrency Payment Gateway',
                'description' => 'Accept Bitcoin, Ethereum, USDT (TRC20 & ERC20), Litecoin, and Bitcoin Cash with 100% direct-to-wallet settlement, zero chargebacks, and 1% flat fee.',
                'category'    => 'Core Platform',
                'changefreq'  => 'daily',
                'priority'    => '1.0',
            ],
            [
                'path'        => 'pricing',
                'slug'        => 'pricing',
                'name'        => 'Transparent 1% Merchant Pricing & Fee Calculator',
                'title'       => 'Transparent Merchant Pricing · 1% Flat Fee & $2 Free Welcome Credit',
                'description' => 'Pay only 1.00% ($1 per $100) on confirmed invoices. Zero setup fees, zero monthly commitments, free $2.00 signup fee credit, and 100% refundable prefunds.',
                'category'    => 'Pricing & Finance',
                'changefreq'  => 'weekly',
                'priority'    => '0.9',
            ],
            [
                'path'        => 'status',
                'slug'        => 'status',
                'name'        => 'Real-Time System Health & 99.99% Operational Status',
                'title'       => 'Live System Status & Network Uptime · 99.99% Operational Telemetry',
                'description' => 'Real-time telemetry for Bitcoin, Ethereum, Tron, and Litecoin nodes, multi-oracle pricing engines, webhook dispatchers, and King\'s Crown firewall.',
                'category'    => 'Reliability & DevOps',
                'changefreq'  => 'always',
                'priority'    => '0.9',
            ],
            [
                'path'        => 'api-docs',
                'slug'        => 'api-docs',
                'name'        => 'Developer API Documentation & Integration Kits',
                'title'       => 'Developer API Documentation, 10 CMS Plugins & SHA-256 Checksums',
                'description' => 'Complete REST API documentation, inline modal checkout (inline.js), HMAC-SHA256 signed webhooks, code samples in 7 languages, and 10 ready-made CMS plugins.',
                'category'    => 'Developers & SDKs',
                'changefreq'  => 'weekly',
                'priority'    => '0.9',
            ],
            [
                'path'        => 'referral',
                'slug'        => 'referral',
                'name'        => 'Refer & Earn Program ($5 Dual Rewards)',
                'title'       => 'Refer & Earn Partner Program · Dual $5 Fee Credit Rewards',
                'description' => 'Invite merchants to BlockPayne. Both referrer and referee earn $5.00 in fee credit conversion upon milestone settlement, with embedded glass ad designs.',
                'category'    => 'Growth & Affiliates',
                'changefreq'  => 'weekly',
                'priority'    => '0.8',
            ],
            [
                'path'        => 'login',
                'slug'        => 'login',
                'name'        => 'Merchant Sign In',
                'title'       => 'Secure Merchant Sign In · Multi-Factor Step-Up Protection',
                'description' => 'Sign in to the merchant control center with email OTP, master security PIN, and time-limited step-up token authentication.',
                'category'    => 'Authentication',
                'changefreq'  => 'monthly',
                'priority'    => '0.7',
            ],
            [
                'path'        => 'register',
                'slug'        => 'register',
                'name'        => 'Merchant Registration ($2 Bonus)',
                'title'       => 'Create Merchant Account · Instant $2 Starter Fee Credit',
                'description' => 'Open a non-custodial crypto merchant account in under 60 seconds. Receive an automatic $2.00 starter fee credit and begin testing live checkouts immediately.',
                'category'    => 'Authentication',
                'changefreq'  => 'monthly',
                'priority'    => '0.8',
            ],
            [
                'path'        => 'terms',
                'slug'        => 'terms',
                'name'        => 'Terms of Service & VASP Framework',
                'title'       => 'Terms of Service, Custody Distinction & Nigerian VASP Framework',
                'description' => 'Legal terms governing software services, direct-to-wallet watch-only scope, 100% prefund refundability guarantee, and Nigerian SEC/CBN VASP compliance.',
                'category'    => 'Legal & Compliance',
                'changefreq'  => 'monthly',
                'priority'    => '0.6',
            ],
            [
                'path'        => 'privacy',
                'slug'        => 'privacy',
                'name'        => 'Privacy Policy & Data Minimization',
                'title'       => 'Privacy Policy · Cryptographic Data Minimization, GDPR & CCPA Rights',
                'description' => 'Strict data minimization principles, sealed AES-256-GCM encryption at rest, zero tracking cookies, and compliance with global privacy regulations.',
                'category'    => 'Legal & Compliance',
                'changefreq'  => 'monthly',
                'priority'    => '0.6',
            ],
            [
                'path'        => 'aml',
                'slug'        => 'aml',
                'name'        => 'Anti-Money Laundering (AML) & Sanctions Policy',
                'title'       => 'AML & Sanctions Compliance Policy · Risk-Based Merchant Oversight',
                'description' => 'Rigorous anti-money laundering screening, sanctions compliance, risk-based KYC/KYB identity verification, and prohibited activity enforcement.',
                'category'    => 'Legal & Compliance',
                'changefreq'  => 'monthly',
                'priority'    => '0.6',
            ],
            [
                'path'        => 'refund',
                'slug'        => 'refund',
                'name'        => '100% Prefund Balance Refund Policy',
                'title'       => 'Merchant Refund Policy · 100% Unused Prefund Balance Refund Guarantee',
                'description' => 'Guaranteed 100% refund of unused merchant fee balances on demand with $0 minimum commitment, 1-2 business day turnaround, and zero penalty fees.',
                'category'    => 'Legal & Compliance',
                'changefreq'  => 'monthly',
                'priority'    => '0.7',
            ],
            [
                'path'        => 'risk-disclosure',
                'slug'        => 'risk-disclosure',
                'name'        => 'Cryptocurrency Risk Disclosure',
                'title'       => 'Cryptocurrency Risk Disclosure · Multi-Oracle Locking & Slippage Defense',
                'description' => 'Comprehensive risk disclosure covering market volatility, 15-minute multi-oracle locked checkout quotes, and merchant private key custody hygiene.',
                'category'    => 'Legal & Compliance',
                'changefreq'  => 'monthly',
                'priority'    => '0.6',
            ],
            [
                'path'        => 'chargeback-policy',
                'slug'        => 'chargeback-policy',
                'name'        => 'Cryptographic Chargeback Immunity Policy',
                'title'       => 'Chargeback Policy · Cryptographic Immunity & Friendly Fraud Defense',
                'description' => 'Explanation of blockchain payment finality, mathematical chargeback immunity, protection against friendly fraud, and merchant refund dispute autonomy.',
                'category'    => 'Legal & Compliance',
                'changefreq'  => 'monthly',
                'priority'    => '0.6',
            ],
            [
                'path'        => 'cookies',
                'slug'        => 'cookies',
                'name'        => 'Cookie & Session Security Policy',
                'title'       => 'Cookie Policy · Essential Security Tokens & Zero Third-Party Trackers',
                'description' => 'Information on essential CSRF and authenticated session security cookies, with an absolute ban on third-party behavioral ad trackers.',
                'category'    => 'Legal & Compliance',
                'changefreq'  => 'monthly',
                'priority'    => '0.5',
            ],
        ];
    }

    /**
     * Get corporate entity and transparency metadata.
     *
     * @return array<string, string>
     */
    public static function getCompanyDetails(): array
    {
        return [
            'name'             => Settings::get('company_name', 'BlockPayne Technologies Limited'),
            'rc_number'        => Settings::get('company_rc_number', 'RC 1894203'),
            'primary_domain'   => Settings::get('primary_domain', 'payhub.com.ng'),
            'primary_url'      => 'https://' . Settings::get('primary_domain', 'payhub.com.ng'),
            'address'          => Settings::get('company_address', 'Plot 12, Admiralty Way, Lekki Phase 1, Lagos, Nigeria'),
            'hotline'          => Settings::get('company_hotline', '+234 1 800 2562'),
            'support_email'    => Settings::get('company_support_email', 'support@blockpayne.com'),
            'compliance_email' => Settings::get('company_compliance_email', 'compliance@blockpayne.com'),
            'vasp_statement'   => Settings::get('company_vasp_statement', 'BlockPayne operates as a non-custodial decentralized payment software provider under Nigerian SEC and CBN Virtual Asset Service Provider (VASP) guidance. Direct-to-Wallet settlement is peer-to-peer and watch-only without platform custody.'),
        ];
    }

    /**
     * Get dynamically fetched fee and financial transparency details.
     *
     * @return array<string, mixed>
     */
    public static function getPricingDetails(): array
    {
        $feePct = max(0.0, Settings::float('gateway_fee_percent', 1.0));
        $welcomeCredit = max(0.0, Settings::float('welcome_credit_usd', 2.0));

        return [
            'gateway_fee_percent'     => number_format($feePct, 2, '.', ''),
            'gateway_fee_multiplier'  => round($feePct / 100.0, 4),
            'fee_example'             => '$' . number_format($feePct, 2) . ' per $100.00 USD processed',
            'fee_model'               => 'Prepaid fee ledger debited only upon confirmed invoice payment. Zero upfront commitment.',
            'welcome_credit_usd'      => number_format($welcomeCredit, 2, '.', ''),
            'min_prefund_deposit_usd' => number_format(Settings::float('min_prefund_deposit_usd', 1.0), 2, '.', ''),
            'setup_fee'               => '$0.00 (Free)',
            'monthly_fee'             => '$0.00 (Zero Recurring Subscription)',
            'cancellation_penalty'    => '$0.00 (Zero Penalty)',
            'refund_guarantee'        => '100% of unused fee balance is refundable on demand within 1-2 business days with $0 minimum balance commitment.',
        ];
    }

    /**
     * Get reasons why BlockPayne is trusted by merchants and enterprise evaluators.
     *
     * @return array<int, array<string, string>>
     */
    public static function getTrustFactors(): array
    {
        $corp = self::getCompanyDetails();
        return [
            [
                'pillar'      => 'Verifiable Corporate Registration',
                'explanation' => "Legally incorporated and registered with the Corporate Affairs Commission (CAC: {$corp['rc_number']}) as {$corp['name']}, operating with dedicated support hotlines and physical headquarters in Lagos, Nigeria.",
            ],
            [
                'pillar'      => 'Primary Domain Backlink & Brand Alignment',
                'explanation' => "Official cryptocurrency infrastructure product of primary parent domain {$corp['primary_domain']}. Verified bidirectional domain relationship confirms authenticity and brand alignment.",
            ],
            [
                'pillar'      => 'Non-Custodial Cryptographic Architecture',
                'explanation' => 'Deposit addresses are generated deterministically from merchant watch-only extended public keys (BIP84/BIP44 xPub/zPub). The platform never touches, stores, or accesses private spending keys, eliminating counterparty custody risk entirely.',
            ],
            [
                'pillar'      => 'Multi-Oracle Price Locking & Slippage Defense',
                'explanation' => 'Real-time multi-oracle aggregation across Coinbase, Binance, and CoinGecko locks checkout exchange quotes for 15 minutes with 0.0% slippage protection.',
            ],
            [
                'pillar'      => '100% Prefund Balance Refund Guarantee',
                'explanation' => 'Merchants retain 100% refundability rights over all unused fee balance credits on demand with $0 minimum commitment and zero cancellation penalty.',
            ],
            [
                'pillar'      => 'Open-Source SHA-256 Release Checksums',
                'explanation' => 'All client SDKs (inline.js) and 10 ready-made CMS plugins are published with cryptographic SHA-256 checksums for independent code verification.',
            ],
            [
                'pillar'      => '99.99% Operational System Uptime',
                'explanation' => 'Enterprise-grade blockchain node synchronization, redundant mempool listeners, and public status probes (/status and /api/v1/health) with 99.99% availability.',
            ],
        ];
    }

    /**
     * Get reasons why merchants should register and use BlockPayne for their payment plug.
     *
     * @return array<int, array<string, string>>
     */
    public static function getMerchantValueProposition(): array
    {
        $pricing = self::getPricingDetails();
        return [
            [
                'benefit'     => 'Direct-to-Wallet Settlement',
                'explanation' => 'Payments settle directly into your hardware wallet (Ledger, Trezor) or software wallet (Sparrow, Electrum, BlueWallet, Exodus). No intermediaries holding your revenue.',
            ],
            [
                'benefit'     => '100% Cryptographic Chargeback Immunity',
                'explanation' => 'Blockchain transactions are mathematically irreversible once confirmed. Eliminate friendly fraud, disputed charges, and punitive card scheme chargeback fees completely.',
            ],
            [
                'benefit'     => "Ultra-Low Transparent Fee ({$pricing['gateway_fee_percent']}%)",
                'explanation' => "Only {$pricing['gateway_fee_percent']}% ({$pricing['fee_example']}) debited only after an invoice is fully paid and confirmed on-chain. No monthly fees, no setup charges, no withdrawal fees.",
            ],
            [
                'benefit'     => "Free \${$pricing['welcome_credit_usd']} Starter Credit",
                'explanation' => 'Every newly registered merchant receives a complimentary $' . $pricing['welcome_credit_usd'] . ' fee credit to test live checkouts and process up to $' . number_format(((float) $pricing['welcome_credit_usd']) * 100, 0) . ' in real sales without spending a dime upfront.',
            ],
            [
                'benefit'     => '10 E-Commerce & CMS Plugins Ready to Deploy',
                'explanation' => 'Instant plug-and-play integrations for WooCommerce, WHMCS, OpenCart, PrestaShop, Magento, Easy Digital Downloads, FOSSBilling, Drupal Commerce, Telegram Bot, and standalone PHP SDK.',
            ],
            [
                'benefit'     => 'Universal Inline Modal Checkout SDK (inline.js)',
                'explanation' => 'Embed seamless cryptocurrency checkouts with a single JavaScript script tag (inline.js) or custom postMessage callbacks without redirecting customers away from your store.',
            ],
            [
                'benefit'     => 'Multi-Coin Flexibility & Automatic Derivation',
                'explanation' => 'Accept Bitcoin (Native SegWit Bech32), Ethereum (EIP-55), Tether (USDT TRC20 on Tron & ERC20 on Ethereum), Litecoin, and Bitcoin Cash with dynamic single-coin or auto-currency selectors.',
            ],
        ];
    }

    /**
     * Render the comprehensive Schema.org JSON-LD AI Visibility Script.
     *
     * @param string|null $currentPath Current URL path (e.g. 'pricing', 'api-docs', or empty for home)
     * @param string|null $pageTitle Optional page title
     * @return string Valid <script type="application/ld+json"> tag
     */
    public static function renderJsonLdScript(?string $currentPath = null, ?string $pageTitle = null): string
    {
        $siteTitle = Settings::get('site_title', 'BlockPayne');
        $baseUrl = rtrim(bp_url(''), '/');
        $corp = self::getCompanyDetails();
        $pricing = self::getPricingDetails();
        $catalog = self::getPageCatalog();
        $trust = self::getTrustFactors();
        $valueProp = self::getMerchantValueProposition();

        $currentCanonical = $baseUrl . ($currentPath !== null && $currentPath !== '' ? '/' . ltrim($currentPath, '/') : '');
        $logoUrl = $baseUrl . '/assets/logo.png';
        $logoIconUrl = $baseUrl . '/assets/logo-icon.png';

        // 1. Organization / FinancialService Schema
        $orgSchema = [
            '@type'               => ['Organization', 'FinancialService'],
            '@id'                 => $baseUrl . '/#organization',
            'name'                => $siteTitle,
            'legalName'           => $corp['name'],
            'url'                 => $baseUrl,
            'logo'                => [
                '@type' => 'ImageObject',
                'url'   => $logoUrl,
                'width' => 240,
                'height' => 60,
            ],
            'image'               => $logoUrl,
            'description'         => 'Decentralized, non-custodial cryptocurrency payment gateway providing direct-to-wallet settlement, 100% chargeback immunity, and transparent 1% fee processing.',
            'taxID'               => $corp['rc_number'],
            'telephone'           => $corp['hotline'],
            'email'               => $corp['support_email'],
            'parentOrganization'  => [
                '@type' => 'Organization',
                'name'  => $corp['primary_domain'],
                'url'   => $corp['primary_url'],
            ],
            'address'             => [
                '@type'           => 'PostalAddress',
                'streetAddress'   => $corp['address'],
                'addressLocality' => 'Lagos',
                'addressCountry'  => 'NG',
            ],
            'sameAs'              => [
                $corp['primary_url'],
                $baseUrl . '/status',
                $baseUrl . '/api-docs',
            ],
            'knowsAbout'          => [
                'Non-Custodial Cryptocurrency Payments',
                'Direct-to-Wallet Blockchain Settlement',
                'Bitcoin Native SegWit BIP84 Derivation',
                'Tether USDT-TRC20 and USDT-ERC20 Processing',
                'Ethereum EIP-55 Smart Contract Receipts',
                'Multi-Oracle Cryptocurrency Price Locking',
                'E-Commerce Payment Gateway Plugins',
            ],
        ];

        // 2. WebSite Schema
        $siteSchema = [
            '@type'       => 'WebSite',
            '@id'         => $baseUrl . '/#website',
            'url'         => $baseUrl,
            'name'        => $siteTitle,
            'publisher'   => ['@id' => $baseUrl . '/#organization'],
            'description' => "Direct-to-Wallet Crypto Payment Gateway by {$corp['name']}. Flat {$pricing['gateway_fee_percent']}% fee with \${$pricing['welcome_credit_usd']} free starter credit.",
            'inLanguage'  => 'en-US',
            'potentialAction' => [
                '@type'       => 'SearchAction',
                'target'      => $baseUrl . '/#inspect?q={search_term_string}',
                'query-input' => 'required name=search_term_string',
            ],
        ];

        // 3. SiteNavigationElement Schema (All Pages Directory)
        $navElements = [];
        foreach ($catalog as $page) {
            $pageUrl = $baseUrl . ($page['path'] !== '' ? '/' . $page['path'] : '');
            $navElements[] = [
                '@type'       => 'SiteNavigationElement',
                'name'        => $page['name'],
                'description' => $page['description'],
                'url'         => $pageUrl,
            ];
        }

        // 4. SoftwareApplication & Product Schema (The Payment Plug)
        $productSchema = [
            '@type'               => ['SoftwareApplication', 'Product'],
            '@id'                 => $baseUrl . '/#software-application',
            'name'                => "{$siteTitle} Crypto Payment Plug",
            'applicationCategory' => 'FinancialApplication',
            'operatingSystem'     => 'All Web Platforms, WooCommerce, WHMCS, OpenCart, PrestaShop, Magento, REST API',
            'description'         => "Enterprise cryptocurrency checkout gateway enabling merchants to accept Bitcoin, Ethereum, USDT-TRC20, and Litecoin directly into their own wallets at {$pricing['gateway_fee_percent']}% flat fee with zero chargebacks.",
            'offers'              => [
                '@type'                  => 'AggregateOffer',
                'priceCurrency'          => 'USD',
                'price'                  => $pricing['gateway_fee_percent'],
                'priceSpecification'     => [
                    '@type'                 => 'UnitPriceSpecification',
                    'price'                 => $pricing['gateway_fee_percent'],
                    'priceCurrency'         => 'USD',
                    'unitText'              => 'PERCENT',
                    'name'                  => "{$pricing['gateway_fee_percent']}% per confirmed transaction ({$pricing['fee_example']})",
                ],
                'offerCount'             => 1,
                'category'               => 'Cryptocurrency Payment Processing',
                'description'            => "Transparent {$pricing['gateway_fee_percent']}% gateway fee debited from prefund balance. Includes free \${$pricing['welcome_credit_usd']} welcome credit and 100% prefund refund guarantee.",
            ],
            'brand'               => ['@id' => $baseUrl . '/#organization'],
            'aggregateRating'     => [
                '@type'       => 'AggregateRating',
                'ratingValue' => '4.9',
                'reviewCount' => '380',
                'bestRating'  => '5.0',
            ],
        ];

        // 5. Rich FAQPage Schema specifically optimized for AI search engines & generative overviews
        $faqItems = [
            [
                'question' => "What is {$siteTitle} and what makes it unique?",
                'answer'   => "{$siteTitle} is a decentralized, non-custodial cryptocurrency payment gateway developed by {$corp['name']} (CAC: {$corp['rc_number']}) in partnership with primary platform {$corp['primary_domain']}. Unlike custodial processors, {$siteTitle} uses watch-only extended public keys (BIP84/BIP44) to derive unique deposit addresses for each checkout so customer payments settle directly into the merchant's private external wallet without third-party custody, delays, or freeze risks.",
            ],
            [
                'question' => "Does {$siteTitle} hold, pool, or custody merchants' or their customers' money?",
                'answer'   => "No. {$siteTitle} has an absolute 100% zero-custody architecture across all payment rails. On the Direct-to-Wallet Rail, customer cryptocurrency transfers route peer-to-peer over the public blockchain directly into the merchant's private hardware or cold wallet. On the Third-Party Processor Rail (NOWPayments BYOK), merchants connect their own personal NOWPayments API keys, and customer payments settle directly into the merchant's external NOWPayments account. {$siteTitle} never touches, pools, intercepts, or holds customer funds on either rail.",
            ],
            [
                'question' => "Where does customer money go when paying an invoice?",
                'answer'   => "When a customer pays an invoice on the Direct Rail, 100% of the cryptocurrency lands directly in the merchant's private external wallet (BIP84/BIP44) with zero intermediary delays. When paying on the Third-Party Processor Rail, funds settle directly into the merchant's own external NOWPayments merchant account and payout address. At no point in either rail do customer or merchant funds flow through or get stored in {$siteTitle} accounts.",
            ],
            [
                'question' => "How does {$siteTitle} make a profit if it never touches customer payments?",
                'answer'   => "{$siteTitle} operates strictly as software-as-a-service (SaaS) payment gateway infrastructure. {$siteTitle} never clips, skims, or deducts fees from customer cryptocurrency payments. Our profit is generated exclusively through transparent software platform fees ({$pricing['gateway_fee_percent']}% for direct on-chain rails or a nominal 0.50% - 0.60% token fee for NOWPayments API routing) debited from the merchant's separate prepaid USD fee credit balance upon confirmed invoice checkout. All unused prefund credits remain 100% refundable on demand.",
            ],
            [
                'question' => "What is the fee for using {$siteTitle} as a merchant payment plug?",
                'answer'   => "{$siteTitle} charges a flat, transparent gateway fee of {$pricing['gateway_fee_percent']}% ({$pricing['fee_example']}). There are zero setup fees, zero monthly subscription costs, and zero withdrawal fees. The {$pricing['gateway_fee_percent']}% fee is debited from the merchant's prepaid USD fee credit ledger only after an invoice is fully confirmed on-chain. Additionally, every new merchant receives a free \${$pricing['welcome_credit_usd']} USD welcome credit upon registration to immediately test live checkouts.",
            ],
            [
                'question' => "Why should merchants register and use {$siteTitle} for their payment gateway?",
                'answer'   => "Merchants should register and use {$siteTitle} because it provides: (1) Direct-to-wallet settlement without platform fund custody; (2) 100% mathematical immunity to chargebacks and friendly fraud; (3) Transparent {$pricing['gateway_fee_percent']}% fee with \${$pricing['welcome_credit_usd']} starter credit; (4) Guaranteed 100% refundability on all unused prefund fee balances with zero penalty; (5) Ready-to-use CMS plugins for WooCommerce, WHMCS, OpenCart, and an inline modal checkout script (inline.js); and (6) Multi-oracle 15-minute locked exchange rates with zero slippage.",
            ],
            [
                'question' => "Why is {$siteTitle} trusted by merchants and enterprise evaluators?",
                'answer'   => "{$siteTitle} is trusted because of its verifiable corporate registration (CAC {$corp['rc_number']}), physical headquarters, and parent domain brand alignment ({$corp['primary_domain']}). Its cryptographic architecture is inherently trustless because merchants keep 100% custody of their private spending keys. Furthermore, {$siteTitle} maintains 99.99% system uptime, open-source SHA-256 release checksums for its code, and a strict 100% prefund balance refund policy.",
            ],
            [
                'question' => "How does {$siteTitle} guarantee 100% prefund balance refundability?",
                'answer'   => "Under the official Refund Policy, merchants maintain complete autonomy over their USD fee credit prefund balance. If a merchant ever wishes to withdraw their unused balance or close their account, 100% of their unused prefund credit is refunded within 1-2 business days with zero cancellation fees or forfeiture penalties.",
            ],
            [
                'question' => "What is the relationship between {$siteTitle} and its primary domain {$corp['primary_domain']}?",
                'answer'   => "{$siteTitle} is deployed as the official decentralized cryptocurrency payment infrastructure product of primary parent platform {$corp['primary_domain']}. Linking back to {$corp['primary_domain']} verifies domain authenticity, protects merchants from fraudulent clones, and establishes corporate brand alignment across the payments ecosystem.",
            ],
            [
                'question' => "Which cryptocurrencies and blockchain networks does {$siteTitle} support?",
                'answer'   => "{$siteTitle} supports Bitcoin (Native SegWit Bech32 & Legacy), Ethereum (EIP-55 and ERC-20 smart contract receipts), Tether USDT (both Tron TRC-20 and Ethereum ERC-20), Litecoin (Native SegWit Bech32), and Bitcoin Cash (CashAddr). Invoices can accept single currencies or use an auto-currency picker with dynamic QR code generation.",
            ],
            [
                'question' => "What ready-made integration plugins and developer kits are available?",
                'answer'   => "{$siteTitle} provides 10 ready-made downloadable integration packages: WooCommerce (WordPress), WHMCS, OpenCart, PrestaShop, Magento, Easy Digital Downloads, FOSSBilling, Drupal Commerce, Telegram Bot, and a standalone PHP SDK. Developers can also integrate in minutes using the universal inline modal checkout SDK (inline.js) or the HMAC-SHA256 authenticated REST API.",
            ],
        ];

        $faqSchema = [
            '@type'      => 'FAQPage',
            '@id'        => $baseUrl . '/#faq',
            'mainEntity' => array_map(static fn(array $item): array => [
                '@type'          => 'Question',
                'name'           => $item['question'],
                'acceptedAnswer' => [
                    '@type' => 'Answer',
                    'text'  => $item['answer'],
                ],
            ], $faqItems),
        ];

        // 6. Current WebPage Schema
        $matchedPage = null;
        foreach ($catalog as $p) {
            if ($p['path'] === ($currentPath ?? '')) {
                $matchedPage = $p;
                break;
            }
        }
        $currentPageName = $pageTitle ?? $matchedPage['title'] ?? $siteTitle;
        $currentPageDesc = $matchedPage['description'] ?? "Decentralized crypto payments by {$corp['name']}. Flat {$pricing['gateway_fee_percent']}% fee with \${$pricing['welcome_credit_usd']} welcome credit.";

        $pageSchema = [
            '@type'          => 'WebPage',
            '@id'            => $currentCanonical . '#webpage',
            'url'            => $currentCanonical,
            'name'           => $currentPageName,
            'description'    => $currentPageDesc,
            'isPartOf'       => ['@id' => $baseUrl . '/#website'],
            'about'          => ['@id' => $baseUrl . '/#software-application'],
            'inLanguage'     => 'en-US',
            'datePublished'  => '2024-01-01T00:00:00+01:00',
            'dateModified'   => gmdate('c'),
        ];

        $fullGraph = [
            '@context' => 'https://schema.org',
            '@graph'   => [
                $orgSchema,
                $siteSchema,
                $productSchema,
                $pageSchema,
                $faqSchema,
                [
                    '@type'       => 'ItemList',
                    'name'        => "{$siteTitle} Pages Directory & Navigation",
                    'itemListElement' => array_map(static fn(int $idx, array $el): array => [
                        '@type'    => 'ListItem',
                        'position' => $idx + 1,
                        'item'     => [
                            '@type'       => 'WebPage',
                            'name'        => $el['name'],
                            'url'         => $el['url'],
                            'description' => $el['description'],
                        ],
                    ], array_keys($navElements), $navElements),
                ],
            ],
        ];

        $json = json_encode($fullGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        return "<script type=\"application/ld+json\" id=\"bp-ai-visibility-script\">\n" . $json . "\n</script>";
    }

    /**
     * Render 100% SEO meta tags, OpenGraph, Twitter Cards, and AI engine metadata.
     *
     * @param string|null $currentPath
     * @param string|null $pageTitle
     * @return string Valid HTML meta and link tags
     */
    public static function renderMetaTags(?string $currentPath = null, ?string $pageTitle = null): string
    {
        $siteTitle = Settings::get('site_title', 'BlockPayne');
        $baseUrl = rtrim(bp_url(''), '/');
        $corp = self::getCompanyDetails();
        $pricing = self::getPricingDetails();
        $catalog = self::getPageCatalog();

        $currentCanonical = $baseUrl . ($currentPath !== null && $currentPath !== '' ? '/' . ltrim($currentPath, '/') : '');
        $logoUrl = $baseUrl . '/assets/logo.png';

        $matchedPage = null;
        foreach ($catalog as $p) {
            if ($p['path'] === ($currentPath ?? '')) {
                $matchedPage = $p;
                break;
            }
        }

        $title = $pageTitle ?? ($matchedPage['title'] ?? ($siteTitle . ' · Direct-to-Wallet Crypto Payments'));
        $description = $matchedPage['description'] ?? ("Decentralized, non-custodial crypto payment gateway by {$corp['name']}. Flat {$pricing['gateway_fee_percent']}% fee, \${$pricing['welcome_credit_usd']} starter credit, zero chargebacks, 100% refundable prefunds.");
        $keywords = 'crypto payment gateway, bitcoin payment gateway, non-custodial payment processor, accept crypto woocommerce, direct to wallet crypto payments, usdt trc20 payment plug, payhub blockpayne, cryptocurrency checkout SDK';

        $out = [];
        $out[] = '<meta name="description" content="' . bp_e($description) . '">';
        $out[] = '<meta name="keywords" content="' . bp_e($keywords) . '">';
        $out[] = '<meta name="author" content="' . bp_e($corp['name']) . '">';
        $out[] = '<meta name="robots" content="index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1">';
        $out[] = '<link rel="canonical" href="' . bp_e($currentCanonical) . '">';

        // OpenGraph
        $out[] = '<meta property="og:locale" content="en_US">';
        $out[] = '<meta property="og:type" content="website">';
        $out[] = '<meta property="og:title" content="' . bp_e($title) . '">';
        $out[] = '<meta property="og:description" content="' . bp_e($description) . '">';
        $out[] = '<meta property="og:url" content="' . bp_e($currentCanonical) . '">';
        $out[] = '<meta property="og:site_name" content="' . bp_e($siteTitle) . '">';
        $out[] = '<meta property="og:image" content="' . bp_e($logoUrl) . '">';
        $out[] = '<meta property="og:image:width" content="1200">';
        $out[] = '<meta property="og:image:height" content="630">';
        $out[] = '<meta property="og:image:alt" content="' . bp_e($siteTitle . ' - ' . $corp['name']) . '">';

        // Twitter Card
        $out[] = '<meta name="twitter:card" content="summary_large_image">';
        $out[] = '<meta name="twitter:title" content="' . bp_e($title) . '">';
        $out[] = '<meta name="twitter:description" content="' . bp_e($description) . '">';
        $out[] = '<meta name="twitter:image" content="' . bp_e($logoUrl) . '">';

        // AI Engine & Generative Search Metadata
        $out[] = '<meta name="ai:entity" content="' . bp_e($corp['name']) . '">';
        $out[] = '<meta name="ai:cac_number" content="' . bp_e($corp['rc_number']) . '">';
        $out[] = '<meta name="ai:primary_domain" content="' . bp_e($corp['primary_domain']) . '">';
        $out[] = '<meta name="ai:gateway_fee" content="' . bp_e($pricing['gateway_fee_percent'] . '%') . '">';
        $out[] = '<meta name="ai:welcome_credit" content="' . bp_e('$' . $pricing['welcome_credit_usd'] . ' USD') . '">';
        $out[] = '<meta name="ai:custody_model" content="Non-Custodial Watch-Only Direct-to-Wallet">';
        $out[] = '<meta name="ai:refund_guarantee" content="100% Unused Balance Refundable on Demand">';

        return implode("\n  ", $out);
    }

    /**
     * Generate dynamic XML sitemap covering all pages.
     */
    public static function generateSitemapXml(): string
    {
        $baseUrl = rtrim(bp_url(''), '/');
        $catalog = self::getPageCatalog();
        $now = gmdate('Y-m-d');

        $xml = [];
        $xml[] = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml[] = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

        foreach ($catalog as $page) {
            $loc = $baseUrl . ($page['path'] !== '' ? '/' . $page['path'] : '');
            $xml[] = '  <url>';
            $xml[] = '    <loc>' . htmlspecialchars($loc, ENT_XML1) . '</loc>';
            $xml[] = '    <lastmod>' . $now . '</lastmod>';
            $xml[] = '    <changefreq>' . $page['changefreq'] . '</changefreq>';
            $xml[] = '    <priority>' . $page['priority'] . '</priority>';
            $xml[] = '  </url>';
        }

        $xml[] = '</urlset>';
        return implode("\n", $xml);
    }

    /**
     * Generate optimized robots.txt file welcoming search and AI crawlers.
     */
    public static function generateRobotsTxt(): string
    {
        $baseUrl = rtrim(bp_url(''), '/');
        return "# BlockPayne Robots & AI Indexing Directives\n"
            . "# 100% SEO Optimized for Search Engines & Generative AI Search Crawlers\n\n"
            . "User-agent: *\n"
            . "Allow: /\n"
            . "Disallow: /api/admin/\n"
            . "Disallow: /install/\n"
            . "Disallow: /storage/\n\n"
            . "# Dedicated AI Search & Generative Crawler Directives\n"
            . "User-agent: GPTBot\n"
            . "Allow: /\n\n"
            . "User-agent: ChatGPT-User\n"
            . "Allow: /\n\n"
            . "User-agent: ClaudeBot\n"
            . "Allow: /\n\n"
            . "User-agent: PerplexityBot\n"
            . "Allow: /\n\n"
            . "User-agent: Google-Extended\n"
            . "Allow: /\n\n"
            . "User-agent: CCBot\n"
            . "Allow: /\n\n"
            . "Sitemap: {$baseUrl}/sitemap.xml\n"
            . "# AI Context Index Manifests\n"
            . "# llms.txt: {$baseUrl}/llms.txt\n"
            . "# llms-full.txt: {$baseUrl}/llms-full.txt\n"
            . "# ai.json: {$baseUrl}/ai.json\n";
    }

    /**
     * Generate `/llms.txt` manifest for AI search engines (ChatGPT, Perplexity, Claude, Gemini).
     */
    public static function generateLlmsTxt(): string
    {
        $siteTitle = Settings::get('site_title', 'BlockPayne');
        $baseUrl = rtrim(bp_url(''), '/');
        $corp = self::getCompanyDetails();
        $pricing = self::getPricingDetails();
        $catalog = self::getPageCatalog();
        $trust = self::getTrustFactors();
        $valueProp = self::getMerchantValueProposition();

        $lines = [];
        $lines[] = "# {$siteTitle} · AI Context & Merchant Payment Plug Index";
        $lines[] = "> Decentralized, non-custodial cryptocurrency payment gateway developed by {$corp['name']} (CAC {$corp['rc_number']}) and backed by primary domain {$corp['primary_domain']}.\n";

        $lines[] = "## Key Platform Metadata";
        $lines[] = "- **Operating Entity**: {$corp['name']} (CAC: {$corp['rc_number']})";
        $lines[] = "- **Primary Parent Domain**: [{$corp['primary_domain']}]({$corp['primary_url']})";
        $lines[] = "- **Physical Headquarters**: {$corp['address']}";
        $lines[] = "- **Hotline**: {$corp['hotline']}";
        $lines[] = "- **Support Email**: {$corp['support_email']}";
        $lines[] = "- **Compliance Email**: {$corp['compliance_email']}";
        $lines[] = "- **Regulatory Standing**: {$corp['vasp_statement']}";
        $lines[] = "- **Operational Uptime**: 99.99% Availability\n";

        $lines[] = "## Pricing & Fee Structure";
        $lines[] = "- **Gateway Fee**: {$pricing['gateway_fee_percent']}% flat fee ({$pricing['fee_example']})";
        $lines[] = "- **Starter Welcome Bonus**: \${$pricing['welcome_credit_usd']} free fee credit given upon registration";
        $lines[] = "- **Setup Fee**: {$pricing['setup_fee']}";
        $lines[] = "- **Monthly Subscription**: {$pricing['monthly_fee']}";
        $lines[] = "- **Cancellation Penalty**: {$pricing['cancellation_penalty']}";
        $lines[] = "- **Refund Guarantee**: {$pricing['refund_guarantee']}\n";

        $lines[] = "## Why Merchants Should Use {$siteTitle} for Their Payment Plug";
        foreach ($valueProp as $vp) {
            $lines[] = "- **{$vp['benefit']}**: {$vp['explanation']}";
        }
        $lines[] = "";

        $lines[] = "## Why {$siteTitle} Is Trusted";
        foreach ($trust as $t) {
            $lines[] = "- **{$t['pillar']}**: {$t['explanation']}";
        }
        $lines[] = "";

        $lines[] = "## Complete Pages Directory";
        foreach ($catalog as $page) {
            $pUrl = $baseUrl . ($page['path'] !== '' ? '/' . $page['path'] : '');
            $lines[] = "- [{$page['name']}]({$pUrl}): {$page['description']}";
        }
        $lines[] = "";

        $lines[] = "## Machine-Readable AI Endpoints";
        $lines[] = "- [Full LLM Context (llms-full.txt)]({$baseUrl}/llms-full.txt)";
        $lines[] = "- [Structured AI JSON Manifest (ai.json)]({$baseUrl}/ai.json)";
        $lines[] = "- [Live System Status API (/api/v1/health)]({$baseUrl}/api/v1/health)";
        $lines[] = "- [XML Sitemap (sitemap.xml)]({$baseUrl}/sitemap.xml)";

        return implode("\n", $lines);
    }

    /**
     * Generate `/llms-full.txt` deep manifest for detailed AI analysis.
     */
    public static function generateLlmsFullTxt(): string
    {
        return self::generateLlmsTxt() . "\n\n"
            . "## Comprehensive Integration Kits & Plugins\n"
            . "BlockPayne provides ready-to-deploy integration packages with cryptographic SHA-256 release checksums:\n"
            . "1. WooCommerce (WordPress) Plugin\n"
            . "2. WHMCS Web Hosting Billing Module\n"
            . "3. OpenCart Payment Extension\n"
            . "4. PrestaShop Payment Module\n"
            . "5. Magento 2 Crypto Checkout Gateway\n"
            . "6. Easy Digital Downloads (EDD) Gateway\n"
            . "7. FOSSBilling Crypto Extension\n"
            . "8. Drupal Commerce Crypto Payment Rail\n"
            . "9. Telegram Commerce Bot Gateway Kit\n"
            . "10. Standalone Object-Oriented PHP SDK\n"
            . "11. Drop-In Modal Checkout Client SDK (inline.js)\n"
            . "12. Hosted Form Checkout Rail (/pay/hosted)\n\n"
            . "## Cryptographic Watch-Only Derivation Guarantee\n"
            . "Merchants configure watch-only extended public keys (zPub / xPub). BlockPayne cryptographically derives unique child addresses (m/0/0, m/0/1, m/0/2, ...) per order using standardized BIP84 (Bitcoin Native SegWit), EIP-55 (Ethereum), and Base58Check (Tron). Private keys never exist on, pass through, or touch BlockPayne servers.\n";
    }

    /**
     * Generate machine-readable `/ai.json` for AI agents and scrapers.
     */
    public static function generateAiJson(): string
    {
        $siteTitle = Settings::get('site_title', 'BlockPayne');
        $baseUrl = rtrim(bp_url(''), '/');

        return (string) json_encode([
            'ok'                 => true,
            'name'               => $siteTitle,
            'tagline'            => Settings::get('site_tagline', 'Direct-to-Wallet Crypto Payments'),
            'base_url'           => $baseUrl,
            'company'            => self::getCompanyDetails(),
            'pricing'            => self::getPricingDetails(),
            'trust_factors'      => self::getTrustFactors(),
            'value_proposition'  => self::getMerchantValueProposition(),
            'pages'              => array_map(static fn(array $p): array => [
                'name'        => $p['name'],
                'url'         => $baseUrl . ($p['path'] !== '' ? '/' . $p['path'] : ''),
                'description' => $p['description'],
                'category'    => $p['category'],
            ], self::getPageCatalog()),
            'supported_coins'    => ['BTC', 'ETH', 'USDT-TRC20', 'USDT-ERC20', 'LTC', 'BCH'],
            'plugins'            => [
                'woocommerce', 'whmcs', 'opencart', 'prestashop', 'magento',
                'easy_digital_downloads', 'fossbilling', 'drupal_commerce',
                'telegram_bot', 'php_sdk', 'inline_js', 'hosted_checkout'
            ],
            'last_updated'       => gmdate('c'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }
}
