<?php
require_once __DIR__ . '/../func/bc-secure-session.php';

bc_secure_session_start();
include("../func/bc-config.php");
require_once(__DIR__ . "/../func/bc-payment-gateway-settlement.php");

header('Content-Type: application/json');

if (!isset($_SESSION["user_session"])) {
    echo json_encode(["status" => "error", "message" => "Unauthorized"]);
    exit();
}

$vendor_id = (int)$get_logged_user_details['vendor_id'];
if (!isServiceEnabled('virtual_bank_display', $vendor_id)) {
    echo json_encode(["status" => "skipped", "message" => "Virtual bank accounts are disabled for this platform."]);
    exit();
}
$email = mysqli_real_escape_string($connection_server, $get_logged_user_details['email']);
$username = mysqli_real_escape_string($connection_server, $get_logged_user_details['username']);

$log = function($m) {};

$is_manual = (isset($_GET['manual']) && $_GET['manual'] == '1');
$source = $_GET['source'] ?? 'unknown';

// Throttling logic (DG6.8 Enhancement: per-source keys so virtual_banks is independent of dashboard)
// Dashboard: 30 minutes (1800s), VirtualBanks: 60 seconds, Others: 5 minutes (300s)
if ($source === 'dashboard') {
    $throttle_key      = 'last_dashboard_sync_time';
    $throttle_duration = 1800;
} elseif ($source === 'virtual_banks') {
    $throttle_key      = 'last_vb_sync_time';
    $throttle_duration = 60;
} else {
    $throttle_key      = 'last_account_sync_time';
    $throttle_duration = 300;
}
$last_sync = $_SESSION[$throttle_key] ?? 0;

if (!$is_manual && (time() - $last_sync < $throttle_duration)) {
    echo json_encode([
        "status" => "skipped",
        "message" => "Sync throttled for $source. Last sync was " . (time() - $last_sync) . "s ago."
    ]);
    exit();
}

// Update source-specific last-sync timestamp, then immediately release the PHP
// session lock before making external HTTP requests to PayHub/Paystack/Monnify/Payvessel.
// Holding the session lock across multiple 30-60s cURL calls stalls all concurrent page loads
// for this user (e.g., Pay Bills navigation after opening Dashboard).
if (!$is_manual) $_SESSION[$throttle_key] = time();
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$response = [
    "payhub" => ["status" => "skipped", "message" => "Already synced or not eligible"],
    "paystack" => ["status" => "skipped", "message" => "Already synced or not enabled"],
    "monnify" => ["status" => "skipped", "message" => "Already synced or not enabled"],
    "payvessel" => ["status" => "skipped", "message" => "Already synced or not enabled"]
];

// Master KYC Compliance Check
$is_kyc_compliant = ($get_logged_user_details['kyc_status'] == 2);

// 1. Fetch current bank codes for the user
$registered_banks = [];
$user_banks = getUserVirtualBank();
if (is_array($user_banks)) {
    foreach ($user_banks as $bank_json) {
        $registered_banks[] = json_decode($bank_json, true)["bank_code"];
    }
}

// 2. PayHub Sync
// Trigger when:
//   a) KYC compliant and no PayHub account exists (normal flow)
//   b) Manual sync requested
//   c) Source is virtual_banks and user has no PayHub account at all (DG6.8: always try on this page)
$no_payhub_account = !in_array("PayHub", $registered_banks);
$payhub_enabled = bc_pg_is_gateway_enabled($connection_server, $vendor_id, 'payhub');
$should_sync_payhub = $payhub_enabled && (($is_kyc_compliant && $no_payhub_account)
    || $is_manual
    || ($source === 'virtual_banks' && $no_payhub_account));

if ($should_sync_payhub) {
    $log("Attempting PayHub Sync... (source=$source, manual=" . ($is_manual?'1':'0') . ", kyc=" . ($is_kyc_compliant?'1':'0') . ")");
    $res = syncPayhubVirtualAccounts($vendor_id, $get_logged_user_details['email'], false, $get_logged_user_details['username'], $is_manual);
    $response["payhub"] = [
        "status" => $res["success"] ? "success" : "failed",
        "message" => function_exists('bc_mask_provider_names') ? bc_mask_provider_names((string)($res["message"] ?? "")) : (string)($res["message"] ?? "")
    ];
    $log("PayHub Sync Result: " . $res["message"]);
}

// 3. Paystack Sync
$paystack_enabled = bc_pg_is_gateway_enabled($connection_server, $vendor_id, 'paystack');

if (($paystack_enabled && !in_array("Paystack", $registered_banks)) || ($paystack_enabled && $is_manual)) {
    $log("Attempting Paystack Sync...");

    // Check if vendor has preferred bank setting, fallback to wema-bank
    $pref_bank_query = mysqli_query($connection_server, "SELECT setting_value FROM sas_settings WHERE vendor_id='$vendor_id' AND setting_name='paystack_preferred_bank' LIMIT 1");
    $preferred_bank = ($pref_bank_query && mysqli_num_rows($pref_bank_query) > 0) ? mysqli_fetch_assoc($pref_bank_query)['setting_value'] : "wema-bank";

    $customer_payload = [
        "email" => $get_logged_user_details['email'],
        "first_name" => $get_logged_user_details["firstname"],
        "last_name" => $get_logged_user_details["lastname"],
        "phone" => $get_logged_user_details["phone_number"]
    ];

    if(!empty($get_logged_user_details["bvn"])) $customer_payload["metadata"] = ["bvn" => $get_logged_user_details["bvn"]];

    $customer_res = json_decode(makePaystackRequest("POST", "customer", $customer_payload), true);
    $customer_id_or_code = "";

    if ($customer_res && $customer_res["status"] == "success") {
        $customer_data = json_decode($customer_res["json_result"], true);
        $customer_id_or_code = $customer_data["data"]["customer_code"];
    } else {
        $search_res = json_decode(makePaystackRequest("GET", "customer/" . urlencode($get_logged_user_details['email']), []), true);
        if ($search_res && $search_res["status"] == "success") {
            $search_data = json_decode($search_res["json_result"], true);
            $customer_id_or_code = $search_data["data"]["customer_code"];
        }
    }

    if (!empty($customer_id_or_code)) {
        $log("Creating dedicated account for customer: $customer_id_or_code");
        $account_res = json_decode(makePaystackRequest("POST", "dedicated_account", [
            "customer" => $customer_id_or_code,
            "preferred_bank" => $preferred_bank
        ]), true);

        if ($account_res && $account_res["status"] == "success") {
            $account_data = json_decode($account_res["json_result"], true);
            if (isset($account_data["data"]["bank"])) {
                $acc = $account_data["data"];
                addUserVirtualBank($acc["id"], "Paystack", $acc["bank"]["name"], $acc["account_number"], $acc["account_name"], $vendor_id, $username, 'paystack');
                $response["paystack"] = ["status" => "success", "message" => "Aggregator (Provider) account generated"];
            }
        } else {
            $ps_msg = $account_res["message"] ?? "Aggregator (Provider) API error";
            $response["paystack"] = ["status" => "failed", "message" => function_exists('bc_mask_provider_names') ? bc_mask_provider_names((string)$ps_msg) : $ps_msg];
        }
    }
}

// 4. Monnify Sync
$monnify_row = bc_pg_gateway_config($connection_server, $vendor_id, 'monnify', true);
$monnify_enabled = ($monnify_row && bc_pg_is_gateway_enabled($connection_server, $vendor_id, 'monnify'));

if ($monnify_enabled && ($is_kyc_compliant || $is_manual)) {
    // Monnify check logic (simplified for AJAX)
    $monnify_codes = ["232", "035", "50515"];
    $missing = false;
    foreach($monnify_codes as $mc) if(!in_array($mc, $registered_banks)) $missing = true;

    if ($missing || $is_manual) {
        $log("Attempting Monnify Sync...");
        $token_res = json_decode(getUserMonnifyAccessToken(), true);
        if ($token_res["status"] == "success") {
            $acc_ref = md5($web_http_host."-".$vendor_id."-".$username);
            $reserve_res = json_decode(makeMonnifyRequest("get", $token_res["token"], "api/v2/bank-transfer/reserved-accounts/".$acc_ref, ""), true);

            if ($reserve_res["status"] == "success") {
                $m_data = json_decode($reserve_res["json_result"], true);
                foreach($m_data["responseBody"]["accounts"] as $acc) {
                    addUserVirtualBank($acc_ref, $acc["bankCode"], $acc["bankName"], $acc["accountNumber"], $m_data["responseBody"]["accountName"], $vendor_id, $username, 'monnify');
                }
                $response["monnify"] = ["status" => "success", "message" => "Aggregator (Provider) accounts synced"];
            } else {
                // Try to create if doesn't exist
                $bvn_nin = !empty($get_logged_user_details['bvn']) ? ["bvn" => $get_logged_user_details['bvn']] : (!empty($get_logged_user_details['nin']) ? ["nin" => $get_logged_user_details['nin']] : []);
                if (!empty($bvn_nin)) {
                    $create_payload = array_merge([
                        "accountReference" => $acc_ref,
                        "accountName" => trim($get_logged_user_details["firstname"]." ".$get_logged_user_details["lastname"]),
                        "currencyCode" => "NGN",
                        "contractCode" => $monnify_row["encrypt_key"],
                        "customerEmail" => $get_logged_user_details["email"],
                        "customerName" => trim($get_logged_user_details["firstname"]." ".$get_logged_user_details["lastname"]),
                        "getAllAvailableBanks" => false,
                        "preferredBanks" => $monnify_codes
                    ], $bvn_nin);

                    $create_res_raw = makeMonnifyRequest("post", $token_res["token"], "api/v2/bank-transfer/reserved-accounts", $create_payload);
                    $log("Monnify Creation Response: " . $create_res_raw);
                    $create_res = json_decode($create_res_raw, true);
                    if ($create_res["status"] == "success") {
                         $response["monnify"] = ["status" => "success", "message" => "Aggregator (Provider) accounts generated"];
                    } else {
                         $m_err = "Aggregator (Provider): " . ($create_res["message"] ?? "Request Failed");
                         $response["monnify"] = ["status" => "failed", "message" => function_exists('bc_mask_provider_names') ? bc_mask_provider_names($m_err) : $m_err];
                    }
                }
            }
        }
    }
}

// 5. Payvessel Sync
$payvessel_row = bc_pg_gateway_config($connection_server, $vendor_id, 'payvessel', true);
$payvessel_enabled = ($payvessel_row && bc_pg_is_gateway_enabled($connection_server, $vendor_id, 'payvessel'));

if ($payvessel_enabled && ($is_kyc_compliant || $is_manual)) {
    $pv_codes = ["101", "120001"];
    $missing = false;
    foreach($pv_codes as $pc) if(!in_array($pc, $registered_banks)) $missing = true;

    if ($missing || $is_manual) {
        $log("Attempting Payvessel Sync...");
        $token_res = json_decode(getUserPayvesselAccessToken(), true);
        if ($token_res["status"] == "success") {
            $pv_ref = str_replace([".","-",":"], "", $web_http_host)."-".$vendor_id."-".$username;
            $create_payload = [
                "email" => $get_logged_user_details['email'],
                "name" => $get_logged_user_details["firstname"]." ".$get_logged_user_details["lastname"],
                "phoneNumber" => $get_logged_user_details["phone_number"],
                "bvn" => $get_logged_user_details["bvn"],
                "businessid" => $payvessel_row["encrypt_key"],
                "bankcode" => $pv_codes,
                "account_type" => "STATIC"
            ];

            $res_raw = makePayvesselRequest("post", $token_res["token"], "api/external/request/customerReservedAccount/", $create_payload);
            $log("Payvessel Creation Response: " . $res_raw);
            $res = json_decode($res_raw, true);
            if ($res["status"] == "success") {
                $pv_data = json_decode($res["json_result"], true);
                if (isset($pv_data["banks"])) {
                    foreach($pv_data["banks"] as $acc) {
                        addUserVirtualBank($acc["trackingReference"], $acc["bankCode"], $acc["bankName"], $acc["accountNumber"], $acc["accountName"], $vendor_id, $username, 'payvessel');
                    }
                    $response["payvessel"] = ["status" => "success", "message" => "Aggregator (Provider) accounts synced/generated"];
                }
            } else {
                $pv_err = "Aggregator (Provider): " . ($res["message"] ?? "Request Failed");
                $response["payvessel"] = ["status" => "failed", "message" => function_exists('bc_mask_provider_names') ? bc_mask_provider_names($pv_err) : $pv_err];
            }
        }
    }
}

echo json_encode($response);
