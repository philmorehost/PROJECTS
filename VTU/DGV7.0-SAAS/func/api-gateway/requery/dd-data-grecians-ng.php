<?php
require_once __DIR__ . '/../../bc-vtu-runtime.php';
require_once __DIR__ . '/../../bc-gateway.php';
if (!empty($requery_reference)) {
    $curl_url = bc_vtu_provider_url($api_detail["api_base_url"], "/api/v2/directdata/?api_key=") . $api_detail["api_key"] . "&order_id=" . getTransaction($requery_reference, "api_reference") . "&task=check_status";
    $curl_request = curl_init($curl_url);
    curl_setopt($curl_request, CURLOPT_HTTPGET, true);
    curl_setopt($curl_request, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl_request, CURLOPT_TIMEOUT, 30);
    curl_setopt($curl_request, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($curl_request, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($curl_request, CURLOPT_SSL_VERIFYPEER, true);
    $curl_result = trim((string)bc_vtu_curl_exec($curl_request));
    $curl_errno = curl_errno($curl_request);
    $curl_error = curl_error($curl_request);
    $curl_http_code = curl_getinfo($curl_request, CURLINFO_HTTP_CODE);
    $curl_json_result = bc_gateway_json_decode($curl_result);

    if ($curl_errno !== 0 || !is_array($curl_json_result) || empty($curl_json_result)) {
        $api_response = "pending";
        $api_response_text = $curl_errno !== 0 ? $curl_error : "Unparseable upstream reply";
        $api_response_description = str_replace(["successful", "failed"], "pending", str_replace(["Transaction Successful", "Transaction Failed"], "Transaction Pending", getTransaction($requery_reference, "description")));
        $api_response_status = 2;
    } else {
        $err_code = $curl_json_result["error_code"] ?? null;
        if ($err_code == 1986) {
            $api_response = "successful";
            $api_response_reference = $curl_json_result["data"]["recharge_id"] ?? getTransaction($requery_reference, "api_reference");
            $api_response_text = $curl_json_result["data"]["text_status"] ?? "SUCCESS";
            $api_response_description = str_replace(["pending", "failed"], "successful", str_replace(["Transaction Pending", "Transaction Failed"], "Transaction Successful", getTransaction($requery_reference, "description")));
            $api_response_status = 1;
        } elseif ($err_code == 1981 || $err_code === null) {
            $api_response = "pending";
            $api_response_reference = $curl_json_result["data"]["recharge_id"] ?? getTransaction($requery_reference, "api_reference");
            $api_response_text = $curl_json_result["data"]["text_status"] ?? "PENDING";
            $api_response_description = str_replace(["successful", "failed"], "pending", str_replace(["Transaction Successful", "Transaction Failed"], "Transaction Pending", getTransaction($requery_reference, "description")));
            $api_response_status = 2;
        } else {
            $api_response = "failed";
            $api_response_text = $curl_json_result["data"]["text_status"] ?? "FAILED";
            $api_response_description = "Transaction Failed | 234" . substr((string)getTransaction($requery_reference, "product_unique_id"), 1, 11) . " failed";
            $api_response_status = 3;
        }
    }
}
?>
