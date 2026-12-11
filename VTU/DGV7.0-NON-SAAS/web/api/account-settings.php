<?php
require_once __DIR__ . '/../../func/bc-mobile-service-api.php';
require_once __DIR__ . '/../../func/bc-support-chat.php';
require_once __DIR__ . '/../../func/bc-account-deletion.php';

$ctx = bc_mobile_svc_bootstrap('', 'Account Settings');
$vid = (int)$ctx['vendor_id'];
$user = $ctx['user'];
$uid = (int)$user['id'];
$input = $ctx['input'];
$action = $ctx['action'];

global $connection_server;

if ($action === 'update_profile') {
    $first = bc_mobile_svc_clean_str($input['firstname'] ?? '', 60);
    $last = bc_mobile_svc_clean_str($input['lastname'] ?? '', 60);
    $addr = bc_mobile_svc_clean_str($input['home_address'] ?? '', 250);
    if ($first === '' || $last === '') {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'message' => 'First name and last name are required.']);
    }
    $ok = bc_q(
        "UPDATE sas_users SET firstname=?, lastname=?, home_address=? WHERE id=? AND vendor_id=? LIMIT 1",
        [$first, $last, $addr, $uid, $vid]
    );
    if ($ok === false) {
        bc_mobile_svc_json_exit(500, ['status' => 'error', 'message' => 'Could not save profile changes.']);
    }
    bc_mobile_svc_json_exit(200, ['status' => 'success', 'message' => 'Profile updated successfully.']);
}

if ($action === 'support_open' || $action === 'support_poll') {
    if (function_exists('bc_chat_schema_ready') && !bc_chat_schema_ready() && function_exists('bc_chat_ensure_schema')) {
        bc_chat_ensure_schema();
    }
    if (!bc_chat_widget_enabled($vid)) {
        bc_mobile_svc_json_exit(404, ['status' => 'error', 'message' => 'Live support chat is currently disabled on this platform.']);
    }
    $thread = bc_chat_open_thread($vid, $uid, (string)$user['username']);
    if (!$thread) {
        bc_mobile_svc_json_exit(500, ['status' => 'error', 'message' => 'Could not open support conversation.']);
    }
    $tid = (int)$thread['id'];
    $messages = bc_chat_messages($vid, $tid, 0, 100);
    if (!$messages) {
        $settings = bc_chat_settings($vid);
        bc_chat_post_message($vid, $tid, 'system', 'Support', (string)$settings['chat_welcome']);
        $messages = bc_chat_messages($vid, $tid, 0, 100);
    }
    bc_mobile_svc_json_exit(200, [
        'status' => 'success',
        'thread' => bc_chat_public_thread($thread),
        'messages' => bc_chat_public_messages($messages),
    ]);
}

if ($action === 'support_send') {
    if (function_exists('bc_chat_schema_ready') && !bc_chat_schema_ready() && function_exists('bc_chat_ensure_schema')) {
        bc_chat_ensure_schema();
    }
    if (!bc_chat_widget_enabled($vid)) {
        bc_mobile_svc_json_exit(404, ['status' => 'error', 'message' => 'Live support chat is not available.']);
    }
    $body = trim(strip_tags((string)($input['message'] ?? '')));
    if ($body === '') {
        bc_mobile_svc_json_exit(400, ['status' => 'error', 'message' => 'Enter a message to send.']);
    }
    if (function_exists('bc_is_rate_limited') && bc_is_rate_limited('mobile_support_chat', (string)$uid, 20, 60)) {
        bc_mobile_svc_json_exit(429, ['status' => 'error', 'message' => 'Too many messages. Please wait a moment.']);
    }
    $thread = bc_chat_open_thread($vid, $uid, (string)$user['username']);
    if (!$thread) {
        bc_mobile_svc_json_exit(500, ['status' => 'error', 'message' => 'Could not open support conversation.']);
    }
    $tid = (int)$thread['id'];
    bc_chat_post_message($vid, $tid, 'user', (string)$user['username'], $body);
    if (!empty($thread['ai_enabled']) && ($thread['status'] ?? '') === 'open') {
        bc_chat_ai_reply($vid, $thread);
        $thread = bc_chat_thread_get($vid, $tid) ?: $thread;
    }
    $messages = bc_chat_messages($vid, $tid, 0, 100);
    bc_mobile_svc_json_exit(200, [
        'status' => 'success',
        'thread' => bc_chat_public_thread($thread),
        'messages' => bc_chat_public_messages($messages),
    ]);
}

if ($action === 'support_escalate') {
    if (function_exists('bc_chat_schema_ready') && !bc_chat_schema_ready() && function_exists('bc_chat_ensure_schema')) {
        bc_chat_ensure_schema();
    }
    $thread = bc_chat_open_thread($vid, $uid, (string)$user['username']);
    if (!$thread) {
        bc_mobile_svc_json_exit(500, ['status' => 'error', 'message' => 'Could not locate support conversation.']);
    }
    $tid = (int)$thread['id'];
    bc_chat_escalate($vid, $tid, 'mobile_user_request');
    $thread = bc_chat_thread_get($vid, $tid) ?: $thread;
    $messages = bc_chat_messages($vid, $tid, 0, 100);
    bc_mobile_svc_json_exit(200, [
        'status' => 'success',
        'thread' => bc_chat_public_thread($thread),
        'messages' => bc_chat_public_messages($messages),
    ]);
}

if ($action === 'delete_request') {
    if (function_exists('bc_is_rate_limited') && bc_is_rate_limited('account_delete_mobile', $vid . ':' . $uid, 5, 900)) {
        bc_mobile_svc_json_exit(429, ['status' => 'error', 'message' => 'Too many deletion attempts. Please try again later.']);
    }
    $pin = (string)($input['pin'] ?? '');
    if (!empty($user['security_pin'])) {
        if ($pin === '' || !function_exists('bc_verify_pin_secure') || !bc_verify_pin_secure($pin, $user, 'mobile_delete_account')) {
            bc_mobile_svc_json_exit(403, ['status' => 'error', 'message' => 'Enter your valid Transaction PIN to confirm account deletion request.']);
        }
    }
    $reason = bc_mobile_svc_clean_str($input['reason'] ?? '', 1000);
    $res = bc_deletion_create_request($vid, $user, $reason);
    if (empty($res['ok'])) {
        bc_mobile_svc_json_exit(500, ['status' => 'error', 'message' => 'Could not submit account deletion request.']);
    }
    bc_mobile_svc_json_exit(200, [
        'status' => 'success',
        'duplicate' => !empty($res['duplicate']),
        'message' => !empty($res['duplicate'])
            ? 'You already have an account deletion request awaiting review.'
            : 'Account deletion request submitted. Our team will review it before closing your account.',
    ]);
}

$vrow = [];
$vq = mysqli_query($connection_server, "SELECT email, phone_number, support_whatsapp FROM sas_vendors WHERE id='$vid' LIMIT 1");
if ($vq) $vrow = mysqli_fetch_assoc($vq) ?: [];

$delPending = false;
if (function_exists('bc_deletion_ensure_schema') && bc_deletion_ensure_schema()) {
    $dq = mysqli_query($connection_server, "SELECT id FROM sas_account_deletion_requests WHERE vendor_id='$vid' AND user_id='$uid' AND status='pending' LIMIT 1");
    $delPending = ($dq && mysqli_num_rows($dq) > 0);
}

$chatAvailable = function_exists('bc_chat_widget_enabled') && bc_chat_widget_enabled($vid);

bc_mobile_svc_json_exit(200, [
    'status' => 'success',
    'data' => [
        'username' => (string)($user['username'] ?? ''),
        'firstname' => (string)($user['firstname'] ?? ''),
        'lastname' => (string)($user['lastname'] ?? ''),
        'email' => (string)($user['email'] ?? ''),
        'phone' => (string)($user['phone_number'] ?? ''),
        'home_address' => (string)($user['home_address'] ?? ''),
        'kyc_status' => (int)($user['kyc_status'] ?? 0),
        'totp_enabled' => (($user['two_factor_type'] ?? 'none') === 'totp'),
        'security_pin_set' => !empty($user['security_pin']),
        'security_quest_set' => !empty($user['security_quest_1']),
        'support_email' => (string)($vrow['email'] ?? ''),
        'support_whatsapp' => (string)($vrow['support_whatsapp'] ?? ''),
        'chat_enabled' => $chatAvailable,
        'deletion_pending' => $delPending,
    ],
]);
