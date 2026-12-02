<?php
declare(strict_types=1);

namespace App\Services\Providers;

use App\Support\Database;
use App\Support\WebhookTarget;

/**
 * Durable, signed merchant notifications for provider-rail settlement.
 *
 * Queued inside the settling transaction, so a crash after commit cannot lose
 * the notification and a rolled-back settlement cannot send one. Delivery is
 * separate: the cron worker retries with backoff and records the last error.
 */
final class MerchantOutbox
{
    private const MAX_ATTEMPTS = 8;

    /**
     * Queue one signed event. Call inside the caller's transaction.
     *
     * @param array<string,mixed> $invoice
     * @param array<string,mixed> $extra
     * @return int|null outbox row id, or null when the merchant has no HTTPS endpoint
     */
    public static function queue(string $event, array $invoice, array $extra = []): ?int
    {
        $pdo = Database::connection();
        $userStmt = $pdo->prepare('SELECT id, webhook_secret, callback_url FROM users WHERE id = ? LIMIT 1');
        $userStmt->execute([(int) $invoice['user_id']]);
        $user = $userStmt->fetch();
        if (!is_array($user)) {
            return null;
        }

        $target = trim((string) ($invoice['callback_url'] ?: ($user['callback_url'] ?? '')));
        if ($target === '' || WebhookTarget::isValid($target) === false) {
            // Still record the event so the merchant can see it in the dashboard.
            $target = '';
        }

        $body = [
            'event'      => $event,
            'invoice_id' => (string) $invoice['invoice_id'],
            'order_id'   => (string) ($invoice['order_id'] ?? ''),
            'status'     => (string) $invoice['status'],
            'rail'       => (string) ($invoice['rail'] ?? ProviderPayments::RAIL_NOWPAYMENTS),
            'amount'     => (string) $invoice['fiat_amount'],
            'currency'   => (string) $invoice['fiat_currency'],
            'metadata'   => self::metadata($invoice),
            'timestamp'  => time(),
        ] + $extra;

        $payload = json_encode($body, JSON_UNESCAPED_SLASHES);
        $payload = is_string($payload) ? $payload : '{}';
        $signature = $target !== ''
            ? hash_hmac('sha256', $payload, (string) ($user['webhook_secret'] ?? ''))
            : null;

        $ins = $pdo->prepare(
            'INSERT INTO merchant_outbox (user_id, invoice_id, event, target_url, payload, signature, status, attempts, next_attempt_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)'
        );
        $ins->execute([
            (int) $invoice['user_id'],
            (int) $invoice['id'],
            $event,
            $target !== '' ? $target : null,
            $payload,
            $signature,
            $target !== '' ? 'queued' : 'failed',
            $target !== '' ? bp_now() : null,
            bp_now(),
            bp_now(),
        ]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * Deliver due rows. Returns [delivered, failed].
     *
     * @return array{delivered:int,failed:int}
     */
    public static function flush(int $limit = 20): array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            "SELECT * FROM merchant_outbox
              WHERE status = 'queued' AND (next_attempt_at IS NULL OR next_attempt_at <= ?)
              ORDER BY id ASC LIMIT " . max(1, $limit)
        );
        $stmt->execute([bp_now()]);

        $delivered = 0;
        $failed = 0;
        foreach ($stmt->fetchAll() as $row) {
            [$ok, $error] = self::deliver($row);
            $attempts = (int) $row['attempts'] + 1;
            if ($ok) {
                $pdo->prepare("UPDATE merchant_outbox SET status = 'delivered', attempts = ?, last_error = NULL, updated_at = ? WHERE id = ?")
                    ->execute([$attempts, bp_now(), (int) $row['id']]);
                $delivered++;
                continue;
            }
            $failed++;
            $giveUp = $attempts >= self::MAX_ATTEMPTS;
            $backoff = min(3600, 60 * (2 ** min(6, $attempts)));
            $pdo->prepare(
                "UPDATE merchant_outbox SET status = ?, attempts = ?, last_error = ?, next_attempt_at = ?, updated_at = ? WHERE id = ?"
            )->execute([
                $giveUp ? 'failed' : 'queued',
                $attempts,
                mb_substr($error, 0, 500),
                $giveUp ? null : bp_now($backoff),
                bp_now(),
                (int) $row['id'],
            ]);
        }

        return ['delivered' => $delivered, 'failed' => $failed];
    }

    /**
     * @param array<string,mixed> $row
     * @return array{0:bool,1:string}
     */
    private static function deliver(array $row): array
    {
        $url = (string) ($row['target_url'] ?? '');
        if ($url === '') {
            return [false, 'No HTTPS merchant endpoint configured.'];
        }
        $resolution = WebhookTarget::curlResolution($url);
        if ($resolution === null) {
            return [false, 'Refused a non-public or non-HTTPS destination.'];
        }
        if (!function_exists('curl_init')) {
            return [false, 'cURL is unavailable on this server.'];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return [false, 'Could not start the delivery request.'];
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => (string) $row['payload'],
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'X-BlockPayne-Event: ' . (string) $row['event'],
                'X-BlockPayne-Signature: ' . (string) ($row['signature'] ?? ''),
                'X-BlockPayne-Delivery: ' . (int) $row['id'],
                'User-Agent: BlockPayne-Outbox/' . BP_VERSION,
            ],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
        ];
        if ($resolution !== '') {
            $options[CURLOPT_RESOLVE] = [$resolution];
        }
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $options);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return [false, $error !== '' ? $error : 'No response from the merchant endpoint.'];
        }
        if ($status < 200 || $status >= 300) {
            return [false, 'Merchant endpoint returned HTTP ' . $status . '.'];
        }
        return [true, ''];
    }

    /** @return list<array<string,mixed>> */
    public static function recentForMerchant(int $userId, int $limit = 20): array
    {
        try {
            $stmt = Database::connection()->prepare(
                'SELECT id, event, invoice_id, status, attempts, last_error, created_at, updated_at
                   FROM merchant_outbox WHERE user_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit)
            );
            $stmt->execute([$userId]);
            $out = [];
            foreach ($stmt->fetchAll() as $row) {
                $out[] = [
                    'id'          => (int) $row['id'],
                    'event'       => (string) $row['event'],
                    'invoice_id'  => (int) ($row['invoice_id'] ?? 0),
                    'status'      => (string) $row['status'],
                    'attempts'    => (int) $row['attempts'],
                    'last_error'  => (string) ($row['last_error'] ?? ''),
                    'created_at'  => (string) $row['created_at'],
                ];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array{queued:int,failed:int,delivered:int} */
    public static function health(): array
    {
        try {
            $pdo = Database::connection();
            $out = ['queued' => 0, 'failed' => 0, 'delivered' => 0];
            $stmt = $pdo->query('SELECT status, COUNT(*) AS total FROM merchant_outbox GROUP BY status');
            if ($stmt) {
                foreach ($stmt->fetchAll() as $row) {
                    $key = (string) $row['status'];
                    if (isset($out[$key])) {
                        $out[$key] = (int) $row['total'];
                    }
                }
            }
            return $out;
        } catch (\Throwable) {
            return ['queued' => 0, 'failed' => 0, 'delivered' => 0];
        }
    }

    /** @return array<string,mixed>|null */
    private static function metadata(array $invoice): ?array
    {
        $raw = (string) ($invoice['metadata'] ?? '');
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}
