<?php
$raw_peek = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $raw_in = @file_get_contents('php://input');
    if (is_string($raw_in)) {
        $raw_peek = $raw_in;
    }
    if (is_string($raw_peek) && trim($raw_peek) !== '') {
        $json_peek = json_decode($raw_peek, true);
        if (is_array($json_peek)) {
            $d = is_array($json_peek['data'] ?? null) ? $json_peek['data'] : $json_peek;
            $meta_peek = is_array($d['metadata'] ?? null) ? $d['metadata'] : [];
            $dva_peek = trim((string)($d['receiving_account_number']
                ?? ($json_peek['receiving_account_number']
                ?? ($d['dedicated_account']['account_number']
                ?? ($d['dedicated_combined_account']['account_number']
                ?? ($d['authorization']['receiver_bank_account_number']
                ?? ($d['virtual_account']['account_number']
                ?? ($d['customer']['dedicated_account']['account_number']
                ?? ($meta_peek['receiver_account_number'] ?? '')))))))));
            $has_dva = $dva_peek !== '';
            $has_checkout_meta = trim((string)($meta_peek['checkout_reference'] ?? ($meta_peek['local_reference'] ?? ''))) !== '';
            $has_ref = trim((string)($d['reference'] ?? ($json_peek['reference'] ?? ($meta_peek['checkout_reference'] ?? ($meta_peek['local_reference'] ?? ''))))) !== '';
            if ($has_ref && (!$has_dva || $has_checkout_meta)) {
                require_once __DIR__ . '/func/bc-payhub-deposits.php';
                if (!$has_dva || bc_ph_deposits_enabled()) {
                    require_once __DIR__ . '/func/bc-connect.php';
                    require_once __DIR__ . '/func/bc-payment-gateway-settlement.php';
                    if (bc_pg_try_handle_payhub_checkout_webhook($connection_server, $raw_peek, 'vendor')) {
                        exit;
                    }
                }
            }
        }
    }
}
require_once __DIR__ . '/func/bc-payhub-deposit-endpoint.php';
bc_ph_endpoint('vendor', $raw_peek);
