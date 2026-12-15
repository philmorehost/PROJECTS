<?php
require_once __DIR__ . '/../../func/bc-mobile-service-api.php';
require_once __DIR__ . '/../../func/bc-virtualcard-execution.php';

$ctx = bc_mobile_svc_bootstrap('virtual_card', 'Virtual Cards');
$vid = (int)$ctx['vendor_id'];
$user = $ctx['user'];
$username = strtolower(trim((string)($user['username'] ?? '')));

$cards = [];
$q = $connection_server->prepare(
    "SELECT id, reference, card_name, masked_pan, expiry_month, expiry_year, balance_usd, status, is_frozen_auto, provider, created_at
     FROM sas_virtual_cards_v2
     WHERE vendor_id=? AND LOWER(username)=? AND status != 'terminated'
     ORDER BY created_at DESC"
);
if ($q) {
    $q->bind_param('is', $vid, $username);
    $q->execute();
    $rows = $q->get_result()->fetch_all(MYSQLI_ASSOC);
    $q->close();
    foreach ($rows as $r) {
        $expMonth = (string)($r['expiry_month'] ?? '');
        $expYear = (string)($r['expiry_year'] ?? '');
        $cards[] = [
            'id' => (int)($r['id'] ?? 0),
            'reference' => (string)($r['reference'] ?? ''),
            'card_name' => (string)($r['card_name'] ?? 'Virtual Card'),
            'masked_pan' => (string)($r['masked_pan'] ?? '**** **** **** ****'),
            'expiry_month' => $expMonth,
            'expiry_year' => $expYear,
            'expiry' => ($expMonth !== '' && $expYear !== '') ? ($expMonth . '/' . $expYear) : '—',
            'balance_usd' => (float)($r['balance_usd'] ?? 0),
            'status' => (string)($r['status'] ?? 'active'),
            'is_frozen_auto' => (int)($r['is_frozen_auto'] ?? 0),
            'provider' => 'Virtual Card',
            'created_at' => (string)($r['created_at'] ?? ''),
        ];
    }
}

$vcSettings = [];
$qs = $connection_server->prepare("SELECT setting_name, setting_value FROM sas_settings WHERE vendor_id=? AND setting_name LIKE 'vc_%'");
if ($qs) {
    $qs->bind_param('i', $vid);
    $qs->execute();
    $srows = $qs->get_result()->fetch_all(MYSQLI_ASSOC);
    $qs->close();
    foreach ($srows as $sr) {
        $vcSettings[(string)$sr['setting_name']] = (string)$sr['setting_value'];
    }
}

$rate = (float)($vcSettings['vc_usd_ngn_rate'] ?? ($vcSettings['vc_exchange_rate'] ?? 1600.0));
$issuanceFee = (float)($vcSettings['vc_issuance_profit_usd'] ?? 2.00);
$fundingFeePct = (float)($vcSettings['vc_funding_profit_percent'] ?? 3.00);
$execEnabled = function_exists('bc_vc_execution_enabled') ? bc_vc_execution_enabled() : false;

bc_mobile_svc_json_exit(200, [
    'status' => 'success',
    'cards' => $cards,
    'available_products' => [
        ['product_id' => 'flw_usd', 'name' => 'USD Virtual Card'],
    ],
    'rate' => $rate,
    'issuance_fee' => $issuanceFee,
    'funding_fee_pct' => $fundingFeePct,
    'execution_enabled' => $execEnabled,
    'hold_message' => $execEnabled ? '' : 'Card issuance, funding, and security reveal are currently held pending settlement verification.',
]);
