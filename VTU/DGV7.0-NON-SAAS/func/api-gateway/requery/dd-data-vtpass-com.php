<?php
require_once __DIR__ . '/../../bc-vtu-runtime.php';
require_once __DIR__ . '/../../bc-gateway.php';
if (!empty($requery_reference)) {
    $vtpass_req_id = trim((string)($get_api_reference_id ?? ''));
    if ($vtpass_req_id === '') {
        $vtpass_req_id = trim((string)getTransaction($requery_reference, "api_reference"));
    }
    if ($vtpass_req_id === '') {
        $api_response = "pending";
        $api_response_text = "Pending provider reference";
        $api_response_description = str_replace(["successful", "failed"], "pending", str_replace(["Transaction Successful", "Transaction Failed"], "Transaction Pending", getTransaction($requery_reference, "description")));
        $api_response_status = 2;
        return;
    }

    $curl_url = "https://vtpass.com/api/requery";
    $curl_request = curl_init($curl_url);
    curl_setopt($curl_request, CURLOPT_POST, true);
    curl_setopt($curl_request, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl_request, CURLOPT_TIMEOUT, 30);
    curl_setopt($curl_request, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($curl_request, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($curl_request, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($curl_request, CURLOPT_HTTPHEADER, array(
        "Authorization: Basic " . base64_encode($api_detail["api_key"]),
        "Content-Type: application/json",
    ));
    curl_setopt($curl_request, CURLOPT_POSTFIELDS, json_encode(array("request_id" => $vtpass_req_id)));
    $curl_result = trim((string)bc_vtu_curl_exec($curl_request));
    $curl_errno = curl_errno($curl_request);
    $curl_error = curl_error($curl_request);
    $curl_http_code = curl_getinfo($curl_request, CURLINFO_HTTP_CODE);
    $curl_json_result = bc_gateway_json_decode($curl_result);

    if ($curl_errno !== 0 || !is_array($curl_json_result) || empty($curl_json_result)) {
        $api_response = "pending";
        $api_response_reference = $vtpass_req_id;
        $api_response_text = $curl_errno !== 0 ? $curl_error : "Unparseable upstream reply";
        $api_response_description = str_replace(["successful", "failed"], "pending", str_replace(["Transaction Successful", "Transaction Failed"], "Transaction Pending", getTransaction($requery_reference, "description")));
        $api_response_status = 2;
    } else {
        $code = (string)($curl_json_result["code"] ?? '');
        $tx_status = strtolower(trim((string)($curl_json_result["content"]["transactions"]["status"] ?? '')));
        if (in_array($code, array("000", "044"), true) || strpos($tx_status, "delivered") !== false || strpos($tx_status, "success") !== false) {
            $api_response = "successful";
            $api_response_reference = $curl_json_result["requestId"] ?? $vtpass_req_id;
            $api_response_text = $curl_json_result["response_description"] ?? "SUCCESS";
            $api_response_description = str_replace(["pending", "failed"], "successful", str_replace(["Transaction Pending", "Transaction Failed"], "Transaction Successful", getTransaction($requery_reference, "description")));
            $api_response_status = 1;
        } elseif (in_array($code, array("001", "099"), true) || strpos($tx_status, "pending") !== false || strpos($tx_status, "initiated") !== false || $code === '') {
            $api_response = "pending";
            $api_response_reference = $curl_json_result["requestId"] ?? $vtpass_req_id;
            $api_response_text = $curl_json_result["response_description"] ?? "PENDING";
            $api_response_description = str_replace(["successful", "failed"], "pending", str_replace(["Transaction Successful", "Transaction Failed"], "Transaction Pending", getTransaction($requery_reference, "description")));
            $api_response_status = 2;
        } else {
            $api_response = "failed";
            $api_response_text = $curl_json_result["response_description"] ?? "FAILED";
            $api_response_description = "Transaction Failed | 234" . substr((string)getTransaction($requery_reference, "product_unique_id"), 1, 11) . " failed";
            $api_response_status = 3;
        }
    }
}
?>
