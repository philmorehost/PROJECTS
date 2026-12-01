<?php
require_once __DIR__ . '/../func/bc-secure-session.php';
bc_secure_session_start();
include("../func/bc-spadmin-config.php");
require_once __DIR__ . '/../func/bc-festive-celebrations.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bc_festive_handle_post('spadmin', 0);
}

include_once(__DIR__ . "/../func/bc-plate-admin.php");
bc_adm_head("Festive Celebrations | Super Admin", array("area" => "spadmin"));
bc_adm_sidebar(array("area" => "spadmin"));
bc_adm_topbar(array("area" => "spadmin", "title" => "FESTIVE CELEBRATIONS", "crumb" => "Home / Global Festive Celebrations"));
bc_festive_render_control_page('spadmin', 0);
bc_adm_foot(array("area" => "spadmin"));
