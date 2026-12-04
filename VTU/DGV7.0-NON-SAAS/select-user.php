<?php
require_once __DIR__ . '/func/bc-secure-session.php';
 bc_secure_session_start();
    header("Content-Type: application/json; charset=UTF-8");
    include_once("func/bc-connect.php");

    $get_api_post_info = json_decode(file_get_contents('php://input'),true);
    if (!is_array($get_api_post_info)) {
        $get_api_post_info = array();
    }
    $post_username = mysqli_real_escape_string($connection_server, trim(strip_tags((string)($get_api_post_info["user"] ?? ""))));
    $post_request_sender = isset($get_api_post_info["request_sender"])
        ? mysqli_real_escape_string($connection_server, trim(strip_tags((string)$get_api_post_info["request_sender"])))
        : "";

    //Select Vendor Table
    $vendor_id = resolveVendorID();
    $select_vendor_table = ($vendor_id > 0)
        ? mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE id='$vendor_id' AND status=1 LIMIT 1"))
        : null;
    if (!$select_vendor_table && $post_request_sender === "admin" && !empty($_SESSION["admin_session"])) {
        $admin_email_esc = mysqli_real_escape_string($connection_server, (string)$_SESSION["admin_session"]);
        $select_vendor_table = mysqli_fetch_array(mysqli_query($connection_server, "SELECT * FROM sas_vendors WHERE email='$admin_email_esc' AND status=1 LIMIT 1"));
        if ($select_vendor_table) {
            $vendor_id = (int)$select_vendor_table["id"];
        }
    }
	if($select_vendor_table){
        $get_user_detail_via_username = mysqli_query($connection_server, "SELECT * FROM sas_users WHERE vendor_id='$vendor_id' && username='".$post_username."' LIMIT 1");
        $get_logged_user_details = mysqli_fetch_array($get_user_detail_via_username);
        if(mysqli_num_rows($get_user_detail_via_username) == 1){
            if((!isset($_SESSION["user_session"]) || $_SESSION["user_session"] !== strtolower($get_logged_user_details["username"])) || ($post_request_sender == "admin")){
                //User exists
                $username = strtoupper($get_logged_user_details["firstname"]." ".$get_logged_user_details["lastname"]).checkIfEmpty(ucwords($get_logged_user_details["othername"]),", ", "");
                $json_response_array = array("status" => "200", "text" => $username);
                echo json_encode($json_response_array,true);
            }else{
                //Cannot share fund to same account
                $json_response_array = array("status" => "201", "text" => "Cannot Share Fund To Same Account");
                echo json_encode($json_response_array,true);
            }
        }else{
        	//User not exists
        	$json_response_array = array("status" => "201", "text" => "User Not Exists");
        	echo json_encode($json_response_array,true);
        }
	}else{
		//Website not registered
		$json_response_array = array("status" => "201", "text" => "Website Not Registered", "desc" => "Website Not Registered");
		echo json_encode($json_response_array,true);
	}
?>