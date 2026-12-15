<?php
/**
 * user/login.php — passwordless customer sign-in via Email OTP.
 *
 * Customers only need the email address registered with their licence or
 * pending licence request. Entering the email sends a 6-digit one-time
 * verification code (OTP) to complete sign-in — no licence key is required to
 * sign in, so customers who lost or forgot their key can log in and copy it
 * directly from their dashboard.
 *
 * @package LicenseManager
 */

require_once __DIR__ . '/../includes/security.php';
lm_session_start();
lm_security_headers();
require_once __DIR__ . '/../includes/lm_config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/user_auth.php';

if (lm_public_user() !== '') {
    lm_safe_redirect('index.php');
}

$error = '';
$notice = '';
$email = isset($_GET['email']) ? trim((string) $_GET['email']) : '';

if (isset($_GET['change_email'])) {
    if ($email === '' && !empty($_SESSION['lm_user_otp']['email'])) {
        $email = (string) $_SESSION['lm_user_otp']['email'];
    }
    unset($_SESSION['lm_user_otp']);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'POST') {
    $action = trim((string) ($_POST['action'] ?? 'request_otp'));

    if (!lm_verify_csrf(true)) {
        $csrfWhy = lm_csrf_failure();
        $error = $csrfWhy !== ''
            ? $csrfWhy
            : 'Your sign-in form expired. Please reload the page and try again.';
    } elseif ($action === 'verify_otp') {
        $otpInput = (string) ($_POST['otp_code'] ?? '');
        $verified = lm_user_verify_otp($otpInput);

        if (!empty($verified['ok'])) {
            lm_safe_redirect('index.php');
        }

        $error = $verified['error'];
        if (!empty($verified['email'])) {
            $email = $verified['email'];
        }
    } elseif ($action === 'resend_otp' || $action === 'request_otp') {
        $activeBefore = lm_user_active_otp_challenge();
        $targetEmail = ($action === 'resend_otp' && $activeBefore !== null)
            ? $activeBefore['email']
            : trim((string) ($_POST['email'] ?? ''));

        $email = $targetEmail;
        require_once __DIR__ . '/../db.php';

        $requested = lm_user_request_otp($pdo, $targetEmail, $action === 'resend_otp');
        if (!empty($requested['ok'])) {
            $notice = $requested['message'];
            $email = $requested['email'];
        } else {
            $error = $requested['error'];
            if (!empty($requested['email'])) {
                $email = $requested['email'];
            }
        }
    }
}

$challenge = lm_user_active_otp_challenge();
$isVerifyStep = ($challenge !== null);
if ($isVerifyStep && $email === '') {
    $email = $challenge['email'];
}
?>
<?php lm_public_page_start('account', array('title' => 'Sign in', 'subtitle' => 'Customer area')); ?>

<main class="lm-authpage" id="main">
    <div class="lm-wrap">
        <div class="lm-auth">
            <div class="lm-center" style="margin-bottom:22px">
                <span class="lm-icon-badge"><?= lm_icon($isVerifyStep ? 'mail' : 'lock') ?></span>
                <?php if ($isVerifyStep): ?>
                    <h1 style="font-size:clamp(24px,3.4vw,32px);margin-bottom:8px">Check your email</h1>
                    <p class="lm-meta lm-mb-0">
                        Enter the 6-digit verification code sent to <strong><?= lm_e($challenge['email']) ?></strong>.
                    </p>
                <?php else: ?>
                    <h1 style="font-size:clamp(24px,3.4vw,32px);margin-bottom:8px">Welcome back</h1>
                    <p class="lm-meta lm-mb-0">Sign in with your registered email — we'll send a one-time code to access your licences.</p>
                <?php endif; ?>
            </div>

            <div class="lm-card">
                <div class="lm-card__body">
                    <?php if ($notice !== ''): ?>
                        <?php lm_alert('ok', $notice); ?>
                    <?php endif; ?>

                    <?php if ($error !== ''): ?>
                        <?php lm_alert('error', $error); ?>
                    <?php endif; ?>

                    <?php if ($isVerifyStep): ?>
                        <form class="lm-form" method="POST" action="<?= lm_e(lm_public_url('user/login.php')) ?>" id="otpVerifyForm">
                            <?= lm_csrf_field() ?>
                            <input type="hidden" name="action" value="verify_otp">

                            <div class="lm-field">
                                <div class="lm-between">
                                    <label for="otp_code">6-digit verification code</label>
                                    <a class="lm-help" style="font-weight:600"
                                       href="<?= lm_e(lm_public_url('user/login.php') . '?change_email=1&email=' . rawurlencode($challenge['email'])) ?>">
                                        Change email
                                    </a>
                                </div>
                                <input class="lm-input" type="text" id="otp_code" name="otp_code"
                                       inputmode="numeric" autocomplete="one-time-code"
                                       maxlength="8" pattern="[0-9\s\-]{6,8}"
                                       placeholder="000000" required autofocus
                                       style="text-align:center;font-family:var(--mono,ui-monospace,monospace);font-size:24px;font-weight:800;letter-spacing:8px;min-height:54px;">
                                <p class="lm-help">
                                    Check your inbox and spam folder. Code expires in <?= max(1, (int) ceil($challenge['expires_in'] / 60)) ?> min.
                                </p>
                            </div>

                            <button type="submit" class="lm-btn lm-btn--block lm-btn--glow">
                                <?= lm_icon('check') ?> Verify &amp; sign in
                            </button>
                        </form>

                        <form method="POST" action="<?= lm_e(lm_public_url('user/login.php')) ?>" class="lm-mt-16" id="otpResendForm">
                            <?= lm_csrf_field() ?>
                            <input type="hidden" name="action" value="resend_otp">
                            <button type="submit" class="lm-btn lm-btn--ghost lm-btn--block" id="resendOtpBtn"
                                    data-cooldown="<?= (int) $challenge['cooldown'] ?>"
                                    <?= $challenge['cooldown'] > 0 ? 'disabled' : '' ?>>
                                <?= lm_icon('refresh') ?>
                                <span id="resendOtpLabel">
                                    <?= $challenge['cooldown'] > 0
                                        ? ('Resend code in ' . (int) $challenge['cooldown'] . 's')
                                        : 'Resend verification code' ?>
                                </span>
                            </button>
                        </form>
                    <?php else: ?>
                        <form class="lm-form" method="POST" action="<?= lm_e(lm_public_url('user/login.php')) ?>">
                            <?= lm_csrf_field() ?>
                            <input type="hidden" name="action" value="request_otp">

                            <div class="lm-field">
                                <label for="email">Email address</label>
                                <input class="lm-input" type="email" id="email" name="email" autocomplete="email"
                                       value="<?= lm_e($email) ?>" placeholder="you@company.com" required autofocus>
                                <p class="lm-help">Enter the email registered with your licence or pending request — no licence key needed.</p>
                            </div>

                            <button type="submit" class="lm-btn lm-btn--block lm-btn--glow">
                                <?= lm_icon('mail') ?> Send verification code
                            </button>
                        </form>
                    <?php endif; ?>

                    <hr class="lm-divider">

                    <ul class="lm-auth__side">
                        <li><?= lm_icon('check') ?> Lost or forgot your licence key? Sign in with your email to view and copy it instantly.</li>
                        <li><?= lm_icon('check') ?> Change your domain, check status and grab API integration snippets.</li>
                        <li><?= lm_icon('check') ?> Protected by one-time email verification — no password to remember.</li>
                    </ul>

                    <div class="lm-flex lm-mt-16" style="flex-wrap:nowrap">
                        <a class="lm-btn lm-btn--ghost lm-btn--block" href="<?= lm_e(lm_public_url('order.php')) ?>">
                            <?= lm_icon('key') ?> Request a licence
                        </a>
                        <a class="lm-btn lm-btn--block" href="<?= lm_e(lm_public_url('api-docs.php')) ?>">
                            <?= lm_icon('book') ?> API docs
                        </a>
                    </div>
                </div>
            </div>

            <p class="lm-help lm-center lm-mt-16">
                Administrator?
                <a href="<?= lm_e(lm_public_url('admin/index.php')) ?>">Open the admin console</a>.
            </p>
        </div>
    </div>
</main>

<?php if ($isVerifyStep): ?>
<script>
(function () {
    'use strict';

    var otpInput = document.getElementById('otp_code');
    if (otpInput) {
        otpInput.addEventListener('input', function () {
            var digits = otpInput.value.replace(/[^0-9]/g, '').slice(0, 6);
            if (otpInput.value !== digits) {
                otpInput.value = digits;
            }
        });
    }

    var resendBtn = document.getElementById('resendOtpBtn');
    var resendLabel = document.getElementById('resendOtpLabel');
    if (resendBtn && resendLabel) {
        var remaining = parseInt(resendBtn.getAttribute('data-cooldown') || '0', 10);
        if (remaining > 0) {
            var timer = window.setInterval(function () {
                remaining -= 1;
                if (remaining <= 0) {
                    window.clearInterval(timer);
                    resendBtn.disabled = false;
                    resendLabel.textContent = 'Resend verification code';
                } else {
                    resendLabel.textContent = 'Resend code in ' + remaining + 's';
                }
            }, 1000);
        }
    }
})();
</script>
<?php endif; ?>

<?php lm_public_page_end(array('active' => 'account', 'no_tabbar' => true)); ?>
