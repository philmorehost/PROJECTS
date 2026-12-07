<?php
/**
 * Universal Step-Up Security Modal (4-Digit Security PIN + 6-Digit Google Authenticator / Email OTP)
 * Automatically protects ALL state-changing POST forms across Merchant & Admin portals.
 */
if (!isset($user) || !is_array($user)) {
    $user = getAuthUser();
}
$stepupFlashError = $GLOBALS['__payhub_stepup_flash_error'] ?? '';
$stepupSetupNotice = $_SESSION['security_setup_notice'] ?? '';
unset($_SESSION['security_setup_notice']);

// Unified security: sub-accounts inherit master's PIN/TOTP — use effective user for modal state
$stepupEffectiveUser = $user;
if (function_exists('payhub_effective_security_user') && is_array($user) && !empty($user['parent_id'])) {
    try { $stepupEffectiveUser = payhub_effective_security_user($user); } catch (\Throwable $e) {}
}
$stepupHasPin = !empty($stepupEffectiveUser['security_pin']);
$stepupHasTotp = !empty($stepupEffectiveUser['two_factor_enabled']) && !empty($stepupEffectiveUser['two_factor_secret']);
$stepupEffectiveEmail = (string)($stepupEffectiveUser['email'] ?? $user['email'] ?? '');
$stepupSetupUrl = (($user['role'] ?? '') === 'admin')
    ? (BASE_URL . 'admin/security.php')
    : (BASE_URL . 'merchant/security.php');
?>

<?php if ($stepupFlashError !== ''): ?>
    <div class="bg-rose-600 text-white px-4 py-3 text-xs sm:text-sm font-bold flex items-center justify-between gap-4 shrink-0 shadow-sm">
        <div class="flex items-center gap-2.5">
            <i data-lucide="shield-alert" class="w-5 h-5 shrink-0"></i>
            <span>Security Verification Blocked Action: <?php echo htmlspecialchars($stepupFlashError, ENT_QUOTES, 'UTF-8'); ?></span>
        </div>
        <a href="<?php echo htmlspecialchars($stepupSetupUrl, ENT_QUOTES, 'UTF-8'); ?>" class="px-3 py-1 bg-white/15 hover:bg-white/25 rounded-lg text-[11px] uppercase tracking-wider shrink-0">Security Settings</a>
    </div>
<?php endif; ?>

<?php if ($stepupSetupNotice !== ''): ?>
    <div class="bg-amber-600 text-white px-4 py-3 text-xs sm:text-sm font-bold flex items-center justify-center gap-2.5 shrink-0">
        <i data-lucide="lock" class="w-4 h-4 shrink-0"></i>
        <span><?php echo htmlspecialchars($stepupSetupNotice, ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
<?php endif; ?>

<div id="phStepupModal" class="fixed inset-0 z-[120] hidden items-center justify-center p-4 bg-slate-900/70 backdrop-blur-sm">
    <div class="bg-white w-full max-w-md rounded-3xl border border-slate-200 shadow-2xl overflow-hidden">
        <div class="px-6 py-5 bg-slate-900 text-white flex items-center justify-between">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-indigo-500/20 border border-indigo-400/30 flex items-center justify-center text-indigo-300">
                    <i data-lucide="shield-check" class="w-5 h-5"></i>
                </div>
                <div>
                    <h3 class="text-base font-bold leading-tight">Security Step-Up Verification</h3>
                    <p class="text-[11px] text-slate-400">PIN + Google Authenticator / Email OTP required</p>
                </div>
            </div>
            <button type="button" id="phStepupCloseBtn" class="text-slate-400 hover:text-white p-1.5 rounded-lg">
                <i data-lucide="x" class="w-5 h-5"></i>
            </button>
        </div>

        <div class="p-6 space-y-5">
            <?php if (!$stepupHasPin): ?>
                <div class="p-4 rounded-2xl bg-amber-50 border border-amber-200 text-amber-900 text-xs space-y-2">
                    <p class="font-bold">4-Digit Security PIN Not Configured Yet</p>
                    <p>You must set up your 4-digit Security PIN and 2FA before performing actions on this account.</p>
                    <a href="<?php echo htmlspecialchars($stepupSetupUrl, ENT_QUOTES, 'UTF-8'); ?>" class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-amber-600 text-white rounded-xl font-bold hover:bg-amber-700 transition-colors">
                        Configure Security PIN &amp; 2FA Now &rarr;
                    </a>
                </div>
            <?php endif; ?>

            <div id="phStepupAlert" class="hidden p-3 rounded-xl text-xs font-bold"></div>

            <div>
                <label class="block text-xs font-bold text-slate-600 uppercase tracking-wider mb-1.5">4-Digit Security PIN</label>
                <input type="password" id="phStepupPinInput" inputmode="numeric" maxlength="4" pattern="\d{4}" autocomplete="off"
                       placeholder="••••"
                       class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-xl tracking-[0.5em] font-bold focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500">
            </div>

            <div>
                <div class="flex items-center justify-between mb-1.5">
                    <label class="block text-xs font-bold text-slate-600 uppercase tracking-wider">
                        <?php echo $stepupHasTotp ? 'Google Authenticator or Email OTP' : '6-Digit Email OTP Code'; ?>
                    </label>
                    <button type="button" id="phSendEmailOtpBtn"
                            class="text-[11px] font-bold text-indigo-600 hover:text-indigo-700 underline">
                        Resend Email OTP
                    </button>
                </div>
                <input type="text" id="phStepupCodeInput" inputmode="numeric" maxlength="6" pattern="\d{6}" autocomplete="one-time-code"
                       placeholder="000000"
                       class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-center font-mono text-xl tracking-[0.35em] font-bold focus:outline-none focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500">
                <p class="mt-1.5 text-[11px] text-slate-500">
                    <?php if ($stepupHasTotp): ?>
                        A 6-digit verification code has been sent to your email. You may enter that code or your <strong>Google Authenticator</strong> code.
                    <?php else: ?>
                        A 6-digit verification code has been sent right away to <strong><?php echo htmlspecialchars(mask_email_address($stepupEffectiveEmail), ENT_QUOTES, 'UTF-8'); ?></strong>.
                    <?php endif; ?>
                </p>
            </div>

            <div class="flex items-center gap-3 pt-1">
                <button type="button" id="phStepupCancelBtn"
                        class="flex-1 py-3 bg-slate-100 text-slate-700 rounded-xl font-bold text-sm hover:bg-slate-200 transition-colors">
                    Cancel
                </button>
                <button type="button" id="phStepupConfirmBtn"
                        class="flex-1 py-3 bg-indigo-600 text-white rounded-xl font-bold text-sm hover:bg-indigo-700 transition-colors shadow-lg shadow-indigo-600/20">
                    Verify &amp; Continue
                </button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    'use strict';
    var modal = document.getElementById('phStepupModal');
    if (!modal) return;

    var pinInput = document.getElementById('phStepupPinInput');
    var codeInput = document.getElementById('phStepupCodeInput');
    var alertBox = document.getElementById('phStepupAlert');
    var sendOtpBtn = document.getElementById('phSendEmailOtpBtn');
    var confirmBtn = document.getElementById('phStepupConfirmBtn');
    var cancelBtn = document.getElementById('phStepupCancelBtn');
    var closeBtn = document.getElementById('phStepupCloseBtn');

    var csrfToken = <?php echo json_encode(csrf_token()); ?>;
    var otpEndpoint = <?php echo json_encode(BASE_URL . 'ajax-stepup-otp.php'); ?>;
    var currentPageIsBootstrapSecurity = <?php
        $curBase = basename($_SERVER['PHP_SELF'] ?? '');
        $effectiveForCheck = $user ?? [];
        if (function_exists('payhub_effective_security_user') && is_array($effectiveForCheck) && !empty($effectiveForCheck['parent_id'])) {
            try { $effectiveForCheck = payhub_effective_security_user($effectiveForCheck); } catch (\Throwable $e) {}
        }
        echo json_encode($curBase === 'security.php' && !has_completed_security_setup($effectiveForCheck));
    ?>;

    var pendingForm = null;
    var pendingSubmitter = null;
    var maskedEmail = <?php echo json_encode(mask_email_address($stepupEffectiveEmail)); ?>;

    function showModalAlert(msg, isSuccess, isHtml) {
        if (isHtml) {
            alertBox.innerHTML = msg;
        } else {
            alertBox.textContent = msg;
        }
        alertBox.className = isSuccess
            ? 'p-3.5 rounded-xl text-xs font-semibold bg-emerald-50 border border-emerald-200 text-emerald-800 shadow-sm'
            : 'p-3.5 rounded-xl text-xs font-semibold bg-rose-50 border border-rose-200 text-rose-700 shadow-sm';
    }

    function closeModal() {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        alertBox.className = 'hidden';
        alertBox.innerHTML = '';
        pendingForm = null;
        pendingSubmitter = null;
    }

    function formNeedsModalStepup(form, submitter) {
        if (!form || (form.method || '').toUpperCase() !== 'POST') return false;
        if (form.getAttribute('data-stepup-bypassed') === '1') return false;
        if (form.getAttribute('data-stepup-exempt') === '1') return false;

        var actionUrl = form.getAttribute('action') || '';
        if (actionUrl.indexOf('reporting-mode.php') !== -1 || actionUrl.indexOf('logout.php') !== -1) {
            return false;
        }
        if (currentPageIsBootstrapSecurity) {
            return false;
        }

        var actionInput = form.querySelector('input[name="action"]');
        var actVal = actionInput ? actionInput.value : '';
        if (submitter && submitter.name === 'action' && submitter.value) {
            actVal = submitter.value;
        }
        if (['exit_impersonation', 'send_payout_otp', 'send_settings_otp', 'send_stepup_otp', 'send_email_2fa_setup_otp'].indexOf(actVal) !== -1) {
            return false;
        }

        // If the form ALREADY has non-empty inline PIN + 6-digit code fields (e.g. Settlements approval modal), let it submit directly
        var inlinePin = form.querySelector('input[name="security_pin"], input[name="stepup_pin"]');
        var inlineCode = form.querySelector('input[name="totp_code"], input[name="stepup_code"], input[name="auth_code"], input[name="otp_code"]');
        if (inlinePin && inlineCode && /^\d{4}$/.test((inlinePin.value || '').trim()) && /^\d{6}$/.test((inlineCode.value || '').trim())) {
            return false;
        }
        return true;
    }

    async function triggerSendOtp(silent) {
        if (!silent && sendOtpBtn) {
            sendOtpBtn.disabled = true;
            sendOtpBtn.textContent = 'Sending...';
        }
        try {
            var body = new URLSearchParams();
            body.set('csrf_token', csrfToken);
            var resp = await fetch(otpEndpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            });
            var data = await resp.json();
            if (data && data.status) {
                var emailNotice = data.message || ('Verification code sent to ' + maskedEmail + '.');
                showModalAlert(
                    '<div class="flex items-start gap-2.5">' +
                    '<svg class="w-4 h-4 shrink-0 mt-0.5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path></svg>' +
                    '<div><span class="block font-bold text-emerald-900">Please check your email</span>' +
                    '<span class="block font-normal text-[11px] text-emerald-800 mt-0.5">' + emailNotice + '</span></div>' +
                    '</div>',
                    true,
                    true
                );
                if (!silent) {
                    codeInput.focus();
                }
            } else if (!silent) {
                showModalAlert((data && data.message) || 'Unable to send verification email.', false, false);
            }
        } catch (err) {
            if (!silent) {
                showModalAlert('Network error while requesting Email OTP.', false, false);
            }
        } finally {
            if (sendOtpBtn) {
                sendOtpBtn.disabled = false;
                sendOtpBtn.textContent = 'Resend Email OTP';
            }
        }
    }

    window.__phStepupActiveHandler = function (e) {
        if (!document.documentElement.contains(modal)) {
            return;
        }
        var form = e.target;
        var submitter = e.submitter || null;
        if (!formNeedsModalStepup(form, submitter)) {
            return;
        }

        e.preventDefault();
        e.stopImmediatePropagation();

        pendingForm = form;
        pendingSubmitter = submitter;

        // Pre-fill if form already had one of the fields typed
        var existingPin = form.querySelector('input[name="security_pin"]');
        var existingCode = form.querySelector('input[name="totp_code"], input[name="auth_code"], input[name="otp_code"]');
        pinInput.value = existingPin && existingPin.value ? existingPin.value.trim() : '';
        codeInput.value = existingCode && existingCode.value ? existingCode.value.trim() : '';

        // Immediately notify the client on the modal box that an OTP has been sent right away
        showModalAlert(
            '<div class="flex items-start gap-2.5">' +
            '<svg class="w-4 h-4 shrink-0 mt-0.5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path></svg>' +
            '<div><span class="block font-bold text-emerald-900">Please check your email</span>' +
            '<span class="block font-normal text-[11px] text-emerald-800 mt-0.5">An OTP verification code was sent right away to <strong>' + maskedEmail + '</strong>. Please check your inbox or spam folder.</span></div>' +
            '</div>',
            true,
            true
        );

        modal.classList.remove('hidden');
        modal.classList.add('flex');

        // Send OTP right away when launching the modal
        triggerSendOtp(true);

        setTimeout(function () {
            (pinInput.value ? codeInput : pinInput).focus();
        }, 40);
    };

    if (!window.__phStepupGlobalSubmitBound) {
        window.__phStepupGlobalSubmitBound = true;
        document.addEventListener('submit', function (e) {
            if (typeof window.__phStepupActiveHandler === 'function') {
                window.__phStepupActiveHandler(e);
            }
        }, true);
    }

    sendOtpBtn.addEventListener('click', function () {
        triggerSendOtp(false);
    });

    function submitVerifiedForm() {
        var pin = (pinInput.value || '').trim();
        var code = (codeInput.value || '').replace(/\s+/g, '');
        if (!/^\d{4}$/.test(pin)) {
            showModalAlert('Please enter your 4-digit Security PIN.', false);
            pinInput.focus();
            return;
        }
        if (!/^\d{6}$/.test(code)) {
            showModalAlert('Please enter your 6-digit Google Authenticator or Email OTP code.', false);
            codeInput.focus();
            return;
        }
        if (!pendingForm) {
            closeModal();
            return;
        }

        var form = pendingForm;
        var submitter = pendingSubmitter;

        function upsertHidden(name, val) {
            var el = form.querySelector('input[type="hidden"][name="' + name + '"]');
            if (!el) {
                el = document.createElement('input');
                el.type = 'hidden';
                el.name = name;
                form.appendChild(el);
            }
            el.value = val;
        }

        upsertHidden('csrf_token', csrfToken);
        upsertHidden('stepup_pin', pin);
        upsertHidden('stepup_code', code);

        // Also populate inline security_pin / totp_code / auth_code if present on the form
        var inPin = form.querySelector('input[name="security_pin"]');
        if (inPin && !inPin.value) inPin.value = pin;
        var inTotp = form.querySelector('input[name="totp_code"]');
        if (inTotp && !inTotp.value) inTotp.value = code;
        var inAuth = form.querySelector('input[name="auth_code"]');
        if (inAuth && !inAuth.value) inAuth.value = code;

        // Preserve clicked submit button name/value before programmatic submit
        if (submitter && submitter.name) {
            upsertHidden(submitter.name, submitter.value || '1');
        }

        form.setAttribute('data-stepup-bypassed', '1');
        if (window.PayHubInstantNav && typeof window.PayHubInstantNav.clearCache === 'function') {
            window.PayHubInstantNav.clearCache();
        }
        closeModal();
        HTMLFormElement.prototype.submit.call(form);
    }

    confirmBtn.addEventListener('click', submitVerifiedForm);
    codeInput.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') {
            ev.preventDefault();
            submitVerifiedForm();
        }
    });
    cancelBtn.addEventListener('click', closeModal);
    closeBtn.addEventListener('click', closeModal);
})();
</script>
