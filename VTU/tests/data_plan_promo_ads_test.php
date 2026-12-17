<?php
/**
 * Regression test for Data Plan Promo Ads across DGV7.0-SAAS and DGV7.0-NON-SAAS:
 * - Schema migration & per-connection ensure_schema
 * - Plan catalog lookup & saving/editing/toggling/deleting data plan promos
 * - Validity window enforcement (active, scheduled, expired)
 * - Target account level filtering (all, smart=1/2, api=3)
 * - Non-destructive price resolution (base prices remain intact; auto-reverts on pause/expiry/delete)
 * - Modal & email deep-linking + admin badge rendering
 * - Source wiring verification across both editions
 */

if (!defined('MYSQLI_ASSOC')) define('MYSQLI_ASSOC', 1);
if (!class_exists('mysqli')) {
    class mysqli {}
}

if (!function_exists('mb_substr')) {
    function mb_substr($s, $start, $length = null) {
        return $length === null ? substr((string)$s, $start) : substr((string)$s, $start, $length);
    }
}

$GLOBALS['mock_vendor_options'] = [];
function getVendorOption($vendor_id, $key, $default = '') {
    return $GLOBALS['mock_vendor_options'][(int)$vendor_id][$key] ?? $default;
}
function setVendorOption($vendor_id, $key, $val) {
    $GLOBALS['mock_vendor_options'][(int)$vendor_id][$key] = (string)$val;
    return true;
}
function isServiceEnabled($svc, $vendor_id) {
    return true;
}

class PromoMockResult {
    public $rows;
    public $idx = 0;
    public function __construct(array $rows) { $this->rows = array_values($rows); }
}

class PromoMockConn extends mysqli {
    public $tables = [
        'sas_promo_ads' => [],
        'sas_promo_ad_settings' => [],
        'sas_service_control' => [],
        'sas_apis' => [],
        'sas_products' => [],
        'sas_sme_data_status' => [],
        'sas_cg_data_status' => [],
        'sas_dd_data_status' => [],
        'sas_shared_data_status' => [],
        'sas_smart_parameter_values' => [],
        'sas_api_parameter_values' => [],
    ];
    public $columns = [
        'sas_promo_ads' => [
            'id', 'vendor_id', 'title', 'color_theme', 'top_headline', 'badge_label',
            'hero_value', 'sub_value', 'tagline', 'cta_text', 'target_service',
            'is_active', 'ai_generated', 'created_at', 'updated_at'
        ],
    ];
    public $indexes = [
        'sas_promo_ads' => ['PRIMARY', 'idx_vendor_active'],
    ];
    public $nextId = 10;
    public $lastInsertId = 0;
    public $lastAffected = 0;
}

if (!function_exists('mysqli_real_escape_string')) {
    function mysqli_real_escape_string($db, $s) {
        return addslashes((string)$s);
    }
}
if (!function_exists('mysqli_insert_id')) {
    function mysqli_insert_id($db) {
        return ($db instanceof PromoMockConn) ? (int)$db->lastInsertId : 0;
    }
}
if (!function_exists('mysqli_affected_rows')) {
    function mysqli_affected_rows($db) {
        return ($db instanceof PromoMockConn) ? (int)$db->lastAffected : 0;
    }
}
if (!function_exists('mysqli_num_rows')) {
    function mysqli_num_rows($res) {
        return ($res instanceof PromoMockResult) ? count($res->rows) : 0;
    }
}
if (!function_exists('mysqli_fetch_assoc')) {
    function mysqli_fetch_assoc($res) {
        if (!($res instanceof PromoMockResult)) return null;
        if ($res->idx >= count($res->rows)) return null;
        return $res->rows[$res->idx++];
    }
}
if (!function_exists('mysqli_fetch_array')) {
    function mysqli_fetch_array($res) {
        return mysqli_fetch_assoc($res);
    }
}

function promo_test_parse_kv_pairs($str) {
    $out = [];
    if (preg_match_all("/`?([a-zA-Z0-9_]+)`?\s*=\s*(NULL|'((?:\\\\'|[^'])*)'|([0-9.\-]+))/i", $str, $m, PREG_SET_ORDER)) {
        foreach ($m as $hit) {
            $col = $hit[1];
            if (strtoupper($hit[2]) === 'NULL') {
                $out[$col] = null;
            } elseif (isset($hit[3]) && $hit[2][0] === "'") {
                $out[$col] = stripcslashes($hit[3]);
            } else {
                $out[$col] = $hit[4] ?? $hit[2];
            }
        }
    }
    return $out;
}

function promo_test_parse_sql_values($str) {
    $vals = [];
    $len = strlen($str);
    $i = 0;
    while ($i < $len) {
        while ($i < $len && ($str[$i] === ' ' || $str[$i] === ',' || $str[$i] === "\n" || $str[$i] === "\r" || $str[$i] === "\t")) $i++;
        if ($i >= $len) break;
        if ($str[$i] === "'") {
            $i++;
            $buf = '';
            while ($i < $len) {
                if ($str[$i] === '\\' && $i + 1 < $len) {
                    $buf .= $str[$i + 1];
                    $i += 2;
                    continue;
                }
                if ($str[$i] === "'") {
                    $i++;
                    break;
                }
                $buf .= $str[$i++];
            }
            $vals[] = $buf;
        } else {
            $buf = '';
            while ($i < $len && $str[$i] !== ',') {
                $buf .= $str[$i++];
            }
            $trim = trim($buf);
            if (strcasecmp($trim, 'NULL') === 0) {
                $vals[] = null;
            } else {
                $vals[] = $trim;
            }
        }
    }
    return $vals;
}

if (!function_exists('mysqli_query')) {
    function mysqli_query($db, $sql) {
        if (!($db instanceof PromoMockConn)) return false;
        $trim = trim((string)$sql);
        $db->lastAffected = 0;

        if (preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`?([a-zA-Z0-9_]+)`?/i', $trim, $m)) {
            $tbl = $m[1];
            if (!isset($db->tables[$tbl])) $db->tables[$tbl] = [];
            return true;
        }

        if (preg_match('/^SHOW\s+COLUMNS\s+FROM\s+`?([a-zA-Z0-9_]+)`?(?:\s+LIKE\s+\'([^\']+)\')?/i', $trim, $m)) {
            $tbl = $m[1];
            $cols = $db->columns[$tbl] ?? [];
            if (!empty($m[2])) {
                $exists = in_array($m[2], $cols, true);
                return new PromoMockResult($exists ? [['Field' => $m[2]]] : []);
            }
            $rows = [];
            foreach ($cols as $c) $rows[] = ['Field' => $c];
            return new PromoMockResult($rows);
        }

        if (preg_match('/^SHOW\s+INDEX\s+FROM\s+`?([a-zA-Z0-9_]+)`?\s+WHERE\s+Key_name\s*=\s*\'([^\']+)\'/i', $trim, $m)) {
            $tbl = $m[1];
            $idx = $m[2];
            $exists = in_array($idx, $db->indexes[$tbl] ?? [], true);
            return new PromoMockResult($exists ? [['Key_name' => $idx]] : []);
        }

        if (preg_match('/^ALTER\s+TABLE\s+`?([a-zA-Z0-9_]+)`?\s+ADD\s+COLUMN\s+`?([a-zA-Z0-9_]+)`?/i', $trim, $m)) {
            $tbl = $m[1];
            $col = $m[2];
            if (!in_array($col, $db->columns[$tbl] ?? [], true)) {
                $db->columns[$tbl][] = $col;
                foreach ($db->tables[$tbl] as &$r) {
                    if (!array_key_exists($col, $r)) $r[$col] = null;
                }
            }
            return true;
        }

        if (preg_match('/^ALTER\s+TABLE\s+`?([a-zA-Z0-9_]+)`?\s+ADD\s+INDEX\s+`?([a-zA-Z0-9_]+)`?/i', $trim, $m)) {
            $tbl = $m[1];
            $idx = $m[2];
            if (!in_array($idx, $db->indexes[$tbl] ?? [], true)) {
                $db->indexes[$tbl][] = $idx;
            }
            return true;
        }

        if (preg_match('/^INSERT\s+INTO\s+`?([a-zA-Z0-9_]+)`?\s*\(([^)]+)\)\s*VALUES\s*\((.+)\)\s*(ON\s+DUPLICATE\s+KEY\s+UPDATE\s+.+)?$/is', $trim, $m)) {
            $tbl = $m[1];
            $cols = array_map(function($c) { return trim($c, " `\t\n\r"); }, explode(',', $m[2]));
            $vals = promo_test_parse_sql_values($m[3]);
            $row = [];
            foreach ($cols as $idx => $c) {
                $row[$c] = $vals[$idx] ?? null;
            }
            if (!empty($m[4]) && $tbl === 'sas_promo_ad_settings') {
                foreach ($db->tables[$tbl] as $k => $existing) {
                    if ((int)$existing['vendor_id'] === (int)$row['vendor_id']) {
                        $db->tables[$tbl][$k] = array_merge($existing, $row);
                        $db->lastAffected = 1;
                        return true;
                    }
                }
            }
            if (!isset($row['id']) && $tbl === 'sas_promo_ads') {
                $db->nextId++;
                $row['id'] = $db->nextId;
                $db->lastInsertId = $row['id'];
            }
            if (!isset($row['created_at'])) $row['created_at'] = '2026-11-18 10:00:00';
            if (!isset($row['updated_at'])) $row['updated_at'] = '2026-11-18 10:00:00';
            $db->tables[$tbl][] = $row;
            $db->lastAffected = 1;
            return true;
        }

        if (preg_match('/^UPDATE\s+`?([a-zA-Z0-9_]+)`?\s+SET\s+(.+?)\s+WHERE\s+(.+)$/is', $trim, $m)) {
            $tbl = $m[1];
            $setVals = promo_test_parse_kv_pairs($m[2]);
            $whereVals = promo_test_parse_kv_pairs($m[3]);
            foreach ($db->tables[$tbl] as &$r) {
                $ok = true;
                foreach ($whereVals as $wk => $wv) {
                    if ((string)($r[$wk] ?? '') !== (string)$wv) { $ok = false; break; }
                }
                if ($ok) {
                    foreach ($setVals as $sk => $sv) $r[$sk] = $sv;
                    $db->lastAffected++;
                }
            }
            return true;
        }

        if (preg_match('/^DELETE\s+FROM\s+`?([a-zA-Z0-9_]+)`?\s+WHERE\s+(.+)$/is', $trim, $m)) {
            $tbl = $m[1];
            $whereVals = promo_test_parse_kv_pairs($m[2]);
            $kept = [];
            foreach ($db->tables[$tbl] as $r) {
                $ok = true;
                foreach ($whereVals as $wk => $wv) {
                    if ((string)($r[$wk] ?? '') !== (string)$wv) { $ok = false; break; }
                }
                if ($ok) $db->lastAffected++;
                else $kept[] = $r;
            }
            $db->tables[$tbl] = $kept;
            return true;
        }

        if (stripos($trim, 'FROM sas_smart_parameter_values v') !== false) {
            $vid = 1;
            $dtype = '';
            if (preg_match("/v\.vendor_id\s*=\s*'(\d+)'/", $trim, $vm)) $vid = (int)$vm[1];
            if (preg_match("/a\.api_type\s*=\s*'([^']+)'/", $trim, $dm)) $dtype = $dm[1];
            $stMap = [
                'sme-data' => 'sas_sme_data_status',
                'cg-data' => 'sas_cg_data_status',
                'dd-data' => 'sas_dd_data_status',
                'shared-data' => 'sas_shared_data_status',
            ];
            $stTbl = $stMap[$dtype] ?? '';
            $rows = [];
            foreach ($db->tables['sas_smart_parameter_values'] as $s) {
                if ((int)$s['vendor_id'] !== $vid || (int)$s['status'] !== 1 || (float)$s['val_2'] <= 0) continue;
                $prod = null;
                foreach ($db->tables['sas_products'] as $p) {
                    if ((int)$p['id'] === (int)$s['product_id'] && (int)$p['vendor_id'] === $vid && (int)$p['status'] === 1) { $prod = $p; break; }
                }
                $api = null;
                foreach ($db->tables['sas_apis'] as $a) {
                    if ((int)$a['id'] === (int)$s['api_id'] && (int)$a['vendor_id'] === $vid && (int)$a['status'] === 1 && ($dtype === '' || $a['api_type'] === $dtype)) { $api = $a; break; }
                }
                if (!$prod || !$api) continue;
                if ($stTbl !== '') {
                    $stOk = false;
                    foreach ($db->tables[$stTbl] as $st) {
                        if ((int)$st['vendor_id'] === $vid && strtolower($st['product_name']) === strtolower($prod['product_name']) && (int)$st['api_id'] === (int)$s['api_id'] && (int)$st['status'] === 1) {
                            $stOk = true; break;
                        }
                    }
                    if (!$stOk) continue;
                }
                $apiPrice = $s['val_2'];
                foreach ($db->tables['sas_api_parameter_values'] as $ap) {
                    if ((int)$ap['vendor_id'] === $vid && (int)$ap['api_id'] === (int)$s['api_id'] && (int)$ap['product_id'] === (int)$s['product_id'] && (string)$ap['val_1'] === (string)$s['val_1']) {
                        $apiPrice = $ap['val_2'];
                        break;
                    }
                }
                $rows[] = [
                    'api_id' => $s['api_id'],
                    'product_id' => $s['product_id'],
                    'val_1' => $s['val_1'],
                    'smart_price' => $s['val_2'],
                    'days' => $s['val_3'],
                    'plan_name' => $s['val_4'],
                    'api_price' => $apiPrice,
                    'network' => strtolower($prod['product_name']),
                    'data_type' => $api['api_type'],
                ];
            }
            return new PromoMockResult($rows);
        }

        if (preg_match('/^SELECT\s+.+?\s+FROM\s+`?([a-zA-Z0-9_]+)`?/i', $trim, $m)) {
            $tbl = $m[1];
            $rows = $db->tables[$tbl] ?? [];
            $wherePart = '';
            if (preg_match('/WHERE\s+(.+?)(?:\s+ORDER\s+BY|\s+LIMIT|$)/is', $trim, $wm)) {
                $wherePart = $wm[1];
            }
            $kv = promo_test_parse_kv_pairs($wherePart);
            $filtered = [];
            foreach ($rows as $r) {
                $ok = true;
                foreach ($kv as $k => $v) {
                    if ((string)($r[$k] ?? '') !== (string)$v) { $ok = false; break; }
                }
                if ($ok) $filtered[] = $r;
            }
            if (stripos($trim, 'ORDER BY id DESC') !== false) {
                usort($filtered, function($a, $b) { return (int)$b['id'] <=> (int)$a['id']; });
            }
            if (preg_match('/LIMIT\s+(\d+)/i', $trim, $lm)) {
                $filtered = array_slice($filtered, 0, (int)$lm[1]);
            }
            return new PromoMockResult($filtered);
        }

        return true;
    }
}

$passed = 0;
$failed = 0;
function ok($cond, $label) {
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        echo "FAIL: $label\n";
    }
}

require_once __DIR__ . '/../DGV7.0-SAAS/func/bc-promo-ads.php';

$db = new PromoMockConn();
$vid = 1;
$db->tables['sas_apis'] = [
    ['id' => 11, 'vendor_id' => $vid, 'api_type' => 'sme-data', 'status' => 1],
    ['id' => 12, 'vendor_id' => $vid, 'api_type' => 'cg-data', 'status' => 1],
];
$db->tables['sas_products'] = [
    ['id' => 21, 'vendor_id' => $vid, 'product_name' => 'mtn', 'status' => 1],
    ['id' => 22, 'vendor_id' => $vid, 'product_name' => 'airtel', 'status' => 1],
];
$db->tables['sas_sme_data_status'] = [
    ['vendor_id' => $vid, 'product_name' => 'mtn', 'api_id' => 11, 'status' => 1],
];
$db->tables['sas_cg_data_status'] = [
    ['vendor_id' => $vid, 'product_name' => 'airtel', 'api_id' => 12, 'status' => 1],
];
$db->tables['sas_smart_parameter_values'] = [
    ['vendor_id' => $vid, 'api_id' => 11, 'product_id' => 21, 'val_1' => '1gb_sme', 'val_2' => '320', 'val_3' => '30', 'val_4' => 'MTN 1GB SME', 'status' => 1],
    ['vendor_id' => $vid, 'api_id' => 12, 'product_id' => 22, 'val_1' => '2gb_cg', 'val_2' => '640', 'val_3' => '30', 'val_4' => 'Airtel 2GB CG', 'status' => 1],
];
$db->tables['sas_api_parameter_values'] = [
    ['vendor_id' => $vid, 'api_id' => 11, 'product_id' => 21, 'val_1' => '1gb_sme', 'val_2' => '305', 'val_3' => '30', 'val_4' => 'MTN 1GB SME', 'status' => 1],
    ['vendor_id' => $vid, 'api_id' => 12, 'product_id' => 22, 'val_1' => '2gb_cg', 'val_2' => '615', 'val_3' => '30', 'val_4' => 'Airtel 2GB CG', 'status' => 1],
];

// 1. Schema migration adds all 11 data-promo columns & index on db1 and db2 separately
bc_promo_ads_ensure_schema($db);
foreach ([
    'is_data_promo', 'promo_data_type', 'promo_network', 'promo_api_id',
    'promo_product_id', 'promo_plan_code', 'promo_plan_label', 'promo_price',
    'promo_target_levels', 'promo_starts_at', 'promo_expires_at'
] as $col) {
    ok(in_array($col, $db->columns['sas_promo_ads'], true), "Schema added column $col");
}
ok(in_array('idx_vendor_data_promo', $db->indexes['sas_promo_ads'], true), "Schema added idx_vendor_data_promo");

$db2 = new PromoMockConn();
bc_promo_ads_ensure_schema($db2);
ok(in_array('promo_price', $db2->columns['sas_promo_ads'], true), "Schema migration runs independently per mysqli connection");

// 2. Plan catalog lookup
$plans = bc_promo_get_available_data_plans($db, $vid);
ok(count($plans) === 2, "Available data plans fetched (2)");
ok($plans[0]['plan_code'] === '1gb_sme' && $plans[0]['smart_price'] == 320.0 && $plans[0]['api_price'] == 305.0, "Plan catalog carries both Personal and Business prices");

// 3. Save a currently-valid Data Plan Promo targeting smart accounts only
$now = time();
$id1 = bc_promo_ads_save($db, $vid, [
    'title' => 'MTN 1GB Flash Deal',
    'color_theme' => 'green',
    'top_headline' => 'MTN 1GB PROMO!',
    'badge_label' => 'LIMITED TIME OFFER',
    'hero_value' => '₦220',
    'sub_value' => 'WAS ₦320',
    'tagline' => '1GB SME Data Valid 30 Days',
    'cta_text' => 'Grab Deal',
    'target_service' => 'Data.php',
    'is_active' => 1,
    'is_data_promo' => 1,
    'promo_data_type' => 'sme-data',
    'promo_network' => 'mtn',
    'promo_api_id' => 11,
    'promo_product_id' => 21,
    'promo_plan_code' => '1gb_sme',
    'promo_plan_label' => 'MTN 1GB SME',
    'promo_price' => 220,
    'promo_target_levels' => 'smart',
    'promo_starts_at' => date('Y-m-d H:i:s', $now - 3600),
    'promo_expires_at' => date('Y-m-d H:i:s', $now + 3600),
]);
ok($id1 > 0, "Saved Data Plan Promo #$id1");

// Resolve for Personal level 1 & 2 -> promo applies! Business level 3 -> regular price!
$r_lvl1 = bc_promo_resolve_data_plan_price($db, $vid, 'sme-data', 'mtn', '1gb_sme', 320.0, 1, 11);
$r_lvl2 = bc_promo_resolve_data_plan_price($db, $vid, 'sme-data', 'mtn', '1gb_sme', 320.0, 2, 11);
$r_lvl3 = bc_promo_resolve_data_plan_price($db, $vid, 'sme-data', 'mtn', '1gb_sme', 305.0, 3, 11);
ok($r_lvl1['is_promo'] === true && $r_lvl1['effective_price'] === 220.0 && $r_lvl1['original_price'] === 320.0, "Level 1 gets promo price 220");
ok($r_lvl2['is_promo'] === true && $r_lvl2['effective_price'] === 220.0, "Level 2 gets promo price 220");
ok($r_lvl3['is_promo'] === false && $r_lvl3['effective_price'] === 305.0, "Level 3 excluded when promo_target_levels=smart");

// Regular DB table prices remain completely untouched
ok($db->tables['sas_smart_parameter_values'][0]['val_2'] === '320', "sas_smart_parameter_values.val_2 untouched");
ok($db->tables['sas_api_parameter_values'][0]['val_2'] === '305', "sas_api_parameter_values.val_2 untouched");

// 4. Pause promo -> immediately reverts to base price
bc_promo_ads_toggle_active($db, $vid, $id1, 0);
$r_paused = bc_promo_resolve_data_plan_price($db, $vid, 'sme-data', 'mtn', '1gb_sme', 320.0, 1, 11);
ok($r_paused['is_promo'] === false && $r_paused['effective_price'] === 320.0, "Paused promo reverts to original 320");
ok(bc_promo_render_admin_plan_badge($db, $vid, 'sme-data', 'mtn', '1gb_sme', 11) === '', "Admin badge hidden when paused");

// Resume promo -> active again & admin badge shows
bc_promo_ads_toggle_active($db, $vid, $id1, 1);
$r_resumed = bc_promo_resolve_data_plan_price($db, $vid, 'sme-data', 'mtn', '1gb_sme', 320.0, 1, 11);
ok($r_resumed['is_promo'] === true && $r_resumed['effective_price'] === 220.0, "Resumed promo active again");
$badge_html = bc_promo_render_admin_plan_badge($db, $vid, 'sme-data', 'mtn', '1gb_sme', 11);
ok(strpos($badge_html, 'PROMO') !== false && strpos($badge_html, '220.00') !== false, "Admin badge shows active promo price");

// 5. Expired & Scheduled promos do NOT apply and do NOT pop up in resolve_active_ad
$id_exp = bc_promo_ads_save($db, $vid, [
    'title' => 'Expired Airtel Promo',
    'hero_value' => '₦400',
    'is_active' => 1,
    'is_data_promo' => 1,
    'promo_data_type' => 'cg-data',
    'promo_network' => 'airtel',
    'promo_api_id' => 12,
    'promo_product_id' => 22,
    'promo_plan_code' => '2gb_cg',
    'promo_plan_label' => 'Airtel 2GB CG',
    'promo_price' => 400,
    'promo_target_levels' => 'all',
    'promo_starts_at' => date('Y-m-d H:i:s', $now - 7200),
    'promo_expires_at' => date('Y-m-d H:i:s', $now - 60),
]);
$r_exp = bc_promo_resolve_data_plan_price($db, $vid, 'cg-data', 'airtel', '2gb_cg', 640.0, 1, 12);
ok($r_exp['is_promo'] === false && $r_exp['effective_price'] === 640.0, "Expired promo does not override price");

$exp_row = bc_promo_ads_get($db, $vid, $id_exp);
$exp_stat = bc_promo_ad_validity_status($exp_row);
ok($exp_stat['status'] === 'expired', "Validity status reports expired");

bc_promo_ads_set_config($db, $vid, 'single', $id_exp);
ok(bc_promo_resolve_active_ad($db, $vid) === null, "Expired promo ad is not returned by resolve_active_ad in single mode");

$id_fut = bc_promo_ads_save($db, $vid, [
    'title' => 'Future Airtel Promo',
    'hero_value' => '₦450',
    'is_active' => 1,
    'is_data_promo' => 1,
    'promo_data_type' => 'cg-data',
    'promo_network' => 'airtel',
    'promo_api_id' => 12,
    'promo_product_id' => 22,
    'promo_plan_code' => '2gb_cg',
    'promo_plan_label' => 'Airtel 2GB CG',
    'promo_price' => 450,
    'promo_target_levels' => 'all',
    'promo_starts_at' => date('Y-m-d H:i:s', $now + 3600),
    'promo_expires_at' => date('Y-m-d H:i:s', $now + 7200),
]);
$r_fut = bc_promo_resolve_data_plan_price($db, $vid, 'cg-data', 'airtel', '2gb_cg', 640.0, 1, 12);
ok($r_fut['is_promo'] === false && $r_fut['effective_price'] === 640.0, "Scheduled future promo does not override price yet");
$fut_row = bc_promo_ads_get($db, $vid, $id_fut);
ok(bc_promo_ad_validity_status($fut_row)['status'] === 'scheduled', "Validity status reports scheduled");

// 6. Overlapping active promo picks lowest price, and popup renders deep-link CTA
$id_low = bc_promo_ads_save($db, $vid, [
    'title' => 'MTN 1GB Super Deal',
    'hero_value' => '₦190',
    'is_active' => 1,
    'is_data_promo' => 1,
    'promo_data_type' => 'sme-data',
    'promo_network' => 'mtn',
    'promo_api_id' => 11,
    'promo_product_id' => 21,
    'promo_plan_code' => '1gb_sme',
    'promo_plan_label' => 'MTN 1GB SME',
    'promo_price' => 190,
    'promo_target_levels' => 'all',
    'promo_starts_at' => date('Y-m-d H:i:s', $now - 600),
    'promo_expires_at' => date('Y-m-d H:i:s', $now + 86400),
]);
$r_low_1 = bc_promo_resolve_data_plan_price($db, $vid, 'sme-data', 'mtn', '1gb_sme', 320.0, 1, 11);
$r_low_3 = bc_promo_resolve_data_plan_price($db, $vid, 'sme-data', 'mtn', '1gb_sme', 305.0, 3, 11);
ok($r_low_1['is_promo'] === true && $r_low_1['effective_price'] === 190.0, "Overlapping promos resolve to lowest price (190)");
ok($r_low_3['is_promo'] === true && $r_low_3['effective_price'] === 190.0, "Level 3 covered by target_levels=all");

bc_promo_ads_set_config($db, $vid, 'single', $id_low);
$active_ad = bc_promo_resolve_active_ad($db, $vid);
ok(is_array($active_ad) && (int)$active_ad['id'] === $id_low, "resolve_active_ad returns active data promo");
$modal_html = bc_promo_ad_render_web_modal($active_ad, 'https://example.com');
$email_html = bc_promo_ad_render_email_card($active_ad, 'https://example.com');
ok(strpos($modal_html, 'Data.php?promo_type=sme-data&amp;promo_network=mtn&amp;promo_plan=1gb_sme') !== false, "Web modal CTA deep-links to promo plan");
ok(strpos($email_html, 'Data.php?promo_type=sme-data&amp;promo_network=mtn&amp;promo_plan=1gb_sme') !== false, "Email card CTA deep-links to promo plan");
ok(strpos($modal_html, 'Valid until') !== false, "Web modal displays expiry banner");

// 7. Delete promos -> reverts to original price
bc_promo_ads_delete($db, $vid, $id_low);
bc_promo_ads_delete($db, $vid, $id1);
$r_del = bc_promo_resolve_data_plan_price($db, $vid, 'sme-data', 'mtn', '1gb_sme', 320.0, 1, 11);
ok($r_del['is_promo'] === false && $r_del['effective_price'] === 320.0, "Deleted promos revert price to base 320");

// 7b. Gateway-switch fallback, exact-API priority, savings/discount_percent & normalization
$id_gw11 = bc_promo_ads_save($db, $vid, [
    'title' => 'Gateway Switch Promo',
    'hero_value' => '₦240',
    'is_active' => 1,
    'is_data_promo' => 1,
    'promo_data_type' => 'sme-data',
    'promo_network' => 'mtn',
    'promo_api_id' => 11,
    'promo_product_id' => 21,
    'promo_plan_code' => '1gb_sme',
    'promo_plan_label' => 'MTN 1GB SME',
    'promo_price' => 240,
    'promo_target_levels' => 'all',
    'promo_starts_at' => '',
    'promo_expires_at' => date('Y-m-d H:i:s', $now + 3600),
]);
$r_gw_fallback = bc_promo_resolve_data_plan_price($db, $vid, 'sme-data', 'mtn-data', '1GB SME', 320.0, 1, 99);
ok($r_gw_fallback['is_promo'] === true && $r_gw_fallback['effective_price'] === 240.0, "Cross-API fallback resolves promo after gateway switch + code normalization");
ok($r_gw_fallback['savings'] === 80.0 && $r_gw_fallback['discount_percent'] === 25, "Savings (80) and discount_percent (25%) calculated accurately");

$id_gw99 = bc_promo_ads_save($db, $vid, [
    'title' => 'Exact Gateway Override Promo',
    'hero_value' => '₦260',
    'is_active' => 1,
    'is_data_promo' => 1,
    'promo_data_type' => 'sme-data',
    'promo_network' => 'mtn',
    'promo_api_id' => 99,
    'promo_product_id' => 21,
    'promo_plan_code' => '1gb_sme',
    'promo_plan_label' => 'MTN 1GB SME',
    'promo_price' => 260,
    'promo_target_levels' => 'all',
    'promo_starts_at' => '',
    'promo_expires_at' => date('Y-m-d H:i:s', $now + 3600),
]);
$r_gw_exact = bc_promo_resolve_data_plan_price($db, $vid, 'sme-data', 'mtn', '1gb_sme', 320.0, 1, 99);
ok($r_gw_exact['is_promo'] === true && $r_gw_exact['effective_price'] === 260.0, "Exact api_id promo takes priority over cross-API fallback");
bc_promo_ads_delete($db, $vid, $id_gw11);
bc_promo_ads_delete($db, $vid, $id_gw99);

// 8. Source wiring parity across SAAS & NON-SAAS
foreach (['DGV7.0-SAAS', 'DGV7.0-NON-SAAS'] as $ed) {
    $base = __DIR__ . '/../' . $ed;
    ok(file_get_contents($base . '/func/bc-promo-ads.php') === file_get_contents(__DIR__ . '/../DGV7.0-SAAS/func/bc-promo-ads.php'), "$ed func/bc-promo-ads.php parity");
    ok(file_get_contents($base . '/bc-admin/AIMarketing.php') === file_get_contents(__DIR__ . '/../DGV7.0-SAAS/bc-admin/AIMarketing.php'), "$ed bc-admin/AIMarketing.php parity");
    ok(file_get_contents($base . '/func/bc-vtu-shell.php') === file_get_contents(__DIR__ . '/../DGV7.0-SAAS/func/bc-vtu-shell.php'), "$ed func/bc-vtu-shell.php parity");
    $aim_src = file_get_contents($base . '/bc-admin/AIMarketing.php');
    ok(strpos($aim_src, "(\$save_and_activate || isset(\$_POST['is_active'])) ? 1 : 0") !== false, "$ed AIMarketing save_and_activate forces is_active=1");
    ok(strpos($aim_src, "bc_promo_ads_toggle_active(\$connection_server, \$vendor_id, (int)\$choice, 1)") !== false, "$ed AIMarketing save_promo_display activates selected ad");
    ok(strpos($aim_src, "promo_starts_at: '',") !== false, "$ed AIMarketing new data promo avoids browser clock skew");
    $data_func_src = file_get_contents($base . '/web/func/data.php');
    ok(strpos($data_func_src, "ORDER BY status DESC LIMIT 1") !== false, "$ed web/func/data.php prioritizes active status row");
    ok(strpos($data_func_src, "userBalance(1) >= (float)\$discounted_amount") !== false, "$ed web/func/data.php checks wallet against discounted_amount");
    ok(strpos($data_func_src, "Saved ₦") !== false, "$ed web/func/data.php logs original vs promo savings");
    $shell_src = file_get_contents($base . '/func/bc-vtu-shell.php');
    ok(strpos($shell_src, "Save ") !== false, "$ed bc-vtu-shell.php displays promo savings difference");
    ok(strpos(file_get_contents($base . '/func/bc-tables.php'), 'promo_expires_at') !== false, "$ed func/bc-tables.php has promo_expires_at");
    foreach ([
        '/web/func/data.php',
        '/web/Data.php',
        '/web/BulkData.php',
        '/web/Pricing.php',
        '/web/api/data-plans.php',
        '/web/api/services.php',
        '/web/ai-handler.php',
        '/api/app-backend/fetch-dgv7-plans.php',
        '/api/app-backend/app-info.php',
    ] as $rel) {
        ok(strpos(file_get_contents($base . $rel), 'bc_promo_resolve_data_plan_price') !== false, "$ed $rel wired with bc_promo_resolve_data_plan_price");
    }
    foreach ([
        '/bc-admin/SmeData.php',
        '/bc-admin/CorporateData.php',
        '/bc-admin/SharedData.php',
        '/bc-admin/DirectData.php',
    ] as $rel) {
        ok(strpos(file_get_contents($base . $rel), 'bc_promo_render_admin_plan_badge') !== false, "$ed $rel wired with bc_promo_render_admin_plan_badge");
    }
}

echo "Passed: $passed, Failed: $failed\n";
if ($failed > 0) exit(1);
