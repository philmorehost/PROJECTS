import fs from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';

function makeHarness(edition, { includeSwal = true, includeVerifyBtn = true } = {}) {
  const listeners = new Map();
  const makeEl = () => {
    const elListeners = new Map();
    return {
      value: '',
      textContent: '',
      style: {},
      disabled: false,
      addEventListener(type, fn) {
        if (!elListeners.has(type)) elListeners.set(type, []);
        elListeners.get(type).push(fn);
      },
      dispatch(type, extra = {}) {
        const event = { type, preventDefault() {}, ...extra };
        for (const fn of elListeners.get(type) || []) fn(event);
      },
      setAttribute() {},
      after() {},
      focus() {},
    };
  };

  const ids = [
    'btn-create-account',
    'otp-overlay',
    'otp-error',
    'otp-success',
    'otp-countdown',
    'otp-verifying',
    'otp-resend-btn',
    'otp-email-hint',
  ];
  if (includeVerifyBtn) ids.push('otp-verify-btn');
  const nodes = Object.fromEntries(ids.map((id) => [id, makeEl()]));
  const digits = Array.from({ length: 6 }, () => makeEl());
  const fields = {
    _csrf_token: { value: 'csrf-tok' },
    email: { value: 'user@example.test' },
    pass: { value: 'secret123' },
  };
  const form = {
    elements: { namedItem(n) { return fields[n]; } },
    addEventListener(type, fn) {
      if (!listeners.has(type)) listeners.set(type, []);
      listeners.get(type).push(fn);
    },
    dispatch(type) {
      let prevented = false;
      const event = { type, preventDefault() { prevented = true; } };
      for (const fn of listeners.get(type) || []) fn(event);
      return prevented;
    },
  };

  const fetchCalls = [];
  let fetchResponder = async () => ({ json: async () => ({ status: 'success', redirect: '/web/SecurityPIN.php' }) });
  const timeouts = [];
  class FormData {
    constructor(f) {
      this.data = new Map(f ? Object.entries(fields).map(([k, v]) => [k, v.value]) : []);
    }
    append(k, v) { this.data.set(k, v); }
  }

  const context = {
    document: {
      querySelector(sel) { return sel.startsWith('form') ? form : fields.email; },
      querySelectorAll() { return digits; },
      getElementById(id) { return nodes[id] ?? null; },
      createElement: makeEl,
    },
    FormData,
    URLSearchParams,
    Date,
    Array,
    setInterval() { return 1; },
    clearInterval() {},
    setTimeout(fn) { timeouts.push(fn); return timeouts.length; },
    fetch: async (url, opts) => {
      fetchCalls.push({ url, opts });
      return fetchResponder(url, opts);
    },
  };
  context.location = { search: '', href: 'about:blank' };
  context.window = context;
  const window = context;
  if (includeSwal) {
    context.Swal = { fire: async () => ({ isConfirmed: true }) };
  }

  vm.runInNewContext(
    fs.readFileSync(`VTU/DGV7.0-${edition}/asset/bc-registration-otp.js`, 'utf8'),
    context
  );

  return {
    nodes,
    digits,
    form,
    window,
    fetchCalls,
    timeouts,
    setFetchResponder(fn) { fetchResponder = fn; },
  };
}

for (const edition of ['SAAS', 'NON-SAAS']) {
  // 1. Mobile OS one-time-code autofill distributes 6 digits into boxes 0..5 and auto-verifies
  {
    const h = makeHarness(edition);
    assert.equal(h.window.__bcRegOtpBound, true, `${edition}: __bcRegOtpBound set`);
    h.digits[0].value = '654321';
    h.digits[0].dispatch('input');
    assert.equal(h.digits.map((d) => d.value).join(''), '654321', `${edition}: autofill distributed`);
    await new Promise(setImmediate);
    await new Promise(setImmediate);
    assert.equal(h.fetchCalls.length, 1);
    assert.equal(h.fetchCalls[0].url, '/web/api/verify-reg-otp.php');
    assert.equal(h.fetchCalls[0].opts.body.data.get('otp'), '654321');
    assert.equal(h.fetchCalls[0].opts.body.data.get('_csrf_token'), 'csrf-tok');
    assert.equal(h.timeouts.length, 1);
    h.timeouts[0]();
    assert.equal(h.window.location.href, '/web/SecurityPIN.php', `${edition}: redirects to explicit /web/ path`);
  }

  // 2. Manual Verify button: incomplete OTP shows error; wrong OTP re-enables button; Enter triggers verify
  {
    const h = makeHarness(edition);
    h.digits[0].value = '1';
    h.digits[1].value = '2';
    h.nodes['otp-verify-btn'].dispatch('click');
    assert.equal(h.fetchCalls.length, 0);
    assert.equal(h.nodes['otp-error'].style.display, 'block');

    h.setFetchResponder(async () => ({
      json: async () => ({ status: 'error', message: 'Invalid code' }),
    }));
    '123456'.split('').forEach((c, idx) => { h.digits[idx].value = c; });
    h.digits[5].dispatch('keydown', { key: 'Enter' });
    await new Promise(setImmediate);
    await new Promise(setImmediate);
    assert.equal(h.fetchCalls.length, 1);
    assert.equal(h.nodes['otp-verify-btn'].disabled, false, `${edition}: verify button re-enabled after error`);
    assert.equal(h.nodes['otp-error'].textContent, 'Invalid code');
  }

  // 3. Immediate mode (reg_otp_enabled == 0) works even when Swal is absent
  {
    const h = makeHarness(edition, { includeSwal: false });
    h.setFetchResponder(async () => ({
      json: async () => ({ status: 'immediate', message: 'Created!', redirect: '/web/SecurityPIN.php' }),
    }));
    assert.equal(h.form.dispatch('submit'), true);
    await new Promise(setImmediate);
    await new Promise(setImmediate);
    assert.equal(h.fetchCalls.length, 1);
    assert.equal(h.fetchCalls[0].url, '/web/api/send-reg-otp.php');
    assert.equal(h.window.location.href, '/web/SecurityPIN.php');
  }
}

console.log('Registration OTP verify/autofill UI checks passed across SAAS & NON-SAAS.');
