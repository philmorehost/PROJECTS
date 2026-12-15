<?php
// php-version/admin/config.php
require_once '../includes/functions.php';

if (!isLoggedIn() || !isAdmin()) redirect('../login.php');

$user = getAuthUser();
$pageTitle = 'Platform Config - Admin Hub';

$db = Database::connect();

// Handle Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = "Invalid security token";
    } elseif ($_POST['action'] === 'update_config') {
        $key = preg_replace('/[^a-zA-Z0-9_.-]/', '', (string)($_POST['key'] ?? ''));
        $value = (string)($_POST['value'] ?? '');
        $stepupProtectedKeys = [
            'paystack_secret_key',
            'paystack_test_secret_key',
            'paystack_public_key',
            'paystack_test_public_key',
            'active_provider',
            'provider_monnify_api_key','provider_monnify_secret_key','provider_monnify_contract_code',
            'provider_monnify_test_api_key','provider_monnify_test_secret_key','provider_monnify_test_contract_code',
            'provider_monnify_source_account','provider_monnify_test_source_account',
            'provider_flutterwave_live_secret','provider_flutterwave_test_secret','provider_flutterwave_webhook_hash',
            
            'automated_payouts_enabled',
            'merchant_api_enabled',
            'payout_api_enabled',
            'force_merchant_security_setup',
            'allow_custom_api_payout_bank',
            'smtp_pass',
            'smtp_password',
        ];

        $isSecretKey = (bool)(preg_match('/secret|password|pass|private_key|api_key|contract_code|webhook_hash|source_account/i', $key) || payhub_is_secret_config_key($key));
        $clearSecret = !empty($_POST['clear_secret']);

        if ($key === '') {
            $error_msg = 'Invalid configuration key.';
        } else {
            // 20-min grace: if master already unlocked within 1200s, skip per-key step-up
            $hasGrace = false;
            try {
                $eff = payhub_effective_security_user($user);
                $mid = (int)($eff['id'] ?? $user['id']);
                $unlockKey = '__payhub_stepup_unlocked_master_' . $mid;
                $unlockedAt = (int)($_SESSION[$unlockKey] ?? 0);
                if ($unlockedAt > 0 && (time() - $unlockedAt) < 1200) $hasGrace = true;
            } catch (\Throwable $e) {}
            if (!$hasGrace && in_array(strtolower($key), $stepupProtectedKeys, true) && !empty($user['security_pin'])) {
                $pin = trim((string)($_POST['stepup_pin'] ?? ($_POST['security_pin'] ?? '')));
                $totp = preg_replace('/\s+/', '', (string)($_POST['stepup_code'] ?? ($_POST['totp_code'] ?? ($_POST['auth_code'] ?? ($_POST['otp_code'] ?? '')))));
                $stepup = verify_admin_stepup($user, $pin, $totp, false);
                if (!$stepup['ok']) {
                    $error_msg = $stepup['error'];
                }
            }

            if (!isset($error_msg)) {
                if ($isSecretKey && $value === '' && !$clearSecret) {
                    $error_msg = "Enter a new secret value to update '{$key}', or check 'Clear stored secret' to remove it.";
                } elseif (!setConfig($key, $clearSecret && $isSecretKey ? '' : $value)) {
                    $error_msg = "Failed to save configuration key '{$key}'.";
                } else {
                    $GLOBALS['__payhub_config_cache'] = null;
                    $success_msg = "Configuration updated: " . $key;
                    $severity = in_array(strtolower($key), $stepupProtectedKeys, true) ? 'critical' : 'info';
                    log_security_event('admin_config_updated', "Updated config key: {$key}", $severity, (int)$user['id']);

                    $safeKeyHtml = htmlspecialchars($key, ENT_QUOTES, 'UTF-8');
                    $safeValHtml = $isSecretKey ? '[REDACTED]' : htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
                    @sendEmail($user['email'], "System Config Changed: {$key}", "<p>The system configuration for <strong>{$safeKeyHtml}</strong> has been updated to: <code>{$safeValHtml}</code></p>");
                    if ($key === 'sys_db_version') {
                        ensure_critical_tables(true);
                    }
                }
            }
        }
    } elseif ($_POST['action'] === 'update_gateway_batch') {
        // Modern grouped save: one PIN/OTP unlocks 20-min grace for all gateway keys
        $group = (string)($_POST['gateway_group'] ?? 'gateway');
        $allowedKeys = [
            'paystack' => ['paystack_secret_key','paystack_public_key','paystack_test_secret_key','paystack_test_public_key'],
            'monnify' => ['provider_monnify_api_key','provider_monnify_secret_key','provider_monnify_contract_code','provider_monnify_source_account','provider_monnify_test_api_key','provider_monnify_test_secret_key','provider_monnify_test_contract_code','provider_monnify_test_source_account'],
            'flutterwave' => ['provider_flutterwave_live_secret','provider_flutterwave_test_secret','provider_flutterwave_webhook_hash'],
            'squad' => ['provider_squad_live_secret','provider_squad_test_secret'],
            'fx' => ['provider_grey_api_key','provider_cleva_api_key','provider_dojah_api_key','provider_dojah_app_id'],
            'smtp' => ['smtp_host','smtp_port','smtp_user','smtp_pass','smtp_secure','smtp_from','admin_email','smtp_encryption'],
        ];
        $keysToSave = $allowedKeys[$group] ?? array_keys($allowedKeys['paystack'] + $allowedKeys['monnify'] + $allowedKeys['flutterwave']);
        // Step-up once per batch (respects 20-min grace via portal guard + local check)
        $hasGrace = false;
        try {
            $eff = payhub_effective_security_user($user);
            $mid = (int)($eff['id'] ?? $user['id']);
            $unlockKey = '__payhub_stepup_unlocked_master_' . $mid;
            $unlockedAt = (int)($_SESSION[$unlockKey] ?? 0);
            if ($unlockedAt > 0 && (time() - $unlockedAt) < 1200) $hasGrace = true;
        } catch (\Throwable $e) {}
        if (!$hasGrace && !empty($user['security_pin'])) {
            $pin = trim((string)($_POST['stepup_pin'] ?? ($_POST['security_pin'] ?? '')));
            $totp = preg_replace('/\s+/', '', (string)($_POST['stepup_code'] ?? ($_POST['totp_code'] ?? ($_POST['auth_code'] ?? ($_POST['otp_code'] ?? '')))));
            if ($pin === '' || $totp === '') {
                // Allow portal guard's session unlock to have already validated — check global
                $prev = $GLOBALS['__payhub_stepup_verified_request'] ?? null;
                if (empty($prev) || ($prev['user_id'] ?? 0) !== $mid) {
                    $error_msg = 'Security PIN + 6-digit code required for gateway keys (one unlock lasts 20 mins).';
                }
            } else {
                $stepup = verify_admin_stepup($user, $pin, $totp, false);
                if (!$stepup['ok']) $error_msg = $stepup['error'];
            }
        }
        if (!isset($error_msg)) {
            $saved = 0; $failed = [];
            foreach ($keysToSave as $k) {
                // Form sends cfg[<key>]; skip absent fields (means user left masked placeholder untouched)
                if (!isset($_POST['cfg'][$k])) continue;
                $raw = (string)$_POST['cfg'][$k];
                // Empty means keep existing (masked placeholder) — only clear if checkbox set
                $clearFlag = !empty($_POST['clear'][$k]);
                $isSecret = payhub_is_secret_config_key($k) || (bool)preg_match('/secret|password|pass|private_key|api_key|contract_code|webhook_hash|source_account/i', $k);
                if ($isSecret && $raw === '' && !$clearFlag) continue; // untouched secret -> skip
                $val = $clearFlag && $isSecret ? '' : $raw;
                if (!setConfig($k, $val)) $failed[] = $k; else $saved++;
            }
            if ($saved === 0 && empty($failed)) {
                $error_msg = 'No changes to save — enter new values or check Clear to remove.';
            } elseif (!empty($failed)) {
                $error_msg = 'Failed to save: ' . implode(', ', $failed);
            } else {
                $GLOBALS['__payhub_config_cache'] = null;
                $success_msg = ucfirst($group) . ' gateway saved — ' . $saved . ' key(s) updated. 20-min grace active.';
                log_security_event('admin_config_batch_updated', "Batch updated gateway group: {$group} ({$saved} keys)", 'critical', (int)$user['id']);
            }
        }
    } elseif ($_POST['action'] === 'update_company_identity') {
        $name = sanitize((string)($_POST['company_registered_name'] ?? ''));
        $rc = strtoupper(trim((string)($_POST['company_rc_number'] ?? '')));
        $tin = trim((string)($_POST['company_tin'] ?? ''));
        $hotline = trim((string)($_POST['company_hotline'] ?? ''));
        $addr = trim((string)($_POST['company_physical_address'] ?? ''));
        $email = strtolower(trim((string)($_POST['company_support_email'] ?? '')));
        $err = null;
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'Company support email is not a valid email address.';
        elseif ($hotline !== '' && !preg_match('/^[+0-9 ()-]{7,20}$/', $hotline)) $err = 'Company hotline looks invalid (7-20 digits/symbols).';
        elseif ($hotline !== '') {
            $digits = preg_replace('/[^0-9]/','',$hotline);
            if (strlen($digits) < 7 || strlen($digits) > 16) $err = 'Hotline must be 7-16 digits (with optional +/spaces).';
        }
        if ($err) { $error_msg = $err; }
        else {
            foreach (['company_registered_name'=>$name,'company_rc_number'=>$rc,'company_tin'=>$tin,'company_hotline'=>$hotline,'company_physical_address'=>$addr,'company_support_email'=>$email] as $k=>$v) setConfig($k, $v);
            $GLOBALS['__payhub_config_cache'] = null;
            $success_msg = 'Company identity updated and will appear on the landing page, About and footer.';
            log_security_event('admin_company_identity_updated', 'Admin updated company identity (name/RC/hotline/address)', 'info', (int)$user['id']);
        }
    } elseif ($_POST['action'] === 'update_support_whatsapp') {
        $rawNumber = trim((string)($_POST['support_whatsapp_number'] ?? ''));
        if ($rawNumber === '') {
            $number = '';
        } elseif (!preg_match('/^[+]?[- 0-9().]+$/', $rawNumber)) {
            $error_msg = 'Enter a WhatsApp number using digits and optional spaces, plus, brackets, or hyphens.';
            $number = null;
        } else {
            $number = preg_replace('/[^0-9]/', '', $rawNumber);
            if (strlen($number) < 7 || strlen($number) > 15) {
                $error_msg = 'Use the full international WhatsApp number (7–15 digits, including country code).';
                $number = null;
            }
        }
        if ($number !== null) {
            $stmt = $db->prepare("INSERT INTO config (`key`, `value`) VALUES ('support_whatsapp_number', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
            $stmt->execute([$number]);
            $success_msg = $number === '' ? 'Public WhatsApp contact has been cleared.' : 'Public WhatsApp contact number updated.';
        }
    } elseif ($_POST['action'] === 'update_logo') {
        if (isset($_FILES['site_logo']) && $_FILES['site_logo']['error'] === UPLOAD_ERR_OK) {
            $uploadErr = null;
            $logo_name = secure_upload_file(
                $_FILES['site_logo'],
                dirname(__DIR__) . '/uploads',
                'logo',
                ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'],
                2 * 1024 * 1024,
                $uploadErr
            );
            if ($logo_name !== null) {
                $stmt = $db->prepare("INSERT INTO config (`key`, `value`) VALUES ('site_logo', ?) ON DUPLICATE KEY UPDATE `value` = ?");
                $stmt->execute([$logo_name, $logo_name]);
                $success_msg = "Site logo updated successfully.";
            } else {
                $error_msg = $uploadErr ?: "Failed to upload logo.";
            }
        }
    } elseif ($_POST['action'] === 'update_profile') {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $name = sanitize($_POST['business_name'] ?? '');
        $currentPassword = (string)($_POST['current_password'] ?? '');
        $newPassword = (string)($_POST['password'] ?? '');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error_msg = "Please provide a valid email address.";
        } elseif (!password_verify($currentPassword, (string)$user['password_hash'])) {
            $error_msg = "Current password is required to update admin profile credentials.";
        } elseif ($newPassword !== '' && ($pwErr = validate_strong_password($newPassword)) !== null) {
            $error_msg = $pwErr;
        } else {
            if ($newPassword !== '') {
                $pass = password_hash($newPassword, PASSWORD_DEFAULT);
                $stmt = $db->prepare("UPDATE users SET email = ?, business_name = ?, password_hash = ? WHERE id = ?");
                $stmt->execute([$email, $name, $pass, $user['id']]);
                log_security_event('admin_password_changed', 'Admin updated password from Platform Config.', 'warning', (int)$user['id']);
            } else {
                $stmt = $db->prepare("UPDATE users SET email = ?, business_name = ? WHERE id = ?");
                $stmt->execute([$email, $name, $user['id']]);
            }
            $freshStmt = $db->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
            $freshStmt->execute([$user['id']]);
            $freshAdmin = $freshStmt->fetch(PDO::FETCH_ASSOC);
            if ($freshAdmin) {
                establish_authenticated_session($freshAdmin);
            }
            $success_msg = "Admin profile updated successfully.";
            $user = getAuthUser();
        }
    }
}

// Add newly-managed pricing defaults to existing installations without overwriting admin values.
$pricingDefaults = [
    'aggregator_local_fee_percent' => '1.5', 'aggregator_local_fee_flat' => '100',
    'aggregator_local_fee_cap' => '2000', 'aggregator_local_flat_waiver_below' => '2500',
    'aggregator_dva_fee_percent' => '1', 'aggregator_dva_fee_cap' => '300',
    'aggregator_international_fee_percent' => '3.9', 'aggregator_international_fee_flat' => '100',
    'active_provider' => 'paystack',
    'provider_monnify_api_key' => '', 'provider_monnify_secret_key' => '', 'provider_monnify_contract_code' => '',
    'provider_monnify_source_account' => '', 'provider_flutterwave_live_secret' => '', 'provider_flutterwave_webhook_hash' => '',
        'provider_dojah_api_key' => '', 'provider_dojah_app_id' => '',
    'kyc_match_threshold' => '75',
    'local_markup_percent' => '0', 'local_markup_flat' => '0', 'local_markup_cap' => '0',
    'international_markup_percent' => '0', 'international_markup_flat' => '0', 'international_markup_cap' => '0',
    'admin_email' => (string)($user['email'] ?? ''),
];
$seedPricing = $db->prepare("INSERT IGNORE INTO config (`key`, `value`) VALUES (?, ?)");
foreach ($pricingDefaults as $key => $value) $seedPricing->execute([$key, $value]);
$corporateDefaults = ['company_registered_name'=>'','company_rc_number'=>'','company_tin'=>'','company_hotline'=>'','company_physical_address'=>'','company_support_email'=> strtolower((string)($user['email'] ?? 'support@payhub.com.ng'))];
foreach ($corporateDefaults as $k=>$v) $seedPricing->execute([$k, $v]);

$stmt = $db->query("SELECT * FROM config ORDER BY `key` ASC");
$config = $stmt->fetchAll();
$configGroups = [
    'Gateway & API Credentials' => ['icon' => 'key-round', 'description' => 'Paystack keys and global API / security switches', 'items' => []],
    'Pricing & Markups' => ['icon' => 'credit-card', 'description' => 'Provider processing costs and PayHub margins', 'items' => []],
    'Payouts & Settlements' => ['icon' => 'landmark', 'description' => 'Payout controls, limits, tiers, and duties', 'items' => []],
    'Email & Webhooks' => ['icon' => 'send', 'description' => 'Notifications and integration endpoints', 'items' => []],
    'Site & System' => ['icon' => 'settings-2', 'description' => 'Branding and platform-wide preferences', 'items' => []],
    'Other Settings' => ['icon' => 'sliders-horizontal', 'description' => 'Additional configuration values', 'items' => []],
];
foreach ($config as $item) {
    $key = strtolower((string)$item['key']);
    if (preg_match('/^paystack_|active_provider|provider_|merchant_api|payout_api|allow_custom_api|force_merchant_security|gateway/', $key)) {
        $group = 'Gateway & API Credentials';
    } elseif (preg_match('/payout|settlement|stamp_duty|manual_payout|min_payout|max_daily/', $key)) {
        $group = 'Payouts & Settlements';
    } elseif (preg_match('/aggregator|markup|transaction_fee|international_fee|payment/', $key)) {
        $group = 'Pricing & Markups';
    } elseif (preg_match('/smtp|email|webhook/', $key)) {
        $group = 'Email & Webhooks';
    } elseif (preg_match('/site_|sys_|logo|name|timezone/', $key)) {
        $group = 'Site & System';
    } else {
        $group = 'Other Settings';
    }
    $configGroups[$group]['items'][] = $item;
}

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data>
    <?php include '../includes/sidebar.php'; ?>
    <main class="flex-1 flex flex-col min-w-0 overflow-hidden" x-data="{ editingKey: '', editingValue: '', searchQuery: '' }">
        <?php include '../includes/topbar.php'; ?>
        <div class="flex-1 overflow-y-auto p-4 sm:p-8">
            <?php if (isset($success_msg)): ?>
                <div role="status" class="mb-6 p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-100 font-medium">
                    <?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>
            <?php if (isset($error_msg)): ?>
                <div role="alert" class="mb-6 p-4 bg-rose-50 text-rose-700 rounded-2xl border border-rose-100 font-medium">
                    <?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <div class="mb-8 flex flex-col md:flex-row md:items-center justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-bold text-slate-900 mb-2">Platform Configuration</h1>
                    <p class="text-slate-500">A powerful key-value store to manage global platform settings</p>
                    <p class="mt-3 max-w-3xl rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"><strong>Pricing change:</strong> Provider processing costs are now passed through separately; confirmed provider transaction fees (Paystack/Monnify/Flutterwave) are used where available. Maintain the <code>aggregator_*</code> rate settings against your current provider agreement, then set <code>local_markup_percent</code>, <code>local_markup_flat</code> (and optional <code>local_markup_cap</code>) to define PayHub's margin. International equivalents are <code>international_markup_percent</code>, <code>international_markup_flat</code>, and <code>international_markup_cap</code>. These markup defaults are zero; choose the business margin you want before advertising a profit rate. The old <code>transaction_fee_*</code> / <code>international_fee_*</code> keys are legacy totals and are no longer used for live settlement deductions.</p>
                </div>
            </div>

            <div class="mb-8 p-6 bg-indigo-900 rounded-3xl text-white shadow-xl flex flex-col md:flex-row items-center justify-between gap-6">
                <div class="flex items-center gap-4">
                    <div class="w-12 h-12 bg-white/10 rounded-2xl flex items-center justify-center text-indigo-300">
                        <i data-lucide="webhook" class="w-6 h-6"></i>
                    </div>
                    <div>
                        <h3 class="font-bold">Required Webhook Configuration</h3>
                        <p class="text-indigo-200 text-xs">Copy this URL to your Paystack Dashboard (Settings -> API Keys & Webhooks)</p>
                    </div>
                </div>
                <div class="flex items-center gap-2 bg-black/20 p-3 rounded-xl border border-white/10 w-full md:w-auto">
                    <?php $webhookUrlSafe = htmlspecialchars(BASE_URL . 'webhook-paystack.php', ENT_QUOTES, 'UTF-8'); ?>
                    <code class="text-xs font-mono text-indigo-300 truncate"><?php echo $webhookUrlSafe; ?></code>
                    <button type="button" data-webhook-url="<?php echo $webhookUrlSafe; ?>" onclick="navigator.clipboard.writeText(this.dataset.webhookUrl); alert('Webhook URL copied!');" class="p-2 hover:bg-white/10 rounded-lg transition-colors"><i data-lucide="copy" class="w-4 h-4"></i></button>
                </div>
            </div>


            <!-- Active Provider Switch — Zero-Bug Aggregator -->
            <div class="mb-8 rounded-3xl border border-indigo-200 bg-white p-6 shadow-sm sm:p-8">
                <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4 mb-6">
                    <div>
                        <h2 class="text-xl font-extrabold text-slate-900 flex items-center gap-2"><i data-lucide="layers" class="w-5 h-5 text-indigo-600"></i> Active Settlement Provider — Live Switch</h2>
                        <p class="text-sm text-slate-500 mt-1">Choose which CBN-licensed PSSP settles new Naira checkouts. Old pending transactions still verify via their original provider. Switch is instant — no deploy.</p>
                    </div>
                    <span class="inline-flex items-center gap-2 px-4 py-2 rounded-full text-xs font-bold <?php $ap=getConfig('active_provider','paystack'); echo $ap==='paystack' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : ($ap==='monnify' ? 'bg-indigo-50 text-indigo-700 border border-indigo-200' : 'bg-amber-50 text-amber-700 border border-amber-200'); ?>">Active: <?php echo htmlspecialchars(ucfirst(getConfig('active_provider','paystack')),ENT_QUOTES,'UTF-8'); ?> • <a href="#provider-credentials" class="underline">Manage keys</a></span>
                </div>
                <form method="POST" class="flex flex-wrap items-center gap-3">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="action" value="update_config">
                    <input type="hidden" name="key" value="active_provider">
                    <?php $curProvider = getConfig('active_provider','paystack'); $opts=['paystack'=>'Paystack (default)','monnify'=>'Monnify (Moniepoint)','flutterwave'=>'Flutterwave']; ?>
                    <label class="text-sm font-semibold text-slate-700">Switch to:</label>
                    <select name="value" class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-2.5 text-sm font-semibold">
                        <?php foreach($opts as $k=>$label): ?>
                            <option value="<?php echo $k; ?>" <?php echo $curProvider===$k ? 'selected' : ''; ?>><?php echo $label; ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="rounded-xl bg-indigo-600 px-6 py-2.5 text-sm font-bold text-white hover:bg-indigo-700 shadow-sm">Switch Provider</button>
                    <span class="text-xs text-slate-500">New checkouts only. Webhooks for all 3 stay live.</span>
                </form>
                <div class="mt-6 grid md:grid-cols-3 gap-3 text-xs">
                    <?php
                    $providers = ['paystack'=>['label'=>'Paystack','desc'=>'Cards + DVA via Paystack (CBN PSSP, PCI L1)','color'=>'emerald'], 'monnify'=>['label'=>'Monnify','desc'=>'DVA king — Wema/Sterling/Moniepoint via Monnify','color'=>'indigo'], 'flutterwave'=>['label'=>'Flutterwave/Squad','desc'=>'Intl cards + bank rail — GTCO backed','color'=>'amber']];
                    foreach($providers as $pid=>$info):
                        $keysOk = false;
                        if($pid==='paystack') $keysOk = (getConfig('paystack_secret_key','')!=='' || getConfig('provider_paystack_live_secret','')!=='');
                        elseif($pid==='monnify') $keysOk = (getConfig('provider_monnify_api_key','')!=='' || getConfig('provider_monnify_test_api_key','')!=='');
                        else $keysOk = (getConfig('provider_flutterwave_live_secret','')!=='' || getConfig('provider_flutterwave_test_secret','')!=='');
                    ?>
                    <div class="rounded-2xl border p-4 <?php echo $curProvider===$pid ? 'border-'.$info['color'].'-200 bg-'.$info['color'].'-50/70' : 'border-slate-200 bg-slate-50'; ?>">
                        <div class="font-bold text-slate-900 flex items-center gap-2"><span class="w-2.5 h-2.5 rounded-full <?php echo $keysOk ? 'bg-emerald-500' : 'bg-amber-400'; ?>"></span> <?php echo $info['label']; ?> <?php echo $curProvider===$pid ? '<span class="px-2 py-0.5 rounded-full bg-slate-900 text-white text-[10px]">ACTIVE</span>' : ''; ?></div>
                        <p class="mt-1 text-slate-600 leading-relaxed"><?php echo $info['desc']; ?></p>
                        <p class="mt-2 text-[11px] <?php echo $keysOk ? 'text-emerald-700' : 'text-amber-700'; ?>"><?php echo $keysOk ? 'Keys configured' : 'Keys not set — add in Gateway Credentials below'; ?></p>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900"><strong>Webhooks:</strong> Keep all 3 URLs pasted in each dashboard: <code><?php echo htmlspecialchars(BASE_URL,ENT_QUOTES,'UTF-8'); ?>webhooks/webhook-paystack.php</code> • <code>webhook-monnify.php</code> • <code>webhook-flutterwave.php</code> (legacy <code>webhook-paystack.php</code> still works via symlink).</div>
            </div>

            <?php
// 20-min grace banner — one PIN/OTP unlocks all gateway saves for 20 mins
$__graceActive=false; $__graceUntil=0;
try { $effG=payhub_effective_security_user($user); $midG=(int)($effG['id']??$user['id']); $ugk='__payhub_stepup_unlocked_master_'.$midG; $ua=(int)($_SESSION[$ugk]??0); if($ua>0 && (time()-$ua)<1200){ $__graceActive=true; $__graceUntil=$ua+1200; } } catch(Throwable $e){}
?>
<?php if($__graceActive): ?>
<div class="mb-6 flex items-center gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
  <span class="flex h-8 w-8 items-center justify-center rounded-xl bg-emerald-600 text-white"><i data-lucide="shield-check" class="h-4 w-4"></i></span>
  <div><span class="font-bold">20-min unlock active</span> — PIN + OTP verified. You can save all gateway cards without re-entering code until <span class="font-mono font-bold"><?= date('H:i', $__graceUntil) ?></span> (<?= max(0, ceil(($__graceUntil-time())/60)) ?> min left).</div>
</div>
<?php endif; ?>

<!-- Modern Gateway Credentials — Grouped Cards -->
<div id="provider-credentials" class="mb-8">
  <div class="mb-4 flex flex-col md:flex-row md:items-center justify-between gap-3">
    <div>
      <h2 class="text-xl font-extrabold text-slate-900 flex items-center gap-2"><i data-lucide="key-round" class="h-5 w-5 text-indigo-600"></i> Gateway Credentials — One save per card</h2>
      <p class="text-sm text-slate-500 mt-1">Save grouped keys together. One successful PIN + 6-digit code unlocks <span class="font-bold text-slate-700">20 mins</span> of continuous saves — no repeated prompts.</p>
    </div>
    <span class="text-xs text-slate-500">Encrypted at rest (AES-256-GCM) • Never echoed back</span>
  </div>
  <?php
  // Helper to render a secret field with masked placeholder + reveal toggle + clear checkbox
  $renderSecretField = function($key, $label, $placeholder='Paste key...') {
      $raw = (string)getConfig($key,'');
      $health = payhub_secret_health_status($key);
      $hasVal = trim($raw) !== '';
      if ($hasVal && $health === 'unreadable_ciphertext') $masked = '⚠️ Vault changed — re-save required';
      elseif ($hasVal) { $masked = payhub_mask_key($raw); if ($masked==='Not configured'||$masked==='') $masked='••••••••••••'; }
      else $masked='';
      $isSet = $hasVal && $health !== 'unreadable_ciphertext';
      echo '<div class="space-y-1.5">';
      echo '<label class="text-xs font-bold text-slate-700 flex items-center gap-2">'.htmlspecialchars($label,ENT_QUOTES,'UTF-8');
      if($isSet) echo ' <span class="inline-flex items-center rounded-full bg-emerald-50 border border-emerald-200 px-2 py-0.5 text-[10px] font-bold text-emerald-700">● Set</span>';
      elseif($health==='unreadable_ciphertext') echo ' <span class="inline-flex items-center rounded-full bg-amber-50 border border-amber-200 px-2 py-0.5 text-[10px] font-bold text-amber-700">Re-save needed</span>';
      else echo ' <span class="inline-flex items-center rounded-full bg-slate-100 border border-slate-200 px-2 py-0.5 text-[10px] font-bold text-slate-500">Not set</span>';
      echo '</label>';
      // Show masked value with secure Reveal (PIN+OTP, 20-min grace shares unlock)
      if($masked!=='') {
        $safeKey = htmlspecialchars($key,ENT_QUOTES,'UTF-8');
        echo '<div class="flex items-center gap-2 text-xs font-mono text-slate-500 truncate" title="'.htmlspecialchars($masked,ENT_QUOTES,'UTF-8').'"><span id="masked-'.$safeKey.'">Current: '.htmlspecialchars($masked,ENT_QUOTES,'UTF-8').'</span>';
        if($isSet) { echo " <button type=\"button\" onclick=\"revealKey('".$safeKey."')\" class=\"ml-2 inline-flex items-center gap-1 rounded-lg bg-indigo-50 border border-indigo-200 px-2 py-0.5 text-[11px] font-bold text-indigo-700 hover:bg-indigo-600 hover:text-white\">Reveal</button> <span id=\"revealed-".$safeKey."\" class=\"hidden font-bold text-emerald-700\"></span>"; }
        echo '</div>';
      }
      echo '<div class="flex gap-2">';
      echo '<div class="relative flex-1"><input type="password" name="cfg['.htmlspecialchars($key,ENT_QUOTES,'UTF-8').']" placeholder="'.htmlspecialchars($hasVal ? 'Leave blank to keep •• or paste new' : $placeholder,ENT_QUOTES,'UTF-8').'" autocomplete="off" class="peer w-full rounded-xl border border-slate-200 bg-white px-4 py-2.5 pr-10 text-sm font-mono focus:border-indigo-400 focus:ring-4 focus:ring-indigo-100 outline-none">';
      echo '<button type="button" onclick="const i=this.previousElementSibling; i.type=i.type===\'password\'?\'text\':\'password\'; this.textContent=i.type===\'password\'?\'Show\':\'Hide\'" class="absolute right-2 top-1/2 -translate-y-1/2 text-xs font-bold text-indigo-600 hover:text-indigo-800 px-2 py-1 rounded">Show</button></div>';
      echo '<label class="shrink-0 inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-amber-700 hover:bg-amber-50 cursor-pointer"><input type="checkbox" name="clear['.htmlspecialchars($key,ENT_QUOTES,'UTF-8').']" value="1" class="rounded"> Clear</label>';
      echo '</div></div>';
  };
  $renderPlainField = function($key, $label, $placeholder='') {
      $val = (string)getConfig($key,'');
      $hasVal = trim($val) !== '';
      echo '<div class="space-y-1.5">';
      echo '<label class="text-xs font-bold text-slate-700">'.htmlspecialchars($label,ENT_QUOTES,'UTF-8');
      if($hasVal) echo ' <span class="ml-1 text-emerald-600 font-mono">• '.htmlspecialchars(substr($val,0,18).(strlen($val)>18?'…':''),ENT_QUOTES,'UTF-8').'</span>';
      echo '</label>';
      echo '<input type="text" name="cfg['.htmlspecialchars($key,ENT_QUOTES,'UTF-8').']" value="'.htmlspecialchars($val,ENT_QUOTES,'UTF-8').'" placeholder="'.htmlspecialchars($placeholder,ENT_QUOTES,'UTF-8').'" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-mono focus:border-indigo-400 focus:ring-4 focus:ring-indigo-100 outline-none">';
      echo '</div>';
  };
  ?>
  <div class="grid lg:grid-cols-2 gap-6">
    <!-- Paystack Card -->
    <form method="POST" class="rounded-[24px] border border-indigo-200 bg-white p-6 shadow-sm">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(),ENT_QUOTES,'UTF-8') ?>">
      <input type="hidden" name="action" value="update_gateway_batch">
      <input type="hidden" name="gateway_group" value="paystack">
      <div class="flex items-center justify-between mb-4">
        <div class="flex items-center gap-3"><span class="flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-600 text-white"><i data-lucide="credit-card" class="h-5 w-5"></i></span><div><h3 class="font-extrabold text-slate-900">Paystack</h3><p class="text-xs text-slate-500">CBN PSSP • Cards + DVA</p></div></div>
        <span class="text-xs font-bold px-3 py-1 rounded-full bg-emerald-50 border border-emerald-200 text-emerald-700"><?= getConfig('paystack_secret_key','')!==''||getConfig('paystack_public_key','')!=='' ? 'Configured' : 'Not set' ?></span>
      </div>
      <div class="space-y-4">
        <?php $renderSecretField('paystack_secret_key','Live Secret Key (sk_live_...)','sk_live_...'); ?>
        <?php $renderSecretField('paystack_public_key','Live Public Key (pk_live_...)','pk_live_...'); ?>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <?php $renderSecretField('paystack_test_secret_key','Test Secret (sk_test_...)','sk_test_...'); ?>
          <?php $renderSecretField('paystack_test_public_key','Test Public (pk_test_...)','pk_test_...'); ?>
        </div>
      </div>
      <div class="mt-4 grid grid-cols-2 gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
        <label class="text-xs font-bold text-slate-600">PIN (4-digit) <input type="password" name="stepup_pin" maxlength="4" pattern="\d{4}" placeholder="<?= $__graceActive ? 'Grace active' : '••••' ?>" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-mono"></label>
        <label class="text-xs font-bold text-slate-600">OTP / Authenticator <input type="text" name="stepup_code" maxlength="6" placeholder="<?= $__graceActive ? 'Not needed' : '6-digit' ?>" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-mono"></label>
        <p class="col-span-2 text-[11px] text-slate-500">One unlock lasts 20 mins for all cards. After unlock, leave blank.</p>
      </div>
      <button type="submit" class="mt-4 w-full rounded-xl bg-indigo-600 py-3 text-sm font-bold text-white hover:bg-indigo-700">Save Paystack Keys</button>
    </form>

    <!-- Monnify Card -->
    <form method="POST" class="rounded-[24px] border border-indigo-200 bg-white p-6 shadow-sm">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(),ENT_QUOTES,'UTF-8') ?>">
      <input type="hidden" name="action" value="update_gateway_batch">
      <input type="hidden" name="gateway_group" value="monnify">
      <div class="flex items-center justify-between mb-4">
        <div class="flex items-center gap-3"><span class="flex h-10 w-10 items-center justify-center rounded-xl bg-indigo-600 text-white"><i data-lucide="landmark" class="h-5 w-5"></i></span><div><h3 class="font-extrabold text-slate-900">Monnify</h3><p class="text-xs text-slate-500">DVA • Wema / Sterling / Moniepoint</p></div></div>
        <span class="text-xs font-bold px-3 py-1 rounded-full <?= getConfig('provider_monnify_api_key','')!==''||getConfig('provider_monnify_test_api_key','')!=='' ? 'bg-emerald-50 border border-emerald-200 text-emerald-700' : 'bg-amber-50 border border-amber-200 text-amber-700' ?>"><?= getConfig('provider_monnify_api_key','')!==''||getConfig('provider_monnify_test_api_key','')!=='' ? 'Configured' : 'Not set' ?></span>
      </div>
      <div class="space-y-4">
        <div class="rounded-xl bg-slate-50 border border-slate-200 p-3">
          <p class="text-xs font-extrabold text-slate-700 mb-2">Live</p>
          <?php $renderSecretField('provider_monnify_api_key','API Key','MFY_...'); ?>
          <?php $renderSecretField('provider_monnify_secret_key','Secret Key','...'); ?>
          <?php $renderSecretField('provider_monnify_contract_code','Contract Code','...'); ?>
          <?php $renderSecretField('provider_monnify_source_account','Source Wallet/Account','...'); ?>
        </div>
        <div class="rounded-xl bg-slate-50 border border-slate-200 p-3">
          <p class="text-xs font-extrabold text-slate-700 mb-2">Test / Sandbox</p>
          <?php $renderSecretField('provider_monnify_test_api_key','Test API Key','...'); ?>
          <?php $renderSecretField('provider_monnify_test_secret_key','Test Secret','...'); ?>
          <?php $renderSecretField('provider_monnify_test_contract_code','Test Contract','...'); ?>
          <?php $renderSecretField('provider_monnify_test_source_account','Test Source','...'); ?>
        </div>
      </div>
      <div class="mt-4 grid grid-cols-2 gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
        <label class="text-xs font-bold text-slate-600">PIN <input type="password" name="stepup_pin" maxlength="4" placeholder="<?= $__graceActive ? 'Grace active' : '••••' ?>" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"></label>
        <label class="text-xs font-bold text-slate-600">OTP <input type="text" name="stepup_code" maxlength="6" placeholder="<?= $__graceActive ? 'Not needed' : '6-digit' ?>" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"></label>
      </div>
      <button type="submit" class="mt-4 w-full rounded-xl bg-indigo-600 py-3 text-sm font-bold text-white hover:bg-indigo-700">Save Monnify Keys</button>
    </form>

    <!-- Flutterwave Card -->
    <form method="POST" class="rounded-[24px] border border-amber-200 bg-white p-6 shadow-sm">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(),ENT_QUOTES,'UTF-8') ?>">
      <input type="hidden" name="action" value="update_gateway_batch">
      <input type="hidden" name="gateway_group" value="flutterwave">
      <div class="flex items-center gap-3 mb-4"><span class="flex h-10 w-10 items-center justify-center rounded-xl bg-amber-500 text-white"><i data-lucide="zap" class="h-5 w-5"></i></span><div><h3 class="font-extrabold text-slate-900">Flutterwave</h3><p class="text-xs text-slate-500">Intl cards • v3</p></div></div>
      <?php $renderSecretField('provider_flutterwave_live_secret','Live Secret (FLWSECK-...)','FLWSECK-...'); ?>
      <?php $renderSecretField('provider_flutterwave_test_secret','Test Secret','FLWSECK_TEST-...'); ?>
      <?php $renderSecretField('provider_flutterwave_webhook_hash','Webhook hash (verif-hash)','...'); ?>
      <div class="mt-4 grid grid-cols-2 gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
        <label class="text-xs font-bold text-slate-600">PIN <input type="password" name="stepup_pin" maxlength="4" placeholder="<?= $__graceActive ? 'Grace active' : '••••' ?>" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"></label>
        <label class="text-xs font-bold text-slate-600">OTP <input type="text" name="stepup_code" maxlength="6" placeholder="<?= $__graceActive ? 'Not needed' : '6-digit' ?>" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"></label>
      </div>
      <button type="submit" class="mt-4 w-full rounded-xl bg-slate-900 py-3 text-sm font-bold text-white hover:bg-black">Save Flutterwave Keys</button>
    </form>

    <!-- Squad Card -->
    <form method="POST" class="rounded-[24px] border border-slate-200 bg-white p-6 shadow-sm">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(),ENT_QUOTES,'UTF-8') ?>">
      <input type="hidden" name="action" value="update_gateway_batch">
      <input type="hidden" name="gateway_group" value="squad">
      <div class="flex items-center gap-3 mb-4"><span class="flex h-10 w-10 items-center justify-center rounded-xl bg-slate-900 text-white"><i data-lucide="shield" class="h-5 w-5"></i></span><div><h3 class="font-extrabold text-slate-900">Squad (GTCO)</h3><p class="text-xs text-slate-500">Alternative rail</p></div></div>
      <?php $renderSecretField('provider_squad_live_secret','Live Secret','...'); ?>
      <?php $renderSecretField('provider_squad_test_secret','Test Secret','...'); ?>
      <div class="mt-4 grid grid-cols-2 gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
        <label class="text-xs font-bold text-slate-600">PIN <input type="password" name="stepup_pin" maxlength="4" placeholder="<?= $__graceActive ? 'Grace active' : '••••' ?>" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"></label>
        <label class="text-xs font-bold text-slate-600">OTP <input type="text" name="stepup_code" maxlength="6" placeholder="<?= $__graceActive ? 'Not needed' : '6-digit' ?>" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"></label>
      </div>
      <button type="submit" class="mt-4 w-full rounded-xl bg-slate-900 py-3 text-sm font-bold text-white">Save Squad Keys</button>
    </form>

    <!-- FX / Dojah Card -->
    <form method="POST" class="rounded-[24px] border border-slate-200 bg-white p-6 shadow-sm lg:col-span-2">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(),ENT_QUOTES,'UTF-8') ?>">
      <input type="hidden" name="action" value="update_gateway_batch">
      <input type="hidden" name="gateway_group" value="fx">
      <div class="flex items-center gap-3 mb-4"><span class="flex h-10 w-10 items-center justify-center rounded-xl bg-white border border-slate-200 text-slate-700"><i data-lucide="globe" class="h-5 w-5"></i></span><div><h3 class="font-extrabold text-slate-900">FX / KYC Providers</h3><p class="text-xs text-slate-500">Grey • Cleva • Dojah — optional</p></div></div>
      <div class="grid md:grid-cols-2 gap-4">
        <?php $renderSecretField('provider_grey_api_key','Grey API Key','...'); ?>
        <?php $renderSecretField('provider_cleva_api_key','Cleva API Key','...'); ?>
        <?php $renderSecretField('provider_dojah_api_key','Dojah API Key','...'); ?>
        <?php $renderSecretField('provider_dojah_app_id','Dojah App ID','...'); ?>
      </div>
      <div class="mt-4 grid grid-cols-2 gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3 max-w-md">
        <label class="text-xs font-bold text-slate-600">PIN <input type="password" name="stepup_pin" maxlength="4" placeholder="<?= $__graceActive ? 'Grace active' : '••••' ?>" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"></label>
        <label class="text-xs font-bold text-slate-600">OTP <input type="text" name="stepup_code" maxlength="6" placeholder="<?= $__graceActive ? 'Not needed' : '6-digit' ?>" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"></label>
      </div>
      <button type="submit" class="mt-4 w-full md:w-auto rounded-xl bg-slate-900 px-8 py-3 text-sm font-bold text-white">Save FX Keys</button>
    </form>

    <!-- SMTP / Email Card -->
    <form method="POST" class="rounded-[24px] border border-emerald-200 bg-white p-6 shadow-sm lg:col-span-2">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(),ENT_QUOTES,'UTF-8') ?>">
      <input type="hidden" name="action" value="update_gateway_batch">
      <input type="hidden" name="gateway_group" value="smtp">
      <div class="flex items-center gap-3 mb-4"><span class="flex h-10 w-10 items-center justify-center rounded-xl bg-emerald-600 text-white"><i data-lucide="mail" class="h-5 w-5"></i></span><div><h3 class="font-extrabold text-slate-900">SMTP / Email</h3><p class="text-xs text-slate-500">Transactional email • Admin alerts • OTP delivery</p></div><span class="ml-auto text-xs font-bold px-3 py-1 rounded-full <?= getConfig('smtp_host','')!=='' ? 'bg-emerald-50 border border-emerald-200 text-emerald-700' : 'bg-amber-50 border border-amber-200 text-amber-700' ?>"><?= getConfig('smtp_host','')!=='' ? 'Configured' : 'Not set' ?></span></div>
      <div class="grid md:grid-cols-3 gap-4">
        <?php $renderPlainField('smtp_host','SMTP Host','mail.payhub.com.ng'); ?>
        <?php $renderPlainField('smtp_port','Port','465 or 587'); ?>
        <?php $renderPlainField('smtp_secure','Encryption','ssl / tls (auto if blank)'); ?>
      </div>
      <div class="grid md:grid-cols-2 gap-4 mt-4">
        <?php $renderPlainField('smtp_user','SMTP Username / Email','noreply@payhub.com.ng'); ?>
        <?php $renderSecretField('smtp_pass','SMTP Password','••••••••'); ?>
      </div>
      <div class="grid md:grid-cols-2 gap-4 mt-4">
        <?php $renderPlainField('smtp_from','From Address','noreply@payhub.com.ng'); ?>
        <?php $renderPlainField('admin_email','Admin Notification Email','admin@payhub.com.ng'); ?>
      </div>
      <p class="mt-3 text-xs text-slate-500">Host/port/user are plain; password is encrypted & Reveal-protected.</p>
      <div class="mt-4 grid grid-cols-2 gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3 max-w-md">
        <label class="text-xs font-bold text-slate-600">PIN <input type="password" name="stepup_pin" maxlength="4" placeholder="<?= $__graceActive ? 'Grace active' : '••••' ?>" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"></label>
        <label class="text-xs font-bold text-slate-600">OTP <input type="text" name="stepup_code" maxlength="6" placeholder="<?= $__graceActive ? 'Not needed' : '6-digit' ?>" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"></label>
      </div>
      <button type="submit" class="mt-4 w-full md:w-auto rounded-xl bg-emerald-600 px-8 py-3 text-sm font-bold text-white hover:bg-emerald-700">Save SMTP Settings</button>
    </form>
  </div>
  <p class="mt-3 text-xs text-slate-500">Tip: Leave any field blank to keep its current value. Check <span class="font-bold">Clear</span> to delete a key. One unlock covers all cards for 20 mins — save Paystack, then immediately save Monnify without re-entering code.</p>
</div>

<div class="mb-8 max-w-7xl rounded-3xl border border-emerald-200 bg-white p-6 shadow-sm sm:p-8">


                <div class="flex flex-col gap-5 md:flex-row md:items-center md:justify-between">
                    <div class="max-w-xl">
                        <div class="flex items-center gap-3"><span class="flex h-11 w-11 items-center justify-center rounded-2xl bg-emerald-50 text-emerald-700"><i data-lucide="message-circle" class="h-5 w-5"></i></span><div><h2 class="font-extrabold text-slate-900">Public support WhatsApp</h2><p class="text-xs text-slate-500">Destination for enquiries submitted from the public support page.</p></div></div>
                        <p class="mt-3 text-xs leading-relaxed text-slate-500">Enter the complete international number, including country code, without needing a WhatsApp prefix. The visitor reviews and sends their prepared message in WhatsApp.</p>
                    </div>
                    <form method="POST" class="flex w-full flex-col gap-2 sm:flex-row md:max-w-lg">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="action" value="update_support_whatsapp">
                        <label class="sr-only" for="support-whatsapp-number">WhatsApp number with country code</label>
                        <input id="support-whatsapp-number" type="tel" name="support_whatsapp_number" value="<?php echo htmlspecialchars(getConfig('support_whatsapp_number'), ENT_QUOTES, 'UTF-8'); ?>" placeholder="+2348012345678" autocomplete="tel" class="min-w-0 flex-1 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm outline-none focus:border-emerald-400 focus:ring-4 focus:ring-emerald-100">
                        <button type="submit" class="rounded-xl bg-emerald-600 px-5 py-3 text-sm font-bold text-white hover:bg-emerald-700">Save number</button>
                    </form>
                </div>
            </div>

            <div class="max-w-7xl">
                <div class="flex flex-wrap gap-4 mb-8">
                    <div class="flex items-center gap-4 p-4 bg-white rounded-3xl border border-slate-200 shadow-sm w-fit">
                        <div class="flex flex-col">
                            <span class="text-xs font-bold text-slate-900">Manual / API Payout Review</span>
                            <span class="text-[10px] text-slate-500">Scheduled automated settlements follow their own review setting</span>
                        </div>
                        <?php $globalPayoutReview = getConfig('global_payout_review') === '1'; ?>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                            <input type="hidden" name="action" value="update_config">
                            <input type="hidden" name="key" value="global_payout_review">
                            <input type="hidden" name="value" value="<?php echo $globalPayoutReview ? '0' : '1'; ?>">
                            <button type="submit" class="w-12 h-6 rounded-full transition-all relative <?php echo $globalPayoutReview ? 'bg-indigo-600' : 'bg-slate-300'; ?>">
                                <div class="absolute top-1 w-4 h-4 bg-white rounded-full transition-all <?php echo $globalPayoutReview ? 'left-7' : 'left-1'; ?>"></div>
                            </button>
                        </form>
                    </div>

                    <div class="flex items-center gap-4 p-4 bg-white rounded-3xl border border-slate-200 shadow-sm w-fit">
                        <div class="flex flex-col">
                            <span class="text-xs font-bold text-slate-900">Manual Payout Status</span>
                            <span class="text-[10px] text-slate-500">Toggle manual payouts on/off</span>
                        </div>
                        <?php $manualPayoutEnabled = getConfig('manual_payout_enabled', '1') === '1'; ?>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                            <input type="hidden" name="action" value="update_config">
                            <input type="hidden" name="key" value="manual_payout_enabled">
                            <input type="hidden" name="value" value="<?php echo $manualPayoutEnabled ? '0' : '1'; ?>">
                            <button type="submit" class="w-12 h-6 rounded-full transition-all relative <?php echo $manualPayoutEnabled ? 'bg-emerald-600' : 'bg-slate-300'; ?>">
                                <div class="absolute top-1 w-4 h-4 bg-white rounded-full transition-all <?php echo $manualPayoutEnabled ? 'left-7' : 'left-1'; ?>"></div>
                            </button>
                        </form>
                    </div>

                    <div class="flex items-center gap-4 p-4 bg-white rounded-3xl border border-slate-200 shadow-sm w-fit">
                        <div class="flex flex-col">
                            <span class="text-xs font-bold text-rose-600">Global Payout Service</span>
                            <span class="text-[10px] text-slate-500">Enable/Disable ALL payouts</span>
                        </div>
                        <?php $payoutEnabled = getConfig('payout_enabled', '1') === '1'; ?>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                            <input type="hidden" name="action" value="update_config">
                            <input type="hidden" name="key" value="payout_enabled">
                            <input type="hidden" name="value" value="<?php echo $payoutEnabled ? '0' : '1'; ?>">
                            <button type="submit" class="w-12 h-6 rounded-full transition-all relative <?php echo $payoutEnabled ? 'bg-emerald-600' : 'bg-rose-500'; ?>">
                                <div class="absolute top-1 w-4 h-4 bg-white rounded-full transition-all <?php echo $payoutEnabled ? 'left-7' : 'left-1'; ?>"></div>
                            </button>
                        </form>
                    </div>

                    <div class="flex items-center gap-4 p-4 bg-white rounded-3xl border border-slate-200 shadow-sm w-fit">
                        <div class="flex flex-col">
                            <span class="text-xs font-bold text-slate-900">24h Manual Payout Limit</span>
                            <span class="text-[10px] text-slate-500">Max requests per merchant</span>
                        </div>
                        <form method="POST" class="flex items-center gap-2">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="update_config">
                            <input type="hidden" name="key" value="max_manual_payouts_limit">
                            <input type="number" name="value" value="<?php echo htmlspecialchars((string)getConfig('max_manual_payouts_limit', '1'), ENT_QUOTES, 'UTF-8'); ?>" class="w-12 px-2 py-1 bg-slate-50 border border-slate-200 rounded text-xs font-bold text-center">
                            <button type="submit" class="p-1 bg-indigo-600 text-white rounded hover:bg-indigo-700 transition-colors">
                                <i data-lucide="check" class="w-3 h-3"></i>
                            </button>
                        </form>
                    </div>
                </div>

            <details class="mb-8 rounded-2xl border border-slate-200 bg-white overflow-hidden">
  <summary class="cursor-pointer px-6 py-4 font-bold text-slate-900 flex items-center gap-2">Advanced — Raw key/value library (legacy) <span class="ml-auto text-xs font-normal text-slate-500">Click to expand</span></summary>
  <div class="p-6 border-t">
<div class="grid lg:grid-cols-3 gap-8 max-w-7xl items-start">
                <div class="lg:col-span-2 space-y-8">
                    <div class="bg-white p-6 sm:p-8 rounded-[2rem] border border-slate-200 shadow-sm">
                        <div class="mb-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div>
                                <h2 class="text-lg font-bold text-slate-900">Configuration library</h2>
                                <p class="text-xs text-slate-500">Browse grouped settings or search by key.</p>
                            </div>
                            <label class="relative block w-full sm:w-72">
                                <i data-lucide="search" class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400"></i>
                                <input type="search" x-model="searchQuery" placeholder="Search settings..." class="w-full pl-10 pr-4 py-3 rounded-xl bg-slate-50 border border-slate-200 text-sm outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-400">
                            </label>
                        </div>
                        <div class="grid xl:grid-cols-2 gap-5 mb-10 items-start">
                            <?php foreach ($configGroups as $groupName => $group): ?>
                                <?php if (!$group['items']) continue; ?>
                                <section class="rounded-2xl border border-slate-200 bg-white overflow-hidden">
                                    <header class="flex items-center gap-3 px-5 py-4 bg-slate-50 border-b border-slate-100">
                                        <span class="w-10 h-10 shrink-0 rounded-xl bg-indigo-100 text-indigo-700 flex items-center justify-center"><i data-lucide="<?php echo htmlspecialchars($group['icon'], ENT_QUOTES, 'UTF-8'); ?>" class="w-5 h-5"></i></span>
                                        <div class="min-w-0"><h3 class="font-bold text-slate-900"><?php echo htmlspecialchars($groupName, ENT_QUOTES, 'UTF-8'); ?></h3><p class="text-[11px] text-slate-500"><?php echo htmlspecialchars($group['description'], ENT_QUOTES, 'UTF-8'); ?></p></div>
                                        <span class="ml-auto shrink-0 text-xs font-bold text-slate-500 bg-white border border-slate-200 rounded-full px-2.5 py-1"><?php echo count($group['items']); ?></span>
                                    </header>
                                    <div class="p-3 space-y-2">
                                        <?php foreach ($group['items'] as $c): ?>
                                            <?php
                                                $keyText = (string)($c['key'] ?? '');
                                                $rawValue = (string)($c['value'] ?? '');
                                                $secretSetting = (bool)(preg_match('/secret|password|pass|private_key|api_key|contract_code|webhook_hash|source_account/i', $keyText) || payhub_is_secret_config_key($keyText));
                                                $isPasswordField = (bool)preg_match('/password|pass/i', $keyText);
                                                // Decrypt health: show readable status vs unreadable ciphertext
                                                $health = payhub_secret_health_status($keyText);
                                                $hasStoredValue = trim($rawValue) !== '';
                                                if ($secretSetting) {
                                                    if (!$hasStoredValue) {
                                                        $displayValue = 'Not set';
                                                    } elseif ($health === 'unreadable_ciphertext') {
                                                        $displayValue = 'Key re-save required (vault changed)';
                                                    } elseif ($isPasswordField) {
                                                        $displayValue = '••••••••••••';
                                                    } else {
                                                        $masked = function_exists('payhub_mask_key') ? payhub_mask_key($rawValue) : '••••••••••••';
                                                        if ($masked === 'Not configured' || $masked === '') $masked = '••••••••••••';
                                                        $displayValue = $masked;
                                                    }
                                                } else {
                                                    $displayValue = $hasStoredValue ? $rawValue : 'Not set';
                                                }
                                                $initialEditValue = $secretSetting ? '' : $rawValue;
                                            ?>
                                            <article
                                                data-search-key="<?php echo htmlspecialchars(strtolower($keyText), ENT_QUOTES, 'UTF-8'); ?>"
                                                x-show="!searchQuery || $el.dataset.searchKey.includes(searchQuery.toLowerCase())"
                                                class="flex items-center justify-between gap-3 p-3.5 rounded-xl border border-slate-100 hover:border-indigo-200 hover:bg-indigo-50/40 transition-colors"
                                            >
                                                <div class="min-w-0 flex-1 overflow-hidden">
                                                    <div class="flex flex-wrap items-center gap-1.5">
                                                        <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400 break-all"><?php echo htmlspecialchars($keyText, ENT_QUOTES, 'UTF-8'); ?></p>
                                                        <?php if ($secretSetting): ?>
                                                            <span class="inline-flex items-center rounded-full bg-amber-50 border border-amber-200 px-2 py-0.5 text-[9px] font-bold uppercase tracking-wide text-amber-700">Encrypted</span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <p class="mt-1 text-sm font-mono <?php echo $hasStoredValue ? 'text-slate-800 truncate' : 'text-slate-400'; ?>" title="<?php echo htmlspecialchars($displayValue, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($displayValue, ENT_QUOTES, 'UTF-8'); ?></p>
                                                </div>
                                                <button
                                                    type="button"
                                                    data-config-key="<?php echo htmlspecialchars($keyText, ENT_QUOTES, 'UTF-8'); ?>"
                                                    data-config-val="<?php echo htmlspecialchars($initialEditValue, ENT_QUOTES, 'UTF-8'); ?>"
                                                    @click="editingKey = $el.dataset.configKey; editingValue = $el.dataset.configVal; $nextTick(() => document.getElementById('configEditor').scrollIntoView({behavior:'smooth', block:'center'}))"
                                                    class="shrink-0 inline-flex items-center gap-1 rounded-lg bg-white border border-slate-200 px-3 py-2 text-xs font-bold text-indigo-700 hover:bg-indigo-600 hover:text-white hover:border-indigo-600 transition-colors"
                                                ><i data-lucide="pencil" class="w-3 h-3"></i> Edit</button>
                                            </article>
                                        <?php endforeach; ?>
                                    </div>
                                </section>
                            <?php endforeach; ?>
                        </div>

                        <div id="configEditor" class="bg-slate-900 p-6 sm:p-8 rounded-3xl text-white shadow-xl shadow-indigo-900/20">
                            <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
                                <h3 class="font-bold flex items-center gap-2">
                                    <i data-lucide="settings" class="text-indigo-400 w-5 h-5"></i>
                                    Update Configuration
                                </h3>
                                <div class="flex flex-wrap items-center gap-2 text-xs">
                                    <a href="api-manager.php" class="inline-flex items-center gap-1 rounded-lg bg-slate-800 border border-slate-700 px-3 py-1.5 text-indigo-300 hover:bg-slate-700 transition-colors">API Manager</a>
                                    <a href="email-settings.php" class="inline-flex items-center gap-1 rounded-lg bg-slate-800 border border-slate-700 px-3 py-1.5 text-indigo-300 hover:bg-slate-700 transition-colors">SMTP Settings</a>
                                    <a href="cron-manager.php" class="inline-flex items-center gap-1 rounded-lg bg-slate-800 border border-slate-700 px-3 py-1.5 text-indigo-300 hover:bg-slate-700 transition-colors">Cron Manager</a>
                                </div>
                            </div>
                            <form method="POST" class="space-y-6">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="action" value="update_config">
                                <div class="grid md:grid-cols-2 gap-6">
                                    <div>
                                        <label class="block text-xs font-bold text-slate-400 uppercase mb-2">Configuration Key</label>
                                        <input type="text" name="key" x-model="editingKey" placeholder="e.g. payout_fee" class="w-full px-4 py-3 bg-slate-800 border border-slate-700 rounded-xl focus:ring-2 focus:ring-indigo-500 outline-none text-sm font-mono">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-bold text-slate-400 uppercase mb-2">New Value</label>
                                        <input :type="/secret|password|pass|private_key|api_key|contract_code|webhook_hash|source_account/i.test(editingKey) ? 'password' : 'text'" type="text" name="value" x-model="editingValue" :placeholder="/secret|password|pass|private_key|api_key|contract_code|webhook_hash|source_account/i.test(editingKey) ? 'Enter new secret value (encrypted at rest)...' : 'Enter value...'" autocomplete="off" class="w-full px-4 py-3 bg-slate-800 border border-slate-700 rounded-xl focus:ring-2 focus:ring-indigo-500 outline-none text-sm font-mono">
                                    </div>
                                </div>
                                <div x-show="/secret|password|pass|private_key|api_key|contract_code|webhook_hash|source_account/i.test(editingKey)" x-cloak class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 rounded-xl bg-slate-800/80 border border-slate-700 px-4 py-3 text-xs text-slate-300">
                                    <span>Secret credentials are encrypted at rest with AES-256-GCM and never echoed back to the browser.</span>
                                    <label class="inline-flex items-center gap-2 shrink-0 cursor-pointer text-amber-300 font-semibold">
                                        <input type="checkbox" name="clear_secret" value="1" class="rounded border-slate-600 bg-slate-900 text-amber-500 focus:ring-amber-500">
                                        Clear stored secret
                                    </label>
                                </div>
                                <button type="submit" class="w-full bg-indigo-600 text-white py-4 rounded-xl font-bold hover:bg-indigo-700 transition-all">Update Platform Setting</button>
                            </form>
                        </div>
                    </div>
                </div>

                </div></div></details>
                <div class="lg:col-span-1 space-y-8">
                    <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm">
                        <h3 class="font-bold text-slate-900 mb-6 flex items-center gap-2">
                            <i data-lucide="user" class="text-indigo-600 w-5 h-5"></i>
                            Admin Profile
                        </h3>
                        <form method="POST" class="space-y-4">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="update_profile">
                            <div>
                                <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Display Name</label>
                                <input type="text" name="business_name" value="<?php echo htmlspecialchars((string)($user['business_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20 text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Email Address</label>
                                <input type="email" name="email" value="<?php echo htmlspecialchars((string)($user['email'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20 text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-500 uppercase mb-2">Current Password (Required)</label>
                                <input type="password" name="current_password" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20 text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-500 uppercase mb-2">New Password (leave blank to keep current)</label>
                                <input type="password" name="password" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl outline-none focus:ring-2 focus:ring-indigo-500/20 text-sm">
                            </div>
                            <button type="submit" class="w-full bg-slate-900 text-white py-3 rounded-xl font-bold text-sm hover:bg-slate-800 transition-all">Update Profile</button>
                        </form>
                    </div>

                    <?php $ci_name=getConfig('company_registered_name',''); $ci_rc=getConfig('company_rc_number',''); $ci_tin=getConfig('company_tin',''); $ci_hot=getConfig('company_hotline',''); $ci_addr=getConfig('company_physical_address',''); $ci_mail=getConfig('company_support_email', getConfig('admin_email','')); ?>
                    <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm">
                        <h3 class="font-bold text-slate-900 mb-4 flex items-center gap-2"><i data-lucide="building-2" class="w-5 h-5 text-indigo-600"></i> Company identity (public trust)</h3>
                        <p class="text-xs text-slate-500 mb-4">Admin-editable business details shown on the <a href="../index.php" class="text-indigo-600 underline">landing page</a>, <a href="../about.php" class="text-indigo-600 underline">About Us</a> and site footer. Addresses Gemini audit: RC + address + hotline visible without code deploy.</p>
                        <form method="POST" class="space-y-3">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES,'UTF-8'); ?>">
                            <input type="hidden" name="action" value="update_company_identity">
                            <div><label class="text-xs font-bold text-slate-500 uppercase">Registered name (CAC) *</label><input type="text" name="company_registered_name" value="<?php echo htmlspecialchars((string)$ci_name,ENT_QUOTES,'UTF-8'); ?>" placeholder="e.g. Your Company Ltd — set your CAC name" class="w-full mt-1 px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm"></div>
                            <div class="grid grid-cols-2 gap-3">
                                <div><label class="text-xs font-bold text-slate-500 uppercase">RC / BN</label><input type="text" name="company_rc_number" value="<?php echo htmlspecialchars((string)$ci_rc,ENT_QUOTES,'UTF-8'); ?>" placeholder="RC 1234567" class="w-full mt-1 px-3 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm"></div>
                                <div><label class="text-xs font-bold text-slate-500 uppercase">TIN</label><input type="text" name="company_tin" value="<?php echo htmlspecialchars((string)$ci_tin,ENT_QUOTES,'UTF-8'); ?>" placeholder="Optional" class="w-full mt-1 px-3 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm"></div>
                            </div>
                            <div class="grid grid-cols-2 gap-3">
                                <div><label class="text-xs font-bold text-slate-500 uppercase">Hotline</label><input type="tel" name="company_hotline" value="<?php echo htmlspecialchars((string)$ci_hot,ENT_QUOTES,'UTF-8'); ?>" placeholder="+234 800 000 0000" class="w-full mt-1 px-3 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm"></div>
                                <div><label class="text-xs font-bold text-slate-500 uppercase">Support email</label><input type="email" name="company_support_email" value="<?php echo htmlspecialchars((string)$ci_mail,ENT_QUOTES,'UTF-8'); ?>" placeholder="support@payhub.com.ng" class="w-full mt-1 px-3 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm"></div>
                            </div>
                            <div><label class="text-xs font-bold text-slate-500 uppercase">Physical address *</label><textarea name="company_physical_address" rows="2" placeholder="No. 12 ... Street, Lagos" class="w-full mt-1 px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm"><?php echo htmlspecialchars((string)$ci_addr,ENT_QUOTES,'UTF-8'); ?></textarea></div>
                            <button type="submit" class="w-full mt-2 bg-indigo-600 text-white py-3 rounded-xl font-bold text-sm hover:bg-indigo-700">Save company details</button>
                        </form>
                    </div>

                    <div class="bg-white p-8 rounded-[2rem] border border-slate-200 shadow-sm">
                        <h3 class="font-bold text-slate-900 mb-6 flex items-center gap-2">
                            <i data-lucide="image" class="text-indigo-600 w-5 h-5"></i>
                            Site Logo
                        </h3>
                        <form method="POST" enctype="multipart/form-data" class="space-y-4">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="action" value="update_logo">
                            <?php $currentLogo = getConfig('site_logo'); ?>
                            <?php if ($currentLogo): ?>
                                <div class="p-6 bg-slate-50 rounded-2xl border border-slate-100 flex justify-center">
                                    <img src="../uploads/<?php echo htmlspecialchars((string)$currentLogo, ENT_QUOTES, 'UTF-8'); ?>" alt="Site Logo" class="h-28 max-h-[128px] max-w-[380px] w-auto object-contain drop-shadow-sm">
                                </div>
                            <?php endif; ?>
                            <input type="file" name="site_logo" required class="w-full text-xs text-slate-500 file:mr-4 file:py-2 file:px-4 file:rounded-full file:border-0 file:text-xs file:font-semibold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100">
                            <button type="submit" class="w-full bg-slate-900 text-white py-3 rounded-xl font-bold text-sm hover:bg-slate-800 transition-all">Upload Logo</button>
                        </form>
                    </div>

                    <div class="bg-white p-6 rounded-[2rem] border border-slate-200 shadow-sm sticky top-8">
                        <h3 class="font-bold text-slate-900 mb-6 flex items-center gap-2">
                            <i data-lucide="shield-alert" class="text-amber-500 w-5 h-5"></i>
                            Configuration Guide
                        </h3>
                        <div class="space-y-4">
                            <?php
                            $ref = [
                                ['key' => 'paystack_secret_key', 'label' => 'Payment Provider Secret Key', 'desc' => 'Private API credential; keep confidential'],
                                ['key' => 'aggregator_local_fee_percent', 'label' => 'Provider Local Rate (%)', 'desc' => 'Fallback standard local processing rate; verified provider fees take precedence'],
                                ['key' => 'aggregator_local_fee_flat', 'label' => 'Provider Local Flat Fee', 'desc' => 'Fallback standard local flat fee'],
                                ['key' => 'aggregator_local_fee_cap', 'label' => 'Provider Local Fee Cap', 'desc' => 'Fallback cap for standard local payments'],
                                ['key' => 'aggregator_local_flat_waiver_below', 'label' => 'Provider Flat Fee Waiver Threshold', 'desc' => 'Transactions below this amount skip the local flat fee'],
                                ['key' => 'aggregator_dva_fee_percent', 'label' => 'Provider DVA Rate (%)', 'desc' => 'Fallback dedicated virtual account fee rate'],
                                ['key' => 'aggregator_dva_fee_cap', 'label' => 'Provider DVA Cap', 'desc' => 'Fallback maximum DVA processing fee'],
                                ['key' => 'aggregator_international_fee_percent', 'label' => 'Provider International Rate (%)', 'desc' => 'Fallback international card processing rate'],
                                ['key' => 'aggregator_international_fee_flat', 'label' => 'Provider International Flat Fee', 'desc' => 'Fallback international card flat fee'],
                                ['key' => 'local_markup_percent', 'label' => 'Local PayHub Markup (%)', 'desc' => 'Your margin, added after Paystack’s actual/estimated processing fee'],
                                ['key' => 'local_markup_flat', 'label' => 'Local PayHub Markup (Flat)', 'desc' => 'Flat PayHub margin per local transaction'],
                                ['key' => 'local_markup_cap', 'label' => 'Local PayHub Markup Cap', 'desc' => 'Maximum PayHub margin; use 0 for no cap'],
                                ['key' => 'international_markup_percent', 'label' => 'International Markup (%)', 'desc' => 'PayHub margin on international payments, in addition to Paystack cost'],
                                ['key' => 'international_markup_flat', 'label' => 'International Markup (Flat)', 'desc' => 'Flat PayHub margin on international payments'],
                                ['key' => 'international_markup_cap', 'label' => 'International Markup Cap', 'desc' => 'Maximum international PayHub margin; use 0 for no cap'],
                                ['key' => 'payout_tier1_max', 'label' => 'Payout Tier 1 Max', 'desc' => 'Maximum amount for the first tier of payout fees'],
                                ['key' => 'payout_tier1_fee', 'label' => 'Payout Tier 1 Fee', 'desc' => 'Fee for payouts within Tier 1'],
                                ['key' => 'payout_tier2_max', 'label' => 'Payout Tier 2 Max', 'desc' => 'Maximum amount for the second tier of payout fees'],
                                ['key' => 'payout_tier2_fee', 'label' => 'Payout Tier 2 Fee', 'desc' => 'Fee for payouts within Tier 2'],
                                ['key' => 'payout_tier3_fee', 'label' => 'Payout Tier 3 Fee', 'desc' => 'Fee for payouts above Tier 2'],
                                ['key' => 'stamp_duty_threshold', 'label' => 'Stamp Duty Threshold', 'desc' => 'Threshold for government stamp duty (Tax Act 2025)'],
                                ['key' => 'stamp_duty_fee', 'label' => 'Stamp Duty Fee', 'desc' => 'Government stamp duty amount'],
                                ['key' => 'payout_markup_percent', 'label' => 'Payout Markup (%)', 'desc' => 'Percentage margin added to Paystack transfer costs'],
                                ['key' => 'payout_markup', 'label' => 'Payout Markup (Flat)', 'desc' => 'Flat PayHub margin added to payout fees'],
                                ['key' => 'min_payout_amount', 'label' => 'Min Payout Amount', 'desc' => 'Minimum amount a merchant can request for payout'],
                                ['key' => 'max_daily_payout_requests', 'label' => 'Max Daily Payouts', 'desc' => 'Max times a merchant can request payout per day'],
                                ['key' => 'admin_email', 'label' => 'Admin Notification Email', 'desc' => 'Destination email(s) for support tickets, replies, and platform alerts'],
                                ['key' => 'smtp_host', 'label' => 'SMTP Host', 'desc' => 'Email server address']
                            ];
                            foreach($ref as $item):
                            ?>
                                <div class="p-4 bg-slate-50 rounded-2xl border border-slate-100">
                                    <div class="flex justify-between items-start mb-1">
                                        <span class="text-xs font-bold text-slate-900"><?php echo htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <button type="button" data-ref-key="<?php echo htmlspecialchars($item['key'], ENT_QUOTES, 'UTF-8'); ?>" @click="editingKey = $el.dataset.refKey; editingValue = ''; $nextTick(() => document.getElementById('configEditor').scrollIntoView({behavior:'smooth', block:'center'}))" class="text-[10px] font-bold text-indigo-600 bg-indigo-50 px-2 py-0.5 rounded hover:bg-indigo-100 transition-all">Use</button>
                                    </div>
                                    <p class="text-[10px] text-slate-500 leading-relaxed"><?php echo htmlspecialchars($item['desc'], ENT_QUOTES, 'UTF-8'); ?></p>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
            </div>
        </div>
    </main>
<!-- Secure Reveal Modal — PIN + OTP, 20-min grace for all gateways -->
<div id="revealModal" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/50 backdrop-blur-sm p-4">
  <div class="w-full max-w-md rounded-[20px] bg-white p-6 shadow-2xl">
    <div class="flex items-center gap-3 mb-4">
      <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-indigo-600 text-white"><i data-lucide="shield-check" class="h-5 w-5"></i></span>
      <div><h3 class="font-extrabold text-slate-900">Reveal secret</h3><p class="text-xs text-slate-500">PIN + 6-digit code required — one unlock lasts 20 mins for all keys</p></div>
      <button type="button" onclick="closeRevealModal()" class="ml-auto text-slate-400 hover:text-slate-600">✕</button>
    </div>
    <input type="hidden" id="revealKeyName">
    <div class="space-y-3">
      <p class="text-xs text-slate-600">Viewing <span id="revealKeyLabel" class="font-bold font-mono"></span> — encrypted at rest.</p>
      <label class="text-xs font-bold text-slate-700">4-digit Security PIN<input id="revealPin" type="password" maxlength="4" placeholder="••••" class="mt-1 w-full rounded-xl border border-slate-200 px-4 py-3 text-sm font-mono"></label>
      <label class="text-xs font-bold text-slate-700">6-digit Authenticator / Email OTP<input id="revealCode" type="text" maxlength="6" placeholder="123456" class="mt-1 w-full rounded-xl border border-slate-200 px-4 py-3 text-sm font-mono"></label>
      <div id="revealError" class="hidden rounded-xl bg-rose-50 border border-rose-200 px-3 py-2 text-xs text-rose-700"></div>
      <div id="revealValueBox" class="hidden rounded-xl bg-slate-900 text-white p-4">
        <p class="text-xs text-slate-400 mb-1">Decrypted value (copy then close):</p>
        <div class="flex gap-2"><code id="revealValue" class="flex-1 break-all text-sm font-mono"></code><button type="button" onclick="navigator.clipboard.writeText(document.getElementById('revealValue').textContent); this.textContent='Copied!' ; setTimeout(()=>this.textContent='Copy',1500)" class="shrink-0 rounded-lg bg-white text-slate-900 px-3 py-1 text-xs font-bold">Copy</button></div>
        <p class="text-xs text-emerald-300 mt-2">Grace active — you can Reveal other keys without PIN for 20 mins.</p>
      </div>
    </div>
    <div class="mt-4 flex gap-3">
      <button type="button" onclick="closeRevealModal()" class="flex-1 rounded-xl border border-slate-200 bg-white py-3 text-sm font-bold">Cancel</button>
      <button type="button" id="revealSubmit" onclick="submitReveal()" class="flex-1 rounded-xl bg-indigo-600 py-3 text-sm font-bold text-white hover:bg-indigo-700">Verify & Reveal</button>
    </div>
  </div>
</div>
<script>
let revealGraceUntil = <?= isset($__graceUntil) ? (int)$__graceUntil : 0 ?>;
function isGraceActive(){ return revealGraceUntil > Math.floor(Date.now()/1000); }
function revealKey(key){
  document.getElementById('revealKeyName').value = key;
  document.getElementById('revealKeyLabel').textContent = key;
  document.getElementById('revealValueBox').classList.add('hidden');
  document.getElementById('revealError').classList.add('hidden');
  if(isGraceActive()){
    fetchReveal(key, '', '');
    return;
  }
  document.getElementById('revealModal').classList.remove('hidden');
  document.getElementById('revealModal').classList.add('flex');
  if(window.lucide) lucide.createIcons();
}
function closeRevealModal(){
  document.getElementById('revealModal').classList.add('hidden');
  document.getElementById('revealModal').classList.remove('flex');
  document.getElementById('revealPin').value=''; document.getElementById('revealCode').value='';
  document.getElementById('revealValueBox').classList.add('hidden');
}
async function fetchReveal(key, pin, code){
  const fd = new FormData();
  fd.append('csrf_token', '<?= htmlspecialchars(csrf_token(),ENT_QUOTES,"UTF-8") ?>');
  fd.append('key', key);
  if(pin) fd.append('stepup_pin', pin);
  if(code) fd.append('stepup_code', code);
  document.getElementById('revealSubmit').textContent='Verifying...';
  document.getElementById('revealSubmit').disabled=true;
  try{
    const r = await fetch('ajax-reveal-key.php', {method:'POST', body: fd, credentials:'same-origin'});
    const j = await r.json();
    if(j.ok){
      document.getElementById('revealValue').textContent = j.value;
      document.getElementById('revealValueBox').classList.remove('hidden');
      document.getElementById('revealError').classList.add('hidden');
      if(j.grace_until) revealGraceUntil = j.grace_until;
      const inline = document.getElementById('revealed-'+key);
      const masked = document.getElementById('masked-'+key);
      if(inline){ inline.textContent = j.value; inline.classList.remove('hidden'); }
      if(masked){ masked.classList.add('hidden'); }
      document.getElementById('revealSubmit').textContent='Done';
      setTimeout(()=>{ document.getElementById('revealSubmit').textContent='Verify & Reveal'; document.getElementById('revealSubmit').disabled=false; }, 1000);
    } else {
      document.getElementById('revealError').textContent = j.error || 'Failed';
      document.getElementById('revealError').classList.remove('hidden');
      document.getElementById('revealSubmit').textContent='Verify & Reveal';
      document.getElementById('revealSubmit').disabled=false;
    }
  } catch(e){
    document.getElementById('revealError').textContent = 'Network error';
    document.getElementById('revealError').classList.remove('hidden');
    document.getElementById('revealSubmit').textContent='Verify & Reveal';
    document.getElementById('revealSubmit').disabled=false;
  }
}
function submitReveal(){
  const key=document.getElementById('revealKeyName').value;
  const pin=document.getElementById('revealPin').value.trim();
  const code=document.getElementById('revealCode').value.trim();
  if(!pin || !code){ document.getElementById('revealError').textContent='Enter PIN + 6-digit code'; document.getElementById('revealError').classList.remove('hidden'); return; }
  fetchReveal(key, pin, code);
}
document.getElementById('revealModal').addEventListener('click', (e)=>{ if(e.target===e.currentTarget) closeRevealModal(); });
</script>
<script>
        document.addEventListener('DOMContentLoaded', () => {
            if (typeof lucide !== 'undefined') {
                lucide.createIcons();
            }
        });
    </script>
</body>
</html>
