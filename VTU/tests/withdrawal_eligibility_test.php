<?php
/**
 * Parity & functional test for admin-configurable withdrawal eligibility
 * thresholds (minimum cumulative transaction volume & minimum transaction count)
 * across DGV7.0-SAAS and DGV7.0-NON-SAAS.
 */
$root = dirname(__DIR__);
$saas = $root . '/DGV7.0-SAAS';
$nonsaas = $root . '/DGV7.0-NON-SAAS';

$fails = 0;
$checks = 0;
function we_assert($label, $cond, $detail = '') {
    global $fails, $checks;
    $checks++;
    if (!$cond) {
        $fails++;
        echo "FAIL: $label" . ($detail !== '' ? " ($detail)" : '') . "\n";
    } else {
        echo "ok:   $label\n";
    }
}

// 1. Byte-identical parity on shared helper
$helperSaas = @file_get_contents("$saas/func/bc-withdrawal-eligibility.php");
$helperNonSaas = @file_get_contents("$nonsaas/func/bc-withdrawal-eligibility.php");
we_assert('SAAS & NON-SAAS byte-identical: func/bc-withdrawal-eligibility.php', $helperSaas !== false && $helperSaas === $helperNonSaas);

// 2. Wiring & UI/API enforcement parity across both editions
foreach (['SAAS' => $saas, 'NON-SAAS' => $nonsaas] as $ed => $base) {
    $bt = @file_get_contents("$base/web/func/bank-transfer.php");
    we_assert("$ed bank-transfer.php keeps PAYOUT_SECURITY_HOLD guard before execution",
        $bt !== false
        && strpos($bt, 'PAYOUT_SECURITY_HOLD') !== false
        && strpos($bt, 'PAYOUT_SECURITY_HOLD') < strpos($bt, '$purchase_method = strtoupper'));
    we_assert("$ed bank-transfer.php requires bc-withdrawal-eligibility.php and enforces WITHDRAWAL_ELIGIBILITY_UNMET",
        strpos($bt, 'bc-withdrawal-eligibility.php') !== false
        && strpos($bt, 'bc_withdrawal_get_user_eligibility') !== false
        && strpos($bt, 'WITHDRAWAL_ELIGIBILITY_UNMET') !== false);

    $api = @file_get_contents("$base/web/api/withdrawal.php");
    we_assert("$ed web/api/withdrawal.php enforces withdrawal eligibility",
        $api !== false
        && strpos($api, 'bc-withdrawal-eligibility.php') !== false
        && strpos($api, 'WITHDRAWAL_ELIGIBILITY_UNMET') !== false);

    $sf = @file_get_contents("$base/web/SendFund.php");
    we_assert("$ed web/SendFund.php enforces eligibility on initiate/verify/resolve/otp and hides form when ineligible",
        $sf !== false
        && strpos($sf, 'bc-withdrawal-eligibility.php') !== false
        && strpos($sf, 'if (!$withdrawal_eligible)') !== false
        && strpos($sf, 'id="withdrawal-eligibility-panel"') !== false
        && strpos($sf, 'aria-label="Transaction volume eligibility progress"') !== false
        && strpos($sf, 'aria-label="Transaction count eligibility progress"') !== false
        && strpos($sf, 'role="progressbar"') !== false
        && strpos($sf, 'bc_feature_email_otp(') !== false
        && strpos($sf, 'data-feature-otp=') !== false);

    $pg = @file_get_contents("$base/bc-admin/PaymentGateway.php");
    we_assert("$ed bc-admin/PaymentGateway.php exposes and saves eligibility thresholds",
        $pg !== false
        && strpos($pg, 'min_withdrawal_tx_amount') !== false
        && strpos($pg, 'min_withdrawal_tx_count') !== false
        && strpos($pg, 'bc_withdrawal_save_eligibility_settings') !== false);

    $as = @file_get_contents("$base/bc-admin/AccountSettings.php");
    we_assert("$ed bc-admin/AccountSettings.php exposes and saves eligibility thresholds",
        $as !== false
        && strpos($as, 'update-withdrawal-eligibility') !== false
        && strpos($as, 'min_withdrawal_tx_amount') !== false
        && strpos($as, 'min_withdrawal_tx_count') !== false
        && strpos($as, 'bc_withdrawal_save_eligibility_settings') !== false);
}

// 3. Functional unit tests on helper logic
require_once "$saas/func/bc-withdrawal-eligibility.php";

$defs = bc_withdrawal_eligibility_defaults();
we_assert('Default min_tx_amount is 50000', (float)$defs['min_tx_amount'] === 50000.0);
we_assert('Default min_tx_count is 50', (int)$defs['min_tx_count'] === 50);

// Scenario A: ₦50,000 deposit (excluded) + 1 x ₦50,000 transaction -> NOT eligible
$scenA = bc_withdrawal_evaluate_eligibility(50000.0, 1, 50000.0, 50);
we_assert('1 x ₦50,000 tx is NOT eligible against 50 tx threshold', $scenA['eligible'] === false);
we_assert('1 x ₦50,000 tx meets amount threshold', $scenA['amount_met'] === true && $scenA['amount_percent'] === 100);
we_assert('1 x ₦50,000 tx fails count threshold (49 remaining, 2%)', $scenA['count_met'] === false && $scenA['remaining_count'] === 49 && $scenA['count_percent'] === 2);

// Scenario B: 50 x ₦500 transactions = ₦25,000 -> NOT eligible
$scenB = bc_withdrawal_evaluate_eligibility(25000.0, 50, 50000.0, 50);
we_assert('50 x ₦500 tx is NOT eligible against ₦50,000 threshold', $scenB['eligible'] === false);
we_assert('50 x ₦500 tx fails amount threshold (₦25,000 remaining, 50%)', $scenB['amount_met'] === false && $scenB['remaining_amount'] === 25000.0 && $scenB['amount_percent'] === 50);
we_assert('50 x ₦500 tx meets count threshold', $scenB['count_met'] === true && $scenB['count_percent'] === 100);

// Scenario C: 49,990 / 50,000 does not round up to 100%
$scenC = bc_withdrawal_evaluate_eligibility(49990.0, 49, 50000.0, 50);
we_assert('Near-threshold progress never reports 100% prematurely', $scenC['eligible'] === false && $scenC['amount_percent'] === 99 && $scenC['count_percent'] === 98 && $scenC['overall_percent'] === 98);

// Scenario D: 50 transactions totaling ₦50,000 -> Eligible
$scenD = bc_withdrawal_evaluate_eligibility(50000.0, 50, 50000.0, 50);
we_assert('50 tx totaling ₦50,000 IS eligible', $scenD['eligible'] === true && $scenD['overall_percent'] === 100 && $scenD['remaining_amount'] === 0.0 && $scenD['remaining_count'] === 0);

// Scenario E: Admin custom thresholds (e.g., 0 disables gates)
$scenE = bc_withdrawal_evaluate_eligibility(0.0, 0, 0.0, 0);
we_assert('Zero thresholds unlock immediately', $scenE['eligible'] === true && $scenE['overall_percent'] === 100);

// Scenario F: SQL condition excludes deposits, refunds, bank transfers, and shared funds
$sqlCond = bc_withdrawal_sale_sql_condition('t');
foreach (['wallet_funding', 'manual_funding', 'bank transfer', 'withdrawal', 'shared fund', 'refund', 'balance_after < '] as $needle) {
    we_assert("SQL condition excludes/requires '$needle'", stripos($sqlCond, $needle) !== false);
}

$msg = bc_withdrawal_ineligible_message($scenA);
we_assert('Ineligible message mentions remaining transaction count requirement', strpos($msg, '50 separate completed transactions') !== false && strpos($msg, 'current: 1') !== false);

echo "\nTotal checks: $checks | Failed: $fails\n";
exit($fails > 0 ? 1 : 0);
