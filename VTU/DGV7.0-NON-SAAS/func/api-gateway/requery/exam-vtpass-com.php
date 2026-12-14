<?php
require_once __DIR__ . '/../../bc-vtu-runtime.php';

if (!empty($requery_reference)) {
    $vtpass_req_id = trim((string)($get_api_reference_id ?? ""));
    if ($vtpass_req_id === "") {
        $vtpass_req_id = trim((string)getTransaction($requery_reference, "api_reference"));
    }

    if ($vtpass_req_id === "") {
        $api_response = "pending";
        $api_response_text = "";
        $api_response_description = "Transaction Pending | Missing VTPass request reference";
        $api_response_status = 2;
    } else {
        $curl_url = "https://vtpass.com/api/requery";
        $curl_request = curl_init($curl_url);
        curl_setopt($curl_request, CURLOPT_POST, true);
        curl_setopt($curl_request, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl_request, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($curl_request, CURLOPT_TIMEOUT, 30);
        curl_setopt($curl_request, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($curl_request, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($curl_request, CURLOPT_HTTPHEADER, array(
            "Authorization: Basic " . base64_encode($api_detail["api_key"]),
            "Content-Type: application/json",
            "Accept: application/json"
        ));
        curl_setopt($curl_request, CURLOPT_POSTFIELDS, json_encode(array("request_id" => $vtpass_req_id)));
        $curl_result = trim((string)bc_vtu_curl_exec($curl_request));
        if (strtoupper((string)($purchase_method ?? "")) === "CRON_JOB" && function_exists("bc_requery_queue_log")) {
            $curl_errno = curl_errno($curl_request);
            $curl_error = curl_error($curl_request);
            $curl_http_code = curl_getinfo($curl_request, CURLINFO_HTTP_CODE);
        }

        $curl_json_result = json_decode($curl_result, true);
        if (!is_array($curl_json_result) || !isset($curl_json_result["code"])) {
            $curl_json_result = array("code" => "999", "response_description" => "Invalid API response. Check your VTPass API credentials and try again.");
        }

        $code = (string)($curl_json_result["code"] ?? "");
        $status = (string)($curl_json_result["content"]["transactions"]["status"] ?? "");

        if (in_array($code, array("000", "044"), true) || stripos($status, "delivered") !== false || stripos($status, "success") !== false) {
            $api_response = "successful";
            $api_response_reference = (string)($curl_json_result["requestId"] ?? $vtpass_req_id);
            $api_response_text = (string)($curl_json_result["response_description"] ?? "SUCCESS");
            $purchased_pin = trim((string)($curl_json_result["purchased_code"] ?? ""));
            $base_desc = str_replace(["pending", "failed"], "successful", str_replace(["Transaction Pending", "Transaction Failed"], "Transaction Successful", (string)getTransaction($requery_reference, "description")));
            $api_response_description = ($purchased_pin !== "" && stripos($base_desc, $purchased_pin) === false) ? ($base_desc . " | PIN: " . $purchased_pin) : $base_desc;
            $api_response_status = 1;
        } elseif (in_array($code, array("001", "099"), true) || stripos($status, "pending") !== false || stripos($status, "initiated") !== false) {
            $api_response = "pending";
            $api_response_reference = (string)($curl_json_result["requestId"] ?? $vtpass_req_id);
            $api_response_text = (string)($curl_json_result["response_description"] ?? "PENDING");
            $api_response_description = str_replace(["successful", "failed"], "pending", str_replace(["Transaction Successful", "Transaction Failed"], "Transaction Pending", (string)getTransaction($requery_reference, "description")));
            $api_response_status = 2;
        } else {
            $api_response = "failed";
            $api_response_text = (string)($curl_json_result["response_description"] ?? "failed");
            $api_response_description = "Transaction Failed | " . ($api_response_text !== "" ? $api_response_text : "Exam PIN purchase failed");
            $api_response_status = 3;
        }
    }
} else {
    $api_response = "pending";
    $api_response_text = "";
    $api_response_description = "Transaction Pending | awaiting confirmation from VTPass";
    $api_response_status = 2;
}
?>
