<?php
require_once __DIR__ . '/../bc-vtu-runtime.php';
require_once __DIR__ . '/../bc-hdkdata-helper.php';
$data_service_provider_alter_code = array("mtn" => "mtn", "airtel" => "airtel", "glo" => "glo", "9mobile" => "9mobile");
if (in_array($product_name, array_keys($data_service_provider_alter_code))) {
  if ($product_name == "mtn") {
    $net_id = "1";
    $web_data_size_array = array("500mb"=>"208","1gb"=>"209","2gb"=>"210","3gb"=>"211","5gb"=>"212","10gb"=>"220");
  } elseif ($product_name == "airtel") {
    $net_id = "4";
    $web_data_size_array = array("500mb"=>"232","1gb"=>"233","2gb"=>"234","5gb"=>"235","10gb"=>"150");
  } elseif ($product_name == "glo") {
    $net_id = "2";
    $web_data_size_array = array("500mb"=>"270","1gb"=>"271","2gb"=>"272","3gb"=>"273","5gb"=>"274","10gb"=>"275");
  } elseif ($product_name == "9mobile") {
    $net_id = "3";
    $web_data_size_array = array("500mb"=>"276","1gb"=>"278","2gb"=>"280","3gb"=>"281","5gb"=>"283","10gb"=>"284");
  }

  $clean_api_key = trim(str_ireplace("Token ", "", (string)$api_detail["api_key"]));
  $resolved_plan_id = bc_hdk_resolve_plan_id($product_name, $quantity, $web_data_size_array, $api_detail["api_base_url"], $clean_api_key, "cg");

  if ($resolved_plan_id > 0) {
    $curl_postfields_data = json_encode(array(
      "network" => (int)$net_id,
      "plan" => (int)$resolved_plan_id,
      "mobile_number" => $phone_no,
      "Ported_number" => true
    ));
    $hdk_res = bc_hdk_http_request($api_detail["api_base_url"], "/api/data/", $clean_api_key, "POST", $curl_postfields_data, 30);
    $curl_result = $hdk_res["raw"];
    $curl_json_result = $hdk_res["json"];
    if (!is_array($curl_json_result)) { $curl_json_result = array(); }

    // Provider debits on its side once accepted; ONLY its own status/error wording may fail the transaction.
    $hdk_verdict = function_exists('bc_hdk_provider_verdict')
      ? bc_hdk_provider_verdict($curl_json_result)
      : (function_exists('bc_gateway_provider_verdict') ? bc_gateway_provider_verdict($curl_json_result, "Status") : null);

    $qty_label = ctype_digit((string)$quantity) ? ("PLAN #" . $quantity) : strtoupper(str_replace(["_", "-"], " ", $quantity));
    $msisdn_label = "234" . substr($phone_no, 1, 11);

    if ($hdk_verdict === "successful") {
      $api_response = "successful";
      $api_response_reference = (string)($curl_json_result["id"] ?? "");
      $api_response_text = (string)($curl_json_result["Status"] ?? "successful");
      $api_response_description = "Transaction Successful | " . $qty_label . " credited to " . $msisdn_label;
      $api_response_status = 1;
    } elseif ($hdk_verdict === "pending") {
      $api_response = "pending";
      $api_response_reference = (string)($curl_json_result["id"] ?? "");
      $api_response_text = (string)($curl_json_result["Status"] ?? "pending");
      $api_response_description = "Transaction Pending | " . $qty_label . " credited to " . $msisdn_label;
      $api_response_status = 2;
    } elseif ($hdk_verdict === "failed") {
      $api_response = "failed";
      $api_response_reference = (string)($curl_json_result["id"] ?? "");
      $err_detail = function_exists('bc_hdk_extract_error_message') ? bc_hdk_extract_error_message($curl_json_result, "failed") : (string)($curl_json_result["Status"] ?? "failed");
      $api_response_text = (function_exists('bc_gateway_word_verdict') && bc_gateway_word_verdict($err_detail) === "failed") ? $err_detail : "failed";
      $api_response_description = "Transaction Failed | " . $qty_label . " data to " . $msisdn_label . " was not delivered" . ($err_detail !== "" && strtolower($err_detail) !== "failed" ? " (" . $err_detail . ")" : "");
      $api_response_status = 3;
    } else {
      // Nothing readable came back: fail only when the request provably never left us.
      $hdk_transport = function_exists('bc_gateway_curl_outcome') ? bc_gateway_curl_outcome((int)($hdk_res["errno"] ?? 0)) : "pending";
      if ($hdk_transport === "failed") {
        $api_response = "failed";
        $api_response_text = "failed";
        $api_response_description = "Transaction Failed | the data provider could not be reached";
        $api_response_status = 3;
      } else {
        $api_response = "pending";
        $api_response_text = "";
        $api_response_description = "Transaction Pending | awaiting confirmation from the data provider";
        $api_response_status = 2;
      }
      if (function_exists('bc_gateway_log_raw_response')) {
        bc_gateway_log_raw_response($curl_result, "HDK-UNRESOLVED(errno=" . (int)($hdk_res["errno"] ?? 0) . ",http=" . (int)($hdk_res["http_code"] ?? 0) . ")");
      }
    }
  } else {
    // Data size / plan code not available
    $api_response = "failed";
    $api_response_text = "invalid plan";
    $api_response_description = "Transaction Failed | Data plan not available for " . strtoupper($product_name);
    $api_response_status = 3;
  }
} else {
  // Service not available
  $api_response = "failed";
  $api_response_text = "invalid service";
  $api_response_description = "Service not available";
  $api_response_status = 3;
}
if (function_exists('bc_gateway_settle_purchase')) {
  bc_gateway_settle_purchase($api_response, $api_response_text, $api_response_description, $api_response_status, "Transaction Pending | awaiting confirmation from the data provider", $curl_result ?? "");
}
?>
