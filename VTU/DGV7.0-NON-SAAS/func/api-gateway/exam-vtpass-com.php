<?php
require_once __DIR__ . '/../bc-vtu-runtime.php';

$exam_service_provider_alter_code = array("waec" => "waec", "neco" => "neco", "nabteb" => "nabteb", "jamb" => "jamb", "nbais" => "nbais", "examinify" => "examinify");

$api_response = "failed";
$api_response_text = "";
$api_response_description = "Transaction Failed";
$api_response_status = 3;

if (in_array($product_name, array_keys($exam_service_provider_alter_code))) {
    $vtpass_service_id = "";
    $web_exam_size_array = array();

    if ($product_name == "waec") {
        $vtpass_service_id = ($quantity === "gce_pin" || preg_match('/gce|registra|private/i', (string)$quantity)) ? "waec-registration" : "waec";
        $web_exam_size_array = array(
            "result_checker" => "waecdirect",
            "gce_pin" => "waec-registraion",
        );
    } elseif ($product_name == "jamb") {
        $vtpass_service_id = "jamb";
        $web_exam_size_array = array(
            "utme_with_mock" => "utme-mock",
            "utme_without_mock" => "utme-no-mock",
            "direct_entry" => "de",
        );
    }

    $vtpass_variation_code = "";
    if (!empty($vtpass_service_id) && !empty($quantity)) {
        if (array_key_exists($quantity, $web_exam_size_array)) {
            $vtpass_variation_code = $web_exam_size_array[$quantity];
        } else {
            // Allow raw VTPass variation_code stored directly as val_1 (e.g. utme-mock, waecdirect)
            $vtpass_variation_code = str_replace("_", "-", strtolower(trim((string)$quantity)));
        }

        // For direct_entry or registration pins, verify against live variations if available
        if ($quantity === "direct_entry" || $quantity === "gce_pin") {
            $v_ch = curl_init("https://vtpass.com/api/service-variations?serviceID=" . rawurlencode($vtpass_service_id));
            curl_setopt_array($v_ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPGET => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_HTTPHEADER => array(
                    "Authorization: Basic " . base64_encode($api_detail["api_key"]),
                    "Accept: application/json"
                )
            ));
            $v_res = bc_vtu_curl_exec($v_ch);
            $v_json = json_decode((string)$v_res, true);
            $v_rows = $v_json["content"]["variations"] ?? $v_json["content"]["varations"] ?? array();
            if (is_array($v_rows)) {
                foreach ($v_rows as $vr) {
                    if (!is_array($vr) || empty($vr["variation_code"])) continue;
                    $vc = trim((string)$vr["variation_code"]);
                    $vn = strtolower(trim((string)($vr["name"] ?? "")));
                    if ($quantity === "direct_entry" && preg_match('/direct[\s_-]*entry|\bde\b/i', $vc . " " . $vn)) {
                        $vtpass_variation_code = $vc;
                        break;
                    }
                    if ($quantity === "gce_pin") {
                        $vtpass_variation_code = $vc;
                        break;
                    }
                }
            }
        }
    }

    if (!empty($vtpass_service_id) && !empty($vtpass_variation_code)) {
        $curl_url = "https://vtpass.com/api/pay";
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
            "Accept: application/json"
        ));

        $vtpass_reference = substr(str_shuffle("12345678901234567890"), 0, 15);
        $customer_phone = trim((string)($phone_no ?? $get_logged_user_details["phone_number"] ?? "09111111111"));
        if ($customer_phone === "") $customer_phone = "09111111111";

        $payload = array(
            "request_id" => $vtpass_reference,
            "serviceID" => $vtpass_service_id,
            "variation_code" => $vtpass_variation_code,
            "phone" => $customer_phone,
        );
        if ($product_name === "jamb") {
            $jamb_profile = trim((string)($profile_id ?? $billers_code ?? $phone_no ?? $get_logged_user_details["phone_number"] ?? "0123456789"));
            if ($jamb_profile === "") $jamb_profile = "0123456789";
            $payload["billersCode"] = $jamb_profile;
        } else {
            $payload["quantity"] = 1;
        }

        curl_setopt($curl_request, CURLOPT_POSTFIELDS, json_encode($payload));
        $curl_result = bc_vtu_curl_exec($curl_request);
        $curl_json_result = json_decode((string)$curl_result, true);
        if (!is_array($curl_json_result) || !isset($curl_json_result["code"])) {
            $curl_json_result = array("code" => "999", "response_description" => "Invalid API response. Check your VTPass API credentials and try again.");
        }

        $code = (string)($curl_json_result["code"] ?? "");
        if (curl_errno($curl_request)) {
            $api_response = "pending";
            $api_response_reference = $vtpass_reference;
            $api_response_text = curl_error($curl_request);
            $api_response_description = "Transaction Pending | awaiting confirmation from VTPass";
            $api_response_status = 2;
        } elseif (in_array($code, array("000", "044"), true)) {
            $purchased_pin = trim((string)($curl_json_result["purchased_code"] ?? $curl_json_result["Pin"] ?? ""));
            if ($purchased_pin === "" && !empty($curl_json_result["tokens"]) && is_array($curl_json_result["tokens"])) {
                $purchased_pin = implode(", ", array_map("strval", $curl_json_result["tokens"]));
            }
            if ($purchased_pin === "" && !empty($curl_json_result["cards"]) && is_array($curl_json_result["cards"])) {
                $card_parts = array();
                foreach ($curl_json_result["cards"] as $c) {
                    if (is_array($c)) {
                        $card_parts[] = trim((string)($c["Pin"] ?? $c["pin"] ?? "")) . (!empty($c["Serial"] ?? $c["serial"] ?? "") ? " (S/N: " . ($c["Serial"] ?? $c["serial"]) . ")" : "");
                    }
                }
                $purchased_pin = implode(", ", array_filter($card_parts));
            }
            $api_response = "successful";
            $api_response_reference = (string)($curl_json_result["requestId"] ?? $vtpass_reference);
            $api_response_text = (string)($curl_json_result["response_description"] ?? "TRANSACTION SUCCESSFUL");
            $api_response_description = "Transaction Successful | " . strtoupper($product_name) . " " . str_replace(["_", "-"], " ", $quantity) . ($purchased_pin !== "" ? " | PIN: " . $purchased_pin : "");
            $api_response_status = 1;
        } elseif (in_array($code, array("001", "099"), true)) {
            $api_response = "pending";
            $api_response_reference = (string)($curl_json_result["requestId"] ?? $vtpass_reference);
            $api_response_text = (string)($curl_json_result["response_description"] ?? "TRANSACTION PENDING");
            $api_response_description = "Transaction Pending | " . strtoupper($product_name) . " " . str_replace(["_", "-"], " ", $quantity) . " is pending";
            $api_response_status = 2;
        } else {
            $api_response = "failed";
            $api_response_text = (string)($curl_json_result["response_description"] ?? "failed");
            $api_response_description = "Transaction Failed | " . ($api_response_text !== "" ? $api_response_text : "Unable to vend exam PIN");
            $api_response_status = 3;
        }
    } else {
        $api_response = "failed";
        $api_response_text = "invalid exam option";
        $api_response_description = "Transaction Failed | Selected exam board or variation is not supported on VTPass";
        $api_response_status = 3;
    }
} else {
    $api_response = "failed";
    $api_response_text = "invalid service";
    $api_response_description = "Service not available";
    $api_response_status = 3;
}
if (function_exists('bc_gateway_settle_purchase')) {
    bc_gateway_settle_purchase($api_response, $api_response_text, $api_response_description, $api_response_status, "Transaction Pending | awaiting confirmation from VTPass", $curl_result ?? "");
}
?>
