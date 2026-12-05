<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\DynamicBrand;
use App\Support\Settings;

/**
 * Security & Transactional Email Notification Queue & Dispatcher.
 */
final class NotificationService
{
    /** @var null|callable(string,string,string):bool Test-only transport override. */
    private static $immediateTransport = null;

    public static function setImmediateTransport(?callable $transport): void
    {
        self::$immediateTransport = $transport;
    }

    /**
     * OTP must be delivered immediately, never queued to cron or logged with its code.
     * Returns false when mail() fails: verification must fail closed.
     */
    public static function sendImmediate(string $to, string $subject, string $body, ?string $fromOverride = null): bool
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to . $subject)) {
            return false;
        }
        $from = trim($fromOverride ?? Settings::get('mail_from_address', ''));
        if (!filter_var($from, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $from)) {
            return false;
        }
        if (self::$immediateTransport !== null) {
            return (bool) (self::$immediateTransport)($to, $subject, $body);
        }
        if (!filter_var($from, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $from)) {
            return false;
        }
        $name = trim(preg_replace('/[\r\n<>]/', '', Settings::get('mail_from_name', 'BlockPayne Security')) ?? 'BlockPayne Security');
        $htmlBody = self::renderCryptoEmailTemplate($subject, $body);
        $headers = "From: {$name} <{$from}>\r\n"
            . "Reply-To: {$from}\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "X-Mailer: BlockPayne/" . BP_VERSION . "\r\n";
        return function_exists('mail') && @mail($to, $subject, $htmlBody, $headers);
    }

    /**
     * Renders a message within a luxury responsive Cryptocurrency email template.
     */
    public static function renderCryptoEmailTemplate(string $subject, string $body): string
    {
        $siteTitle = trim((string) Settings::get('site_title', 'BlockPayne'));
        if ($siteTitle === '') {
            $siteTitle = 'BlockPayne';
        }
        $accent = DynamicBrand::accentColor();
        $safeTitle = htmlspecialchars($siteTitle, ENT_QUOTES, 'UTF-8');
        $safeSubject = htmlspecialchars($subject, ENT_QUOTES, 'UTF-8');

        // Resolve logo URL (custom logo or seeded logo asset)
        $logoUrl = '';
        $customLogo = trim((string) Settings::get('custom_logo_url', ''));
        if ($customLogo !== '') {
            $logoUrl = preg_match('#^https?://#i', $customLogo)
                ? $customLogo
                : (function_exists('bp_abs_url') ? bp_abs_url(ltrim($customLogo, '/')) : $customLogo);
        } else {
            $seeded = defined('BP_PUBLIC') ? BP_PUBLIC . '/assets/logo.png' : dirname(__DIR__, 2) . '/public/assets/logo.png';
            if (file_exists($seeded) && function_exists('bp_abs_url')) {
                $logoUrl = bp_abs_url('assets/logo.png');
            }
        }

        $letter = htmlspecialchars(DynamicBrand::firstLetter($siteTitle), ENT_QUOTES, 'UTF-8');
        if ($logoUrl !== '') {
            $safeLogoUrl = htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8');
            $logoHtml = "<img src=\"{$safeLogoUrl}\" alt=\"{$safeTitle}\" style=\"max-height:38px;height:auto;max-width:200px;display:block;border:0;outline:none;\">";
        } else {
            $logoHtml = "
                <table role=\"presentation\" border=\"0\" cellpadding=\"0\" cellspacing=\"0\">
                    <tr>
                        <td style=\"vertical-align:middle;padding-right:12px;\">
                            <div style=\"width:38px;height:38px;border-radius:12px;background:linear-gradient(135deg,{$accent} 0%,#06b6d4 100%);color:#ffffff;font-size:18px;font-weight:900;text-align:center;line-height:38px;box-shadow:0 4px 12px rgba(0,0,0,0.3);\">{$letter}</div>
                        </td>
                        <td style=\"vertical-align:middle;\">
                            <span style=\"font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;font-size:20px;font-weight:800;letter-spacing:-0.4px;color:#f8fafc;\">{$safeTitle}</span>
                        </td>
                    </tr>
                </table>";
        }

        // Format message content
        $contentHtml = '';
        if (preg_match('/<[a-z][\s\S]*>/i', $body)) {
            $contentHtml = $body;
        } else {
            $paragraphs = preg_split('/\n{2,}/', trim($body));
            foreach ($paragraphs as $para) {
                $escaped = htmlspecialchars($para, ENT_QUOTES, 'UTF-8');
                // Detect 6-digit OTP code in text and highlight it in a luxury crypto badge
                if (preg_match('/(code[:\s]+)([0-9]{6})/i', $escaped, $m) || preg_match('/\b([0-9]{6})\b/', $escaped, $m)) {
                    $code = isset($m[2]) ? $m[2] : $m[0];
                    $highlightBox = "
                        <div style=\"margin:24px 0;padding:20px;border-radius:14px;background:rgba(16,185,129,0.06);border:1px solid rgba(16,185,129,0.3);text-align:center;\">
                            <div style=\"font-size:11px;font-weight:700;color:#10b981;letter-spacing:1px;text-transform:uppercase;margin-bottom:8px;\">Single-Use Verification Code</div>
                            <div style=\"font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:32px;font-weight:900;letter-spacing:6px;color:#f8fafc;\">{$code}</div>
                            <div style=\"font-size:12px;color:#64748b;margin-top:6px;\">Valid for 5 minutes. Never disclose this code.</div>
                        </div>";
                    $escaped = str_replace($m[0], $highlightBox, $escaped);
                }
                $contentHtml .= "<p style=\"margin:0 0 16px 0;line-height:1.7;\">" . nl2br($escaped) . "</p>";
            }
        }

        return "
<!DOCTYPE html>
<html lang=\"en\">
<head>
    <meta charset=\"UTF-8\">
    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">
    <title>{$safeSubject}</title>
</head>
<body style=\"margin:0;padding:0;background-color:#070b14;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased;color:#e2e8f0;\">
    <table role=\"presentation\" border=\"0\" cellpadding=\"0\" cellspacing=\"0\" width=\"100%\" style=\"background-color:#070b14;padding:40px 16px;\">
        <tr>
            <td align=\"center\">
                <table role=\"presentation\" border=\"0\" cellpadding=\"0\" cellspacing=\"0\" width=\"100%\" style=\"max-width:600px;background-color:#0f172a;border-radius:24px;border:1px solid #1e293b;overflow:hidden;box-shadow:0 20px 40px -15px rgba(0,0,0,0.5);\">
                    <!-- Top Glowing Accent Bar -->
                    <tr>
                        <td height=\"3\" style=\"background:linear-gradient(90deg,{$accent} 0%,#06b6d4 50%,#6366f1 100%);font-size:0;line-height:0;\">&nbsp;</td>
                    </tr>
                    <!-- Header with Logo and Verified Badge -->
                    <tr>
                        <td style=\"padding:32px 36px 24px;border-bottom:1px solid #1e293b;\">
                            <table role=\"presentation\" border=\"0\" cellpadding=\"0\" cellspacing=\"0\" width=\"100%\">
                                <tr>
                                    <td align=\"left\" style=\"vertical-align:middle;\">
                                        {$logoHtml}
                                    </td>
                                    <td align=\"right\" style=\"vertical-align:middle;\">
                                        <span style=\"display:inline-block;padding:5px 12px;border-radius:9999px;background:rgba(16,185,129,0.12);border:1px solid rgba(16,185,129,0.3);color:#34d399;font-size:11px;font-weight:700;letter-spacing:0.5px;text-transform:uppercase;\">Verified Gateway</span>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <!-- Email Content Area -->
                    <tr>
                        <td style=\"padding:36px;font-size:15px;line-height:1.7;color:#cbd5e1;\">
                            {$contentHtml}
                        </td>
                    </tr>
                    <!-- Cryptographic Security Callout -->
                    <tr>
                        <td style=\"padding:0 36px 32px;\">
                            <div style=\"padding:14px 18px;border-radius:14px;background:#090d16;border:1px solid #1e293b;\">
                                <table role=\"presentation\" border=\"0\" cellpadding=\"0\" cellspacing=\"0\" width=\"100%\">
                                    <tr>
                                        <td width=\"26\" style=\"vertical-align:middle;font-size:16px;\">&#128274;</td>
                                        <td style=\"vertical-align:middle;padding-left:10px;font-size:12px;color:#94a3b8;font-weight:500;\">
                                            256-Bit Cryptographically Signed &amp; Verified Delivery
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </td>
                    </tr>
                    <!-- Footer with Supported Networks -->
                    <tr>
                        <td style=\"padding:24px 36px 36px;border-top:1px solid #1e293b;background-color:#0b1120;text-align:center;\">
                            <div style=\"font-size:11px;font-weight:700;color:#64748b;letter-spacing:1px;text-transform:uppercase;margin-bottom:12px;\">
                                BTC &bull; ETH &bull; USDT &bull; LTC &bull; BCH &bull; SOL
                            </div>
                            <div style=\"font-size:12px;color:#64748b;line-height:1.6;margin-bottom:8px;\">
                                &copy; " . date('Y') . " {$safeTitle}. Non-Custodial Cryptocurrency Gateway.
                            </div>
                            <div style=\"font-size:11px;color:#475569;\">
                                Never disclose your private keys, seed phrases, or master PIN to anyone.
                            </div>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>";
    }

    public static function queue(?int $userId, string $recipientEmail, string $subject, string $body, string $eventType = 'security'): void
    {
        $email = trim($recipientEmail);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        try {
            $pdo = Database::connection();
            $stmt = $pdo->prepare(
                'INSERT INTO notification_logs (user_id, recipient_email, subject, body, event_type, status, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$userId, $email, $subject, $body, $eventType, 'queued', bp_now()]);
        } catch (\Throwable) {
            // Never crash primary transaction or auth flow on notification logging failure
        }
    }

    public static function notifyUser(array $user, string $subject, string $body, string $eventType = 'security'): void
    {
        if (empty($user['enable_login_notifications']) && $eventType === 'security') {
            return;
        }
        self::queue(
            isset($user['id']) ? (int) $user['id'] : null,
            (string) ($user['email'] ?? ''),
            $subject,
            $body,
            $eventType
        );
    }

    public static function notifyAdmins(string $subject, string $body, string $eventType = 'admin_alert'): void
    {
        try {
            $pdo = Database::connection();
            $customEmail = trim(Settings::get('admin_alert_email', ''));
            if ($customEmail !== '' && filter_var($customEmail, FILTER_VALIDATE_EMAIL)) {
                self::queue(null, $customEmail, $subject, $body, $eventType);
                return;
            }
            $admins = $pdo->query("SELECT id, email, enable_login_notifications FROM users WHERE role = 'admin' AND status = 'active'")->fetchAll();
            foreach ($admins as $admin) {
                if (!empty($admin['enable_login_notifications'])) {
                    self::queue((int) $admin['id'], (string) $admin['email'], $subject, $body, $eventType);
                }
            }
        } catch (\Throwable) {
            // Ignore when DB not migrated
        }
    }

    /**
     * Flush queued notifications via PHP mail() when running under cron.
     */
    public static function processQueue(int $limit = 25): int
    {
        $sentCount = 0;
        try {
            $pdo = Database::connection();
            $stmt = $pdo->prepare("SELECT * FROM notification_logs WHERE status = 'queued' ORDER BY id ASC LIMIT " . max(1, $limit));
            $stmt->execute();
            $rows = $stmt->fetchAll();

            $fromEmail = Settings::get('mail_from_address', '');
            $fromName = trim(preg_replace('/[\r\n<>]/', '', Settings::get('mail_from_name', 'BlockPayne')) ?? 'BlockPayne');
            if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $fromEmail)) {
                return 0; // no spoofable request Host fallback for queued mail
            }
            $headers = "From: {$fromName} <{$fromEmail}>\r\n"
                . "Reply-To: {$fromEmail}\r\n"
                . "MIME-Version: 1.0\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\n"
                . "X-Mailer: BlockPayne/" . BP_VERSION . "\r\n";

            $upd = $pdo->prepare('UPDATE notification_logs SET status = ? WHERE id = ?');
            foreach ($rows as $row) {
                $htmlBody = self::renderCryptoEmailTemplate((string) $row['subject'], (string) $row['body']);
                $ok = function_exists('mail')
                    ? @mail((string) $row['recipient_email'], (string) $row['subject'], $htmlBody, $headers)
                    : false;
                $upd->execute([$ok ? 'sent' : 'failed', (int) $row['id']]);
                if ($ok) {
                    $sentCount++;
                }
            }
        } catch (\Throwable) {
            return $sentCount;
        }
        return $sentCount;
    }
}
