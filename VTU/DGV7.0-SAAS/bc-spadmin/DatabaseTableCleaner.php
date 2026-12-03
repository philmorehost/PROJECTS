<?php
require_once __DIR__ . '/../func/bc-secure-session.php';

bc_secure_session_start();
require_once __DIR__ . '/../func/bc-spadmin-config.php';

if (
    empty($_SESSION['spadmin_session']) ||
    empty($get_logged_spadmin_details['id']) ||
    (int)($get_logged_spadmin_details['status'] ?? 0) !== 1 ||
    !empty($get_logged_spadmin_details['is_blocked'])
) {
    http_response_code(403);
    exit('Super Admin authentication required.');
}

define('BC_DB_TABLE_CLEANER_OWNER', true);
$cleaner_actor = $get_logged_spadmin_details;
$cleaner_role = 'spadmin';
require __DIR__ . '/../func/bc-db-table-cleaner-view.php';
