<?php
require_once __DIR__ . '/../../bc-vtu-runtime.php';
    $data_service_provider_alter_code = array("startimes" => "startimes", "dstv" => "dstv", "gotv" => "gotv", "showmax" => "showmax");
    if(in_array($product_name, array_keys($data_service_provider_alter_code))){
        if(!empty($quantity)){
            $curl_url = bc_vtu_local_url($api_detail["api_base_url"], "verify-cable");
    		$curl_request = curl_init($curl_url);
// cURL waits forever by default: one unresponsive provider would hold this PHP worker and the
// customer's request open indefinitely. Bound the connect and the whole call.
curl_setopt($curl_request, CURLOPT_CONNECTTIMEOUT, 10);
curl_setopt($curl_request, CURLOPT_TIMEOUT, 30);
    		curl_setopt($curl_request, CURLOPT_POST, true);
    		curl_setopt($curl_request, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl_request, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($curl_request, CURLOPT_SSL_VERIFYPEER, true);
    		$curl_http_headers = array(
        "X-BC-VTU-Hop: ".bc_vtu_forward_hop(),
    			"Content-Type: application/json",
    		);
    		curl_setopt($curl_request, CURLOPT_HTTPHEADER, $curl_http_headers);
            $curl_postfields_data = json_encode(array("api_key"=> $api_detail["api_key"],"type"=> $product_name,"iuc_number"=> $iuc_no,"package"=> $quantity), true);
    		curl_setopt($curl_request, CURLOPT_POSTFIELDS, $curl_postfields_data);
            $curl_result = bc_vtu_curl_exec($curl_request,true);
    		$curl_json_result = json_decode($curl_result, true);
    		if(!is_array($curl_json_result)){ $curl_json_result = array(); }
    		
    		
    		if(in_array($curl_json_result["status"],array("success"))){
    			$api_response = "successful";
    			$api_response_text = $curl_json_result["status"];
    			$api_response_description = $curl_json_result["desc"];
    			$api_response_status = 1;
    		}
    		
    		if(in_array($curl_json_result["status"],array("failed"))){
    			$api_response = "failed";
    			$api_response_text = $curl_json_result["status"];
    			$api_response_description = "Err: Cannot Verify Customer";
    			$api_response_status = 3;
    		}
    	}else{
        	//Cable size not available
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