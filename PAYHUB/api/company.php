<?php
// PAYHUB/api/company.php — public company identity for primary domain live sync
// CORS-enabled so payhub.com.ng (sibling static hub) can fetch fresh RC/hotline/address without DB share
require_once __DIR__ . '/../includes/functions.php';
header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Cache-Control: public, max-age=300');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
try {
    $data = [
        'company_registered_name' => (string)getConfig('company_registered_name','PayHub Technologies Limited'),
        'company_rc_number' => (string)getConfig('company_rc_number',''),
        'company_tin' => (string)getConfig('company_tin',''),
        'company_hotline' => (string)getConfig('company_hotline',''),
        'company_physical_address' => (string)getConfig('company_physical_address',''),
        'company_support_email' => (string)getConfig('company_support_email', getConfig('admin_email','support@payhub.com.ng')),
        'site_name' => (string)getConfig('site_name','PayHub'),
        'source' => 'PAYHUB Admin → Platform Config → Company identity',
        'updated' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
} catch(Throwable $e) {
    http_response_code(500);
    echo json_encode(['error'=>'unavailable']);
}
