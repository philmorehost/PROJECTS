<?php
declare(strict_types=1);

/**
 * Mail queue + delivery. Emails are stored in email_queue and flushed by
 * cron/mail.php (recommended) or opportunistically after a webhook/checkout.
 */
function flowfi_mail_queue(PDO $db, string $type, string $recipient, string $subject, string $body, ?int $businessId = null): int
{
    $recipient = trim($recipient);
    if ($recipient === '' || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
        return 0;
    }
    $subject = trim(preg_replace('/[\r\n]+/', ' ', $subject) ?? '');
    $businessId ??= flowfi_runtime_business_id();
    $statement = $db->prepare(
        'INSERT INTO email_queue (business_id, email_type, recipient, subject, body) VALUES (?, ?, ?, ?, ?)'
    );
    $statement->execute([$businessId, substr($type, 0, 32), $recipient, substr($subject, 0, 255), $body]);
    return (int)$db->lastInsertId();
}

function flowfi_mail_encode_header(string $value): string
{
    $value = preg_replace('/[\r\n]+/', ' ', $value) ?? $value;
    if (preg_match('/^[\x20-\x7E]*$/', $value)) {
        return $value;
    }
    return '=?UTF-8?B?' . base64_encode($value) . '?=';
}

function flowfi_mail_from_address(): string
{
    $from = trim((string)flowfi_config('MAIL_FROM_ADDRESS', ''));
    if ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return $from;
    }
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $host = preg_replace('/[^A-Za-z0-9.\-]/', '', $host) ?: 'localhost';
    return 'no-reply@' . $host;
}

function flowfi_mail_from_name(): string
{
    $name = trim((string)flowfi_config('MAIL_FROM_NAME', ''));
    if ($name === '') {
        $name = flowfi_hotspot_name();
    }
    return preg_replace('/[\r\n]+/', ' ', $name) ?? 'FlowFi';
}

/**
 * Decides whether an email may be sent to a given recipient address.
 * When MAIL_TEST_REDIRECT is set, all mail is sent to that address instead.
 */
function flowfi_mail_effective_recipient(string $recipient): ?string
{
    $allowed = trim((string)flowfi_env('MAIL_ALLOWED_RECIPIENTS', ''));
    if ($allowed !== '') {
        $list = array_map('trim', explode(',', strtolower($allowed)));
        return in_array(strtolower($recipient), $list, true) ? $recipient : null;
    }
    return $recipient;
}

function flowfi_mail_deliver(string $to, string $subject, string $body): array
{
    $fromAddress = flowfi_mail_from_address();
    $fromName = flowfi_mail_from_name();
    $headers = [
        'From: ' . flowfi_mail_encode_header($fromName) . ' <' . $fromAddress . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/html; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        'X-Mailer: FlowFi',
    ];
    $encodedBody = base64_encode($body);
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

    $smtpHost = trim((string)flowfi_config('SMTP_HOST', ''));
    if ($smtpHost !== '') {
        return flowfi_mail_smtp_send(
            $smtpHost,
            (int)flowfi_config('SMTP_PORT', '587'),
            (string)flowfi_config('SMTP_USERNAME', ''),
            (string)flowfi_config('SMTP_PASSWORD', ''),
            (string)flowfi_config('SMTP_ENCRYPTION', 'tls'),
            $fromAddress,
            $fromName,
            $to,
            $encodedSubject,
            $encodedBody
        );
    }

    $sent = @mail($to, $encodedSubject, $encodedBody, implode("\r\n", $headers));
    return ['ok' => (bool)$sent, 'error' => $sent ? '' : 'mail() returned false'];
}

function flowfi_mail_smtp_send(
    string $host,
    int $port,
    string $username,
    string $password,
    string $encryption,
    string $fromAddress,
    string $fromName,
    string $to,
    string $encodedSubject,
    string $encodedBody
): array {
    $encryption = strtolower($encryption);
    $transport = $encryption === 'ssl' ? 'ssl://' : 'tcp://';
    $timeout = 10;
    $socket = @stream_socket_client($transport . $host . ':' . $port, $errno, $errstr, $timeout);
    if ($socket === false) {
        return ['ok' => false, 'error' => 'SMTP connect failed: ' . $errstr];
    }
    stream_set_timeout($socket, $timeout);
    $read = static function () use ($socket): string {
        $data = '';
        while (($line = fgets($socket, 515)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        return $data;
    };
    $expect = static function (string $code, string $response) use (&$ok, &$error): bool {
        if (str_starts_with($response, $code)) {
            return true;
        }
        $ok = false;
        $error = trim($response);
        return false;
    };

    $ok = true;
    $error = '';
    $read();
    fwrite($socket, "EHLO flowfi.local\r\n");
    $ehlo = $read();
    if ($encryption === 'tls') {
        fwrite($socket, "STARTTLS\r\n");
        if (!$expect('220', $read())) {
            fclose($socket);
            return ['ok' => false, 'error' => 'STARTTLS rejected: ' . $error];
        }
        stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        fwrite($socket, "EHLO flowfi.local\r\n");
        $read();
    }
    if ($username !== '') {
        fwrite($socket, "AUTH LOGIN\r\n");
        if (!$expect('334', $read())) { fclose($socket); return ['ok' => false, 'error' => 'AUTH LOGIN rejected: ' . $error]; }
        fwrite($socket, base64_encode($username) . "\r\n");
        if (!$expect('334', $read())) { fclose($socket); return ['ok' => false, 'error' => 'SMTP username rejected: ' . $error]; }
        fwrite($socket, base64_encode($password) . "\r\n");
        if (!$expect('235', $read())) { fclose($socket); return ['ok' => false, 'error' => 'SMTP auth failed: ' . $error]; }
    }
    fwrite($socket, 'MAIL FROM:<' . $fromAddress . ">\r\n");
    if (!$expect('250', $read())) { fclose($socket); return ['ok' => false, 'error' => 'MAIL FROM rejected: ' . $error]; }
    fwrite($socket, 'RCPT TO:<' . $to . ">\r\n");
    if (!$expect('250', $read())) { fclose($socket); return ['ok' => false, 'error' => 'RCPT TO rejected: ' . $error]; }
    fwrite($socket, "DATA\r\n");
    if (!$expect('354', $read())) { fclose($socket); return ['ok' => false, 'error' => 'DATA rejected: ' . $error]; }

    $fromHeader = flowfi_mail_encode_header($fromName) . ' <' . $fromAddress . '>';
    $message = 'From: ' . $fromHeader . "\r\n"
        . 'To: <' . $to . ">\r\n"
        . 'Subject: ' . $encodedSubject . "\r\n"
        . "MIME-Version: 1.0\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n"
        . 'Date: ' . date('r') . "\r\n"
        . "\r\n"
        . chunk_split($encodedBody, 76, "\r\n")
        . "\r\n.\r\n";
    fwrite($socket, $message);
    if (!$expect('250', $read())) { fclose($socket); return ['ok' => false, 'error' => 'Message rejected: ' . $error]; }
    fwrite($socket, "QUIT\r\n");
    fclose($socket);
    return ['ok' => true, 'error' => ''];
}

/**
 * Flushes pending mail. Returns [sent, failed].
 */
function flowfi_mail_flush(PDO $db, int $limit = 25): array
{
    $sent = 0;
    $failed = 0;
    $rows = $db->query(
        "SELECT id, business_id, recipient, subject, body FROM email_queue
         WHERE status = 'pending' AND attempts < 5
         ORDER BY id ASC LIMIT " . (int)$limit
    )->fetchAll();
    foreach ($rows as $row) {
        flowfi_set_runtime_business_id(
            $row['business_id'] === null ? null : (int)$row['business_id']
        );
        $effective = flowfi_mail_effective_recipient((string)$row['recipient']);
        if ($effective === null) {
            $db->prepare("UPDATE email_queue SET status = 'failed', last_error = 'recipient not in MAIL_ALLOWED_RECIPIENTS' WHERE id = ?")
               ->execute([(int)$row['id']]);
            $failed++;
            continue;
        }
        $result = flowfi_mail_deliver($effective, (string)$row['subject'], (string)$row['body']);
        if ($result['ok']) {
            $db->prepare("UPDATE email_queue SET status = 'sent', sent_at = UTC_TIMESTAMP(), attempts = attempts + 1 WHERE id = ?")
               ->execute([(int)$row['id']]);
            $sent++;
        } else {
            $db->prepare("UPDATE email_queue SET last_error = ?,
                          status = IF(attempts + 1 >= 5, 'failed', 'pending'), attempts = attempts + 1
                          WHERE id = ?")
               ->execute([substr($result['error'], 0, 255), (int)$row['id']]);
            $failed++;
        }
    }
    return [$sent, $failed];
}

function flowfi_mail_shell(string $title, string $intro, string $contentHtml): string
{
    $name = flowfi_h(flowfi_hotspot_name());
    return '<!doctype html><html><body style="margin:0;padding:24px;background:#f6f7fb;font-family:Segoe UI,Arial,sans-serif;color:#202034;">'
        . '<div style="max-width:560px;margin:0 auto;background:#fff;border:1px solid #e9e9f1;border-radius:14px;padding:28px;">'
        . '<p style="margin:0 0 6px;font-size:11px;letter-spacing:1.2px;color:#6a5ae0;font-weight:700;">' . $name . '</p>'
        . '<h1 style="margin:0 0 14px;font-size:22px;line-height:1.25;">' . flowfi_h($title) . '</h1>'
        . '<p style="margin:0 0 16px;font-size:14px;line-height:1.7;color:#55556c;">' . flowfi_h($intro) . '</p>'
        . $contentHtml
        . '<p style="margin:22px 0 0;font-size:11px;color:#9493a2;">This message was sent by ' . $name . ' about your guest WiFi purchase.</p>'
        . '</div></body></html>';
}

function flowfi_mail_receipt_html(array $order, array $package): string
{
    $ref = flowfi_h((string)$order['reference']);
    $plan = flowfi_h((string)$package['name']);
    $amount = flowfi_h(flowfi_format_kobo((int)$order['amount_kobo']));
    $duration = flowfi_h(flowfi_duration_label((int)$package['duration_minutes']));
    $gateway = flowfi_gateway_label((string)$order['gateway'], 'yes');
    $paidAt = flowfi_h((string)($order['paid_at'] ?? gmdate('Y-m-d H:i:s')));
    $rows = [
        'Reference' => $ref,
        'Plan' => $plan,
        'Amount' => $amount,
        'Duration' => $duration,
        'Paid with' => $gateway,
        'Paid at (UTC)' => $paidAt,
    ];
    $html = '<table style="width:100%;border-collapse:collapse;font-size:13px;">';
    foreach ($rows as $label => $value) {
        $html .= '<tr><td style="padding:8px 0;border-top:1px solid #f0f0f5;color:#737387;">' . flowfi_h($label)
            . '</td><td style="padding:8px 0;border-top:1px solid #f0f0f5;text-align:right;font-weight:600;">' . $value . '</td></tr>';
    }
    $html .= '</table>';
    $html .= '<p style="margin:16px 0 0;font-size:12px;line-height:1.7;color:#737387;">Keep this reference for support. If your device is already on the guest network, it will be activated shortly. Otherwise, reconnect to the WiFi network and open the plans page.</p>';
    return $html;
}

function flowfi_mail_receipt_queue(PDO $db, array $order, array $package): void
{
    try {
        $body = flowfi_mail_shell(
            'Payment received — ' . (string)$package['name'],
            'Thank you for your payment. Here are the details of your WiFi plan.',
            flowfi_mail_receipt_html($order, $package)
        );
        flowfi_mail_queue($db, 'receipt', (string)$order['buyer_email'], 'Your ' . flowfi_hotspot_name() . ' receipt — ' . (string)$order['reference'], $body);
    } catch (Throwable $exception) {
        error_log('FlowFi receipt email queue failed: ' . $exception->getMessage());
    }
}
