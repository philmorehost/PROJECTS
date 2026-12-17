<?php
require_once __DIR__ . '/../bc-vtu-runtime.php';
 $data_service_provider_alter_code = array("mtn" => "mtn", "airtel" => "airtel", "glo" => "glo", "9mobile" => "9mobile");
 if(in_array($product_name, array_keys($data_service_provider_alter_code))){
  if($product_name == "mtn"){
   $web_data_size_array = array("500mb" => "data_share_".$quantity,"1gb" => "data_share_".$quantity,"2gb" => "data_share_".$quantity,"3gb" => "data_share_".$quantity,"5gb" => "data_share_".$quantity, "10gb" => "data_share_".$quantity);
  }else{
   if($product_name == "airtel"){
    $web_data_size_array = array("500mb" => "data_share_airtel_".$quantity."_30days","1gb" => "data_share_airtel_".$quantity."_30days","2gb" => "data_share_airtel_".$quantity."_30days","5gb" => "data_share_airtel_".$quantity."_30days","10gb" => "data_share_airtel_".$quantity."_30days");
   }else{
    if($product_name == "glo"){
     $web_data_size_array = array();
    }else{
     if($product_name == "9mobile"){
      $web_data_size_array = array("500mb" => "9mobile_sme_".str_replace(".","_",$quantity),"1gb" => "9mobile_sme_".str_replace(".","_",$quantity),"2gb" => "9mobile_sme_".str_replace(".","_",$quantity),"3gb" => "9mobile_sme_".str_replace(".","_",$quantity),"5gb" => "9mobile_sme_".str_replace(".","_",$quantity),"10gb" => "9mobile_sme_".str_replace(".","_",$quantity));
     }
    }
   }
  }
  $resolved_plan_code = bc_vtu_resolve_data_plan_code($quantity, $web_data_size_array);
  if ($resolved_plan_code !== "") {
   $curl_url = bc_vtu_provider_url($api_detail["api_base_url"], "/api/v2/datashare/?api_key=").$api_detail["api_key"]."&product_code=".$resolved_plan_code."&phone=".$phone_no;
   $curl_request = curl_init($curl_url);
   curl_setopt($curl_request, CURLOPT_HTTPGET, true);
   curl_setopt($curl_request, CURLOPT_RETURNTRANSFER, true);
 curl_setopt($curl_request, CURLOPT_TIMEOUT, 30);
 curl_setopt($curl_request, CURLOPT_CONNECTTIMEOUT, 10);
   curl_setopt($curl_request, CURLOPT_SSL_VERIFYHOST, 2);
   curl_setopt($curl_request, CURLOPT_SSL_VERIFYPEER, true);
   $curl_result = bc_vtu_curl_exec($curl_request);
   $curl_json_result = json_decode($curl_result, true);
   if(!is_array($curl_json_result)){ $curl_json_result = array(); }


   if(curl_errno($curl_request)){
    $api_response = "failed";
    $api_response_text = 1;
    $api_response_description = "";
    $api_response_status = 3;
   }

   if(in_array($curl_json_result["error_code"],array(1986))){
    $api_response = "successful";
    $api_response_reference = $curl_json_result["data"]["recharge_id"];
    $api_response_text = $curl_json_result["data"]["text_status"];
    $api_response_description = "Transaction Successful | ".strtoupper(str_replace(["_","-"]," ",$quantity))." credited to 234".substr($phone_no, "1", "11");
    $api_response_status = 1;
   }

   if(in_array($curl_json_result["error_code"],array(1981))){
    $api_response = "pending";
    $api_response_reference = $curl_json_result["data"]["recharge_id"];
    $api_response_text = $curl_json_result["data"]["text_status"];
    $api_response_description = "Transaction Pending | ".strtoupper(str_replace(["_","-"]," ",$quantity))." credited to 234".substr($phone_no, "1", "11");
    $api_response_status = 2;
   }

   if(!in_array($curl_json_result["error_code"],array(1986, 1981))){
    $api_response = "failed";
    $api_response_text = $curl_json_result["data"]["text_status"];
    $api_response_description = "Transaction Failed | ".strtoupper(str_replace(["_","-"]," ",$quantity))." data to 234".substr($phone_no, "1", "11")." was not delivered";
    $api_response_status = 3;
   }
  }else{
   //Data size not available
   $api_response = "failed";
   $api_response_text = "";
   $api_response_description = "";
   $api_response_status = 3;
  }
 }else{
  //Service not available
  $api_response = "failed";
  $api_response_text = "";
  $api_response_description = "Service not available";
  $api_response_status = 3;
 }
curl_close($curl_request);
?>