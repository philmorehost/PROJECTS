<?php
/**
 * Unit & security test suite for Customer Email OTP authentication.
 *
 * Run: php LM/tests/user_otp_auth_test.php
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/../includes/user_auth.php';

$checks = 0;
$failures = 0;

function otp_check(string $name, bool $cond, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($cond) {
        echo "ok    {$name}\n";
    } else {
        $failures++;
        echo "FAIL  {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

/**
 * Lightweight PDO stub for customer lookup across `licenses` and `license_requests`.
 */
class LmOtpTestStmt
{
    private $sql;
    private $params = array();

    public function __construct(string $sql)
    {
        $this->sql = $sql;
    }

    public function execute($params = array()): bool
    {
        $this->params = is_array($params) ? array_values($params) : array();
        return true;
    }

    public function fetch($mode = null)
    {
        $needle = isset($this->params[0]) ? strtolower(trim((string) $this->params[0])) : '';
        if (stripos($this->sql, 'FROM licenses') !== false) {
            foreach (array_reverse($GLOBALS['lm_test_licenses']) as $row) {
                if (strtolower(trim((string) $row['customer_email'])) === $needle) {
                    return $row;
                }
            }
            return false;
        }
        if (stripos($this->sql, 'FROM license_requests') !== false) {
            foreach (array_reverse($GLOBALS['lm_test_requests']) as $row) {
                if (strtolower(trim((string) $row['customer_email'])) === $needle) {
                    return $row;
                }
            }
            return false;
        }
        return false;
    }
}

class LmOtpTestPdo extends PDO
{
    public function __construct()
    {
        // No database extension required.
    }

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = array())
    {
        return new LmOtpTestStmt((string) $query);
    }
}

$pdo = new LmOtpTestPdo();
$_SESSION = array();
$_SERVER['REMOTE_ADDR'] = '198.51.100.42';

$GLOBALS['lm_test_licenses'] = array(
    array('id' => 14, 'customer_email' => 'Buyer@DataGifting.com.ng', 'license_key' => 'LM-LOST-KEY-9988'),
);
$GLOBALS['lm_test_requests'] = array(
    array('id' => 7, 'customer_email' => 'pending@agency.ng', 'request_ref' => 'REQ-551100'),
);

$GLOBALS['lm_sent_otp_mails'] = array();
$GLOBALS['lm_user_otp_mail_transport'] = function ($to, $subject, $html, $altText, $otpCode) {
    $GLOBALS['lm_sent_otp_mails'][] = array(
        'to' => $to,
        'subject' => $subject,
        'html' => $html,
        'alt' => $altText,
        'code' => $otpCode,
    );
    return array('ok' => true, 'error' => '');
};

function reset_test_otp_buckets(): void
{
    foreach (array(
        lm_rate_limit_ip('user-otp-send'),
        'user-otp-addr|buyer@datagifting.com.ng',
        'user-otp-addr|pending@agency.ng',
        'user-otp-addr|stranger@unknown.example',
        lm_rate_limit_ip('user-otp-verify', 'buyer@datagifting.com.ng'),
        lm_rate_limit_ip('user-otp-verify', 'pending@agency.ng'),
    ) as $bucket) {
        lm_rate_limit_reset($bucket);
    }
}

reset_test_otp_buckets();

$t0 = 1796400000;

/* --------- 1. Account lookup & validation --------- */

$invalidRes = lm_user_request_otp($pdo, 'not-an-email', false, $t0);
otp_check('rejects malformed email address', $invalidRes['ok'] === false && empty($GLOBALS['lm_sent_otp_mails']));

$unknownRes = lm_user_request_otp($pdo, 'stranger@unknown.example', false, $t0);
otp_check('rejects unregistered email without sending OTP', $unknownRes['ok'] === false && empty($GLOBALS['lm_sent_otp_mails']) && empty($_SESSION['lm_user_otp']));

/* --------- 2. Case-insensitive email OTP generation & hashed storage --------- */

$reqRes = lm_user_request_otp($pdo, '  buyer@datagifting.com.ng ', false, $t0);
otp_check('accepts registered license holder email case-insensitively', $reqRes['ok'] === true, $reqRes['error']);
otp_check('preserves canonical customer_email on record', $reqRes['email'] === 'Buyer@DataGifting.com.ng');
otp_check('sends exactly 1 OTP email', count($GLOBALS['lm_sent_otp_mails']) === 1);

$sentMail = $GLOBALS['lm_sent_otp_mails'][0];
$sentCode = (string) $sentMail['code'];
otp_check('generated OTP is 6 digits (100000-999999)', preg_match('/^[1-9][0-9]{5}$/', $sentCode) === 1, $sentCode);
otp_check('OTP email HTML and plain-text include the 6-digit code', strpos($sentMail['html'], $sentCode) !== false && strpos($sentMail['alt'], $sentCode) !== false);
otp_check(
    'session stores HMAC digest and never stores plaintext OTP',
    !empty($_SESSION['lm_user_otp']['code_hash'])
        && $_SESSION['lm_user_otp']['code_hash'] !== $sentCode
        && strpos(json_encode($_SESSION['lm_user_otp']), $sentCode) === false
);

/* --------- 3. Resend cooldown & fresh code rotation --------- */

$earlyResend = lm_user_request_otp($pdo, 'buyer@datagifting.com.ng', true, $t0 + 15);
otp_check('enforces 60s resend cooldown', $earlyResend['ok'] === false && $earlyResend['cooldown'] === 45 && count($GLOBALS['lm_sent_otp_mails']) === 1);

$laterResend = lm_user_request_otp($pdo, 'buyer@datagifting.com.ng', true, $t0 + 65);
otp_check('allows resend after 60s cooldown', $laterResend['ok'] === true && count($GLOBALS['lm_sent_otp_mails']) === 2);
$secondCode = (string) $GLOBALS['lm_sent_otp_mails'][1]['code'];

if ($secondCode !== $sentCode) {
    $oldVerify = lm_user_verify_otp($sentCode, $t0 + 70);
    otp_check('previous OTP is invalidated once a new code is sent', $oldVerify['ok'] === false);
} else {
    otp_check('previous OTP check skipped on 1-in-900k identical random draw', true);
}

/* --------- 4. Verification: wrong attempts, formatting tolerance, sign-in --------- */

// Reset attempts cleanly for deterministic attempt-counter test
$_SESSION['lm_user_otp']['attempts'] = 0;
$wrongCode = ($secondCode === '123456') ? '654321' : '123456';
$badVerify = lm_user_verify_otp($wrongCode, $t0 + 75);
otp_check('rejects wrong 6-digit OTP and decrements remaining attempts', $badVerify['ok'] === false && strpos($badVerify['error'], '4 attempts remaining') !== false, $badVerify['error']);
otp_check('wrong OTP does not sign user in', empty($_SESSION['user_email']));

// Format with space/hyphen ("123 456") as users often paste
$formattedCode = substr($secondCode, 0, 3) . ' ' . substr($secondCode, 3, 3);
$goodVerify = lm_user_verify_otp($formattedCode, $t0 + 80);
otp_check('accepts valid OTP (even with pasted whitespace)', $goodVerify['ok'] === true, $goodVerify['error']);
otp_check('signs customer in with canonical email and license_id (no license key required)', ($_SESSION['user_email'] ?? '') === 'Buyer@DataGifting.com.ng' && ($_SESSION['user_license_id'] ?? 0) === 14);
otp_check('consumes and clears OTP challenge from session after sign-in', empty($_SESSION['lm_user_otp']));

/* --------- 5. Pending license_requests customer can also sign in via Email OTP --------- */

$_SESSION = array();
$pendingReq = lm_user_request_otp($pdo, 'PENDING@agency.ng', false, $t0 + 100);
otp_check('allows pending license_requests customer to request OTP by email', $pendingReq['ok'] === true, $pendingReq['error']);
$pendingCode = (string) end($GLOBALS['lm_sent_otp_mails'])['code'];
$pendingVerify = lm_user_verify_otp($pendingCode, $t0 + 110);
otp_check('pending request customer completes OTP sign-in cleanly', $pendingVerify['ok'] === true && ($_SESSION['user_email'] ?? '') === 'pending@agency.ng' && !isset($_SESSION['user_license_id']));

/* --------- 6. Expiry & brute-force lockout (5 wrong tries) --------- */

$_SESSION = array();
lm_user_request_otp($pdo, 'buyer@datagifting.com.ng', false, $t0 + 200);
$expCode = (string) end($GLOBALS['lm_sent_otp_mails'])['code'];
$expiredVerify = lm_user_verify_otp($expCode, $t0 + 200 + LM_USER_OTP_TTL + 1);
otp_check('rejects expired OTP after 10 minutes and clears session challenge', $expiredVerify['ok'] === false && $expiredVerify['expired'] === true && empty($_SESSION['lm_user_otp']));

// Reset rate-limit buckets before brute-force attempt-cap check
reset_test_otp_buckets();
lm_user_request_otp($pdo, 'buyer@datagifting.com.ng', false, $t0 + 900);
$targetCode = (string) end($GLOBALS['lm_sent_otp_mails'])['code'];
$bruteCode = ($targetCode === '999999') ? '888888' : '999999';
for ($i = 1; $i <= 5; $i++) {
    $lastAttempt = lm_user_verify_otp($bruteCode, $t0 + 905 + $i);
}
otp_check('locks out and purges OTP challenge on 5th wrong attempt', $lastAttempt['ok'] === false && $lastAttempt['expired'] === true && empty($_SESSION['lm_user_otp']));
$afterLockout = lm_user_verify_otp($targetCode, $t0 + 920);
otp_check('correct code no longer works after challenge was locked out', $afterLockout['ok'] === false);

/* --------- 7. UI & file hygiene assertions --------- */

$loginSrc = (string) file_get_contents(__DIR__ . '/../user/login.php');
otp_check('user/login.php no longer contains a license_key input field', strpos($loginSrc, 'name="license_key"') === false);
otp_check('user/login.php contains request_otp, verify_otp, and resend_otp actions', strpos($loginSrc, 'request_otp') !== false && strpos($loginSrc, 'verify_otp') !== false && strpos($loginSrc, 'resend_otp') !== false);
otp_check('user/login.php protects POST forms with lm_csrf_field and lm_verify_csrf', strpos($loginSrc, 'lm_csrf_field()') !== false && strpos($loginSrc, 'lm_verify_csrf') !== false);

foreach (array('includes/user_auth.php', 'user/login.php') as $relFile) {
    $full = __DIR__ . '/../' . $relFile;
    $raw = (string) file_get_contents($full);
    otp_check($relFile . ' starts cleanly with <?php (zero BOM/stray output)', strpos($raw, '<?php') === 0);
    $noComments = (string) preg_replace('#/\*.*?\*/|//[^\r\n]*#s', '', $raw);
    otp_check($relFile . ' never calls raw session_start()', preg_match('/(?<!@)\b(?<!lm_)session_start\s*\(/', $noComments) === 0);
}

// Clean test rate-limit files
reset_test_otp_buckets();

echo "\n{$checks} checks, {$failures} failed.\n";
exit($failures === 0 ? 0 : 1);
