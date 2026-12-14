<?php
require_once __DIR__ . '/../bc-vtu-runtime.php';
// Per-board exam sub-type -> NaijaResultPins card_type_id map.
// Structured with explicit `$product_name == "..."` blocks so bc_gateway_parse_plan_codes()
// can read the exact supported sub-types when installing or syncing exam plans.
// card_type_ids confirmed live against GET https://www.naijaresultpins.com/api/v1:
// 1=WAEC Scratch Card, 2=NECO TOKEN, 3=NABTEB Scratch Card, 4=WAEC Verification Pin,
// 5=NBAIS Scratch Card, 8=JAMB UTME Without Mock, 9=JAMB UTME With Mock, 10=JAMB Direct Entry,
// 11=NECO e-Verification PIN, 16=EXAMINIFY BIOMETRIC TOKEN, 17=NECO e-Verification PIN [Admission Processing].
$web_exam_size_array = array();
if ($product_name == "waec") {
    $web_exam_size_array = array("result_checker" => "1", "verification_pin" => "4");
} elseif ($product_name == "neco") {
    $web_exam_size_array = array("result_checker" => "2", "verification_pin" => "11", "admission_verification_pin" => "17");
} elseif ($product_name == "nabteb") {
    $web_exam_size_array = array("result_checker" => "3");
} elseif ($product_name == "jamb") {
    $web_exam_size_array = array(
        "utme_without_mock" => "8",
        "utme_with_mock"    => "9",
        "direct_entry"      => "10",
    );
} elseif ($product_name == "nbais") {
    $web_exam_size_array = array("result_checker" => "5");
} elseif ($product_name == "examinify") {
    $web_exam_size_array = array("biometric_token" => "16");
}

$nrp_card_type_id = '';
if (!empty($web_exam_size_array) && array_key_exists($quantity, $web_exam_size_array)) {
    $nrp_card_type_id = $web_exam_size_array[$quantity];
} elseif (preg_match('/^nrp_(\d+)$/', (string)$quantity, $nrp_m)) {
    $nrp_card_type_id = $nrp_m[1];
} elseif ($quantity === 'gce_pin' && $product_name == 'waec') {
    // Dynamic lookup against GET /api/v1 when WAEC GCE is sold
    $nrp_lookup_host = rtrim(preg_replace('#^www\.#i', '', preg_replace('#^https?://#i', '', strtolower(trim($api_detail["api_base_url"])))), "/");
    $nrp_lch = curl_init("https://www." . $nrp_lookup_host . "/api/v1");
    curl_setopt_array($nrp_lch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPGET => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_HTTPHEADER => array("Authorization: Bearer " . $api_detail["api_key"], "Accept: application/json")));
    $nrp_lres = bc_vtu_curl_exec($nrp_lch);
    $nrp_ldata = json_decode((string)$nrp_lres, true);
    $nrp_list = (isset($nrp_ldata["data"]) && is_array($nrp_ldata["data"])) ? $nrp_ldata["data"] : (is_array($nrp_ldata) ? $nrp_ldata : array());
    foreach ($nrp_list as $nrp_c) {
        if (!is_array($nrp_c)) continue;
        $cname = strtolower((string)($nrp_c["card_name"] ?? $nrp_c["name"] ?? ""));
        if (strpos($cname, "waec") !== false && strpos($cname, "gce") !== false) {
            $nrp_card_type_id = trim((string)($nrp_c["card_type_id"] ?? $nrp_c["id"] ?? ""));
            break;
        }
    }
}

if ($nrp_card_type_id !== '') {
    $card_type_id = $nrp_card_type_id;
    // The stored api_base_url is admin-typed and may arrive with a scheme and/or a "www."
    // prefix. Reduce it to a bare host before adding ours, otherwise a value like
    // "www.naijaresultpins.com" builds "https://www.www.naijaresultpins.com/..." and
    // "https://naijaresultpins.com" builds "https://www.https://..." - both dead hosts.
    $nrp_base_host = strtolower(trim($api_detail["api_base_url"]));
    $nrp_base_host = preg_replace('#^https?://#i', '', $nrp_base_host);
    $nrp_base_host = preg_replace('#^www\.#i', '', $nrp_base_host);
    $nrp_base_host = rtrim($nrp_base_host, "/");
    $curl_url = "https://www." . $nrp_base_host . "/api/v1/exam-card/buy";
    $curl_request = curl_init($curl_url);
    curl_setopt($curl_request, CURLOPT_POST, true);
    curl_setopt($curl_request, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl_request, CURLOPT_TIMEOUT, 30);
    curl_setopt($curl_request, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($curl_request, CURLOPT_SSL_VERIFYHOST, 2);
    curl_setopt($curl_request, CURLOPT_SSL_VERIFYPEER, true);
    $curl_http_headers = array("Authorization: Bearer " . $api_detail["api_key"], "Content-Type: application/json");
    curl_setopt($curl_request, CURLOPT_HTTPHEADER, $curl_http_headers);
    // NaijaResultPins "quantity" is the number of cards to buy — always 1 per transaction on this platform.
    // $quantity here is the exam sub-type (e.g. "result_checker") used for the card_type_id lookup above.
    $curl_postfields_data = json_encode(array("card_type_id" => $card_type_id, "quantity" => "1"));
    curl_setopt($curl_request, CURLOPT_POSTFIELDS, $curl_postfields_data);
    $curl_result = bc_vtu_curl_exec($curl_request);
    // Must be read before curl_close(). It forms part of the success test below: this provider
    // signals failure through the HTTP status, so a 401 carrying a JSON body is still a failure.
    $nrp_http_code = (int)curl_getinfo($curl_request, CURLINFO_HTTP_CODE);
    $curl_json_result = json_decode($curl_result, true);
    // Do NOT require a "code" key here: valid 2xx purchase responses can return cards/data/reference
    // without a "code" key, and overwriting non-"code" arrays would discard real purchased PINs.
    if (!is_array($curl_json_result)) {
        $curl_json_result = array("code" => "999", "message" => "Invalid API response. Check your API credentials and try again.");
    }

    if (curl_errno($curl_request)) {
        $api_response = "failed";
        $api_response_text = curl_error($curl_request);
        $api_response_description = "Curl Error";
        $api_response_status = 3;
    } else {
        // Collect the purchased cards. The provider returns them either at the top level
        // ("cards"), wrapped in a "data" envelope, or as a single card object under "data".
        $nrp_card_items = array();
        if (isset($curl_json_result["cards"]) && is_array($curl_json_result["cards"])) {
            $nrp_card_items = $curl_json_result["cards"];
        } elseif (isset($curl_json_result["data"]["cards"]) && is_array($curl_json_result["data"]["cards"])) {
            $nrp_card_items = $curl_json_result["data"]["cards"];
        } elseif (isset($curl_json_result["data"][0]) && is_array($curl_json_result["data"])) {
            $nrp_card_items = $curl_json_result["data"];
        } elseif (isset($curl_json_result["data"]) && is_array($curl_json_result["data"]) && (isset($curl_json_result["data"]["pin"]) || isset($curl_json_result["data"]["card_pin"]) || isset($curl_json_result["data"]["token"]))) {
            $nrp_card_items = array($curl_json_result["data"]);
        }

        $cards = array();
        foreach ($nrp_card_items as $card_item) {
            if (!is_array($card_item)) continue;
            $nrp_pin = "";
            foreach (array("pin", "card_pin", "token") as $nrp_pin_key) {
                if (isset($card_item[$nrp_pin_key]) && $card_item[$nrp_pin_key] !== "") { $nrp_pin = $card_item[$nrp_pin_key]; break; }
            }
            if ($nrp_pin === "") continue;
            $nrp_serial = "";
            foreach (array("serial_no", "serial", "card_serial") as $nrp_serial_key) {
                if (isset($card_item[$nrp_serial_key]) && $card_item[$nrp_serial_key] !== "") { $nrp_serial = $card_item[$nrp_serial_key]; break; }
            }
            $cards[] = "PIN: " . $nrp_pin . ($nrp_serial !== "" ? " | Serial: " . $nrp_serial : "");
        }

        // This provider answers with a Laravel-style envelope whose "status" is the HTTP code as
        // an integer (live: {"name":"Unauthorized","code":0,"status":401}), NOT a boolean.
        // The previous strict `status === true` test could therefore never be true, so a
        // successful purchase was always reported as failed and refunded. A card in the response
        // is the only unambiguous proof of success, so that is what we require here.
        $nrp_http_ok = ($nrp_http_code >= 200 && $nrp_http_code < 300);

        if (!empty($cards) && $nrp_http_ok) {
            $api_response = "successful";
            $api_response_reference = isset($curl_json_result["reference"]) ? $curl_json_result["reference"] : (isset($curl_json_result["data"]["reference"]) ? $curl_json_result["data"]["reference"] : "");
            $api_response_text = isset($curl_json_result["message"]) ? $curl_json_result["message"] : "Successful";
            $api_response_description = "Transaction Successful | " . implode(" | ", $cards);
            $api_response_status = 1;
        } elseif ($nrp_http_ok && isset($curl_json_result["data"]) && !empty($curl_json_result["data"]) && $nrp_card_items === array()) {
            // 2xx with a payload we could not read a card out of. Never claim success on a
            // purchase we cannot deliver: fail it so the customer is refunded rather than
            // charged for an empty PIN.
            $api_response = "failed";
            $api_response_text = isset($curl_json_result["message"]) ? $curl_json_result["message"] : "Successful response contained no card";
            $api_response_description = "Transaction Failed: provider returned no card";
            $api_response_status = 3;
        } else {
            $api_response = "failed";
            $api_response_text = isset($curl_json_result["message"]) ? $curl_json_result["message"] : "Unknown Error";
            $api_response_description = "Transaction Failed";
            $api_response_status = 3;
        }
    }
    curl_close($curl_request);
} else {
    //Service or sub-type not available
    $api_response = "failed";
    $api_response_text = "";
    $api_response_description = "Service not available";
    $api_response_status = 3;
}
?>