<?php
/**
 * License Manager — Customer Email OTP Authentication.
 *
 * Customers sign in using only the email address associated with their licence
 * or pending licence request. A 6-digit one-time verification code (OTP) is
 * emailed to complete sign-in — customers never need to remember or type their
 * licence key to access their dashboard and retrieve their keys.
 *
 * Security properties:
 *   - Cryptographically random 6-digit OTP (`random_int(100000, 999999)`).
 *   - Stored strictly as an HMAC-SHA256 digest keyed with `lm_app_secret()` —
 *     the plaintext OTP is never persisted in sessions or on disk.
 *   - 10-minute TTL, 5-attempt cap per code, 60-second resend cooldown, and
 *     sliding-window rate limits per IP and per email address.
 *   - Constant-time verification (`hash_equals`) and session ID rotation on
 *     successful verification (`lm_session_start(true)`).
 *
 * PHP 7.4 compatible.
 *
 * @package LicenseManager
 */

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/lm_config.php';
require_once __DIR__ . '/mailer.php';

if (!defined('LM_USER_OTP_TTL')) {
    define('LM_USER_OTP_TTL', 600); // 10 minutes
}
if (!defined('LM_USER_OTP_MAX_ATTEMPTS')) {
    define('LM_USER_OTP_MAX_ATTEMPTS', 5);
}
if (!defined('LM_USER_OTP_RESEND_COOLDOWN')) {
    define('LM_USER_OTP_RESEND_COOLDOWN', 60); // 60 seconds
}

if (!function_exists('lm_user_normalize_email')) {
    /**
     * Canonicalize an email address for comparisons and rate-limit buckets.
     *
     * @param string $email
     * @return string
     */
    function lm_user_normalize_email($email)
    {
        return strtolower(trim((string) $email));
    }
}

if (!function_exists('lm_user_otp_hash')) {
    /**
     * Compute a keyed HMAC-SHA256 digest of an email + OTP pair.
     *
     * @param string $email
     * @param string $code
     * @return string
     */
    function lm_user_otp_hash($email, $code)
    {
        $norm = lm_user_normalize_email($email);
        $secret = function_exists('lm_app_secret') ? lm_app_secret() : sha1(__FILE__);
        return hash_hmac('sha256', $norm . '|' . trim((string) $code), $secret);
    }
}

if (!function_exists('lm_user_otp_generate')) {
    /**
     * Generate a cryptographically secure 6-digit OTP (100000–999999).
     *
     * @return string
     */
    function lm_user_otp_generate()
    {
        try {
            return (string) random_int(100000, 999999);
        } catch (Exception $e) {
            return (string) mt_rand(100000, 999999);
        }
    }
}

if (!function_exists('lm_user_find_account')) {
    /**
     * Locate a customer's registered email across `licenses` and `license_requests`.
     *
     * @param PDO    $pdo
     * @param string $email
     * @return array{found:bool,email:string,license_id:int}
     */
    function lm_user_find_account(PDO $pdo, $email)
    {
        $norm = lm_user_normalize_email($email);
        if ($norm === '' || !filter_var($norm, FILTER_VALIDATE_EMAIL)) {
            return array('found' => false, 'email' => '', 'license_id' => 0);
        }

        $stmt = $pdo->prepare(
            'SELECT id, customer_email FROM licenses WHERE LOWER(TRIM(customer_email)) = ? ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute(array($norm));
        $license = $stmt->fetch(PDO::FETCH_ASSOC);

        if (is_array($license) && !empty($license['customer_email'])) {
            return array(
                'found' => true,
                'email' => trim((string) $license['customer_email']),
                'license_id' => (int) ($license['id'] ?? 0),
            );
        }

        $stmt = $pdo->prepare(
            'SELECT id, customer_email FROM license_requests WHERE LOWER(TRIM(customer_email)) = ? ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute(array($norm));
        $req = $stmt->fetch(PDO::FETCH_ASSOC);

        if (is_array($req) && !empty($req['customer_email'])) {
            return array(
                'found' => true,
                'email' => trim((string) $req['customer_email']),
                'license_id' => 0,
            );
        }

        return array('found' => false, 'email' => '', 'license_id' => 0);
    }
}

if (!function_exists('lm_user_send_otp_email')) {
    /**
     * Send the 6-digit login verification code to the customer's email.
     *
     * @param string $toEmail
     * @param string $otpCode
     * @param int    $ttlMinutes
     * @return array{ok:bool,error:string}
     */
    function lm_user_send_otp_email($toEmail, $otpCode, $ttlMinutes = 10)
    {
        $siteName = function_exists('lm_site_name') ? lm_site_name() : 'License Manager';
        $safeSite = htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');
        $safeCode = htmlspecialchars((string) $otpCode, ENT_QUOTES, 'UTF-8');
        $safeEmail = htmlspecialchars((string) $toEmail, ENT_QUOTES, 'UTF-8');
        $ttlMinutes = max(1, (int) $ttlMinutes);

        $subject = $otpCode . ' is your ' . $siteName . ' sign-in code';

        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1.0">'
            . '<title>Your sign-in verification code</title></head>'
            . '<body style="margin:0;padding:24px 12px;background:#f4f6fb;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:520px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:16px;overflow:hidden;">'
            . '<tr><td style="padding:32px 28px 24px;">'
            . '<div style="font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#4f46e5;margin-bottom:8px;">' . $safeSite . '</div>'
            . '<h1 style="margin:0 0 12px;font-size:22px;line-height:1.3;color:#0f172a;">Sign-in verification code</h1>'
            . '<p style="margin:0 0 22px;font-size:15px;line-height:1.6;color:#475569;">Enter the 6-digit code below to sign in to your account for <strong>' . $safeEmail . '</strong> and view your licence keys:</p>'
            . '<div style="margin:0 0 22px;padding:18px 16px;background:#f5f7ff;border:1px dashed #a5b4fc;border-radius:12px;text-align:center;">'
            . '<span style="font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:32px;font-weight:800;letter-spacing:8px;color:#1e1b4b;">' . $safeCode . '</span>'
            . '</div>'
            . '<p style="margin:0 0 10px;font-size:13.5px;line-height:1.6;color:#64748b;">This code expires in <strong>' . $ttlMinutes . ' minutes</strong> and can only be used once.</p>'
            . '<p style="margin:0;font-size:13px;line-height:1.6;color:#94a3b8;">If you did not request this code, you can safely ignore this email — nobody can access your account without it.</p>'
            . '</td></tr>'
            . '<tr><td style="padding:16px 28px;background:#f8fafc;border-top:1px solid #e2e8f0;font-size:12px;color:#94a3b8;text-align:center;">'
            . '&copy; ' . gmdate('Y') . ' ' . $safeSite . '. All rights reserved.'
            . '</td></tr></table></body></html>';

        $altText = $siteName . " — Sign-in verification code\n\n"
            . "Your 6-digit verification code is: " . $otpCode . "\n\n"
            . "This code expires in " . $ttlMinutes . " minutes.\n"
            . "If you did not request this code, you can safely ignore this email.";

        if (isset($GLOBALS['lm_user_otp_mail_transport']) && is_callable($GLOBALS['lm_user_otp_mail_transport'])) {
            return call_user_func($GLOBALS['lm_user_otp_mail_transport'], $toEmail, $subject, $html, $altText, $otpCode);
        }

        $sent = lm_send_mail($toEmail, $subject, $html, $altText);
        return array(
            'ok' => !empty($sent['ok']),
            'error' => isset($sent['error']) ? (string) $sent['error'] : '',
        );
    }
}

if (!function_exists('lm_user_active_otp_challenge')) {
    /**
     * Return active OTP challenge state from the session, or null when absent/expired.
     *
     * @param int|null $nowOverride Optional timestamp for testing.
     * @return array{email:string,normalized_email:string,expires_in:int,cooldown:int,attempts:int,max_attempts:int}|null
     */
    function lm_user_active_otp_challenge($nowOverride = null)
    {
        if (empty($_SESSION['lm_user_otp']) || !is_array($_SESSION['lm_user_otp'])) {
            return null;
        }

        $now = $nowOverride !== null ? (int) $nowOverride : time();
        $state = $_SESSION['lm_user_otp'];
        $expiresAt = (int) ($state['expires_at'] ?? 0);
        $sentAt = (int) ($state['sent_at'] ?? 0);

        if ($expiresAt <= $now || empty($state['email']) || empty($state['code_hash'])) {
            unset($_SESSION['lm_user_otp']);
            return null;
        }

        $cooldownRemaining = max(0, ($sentAt + LM_USER_OTP_RESEND_COOLDOWN) - $now);

        return array(
            'email' => (string) $state['email'],
            'normalized_email' => (string) ($state['normalized_email'] ?? lm_user_normalize_email($state['email'])),
            'expires_in' => max(0, $expiresAt - $now),
            'cooldown' => $cooldownRemaining,
            'attempts' => (int) ($state['attempts'] ?? 0),
            'max_attempts' => (int) ($state['max_attempts'] ?? LM_USER_OTP_MAX_ATTEMPTS),
        );
    }
}

if (!function_exists('lm_user_request_otp')) {
    /**
     * Validate a customer email, enforce rate limits, and email a 6-digit OTP.
     *
     * @param PDO      $pdo
     * @param string   $rawEmail
     * @param bool     $isResend
     * @param int|null $nowOverride
     * @return array{ok:bool,error:string,message:string,email:string,cooldown:int}
     */
    function lm_user_request_otp(PDO $pdo, $rawEmail, $isResend = false, $nowOverride = null)
    {
        $now = $nowOverride !== null ? (int) $nowOverride : time();
        $emailInput = trim((string) $rawEmail);
        $norm = lm_user_normalize_email($emailInput);

        if ($norm === '' || strlen($emailInput) > 254 || !filter_var($norm, FILTER_VALIDATE_EMAIL)) {
            return array(
                'ok' => false,
                'error' => 'Enter a valid email address.',
                'message' => '',
                'email' => $emailInput,
                'cooldown' => 0,
            );
        }

        // Prevent rapid resend clicks from invalidating an OTP still in transit.
        $existing = lm_user_active_otp_challenge($now);
        if ($existing !== null && $existing['normalized_email'] === $norm && $existing['cooldown'] > 0) {
            return array(
                'ok' => false,
                'error' => 'A verification code was just sent. Please check your inbox or wait '
                    . $existing['cooldown'] . 's before requesting another code.',
                'message' => '',
                'email' => $existing['email'],
                'cooldown' => $existing['cooldown'],
            );
        }

        $ipThrottle = lm_rate_limit(lm_rate_limit_ip('user-otp-send'), 10, 900, true);
        if (!$ipThrottle['allowed']) {
            return array(
                'ok' => false,
                'error' => 'Too many sign-in attempts from this network. Please wait a few minutes and try again.',
                'message' => '',
                'email' => $emailInput,
                'cooldown' => 0,
            );
        }

        $emailThrottle = lm_rate_limit('user-otp-addr|' . $norm, 5, 900, true);
        if (!$emailThrottle['allowed']) {
            return array(
                'ok' => false,
                'error' => 'Too many verification codes were requested for this email. Please wait a few minutes and try again.',
                'message' => '',
                'email' => $emailInput,
                'cooldown' => 0,
            );
        }

        try {
            $account = lm_user_find_account($pdo, $norm);
        } catch (PDOException $e) {
            return array(
                'ok' => false,
                'error' => 'The database is not answering right now. Please try again in a moment.',
                'message' => '',
                'email' => $emailInput,
                'cooldown' => 0,
            );
        }

        if (empty($account['found'])) {
            return array(
                'ok' => false,
                'error' => 'No licence or pending request was found for that email address. Check the email you used when ordering, or request a new licence below.',
                'message' => '',
                'email' => $emailInput,
                'cooldown' => 0,
            );
        }

        $otpCode = lm_user_otp_generate();
        $ttlMinutes = (int) round(LM_USER_OTP_TTL / 60);
        $mailResult = lm_user_send_otp_email($account['email'], $otpCode, $ttlMinutes);

        if (empty($mailResult['ok'])) {
            if (function_exists('lm_log')) {
                lm_log('mail', 'Customer OTP send failed for ' . $account['email'] . ': ' . ($mailResult['error'] ?? 'unknown'));
            }
            return array(
                'ok' => false,
                'error' => 'We could not send the verification email right now. Please try again in a moment or contact support.',
                'message' => '',
                'email' => $account['email'],
                'cooldown' => 0,
            );
        }

        $_SESSION['lm_user_otp'] = array(
            'email' => $account['email'],
            'normalized_email' => lm_user_normalize_email($account['email']),
            'license_id' => (int) $account['license_id'],
            'code_hash' => lm_user_otp_hash($account['email'], $otpCode),
            'sent_at' => $now,
            'expires_at' => $now + LM_USER_OTP_TTL,
            'attempts' => 0,
            'max_attempts' => LM_USER_OTP_MAX_ATTEMPTS,
        );

        return array(
            'ok' => true,
            'error' => '',
            'message' => ($isResend ? 'A fresh 6-digit verification code was sent to ' : 'We sent a 6-digit verification code to ')
                . $account['email'] . '.',
            'email' => $account['email'],
            'cooldown' => LM_USER_OTP_RESEND_COOLDOWN,
        );
    }
}

if (!function_exists('lm_user_verify_otp')) {
    /**
     * Verify a submitted 6-digit OTP against the active session challenge and
     * establish the authenticated customer session on success.
     *
     * @param string   $submittedCode
     * @param int|null $nowOverride
     * @return array{ok:bool,error:string,expired:bool,email:string,license_id:int}
     */
    function lm_user_verify_otp($submittedCode, $nowOverride = null)
    {
        $now = $nowOverride !== null ? (int) $nowOverride : time();

        if (empty($_SESSION['lm_user_otp']) || !is_array($_SESSION['lm_user_otp'])) {
            return array(
                'ok' => false,
                'error' => 'Your sign-in session expired. Enter your email to get a new verification code.',
                'expired' => true,
                'email' => '',
                'license_id' => 0,
            );
        }

        $state = $_SESSION['lm_user_otp'];
        $email = (string) ($state['email'] ?? '');
        $norm = (string) ($state['normalized_email'] ?? lm_user_normalize_email($email));
        $expiresAt = (int) ($state['expires_at'] ?? 0);

        if ($email === '' || empty($state['code_hash']) || $expiresAt <= $now) {
            unset($_SESSION['lm_user_otp']);
            return array(
                'ok' => false,
                'error' => 'That verification code has expired. Request a new code below to sign in.',
                'expired' => true,
                'email' => $email,
                'license_id' => 0,
            );
        }

        $cleanCode = preg_replace('/[\s\-]+/', '', trim((string) $submittedCode));
        if (!preg_match('/^\d{6}$/', (string) $cleanCode)) {
            return array(
                'ok' => false,
                'error' => 'Enter the 6-digit numeric code from your email.',
                'expired' => false,
                'email' => $email,
                'license_id' => 0,
            );
        }

        $verifyBucket = lm_rate_limit_ip('user-otp-verify', $norm);
        $throttle = lm_rate_limit($verifyBucket, 12, 900, true);
        if (!$throttle['allowed']) {
            return array(
                'ok' => false,
                'error' => 'Too many verification attempts. Please wait a few minutes and try again.',
                'expired' => false,
                'email' => $email,
                'license_id' => 0,
            );
        }

        $expectedHash = (string) $state['code_hash'];
        $actualHash = lm_user_otp_hash($email, $cleanCode);

        if (!hash_equals($expectedHash, $actualHash)) {
            $attempts = ((int) ($state['attempts'] ?? 0)) + 1;
            $maxAttempts = max(1, (int) ($state['max_attempts'] ?? LM_USER_OTP_MAX_ATTEMPTS));
            $_SESSION['lm_user_otp']['attempts'] = $attempts;

            if ($attempts >= $maxAttempts) {
                unset($_SESSION['lm_user_otp']);
                return array(
                    'ok' => false,
                    'error' => 'Too many incorrect codes entered. Please request a fresh verification code.',
                    'expired' => true,
                    'email' => $email,
                    'license_id' => 0,
                );
            }

            $remaining = $maxAttempts - $attempts;
            return array(
                'ok' => false,
                'error' => 'Incorrect verification code. ' . $remaining . ' attempt' . ($remaining === 1 ? '' : 's') . ' remaining.',
                'expired' => false,
                'email' => $email,
                'license_id' => 0,
            );
        }

        $licenseId = (int) ($state['license_id'] ?? 0);
        unset($_SESSION['lm_user_otp']);
        lm_rate_limit_reset($verifyBucket);

        if (function_exists('lm_session_start')) {
            lm_session_start(true);
        }
        $_SESSION['user_email'] = $email;
        if ($licenseId > 0) {
            $_SESSION['user_license_id'] = $licenseId;
        } else {
            unset($_SESSION['user_license_id']);
        }

        return array(
            'ok' => true,
            'error' => '',
            'expired' => false,
            'email' => $email,
            'license_id' => $licenseId,
        );
    }
}
