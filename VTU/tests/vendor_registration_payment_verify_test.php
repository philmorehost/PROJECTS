<?php
declare(strict_types=1);

$passed = 0;
$failed = 0;

function vrp_assert(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        echo "FAIL: {$label}\n";
    }
}

$root = realpath(__DIR__ . '/../');
$saasCommerce = $root . '/DGV7.0-SAAS/func/bc-vendor-registration-commerce.php';
$nonSaasCommerce = $root . '/DGV7.0-NON-SAAS/func/bc-vendor-registration-commerce.php';

vrp_assert(
    file_get_contents($saasCommerce) === file_get_contents($nonSaasCommerce),
    'bc-vendor-registration-commerce.php has exact SAAS/NON-SAAS parity'
);

// Stub minimal DB/mysqli layer to exercise bc_vreg_manual_receipt & bc_vreg_online_receipt in php-wasm
class VrpFakeResult {
    private array $rows;
    private int $idx = 0;
    public int $num_rows;
    public function __construct(array $rows) {
        $this->rows = array_values($rows);
        $this->num_rows = count($this->rows);
    }
    public function fetch_assoc(): ?array {
        return $this->rows[$this->idx++] ?? null;
    }
}

class VrpFakeStmt {
    private VrpFakeDb $db;
    private string $sql;
    private array $params = [];
    public function __construct(VrpFakeDb $db, string $sql) {
        $this->db = $db;
        $this->sql = $sql;
    }
    public function bind_param(string $types, &...$vars): bool {
        $this->params = [];
        foreach ($vars as $v) {
            $this->params[] = $v;
        }
        return true;
    }
    public function execute(): bool {
        return $this->db->execPrepared($this->sql, $this->params);
    }
    public function get_result(): VrpFakeResult {
        return $this->db->lastResult ?? new VrpFakeResult([]);
    }
    public function close(): bool { return true; }
}

if (!class_exists('mysqli')) {
    class mysqli {}
}
if (!function_exists('mysqli_query')) {
    function mysqli_query($db, string $sql) { return $db->query($sql); }
}
if (!function_exists('mysqli_fetch_assoc')) {
    function mysqli_fetch_assoc($res): ?array { return is_object($res) ? $res->fetch_assoc() : null; }
}
if (!function_exists('mysqli_num_rows')) {
    function mysqli_num_rows($res): int { return is_object($res) ? $res->num_rows : 0; }
}

class VrpFakeDb extends mysqli {
    public array $pending = [];
    public array $packages = [];
    public array $receipts = [];
    public array $options = [];
    public array $audits = [];
    public int $affected_rows = 0;
    public ?VrpFakeResult $lastResult = null;

    public function prepare(string $sql): VrpFakeStmt {
        return new VrpFakeStmt($this, $sql);
    }

    public function query(string $sql) {
        $s = trim($sql);
        if (stripos($s, 'SHOW TABLES LIKE') === 0) {
            if (stripos($s, 'sas_pending_vendors') !== false) return new VrpFakeResult([['sas_pending_vendors']]);
            return new VrpFakeResult([]);
        }
        if (stripos($s, 'SHOW COLUMNS FROM') === 0) {
            return new VrpFakeResult([['Field' => 'payment_evidence']]);
        }
        if (stripos($s, 'SELECT option_name,option_value FROM sas_super_admin_options') === 0) {
            $rows = [];
            foreach ($this->options as $k => $v) {
                $rows[] = ['option_name' => $k, 'option_value' => $v];
            }
            return new VrpFakeResult($rows);
        }
        if (stripos($s, 'CREATE TABLE') === 0 || stripos($s, 'ALTER TABLE') === 0) {
            return true;
        }
        return new VrpFakeResult([]);
    }

    public function begin_transaction(): bool { return true; }
    public function commit(): bool { return true; }
    public function rollback(): bool { return true; }

    public function execPrepared(string $sql, array $params): bool {
        $this->affected_rows = 0;
        $this->lastResult = new VrpFakeResult([]);
        $s = preg_replace('/\s+/', ' ', trim($sql));

        if (stripos($s, 'SELECT option_value FROM sas_super_admin_options WHERE option_name=?') === 0) {
            $k = (string)($params[0] ?? '');
            $rows = isset($this->options[$k]) ? [['option_value' => $this->options[$k]]] : [];
            $this->lastResult = new VrpFakeResult($rows);
            return true;
        }
        if (stripos($s, 'SELECT COUNT(*) AS n,MAX(option_value) AS value FROM sas_super_admin_options WHERE option_name=?') === 0) {
            $k = (string)($params[0] ?? '');
            $rows = isset($this->options[$k]) ? [['n' => 1, 'value' => $this->options[$k]]] : [['n' => 0, 'value' => null]];
            $this->lastResult = new VrpFakeResult($rows);
            return true;
        }
        if (stripos($s, 'SELECT * FROM sas_pending_vendors WHERE id=?') === 0) {
            $id = (int)($params[0] ?? 0);
            $row = $this->pending[$id] ?? null;
            if ($row && stripos($s, 'status=0') !== false && (int)($row['status'] ?? 0) !== 0) {
                $row = null;
            }
            $this->lastResult = new VrpFakeResult($row ? [$row] : []);
            return true;
        }
        if (stripos($s, 'SELECT * FROM sas_pending_vendors WHERE paystack_reference=?') === 0) {
            $ref = (string)($params[0] ?? '');
            $found = [];
            foreach ($this->pending as $r) {
                if (($r['paystack_reference'] ?? '') === $ref) {
                    if (stripos($s, 'status=0') !== false && (int)($r['status'] ?? 0) !== 0) continue;
                    $found[] = $r;
                    break;
                }
            }
            $this->lastResult = new VrpFakeResult($found);
            return true;
        }
        if (stripos($s, 'FROM sas_billing_packages WHERE id=?') !== false) {
            $id = (int)($params[0] ?? 0);
            $pkg = $this->packages[$id] ?? null;
            $this->lastResult = new VrpFakeResult($pkg ? [$pkg] : []);
            return true;
        }
        if (stripos($s, 'SELECT reference FROM sas_vendor_signup_receipts WHERE pending_id=?') === 0) {
            $pid = (int)($params[0] ?? 0);
            $rows = [];
            foreach ($this->receipts as $ref => $r) {
                if ((int)$r['pending_id'] === $pid) {
                    $rows[] = ['reference' => $ref];
                    break;
                }
            }
            $this->lastResult = new VrpFakeResult($rows);
            return true;
        }
        if (stripos($s, 'SELECT pending_id FROM sas_vendor_signup_receipts WHERE reference=? AND pending_id<>?') === 0) {
            $ref = (string)($params[0] ?? '');
            $pid = (int)($params[1] ?? 0);
            $rows = (isset($this->receipts[$ref]) && (int)$this->receipts[$ref]['pending_id'] !== $pid)
                ? [['pending_id' => $this->receipts[$ref]['pending_id']]]
                : [];
            $this->lastResult = new VrpFakeResult($rows);
            return true;
        }
        if (stripos($s, 'UPDATE sas_vendor_signup_receipts SET reference=? WHERE pending_id=?') === 0) {
            $newRef = (string)($params[0] ?? '');
            $pid = (int)($params[1] ?? 0);
            foreach ($this->receipts as $ref => $r) {
                if ($ref === $newRef && (int)$r['pending_id'] !== $pid) {
                    return false;
                }
            }
            foreach ($this->receipts as $ref => $r) {
                if ((int)$r['pending_id'] === $pid) {
                    unset($this->receipts[$ref]);
                }
            }
            $this->receipts[$newRef] = ['pending_id' => $pid];
            $this->affected_rows = 1;
            return true;
        }
        if (stripos($s, 'INSERT INTO sas_vendor_signup_receipts(reference,pending_id)') === 0) {
            [$ref, $pid] = $params;
            if (isset($this->receipts[(string)$ref])) {
                return false;
            }
            foreach ($this->receipts as $r) {
                if ((int)$r['pending_id'] === (int)$pid) return false;
            }
            $this->receipts[(string)$ref] = ['pending_id' => (int)$pid];
            $this->affected_rows = 1;
            return true;
        }
        if (stripos($s, "UPDATE sas_pending_vendors SET payment_status='paid',payment_evidence=? WHERE id=?") === 0) {
            [$ev, $pid] = $params;
            $pid = (int)$pid;
            if (!isset($this->pending[$pid])) return false;
            $this->pending[$pid]['payment_status'] = 'paid';
            $this->pending[$pid]['payment_evidence'] = (string)$ev;
            $this->affected_rows = 1;
            return true;
        }
        return true;
    }
}

$db = new VrpFakeDb();
$connection_server = $db;
$_SESSION = ['spadmin_session' => 'owner@example.test', '_csrf_token' => 'tok'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['_csrf_token' => 'tok'];

function bc_q(string $sql, array $params = [], ?int &$affected = null): bool {
    global $db;
    $st = $db->prepare($sql);
    if (!empty($params)) {
        $types = str_repeat('s', count($params));
        $st->bind_param($types, ...$params);
    }
    $ok = $st->execute();
    $affected = $db->affected_rows;
    return $ok;
}
function bc_q_row(string $sql, array $params = []): ?array {
    global $db;
    $st = $db->prepare($sql);
    if (!empty($params)) {
        $types = str_repeat('s', count($params));
        $st->bind_param($types, ...$params);
    }
    $st->execute();
    return $st->get_result()->fetch_assoc();
}
function bc_validate_csrf(): void {}
function bc_security_ensure_schema(): void {}
function bc_stepup_spadmin_verify($actor, $input, $context): string { return ''; }
function bc_sec_audit($vid, $atype, $aid, $event, $target, $details = ''): bool {
    global $db;
    $db->audits[] = [$event, $target, $details];
    return true;
}

require_once $root . '/DGV7.0-SAAS/func/bc-vendor-registration.php';
require_once $saasCommerce;

$db->options = [
    'vendor_registration_enabled' => '1',
    'vendor_registration_payment_mode' => 'both',
    'vendor_require_kyb' => '0',
    'vendor_registration_domain_fee' => '0',
    'vendor_registration_apk_fee' => '0',
    'vendor_registration_ios_fee' => '0',
    'vendor_registration_playstore_fee' => '0',
    'vendor_registration_sms_bridge_fee' => '0',
];
$db->packages[1] = ['id' => 1, 'name' => 'Starter', 'price' => '50000.00', 'duration_days' => 30];

$inv50k = bc_vreg_quote(['billing_package_id' => '1', 'domain_option' => 'existing'], '0');

// Test 1: Manual bank deposit with bank statement reference containing slashes/colons & stale receipt cleanup
$db->pending[10] = [
    'id' => 10,
    'status' => 0,
    'email' => 'vendor10@example.com',
    'email_verified_at' => '2026-11-18 10:00:00',
    'billing_package_id' => 1,
    'domain_option' => 'existing',
    'domain_registration_fee' => '0.00',
    'selected_addons' => '',
    'total_amount' => '50000.00',
    'order_apk' => 0,
    'order_ios' => 0,
    'order_playstore' => 0,
    'order_sms_bridge' => 0,
    'payment_method' => 'bank_deposit',
    'payment_status' => 'pending',
    'payment_evidence' => '',
    'paystack_reference' => null,
    'price_snapshot' => json_encode($inv50k),
    'onboarding_compliance_review' => json_encode(['digest' => 'ok', 'reviewed_at' => '2026-11-18T10:05:00Z']),
];
$db->pending[10]['onboarding_compliance_review'] = json_encode(['digest' => bc_vreg_compliance_digest($db->pending[10], bc_vreg_policy()), 'reviewed_at' => '2026-11-18T10:05:00Z']);
// Simulate stale unused receipt row on pending_id=10
$db->receipts['bank:old-stale-ref'] = ['pending_id' => 10];

$GLOBALS['bc_vreg_verified_payment_actor'] = ['actor' => 1, 'pending' => 10];
bc_vreg_manual_receipt(10, ['id' => 1], [
    'deposit_amount' => '50000.00',
    'deposit_reference' => 'NIP/20261118/001:OK',
    'deposit_confirmed' => '1',
]);
vrp_assert($db->pending[10]['payment_status'] === 'paid', 'manual receipt updates payment_status to paid');
vrp_assert(!empty($db->pending[10]['payment_evidence']), 'manual receipt stores payment_evidence');
vrp_assert(bc_vreg_receipt_matches($db->pending[10]) === true, 'bc_vreg_receipt_matches returns true after manual receipt');
vrp_assert(bc_vreg_approval_error($db->pending[10], bc_vreg_policy()) === '', 'approval is unblocked after manual payment verification');
vrp_assert(!isset($db->receipts['bank:old-stale-ref']) && isset($db->receipts['bank:nip/20261118/001:ok']), 'stale receipt for same unpaid pending_id was replaced');

// Test 2: Reusing an already-used reference on a different pending_id must fail
$db->pending[11] = $db->pending[10];
$db->pending[11]['id'] = 11;
$db->pending[11]['email'] = 'vendor11@example.com';
$db->pending[11]['payment_status'] = 'pending';
$db->pending[11]['payment_evidence'] = '';
$reuseBlocked = false;
try {
    $GLOBALS['bc_vreg_verified_payment_actor'] = ['actor' => 1, 'pending' => 11];
    bc_vreg_manual_receipt(11, ['id' => 1], [
        'deposit_amount' => '50000.00',
        'deposit_reference' => 'NIP/20261118/001:OK',
        'deposit_confirmed' => '1',
    ]);
} catch (RuntimeException $e) {
    $reuseBlocked = true;
}
vrp_assert($reuseBlocked, 'reusing manual reference across different applications is rejected');

// Test 3: Paystack verification heals a legacy paid row that lacks payment_evidence
$db->pending[12] = [
    'id' => 12,
    'status' => 0,
    'email' => 'legacy12@example.com',
    'email_verified_at' => '2026-11-18 10:00:00',
    'billing_package_id' => 1,
    'domain_option' => 'existing',
    'domain_registration_fee' => '0.00',
    'selected_addons' => '',
    'total_amount' => '50000.00',
    'order_apk' => 0,
    'order_ios' => 0,
    'order_playstore' => 0,
    'order_sms_bridge' => 0,
    'payment_method' => 'paystack',
    'payment_status' => 'paid',
    'payment_evidence' => '',
    'paystack_reference' => 'vendor_reg_legacy_12',
    'price_snapshot' => json_encode($inv50k),
];
$db->pending[12]['onboarding_compliance_review'] = json_encode(['digest' => bc_vreg_compliance_digest($db->pending[12], bc_vreg_policy()), 'reviewed_at' => '2026-11-18T10:05:00Z']);
$healed = bc_vreg_online_receipt([
    'status' => 'success',
    'reference' => 'vendor_reg_legacy_12',
    'amount' => 5000000,
    'currency' => 'NGN',
    'customer' => ['email' => 'legacy12@example.com'],
    'metadata' => ['pending_vendor_id' => 12, 'type' => 'vendor_subscription'],
], 'vendor_reg_legacy_12');
vrp_assert($healed === true, 'bc_vreg_online_receipt heals legacy paid row missing payment_evidence');
vrp_assert(!empty($db->pending[12]['payment_evidence']), 'healed Paystack row now has payment_evidence');
vrp_assert(bc_vreg_receipt_matches($db->pending[12]) === true, 'healed Paystack row passes bc_vreg_receipt_matches');
vrp_assert(bc_vreg_approval_error($db->pending[12], bc_vreg_policy()) === '', 'healed Paystack row is ready for approval');

// Test 4: Paystack underpayment is rejected
$db->pending[13] = $db->pending[12];
$db->pending[13]['id'] = 13;
$db->pending[13]['email'] = 'underpaid13@example.com';
$db->pending[13]['payment_status'] = 'pending';
$db->pending[13]['payment_evidence'] = '';
$db->pending[13]['paystack_reference'] = 'vendor_reg_under_13';
$underpaid = bc_vreg_online_receipt([
    'status' => 'success',
    'reference' => 'vendor_reg_under_13',
    'amount' => 100000,
    'currency' => 'NGN',
    'customer' => ['email' => 'underpaid13@example.com'],
    'metadata' => ['pending_vendor_id' => 13, 'type' => 'vendor_subscription'],
], 'vendor_reg_under_13');
vrp_assert($underpaid === false, 'Paystack underpayment is refused');
vrp_assert($db->pending[13]['payment_status'] === 'pending', 'underpaid row stays pending');

// Test 5: Source assertions on VendorRegistrations.php, callbacks, and bc-tables.php
$vrSrc = file_get_contents($root . '/DGV7.0-SAAS/bc-spadmin/VendorRegistrations.php');
vrp_assert(strpos($vrSrc, "'verify_paystack'") !== false, 'VendorRegistrations.php supports verify_paystack action');
vrp_assert(strpos($vrSrc, 'Verify Paystack') !== false, 'VendorRegistrations.php exposes Verify Paystack button');
vrp_assert(strpos($vrSrc, 'bc_vreg_ensure_commerce_schema()') !== false, 'VendorRegistrations.php heals commerce schema before vendor approval insert');
vrp_assert(strpos($vrSrc, 'el.disabled = !isManual;') !== false && strpos($vrSrc, 'el.required = isManual;') !== false, 'VendorRegistrations.php toggles disabled and required on manual-deposit-fields');
vrp_assert(strpos($vrSrc, '$vr_approval_err') !== false, 'VendorRegistrations.php surfaces bc_vreg_approval_error reason next to disabled Approve button');
vrp_assert(strpos($vrSrc, 'alert-danger') !== false && strpos($vrSrc, 'alert-success') !== false, 'VendorRegistrations.php renders alert-danger/alert-success for page_alert');

foreach ([
    '/DGV7.0-SAAS/payment/paystack_callback.php',
    '/DGV7.0-NON-SAAS/payment/paystack_callback.php',
    '/DGV7.0-SAAS/web/paystack_callback.php',
    '/DGV7.0-NON-SAAS/web/paystack_callback.php',
] as $cbRel) {
    $cb = file_get_contents($root . $cbRel);
    vrp_assert(strpos($cb, 'bc_vreg_online_receipt(') !== false, $cbRel . ' verifies vendor payments via bc_vreg_online_receipt()');
    vrp_assert(strpos($cb, 'payment_successful') === false, $cbRel . ' does not write obsolete payment_successful status');
}

$saasTables = file_get_contents($root . '/DGV7.0-SAAS/func/bc-tables.php');
$nonSaasTables = file_get_contents($root . '/DGV7.0-NON-SAAS/func/bc-tables.php');
preg_match("/define\('BC_TABLES_VERSION',\s*'([^']+)'\)/", $saasTables, $m1);
preg_match("/define\('BC_TABLES_VERSION',\s*'([^']+)'\)/", $nonSaasTables, $m2);
vrp_assert(($m1[1] ?? '') === '2026.12.16-vreg-verify-1', 'DGV7.0-SAAS BC_TABLES_VERSION bumped');
vrp_assert(($m2[1] ?? '') === ($m1[1] ?? ''), 'DGV7.0-NON-SAAS BC_TABLES_VERSION matches SAAS');

if ($failed > 0) {
    echo "FAILED: {$failed} checks, PASSED: {$passed}\n";
    exit(1);
}
echo "PASS: vendor_registration_payment_verify_test ({$passed} checks)\n";
