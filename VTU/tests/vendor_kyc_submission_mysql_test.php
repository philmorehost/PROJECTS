<?php
if (getenv('BC_VENDOR_COMPLIANCE_CI') !== '1') {
    throw new RuntimeException('Disposable CI only');
}
set_exception_handler(function ($e) {
    echo '::error::' . $e->getMessage() . ' line ' . $e->getLine() . "\n";
    exit(1);
});

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = $connection_server = new mysqli('127.0.0.1', 'root', 'disposable-ci-only', '', 3306);
$name = 'bc_vks_' . bin2hex(random_bytes(6));
$db->query("CREATE DATABASE `$name`");
$db->select_db($name);

require_once __DIR__ . '/../DGV7.0-SAAS/func/bc-stepup.php';

$n = 0;
function vm($ok, $label) {
    global $n;
    $n++;
    if (!$ok) {
        throw new RuntimeException($label);
    }
}

try {
    $db->query('CREATE TABLE sas_vendors (id INT PRIMARY KEY, email VARCHAR(100), bvn VARCHAR(30), nin VARCHAR(30), kyc_status INT DEFAULT 0, kyc_reject_reason VARCHAR(255) NULL) ENGINE=InnoDB');
    $db->query('CREATE TABLE sas_super_admin_kyc_verifications (verification_name VARCHAR(100), status INT) ENGINE=InnoDB');

    // Case 1: no individual rules enabled in sas_super_admin_kyc_verifications.
    // Vendor without docs stays 0; once vendor uploads a KYB/KYC doc, moves to 1 (Under review).
    $db->query("INSERT INTO sas_vendors (id, email, bvn, nin, kyc_status) VALUES (10, 'v10@test', '', '', 0)");
    vm(bc_vendor_kyc_refresh_status(10) === 0, 'vendor with no rules and no docs stays unverified');

    $db->query("INSERT INTO sas_vendor_kyc_documents (vendor_id, doc_type, file_name, status) VALUES (10, 'business_registration', 'vkyc_10_cac.pdf', 'pending')");
    vm(bc_vendor_kyc_refresh_status(10) === 1, 'vendor with uploaded KYB doc and no active rules moves to under review (1)');
    vm((int)$db->query('SELECT kyc_status FROM sas_vendors WHERE id=10')->fetch_assoc()['kyc_status'] === 1, 'sas_vendors.kyc_status persisted as 1');

    // Case 2: active rules require govt_id + bvn; partial upload stays 0, completing both moves to 1.
    $db->query("INSERT INTO sas_super_admin_kyc_verifications VALUES ('govt_id', 1), ('bvn', 1)");
    $db->query("INSERT INTO sas_vendors (id, email, bvn, nin, kyc_status) VALUES (11, 'v11@test', '', '', 0)");
    $db->query("INSERT INTO sas_vendor_kyc_documents (vendor_id, doc_type, file_name, status) VALUES (11, 'govt_id', 'vkyc_11_id.jpg', 'pending')");
    vm(bc_vendor_kyc_refresh_status(11) === 0, 'partial submission (missing BVN) stays unverified (0)');
    $db->query("UPDATE sas_vendors SET bvn='12345678901' WHERE id=11");
    vm(bc_vendor_kyc_refresh_status(11) === 1, 'completing remaining BVN transitions vendor to under review (1)');

    // Case 3: already verified (2) vendor is never demoted by refresh.
    $db->query("INSERT INTO sas_vendors (id, email, bvn, nin, kyc_status) VALUES (12, 'v12@test', '', '', 2)");
    vm(bc_vendor_kyc_refresh_status(12) === 2, 'verified vendor stays 2');

    echo "$n real MySQL vendor KYC submission status checks passed\n";
} finally {
    $db->query("DROP DATABASE `$name`");
    $db->close();
}
