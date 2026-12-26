<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

require_once dirname(__DIR__, 2) . '/src/Install/Installer.php';

flowfi_require_installed(true);
flowfi_require_bearer('FLOWFI_ROUTER_API_KEY');

$method = (string)($_SERVER['REQUEST_METHOD'] ?? '');
if ($method === 'GET') {
    $routerId = trim((string)($_GET['router_id'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/', $routerId)) {
        flowfi_json(['error' => 'A valid router_id is required.'], 422);
    }

    try {
        $db = flowfi_db();
        $gateway = flowfi_resolve_gateway($db, $routerId);
        if ($gateway === null) {
            flowfi_json(['actions' => []]);
        }
        $businessSlug = (string)($gateway['business_slug'] ?? '');
        $statement = $db->prepare(
            "SELECT a.id AS action_id, a.action, a.payload, a.created_at, d.id AS device_id,
                    d.mac_address, d.current_ip, d.block_reason, d.access_state
             FROM router_actions a
             JOIN devices d ON d.id = a.device_id
             WHERE a.router_id = ? AND a.status = 'pending'
             ORDER BY a.id ASC LIMIT 100"
        );
        $statement->execute([$routerId]);
        $actions = $statement->fetchAll();
        foreach ($actions as &$action) {
            $decoded = null;
            if (!empty($action['payload'])) {
                $decoded = json_decode((string)$action['payload'], true);
                $decoded = is_array($decoded) ? $decoded : null;
            }
            $action['payload'] = $decoded;
            $action['portal_url'] = $action['action'] === 'block'
                ? flowfi_portal_url((string)$action['mac_address'], $businessSlug) . '#plans'
                : null;
        }
        unset($action);
        flowfi_json(['actions' => $actions]);
    } catch (Throwable $exception) {
        error_log('FlowFi router action poll failed: ' . $exception->getMessage());
        flowfi_json(['error' => 'Router actions are temporarily unavailable.'], 503);
    }
}

if ($method !== 'POST') {
    flowfi_json(['error' => 'Method not allowed.'], 405);
}
$data = flowfi_request_data();
$routerId = trim((string)($data['router_id'] ?? ''));
$actionId = flowfi_nonnegative_integer($data['action_id'] ?? null);
$succeeded = $data['succeeded'] ?? null;
$error = substr(trim((string)($data['error'] ?? '')), 0, 255);
if (
    !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $routerId) ||
    $actionId === null || $actionId < 1 || !is_bool($succeeded)
) {
    flowfi_json(['error' => 'Provide a valid router_id, action_id, and boolean succeeded value.'], 422);
}

try {
    $db = flowfi_db();
    $db->beginTransaction();
    $statement = $db->prepare(
        'SELECT * FROM router_actions WHERE id = ? AND router_id = ? FOR UPDATE'
    );
    $statement->execute([$actionId, $routerId]);
    $action = $statement->fetch();
    if (!$action) {
        $db->rollBack();
        flowfi_json(['error' => 'Router action was not found.'], 404);
    }
    if ($action['status'] === 'completed') {
        $db->commit();
        flowfi_json(['acknowledged' => true, 'duplicate' => true]);
    }

    if (!$succeeded) {
        $failed = $db->prepare(
            "UPDATE router_actions
             SET attempt_count = attempt_count + 1, last_error = ?
             WHERE id = ? AND status = 'pending'"
        );
        $failed->execute([$error === '' ? 'Router did not confirm the action.' : $error, $actionId]);
        $db->commit();
        flowfi_json(['acknowledged' => false, 'retry_pending' => true], 202);
    }

    $completed = $db->prepare(
        "UPDATE router_actions
         SET status = 'completed', attempt_count = attempt_count + 1,
             last_error = NULL, completed_at = UTC_TIMESTAMP()
         WHERE id = ? AND status = 'pending'"
    );
    $completed->execute([$actionId]);

    // throttle actions do not change the device access state; block/unblock settle it.
    if (in_array($action['action'], ['block', 'unblock'], true)) {
        $pendingState = $action['action'] === 'block' ? 'block_pending' : 'unblock_pending';
        $settledState = $action['action'] === 'block' ? 'blocked' : 'allowed';
        $deviceUpdate = $db->prepare(
            'UPDATE devices SET access_state = ? WHERE id = ? AND access_state = ?'
        );
        $deviceUpdate->execute([$settledState, (int)$action['device_id'], $pendingState]);
    }
    $db->commit();
    flowfi_json(['acknowledged' => true]);
} catch (Throwable $exception) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('FlowFi router action acknowledgement failed: ' . $exception->getMessage());
    flowfi_json(['error' => 'The router action acknowledgement could not be saved.'], 503);
}
