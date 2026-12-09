<?php
// php-version/login.php
require_once 'includes/functions.php';
require_once 'includes/totp.php';

if (isLoggedIn()) {
    redirect(isAdmin() ? 'admin/index.php' : 'merchant/dashboard.php');
}

// Allow clearing the pending login state
if (isset($_GET['clear_session'])) {
    unset($_SESSION['pending_login_user_id'], $_SESSION['pending_login_role'], $_SESSION['pending_login_email'], $_SESSION['pending_2fa_user_id'], $_SESSION['pending_2fa_role'], $_SESSION['pending_2fa_email']);
    redirect('login.php');
}

$error = '';
$step = 'credentials'; // 'credentials' | 'otp' | '2fa'
$clientIp = getClientIp();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid security token. Please try again.';
    } else {
        $action = (string)($_POST['action'] ?? 'verify_credentials');

        if ($action === 'verify_credentials') {
            $email    = strtolower(trim((string)($_POST['email'] ?? '')));
            $password = (string)($_POST['password'] ?? '');

            if (
                security_rate_limit_exceeded('login_fail_email', $email, 5, 900)
                || security_rate_limit_exceeded('login_fail_ip', $clientIp, 15, 900)
            ) {
                $error = "Too many failed login attempts. Please wait 15 minutes before trying again.";
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
                $error = "Invalid email or password.";
            } else {
                $db   = Database::connect();
                $stmt = $db->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
                $stmt->execute([$email]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$user || !password_verify($password, (string)$user['password_hash'])) {
                    security_rate_limit_record('login_fail_email', $email);
                    security_rate_limit_record('login_fail_ip', $clientIp);
                    log_security_event('login_failed', "Failed password login for {$email}", 'warning', $user ? (int)$user['id'] : null);
                    $error = "Invalid email or password.";
                } elseif ((int)($user['is_deleted'] ?? 0) === 1) {
                    $error = "Invalid email or password.";
                } elseif ((int)($user['is_suspended'] ?? 0) === 1) {
                    log_security_event('login_blocked_suspended', "Suspended account #{$user['id']} attempted login.", 'warning', (int)$user['id']);
                    $error = "Your account has been suspended. Please contact support.";
                } elseif (($user['role'] ?? '') === 'merchant' && !empty($user['parent_id'])) {
                    $parentId = (int)$user['parent_id'];
                    $parentEmail = '';
                    $parentName = '';
                    try {
                        $pDb = $db ?? Database::connect();
                        $pStmt = $pDb->prepare("SELECT email, business_name FROM users WHERE id = ? LIMIT 1");
                        $pStmt->execute([$parentId]);
                        $pRow = $pStmt->fetch(PDO::FETCH_ASSOC);
                        if ($pRow) { $parentEmail = (string)($pRow['email'] ?? ''); $parentName = (string)($pRow['business_name'] ?? ''); }
                    } catch (\Throwable $e) {}
                    log_security_event('subaccount_direct_login_blocked', "Direct login blocked for sub-account #{$user['id']} (parent #{$parentId}); instructed to use main " . ($parentEmail ?: 'unknown'), 'info', (int)$user['id']);
                    if ($parentEmail !== '') {
                        $error = "This is a sub-account" . ($parentName !== '' ? " of \"" . $parentName . "\"" : "") . ". Please log in with your main account (" . $parentEmail . ") and use Accounts & Branches or the account switcher to access this business. Direct sub-account login is disabled.";
                    } else {
                        $error = "This is a sub-account. Please log in with your main account and use Accounts & Branches to switch. Direct sub-account login is disabled.";
                    }
                } elseif (!email_send_allowed((string)$user['email'], 'login')) {
                    $error = "Too many verification codes requested recently. Please wait before trying again.";
                } else {
                    security_rate_limit_clear('login_fail_email', $email);
                    $_SESSION['pending_login_user_id'] = (int)$user['id'];
                    $_SESSION['pending_login_role']    = (string)$user['role'];

                    if (generate_and_send_otp((string)$user['email'], 'login')) {
                        $_SESSION['pending_login_email'] = (string)$user['email'];
                        $step = 'otp';
                    } else {
                        $error = 'Failed to send verification email. Please try again.';
                        unset($_SESSION['pending_login_user_id'], $_SESSION['pending_login_role']);
                    }
                }
            }
        } elseif ($action === 'verify_otp') {
            $otp = trim((string)($_POST['otp'] ?? ''));

            if (empty($_SESSION['pending_login_user_id']) || empty($_SESSION['pending_login_email'])) {
                $error = 'Session expired. Please log in again.';
            } else {
                $email = (string)$_SESSION['pending_login_email'];

                if (verify_otp($email, $otp, 'login')) {
                    $db = Database::connect();
                    $stmt = $db->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
                    $stmt->execute([(int)$_SESSION['pending_login_user_id']]);
                    $user_data = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$user_data || (int)($user_data['is_deleted'] ?? 0) === 1 || (int)($user_data['is_suspended'] ?? 0) === 1) {
                        unset($_SESSION['pending_login_user_id'], $_SESSION['pending_login_role'], $_SESSION['pending_login_email']);
                        $error = 'Account is unavailable or suspended.';
                        $step = 'credentials';
                    } elseif (($user_data['role'] ?? '') === 'merchant' && !empty($user_data['parent_id'])) {
                        $parentId2 = (int)$user_data['parent_id'];
                        $parentEmail2 = '';
                        try { $pDb2 = Database::connect(); $pStmt2 = $pDb2->prepare("SELECT email FROM users WHERE id = ? LIMIT 1"); $pStmt2->execute([$parentId2]); $pRow2 = $pStmt2->fetch(PDO::FETCH_ASSOC); if ($pRow2) $parentEmail2 = (string)($pRow2['email'] ?? ''); } catch (\Throwable $e) {}
                        unset($_SESSION['pending_login_user_id'], $_SESSION['pending_login_role'], $_SESSION['pending_login_email']);
                        log_security_event('subaccount_direct_login_blocked', "OTP stage blocked for sub-account #{$user_data['id']}", 'info', (int)$user_data['id']);
                        $error = $parentEmail2 !== '' ? "This is a sub-account. Please log in with your main account (" . $parentEmail2 . ") and use Accounts & Branches to switch." : "This is a sub-account. Please log in with your main account and use Accounts & Branches to switch.";
                        $step = 'credentials';
                    } else {
                        $needs2fa = (!empty($user_data['two_factor_enabled']) && !empty($user_data['two_factor_secret']))
                            || (($user_data['role'] ?? '') === 'admin' && !empty($user_data['security_pin']));

                        if ($needs2fa) {
                            $_SESSION['pending_2fa_user_id'] = (int)$user_data['id'];
                            $_SESSION['pending_2fa_role']    = (string)$user_data['role'];
                            $_SESSION['pending_2fa_email']   = (string)$user_data['email'];
                            unset($_SESSION['pending_login_user_id'], $_SESSION['pending_login_role'], $_SESSION['pending_login_email']);
                            $step = '2fa';
                        } else {
                            unset($_SESSION['pending_login_user_id'], $_SESSION['pending_login_role'], $_SESSION['pending_login_email']);
                            establish_authenticated_session($user_data);
                            log_security_event('login_success', "Authenticated login completed ({$user_data['role']}).", 'info', (int)$user_data['id']);

                            if ($user_data['role'] === 'admin') {
                                @sendEmail($user_data['email'], "New Admin Login Alert", "<p>A new login was detected on your admin account from IP <strong>" . htmlspecialchars($clientIp, ENT_QUOTES, 'UTF-8') . "</strong> at " . date('Y-m-d H:i:s') . ".</p>");
                                redirect('admin/index.php');
                            } else {
                                redirect('merchant/dashboard.php');
                            }
                        }
                    }
                } else {
                    $error = 'Invalid or expired verification code. Please try again.';
                    $step  = 'otp';
                }
            }
        } elseif ($action === 'verify_2fa') {
            $code = preg_replace('/\s+/', '', (string)($_POST['2fa_code'] ?? ''));
            if (empty($_SESSION['pending_2fa_user_id'])) {
                $error = 'Session expired. Please log in again.';
                $step = 'credentials';
            } else {
                $db = Database::connect();
                $stmt = $db->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
                $stmt->execute([(int)$_SESSION['pending_2fa_user_id']]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$user || (int)($user['is_deleted'] ?? 0) === 1 || (int)($user['is_suspended'] ?? 0) === 1) {
                    unset($_SESSION['pending_2fa_user_id'], $_SESSION['pending_2fa_role'], $_SESSION['pending_2fa_email']);
                    $error = 'Account is unavailable or suspended.';
                    $step = 'credentials';
                } elseif (($user['role'] ?? '') === 'merchant' && !empty($user['parent_id'])) {
                    $parentId3 = (int)$user['parent_id'];
                    $parentEmail3 = '';
                    try { $pDb3 = Database::connect(); $pStmt3 = $pDb3->prepare("SELECT email FROM users WHERE id = ? LIMIT 1"); $pStmt3->execute([$parentId3]); $pRow3 = $pStmt3->fetch(PDO::FETCH_ASSOC); if ($pRow3) $parentEmail3 = (string)($pRow3['email'] ?? ''); } catch (\Throwable $e) {}
                    unset($_SESSION['pending_2fa_user_id'], $_SESSION['pending_2fa_role'], $_SESSION['pending_2fa_email']);
                    log_security_event('subaccount_direct_login_blocked', "2FA stage blocked for sub-account #{$user['id']}", 'info', (int)$user['id']);
                    $error = $parentEmail3 !== '' ? "This is a sub-account. Please log in with your main account (" . $parentEmail3 . ") and use Accounts & Branches to switch." : "This is a sub-account. Please log in with your main account and use Accounts & Branches to switch.";
                    $step = 'credentials';
                } elseif (security_rate_limit_exceeded('login_2fa_fail', (string)$user['email'], 5, 900)) {
                    $error = 'Too many failed two-factor attempts. Please wait 15 minutes.';
                    $step = '2fa';
                } else {
                    $pin = trim((string)($_POST['security_pin'] ?? ''));
                    $needPin = (($user['role'] ?? '') === 'admin' && !empty($user['security_pin']));
                    $needTotp = (!empty($user['two_factor_enabled']) && !empty($user['two_factor_secret']));

                    $pin_ok = !$needPin || (preg_match('/^\d{4}$/', $pin) && password_verify($pin, (string)$user['security_pin']));
                    $totp_ok = true;
                    if ($needTotp) {
                        $replaySlot = (int)floor(time() / 30);
                        $lastLoginTotp = $_SESSION['last_used_login_totp'] ?? null;
                        $replayed = is_array($lastLoginTotp) && ($lastLoginTotp['code'] ?? '') === $code && (int)($lastLoginTotp['slot'] ?? 0) >= ($replaySlot - 1);
                        $totp_ok = !$replayed && preg_match('/^\d{6}$/', $code) && TOTP::verifyCode((string)$user['two_factor_secret'], $code);
                    }

                    if (!$pin_ok) {
                        security_rate_limit_record('login_2fa_fail', (string)$user['email']);
                        log_security_event('login_2fa_failed', 'Invalid Security PIN at login.', 'warning', (int)$user['id']);
                        $error = 'Invalid Security PIN.';
                        $step = '2fa';
                    } elseif (!$totp_ok) {
                        security_rate_limit_record('login_2fa_fail', (string)$user['email']);
                        log_security_event('login_2fa_failed', 'Invalid Google Authenticator code at login.', 'warning', (int)$user['id']);
                        $error = 'Invalid or already-used Authenticator code.';
                        $step = '2fa';
                    } else {
                        if ($needTotp) {
                            $_SESSION['last_used_login_totp'] = ['code' => $code, 'slot' => (int)floor(time() / 30)];
                        }
                        security_rate_limit_clear('login_2fa_fail', (string)$user['email']);
                        unset($_SESSION['pending_2fa_user_id'], $_SESSION['pending_2fa_role'], $_SESSION['pending_2fa_email']);
                        establish_authenticated_session($user);
                        log_security_event('login_success_2fa', "2FA login completed ({$user['role']}).", 'info', (int)$user['id']);

                        if ($user['role'] === 'admin') {
                            @sendEmail($user['email'], "New Admin Login Alert", "<p>A new 2FA-verified login was detected on your admin account from IP <strong>" . htmlspecialchars($clientIp, ENT_QUOTES, 'UTF-8') . "</strong> at " . date('Y-m-d H:i:s') . ".</p>");
                            redirect('admin/index.php');
                        } else {
                            redirect('merchant/dashboard.php');
                        }
                    }
                }
            }
        } elseif ($action === 'resend_otp') {
            if (empty($_SESSION['pending_login_email'])) {
                $error = 'Session expired. Please log in again.';
            } elseif (!email_send_allowed((string)$_SESSION['pending_login_email'], 'login')) {
                $error = 'Too many resend requests. Please wait before trying again.';
                $step = 'otp';
            } else {
                $email = (string)$_SESSION['pending_login_email'];
                if (generate_and_send_otp($email, 'login')) {
                    $step = 'otp';
                } else {
                    $error = 'Failed to resend code. Please try again.';
                    $step  = 'otp';
                }
            }
        }
    }
} elseif (isset($_SESSION['pending_2fa_user_id'])) {
    $step = '2fa';
} elseif (isset($_SESSION['pending_login_user_id'])) {
    $step = 'otp';
}

// Guard: if we somehow reach the OTP step without session data, fall back to credentials
if ($step === 'otp' && (empty($_SESSION['pending_login_user_id']) || empty($_SESSION['pending_login_email']))) {
    $step = 'credentials';
}
if ($step === '2fa' && empty($_SESSION['pending_2fa_user_id'])) {
    $step = 'credentials';
}

$pending_email = htmlspecialchars($_SESSION['pending_login_email'] ?? $_SESSION['pending_2fa_email'] ?? '');

$pending_user_id = $_SESSION['pending_login_user_id'] ?? $_SESSION['pending_2fa_user_id'] ?? null;
$pending_user = null;
if ($pending_user_id) {
    try {
        $db = Database::connect();
        $stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$pending_user_id]);
        $pending_user = $stmt->fetch();
    } catch (\Throwable $e) {}
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Payhub</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; }
    </style>
    <?php echo payhub_render_head_device_guard(); ?>
    <script defer src="assets/js/upload-shield.js?v=1.3.5"></script>
    <script defer src="<?php echo BASE_URL; ?>assets/js/instant-nav.js?v=1.3.5"></script>
</head>
<body class="min-h-screen bg-slate-50 flex items-center justify-center p-4 font-sans">
    <div class="max-w-md w-full">
        <div class="text-center mb-10">
            <a href="index.php" class="inline-flex items-center justify-center gap-3 mb-8 w-full">
                <?php $logo = getConfig('site_logo'); ?>
                <?php if ($logo): ?>
                    <img src="<?php echo BASE_URL; ?>uploads/<?php echo htmlspecialchars((string)$logo, ENT_QUOTES,'UTF-8'); ?>" alt="<?php echo htmlspecialchars((string)getConfig('site_name','PayHub'), ENT_QUOTES,'UTF-8'); ?>" class="h-24 sm:h-28 max-h-[112px] sm:max-h-[132px] w-auto max-w-[360px] sm:max-w-[420px] object-contain drop-shadow-sm">
                <?php else: ?>
                    <span class="inline-flex items-center gap-2"><span class="w-10 h-10 bg-indigo-600 rounded-xl flex items-center justify-center shrink-0"><i data-lucide="credit-card" class="text-white w-6 h-6"></i></span><span class="text-2xl font-bold tracking-tight text-slate-900"><?php echo htmlspecialchars((string)getConfig('site_name', 'Payhub'), ENT_QUOTES,'UTF-8'); ?></span></span>
                <?php endif; ?>
            </a>
            <?php if ($step === 'otp'): ?>
                <h1 class="text-3xl font-bold text-slate-900">Check your email</h1>
                <p class="text-slate-500 mt-2">Enter the 6-digit code sent to <strong><?php echo $pending_email; ?></strong>.</p>
            <?php elseif ($step === '2fa'): ?>
                <h1 class="text-3xl font-bold text-slate-900">Two-Factor Authentication</h1>
                <p class="text-slate-500 mt-2">Enter the code from your Authenticator app</p>
            <?php else: ?>
                <h1 class="text-3xl font-bold text-slate-900">Welcome back</h1>
                <p class="text-slate-500 mt-2">Log in to your merchant dashboard</p>
            <?php endif; ?>
        </div>

        <div class="bg-white p-8 rounded-[2rem] shadow-xl shadow-slate-200/50 border border-slate-100">
            <?php if ($error): ?>
                <div class="mb-6 p-4 bg-red-50 text-red-600 rounded-2xl text-sm font-medium border border-red-100">
                    <?php echo htmlspecialchars($error); ?>
                </div>
            <?php endif; ?>

            <?php if ($step === '2fa'): ?>
            <!-- Step 3: 2FA Verification -->
            <form method="POST" class="space-y-6">
                <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                <input type="hidden" name="action" value="verify_2fa">
                <div>
                    <?php if (($pending_user['role'] ?? '') === 'admin' && !empty($pending_user['security_pin'])): ?>
                        <label class="block text-sm font-bold text-slate-700 mb-2">Security PIN</label>
                        <input
                            type="password"
                            name="security_pin"
                            required
                            maxlength="4"
                            pattern="\d{4}"
                            class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-2xl focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all text-center text-2xl tracking-[0.5em] font-bold mb-4"
                            placeholder="0000"
                        >
                    <?php endif; ?>
                    <?php if (!empty($pending_user['two_factor_enabled']) && !empty($pending_user['two_factor_secret'])): ?>
                        <label class="block text-sm font-bold text-slate-700 mb-2">Authenticator Code</label>
                        <input
                            type="text"
                            name="2fa_code"
                            required
                            maxlength="6"
                            pattern="\d{6}"
                            autofocus
                            class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-2xl focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all text-center text-2xl tracking-[0.5em] font-bold"
                            placeholder="000000"
                        >
                    <?php endif; ?>
                </div>

                <button
                    type="submit"
                    class="w-full bg-indigo-600 text-white py-4 rounded-2xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-200 flex items-center justify-center gap-2"
                >
                    Verify &amp; Log In <i data-lucide="arrow-right" size="20"></i>
                </button>
            </form>

            <div class="mt-6 text-center">
                <a href="login.php?clear_session=1" class="text-sm text-slate-500 hover:text-slate-700">Back to login</a>
            </div>

            <?php elseif ($step === 'otp'): ?>
            <!-- Step 2: OTP Verification -->
            <form method="POST" class="space-y-6">
                <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                <input type="hidden" name="action" value="verify_otp">
                <div>
                    <label class="block text-sm font-bold text-slate-700 mb-2">Verification Code</label>
                    <input
                        type="text"
                        name="otp"
                        required
                        maxlength="6"
                        pattern="\d{6}"
                        autofocus
                        class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-2xl focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all text-center text-2xl tracking-[0.5em] font-bold"
                        placeholder="000000"
                    >
                </div>

                <button
                    type="submit"
                    class="w-full bg-indigo-600 text-white py-4 rounded-2xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-200 flex items-center justify-center gap-2"
                >
                    Verify &amp; Log In <i data-lucide="arrow-right" size="20"></i>
                </button>
            </form>

            <div class="mt-6 text-center">
                <form method="POST" class="inline">
                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                    <input type="hidden" name="action" value="resend_otp">
                    <button type="submit" class="text-sm text-indigo-600 font-bold hover:text-indigo-700">
                        Resend code
                    </button>
                </form>
                <span class="text-slate-300 mx-2">|</span>
                <a href="login.php?clear_session=1" class="text-sm text-slate-500 hover:text-slate-700">Back to login</a>
            </div>

            <?php else: ?>
            <!-- Step 1: Credentials -->
            <form method="POST" class="space-y-6">
                <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                <input type="hidden" name="action" value="verify_credentials">
                <div>
                    <label class="block text-sm font-bold text-slate-700 mb-2">Email Address</label>
                    <input
                        type="email"
                        name="email"
                        required
                        class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-2xl focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all"
                        placeholder="name@company.com"
                    >
                </div>
                <div>
                    <div class="flex justify-between mb-2">
                        <label class="text-sm font-bold text-slate-700">Password</label>
                        <a href="forgot-password.php" class="text-sm font-bold text-indigo-600 hover:text-indigo-700">Forgot?</a>
                    </div>
                    <input
                        type="password"
                        name="password"
                        required
                        class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-2xl focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all"
                        placeholder="••••••••"
                    >
                </div>

                <button
                    type="submit"
                    class="w-full bg-indigo-600 text-white py-4 rounded-2xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-200 flex items-center justify-center gap-2"
                >
                    Continue <i data-lucide="arrow-right" size="20"></i>
                </button>
            </form>
            <?php endif; ?>

            <?php if (isset($_GET['registered'])): ?>
                <div class="mt-6 p-4 bg-emerald-50 text-emerald-700 rounded-2xl text-sm font-medium border border-emerald-100 text-center">
                    Account created! Please log in below.
                </div>
            <?php endif; ?>

            <div class="mt-8 pt-8 border-t border-slate-100 text-center">
                <p class="text-slate-500">
                    Don't have an account? <a href="register.php" class="text-indigo-600 font-bold hover:text-indigo-700">Create one</a>
                </p>
            </div>
        </div>
    </div>

    <script src="https://unpkg.com/lucide@latest"></script>
    <script>
        lucide.createIcons();
    </script>
</body>
</html>
