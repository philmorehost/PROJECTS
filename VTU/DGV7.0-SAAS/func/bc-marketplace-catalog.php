<?php
/** SAAS only: catalogue inventory, never tenant activation or provider verification. */
require_once __DIR__ . '/bc-retired-vtu-providers.php';

function bc_marketplace_bundled_catalog($directory = null) {
    $directory = $directory ?? __DIR__ . '/api-gateway';
    $categories = ['shared-data','sme-data','cg-data','dd-data','airtime','betting','datacard','rechargecard','electric','cable','exam','sms'];
    $catalog = [];

    // 1. Scan all bundled gateway adapters in func/api-gateway/
    foreach (glob($directory . '/*.php') ?: [] as $file) {
        $name = basename($file, '.php');
        foreach ($categories as $category) {
            $prefix = $category . '-';
            if (strpos($name, $prefix) !== 0) continue;
            $provider = substr($name, strlen($prefix));
            // Local/manual dispatchers are internal server routers, not third-party listings.
            if (in_array($provider, ['localserver', 'manualserver'], true)) break;
            if ($category === 'sms') {
                // Normalize sms-account-philmoresms-com / sms-app-philmoresms-com cleanly
                $provider = preg_replace('/^(account|app)-/', '', $provider);
            }
            $host = str_replace('-', '.', $provider);
            if ($host === 'alrahuzdata') {
                $host = 'alrahuzdata.com';
            }
            if (!preg_match('/\A[a-z0-9]+(?:\.[a-z0-9]+)+\z/D', $host)) break;
            if (bc_retired_vtu_provider($host)) break;
            $type = $category === 'sms' ? 'bulk-sms' : $category;
            $catalog[$type . ':' . $host] = [
                'type' => $type,
                'host' => $host,
                'desc' => 'Bundled ' . strtoupper(str_replace('-', ' ', $type)) . ' adapter (' . $host . '). Set Public and price to offer to SAAS vendors.',
            ];
            break;
        }
    }

    // 2. Seed all platform-supported service APIs across Global Airtime, Fintech, Identity & Gateways
    $platform_apis = [
        // DGV7 Parent Vendor / Same-Script Reseller APIs
        ['airtime',        'v6.datagifting.com.ng', 'DGV7 Parent Vendor / Reseller API for Airtime (same-script vendor-to-vendor protocol).'],
        ['shared-data',    'v6.datagifting.com.ng', 'DGV7 Parent Vendor / Reseller API for Shared Data (same-script vendor-to-vendor protocol).'],
        ['sme-data',       'v6.datagifting.com.ng', 'DGV7 Parent Vendor / Reseller API for SME Data (same-script vendor-to-vendor protocol).'],
        ['cg-data',        'v6.datagifting.com.ng', 'DGV7 Parent Vendor / Reseller API for Corporate Gifting Data (same-script vendor-to-vendor protocol).'],
        ['dd-data',        'v6.datagifting.com.ng', 'DGV7 Parent Vendor / Reseller API for Direct Data (same-script vendor-to-vendor protocol).'],
        ['cable',          'v6.datagifting.com.ng', 'DGV7 Parent Vendor / Reseller API for Cable TV (same-script vendor-to-vendor protocol).'],
        ['electric',       'v6.datagifting.com.ng', 'DGV7 Parent Vendor / Reseller API for Electricity (same-script vendor-to-vendor protocol).'],
        ['exam',           'v6.datagifting.com.ng', 'DGV7 Parent Vendor / Reseller API for Exam PINs including WAEC, NECO, NABTEB, JAMB, NBAIS & Examinify.'],
        ['betting',        'v6.datagifting.com.ng', 'DGV7 Parent Vendor / Reseller API for Betting Wallet Funding.'],
        ['bulk-sms',       'v6.datagifting.com.ng', 'DGV7 Parent Vendor / Reseller API for Bulk SMS.'],

        // International / Global Airtime (all 8 providers)
        ['intl-airtime',   'vtpass.com',            'VTPass Foreign Airtime API (150+ countries, NGN settlement).'],
        ['intl-airtime',   'reloadly.com',          'Reloadly Global Airtime Top-Up API (170+ countries, OAuth2, USD settlement).'],
        ['intl-airtime',   'dingconnect.com',       'DingConnect Global Airtime API (150+ countries, USD settlement).'],
        ['intl-airtime',   'dtone.com',             'DT One (DVS) Global Airtime API (190 countries, USD settlement).'],
        ['intl-airtime',   'sochitel.com',          'Sochitel / ARTX Global Top-Up API (160+ countries, USD/NGN settlement).'],
        ['intl-airtime',   'zendit.io',             'Zendit Global Top-Up API (130+ countries, Bearer auth).'],
        ['intl-airtime',   'phaze.io',              'Phaze Global Airtime API (150+ countries, global carriers).'],
        ['intl-airtime',   'v6.datagifting.com.ng', 'DGV7 Vendor / Reseller Global Airtime API (/web/api/global-airtime.php).'],

        // Travel eSIM
        ['esim',           'platnova.com',          'Platnova Travel eSIM API (190+ countries QR provisioning).'],
        ['esim',           '1global.com',           '1GLOBAL Travel eSIM API (enterprise global data profiles).'],

        // Virtual Cards
        ['virtual-card',   'flutterwave.com',       'Flutterwave Virtual USD/NGN Card Issuance & Funding API.'],
        ['virtual-card',   'platnova.com',          'Platnova Virtual Card API.'],

        // International Transfers & Tuition
        ['intl-transfer',  'flutterwave.com',       'Flutterwave Global Transfers & Payouts API.'],
        ['intl-transfer',  'klasha.com',            'Klasha International Wire, China Payout & Multi-Currency API.'],
        ['intl-transfer',  'platnova.com',          'Platnova Tuition Worldwide & Cross-Border Transfer API.'],

        // Gift Cards
        ['gift-card',      'reloadly.com',          'Reloadly Global Gift Card Catalog & Issuance API.'],

        // Identity Verification (NIN / BVN / KYC)
        ['identity-verification', 'monnify.com',       'Monnify BVN & NIN Identity Verification API.'],
        ['identity-verification', 'prembly.com',       'Prembly (IdentityPass) NIN/BVN Verification API.'],
        ['identity-verification', 'dojah.io',          'Dojah Identity & KYC Verification API.'],
        ['identity-verification', 'qoreid.com',        'QoreID NIN/BVN Identity Verification API.'],
        ['identity-verification', 'smileidentity.com', 'Smile Identity KYC & Biometric Verification API.'],
        ['identity-verification', 'voveid.com',        'VoveID Liveness & Document KYC API.'],

        // Payment & Crypto Gateways
        ['payment-gateway', 'paystack.com',         'Paystack Card, Bank Transfer & Virtual Account Checkout API.'],
        ['payment-gateway', 'monnify.com',          'Monnify Virtual Account & Checkout Collection API.'],
        ['payment-gateway', 'flutterwave.com',      'Flutterwave Payment Gateway, Transfers & Virtual Accounts API.'],
        ['payment-gateway', 'beewave.ng',           'Beewave Payment Collection & Webhook API.'],
        ['payment-gateway', 'payhub.ng',            'PayHub Checkout & Virtual Bank Transfer API.'],
        ['payment-gateway', 'klasha.com',           'Klasha Multi-Currency Checkout & Cross-Border Gateway API.'],
        ['payment-gateway', 'platnova.com',         'Platnova Global Settlement & Fintech Gateway API.'],
        ['payment-gateway', 'blockpayne.com',       'BlockPayne CryptoHub Inline Checkout & Custody API.'],
    ];

    foreach ($platform_apis as $row) {
        [$type, $host, $desc] = $row;
        if (bc_retired_vtu_provider($host)) continue;
        $key = $type . ':' . $host;
        if (!isset($catalog[$key])) {
            $catalog[$key] = ['type' => $type, 'host' => $host, 'desc' => $desc];
        }
    }

    ksort($catalog);
    return array_values($catalog);
}

/** Idempotent inventory sync. Existing prices/status/descriptions are NEVER overwritten. */
function bc_marketplace_sync_bundled($db) {
    if (!($db instanceof mysqli)) return false;
    $lock = mysqli_query($db, "SELECT GET_LOCK('bc_saas_bundled_catalog', 0) AS acquired");
    if (!$lock || (int)(mysqli_fetch_assoc($lock)['acquired'] ?? 0) !== 1) return false;
    try {
        foreach (bc_marketplace_bundled_catalog() as $entry) {
            $host = mysqli_real_escape_string($db, $entry['host']);
            $type = mysqli_real_escape_string($db, $entry['type']);
            $descText = $entry['desc'] ?? 'Bundled adapter; inactive/private until platform review. Configuration is not production verification.';
            $description = mysqli_real_escape_string($db, $descText);
            // Private by default (status=2), and no sas_apis/entitlement/provider settings are touched.
            if (!mysqli_query($db, "INSERT INTO sas_api_marketplace_listings (api_website, api_type, price, description, status) SELECT '$host', '$type', '0', '$description', '2' WHERE NOT EXISTS (SELECT 1 FROM sas_api_marketplace_listings WHERE api_website='$host' AND api_type='$type')")) return false;
        }
        return true;
    } finally {
        mysqli_query($db, "SELECT RELEASE_LOCK('bc_saas_bundled_catalog')");
    }
}
