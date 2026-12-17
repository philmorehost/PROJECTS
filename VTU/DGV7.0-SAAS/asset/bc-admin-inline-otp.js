/* Send only CSRF, never the action, PIN, rejection reason or uploaded documents. */
(function () {
 'use strict';
 var hasWindow = typeof window !== 'undefined';
 var hasDocEvents = typeof document.addEventListener === 'function';
 if (hasWindow && typeof document.removeEventListener === 'function') {
  if (window.__bcAdminInlineOtpClick) document.removeEventListener('click', window.__bcAdminInlineOtpClick, true);
  if (window.__bcAdminInlineOtpSubmit) document.removeEventListener('submit', window.__bcAdminInlineOtpSubmit, true);
 }

 function ensureStatus(button) {
  var next = button.nextElementSibling;
  if (next && typeof next.getAttribute === 'function' && next.getAttribute('data-bc-inline-otp-status') === '1') {
   return next;
  }
  if (button.__bcOtpStatus) return button.__bcOtpStatus;
  var status = document.createElement('p');
  status.setAttribute('role', 'status');
  status.setAttribute('aria-live', 'polite');
  status.setAttribute('data-bc-inline-otp-status', '1');
  button.after(status);
  button.__bcOtpStatus = status;
  return status;
 }

 function setStatus(status, message, tone) {
  if (!status) return;
  status.textContent = message;
  if (typeof status.setAttribute === 'function') {
   if (tone === 'success') {
    status.className = 'alert alert-success py-2 px-3 small mt-2 mb-0';
   } else if (tone === 'error') {
    status.className = 'alert alert-danger py-2 px-3 small mt-2 mb-0';
   } else {
    status.className = 'text-muted small mt-2 mb-0';
   }
  }
 }

 function focusOtpField(form) {
  if (!form || !form.elements || typeof form.elements.namedItem !== 'function') return;
  var otpField = form.elements.namedItem('sec_factor') || form.elements.namedItem('sec33_factor') || form.elements.namedItem('otp_code');
  if (otpField && typeof otpField.focus === 'function') {
   try { otpField.focus(); } catch (e) {}
  }
 }

 function showModalAlert(title, message, icon, form) {
  if (hasWindow && window.Swal && typeof window.Swal.fire === 'function') {
   try {
    var modalRes = window.Swal.fire({
     title: title,
     text: message,
     icon: icon,
     confirmButtonText: 'OK'
    });
    if (modalRes && typeof modalRes.then === 'function') {
     modalRes.then(function () { focusOtpField(form); });
    }
    return;
   } catch (e) {}
  }
  focusOtpField(form);
 }

 async function handleSendClick(button, event) {
  if (event && typeof event.preventDefault === 'function') event.preventDefault();
  if (event && typeof event.stopPropagation === 'function') event.stopPropagation();
  if (!button) return;
  var form = typeof button.closest === 'function' ? button.closest('form') : null;
  if (!form) return;
  if (button.disabled) return;
  var status = ensureStatus(button);
  button.disabled = true;
  setStatus(status, 'Sending verification code…', 'info');
  var body = new FormData(), csrf = form.elements.namedItem('_csrf_token');
  if (csrf) body.set('_csrf_token', csrf.value);
  body.set('sec33_send_code', '1');
  try {
   var locHref = (typeof location !== 'undefined' && location && location.href) ? location.href : '';
   var response = await fetch(form.action || locHref, {
    method: 'POST',
    body: body,
    credentials: 'same-origin',
    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
   });
   var data = await response.json();
   if (!response.ok || data.status !== 'success') throw new Error(data.message || 'Could not send code.');
   button.textContent = 'SENT';
   setStatus(status, 'OTP SENT — check your email and enter the 6-digit code above to complete the action.', 'success');
   function selectEmail(target) {
    var method = target.elements.namedItem('factor_method');
    if (!method) {
     method = document.createElement('input');
     method.type = 'hidden';
     method.name = 'factor_method';
     target.appendChild(method);
    }
    method.value = 'email';
   }
   selectEmail(form);
   // Some review screens have one separate send form and many decision forms.
   document.querySelectorAll('input[name="sec_factor"],input[name="sec33_factor"]').forEach(function (field) {
    if (field.form) selectEmail(field.form);
   });
   showModalAlert('OTP Sent', 'A 6-digit verification code has been sent to your email. Enter it in the code field to complete the action.', 'success', form);
  } catch (error) {
   var errMsg = error instanceof SyntaxError ? 'Session unavailable. Sign in again if needed.' : (error.message || 'Could not send code.');
   setStatus(status, errMsg, 'error');
   showModalAlert('Could Not Send Code', errMsg, 'error', form);
  } finally {
   button.disabled = false;
   if (hasWindow && typeof window.bcUnlockForm === 'function') {
    try { window.bcUnlockForm(form); } catch (e) {}
   }
  }
 }

 function bindButton(button) {
  if (!button || button.__bcOtpBound) return;
  var form = typeof button.closest === 'function' ? button.closest('form') : null;
  if (!form) return;
  button.__bcOtpBound = true;
  ensureStatus(button);
  button.type = 'button';
  button.addEventListener('click', function (event) {
   return handleSendClick(button, event);
  });
 }

 document.querySelectorAll('button[name="sec33_send_code"]').forEach(bindButton);

 if (hasDocEvents) {
  var onDocClick = function (event) {
   var t = event && event.target;
   var btn = t && typeof t.closest === 'function' ? t.closest('button[name="sec33_send_code"]') : null;
   if (!btn) return;
   if (btn.__bcOtpBound) return;
   bindButton(btn);
   if (btn.__bcOtpBound) {
    if (typeof event.stopImmediatePropagation === 'function') event.stopImmediatePropagation();
    handleSendClick(btn, event);
   }
  };
  var onDocSubmit = function (event) {
   var form = event && event.target;
   if (!form) return;
   var sub = event.submitter || form._bcLastSubmitter || null;
   if (!sub || sub.name !== 'sec33_send_code') return;
   event.preventDefault();
   event.stopPropagation();
   if (typeof event.stopImmediatePropagation === 'function') event.stopImmediatePropagation();
   bindButton(sub);
   handleSendClick(sub, event);
  };
  if (hasWindow) {
   window.__bcAdminInlineOtpClick = onDocClick;
   window.__bcAdminInlineOtpSubmit = onDocSubmit;
  }
  document.addEventListener('click', onDocClick, true);
  document.addEventListener('submit', onDocSubmit, true);
 }
}());
