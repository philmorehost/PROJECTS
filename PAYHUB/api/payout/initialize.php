<?php
// php-version/api/payout/initialize.php
header('Content-Type: application/json');
require_once '../../includes/functions.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => false, 'message' => 'Method Not Allowed']);
    exit;
}

// Centralized authentication + Global API switch + Payout API switch + KYC check
$apiAuth = authenticate_merchant_api_request(['require_payout_api' => true]);
$user = $apiAuth['user'];
$is_test = $apiAuth['is_test'];

// Strictly block test keys and test-mode accounts from initiating payouts
if ($is_test || (int)($user['is_test_mode'] ?? 1) === 1) {
    http_response_code(403);
    echo json_encode([
        'status' => false,
        'code' => 'LIVE_MODE_REQUIRED',
        'message' => 'Payouts cannot be initiated with a Test API key or while account is in Sandbox Mode.'
    ]);
    exit;
}

$input = get_api_input();
$rawAmount = $input['amount'] ?? null;
if ($rawAmount === null || !is_numeric($rawAmount)) {
    http_response_code(400);
    echo json_encode(['status' => false, 'message' => 'A valid numeric amount is required']);
    exit;
}

$amount = round((float)$rawAmount, 2);
if (!is_finite($amount) || $amount <= 0) {
    http_response_code(400);
    echo json_encode(['status' => false, 'message' => 'Invalid payout amount']);
    exit;
}

$min_payout = (float)getConfig('min_payout_amount', 1000);
$max_payout = (float)getConfig('max_single_payout_amount', 50000000);
if ($amount < $min_payout) {
    http_response_code(400);
    echo json_encode(['status' => false, 'message' => 'Minimum payout is ' . formatCurrency($min_payout)]);
    exit;
}
if ($max_payout > 0 && $amount > $max_payout) {
    http_response_code(400);
    echo json_encode(['status' => false, 'message' => 'Amount exceeds single payout limit of ' . formatCurrency($max_payout)]);
    exit;
}

$db = Database::connect();

try {
    $db->beginTransaction();

    // Lock merchant row FOR UPDATE to prevent race-condition double-spends and 24h limit bypasses
    $lockStmt = $db->prepare("SELECT * FROM users WHERE id = ? FOR UPDATE");
    $lockStmt->execute([(int)$user['id']]);
    $lockedUser = $lockStmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$lockedUser
        || ($lockedUser['role'] ?? '') !== 'merchant'
        || (int)($lockedUser['is_deleted'] ?? 0) === 1
        || (int)($lockedUser['is_suspended'] ?? 0) === 1
        || (int)($lockedUser['api_access_enabled'] ?? 1) !== 1
        || (int)($lockedUser['is_kyc_verified'] ?? 0) !== 1
        || (int)($lockedUser['is_test_mode'] ?? 1) === 1
    ) {
        $db->rollBack();
        http_response_code(403);
        echo json_encode(['status' => false, 'message' => 'Account is not eligible for live payouts']);
        exit;
    }

    // Destination bank lock: only allow verified settlement bank unless admin explicitly enabled custom API payout banks
    $allowCustomBank = (getConfig('allow_custom_api_payout_bank', '0') === '1');
    $reqBankCode = trim((string)($input['bank_code'] ?? ''));
    $reqAccNum = trim((string)($input['account_number'] ?? ''));

    if (!$allowCustomBank) {
        if (
            ($reqBankCode !== '' && $reqBankCode !== (string)($lockedUser['settlement_bank_code'] ?? ''))
            || ($reqAccNum !== '' && $reqAccNum !== (string)($lockedUser['settlement_account_number'] ?? ''))
        ) {
            $db->rollBack();
            log_security_event(
                'custom_payout_bank_disabled',
                "Rejected API payout to custom bank {$reqBankCode}/{$reqAccNum} for merchant #{$lockedUser['id']} because allow_custom_api_payout_bank=0",
                'warning',
                (int)$lockedUser['id']
            );
            http_response_code(403);
            echo json_encode([
                'status' => false,
                'code' => 'CUSTOM_PAYOUT_BANK_DISABLED',
                'message' => 'Custom destination bank accounts via API are disabled. Payouts only settle to your verified settlement bank account.'
            ]);
            exit;
        }
        $bank_code = trim((string)($lockedUser['settlement_bank_code'] ?? ''));
        $account_number = trim((string)($lockedUser['settlement_account_number'] ?? ''));
        $account_name = sanitize((string)($lockedUser['settlement_account_name'] ?? ($lockedUser['business_name'] ?? 'Merchant')));
        $bank_name = sanitize((string)($lockedUser['settlement_bank'] ?? $bank_code));
    } else {
        $bank_code = $reqBankCode !== '' ? $reqBankCode : trim((string)($lockedUser['settlement_bank_code'] ?? ''));
        $account_number = $reqAccNum !== '' ? $reqAccNum : trim((string)($lockedUser['settlement_account_number'] ?? ''));
        $account_name = sanitize((string)($input['account_name'] ?? ($lockedUser['settlement_account_name'] ?? 'Recipient')));
        $bank_name = sanitize((string)($input['bank_name'] ?? ($lockedUser['settlement_bank'] ?? $bank_code)));
    }

    if (!preg_match('/^[0-9A-Za-z]{2,12}$/', $bank_code) || !preg_match('/^\d{10}$/', $account_number)) {
        $db->rollBack();
        http_response_code(400);
        echo json_encode(['status' => false, 'message' => 'A valid verified settlement bank code and 10-digit account number are required.']);
        exit;
    }

    // Enforce 24-hour payout velocity limit inside transaction lock
    $cutoff24h = date('Y-m-d H:i:s', time() - 86400);
    $stmtCount = $db->prepare("SELECT COUNT(*) FROM payouts WHERE user_id = ? AND request_date >= ?");
    $stmtCount->execute([(int)$lockedUser['id'], $cutoff24h]);
    $payoutCount = (int)$stmtCount->fetchColumn();
    if ($payoutCount >= 3) {
        $db->rollBack();
        http_response_code(429);
        echo json_encode(['status' => false, 'message' => 'Payout limit exceeded: Maximum of 3 payout requests allowed within 24 hours.']);
        exit;
    }

    $fees = calculate_payout_fees($amount);
    $fee = round((float)$fees['total'], 2);
    $total_deduction = round($amount + $fee, 2);

    if ((float)$lockedUser['wallet_balance'] < $total_deduction) {
        $db->rollBack();
        http_response_code(400);
        echo json_encode(['status' => false, 'message' => 'Insufficient balance to cover amount and fee (' . formatCurrency($fee) . ')']);
        exit;
    }

    $reference = 'PO_' . bin2hex(random_bytes(8));

    // Deduct funds atomically into pending reserve
    log_ledger_entry((int)$lockedUser['id'], $total_deduction, 'debit', 'payout', "API Payout Reserve: $reference", false);

    // Double-check non-negative wallet balance after atomic deduction
    $balCheck = $db->prepare("SELECT wallet_balance FROM users WHERE id = ?");
    $balCheck->execute([(int)$lockedUser['id']]);
    if ((float)$balCheck->fetchColumn() < -0.001) {
        $db->rollBack();
        http_response_code(400);
        echo json_encode(['status' => false, 'message' => 'Insufficient wallet balance']);
        exit;
    }

    // SECURITY POLICY: API payouts NEVER auto-execute Paystack transfers directly.
    // Every API payout is queued as 'pending' and requires Admin Security PIN + Google Authenticator approval.
    $status = 'pending';
    $details = "Requested via API ($reference) | Awaiting Admin Security PIN & Google Authenticator Approval";

    $stmt = $db->prepare("INSERT INTO payouts (user_id, amount, fee_amount, net_amount, bank_name, account_number, status, status_details, gateway_reference) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        (int)$lockedUser['id'],
        $total_deduction,
        $fee,
        $amount,
        $bank_name ?: $bank_code,
        $account_number,
        $status,
        $details,
        $reference
    ]);
    $payoutId = (int)$db->lastInsertId();

    $db->commit();

    log_security_event(
        'api_payout_queued',
        "Merchant #{$lockedUser['id']} queued API payout #{$payoutId} ({$reference}) for net " . formatCurrency($amount) . " to {$bank_name} / {$account_number}",
        'warning',
        (int)$lockedUser['id']
    );

    // Notify Merchant & Admin out-of-band
    $safeBiz = htmlspecialchars((string)($lockedUser['business_name'] ?? $lockedUser['email']), ENT_QUOTES, 'UTF-8');
    $safeAmt = formatCurrency($amount);
    $safeBank = htmlspecialchars(($bank_name ?: $bank_code) . ' - ' . $account_number, ENT_QUOTES, 'UTF-8');
    @sendEmail(
        (string)$lockedUser['email'],
        "Payout Request Queued ({$reference})",
        "<h2>Payout Request Received</h2><p>Your API payout request of <strong>{$safeAmt}</strong> to <strong>{$safeBank}</strong> (Ref: <strong>{$reference}</strong>) has been queued for security review and administrator approval.</p><p>If you did not initiate this request, rotate your API keys and password immediately and contact support.</p>"
    );
    @notifyAdmins(
        "Action Required: API Payout Request #{$payoutId} ({$safeAmt})",
        "<h2>Pending API Payout Requires Approval</h2><p>Merchant <strong>{$safeBiz}</strong> requested an API payout of <strong>{$safeAmt}</strong> to <strong>{$safeBank}</strong> (Ref: <strong>{$reference}</strong>).</p><p>This payout has NOT been sent yet. Review and approve with your Security PIN and Google Authenticator in <a href='" . htmlspecialchars(BASE_URL . 'admin/settlements.php', ENT_QUOTES, 'UTF-8') . "'>Settlements &amp; Payouts</a>.</p>"
    );

    echo json_encode([
        'status' => true,
        'message' => 'Payout request queued for administrator security approval',
        'data' => [
            'payout_id' => $payoutId,
            'reference' => $reference,
            'amount' => $amount,
            'fee' => $fee,
            'total_deducted' => $total_deduction,
            'status' => 'pending'
        ]
    ]);
} catch (\Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('[PayHub API Payout] Error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['status' => false, 'message' => 'Unable to process payout request at this time']);
}
