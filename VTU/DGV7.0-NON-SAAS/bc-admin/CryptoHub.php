<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-admin-config.php");
include("../func/bc-crypto-func.php");
require_once __DIR__ . '/../func/bc-crypto-a2p.php';
require_once __DIR__ . '/../func/bc-blockpayne.php';
include_once(__DIR__ . "/../func/bc-pricing-notifications.php");

$vid = (int)$get_logged_admin_details['id'];
$adminEmail = (string)($get_logged_admin_details['email'] ?? '');
$activeAdminTab = in_array(($_GET['tab'] ?? 'desk'), ['desk', 'rates', 'logs'], true) ? $_GET['tab'] : 'desk';
$crypto_factor_required = true;
if (function_exists('bc_action_channels')) {
    try {
        $crypto_ch = bc_action_channels('sas_vendors', $get_logged_admin_details);
        $crypto_factor_required = !empty($crypto_ch['google']) || !empty($crypto_ch['email']);
    } catch (Throwable $e) { $crypto_factor_required = true; }
}

// §29: emailed step-up code sender for approvals.
if (isset($_POST['send_stepup_code'])) {
    if (function_exists('bc_validate_csrf')) bc_validate_csrf();
    $send_err = function_exists('bc_stepup_send_email_otp')
        ? bc_stepup_send_email_otp($vid, $adminEmail, $adminEmail, 'crypto_withdrawal_approve', 'Crypto Hub Order Approval')
        : 'Verification is unavailable.';
    $_SESSION['product_purchase_response'] = $send_err === '' ? "Verification code sent to your email." : "Error: $send_err";
    header("Location: CryptoHub.php?tab=" . urlencode($activeAdminTab));
    exit();
}

// Refresh live rates on demand
if (isset($_POST['refresh_live_rates'])) {
    if (function_exists('bc_validate_csrf')) bc_validate_csrf();
    $bundle = bc_crypto_a2p_all_quotes($vid, true);
    $src = $bundle['rates']['source'] ?? 'manual';
    $_SESSION['product_purchase_response'] = ($src === 'live')
        ? "Live market rates refreshed (1 USD = ₦" . number_format((float)$bundle['rates']['usd_ngn'], 2) . ")."
        : "Live feed unreachable; using cached/configured rates (1 USD = ₦" . number_format((float)$bundle['rates']['usd_ngn'], 2) . ").";
    header("Location: CryptoHub.php?tab=rates");
    exit();
}

// Save A2P / P2A Desk configuration (Rates, Markups, Deposit Wallets)
if (isset($_POST['save_a2p_config'])) {
    if (function_exists('bc_validate_csrf')) bc_validate_csrf();
    $curCfg = bc_crypto_a2p_get_config($vid);
    $catalogue = bc_crypto_a2p_catalogue();

    $newCfg = $curCfg;
    $newCfg['rate_mode'] = (($_POST['rate_mode'] ?? 'live') === 'manual') ? 'manual' : 'live';
    $usdNgn = (float)($_POST['usd_ngn_rate'] ?? $curCfg['usd_ngn_rate']);
    if ($usdNgn > 0) $newCfg['usd_ngn_rate'] = round($usdNgn, 4);
    $newCfg['buy_markup_pct'] = max(0.0, min(50.0, round((float)($_POST['buy_markup_pct'] ?? $curCfg['buy_markup_pct']), 2)));
    $newCfg['sell_markdown_pct'] = max(0.0, min(50.0, round((float)($_POST['sell_markdown_pct'] ?? $curCfg['sell_markdown_pct']), 2)));
    $newCfg['swap_fee_pct'] = max(0.0, min(25.0, round((float)($_POST['swap_fee_pct'] ?? $curCfg['swap_fee_pct']), 2)));
    $minNgn = max(100.0, round((float)($_POST['min_trade_ngn'] ?? $curCfg['min_trade_ngn']), 2));
    $maxNgn = max($minNgn, round((float)($_POST['max_trade_ngn'] ?? $curCfg['max_trade_ngn']), 2));
    $newCfg['min_trade_ngn'] = $minNgn;
    $newCfg['max_trade_ngn'] = $maxNgn;
    $newCfg['desk_notice'] = substr(trim(strip_tags((string)($_POST['desk_notice'] ?? $curCfg['desk_notice']))), 0, 500);

    $postedAssets = $_POST['assets'] ?? [];
    foreach ($catalogue as $code => $meta) {
        $in = is_array($postedAssets[$code] ?? null) ? $postedAssets[$code] : [];
        $manualUsd = isset($in['manual_usd_price']) && is_numeric($in['manual_usd_price']) && (float)$in['manual_usd_price'] > 0
            ? (float)$in['manual_usd_price']
            : (float)($curCfg['assets'][$code]['manual_usd_price'] ?? $meta['default_usd']);
        $manualBuyNgn = isset($in['manual_buy_ngn']) && is_numeric($in['manual_buy_ngn']) && (float)$in['manual_buy_ngn'] > 0
            ? round((float)$in['manual_buy_ngn'], 4)
            : 0.0;
        $manualSellNgn = isset($in['manual_sell_ngn']) && is_numeric($in['manual_sell_ngn']) && (float)$in['manual_sell_ngn'] > 0
            ? round((float)$in['manual_sell_ngn'], 4)
            : 0.0;
        $newCfg['assets'][$code] = [
            'enabled' => !empty($in['enabled']),
            'buy_enabled' => !empty($in['buy_enabled']),
            'sell_enabled' => !empty($in['sell_enabled']),
            'swap_enabled' => !empty($in['swap_enabled']),
            'deposit_address' => substr(trim(strip_tags((string)($in['deposit_address'] ?? ''))), 0, 128),
            'network_note' => substr(trim(strip_tags((string)($in['network_note'] ?? ''))), 0, 160),
            'manual_usd_price' => $manualUsd,
            'manual_buy_ngn' => $manualBuyNgn,
            'manual_sell_ngn' => $manualSellNgn,
        ];
    }

    $savedOk = bc_crypto_a2p_save_config($vid, $newCfg);
    if ($savedOk) {
        $crypto_changes = [];
        if ($newCfg['rate_mode'] === 'manual' && abs((float)$newCfg['usd_ngn_rate'] - (float)($curCfg['usd_ngn_rate'] ?? 0)) >= 0.01) {
            $old_r = (float)($curCfg['usd_ngn_rate'] ?? 0);
            $new_r = (float)$newCfg['usd_ngn_rate'];
            $crypto_changes[] = ['label' => 'USD/NGN Desk Rate', 'old' => bc_pricing_fmt_ngn($old_r), 'new' => bc_pricing_fmt_ngn($new_r), 'favorable' => ($new_r < $old_r)];
        }
        if (abs((float)$newCfg['buy_markup_pct'] - (float)($curCfg['buy_markup_pct'] ?? 0)) >= 0.005) {
            $old_m = (float)($curCfg['buy_markup_pct'] ?? 0);
            $new_m = (float)$newCfg['buy_markup_pct'];
            $crypto_changes[] = ['label' => 'Crypto Buy Markup', 'old' => bc_pricing_fmt_pct($old_m), 'new' => bc_pricing_fmt_pct($new_m), 'favorable' => ($new_m < $old_m)];
        }
        if (abs((float)$newCfg['sell_markdown_pct'] - (float)($curCfg['sell_markdown_pct'] ?? 0)) >= 0.005) {
            $old_s = (float)($curCfg['sell_markdown_pct'] ?? 0);
            $new_s = (float)$newCfg['sell_markdown_pct'];
            $crypto_changes[] = ['label' => 'Crypto Sell Spread', 'old' => bc_pricing_fmt_pct($old_s), 'new' => bc_pricing_fmt_pct($new_s), 'favorable' => ($new_s < $old_s)];
        }
        if (abs((float)$newCfg['swap_fee_pct'] - (float)($curCfg['swap_fee_pct'] ?? 0)) >= 0.005) {
            $old_sw = (float)($curCfg['swap_fee_pct'] ?? 0);
            $new_sw = (float)$newCfg['swap_fee_pct'];
            $crypto_changes[] = ['label' => 'Crypto Swap Fee', 'old' => bc_pricing_fmt_pct($old_sw), 'new' => bc_pricing_fmt_pct($new_sw), 'favorable' => ($new_sw < $old_sw)];
        }
        $enabled_assets = [];
        $disabled_assets = [];
        foreach ($catalogue as $code => $meta) {
            $prev_a = $curCfg['assets'][$code] ?? [];
            $now_a = $newCfg['assets'][$code] ?? [];
            $was_on = !empty($prev_a['enabled']);
            $is_on = !empty($now_a['enabled']);
            if ($was_on !== $is_on) {
                if ($is_on) $enabled_assets[] = strtoupper($code);
                else $disabled_assets[] = strtoupper($code);
            }
            $old_bn = (float)($prev_a['manual_buy_ngn'] ?? 0);
            $new_bn = (float)($now_a['manual_buy_ngn'] ?? 0);
            if (($old_bn > 0 || $new_bn > 0) && abs($new_bn - $old_bn) >= 0.01) {
                $crypto_changes[] = ['label' => strtoupper($code) . ' Manual Buy Rate', 'old' => ($old_bn > 0 ? bc_pricing_fmt_ngn($old_bn) : 'Auto'), 'new' => ($new_bn > 0 ? bc_pricing_fmt_ngn($new_bn) : 'Auto'), 'favorable' => ($new_bn > 0 && ($old_bn <= 0 || $new_bn < $old_bn))];
            }
            $old_sn = (float)($prev_a['manual_sell_ngn'] ?? 0);
            $new_sn = (float)($now_a['manual_sell_ngn'] ?? 0);
            if (($old_sn > 0 || $new_sn > 0) && abs($new_sn - $old_sn) >= 0.01) {
                $crypto_changes[] = ['label' => strtoupper($code) . ' Manual Sell Rate', 'old' => ($old_sn > 0 ? bc_pricing_fmt_ngn($old_sn) : 'Auto'), 'new' => ($new_sn > 0 ? bc_pricing_fmt_ngn($new_sn) : 'Auto'), 'favorable' => ($new_sn > 0 && ($old_sn <= 0 || $new_sn > $old_sn))];
            }
        }
        if (!empty($crypto_changes)) {
            bc_pricing_notify_changes($connection_server, $vid, 'crypto_hub', $crypto_changes);
        }
        if (!empty($enabled_assets)) {
            bc_pricing_notify_status($connection_server, $vid, 'crypto_hub', 'Crypto Hub (' . implode(', ', $enabled_assets) . ')', true);
        }
        if (!empty($disabled_assets)) {
            bc_pricing_notify_status($connection_server, $vid, 'crypto_hub', 'Crypto Hub (' . implode(', ', $disabled_assets) . ')', false);
        }

        $bpCfgSave = function_exists('bc_bp_get_config') ? bc_bp_get_config($vid) : [];
        if (function_exists('bc_sec_audit')) {
            bc_sec_audit($vid, 'admin', $adminEmail, 'crypto_a2p_config_save', 'crypto_a2p', !empty($bpCfgSave['enabled']) ? 'Updated rates, markups, and BlockPayne asset routing' : 'Updated rates, markups, and deposit wallets');
        }
        $_SESSION['product_purchase_response'] = !empty($bpCfgSave['enabled'])
            ? "CryptoHub rates, markup fees, and BlockPayne asset routing saved."
            : "CryptoHub rates, markup fees, and deposit wallets saved.";
    } else {
        $_SESSION['product_purchase_response'] = "Error: Unable to save CryptoHub settings. Please verify database connectivity and sas_settings table.";
    }
    header("Location: CryptoHub.php?tab=rates");
    exit();
}

// Save BlockPayne Gateway settings (Direct Non-Custodial & Custodial NOWPayments rails)
if (isset($_POST['save_blockpayne_config'])) {
    if (function_exists('bc_validate_csrf')) bc_validate_csrf();
    $bpSave = bc_bp_save_config($connection_server, $vid, $_POST);
    if (!empty($bpSave['ok']) && function_exists('bc_sec_audit')) {
        bc_sec_audit($vid, 'admin', $adminEmail, 'blockpayne_config_save', 'blockpayne', $bpSave['message']);
    }
    $_SESSION['product_purchase_response'] = (!empty($bpSave['ok']) ? '' : 'Error: ') . ($bpSave['message'] ?? 'Unable to save BlockPayne settings.');
    header("Location: CryptoHub.php?tab=rates#blockpayneSettings");
    exit();
}

// Test BlockPayne connection, prefund balance, and NOWPayments custodial rail status
if (isset($_POST['test_blockpayne_connection'])) {
    if (function_exists('bc_validate_csrf')) bc_validate_csrf();
    $bpCfgProbe = bc_bp_get_config($vid);
    if (empty($bpCfgProbe['api_access'])) {
        $_SESSION['product_purchase_response'] = "Error: Purchase BlockPayne API access under Payment Gateways -> Fintech API Access first.";
    } elseif (empty($bpCfgProbe['api_key'])) {
        $_SESSION['product_purchase_response'] = "Error: Save a BlockPayne Merchant API Key (bp_live_...) first.";
    } else {
        $balRes = bc_bp_fetch_balance($bpCfgProbe);
        $provRes = bc_bp_fetch_provider_status($bpCfgProbe);
        $ratesRes = bc_bp_fetch_rates($bpCfgProbe);
        $_SESSION['bp_admin_probe'] = [
            'checked_at' => gmdate('Y-m-d H:i:s') . ' UTC',
            'balance'    => $balRes,
            'provider'   => $provRes,
            'rates_ok'   => !empty($ratesRes['ok']),
            'rates_count'=> count($ratesRes['rates'] ?? []),
            'usd_ngn'    => (float)($ratesRes['usd_ngn'] ?? 0),
        ];
        if (!empty($balRes['ok']) || !empty($provRes['ok'])) {
            $usdBal = isset($balRes['balance_usd']) ? '$' . number_format((float)$balRes['balance_usd'], 2) : 'N/A';
            $npOk = !empty($provRes['provider']['connected']) ? 'Connected' : 'Not Connected';
            $pilotOk = !empty($provRes['provider']['pilot_approved']) ? 'Approved' : 'Not Approved';
            $bpFxNote = !empty($ratesRes['usd_ngn']) ? (' | 1 USD = ₦' . number_format((float)$ratesRes['usd_ngn'], 2)) : '';
            $_SESSION['product_purchase_response'] = "BlockPayne API reachable! Prefund USD: $usdBal | Custodial (NOWPayments): $npOk (Pilot: $pilotOk)$bpFxNote.";
        } else {
            $_SESSION['product_purchase_response'] = "Error: " . ($balRes['error'] ?? $provRes['error'] ?? 'Could not reach BlockPayne API.');
        }
    }
    header("Location: CryptoHub.php?tab=rates#blockpayneSettings");
    exit();
}

// Activate NOWPayments custodial rail via BlockPayne API
if (isset($_POST['activate_blockpayne_provider'])) {
    if (function_exists('bc_validate_csrf')) bc_validate_csrf();
    $bpCfgProbe = bc_bp_get_config($vid);
    if (empty($bpCfgProbe['api_access'])) {
        $_SESSION['product_purchase_response'] = "Error: Purchase BlockPayne API access under Payment Gateways -> Fintech API Access first.";
    } elseif (empty($bpCfgProbe['api_key'])) {
        $_SESSION['product_purchase_response'] = "Error: Save a BlockPayne Merchant API Key (bp_live_...) first.";
    } else {
        $actRes = bc_bp_activate_provider($bpCfgProbe);
        $ratesResAfter = bc_bp_fetch_rates($bpCfgProbe);
        $_SESSION['bp_admin_probe'] = [
            'checked_at' => gmdate('Y-m-d H:i:s') . ' UTC',
            'balance'    => bc_bp_fetch_balance($bpCfgProbe),
            'provider'   => bc_bp_fetch_provider_status($bpCfgProbe),
            'rates_ok'   => !empty($ratesResAfter['ok']),
            'rates_count'=> count($ratesResAfter['rates'] ?? []),
            'usd_ngn'    => (float)($ratesResAfter['usd_ngn'] ?? 0),
        ];
        if (!empty($actRes['ok'])) {
            if (function_exists('bc_sec_audit')) {
                bc_sec_audit($vid, 'admin', $adminEmail, 'blockpayne_provider_activate', 'nowpayments', 'Activated custodial rail via BlockPayne API');
            }
            $_SESSION['product_purchase_response'] = (string)($actRes['message'] ?? 'Custodial rail (NOWPayments) activated on BlockPayne.');
        } else {
            $_SESSION['product_purchase_response'] = "Error: " . (string)($actRes['error'] ?? 'Could not activate custodial rail on BlockPayne.');
        }
    }
    header("Location: CryptoHub.php?tab=rates#blockpayneSettings");
    exit();
}

// Sync accepted cryptocurrencies dynamically from BlockPayne API
if (isset($_POST['sync_blockpayne_currencies'])) {
    if (function_exists('bc_validate_csrf')) bc_validate_csrf();
    $syncCurRes = bc_bp_sync_accepted_currencies($vid);
    if (!empty($syncCurRes['ok'])) {
        if (function_exists('bc_sec_audit')) {
            bc_sec_audit($vid, 'admin', $adminEmail, 'blockpayne_sync_currencies', 'currencies', $syncCurRes['message']);
        }
        $_SESSION['product_purchase_response'] = $syncCurRes['message'];
    } else {
        $_SESSION['product_purchase_response'] = "Error: " . ($syncCurRes['error'] ?? 'Could not sync accepted cryptocurrencies from BlockPayne.');
    }
    header("Location: CryptoHub.php?tab=rates#blockpayneSettings");
    exit();
}

// Sync a pending BlockPayne invoice status server-to-server
if (isset($_POST['sync_bp_order'])) {
    if (function_exists('bc_validate_csrf')) bc_validate_csrf();
    $syncRef = trim((string)($_POST['reference'] ?? ''));
    $syncRes = bc_bp_sync_and_settle_transaction($connection_server, $vid, $syncRef);
    if (!empty($syncRes['settled']) && function_exists('bc_sec_audit')) {
        bc_sec_audit($vid, 'admin', $adminEmail, 'blockpayne_admin_sync_settle', $syncRef, (string)($syncRes['message'] ?? 'Settled via BlockPayne sync'));
    }
    $_SESSION['product_purchase_response'] = (!empty($syncRes['ok']) ? '' : 'Error: ') . (string)($syncRes['message'] ?? 'Sync completed.');
    header("Location: CryptoHub.php?tab=desk");
    exit();
}

// Handle order / withdrawal approval or rejection
if (isset($_POST['action'])) {
    if (function_exists('bc_validate_csrf')) bc_validate_csrf();
    $act = (string)($_POST['action'] ?? '');
    $returnTab = in_array(($_POST['return_tab'] ?? ''), ['desk', 'rates', 'logs'], true) ? $_POST['return_tab'] : '';
    $stepupActions = ['approve_withdrawal', 'reject_withdrawal', 'approve_a2p_buy', 'reject_a2p_buy', 'approve_p2a_sell', 'reject_p2a_sell', 'cancel_refund_p2a_sell'];
    if (in_array($act, $stepupActions, true) && function_exists('bc_stepup_admin_verify')) {
        $stepup_err = bc_stepup_admin_verify($get_logged_admin_details, $_POST, 'crypto_withdrawal_approve');
        if ($stepup_err !== '') {
            $_SESSION['product_purchase_response'] = "Error: $stepup_err";
            header("Location: CryptoHub.php?tab=" . urlencode($returnTab !== '' ? $returnTab : $activeAdminTab));
            exit();
        }
    }

    $ref = mysqli_real_escape_string($connection_server, (string)($_POST['reference'] ?? ''));

    if (in_array($act, ['approve_a2p_buy', 'reject_a2p_buy', 'approve_p2a_sell', 'reject_p2a_sell', 'cancel_refund_p2a_sell'], true)) {
        $postRef = (string)($_POST['reference'] ?? '');
        $res = bc_crypto_a2p_admin_resolve($connection_server, $vid, $adminEmail, $act, $postRef, [
            'tx_hash' => $_POST['tx_hash'] ?? '',
            'reason' => $_POST['reason'] ?? '',
            'note' => $_POST['note'] ?? '',
        ]);
        if ($res['ok'] && $act === 'approve_a2p_buy') {
            $bpCfgOut = bc_bp_get_config($vid);
            if (!empty($bpCfgOut['enabled'])) {
                $pq = $connection_server->prepare('SELECT currency_code, amount, address FROM sas_crypto_transactions WHERE vendor_id=? AND reference=? LIMIT 1');
                if ($pq) {
                    $pq->bind_param('is', $vid, $postRef);
                    $pq->execute();
                    $pRow = $pq->get_result()->fetch_assoc();
                    $pq->close();
                    if ($pRow) {
                        bc_bp_report_payout($bpCfgOut, [
                            'asset'               => $pRow['currency_code'],
                            'amount'              => (float)$pRow['amount'],
                            'destination_address' => $pRow['address'],
                            'tx_hash'             => $_POST['tx_hash'] ?? '',
                            'description'         => 'CryptoHub A2P Buy ' . $postRef,
                        ]);
                    }
                }
            }
        }
        if ($res['ok'] && function_exists('bc_sec_audit')) {
            bc_sec_audit($vid, 'admin', $adminEmail, $act, $postRef, $res['message']);
        }
        $_SESSION['product_purchase_response'] = ($res['ok'] ? '' : 'Error: ') . $res['message'];
        header("Location: CryptoHub.php?tab=" . urlencode($returnTab !== '' ? $returnTab : 'desk'));
        exit();
    }

    if ($act === 'approve_withdrawal') {
        $q = mysqli_query($connection_server, "SELECT * FROM sas_crypto_withdrawals WHERE reference='$ref' AND vendor_id='$vid' AND status='pending' LIMIT 1");
        if ($r = mysqli_fetch_assoc($q)) {
            $currency = $r['currency_code'];
            $amount = $r['crypto_amount'];
            $address = $r['address'];
            $ngn_amount = (float)$r['ngn_amount'];

            if ($ngn_amount > 0) {
                if (!isServiceEnabled('payout')) {
                    $_SESSION['product_purchase_response'] = "Error: Payout service is currently disabled. Please enable it in Service Control.";
                    header("Location: CryptoHub.php?tab=logs");
                    exit();
                }

                $payhub = getGatewayDetails('payhub', $vid);
                $using_platform_keys = ($payhub['source_table'] ?? '') == 'sas_super_admin_payment_gateways' || ($payhub['vendor_id'] ?? 0) == 0;
                if ($using_platform_keys) {
                    $check_v = mysqli_fetch_assoc(mysqli_query($connection_server, "SELECT balance FROM sas_vendors WHERE id='$vid' LIMIT 1"));
                    if (($check_v['balance'] ?? 0) < $ngn_amount) {
                        $_SESSION['product_purchase_response'] = "Error: Insufficient platform balance to process this payout.";
                        header("Location: CryptoHub.php?tab=logs");
                        exit();
                    }
                }

                preg_match('/^(\d+)\s*\(([^)]+)\)$/', $address, $matches);
                $acc_no = $matches[1] ?? '';
                $bank_code = $matches[2] ?? '';

                $u_q = mysqli_query($connection_server, "SELECT firstname, lastname FROM sas_users WHERE username='" . mysqli_real_escape_string($connection_server, $r['username']) . "' AND vendor_id='$vid' LIMIT 1");
                $u_r = mysqli_fetch_assoc($u_q);
                $acc_name = ($u_r['firstname'] ?? '') . ' ' . ($u_r['lastname'] ?? '');

                $res = payhubInitiatePayout($ngn_amount, $bank_code, $acc_no, $acc_name, "Crypto Withdrawal - " . $r['username'], $vid);

                if (($res['status'] ?? '') == 'success') {
                    mysqli_query($connection_server, "UPDATE sas_crypto_withdrawals SET status='completed' WHERE reference='$ref'");
                    logCryptoTransaction($vid, $r['username'], 'withdrawal_ngn', $currency, $amount, 1, $res['data']['reference'] ?? ($res['reference'] ?? 'PO_' . time()), '', $acc_no, ['ngn_value' => $ngn_amount]);
                    if (function_exists('bc_sec_audit')) bc_sec_audit($vid, 'admin', $adminEmail, 'crypto_withdrawal_approve', $ref, 'NGN payout for ' . $r['username']);
                    $_SESSION['product_purchase_response'] = "NGN Withdrawal approved and processed via PayHub.";
                } else {
                    $_SESSION['product_purchase_response'] = "PayHub Error: " . ($res['message'] ?? 'Unknown');
                }
            } else {
                $_SESSION['product_purchase_response'] = "External crypto cash-out uses your manual wallet fulfillment or A2P desk.";
            }
        }
    } elseif ($act === 'reject_withdrawal') {
        $reason = mysqli_real_escape_string($connection_server, $_POST['reason'] ?? 'Rejected by Admin');
        $q = mysqli_query($connection_server, "SELECT * FROM sas_crypto_withdrawals WHERE reference='$ref' AND vendor_id='$vid' AND status='pending' LIMIT 1");
        if ($r = mysqli_fetch_assoc($q)) {
            updateUserCryptoBalance($vid, $r['username'], $r['currency_code'], $r['crypto_amount'], 'credit');
            mysqli_query($connection_server, "UPDATE sas_crypto_withdrawals SET status='rejected', reject_reason='$reason' WHERE reference='$ref'");
            if (function_exists('bc_sec_audit')) bc_sec_audit($vid, 'admin', $adminEmail, 'crypto_withdrawal_reject', $ref, 'Rejected: ' . $reason);
            $_SESSION['product_purchase_response'] = "Withdrawal rejected and funds refunded. Reason: $reason";
        }
    }
    header("Location: CryptoHub.php?tab=logs");
    exit();
}

$a2pBundle = bc_crypto_a2p_all_quotes($vid, false);
$a2pCfg = $a2pBundle['config'];
$a2pRates = $a2pBundle['rates'];
$a2pQuotes = $a2pBundle['quotes'];
$catalogue = bc_crypto_a2p_catalogue();
$bpCfg = bc_bp_get_config($vid);
$bpProbe = $_SESSION['bp_admin_probe'] ?? null;
unset($_SESSION['bp_admin_probe']);
$bpHostBase = isset($web_http_host) && trim((string)$web_http_host) !== ''
    ? rtrim((string)$web_http_host, '/')
    : (((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
$bpWebhookUrl = $bpHostBase . '/users-blockpayne.php';

$pendingBuys = [];
$pendingSells = [];
$q_buys = mysqli_query($connection_server, "SELECT * FROM sas_crypto_transactions WHERE vendor_id='$vid' AND type='a2p_buy' AND status='2' ORDER BY id DESC LIMIT 100");
if ($q_buys) while ($r = mysqli_fetch_assoc($q_buys)) $pendingBuys[] = $r;

$q_sells = mysqli_query($connection_server, "SELECT * FROM sas_crypto_transactions WHERE vendor_id='$vid' AND type='p2a_sell' AND status='2' ORDER BY id DESC LIMIT 100");
if ($q_sells) while ($r = mysqli_fetch_assoc($q_sells)) $pendingSells[] = $r;

$withdrawals = mysqli_query($connection_server, "SELECT * FROM sas_crypto_withdrawals WHERE vendor_id='$vid' ORDER BY created_at DESC LIMIT 100");
$pendingWithdrawCount = 0;
if ($withdrawals) {
    while ($wr = mysqli_fetch_assoc($withdrawals)) {
        if ($wr['status'] === 'pending') $pendingWithdrawCount++;
    }
    mysqli_data_seek($withdrawals, 0);
}

$transactions = mysqli_query($connection_server, "SELECT * FROM sas_crypto_transactions WHERE vendor_id='$vid' ORDER BY created_at DESC LIMIT 100");
$csrfHtml = function_exists('bc_csrf_field') ? bc_csrf_field() : '';
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("CryptoHub Desk | Vendor Admin", array("area" => "admin"));
?>
<style>
.adm-ch-tabs {
    display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 1.25rem;
}
.adm-ch-tab {
    border: 1px solid var(--line); background: var(--surface); color: var(--ink);
    font-weight: 700; font-size: .85rem; padding: 9px 16px; border-radius: 999px;
    text-decoration: none; display: inline-flex; align-items: center; gap: 6px;
}
.adm-ch-tab.is-active {
    background: var(--brand); color: var(--brand-fg, #fff); border-color: var(--brand);
}
</style>
<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "CRYPTO HUB DESK (A2P / P2A)", "crumb" => "Home / Crypto Hub")); ?>

<section class="section p-3 p-md-4">
<?php if (function_exists('bc_adm_render_api_info_box')) bc_adm_render_api_info_box('crypto-hub'); ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-outline-secondary btn-sm rounded-pill" href="CryptoInvoices.php">Legacy Invoice History</a>
    </div>
    <form method="post" class="m-0">
        <?php echo $csrfHtml; ?>
        <button type="submit" name="send_stepup_code" value="1" class="btn btn-primary btn-sm rounded-pill px-3">
            <i class="bi bi-envelope-check me-1"></i> Email Approval Code
        </button>
    </form>
</div>

<!-- KPI Strip -->
<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm rounded-4 p-3 h-100">
            <div class="small text-muted fw-bold">Pending Buy Orders (A2P)</div>
            <div class="h3 fw-bold mb-0 text-primary"><?php echo count($pendingBuys); ?></div>
            <div class="text-muted" style="font-size:.72rem;">Users waiting to receive crypto</div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm rounded-4 p-3 h-100">
            <div class="small text-muted fw-bold">Pending Sell Orders (P2A)</div>
            <div class="h3 fw-bold mb-0 text-success"><?php echo count($pendingSells); ?></div>
            <div class="text-muted" style="font-size:.72rem;">Awaiting Naira settlement</div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm rounded-4 p-3 h-100">
            <div class="small text-muted fw-bold">Rate Mode &amp; FX</div>
            <div class="h5 fw-bold mb-0">₦<?php echo number_format((float)$a2pRates['usd_ngn'], 2); ?>/$</div>
            <div class="text-muted" style="font-size:.72rem;"><?php echo htmlspecialchars(strtoupper((string)$a2pRates['source']), ENT_QUOTES, 'UTF-8'); ?> · Buy +<?php echo $a2pCfg['buy_markup_pct']; ?>% / Sell -<?php echo $a2pCfg['sell_markdown_pct']; ?>%</div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card border-0 shadow-sm rounded-4 p-3 h-100">
            <div class="small text-muted fw-bold">BlockPayne Gateway</div>
            <?php if (!empty($bpCfg['enabled'])): ?>
                <div class="h5 fw-bold mb-0 text-success">ACTIVE · <?php echo htmlspecialchars(strtoupper((string)$bpCfg['rail']), ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="text-muted" style="font-size:.72rem;">Inline <?php echo htmlspecialchars($bpCfg['display_mode'], ENT_QUOTES, 'UTF-8'); ?> · <a href="?tab=rates#blockpayneSettings">Configure</a></div>
            <?php else: ?>
                <div class="h5 fw-bold mb-0 text-secondary">NOT ACTIVE</div>
                <div class="text-muted" style="font-size:.72rem;"><a href="?tab=rates#blockpayneSettings">Connect BlockPayne API</a></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Navigation Tabs -->
<div class="adm-ch-tabs">
    <a href="?tab=desk" class="adm-ch-tab <?php echo $activeAdminTab === 'desk' ? 'is-active' : ''; ?>">
        <i class="bi bi-arrow-left-right"></i> A2P / P2A Desk (<?php echo count($pendingBuys) + count($pendingSells); ?>)
    </a>
    <a href="?tab=rates" class="adm-ch-tab <?php echo $activeAdminTab === 'rates' ? 'is-active' : ''; ?>">
        <i class="bi bi-sliders"></i> <?php echo !empty($bpCfg['enabled']) ? 'BlockPayne &amp; Rates' : 'Rates, Markup &amp; Deposit Wallets'; ?>
    </a>
    <a href="?tab=logs" class="adm-ch-tab <?php echo $activeAdminTab === 'logs' ? 'is-active' : ''; ?>">
        <i class="bi bi-journal-check"></i> Withdrawals &amp; Audit Log
    </a>
</div>

<?php if ($activeAdminTab === 'desk'): ?>
<div class="row g-4">
    <!-- Pending A2P Buy Orders -->
    <div class="col-12">
        <div class="card shadow-sm border-0 rounded-4 mb-2">
            <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <h6 class="fw-bold mb-0">Pending Buy Orders (A2P — User Buys from Admin)</h6>
                    <small class="text-muted">User Naira balance is already reserved. Send the crypto (or approve internal wallet credit), enter your TX hash, and confirm with PIN + 2FA.</small>
                </div>
                <span class="badge bg-primary bg-opacity-10 text-primary rounded-pill px-3"><?php echo count($pendingBuys); ?> Pending</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover small mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-4 border-0">Order &amp; User</th>
                                <th class="border-0">Send / Credit</th>
                                <th class="border-0">Destination</th>
                                <th class="pe-4 border-0">Fulfill / Reject (PIN + 2FA)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($pendingBuys)): foreach ($pendingBuys as $row):
                                $meta = json_decode((string)$row['metadata'], true) ?: [];
                                $ngnPaid = (float)($meta['ngn_amount'] ?? 0);
                                $modeLabel = (($meta['delivery_mode'] ?? 'external') === 'internal') ? 'Internal CryptoHub Wallet' : 'External Wallet';
                            ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="fw-bold">@<?php echo htmlspecialchars((string)$row['username'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="font-monospace text-muted" style="font-size:.7rem;"><?php echo htmlspecialchars((string)$row['reference'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="text-muted" style="font-size:.68rem;"><?php echo date('M d, H:i', strtotime($row['created_at'])); ?></div>
                                </td>
                                <td>
                                    <div class="fw-bold text-primary"><?php echo rtrim(rtrim(sprintf('%.8f', (float)$row['amount']), '0'), '.'); ?> <?php echo htmlspecialchars((string)$row['currency_code'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="text-success fw-bold" style="font-size:.74rem;">Paid: ₦<?php echo number_format($ngnPaid, 2); ?></div>
                                    <div class="text-muted" style="font-size:.68rem;">Markup: +<?php echo htmlspecialchars((string)($meta['markup_pct'] ?? 0), ENT_QUOTES, 'UTF-8'); ?>%</div>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark mb-1"><?php echo htmlspecialchars($modeLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                                    <div class="font-monospace text-break" style="max-width: 220px; font-size:.72rem;"><?php echo htmlspecialchars((string)$row['address'], ENT_QUOTES, 'UTF-8'); ?></div>
                                </td>
                                <td class="pe-4">
                                    <form method="post" class="d-flex flex-column gap-1" style="min-width: 230px;">
                                        <?php echo $csrfHtml; ?>
                                        <input type="hidden" name="reference" value="<?php echo htmlspecialchars((string)$row['reference'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="text" name="tx_hash" class="form-control form-control-sm font-monospace" placeholder="Admin payout TX hash (optional for internal)">
                                        <div class="d-flex gap-1">
                                            <input type="password" name="pin" class="form-control form-control-sm" maxlength="4" inputmode="numeric" placeholder="PIN" style="max-width:70px;" required>
                                            <input type="text" name="otp_code" class="form-control form-control-sm" maxlength="6" inputmode="numeric" placeholder="<?php echo $crypto_factor_required ? '2FA code' : 'Optional'; ?>" style="max-width:95px;" <?php echo $crypto_factor_required ? 'required' : ''; ?>>
                                            <input type="hidden" name="totp_code" value="">
                                        </div>
                                        <div class="d-flex gap-1 mt-1">
                                            <button type="submit" name="action" value="approve_a2p_buy" class="btn btn-success btn-sm rounded-pill px-3">Mark Fulfilled</button>
                                            <button type="submit" name="action" value="reject_a2p_buy" class="btn btn-outline-danger btn-sm rounded-pill px-3" onclick="return confirmRejection(this)">Cancel &amp; Refund NGN</button>
                                        </div>
                                        <input type="text" name="reason" class="form-control form-control-sm mt-1" placeholder="Cancellation reason (required to cancel/refund)">
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; else: ?>
                            <tr><td colspan="4" class="text-center py-4 text-muted">No pending A2P Buy orders.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Pending P2A Sell Orders -->
    <div class="col-12">
        <div class="card shadow-sm border-0 rounded-4">
            <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <h6 class="fw-bold mb-0">Pending Sell Orders (P2A — User Sells to Admin)</h6>
                    <small class="text-muted">Verify the incoming crypto transfer (or internal debit), then approve to credit the user's Naira wallet.</small>
                </div>
                <span class="badge bg-success bg-opacity-10 text-success rounded-pill px-3"><?php echo count($pendingSells); ?> Pending</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover small mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-4 border-0">Order &amp; User</th>
                                <th class="border-0">Crypto &amp; Payout</th>
                                <th class="border-0">Proof / Source</th>
                                <th class="pe-4 border-0">Verify &amp; Credit (PIN + 2FA)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($pendingSells)): foreach ($pendingSells as $row):
                                $meta = json_decode((string)$row['metadata'], true) ?: [];
                                $ngnDue = (float)($meta['ngn_amount'] ?? 0);
                                $sellSrc = (($meta['sell_source'] ?? 'external') === 'internal') ? 'Internal Wallet (Already Debited)' : 'External Transfer';
                            ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="fw-bold">@<?php echo htmlspecialchars((string)$row['username'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="font-monospace text-muted" style="font-size:.7rem;"><?php echo htmlspecialchars((string)$row['reference'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="text-muted" style="font-size:.68rem;"><?php echo date('M d, H:i', strtotime($row['created_at'])); ?></div>
                                </td>
                                <td>
                                    <div class="fw-bold"><?php echo rtrim(rtrim(sprintf('%.8f', (float)$row['amount']), '0'), '.'); ?> <?php echo htmlspecialchars((string)$row['currency_code'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="text-success fw-bold" style="font-size:.76rem;">Credit: ₦<?php echo number_format($ngnDue, 2); ?></div>
                                </td>
                                <td>
                                    <?php $isBpOrder = (($meta['gateway'] ?? '') === 'blockpayne'); ?>
                                    <?php if ($isBpOrder): ?>
                                        <span class="badge bg-primary bg-opacity-10 text-primary mb-1">BlockPayne · <?php echo htmlspecialchars(strtoupper((string)($meta['bp_rail'] ?? 'direct')), ENT_QUOTES, 'UTF-8'); ?></span>
                                        <div class="font-monospace text-muted" style="font-size:.7rem;">Inv: <?php echo htmlspecialchars((string)($meta['bp_invoice_id'] ?? $row['plisio_tx_id'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div>
                                        <?php if (!empty($meta['bp_status'])): ?>
                                            <div class="small text-info fw-bold" style="font-size:.7rem;">Gateway Status: <?php echo htmlspecialchars((string)$meta['bp_status'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge bg-light text-dark mb-1"><?php echo htmlspecialchars($sellSrc, ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($row['blockchain_txid'])): ?>
                                    <div class="font-monospace text-primary text-break" style="max-width:220px; font-size:.72rem;">TX: <?php echo htmlspecialchars((string)$row['blockchain_txid'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($meta['sender_note'])): ?>
                                    <div class="text-muted" style="font-size:.7rem;">Note: <?php echo htmlspecialchars((string)$meta['sender_note'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="pe-4">
                                    <?php if ($isBpOrder): ?>
                                    <form method="post" class="mb-2">
                                        <?php echo $csrfHtml; ?>
                                        <input type="hidden" name="reference" value="<?php echo htmlspecialchars((string)$row['reference'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <button type="submit" name="sync_bp_order" value="1" class="btn btn-outline-primary btn-sm rounded-pill px-3 w-100">
                                            <i class="bi bi-arrow-repeat me-1"></i> Sync BlockPayne Status
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    <form method="post" class="d-flex flex-column gap-1" style="min-width: 230px;">
                                        <?php echo $csrfHtml; ?>
                                        <input type="hidden" name="reference" value="<?php echo htmlspecialchars((string)$row['reference'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="text" name="note" class="form-control form-control-sm" placeholder="Verification note (optional)">
                                        <div class="d-flex gap-1">
                                            <input type="password" name="pin" class="form-control form-control-sm" maxlength="4" inputmode="numeric" placeholder="PIN" style="max-width:70px;" required>
                                            <input type="text" name="otp_code" class="form-control form-control-sm" maxlength="6" inputmode="numeric" placeholder="<?php echo $crypto_factor_required ? '2FA code' : 'Optional'; ?>" style="max-width:95px;" <?php echo $crypto_factor_required ? 'required' : ''; ?>>
                                            <input type="hidden" name="totp_code" value="">
                                        </div>
                                        <div class="d-flex flex-wrap gap-1 mt-1">
                                            <button type="submit" name="action" value="approve_p2a_sell" class="btn btn-success btn-sm rounded-pill px-3">Credit ₦<?php echo number_format($ngnDue, 0); ?></button>
                                            <?php if (($meta['sell_source'] ?? 'external') === 'internal'): ?>
                                                <button type="submit" name="action" value="cancel_refund_p2a_sell" class="btn btn-outline-danger btn-sm rounded-pill px-3" onclick="return confirmRejection(this)">Cancel &amp; Refund Crypto</button>
                                            <?php else: ?>
                                                <button type="submit" name="action" value="cancel_refund_p2a_sell" class="btn btn-outline-warning btn-sm rounded-pill px-3" onclick="return confirmRejection(this)">Cancel &amp; Refund Crypto</button>
                                                <button type="submit" name="action" value="reject_p2a_sell" class="btn btn-outline-danger btn-sm rounded-pill px-3" onclick="return confirmRejection(this)">Cancel (Not Received)</button>
                                            <?php endif; ?>
                                        </div>
                                        <input type="text" name="reason" class="form-control form-control-sm mt-1" placeholder="Cancellation reason (required to cancel/refund)">
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; else: ?>
                            <tr><td colspan="4" class="text-center py-4 text-muted">No pending P2A Sell orders.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php elseif ($activeAdminTab === 'rates'): ?>
<!-- BlockPayne Automated Gateway Configuration -->
<div class="card shadow-sm border-0 rounded-4 p-3 p-md-4 mb-4" id="blockpayneSettings">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h6 class="fw-bold mb-0"><i class="bi bi-cpu text-primary me-1"></i> BlockPayne Gateway &amp; Inline Checkout API</h6>
            <small class="text-muted">Automate CryptoHub P2A Sell &amp; Crypto Deposits via BlockPayne Inline Checkout (<code>inline.js</code>). Supports both <strong>Non-Custodial (Direct)</strong> and <strong>Custodial (NOWPayments)</strong> rails.</small>
        </div>
        <span class="badge bg-<?php echo !empty($bpCfg['enabled']) ? 'success' : (!empty($bpCfg['api_access']) ? 'secondary' : 'warning text-dark'); ?> bg-opacity-10 text-<?php echo !empty($bpCfg['enabled']) ? 'success' : (!empty($bpCfg['api_access']) ? 'secondary' : 'dark'); ?> rounded-pill px-3 py-2">
            <?php echo empty($bpCfg['api_access']) ? ('Locked · ₦' . number_format((float)($bpCfg['api_price'] ?? 100000), 0)) : (!empty($bpCfg['enabled']) ? ('Enabled · ' . strtoupper((string)$bpCfg['rail'])) : 'Disabled'); ?>
        </span>
    </div>

    <?php if (empty($bpCfg['api_access'])): ?>
    <div class="text-center py-4 px-3 bg-light rounded-4 border">
        <i class="bi bi-lock-fill text-warning display-6 mb-2 d-block"></i>
        <h6 class="fw-bold mb-1">BlockPayne API Access Required (SAAS Add-on)</h6>
        <p class="small text-muted mb-3">Unlock the BlockPayne automated crypto payment gateway for <strong>₦<?php echo number_format((float)($bpCfg['api_price'] ?? 100000), 2); ?></strong> (one-time) under Payment Gateways &rarr; Fintech API Access before configuring keys here.</p>
        <a href="PaymentGateway.php#fintech-api-access" class="btn btn-primary rounded-pill px-4 fw-bold">
            <i class="bi bi-unlock me-1"></i> Buy BlockPayne API Access
        </a>
    </div>
    <?php else: ?>
    <?php if (empty($bpCfg['service_enabled'])): ?>
    <div class="alert alert-warning border rounded-3 small mb-3">
        <i class="bi bi-exclamation-triangle me-1"></i><strong>Blocked in Service Control:</strong> <code>BlockPayne (Crypto)</code> is turned OFF in <a href="ServiceControl.php" class="fw-bold">Service Control Center</a> and will not appear to customers until enabled there.
    </div>
    <?php endif; ?>

    <?php if (is_array($bpProbe)): ?>
    <div class="alert alert-light border rounded-3 small mb-3">
        <div class="fw-bold mb-1">Live BlockPayne Diagnostics (<?php echo htmlspecialchars((string)$bpProbe['checked_at'], ENT_QUOTES, 'UTF-8'); ?>)</div>
        <div>
            <strong>Prefund Balance:</strong>
            <?php echo !empty($bpProbe['balance']['ok']) ? ('$' . number_format((float)($bpProbe['balance']['balance_usd'] ?? 0), 2) . ' USD') : htmlspecialchars((string)($bpProbe['balance']['error'] ?? 'Unavailable'), ENT_QUOTES, 'UTF-8'); ?>
            &nbsp;|&nbsp;
            <strong>NOWPayments Rail:</strong>
            <?php
                $npInfo = is_array($bpProbe['provider']['provider'] ?? null) ? $bpProbe['provider']['provider'] : null;
                if ($npInfo) {
                    echo (!empty($npInfo['connected']) ? 'Connected' : 'Not Connected')
                        . ' · Pilot: ' . (!empty($npInfo['pilot_approved']) ? 'Approved' : 'Not Approved')
                        . ' · Health: ' . htmlspecialchars((string)($npInfo['health'] ?? 'unknown'), ENT_QUOTES, 'UTF-8')
                        . (!empty($npInfo['allowed_assets']) ? (' · Assets: ' . htmlspecialchars(implode(', ', (array)$npInfo['allowed_assets']), ENT_QUOTES, 'UTF-8')) : '');
                } else {
                    echo htmlspecialchars((string)($bpProbe['provider']['error'] ?? 'Unavailable'), ENT_QUOTES, 'UTF-8');
                }
            ?>
            &nbsp;|&nbsp;
            <strong>Rates Feed:</strong> <?php echo !empty($bpProbe['rates_ok']) ? ((int)$bpProbe['rates_count'] . ' coins loaded' . (!empty($bpProbe['usd_ngn']) ? (' · 1 USD = ₦' . number_format((float)$bpProbe['usd_ngn'], 2)) : '')) : 'Unavailable'; ?>
        </div>
    </div>
    <?php endif; ?>

    <form method="post">
        <?php echo $csrfHtml; ?>
        <input type="hidden" name="save_blockpayne_config" value="1">
        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <label class="form-label small fw-bold">Automation Status</label>
                <div class="form-check form-switch mt-1">
                    <input class="form-check-input" type="checkbox" role="switch" id="bpEnabledSwitch" name="bp_enabled" value="1" <?php echo !empty($bpCfg['status_flag']) ? 'checked' : ''; ?>>
                    <label class="form-check-label small fw-semibold" for="bpEnabledSwitch">Route CryptoHub P2A / Deposits via BlockPayne</label>
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-bold">Deposit Rail (<code>checkout_mode</code>)</label>
                <select name="bp_rail" class="form-select">
                    <option value="auto" <?php echo ($bpCfg['rail'] ?? '') === 'auto' ? 'selected' : ''; ?>>Smart Hybrid — Auto (NOWPayments Custodial for BTC/USDT-TRC20 + Direct for ETH/LTC/BCH/USDT-ERC20)</option>
                    <option value="nowpayments" <?php echo ($bpCfg['rail'] ?? '') === 'nowpayments' ? 'selected' : ''; ?>>Custodial Only (nowpayments — BTC &amp; USDT-TRC20 in USD)</option>
                    <option value="direct" <?php echo ($bpCfg['rail'] ?? 'direct') === 'direct' ? 'selected' : ''; ?>>Non-Custodial Deposits (direct — Watch-Only Receive; Sell auto-routes BTC/USDT-TRC20 to NOWPayments when active)</option>
                </select>
                <div class="form-text" style="font-size:.72rem;">Direct addresses are watch-only (receive-only). Selling &amp; payouts for BTC and USDT-TRC20 automatically switch to the NOWPayments custodial rail when active.</div>
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-bold">Inline Checkout Display (`inline.js`)</label>
                <select name="bp_display_mode" class="form-select">
                    <option value="modal" <?php echo ($bpCfg['display_mode'] ?? 'modal') === 'modal' ? 'selected' : ''; ?>>Popup Modal Overlay (Recommended)</option>
                    <option value="inline" <?php echo ($bpCfg['display_mode'] ?? '') === 'inline' ? 'selected' : ''; ?>>Embedded Card Inside CryptoHub</option>
                </select>
            </div>

            <div class="col-md-4">
                <label class="form-label small fw-bold">Gateway Base URL</label>
                <input type="url" name="bp_base_url" class="form-control" value="<?php echo htmlspecialchars((string)$bpCfg['base_url'], ENT_QUOTES, 'UTF-8'); ?>" placeholder="https://blockpayne.payhub.com.ng" required>
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-bold">Merchant API Key (`bp_live_...`)</label>
                <input type="password" name="bp_api_key" class="form-control font-monospace" autocomplete="new-password" placeholder="<?php echo !empty($bpCfg['has_api_key']) ? 'Saved (leave blank to keep existing key)' : 'Paste bp_live_... API key'; ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-bold">Webhook Signing Secret</label>
                <input type="password" name="bp_webhook_secret" class="form-control font-monospace" autocomplete="new-password" placeholder="<?php echo !empty($bpCfg['has_webhook_secret']) ? 'Saved (leave blank to keep existing secret)' : 'Paste BlockPayne Webhook Secret'; ?>">
            </div>

            <div class="col-md-4">
                <label class="form-label small fw-bold">Invoice Quote Currency</label>
                <select name="bp_fiat_currency" class="form-select">
                    <option value="USD" <?php echo ($bpCfg['fiat_currency'] ?? 'USD') === 'USD' ? 'selected' : ''; ?>>USD (Required for Custodial; Supported on Direct)</option>
                    <option value="NGN" <?php echo ($bpCfg['fiat_currency'] ?? '') === 'NGN' ? 'selected' : ''; ?>>NGN (Direct Rail Only; Custodial forces USD)</option>
                </select>
            </div>
            <div class="col-md-8">
                <label class="form-label small fw-bold">Webhook Callback URL (Register in BlockPayne Dashboard)</label>
                <div class="input-group">
                    <input type="text" id="bpWebhookUrlInput" class="form-control font-monospace bg-light" readonly value="<?php echo htmlspecialchars($bpWebhookUrl, ENT_QUOTES, 'UTF-8'); ?>">
                    <button type="button" class="btn btn-outline-secondary" onclick="navigator.clipboard?.writeText(document.getElementById('bpWebhookUrlInput').value)">Copy</button>
                </div>
            </div>
        </div>
        <input type="hidden" name="bp_auto_credit_sell" value="1">
        <div class="d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primary rounded-pill px-4 fw-bold">
                <i class="bi bi-save me-1"></i> Save BlockPayne Settings
            </button>
            <button type="submit" name="test_blockpayne_connection" value="1" class="btn btn-outline-primary rounded-pill px-3 fw-bold">
                <i class="bi bi-activity me-1"></i> Test Connection &amp; Check Rails
            </button>
            <button type="submit" name="sync_blockpayne_currencies" value="1" class="btn btn-outline-info rounded-pill px-3 fw-bold">
                <i class="bi bi-arrow-repeat me-1"></i> Sync Accepted Cryptocurrencies
            </button>
            <button type="submit" name="activate_blockpayne_provider" value="1" class="btn btn-outline-success rounded-pill px-3 fw-bold">
                <i class="bi bi-shield-check me-1"></i> Activate Custodial Rail (NOWPayments)
            </button>
        </div>
        <?php if (!empty($bpCfg['synced_coins'])): ?>
        <div class="mt-3 p-3 bg-light rounded-3 border">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                <div>
                    <span class="small fw-bold text-dark"><i class="bi bi-coin text-warning me-1"></i> Accepted Cryptocurrencies (Synced via BlockPayne API)</span>
                    <span class="badge bg-success bg-opacity-10 text-success rounded-pill ms-1"><?php echo count($bpCfg['synced_coins']); ?> Synced</span>
                </div>
                <?php if (!empty($bpCfg['synced_at'])): ?>
                <small class="text-muted" style="font-size:.72rem;">Last Synced: <?php echo htmlspecialchars((string)$bpCfg['synced_at'], ENT_QUOTES, 'UTF-8'); ?> UTC</small>
                <?php endif; ?>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <?php foreach ($bpCfg['synced_coins'] as $coinSym): ?>
                <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 rounded-pill px-3 py-1 font-monospace">
                    <i class="bi bi-check-circle-fill text-success me-1"></i><?php echo htmlspecialchars((string)$coinSym, ENT_QUOTES, 'UTF-8'); ?>
                </span>
                <?php endforeach; ?>
            </div>
            <small class="text-muted d-block mt-2" style="font-size:.74rem;">
                <i class="bi bi-info-circle me-1"></i> Your website and checkout automatically accept these cryptocurrencies dynamically from your BlockPayne merchant account. Developers do not need to hardcode cryptocurrency lists via API.
            </small>
        </div>
        <?php endif; ?>
    </form>
    <?php endif; ?>
</div>

<?php
    $bpActive = !empty($bpCfg['enabled']);
    $bpFeedLive = !empty($a2pRates['bp_live']);
?>
<div class="card shadow-sm border-0 rounded-4 p-3 p-md-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h6 class="fw-bold mb-0"><?php echo $bpActive ? 'Rates, Hidden Live Markup &amp; Automated Checkout Routing' : 'Rates, Hidden Live Markup &amp; Deposit Wallet Addresses'; ?></h6>
            <small class="text-muted">
                <?php if ($bpActive): ?>
                    Live coin &amp; USD/NGN rates sync from BlockPayne (with fallback feeds) and your Buy Markup % / Sell Spread % is silently baked into displayed prices. BlockPayne-covered coins generate per-order checkout addresses automatically—no manual deposit wallet input is required.
                <?php else: ?>
                    In Live mode, your Buy Markup % / Sell Spread % is silently baked into the displayed Buy/Sell rate (not shown to users as a fee, unlike the separate Swap Fee %). Manual mode uses your static fixed rates.
                <?php endif; ?>
            </small>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="badge bg-<?php echo $bpFeedLive ? 'success' : ($a2pCfg['rate_mode'] === 'manual' ? 'secondary' : 'info'); ?> bg-opacity-10 text-<?php echo $bpFeedLive ? 'success' : ($a2pCfg['rate_mode'] === 'manual' ? 'secondary' : 'info'); ?> rounded-pill px-3 py-2">
                <?php
                    if ($a2pCfg['rate_mode'] === 'manual') {
                        echo 'Manual Fixed · 1 USD = ₦' . number_format((float)($a2pRates['usd_ngn'] ?? $a2pCfg['usd_ngn_rate']), 2);
                    } elseif ($bpFeedLive) {
                        echo 'BlockPayne Live Feed · 1 USD = ₦' . number_format((float)($a2pRates['usd_ngn'] ?? $a2pCfg['usd_ngn_rate']), 2);
                    } else {
                        echo 'Market Live Feed · 1 USD = ₦' . number_format((float)($a2pRates['usd_ngn'] ?? $a2pCfg['usd_ngn_rate']), 2);
                    }
                ?>
            </span>
            <?php if ($bpActive): ?>
            <button type="button" class="btn btn-outline-success btn-sm rounded-pill px-3" onclick="selectOnlyBlockPayneAssets()">
                <i class="bi bi-check2-circle me-1"></i> Enable BlockPayne Coins Only
            </button>
            <?php endif; ?>
            <form method="post" class="m-0">
                <?php echo $csrfHtml; ?>
                <button type="submit" name="refresh_live_rates" value="1" class="btn btn-outline-primary btn-sm rounded-pill px-3">
                    <i class="bi bi-arrow-repeat me-1"></i> Refresh Live Rates
                </button>
            </form>
        </div>
    </div>

    <form method="post">
        <?php echo $csrfHtml; ?>
        <input type="hidden" name="save_a2p_config" value="1">
        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <label class="form-label small fw-bold">Rate Source Mode</label>
                <select name="rate_mode" class="form-select">
                    <option value="live" <?php echo $a2pCfg['rate_mode'] === 'live' ? 'selected' : ''; ?>>Live Market + Hidden Markup (%)</option>
                    <option value="manual" <?php echo $a2pCfg['rate_mode'] === 'manual' ? 'selected' : ''; ?>>Manual Fixed Rates (Static)</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold">Manual / Fallback USD → NGN (₦)</label>
                <input type="number" step="0.01" min="1" name="usd_ngn_rate" class="form-control" value="<?php echo htmlspecialchars((string)$a2pCfg['usd_ngn_rate'], ENT_QUOTES, 'UTF-8'); ?>" required>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-bold">Buy Markup (%) <span class="text-muted fw-normal">(Hidden)</span></label>
                <input type="number" step="0.01" min="0" max="50" name="buy_markup_pct" class="form-control" value="<?php echo htmlspecialchars((string)$a2pCfg['buy_markup_pct'], ENT_QUOTES, 'UTF-8'); ?>" required>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-bold">Sell Spread (%) <span class="text-muted fw-normal">(Hidden)</span></label>
                <input type="number" step="0.01" min="0" max="50" name="sell_markdown_pct" class="form-control" value="<?php echo htmlspecialchars((string)$a2pCfg['sell_markdown_pct'], ENT_QUOTES, 'UTF-8'); ?>" required>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-bold">Swap Fee (%) <span class="text-muted fw-normal">(Visible)</span></label>
                <input type="number" step="0.01" min="0" max="25" name="swap_fee_pct" class="form-control" value="<?php echo htmlspecialchars((string)$a2pCfg['swap_fee_pct'], ENT_QUOTES, 'UTF-8'); ?>" required>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold">Min Order (NGN)</label>
                <input type="number" step="100" min="100" name="min_trade_ngn" class="form-control" value="<?php echo htmlspecialchars((string)$a2pCfg['min_trade_ngn'], ENT_QUOTES, 'UTF-8'); ?>" required>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold">Max Order (NGN)</label>
                <input type="number" step="100" min="1000" name="max_trade_ngn" class="form-control" value="<?php echo htmlspecialchars((string)$a2pCfg['max_trade_ngn'], ENT_QUOTES, 'UTF-8'); ?>" required>
            </div>
            <div class="col-md-6">
                <label class="form-label small fw-bold">Desk Notice Shown to Users</label>
                <input type="text" name="desk_notice" class="form-control" maxlength="500" value="<?php echo htmlspecialchars((string)$a2pCfg['desk_notice'], ENT_QUOTES, 'UTF-8'); ?>">
            </div>
        </div>

        <div class="table-responsive mb-3">
            <table class="table table-bordered align-middle small">
                <thead class="bg-light">
                    <tr>
                        <th>Coin / Network</th>
                        <th>Permissions</th>
                        <th>Fallback USD ($)</th>
                        <th>Static Manual NGN (Optional)</th>
                        <th>Displayed to Users (Buy / Sell)</th>
                        <th><?php echo $bpActive ? 'Checkout Rail / Deposit Address' : 'Admin Deposit Wallet Address (P2A Sell)'; ?></th>
                        <th>Network Note</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($catalogue as $code => $meta):
                        $ac = $a2pCfg['assets'][$code] ?? [];
                        $aq = $a2pQuotes[$code] ?? [];
                        $bpSupported = $bpActive && function_exists('bc_bp_supports_asset') && bc_bp_supports_asset($bpCfg, $code);
                        $bpSellRail = ($bpSupported && function_exists('bc_bp_sell_rail_for_asset')) ? bc_bp_sell_rail_for_asset($bpCfg, $code) : '';
                    ?>
                    <tr data-bp-supported="<?php echo $bpSupported ? '1' : '0'; ?>">
                        <td>
                            <div class="fw-bold"><?php echo htmlspecialchars($meta['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                            <span class="badge bg-light text-dark"><?php echo htmlspecialchars($code, ENT_QUOTES, 'UTF-8'); ?></span>
                        </td>
                        <td>
                            <label class="d-block"><input type="checkbox" class="adm-asset-enabled" name="assets[<?php echo $code; ?>][enabled]" value="1" <?php echo !empty($ac['enabled']) ? 'checked' : ''; ?>> Enabled</label>
                            <label class="d-block"><input type="checkbox" name="assets[<?php echo $code; ?>][buy_enabled]" value="1" <?php echo !empty($ac['buy_enabled']) ? 'checked' : ''; ?>> Buy</label>
                            <label class="d-block"><input type="checkbox" name="assets[<?php echo $code; ?>][sell_enabled]" value="1" <?php echo !empty($ac['sell_enabled']) ? 'checked' : ''; ?>> Sell</label>
                            <label class="d-block"><input type="checkbox" name="assets[<?php echo $code; ?>][swap_enabled]" value="1" <?php echo !empty($ac['swap_enabled']) ? 'checked' : ''; ?>> Swap</label>
                        </td>
                        <td style="min-width: 115px;">
                            <input type="number" step="any" min="0.0001" name="assets[<?php echo $code; ?>][manual_usd_price]" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string)($ac['manual_usd_price'] ?? $meta['default_usd']), ENT_QUOTES, 'UTF-8'); ?>">
                            <div class="text-muted mt-1" style="font-size:.68rem;">Live/Base: $<?php echo number_format((float)($aq['usd_price'] ?? 0), 4); ?></div>
                        </td>
                        <td style="min-width: 150px;">
                            <input type="number" step="0.01" min="0" name="assets[<?php echo $code; ?>][manual_buy_ngn]" class="form-control form-control-sm mb-1" placeholder="Static Buy ₦ (0=auto)" value="<?php echo !empty($ac['manual_buy_ngn']) ? htmlspecialchars((string)$ac['manual_buy_ngn'], ENT_QUOTES, 'UTF-8') : ''; ?>">
                            <input type="number" step="0.01" min="0" name="assets[<?php echo $code; ?>][manual_sell_ngn]" class="form-control form-control-sm" placeholder="Static Sell ₦ (0=auto)" value="<?php echo !empty($ac['manual_sell_ngn']) ? htmlspecialchars((string)$ac['manual_sell_ngn'], ENT_QUOTES, 'UTF-8') : ''; ?>">
                        </td>
                        <td style="min-width: 165px;">
                            <div>Buy: <strong class="text-primary">₦<?php echo number_format((float)($aq['buy_rate_ngn'] ?? 0), 2); ?></strong></div>
                            <div>Sell: <strong class="text-success">₦<?php echo number_format((float)($aq['sell_rate_ngn'] ?? 0), 2); ?></strong></div>
                            <div class="text-muted" style="font-size:.68rem;">Base: ₦<?php echo number_format((float)($aq['base_ngn'] ?? 0), 2); ?></div>
                        </td>
                        <td style="min-width: 240px;">
                            <?php if ($bpSupported): ?>
                                <input type="hidden" name="assets[<?php echo $code; ?>][deposit_address]" value="<?php echo htmlspecialchars((string)($ac['deposit_address'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                                <div class="p-2 rounded-3 bg-light border">
                                    <div class="d-flex flex-wrap align-items-center gap-1 mb-1">
                                        <span class="badge bg-success bg-opacity-10 text-success">Automated · BlockPayne</span>
                                        <?php if ($bpSellRail === 'nowpayments'): ?>
                                            <span class="badge bg-primary bg-opacity-10 text-primary">Sell: NOWPayments Custodial</span>
                                        <?php elseif ($bpSellRail === 'auto'): ?>
                                            <span class="badge bg-primary bg-opacity-10 text-primary">Sell: Auto &rarr; NOWPayments Custodial</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary bg-opacity-10 text-secondary">Direct Non-Custodial Receive</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="text-muted" style="font-size:.7rem;">Dynamic checkout address generated per order (no manual wallet needed).</div>
                                </div>
                            <?php else: ?>
                                <?php if ($bpActive): ?>
                                <div class="mb-1">
                                    <span class="badge bg-warning bg-opacity-10 text-dark">Manual Fallback (Outside BlockPayne <?php echo htmlspecialchars(strtoupper((string)$bpCfg['rail']), ENT_QUOTES, 'UTF-8'); ?>)</span>
                                </div>
                                <?php endif; ?>
                                <input type="text" name="assets[<?php echo $code; ?>][deposit_address]" class="form-control form-control-sm font-monospace" placeholder="Admin receiving wallet address" value="<?php echo htmlspecialchars((string)($ac['deposit_address'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                            <?php endif; ?>
                        </td>
                        <td style="min-width: 170px;">
                            <input type="text" name="assets[<?php echo $code; ?>][network_note]" class="form-control form-control-sm" placeholder="e.g. TRC-20 only" value="<?php echo htmlspecialchars((string)($ac['network_note'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <button type="submit" class="btn btn-primary rounded-pill px-4 fw-bold">
            <i class="bi bi-save me-1"></i> Save Desk Settings
        </button>
    </form>
</div>

<?php else: ?>
<div class="row g-4">
    <div class="col-lg-4">
        <div class="card shadow-sm border-0 rounded-4 p-4 text-center mb-4">
            <div class="bg-primary bg-opacity-10 text-dark-primary rounded-circle p-3 d-inline-block mb-3">
                <i class="bi bi-shield-lock-fill fs-3"></i>
            </div>
            <h5 class="fw-bold">Security &amp; Gateway Settings</h5>
            <p class="small text-muted">Manage 2FA approval settings, gateway keys, and historical invoices.</p>
            <div class="d-grid gap-2">
                <a href="AccountSettings.php" class="btn btn-primary rounded-pill">Account Settings</a>
                <a href="PaymentGateway.php" class="btn btn-outline-primary rounded-pill">Gateway Configuration</a>
                <a href="CryptoInvoices.php" class="btn btn-info rounded-pill">Invoice History</a>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card shadow-sm border-0 rounded-4 mb-4">
            <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h6 class="fw-bold mb-0">Pending Crypto Withdrawals (Legacy / NGN Payouts)</h6>
                <span class="badge bg-warning bg-opacity-10 text-warning px-3 rounded-pill">Requires Action</span>
            </div>
            <p class="small text-muted px-4 pt-2 mb-0">Approvals need your Security PIN + authenticator/email code.</p>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover small mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-4 border-0">User</th>
                                <th class="border-0">Amount</th>
                                <th class="border-0">Destination</th>
                                <th class="pe-4 border-0">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $has_pending = false;
                            if ($withdrawals):
                                mysqli_data_seek($withdrawals, 0);
                                while ($row = mysqli_fetch_assoc($withdrawals)):
                                    if ($row['status'] != 'pending') continue;
                                    $has_pending = true;
                                    $is_ngn = ((float)$row['ngn_amount'] > 0);
                            ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="fw-bold">@<?php echo htmlspecialchars((string)$row['username'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="text-muted" style="font-size:0.7rem;"><?php echo date('M d, H:i', strtotime($row['created_at'])); ?></div>
                                </td>
                                <td>
                                    <div class="fw-bold text-dark"><?php echo htmlspecialchars((string)$row['crypto_amount'], ENT_QUOTES, 'UTF-8'); ?> <?php echo htmlspecialchars((string)$row['currency_code'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <?php if ($is_ngn) echo "<div class='text-success fw-bold' style='font-size:0.75rem;'>₦" . number_format($row['ngn_amount'], 2) . "</div>"; ?>
                                </td>
                                <td>
                                    <div class="text-truncate" style="max-width: 150px;">
                                        <code class="text-primary" title="<?php echo htmlspecialchars((string)$row['address'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string)$row['address'], ENT_QUOTES, 'UTF-8'); ?></code>
                                    </div>
                                    <?php if ($is_ngn) echo "<span class='badge bg-info bg-opacity-10 text-info' style='font-size:0.6rem;'>Bank Payout</span>"; ?>
                                </td>
                                <td class="pe-4">
                                    <form method="post" class="d-flex flex-column gap-1">
                                        <?php echo $csrfHtml; ?>
                                        <input type="hidden" name="reference" value="<?php echo htmlspecialchars((string)$row['reference'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <div class="d-flex gap-1">
                                            <input type="password" name="pin" class="form-control form-control-sm" maxlength="4" inputmode="numeric" placeholder="PIN" style="font-size:0.65rem; max-width:70px;" required>
                                            <input type="text" name="otp_code" class="form-control form-control-sm" maxlength="6" inputmode="numeric" placeholder="<?php echo $crypto_factor_required ? '2FA code' : 'Optional'; ?>" style="font-size:0.65rem; max-width:90px;" <?php echo $crypto_factor_required ? 'required' : ''; ?>>
                                            <input type="hidden" name="totp_code" value="">
                                        </div>
                                        <div class="d-flex gap-1">
                                            <button type="submit" name="action" value="approve_withdrawal" class="btn btn-success btn-sm rounded-pill px-3" style="font-size:0.7rem;">Approve</button>
                                            <button type="submit" name="action" value="reject_withdrawal" class="btn btn-outline-danger btn-sm rounded-pill px-3" style="font-size:0.7rem;" onclick="return confirmRejection(this)">Cancel &amp; Refund</button>
                                        </div>
                                        <input type="text" name="reason" class="form-control form-control-sm mt-1" placeholder="Reason for rejection" style="font-size:0.65rem;">
                                    </form>
                                </td>
                            </tr>
                            <?php endwhile; endif; ?>
                            <?php if (!$has_pending): ?>
                            <tr><td colspan="4" class="text-center py-5 text-muted">
                                <i class="bi bi-inbox fs-2 d-block mb-2 opacity-25"></i>
                                No pending withdrawal requests
                            </td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="card shadow-sm border-0 rounded-4">
            <div class="card-header bg-white py-3 border-0">
                <h6 class="fw-bold mb-0">Audit Log: CryptoHub Activity</h6>
                <small class="text-muted">Completed Buy/Sell orders can also be securely cancelled &amp; refunded below using PIN + 2FA.</small>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover small mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th class="ps-4 border-0">User / Ref</th>
                                <th class="border-0">Operation</th>
                                <th class="border-0">Asset &amp; Amount</th>
                                <th class="border-0">Status</th>
                                <th class="pe-4 border-0">Cancel &amp; Refund (PIN + 2FA)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($transactions):
                                mysqli_data_seek($transactions, 0);
                                while ($row = mysqli_fetch_assoc($transactions)):
                                    $rowMeta = json_decode((string)($row['metadata'] ?? ''), true);
                                    if (!is_array($rowMeta)) $rowMeta = [];
                                    $s = (string)$row['status'];
                                    $rowType = (string)$row['type'];
                            ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="fw-bold">@<?php echo htmlspecialchars((string)$row['username'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="text-muted font-monospace" style="font-size:0.68rem;"><?php echo htmlspecialchars((string)$row['reference'], ENT_QUOTES, 'UTF-8'); ?></div>
                                </td>
                                <td class="text-uppercase fw-bold text-muted" style="font-size:0.7rem;"><?php echo htmlspecialchars(str_replace('_', ' ', $rowType), ENT_QUOTES, 'UTF-8'); ?></td>
                                <td>
                                    <span class="fw-bold"><?php echo (float)$row['amount']; ?> <?php echo htmlspecialchars((string)$row['currency_code'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php if (!empty($rowMeta['ngn_amount'])): ?>
                                        <div class="text-muted" style="font-size:0.68rem;">₦<?php echo number_format((float)$rowMeta['ngn_amount'], 2); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                        $c = ($s == '1') ? 'success' : (($s == '2') ? 'warning' : 'danger');
                                        $txt = ($s == '1') ? 'Success' : (($s == '2') ? 'Pending' : (!empty($rowMeta['crypto_refunded']) ? 'Cancelled (Crypto Refunded)' : (!empty($rowMeta['refunded']) ? 'Cancelled (NGN Refunded)' : 'Rejected')));
                                        echo "<span class='badge bg-$c bg-opacity-10 text-$c rounded-pill' style='font-size:0.7rem;'>$txt</span>";
                                        if (!empty($rowMeta['reject_reason'])) {
                                            echo "<div class='text-muted mt-1' style='font-size:0.66rem;'>" . htmlspecialchars((string)$rowMeta['reject_reason'], ENT_QUOTES, 'UTF-8') . "</div>";
                                        }
                                    ?>
                                </td>
                                <td class="pe-4">
                                    <?php
                                        $canCancelCompleted = ($s === '1') && (
                                            $rowType === 'p2a_sell'
                                            || ($rowType === 'a2p_buy' && ($rowMeta['delivery_mode'] ?? 'external') === 'internal')
                                        );
                                    ?>
                                    <?php if ($canCancelCompleted): ?>
                                        <form method="post" class="d-flex flex-column gap-1" style="min-width: 215px;">
                                            <?php echo $csrfHtml; ?>
                                            <input type="hidden" name="reference" value="<?php echo htmlspecialchars((string)$row['reference'], ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="return_tab" value="logs">
                                            <div class="d-flex gap-1">
                                                <input type="password" name="pin" class="form-control form-control-sm" maxlength="4" inputmode="numeric" placeholder="PIN" style="font-size:0.65rem; max-width:65px;" required>
                                                <input type="text" name="otp_code" class="form-control form-control-sm" maxlength="6" inputmode="numeric" placeholder="<?php echo $crypto_factor_required ? '2FA code' : 'Optional'; ?>" style="font-size:0.65rem; max-width:85px;" <?php echo $crypto_factor_required ? 'required' : ''; ?>>
                                                <input type="hidden" name="totp_code" value="">
                                            </div>
                                            <input type="text" name="reason" class="form-control form-control-sm" placeholder="Cancel &amp; refund reason" style="font-size:0.65rem;">
                                            <?php if ($rowType === 'a2p_buy'): ?>
                                                <button type="submit" name="action" value="reject_a2p_buy" class="btn btn-outline-danger btn-sm rounded-pill px-2" style="font-size:0.68rem;" onclick="return confirmRejection(this)">Cancel &amp; Refund NGN</button>
                                            <?php else: ?>
                                                <button type="submit" name="action" value="cancel_refund_p2a_sell" class="btn btn-outline-danger btn-sm rounded-pill px-2" style="font-size:0.68rem;" onclick="return confirmRejection(this)">Cancel &amp; Refund Crypto</button>
                                            <?php endif; ?>
                                        </form>
                                    <?php elseif ($s === '1' && $rowType === 'a2p_buy'): ?>
                                        <span class="text-muted" style="font-size:0.68rem;">External On-Chain Fulfilled</span>
                                    <?php else: ?>
                                        <span class="text-muted" style="font-size:0.7rem;">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endwhile; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>
</section>

<script>
function selectOnlyBlockPayneAssets() {
    document.querySelectorAll('tr[data-bp-supported]').forEach(tr => {
        const cb = tr.querySelector('.adm-asset-enabled');
        if (cb) cb.checked = (tr.getAttribute('data-bp-supported') === '1');
    });
}
function confirmRejection(btn) {
    const form = btn.closest('form');
    const reason = (form?.querySelector('input[name="reason"]')?.value || '').trim();
    if (!reason) {
        if (window.Swal) Swal.fire('Required', 'Please provide a cancellation/refund reason.', 'warning');
        else alert('Please provide a cancellation/refund reason.');
        return false;
    }
    const label = (btn?.textContent || '').trim() || 'cancel and refund this order';
    return confirm('Are you sure you want to ' + label.toLowerCase() + '?');
}
</script>

<?php bc_adm_foot(array("area" => "admin")); ?>
