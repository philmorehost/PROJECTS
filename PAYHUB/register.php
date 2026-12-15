<?php
// php-version/register.php
require_once 'includes/functions.php';

if (isLoggedIn()) {
    redirect(isAdmin() ? 'admin/index.php' : 'merchant/dashboard.php');
}

// Allow user to restart from step 1
if (isset($_GET['clear_session'])) {
    unset($_SESSION['pending_registration']);
    redirect('register.php');
}

$error = '';
$step = 'form'; // 'form' | 'otp'
$clientIp = getClientIp();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid security token. Please try again.';
    } elseif (getConfig('registration_enabled', '1') !== '1') {
        $error = 'New merchant registrations are temporarily closed.';
    } else {
        $action = (string)($_POST['action'] ?? 'send_otp');

        if ($action === 'send_otp') {
            $email         = strtolower(trim((string)($_POST['email'] ?? '')));
            $password      = (string)($_POST['password'] ?? '');
            $full_name     = sanitize($_POST['full_name'] ?? '');
            $business_name = sanitize($_POST['business_name'] ?? '');

            // Anti-bot guards: hidden honeypot field must be empty,
            // and the form can't be legitimately submitted within 3s of render.
            if (!empty($_POST['company_url']) || !isset($_SESSION['register_form_ts']) || (time() - (int)$_SESSION['register_form_ts']) < 3) {
                log_email_abuse($email ?: 'unknown', 'REGISTER_HONEYPOT_BLOCK');
                $error = 'Unable to process registration right now. Please reload the page and try again.';
            } elseif (security_rate_limit_exceeded('register_ip', $clientIp, 10, 3600)) {
                $error = 'Too many registration attempts from your network. Please try again later.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || is_burner_email($email)) {
                $error = 'Please use a valid, deliverable email address.';
                log_email_abuse($email, 'REGISTER_BURNER_EMAIL');
            } elseif (($blockedDomRow = payhub_check_blocked_registration_domain($email)) !== null) {
                $blockedDomName = (string)($blockedDomRow['domain'] ?? payhub_normalize_domain($email));
                $error = "Registration from @{$blockedDomName} is restricted by the administrator.";
                log_security_event('blocked_domain_registration_attempt', "Blocked signup attempt from restricted domain @{$blockedDomName} ({$email})", 'warning');
            } elseif (($pwPolicyErr = validate_strong_password($password)) !== null) {
                $error = $pwPolicyErr;
            } elseif (empty($full_name)) {
                $error = 'Full name is required';
            } elseif (empty($business_name)) {
                $error = 'Business name is required';
            } else {
                security_rate_limit_record('register_ip', $clientIp);
                $db   = Database::connect();

                // Anti-blast check: check if an unapproved/pending merchant account exists from this device or /24 IP pool
                $clientSubnet = function_exists('payhub_compute_subnet_pool') ? payhub_compute_subnet_pool($clientIp) : '';
                $devCookie = trim((string)($_COOKIE['payhub_pending_device_token'] ?? ''));
                $devHash = $devCookie !== '' ? hash('sha256', $devCookie) : '';

                $blastSql = "SELECT u.id FROM users u
                               LEFT JOIN security_device_sightings s ON s.user_id = u.id
                              WHERE u.role = 'merchant'
                                AND u.is_kyc_verified IN (0, 2)
                                AND u.is_deleted = 0
                                AND (
                                    s.ip_address = ?
                                    OR (s.subnet_pool IS NOT NULL AND s.subnet_pool != '' AND s.subnet_pool = ?)
                                    " . ($devHash !== '' ? "OR s.device_hash = ?" : "") . "
                                )
                              LIMIT 1";
                $blastParams = [$clientIp, $clientSubnet];
                if ($devHash !== '') {
                    $blastParams[] = $devHash;
                }
                $blastStmt = $db->prepare($blastSql);
                $blastStmt->execute($blastParams);
                if ($blastStmt->fetch()) {
                    log_security_event('registration_blast_blocked', "Blocked multiple registration attempt: another merchant account from device/IP pool is currently pending approval ({$clientIp} / {$clientSubnet})", 'warning');
                    $error = 'An account from your device or IP pool is currently pending admin approval. Multiple registrations are restricted while an application is awaiting verification.';
                }

                if (empty($error)) {
                    $stmt = $db->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
                    $stmt->execute([$email]);
                    if ($stmt->fetch()) {
                        $error = 'Unable to register with this email address. If you already have an account, please sign in.';
                    } elseif (!email_send_allowed($email, 'registration')) {
                        $error = 'Too many verification attempts. Please try again later.';
                        log_email_abuse($email, 'REGISTER_RATE_LIMITED');
                    } else {
                        $_SESSION['pending_registration'] = [
                            'email'         => $email,
                            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                            'full_name'     => $full_name,
                            'business_name' => $business_name,
                        ];

                        if (generate_and_send_otp($email, 'registration')) {
                            $step = 'otp';
                        } else {
                            $error = 'Failed to send verification email. Please try again.';
                            unset($_SESSION['pending_registration']);
                        }
                    }
                }
            }
        } elseif ($action === 'verify_otp') {
            $otp = trim((string)($_POST['otp'] ?? ''));

            if (empty($_SESSION['pending_registration'])) {
                $error = 'Session expired. Please start over.';
            } else {
                $pending = $_SESSION['pending_registration'];
                $email   = (string)($pending['email'] ?? '');

                if ($email === '' || $email === 'blocked@invalid.local') {
                    unset($_SESSION['pending_registration']);
                    $error = 'Invalid registration session. Please start over.';
                } elseif (($blockedDomRow = payhub_check_blocked_registration_domain($email)) !== null) {
                    $blockedDomName = (string)($blockedDomRow['domain'] ?? payhub_normalize_domain($email));
                    unset($_SESSION['pending_registration']);
                    $error = "Registration from @{$blockedDomName} is restricted by the administrator.";
                    log_security_event('blocked_domain_registration_attempt', "Blocked OTP completion from restricted domain @{$blockedDomName} ({$email})", 'warning');
                } elseif (verify_otp($email, $otp, 'registration')) {
                    $db         = Database::connect();
                    $dupCheck = $db->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
                    $dupCheck->execute([$email]);
                    if ($dupCheck->fetch()) {
                        unset($_SESSION['pending_registration']);
                        $error = 'An account with this email already exists. Please sign in.';
                    } else {
                        $public_key = generateApiKey('pk_live_');
                        $secret_key = generateApiKey('sk_live_');
                        $test_pk    = generateApiKey('pk_test_');
                        $test_sk    = generateApiKey('sk_test_');
                        $enc_sk     = payhub_encrypt_secret($secret_key);
                        $enc_tsk    = payhub_encrypt_secret($test_sk);
                        $sk_hash    = hash('sha256', $secret_key);
                        $tsk_hash   = hash('sha256', $test_sk);

                        $stmt = $db->prepare("INSERT INTO users (email, password_hash, full_name, business_name, public_key, secret_key, secret_key_hash, test_public_key, test_secret_key, test_secret_key_hash, role, is_test_mode, require_payout_review, api_access_enabled, payout_api_enabled, is_kyc_verified, wallet_balance) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'merchant', 1, 1, 1, 0, 0, 0.00)");
                        if ($stmt->execute([$email, $pending['password_hash'], $pending['full_name'], $pending['business_name'], $public_key, $enc_sk, $sk_hash, $test_pk, $enc_tsk, $tsk_hash])) {
                            $newUserId = (int)$db->lastInsertId();
                            payhub_record_user_device_activity($newUserId, $clientIp, null, true);

                            $devCookie = trim((string)($_COOKIE['payhub_pending_device_token'] ?? ''));
                            if ($devCookie === '') {
                                $devCookie = bin2hex(random_bytes(24));
                                if (!headers_sent()) {
                                    @setcookie('payhub_pending_device_token', $devCookie, [
                                        'expires'  => time() + (86400 * 30),
                                        'path'     => '/',
                                        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
                                        'httponly' => true,
                                        'samesite' => 'Lax',
                                    ]);
                                }
                            }
                            $devHash = hash('sha256', $devCookie);
                            $clientSubnet = function_exists('payhub_compute_subnet_pool') ? payhub_compute_subnet_pool($clientIp) : '';
                            try {
                                $sSight = $db->prepare("INSERT INTO security_device_sightings (device_hash, ip_address, subnet_pool, user_id, event_type, risk_weight, created_at) VALUES (?, ?, ?, ?, 'registration', 5, NOW())");
                                $sSight->execute([$devHash, $clientIp, $clientSubnet ?: $clientIp, $newUserId]);
                            } catch (\Throwable $e) {}

                            log_security_event('merchant_registered', "New merchant account registered: {$email}", 'info', $newUserId);
                            unset($_SESSION['pending_registration']);
                            redirect('login.php?registered=1');
                        } else {
                            $error = 'Registration failed. Please try again.';
                            $step  = 'otp';
                        }
                    }
                } else {
                    $error = 'Invalid or expired verification code. Please try again.';
                    $step  = 'otp';
                }
            }
        } elseif ($action === 'resend_otp') {
            if (empty($_SESSION['pending_registration'])) {
                $error = 'Session expired. Please start over.';
            } elseif (($blockedDomRow = payhub_check_blocked_registration_domain((string)($_SESSION['pending_registration']['email'] ?? ''))) !== null) {
                $blockedDomName = (string)($blockedDomRow['domain'] ?? '');
                unset($_SESSION['pending_registration']);
                $error = "Registration from @{$blockedDomName} is restricted by the administrator.";
            } elseif (!email_send_allowed($_SESSION['pending_registration']['email'], 'registration')) {
                $error = 'Too many verification attempts. Please try again later.';
                log_email_abuse($_SESSION['pending_registration']['email'], 'REGISTER_RESEND_RATE_LIMITED');
                $step = 'otp';
            } else {
                $email = $_SESSION['pending_registration']['email'];
                if (generate_and_send_otp($email, 'registration')) {
                    $step = 'otp';
                } else {
                    $error = 'Failed to resend code. Please try again.';
                    $step  = 'otp';
                }
            }
        }
    }
} elseif (isset($_SESSION['pending_registration'])) {
    // Resume OTP step if user navigates back
    $step = 'otp';
}

// Guard: if we somehow reach the OTP step without session data, fall back to form
if ($step === 'otp' && empty($_SESSION['pending_registration'])) {
    $step = 'form';
}

$pending_email = htmlspecialchars($_SESSION['pending_registration']['email'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account - Payhub</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/lucide-static@0.321.0/font/lucide.min.css">
    <style>
        body { font-family: 'Inter', sans-serif; }
    </style>
    <?php echo payhub_render_head_device_guard(); ?>
    <script defer src="assets/js/upload-shield.js?v=1.3.5"></script>
    <script defer src="<?php echo BASE_URL; ?>assets/js/instant-nav.js?v=1.3.5"></script>
</head>
<body class="bg-slate-50 text-slate-900 min-h-screen flex">
    <!-- Left Side - Form -->
    <div class="flex-1 flex items-center justify-center p-8">
        <div class="max-w-md w-full">
            <div class="mb-10">
                <a href="index.php" class="inline-flex items-center gap-3 mb-8">
                    <?php $logo = getConfig('site_logo'); ?>
                    <?php if ($logo): ?>
                        <img src="<?php echo BASE_URL; ?>uploads/<?php echo htmlspecialchars((string)$logo, ENT_QUOTES,'UTF-8'); ?>" alt="<?php echo htmlspecialchars((string)getConfig('site_name','PayHub'), ENT_QUOTES,'UTF-8'); ?>" class="h-24 sm:h-28 max-h-[112px] sm:max-h-[132px] w-auto max-w-[360px] sm:max-w-[420px] object-contain drop-shadow-sm">
                    <?php else: ?>
                        <span class="inline-flex items-center gap-2"><span class="w-10 h-10 bg-indigo-600 rounded-xl flex items-center justify-center shrink-0"><i data-lucide="credit-card" class="text-white w-6 h-6"></i></span><span class="text-2xl font-bold tracking-tight text-slate-900"><?php echo htmlspecialchars((string)getConfig('site_name', 'Payhub'), ENT_QUOTES,'UTF-8'); ?></span></span>
                    <?php endif; ?>
                </a>
                <?php if ($step === 'otp'): ?>
                    <h1 class="text-3xl font-bold text-slate-900">Verify your email</h1>
                    <p class="text-slate-500 mt-2">Enter the 6-digit code sent to <strong><?php echo $pending_email; ?></strong>.</p>
                <?php else: ?>
                    <h1 class="text-3xl font-bold text-slate-900">Create your account</h1>
                    <p class="text-slate-500 mt-2">Start accepting payments in minutes.</p>
                <?php endif; ?>
            </div>

            <div class="bg-white p-8 rounded-[2rem] shadow-xl shadow-slate-200/50 border border-slate-100">
                <?php if ($error): ?>
                    <div class="mb-6 p-4 bg-red-50 text-red-600 rounded-2xl text-sm font-medium border border-red-100">
                        <?php echo htmlspecialchars($error); ?>
                    </div>
                <?php endif; ?>

                <?php if ($step === 'otp'): ?>
                <!-- Step 2: OTP Verification -->
                <form method="POST" class="space-y-5">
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
                        Verify &amp; Create Account <i class="lucide-arrow-right w-5 h-5"></i>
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
                    <a href="register.php?clear_session=1" class="text-sm text-slate-500 hover:text-slate-700">Start over</a>
                </div>

                <?php else: ?>
                <!-- Step 1: Registration Form -->
                <?php $_SESSION['register_form_ts'] = time(); ?>
                <form method="POST" class="space-y-5">
                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                    <input type="hidden" name="action" value="send_otp">
                    <!-- Honeypot: hidden from humans, auto-filled by bots. Must stay empty. -->
                    <div class="hidden" aria-hidden="true">
                        <label for="company_url">Leave this field empty</label>
                        <input type="text" id="company_url" name="company_url" tabindex="-1" autocomplete="off" value="">
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-bold text-slate-700 mb-2">Full Name</label>
                            <input
                                type="text"
                                name="full_name"
                                required
                                class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-2xl focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all"
                                placeholder="John Doe"
                            >
                        </div>
                        <div>
                            <label class="block text-sm font-bold text-slate-700 mb-2">Business Name</label>
                            <input
                                type="text"
                                name="business_name"
                                required
                                class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-2xl focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all"
                                placeholder="Acme Inc."
                            >
                        </div>
                    </div>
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
                        <label class="block text-sm font-bold text-slate-700 mb-2">Password</label>
                        <input
                            type="password"
                            name="password"
                            required
                            class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-2xl focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all"
                            placeholder="••••••••"
                        >
                    </div>

                    <div class="flex items-start gap-3 py-2">
                        <input type="checkbox" required class="mt-1 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                        <p class="text-xs text-slate-500 leading-relaxed">
                            I agree to the <a href="terms.php" target="_blank" class="text-indigo-600 font-bold">Terms of Service</a> and <a href="privacy.php" target="_blank" class="text-indigo-600 font-bold">Privacy Policy</a>.
                        </p>
                    </div>

                    <button
                        type="submit"
                        class="w-full bg-indigo-600 text-white py-4 rounded-2xl font-bold hover:bg-indigo-700 transition-all shadow-lg shadow-indigo-200 flex items-center justify-center gap-2"
                    >
                        Continue <i class="lucide-arrow-right w-5 h-5"></i>
                    </button>
                </form>
                <?php endif; ?>

                <div class="mt-8 pt-8 border-t border-slate-100 text-center">
                    <p class="text-slate-500">
                        Already have an account? <a href="login.php" class="text-indigo-600 font-bold hover:text-indigo-700">Log in</a>
                    </p>
                </div>
            </div>
        </div>
    </div>

    <!-- Right Side - Features -->
    <div class="hidden lg:flex flex-1 bg-indigo-600 p-12 items-center justify-center relative overflow-hidden">
        <div class="absolute top-0 left-0 w-full h-full opacity-10">
            <div class="absolute top-[-10%] left-[-10%] w-[40%] h-[40%] bg-white rounded-full blur-[120px]"></div>
            <div class="absolute bottom-[-10%] right-[-10%] w-[40%] h-[40%] bg-white rounded-full blur-[120px]"></div>
        </div>

        <div class="max-w-md relative z-10">
            <h2 class="text-4xl font-bold text-white mb-12 leading-tight">Join thousands of businesses growing with Payhub</h2>
            <div class="space-y-8 text-white">
                <div class="flex gap-4">
                    <div class="mt-1">
                        <i class="lucide-check-circle-2 text-indigo-300 w-6 h-6"></i>
                    </div>
                    <div>
                        <h4 class="text-lg font-bold mb-1">Accept payments globally</h4>
                        <p class="text-indigo-100 text-sm leading-relaxed">Support for cards, bank transfers, USSD, and mobile money in 50+ countries.</p>
                    </div>
                </div>
                <div class="flex gap-4">
                    <div class="mt-1">
                        <i class="lucide-check-circle-2 text-indigo-300 w-6 h-6"></i>
                    </div>
                    <div>
                        <h4 class="text-lg font-bold mb-1">Get paid on time</h4>
                        <p class="text-indigo-100 text-sm leading-relaxed">Automated settlements directly to your bank account with transparent fees.</p>
                    </div>
                </div>
                <div class="flex gap-4">
                    <div class="mt-1">
                        <i class="lucide-check-circle-2 text-indigo-300 w-6 h-6"></i>
                    </div>
                    <div>
                        <h4 class="text-lg font-bold mb-1">Best-in-class security</h4>
                        <p class="text-indigo-100 text-sm leading-relaxed">PCI-DSS Level 1 compliance and advanced fraud monitoring built-in.</p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://unpkg.com/lucide@latest"></script>
    <script>lucide.createIcons();</script>
</body>
</html>
