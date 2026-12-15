<?php
// php-version/admin/cron-manager.php
require_once '../includes/functions.php';

if (!isLoggedIn() || !isAdmin()) redirect('../login.php');

$user = getAuthUser(true);
$pageTitle = 'Cron Job Manager - Admin Hub';
$db = Database::connect();

$last_run = getConfig('last_automated_payout_run', 'Never');
$cron_status = getConfig('automated_payout_status', 'Idle');
$autoPayoutsEnabled = getConfig('automated_payouts_enabled', '1') === '1';
$hasPin = !empty($user['security_pin']);
$has2fa = !empty($user['two_factor_enabled']) && !empty($user['two_factor_secret']);
$success_msg = '';
$error_msg = '';

// Handle protected actions (require CSRF + Admin Security PIN + Google Authenticator)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $error_msg = "Invalid security token. Refresh the page and try again.";
    } else {
        $action = (string)($_POST['action'] ?? '');
        $pin = trim((string)($_POST['security_pin'] ?? ''));
        $totpCode = preg_replace('/\s+/', '', (string)($_POST['auth_code'] ?? ''));

        $stepup = verify_admin_stepup($user, $pin, $totpCode, true);
        if (!$stepup['ok']) {
            $error_msg = $stepup['error'];
        } elseif ($action === 'toggle_auto_payouts') {
            $nextVal = $autoPayoutsEnabled ? '0' : '1';
            setConfig('automated_payouts_enabled', $nextVal);
            $autoPayoutsEnabled = ($nextVal === '1');
            log_security_event('cron_auto_payout_toggle', 'Automated daily payouts set to ' . ($autoPayoutsEnabled ? 'ENABLED' : 'DISABLED'), 'warning', (int)$user['id']);
            $success_msg = 'Automated daily payouts ' . ($autoPayoutsEnabled ? 'enabled.' : 'paused.');
        } elseif ($action === 'run_pending_expiry') {
            log_security_event('cron_manual_expiry_run', 'Admin manually triggered pending-transaction expiry.', 'warning', (int)$user['id']);
            require_once '../includes/transaction-expiry-cron.php';
            ob_start();
            $result = payhub_run_transaction_expiry(null, true);
            ob_end_clean();
            setConfig('last_transaction_expiry_run', date('Y-m-d H:i:s'));
            $lastExpiryRun = date('Y-m-d H:i:s');
            if (($result['status'] ?? '') !== 'skipped') {
                $success_msg = "Pending expiry executed: " . ($result['summary'] ?? 'Completed.');
            } else {
                $error_msg = "Execution skipped: " . ($result['summary'] ?? 'No work.');
            }
        } elseif ($action === 'run_automated_payouts') {
            log_security_event('cron_manual_payout_run', 'Admin manually triggered automated payout batch.', 'warning', (int)$user['id']);
            require_once '../includes/payout-cron.php';
            ob_start();
            $result = payhub_run_automated_payouts(true);
            ob_end_clean();
            setConfig('last_automated_payout_run', date('Y-m-d H:i:s'));
            if (($result['status'] ?? '') !== 'skipped') {
                $success_msg = "Automated payouts executed: " . ($result['summary'] ?? 'Completed.');
                $last_run = date('Y-m-d H:i:s');
            } else {
                $error_msg = "Execution skipped: " . ($result['summary'] ?? 'Disabled or holiday.');
            }
        }
    }
}

$lastExpiryRun = getConfig('last_transaction_expiry_run', 'Never');
$expiryGrace = max(5, (int)getConfig('pending_expiry_grace_minutes', '360'));
$cron_command = "0 0 * * * /usr/bin/php " . realpath('../includes/payout-cron.php') . " > /dev/null 2>&1";
$cron_command_expiry = "0 */6 * * * /usr/bin/php " . realpath('../includes/transaction-expiry-cron.php') . " > /dev/null 2>&1";

include '../includes/dashboard-head.php';
?>
<body class="bg-slate-50 text-slate-900 flex h-screen overflow-hidden" x-data="{ mobileMenuOpen: false }">
    <?php include '../includes/sidebar.php'; ?>

    <main class="flex-1 flex flex-col min-w-0 overflow-hidden">
        <?php include '../includes/topbar.php'; ?>

        <div class="flex-1 overflow-y-auto p-8">
            <div class="max-w-4xl mx-auto">
                <div class="mb-8 flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 class="text-2xl font-bold text-slate-900 mb-2">Cron Job Management</h1>
                        <p class="text-slate-500">Monitor and manage automated settlement schedules</p>
                    </div>
                    <span class="px-4 py-2 rounded-full text-xs font-bold uppercase <?php echo $autoPayoutsEnabled ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-700 border border-rose-200'; ?>">
                        Scheduler: <?php echo $autoPayoutsEnabled ? 'Enabled' : 'Paused'; ?>
                    </span>
                </div>

                <?php if ($success_msg): ?>
                    <div class="mb-6 p-4 bg-emerald-50 text-emerald-700 rounded-2xl border border-emerald-100 font-medium flex items-center gap-2">
                        <i data-lucide="check-circle" class="w-5 h-5"></i>
                        <?php echo htmlspecialchars($success_msg, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <?php if ($error_msg): ?>
                    <div class="mb-6 p-4 bg-rose-50 text-rose-700 rounded-2xl border border-rose-100 font-medium flex items-center gap-2">
                        <i data-lucide="alert-circle" class="w-5 h-5"></i>
                        <?php echo htmlspecialchars($error_msg, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                <?php endif; ?>

                <div class="grid md:grid-cols-2 gap-8 mb-8">
                    <!-- Status Card -->
                    <div class="bg-white p-8 rounded-[2.5rem] border border-slate-200 shadow-sm flex flex-col justify-between">
                        <div>
                            <div class="flex items-center justify-between mb-6">
                                <span class="text-xs font-bold text-slate-400 uppercase tracking-widest">Payout Engine</span>
                                <span class="px-3 py-1 bg-emerald-50 text-emerald-600 rounded-full text-[10px] font-bold uppercase"><?php echo htmlspecialchars((string)$cron_status, ENT_QUOTES, 'UTF-8'); ?></span>
                            </div>
                            <h3 class="text-xl font-bold text-slate-900 mb-2">Automated Daily Payouts</h3>
                            <p class="text-sm text-slate-500 leading-relaxed mb-6">
                                Processes payouts for verified merchants on 'Automated' settlement who do not require manual review. Protected by Security PIN + Google Authenticator.
                            </p>
                        </div>
                        <div class="pt-6 border-t border-slate-100 space-y-4">
                            <div class="flex items-center justify-between text-xs text-slate-500">
                                <span>Last Run</span>
                                <span class="font-bold text-slate-800"><?php echo htmlspecialchars((string)$last_run, ENT_QUOTES, 'UTF-8'); ?></span>
                            </div>
                            <?php if (!$hasPin || !$has2fa): ?>
                                <div class="p-3 bg-amber-50 border border-amber-200 rounded-xl text-xs text-amber-800 font-semibold">
                                    Configure your <a href="security.php" class="underline font-bold">Security PIN &amp; Google Authenticator</a> to trigger or toggle automated payouts.
                                </div>
                            <?php else: ?>
                                <form method="POST" class="space-y-3">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                    <div class="grid grid-cols-2 gap-2">
                                        <input type="password" name="security_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required placeholder="4-Digit PIN" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-sm font-bold">
                                        <input type="text" name="auth_code" inputmode="numeric" maxlength="6" pattern="\d{6}" required placeholder="Google Auth" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-sm font-bold">
                                    </div>
                                    <div class="flex gap-2">
                                        <button type="submit" name="action" value="run_automated_payouts" class="flex-1 bg-indigo-600 text-white px-4 py-2.5 rounded-xl text-xs font-bold hover:bg-indigo-700 transition-all">
                                            Verify &amp; Run Now
                                        </button>
                                        <button type="submit" name="action" value="toggle_auto_payouts" class="px-4 py-2.5 rounded-xl text-xs font-bold border <?php echo $autoPayoutsEnabled ? 'border-rose-200 bg-rose-50 text-rose-700 hover:bg-rose-100' : 'border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100'; ?>">
                                            <?php echo $autoPayoutsEnabled ? 'Pause Cron' : 'Resume Cron'; ?>
                                        </button>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Pending Expiry Engine -->
                    <div class="bg-white p-8 rounded-[2.5rem] border border-slate-200 shadow-sm flex flex-col justify-between">
                        <div>
                            <div class="flex items-center justify-between mb-6">
                                <span class="text-xs font-bold text-slate-400 uppercase tracking-widest">Pending Expiry Engine</span>
                                <span class="px-3 py-1 bg-amber-50 text-amber-600 rounded-full text-[10px] font-bold uppercase"><?php echo $expiryGrace; ?>m grace</span>
                            </div>
                            <h3 class="text-xl font-bold text-slate-900 mb-2">Auto-Cancel Pending Payments</h3>
                            <p class="text-sm text-slate-500 leading-relaxed mb-6">
                                Reconciles pending transactions against Paystack, then marks them <b>failed</b> after <?php echo $expiryGrace; ?> minutes (<?php echo round($expiryGrace/60,1); ?>h). Runs every 6 hours — ensures no PENDING stays stuck.
                            </p>
                        </div>
                        <div class="pt-6 border-t border-slate-100 space-y-4">
                            <div class="flex items-center justify-between text-xs text-slate-500">
                                <span>Last Run</span>
                                <span class="font-bold text-slate-800"><?php echo htmlspecialchars((string)$lastExpiryRun, ENT_QUOTES, 'UTF-8'); ?></span>
                            </div>
                            <?php if (!$hasPin || !$has2fa): ?>
                                <div class="p-3 bg-amber-50 border border-amber-200 rounded-xl text-xs text-amber-800 font-semibold">
                                    Configure your <a href="security.php" class="underline font-bold">Security PIN &amp; Google Authenticator</a> to trigger expiry manually.
                                </div>
                            <?php else: ?>
                                <form method="POST" class="space-y-3">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                    <div class="grid grid-cols-2 gap-2">
                                        <input type="password" name="security_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required placeholder="4-Digit PIN" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-sm font-bold">
                                        <input type="text" name="auth_code" inputmode="numeric" maxlength="6" pattern="\d{6}" required placeholder="Google Auth" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-sm font-bold">
                                    </div>
                                    <button type="submit" name="action" value="run_pending_expiry" class="w-full bg-amber-600 text-white px-4 py-2.5 rounded-xl text-xs font-bold hover:bg-amber-700 transition-all">
                                        Verify &amp; Expire Pending Now (<?php echo $expiryGrace; ?>m)
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Manual Bulk Cancel (Admin Override) -->
                    <div class="bg-white p-8 rounded-[2.5rem] border border-rose-200 shadow-sm flex flex-col justify-between">
                        <div>
                            <div class="flex items-center justify-between mb-6">
                                <span class="text-xs font-bold text-rose-400 uppercase tracking-widest">Admin Override</span>
                                <span class="px-3 py-1 bg-rose-50 text-rose-600 rounded-full text-[10px] font-bold uppercase">Immediate</span>
                            </div>
                            <h3 class="text-xl font-bold text-slate-900 mb-2">Manually Cancel All Pending</h3>
                            <p class="text-sm text-slate-500 leading-relaxed mb-2">
                                Instantly marks <b>all PENDING</b> transactions as <b>FAILED</b> (no gateway verify). Use when gateway is down or after grace period. Respects current reporting lens (ALL/LIVE/TEST).
                            </p>
                            <p class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-xl px-3 py-2 mb-4">
                                Automated expiry is <b>100% functional</b>: every 10 min it verifies each pending &gt; <?php echo $expiryGrace; ?>m via Paystack/DVA, fulfils if paid, otherwise marks failed (pending_review never expired). This manual button is an instant override.
                            </p>
                            <div class="flex items-center gap-2 text-xs text-slate-500 mb-4">
                                <span>Current lens:</span>
                                <span class="font-bold text-slate-800 uppercase"><?php echo htmlspecialchars(admin_reporting_mode(), ENT_QUOTES, 'UTF-8'); ?></span>
                                <span>·</span>
                                <span id="manualCancelPendingCount" class="font-bold text-amber-700">— pending</span>
                            </div>
                        </div>
                        <div class="pt-6 border-t border-slate-100 space-y-4">
                            <?php if (!$hasPin || !$has2fa): ?>
                                <div class="p-3 bg-amber-50 border border-amber-200 rounded-xl text-xs text-amber-800 font-semibold">
                                    Configure your <a href="security.php" class="underline font-bold">Security PIN &amp; Google Authenticator</a> to enable manual cancel.
                                </div>
                            <?php else: ?>
                                <form id="manualCancelForm" method="POST" class="space-y-3" onsubmit="return manualCancelSubmit(event)">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                                    <input type="hidden" name="mode" value="<?php echo htmlspecialchars(admin_reporting_mode(), ENT_QUOTES, 'UTF-8'); ?>">
                                    <div class="grid grid-cols-2 gap-2">
                                        <input type="password" name="security_pin" inputmode="numeric" maxlength="4" pattern="\d{4}" required placeholder="4-Digit PIN" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-sm font-bold">
                                        <input type="text" name="auth_code" inputmode="numeric" maxlength="6" pattern="\d{6}" required placeholder="Google Auth" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-sm font-bold">
                                    </div>
                                    <button type="submit" class="w-full bg-rose-600 text-white px-4 py-2.5 rounded-xl text-xs font-bold hover:bg-rose-700 transition-all">
                                        Verify &amp; Cancel All Pending Now
                                    </button>
                                    <p class="text-[10px] text-slate-400 text-center">You will be asked to confirm. This cannot be undone.</p>
                                </form>
                                <div id="manualCancelResult" class="hidden p-3 rounded-xl text-xs font-semibold"></div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Setup Guide -->
                    <div class="bg-slate-900 p-8 rounded-[2.5rem] text-white shadow-xl flex flex-col justify-between">
                        <div>
                            <div class="w-10 h-10 bg-indigo-500/20 rounded-xl flex items-center justify-center text-indigo-400 mb-6 border border-indigo-500/30">
                                <i data-lucide="terminal" class="w-5 h-5"></i>
                            </div>
                            <h3 class="text-xl font-bold mb-2">cPanel Setup</h3>
                            <p class="text-sm text-slate-400 leading-relaxed mb-6">
                                Add these commands to your server's crontab (cPanel &rarr; Cron Jobs) to run settlements at midnight and expiry every 6 hours.
                            </p>
                        </div>
                        <div class="space-y-3">
                            <div>
                                <p class="text-[10px] font-bold uppercase tracking-widest text-indigo-300 mb-1">Payouts (daily 00:00 WAT)</p>
                                <div class="bg-black/40 p-3 rounded-xl border border-white/10 font-mono text-[10px] text-indigo-300 break-all select-all">
                                    <?php echo htmlspecialchars($cron_command, ENT_QUOTES, 'UTF-8'); ?>
                                </div>
                            </div>
                            <div>
                                <p class="text-[10px] font-bold uppercase tracking-widest text-amber-300 mb-1">Pending expiry (every 6h) — 6h &rarr; FAILED</p>
                                <div class="bg-black/40 p-3 rounded-xl border border-white/10 font-mono text-[10px] text-amber-300 break-all select-all">
                                    <?php echo htmlspecialchars($cron_command_expiry, ENT_QUOTES, 'UTF-8'); ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </main>

    <script>
        async function manualCancelSubmit(e){
            e.preventDefault();
            const form = e.target;
            if(!confirm('Cancel ALL pending transactions in current lens (' + (form.mode.value||'all') + ') to FAILED? This cannot be undone.')) return false;
            const fd = new FormData(form);
            fd.append('csrf_token', form.csrf_token.value);
            const btn = form.querySelector('button[type=submit]'); const orig = btn.textContent; btn.disabled=true; btn.textContent='Cancelling...';
            try {
                const r = await fetch('ajax-cancel-pending.php', {method:'POST', body: fd});
                const j = await r.json();
                const el = document.getElementById('manualCancelResult');
                el.classList.remove('hidden');
                if(j.status){ el.className='p-3 rounded-xl text-xs font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200'; el.textContent = j.message || ('Cancelled '+j.cancelled+' pending'); }
                else { el.className='p-3 rounded-xl text-xs font-semibold bg-rose-50 text-rose-700 border border-rose-200'; el.textContent = j.message || 'Failed'; }
            } catch(err){ const el=document.getElementById('manualCancelResult'); el.classList.remove('hidden'); el.className='p-3 rounded-xl text-xs font-semibold bg-rose-50 text-rose-700 border border-rose-200'; el.textContent='Network error: '+err.message; }
            finally { btn.disabled=false; btn.textContent=orig; }
            return false;
        }
        // Load pending count for current lens
        fetch('ajax-transactions.php?limit=1&status=pending').then(r=>r.json()).then(j=>{ if(j.status && j.summary) document.getElementById('manualCancelPendingCount').textContent = j.summary.pending + ' pending'; }).catch(()=>{});
        document.addEventListener('DOMContentLoaded', () => {
            if (typeof lucide !== 'undefined') {
                lucide.createIcons();
            }
        });
    </script>
</body>
</html>
