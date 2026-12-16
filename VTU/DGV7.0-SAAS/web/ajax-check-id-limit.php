<?php
require_once __DIR__ . '/../func/bc-secure-session.php';

bc_secure_session_start();
include_once("../func/bc-config.php");
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

header('Content-Type: application/json; charset=UTF-8');
$data = json_decode(file_get_contents("php://input"), true);
if(!$data) exit(json_encode(["status" => "error", "message" => "Invalid Request"]));

$type = mysqli_real_escape_string($connection_server, trim(strip_tags(strtolower($data['type'] ?? ''))));

if(!isset($get_logged_user_details)) {
    exit(json_encode(["status" => "error", "message" => "User not logged in"]));
}

if(isset($data['ids']) && is_array($data['ids'])) {
    // Bulk check
    $results = [];
    $all_ok = true;
    $seen_ids = [];
    foreach($data['ids'] as $id) {
        $id_clean = preg_replace('/\s+/', '', trim(strip_tags((string)$id)));
        if($id_clean === '' || isset($seen_ids[$id_clean])) continue;
        $seen_ids[$id_clean] = true;
        $id_sanitized = mysqli_real_escape_string($connection_server, $id_clean);

        $res = productIDPurchaseChecker($id_sanitized, $type, "WEB_CHECK");
        if($res === "LIMIT_REACHED") {
            $results[] = ["id" => $id_clean, "limit_reached" => true];
            $all_ok = false;
        } else {
            $results[] = ["id" => $id_clean, "limit_reached" => false];
        }
    }
    echo json_encode(["status" => "success", "bulk" => true, "all_ok" => $all_ok, "results" => $results]);
} else {
    // Single check
    $identity_clean = preg_replace('/\s+/', '', trim(strip_tags((string)($data['id'] ?? ''))));
    $identity = mysqli_real_escape_string($connection_server, $identity_clean);
    if(empty($identity)) exit(json_encode(["status" => "error", "message" => "Identity missing"]));

    $res = productIDPurchaseChecker($identity, $type, "WEB_CHECK");
    if($res === "success") {
        echo json_encode(["status" => "success", "limit_reached" => false]);
    } elseif($res === "LIMIT_REACHED") {
        echo json_encode(["status" => "success", "limit_reached" => true, "message" => "ABUSE LIMIT: Limit reached for $identity_clean."]);
    } else {
        echo json_encode(["status" => "error", "message" => "System error"]);
    }
}
?>