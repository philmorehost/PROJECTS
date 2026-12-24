<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
 bc_secure_session_start();
    include("../func/bc-admin-config.php");
if (isset($_GET['mark_success']) || isset($_GET['requery'])) {
    http_response_code(405); exit('Financial state changes cannot be requested by GET. Use the authenticated reconciliation workflow.');
}


    if (empty($_SESSION["bc_admin_transactions_csrf"])) {
        $_SESSION["bc_admin_transactions_csrf"] = bin2hex(random_bytes(24));
    }

    $tx_redirect_params = array();
    $tx_ref_params = array();
    if (!empty($_SERVER['HTTP_REFERER'])) {
        $tx_ref_parts = @parse_url((string)$_SERVER['HTTP_REFERER']);
        if (is_array($tx_ref_parts) && !empty($tx_ref_parts['query']) && stripos((string)($tx_ref_parts['path'] ?? ''), 'Transactions.php') !== false) {
            @parse_str((string)$tx_ref_parts['query'], $tx_ref_params);
        }
    }
    foreach (array('searchq', 'category', 'start_date', 'end_date', 'page') as $tx_pk) {
        $tx_pv = $_POST[$tx_pk] ?? ($_GET[$tx_pk] ?? ($tx_ref_params[$tx_pk] ?? ''));
        $tx_pv = trim(strip_tags((string)$tx_pv));
        if ($tx_pv !== '') {
            if ($tx_pk === 'page' && (!is_numeric($tx_pv) || (int)$tx_pv <= 1)) {
                continue;
            }
            $tx_redirect_params[$tx_pk] = $tx_pv;
        }
    }
    $tx_redirect_url = '/bc-admin/Transactions.php' . (!empty($tx_redirect_params) ? ('?' . http_build_query($tx_redirect_params)) : '');
    $tx_finish_redirect = function ($url) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }
        header('Location: ' . $url);
        exit();
    };

    // §29: emailed step-up code sender for transaction approvals, cancellations, and requery.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_stepup_code'])) {
        if (!hash_equals((string)$_SESSION['bc_admin_transactions_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        }
        $stepup_ctx_map = array(
            'transaction_cancel_refund' => 'Pending Order Cancel & Refund',
            'transaction_mark_success'  => 'Mark Order Successful',
            'wallet_funding_approve'    => 'Wallet Funding Approval',
            'wallet_funding_cancel'     => 'Wallet Funding Cancellation',
            'transaction_requery'       => 'Transaction Requery',
        );
        $req_ctx = trim((string)($_POST['stepup_context'] ?? 'transaction_cancel_refund'));
        if (!isset($stepup_ctx_map[$req_ctx])) {
            $req_ctx = 'transaction_cancel_refund';
        }
        $send_err = function_exists('bc_stepup_send_email_otp')
            ? bc_stepup_send_email_otp((int)$get_logged_admin_details['id'], (string)$get_logged_admin_details['email'], (string)$get_logged_admin_details['email'], $req_ctx, $stepup_ctx_map[$req_ctx])
            : 'Verification is unavailable.';
        $_SESSION['product_purchase_response'] = $send_err === ''
            ? 'Verification code sent to your email for ' . $stepup_ctx_map[$req_ctx] . '. Enter it with your Security PIN.'
            : "Error: $send_err";
        $stepup_redir_params = $tx_redirect_params;
        if (!empty($_POST['review_requery'])) {
            $stepup_redir_params['review_requery'] = trim(strip_tags((string)$_POST['review_requery']));
        }
        $tx_finish_redirect('/bc-admin/Transactions.php' . (!empty($stepup_redir_params) ? ('?' . http_build_query($stepup_redir_params)) : ''));
    }

    // Manual reconciliation has the same financial step-up as other admin actions.
    // Background workers use their own CLI/cron-secret identity, never this UI.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['requery'])) {
        if (!hash_equals((string)$_SESSION['bc_admin_transactions_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            http_response_code(403); exit('Invalid security token.');
        }
        $err = function_exists('bc_stepup_admin_verify') ? bc_stepup_admin_verify($get_logged_admin_details, $_POST, 'transaction_requery') : 'Verification unavailable.';
        if ($err !== '') {
            $_SESSION['product_purchase_response'] = $err;
        } else {
            $ref = mysqli_real_escape_string($connection_server, (string)$_POST['requery']);
            $vid = (int)$get_logged_admin_details['id'];
            $q = mysqli_query($connection_server, "SELECT u.* FROM sas_transactions t JOIN sas_users u ON u.vendor_id=t.vendor_id AND u.username=t.username WHERE t.vendor_id='$vid' AND t.reference='$ref' LIMIT 1");
            $get_logged_user_details = $q ? mysqli_fetch_assoc($q) : null;
            if ($get_logged_user_details) {
                $purchase_method = 'WEB';
                $is_admin_requery = true;
                include __DIR__ . '/../web/func/requery-transaction.php';
                $result = json_decode($json_response_encode ?? '{}', true);
                $_SESSION['product_purchase_response'] = $result['desc'] ?? 'No confirmed provider update.';
            } else $_SESSION['product_purchase_response'] = 'Transaction not found.';
        }
        $tx_finish_redirect($tx_redirect_url);
    }

    // Admin-reviewed cancellation for an individual pending order.
    if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["bulk_action"] ?? "") === "cancel_provider_pending") {
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $csrf = (string)($_POST["csrf_token"] ?? "");
        $ref = trim(strip_tags($_POST["transaction_ref"] ?? ""));
        $ref_sql = mysqli_real_escape_string($connection_server, $ref);
        if (!hash_equals((string)$_SESSION["bc_admin_transactions_csrf"], $csrf)) {
            $_SESSION["product_purchase_response"] = "Invalid security token. Please refresh and try again.";
        } elseif ($ref === "") {
            $_SESSION["product_purchase_response"] = "Transaction reference is missing.";
        } else {
            $sec29_tx_err = function_exists('bc_stepup_admin_verify')
                ? bc_stepup_admin_verify($get_logged_admin_details, $_POST, 'transaction_cancel_refund')
                : 'Verification is unavailable.';
            if ($sec29_tx_err !== '') {
                $_SESSION["product_purchase_response"] = $sec29_tx_err;
                $tx_finish_redirect($tx_redirect_url);
            }
            $vendor_id = (int)$get_logged_admin_details["id"];
            if (function_exists('bc_sec_audit')) {
                bc_sec_audit($vendor_id, 'admin', (string)$get_logged_admin_details['email'], 'transaction_cancel_refund', $ref, 'Admin cancelled & refunded pending transaction');
            }
            $tx_query = mysqli_query($connection_server,
                "SELECT * FROM sas_transactions
                 WHERE vendor_id='$vendor_id' AND reference='$ref_sql' AND status IN ('2','6')
                   AND product_unique_id NOT IN ('wallet_funding', 'manual_funding')
                   AND COALESCE(type_alternative, '') NOT LIKE '%Wallet Funding%'
                   AND COALESCE(type_alternative, '') NOT LIKE '%Wallet Credit%'
                   AND COALESCE(type_alternative, '') NOT LIKE '%Refund%'
                 LIMIT 1"
            );
            $tx_row = $tx_query ? mysqli_fetch_assoc($tx_query) : null;
            if (!$tx_row) {
                $_SESSION["product_purchase_response"] = "Pending transaction not found or already processed.";
            } else {
                $tx_id = (int)$tx_row["id"];
                $orig_status = ((string)$tx_row["status"] === "6") ? "6" : "2";
                $old_description = (string)$tx_row["description"];
                $cancel_description = mysqli_real_escape_string(
                    $connection_server,
                    "Cancelled by admin after confirming provider failure. Previous provider response: " . $old_description
                );
                @set_time_limit(120);
                if (function_exists('bc_ensure_wallet_transactional_schema')) {
                    bc_ensure_wallet_transactional_schema($connection_server);
                }
                $GLOBALS['vendor_id'] = $vendor_id;
                $_SESSION['tmp_vendor_override'] = $vendor_id;
                if (function_exists('resolveVendorID')) resolveVendorID(true);
                $claimed = mysqli_query($connection_server,
                    "UPDATE sas_transactions SET status='3', description='$cancel_description'
                     WHERE id='$tx_id' AND vendor_id='$vendor_id' AND status IN ('2','6') LIMIT 1"
                );

                if (!$claimed || mysqli_affected_rows($connection_server) !== 1) {
                    unset($_SESSION['tmp_vendor_override']);
                    if (function_exists('resolveVendorID')) resolveVendorID(true);
                    $_SESSION["product_purchase_response"] = "This transaction changed while you were reviewing it. Refresh and check its current status.";
                } else {
                    $tx_ref_orig = (string)$tx_row["reference"];
                    $refund_ref = 'TXCAN_' . substr(hash('sha256', $vendor_id . ':' . $tx_ref_orig), 0, 20);
                    $refund = chargeOtherUser(
                        $tx_row["username"], "credit", $tx_row["product_unique_id"], "Refund",
                        $refund_ref, "cancel_pending:" . $tx_ref_orig, $tx_row["amount"], $tx_row["discounted_amount"],
                        "Refund for Ref:<i>'" . $tx_ref_orig . "'</i> (Cancelled by admin)",
                        !empty($tx_row["mode"]) ? $tx_row["mode"] : "WEB", $_SERVER["HTTP_HOST"] ?? "WEB", "1"
                    );
                    unset($_SESSION['tmp_vendor_override']);
                    if (function_exists('resolveVendorID')) resolveVendorID(true);

                    if ($refund === "success") {
                        bc_invalidate_dashboard_stats_cache($connection_server, (int)$vendor_id, (string)($tx_row["username"] ?? ""));
                        $_SESSION["product_purchase_response"] = "Transaction cancelled and the customer was refunded. Their funds are available again.";
                    } else {
                        $old_description_sql = mysqli_real_escape_string($connection_server, $old_description);
                        mysqli_query($connection_server,
                            "UPDATE sas_transactions SET status='$orig_status', description='$old_description_sql'
                             WHERE id='$tx_id' AND vendor_id='$vendor_id' AND status='3' LIMIT 1"
                        );
                        error_log("Admin-reviewed cancel refund failed for vendor=$vendor_id transaction=" . $tx_ref_orig);
                        $fail_reason = !empty($GLOBALS['bc_charge_failure_reason']) ? (string)$GLOBALS['bc_charge_failure_reason'] : "The refund failed, so the transaction was left pending and the customer was not marked as refunded.";
                        $_SESSION["product_purchase_response"] = $fail_reason;
                    }
                }
            }
        }
        $tx_finish_redirect($tx_redirect_url);
    }

    // Recover a delayed provider success. Pending rows were already debited at purchase time;
    // failed/refunded rows must be debited again before they can be marked successful.
    if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["bulk_action"] ?? "") === "recover_success") {
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $csrf = (string)($_POST["csrf_token"] ?? "");
        $ref = trim(strip_tags($_POST["transaction_ref"] ?? ""));
        $ref_sql = mysqli_real_escape_string($connection_server, $ref);
        if (!hash_equals((string)$_SESSION["bc_admin_transactions_csrf"], $csrf)) {
            $_SESSION["product_purchase_response"] = "Invalid security token. Please refresh and try again.";
        } elseif ($ref === "") {
            $_SESSION["product_purchase_response"] = "Transaction reference is missing.";
        } else {
            $sec29_tx_err = function_exists('bc_stepup_admin_verify')
                ? bc_stepup_admin_verify($get_logged_admin_details, $_POST, 'transaction_mark_success')
                : 'Verification is unavailable.';
            if ($sec29_tx_err !== '') {
                $_SESSION["product_purchase_response"] = $sec29_tx_err;
                $tx_finish_redirect($tx_redirect_url);
            }
            $vendor_id = (int)$get_logged_admin_details["id"];
            if (function_exists('bc_sec_audit')) {
                bc_sec_audit($vendor_id, 'admin', (string)$get_logged_admin_details['email'], 'transaction_mark_success', $ref, 'Admin confirmed/restored transaction delivery');
            }
            $tx_query = mysqli_query($connection_server,
                "SELECT * FROM sas_transactions
                 WHERE vendor_id='$vendor_id' AND reference='$ref_sql' AND status IN ('2','3','6')
                   AND product_unique_id NOT IN ('wallet_funding', 'manual_funding')
                   AND COALESCE(type_alternative, '') NOT LIKE '%Wallet Funding%'
                   AND COALESCE(type_alternative, '') NOT LIKE '%Wallet Credit%'
                   AND COALESCE(type_alternative, '') NOT LIKE '%Refund%'
                 LIMIT 1"
            );
            $tx_row = $tx_query ? mysqli_fetch_assoc($tx_query) : null;
            if (!$tx_row) {
                $_SESSION["product_purchase_response"] = "Pending/failed transaction not found or already completed.";
            } elseif ((string)$tx_row["status"] === "2" || (string)$tx_row["status"] === "6") {
                $updated = mysqli_query($connection_server, "UPDATE sas_transactions SET status='1', description='Transaction Successful | manually confirmed delivered by admin' WHERE vendor_id='$vendor_id' AND reference='$ref_sql' AND status IN ('2','6') LIMIT 1");
                if ($updated && mysqli_affected_rows($connection_server) === 1) {
                    bc_invalidate_dashboard_stats_cache($connection_server, (int)$vendor_id, (string)($tx_row["username"] ?? ""));
                    $_SESSION["product_purchase_response"] = "Transaction marked successful. The user was already billed when the purchase was created.";
                } else {
                    $_SESSION["product_purchase_response"] = "Unable to update the pending transaction.";
                }
            } else {
                $tx_id = (int)$tx_row["id"];
                $old_description = (string)$tx_row["description"];
                $tx_ref_orig = (string)$tx_row["reference"];
                $restored_desc = mysqli_real_escape_string($connection_server, 'Transaction Successful | restored by admin after provider delivery');
                @set_time_limit(120);
                if (function_exists('bc_ensure_wallet_transactional_schema')) {
                    bc_ensure_wallet_transactional_schema($connection_server);
                }
                $GLOBALS['vendor_id'] = $vendor_id;
                $_SESSION['tmp_vendor_override'] = $vendor_id;
                if (function_exists('resolveVendorID')) resolveVendorID(true);
                $claimed = mysqli_query($connection_server, "UPDATE sas_transactions SET status='1', description='$restored_desc' WHERE id='$tx_id' AND vendor_id='$vendor_id' AND status='3' LIMIT 1");
                if (!$claimed || mysqli_affected_rows($connection_server) !== 1) {
                    unset($_SESSION['tmp_vendor_override']);
                    if (function_exists('resolveVendorID')) resolveVendorID(true);
                    $_SESSION["product_purchase_response"] = "This transaction changed while you were reviewing it. Refresh and check its current status.";
                } else {
                    $recover_ref = 'TXREC_' . substr(hash('sha256', $vendor_id . ':' . $tx_ref_orig), 0, 20);
                    $charge = chargeOtherUser(
                        $tx_row["username"], "debit", $tx_row["product_unique_id"], "Charge",
                        $recover_ref, "recover_success:" . $tx_ref_orig, $tx_row["amount"], $tx_row["discounted_amount"],
                        "Charge for restored successful Ref:<i>'$tx_ref_orig'</i>",
                        !empty($tx_row["mode"]) ? $tx_row["mode"] : "WEB", $_SERVER["HTTP_HOST"] ?? "WEB", "1"
                    );
                    unset($_SESSION['tmp_vendor_override']);
                    if (function_exists('resolveVendorID')) resolveVendorID(true);
                    if ($charge === "success") {
                        bc_invalidate_dashboard_stats_cache($connection_server, (int)$vendor_id, (string)($tx_row["username"] ?? ""));
                        $_SESSION["product_purchase_response"] = "Transaction restored to successful and the user was billed.";
                    } else {
                        $old_description_sql = mysqli_real_escape_string($connection_server, $old_description);
                        mysqli_query($connection_server, "UPDATE sas_transactions SET status='3', description='$old_description_sql' WHERE id='$tx_id' AND vendor_id='$vendor_id' AND status='1' LIMIT 1");
                        $fail_reason = !empty($GLOBALS['bc_charge_failure_reason']) ? (string)$GLOBALS['bc_charge_failure_reason'] : "Unable to bill the user, so the failed transaction was not changed.";
                        $_SESSION["product_purchase_response"] = $fail_reason;
                    }
                }
            }
        }
        $tx_finish_redirect($tx_redirect_url);
    }

    // Handle approve / cancel of pending wallet-funding transactions in sas_transactions
    // and the DGV7.0 manual reversal / restore of successful VTU transactions.
    if (isset($_POST["order-ref"]) && isset($_POST["order-status"])) {
        // §29: wallet-funding approvals and VTU reversals move money — POST,
        // CSRF token and admin PIN + second-factor step-up are mandatory.
        if (function_exists('bc_validate_csrf')) bc_validate_csrf();
        $_tx_stepup_ctx = trim(strip_tags((string)($_POST["order-status"] ?? ''))) === 'cancel' ? 'wallet_funding_cancel' : 'wallet_funding_approve';
        $sec29_tx_err = function_exists('bc_stepup_admin_verify')
            ? bc_stepup_admin_verify($get_logged_admin_details, $_POST, $_tx_stepup_ctx)
            : 'Verification is unavailable.';
        if ($sec29_tx_err !== '') {
            $_SESSION["product_purchase_response"] = $sec29_tx_err;
            $tx_finish_redirect($tx_redirect_url);
        }
        if (function_exists('bc_sec_audit')) bc_sec_audit((int)$get_logged_admin_details['id'], 'admin', (string)$get_logged_admin_details['email'], 'transaction_admin_action', trim(strip_tags((string)($_POST["order-ref"] ?? ''))), 'action=' . trim(strip_tags((string)($_POST["order-status"] ?? ''))));

        $admin_vid = (int)$get_logged_admin_details["id"];
        $t_ref    = mysqli_real_escape_string($connection_server, trim(strip_tags($_POST["order-ref"])));
        $t_status = trim(strip_tags($_POST["order-status"]));

        if (in_array($t_status, array("approve", "cancel", "mark-success", "reverse", "restore"))) {
            $select_tx = mysqli_query($connection_server,
                "SELECT * FROM sas_transactions
                 WHERE vendor_id='$admin_vid'
                   AND reference='$t_ref'
                 LIMIT 1"
            );

            if ($select_tx && mysqli_num_rows($select_tx) == 1) {
                $tx_row = mysqli_fetch_array($select_tx);
                if (function_exists('bc_ensure_wallet_transactional_schema')) {
                    bc_ensure_wallet_transactional_schema($connection_server);
                }
                $GLOBALS['vendor_id'] = $admin_vid;
                if (function_exists('resolveVendorID')) resolveVendorID(true);

                if ($t_status === "mark-success" && $tx_row["status"] == '3') {
                    mysqli_query($connection_server,
                        "UPDATE sas_transactions SET status='1'
                         WHERE vendor_id='$admin_vid'
                           AND reference='$t_ref'
                           AND status='3'
                         LIMIT 1"
                    );
                    if (mysqli_affected_rows($connection_server) !== 1) {
                        $_SESSION["product_purchase_response"] = "Transaction is no longer failed and cannot be marked successful.";
                    } else {
                        $debit_ref = 'TXMS_' . substr(hash('sha256', $admin_vid . ':' . $t_ref), 0, 20);
                        $debit = chargeOtherUser(
                            $tx_row["username"], "debit",
                            $tx_row["product_unique_id"], "Reversed Refund",
                            $debit_ref,
                            "mark_success:" . $t_ref,
                            $tx_row["amount"], $tx_row["discounted_amount"],
                            "Reversed refund for Ref: $t_ref",
                            "WEB", $_SERVER["HTTP_HOST"] ?? "WEB", 1
                        );
                        if ($debit === "success") {
                            $_SESSION["product_purchase_response"] = "Transaction marked as successful and user billed appropriately.";
                        } else {
                            mysqli_query($connection_server,
                                "UPDATE sas_transactions SET status='3'
                                 WHERE vendor_id='$admin_vid'
                                   AND reference='$t_ref'
                                   AND status='1'
                                 LIMIT 1"
                            );
                            $tx_fail_reason = !empty($GLOBALS['bc_charge_failure_reason']) ? (string)$GLOBALS['bc_charge_failure_reason'] : "Failed to bill user wallet. Transaction status not changed.";
                            $_SESSION["product_purchase_response"] = $tx_fail_reason;
                        }
                    }
                } else if ($t_status === "reverse" || $t_status === "restore") {
                    // DGV7.0 manual reversal of a successful VTU transaction.
                    //   reverse  -> refund the customer and flag the original row reversed=1
                    //   restore -> undo a reversal (admin's mistake): re-debit the refund and
                    //              flag the original row reversed=0 ("mark successful" again)
                    $is_wallet_funding = in_array($tx_row['product_unique_id'], ['wallet_funding', 'manual_funding'])
                        || stripos($tx_row['type_alternative'] ?? '', 'Wallet Funding') !== false
                        || stripos($tx_row['type_alternative'] ?? '', 'Wallet Credit') !== false
                        || stripos($tx_row['type_alternative'] ?? '', 'Refund') !== false
                        || stripos($tx_row['type_alternative'] ?? '', 'Credit') !== false
                        || stripos($tx_row['type_alternative'] ?? '', 'Received') !== false;

                    if ($is_wallet_funding) {
                        $_SESSION["product_purchase_response"] = "Only successful VTU service transactions can be reversed.";
                    } elseif ($t_status === "reverse" && (int)$tx_row["status"] === 1 && (int)$tx_row["reversed"] !== 1) {
                        mysqli_query($connection_server,
                            "UPDATE sas_transactions SET reversed=1 WHERE vendor_id='$admin_vid' AND reference='$t_ref' AND status='1' AND reversed=0 LIMIT 1"
                        );
                        if (mysqli_affected_rows($connection_server) !== 1) {
                            $_SESSION["product_purchase_response"] = "This transaction has already been reversed.";
                        } else {
                            if (function_exists('bc_ensure_wallet_transactional_schema')) {
                                bc_ensure_wallet_transactional_schema($connection_server);
                            }
                            $GLOBALS['vendor_id'] = $admin_vid;
                            if (function_exists('resolveVendorID')) resolveVendorID(true);
                            $rev_ref = 'TXREV_' . substr(hash('sha256', $admin_vid . ':' . $t_ref), 0, 20);
                            $refund = chargeOtherUser(
                                $tx_row["username"], "credit",
                                $tx_row["product_unique_id"], "Reversed Refund",
                                $rev_ref,
                                "reverse_tx:" . $t_ref,
                                $tx_row["amount"], $tx_row["discounted_amount"],
                                "Transaction reversed by admin. Refund for Ref: $t_ref",
                                "WEB", $_SERVER["HTTP_HOST"] ?? "WEB", 1
                            );
                            if ($refund === "success") {
                                bc_invalidate_dashboard_stats_cache($connection_server, (int)$admin_vid, (string)($tx_row["username"] ?? ""));
                                $_SESSION["product_purchase_response"] = ucwords($tx_row["username"] . " refunded ₦" . number_format((float)$tx_row["discounted_amount"], 2) . " — transaction reversed");
                            } else {
                                mysqli_query($connection_server,
                                    "UPDATE sas_transactions SET reversed=0 WHERE vendor_id='$admin_vid' AND reference='$t_ref' AND reversed=1 LIMIT 1"
                                );
                                $tx_fail_reason = !empty($GLOBALS['bc_charge_failure_reason']) ? (string)$GLOBALS['bc_charge_failure_reason'] : "Failed to reverse transaction. Please try again.";
                                $_SESSION["product_purchase_response"] = $tx_fail_reason;
                            }
                        }
                    } elseif ($t_status === "restore" && (int)$tx_row["reversed"] === 1) {
                        mysqli_query($connection_server,
                            "UPDATE sas_transactions SET reversed=0 WHERE vendor_id='$admin_vid' AND reference='$t_ref' AND reversed=1 LIMIT 1"
                        );
                        if (mysqli_affected_rows($connection_server) !== 1) {
                            $_SESSION["product_purchase_response"] = "This transaction is no longer marked reversed.";
                        } else {
                            if (function_exists('bc_ensure_wallet_transactional_schema')) {
                                bc_ensure_wallet_transactional_schema($connection_server);
                            }
                            $GLOBALS['vendor_id'] = $admin_vid;
                            if (function_exists('resolveVendorID')) resolveVendorID(true);
                            $rest_ref = 'TXRST_' . substr(hash('sha256', $admin_vid . ':' . $t_ref), 0, 20);
                            $re_debit = chargeOtherUser(
                                $tx_row["username"], "debit",
                                $tx_row["product_unique_id"], "Restored Transaction",
                                $rest_ref,
                                "restore_tx:" . $t_ref,
                                $tx_row["amount"], $tx_row["discounted_amount"],
                                "Reversal undone by admin. Re-billed for Ref: $t_ref",
                                "WEB", $_SERVER["HTTP_HOST"] ?? "WEB", 1
                            );
                            if ($re_debit === "success") {
                                bc_invalidate_dashboard_stats_cache($connection_server, (int)$admin_vid, (string)($tx_row["username"] ?? ""));
                                $_SESSION["product_purchase_response"] = ucwords($tx_row["username"] . " re-billed ₦" . number_format((float)$tx_row["discounted_amount"], 2) . " — transaction marked successful");
                            } else {
                                mysqli_query($connection_server,
                                    "UPDATE sas_transactions SET reversed=1 WHERE vendor_id='$admin_vid' AND reference='$t_ref' AND reversed=0 LIMIT 1"
                                );
                                $tx_fail_reason = !empty($GLOBALS['bc_charge_failure_reason']) ? (string)$GLOBALS['bc_charge_failure_reason'] : "Failed to restore transaction. Please try again.";
                                $_SESSION["product_purchase_response"] = $tx_fail_reason;
                            }
                        }
                    } else {
                        $_SESSION["product_purchase_response"] = "This transaction cannot be reversed or restored in its current state.";
                    }
                } else if ($tx_row["status"] == '2' && (in_array($tx_row['product_unique_id'], ['wallet_funding', 'manual_funding']) || stripos($tx_row['type_alternative'], 'Wallet Funding') !== false || stripos($tx_row['type_alternative'], 'Wallet Credit') !== false)) {
                    if ($t_status === "approve") {
                        @set_time_limit(120);
                        mysqli_query($connection_server,
                            "UPDATE sas_transactions SET status='1'
                             WHERE vendor_id='$admin_vid'
                               AND reference='$t_ref'
                               AND status='2'
                             LIMIT 1"
                        );
                        if (mysqli_affected_rows($connection_server) !== 1) {
                            $_SESSION["product_purchase_response"] = "Transaction is no longer pending and cannot be approved again.";
                        } else {
                            $GLOBALS['bc_tx_pending_claim'] = array(
                                'where' => "vendor_id='$admin_vid' AND reference='" . $t_ref . "' AND status='1'",
                                'revert_status' => '2',
                                'done' => false,
                            );
                            register_shutdown_function(function () use ($connection_server) {
                                $claim = $GLOBALS['bc_tx_pending_claim'] ?? null;
                                if (is_array($claim) && empty($claim['done']) && $connection_server instanceof mysqli) {
                                    @mysqli_query($connection_server, "UPDATE sas_transactions SET status='" . $claim['revert_status'] . "' WHERE " . $claim['where'] . " LIMIT 1");
                                }
                            });
                            $tx_reference_2 = 'TXAPP_' . substr(hash('sha256', $admin_vid . ':' . $t_ref), 0, 20);
                            $credit = chargeOtherUser(
                                $tx_row["username"], "credit",
                                "wallet_credit", "Wallet Credit",
                                $tx_reference_2,
                                "manual_funding_tx:" . $t_ref,
                                $tx_row["amount"], $tx_row["discounted_amount"],
                                "Account credited by admin (approved payment notification)",
                                "WEB", $_SERVER["HTTP_HOST"] ?? "WEB", 1
                            );
                            if ($credit === "success") {
                                $GLOBALS['bc_tx_pending_claim']['done'] = true;
                                $_SESSION["product_purchase_response"] = ucwords($tx_row["username"] . " credited with ₦" . number_format((float)$tx_row["discounted_amount"], 2) . " successfully");
                            } else {
                                mysqli_query($connection_server,
                                    "UPDATE sas_transactions SET status='2'
                                     WHERE vendor_id='$admin_vid'
                                       AND reference='$t_ref'
                                       AND status='1'
                                     LIMIT 1"
                                );
                                $GLOBALS['bc_tx_pending_claim']['done'] = true;
                                $tx_fail_reason = !empty($GLOBALS['bc_charge_failure_reason']) ? (string)$GLOBALS['bc_charge_failure_reason'] : "Failed to credit user wallet. Please try again.";
                                $_SESSION["product_purchase_response"] = $tx_fail_reason;
                            }
                        }
                    } else if ($t_status === "cancel") {
                        mysqli_query($connection_server,
                            "UPDATE sas_transactions SET status='3'
                             WHERE vendor_id='$admin_vid'
                               AND reference='$t_ref'
                               AND status='2'
                             LIMIT 1"
                        );
                        $_SESSION["product_purchase_response"] = mysqli_affected_rows($connection_server) === 1
                            ? "Payment notification cancelled."
                            : "Transaction not found or already processed.";
                    }
                } else {
                    $_SESSION["product_purchase_response"] = "Transaction not found or already processed.";
                }
            } else {
                $_SESSION["product_purchase_response"] = "Transaction not found or already processed.";
            }
        }
        $tx_finish_redirect($tx_redirect_url);
    }
?>
<?php include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Users Transaction | " . ($get_all_super_admin_site_details["site_title"]), array("area" => "admin"));
?>
<?php bc_adm_sidebar(array("area" => "admin")); ?>
<?php bc_adm_topbar(array("area" => "admin", "title" => "TRANSACTIONS", "crumb" => "Home / Transactions")); ?><!-- End Page Title -->

    <?php if (isset($_GET['review_requery'])): ?>
    <div class="card card-body mb-3">
      <h2>Confirm provider reconciliation</h2>
      <p>This checks the provider and may update the transaction or refund a confirmed cancellation. It does not buy the service again.</p>
      <form method="post" action="Transactions.php" class="mb-2">
        <?php if (function_exists('bc_csrf_field')) echo bc_csrf_field(); ?>
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['bc_admin_transactions_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="stepup_context" value="transaction_requery">
        <input type="hidden" name="review_requery" value="<?php echo htmlspecialchars((string)$_GET['review_requery'], ENT_QUOTES, 'UTF-8'); ?>">
        <button type="submit" name="send_stepup_code" value="1" class="btn btn-outline-primary btn-sm rounded-pill">Email me a requery code</button>
      </form>
      <form method="post" action="Transactions.php" class="d-flex flex-wrap gap-2 align-items-end">
        <?php if (function_exists('bc_csrf_field')) echo bc_csrf_field(); ?>
        <input type="hidden" name="requery" value="<?php echo htmlspecialchars((string)$_GET['review_requery'], ENT_QUOTES, 'UTF-8'); ?>">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['bc_admin_transactions_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
        <label>Security PIN <input type="password" name="pin" inputmode="numeric" required autocomplete="off"></label>
        <?php
        $tx_factor_required = true;
        if (function_exists('bc_action_channels')) {
            try {
                $tx_ch = bc_action_channels('sas_vendors', $get_logged_admin_details);
                $tx_factor_required = !empty($tx_ch['google']) || !empty($tx_ch['email']);
            } catch (Throwable $e) { $tx_factor_required = true; }
        }
        ?>
        <label>Authenticator / verification code <input name="otp_code" inputmode="numeric" <?php echo $tx_factor_required ? 'required' : ''; ?> placeholder="<?php echo $tx_factor_required ? '' : 'Optional (PIN-only)'; ?>" autocomplete="one-time-code"></label>
        <button type="submit" class="btn btn-primary">Verify and requery</button>
      </form>
    </div>
    <?php endif; ?>
    <section class="section dashboard">
      <div class="row">
        <div class="col-12">
            <?php
                $searchq = isset($_GET["searchq"]) ? trim(strip_tags($_GET["searchq"])) : "";
                $page_num = (isset($_GET["page"]) && is_numeric($_GET["page"]) && $_GET["page"] >= 1) ? (int)$_GET["page"] : 1;
                $limit = 50;
                $offset = ($page_num - 1) * $limit;

                $search_statement = "";
                $search_parameter = "";
                if(!empty($searchq)){
                    $search_esc = mysqli_real_escape_string($connection_server, $searchq);
                    $search_statement .= " AND (product_unique_id LIKE '%$search_esc%' OR reference LIKE '%$search_esc%' OR batch_number LIKE '%$search_esc%' OR type_alternative LIKE '%$search_esc%' OR description LIKE '%$search_esc%' OR username LIKE '%$search_esc%')";
                    $search_parameter .= "searchq=".urlencode($searchq)."&";
                }

                if (isset($_GET["category"]) && !empty($_GET["category"])) {
                    $cat = mysqli_real_escape_string($connection_server, $_GET["category"]);
                    if($cat == 'wallet-funding') $search_statement .= " AND type_alternative LIKE '%credit%'";
                    elseif($cat == 'wallet-refund') $search_statement .= " AND type_alternative LIKE '%refund%'";
                    else $search_statement .= " AND (type_alternative LIKE '%$cat%' OR api_type LIKE '%$cat%')";
                    $search_parameter .= "category=$cat&";
                }

                if (isset($_GET["start_date"]) && !empty($_GET["start_date"])) {
                    $sd = mysqli_real_escape_string($connection_server, $_GET["start_date"]);
                    $search_statement .= " AND DATE(date) >= '$sd'";
                    $search_parameter .= "start_date=$sd&";
                }

                if (isset($_GET["end_date"]) && !empty($_GET["end_date"])) {
                    $ed = mysqli_real_escape_string($connection_server, $_GET["end_date"]);
                    $search_statement .= " AND DATE(date) <= '$ed'";
                    $search_parameter .= "end_date=$ed&";
                }

                $get_user_transaction_details = mysqli_query($connection_server, "SELECT * FROM sas_transactions WHERE vendor_id='".$get_logged_admin_details["id"]."' $search_statement ORDER BY date DESC LIMIT $limit OFFSET $offset");
            ?>

            <div class="card shadow-sm border-0 rounded-4 overflow-hidden">
                <div class="card-header bg-white py-4 border-0">
                    <div class="row align-items-center g-3">
                        <div class="col-md-6">
                            <h5 class="fw-bold mb-0 text-primary">Transaction History</h5>
                            <p class="text-muted small mb-2">Monitor all user activities and payment statuses</p>
                            <form method="post" action="Transactions.php" class="d-inline-flex flex-wrap gap-2 align-items-center m-0">
                                <?php if (function_exists('bc_csrf_field')) echo bc_csrf_field(); ?>
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['bc_admin_transactions_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
                                <select name="stepup_context" class="form-select form-select-sm" style="width:auto;">
                                    <option value="transaction_cancel_refund">Pending Order Cancel &amp; Refund</option>
                                    <option value="transaction_mark_success">Mark Order Successful</option>
                                    <option value="transaction_requery">Transaction Requery / Provider Sync</option>
                                    <option value="wallet_funding_approve">Wallet Funding Approval</option>
                                    <option value="wallet_funding_cancel">Wallet Funding Cancellation</option>
                                </select>
                                <button type="submit" name="send_stepup_code" value="1" class="btn btn-outline-primary btn-sm rounded-pill">Email me an approval code</button>
                            </form>
                            <?php
                                require_once __DIR__ . '/../func/bc-hdkdata-helper.php';
                                $hdk_apis = bc_hdk_get_active_apis($connection_server, (int)$get_logged_admin_details["id"]);
                                if (!empty($hdk_apis)):
                            ?>
                            <div class="mt-2">
                                <button type="button" class="btn btn-outline-dark btn-sm rounded-pill" data-bs-toggle="modal" data-bs-target="#hdkLiveFeedModal" onclick="loadHdkLiveFeed();">
                                    <i class="bi bi-cloud-check me-1"></i>Live HDK / rPiDATANG Data Feed &amp; Sync
                                </button>
                            </div>
                            <?php endif; ?>
                            <span class="small text-muted d-block mt-1">Order &amp; funding actions require your Security PIN + authenticator/email code.</span>
                        </div>
                        <div class="col-12 mt-4">
                            <form method="get" action="Transactions.php" class="row g-3 align-items-end">
                                <div class="col-md-3">
                                    <label class="form-label small fw-bold">Keywords</label>
                                    <input name="searchq" type="text" value="<?php echo $searchq; ?>" placeholder="User, Ref, Batch..." class="form-control" />
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label small fw-bold">Category</label>
                                    <select name="category" class="form-select">
                                        <option value="">All Categories</option>
                                        <option value="airtime" <?php echo (($_GET['category'] ?? '') == 'airtime') ? 'selected' : ''; ?>>Airtime</option>
                                        <option value="data" <?php echo (($_GET['category'] ?? '') == 'data') ? 'selected' : ''; ?>>Data</option>
                                        <option value="cable" <?php echo (($_GET['category'] ?? '') == 'cable') ? 'selected' : ''; ?>>Cable TV</option>
                                        <option value="electric" <?php echo (($_GET['category'] ?? '') == 'electric') ? 'selected' : ''; ?>>Electricity</option>
                                        <option value="wallet-funding" <?php echo (($_GET['category'] ?? '') == 'wallet-funding') ? 'selected' : ''; ?>>Funding</option>
                                        <option value="transfer" <?php echo (($_GET['category'] ?? '') == 'transfer') ? 'selected' : ''; ?>>Transfers</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label small fw-bold">From</label>
                                    <input name="start_date" type="date" value="<?php echo htmlspecialchars($_GET['start_date'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" class="form-control" />
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label small fw-bold">To</label>
                                    <input name="end_date" type="date" value="<?php echo htmlspecialchars($_GET['end_date'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" class="form-control" />
                                </div>
                                <div class="col-md-3 d-flex gap-2">
                                    <button type="submit" class="btn btn-primary flex-grow-1">Filter</button>
                                    <a href="export-transactions.php?<?php echo $search_parameter; ?>" class="btn btn-success"><i class="bi bi-download"></i></a>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
                <div class="card-body p-0">
                    <?php
                        $query_result = $get_user_transaction_details;
                        $is_admin = true;
                        $is_payment_order = true;
                        $inline_approve_page = "Transactions.php";
                        include("../func/history-table.php");
                        unset($is_payment_order, $inline_approve_page);
                    ?>
                </div>
                <div class="card-footer bg-white py-3 border-0">
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="small text-muted">Showing page <?php echo $page_num; ?></span>
                        <div class="btn-group">
                            <?php if($page_num > 1): ?>
                            <a href="Transactions.php?<?php echo $search_parameter; ?>page=<?php echo ($page_num - 1); ?>" class="btn btn-outline-primary btn-sm px-3"><i class="bi bi-chevron-left me-1"></i>Prev</a>
                            <?php endif; ?>
                            <a href="Transactions.php?<?php echo $search_parameter; ?>page=<?php echo ($page_num + 1); ?>" class="btn btn-outline-primary btn-sm px-3">Next<i class="bi bi-chevron-right ms-1"></i></a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
      </div>
    </section>
    
    


<?php if (!empty($hdk_apis)): ?>
<div class="modal fade" id="hdkLiveFeedModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-scrollable">
    <div class="modal-content rounded-4 border-0">
      <div class="modal-header">
        <h5 class="modal-title fw-bold"><i class="bi bi-cloud-check me-2 text-primary"></i>Live Provider Data Transactions (GET /api/data/)</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="row g-2 align-items-end mb-3">
          <div class="col-md-5">
            <label class="form-label small fw-bold">Provider Account</label>
            <select id="hdk-feed-api-id" class="form-select form-select-sm" onchange="loadHdkLiveFeed();">
              <?php foreach ($hdk_apis as $ha): ?>
                <option value="<?php echo (int)$ha['id']; ?>"><?php echo htmlspecialchars(strtoupper($ha['api_base_url']) . ' (' . strtoupper($ha['api_type']) . ')', ENT_QUOTES, 'UTF-8'); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-3">
            <button type="button" class="btn btn-primary btn-sm w-100" onclick="loadHdkLiveFeed();"><i class="bi bi-arrow-clockwise me-1"></i>Refresh Live Feed</button>
          </div>
          <div class="col-md-4 text-end">
            <span id="hdk-feed-summary" class="small text-muted"></span>
          </div>
        </div>
        <div id="hdk-sync-box" class="border rounded-3 p-3 bg-light mb-3" style="display:none;">
          <div class="row g-2 align-items-end">
            <div class="col-md-3">
              <label class="form-label small fw-bold">Security PIN</label>
              <input type="password" id="hdk-sync-pin" class="form-control form-control-sm" placeholder="Enter Security PIN" autocomplete="off">
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-bold">Authenticator / Email Code</label>
              <div class="input-group input-group-sm">
                <input type="text" id="hdk-sync-otp" class="form-control" placeholder="6-digit code" autocomplete="off">
                <button type="button" id="hdk-send-otp-btn" class="btn btn-outline-primary" onclick="sendHdkSyncOtp();" title="Send verification code to your admin email">Email Code</button>
              </div>
            </div>
            <div class="col-md-5 d-flex gap-2">
              <button type="button" id="hdk-sync-submit-btn" class="btn btn-success btn-sm flex-grow-1 fw-bold" onclick="syncHdkMismatches();"><i class="bi bi-check2-circle me-1"></i>Sync Mismatches &amp; Auto-Refund Failed</button>
            </div>
          </div>
          <div id="hdk-sync-result" class="small mt-2"></div>
        </div>
        <div class="table-responsive">
          <table class="table table-sm table-hover align-middle mb-0">
            <thead class="bg-light">
              <tr><th>Provider ID</th><th>Phone</th><th>Plan</th><th>Amount</th><th>Provider Status</th><th>Local Ref</th><th>Local Status</th><th>Date</th></tr>
            </thead>
            <tbody id="hdk-feed-tbody">
              <tr><td colspan="8" class="text-center text-muted py-4">Click Refresh Live Feed to query provider.</td></tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</div>
<script>
function escHdk(s) {
  return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
async function parseHdkJson(res) {
  const txt = await res.text();
  try {
    return JSON.parse(txt);
  } catch (_) {
    throw new Error('Unexpected server response (' + res.status + ').');
  }
}
async function loadHdkLiveFeed() {
  const apiEl = document.getElementById('hdk-feed-api-id');
  if (!apiEl) return;
  const apiId = apiEl.value;
  const tbody = document.getElementById('hdk-feed-tbody');
  const summary = document.getElementById('hdk-feed-summary');
  const syncBox = document.getElementById('hdk-sync-box');
  const syncOut = document.getElementById('hdk-sync-result');
  if (syncOut) syncOut.innerHTML = '';
  tbody.innerHTML = '<tr><td colspan="8" class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary me-2"></div>Fetching live transactions...</td></tr>';
  try {
    const res = await fetch(`ajax-hdk-transactions.php?action=fetch&api_id=${encodeURIComponent(apiId)}`);
    const data = await parseHdkJson(res);
    if (!data.success) throw new Error(data.message || 'Fetch failed');
    summary.textContent = `${data.provider}: ${data.items.length} recent record(s), ${data.mismatch_count} mismatch(es)`;
    syncBox.style.display = data.mismatch_count > 0 ? 'block' : 'none';
    if (!data.items.length) {
      tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-4">No transactions returned by provider.</td></tr>';
      return;
    }
    tbody.innerHTML = data.items.map(r => {
      const pBadge = r.provider_verdict === 'successful' ? 'bg-success' : (r.provider_verdict === 'failed' ? 'bg-danger' : 'bg-warning text-dark');
      const lMap = {'1':'Success','2':'Pending','3':'Failed'};
      const lText = r.local_status ? (lMap[r.local_status] || r.local_status) : 'Unmatched';
      const rowCls = r.mismatch ? 'table-warning' : '';
      return `<tr class="${rowCls}">
        <td><code>${escHdk(r.provider_id)}</code></td>
        <td>${escHdk(r.phone)}</td>
        <td>${escHdk(r.plan)}</td>
        <td>${escHdk(r.amount)}</td>
        <td><span class="badge ${pBadge}">${escHdk(r.provider_status)}</span></td>
        <td>${r.local_ref ? `<code>${escHdk(r.local_ref)}</code>` : '<span class="text-muted">—</span>'}</td>
        <td>${escHdk(lText)}${r.mismatch ? ' <span class="badge bg-danger">Mismatch</span>' : ''}</td>
        <td class="small text-muted">${escHdk(r.created_at)}</td>
      </tr>`;
    }).join('');
  } catch (e) {
    summary.textContent = '';
    syncBox.style.display = 'none';
    tbody.innerHTML = `<tr><td colspan="8" class="text-center text-danger py-4">${escHdk(e.message)}</td></tr>`;
  }
}
async function sendHdkSyncOtp() {
  const apiEl = document.getElementById('hdk-feed-api-id');
  const btn = document.getElementById('hdk-send-otp-btn');
  const out = document.getElementById('hdk-sync-result');
  if (!apiEl) return;
  if (btn) btn.disabled = true;
  out.innerHTML = '<span class="text-muted">Sending verification code...</span>';
  const fd = new FormData();
  fd.append('action', 'send_otp');
  fd.append('api_id', apiEl.value);
  fd.append('csrf_token', <?php echo json_encode($_SESSION["bc_admin_transactions_csrf"]); ?>);
  try {
    const res = await fetch('ajax-hdk-transactions.php', { method: 'POST', body: fd });
    const data = await parseHdkJson(res);
    if (!data.success) throw new Error(data.message || 'Could not send code');
    out.innerHTML = `<span class="text-primary fw-bold">${escHdk(data.message)}</span>`;
  } catch (e) {
    out.innerHTML = `<span class="text-danger fw-bold">${escHdk(e.message)}</span>`;
  } finally {
    if (btn) btn.disabled = false;
  }
}
async function syncHdkMismatches() {
  const apiId = document.getElementById('hdk-feed-api-id').value;
  const pin = document.getElementById('hdk-sync-pin').value;
  const otp = document.getElementById('hdk-sync-otp').value;
  const btn = document.getElementById('hdk-sync-submit-btn');
  const out = document.getElementById('hdk-sync-result');
  if (btn) btn.disabled = true;
  out.innerHTML = '<span class="text-muted">Reconciling...</span>';
  const fd = new FormData();
  fd.append('action', 'sync');
  fd.append('api_id', apiId);
  fd.append('pin', pin);
  fd.append('otp_code', otp);
  fd.append('csrf_token', <?php echo json_encode($_SESSION["bc_admin_transactions_csrf"]); ?>);
  try {
    const res = await fetch('ajax-hdk-transactions.php', { method: 'POST', body: fd });
    const data = await parseHdkJson(res);
    if (!data.success) throw new Error(data.message || 'Sync failed');
    await loadHdkLiveFeed();
    out.innerHTML = `<span class="text-success fw-bold">${escHdk(data.message)}</span>`;
  } catch (e) {
    out.innerHTML = `<span class="text-danger fw-bold">${escHdk(e.message)}</span>`;
  } finally {
    if (btn) btn.disabled = false;
  }
}
</script>
<?php endif; ?>

<?php bc_adm_foot(array("area" => "admin")); ?>
