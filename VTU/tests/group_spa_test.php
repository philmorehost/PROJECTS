<?php
$root = dirname(__DIR__);
$fail = 0;

function gs_chk($cond, $msg) {
    global $fail;
    if ($cond) {
        echo "[PASS] $msg\n";
    } else {
        echo "[FAIL] $msg\n";
        $fail++;
    }
}

$saas_shell = file_get_contents($root . '/DGV7.0-SAAS/func/bc-plate-app.php');
$nons_shell = file_get_contents($root . '/DGV7.0-NON-SAAS/func/bc-plate-app.php');

gs_chk($saas_shell === $nons_shell, 'bc-plate-app.php is byte-identical across SAAS and NON-SAAS');
gs_chk(strpos($saas_shell, 'function bc_app_group_quick_nav(') !== false, 'bc_app_group_quick_nav helper exists');
gs_chk(strpos($saas_shell, 'id="pkAppWrap"') !== false, 'topbar opens #pkAppWrap');
gs_chk(strpos($saas_shell, 'id="pkShellWidgets"') !== false, 'foot preserves #pkShellWidgets across SPA swaps');
gs_chk(strpos($saas_shell, 'HTTP_X_PK_PREFETCH') !== false, 'bc_app_flash skips consuming flash on prefetch');
gs_chk(strpos($saas_shell, 'normalizeTopLevelConstLet') !== false, 'SPA router normalizes top-level const/let for safe re-entry');

require_once $root . '/DGV7.0-SAAS/func/bc-plate-app.php';

$sample_pages = array(
    'pay-bills'        => array('Hub.php?g=pay-bills', 'Data.php', 'Airtime.php', 'Cable.php', 'Electric.php', 'Exam.php', 'Betting.php'),
    'wallet-transfers' => array('Hub.php?g=wallet-transfers', 'Fund.php', 'VirtualBanks.php', 'SendFund.php', 'CryptoHub.php', 'VirtualCard.php'),
    'verify-print'     => array('Hub.php?g=verify-print', 'NINCard.php', 'NINCardHistory.php', 'BVNVerification.php'),
    'tools-api'        => array('Hub.php?g=tools-api', 'Referral.php', 'BulkSMS.php', 'Pricing.php', 'APIDocs.php'),
    'history-tools'    => array('Hub.php?g=history-tools', 'Transactions.php', 'BatchTransactions.php', 'PointsHistory.php', 'NumberChecker.php'),
    'settings-help'    => array('Hub.php?g=settings-help', 'AccountSettings.php', 'SiteMap.php'),
);

foreach ($sample_pages as $gid => $targets) {
    foreach ($targets as $target) {
        $_GET = array();
        if (strpos($target, 'Hub.php?g=') === 0) {
            $_GET['g'] = substr($target, strlen('Hub.php?g='));
            $page = 'Hub.php';
        } else {
            $page = $target;
        }
        $qn = bc_app_group_quick_nav($page, array('account_type' => 'personal', 'kyb_status' => 0));
        gs_chk(is_array($qn) && ($qn['group_id'] ?? '') === $gid, "$target resolves quick_nav group '$gid'");
        gs_chk(!empty($qn['items']) && count($qn['items']) >= 2, "$target quick_nav carries group home + submenu items");
        gs_chk(($qn['active_view'] ?? '') === $target, "$target active_view highlights '$target'");

        // Render footer HTML to confirm dock + popup output for this page
        $_SERVER['PHP_SELF'] = '/web/' . $page;
        ob_start();
        bc_app_foot(array('nonav' => false));
        $foot_html = ob_get_clean();
        gs_chk(strpos($foot_html, '<div class="pk-quickdock" id="pkQuickDock">') !== false && strpos($foot_html, 'pkQuickDockBtn') !== false, "$target renders visible #pkQuickDock");
        gs_chk(strpos($foot_html, htmlspecialchars((string)$qn['label'])) !== false, "$target footer dock shows parent label '{$qn['label']}'");
    }
}

// Dashboard also provides its own center-footer quick menu
$_GET = array();
$dash_qn = bc_app_group_quick_nav('Dashboard.php', array('account_type' => 'personal', 'kyb_status' => 0));
gs_chk(is_array($dash_qn) && ($dash_qn['group_id'] ?? '') === 'dashboard', 'Dashboard.php resolves dashboard quick_nav dock');
gs_chk(($dash_qn['label'] ?? '') === 'Dashboard' && count($dash_qn['items'] ?? array()) >= 5, 'Dashboard quick_nav carries Dashboard label and section shortcuts');
$_SERVER['PHP_SELF'] = '/web/Dashboard.php';
ob_start();
bc_app_foot(array('nonav' => false));
$dash_foot = ob_get_clean();
gs_chk(strpos($dash_foot, '<div class="pk-quickdock" id="pkQuickDock">') !== false && strpos($dash_foot, 'Dashboard Menu') !== false, 'Dashboard.php renders visible #pkQuickDock and Dashboard Menu popup');

if ($fail > 0) {
    exit(1);
}
echo "All group SPA & center-footer dock checks passed.\n";
