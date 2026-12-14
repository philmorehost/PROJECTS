<?php error_reporting(0);
include_once("app-config.php");

header("Content-Type: application/json");
$incoming_post_request = file_get_contents("php://input");
// fwrite(fopen("education.txt", "a"), $incoming_post_request . "\n\n");
$decode_post_request = json_decode($incoming_post_request, true);
if (json_last_error() === JSON_ERROR_NONE) {

    //Select Vendor Table
    $vendor_id = resolveVendorID();
    $select_vendor_table = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='$vendor_id' AND status=1 LIMIT 1"));
    if ($select_vendor_table) {
        $username = mysqli_real_escape_string($connection_server, trim(strip_tags($decode_post_request["username"])));
        $password = mysqli_real_escape_string($connection_server, trim(strip_tags($decode_post_request["encoded-passkey"])));
        $education_type_qty = mysqli_real_escape_string($connection_server, trim(strip_tags($decode_post_request["network"])));
        $exp_edu_type_qty = array_filter(explode("-", trim($education_type_qty)));
        $exp_edu_type_qty = array_filter(explode("|", trim($exp_edu_type_qty[0])));
        $education_type = strtolower(trim($exp_edu_type_qty[0]));
        $education_qty = trim($exp_edu_type_qty[1]);
        $status_update = "failed";
        $status_msg = "Unknown Error";

        $education_type_array = array("waec", "neco", "nabteb", "jamb", "nbais", "examinify");

        if (
            !empty($username) &&
            !empty($password) &&
            !empty($education_type) &&
            in_array($education_type, $education_type_array) && 
            !empty($education_qty)
        ) {
            bc_app_backend_preauth_guard($select_vendor_table, $password, $username);
            $checkuser = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE vendor_id = '" . $select_vendor_table["id"] . "' AND  (username = '" . $username . "' OR email='" . $username . "')");
            if (mysqli_num_rows($checkuser) == 1) {
                $checkuser_pass = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE vendor_id = '" . $select_vendor_table["id"] . "' AND (username = '" . $username . "' OR email='" . $username . "') AND password = '" . $password . "'");
                if (mysqli_num_rows($checkuser_pass) == 1) {
                    $get_user_info = mysqli_fetch_array($checkuser_pass);
                    bc_enrollment_api_guard($get_user_info);
                    if (!preg_match('/^[a-f0-9]{32}$/i', $password) || (int)($get_user_info["status"] ?? 0) !== 1 || !empty($get_user_info["is_blocked"]) || (function_exists('bc_fintech_app_access') && empty(bc_fintech_app_access($get_user_info)['allowed']))) {
                        echo json_encode(array("json-status" => "success", "status" => "failed", "status-msg" => "Please update your app to sign in with an active Personal account."));
                        exit;
                    }
                    $api_file_url = $_SERVER["DOCUMENT_ROOT"] . "/web/api/exam.php";
                    if (file_exists($api_file_url)) {
                        $api_post_info_from_app = array("api_key" => $get_user_info["api_key"], "type" => $education_type, "quantity" => $education_qty);
                        $GLOBALS['bc_in_process_app_user'] = $get_user_info;
                        include_once($api_file_url);
                        unset($GLOBALS['bc_in_process_app_user']);
                        if (in_array($json_response_array["status"], array("success", "pending"))) {
                            $status_update = "success";
                            $status_msg = $json_response_array["desc"];
                        } else {
                            $status_msg = $json_response_array["desc"];
                        }
                    } else {
                        $status_msg = "Server Unavailable";
                    }
                } else {
                    $status_msg = "Invalid Password";
                }
            } else {
                $status_msg = "Invalid Username or email";
            }
        } else {
            if (empty($username)) {
                $status_msg = "Empty Username";
            } elseif (empty($password)) {
                $status_msg = "Empty Password";
            } elseif (empty($education_type)) {
                $status_msg = "Education Type is required";
            } elseif (!in_array($education_type, $education_type_array)) {
                $status_msg = "Invalid Education Type";
            } elseif (empty($education_qty)) {
                $status_msg = "Education Qty is required";
            }
        }
        $app_json = json_encode(array("json-status" => "success", "status" => $status_update, "status-msg" => $status_msg), true);
    } else {
        //Website not registered
        $app_json = json_encode(array("json-status" => "failed", "status" => "failed", "status-msg" => "Website not registered"), true);
    }
} else {
    $app_json = json_encode(array("json-status" => "success", "status" => "failed", "status-msg" => "Bad Request"), true);
}
// fwrite(fopen("education.json", "a"), $app_json . "\n\n");

echo $app_json;
?>