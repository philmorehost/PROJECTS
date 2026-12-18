<?php

if (!function_exists('bc_error_alert_sanitize')) {
    function bc_error_alert_sanitize($value, $limit = 800)
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)$value);
        $value = preg_replace(
            '/\b(password|passwd|pass|secret|token|api[_-]?key|authorization)\b(\s*[:=]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)/i',
            '$1$2[redacted]',
            $value
        );
        $value = trim((string)$value);
        return function_exists('mb_substr') ? mb_substr($value, 0, $limit) : substr($value, 0, $limit);
    }
}

if (!function_exists('bc_error_alert_recipient')) {
    function bc_error_alert_recipient($admin_role)
    {
        $configured = trim((string)(getenv('DGV_ERROR_ALERT_EMAIL') ?: ''));
        if ($configured !== '' && filter_var($configured, FILTER_VALIDATE_EMAIL)) {
            return $configured;
        }

        global $connection_server;
        if (!isset($connection_server) || !class_exists('mysqli', false) || !($connection_server instanceof mysqli)) {
            return '';
        }

        $query = $admin_role === 'super_admin'
            ? "SELECT email FROM sas_super_admin ORDER BY id ASC LIMIT 1"
            : "SELECT email FROM sas_vendors WHERE id=1 LIMIT 1";
        try {
            $result = @mysqli_query($connection_server, $query);
            $row = $result ? mysqli_fetch_assoc($result) : null;
            $email = trim((string)($row['email'] ?? ''));
            return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
        } catch (Throwable $e) {
            error_log('[DGV-ALERT] Could not resolve the configured administrator email.');
            return '';
        }
    }
}

if (!function_exists('bc_error_alert_claim')) {
    function bc_error_alert_claim($fingerprint, $app_root, $now = null)
    {
        $now = $now === null ? time() : (int)$now;
        $path = rtrim((string)$app_root, '/\\') . '/logs/.error-alert-throttle';
        $handle = @fopen($path, 'c+');
        if (!$handle) {
            error_log('[DGV-ALERT] Could not open the alert throttle file; email was not sent.');
            return false;
        }

        $locked = false;
        try {
            if (!flock($handle, LOCK_EX)) {
                error_log('[DGV-ALERT] Could not lock the alert throttle file; email was not sent.');
                return false;
            }
            $locked = true;

            rewind($handle);
            $state = json_decode((string)stream_get_contents($handle), true);
            $sent = is_array($state) && isset($state['sent']) && is_array($state['sent']) ? $state['sent'] : array();
            $sent = array_values(array_filter($sent, function ($entry) use ($now) {
                return is_array($entry)
                    && isset($entry['at'], $entry['fingerprint'])
                    && (int)$entry['at'] > $now - 3600;
            }));

            foreach ($sent as $entry) {
                if ($entry['fingerprint'] === $fingerprint && (int)$entry['at'] > $now - 900) {
                    return false;
                }
            }
            if (count($sent) >= 5) {
                return false;
            }

            $sent[] = array('fingerprint' => (string)$fingerprint, 'at' => $now);
            rewind($handle);
            if (!ftruncate($handle, 0) || fwrite($handle, json_encode(array('sent' => $sent))) === false || !fflush($handle)) {
                error_log('[DGV-ALERT] Could not persist the alert throttle state; email was not sent.');
                return false;
            }
            return true;
        } finally {
            if ($locked) {
                flock($handle, LOCK_UN);
            }
            fclose($handle);
        }
    }
}

if (!function_exists('bc_error_alert_send')) {
    function bc_error_alert_send($kind, $message, $file, $line, $app_root, $admin_role, $transport = null)
    {
        if ((defined('CRON_CLI') || PHP_SAPI === 'cli') && !is_callable($transport)) {
            return false;
        }

        $recipient = bc_error_alert_recipient($admin_role);
        if ($recipient === '') {
            error_log('[DGV-ALERT] No valid administrator email is configured; incident remains in the server error log.');
            return false;
        }

        $app_root = rtrim(str_replace('\\', '/', (string)$app_root), '/');
        $normalized_file = str_replace('\\', '/', (string)$file);
        $relative_file = strpos($normalized_file, $app_root . '/') === 0
            ? substr($normalized_file, strlen($app_root) + 1)
            : basename($normalized_file);
        $safe_kind = in_array($kind, array('exception', 'fatal'), true) ? $kind : 'error';
        $safe_message = bc_error_alert_sanitize($message);
        $safe_file = bc_error_alert_sanitize($relative_file, 240);
        $safe_line = max(0, (int)$line);
        $fingerprint = hash('sha256', $safe_kind . '|' . $safe_file . '|' . $safe_line . '|' . $safe_message);

        if (!bc_error_alert_claim($fingerprint, $app_root)) {
            return false;
        }

        $request_path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $request_path = bc_error_alert_sanitize($request_path, 300);
        $host = preg_replace('/[^A-Za-z0-9.:-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'unknown'));
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN'));
        if (!preg_match('/^[A-Z]{1,12}$/', $method)) {
            $method = 'UNKNOWN';
        }

        $subject = '[DGV7] ' . strtoupper($safe_kind) . ' on ' . ($host !== '' ? $host : 'website');
        $body = "A page error occurred.\n\n"
            . "Time (UTC): " . gmdate('Y-m-d H:i:s') . "\n"
            . "Website: " . ($host !== '' ? $host : 'unknown') . "\n"
            . "Request: " . $method . ' ' . ($request_path !== '' ? $request_path : '/') . "\n"
            . "Type: " . $safe_kind . "\n"
            . "Location: " . $safe_file . ':' . $safe_line . "\n"
            . "Message: " . $safe_message . "\n\n"
            . "Full server-side diagnostics are in logs/php_errors.log. Query strings, request bodies, "
            . "stack traces, and credentials are intentionally excluded from this email.";

        try {
            if (is_callable($transport)) {
                $sent = (bool)call_user_func($transport, $recipient, $subject, $body, $admin_role);
            } else {
                require_once __DIR__ . '/bc-mailer.php';
                require_once __DIR__ . '/email-design.php';
                $html = '<pre style="white-space:pre-wrap;font-family:Arial,sans-serif">'
                    . htmlspecialchars($body, ENT_QUOTES, 'UTF-8')
                    . '</pre>';
                $headers = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\n";
                $platform_only = $admin_role === 'super_admin';
                $sent = function_exists('customBCMailSender')
                    ? (bool)customBCMailSender('DGV7 Error Monitor', $recipient, $subject, $html, $headers, false, $platform_only)
                    : (bool)@mail($recipient, $subject, $body, "Content-Type: text/plain; charset=UTF-8\r\n");
            }
        } catch (Throwable $e) {
            error_log('[DGV-ALERT] Error alert delivery failed: ' . bc_error_alert_sanitize($e->getMessage(), 300));
            return false;
        }

        if (!$sent) {
            error_log('[DGV-ALERT] Error alert delivery failed for the configured administrator.');
            return false;
        }
        error_log('[DGV-ALERT] Error alert sent to the configured administrator.');
        return true;
    }
}
