<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-admin-config.php");
require_once __DIR__ . '/../func/bc-festive-celebrations.php';

$festive_vid = (int)($get_logged_admin_details['id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bc_festive_handle_post('admin', $festive_vid);
}

include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Festive Celebrations | Admin", array("area" => "admin"));
bc_adm_sidebar(array("area" => "admin"));
bc_adm_topbar(array("area" => "admin", "title" => "FESTIVE CELEBRATIONS", "crumb" => "Home / Festive Celebrations"));
bc_festive_render_control_page('admin', $festive_vid);
bc_adm_foot(array("area" => "admin"));
