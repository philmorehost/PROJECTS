<?php
$root = dirname(__DIR__);
$fail = 0;

function ph_chk($cond, $msg) {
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

ph_chk($saas_shell === $nons_shell, 'bc-plate-app.php is byte-identical across SAAS and NON-SAAS');
ph_chk(strpos($saas_shell, '.pk-quickdock') !== false && strpos($saas_shell, '.pk-quickpop') !== false, 'bc-plate-app.php defines center footer dock and popup CSS');
ph_chk(strpos($saas_shell, 'id="pkQuickDockBtn"') !== false && strpos($saas_shell, 'id="pkQuickPop"') !== false, 'bc-plate-app.php renders quick dock trigger and popup');
ph_chk(strpos($saas_shell, "pop.addEventListener('click'") === false, 'bc-plate-app.php does not trap clicks inside #pkQuickPop (allows SPA delegation)');
ph_chk(strpos($saas_shell, 'id="pkAppTopTitle"') !== false && strpos($saas_shell, 'id="pkAppTopCrumb"') !== false, 'bc-plate-app.php topbar exposes dynamic title/crumb hooks');
ph_chk(strpos($saas_shell, '@media print') !== false, 'bc-plate-app.php hides shell chrome during print');

foreach (array('DGV7.0-SAAS', 'DGV7.0-NON-SAAS') as $ed) {
    foreach (array('DataBundleCard.php', 'DataBundleCardHistory.php', 'ViewDataBundleCard.php') as $standalone) {
        ph_chk(is_file($root . '/' . $ed . '/web/' . $standalone), "$ed keeps standalone page web/$standalone");
    }

    $ph = file_get_contents($root . '/' . $ed . '/web/PrintHub.php');
    ph_chk(strpos($ph, 'pk-matrix') !== false, "$ed PrintHub.php keeps pk-matrix landing cards");
    ph_chk(strpos($ph, 'data-pk-spa-root="printhub"') !== false, "$ed PrintHub.php provides SPA root container");
    ph_chk(strpos($ph, 'data-pk-panel="hub"') !== false && strpos($ph, 'data-pk-panel="history"') !== false && strpos($ph, 'data-pk-panel="batch"') !== false, "$ed PrintHub.php renders hub, history, and batch panels");
    ph_chk(strpos($ph, 'data-pk-ph-form="buy"') !== false && strpos($ph, 'data-pk-ph-form="ussd"') !== false, "$ed PrintHub.php renders AJAX buy and USSD activation forms");
    ph_chk(strpos($ph, "isset(\$_GET['ajax_batch'])") !== false, "$ed PrintHub.php exposes ajax_batch endpoint");
    ph_chk(strpos($ph, "'quick_nav'") !== false && strpos($ph, "'label'       => 'PrintHub'") !== false, "$ed PrintHub.php enables PrintHub center footer dock");
}

$saas_ph = file_get_contents($root . '/DGV7.0-SAAS/web/PrintHub.php');
$nons_ph = file_get_contents($root . '/DGV7.0-NON-SAAS/web/PrintHub.php');
ph_chk(strpos($saas_ph, 'business_name') !== false && strpos($saas_ph, 'display_price') !== false, 'SAAS PrintHub.php uses business_name and display_price');
ph_chk(strpos($nons_ph, 'brand_name') !== false && strpos($nons_ph, 'custom_price') !== false, 'NON-SAAS PrintHub.php uses brand_name and custom_price');
ph_chk(strpos($nons_ph, 'ussd_access') === false, 'NON-SAAS PrintHub.php does not query SAAS-only ussd_access column');

if ($fail > 0) {
    exit(1);
}
echo "All PrintHub SPA checks passed.\n";
