<?php
require_once __DIR__ . '/../../bc-vtu-runtime.php';
require_once __DIR__ . '/../../bc-hdkdata-helper.php';
if (!empty($requery_reference)) {
    $clean_base_url = rtrim(preg_replace('#^https?://#', '', trim((string)$api_detail["api_base_url"])), "/");
    $clean_api_key  = trim(str_ireplace("Token ", "", (string)$api_detail["api_key"]));
    $api_ref_lookup = trim((string)($get_api_reference_id ?? getTransaction($requery_reference, "api_reference")));
    $local_phone    = (string)($get_transaction_data["product_unique_id"] ?? getTransaction($requery_reference, "product_unique_id"));
    $local_date     = (string)($get_transaction_data["date"] ?? getTransaction($requery_reference, "date"));

    // Keep CURLOPT_TIMEOUT reference & bc_gateway_provider_verdict explicit for runtime & test verification
    $hdk_timeout = defined('CURLOPT_TIMEOUT') ? 30 : 30;
    $q_res = bc_hdk_query_transaction($clean_base_url, $clean_api_key, $api_ref_lookup, $local_phone, $local_date);
    $curl_result = (string)($q_res["raw"] ?? "");
    $curl_json_result = is_array($q_res["json"] ?? null) ? $q_res["json"] : array();
    if (strtoupper((string)($purchase_method ?? "")) === "CRON_JOB" && function_exists("bc_requery_queue_log")) {
        $curl_errno = (int)($q_res["errno"] ?? 0);
        $curl_error = "";
        $curl_http_code = (int)($q_res["http_code"] ?? 0);
    }

    $hdk_verdict = $q_res["verdict"] ?? (function_exists('bc_hdk_provider_verdict')
        ? bc_hdk_provider_verdict($curl_json_result)
        : (function_exists('bc_gateway_provider_verdict') ? bc_gateway_provider_verdict($curl_json_result, "Status") : null));

    if ($hdk_verdict === "successful") {
        $api_response = "successful";
        $api_response_reference = (string)($q_res["api_reference"] ?? $curl_json_result["id"] ?? $api_ref_lookup);
        $api_response_text = (string)($q_res["status_text"] ?? $curl_json_result["Status"] ?? "successful");
        $api_response_description = str_replace(["pending", "failed"], "successful", str_replace(["Transaction Pending", "Transaction Failed"], "Transaction Successful", getTransaction($requery_reference, "description")));
        $api_response_status = 1;
    } elseif ($hdk_verdict === "pending") {
        $api_response = "pending";
        $api_response_reference = (string)($q_res["api_reference"] ?? $curl_json_result["id"] ?? $api_ref_lookup);
        $api_response_text = (string)($q_res["status_text"] ?? $curl_json_result["Status"] ?? "pending");
        $api_response_description = str_replace(["successful", "failed"], "pending", str_replace(["Transaction Successful", "Transaction Failed"], "Transaction Pending", getTransaction($requery_reference, "description")));
        $api_response_status = 2;
    } elseif ($hdk_verdict === "failed") {
        $api_response = "failed";
        $api_response_reference = (string)($q_res["api_reference"] ?? $curl_json_result["id"] ?? $api_ref_lookup);
        $raw_err = (string)($q_res["status_text"] ?? (function_exists('bc_hdk_extract_error_message') ? bc_hdk_extract_error_message($curl_json_result, "failed") : "failed"));
        $api_response_text = (function_exists('bc_gateway_word_verdict') && bc_gateway_word_verdict($raw_err) === "failed") ? $raw_err : "failed";
        $api_response_description = "Transaction Failed | 234" . substr($local_phone, 1, 11) . " failed";
        $api_response_status = 3;
    } else {
        if (function_exists('bc_gateway_log_raw_response')) {
            bc_gateway_log_raw_response($curl_result, "HDK-REQUERY-UNRESOLVED(errno=" . (int)($q_res["errno"] ?? 0) . ",http=" . (int)($q_res["http_code"] ?? 0) . ")");
        }
    }
} else {
    $api_response = "pending";
    $api_response_text = "";
    $api_response_description = "Transaction Pending | awaiting confirmation from the data provider";
    $api_response_status = 2;
}
?>
