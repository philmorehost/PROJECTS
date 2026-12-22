<?php
// Reusable transaction history design component
// Expects: $query_result (mysqli result), $is_admin (bool), $is_batch (bool)

$is_batch = $is_batch ?? false;
$show_vendor_col = !empty($show_vendor_info) && !$is_batch;
$tx_receipt_source = isset($tx_receipt_source) ? (string)$tx_receipt_source : '';
$po_bulk_source = (isset($po_bulk_select_source) && in_array($po_bulk_select_source, array('web', 'app'), true) && !empty($is_admin) && !$is_batch) ? $po_bulk_select_source : '';

if ($query_result && mysqli_num_rows($query_result) >= 1) {
    $show_actions = ($is_admin && ((isset($is_payment_order) && $is_payment_order) || (isset($is_fund_transfer) && $is_fund_transfer) || (isset($inline_approve_page) && $inline_approve_page !== ''))) || (!$is_admin);
    echo '<div class="card border-0 shadow-sm rounded-4 overflow-hidden mt-3">';
    echo '<div class="table-responsive">';
    echo '<table class="table table-hover align-middle mb-0">';
    echo '<thead class="bg-light"><tr>' . ($po_bulk_source !== '' ? '<th class="border-0 ps-3" style="width:38px;"><input type="checkbox" class="form-check-input po-select-all" data-po-source="' . htmlspecialchars($po_bulk_source, ENT_QUOTES, 'UTF-8') . '" title="Select all visible pending orders"></th>' : '') . '<th class="border-0 px-4 py-3">Type</th>' . ($show_vendor_col ? '<th class="border-0 py-3">Vendor</th>' : '') . '<th class="border-0 py-3">' . ($is_batch ? 'Batch ID' : 'Reference') . '</th><th class="border-0 py-3 text-end px-4">' . ($is_batch ? 'Details' : 'Amount') . '</th><th class="border-0 py-3 text-center">Status</th>' . ($show_actions ? '<th class="border-0 py-3 text-center">Action</th>' : '') . '</tr></thead>';
    echo '<tbody>';

    while ($row = mysqli_fetch_assoc($query_result)) {
        if ($is_batch) {
            $type = ucwords($row["product_name"]);
            $ref = $row["batch_number"];

            $vid = mysqli_real_escape_string($connection_server, $row['vendor_id']);
            $uname = mysqli_real_escape_string($connection_server, $row['username']);
            $bnum = mysqli_real_escape_string($connection_server, $row["batch_number"]);

            $get_successful_batch_transaction = mysqli_fetch_assoc(mysqli_query($connection_server, "SELECT COUNT(*) as count FROM sas_transactions WHERE vendor_id='$vid' AND username='$uname' AND status='1' AND batch_number='$bnum'"))['count'];
            $get_pending_batch_transaction = mysqli_fetch_assoc(mysqli_query($connection_server, "SELECT COUNT(*) as count FROM sas_transactions WHERE vendor_id='$vid' AND username='$uname' AND status='2' AND batch_number='$bnum'"))['count'];
            $get_failed_batch_transaction = mysqli_fetch_assoc(mysqli_query($connection_server, "SELECT COUNT(*) as count FROM sas_transactions WHERE vendor_id='$vid' AND username='$uname' AND status='3' AND batch_number='$bnum'"))['count'];

            $status_summary = "S:$get_successful_batch_transaction P:$get_pending_batch_transaction F:$get_failed_batch_transaction";
            $amount_display = '<div class="small text-muted">'.$status_summary.'</div>';
            $status_text = "Batch Summary";
            $status_class = "text-primary";
            $onclick = 'window.location.href=' . json_encode('BatchDetails.php?batch=' . rawurlencode($ref), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        } else {
            if (isset($row["product_name"]) && isset($row["api_type"])) {
                $type = ucwords(($row["product_name"] ?? '') . " " . str_replace(["-", "_"], " ", ($row["api_type"] ?? '')));
            } else if (!empty($row["api_id"]) && !empty($row["product_id"])) {
                $vid = $row['vendor_id'];
                $get_prod = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_products WHERE vendor_id='$vid' && id='".$row["product_id"]."' LIMIT 1"));
                $get_api = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_apis WHERE vendor_id='$vid' && id='".$row["api_id"]."' LIMIT 1"));
                $type = ucwords(($get_prod["product_name"] ?? '') . " " . str_replace(["-", "_"], " ", ($get_api["api_type"] ?? '')));
            } else {
                $type = ucwords($row["type_alternative"] ?? $row["description"] ?? 'Transaction');
            }
            if (!$is_admin && function_exists('bc_mask_provider_names')) {
                $type = bc_mask_provider_names($type);
            }
            $ref = $row['reference'];
            $raw_amt = $row['discounted_amount'] ?? ($row['amount'] ?? 0);
            $amount = number_format(is_numeric($raw_amt) ? (float)$raw_amt : 0.0, 2);
            $amount_display = '<div class="fw-bold">₦'.$amount.'</div>';
            $status_text = tranStatus($row['status']);
            $status_class = ($row['status'] == 1 ? 'text-success' : (($row['status'] == 2 || $row['status'] == 6) ? 'text-warning' : 'text-danger'));
            $onclick = 'showTransactionDetails(' . json_encode((string)$ref, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ', ' . ($is_admin ? 'true' : 'false') . ($tx_receipt_source !== '' ? ', ' . json_encode($tx_receipt_source, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) : '') . ')';
        }

        $date = date('M d, Y H:i', strtotime($row['date']));

        echo '<tr class="cursor-pointer" tabindex="0" role="button" onkeydown="if(event.target===this &amp;&amp; (event.key===&quot;Enter&quot; || event.key===&quot; &quot;)){event.preventDefault();this.click();}" onclick="' . htmlspecialchars($onclick, ENT_QUOTES, 'UTF-8') . '">';
        if ($po_bulk_source !== '') {
            echo '<td class="ps-3" onclick="event.stopPropagation();">'
                . ((string)$row['status'] === '2'
                    ? '<input type="checkbox" class="form-check-input po-row-check po-check-' . htmlspecialchars($po_bulk_source, ENT_QUOTES, 'UTF-8') . '" data-po-source="' . htmlspecialchars($po_bulk_source, ENT_QUOTES, 'UTF-8') . '" value="' . htmlspecialchars((string)$ref, ENT_QUOTES, 'UTF-8') . '">'
                    : '')
                . '</td>';
        }
        echo '<td class="px-4">
                ' . (!empty($row["product_unique_id"]) ? '<div class="text-primary fw-bold mb-1" style="font-size:15px; letter-spacing: 0.5px;">' . htmlspecialchars($row["product_unique_id"]) . '</div>' : '') . '
                <div class="fw-bold text-dark" style="font-size:13px;">' . htmlspecialchars($type) . '</div>
                <div class="text-muted" style="font-size:11px;">' . $date . ((!empty($is_admin) || !empty($show_vendor_col)) && !empty($row['username']) ? ' · Customer: <strong>' . htmlspecialchars((string)$row['username'], ENT_QUOTES, 'UTF-8') . '</strong>' . (!empty($row['recipient_username']) ? ' → <strong>' . htmlspecialchars((string)$row['recipient_username'], ENT_QUOTES, 'UTF-8') . '</strong>' : '') : '') . '</div>
              </td>';
        if ($show_vendor_col) {
            $v_name = trim((string)($row['vendor_name'] ?? ''));
            if ($v_name === '' && !empty($row['vendor_business_name'])) {
                $v_name = trim((string)$row['vendor_business_name']);
            }
            if ($v_name === '' && !empty($row['vendor_id'])) {
                $v_name = 'Vendor #' . (int)$row['vendor_id'];
            }
            $v_email = trim((string)($row['vendor_email'] ?? ''));
            $v_site = trim((string)($row['vendor_website'] ?? ''));
            echo '<td>';
            echo '<div class="fw-semibold text-dark" style="font-size:13px;">' . htmlspecialchars($v_name !== '' ? $v_name : 'Unknown Vendor', ENT_QUOTES, 'UTF-8') . '</div>';
            if ($v_email !== '') {
                echo '<div class="text-muted" style="font-size:11px;">' . htmlspecialchars($v_email, ENT_QUOTES, 'UTF-8') . '</div>';
            }
            if ($v_site !== '') {
                echo '<div class="text-primary" style="font-size:11px;">' . htmlspecialchars($v_site, ENT_QUOTES, 'UTF-8') . '</div>';
            }
            echo '</td>';
        }
        echo '<td><span class="badge bg-light text-dark fw-normal border">' . htmlspecialchars($ref) . '</span></td>';
        echo '<td class="text-end px-4">
                ' . $amount_display . '
              </td>';
        echo '<td class="text-center px-4">
                <div class="small ' . $status_class . ' fw-bold">' . strtoupper($status_text) . '</div>
                ' . ($row['status'] == 3 && function_exists('bc_get_ai_failure_explanation') ? 
                    '<div class="mt-1"><span class="badge bg-info bg-opacity-10 text-info border-info border" style="font-size:9px; cursor:help;" title="' . htmlspecialchars(bc_get_ai_failure_explanation($row['description'] ?? '')) . '"><i class="bi bi-robot me-1"></i>SMART ASSIST</span></div>' 
                    : '') . '
              </td>';
                // §29: approvals are POST forms (CSRF token + PIN + 2FA code),
                // never GET links — a GET approval can be fired by an <img>
                // tag on any page a logged-in admin happens to open.
                $bc_order_csrf = function_exists('bc_csrf_field') ? bc_csrf_field() : '';
                $bc_tx_csrf_val = (string)($_SESSION['bc_admin_transactions_csrf'] ?? '');
                $bc_mk_order_form = function ($page, $buttons) use ($bc_order_csrf, $ref) {
                    $h = '<form method="post" action="' . $page . '" class="d-flex gap-1 align-items-center justify-content-center flex-wrap" onclick="event.stopPropagation();">'
                        . $bc_order_csrf
                        . '<input type="hidden" name="order-ref" value="' . htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') . '">'
                        . '<input type="password" name="pin" maxlength="8" inputmode="numeric" autocomplete="off" placeholder="PIN" title="Security PIN" style="width:68px;min-width:68px;font-size:11px;" class="form-control form-control-sm py-0">'
                        . '<input type="text" name="otp_code" maxlength="8" inputmode="numeric" autocomplete="off" placeholder="2FA" title="Authenticator or email code" style="width:68px;min-width:68px;font-size:11px;" class="form-control form-control-sm py-0">'
                        . '<input type="hidden" name="totp_code" value="">';
                    foreach ($buttons as $b) {
                        $h .= '<button type="submit" name="order-status" value="' . $b[0] . '" class="' . $b[2] . '" style="font-size:11px;">' . $b[1] . '</button>';
                    }
                    return $h . '</form>';
                };
                $bc_mk_tx_form = function ($buttons) use ($bc_order_csrf, $bc_tx_csrf_val, $ref) {
                    $h = '<form method="post" action="Transactions.php" class="d-flex gap-1 align-items-center justify-content-center flex-wrap" onclick="event.stopPropagation();">'
                        . $bc_order_csrf
                        . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($bc_tx_csrf_val, ENT_QUOTES, 'UTF-8') . '">'
                        . '<input type="hidden" name="transaction_ref" value="' . htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') . '">'
                        . '<input type="password" name="pin" maxlength="8" inputmode="numeric" autocomplete="off" placeholder="PIN" title="Security PIN" style="width:68px;min-width:68px;font-size:11px;" class="form-control form-control-sm py-0">'
                        . '<input type="text" name="otp_code" maxlength="8" inputmode="numeric" autocomplete="off" placeholder="2FA" title="Authenticator or email code" style="width:68px;min-width:68px;font-size:11px;" class="form-control form-control-sm py-0">'
                        . '<input type="hidden" name="totp_code" value="">';
                    foreach ($buttons as $b) {
                        $confirm_attr = '';
                        if (!empty($b[3])) {
                            $confirm_js = 'if(!confirm(' . json_encode($b[3]) . ')){if(this.form)this.form._bcLastSubmitter=null;return false;}';
                            $confirm_attr = ' onclick="' . htmlspecialchars($confirm_js, ENT_QUOTES, 'UTF-8') . '"';
                        }
                        $h .= '<button type="submit" name="bulk_action" value="' . htmlspecialchars($b[0], ENT_QUOTES, 'UTF-8') . '" class="' . htmlspecialchars($b[2], ENT_QUOTES, 'UTF-8') . '" style="font-size:11px;"' . $confirm_attr . '>' . htmlspecialchars($b[1], ENT_QUOTES, 'UTF-8') . '</button>';
                    }
                    return $h . '</form>';
                };
                $is_wallet_funding_row = (
                    ($row['product_unique_id'] ?? '') == 'wallet_funding' ||
                    ($row['product_unique_id'] ?? '') == 'manual_funding' ||
                    stripos($row['type_alternative'] ?? '', 'Wallet Funding') !== false ||
                    stripos($row['type_alternative'] ?? '', 'Wallet Credit') !== false ||
                    stripos($row['type_alternative'] ?? '', 'Refund') !== false
                );
        if ($show_actions) {
            echo '<td class="text-center" onclick="event.stopPropagation();">';
            if ($row['status'] == 2) {
                echo '<div class="d-flex gap-1 justify-content-center align-items-center flex-wrap">';
                if ($is_admin) {

                    // Use inline_approve_page for Transactions.php-sourced wallet-funding entries
                    $approve_page = isset($inline_approve_page) ? $inline_approve_page : null;
                    if ($approve_page && $is_wallet_funding_row) {
                        echo $bc_mk_order_form($approve_page, array(array('approve', 'Approve', 'btn btn-primary btn-sm py-1 px-2'), array('cancel', 'Cancel', 'btn btn-danger btn-sm py-1 px-2')));
                    } else if (isset($is_payment_order) && $is_payment_order) {
                        if (isset($inline_approve_page) && $inline_approve_page === 'Transactions.php') {
                            if ((int)($row['api_id'] ?? 0) > 0) {
                                echo '<a href="Transactions.php?review_requery=' . urlencode($ref) . '" class="btn btn-warning btn-sm py-1 px-2 text-dark" style="font-size:11px;" title="Check current status with the provider">Requery</a>';
                            }
                            echo $bc_mk_tx_form(array(
                                array('recover_success', 'Confirm Delivered', 'btn btn-success btn-sm py-1 px-2', 'Confirm that the provider delivered this transaction and mark it successful?'),
                                array('cancel_provider_pending', 'Cancel & Refund', 'btn btn-outline-danger btn-sm py-1 px-2', 'Confirm the provider failed this transaction? The customer will be refunded immediately.'),
                            ));
                        } else {
                            echo $bc_mk_order_form('PaymentOrders.php', array(array('2', 'Approve', 'btn btn-primary btn-sm py-1 px-2'), array('1', 'Reject', 'btn btn-danger btn-sm py-1 px-2')));
                        }
                    } else if (isset($is_fund_transfer) && $is_fund_transfer) {
                        echo $bc_mk_order_form('FundTransferRequests.php', array(array('2', 'Approve', 'btn btn-primary btn-sm py-1 px-2'), array('1', 'Reject', 'btn btn-danger btn-sm py-1 px-2'), array('3', 'Cancel', 'btn btn-dark btn-sm py-1 px-2')));
                    }
                } else {
                    // User Actions
                    if ($row['type_alternative'] == 'Wallet Funding' || $row['product_unique_id'] == 'wallet_funding') {
                        $retry_amt = (float)($row['amount'] ?? 0);
                        echo '<a href="Fund.php?retry_ref=' . $ref . '&amount=' . $retry_amt . '" class="btn btn-success btn-sm py-1 px-2" style="font-size:11px;">Pay Now</a>';
                    } else {
                        echo '<span class="text-muted small">Pending</span>';
                    }
                }
                echo '</div>';
            } elseif ((int)$row['status'] === 6 && $is_admin && isset($inline_approve_page) && $inline_approve_page === 'Transactions.php' && !$is_wallet_funding_row) {
                echo '<div class="d-flex gap-1 justify-content-center align-items-center flex-wrap">';
                if (($row['type_alternative'] ?? '') === 'Bank Transfer') {
                    echo '<a href="Withdrawals.php" class="btn btn-outline-primary btn-sm py-1 px-2" style="font-size:11px;" title="Release back to pending or manage in Withdrawals">Withdrawals</a>';
                } elseif ((int)($row['api_id'] ?? 0) > 0) {
                    echo '<a href="' . $inline_approve_page . '?review_requery=' . urlencode($ref) . '" class="btn btn-warning btn-sm py-1 px-2 text-dark" style="font-size:11px;" title="Check status with Provider">Requery</a>';
                }
                echo $bc_mk_tx_form(array(
                    array('recover_success', 'Confirm Delivered', 'btn btn-success btn-sm py-1 px-2', 'Confirm from your provider dashboard that this transaction actually succeeded and mark it successful?'),
                    array('cancel_provider_pending', 'Cancel & Refund', 'btn btn-outline-danger btn-sm py-1 px-2', 'Confirm from your provider dashboard that this transfer/transaction was NOT delivered? The customer will be refunded immediately.'),
                ));
                echo '</div>';
            } elseif ($row['status'] == 3 && $is_admin && isset($inline_approve_page) && $inline_approve_page === 'Transactions.php' && !$is_wallet_funding_row) {
                echo '<div class="d-flex gap-1 justify-content-center align-items-center flex-wrap">';
                if ((int)($row['api_id'] ?? 0) > 0) {
                    echo '<a href="' . $inline_approve_page . '?review_requery=' . urlencode($ref) . '" class="btn btn-warning btn-sm py-1 px-2 text-dark" style="font-size:11px;" title="Check status with Provider">Requery</a>';
                }
                echo $bc_mk_tx_form(array(
                    array('recover_success', 'Restore Success', 'btn btn-success btn-sm py-1 px-2', 'Confirm provider delivery? The user will be billed again to reverse the refund.'),
                ));
                echo '</div>';
            } elseif ((int)$row['status'] === 1 && $is_admin && isset($inline_approve_page) && $inline_approve_page === 'Transactions.php' && !$is_wallet_funding_row
                && stripos((string)($row['type_alternative'] ?? ''), 'Credit') === false
                && stripos((string)($row['type_alternative'] ?? ''), 'Deposit') === false
                && stripos((string)($row['type_alternative'] ?? ''), 'Funding') === false
                && stripos((string)($row['type_alternative'] ?? ''), 'Conversion') === false
                && !empty($row['username'])) {
                echo '<a href="ShareFund.php?type=refund&amp;ref=' . urlencode((string)$ref) . '" class="btn btn-outline-primary btn-sm py-1 px-2" style="font-size:11px;" title="Open Share Fund pre-filled to refund this transaction">Refund</a>';
            } elseif (!$is_admin && !$is_batch && !$is_wallet_funding_row) {
                $row_api_type = strtolower(trim((string)($row['api_type'] ?? '')));
                $row_alt_low = strtolower(trim((string)($row['type_alternative'] ?? '')));
                $is_repeatable_vtu = in_array($row_api_type, array('airtime', 'sme-data', 'cg-data', 'dd-data', 'shared-data', 'cable', 'electric', 'betting', 'exam'), true)
                    || preg_match('/\b(airtime|data|cable|electric|betting|exam)\b/i', $row_alt_low);
                $is_non_vtu_fin = preg_match('/\b(credit|deposit|funding|conversion|refund|share\s*fund|send\s*fund|wallet|withdraw|payout|card|transfer)\b/i', $row_alt_low);
                if ($is_repeatable_vtu && !$is_non_vtu_fin && !empty($row['product_unique_id'])) {
                    $btn_target = preg_replace('/\s+/', '', (string)$row['product_unique_id']);
                    $btn_amt = number_format((float)($row['amount'] ?? 0), 2);
                    $ba_limit_type = '';
                    if ($row_api_type === 'airtime' || ($row_api_type === '' && strpos($row_alt_low, 'airtime') !== false)) {
                        $ba_limit_type = 'airtime';
                    } elseif (in_array($row_api_type, array('sme-data', 'cg-data', 'dd-data', 'shared-data', 'data'), true) || ($row_api_type === '' && strpos($row_alt_low, 'data') !== false)) {
                        $ba_limit_type = 'data';
                    } elseif ($row_api_type === 'cable' || ($row_api_type === '' && strpos($row_alt_low, 'cable') !== false)) {
                        $ba_limit_type = 'cable';
                    } elseif ($row_api_type === 'electric' || ($row_api_type === '' && strpos($row_alt_low, 'electric') !== false)) {
                        $ba_limit_type = 'electric';
                    } elseif ($row_api_type === 'betting' || ($row_api_type === '' && strpos($row_alt_low, 'betting') !== false)) {
                        $ba_limit_type = 'betting';
                    } elseif ($row_api_type === 'exam' || ($row_api_type === '' && strpos($row_alt_low, 'exam') !== false)) {
                        $ba_limit_type = 'exam';
                    }
                    echo '<button type="button" class="btn btn-outline-primary btn-sm py-1 px-2 rounded-pill fw-bold" style="font-size:11px;white-space:nowrap;"'
                        . ' data-ref="' . htmlspecialchars((string)$ref, ENT_QUOTES, 'UTF-8') . '"'
                        . ' data-label="' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . '"'
                        . ' data-target="' . htmlspecialchars($btn_target, ENT_QUOTES, 'UTF-8') . '"'
                        . ' data-amount="' . htmlspecialchars($btn_amt, ENT_QUOTES, 'UTF-8') . '"'
                        . ' data-limit-type="' . htmlspecialchars($ba_limit_type, ENT_QUOTES, 'UTF-8') . '"'
                        . ' onclick="event.stopPropagation(); window.bcBuyAgain && window.bcBuyAgain(this);">'
                        . '<i class="bi bi-arrow-repeat me-1"></i>Buy Again</button>';
                } else {
                    echo '-';
                }
            } else {
                echo '-';
            }
            echo '</td>';
        }
        echo '</tr>';
    }

    echo '</tbody></table></div></div>';
} else {
    echo '<div class="text-center py-5 text-muted">No transactions found</div>';
}

if (empty($is_admin) && empty($GLOBALS['__bc_buy_again_rendered'])) {
    $GLOBALS['__bc_buy_again_rendered'] = true;
    $ba_csrf = !empty($_SESSION['_csrf_token'])
        ? (string)$_SESSION['_csrf_token']
        : ((function_exists('bc_generate_csrf_token') && (session_status() === PHP_SESSION_ACTIVE || !headers_sent())) ? bc_generate_csrf_token() : '');
    $ba_force_pin = (int)($GLOBALS['force_security_pin_for_users'] ?? ($GLOBALS['select_vendor_table']['force_security_pin'] ?? ($GLOBALS['get_vendor_details']['force_security_pin'] ?? 0)));
    ?>
<div id="bcBuyAgainModal" style="display:none;position:fixed;inset:0;z-index:1060;background:rgba(15,23,42,.55);align-items:center;justify-content:center;padding:16px;" onclick="if(event.target===this)window.bcCloseBuyAgain();">
    <div style="width:100%;max-width:410px;background:#fff;border-radius:20px;box-shadow:0 24px 60px rgba(2,6,23,.32);overflow:hidden;">
        <div class="px-4 py-3 border-bottom d-flex align-items-center justify-content-between bg-light">
            <h6 class="m-0 fw-bold text-dark"><i class="bi bi-arrow-repeat text-primary me-2"></i>Repeat Purchase</h6>
            <button type="button" class="btn-close" aria-label="Close" onclick="window.bcCloseBuyAgain();"></button>
        </div>
        <div class="p-4">
            <div id="bcBaSummary" class="p-3 rounded-3 bg-light border mb-3 small"></div>
            <div id="bcBaPinWrap" style="display:none;">
                <label for="bcBaPinInput" class="form-label small fw-bold text-uppercase">Enter 4-Digit Transaction PIN</label>
                <div class="input-group mb-2">
                    <input id="bcBaPinInput" type="password" inputmode="numeric" maxlength="4" autocomplete="one-time-code" data-lpignore="true" data-1p-ignore="true" class="form-control form-control-lg text-center fw-bold" placeholder="••••">
                    <button type="button" class="btn btn-outline-secondary" onclick="var i=document.getElementById('bcBaPinInput');if(i){i.type=(i.type==='password'?'text':'password');}"><i class="bi bi-eye"></i></button>
                </div>
                <div class="d-grid gap-2 mt-2" style="grid-template-columns:repeat(3,1fr);">
                    <?php foreach (['1','2','3','4','5','6','7','8','9','Clear','0','⌫'] as $k): ?>
                        <button type="button" class="btn btn-outline-secondary btn-sm fw-bold py-2" data-ba-key="<?php echo htmlspecialchars($k, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($k, ENT_QUOTES, 'UTF-8'); ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <div id="bcBaStatus" class="small mt-3"></div>
            <div class="d-flex gap-2 mt-3">
                <button type="button" class="btn btn-light border flex-fill rounded-pill fw-semibold" onclick="window.bcCloseBuyAgain();">Close</button>
                <button type="button" id="bcBaConfirmBtn" class="btn btn-primary flex-fill rounded-pill fw-bold" onclick="window.bcSubmitBuyAgain();">Buy Again Now</button>
            </div>
        </div>
    </div>
</div>
<script>
(function(){
    if (window.__bcBuyAgainInit) return;
    window.__bcBuyAgainInit = true;
    var CSRF = <?php echo json_encode($ba_csrf); ?>;
    var FORCE_PIN = <?php echo $ba_force_pin === 1 ? 'true' : 'false'; ?>;
    var activeItem = null;
    var submitting = false;
    var limitChecking = false;
    var limitOk = true;
    var limitCheckSeq = 0;
    var limitAbortCtrl = null;
    window.__bcIdLimitCache = window.__bcIdLimitCache || new Map();

    function escHtml(v) {
        return String(v == null ? '' : v)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function setBaBtnState(blocked, label) {
        var confirmBtn = document.getElementById('bcBaConfirmBtn');
        var pinEl = document.getElementById('bcBaPinInput');
        if (confirmBtn) {
            confirmBtn.disabled = !!blocked;
            confirmBtn.style.pointerEvents = blocked ? 'none' : 'auto';
            confirmBtn.classList.toggle('btn-secondary', !!blocked);
            confirmBtn.classList.toggle('btn-primary', !blocked);
            if (label) confirmBtn.textContent = label;
        }
        if (pinEl) pinEl.disabled = !!blocked;
        document.querySelectorAll('[data-ba-key]').forEach(function (kBtn) {
            kBtn.disabled = !!blocked;
        });
    }

    function applyBaLimitBlocked(msg) {
        limitChecking = false;
        limitOk = false;
        var pinWrap = document.getElementById('bcBaPinWrap');
        var st = document.getElementById('bcBaStatus');
        if (pinWrap) pinWrap.style.display = 'none';
        setBaBtnState(true, 'Limit Reached');
        if (st) {
            st.innerHTML = '<div class="alert alert-danger py-2 mb-0 fw-semibold"><i class="bi bi-shield-exclamation me-1"></i>' + escHtml(msg || 'Daily purchase limit reached for this recipient ID. Purchase blocked.') + '</div>';
        }
    }

    window.bcCloseBuyAgain = function () {
        var m = document.getElementById('bcBuyAgainModal');
        if (m) m.style.display = 'none';
        if (limitAbortCtrl) { try { limitAbortCtrl.abort(); } catch (e) {} limitAbortCtrl = null; }
        limitCheckSeq++;
        limitChecking = false;
        limitOk = true;
        submitting = false;
        activeItem = null;
    };

    window.bcBuyAgain = function (btn) {
        if (!btn) return;
        if (limitAbortCtrl) { try { limitAbortCtrl.abort(); } catch (e) {} limitAbortCtrl = null; }
        var rawTarget = String(btn.getAttribute('data-target') || '').replace(/[\s\u00A0\u200B-\u200D\uFEFF]+/g, '');
        activeItem = {
            ref: btn.getAttribute('data-ref') || '',
            label: btn.getAttribute('data-label') || 'VTU Purchase',
            target: rawTarget,
            amount: btn.getAttribute('data-amount') || '0.00',
            limitType: String(btn.getAttribute('data-limit-type') || '').toLowerCase()
        };
        var sum = document.getElementById('bcBaSummary');
        var pinWrap = document.getElementById('bcBaPinWrap');
        var pinEl = document.getElementById('bcBaPinInput');
        var st = document.getElementById('bcBaStatus');
        var modal = document.getElementById('bcBuyAgainModal');
        if (!modal || !sum) return;

        sum.textContent = '';
        [['Service:', activeItem.label], ['Recipient / ID:', activeItem.target], ['Amount:', '₦' + activeItem.amount]].forEach(function(pair){
            var row = document.createElement('div');
            var strong = document.createElement('strong');
            strong.textContent = pair[0] + ' ';
            row.appendChild(strong);
            row.appendChild(document.createTextNode(String(pair[1])));
            sum.appendChild(row);
        });
        if (st) st.innerHTML = '';
        if (pinEl) pinEl.value = '';
        limitOk = true;
        limitChecking = false;
        if (pinWrap) pinWrap.style.display = FORCE_PIN ? 'block' : 'none';
        setBaBtnState(false, 'Buy Again Now');
        modal.style.display = 'flex';

        var checkableTypes = ['airtime', 'data', 'cable', 'electric', 'betting'];
        var shouldCheckLimit = checkableTypes.indexOf(activeItem.limitType) !== -1 && /^[0-9]{5,}$/.test(activeItem.target);

        if (!shouldCheckLimit) {
            if (!FORCE_PIN) {
                window.bcSubmitBuyAgain();
            } else if (pinEl) {
                setTimeout(function(){ pinEl.focus(); }, 60);
            }
            return;
        }

        var cacheKey = activeItem.limitType + ':' + activeItem.target;
        var cached = window.__bcIdLimitCache.get(cacheKey);
        if (cached && (Date.now() - cached.ts) < 15000) {
            if (cached.limit_reached) {
                applyBaLimitBlocked(cached.message || ('ABUSE LIMIT: Limit reached for ' + activeItem.target + '.'));
                return;
            }
            limitChecking = false;
            limitOk = true;
            setBaBtnState(false, 'Buy Again Now');
            if (!FORCE_PIN) {
                window.bcSubmitBuyAgain();
            } else if (pinEl) {
                setTimeout(function(){ pinEl.focus(); }, 60);
            }
            return;
        }

        limitChecking = true;
        limitOk = false;
        if (pinWrap) pinWrap.style.display = 'none';
        setBaBtnState(true, 'Checking Limit...');
        if (st) st.innerHTML = '<div class="text-info small fw-semibold"><i class="bi bi-shield-check me-1"></i>Verifying daily purchase limit...</div>';

        var seq = ++limitCheckSeq;
        limitAbortCtrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        fetch('/web/ajax-check-id-limit.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            signal: limitAbortCtrl ? limitAbortCtrl.signal : undefined,
            body: JSON.stringify({ id: activeItem.target, type: activeItem.limitType })
        })
        .then(function(r){ return r.json(); })
        .then(function(data){
            if (seq !== limitCheckSeq || !activeItem) return;
            limitChecking = false;
            if (data && data.status === 'success') {
                window.__bcIdLimitCache.set(cacheKey, {
                    limit_reached: !!data.limit_reached,
                    message: data.message || '',
                    ts: Date.now()
                });
                if (data.limit_reached) {
                    applyBaLimitBlocked(data.message || ('ABUSE LIMIT: Limit reached for ' + activeItem.target + '.'));
                    return;
                }
            }
            limitOk = true;
            if (st) st.innerHTML = '';
            if (pinWrap) pinWrap.style.display = FORCE_PIN ? 'block' : 'none';
            setBaBtnState(false, 'Buy Again Now');
            if (!FORCE_PIN) {
                window.bcSubmitBuyAgain();
            } else if (pinEl) {
                setTimeout(function(){ pinEl.focus(); }, 60);
            }
        })
        .catch(function(err){
            if (err && err.name === 'AbortError') return;
            if (seq !== limitCheckSeq || !activeItem) return;
            limitChecking = false;
            limitOk = true;
            if (st) st.innerHTML = '';
            if (pinWrap) pinWrap.style.display = FORCE_PIN ? 'block' : 'none';
            setBaBtnState(false, 'Buy Again Now');
            if (!FORCE_PIN) {
                window.bcSubmitBuyAgain();
            } else if (pinEl) {
                setTimeout(function(){ pinEl.focus(); }, 60);
            }
        });
    };

    window.bcSubmitBuyAgain = function () {
        if (!activeItem || submitting || limitChecking || !limitOk) return;
        var pinEl = document.getElementById('bcBaPinInput');
        var st = document.getElementById('bcBaStatus');
        var confirmBtn = document.getElementById('bcBaConfirmBtn');
        var pinVal = pinEl ? String(pinEl.value || '').trim() : '';
        if (FORCE_PIN && !/^[0-9]{4}$/.test(pinVal)) {
            if (st) st.innerHTML = '<div class="alert alert-warning py-2 mb-0">Enter your 4-digit Transaction PIN.</div>';
            return;
        }
        submitting = true;
        setBaBtnState(true, 'Processing...');
        if (st) st.innerHTML = '<div class="text-primary fw-semibold"><i class="bi bi-hourglass-split me-1"></i>Repeating purchase...</div>';

        var fd = new FormData();
        fd.append('_csrf_token', CSRF);
        fd.append('ref', activeItem.ref);
        fd.append('pin', pinVal);

        fetch('ajax-vtu-repeat.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function(r){ return r.json(); })
            .then(function(data){
                submitting = false;
                if (data && (data.code === 'limit_reached' || data.limit_reached)) {
                    if (activeItem && activeItem.limitType && activeItem.target) {
                        window.__bcIdLimitCache.set(activeItem.limitType + ':' + activeItem.target, {
                            limit_reached: true,
                            message: data.desc || data.message || '',
                            ts: Date.now()
                        });
                    }
                    applyBaLimitBlocked(data.desc || data.message || 'Daily purchase limit reached for this recipient ID.');
                    return;
                }
                setBaBtnState(false, 'Buy Again Now');
                if (data && data.status === 'redirect' && data.fallback_url) {
                    window.location.href = data.fallback_url;
                    return;
                }
                if (data && data.code === 'pin_required') {
                    FORCE_PIN = true;
                    var pw = document.getElementById('bcBaPinWrap');
                    if (pw) pw.style.display = 'block';
                    if (pinEl) { pinEl.value = ''; setTimeout(function(){ pinEl.focus(); }, 60); }
                    if (st) st.innerHTML = '<div class="alert alert-warning py-2 mb-0">' + escHtml(data.desc || data.message || 'Transaction PIN required.') + '</div>';
                    return;
                }
                var ok = data && (data.status === 'success' || data.status === 'pending');
                if (ok) {
                    if (window.__bcIdLimitCache) window.__bcIdLimitCache.clear();
                    if (typeof data.new_balance === 'number' && !isNaN(data.new_balance)) {
                        var fmtBal = Number(data.new_balance).toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                        window.VTU_WALLET_BALANCE = data.new_balance;
                        document.querySelectorAll('[data-pk-balance-value]').forEach(function(el){ el.textContent = fmtBal; });
                        document.querySelectorAll('.vtu-bal-amt').forEach(function(el){ el.textContent = '₦' + fmtBal; });
                    }
                    window.bcCloseBuyAgain();
                    var isPending = data.status === 'pending';
                    var title = isPending ? 'Pending' : 'Successful!';
                    var bodyMsg = escHtml(data.desc || (isPending ? 'Transaction Pending' : 'Transaction Successful'));
                    if (data.response_desc) {
                        bodyMsg += '<div class="small text-muted mt-1">' + escHtml(data.response_desc) + '</div>';
                    }
                    if (data.bonus_message) {
                        bodyMsg += '<div class="small text-success mt-1">' + escHtml(String(data.bonus_message).replace(/<br\s*\/?>/gi, ' ')) + '</div>';
                    }
                    if (data.ref) {
                        bodyMsg += '<div style="margin-top:8px;"><span class="badge bg-secondary" style="font-size:11px;">Ref: ' + escHtml(data.ref) + '</span></div>';
                    }
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: isPending ? 'warning' : 'success',
                            title: title,
                            html: '<div style="word-break:break-word;line-height:1.5;">' + bodyMsg + '</div>',
                            confirmButtonText: 'OK'
                        }).then(function(){
                            window.location.reload();
                        });
                    } else {
                        window.location.reload();
                    }
                    return;
                }
                var errMsg = (data && (data.desc || data.message)) ? (data.desc || data.message) : 'Unable to complete repeat purchase.';
                if (st) {
                    st.innerHTML = '<div class="alert alert-danger py-2 mb-0">' + escHtml(errMsg) + '</div>';
                }
            })
            .catch(function(){
                submitting = false;
                setBaBtnState(false, 'Buy Again Now');
                if (st) st.innerHTML = '<div class="alert alert-danger py-2 mb-0">Network error. Please try again.</div>';
            });
    };

    var pinInp = document.getElementById('bcBaPinInput');
    if (pinInp) {
        pinInp.addEventListener('input', function () {
            pinInp.value = String(pinInp.value || '').replace(/[^0-9]/g, '').slice(0, 4);
            if (pinInp.value.length === 4) window.bcSubmitBuyAgain();
        });
    }
    document.querySelectorAll('[data-ba-key]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (!pinInp) return;
            var k = btn.getAttribute('data-ba-key');
            if (k === 'Clear') pinInp.value = '';
            else if (k === '⌫') pinInp.value = pinInp.value.slice(0, -1);
            else if (pinInp.value.length < 4) pinInp.value += k;
            if (pinInp.value.length === 4) window.bcSubmitBuyAgain();
        });
    });
})();
</script>
<?php
}
?>
<style>
.cursor-pointer { cursor: pointer; }
.rounded-4 { border-radius: 1rem !important; }
</style>
