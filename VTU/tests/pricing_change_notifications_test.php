<?php
/**
 * Parity & functional test for unified user pricing/status/deletion email
 * notifications across DGV7.0-SAAS and DGV7.0-NON-SAAS.
 */
$root = dirname(__DIR__);
$saas = $root . '/DGV7.0-SAAS';
$nonsaas = $root . '/DGV7.0-NON-SAAS';

$fails = 0;
$checks = 0;
function p_assert($label, $cond, $detail = '') {
    global $fails, $checks;
    $checks++;
    if (!$cond) {
        $fails++;
        echo "FAIL: $label" . ($detail !== '' ? " ($detail)" : '') . "\n";
    } else {
        echo "ok:   $label\n";
    }
}

// 1. Byte-identical parity on shared notification files
foreach (['func/email-design.php', 'func/bc-pricing-notifications.php', 'func/bc-product-actions.php', 'bc-admin/ajax-save-plans.php', 'bc-admin/ServiceControl.php'] as $rel) {
    $a = @file_get_contents("$saas/$rel");
    $b = @file_get_contents("$nonsaas/$rel");
    p_assert("SAAS & NON-SAAS byte-identical: $rel", $a !== false && $a === $b);
}

// 2. All requested admin pages & shared handlers in both editions include bc-pricing-notifications.php
$wiredFiles = [
    'func/bc-product-actions.php',
    'bc-admin/ajax-save-plans.php',
    'bc-admin/ServiceControl.php',
    'bc-admin/Airtime.php',
    'bc-admin/GlobalAirtime.php',
    'bc-admin/ajax-global-airtime.php',
    'bc-admin/SharedData.php',
    'bc-admin/SmeData.php',
    'bc-admin/CorporateData.php',
    'bc-admin/DirectData.php',
    'bc-admin/Cable.php',
    'bc-admin/Electric.php',
    'bc-admin/Exam.php',
    'bc-admin/Betting.php',
    'bc-admin/BulkSMS.php',
    'bc-admin/Datacard.php',
    'bc-admin/Rechargecard.php',
    'bc-admin/DataBundleCard.php',
    'bc-admin/IdentityAPI.php',
    'bc-admin/GiftCard.php',
    'bc-admin/GiftCardSetup.php',
    'bc-admin/VirtualCard.php',
    'bc-admin/ESIM.php',
    'bc-admin/CryptoHub.php',
    'bc-admin/ProductSetUp.php',
];

$updateKeyPages = [
    'bc-admin/Airtime.php',
    'bc-admin/Betting.php',
    'bc-admin/BulkSMS.php',
    'bc-admin/Cable.php',
    'bc-admin/CorporateData.php',
    'bc-admin/Datacard.php',
    'bc-admin/DirectData.php',
    'bc-admin/Electric.php',
    'bc-admin/Exam.php',
    'bc-admin/GiftCard.php',
    'bc-admin/Rechargecard.php',
    'bc-admin/SharedData.php',
    'bc-admin/SmeData.php',
];

$clearAllPages = [
    'bc-admin/Airtime.php',
    'bc-admin/BulkSMS.php',
    'bc-admin/Cable.php',
    'bc-admin/CorporateData.php',
    'bc-admin/Datacard.php',
    'bc-admin/DirectData.php',
    'bc-admin/Electric.php',
    'bc-admin/Exam.php',
    'bc-admin/Rechargecard.php',
    'bc-admin/SharedData.php',
    'bc-admin/SmeData.php',
    'bc-admin/DataBundleCard.php',
];

$actionControlPages = [
    'bc-admin/Electric.php',
    'bc-admin/Exam.php',
    'bc-admin/Betting.php',
];

foreach (['SAAS' => $saas, 'NON-SAAS' => $nonsaas] as $ed => $dir) {
    foreach ($wiredFiles as $rel) {
        $src = @file_get_contents("$dir/$rel");
        p_assert("[$ed] $rel wired to bc-pricing-notifications.php", $src !== false && strpos($src, 'bc-pricing-notifications.php') !== false);
        p_assert("[$ed] $rel has no broken legacy bc_pricing_change_email() call", $src !== false && strpos($src, 'bc_pricing_change_email(') === false);
        p_assert("[$ed] $rel has no direct bc_enqueue_mail_campaign() call", $src !== false && strpos($src, 'bc_enqueue_mail_campaign(') === false);
    }
    foreach ($updateKeyPages as $rel) {
        $src = @file_get_contents("$dir/$rel");
        p_assert("[$ed] $rel update-key notifies API status changes", $src !== false && strpos($src, 'bc_pricing_notify_api_status_change(') !== false);
    }
    foreach ($clearAllPages as $rel) {
        $src = @file_get_contents("$dir/$rel");
        p_assert("[$ed] $rel clear-all notifies deletion", $src !== false && strpos($src, 'bc_pricing_notify_deleted(') !== false);
    }
    foreach ($actionControlPages as $rel) {
        $src = @file_get_contents("$dir/$rel");
        p_assert("[$ed] $rel handles GET action enable/disable/delete", $src !== false && strpos($src, 'isset($_GET["action"])') !== false && strpos($src, 'bc_pricing_notify_status(') !== false && strpos($src, 'bc_pricing_notify_deleted(') !== false);
        p_assert("[$ed] $rel table renders enable/disable status toggle", $src !== false && strpos($src, '$action_link') !== false && strpos($src, '?action=\'.$action_link') !== false);
    }
    $examSrc = @file_get_contents("$dir/bc-admin/Exam.php");
    p_assert("[$ed] Exam.php action links include val_1", $examSrc !== false && strpos($examSrc, '&val_1=\'.urlencode($product_smart_details["val_1"])') !== false);
}

// 3. Test bc_pricing_change_email() & bc_pricing_notify_* against an in-memory stubbed mysqli/queue layer
if (!function_exists('mysqli_real_escape_string')) {
    function mysqli_real_escape_string($db, $s) { return addslashes((string)$s); }
}
if (!function_exists('mysqli_fetch_assoc')) {
    function mysqli_fetch_assoc($res) {
        if (!is_object($res) || !property_exists($res, 'rows')) return null;
        if ($res->idx >= count($res->rows)) return null;
        return $res->rows[$res->idx++];
    }
}
if (!function_exists('mysqli_num_rows')) {
    function mysqli_num_rows($res) {
        return (is_object($res) && property_exists($res, 'rows')) ? count($res->rows) : 0;
    }
}
if (!function_exists('mysqli_fetch_array')) {
    function mysqli_fetch_array($res, $mode = 0) { return mysqli_fetch_assoc($res); }
}
if (!function_exists('mysqli_query')) {
    function mysqli_query($db, $sql) {
        $GLOBALS['stub_sql'][] = $sql;
        if (stripos($sql, 'INSERT INTO sas_mail_campaigns') !== false) {
            $GLOBALS['stub_campaigns'][] = $sql;
            return true;
        }
        if (stripos($sql, 'INSERT INTO sas_mail_queue_items') !== false) {
            $GLOBALS['stub_queue_items'][] = $sql;
            return true;
        }
        if (stripos($sql, 'FROM sas_users') !== false) {
            $rows = [];
            if (stripos($sql, 'account_level IN (1,2)') !== false) {
                $rows[] = ['email' => 'personal@example.com', 'firstname' => 'Ada', 'lastname' => 'Obi', 'username' => 'ada1', 'account_level' => 1, 'phone_number' => '0801', 'balance' => '100', 'home_address' => 'Lagos'];
            } elseif (stripos($sql, 'account_level IN (3)') !== false) {
                $rows[] = ['email' => 'biz@example.com', 'firstname' => '', 'lastname' => 'Ltd', 'username' => 'bizco', 'account_level' => 3, 'phone_number' => '0802', 'balance' => '500', 'home_address' => 'Abuja'];
            } else {
                $rows[] = ['email' => 'personal@example.com', 'firstname' => 'Ada', 'lastname' => 'Obi', 'username' => 'ada1', 'account_level' => 1, 'phone_number' => '0801', 'balance' => '100', 'home_address' => 'Lagos'];
                $rows[] = ['email' => 'biz@example.com', 'firstname' => '', 'lastname' => 'Ltd', 'username' => 'bizco', 'account_level' => 3, 'phone_number' => '0802', 'balance' => '500', 'home_address' => 'Abuja'];
            }
            return (object)['rows' => $rows, 'idx' => 0];
        }
        if (stripos($sql, 'FROM sas_site_details') !== false) {
            return (object)['rows' => [['site_title' => 'Test VTU']], 'idx' => 0];
        }
        if (stripos($sql, 'FROM sas_vendors') !== false) {
            return (object)['rows' => [['website_url' => 'testvtu.example.com']], 'idx' => 0];
        }
        if (stripos($sql, 'FROM sas_products') !== false) {
            return (object)['rows' => [['id' => 10, 'product_name' => 'mtn']], 'idx' => 0];
        }
        if (stripos($sql, 'FROM sas_smart_parameter_values') !== false) {
            $rows = $GLOBALS['stub_param_rows']['smart'] ?? [];
            return (object)['rows' => $rows, 'idx' => 0];
        }
        if (stripos($sql, 'FROM sas_api_parameter_values') !== false) {
            $rows = $GLOBALS['stub_param_rows']['api'] ?? [];
            return (object)['rows' => $rows, 'idx' => 0];
        }
        return (object)['rows' => [], 'idx' => 0];
    }
}

$GLOBALS['stub_campaigns'] = [];
$GLOBALS['stub_queue_items'] = [];
if (!function_exists('bc_is_demo_mode')) {
    function bc_is_demo_mode($db = null) { return false; }
}
if (!function_exists('toDecimal')) {
    function toDecimal($n, $d = 2) { return number_format((float)$n, (int)$d); }
}
if (!function_exists('mysqli_error')) {
    function mysqli_error($db) { return ''; }
}
if (!function_exists('mysqli_insert_id')) {
    function mysqli_insert_id($db) { return count($GLOBALS['stub_campaigns']); }
}
if (!function_exists('mysqli_prepare')) {
    function mysqli_prepare($db, $sql) {
        return (object)['sql' => $sql, 'params' => []];
    }
}
if (!function_exists('mysqli_stmt_bind_param')) {
    function mysqli_stmt_bind_param($stmt, $types, &...$vars) {
        $stmt->params = $vars;
        return true;
    }
}
if (!function_exists('mysqli_stmt_execute')) {
    function mysqli_stmt_execute($stmt) {
        if (stripos($stmt->sql, 'INSERT INTO sas_mail_campaigns') !== false) {
            $GLOBALS['stub_campaigns'][] = $stmt->params;
        } elseif (stripos($stmt->sql, 'INSERT INTO sas_mail_queue_items') !== false) {
            $GLOBALS['stub_queue_items'][] = $stmt->params;
        }
        return true;
    }
}
if (!function_exists('mysqli_stmt_close')) {
    function mysqli_stmt_close($stmt) { return true; }
}

require_once $saas . '/func/email-design.php';
require_once $saas . '/func/bc-pricing-notifications.php';

// Test rich pricing email
$em1 = bc_pricing_change_email([
    'service' => 'SME Data',
    'action' => 'price',
    'changes' => [
        ['label' => 'MTN 1GB (Personal)', 'old' => '₦300.00', 'new' => '₦260.00', 'favorable' => true],
        ['label' => 'MTN 2GB (Business)', 'old' => '₦500.00', 'new' => '₦550.00', 'favorable' => false],
    ],
    'site_name' => 'Test VTU',
    'cta_url' => 'https://testvtu.example.com/web/SmeData.php',
]);
p_assert('bc_pricing_change_email rich price subject non-empty', strpos($em1['subject'], 'Pricing') !== false);
p_assert('bc_pricing_change_email rich price single-line body', strpos($em1['body'], "\n") === false);
p_assert('bc_pricing_change_email forbids flex/gradient', stripos($em1['body'], 'display:flex') === false && stripos($em1['body'], 'linear-gradient') === false);
p_assert('bc_pricing_change_email contains old & new prices', strpos($em1['body'], '₦300.00') !== false && strpos($em1['body'], '₦260.00') !== false);
p_assert('pricing email uses full-width fluid tables', substr_count($em1['body'], 'width="100%"') >= 3 && strpos($em1['body'], 'max-width:100%') !== false);
p_assert('pricing email renders stacked cards instead of a narrow three-column grid', strpos($em1['body'], 'Updated Rates') !== false && strpos($em1['body'], 'Previous rate') !== false && strpos($em1['body'], 'New rate') !== false && strpos($em1['body'], 'Item / Tier') === false);
p_assert('pricing email permits wrapping on narrow screens', strpos($em1['body'], 'white-space:nowrap') === false && strpos($em1['body'], 'word-break:break-word') !== false);
p_assert('price changes state direction clearly', strpos($em1['body'], 'Lower price') !== false && strpos($em1['body'], 'Higher price') !== false);

$emPercent = bc_pricing_change_email([
    'service' => 'Airtime',
    'action' => 'price',
    'changes' => [
        ['label' => 'MTN Airtime', 'old' => '2%', 'new' => '3%', 'favorable' => true],
    ],
    'cta_url' => 'https://testvtu.example.com/web/Airtime.php',
]);
p_assert('discount changes describe discount direction', strpos($emPercent['body'], 'Higher discount') !== false && strpos($emPercent['body'], '2%') !== false && strpos($emPercent['body'], '3%') !== false);
p_assert('pricing cards keep a single full-width action button', substr_count($emPercent['body'], 'View Live Pricing') === 1);

// Test status & deleted emails
$emStatus = bc_pricing_change_email(['service' => 'MTN Direct Data', 'action' => 'disabled']);
p_assert('bc_pricing_change_email status disabled subject', strpos($emStatus['subject'], 'Temporarily Unavailable') !== false);
p_assert('bc_pricing_change_email status single-line', strpos($emStatus['body'], "\n") === false);

$emDel = bc_pricing_change_email(['service' => 'MTN 500MB', 'action' => 'deleted']);
p_assert('bc_pricing_change_email deleted subject', strpos($emDel['subject'], 'Removed') !== false);
p_assert('bc_pricing_change_email deleted single-line', strpos($emDel['body'], "\n") === false);

// Test legacy positional signature compatibility
$emLegacy = bc_pricing_change_email('Airtime', 'price', 'MTN Airtime Discount', '2%', '3%', true, 'Test VTU');
p_assert('bc_pricing_change_email legacy positional args works', strpos($emLegacy['body'], '2%') !== false && strpos($emLegacy['body'], '3%') !== false);

// Test snapshot & diff: 0 changes -> 0 campaigns
$db = new stdClass();
$GLOBALS['stub_campaigns'] = [];
$GLOBALS['stub_queue_items'] = [];
$GLOBALS['stub_param_rows'] = [
    'smart' => [['api_id' => 1, 'product_id' => 10, 'val_1' => '1gb', 'val_2' => '300', 'val_4' => 'MTN 1GB']],
    'api'   => [['api_id' => 1, 'product_id' => 10, 'val_1' => '1gb', 'val_2' => '280', 'val_4' => 'MTN 1GB']],
];
$snapBefore = bc_pricing_snapshot_params($db, 1, [1], [10], 'plan_price');
bc_pricing_diff_and_notify($db, 1, 'sme-data', $snapBefore, [1], [10], 'plan_price');
p_assert('No-op price save sends 0 campaigns', count($GLOBALS['stub_campaigns']) === 0);

// Test Personal-only price drop -> enqueues campaign & greets {firstname}
$GLOBALS['stub_param_rows']['smart'][0]['val_2'] = '250';
$sent1 = bc_pricing_diff_and_notify($db, 1, 'sme-data', $snapBefore, [1], [10], 'plan_price');
p_assert('Personal-only price drop enqueues 1 campaign', count($GLOBALS['stub_campaigns']) === 1 && $sent1 === 2);
p_assert('Personal-only campaign queues active recipients', count($GLOBALS['stub_queue_items']) === 1 && strpos($GLOBALS['stub_queue_items'][0], 'personal@example.com') !== false && strpos($GLOBALS['stub_queue_items'][0], 'NGN 250.00') !== false);
p_assert('Personal-only campaign body greets Ada', strpos($GLOBALS['stub_queue_items'][0], 'Hello Ada,') !== false);

// Test Business-only change -> enqueues campaign & applies username fallback when firstname empty
$GLOBALS['stub_campaigns'] = [];
$GLOBALS['stub_queue_items'] = [];
$snapBefore2 = bc_pricing_snapshot_params($db, 1, [1], [10], 'plan_price');
$GLOBALS['stub_param_rows']['api'][0]['val_2'] = '270';
bc_pricing_diff_and_notify($db, 1, 'sme-data', $snapBefore2, [1], [10], 'plan_price');
p_assert('Business-only price drop targets Business recipient with username fallback', count($GLOBALS['stub_queue_items']) === 1 && strpos($GLOBALS['stub_queue_items'][0], 'biz@example.com') !== false && strpos($GLOBALS['stub_queue_items'][0], 'Hello bizco,') !== false);

// Test status & delete notifications
$GLOBALS['stub_campaigns'] = [];
$GLOBALS['stub_queue_items'] = [];
bc_pricing_notify_status($db, 1, 'cable', 'Cable TV (DSTV)', false);
bc_pricing_notify_deleted($db, 1, 'datacard', 'Print Data Card — MTN 1GB');
p_assert('Status + delete notifications each enqueue campaign', count($GLOBALS['stub_campaigns']) === 2 && count($GLOBALS['stub_queue_items']) === 2);
p_assert('Status subject mentions Unavailable', stripos($GLOBALS['stub_campaigns'][0], 'Unavailable') !== false);
p_assert('Deleted subject mentions Removed', stripos($GLOBALS['stub_campaigns'][1], 'Removed') !== false);

// Test status-only diff inside bc_pricing_diff_and_notify() (e.g. Edit Plan status toggle)
$GLOBALS['stub_campaigns'] = [];
$GLOBALS['stub_queue_items'] = [];
$GLOBALS['stub_param_rows'] = [
    'smart' => [['api_id' => 1, 'product_id' => 10, 'val_1' => '1gb', 'val_2' => '300', 'val_4' => 'MTN 1GB', 'status' => 1]],
    'api'   => [['api_id' => 1, 'product_id' => 10, 'val_1' => '1gb', 'val_2' => '280', 'val_4' => 'MTN 1GB', 'status' => 1]],
];
$snapBeforeStatus = bc_pricing_snapshot_params($db, 1, [1], [10], 'plan_price');
$GLOBALS['stub_param_rows']['smart'][0]['status'] = 0;
$GLOBALS['stub_param_rows']['api'][0]['status'] = 0;
$sentDisabled = bc_pricing_diff_and_notify($db, 1, 'cg-data', $snapBeforeStatus, [1], [10], 'plan_price');
p_assert('Status-only disable in diff_and_notify sends 1 status campaign', count($GLOBALS['stub_campaigns']) === 1 && $sentDisabled === 2 && stripos($GLOBALS['stub_campaigns'][0], 'Unavailable') !== false);

$GLOBALS['stub_campaigns'] = [];
$GLOBALS['stub_queue_items'] = [];
$snapBeforeReenable = bc_pricing_snapshot_params($db, 1, [1], [10], 'plan_price');
$GLOBALS['stub_param_rows']['smart'][0]['status'] = 1;
$GLOBALS['stub_param_rows']['api'][0]['status'] = 1;
$sentEnabled = bc_pricing_diff_and_notify($db, 1, 'cg-data', $snapBeforeReenable, [1], [10], 'plan_price');
p_assert('Status-only re-enable in diff_and_notify sends 1 available campaign', count($GLOBALS['stub_campaigns']) === 1 && $sentEnabled === 2 && stripos($GLOBALS['stub_campaigns'][0], 'Available') !== false);

// Test API gateway status toggle helper
$GLOBALS['stub_campaigns'] = [];
$GLOBALS['stub_queue_items'] = [];
$noChangeApi = bc_pricing_notify_api_status_change($db, 1, 'airtime', 'vtpass.com', 1, 1);
$offApi = bc_pricing_notify_api_status_change($db, 1, 'airtime', 'vtpass.com', 1, 0);
$onApi = bc_pricing_notify_api_status_change($db, 1, 'airtime', 'vtpass.com', 0, 1);
p_assert('API status helper notifies only when status flips', $noChangeApi === 0 && $offApi === 2 && $onApi === 2 && count($GLOBALS['stub_campaigns']) === 2);

echo "\nSUMMARY: checks=$checks fails=$fails\n";
exit($fails > 0 ? 1 : 0);
