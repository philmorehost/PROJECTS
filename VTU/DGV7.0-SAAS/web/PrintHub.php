<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-config.php");

if (!isServiceEnabled('data_card')) {
    $_SESSION["product_purchase_response"] = "Print Hub service is currently unavailable.";
    header("Location: Dashboard.php");
    exit();
}

$vid = (int)($get_logged_user_details["vendor_id"] ?? 0);
$uid = (int)($get_logged_user_details["id"] ?? 0);
$acc_level = (int)($get_logged_user_details["account_level"] ?? 1);

$printhub_services = array(
    'airtime' => array(
        'service_key' => 'print_airtime',
        'label'       => 'Print Airtime',
        'sub'         => 'Recharge cards',
        'title'       => 'Airtime Recharge Card',
        'icon'        => 'phone',
        'logos'       => array(
            array('key' => 'mtn', 'label' => 'MTN', 'img' => '../asset/mtn.png'),
            array('key' => 'airtel', 'label' => 'Airtel', 'img' => '../asset/airtel.png'),
            array('key' => 'glo', 'label' => 'Glo', 'img' => '../asset/glo.png'),
            array('key' => '9mobile', 'label' => '9mobile', 'img' => '../asset/9mobile.png'),
        ),
    ),
    'data' => array(
        'service_key' => 'print_data',
        'label'       => 'Print Data',
        'sub'         => 'Internet bundles',
        'title'       => 'Data Bundle Card',
        'icon'        => 'wifi',
        'logos'       => array(
            array('key' => 'mtn', 'label' => 'MTN', 'img' => '../asset/mtn.png'),
            array('key' => 'airtel', 'label' => 'Airtel', 'img' => '../asset/airtel.png'),
            array('key' => 'glo', 'label' => 'Glo', 'img' => '../asset/glo.png'),
            array('key' => '9mobile', 'label' => '9mobile', 'img' => '../asset/9mobile.png'),
        ),
    ),
    'cable' => array(
        'service_key' => 'print_cable',
        'label'       => 'Print Cable',
        'sub'         => 'TV subscriptions',
        'title'       => 'Cable TV Card',
        'icon'        => 'tv',
        'logos'       => array(
            array('key' => 'dstv', 'label' => 'DStv', 'img' => '../asset/dstv.png'),
            array('key' => 'gotv', 'label' => 'GOtv', 'img' => '../asset/gotv.png'),
            array('key' => 'startimes', 'label' => 'Startimes', 'img' => '../asset/startimes.png'),
        ),
    ),
    'electric' => array(
        'service_key' => 'print_electric',
        'label'       => 'Print Electric',
        'sub'         => 'Utility tokens',
        'title'       => 'Electricity Token Card',
        'icon'        => 'lightbulb',
        'logos'       => array(
            array('key' => 'aedc', 'label' => 'AEDC', 'img' => '../asset/aedc.jpg'),
            array('key' => 'ekedc', 'label' => 'EKEDC', 'img' => '../asset/ekedc.jpg'),
            array('key' => 'ikedc', 'label' => 'IKEDC', 'img' => '../asset/ikedc.jpg'),
            array('key' => 'ibedc', 'label' => 'IBEDC', 'img' => '../asset/ibedc.jpg'),
        ),
    ),
    'exam' => array(
        'service_key' => 'print_exam',
        'label'       => 'Print Exam',
        'sub'         => 'WAEC/NECO pins',
        'title'       => 'Exam Pin Card',
        'icon'        => 'card-checklist',
        'logos'       => array(
            array('key' => 'waec', 'label' => 'WAEC', 'img' => '../asset/waec.png'),
            array('key' => 'neco', 'label' => 'NECO', 'img' => '../asset/neco.png'),
            array('key' => 'nabteb', 'label' => 'NABTEB', 'img' => '../asset/nabteb.png'),
        ),
    ),
    'betting' => array(
        'service_key' => 'print_betting',
        'label'       => 'Print Betting',
        'sub'         => 'Wallet funding',
        'title'       => 'Betting Voucher Card',
        'icon'        => 'trophy',
        'logos'       => array(
            array('key' => 'bet9ja', 'label' => 'Bet9ja', 'img' => '../asset/bet9ja.jpg'),
            array('key' => 'betking', 'label' => 'BetKing', 'img' => '../asset/betking.jpg'),
            array('key' => '1xbet', 'label' => '1xBet', 'img' => '../asset/1xbet.jpg'),
        ),
    ),
);

$enabled_services = array();
foreach ($printhub_services as $skey => $smeta) {
    if (isServiceEnabled($smeta['service_key'])) {
        $enabled_services[$skey] = $smeta;
    }
}

$data_type_labels = array(
    'sme-data'    => 'SME Data',
    'shared-data' => 'Shared Data',
    'cg-data'     => 'Corporate Data',
    'dd-data'     => 'Direct Data',
);

if (!function_exists('bc_ph_str_upper_dash')) {
    function bc_ph_str_upper_dash($str) {
        return strtoupper(str_replace('-', ' ', (string)$str));
    }
}

if (!function_exists('bc_ph_fetch_ussd_state')) {
    function bc_ph_fetch_ussd_state($connection_server, $vid, $uid) {
        $q = mysqli_query($connection_server, "SELECT hollatags_ussd_code, ussd_activation_fee, ussd_channel_mode, ussd_access FROM sas_vendors WHERE id='$vid' LIMIT 1");
        $row = $q ? mysqli_fetch_assoc($q) : null;
        $ussd_code = $row ? (string)($row['hollatags_ussd_code'] ?? '') : '';
        if ($ussd_code === '' && function_exists('getSuperAdminOption')) {
            $ussd_code = (string)getSuperAdminOption('hollatags_ussd_code', '');
        }
        $ussd_fee = $row ? (float)($row['ussd_activation_fee'] ?? 0) : 0.00;
        $ussd_mode = $row ? (string)($row['ussd_channel_mode'] ?? 'SMS Bridge Only') : 'SMS Bridge Only';
        $is_ussd_activated = false;
        if ($ussd_code !== '' && $ussd_mode !== 'SMS Bridge Only' && $ussd_mode !== 'SMS Only') {
            $act_q = mysqli_query($connection_server, "SELECT status FROM sas_ussd_activations WHERE vendor_id='$vid' AND user_id='$uid' LIMIT 1");
            if ($act_q && mysqli_num_rows($act_q) > 0) {
                $act_row = mysqli_fetch_assoc($act_q);
                if ((string)$act_row['status'] === '1' || (string)$act_row['status'] === 'active') {
                    $is_ussd_activated = true;
                }
            } elseif ($row && (int)($row['ussd_access'] ?? 0) === 1 && function_exists('getSuperAdminOption') && getSuperAdminOption('ussd_access_enabled', '0') === '1') {
                $is_ussd_activated = true;
            }
        }
        return array(
            'code' => $ussd_code,
            'fee'  => $ussd_fee,
            'mode' => $ussd_mode,
            'activated' => $is_ussd_activated,
        );
    }
}

if (!function_exists('bc_ph_fresh_balance')) {
    function bc_ph_fresh_balance($connection_server, $uid) {
        $q = mysqli_query($connection_server, "SELECT balance FROM sas_users WHERE id='$uid' LIMIT 1");
        if ($q && ($r = mysqli_fetch_assoc($q))) {
            $GLOBALS['get_logged_user_details']['balance'] = $r['balance'];
            return toDecimal($r['balance'], '2');
        }
        return toDecimal(userBalance(1), '2');
    }
}

if (!function_exists('bc_ph_render_history_rows')) {
    function bc_ph_render_history_rows($connection_server, $vid, $uid, $printhub_services) {
        $sql = "SELECT batch_reference, service_type, network, plan_name, date_sold, COUNT(*) AS qty
                FROM sas_databundle_cards
                WHERE vendor_id='$vid' AND user_id='$uid'
                GROUP BY batch_reference, service_type, network, plan_name, date_sold
                ORDER BY date_sold DESC
                LIMIT 250";
        $res = mysqli_query($connection_server, $sql);
        if (!$res || mysqli_num_rows($res) === 0) {
            return '<tr class="pk-ph-empty-row"><td colspan="7" class="text-center text-muted py-4">No printed card batches yet.</td></tr>';
        }
        ob_start();
        while ($batch = mysqli_fetch_assoc($res)) {
            $stype = (string)($batch['service_type'] ?? 'data');
            $slabel = isset($printhub_services[$stype]['label']) ? $printhub_services[$stype]['label'] : ucwords($stype);
            $bref = (string)($batch['batch_reference'] ?? '');
            $net = strtoupper((string)($batch['network'] ?? ''));
            $plan = strtoupper((string)($batch['plan_name'] ?? ''));
            $dt = date('Y-m-d H:i', strtotime((string)$batch['date_sold']));
            $qty = (int)($batch['qty'] ?? 0);
            $search = strtolower($bref . ' ' . $slabel . ' ' . $net . ' ' . $plan . ' ' . $dt);
            echo '<tr data-pk-hist-type="' . htmlspecialchars($stype, ENT_QUOTES, 'UTF-8') . '" data-pk-hist-search="' . htmlspecialchars($search, ENT_QUOTES, 'UTF-8') . '">'
                . '<td>' . htmlspecialchars($dt, ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td><span class="fw-semibold">' . htmlspecialchars($bref, ENT_QUOTES, 'UTF-8') . '</span></td>'
                . '<td><span class="badge bg-light text-dark border">' . htmlspecialchars($slabel, ENT_QUOTES, 'UTF-8') . '</span></td>'
                . '<td>' . htmlspecialchars($net, ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td>' . htmlspecialchars($plan, ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td>' . $qty . '</td>'
                . '<td><button type="button" class="btn btn-primary btn-sm" data-pk-batch-ref="' . htmlspecialchars($bref, ENT_QUOTES, 'UTF-8') . '">View/Print</button></td>'
                . '</tr>';
        }
        return ob_get_clean();
    }
}

if (!function_exists('bc_ph_render_batch_cards')) {
    function bc_ph_render_batch_cards($connection_server, $vid, $uid, $batch_ref, $ussd) {
        $safe_batch = mysqli_real_escape_string($connection_server, trim(strip_tags($batch_ref)));
        if ($safe_batch === '') {
            return array('ok' => false, 'message' => 'Invalid Batch.');
        }
        $get_cards = mysqli_query($connection_server, "SELECT * FROM sas_databundle_cards WHERE vendor_id='$vid' AND user_id='$uid' AND batch_reference='$safe_batch'");
        if (!$get_cards || mysqli_num_rows($get_cards) < 1) {
            return array('ok' => false, 'message' => 'Batch not found.');
        }
        $ussd_code = $ussd['code'];
        $ussd_mode = $ussd['mode'];
        $is_ussd_activated = $ussd['activated'];
        $s_type = 'data';

        ob_start();
        $count = 0;
        while ($card = mysqli_fetch_assoc($get_cards)) {
            if ($count === 0) {
                $s_type = (string)($card['service_type'] ?? 'data');
            }
            if ($count % 40 === 0) {
                if ($count > 0) echo '</div>';
                echo '<div class="card-grid">';
            }
            if (($ussd_mode === 'USSD Only') && $is_ussd_activated && $ussd_code !== '') {
                $instruction_text = 'DIAL ' . $ussd_code . ' & ENTER PIN';
            } elseif (($ussd_mode === 'Both') && $is_ussd_activated && $ussd_code !== '') {
                $instruction_text = 'DIAL ' . $ussd_code . ' OR SMS PIN TO ' . $card['sms_number'];
            } else {
                $instruction_text = 'SMS PIN TO ' . $card['sms_number'];
            }
            $ctype = (string)($card['service_type'] ?? 'data');
            $icon_ext = ($ctype === 'data' || $ctype === 'airtime' || $ctype === 'cable') ? 'png' : 'jpg';
            $label = strtoupper((string)$card['plan_name']);
            if (!empty($card['validity']) && (int)$card['validity'] > 0) {
                $label .= ' (' . (int)$card['validity'] . ' Days)';
            }
            $show_price = ((float)($card['display_price'] ?? 0) > 0) ? (float)$card['display_price'] : (float)$card['price'];
            $biz_name = !empty($card['business_name']) ? strtoupper((string)$card['business_name']) : '';

            echo '<div class="bundle-card">'
                . '<div class="d-flex justify-content-between align-items-center">'
                . '<img src="../asset/' . htmlspecialchars((string)$card['network'], ENT_QUOTES, 'UTF-8') . '.' . $icon_ext . '" alt="">'
                . '<span>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>'
                . '</div>'
                . '<div class="epin">' . htmlspecialchars((string)$card['epin'], ENT_QUOTES, 'UTF-8') . '</div>'
                . '<div class="sn">Price: N' . number_format($show_price) . ' | S/N: ' . htmlspecialchars((string)$card['serial_number'], ENT_QUOTES, 'UTF-8') . '</div>'
                . '<div class="instruction">' . htmlspecialchars($instruction_text, ENT_QUOTES, 'UTF-8') . '</div>';
            if ($biz_name !== '') {
                echo '<div class="brand-name">' . htmlspecialchars($biz_name, ENT_QUOTES, 'UTF-8') . '</div>';
            }
            echo '</div>';
            $count++;
        }
        if ($count > 0) echo '</div>';
        return array('ok' => true, 'service_type' => $s_type, 'html' => ob_get_clean());
    }
}

$ussd_state = bc_ph_fetch_ussd_state($connection_server, $vid, $uid);

// AJAX Batch Loader (for clicking View/Print inside Printing History without page reload)
if (isset($_GET['ajax_batch'])) {
    header('Content-Type: application/json; charset=UTF-8');
    $batch_res = bc_ph_render_batch_cards($connection_server, $vid, $uid, (string)$_GET['ajax_batch'], $ussd_state);
    if (!$batch_res['ok']) {
        echo json_encode(array('ok' => false, 'message' => $batch_res['message']));
    } else {
        echo json_encode(array(
            'ok'           => true,
            'batch'        => (string)$_GET['ajax_batch'],
            'service_type' => $batch_res['service_type'],
            'batch_html'   => $batch_res['html'],
        ));
    }
    exit();
}

// POST: Generate EPINs (supports both AJAX JSON and standard form fallback)
if (isset($_POST['buy-bundle-card'])) {
    $is_ajax = (isset($_POST['ajax']) && (string)$_POST['ajax'] === '1');
    $post_stype = trim(strip_tags((string)($_POST['service_type'] ?? 'data')));
    if (!isset($printhub_services[$post_stype])) {
        $post_stype = 'data';
    }
    $post_title = $printhub_services[$post_stype]['title'];
    $sub_key = $printhub_services[$post_stype]['service_key'];

    $ok = false;
    $msg = 'Transaction failed. Please try again.';
    $batch_reference = '';

    if (!isServiceEnabled($sub_key)) {
        $msg = "$post_title service is currently unavailable.";
    } else {
        $plan_id = mysqli_real_escape_string($connection_server, trim(strip_tags((string)($_POST['plan_id'] ?? ''))));
        $quantity = (int)($_POST['quantity'] ?? 0);
        $business_name = mysqli_real_escape_string($connection_server, trim(strip_tags((string)($_POST['business_name'] ?? ''))));
        $display_price = mysqli_real_escape_string($connection_server, trim(strip_tags((string)($_POST['display_price'] ?? ''))));

        if ($quantity < 1 || $quantity > 40) {
            $msg = 'Invalid quantity. Max 40.';
        } else {
            $__bc_q = mysqli_query($connection_server, "SELECT p.*, prod.product_name FROM sas_databundle_plans p JOIN sas_products prod ON p.product_id = prod.id WHERE p.vendor_id='$vid' AND p.id='$plan_id' AND p.service_type='" . mysqli_real_escape_string($connection_server, $post_stype) . "'"); $get_plan = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
            if (!$get_plan) {
                $msg = 'Invalid plan selected.';
            } elseif ($get_plan['service_type'] === 'data' && !isServiceEnabled($get_plan['data_type'], $vid)) {
                $msg = 'This data type is currently unavailable.';
            } else {
                if ($acc_level === 3) $unit_price = (float)$get_plan['price_api'];
                elseif ($acc_level === 2) $unit_price = (float)$get_plan['price'];
                else $unit_price = (float)$get_plan['price'];

                $total_price = $unit_price * $quantity;
                if ((float)userBalance(1) < $total_price) {
                    $msg = 'Insufficient balance.';
                } else {
                    $reference = substr(str_shuffle('12345678901234567890'), 0, 15);
                    $batch_prefix = strtoupper(substr($post_stype, 0, 1));
                    $batch_reference = $batch_prefix . 'BATCH-' . substr(str_shuffle('ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789'), 0, 10);
                    $description = "Purchase of $quantity $post_title (" . strtoupper($get_plan['product_name']) . ' ' . strtoupper($get_plan['plan_code']) . ')';

                    $debit = chargeUser('debit', $batch_reference, $post_title, $reference, '', $total_price, $total_price, $description, 'WEB', $_SERVER['HTTP_HOST'], 1);
                    if ($debit === 'success') {
                        $__bc_q = mysqli_query($connection_server, "SELECT sms_to_number FROM sas_databundle_config WHERE vendor_id='$vid' AND network='" . mysqli_real_escape_string($connection_server, $get_plan['product_name']) . "' AND service_type='" . mysqli_real_escape_string($connection_server, $get_plan['service_type']) . "'"); $get_sms = ($__bc_q instanceof mysqli_result) ? mysqli_fetch_array($__bc_q) : null;
                        $sms_number = $get_sms ? (string)$get_sms['sms_to_number'] : 'N/A';

                        for ($i = 0; $i < $quantity; $i++) {
                            $epin = str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT) . '-' . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT) . '-' . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
                            $sn = str_pad((string)random_int(0, 9999999), 7, '0', STR_PAD_LEFT);
                            mysqli_query($connection_server, "INSERT INTO sas_databundle_cards (vendor_id, user_id, product_id, service_type, data_type, network, plan_name, validity, business_name, price, display_price, epin, serial_number, sms_number, status, batch_reference, date_sold) VALUES ('$vid', '$uid', '" . (int)$get_plan['product_id'] . "', '" . mysqli_real_escape_string($connection_server, $get_plan['service_type']) . "', '" . mysqli_real_escape_string($connection_server, $get_plan['data_type']) . "', '" . mysqli_real_escape_string($connection_server, $get_plan['product_name']) . "', '" . mysqli_real_escape_string($connection_server, $get_plan['plan_code']) . "', '" . mysqli_real_escape_string($connection_server, $get_plan['validity_days']) . "', '$business_name', '$unit_price', '" . (!empty($display_price) ? $display_price : 0) . "', '$epin', '$sn', '$sms_number', 'Sold', '$batch_reference', CURRENT_TIMESTAMP)");
                        }
                        $ok = true;
                        $msg = 'Cards generated successfully.';
                    } else {
                        $msg = 'Transaction failed. Please try again.';
                    }
                }
            }
        }
    }

    if ($is_ajax) {
        header('Content-Type: application/json; charset=UTF-8');
        $payload = array(
            'ok'           => $ok,
            'message'      => $msg,
            'service_type' => $post_stype,
            'balance'      => bc_ph_fresh_balance($connection_server, $uid),
        );
        if ($ok && $batch_reference !== '') {
            $batch_rendered = bc_ph_render_batch_cards($connection_server, $vid, $uid, $batch_reference, $ussd_state);
            $payload['batch'] = $batch_reference;
            $payload['batch_html'] = $batch_rendered['ok'] ? $batch_rendered['html'] : '';
            $payload['history_rows_html'] = bc_ph_render_history_rows($connection_server, $vid, $uid, $printhub_services);
        }
        echo json_encode($payload);
        exit();
    }

    $_SESSION['product_purchase_response'] = $msg;
    if ($ok && $batch_reference !== '') {
        header('Location: PrintHub.php?batch=' . urlencode($batch_reference));
    } else {
        header('Location: PrintHub.php?type=' . urlencode($post_stype));
    }
    exit();
}

// POST: Activate USSD Channel (supports both AJAX JSON and standard fallback)
if (isset($_POST['activate-ussd-channel'])) {
    $is_ajax = (isset($_POST['ajax']) && (string)$_POST['ajax'] === '1');
    $post_stype = trim(strip_tags((string)($_POST['service_type'] ?? 'data')));
    $fee = (float)$ussd_state['fee'];
    $ok = false;
    $msg = 'Activation failed. Please try again.';

    if ((float)userBalance(1) >= $fee) {
        $ref = 'USSD-ACT-' . substr(str_shuffle('12345678901234567890'), 0, 15);
        $desc = 'USSD Redemption Channel One-time Activation Fee';
        $debit = chargeUser('debit', $ref, 'USSD Activation', $ref, '', $fee, $fee, $desc, 'WEB', $_SERVER['HTTP_HOST'], 1);
        if ($debit === 'success') {
            mysqli_query($connection_server, "INSERT INTO sas_ussd_activations (vendor_id, user_id, amount_paid, status) VALUES ('$vid', '$uid', '$fee', 1)");
            $ok = true;
            $msg = 'USSD Redemption Channel activated successfully!';
            $ussd_state = bc_ph_fetch_ussd_state($connection_server, $vid, $uid);
        }
    } else {
        $msg = 'Insufficient balance to pay USSD activation fee of N' . number_format($fee, 2);
    }

    if ($is_ajax) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(array(
            'ok'        => $ok,
            'message'   => $msg,
            'activated' => $ussd_state['activated'],
            'ussd_code' => $ussd_state['code'],
            'balance'   => bc_ph_fresh_balance($connection_server, $uid),
        ));
        exit();
    }

    $_SESSION['product_purchase_response'] = $msg;
    header('Location: PrintHub.php?type=' . urlencode($post_stype));
    exit();
}

// Determine initial SPA view (?batch=..., ?view=history, ?type=airtime|data|..., or default 'hub')
$initial_view = 'hub';
$initial_batch_ref = '';
$initial_batch_html = '';
$initial_batch_stype = 'data';

if (!empty($_GET['batch'])) {
    $req_batch = (string)$_GET['batch'];
    $batch_check = bc_ph_render_batch_cards($connection_server, $vid, $uid, $req_batch, $ussd_state);
    if ($batch_check['ok']) {
        $initial_view = 'batch';
        $initial_batch_ref = $req_batch;
        $initial_batch_html = $batch_check['html'];
        $initial_batch_stype = $batch_check['service_type'];
    }
} elseif (isset($_GET['view']) && (string)$_GET['view'] === 'history') {
    $initial_view = 'history';
} elseif (isset($_GET['type']) && isset($enabled_services[(string)$_GET['type']])) {
    $initial_view = (string)$_GET['type'];
}

// Preload all enabled PrintHub plans in one query for microsecond client switching
$plans_by_service = array();
$bundle_plans_sql = "SELECT p.*, prod.product_name FROM sas_databundle_plans p JOIN sas_products prod ON p.product_id = prod.id WHERE p.vendor_id='$vid' AND p.status=1";
$bundle_plans_query = mysqli_query($connection_server, $bundle_plans_sql);
if ($bundle_plans_query) {
    while ($plan = mysqli_fetch_assoc($bundle_plans_query)) {
        $stype = (string)($plan['service_type'] ?? 'data');
        if (!isset($enabled_services[$stype])) continue;
        $dtype = (string)($plan['data_type'] ?? '');
        if ($stype === 'data' && !isServiceEnabled($dtype, $vid)) continue;
        if ($acc_level === 3) $price = (float)$plan['price_api'];
        elseif ($acc_level === 2) $price = (float)$plan['price'];
        else $price = (float)$plan['price'];
        if ($price <= 0) continue;

        $label = strtoupper((string)$plan['product_name']) . ' ' . bc_ph_str_upper_dash($dtype) . ' ' . strtoupper((string)$plan['plan_code']);
        if (!empty($plan['validity_days']) && (int)$plan['validity_days'] > 0) {
            $label .= ' (' . (int)$plan['validity_days'] . ' Days)';
        }
        $label .= ' - N' . number_format($price, 2);

        $plans_by_service[$stype][] = array(
            'id'      => (int)$plan['id'],
            'network' => (string)$plan['product_name'],
            'dtype'   => $dtype,
            'price'   => $price,
            'label'   => $label,
        );
    }
}

$history_rows_html = bc_ph_render_history_rows($connection_server, $vid, $uid, $printhub_services);

// Build footer quick-nav items (displayed in center footer dock & pop-up on all devices)
$quick_items = array(
    array('view' => 'hub', 'label' => 'PrintHub Home', 'sub' => 'All card services', 'icon' => 'grid', 'href' => 'PrintHub.php'),
);
foreach ($enabled_services as $skey => $smeta) {
    $quick_items[] = array(
        'view'  => $skey,
        'label' => $smeta['label'],
        'sub'   => $smeta['sub'],
        'icon'  => $smeta['icon'],
        'href'  => 'PrintHub.php?type=' . $skey,
    );
}
$quick_items[] = array(
    'view'  => 'history',
    'label' => 'Printing History',
    'sub'   => 'Generated batches',
    'icon'  => 'clock-history',
    'href'  => 'PrintHub.php?view=history',
);

$view_meta = array(
    'hub' => array('title' => 'PRINTHUB', 'crumb' => 'Home / PrintHub', 'dock' => 'All Services'),
    'history' => array('title' => 'PRINTING HISTORY', 'crumb' => 'Home / PrintHub / Batch History', 'dock' => 'Printing History'),
    'batch' => array('title' => 'DATA BUNDLE CARDS', 'crumb' => 'Home / PrintHub / Print Cards', 'dock' => 'View Cards'),
);
foreach ($enabled_services as $skey => $smeta) {
    $view_meta[$skey] = array(
        'title' => 'BUY ' . strtoupper($smeta['title']),
        'crumb' => 'Home / PrintHub / ' . $smeta['label'],
        'dock'  => $smeta['label'],
    );
}
$init_meta = $view_meta[$initial_view] ?? $view_meta['hub'];
$live_balance_str = toDecimal($get_logged_user_details['balance'], '2');

include_once(__DIR__ . "/../func/bc-plate-app.php");
bc_app_head("PrintHub | " . ($get_all_site_details["site_title"]));
?>
<style>
    .pk-spa-panel[hidden] { display: none !important; }
    .pk-ph-bar {
        display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between;
        gap: 10px; margin-bottom: 16px;
    }
    .pk-ph-bar__actions { display: flex; flex-wrap: wrap; gap: 8px; }
    .pk-ph-total {
        display: flex; align-items: center; justify-content: space-between; gap: 10px;
        padding: 10px 14px; border-radius: 12px; background: var(--wash);
        border: 1px solid var(--line); margin-bottom: 16px; font-size: .88rem;
    }
    .pk-ph-total strong { font-size: 1rem; color: var(--brand-ink); }
    .pk-ph-filters { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 14px; }
    .pk-ph-filter-btn {
        border: 1px solid var(--line); background: var(--wash); color: var(--ink);
        border-radius: 999px; padding: 6px 13px; font-size: .8rem; font-weight: 700; cursor: pointer;
    }
    .pk-ph-filter-btn.is-active { background: var(--brand); color: var(--brand-fg); border-color: transparent; }
    .pk-batch-scroll { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; padding-bottom: 12px; }
    .card-grid {
        display: grid;
        grid-template-columns: repeat(5, 1fr);
        grid-template-rows: repeat(8, 1fr);
        gap: 2px;
        width: 210mm;
        height: 297mm;
        padding: 10mm;
        margin: auto;
        background: white;
        box-shadow: 0 0 10px rgba(0,0,0,0.1);
    }
    .bundle-card {
        border: 1px solid #ccc;
        padding: 5px;
        font-size: 10px;
        text-align: center;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        overflow: hidden;
        color: #111827;
    }
    .bundle-card img { max-width: 30px; height: auto; }
    .epin { font-weight: bold; font-size: 12px; margin: 2px 0; }
    .sn { font-size: 9px; color: #555; }
    .brand-name {
        font-size: 9px; font-weight: 800; color: #1a202c;
        margin-top: 1px; border-top: 1px dashed #eee; padding-top: 1px;
    }
    .instruction { font-size: 8px; margin-top: 2px; line-height: 1; }
    @media print {
        .pk-batch-scroll { overflow: visible; padding: 0; }
        .card-grid { box-shadow: none; margin: 0; padding: 5mm; page-break-after: always; }
    }
</style>
<?php bc_app_sidebar(array('active' => 'PrintHub.php')); ?>
<?php bc_app_topbar(array('title' => $init_meta['title'], 'crumb' => $init_meta['crumb'])); ?>

<div class="pk-spa-root" data-pk-spa-root="printhub">

    <!-- VIEW: PRINTHUB MATRIX (DEFAULT) -->
    <section class="pk-spa-panel" data-pk-panel="hub"<?php echo $initial_view !== 'hub' ? ' hidden' : ''; ?>>
        <div class="pk-hub__hero">
            <h1><i class="bi bi-printer" aria-hidden="true"></i> Digital Vending Center</h1>
            <p>Generate and print top-up cards for every VTU service. Quick, easy, and professional.</p>
            <p style="margin-top:14px;">
                <a href="PrintHub.php?view=history" data-pk-spa-go="history" class="btn btn-light rounded-pill px-4">
                    <i class="bi bi-clock-history me-2" aria-hidden="true"></i>Printing History
                </a>
            </p>
        </div>

        <div class="pk-matrix">
            <?php foreach ($enabled_services as $skey => $smeta): ?>
            <a class="pk-matrix__card" href="PrintHub.php?type=<?php echo htmlspecialchars($skey, ENT_QUOTES, 'UTF-8'); ?>" data-pk-spa-go="<?php echo htmlspecialchars($skey, ENT_QUOTES, 'UTF-8'); ?>">
                <span class="pk-matrix__icon"><i class="bi bi-<?php echo htmlspecialchars($smeta['icon'], ENT_QUOTES, 'UTF-8'); ?>" aria-hidden="true"></i></span>
                <span class="pk-matrix__label"><?php echo htmlspecialchars($smeta['label'], ENT_QUOTES, 'UTF-8'); ?><small style="display:block;font-weight:500;opacity:.65;"><?php echo htmlspecialchars($smeta['sub'], ENT_QUOTES, 'UTF-8'); ?></small></span>
                <span class="pk-matrix__go"><i class="bi bi-arrow-right-circle" aria-hidden="true"></i></span>
            </a>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- VIEWS: PRE-RENDERED SERVICE PANELS (MICROSECOND INSTANT SWITCHING) -->
    <?php foreach ($enabled_services as $skey => $smeta):
        $svc_plans = $plans_by_service[$skey] ?? array();
    ?>
    <section class="pk-spa-panel section dashboard" data-pk-panel="<?php echo htmlspecialchars($skey, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $initial_view !== $skey ? ' hidden' : ''; ?>>
        <div class="row mb-4">
            <div class="col-12">
                <div class="card bg-primary text-white shadow-sm border-0 rounded-4">
                    <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center">
                        <div class="d-flex align-items-center gap-3">
                            <div class="bg-white bg-opacity-20 p-2 rounded-3">
                                <i class="bi bi-wallet2 fs-5 text-white"></i>
                            </div>
                            <div>
                                <div class="fw-semibold opacity-75 text-uppercase ls-1" style="font-size: 10px;">Balance</div>
                                <div class="h5 fw-bold mb-0">&#8358;<span data-pk-balance-value="1"><?php echo htmlspecialchars($live_balance_str, ENT_QUOTES, 'UTF-8'); ?></span></div>
                            </div>
                        </div>
                        <div class="d-flex gap-2">
                            <a href="Fund.php" class="btn btn-light btn-sm rounded-pill py-1 px-3 fw-bold shadow-sm" style="font-size: 11px;">Fund Wallet</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-lg-8">
                <div class="pk-ph-bar">
                    <h5 class="fw-bold m-0">Print <?php echo htmlspecialchars(ucwords($skey), ENT_QUOTES, 'UTF-8'); ?> Cards</h5>
                    <div class="pk-ph-bar__actions">
                        <a href="PrintHub.php" data-pk-spa-go="hub" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                            <i class="bi bi-grid me-1" aria-hidden="true"></i>All Services
                        </a>
                        <a href="PrintHub.php?view=history" data-pk-spa-go="history" data-pk-hist-jump="<?php echo htmlspecialchars($skey, ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                            View History
                        </a>
                    </div>
                </div>

                <div class="card shadow-sm border-0 p-4">
                    <form method="post" action="PrintHub.php" data-pk-ph-form="buy" data-pk-ph-stype="<?php echo htmlspecialchars($skey, ENT_QUOTES, 'UTF-8'); ?>" data-bc-nolock="1">
                        <input type="hidden" name="service_type" value="<?php echo htmlspecialchars($skey, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="buy-bundle-card" value="1">
                        <input type="hidden" name="network" value="" data-pk-ph-network-input="1" required>

                        <div class="carrier-grid d-flex flex-wrap justify-content-center gap-3 mb-4">
                            <?php foreach ($smeta['logos'] as $lg): ?>
                                <img alt="<?php echo htmlspecialchars($lg['label'], ENT_QUOTES, 'UTF-8'); ?>"
                                     src="<?php echo htmlspecialchars($lg['img'], ENT_QUOTES, 'UTF-8'); ?>"
                                     data-pk-ph-logo="<?php echo htmlspecialchars($lg['key'], ENT_QUOTES, 'UTF-8'); ?>"
                                     class="network-logo rounded-4 border p-2">
                            <?php endforeach; ?>
                        </div>

                        <div class="mb-3" <?php echo ($skey !== 'data') ? 'style="display:none;"' : ''; ?>>
                            <label class="form-label small fw-bold text-uppercase">Type / Category</label>
                            <select name="data_type" class="form-select form-control-lg" data-pk-ph-dtype="1">
                                <?php if ($skey === 'data'): ?>
                                    <option value="">Select Type</option>
                                    <?php
                                    $first_dtype_selected = false;
                                    $has_sme = isServiceEnabled('sme-data', $vid);
                                    foreach ($data_type_labels as $dt_key => $dt_label):
                                        if (!isServiceEnabled($dt_key, $vid)) continue;
                                        $sel = $has_sme ? ($dt_key === 'sme-data') : (!$first_dtype_selected);
                                        if ($sel) $first_dtype_selected = true;
                                    ?>
                                        <option value="<?php echo htmlspecialchars($dt_key, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $sel ? 'selected' : ''; ?>><?php echo htmlspecialchars($dt_label, ENT_QUOTES, 'UTF-8'); ?></option>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <option value="<?php echo htmlspecialchars($skey, ENT_QUOTES, 'UTF-8'); ?>" selected><?php echo htmlspecialchars(ucwords($skey), ENT_QUOTES, 'UTF-8'); ?></option>
                                <?php endif; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-bold text-uppercase">Select Plan / Value</label>
                            <select name="plan_id" class="form-select form-control-lg" data-pk-ph-plan="1" required>
                                <option value="">Select a provider logo above first</option>
                            </select>
                            <script type="application/json" data-pk-ph-plans-json="1"><?php echo json_encode($svc_plans, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></script>
                        </div>

                        <div class="row mb-3">
                            <div class="col-md-6 mb-3 mb-md-0">
                                <label class="form-label small fw-bold text-uppercase">Brand Name (Optional)</label>
                                <input type="text" name="business_name" class="form-control form-control-lg" placeholder="Your Business Name">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-uppercase">Selling Price (Optional)</label>
                                <input type="number" name="display_price" class="form-control form-control-lg" placeholder="Price to show on card">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-bold text-uppercase">Quantity (Max 40)</label>
                            <input type="number" name="quantity" class="form-control form-control-lg" min="1" max="40" value="1" data-pk-ph-qty="1" required>
                        </div>

                        <div class="pk-ph-total" data-pk-ph-total-wrap="1" hidden>
                            <span>Estimated Cost</span>
                            <strong data-pk-ph-total="1">&#8358;0.00</strong>
                        </div>

                        <button type="submit" name="buy-bundle-card" class="btn btn-primary btn-lg w-100 shadow-sm" data-pk-ph-submit="1">
                            GENERATE EPINs
                        </button>
                    </form>
                </div>
            </div>

            <?php if ($ussd_state['code'] !== '' && $ussd_state['mode'] !== 'SMS Bridge Only' && $ussd_state['mode'] !== 'SMS Only'): ?>
            <div class="col-lg-4">
                <div class="card shadow-sm border-0 p-4 text-center" data-pk-ussd-card="1">
                    <div class="d-flex align-items-center justify-content-center mb-3">
                        <div class="rounded-circle bg-primary bg-opacity-10 p-3 text-primary">
                            <i class="bi bi-phone-vibrate fs-3"></i>
                        </div>
                    </div>
                    <h5 class="fw-bold mb-2">USSD Card Redemption</h5>
                    <p class="text-muted small mb-4">
                        Dial code directly from any mobile phone to instantly redeem your cards. No app or internet connection required.
                    </p>
                    <div class="pk-ussd-active-box" <?php echo $ussd_state['activated'] ? '' : 'hidden'; ?>>
                        <div class="bg-success bg-opacity-10 text-success rounded-3 p-3 mb-3 border border-success border-opacity-25">
                            <div class="small fw-bold text-uppercase tracking-wider mb-1">Status: Active</div>
                            <div class="fs-4 fw-bold font-monospace" data-pk-ussd-code="1"><?php echo htmlspecialchars($ussd_state['code'], ENT_QUOTES, 'UTF-8'); ?></div>
                            <div class="small text-muted mt-1">Shortcode for card redemption</div>
                        </div>
                        <p class="text-muted small mb-0">Dial the code above and enter card EPIN when prompted.</p>
                    </div>
                    <div class="pk-ussd-inactive-box" <?php echo $ussd_state['activated'] ? 'hidden' : ''; ?>>
                        <div class="bg-warning bg-opacity-10 text-warning-emphasis rounded-3 p-3 mb-4 border border-warning border-opacity-25">
                            <div class="small fw-bold text-uppercase tracking-wider mb-1">Status: Inactive</div>
                            <div class="small">Activation Fee: <strong>&#8358;<?php echo number_format($ussd_state['fee'], 2); ?></strong></div>
                        </div>
                        <form method="post" action="PrintHub.php" data-pk-ph-form="ussd" data-bc-nolock="1">
                            <input type="hidden" name="service_type" value="<?php echo htmlspecialchars($skey, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="activate-ussd-channel" value="1">
                            <button type="submit" name="activate-ussd-channel" class="btn btn-primary w-100 py-2.5 rounded-3 fw-semibold shadow-sm">
                                ACTIVATE USSD CHANNEL
                            </button>
                        </form>
                        <p class="text-muted small mt-3 mb-0">Fee is charged once from your wallet balance.</p>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </section>
    <?php endforeach; ?>

    <!-- VIEW: PRINTING HISTORY -->
    <section class="pk-spa-panel section dashboard" data-pk-panel="history"<?php echo $initial_view !== 'history' ? ' hidden' : ''; ?>>
        <div class="pk-ph-bar">
            <h5 class="fw-bold m-0">Printed Card Batch History</h5>
            <div class="pk-ph-bar__actions">
                <a href="PrintHub.php" data-pk-spa-go="hub" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                    <i class="bi bi-grid me-1" aria-hidden="true"></i>All PrintHub Services
                </a>
            </div>
        </div>
        <div class="card info-card px-4 py-4">
            <div class="pk-ph-filters">
                <button type="button" class="pk-ph-filter-btn is-active" data-pk-hist-filter="all">All</button>
                <?php foreach ($enabled_services as $skey => $smeta): ?>
                    <button type="button" class="pk-ph-filter-btn" data-pk-hist-filter="<?php echo htmlspecialchars($skey, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($smeta['label'], ENT_QUOTES, 'UTF-8'); ?></button>
                <?php endforeach; ?>
                <input type="search" class="form-control form-control-sm ms-auto" style="max-width:240px;" placeholder="Search batch, network, plan..." data-pk-hist-q="1">
            </div>
            <div class="table-responsive">
                <table class="table table-striped">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Batch Ref</th>
                            <th>Service</th>
                            <th>Network</th>
                            <th>Plan</th>
                            <th>Quantity</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody data-pk-hist-tbody="1">
                        <?php echo $history_rows_html; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- VIEW: PRINTABLE BATCH CARDS -->
    <section class="pk-spa-panel" data-pk-panel="batch"<?php echo $initial_view !== 'batch' ? ' hidden' : ''; ?>>
        <div class="pk-ph-bar no-print">
            <div>
                <h5 class="fw-bold m-0">Printable Card Sheet <span class="text-muted small" data-pk-batch-title="1"><?php echo htmlspecialchars($initial_batch_ref, ENT_QUOTES, 'UTF-8'); ?></span></h5>
            </div>
            <div class="pk-ph-bar__actions">
                <button type="button" class="btn btn-primary btn-sm rounded-pill px-3" onclick="window.print()">
                    <i class="bi bi-printer me-1" aria-hidden="true"></i>Print Cards (A4)
                </button>
                <a href="PrintHub.php?type=<?php echo htmlspecialchars($initial_batch_stype, ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm rounded-pill px-3" data-pk-batch-back="1" data-pk-spa-go="<?php echo htmlspecialchars(isset($enabled_services[$initial_batch_stype]) ? $initial_batch_stype : 'hub', ENT_QUOTES, 'UTF-8'); ?>">
                    Back to Purchase
                </a>
                <a href="PrintHub.php?view=history" class="btn btn-outline-primary btn-sm rounded-pill px-3" data-pk-spa-go="history">
                    History
                </a>
            </div>
        </div>
        <div class="pk-batch-scroll">
            <div data-pk-batch-mount="1"><?php echo $initial_batch_html; ?></div>
        </div>
    </section>

</div>

<script>
(function () {
    'use strict';
    var root = document.querySelector('[data-pk-spa-root="printhub"]');
    if (!root) return;

    var viewMeta = <?php echo json_encode($view_meta, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var topTitle = document.getElementById('pkAppTopTitle');
    var topCrumb = document.getElementById('pkAppTopCrumb');
    var panels = root.querySelectorAll('[data-pk-panel]');
    var activeView = <?php echo json_encode($initial_view); ?>;
    var activeHistFilter = 'all';

    function formatNaira(num) {
        var n = Number(num) || 0;
        return n.toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function applyHistoryFilters() {
        var tbody = root.querySelector('[data-pk-hist-tbody]');
        var qInput = root.querySelector('[data-pk-hist-q]');
        if (!tbody) return;
        var q = qInput ? String(qInput.value || '').trim().toLowerCase() : '';
        tbody.querySelectorAll('tr[data-pk-hist-type]').forEach(function (tr) {
            var typeOk = (activeHistFilter === 'all' || tr.getAttribute('data-pk-hist-type') === activeHistFilter);
            var qOk = (!q || String(tr.getAttribute('data-pk-hist-search') || '').indexOf(q) !== -1);
            tr.style.display = (typeOk && qOk) ? '' : 'none';
        });
        root.querySelectorAll('[data-pk-hist-filter]').forEach(function (btn) {
            btn.classList.toggle('is-active', btn.getAttribute('data-pk-hist-filter') === activeHistFilter);
        });
    }

    function openView(viewKey, pushUrl, optHistFilter) {
        var targetPanel = root.querySelector('[data-pk-panel="' + viewKey + '"]');
        if (!targetPanel) {
            viewKey = 'hub';
            targetPanel = root.querySelector('[data-pk-panel="hub"]');
        }
        activeView = viewKey;
        Array.prototype.forEach.call(panels, function (p) {
            p.hidden = (p !== targetPanel);
        });

        if (viewKey === 'history' && typeof optHistFilter === 'string') {
            activeHistFilter = viewMeta[optHistFilter] ? optHistFilter : 'all';
            applyHistoryFilters();
        }

        var meta = viewMeta[viewKey] || viewMeta.hub;
        if (topTitle) topTitle.textContent = meta.title;
        if (topCrumb) topCrumb.textContent = meta.crumb;
        if (typeof window.pkQuickDockSync === 'function') {
            window.pkQuickDockSync(viewKey, meta.dock);
        }
        if (typeof window.pkQuickPopClose === 'function') {
            window.pkQuickPopClose();
        }

        if (pushUrl && window.history && typeof window.history.pushState === 'function') {
            var nextUrl = 'PrintHub.php';
            var stateObj = { view: viewKey };
            if (viewKey === 'history') nextUrl = 'PrintHub.php?view=history';
            else if (viewKey === 'batch' && typeof pushUrl === 'string' && pushUrl !== '1') {
                nextUrl = 'PrintHub.php?batch=' + encodeURIComponent(pushUrl);
                stateObj.batch = pushUrl;
            }
            else if (viewKey !== 'hub' && viewKey !== 'batch') nextUrl = 'PrintHub.php?type=' + encodeURIComponent(viewKey);
            try {
                window.history.pushState(stateObj, '', nextUrl);
            } catch (e) {}
        }
        window.scrollTo({ top: 0, behavior: 'auto' });
    }

    // Wire all SPA view links (inside cards, hero, subbars, AND footer center pop-up)
    document.addEventListener('click', function (e) {
        var trigger = e.target.closest('[data-pk-spa-go]');
        if (!trigger) return;
        var targetView = trigger.getAttribute('data-pk-spa-go');
        if (!targetView) return;
        e.preventDefault();
        var histJump = trigger.getAttribute('data-pk-hist-jump') || null;
        openView(targetView, true, histJump || (targetView === 'history' ? 'all' : null));
    });

    window.addEventListener('popstate', function (e) {
        if (e.state && e.state.view) {
            openView(e.state.view, false);
        } else {
            var params = new URLSearchParams(window.location.search);
            if (params.get('view') === 'history') openView('history', false);
            else if (params.get('type')) openView(params.get('type'), false);
            else openView('hub', false);
        }
    });

    // Scoped plan filtering + logo selection + live price calculation per service panel
    root.querySelectorAll('[data-pk-ph-form="buy"]').forEach(function (form) {
        var stype = form.getAttribute('data-pk-ph-stype') || 'data';
        var netInput = form.querySelector('[data-pk-ph-network-input]');
        var dtypeSelect = form.querySelector('[data-pk-ph-dtype]');
        var planSelect = form.querySelector('[data-pk-ph-plan]');
        var qtyInput = form.querySelector('[data-pk-ph-qty]');
        var totalWrap = form.querySelector('[data-pk-ph-total-wrap]');
        var totalEl = form.querySelector('[data-pk-ph-total]');
        var plansJsonEl = form.querySelector('[data-pk-ph-plans-json]');
        var allPlans = [];
        try { allPlans = JSON.parse((plansJsonEl && plansJsonEl.textContent) || '[]'); } catch (e) { allPlans = []; }

        function updateEstimatedTotal() {
            if (!planSelect || !qtyInput || !totalWrap || !totalEl) return;
            var opt = planSelect.options[planSelect.selectedIndex];
            var unit = opt ? parseFloat(opt.getAttribute('data-price') || '0') : 0;
            var qty = Math.max(1, Math.min(40, parseInt(qtyInput.value || '1', 10) || 1));
            if (unit > 0) {
                totalWrap.hidden = false;
                totalEl.textContent = '\u20A6' + formatNaira(unit * qty);
            } else {
                totalWrap.hidden = true;
            }
        }

        function rebuildPlans() {
            if (!planSelect) return;
            var net = netInput ? netInput.value : '';
            var dt = dtypeSelect ? dtypeSelect.value : stype;
            planSelect.innerHTML = '';
            var placeholder = document.createElement('option');
            placeholder.value = '';
            placeholder.textContent = net ? 'Select Option' : 'Select a provider logo above first';
            planSelect.appendChild(placeholder);

            if (net) {
                allPlans.forEach(function (pl) {
                    var typeMatches = (pl.dtype === dt) || (stype !== 'data' && (!pl.dtype || pl.dtype === stype));
                    if (pl.network === net && typeMatches) {
                        var o = document.createElement('option');
                        o.value = String(pl.id);
                        o.textContent = pl.label;
                        o.setAttribute('data-price', String(pl.price));
                        planSelect.appendChild(o);
                    }
                });
            }
            updateEstimatedTotal();
        }

        form.querySelectorAll('[data-pk-ph-logo]').forEach(function (logo) {
            logo.addEventListener('click', function () {
                var selectedNet = logo.getAttribute('data-pk-ph-logo') || '';
                if (netInput) netInput.value = selectedNet;
                form.querySelectorAll('[data-pk-ph-logo]').forEach(function (other) {
                    var active = (other === logo);
                    other.classList.toggle('selected', active);
                    other.style.filter = active ? 'none' : 'grayscale(100%) opacity(0.4)';
                });
                rebuildPlans();
            });
        });

        if (dtypeSelect) dtypeSelect.addEventListener('change', rebuildPlans);
        if (planSelect) planSelect.addEventListener('change', updateEstimatedTotal);
        if (qtyInput) qtyInput.addEventListener('input', updateEstimatedTotal);

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (netInput && !netInput.value) {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({ icon: 'warning', title: 'Select Provider', text: 'Please select a network/provider logo first.' });
                } else {
                    alert('Please select a network/provider logo first.');
                }
                return;
            }
            var btn = form.querySelector('[data-pk-ph-submit]');
            var origHtml = btn ? btn.innerHTML : '';
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Generating&hellip;';
            }

            var fd = new FormData(form);
            fd.append('ajax', '1');
            fetch('PrintHub.php', {
                method: 'POST',
                credentials: 'same-origin',
                body: fd
            })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data && typeof data.balance === 'string') {
                    root.querySelectorAll('[data-pk-balance-value]').forEach(function (el) {
                        el.textContent = data.balance;
                    });
                }
                if (data && data.ok) {
                    if (data.history_rows_html) {
                        var tbody = root.querySelector('[data-pk-hist-tbody]');
                        if (tbody) tbody.innerHTML = data.history_rows_html;
                    }
                    if (data.batch_html) {
                        var mount = root.querySelector('[data-pk-batch-mount]');
                        var titleEl = root.querySelector('[data-pk-batch-title]');
                        var backEl = root.querySelector('[data-pk-batch-back]');
                        if (mount) mount.innerHTML = data.batch_html;
                        if (titleEl) titleEl.textContent = data.batch || '';
                        if (backEl) backEl.setAttribute('data-pk-spa-go', stype);
                    }
                    form.reset();
                    if (netInput) netInput.value = '';
                    form.querySelectorAll('[data-pk-ph-logo]').forEach(function (lg) {
                        lg.classList.remove('selected');
                        lg.style.filter = '';
                    });
                    rebuildPlans();

                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'success',
                            title: 'Cards Generated!',
                            text: data.message || 'Cards generated successfully.',
                            showCancelButton: true,
                            confirmButtonText: 'View & Print Cards',
                            cancelButtonText: 'Stay Here'
                        }).then(function (res) {
                            if (res.isConfirmed && data.batch_html) {
                                openView('batch', data.batch || true);
                            }
                        });
                    } else if (data.batch_html) {
                        openView('batch', data.batch || true);
                    }
                } else {
                    var errMsg = (data && data.message) || 'Transaction failed. Please try again.';
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({ icon: 'error', title: 'Failed', text: errMsg });
                    } else {
                        alert(errMsg);
                    }
                }
            })
            .catch(function () {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({ icon: 'error', title: 'Network Error', text: 'Could not reach server. Please try again.' });
                } else {
                    alert('Could not reach server. Please try again.');
                }
            })
            .finally(function () {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
            });
        });
    });

    // USSD activation AJAX
    root.querySelectorAll('[data-pk-ph-form="ussd"]').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var btn = form.querySelector('button[type="submit"]');
            var origHtml = btn ? btn.innerHTML : '';
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Activating&hellip;';
            }
            var fd = new FormData(form);
            fd.append('ajax', '1');
            fetch('PrintHub.php', {
                method: 'POST',
                credentials: 'same-origin',
                body: fd
            })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data && typeof data.balance === 'string') {
                    root.querySelectorAll('[data-pk-balance-value]').forEach(function (el) {
                        el.textContent = data.balance;
                    });
                }
                if (data && data.ok) {
                    root.querySelectorAll('[data-pk-ussd-card]').forEach(function (card) {
                        var actBox = card.querySelector('.pk-ussd-active-box');
                        var inactBox = card.querySelector('.pk-ussd-inactive-box');
                        if (actBox) actBox.hidden = false;
                        if (inactBox) inactBox.hidden = true;
                    });
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({ icon: 'success', title: 'Activated!', text: data.message });
                    }
                } else {
                    var msg = (data && data.message) || 'Activation failed.';
                    if (typeof Swal !== 'undefined') Swal.fire({ icon: 'error', title: 'Failed', text: msg });
                    else alert(msg);
                }
            })
            .catch(function () {
                if (typeof Swal !== 'undefined') Swal.fire({ icon: 'error', title: 'Error', text: 'Could not reach server.' });
            })
            .finally(function () {
                if (btn) {
                    btn.disabled = false;
                    btn.innerHTML = origHtml;
                }
            });
        });
    });

    // History filter pills + search + instant View/Print loader
    root.querySelectorAll('[data-pk-hist-filter]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            activeHistFilter = btn.getAttribute('data-pk-hist-filter') || 'all';
            applyHistoryFilters();
        });
    });
    var qInput = root.querySelector('[data-pk-hist-q]');
    if (qInput) qInput.addEventListener('input', applyHistoryFilters);

    root.addEventListener('click', function (e) {
        var batchBtn = e.target.closest('[data-pk-batch-ref]');
        if (!batchBtn) return;
        var batchRef = batchBtn.getAttribute('data-pk-batch-ref') || '';
        if (!batchRef) return;
        var origText = batchBtn.textContent;
        batchBtn.disabled = true;
        batchBtn.textContent = 'Loading...';
        fetch('PrintHub.php?ajax_batch=' + encodeURIComponent(batchRef), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data && data.ok) {
                    var mount = root.querySelector('[data-pk-batch-mount]');
                    var titleEl = root.querySelector('[data-pk-batch-title]');
                    var backEl = root.querySelector('[data-pk-batch-back]');
                    if (mount) mount.innerHTML = data.batch_html || '';
                    if (titleEl) titleEl.textContent = data.batch || '';
                    if (backEl) backEl.setAttribute('data-pk-spa-go', data.service_type || 'hub');
                    openView('batch', data.batch || batchRef);
                } else {
                    var msg = (data && data.message) || 'Batch not found.';
                    if (typeof Swal !== 'undefined') Swal.fire({ icon: 'error', title: 'Error', text: msg });
                    else alert(msg);
                }
            })
            .catch(function () {
                if (typeof Swal !== 'undefined') Swal.fire({ icon: 'error', title: 'Error', text: 'Could not load card batch.' });
            })
            .finally(function () {
                batchBtn.disabled = false;
                batchBtn.textContent = origText;
            });
    });
})();
</script>

<?php
bc_app_foot(array(
    'quick_nav' => array(
        'label'       => 'PrintHub',
        'icon'        => 'printer',
        'active_view' => $initial_view,
        'items'       => $quick_items,
    ),
));
?>
