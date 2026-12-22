<?php
/**
 * Regression checks for withdrawal status=6 ("Processing") visibility,
 * deterministic pre-transfer / 4xx claim release (6 -> 2), ambiguous hold,
 * and admin recovery controls across DGV7.0-SAAS and DGV7.0-NON-SAAS.
 */
$checks = 0;
function wpr_chk($cond, $label) {
    global $checks;
    $checks++;
    if (!$cond) {
        echo "FAIL: $label\n";
        exit(1);
    }
}

$root = dirname(__DIR__);

// 1. tranStatus(6) returns "Processing" instead of "invalid status code" in both editions
foreach (['SAAS', 'NON-SAAS'] as $ed) {
    $funcPath = "$root/DGV7.0-$ed/func/bc-func.php";
    $src = file_get_contents($funcPath);
    wpr_chk($src !== false, "$ed bc-func.php readable");
    wpr_chk(strpos($src, '6 => "Processing"') !== false, "$ed tranStatus maps status 6 to Processing");
}

// Verify runtime behavior of tranStatus(6) using SAAS bc-func.php
$bcFuncSrc = file_get_contents("$root/DGV7.0-SAAS/func/bc-func.php");
$start = strpos($bcFuncSrc, 'function tranStatus(');
$end = strpos($bcFuncSrc, 'function itemStatus(');
wpr_chk($start !== false && $end !== false && $end > $start, 'extracted tranStatus function bounds');
eval(substr($bcFuncSrc, $start, $end - $start));
wpr_chk(tranStatus(1) === 'Success', 'tranStatus(1) === Success');
wpr_chk(tranStatus(2) === 'Pending', 'tranStatus(2) === Pending');
wpr_chk(tranStatus(3) === 'Failed', 'tranStatus(3) === Failed');
wpr_chk(tranStatus(4) === 'Cancelled', 'tranStatus(4) === Cancelled');
wpr_chk(tranStatus(6) === 'Processing', 'tranStatus(6) === Processing');
wpr_chk(tranStatus(99) === 'invalid status code', 'tranStatus(99) === invalid status code');

// 2. Withdrawals.php releases deterministic rejections (4xx / pre-call) while keeping ambiguous outcomes at 6,
//    and surfaces status=6 in the pending table with step-up gated release_processing recovery.
foreach (['SAAS', 'NON-SAAS'] as $ed) {
    $base = "$root/DGV7.0-$ed";
    $wd = file_get_contents("$base/bc-admin/Withdrawals.php");
    wpr_chk($wd !== false, "$ed Withdrawals.php readable");
    wpr_chk(strpos($wd, '$release_claim_on_deterministic_failure = false;') !== false, "$ed Withdrawals.php initializes deterministic release flag");
    wpr_chk(strpos($wd, '($res_http >= 400 && $res_http < 500)') !== false, "$ed Withdrawals.php treats HTTP 4xx (such as 403) as deterministic rejection");
    wpr_chk(strpos($wd, '$res_http === 0 || $res_http >= 500') !== false, "$ed Withdrawals.php keeps HTTP 0/5xx ambiguous");
    wpr_chk(strpos($wd, 'UPDATE sas_transactions SET status=2 WHERE reference=\'$ref\' AND vendor_id=\'$admin_vid\' AND status=6 LIMIT 1') !== false, "$ed Withdrawals.php releases deterministic claim 6 -> 2");
    wpr_chk(strpos($wd, '(t.status = 2 OR t.status = 4 OR t.status = 6)') !== false, "$ed Withdrawals.php pending query includes status 6");
    wpr_chk(strpos($wd, "elseif (\$action === 'release_processing')") !== false, "$ed Withdrawals.php guards release_processing action");
    wpr_chk(strpos($wd, 'openReleaseProcessingModal') !== false && strpos($wd, 'id="releaseProcessingModal"') !== false, "$ed Withdrawals.php renders Release to Pending modal with step-up");

    $ht = file_get_contents("$base/func/history-table.php");
    wpr_chk($ht !== false, "$ed history-table.php readable");
    wpr_chk(strpos($ht, '(int)$row[\'status\'] === 6 && $is_admin') !== false, "$ed history-table.php renders admin actions for status 6");
    wpr_chk(strpos($ht, 'href="Withdrawals.php"') !== false, "$ed history-table.php links Bank Transfer status 6 rows to Withdrawals.php");

    $tx = file_get_contents("$base/bc-admin/Transactions.php");
    wpr_chk($tx !== false, "$ed Transactions.php readable");
    wpr_chk(strpos($tx, "status IN ('2','6')") !== false, "$ed Transactions.php cancel_provider_pending and recover_success support status 6");
    wpr_chk(strpos($tx, "status IN ('2','3','6')") !== false, "$ed Transactions.php recover_success supports status 6");
}

echo "PASS $checks withdrawal processing & recovery checks\n";
