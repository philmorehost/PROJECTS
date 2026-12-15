/**
 * BLOCKPAYNE — Live Production Zero-Reload SPA Engine, Multi-Language Code Switcher,
 * Command Palette (Ctrl+K), Live Blockchain Watcher & Instant Country Firewall Search.
 */
(function () {
  'use strict';

  const csrfMeta = document.querySelector('meta[name="csrf-token"]');
  const baseMeta = document.querySelector('meta[name="bp-base"]');
  const CSRF = csrfMeta ? csrfMeta.getAttribute('content') || '' : '';
  const BASE = baseMeta ? (baseMeta.getAttribute('content') || '').replace(/\/$/, '') : '';

  function url(path) {
    const clean = String(path || '').replace(/^\/+/, '');
    return BASE + '/' + clean;
  }

  function esc(val) {
    const div = document.createElement('div');
    div.textContent = val == null ? '' : String(val);
    return div.innerHTML;
  }

  function toast(msg, type) {
    let stack = document.getElementById('bp-toast-stack');
    if (!stack) {
      stack = document.createElement('div');
      stack.id = 'bp-toast-stack';
      stack.className = 'bp-toast-stack';
      document.body.appendChild(stack);
    }
    const el = document.createElement('div');
    el.className = 'bp-toast' + (type === 'error' ? ' error' : '');
    el.textContent = msg;
    stack.appendChild(el);
    setTimeout(function () {
      el.style.opacity = '0';
      el.style.transition = 'opacity 0.25s ease';
      setTimeout(function () { el.remove(); }, 260);
    }, 3400);
  }

  async function copyText(text, label) {
    try {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        await navigator.clipboard.writeText(text);
      } else {
        const ta = document.createElement('textarea');
        ta.value = text;
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        ta.remove();
      }
      toast((label || 'Copied') + ' to clipboard!');
    } catch (_) {
      toast('Press Ctrl+C to copy', 'error');
    }
  }

  async function apiPost(endpoint, body) {
    const res = await fetch(url(endpoint), {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-Token': CSRF
      },
      body: JSON.stringify(body || {})
    });
    return res.json().catch(function () {
      return { ok: false, error: 'Unexpected server response.' };
    });
  }

  async function apiGet(endpoint) {
    const res = await fetch(url(endpoint), {
      headers: { 'Accept': 'application/json' }
    });
    return res.json().catch(function () {
      return { ok: false };
    });
  }

  let activeSecurityPrompt = null;
  function promptSecurity(method) {
    if (activeSecurityPrompt) return activeSecurityPrompt;
    const usesEmail = method === 'email';
    const userEmail = (window.BP_SPA_STATE && window.BP_SPA_STATE.user && window.BP_SPA_STATE.user.email) ? window.BP_SPA_STATE.user.email : '';
    activeSecurityPrompt = new Promise(function (resolve) {
      const overlay = document.createElement('div');
      overlay.id = 'bp-security-prompt';
      overlay.className = 'bp-backdrop';
      overlay.style.zIndex = '110';
      overlay.innerHTML = '<div class="bp-modal" style="padding:22px;max-width:420px;">' +
        '<h2 style="margin:0 0 8px;font-size:19px;">Confirm it is you</h2>' +
        (usesEmail ? '<div class="bp-card-compact bp-mb-3" data-security-otp-notice style="background:rgba(16,185,129,0.12);border:1.5px solid rgba(16,185,129,0.4);color:#10b981;padding:10px 14px;border-radius:8px;font-size:12.5px;display:flex;align-items:center;gap:10px;line-height:1.4;">' +
          '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" style="flex-shrink:0;"><polyline points="20 6 9 17 4 12"/></svg>' +
          '<span><strong style="color:#059669;font-weight:800;">OTP SENT to ' + (userEmail ? '(' + esc(userEmail) + ')' : 'your email') + '</strong><br><span style="color:var(--bp-text);font-size:11.5px;">A fresh security code was sent right away to your email. Check your inbox or spam folder.</span></span>' +
        '</div>' : '') +
        '<p class="bp-muted" style="font-size:13px;margin:0 0 14px;">Enter your PIN and a fresh ' + (usesEmail ? 'email' : 'authenticator') + ' code. The next five minutes of actions will be protected.</p>' +
        '<div class="bp-card-compact bp-hidden bp-mb-4" role="alert" data-security-error style="color:#fca5a5;border-color:#ef4444;"></div>' +
        '<form data-security-form autocomplete="off">' +
        '<div class="bp-field"><label class="bp-label">Security PIN</label><input class="bp-input" name="security_pin" type="password" inputmode="numeric" pattern="[0-9]{6,12}" autocomplete="off" required></div>' +
        '<div class="bp-field"><label class="bp-label">Six-digit ' + (usesEmail ? 'email' : 'authenticator') + ' code</label><input class="bp-input bp-mono" name="security_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></div>' +
        (usesEmail ? '<button type="button" class="bp-btn bp-btn-ghost bp-btn-sm bp-mb-4" data-security-send>Send / resend email code</button>' : '') +
        '<div class="bp-flex-gap"><button type="submit" class="bp-btn bp-btn-primary">Verify &amp; Continue</button><button type="button" class="bp-btn bp-btn-ghost" data-security-cancel>Cancel</button></div></form></div>';
      document.body.appendChild(overlay);
      const errBox = overlay.querySelector('[data-security-error]');
      const showError = function (msg) { errBox.textContent = msg; errBox.classList.remove('bp-hidden'); };
      const onKey = function (e) { if (e.key === 'Escape') { e.stopPropagation(); dismiss(false); } };
      function dismiss(ok) { window.removeEventListener('keydown', onKey, true); overlay.remove(); resolve(ok); }
      window.addEventListener('keydown', onKey, true);
      overlay.querySelector('[data-security-cancel]').addEventListener('click', function () { dismiss(false); });
      overlay.addEventListener('click', function (e) { if (e.target === overlay) dismiss(false); });
      async function sendCode() {
        const sendBtn = overlay.querySelector('[data-security-send]');
        if (sendBtn) sendBtn.disabled = true;
        try {
          const data = await apiPost('api/security/code', { purpose: 'stepup' });
          if (!data.ok) {
            showError(data.error || 'Email could not be sent.');
          } else {
            const noticeEl = overlay.querySelector('[data-security-otp-notice]');
            const targetEmail = data.email || userEmail;
            if (noticeEl && targetEmail) {
              noticeEl.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" style="flex-shrink:0;"><polyline points="20 6 9 17 4 12"/></svg>' +
                '<span><strong style="color:#059669;font-weight:800;">OTP SENT to (' + esc(targetEmail) + ')</strong><br><span style="color:var(--bp-text);font-size:11.5px;">A fresh security code was sent right away to your email. Check your inbox or spam folder.</span></span>';
            }
            toast('A fresh code was sent to your email.');
          }
        } catch (_) { showError('Unable to contact the server.'); }
        if (sendBtn) sendBtn.disabled = false;
      }
      if (usesEmail) {
        overlay.querySelector('[data-security-send]').addEventListener('click', sendCode);
        sendCode();
      }
      overlay.querySelector('[data-security-form]').addEventListener('submit', async function (e) {
        e.preventDefault();
        const form = e.currentTarget;
        const button = form.querySelector('button[type=submit]');
        button.disabled = true;
        try {
          const data = await apiPost('api/security/unlock', {
            security_pin: form.elements.security_pin.value,
            security_code: form.elements.security_code.value
          });
          form.elements.security_pin.value = '';
          form.elements.security_code.value = '';
          if (data.ok) dismiss(true);
          else showError(data.error || 'Incorrect PIN or code.');
        } catch (_) { showError('Security verification could not be completed.'); }
        button.disabled = false;
      });
      overlay.querySelector('[name=security_pin]').focus();
    }).finally(function () { activeSecurityPrompt = null; });
    return activeSecurityPrompt;
  }

  function toggleGuide(el) {
    const card = el.closest('.bp-section-guide');
    if (!card) return;
    card.classList.toggle('collapsed');
    const isCollapsed = card.classList.contains('collapsed');
    const txt = card.querySelector('.bp-guide-toggle-text');
    if (txt) txt.textContent = isCollapsed ? 'Show Guide' : 'Hide Guide';
    const sec = card.getAttribute('data-guide-section');
    if (sec) {
      try { localStorage.setItem('bp_guide_hidden_' + sec, isCollapsed ? '1' : '0'); } catch (_) {}
    }
  }

  document.querySelectorAll('.bp-section-guide').forEach(function (card) {
    const sec = card.getAttribute('data-guide-section');
    if (sec) {
      try {
        if (localStorage.getItem('bp_guide_hidden_' + sec) === '1') {
          card.classList.add('collapsed');
          const txt = card.querySelector('.bp-guide-toggle-text');
          if (txt) txt.textContent = 'Show Guide';
        }
      } catch (_) {}
    }
  });

  window.BP = { toast, copyText, apiPost, apiGet, url, esc, promptSecurity, toggleGuide };

  /* ─────────────────────────── Global Copy & Multi-Language Code Tabs ─────────────────────────── */
  document.addEventListener('click', function (e) {
    const copyAttrBtn = e.target.closest('[data-copy]');
    if (copyAttrBtn) {
      copyText(copyAttrBtn.getAttribute('data-copy') || '', 'Copied');
      return;
    }

    const copyTargetBtn = e.target.closest('[data-copy-target]');
    if (copyTargetBtn) {
      const target = document.getElementById(copyTargetBtn.getAttribute('data-copy-target') || '');
      if (target && target.value) copyText(target.value, 'Credential');
      else toast('Verify your PIN and code to reveal credentials first.', 'error');
      return;
    }

    const copyCodeBtn = e.target.closest('[data-copy-code]');
    if (copyCodeBtn) {
      const pane = copyCodeBtn.closest('.bp-code-pane');
      const codeEl = pane ? pane.querySelector('code') : null;
      if (codeEl) copyText(codeEl.textContent || '', 'Code snippet copied');
      return;
    }

    const langTab = e.target.closest('.bp-code-tab[data-lang]');
    if (langTab) {
      const group = langTab.closest('.bp-code-tabs');
      const lang = langTab.getAttribute('data-lang');
      if (!group || !lang) return;
      group.querySelectorAll('.bp-code-tab').forEach(function (b) {
        b.classList.toggle('active', b === langTab);
      });
      group.querySelectorAll('.bp-code-pane').forEach(function (p) {
        p.classList.toggle('bp-hidden', p.getAttribute('data-pane') !== lang);
      });
    }
  });

  /* ─────────────────────────── 1. Landing Page Live Blockchain Inspector ─────────────────────────── */
  const lookupForm = document.getElementById('bp-lookup-form');
  if (lookupForm) {
    const input = document.getElementById('bp-lookup-input');
    const out = document.getElementById('bp-lookup-result');
    let searchDebounce = null;

    const performLookup = async function () {
      const q = (input ? input.value : '').trim();
      if (!q || !out) {
        if (out) out.classList.add('bp-hidden');
        return;
      }

      out.classList.remove('bp-hidden');
      out.innerHTML = '<div class="bp-muted" style="display:flex;align-items:center;gap:8px;"><span class="bp-pulse-dot"></span><span>Querying live blockchain network &amp; ledger…</span></div>';
      const data = await apiGet('api/lookup?q=' + encodeURIComponent(q));
      if (!data.ok) {
        out.innerHTML = '<div style="color:#fca5a5;padding:6px 0;">' + esc(data.error || 'Address or invoice not found.') + '</div>';
        return;
      }

      if (data.type === 'invoice') {
        const payUrl = url('pay/' + encodeURIComponent(data.invoice_id));
        const statusBadge = data.status === 'confirmed' ? 'bp-badge-success' : (data.status === 'detected' ? 'bp-badge-info' : 'bp-badge-warn');
        out.innerHTML =
          '<div class="bp-row-between" style="padding:4px 0;">' +
          '<div><span class="bp-badge ' + statusBadge + '">' + esc(data.status.toUpperCase()) + '</span> ' +
          '<strong class="bp-mono" style="margin-left:8px;">' + esc(data.invoice_id) + '</strong>' +
          (data.title ? '<div class="bp-subtle" style="font-size:12px;margin-top:2px;">' + esc(data.title) + '</div>' : '') + '</div>' +
          '<div style="text-align:right;"><strong>$' + esc(data.fiat_amount) + ' ' + esc(data.fiat_currency) + '</strong>' +
          '<div class="bp-mono bp-subtle" style="font-size:12px;">' + esc(data.crypto_amount) + ' ' + esc(data.currency) + '</div>' +
          '<a href="' + esc(payUrl) + '" class="bp-btn bp-glass-btn-primary bp-btn-sm bp-mt-2" style="padding:2px 10px;font-size:12px;display:inline-block;">Open Checkout &rarr;</a></div>' +
          '</div>';
      } else if (data.type === 'xpub') {
        const rows = (data.samples || []).map(function (s) {
          return '<div class="bp-row-between" style="padding:6px 0;border-bottom:1px solid rgba(255,255,255,0.08);">' +
            '<span class="bp-subtle bp-mono">m/0/' + esc(s.index) + '</span>' +
            '<span class="bp-mono" style="font-size:13px;word-break:break-all;">' + esc(s.address) + '</span></div>';
        }).join('');
        out.innerHTML = '<div class="bp-badge bp-badge-success bp-mb-2">Valid Non-Custodial HD Key (' + esc(data.coin || 'BTC') + ')</div>' + rows;
      } else {
        const expLink = data.explorer_url
          ? ' <a href="' + esc(data.explorer_url) + '" target="_blank" rel="noopener" style="color:#34d399;font-size:12px;text-decoration:underline;margin-left:6px;">Explorer &rarr;</a>'
          : '';
        out.innerHTML =
          '<div class="bp-row-between">' +
          '<div><span class="bp-badge bp-badge-info">' + esc(data.coin) + '</span> ' +
          '<span class="bp-mono" style="font-size:13px;margin-left:6px;word-break:break-all;">' + esc(data.address) + '</span>' + expLink + '</div>' +
          '<div style="text-align:right;"><strong>' + esc(data.balance) + ' ' + esc(data.coin) + '</strong>' +
          '<div class="bp-subtle" style="font-size:12px;">' + esc(data.tx_count) + ' on-chain tx(s)</div></div></div>';
      }
    };

    lookupForm.addEventListener('submit', function (e) {
      e.preventDefault();
      clearTimeout(searchDebounce);
      performLookup();
    });

    if (input) {
      input.addEventListener('input', function () {
        clearTimeout(searchDebounce);
        const val = (input.value || '').trim();
        if (val.length < 3) {
          if (!val && out) out.classList.add('bp-hidden');
          return;
        }
        searchDebounce = setTimeout(performLookup, 300);
      });
    }
  }

  /* ─────────────────────────── Live Real-Time Crypto Rate Ticker (CoinMarketCap-Style Live Stream) ─────────────────────────── */
  const prevRates = {};
  const baseRates = {};
  const currentRates = {};

  const formatRate = function (sym, val) {
    if (sym === 'USDT-TRC20' || sym === 'USDT-ERC20') {
      return '$' + val.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 4 });
    }
    return '$' + val.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  };

  const updateCoinRate = function (sym, newRate, flash) {
    if (typeof newRate !== 'number' || isNaN(newRate) || newRate <= 0) return;
    const oldRate = prevRates[sym];
    currentRates[sym] = newRate;

    const cards = document.querySelectorAll('[data-rate-coin="' + sym + '"]');
    if (!cards.length) return;

    let flashClass = null;
    if (flash && typeof oldRate === 'number' && Math.abs(newRate - oldRate) > 0.0001) {
      flashClass = newRate > oldRate ? 'bp-rate-flash-up' : 'bp-rate-flash-down';
    }

    const formatted = formatRate(sym, newRate);

    cards.forEach(function (card) {
      const valEl = card.querySelector('.bp-rate-val');
      if (valEl) {
        valEl.textContent = formatted;
      }
      if (flashClass) {
        card.classList.remove('bp-rate-flash-up', 'bp-rate-flash-down');
        // trigger reflow for smooth re-animation
        void card.offsetWidth;
        card.classList.add(flashClass);
        if (card._flashTimer) clearTimeout(card._flashTimer);
        card._flashTimer = setTimeout(function () {
          card.classList.remove('bp-rate-flash-up', 'bp-rate-flash-down');
        }, 650);
      }
    });

    prevRates[sym] = newRate;
  };

  // Seed initial rates from DOM if present
  document.querySelectorAll('[data-rate-coin]').forEach(function (card) {
    const sym = card.getAttribute('data-rate-coin');
    const valEl = card.querySelector('.bp-rate-val');
    if (sym && valEl) {
      const raw = parseFloat((valEl.textContent || '').replace(/[^0-9.]/g, ''));
      if (!isNaN(raw) && raw > 0) {
        baseRates[sym] = raw;
        currentRates[sym] = raw;
        prevRates[sym] = raw;
      }
    }
  });

  const fetchWithTimeout = async function (url, timeoutMs) {
    if (typeof AbortController === 'undefined') {
      return fetch(url, { cache: 'no-store' });
    }
    const controller = new AbortController();
    const timer = setTimeout(function () { controller.abort(); }, timeoutMs || 1200);
    try {
      const res = await fetch(url, { cache: 'no-store', signal: controller.signal });
      clearTimeout(timer);
      return res;
    } catch (_) {
      clearTimeout(timer);
      return null;
    }
  };

  const pollRates = async function () {
    try {
      let rates = null;

      // 1. Direct browser query to Coinbase Live Exchange Rates API (open CORS, high uptime, zero auth)
      try {
        const cbRes = await fetchWithTimeout('https://api.coinbase.com/v2/exchange-rates?currency=USD', 1200);
        if (cbRes && cbRes.ok) {
          const cbData = await cbRes.json();
          const inv = cbData && cbData.data && cbData.data.rates ? cbData.data.rates : null;
          if (inv && inv.BTC && parseFloat(inv.BTC) > 0) {
            rates = {
              'BTC': parseFloat((1.0 / parseFloat(inv.BTC)).toFixed(2)),
              'ETH': inv.ETH && parseFloat(inv.ETH) > 0 ? parseFloat((1.0 / parseFloat(inv.ETH)).toFixed(2)) : 3650.00,
              'BCH': inv.BCH && parseFloat(inv.BCH) > 0 ? parseFloat((1.0 / parseFloat(inv.BCH)).toFixed(2)) : 490.00,
              'LTC': inv.LTC && parseFloat(inv.LTC) > 0 ? parseFloat((1.0 / parseFloat(inv.LTC)).toFixed(2)) : 105.00,
              'USDT-TRC20': 1.00,
              'USDT-ERC20': 1.00,
            };
          }
        }
      } catch (_) {}

      // 2. Failover to Binance Public Spot Ticker API
      if (!rates) {
        try {
          const bnRes = await fetchWithTimeout('https://api.binance.com/api/v3/ticker/price?symbols=%5B%22BTCUSDT%22,%22ETHUSDT%22,%22BCHUSDT%22,%22LTCUSDT%22%5D', 1200);
          if (bnRes && bnRes.ok) {
            const bnData = await bnRes.json();
            if (Array.isArray(bnData)) {
              const m = {};
              bnData.forEach(function (row) { m[row.symbol] = parseFloat(row.price); });
              if (m.BTCUSDT) {
                rates = {
                  'BTC': m.BTCUSDT,
                  'ETH': m.ETHUSDT || 3650.00,
                  'BCH': m.BCHUSDT || 490.00,
                  'LTC': m.LTCUSDT || 105.00,
                  'USDT-TRC20': 1.00,
                  'USDT-ERC20': 1.00,
                };
              }
            }
          }
        } catch (_) {}
      }

      // 3. Failover to CoinGecko Simple Price API
      if (!rates) {
        try {
          const cgRes = await fetchWithTimeout('https://api.coingecko.com/api/v3/simple/price?ids=bitcoin,ethereum,bitcoin-cash,litecoin,tether&vs_currencies=usd', 1200);
          if (cgRes && cgRes.ok) {
            const cgData = await cgRes.json();
            if (cgData && cgData.bitcoin && cgData.bitcoin.usd) {
              rates = {
                'BTC': cgData.bitcoin.usd,
                'ETH': cgData.ethereum ? cgData.ethereum.usd : 3650.00,
                'BCH': cgData['bitcoin-cash'] ? cgData['bitcoin-cash'].usd : 490.00,
                'LTC': cgData.litecoin ? cgData.litecoin.usd : 105.00,
                'USDT-TRC20': cgData.tether ? cgData.tether.usd : 1.00,
                'USDT-ERC20': cgData.tether ? cgData.tether.usd : 1.00,
              };
            }
          }
        } catch (_) {}
      }

      // 4. Failover to backend gateway rates (/api/rates)
      if (!rates) {
        const res = await apiGet('api/rates');
        if (res && res.ok && res.rates) {
          rates = res.rates;
        }
      }

      // Update base anchor rates & apply to DOM
      if (rates) {
        Object.keys(rates).forEach(function (sym) {
          const r = parseFloat(rates[sym]);
          if (!isNaN(r) && r > 0) {
            baseRates[sym] = r;
            updateCoinRate(sym, r, true);
          }
        });

        const liveBadge = document.getElementById('bp-rates-live-badge');
        const disclaimerText = document.getElementById('bp-rates-disclaimer-text');
        if (liveBadge) liveBadge.classList.remove('bp-hidden');
        if (disclaimerText) {
          disclaimerText.textContent = 'Real-time multi-oracle feed synchronized. Live checkout locks real-time multi-oracle rates for 15 minutes.';
        }
      }

      // 5. Query live automated USD/NGN fiat market rate
      let liveNgn = null;
      try {
        const cbRes = await fetchWithTimeout('https://api.coinbase.com/v2/exchange-rates?currency=USD', 1200);
        if (cbRes && cbRes.ok) {
          const cbData = await cbRes.json();
          if (cbData && cbData.data && cbData.data.rates && cbData.data.rates.NGN) {
            const nv = parseFloat(cbData.data.rates.NGN);
            if (!isNaN(nv) && nv > 100) liveNgn = nv;
          }
        }
      } catch (_) {}

      if (!liveNgn) {
        try {
          const erRes = await fetchWithTimeout('https://open.er-api.com/v6/latest/USD', 1200);
          if (erRes && erRes.ok) {
            const erData = await erRes.json();
            if (erData && erData.rates && erData.rates.NGN) {
              const nv2 = parseFloat(erData.rates.NGN);
              if (!isNaN(nv2) && nv2 > 100) liveNgn = nv2;
            }
          }
        } catch (_) {}
      }

      if (!liveNgn) {
        try {
          const cgRes = await fetchWithTimeout('https://api.coingecko.com/api/v3/simple/price?ids=tether&vs_currencies=ngn', 1200);
          if (cgRes && cgRes.ok) {
            const cgData = await cgRes.json();
            if (cgData && cgData.tether && cgData.tether.ngn) {
              const nv3 = parseFloat(cgData.tether.ngn);
              if (!isNaN(nv3) && nv3 > 100) liveNgn = nv3;
            }
          }
        } catch (_) {}
      }

      if (!liveNgn) {
        try {
          const bgRes = await apiGet('api/rates');
          if (bgRes && bgRes.ok && bgRes.usd_ngn_base) {
            liveNgn = parseFloat(bgRes.usd_ngn_base);
          }
        } catch (_) {}
      }

      if (liveNgn && liveNgn > 100) {
        window.BP_GLOBAL_USD_NGN = liveNgn;
        updateUsdNgnDisplay(liveNgn);
        try {
          apiPost('api/rates/sync-fiat', { rate: liveNgn, source: 'browser' });
        } catch (_) {}
      }
    } catch (_) {}
  };

  const updateUsdNgnDisplay = function (globalNgn) {
    if (!globalNgn || globalNgn <= 0) return;
    const globalEl = document.getElementById('bp-fx-global-val');
    const effectiveEl = document.getElementById('bp-fx-effective-val');
    const statusBadge = document.getElementById('bp-fx-status-badge');
    const manualInput = document.getElementById('bp-admin-usd-ngn-input');
    const markupInput = document.getElementById('bp-admin-markup-input');
    const prefundFxRate = document.getElementById('bp-prefund-fx-rate');
    const payhubLiveRate = document.getElementById('bp-payhub-live-rate');

    const markupVal = markupInput ? parseFloat(markupInput.value) || 0 : (window.BP_STATE && window.BP_STATE.admin && window.BP_STATE.admin.settings ? parseFloat(window.BP_STATE.admin.settings.exchange_rate_markup_percent) || 0 : 0);
    const manualVal = manualInput ? parseFloat(manualInput.value) || 0 : 0;
    const isManual = manualVal > 0;
    const effectiveRate = isManual ? manualVal : (globalNgn * (1.0 + (markupVal / 100.0)));

    if (globalEl) {
      globalEl.innerHTML = '&#8358;' + globalNgn.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    if (effectiveEl) {
      effectiveEl.innerHTML = '&#8358;' + effectiveRate.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    if (statusBadge) {
      statusBadge.textContent = isManual ? 'Manual Override' : ('Auto FX +' + markupVal.toFixed(1) + '%');
      statusBadge.className = 'bp-badge ' + (isManual ? 'bp-badge-warn' : 'bp-badge-info');
    }
    if (prefundFxRate) {
      prefundFxRate.innerHTML = '&#8358;' + effectiveRate.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    if (payhubLiveRate) {
      payhubLiveRate.innerHTML = '$1.00 = &#8358;' + effectiveRate.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    // Real-time merchant-specific exchange markup & effective rate display
    const merchantGlobalEl = document.getElementById('bp-merchant-fx-global-val');
    const merchantEffectiveEl = document.getElementById('bp-merchant-fx-effective-val');
    const merchantStatusBadge = document.getElementById('bp-merchant-fx-status-badge');
    const merchantMarkupInput = document.getElementById('bp-merchant-markup-input');

    if (merchantGlobalEl) {
      merchantGlobalEl.innerHTML = '&#8358;' + globalNgn.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    if (merchantEffectiveEl || merchantStatusBadge) {
      let mMarkup = 0.0;
      if (merchantMarkupInput && merchantMarkupInput.value !== '') {
        mMarkup = parseFloat(merchantMarkupInput.value);
        if (isNaN(mMarkup) || mMarkup < 0) mMarkup = 0.0;
        if (mMarkup > 1.0) mMarkup = 1.0;
      } else if (window.BP_SPA_STATE && window.BP_SPA_STATE.user && window.BP_SPA_STATE.user.exchange_markup_percent) {
        mMarkup = parseFloat(window.BP_SPA_STATE.user.exchange_markup_percent) || 0.0;
      }
      const mEffectiveRate = globalNgn * (1.0 + (mMarkup / 100.0));
      if (merchantEffectiveEl) {
        merchantEffectiveEl.innerHTML = '&#8358;' + mEffectiveRate.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      }
      if (merchantStatusBadge) {
        if (mMarkup > 0) {
          merchantStatusBadge.textContent = 'Auto FX +' + mMarkup.toFixed(2) + '%';
          merchantStatusBadge.className = 'bp-badge bp-badge-info';
        } else {
          merchantStatusBadge.textContent = 'Spot Rate (0.0% Markup)';
          merchantStatusBadge.className = 'bp-badge bp-badge-neutral';
        }
      }
    }

    updatePayhubCalc(effectiveRate);
  };

  const updatePayhubCalc = function (effectiveRate) {
    const usdInput = document.getElementById('bp-payhub-usd-input');
    const baseEl = document.getElementById('bp-payhub-calc-base');
    const feeEl = document.getElementById('bp-payhub-calc-fee');
    const payEl = document.getElementById('bp-payhub-calc-pay');
    const getEl = document.getElementById('bp-payhub-calc-get');
    if (!usdInput || !payEl || !getEl) return;
    const usd = parseFloat(usdInput.value) || 0;
    const rate = effectiveRate || window.BP_GLOBAL_USD_NGN || (window.BP_SPA_STATE && parseFloat(window.BP_SPA_STATE.usd_ngn_rate)) || 1600.0;
    const baseNgn = usd * rate;

    // Calculate PayHub fee: 1.5% + ₦100 (flat waived below ₦2,500), cap ₦2,000
    let feeNgn = 0;
    const feeBearer = (window.BP_SPA_STATE && window.BP_SPA_STATE.payhub_fee_bearer) || 'merchant';
    if (baseNgn > 0 && feeBearer === 'merchant') {
      feeNgn = (baseNgn < 2500) ? (baseNgn * 0.015) : (baseNgn * 0.015 + 100);
      if (feeNgn > 2000) feeNgn = 2000;
    }
    const totalNgn = baseNgn + feeNgn;

    if (baseEl) {
      baseEl.innerHTML = '&#8358;' + baseNgn.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' NGN';
    }
    if (feeEl) {
      feeEl.innerHTML = feeNgn > 0
        ? ('+ &#8358;' + feeNgn.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' NGN')
        : '&#8358;0.00 NGN';
    }
    payEl.innerHTML = '&#8358;' + totalNgn.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' NGN';
    getEl.textContent = '$' + usd.toFixed(2) + ' USD';
  };

  const updateCryptoCalc = function () {
    const usdInput = document.getElementById('bp-crypto-usd-input');
    const coinSelect = document.getElementById('bp-crypto-coin-select');
    const liveRateEl = document.getElementById('bp-crypto-live-rate');
    const payEl = document.getElementById('bp-crypto-calc-pay');
    const getEl = document.getElementById('bp-crypto-calc-get');
    if (!usdInput || !coinSelect || !payEl || !getEl) return;

    const usd = parseFloat(usdInput.value) || 0;
    const coin = coinSelect.value;
    if (!coin) {
      if (liveRateEl) liveRateEl.textContent = 'No coin configured';
      payEl.textContent = '--';
      getEl.textContent = '$' + usd.toFixed(2) + ' USD';
      return;
    }

    const rate = (currentRates && currentRates[coin]) ? currentRates[coin] : 1.0;

    if (liveRateEl) {
      liveRateEl.textContent = '1 ' + coin + ' = $' + rate.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' USD';
    }
    const decimals = (coin === 'USDT-TRC20' || coin === 'USDT-ERC20') ? 2 : 8;
    const cryptoAmt = rate > 0 ? (usd / rate).toFixed(decimals) : '0';
    payEl.textContent = cryptoAmt + ' ' + coin;
    getEl.textContent = '$' + usd.toFixed(2) + ' USD';
  };

  const setupRealTimeCalculators = function () {
    const manualInput = document.getElementById('bp-admin-usd-ngn-input');
    const markupInput = document.getElementById('bp-admin-markup-input');
    const clearBtn = document.getElementById('bp-btn-clear-auto-fx');
    const merchantMarkupInput = document.getElementById('bp-merchant-markup-input');
    const resetMerchantBtn = document.getElementById('bp-btn-reset-merchant-markup');

    const recalc = function () {
      const globalNgn = window.BP_GLOBAL_USD_NGN || (window.BP_SPA_STATE && parseFloat(window.BP_SPA_STATE.usd_ngn_base)) || 1600.0;
      updateUsdNgnDisplay(globalNgn);
    };

    if (manualInput) manualInput.addEventListener('input', recalc);
    if (markupInput) markupInput.addEventListener('input', recalc);
    if (clearBtn && manualInput) {
      clearBtn.addEventListener('click', function () {
        manualInput.value = '';
        recalc();
        manualInput.focus();
      });
    }

    if (merchantMarkupInput) {
      merchantMarkupInput.addEventListener('input', recalc);
    }
    if (resetMerchantBtn && merchantMarkupInput) {
      resetMerchantBtn.addEventListener('click', function () {
        merchantMarkupInput.value = '0.00';
        recalc();
        merchantMarkupInput.focus();
      });
    }

    // Run initial sync to ensure merchant and admin live displays match current state
    recalc();

    const payhubUsdInput = document.getElementById('bp-payhub-usd-input');
    if (payhubUsdInput) {
      payhubUsdInput.addEventListener('input', function () { updatePayhubCalc(); });
    }

    const cryptoUsdInput = document.getElementById('bp-crypto-usd-input');
    const cryptoCoinSelect = document.getElementById('bp-crypto-coin-select');
    if (cryptoUsdInput) {
      cryptoUsdInput.addEventListener('input', updateCryptoCalc);
    }
    if (cryptoCoinSelect) {
      cryptoCoinSelect.addEventListener('change', updateCryptoCalc);
    }
    updateCryptoCalc();
  };
  setTimeout(setupRealTimeCalculators, 100);

  // Activate live market rates polling, WebSocket stream and micro-ticks if rates grid or dashboard bar is present
  const ratesGrid = document.getElementById('bp-rates-grid') || document.getElementById('bp-dash-rates-bar') || document.querySelector('[data-rate-coin]');
  if (ratesGrid) {
    // Only start ticker streams AFTER the window has finished loading to prevent any browser tab spinner rolling
    const startTickerStreams = function () {
      // Re-seed rates from DOM elements in case page rendered dynamically
      document.querySelectorAll('[data-rate-coin]').forEach(function (card) {
        const sym = card.getAttribute('data-rate-coin');
        const valEl = card.querySelector('.bp-rate-val');
        if (sym && valEl) {
          const raw = parseFloat((valEl.textContent || '').replace(/[^0-9.]/g, ''));
          if (!isNaN(raw) && raw > 0) {
            if (!baseRates[sym]) baseRates[sym] = raw;
            if (!currentRates[sym]) currentRates[sym] = raw;
            if (!prevRates[sym]) prevRates[sym] = raw;
          }
        }
      });

      setTimeout(pollRates, 400);
      setInterval(pollRates, 10000);

      // Real-time WebSocket connection to Binance Public Ticker Stream (optional enhancement)
      if (typeof WebSocket !== 'undefined') {
        let ws = null;
        let wsAttempts = 0;
        const startWsStream = function () {
          if (wsAttempts >= 2) return; // Do not loop endlessly if blocked or offline
          wsAttempts++;
          try {
            ws = new WebSocket('wss://stream.binance.com:9443/ws/btcusdt@trade/ethusdt@trade/ltcusdt@trade/bchusdt@trade');
            ws.onmessage = function (event) {
              try {
                const data = JSON.parse(event.data);
                const pair = data.s;
                const price = parseFloat(data.p);
                if (!pair || isNaN(price) || price <= 0) return;
                let coin = null;
                if (pair === 'BTCUSDT') coin = 'BTC';
                else if (pair === 'ETHUSDT') coin = 'ETH';
                else if (pair === 'LTCUSDT') coin = 'LTC';
                else if (pair === 'BCHUSDT') coin = 'BCH';
                if (coin) {
                  baseRates[coin] = price;
                  updateCoinRate(coin, price, true);
                }
              } catch (_) {}
            };
            ws.onerror = function () {
              try { ws.close(); } catch (_) {}
            };
            ws.onclose = function () {
              if (wsAttempts < 2) {
                setTimeout(startWsStream, 20000);
              }
            };
          } catch (_) {}
        };
        startWsStream();
      }

      // CoinMarketCap-style continuous micro-tick simulation loop (every 750ms)
      const microCoins = ['BTC', 'ETH', 'LTC', 'BCH'];
      setInterval(function () {
        if (typeof document !== 'undefined' && document.hidden) return; // Pause ticks when tab is inactive to preserve CPU
        const sym = microCoins[Math.floor(Math.random() * microCoins.length)];
        const base = baseRates[sym];
        if (!base || base <= 0) return;

        const curr = currentRates[sym] || base;
        // Mean reversion toward the verified base rate to guarantee zero cumulative drift
        const deviation = (curr - base) / base;
        const meanReversion = -deviation * 0.45;
        const randomStep = (Math.random() * 0.0006 - 0.0003); // +/- 0.03%
        const deltaPercent = meanReversion + randomStep;
        let newPrice = curr * (1 + deltaPercent);
        newPrice = parseFloat(newPrice.toFixed(2));

        if (newPrice !== curr && Math.abs(newPrice - curr) >= 0.01) {
          updateCoinRate(sym, newPrice, true);
        }
      }, 750);
    };

    if (document.readyState === 'complete') {
      startTickerStreams();
    } else {
      window.addEventListener('load', function () {
        setTimeout(startTickerStreams, 500);
      });
    }
  }

  /* ─────────────────────────── 2. Installer Stage 3 Live Brand Preview ─────────────────────────── */
  const titleInput = document.getElementById('bp-install-title');
  const colorInput = document.getElementById('bp-install-color');
  const previewBadge = document.getElementById('bp-install-badge-preview');
  if (titleInput && previewBadge) {
    const syncBrand = function () {
      const val = (titleInput.value || 'BlockPayne').trim();
      const ch = (val.match(/[a-zA-Z0-9]/) || [val.charAt(0) || 'B'])[0].toUpperCase();
      previewBadge.textContent = ch;
      if (colorInput && /^#[0-9a-fA-F]{6}$/.test(colorInput.value)) {
        previewBadge.style.setProperty('--bp-accent', colorInput.value);
      }
    };
    titleInput.addEventListener('input', syncBrand);
    if (colorInput) colorInput.addEventListener('input', syncBrand);
  }

  const installMfa = document.getElementById('bp-install-mfa-method');
  if (installMfa) {
    const form = document.getElementById('bp-install-admin-form');
    const totpBox = document.getElementById('bp-install-totp');
    const emailBox = document.getElementById('bp-install-email');
    const sender = form && form.querySelector('[name="mail_from_address"]');
    const syncFactor = function () {
      const email = installMfa.value === 'email';
      if (totpBox) totpBox.classList.toggle('bp-hidden', email);
      if (emailBox) emailBox.classList.toggle('bp-hidden', !email);
      if (sender) sender.required = true;
    };
    installMfa.addEventListener('change', syncFactor);
    syncFactor();
    const sendBtn = document.getElementById('bp-install-send-code');
    if (sendBtn && form) {
      sendBtn.addEventListener('click', async function (e) {
        e.preventDefault();
        const email = form.querySelector('[name="admin_email"]');
        if (!email || !email.reportValidity() || !sender || !sender.reportValidity()) return;
        sendBtn.disabled = true;
        try {
          const fd = new FormData(form);
          fd.set('install_action', 'send_admin_code');
          const res = await fetch(form.action, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-CSRF-Token': CSRF },
            body: fd
          });
          const data = await res.json();
          toast(data.message || data.error || 'Unable to send email code.', data.ok ? undefined : 'error');
        } catch (_) {
          toast('Unable to contact installer. Please retry.', 'error');
        } finally {
          sendBtn.disabled = false;
        }
      });
      form.addEventListener('submit', function (e) {
        if (e.submitter === sendBtn) return;
        const btn = form.querySelector('button[type=submit]:not([name=install_action])');
        if (btn) { btn.disabled = true; btn.textContent = 'Creating secure admin…'; }
      });
    }
  }

  /* ─────────────────────────── Secure account enrollment + camera-only KYC/KYB ─────────────────────────── */
  const enrollForm = document.getElementById('bp-enroll-form');
  if (enrollForm) {
    const method = document.getElementById('bp-enroll-method');
    const totpBox = document.getElementById('bp-enroll-totp');
    const emailBox = document.getElementById('bp-enroll-email');
    const emailCode = document.getElementById('bp-enroll-email-code');
    const totpCode = document.getElementById('bp-enroll-totp-code');
    const requireEmail = enrollForm.dataset.requireEmail === '1';
    const sync = function () {
      const useTotp = method.value === 'totp';
      totpBox.classList.toggle('bp-hidden', !useTotp);
      emailBox.classList.toggle('bp-hidden', !requireEmail && useTotp);
      totpCode.required = useTotp;
      emailCode.required = requireEmail || !useTotp;
    };
    method.addEventListener('change', sync);
    sync();
    document.getElementById('bp-enroll-send-code').addEventListener('click', async function (e) {
      const btn = e.currentTarget;
      btn.disabled = true;
      try {
        const sender = enrollForm.querySelector('[name="mail_from_address"]');
        if (sender && !sender.reportValidity()) { btn.disabled = false; return; }
        const data = await apiPost('api/security/code', {
          purpose: 'verify_email',
          ...(sender ? { mail_from_address: sender.value.trim() } : {})
        });
        toast(data.ok ? 'Email code sent. Check your inbox.' : (data.error || 'Could not send the code.'), data.ok ? undefined : 'error');
      } catch (_) { toast('Unable to reach the server.', 'error'); }
      btn.disabled = false;
    });
  }

  const kycForm = document.getElementById('bp-kyc-form');
  if (kycForm) {
    const hasExistingId = kycForm.dataset.hasId === '1';
    const hasExistingSelfie = kycForm.dataset.hasSelfie === '1';
    const hasExistingBiz = kycForm.dataset.hasBusiness === '1';

    const entity = document.getElementById('bp-kyc-entity');
    const businessBox = document.getElementById('bp-kyc-business');
    const regNumber = kycForm.querySelector('[name=registration_number]');
    const businessFile = kycForm.querySelector('[name=business_document]');
    const syncBusiness = function () {
      const isBusiness = entity.value === 'business';
      businessBox.classList.toggle('bp-hidden', !isBusiness);
      regNumber.required = isBusiness;
      businessFile.required = isBusiness && !hasExistingBiz;
    };
    entity.addEventListener('change', syncBusiness);
    syncBusiness();

    const cameraBtn = document.getElementById('bp-kyc-camera');
    const snapshotBtn = document.getElementById('bp-kyc-snapshot');
    const video = document.getElementById('bp-kyc-video');
    const preview = document.getElementById('bp-kyc-preview');
    const cameraStatus = document.getElementById('bp-kyc-camera-status');
    let stream = null;
    let selfieBlob = null;
    let previewUrl = null;
    function stopCamera() {
      if (stream) { stream.getTracks().forEach(function (track) { track.stop(); }); stream = null; }
      video.srcObject = null;
      video.classList.add('bp-hidden');
      snapshotBtn.disabled = true;
    }
    window.addEventListener('pagehide', stopCamera);
    cameraBtn.addEventListener('click', async function () {
      if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        cameraStatus.textContent = 'Camera capture requires HTTPS and a browser with camera permission.';
        toast(cameraStatus.textContent, 'error');
        return;
      }
      stopCamera();
      selfieBlob = null;
      preview.classList.add('bp-hidden');
      if (previewUrl) { URL.revokeObjectURL(previewUrl); previewUrl = null; }
      try {
        stream = await navigator.mediaDevices.getUserMedia({ audio: false, video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } } });
        video.srcObject = stream;
        await video.play();
        video.classList.remove('bp-hidden');
        snapshotBtn.disabled = false;
        cameraStatus.textContent = 'Camera on. Look at the lens and tap Take Selfie Snapshot.';
      } catch (_) {
        stopCamera(); // If video playback fails after permission, release the camera too.
        cameraStatus.textContent = 'Camera access was denied or unavailable. Enable it in browser settings and retry.';
        toast(cameraStatus.textContent, 'error');
      }
    });
    snapshotBtn.addEventListener('click', function () {
      if (!stream || !video.videoWidth || !video.videoHeight) return;
      if (video.videoWidth < 160 || video.videoHeight < 160) {
        toast('Camera resolution is too low for identity review (minimum 160 by 160).', 'error'); return;
      }
      snapshotBtn.disabled = true;
      const canvas = document.createElement('canvas');
      const ratio = Math.min(1, 1280 / video.videoWidth);
      canvas.width = Math.round(video.videoWidth * ratio);
      canvas.height = Math.round(video.videoHeight * ratio);
      canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
      canvas.toBlob(function (blob) {
        if (!blob) { snapshotBtn.disabled = false; toast('Could not capture selfie. Try again.', 'error'); return; }
        selfieBlob = blob;
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = URL.createObjectURL(blob);
        preview.src = previewUrl;
        preview.classList.remove('bp-hidden');
        const selfieWrap = document.getElementById('bp-selfie-preview-wrap');
        if (selfieWrap) selfieWrap.classList.remove('bp-hidden');
        cameraStatus.textContent = 'Fresh selfie captured from your camera. You can retake it before submitting.';
        stopCamera();
      }, 'image/jpeg', 0.88);
    });

    // Client-side Antivirus & Pre-Upload File Inspection
    async function clientScanFile(file) {
      if (!file) return { clean: true };
      const slice = file.slice(0, Math.min(file.size, 65536));
      const buf = await slice.arrayBuffer();
      const u8 = new Uint8Array(buf);
      let text = '';
      for (let i = 0; i < Math.min(u8.length, 4096); i++) {
        text += String.fromCharCode(u8[i]);
      }
      const lower = text.toLowerCase();

      // Check EICAR
      if (text.includes('EICAR-STANDARD-ANTIVIRUS-TEST-FILE')) {
        return { clean: false, signature: 'EICAR_TEST_VIRUS', reason: 'EICAR test virus signature detected.' };
      }
      // Check MZ or ELF headers
      if (u8.length >= 2 && u8[0] === 0x4D && u8[1] === 0x5A) {
        return { clean: false, signature: 'WIN32_PE_EXECUTABLE', reason: 'Windows executable binary (PE/EXE) blocked.' };
      }
      if (u8.length >= 4 && u8[0] === 0x7F && u8[1] === 0x45 && u8[2] === 0x4C && u8[3] === 0x46) {
        return { clean: false, signature: 'LINUX_ELF_BINARY', reason: 'Linux ELF binary executable blocked.' };
      }
      // Check webshell tags
      if (lower.includes('<?php') || lower.includes('<?=') || lower.includes('<script')) {
        return { clean: false, signature: 'SCRIPT_PAYLOAD', reason: 'Embedded script or webshell tag blocked.' };
      }
      return { clean: true };
    }

    const alertBanner = document.getElementById('bp-antimalware-alert');
    function showAvAlert(msg) {
      if (alertBanner) {
        alertBanner.innerHTML = '<strong>🛡️ Antivirus Threat Blocked:</strong> ' + esc(msg);
        alertBanner.classList.remove('bp-hidden');
      }
      toast(msg, 'error');
    }
    function hideAvAlert() {
      if (alertBanner) alertBanner.classList.add('bp-hidden');
    }

    function formatBytes(bytes) {
      if (bytes < 1024) return bytes + ' B';
      if (bytes < 1048576) return (bytes / 1024).toFixed(1) + ' KB';
      return (bytes / 1048576).toFixed(2) + ' MB';
    }

    // ID document preview & pre-scan
    const idInput = kycForm.querySelector('[name=identity_document]');
    const idPreviewWrap = document.getElementById('bp-id-preview-wrap');
    const idThumb = document.getElementById('bp-id-thumb');
    const idPdfBadge = document.getElementById('bp-id-pdf-badge');
    const idFilename = document.getElementById('bp-id-filename');
    const idFilesize = document.getElementById('bp-id-filesize');

    if (idInput) {
      idInput.addEventListener('change', async function () {
        const file = idInput.files && idInput.files[0];
        if (!file) {
          if (idPreviewWrap) idPreviewWrap.classList.add('bp-hidden');
          return;
        }
        hideAvAlert();
        const scan = await clientScanFile(file);
        if (!scan.clean) {
          showAvAlert(scan.reason + ' (File: ' + file.name + ')');
          idInput.value = '';
          if (idPreviewWrap) idPreviewWrap.classList.add('bp-hidden');
          return;
        }
        if (idPreviewWrap) {
          if (idFilename) idFilename.textContent = file.name;
          if (idFilesize) idFilesize.textContent = formatBytes(file.size);
          const isPdf = file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf');
          if (isPdf) {
            if (idThumb) idThumb.classList.add('bp-hidden');
            if (idPdfBadge) idPdfBadge.classList.remove('bp-hidden');
          } else {
            if (idThumb) {
              idThumb.src = URL.createObjectURL(file);
              idThumb.classList.remove('bp-hidden');
            }
            if (idPdfBadge) idPdfBadge.classList.add('bp-hidden');
          }
          idPreviewWrap.classList.remove('bp-hidden');
        }
      });
    }

    // Business document preview & pre-scan
    const bizInput = kycForm.querySelector('[name=business_document]');
    const bizPreviewWrap = document.getElementById('bp-biz-preview-wrap');
    const bizThumb = document.getElementById('bp-biz-thumb');
    const bizPdfBadge = document.getElementById('bp-biz-pdf-badge');
    const bizFilename = document.getElementById('bp-biz-filename');
    const bizFilesize = document.getElementById('bp-biz-filesize');

    if (bizInput) {
      bizInput.addEventListener('change', async function () {
        const file = bizInput.files && bizInput.files[0];
        if (!file) {
          if (bizPreviewWrap) bizPreviewWrap.classList.add('bp-hidden');
          return;
        }
        hideAvAlert();
        const scan = await clientScanFile(file);
        if (!scan.clean) {
          showAvAlert(scan.reason + ' (File: ' + file.name + ')');
          bizInput.value = '';
          if (bizPreviewWrap) bizPreviewWrap.classList.add('bp-hidden');
          return;
        }
        if (bizPreviewWrap) {
          if (bizFilename) bizFilename.textContent = file.name;
          if (bizFilesize) bizFilesize.textContent = formatBytes(file.size);
          const isPdf = file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf');
          if (isPdf) {
            if (bizThumb) bizThumb.classList.add('bp-hidden');
            if (bizPdfBadge) bizPdfBadge.classList.remove('bp-hidden');
          } else {
            if (bizThumb) {
              bizThumb.src = URL.createObjectURL(file);
              bizThumb.classList.remove('bp-hidden');
            }
            if (bizPdfBadge) bizPdfBadge.classList.add('bp-hidden');
          }
          bizPreviewWrap.classList.remove('bp-hidden');
        }
      });
    }

    kycForm.addEventListener('submit', async function (e) {
      e.preventDefault();
      if (!selfieBlob && !hasExistingSelfie) { toast('Turn on the camera and take a live selfie snapshot first.', 'error'); return; }
      const idInputEl = kycForm.querySelector('[name=identity_document]');
      const idFile = idInputEl ? idInputEl.files[0] : null;
      if (!idFile && !hasExistingId) { toast('Upload your government ID first.', 'error'); return; }
      if ((idFile && idFile.size > 5242880) || (selfieBlob && selfieBlob.size > 5242880) || (businessFile.files[0] && businessFile.files[0].size > 5242880)) {
        toast('Each document must be at most 5 MB.', 'error'); return;
      }
      const submit = kycForm.querySelector('button[type=submit]');
      submit.disabled = true;
      async function upload() {
        const body = new FormData(kycForm);
        if (selfieBlob) {
          body.set('selfie', selfieBlob, 'camera-selfie.jpg');
        }
        const response = await fetch(kycForm.action, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-CSRF-Token': CSRF }, body });
        return response.json();
      }
      try {
        let data = await upload();
        if (data.security_required && await promptSecurity(kycForm.dataset.mfaMethod)) data = await upload();
        if (data.ok) { toast('Identity submitted. Awaiting admin review.'); window.location.reload(); }
        else toast(data.error || 'Could not submit identity documents.', 'error');
      } catch (_) { toast('Identity submission failed. Check your connection and retry.', 'error'); }
      submit.disabled = false;
    });
  }

  const editToggleBtn = document.getElementById('bp-kyc-edit-toggle');
  const editContainer = document.getElementById('bp-kyc-edit-container');
  if (editToggleBtn && editContainer) {
    editToggleBtn.addEventListener('click', function () {
      editContainer.classList.toggle('bp-hidden');
      const isHidden = editContainer.classList.contains('bp-hidden');
      const btnSpan = editToggleBtn.querySelector('span');
      if (btnSpan) {
        btnSpan.textContent = isHidden ? 'Edit / Re-upload Documents' : 'Hide Edit Form';
      }
      if (!isHidden) {
        editContainer.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    });
  }

  /* ─────────────────────────── 3. Live Buyer Checkout Blockchain Watcher ─────────────────────────── */
  if (window.BP_CHECKOUT) {
    initCheckoutWatcher(window.BP_CHECKOUT);
  }

  function initCheckoutWatcher(cfg) {
    let remaining = Number(cfg.remaining_seconds || 0);
    let currentStatus = cfg.status || 'pending';
    const timerEl = document.getElementById('bp-checkout-timer');

    // Notify parent window that inline checkout iframe is loaded & ready
    if (window.parent && window.parent !== window) {
      try {
        window.parent.postMessage({
          type: 'blockpayne:ready',
          invoice_id: cfg.invoice_id,
          status: currentStatus
        }, '*');
      } catch (_) {}
    }

    if (timerEl && remaining > 0) {
      const timerInterval = setInterval(function () {
        if (currentStatus === 'confirmed' || currentStatus === 'expired') {
          clearInterval(timerInterval);
          return;
        }
        remaining = Math.max(0, remaining - 1);
        const m = String(Math.floor(remaining / 60)).padStart(2, '0');
        const s = String(remaining % 60).padStart(2, '0');
        timerEl.textContent = m + ':' + s;
        if (remaining <= 0 && currentStatus === 'pending') {
          clearInterval(timerInterval);
          timerEl.textContent = 'Expired';
          timerEl.style.color = '#ef4444';
          pollChainOnce(false);
        }
      }, 1000);
    }

    function applyCheckoutStatus(inv) {
      if (!inv) return;
      const prev = currentStatus;
      currentStatus = inv.status;

      const s1 = document.getElementById('bp-step-pending');
      const s2 = document.getElementById('bp-step-detected');
      const s3 = document.getElementById('bp-step-confirmed');
      const banner = document.getElementById('bp-checkout-status-banner');
      const txBox = document.getElementById('bp-checkout-tx');
      const expLink = document.getElementById('bp-checkout-explorer-link');
      const swBox = document.getElementById('bp-checkout-coin-switcher');
      const reviewBox = document.getElementById('bp-checkout-manual-review');
      if (reviewBox) {
        reviewBox.classList.toggle('bp-hidden', !inv.manual_review || currentStatus === 'confirmed');
        const title = document.getElementById('bp-checkout-review-title');
        const text = document.getElementById('bp-checkout-review-text');
        if (title) title.textContent = inv.is_prefund ? 'Manual treasury verification' : 'Manual merchant payment verification';
        if (text) text.textContent = inv.is_prefund
          ? 'After sending, share the invoice ID and your transaction hash with the administrator. Your balance will be credited only after on-chain review.'
          : 'Share the invoice ID and transaction hash with the merchant. Do not assume your order is paid until the merchant confirms it.';
      }
      if (swBox && currentStatus !== 'pending') {
        swBox.classList.add('bp-hidden');
      }

      if (s1 && s2 && s3) {
        s1.className = 'bp-step ' + (currentStatus === 'pending' ? 'active' : 'done');
        s2.className = 'bp-step ' + (currentStatus === 'detected' ? 'active' : (currentStatus === 'confirmed' ? 'done' : ''));
        s3.className = 'bp-step ' + (currentStatus === 'confirmed' ? 'done' : '');
      }

      if (banner) {
        if (currentStatus === 'detected') {
          banner.className = 'bp-badge bp-badge-info';
          banner.textContent = 'Payment Detected in Mempool (0-Conf)';
        } else if (currentStatus === 'confirmed') {
          banner.className = 'bp-badge bp-badge-success';
          banner.textContent = 'Confirmed (' + (inv.confirmations || 1) + ' conf)';
        } else if (currentStatus === 'expired') {
          banner.className = 'bp-badge bp-badge-danger';
          banner.textContent = 'Transaction Expired (30-Min Window Elapsed)';
        }
      }

      if (txBox && inv.tx_hash) {
        txBox.classList.remove('bp-hidden');
        txBox.textContent = 'TX: ' + inv.tx_hash;
      }
      if (expLink && inv.explorer_url) {
        expLink.setAttribute('href', inv.explorer_url);
      }

      const lockStatusEl = document.getElementById('bp-checkout-lock-status');
      if (lockStatusEl) {
        if (currentStatus === 'confirmed') {
          lockStatusEl.textContent = 'Rate Locked & Processed into Wallet';
          lockStatusEl.style.color = '#34d399';
        } else if (currentStatus === 'detected') {
          lockStatusEl.textContent = 'Payment Detected & Rate Locked';
          lockStatusEl.style.color = '#38bdf8';
        } else if (currentStatus === 'expired') {
          lockStatusEl.textContent = 'Rate Lock Expired';
          lockStatusEl.style.color = '#ef4444';
        }
      }

      if (prev !== currentStatus) {
        if (currentStatus === 'detected') toast('Incoming transaction detected in mempool!');
        if (currentStatus === 'expired') {
          toast('Transaction window expired (30 mins).', 'error');
          const windowAlert = document.getElementById('bp-checkout-window-alert');
          if (windowAlert) {
            windowAlert.classList.remove('bp-hidden');
            windowAlert.style.background = 'rgba(239,68,68,0.1)';
            windowAlert.style.borderColor = 'rgba(239,68,68,0.3)';
            windowAlert.style.color = '#fca5a5';
            windowAlert.innerHTML = '<span style="color:#ef4444;flex-shrink:0;">&times;</span><div><strong style="color:#f87171;">Window Expired:</strong> This 30-minute transaction has expired. Please initiate a new transaction or contact the merchant if funds were already dispatched.</div>';
          }
          if (timerEl) {
            timerEl.textContent = 'Expired';
            timerEl.style.color = '#ef4444';
          }
          const payBox = document.getElementById('bp-checkout-pay-box');
          if (payBox) {
            payBox.style.opacity = '0.6';
          }
          if (window.parent && window.parent !== window) {
            try {
              window.parent.postMessage({
                type: 'blockpayne:expired',
                event: 'invoice.expired',
                invoice_id: inv.invoice_id || cfg.invoice_id,
                status: 'expired',
                invoice: inv
              }, '*');
            } catch (_) {}
          }
        }
        if (currentStatus === 'confirmed') {
          toast('Payment confirmed!');
          const qrArea = document.getElementById('bp-checkout-pay-box');
          const doneArea = document.getElementById('bp-checkout-done-box');
          if (qrArea && doneArea) {
            qrArea.classList.add('bp-hidden');
            doneArea.classList.remove('bp-hidden');
          }
          if (inv.redirect_url) {
            setTimeout(function () { window.location.href = inv.redirect_url; }, 2200);
          }
        }

        // Notify parent merchant window via postMessage for inline checkout
        if (window.parent && window.parent !== window) {
          try {
            if (currentStatus === 'detected') {
              window.parent.postMessage({
                type: 'blockpayne:detected',
                event: 'invoice.detected',
                invoice_id: inv.invoice_id || cfg.invoice_id,
                status: 'detected',
                invoice: inv
              }, '*');
            } else if (currentStatus === 'confirmed') {
              window.parent.postMessage({
                type: 'blockpayne:confirmed',
                event: 'invoice.confirmed',
                invoice_id: inv.invoice_id || cfg.invoice_id,
                status: 'confirmed',
                invoice: inv
              }, '*');
              window.parent.postMessage({
                type: 'blockpayne:success',
                event: 'payment.success',
                invoice_id: inv.invoice_id || cfg.invoice_id,
                status: 'confirmed',
                invoice: inv
              }, '*');
            }
          } catch (_) {}
        }
      }
    }

    async function pollChainOnce(showFeedback) {
      const res = await apiGet('api/invoice-status?invoice_id=' + encodeURIComponent(cfg.invoice_id));
      if (res.ok && res.invoice) {
        const before = currentStatus;
        applyCheckoutStatus(res.invoice);
        if (showFeedback && before === res.invoice.status && res.invoice.status === 'pending') {
          toast(res.invoice.manual_review ? 'Manual review pending. Share the transaction hash with the merchant or administrator.' : 'Checked live blockchain — awaiting incoming transaction.');
        }
      }
    }

    if (currentStatus === 'pending' || currentStatus === 'detected') {
      const interval = setInterval(function () {
        if (currentStatus === 'confirmed' || currentStatus === 'expired') {
          clearInterval(interval);
          return;
        }
        pollChainOnce(false);
      }, 6000);
    }

    const checkBtn = document.getElementById('bp-btn-check-chain');
    if (checkBtn) {
      checkBtn.addEventListener('click', async function () {
        checkBtn.disabled = true;
        await pollChainOnce(true);
        checkBtn.disabled = false;
      });
    }

    // Live buyer coin-switcher handler on `/pay/{invoice_id}`
    document.querySelectorAll('[data-switch-coin]').forEach(function (btn) {
      btn.addEventListener('click', async function () {
        if (currentStatus !== 'pending') {
          toast('Payment already detected; network is locked.', 'error');
          return;
        }
        const newCoin = btn.getAttribute('data-switch-coin');
        if (!newCoin || btn.classList.contains('active')) return;
        btn.disabled = true;
        const res = await apiPost('api/switch-coin', { invoice_id: cfg.invoice_id, currency: newCoin });
        btn.disabled = false;
        if (!res.ok || !res.invoice) {
          toast(res.error || 'Could not switch payment network.', 'error');
          return;
        }
        const inv = res.invoice;
        document.querySelectorAll('[data-switch-coin]').forEach(function (b) {
          b.classList.toggle('active', b.getAttribute('data-switch-coin') === inv.currency);
        });
        const pill = document.getElementById('bp-checkout-coin-pill');
        if (pill) pill.textContent = inv.currency;
        const amtLabel = document.getElementById('bp-checkout-amt-label');
        if (amtLabel) amtLabel.textContent = 'Send Exact Amount (' + inv.currency + ')';
        const addrLabel = document.getElementById('bp-checkout-addr-label');
        if (addrLabel) addrLabel.textContent = inv.currency + ' Deposit Address';
        const amtIn = document.getElementById('bp-copy-amt');
        if (amtIn) amtIn.value = inv.crypto_amount;
        const addrIn = document.getElementById('bp-copy-addr');
        if (addrIn) addrIn.value = inv.deposit_address;
        const uriBtn = document.getElementById('bp-checkout-uri-btn');
        if (uriBtn && inv.payment_uri) uriBtn.setAttribute('href', inv.payment_uri);
        const expLink = document.getElementById('bp-checkout-explorer-link');
        if (expLink && inv.explorer_url) expLink.setAttribute('href', inv.explorer_url);
        const qrWrap = document.getElementById('bp-checkout-qr-wrap');
        if (qrWrap && inv.qr_svg) qrWrap.innerHTML = inv.qr_svg;
        applyCheckoutStatus(inv);
        if (window.parent && window.parent !== window) {
          try {
            window.parent.postMessage({
              type: 'blockpayne:switch_coin',
              invoice_id: cfg.invoice_id,
              currency: inv.currency,
              invoice: inv
            }, '*');
          } catch (_) {}
        }
        toast('Switched payment network to ' + inv.currency);
      });
    });
  }

  /* ─────────────────────────── 4. Zero-Reload SPA Dashboard ─────────────────────────── */
  if (window.BP_SPA_STATE) {
    initSpaDashboard(window.BP_SPA_STATE);
  }

  function initSpaDashboard(initialState) {
    let state = initialState;
    let countriesCache = (state.admin && state.admin.countries) ? state.admin.countries : null;
    let countryFilterQuery = '';
    let countryFilterAction = 'ALL';

    const sidebarDrawer = document.getElementById('bp-sidebar-drawer');
    const drawerOverlay = document.getElementById('bp-drawer-overlay');

    function closeDrawer() {
      if (sidebarDrawer) sidebarDrawer.classList.remove('drawer-open');
      if (drawerOverlay) drawerOverlay.classList.add('bp-hidden');
    }

    function toggleDrawer() {
      if (!sidebarDrawer || !drawerOverlay) return;
      const isOpen = sidebarDrawer.classList.toggle('drawer-open');
      drawerOverlay.classList.toggle('bp-hidden', !isOpen);
    }

    document.querySelectorAll('[data-toggle-drawer]').forEach(function (b) {
      b.addEventListener('click', toggleDrawer);
    });
    document.querySelectorAll('[data-close-drawer]').forEach(function (b) {
      b.addEventListener('click', closeDrawer);
    });

    const params = new URLSearchParams(window.location.search);
    let activeTab = params.get('tab') || 'overview';

    // Clean URL after server-side Payhub return verification
    if (params.get('payhub_ref') || params.get('reference') || params.get('trxref')) {
      history.replaceState(null, '', url('dashboard?tab=prefund'));
    }

    function setTab(tab) {
      activeTab = tab;
      closeDrawer();
      document.querySelectorAll('[data-spa-panel]').forEach(function (el) {
        el.classList.toggle('bp-hidden', el.getAttribute('data-spa-panel') !== tab);
      });
      document.querySelectorAll('[data-spa-tab]').forEach(function (btn) {
        btn.classList.toggle('active', btn.getAttribute('data-spa-tab') === tab);
      });
      history.replaceState(null, '', url('dashboard?tab=' + encodeURIComponent(tab)));

      if (tab === 'admin_countries' && !countriesCache) {
        loadCountries();
      }
      if (tab === 'admin_security' && BP.renderPolicyControls) {
        BP.renderPolicyControls();
      }
      if (tab === 'transactions') {
        renderTransactions();
      }
      if (tab === 'admin_transactions') {
        renderAdminTransactions();
      }
    }

    async function loadCountries() {
      const wrap = document.getElementById('bp-countries-tbody');
      if (wrap) wrap.innerHTML = '<tr><td colspan="3" class="bp-muted">Loading 250 ISO countries…</td></tr>';
      const res = await apiPost('api/spa', { action: 'refresh', include_countries: 1 });
      if (res.state && res.state.admin && res.state.admin.countries) {
        state = res.state;
        countriesCache = res.state.admin.countries;
        renderCountries();
      }
    }

    async function runAction(action, payload, onSuccess) {
      const request = function () { return apiPost('api/spa', Object.assign({ action: action }, payload || {})); };
      let res;
      try {
        res = await request();
        if (res.security_required) {
          if (!await promptSecurity(res.method || (state.security && state.security.method))) {
            return { ok: false, error: 'Security confirmation canceled.' };
          }
          res = await request(); // retry once only, after server-side PIN + OTP validation
        }
      } catch (_) {
        toast('Unable to reach the server. Try again.', 'error');
        return { ok: false, error: 'Network error.' };
      }
      if (!res.ok) {
        if (res.redirect) window.location.href = res.redirect;
        else toast(res.error || 'Action could not be completed.', 'error');
        return res;
      }
      if (res.message) toast(res.message);
      if (res.state) {
        const prevMap = {};
        (state.invoices || []).forEach(function (i) { prevMap[i.invoice_id] = i.status; });
        (res.state.invoices || []).forEach(function (i) {
          if (prevMap[i.invoice_id] && prevMap[i.invoice_id] !== 'confirmed' && i.status === 'confirmed') {
            toast('Payment Confirmed: ' + i.invoice_id + ' ($' + i.fiat_amount + ')!');
          }
        });
        state = res.state;
        if (state.admin && state.admin.countries) {
          countriesCache = state.admin.countries;
        }
        renderAll();
      }
      if (onSuccess) onSuccess(res);
      return res;
    }

    let credentialTimer = null;
    let countdownInterval = null;
    let kycTimer = null;
    function hideCredentials() {
      if (credentialTimer) clearTimeout(credentialTimer);
      if (countdownInterval) clearInterval(countdownInterval);
      credentialTimer = null;
      countdownInterval = null;
      ['bp-api-key-inp', 'bp-wh-sec-inp'].forEach(function (id) {
        const field = document.getElementById(id);
        if (field) { field.value = ''; field.type = 'password'; }
      });
      const timerBadge = document.getElementById('bp-api-timer');
      if (timerBadge) timerBadge.classList.add('bp-hidden');
      const hideBtn = document.getElementById('bp-btn-hide-api');
      if (hideBtn) hideBtn.classList.add('bp-hidden');
      const revBtn = document.getElementById('bp-btn-reveal-api');
      if (revBtn) revBtn.classList.remove('bp-hidden');
    }
    function showCredentials(data) {
      const key = document.getElementById('bp-api-key-inp');
      const secret = document.getElementById('bp-wh-sec-inp');
      if (!key || !secret || !data.api_key || document.hidden) return;
      key.type = 'text';
      secret.type = 'text';
      key.value = data.api_key;
      secret.value = data.webhook_secret || '';

      const hideBtn = document.getElementById('bp-btn-hide-api');
      if (hideBtn) hideBtn.classList.remove('bp-hidden');
      const revBtn = document.getElementById('bp-btn-reveal-api');
      if (revBtn) revBtn.classList.add('bp-hidden');

      let remaining = Number(data.auto_mask_secs || 60);
      const timerBadge = document.getElementById('bp-api-timer');
      if (timerBadge) {
        timerBadge.textContent = 'Auto-masking in ' + remaining + 's';
        timerBadge.classList.remove('bp-hidden');
      }

      if (credentialTimer) clearTimeout(credentialTimer);
      if (countdownInterval) clearInterval(countdownInterval);

      countdownInterval = setInterval(function () {
        remaining--;
        if (timerBadge) timerBadge.textContent = 'Auto-masking in ' + remaining + 's';
        if (remaining <= 0) {
          hideCredentials();
          toast('Credentials hidden for security.');
        }
      }, 1000);

      credentialTimer = setTimeout(hideCredentials, remaining * 1000);
      toast('Credentials revealed securely after step-up authentication.');
    }
    function scheduleSensitiveExpiry() {
      if (kycTimer) clearTimeout(kycTimer);
      const until = Number(state.security && state.security.unlocked_until || 0);
      if (until <= 0 || !state.admin) return;
      const remainingMs = until * 1000 - Date.now();
      if (remainingMs <= 0) {
        state.admin.kyc_submissions = [];
        state.admin.manual_payments = [];
        state.security.unlocked_until = 0;
        return;
      }
      kycTimer = setTimeout(function () {
        state.admin.kyc_submissions = [];
        state.admin.manual_payments = [];
        state.security.unlocked_until = 0;
        renderAdmin();
      }, remainingMs);
    }
    document.addEventListener('visibilitychange', function () { if (document.hidden) hideCredentials(); });
    window.addEventListener('pagehide', hideCredentials);

    function statusBadge(st) {
      if (st === 'confirmed' || st === 'active' || st === 'approved') return '<span class="bp-badge bp-badge-success">' + esc(st) + '</span>';
      if (st === 'detected') return '<span class="bp-badge bp-badge-info">detected (0-conf)</span>';
      if (st === 'pending') return '<span class="bp-badge bp-badge-warn" title="Expires in 30 minutes if unpaid">pending</span>';
      if (st === 'expired') return '<span class="bp-badge bp-badge-danger" title="Expired after 30-minute window">expired</span>';
      return '<span class="bp-badge bp-badge-danger">' + esc(st) + '</span>';
    }

    function typeBadge(type) {
      const t = String(type || '').toLowerCase();
      if (t === 'fee_debit' || t === 'parent_cut_debit') return '<span class="bp-badge bp-badge-warn">' + esc(type.replace(/_/g, ' ')) + '</span>';
      if (t === 'withdrawal') return '<span class="bp-badge bp-badge-danger">payout</span>';
      if (t.includes('credit') || t.includes('deposit') || t.includes('referral') || t === 'topup' || t === 'subaccount_cut_credit') return '<span class="bp-badge bp-badge-success">' + esc(type.replace(/_/g, ' ')) + '</span>';
      return '<span class="bp-badge bp-badge-neutral">' + esc(type.replace(/_/g, ' ')) + '</span>';
    }

    function kingCrownSvg() {
      return '<span class="bp-king-badge" title="Recognized Trusted IP (5+ clean logins across sessions)">' +
        '<span class="bp-king-dot"></span>' +
        '<svg width="13" height="13" viewBox="0 0 24 24" fill="#10b981" stroke="#6ee7b7" stroke-width="1.5" aria-hidden="true"><path d="M3 18h18l-2-11-5 4-4-6-4 6-5-4z"/><rect x="3" y="19" width="18" height="2" rx="1"/></svg>' +
        '<span>Trusted IP</span></span>';
    }

    function renderAll() {
      document.querySelectorAll('[data-bind="prefund_balance"]').forEach(function (el) {
        el.textContent = '$' + state.prefund_balance;
      });

      if (state.min_prefund_deposit) {
        const minVal = Number(state.min_prefund_deposit);
        const maxVal = Number(state.max_prefund_deposit || 10000);
        const minEl = document.getElementById('bp-prefund-min-label');
        if (minEl) minEl.textContent = '$' + minVal.toFixed(2);
        const maxEl = document.getElementById('bp-prefund-max-label');
        if (maxEl) maxEl.textContent = '$' + maxVal.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

        const payhubInput = document.getElementById('bp-payhub-usd-input');
        if (payhubInput) {
          payhubInput.min = String(minVal);
          payhubInput.max = String(maxVal);
          payhubInput.step = 'any';
        }
        const cryptoInput = document.getElementById('bp-crypto-usd-input');
        if (cryptoInput) {
          cryptoInput.min = String(minVal);
          cryptoInput.max = String(maxVal);
          cryptoInput.step = 'any';
        }
      }
      if (state.payhub_fee_bearer) {
        const bearerBadge = document.getElementById('bp-payhub-fee-bearer-badge');
        if (bearerBadge) {
          bearerBadge.textContent = state.payhub_fee_bearer === 'merchant' ? 'Standard' : 'Absorbed';
        }
      }
      if (state.prefund_crypto_coins && Array.isArray(state.prefund_crypto_coins)) {
        const coinSelect = document.getElementById('bp-crypto-coin-select');
        const emptyEl = document.getElementById('bp-crypto-topup-empty');
        const descEl = document.getElementById('bp-crypto-topup-desc');
        const submitBtn = document.getElementById('bp-btn-crypto-topup');

        if (coinSelect) {
          const currentVal = coinSelect.value;
          const coins = state.prefund_crypto_coins;
          if (coins.length === 0) {
            coinSelect.disabled = true;
            coinSelect.innerHTML = '<option value="" disabled selected>No crypto rails configured</option>';
            if (emptyEl) emptyEl.classList.remove('bp-hidden');
            if (descEl) descEl.textContent = 'Live on-chain crypto treasury destinations are currently being configured by the administrator. Use Payhub or contact support.';
            if (submitBtn) {
              submitBtn.disabled = true;
              submitBtn.style.opacity = '0.5';
              submitBtn.style.cursor = 'not-allowed';
            }
          } else {
            coinSelect.disabled = false;
            if (emptyEl) emptyEl.classList.add('bp-hidden');
            if (descEl) descEl.textContent = 'Send ' + coins.map(function (c) { return c.symbol; }).join(', ') + ' to a configured treasury destination. Automatic credit requires unique address and matching on-chain evidence; static/shared addresses and some networks need admin verification with a transaction hash.';
            if (submitBtn) {
              submitBtn.disabled = false;
              submitBtn.style.opacity = '1';
              submitBtn.style.cursor = 'pointer';
            }

            let hasCurrent = false;
            coinSelect.innerHTML = coins.map(function (c) {
              if (c.symbol === currentVal) hasCurrent = true;
              const label = (c.name || c.symbol) + ' (' + c.symbol + ')';
              return '<option value="' + esc(c.symbol) + '">' + esc(label) + '</option>';
            }).join('');

            if (hasCurrent) {
              coinSelect.value = currentVal;
            } else if (coins.length > 0) {
              coinSelect.value = coins[0].symbol;
            }
          }
          updateCryptoCalc();
        }
      }
      document.querySelectorAll('[data-bind="confirmed_volume"]').forEach(function (el) {
        el.textContent = '$' + (state.kpis ? state.kpis.confirmed_volume_usd : '0.00');
      });
      document.querySelectorAll('[data-bind="confirmed_count"]').forEach(function (el) {
        el.textContent = String(state.kpis ? state.kpis.confirmed_count : 0);
      });
      document.querySelectorAll('[data-bind="wallets_count"]').forEach(function (el) {
        el.textContent = String(state.kpis ? state.kpis.wallets_count : 0);
      });
      const invHtml = (state.invoices || []).length === 0
        ? '<tr><td colspan="5" class="bp-muted">No invoices yet. Click <strong>New Invoice</strong> or use the REST API to accept crypto.</td></tr>'
        : state.invoices.map(function (inv) {
          return '<tr>' +
            '<td><a href="' + esc(inv.checkout_path) + '" class="bp-mono" style="color:#34d399;font-weight:600;">' + esc(inv.invoice_id) + '</a>' +
            (inv.order_id ? '<div class="bp-subtle" style="font-size:11.5px;">#' + esc(inv.order_id) + '</div>' : '') + '</td>' +
            '<td><strong>$' + esc(inv.fiat_amount) + '</strong> <span class="bp-subtle">' + esc(inv.fiat_currency) + '</span></td>' +
            '<td class="bp-mono">' + esc(inv.crypto_amount) + ' <span class="bp-badge bp-badge-neutral">' + esc(inv.currency) + '</span></td>' +
            '<td>' + statusBadge(inv.status) + '</td>' +
            '<td style="text-align:right;"><a class="bp-btn bp-btn-ghost bp-btn-sm" href="' + esc(inv.checkout_path) + '">Open</a></td>' +
            '</tr>';
        }).join('');

      const recentTbody = document.getElementById('bp-recent-invoices-tbody');
      if (recentTbody) {
        const top5 = (state.invoices || []).slice(0, 6);
        recentTbody.innerHTML = top5.length === 0 ? invHtml : top5.map(function (inv) {
          return '<tr>' +
            '<td><a href="' + esc(inv.checkout_path) + '" class="bp-mono" style="color:#34d399;font-weight:600;">' + esc(inv.invoice_id) + '</a></td>' +
            '<td>$' + esc(inv.fiat_amount) + '</td>' +
            '<td class="bp-mono">' + esc(inv.crypto_amount) + ' ' + esc(inv.currency) + '</td>' +
            '<td>' + statusBadge(inv.status) + '</td>' +
            '<td style="text-align:right;"><a class="bp-btn bp-btn-ghost bp-btn-sm" href="' + esc(inv.checkout_path) + '">Pay Page</a></td></tr>';
        }).join('');
      }
      const allInvTbody = document.getElementById('bp-all-invoices-tbody');
      if (allInvTbody) allInvTbody.innerHTML = invHtml;

      // Wallets list
      const walletsWrap = document.getElementById('bp-wallets-list');
      if (walletsWrap) {
        if (!state.wallets || state.wallets.length === 0) {
          walletsWrap.innerHTML = '<div class="bp-card bp-muted">No wallets connected yet. Connect your BTC zPub/xPub or crypto receiving address to start accepting direct payments.</div>';
        } else {
          walletsWrap.innerHTML = state.wallets.map(function (w) {
            let derivationsHtml = '';
            if (w.sample_addresses && w.sample_addresses.length > 0) {
              derivationsHtml = '<div style="margin-top:8px;padding:8px 10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;font-size:11.5px;">' +
                '<div style="color:#0284c7;font-weight:600;margin-bottom:4px;display:flex;align-items:center;gap:4px;"><span>Child Derivations (Verify against wallet):</span></div>' +
                w.sample_addresses.map(function(s) {
                  return '<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:2px;">' +
                    '<span class="bp-mono" style="color:#64748b;">#' + s.index + ' (' + s.path + '):</span> ' +
                    '<code class="bp-mono" style="color:#0f172a;word-break:break-all;">' + esc(s.address) + '</code>' +
                    '<button type="button" class="bp-btn bp-btn-ghost bp-btn-xs" style="padding:1px 5px;font-size:10.5px;" data-copy="' + esc(s.address) + '">Copy</button>' +
                  '</div>';
                }).join('') +
              '</div>';
            }
            return '<div class="bp-card-compact bp-row-between" style="align-items:flex-start;">' +
              '<div style="flex:1;min-width:0;margin-right:12px;">' +
              '<div class="bp-flex-gap"><span class="bp-badge bp-badge-info">' + esc(w.coin_symbol) + '</span>' +
              '<strong>' + esc(w.wallet_label) + '</strong>' + statusBadge(w.status) + '</div>' +
              '<div class="bp-mono bp-subtle bp-mt-2" style="font-size:12.5px;">' + esc(w.derivation_mode.toUpperCase()) + ': ' + esc(w.xpub_masked) +
              ' · Next index: #' + esc(w.derived_index) + '</div>' +
              derivationsHtml +
              '</div>' +
              '<div class="bp-flex-gap">' +
              '<button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-wallet-toggle="' + w.id + '">' + (w.status === 'active' ? 'Pause' : 'Enable') + '</button>' +
              '<button type="button" class="bp-btn bp-btn-danger bp-btn-sm" data-wallet-del="' + w.id + '">Remove</button>' +
              '</div></div>';
          }).join('');
        }
      }

      // Payment Links list
      const linksWrap = document.getElementById('bp-links-list');
      if (linksWrap) {
        if (!state.payment_links || state.payment_links.length === 0) {
          linksWrap.innerHTML = '<div class="bp-muted" style="padding:12px 0;">No payment links yet. Create one above to share on websites, invoices, or social media.</div>';
        } else {
          linksWrap.innerHTML = state.payment_links.map(function (l) {
            const priceLabel = l.allow_custom_amount ? 'Buyer enters amount' : ('$' + esc(l.fiat_amount) + ' ' + esc(l.fiat_currency));
            return '<div class="bp-card-compact bp-row-between" style="margin-bottom:10px;">' +
              '<div><strong>' + esc(l.title) + '</strong> <span class="bp-subtle">· ' + priceLabel + '</span>' +
              '<div class="bp-mono bp-subtle" style="font-size:12px;">' + esc(l.url) + '</div></div>' +
              '<div class="bp-flex-gap">' +
              '<button type="button" class="bp-btn bp-btn-secondary bp-btn-sm" data-copy="' + esc(l.url) + '">Copy Link</button>' +
              '<a class="bp-btn bp-btn-ghost bp-btn-sm" href="' + esc(l.path) + '" target="_blank">Open</a>' +
              '<button type="button" class="bp-btn bp-btn-danger bp-btn-sm" data-link-del="' + l.id + '">Delete</button>' +
              '</div></div>';
          }).join('');
        }
      }

      // Prefund Ledger table
      const txTbody = document.getElementById('bp-transactions-tbody');
      if (txTbody) {
        txTbody.innerHTML = (!state.transactions || state.transactions.length === 0)
          ? '<tr><td colspan="5" class="bp-muted">No prefund ledger entries yet.</td></tr>'
          : state.transactions.map(function (t) {
            const isDebit = t.type === 'fee_debit' || t.type === 'withdrawal';
            const sign = isDebit ? '-' : '+';
            const color = isDebit ? '#fca5a5' : '#34d399';
            const badgeLabel = t.type === 'withdrawal' ? 'payout' : (t.gateway || t.type);
            return '<tr>' +
              '<td>' + esc(t.description || t.type) + '</td>' +
              '<td><span class="bp-badge bp-badge-neutral">' + esc(badgeLabel) + '</span></td>' +
              '<td class="bp-mono" style="color:' + color + ';font-weight:700;">' + sign + '$' + esc(t.amount) + '</td>' +
              '<td>' + statusBadge(t.status) + '</td>' +
              '<td class="bp-subtle" style="font-size:12px;">' + esc(t.created_at) + '</td></tr>';
          }).join('');
      }

      // Refer & Earn state binding
      if (state.referrals) {
        const refCodeEl = document.getElementById('bp-ref-code-display');
        if (refCodeEl) refCodeEl.textContent = state.referrals.code || '';
        const refUrlEl = document.getElementById('bp-ref-url-inp');
        if (refUrlEl) refUrlEl.value = state.referrals.link || '';
        const refCountEl = document.getElementById('bp-ref-count');
        if (refCountEl) refCountEl.textContent = String(state.referrals.total_referred || 0);
        const refEarnedEl = document.getElementById('bp-ref-earned');
        if (refEarnedEl) refEarnedEl.textContent = '$' + (state.referrals.total_earned_usd || '0.00');
        const refAvailEl = document.getElementById('bp-ref-available');
        if (refAvailEl) refAvailEl.textContent = '$' + (state.referrals.available_usd || '0.00');
        const refPendEl = document.getElementById('bp-ref-pending');
        if (refPendEl) refPendEl.textContent = '$' + (state.referrals.pending_usd || '0.00');
        const refConvEl = document.getElementById('bp-ref-converted');
        if (refConvEl) refConvEl.textContent = '$' + (state.referrals.converted_usd || '0.00');

        const refTbody = document.getElementById('bp-referrals-tbody');
        if (refTbody && Array.isArray(state.referrals.recent)) {
          refTbody.innerHTML = state.referrals.recent.length === 0
            ? '<tr><td colspan="5" class="bp-subtle" style="text-align:center;padding:24px;">No referrals yet. Share your referral link above to start earning $5.00 rewards!</td></tr>'
            : state.referrals.recent.map(function (rf) {
              const bCls = rf.status === 'converted' ? 'bp-badge-info' : (rf.status === 'available' ? 'bp-badge-success' : (rf.status === 'flagged' ? 'bp-badge-danger' : 'bp-badge-warning'));
              const progress = rf.progress_text || (rf.status === 'converted' ? 'Converted to Fee Credit' : (rf.status === 'available' ? 'Qualified & Ready' : '$' + (rf.settled_volume || '0.00') + ' / $' + (rf.required_volume || '50.00') + ' Volume'));
              return '<tr>' +
                '<td><strong>' + esc(rf.referee_name || rf.partner_name || 'Merchant Partner') + '</strong></td>' +
                '<td class="bp-mono" style="color:#10b981;font-weight:700;">+$' + esc(rf.reward_amount) + '</td>' +
                '<td style="font-size:12.5px;color:var(--bp-text);">' + esc(progress) + '</td>' +
                '<td><span class="bp-badge ' + bCls + '">' + esc(rf.status) + '</span></td>' +
                '<td class="bp-subtle" style="font-size:12px;">' + esc(rf.created_at) + '</td></tr>';
            }).join('');
        }

        // Ensure referral link is always a complete absolute URL and update inputs & share links
        if (state.referrals.link) {
          let refLink = String(state.referrals.link).trim();
          if (!/^https?:\/\//i.test(refLink)) {
            refLink = window.location.origin + (refLink.startsWith('/') ? '' : '/') + refLink;
            state.referrals.link = refLink;
          }
          const refInp = document.getElementById('bp-ref-url-inp');
          if (refInp && refInp.value !== refLink) refInp.value = refLink;

          const refEnc = encodeURIComponent(refLink);
          const msgEnc = encodeURIComponent('Accept crypto payments with 0% platform custody on BlockPayne! Sign up with my link to claim $5.00 in welcome fee credits:');
          const tw = document.getElementById('bp-ref-share-tw');
          if (tw) tw.href = 'https://twitter.com/intent/tweet?text=' + msgEnc + '&url=' + refEnc;
          const tg = document.getElementById('bp-ref-share-tg');
          if (tg) tg.href = 'https://t.me/share/url?url=' + refEnc + '&text=' + msgEnc;
          const wa = document.getElementById('bp-ref-share-wa');
          if (wa) wa.href = 'https://api.whatsapp.com/send?text=' + msgEnc + '%20' + refEnc;
          const li = document.getElementById('bp-ref-share-li');
          if (li) li.href = 'https://www.linkedin.com/sharing/share-offsite/?url=' + refEnc;
          const fb = document.getElementById('bp-ref-share-fb');
          if (fb) fb.href = 'https://www.facebook.com/sharer/sharer.php?u=' + refEnc;
        }

        // Cache ad banners in window scope and update preview
        if (Array.isArray(state.referrals.ad_banners)) {
          window.__bpAdBanners = state.referrals.ad_banners;
          if (typeof window.__bpUpdateAdPreview === 'function') {
            window.__bpUpdateAdPreview();
          }
        }
      }

      renderTransactions();

      if (state.admin) {
        scheduleSensitiveExpiry();
        renderAdmin();
      }
    }

    function renderAdmin() {
      const adm = state.admin;
      document.querySelectorAll('[data-bind="adm_merchants"]').forEach(function (e) { e.textContent = String(adm.stats.total_merchants); });
      document.querySelectorAll('[data-bind="adm_volume"]').forEach(function (e) { e.textContent = '$' + adm.stats.platform_volume_usd; });
      document.querySelectorAll('[data-bind="adm_fees"]').forEach(function (e) { e.textContent = '$' + adm.stats.total_fees_usd; });
      document.querySelectorAll('[data-bind="adm_blocked_countries"]').forEach(function (e) { e.textContent = String(adm.stats.blocked_countries); });

      const mTbody = document.getElementById('bp-admin-merchants-tbody');
      if (mTbody) {
        mTbody.innerHTML = (adm.merchants || []).map(function (m) {
          const nextSt = m.status === 'active' ? 'suspended' : 'active';
          let statusBtn = '';
          if (m.role !== 'admin') {
            if (m.status === 'suspended') {
              statusBtn = '<button type="button" class="bp-btn bp-btn-success bp-btn-sm" data-adm-status="suspended" data-adm-next="active" data-adm-uid="' + m.id + '" title="Unsuspend merchant account">Unsuspend</button>';
            } else if (m.status === 'locked') {
              statusBtn = '<button type="button" class="bp-btn bp-btn-warning bp-btn-sm" data-adm-status="locked" data-adm-next="active" data-adm-uid="' + m.id + '" title="Unlock / Unsuspend merchant account">Unlock</button>';
            } else {
              statusBtn = '<button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" style="color:#ef4444;" data-adm-status="active" data-adm-next="suspended" data-adm-uid="' + m.id + '" title="Suspend merchant account">Suspend</button>';
            }
          }
          return '<tr>' +
            '<td><strong>' + esc(m.name) + '</strong><div class="bp-subtle" style="font-size:12px;">' + esc(m.email) + (m.company_name ? ' &bull; ' + esc(m.company_name) : '') + ' (' + esc(m.role) + ')</div></td>' +
            '<td class="bp-mono">$' + esc(m.prefund_balance) + '</td>' +
            '<td>' + esc(m.paid_invoices) + '</td>' +
            '<td>' + statusBadge(m.status) + '</td>' +
            '<td style="text-align:right;" class="bp-flex-gap">' +
            (m.role !== 'admin' ? '<button type="button" class="bp-btn bp-btn-primary bp-btn-sm" data-adm-login="' + m.id + '" data-adm-name="' + esc(m.name) + '" data-adm-email="' + esc(m.email) + '" title="Securely login to merchant account">Login As</button>' : '') +
            (m.role !== 'admin' ? '<button type="button" class="bp-btn bp-btn-secondary bp-btn-sm" data-adm-edit="' + m.id + '" title="Edit merchant profile & details">Edit</button>' : '') +
            (m.role !== 'admin' ? '<button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-adm-reset-pwd="' + m.id + '" data-adm-name="' + esc(m.name) + '" title="Reset merchant password">Reset Pwd</button>' : '') +
            statusBtn +
            '<button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-adm-credit="' + m.id + '" data-adm-name="' + esc(m.name) + '">+ Credit</button>' +
            '<button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-adm-tx-history="' + m.id + '" title="View Transaction History">History</button>' +
            (m.role !== 'admin' ? '<button type="button" class="bp-btn bp-btn-danger bp-btn-sm" style="background:rgba(239,68,68,0.15);color:#ef4444;border-color:rgba(239,68,68,0.3);" data-adm-terminate="' + m.id + '" data-adm-name="' + esc(m.name) + '" title="Securely permanently terminate merchant account (wipe all records & files)">Terminate</button>' : '') +
            '</td></tr>';
        }).join('');
      }

      // Pending deletions table
      const delTbody = document.getElementById('bp-admin-deletions-tbody');
      const delBadge = document.getElementById('bp-admin-deletions-badge');
      if (delTbody) {
        const pDeletions = adm.pending_deletions || [];
        if (delBadge) delBadge.textContent = pDeletions.length + ' Pending';
        delTbody.innerHTML = pDeletions.length === 0
          ? '<tr><td colspan="5" class="bp-muted" style="text-align:center;padding:16px;">No merchants pending account deletion.</td></tr>'
          : pDeletions.map(function (pd) {
            return '<tr>' +
              '<td><strong>' + esc(pd.name) + '</strong></td>' +
              '<td><span class="bp-mono" style="font-size:12.5px;">' + esc(pd.email) + '</span></td>' +
              '<td class="bp-mono">$' + esc(pd.prefund_balance) + '</td>' +
              '<td class="bp-subtle" style="font-size:12px;">' + esc(pd.deletion_requested_at) + '</td>' +
              '<td style="text-align:right;" class="bp-flex-gap">' +
              '<button type="button" class="bp-btn bp-btn-danger bp-btn-sm" data-admin-approve-delete="' + pd.id + '" data-merchant-name="' + esc(pd.name) + '">Approve Permanent Delete</button>' +
              '<button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-admin-reject-delete="' + pd.id + '">Reject / Restore</button>' +
              '</td></tr>';
          }).join('');
      }

      const reviewBody = document.getElementById('bp-admin-manual-payments-tbody');
      if (reviewBody) {
        const rows = adm.manual_payments || [];
        reviewBody.innerHTML = rows.length === 0
          ? '<tr><td colspan="4" class="bp-muted">No payments await review. Verify security to load or refresh.</td></tr>'
          : rows.map(function (r) {
            return '<tr><td><strong>' + esc(r.name) + '</strong><div class="bp-subtle">' + esc(r.email) + '</div><code>' + esc(r.invoice_id) + '</code>' +
              '<div class="bp-subtle">' + (r.is_prefund ? 'Merchant top-up · credit balance' : 'Buyer checkout · confirm order') + '</div></td>' +
              '<td>' + esc(r.crypto_amount) + ' ' + esc(r.currency) + '<div class="bp-subtle">' + esc(r.fiat_amount) + ' ' + esc(r.fiat_currency) + ' · ' + esc(r.status) + '</div></td>' +
              '<td><code style="word-break:break-all;">' + esc(r.deposit_address) + '</code><br><a target="_blank" rel="noopener noreferrer" href="' + esc(r.explorer_url) + '">Inspect address on explorer</a></td>' +
              '<td><button type="button" class="bp-btn bp-btn-secondary bp-btn-sm" data-manual-payment-id="' + esc(r.invoice_id) + '">Enter transaction hash</button></td></tr>';
          }).join('');
      }

      const kycTbody = document.getElementById('bp-admin-kyc-tbody');
      if (kycTbody) {
        const rows = adm.kyc_submissions || [];
        kycTbody.innerHTML = rows.length === 0
          ? '<tr><td colspan="6" class="bp-muted">No submissions visible. Verify security to load or refresh the list.</td></tr>'
          : rows.map(function (r) {
            const uid = Number(r.user_id);
            const pending = r.status === 'pending';
            const idThumb = r.has_id
              ? '<div style="text-align:center;">' +
                  '<div class="bp-kyc-thumb-wrap" style="width:64px;height:64px;border-radius:8px;overflow:hidden;border:1.5px solid var(--bp-border);background:#0f172a;cursor:pointer;position:relative;display:inline-block;box-shadow:0 2px 6px rgba(0,0,0,0.25);" title="Click to enlarge &amp; inspect Government ID" data-kyc-preview="' + uid + ':id:' + esc(r.name) + ' - Government ID">' +
                    '<img src="' + url('kyc/file/' + uid + '/id?preview=1') + '" style="width:100%;height:100%;object-fit:cover;" onerror="this.outerHTML=\'<div style=\\\'height:100%;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:#94a3b8;\\\'>ID DOC</div>\'" alt="ID">' +
                    '<div style="position:absolute;bottom:0;left:0;right:0;background:rgba(15,23,42,0.85);font-size:8.5px;font-weight:700;color:#f8fafc;text-align:center;padding:1px 0;">&#128269; PREVIEW</div>' +
                  '</div>' +
                  '<div style="font-size:10.5px;font-weight:600;color:var(--bp-text);margin-top:2px;">Govt ID</div>' +
                '</div>'
              : '';
            const selfieThumb = r.has_selfie
              ? '<div style="text-align:center;">' +
                  '<div class="bp-kyc-thumb-wrap" style="width:64px;height:64px;border-radius:8px;overflow:hidden;border:1.5px solid var(--bp-border);background:#0f172a;cursor:pointer;position:relative;display:inline-block;box-shadow:0 2px 6px rgba(0,0,0,0.25);" title="Click to enlarge &amp; inspect Camera Selfie" data-kyc-preview="' + uid + ':selfie:' + esc(r.name) + ' - Camera Selfie">' +
                    '<img src="' + url('kyc/file/' + uid + '/selfie?preview=1') + '" style="width:100%;height:100%;object-fit:cover;" onerror="this.outerHTML=\'<div style=\\\'height:100%;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:#94a3b8;\\\'>SELFIE</div>\'" alt="Selfie">' +
                    '<div style="position:absolute;bottom:0;left:0;right:0;background:rgba(15,23,42,0.85);font-size:8.5px;font-weight:700;color:#f8fafc;text-align:center;padding:1px 0;">&#128269; PREVIEW</div>' +
                  '</div>' +
                  '<div style="font-size:10.5px;font-weight:600;color:var(--bp-text);margin-top:2px;">Selfie</div>' +
                '</div>'
              : '';
            const bizThumb = (r.entity_type === 'business' && r.has_business)
              ? '<div style="text-align:center;">' +
                  '<div class="bp-kyc-thumb-wrap" style="width:64px;height:64px;border-radius:8px;overflow:hidden;border:1.5px solid var(--bp-border);background:#0f172a;cursor:pointer;position:relative;display:inline-block;box-shadow:0 2px 6px rgba(0,0,0,0.25);" title="Click to view Registration Certificate" data-kyc-preview="' + uid + ':business:' + esc(r.name) + ' - Registration Certificate">' +
                    '<img src="' + url('kyc/file/' + uid + '/business?preview=1') + '" style="width:100%;height:100%;object-fit:cover;" onerror="this.outerHTML=\'<div style=\\\'height:100%;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:#94a3b8;\\\'>CERT</div>\'" alt="Biz">' +
                    '<div style="position:absolute;bottom:0;left:0;right:0;background:rgba(15,23,42,0.85);font-size:8.5px;font-weight:700;color:#f8fafc;text-align:center;padding:1px 0;">&#128269; PREVIEW</div>' +
                  '</div>' +
                  '<div style="font-size:10.5px;font-weight:600;color:var(--bp-text);margin-top:2px;">Business</div>' +
                '</div>'
              : '';
            const dlButtons = '<div style="display:flex;flex-direction:column;gap:3px;margin-left:6px;">' +
              (r.has_id ? '<button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" style="font-size:10px;padding:2px 6px;color:var(--bp-muted);" data-kyc-file="' + uid + ':id" title="Optional: Download ID Document">ID 📥 <span style="font-size:9px;opacity:0.8;">(Optional)</span></button>' : '') +
              (r.has_selfie ? '<button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" style="font-size:10px;padding:2px 6px;color:var(--bp-muted);" data-kyc-file="' + uid + ':selfie" title="Optional: Download Camera Selfie">Selfie 📥 <span style="font-size:9px;opacity:0.8;">(Optional)</span></button>' : '') +
              (r.entity_type === 'business' && r.has_business ? '<button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" style="font-size:10px;padding:2px 6px;color:var(--bp-muted);" data-kyc-file="' + uid + ':business" title="Optional: Download Registration Certificate">Cert 📥 <span style="font-size:9px;opacity:0.8;">(Optional)</span></button>' : '') +
            '</div>';

            let scanBadge = '<span class="bp-badge bp-badge-secondary" style="font-size:10.5px;padding:2px 6px;">Unscanned</span>';
            if (r.scan_status === 'clean') {
              scanBadge = '<span class="bp-badge bp-badge-success" style="font-size:10.5px;padding:2px 6px;" title="' + esc(r.scan_summary || 'Clean') + '">&#128737; Clean (0 Threats)</span>';
            } else if (r.scan_status === 'threat') {
              scanBadge = '<span class="bp-badge bp-badge-danger" style="font-size:10.5px;padding:2px 6px;" title="' + esc(r.scan_summary || 'Threat detected') + '">&#9888; Threat Flagged</span>';
            }
            const scanMeta = r.scanned_at ? ('<div class="bp-subtle" style="font-size:10px;margin-top:2px;">' + esc(r.scanned_at) + '</div>') : '<div class="bp-subtle" style="font-size:10px;margin-top:2px;">Scan optional</div>';

            const scanBtn = '<button type="button" class="bp-btn bp-btn-secondary bp-btn-sm" data-kyc-scan="' + uid + '" style="font-size:11px;padding:4px 8px;display:inline-flex;align-items:center;gap:4px;" title="Manually scan uploaded files with Antivirus engine">&#128737; Scan Files</button>';
            const approveBtn = '<button type="button" class="bp-btn bp-btn-primary bp-btn-sm" data-kyc-uid="' + uid + '" data-kyc-decision="approved" style="font-size:11px;padding:4px 9px;">Approve</button>';
            const rejectBtn = '<button type="button" class="bp-btn bp-btn-danger bp-btn-sm" data-kyc-uid="' + uid + '" data-kyc-decision="rejected" style="font-size:11px;padding:4px 9px;">Reject</button>';
            const rejectBanBtn = '<button type="button" class="bp-btn bp-btn-danger bp-btn-sm" data-kyc-uid="' + uid + '" data-kyc-decision="reject_and_ban" style="font-size:11px;padding:4px 9px;background:#7f1d1d;border-color:#991b1b;" title="Reject and automatically terminate merchant, ban domain, and ban /24 IP pool">&#128683; Reject &amp; Ban</button>';

            const actionsHtml = pending
              ? ('<div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap;">' + scanBtn + approveBtn + rejectBtn + rejectBanBtn + '</div>')
              : ('<div style="display:flex;align-items:center;gap:6px;">' + scanBtn + '<span class="bp-subtle" style="font-size:12px;">' + esc(r.review_note || 'Reviewed') + '</span></div>');

            return '<tr><td><strong>' + esc(r.name) + '</strong><div class="bp-subtle">' + esc(r.email) + '</div></td>' +
              '<td>' + esc(r.entity_type) + ' · ' + esc(r.document_type) + '<div class="bp-subtle">' + esc(r.legal_name) +
              (r.registration_number ? ' · Reg. ' + esc(r.registration_number) : '') + '</div></td>' +
              '<td><div style="display:flex;align-items:center;gap:8px;">' + idThumb + selfieThumb + bizThumb + dlButtons + '</div></td>' +
              '<td><div>' + scanBadge + scanMeta + '</div></td>' +
              '<td>' + statusBadge(r.status) + '</td>' +
              '<td>' + actionsHtml + '</td></tr>';
          }).join('');
      }

      const secTbody = document.getElementById('bp-admin-seclogs-tbody');
      if (secTbody) {
        secTbody.innerHTML = (adm.security_logs || []).length === 0
          ? '<tr><td colspan="5" class="bp-muted">No security events logged yet.</td></tr>'
          : adm.security_logs.map(function (log) {
            const king = log.is_whitelisted ? (' ' + kingCrownSvg()) : '';
            const evClass = (log.event_type === 'whitelisted_success') ? 'bp-badge-success'
              : (log.event_type === 'admin_alert' ? 'bp-badge-warn' : 'bp-badge-danger');
            return '<tr>' +
              '<td class="bp-mono">' + esc(log.ip_address) + (log.country_code ? ' <span class="bp-subtle">(' + esc(log.country_code) + ')</span>' : '') + king + '</td>' +
              '<td>' + esc(log.username_attempted) + '</td>' +
              '<td><span class="bp-badge ' + evClass + '">' + esc(log.event_type) + '</span></td>' +
              '<td class="bp-muted" style="font-size:12.5px;">' + esc(log.details) + '</td>' +
              '<td class="bp-subtle" style="font-size:12px;">' + esc(log.created_at) + '</td></tr>';
          }).join('');
      }

      // Anti-Malware Dashboard rendering
      const am = adm.antimalware || {};
      const amMetrics = am.metrics || {};
      const amFilesEl = document.getElementById('bp-am-files-count');
      if (amFilesEl) amFilesEl.textContent = Number(amMetrics.files_scanned || 0);
      const amQuarEl = document.getElementById('bp-am-quarantine-count');
      if (amQuarEl) amQuarEl.textContent = Number(amMetrics.quarantined_files || 0);
      const amLockEl = document.getElementById('bp-am-locked-count');
      if (amLockEl) amLockEl.textContent = Number(amMetrics.locked_merchants || 0);

      const amFindingsTbody = document.getElementById('bp-am-findings-tbody');
      if (amFindingsTbody) {
        const findings = am.findings || [];
        amFindingsTbody.innerHTML = findings.length === 0
          ? '<tr><td colspan="7" class="bp-muted">No malware threats detected. All files are clean and secure.</td></tr>'
          : findings.map(function (f) {
            const badgeClass = f.threat_level === 'critical' ? 'bp-badge-danger' : 'bp-badge-warn';
            const mLabel = f.merchant_email ? (esc(f.merchant_name) + '<div class="bp-subtle">' + esc(f.merchant_email) + '</div>') : '<span class="bp-subtle">System / Unattributed</span>';
            return '<tr>' +
              '<td class="bp-mono">#' + esc(f.id) + '</td>' +
              '<td><strong>' + esc(f.filename) + '</strong><div class="bp-mono bp-subtle" style="font-size:11px;">' + esc(f.signature) + '</div></td>' +
              '<td>' + mLabel + '</td>' +
              '<td><span class="bp-badge ' + badgeClass + '">' + esc(f.threat_level) + '</span></td>' +
              '<td><span class="bp-badge bp-badge-danger">' + esc(f.status) + '</span></td>' +
              '<td class="bp-mono bp-subtle" style="font-size:11px;max-width:180px;overflow:hidden;text-overflow:ellipsis;" title="' + esc(f.quarantine_path || '') + '">' + esc(f.quarantine_path ? f.quarantine_path.split('/').pop() : '—') + '</td>' +
              '<td class="bp-subtle" style="font-size:12px;">' + esc(f.created_at) + '</td>' +
            '</tr>';
          }).join('');
      }

      const amScansTbody = document.getElementById('bp-am-scans-tbody');
      if (amScansTbody) {
        const scans = am.recent_scans || [];
        amScansTbody.innerHTML = scans.length === 0
          ? '<tr><td colspan="8" class="bp-muted">No scan history recorded yet. Click "Run Full System Scan Now" to begin.</td></tr>'
          : scans.map(function (s) {
            const sBadge = s.status === 'completed' ? 'bp-badge-success' : 'bp-badge-warn';
            return '<tr>' +
              '<td class="bp-mono">#' + esc(s.id) + '</td>' +
              '<td><span class="bp-badge bp-badge-neutral">' + esc(s.scan_type) + '</span></td>' +
              '<td class="bp-subtle" style="font-size:12px;">' + esc(s.started_at) + '</td>' +
              '<td class="bp-subtle" style="font-size:12px;">' + esc(s.completed_at || '—') + '</td>' +
              '<td class="bp-mono">' + Number(s.files_scanned || 0) + '</td>' +
              '<td>' + (Number(s.threats_found || 0) > 0 ? '<span class="bp-badge bp-badge-danger">' + Number(s.threats_found) + '</span>' : '<span class="bp-subtle">0</span>') + '</td>' +
              '<td><span class="bp-badge ' + sBadge + '">' + esc(s.status) + '</span></td>' +
              '<td class="bp-muted" style="font-size:12px;max-width:240px;">' + esc(s.report_summary || '—') + '</td>' +
            '</tr>';
          }).join('');
      }

      const ipTbody = document.getElementById('bp-admin-iprules-tbody');
      if (ipTbody) {
        ipTbody.innerHTML = (adm.ip_rules || []).length === 0
          ? '<tr><td colspan="4" class="bp-muted">No active IP blocks or manual whitelists.</td></tr>'
          : adm.ip_rules.map(function (r) {
            const pill = r.rule_type === 'whitelist' ? kingCrownSvg() : '<span class="bp-badge bp-badge-danger">Blocked (' + esc(r.duration_label) + ')</span>';
            return '<tr>' +
              '<td class="bp-mono">' + esc(r.ip_address) + '</td>' +
              '<td>' + pill + '</td>' +
              '<td class="bp-muted" style="font-size:12.5px;">' + esc(r.reason) + '</td>' +
              '<td style="text-align:right;"><button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-ip-remove="' + esc(r.ip_address) + '">Clear</button></td></tr>';
          }).join('');
      }

      if (countriesCache) {
        renderCountries();
      }

      if (typeof BP.renderPolicyControls === 'function') {
        BP.renderPolicyControls();
      }

      renderAdminTransactions();
    }

    function renderCountries() {
      const tbody = document.getElementById('bp-countries-tbody');
      if (!tbody || !countriesCache) return;
      const q = countryFilterQuery.toLowerCase().trim();
      const filtered = countriesCache.filter(function (c) {
        if (countryFilterAction !== 'ALL' && c.action !== countryFilterAction) return false;
        if (!q) return true;
        return c.country_name.toLowerCase().indexOf(q) !== -1 || c.country_code.toLowerCase().indexOf(q) !== -1;
      });

      const countEl = document.getElementById('bp-country-match-count');
      if (countEl) countEl.textContent = filtered.length + ' countries';

      tbody.innerHTML = filtered.map(function (c) {
        const mkBtn = function (act, activeCls) {
          const isAct = c.action === act;
          const style = isAct ? activeCls : 'bp-btn-ghost';
          return '<button type="button" class="bp-btn ' + style + ' bp-btn-sm" data-country-code="' + esc(c.country_code) + '" data-country-act="' + esc(act) + '">' + esc(act) + '</button>';
        };
        return '<tr>' +
          '<td class="bp-mono" style="width:70px;font-weight:700;">' + esc(c.country_code) + '</td>' +
          '<td>' + esc(c.country_name) + '</td>' +
          '<td style="text-align:right;"><div class="bp-flex-gap" style="justify-content:flex-end;">' +
          mkBtn('Whitelisted', 'bp-btn-primary') +
          mkBtn('Not Specified', 'bp-btn-secondary') +
          mkBtn('Blacklisted', 'bp-btn-danger') +
          '</div></td></tr>';
      }).join('');
    }

    /* ─────────────── Transaction History (Merchant & Admin) ─────────────── */
    let txSearchQuery = '';
    let txTypeFilter = '';
    let txStatusFilter = '';

    function renderTransactions() {
      const allTx = state.transactions || [];
      const tbody = document.getElementById('bp-tx-history-tbody');
      if (!tbody) return;

      const q = txSearchQuery.toLowerCase().trim();
      const filtered = allTx.filter(function (t) {
        if (txTypeFilter) {
          const tType = String(t.type || '').toLowerCase();
          if (txTypeFilter === 'fee_debit' && tType !== 'fee_debit') return false;
          if (txTypeFilter === 'prefund' && !tType.includes('prefund') && !tType.includes('deposit')) return false;
          if (txTypeFilter === 'referral' && !tType.includes('referral')) return false;
          if (txTypeFilter === 'withdrawal' && !tType.includes('withdrawal')) return false;
          if (txTypeFilter === 'subaccount' && !tType.includes('cut')) return false;
        }
        if (txStatusFilter && String(t.status || '').toLowerCase() !== txStatusFilter) {
          return false;
        }
        if (q) {
          const matchDesc = (t.description || '').toLowerCase().includes(q);
          const matchHash = (t.tx_hash || '').toLowerCase().includes(q);
          const matchGw = (t.gateway || '').toLowerCase().includes(q);
          const matchType = (t.type || '').toLowerCase().includes(q);
          const matchAmt = String(t.amount || '').toLowerCase().includes(q);
          if (!matchDesc && !matchHash && !matchGw && !matchType && !matchAmt) return false;
        }
        return true;
      });

      // Update counters & KPIs
      let totalCredits = 0;
      let totalDebits = 0;
      allTx.forEach(function (t) {
        const amt = parseFloat(t.amount) || 0;
        const isDebit = t.type === 'fee_debit' || t.type === 'withdrawal' || t.type === 'parent_cut_debit';
        if (isDebit) totalDebits += amt;
        else totalCredits += amt;
      });

      const countEl = document.getElementById('bp-kpi-tx-count');
      if (countEl) countEl.textContent = String(allTx.length);
      const credEl = document.getElementById('bp-kpi-tx-credits');
      if (credEl) credEl.textContent = '+$' + totalCredits.toFixed(2);
      const debEl = document.getElementById('bp-kpi-tx-debits');
      if (debEl) debEl.textContent = '-$' + totalDebits.toFixed(2);

      const visCount = document.getElementById('bp-tx-visible-count');
      if (visCount) visCount.textContent = String(filtered.length);
      const totCount = document.getElementById('bp-tx-total-count');
      if (totCount) totCount.textContent = String(allTx.length);

      if (filtered.length === 0) {
        tbody.innerHTML = '<tr><td colspan="7" class="bp-muted" style="text-align:center;padding:24px;">No transactions match your search or filter criteria.</td></tr>';
        return;
      }

      tbody.innerHTML = filtered.map(function (t) {
        const isDebit = t.type === 'fee_debit' || t.type === 'withdrawal' || t.type === 'parent_cut_debit';
        const sign = isDebit ? '-' : '+';
        const color = isDebit ? '#fca5a5' : '#34d399';
        const rail = t.gateway || (t.type === 'withdrawal' ? 'payout' : 'internal');
        return '<tr>' +
          '<td><strong>' + esc(t.description || t.type) + '</strong>' +
          (t.tx_hash ? '<div class="bp-mono bp-subtle" style="font-size:11px;">Ref: ' + esc(t.tx_hash.slice(0, 16)) + '…</div>' : '') +
          '</td>' +
          '<td>' + typeBadge(t.type) + '</td>' +
          '<td><span class="bp-badge bp-badge-neutral">' + esc(rail) + '</span></td>' +
          '<td class="bp-mono" style="color:' + color + ';font-weight:700;">' + sign + '$' + esc(t.amount) + '</td>' +
          '<td>' + statusBadge(t.status) + '</td>' +
          '<td class="bp-subtle" style="font-size:12px;">' + esc(t.created_at) + '</td>' +
          '<td style="text-align:right;">' +
          '<button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-tx-view="' + t.id + '" title="View Details">View</button>' +
          '</td>' +
          '</tr>';
      }).join('');
    }

    let adminTxSearchQuery = '';
    let adminTxMerchantFilter = '';
    let adminTxTypeFilter = '';
    let adminTxStatusFilter = '';

    function renderAdminTransactions() {
      if (!state.admin) return;
      const allTx = state.admin.transactions || [];
      const tbody = document.getElementById('bp-admin-tx-history-tbody');
      if (!tbody) return;

      // Populate merchant selector dropdown if needed
      const mSel = document.getElementById('bp-admin-tx-merchant-filter');
      if (mSel && mSel.options.length <= 1 && Array.isArray(state.admin.merchants)) {
        state.admin.merchants.forEach(function (m) {
          const opt = document.createElement('option');
          opt.value = String(m.id);
          opt.textContent = m.name + ' (' + m.email + ')';
          mSel.appendChild(opt);
        });
        if (adminTxMerchantFilter) {
          mSel.value = adminTxMerchantFilter;
        }
      }

      const q = adminTxSearchQuery.toLowerCase().trim();
      const filtered = allTx.filter(function (t) {
        if (adminTxMerchantFilter && String(t.user_id) !== adminTxMerchantFilter) {
          return false;
        }
        if (adminTxTypeFilter) {
          const tType = String(t.type || '').toLowerCase();
          if (adminTxTypeFilter === 'fee_debit' && tType !== 'fee_debit') return false;
          if (adminTxTypeFilter === 'prefund' && !tType.includes('prefund') && !tType.includes('deposit')) return false;
          if (adminTxTypeFilter === 'referral' && !tType.includes('referral')) return false;
          if (adminTxTypeFilter === 'withdrawal' && !tType.includes('withdrawal')) return false;
          if (adminTxTypeFilter === 'subaccount' && !tType.includes('cut')) return false;
        }
        if (adminTxStatusFilter && String(t.status || '').toLowerCase() !== adminTxStatusFilter) {
          return false;
        }
        if (q) {
          const matchMName = (t.merchant_name || '').toLowerCase().includes(q);
          const matchMEmail = (t.merchant_email || '').toLowerCase().includes(q);
          const matchDesc = (t.description || '').toLowerCase().includes(q);
          const matchHash = (t.tx_hash || '').toLowerCase().includes(q);
          const matchGw = (t.gateway || '').toLowerCase().includes(q);
          const matchType = (t.type || '').toLowerCase().includes(q);
          const matchAmt = String(t.amount || '').toLowerCase().includes(q);
          if (!matchMName && !matchMEmail && !matchDesc && !matchHash && !matchGw && !matchType && !matchAmt) return false;
        }
        return true;
      });

      // Update counters & KPIs
      const countEl = document.getElementById('bp-adm-kpi-count');
      if (countEl) countEl.textContent = String(allTx.length);

      const visCount = document.getElementById('bp-admin-tx-visible-count');
      if (visCount) visCount.textContent = String(filtered.length);
      const totCount = document.getElementById('bp-admin-tx-total-count');
      if (totCount) totCount.textContent = String(allTx.length);

      if (filtered.length === 0) {
        tbody.innerHTML = '<tr><td colspan="8" class="bp-muted" style="text-align:center;padding:24px;">No platform transactions match your search or filter criteria.</td></tr>';
        return;
      }

      tbody.innerHTML = filtered.map(function (t) {
        const isDebit = t.type === 'fee_debit' || t.type === 'withdrawal' || t.type === 'parent_cut_debit';
        const sign = isDebit ? '-' : '+';
        const color = isDebit ? '#fca5a5' : '#34d399';
        const rail = t.gateway || (t.type === 'withdrawal' ? 'payout' : 'internal');
        return '<tr>' +
          '<td>' +
          '<strong>' + esc(t.merchant_name || 'Merchant #' + t.user_id) + '</strong>' +
          '<div class="bp-subtle" style="font-size:11.5px;">' + esc(t.merchant_email || '') + '</div>' +
          '</td>' +
          '<td><strong>' + esc(t.description || t.type) + '</strong>' +
          (t.tx_hash ? '<div class="bp-mono bp-subtle" style="font-size:11px;">Ref: ' + esc(t.tx_hash.slice(0, 16)) + '…</div>' : '') +
          '</td>' +
          '<td>' + typeBadge(t.type) + '</td>' +
          '<td><span class="bp-badge bp-badge-neutral">' + esc(rail) + '</span></td>' +
          '<td class="bp-mono" style="color:' + color + ';font-weight:700;">' + sign + '$' + esc(t.amount) + '</td>' +
          '<td>' + statusBadge(t.status) + '</td>' +
          '<td class="bp-subtle" style="font-size:12px;">' + esc(t.created_at) + '</td>' +
          '<td style="text-align:right;">' +
          '<button type="button" class="bp-btn bp-btn-ghost bp-btn-sm" data-adm-tx-view="' + t.id + '" title="View Details">View</button>' +
          '</td>' +
          '</tr>';
      }).join('');
    }

    function showTxDetailModal(tx, merchantInfo) {
      if (!tx) return;
      const modal = document.getElementById('bp-modal-tx-detail');
      if (!modal) return;

      const refEl = document.getElementById('bp-tx-detail-ref');
      if (refEl) refEl.textContent = tx.tx_hash ? tx.tx_hash.slice(0, 16) + '…' : ('TX #' + tx.id);

      const typeEl = document.getElementById('bp-tx-detail-type');
      if (typeEl) {
        typeEl.textContent = (tx.type || '').replace(/_/g, ' ');
      }

      const gwEl = document.getElementById('bp-tx-detail-gateway');
      if (gwEl) gwEl.textContent = tx.gateway || (tx.type === 'withdrawal' ? 'payout' : 'internal');

      const amtEl = document.getElementById('bp-tx-detail-amount');
      if (amtEl) {
        const isDebit = tx.type === 'fee_debit' || tx.type === 'withdrawal' || tx.type === 'parent_cut_debit';
        const sign = isDebit ? '-' : '+';
        const color = isDebit ? '#fca5a5' : '#34d399';
        amtEl.textContent = sign + '$' + tx.amount + ' ' + (tx.currency || 'USD');
        amtEl.style.color = color;
      }

      const statusEl = document.getElementById('bp-tx-detail-status');
      if (statusEl) statusEl.innerHTML = statusBadge(tx.status);

      const timeEl = document.getElementById('bp-tx-detail-time');
      if (timeEl) timeEl.textContent = tx.created_at || '';

      const mRow = document.getElementById('bp-tx-detail-merchant-row');
      const mEl = document.getElementById('bp-tx-detail-merchant');
      if (mRow && mEl) {
        if (merchantInfo || tx.merchant_name) {
          mEl.textContent = (merchantInfo || (tx.merchant_name + (tx.merchant_email ? ' (' + tx.merchant_email + ')' : '')));
          mRow.classList.remove('bp-hidden');
        } else {
          mRow.classList.add('bp-hidden');
        }
      }

      const descEl = document.getElementById('bp-tx-detail-desc');
      if (descEl) descEl.textContent = tx.description || tx.type || '--';

      const hashRow = document.getElementById('bp-tx-detail-hash-row');
      const hashEl = document.getElementById('bp-tx-detail-hash');
      const copyBtn = document.getElementById('bp-btn-copy-tx-hash');
      if (hashRow && hashEl) {
        if (tx.tx_hash) {
          hashEl.textContent = tx.tx_hash;
          if (copyBtn) copyBtn.setAttribute('data-copy', tx.tx_hash);
          hashRow.classList.remove('bp-hidden');
        } else {
          hashRow.classList.add('bp-hidden');
        }
      }

      modal.classList.remove('bp-hidden');
    }

    BP.renderTransactions = renderTransactions;
    BP.renderAdminTransactions = renderAdminTransactions;
    BP.viewMerchantHistory = function (merchantId) {
      adminTxMerchantFilter = String(merchantId);
      const mSel = document.getElementById('bp-admin-tx-merchant-filter');
      if (mSel) mSel.value = String(merchantId);
      setTab('admin_transactions');
      renderAdminTransactions();
    };

    document.querySelectorAll('[data-spa-tab]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        setTab(btn.getAttribute('data-spa-tab') || 'overview');
      });
    });

    document.addEventListener('click', async function (e) {
      const manualButton = e.target.closest('[data-manual-payment-id]');
      if (manualButton) {
        const invoiceId = manualButton.getAttribute('data-manual-payment-id') || '';
        const row = (state.admin && state.admin.manual_payments || []).find(function (r) { return r.invoice_id === invoiceId; });
        if (!row || !/^(?:TOPUP-[A-F0-9]{10}|INV-[A-F0-9]{12})$/.test(invoiceId)) return;
        let txHash = manualButton.dataset.manualHash;
        if (!txHash) {
          const answer = window.prompt('Enter the transaction hash. You must inspect the exact transaction on the correct chain before confirming:');
          if (answer === null) return;
          txHash = answer.trim();
          if (!/^(?:0x)?[a-fA-F0-9]{64}$/.test(txHash)) {
            toast('Enter the full 64-digit on-chain transaction hash.', 'error'); return;
          }
          const base = ({ BTC: 'https://mempool.space/tx/', LTC: 'https://litecoinspace.org/tx/',
            BCH: 'https://blockchair.com/bitcoin-cash/transaction/', ETH: 'https://etherscan.io/tx/',
            'USDT-ERC20': 'https://etherscan.io/tx/', 'USDT-TRC20': 'https://tronscan.org/#/transaction/' })[row.currency];
          if (!base) return;
          const link = document.createElement('a');
          link.href = base + encodeURIComponent(txHash);
          link.target = '_blank';
          link.rel = 'noopener noreferrer';
          link.textContent = 'Inspect this transaction';
          link.style.display = 'block';
          link.style.marginTop = '8px';
          manualButton.parentNode.appendChild(link);
          manualButton.dataset.manualHash = txHash;
          manualButton.textContent = 'Approve after inspection';
          toast('Open the transaction link, compare its chain, token, recipient, amount, timestamp and confirmations, then approve.');
          return;
        }
        const confirmation = 'I independently checked ' + txHash + ' on the ' + row.currency + ' chain, including the token, destination ' +
          row.deposit_address + ', amount ' + row.crypto_amount + ', timestamp and confirmations. ' +
          (row.is_prefund ? 'Credit the merchant balance?' : 'Confirm this buyer checkout?');
        if (!window.confirm(confirmation)) return;
        await runAction(row.is_prefund ? 'admin.manual_topup_confirm' : 'admin.manual_invoice_confirm',
          { invoice_id: invoiceId, tx_hash: txHash, confirmed_review: 1 });
        return;
      }
      const kycPreview = e.target.closest('[data-kyc-preview]');
      if (kycPreview) {
        const raw = kycPreview.getAttribute('data-kyc-preview') || '';
        const parts = raw.split(':');
        if (!/^[0-9]+$/.test(parts[0]) || !['id', 'selfie', 'business'].includes(parts[1])) return;
        if (!state.security || Number(state.security.unlocked_until || 0) <= Date.now() / 1000) {
          if (!await promptSecurity(state.security && state.security.method)) return;
          await runAction('refresh', {});
        }
        const uid = parts[0];
        const kind = parts[1];
        const titleText = parts[2] || (kind === 'id' ? 'Government ID Document' : (kind === 'selfie' ? 'Live Camera Selfie' : 'Business Certificate'));
        const modal = document.getElementById('bp-modal-kyc-lightbox');
        const titleEl = document.getElementById('bp-kyc-lightbox-title');
        const subEl = document.getElementById('bp-kyc-lightbox-sub');
        const imgEl = document.getElementById('bp-kyc-lightbox-img');
        const frameEl = document.getElementById('bp-kyc-lightbox-frame');
        const dlEl = document.getElementById('bp-kyc-lightbox-download');
        if (modal && titleEl && imgEl && dlEl) {
          titleEl.textContent = titleText;
          subEl.textContent = 'Decrypted In-Browser Document Preview · Merchant #' + uid;
          const previewUrl = url('kyc/file/' + uid + '/' + kind + '?preview=1');
          dlEl.href = url('kyc/file/' + uid + '/' + kind);
          dlEl.setAttribute('download', 'identity-' + uid + '-' + kind);
          dlEl.textContent = 'Download File (Optional)';

          imgEl.classList.remove('bp-hidden');
          if (frameEl) {
            frameEl.classList.add('bp-hidden');
            frameEl.src = '';
          }
          imgEl.onerror = function () {
            // PDF or unsupported image format: render cleanly inside sandboxed iframe
            imgEl.classList.add('bp-hidden');
            if (frameEl) {
              frameEl.src = previewUrl;
              frameEl.classList.remove('bp-hidden');
            }
          };
          imgEl.src = previewUrl;
          modal.classList.remove('bp-hidden');
        }
        return;
      }
      const scanBtn = e.target.closest('#bp-btn-run-scan');
      if (scanBtn) {
        scanBtn.disabled = true;
        toast('Running deep system antivirus & malware scan...', 'info');
        const res = await runAction('admin.antimalware_scan', {});
        scanBtn.disabled = false;
        if (res && res.summary) toast(res.summary);
        return;
      }
      const saveFreqBtn = e.target.closest('#bp-am-save-freq-btn');
      if (saveFreqBtn) {
        const sel = document.getElementById('bp-am-frequency-select');
        const freq = sel ? sel.value : '6';
        await runAction('admin.save_antimalware_frequency', { interval_hours: freq });
        return;
      }
      const kycFile = e.target.closest('[data-kyc-file]');
      if (kycFile) {
        const parts = (kycFile.getAttribute('data-kyc-file') || '').split(':');
        if (!/^[0-9]+$/.test(parts[0]) || !['id', 'selfie', 'business'].includes(parts[1])) return;
        if (!state.security || Number(state.security.unlocked_until || 0) <= Date.now() / 1000) {
          if (!await promptSecurity(state.security && state.security.method)) return;
          await runAction('refresh', {});
        }
        window.location.href = url('kyc/file/' + parts[0] + '/' + parts[1]);
        return;
      }
      const kycScan = e.target.closest('[data-kyc-scan]');
      if (kycScan) {
        const uid = Number(kycScan.getAttribute('data-kyc-scan'));
        if (!uid) return;
        const prevHtml = kycScan.innerHTML;
        kycScan.disabled = true;
        kycScan.innerHTML = '&#9203; Scanning...';
        const res = await runAction('admin.kyc_scan_merchant_files', { user_id: uid });
        if (res && res.ok) {
          if (res.clean) {
            toast('🛡️ File scan complete: All ' + (res.files_scanned || 0) + ' files verified safe (0 threats). You can now approve this merchant.', 'success');
          } else {
            toast('⚠️ Threat detected: ' + (res.summary || 'Malicious signature flagged'), 'error');
          }
        }
        kycScan.disabled = false;
        kycScan.innerHTML = prevHtml;
        return;
      }
      const kycDecision = e.target.closest('[data-kyc-decision]');
      if (kycDecision) {
        const decision = kycDecision.getAttribute('data-kyc-decision');
        const uid = Number(kycDecision.getAttribute('data-kyc-uid'));
        if (!uid || !['approved', 'rejected', 'reject_and_ban'].includes(decision)) return;
        let reason = '';
        if (decision === 'reject_and_ban') {
          if (!window.confirm('Are you sure you want to REJECT and AUTOMATICALLY TERMINATE this merchant?\n\n- Merchant account will be terminated immediately\n- Merchant domain will be banned from registration & access\n- Pool of IPs (/24 subnet) will be banned\n\nThis action cannot be undone.')) return;
          const entered = window.prompt('Reason for rejection & ban (shown to the merchant and logged in audit trail):');
          if (entered === null) return;
          reason = entered.trim();
          if (reason.length < 5) { toast('Provide a clear rejection reason (minimum 5 characters).', 'error'); return; }
        } else if (decision === 'rejected') {
          const entered = window.prompt('Reason for rejection (shown to the merchant):');
          if (entered === null) return;
          reason = entered.trim();
          if (reason.length < 5) { toast('Provide a clear rejection reason.', 'error'); return; }
        } else if (!window.confirm('Have you reviewed the government ID and camera selfie for this merchant?')) return;
        await runAction('admin.kyc_review', { user_id: uid, decision: decision, reason: reason });
        return;
      }
      const wToggle = e.target.closest('[data-wallet-toggle]');
      if (wToggle) {
        await runAction('wallet.toggle', { wallet_id: Number(wToggle.getAttribute('data-wallet-toggle')) });
        return;
      }

      const wDel = e.target.closest('[data-wallet-del]');
      if (wDel) {
        await runAction('wallet.delete', { wallet_id: Number(wDel.getAttribute('data-wallet-del')) });
        return;
      }

      const lDel = e.target.closest('[data-link-del]');
      if (lDel) {
        await runAction('link.delete', { link_id: Number(lDel.getAttribute('data-link-del')) });
        return;
      }

      const cAct = e.target.closest('[data-country-code]');
      if (cAct) {
        const code = cAct.getAttribute('data-country-code');
        const act = cAct.getAttribute('data-country-act');
        await runAction('admin.country_rule', { country_code: code, action: act });
        return;
      }

      const exitImp = e.target.closest('[data-exit-impersonation]');
      if (exitImp) {
        e.preventDefault();
        const res = await runAction('account.exit_impersonate', {});
        if (res && res.redirect) {
          window.location.href = res.redirect;
        } else {
          window.location.reload();
        }
        return;
      }

      const admLogin = e.target.closest('[data-adm-login]');
      if (admLogin) {
        const uid = Number(admLogin.getAttribute('data-adm-login'));
        const mName = admLogin.getAttribute('data-adm-name') || 'this merchant';
        if (!window.confirm('Securely log into merchant account: ' + mName + ' (ID #' + uid + ')? All actions performed will be auditable in security logs.')) {
          return;
        }
        const res = await runAction('admin.login_as_merchant', { user_id: uid });
        if (res && res.redirect) {
          window.location.href = res.redirect;
        } else {
          window.location.reload();
        }
        return;
      }

      const admEdit = e.target.closest('[data-adm-edit]');
      if (admEdit) {
        const uid = Number(admEdit.getAttribute('data-adm-edit'));
        const m = ((state.admin && state.admin.merchants) || []).find(function (item) { return item.id === uid; });
        if (m) {
          const modal = document.getElementById('bp-modal-admin-edit-merchant');
          if (modal) {
            document.getElementById('bp-adm-edit-uid').value = String(m.id);
            document.getElementById('bp-adm-edit-name').value = m.name || '';
            document.getElementById('bp-adm-edit-email').value = m.email || '';
            document.getElementById('bp-adm-edit-company').value = m.company_name || '';
            document.getElementById('bp-adm-edit-callback').value = m.callback_url || '';
            document.getElementById('bp-adm-edit-markup').value = String(m.exchange_markup_percent || 0);
            document.getElementById('bp-adm-edit-status').value = m.status || 'active';
            document.getElementById('bp-adm-edit-notifications').checked = Boolean(m.enable_login_notifications);
            modal.classList.remove('bp-hidden');
          }
        }
        return;
      }

      const admResetPwd = e.target.closest('[data-adm-reset-pwd]');
      if (admResetPwd) {
        const uid = Number(admResetPwd.getAttribute('data-adm-reset-pwd'));
        const name = admResetPwd.getAttribute('data-adm-name') || 'Merchant';
        const modal = document.getElementById('bp-modal-admin-reset-pwd');
        if (modal) {
          document.getElementById('bp-adm-reset-pwd-uid').value = String(uid);
          document.getElementById('bp-adm-reset-pwd-name').textContent = name;
          document.getElementById('bp-adm-reset-new-password').value = '';
          const resBox = document.getElementById('bp-adm-reset-pwd-result');
          if (resBox) resBox.classList.add('bp-hidden');
          modal.classList.remove('bp-hidden');
        }
        return;
      }

      const ipRem = e.target.closest('[data-ip-remove]');
      if (ipRem) {
        await runAction('admin.ip_rule', { ip_address: ipRem.getAttribute('data-ip-remove'), operation: 'remove' });
        return;
      }

      const mStatus = e.target.closest('[data-adm-uid]');
      if (mStatus) {
        await runAction('admin.merchant_status', {
          user_id: Number(mStatus.getAttribute('data-adm-uid')),
          status: mStatus.getAttribute('data-adm-next')
        });
        return;
      }

      const admTerminate = e.target.closest('[data-adm-terminate]');
      if (admTerminate) {
        const uid = Number(admTerminate.getAttribute('data-adm-terminate'));
        const mName = admTerminate.getAttribute('data-adm-name') || 'this merchant';
        if (!window.confirm('PERMANENT TERMINATION: Are you sure you want to securely permanently terminate ' + mName + ' (ID #' + uid + ')?\n\nThis will completely wipe everything about the merchant:\n- All KYC & identity documents on disk\n- All transactions, invoices, and ledger records\n- All wallets, balances, and payment links\n- All sub-accounts and credentials\n- Automatically ban domain and /24 IP subnet pool\n\nThis action is irreversible.')) {
          return;
        }
        await runAction('admin.terminate_merchant', { merchant_id: uid, ban_domain: true, ban_ip_pool: true });
        return;
      }

      const admApproveDel = e.target.closest('[data-admin-approve-delete]');
      if (admApproveDel) {
        const uid = Number(admApproveDel.getAttribute('data-admin-approve-delete'));
        const mName = admApproveDel.getAttribute('data-merchant-name') || 'this merchant';
        if (!window.confirm('PERMANENT ACTION: Approve permanent deletion of ' + mName + ' (ID #' + uid + ')? This will irreversibly delete all merchant records, settings, and credentials.')) {
          return;
        }
        await runAction('admin.approve_delete', { merchant_id: uid });
        return;
      }

      const admRejectDel = e.target.closest('[data-admin-reject-delete]');
      if (admRejectDel) {
        const uid = Number(admRejectDel.getAttribute('data-admin-reject-delete'));
        if (!window.confirm('Reject deletion request and restore this merchant account to active?')) {
          return;
        }
        await runAction('admin.reject_delete', { merchant_id: uid });
        return;
      }

      const mCredit = e.target.closest('[data-adm-credit]');
      if (mCredit) {
        const uid = Number(mCredit.getAttribute('data-adm-credit'));
        const name = mCredit.getAttribute('data-adm-name') || 'Merchant';
        const modal = document.getElementById('bp-modal-admin-credit');
        const uidInp = document.getElementById('bp-adm-credit-uid');
        const nameSpan = document.getElementById('bp-adm-credit-name');
        if (modal && uidInp && nameSpan) {
          uidInp.value = String(uid);
          nameSpan.textContent = name;
          modal.classList.remove('bp-hidden');
        }
        return;
      }

      const txViewBtn = e.target.closest('[data-tx-view]');
      if (txViewBtn) {
        const txId = Number(txViewBtn.getAttribute('data-tx-view'));
        const tx = (state.transactions || []).find(function (item) { return item.id === txId; });
        if (tx) showTxDetailModal(tx);
        return;
      }

      const admTxViewBtn = e.target.closest('[data-adm-tx-view]');
      if (admTxViewBtn) {
        const txId = Number(admTxViewBtn.getAttribute('data-adm-tx-view'));
        const tx = (state.admin && state.admin.transactions || []).find(function (item) { return item.id === txId; });
        if (tx) showTxDetailModal(tx, tx.merchant_name + (tx.merchant_email ? ' (' + tx.merchant_email + ')' : ''));
        return;
      }

      const admTxHistBtn = e.target.closest('[data-adm-tx-history]');
      if (admTxHistBtn) {
        const uid = admTxHistBtn.getAttribute('data-adm-tx-history');
        BP.viewMerchantHistory(uid);
        return;
      }

      const openModal = e.target.closest('[data-open-modal]');
      if (openModal) {
        const id = openModal.getAttribute('data-open-modal');
        const m = document.getElementById(id);
        if (m) m.classList.remove('bp-hidden');
        return;
      }

      const closeModal = e.target.closest('[data-close-modal]');
      if (closeModal || e.target.classList.contains('bp-backdrop')) {
        document.querySelectorAll('.bp-backdrop').forEach(function (b) { b.classList.add('bp-hidden'); });
      }
    });

    const countrySearch = document.getElementById('bp-country-search');
    if (countrySearch) {
      countrySearch.addEventListener('input', function () {
        countryFilterQuery = countrySearch.value || '';
        renderCountries();
      });
    }
    const countryStatusFilter = document.getElementById('bp-country-filter-action');
    if (countryStatusFilter) {
      countryStatusFilter.addEventListener('change', function () {
        countryFilterAction = countryStatusFilter.value || 'ALL';
        renderCountries();
      });
    }

    /* Merchant Transaction History Filters & Actions */
    const txSearchInp = document.getElementById('bp-tx-search-input');
    if (txSearchInp) {
      txSearchInp.addEventListener('input', function () {
        txSearchQuery = txSearchInp.value || '';
        renderTransactions();
      });
    }
    const txTypeSel = document.getElementById('bp-tx-type-filter');
    if (txTypeSel) {
      txTypeSel.addEventListener('change', function () {
        txTypeFilter = txTypeSel.value || '';
        renderTransactions();
      });
    }
    const txStatusSel = document.getElementById('bp-tx-status-filter');
    if (txStatusSel) {
      txStatusSel.addEventListener('change', function () {
        txStatusFilter = txStatusSel.value || '';
        renderTransactions();
      });
    }
    const btnTxReset = document.getElementById('bp-btn-tx-reset-filters');
    if (btnTxReset) {
      btnTxReset.addEventListener('click', function () {
        txSearchQuery = '';
        txTypeFilter = '';
        txStatusFilter = '';
        if (txSearchInp) txSearchInp.value = '';
        if (txTypeSel) txTypeSel.value = '';
        if (txStatusSel) txStatusSel.value = '';
        renderTransactions();
      });
    }
    const btnPrintTx = document.getElementById('bp-btn-print-tx-statement');
    if (btnPrintTx) {
      btnPrintTx.addEventListener('click', function () {
        window.print();
      });
    }

    /* Admin Transaction History Filters & Actions */
    const adminTxSearchInp = document.getElementById('bp-admin-tx-search-input');
    if (adminTxSearchInp) {
      adminTxSearchInp.addEventListener('input', function () {
        adminTxSearchQuery = adminTxSearchInp.value || '';
        renderAdminTransactions();
      });
    }
    const adminTxMerchantSel = document.getElementById('bp-admin-tx-merchant-filter');
    if (adminTxMerchantSel) {
      adminTxMerchantSel.addEventListener('change', function () {
        adminTxMerchantFilter = adminTxMerchantSel.value || '';
        renderAdminTransactions();
      });
    }
    const adminTxTypeSel = document.getElementById('bp-admin-tx-type-filter');
    if (adminTxTypeSel) {
      adminTxTypeSel.addEventListener('change', function () {
        adminTxTypeFilter = adminTxTypeSel.value || '';
        renderAdminTransactions();
      });
    }
    const adminTxStatusSel = document.getElementById('bp-admin-tx-status-filter');
    if (adminTxStatusSel) {
      adminTxStatusSel.addEventListener('change', function () {
        adminTxStatusFilter = adminTxStatusSel.value || '';
        renderAdminTransactions();
      });
    }
    const btnAdminTxReset = document.getElementById('bp-btn-admin-tx-reset');
    if (btnAdminTxReset) {
      btnAdminTxReset.addEventListener('click', function () {
        adminTxSearchQuery = '';
        adminTxMerchantFilter = '';
        adminTxTypeFilter = '';
        adminTxStatusFilter = '';
        if (adminTxSearchInp) adminTxSearchInp.value = '';
        if (adminTxMerchantSel) adminTxMerchantSel.value = '';
        if (adminTxTypeSel) adminTxTypeSel.value = '';
        if (adminTxStatusSel) adminTxStatusSel.value = '';
        renderAdminTransactions();
      });
    }
    const btnAdminPrintTx = document.getElementById('bp-btn-admin-print-statement');
    if (btnAdminPrintTx) {
      btnAdminPrintTx.addEventListener('click', function () {
        window.print();
      });
    }

    function bindSpaForm(formId, actionName, afterSuccess) {
      const form = document.getElementById(formId);
      if (!form) return;
      form.addEventListener('submit', async function (e) {
        e.preventDefault();
        const btn = form.querySelector('button[type="submit"]');
        if (btn) btn.disabled = true;
        const fd = new FormData(form);
        const payload = {};
        fd.forEach(function (v, k) { payload[k] = v; });
        form.querySelectorAll('input[type="checkbox"]').forEach(function (cb) {
          payload[cb.name] = cb.checked ? '1' : '';
        });
        const res = await runAction(actionName, payload, afterSuccess);
        if (btn) btn.disabled = false;
        return res;
      });
    }

    // Provider connection: repeated `provider_assets[]` fields must survive as an
    // array, so this form is bound explicitly instead of through FormData collapsing.
    (function bindProviderForm() {
      const form = document.getElementById('bp-form-provider');
      if (!form) return;
      form.addEventListener('submit', async function (e) {
        e.preventDefault();
        const btn = form.querySelector('button[type="submit"]');
        if (btn) btn.disabled = true;
        const payload = {
          provider_api_key: (form.querySelector('[name="provider_api_key"]') || {}).value || '',
          provider_ipn_secret: (form.querySelector('[name="provider_ipn_secret"]') || {}).value || '',
          provider_payout_address: (form.querySelector('[name="provider_payout_address"]') || {}).value || '',
          provider_assets: Array.from(form.querySelectorAll('[name="provider_assets[]"]:checked')).map(function (cb) { return cb.value; }),
          provider_activate_now: (form.querySelector('[name="provider_activate_now"]') || {}).checked ? 1 : 0
        };
        await runAction('provider.connect', payload, function () {
          form.querySelector('[name="provider_api_key"]').value = '';
          form.querySelector('[name="provider_ipn_secret"]').value = '';
          setTab('provider');
        });
        if (btn) btn.disabled = false;
      });
    })();

    (function bindProviderActivate() {
      const btn = document.getElementById('bp-btn-provider-activate');
      if (!btn) return;
      btn.addEventListener('click', async function () {
        btn.disabled = true;
        await runAction('provider.activate', {}, function () { setTab('provider'); });
        btn.disabled = false;
      });
    })();

    (function bindProviderRevoke() {
      const btn = document.getElementById('bp-btn-provider-revoke');
      if (!btn) return;
      btn.addEventListener('click', async function () {
        if (!window.confirm('Revoke the provider connection? New provider invoices stop immediately; existing invoices keep their evidence and are reconciled as normal.')) return;
        btn.disabled = true;
        await runAction('provider.disconnect', {}, function () { setTab('provider'); });
        btn.disabled = false;
      });
    })();

    bindSpaForm('bp-form-new-invoice', 'invoice.create', function (res) {
      document.querySelectorAll('.bp-backdrop').forEach(function (b) { b.classList.add('bp-hidden'); });
      if (res.checkout_path) {
        window.location.href = res.checkout_path;
      }
    });

    bindSpaForm('bp-form-add-wallet', 'wallet.add', function () {
      const f = document.getElementById('bp-form-add-wallet');
      if (f) f.reset();
      const prev = document.getElementById('bp-wallet-preview-box');
      if (prev) prev.classList.add('bp-hidden');
      document.querySelectorAll('.bp-backdrop').forEach(function (b) { b.classList.add('bp-hidden'); });
      setTab('wallets');
    });

    bindSpaForm('bp-form-new-link', 'link.create', function () {
      const f = document.getElementById('bp-form-new-link');
      if (f) f.reset();
    });

    bindSpaForm('bp-form-payhub-topup', 'prefund.payhub_init', function (res) {
      if (!res) return;
      const ref = res.reference;
      const amountKobo = res.amount_kobo;
      const email = res.email;
      const pubKey = res.public_key || '';
      const authUrl = res.authorization_url || '';

      const onPaymentSuccess = async function (response) {
        toast('Payment submitted! Verifying deposit...', 'info');
        const verifyRes = await runAction('prefund.payhub_verify', {
          reference: (response && (response.reference || response.ref)) ? (response.reference || response.ref) : ref
        });
        if (verifyRes && verifyRes.ok) {
          toast(verifyRes.message || 'Prefund wallet credited successfully!', 'success');
          await runAction('refresh', {});
        } else {
          toast((verifyRes && verifyRes.error) || 'Payment verification in progress. Our webhook will update your balance shortly.', 'info');
        }
      };

      const launchPayhubPop = function () {
        if (typeof window.PayhubPop === 'object' && typeof window.PayhubPop.setup === 'function') {
          try {
            const handler = window.PayhubPop.setup({
              key: pubKey,
              email: email,
              amount: amountKobo,
              ref: ref,
              authorization_url: authUrl,
              url: authUrl,
              onClose: function () {
                toast('PayHub checkout closed. You can resume payment anytime.', 'info');
              },
              callback: onPaymentSuccess
            });
            handler.openIframe();
            return true;
          } catch (e) {
            console.warn('PayhubPop setup failed', e);
          }
        }
        return false;
      };

      // Modal fallback if PayhubPop object is not available
      const openDirectModal = function (url) {
        if (!url) return false;
        let overlay = document.getElementById('bp-payhub-direct-overlay');
        if (overlay) overlay.remove();

        overlay = document.createElement('div');
        overlay.id = 'bp-payhub-direct-overlay';
        overlay.style.cssText = 'position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(15,23,42,0.65);backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);z-index:999999;display:flex;align-items:center;justify-content:center;padding:16px;box-sizing:border-box;';

        const container = document.createElement('div');
        container.style.cssText = 'width:100%;max-width:480px;height:640px;max-height:92vh;background:#fff;border-radius:24px;overflow:hidden;box-shadow:0 25px 50px -12px rgba(0,0,0,0.35);position:relative;display:flex;flex-direction:column;';

        const closeBtn = document.createElement('button');
        closeBtn.innerHTML = '&times;';
        closeBtn.setAttribute('aria-label', 'Close PayHub Checkout');
        closeBtn.style.cssText = 'position:absolute;top:16px;right:16px;width:36px;height:36px;border-radius:50%;border:none;background:#f1f5f9;color:#475569;font-size:24px;line-height:1;cursor:pointer;z-index:10;display:flex;align-items:center;justify-content:center;transition:background 0.2s;';
        closeBtn.onmouseenter = function () { closeBtn.style.background = '#e2e8f0'; };
        closeBtn.onmouseleave = function () { closeBtn.style.background = '#f1f5f9'; };
        closeBtn.onclick = function () {
          overlay.remove();
          toast('PayHub checkout closed. You can resume payment anytime.', 'info');
        };

        const targetUrl = url + (url.indexOf('?') === -1 ? '?' : '&') + 'embed=1&origin=' + encodeURIComponent(window.location.origin);
        const iframe = document.createElement('iframe');
        iframe.src = targetUrl;
        iframe.style.cssText = 'width:100%;height:100%;border:none;flex:1;';
        iframe.setAttribute('allow', 'clipboard-read; clipboard-write; payment');

        container.appendChild(closeBtn);
        container.appendChild(iframe);
        overlay.appendChild(container);
        document.body.appendChild(overlay);
        return true;
      };

      // Try opening inline iframe directly if already loaded
      if (launchPayhubPop()) {
        return;
      }

      // If inline script is not ready, load it dynamically then launch
      const scriptUrl = res.inline_script || 'https://merchant.payhub.com.ng/inline.js';
      const script = document.createElement('script');
      script.src = scriptUrl;
      script.onload = function () {
        if (!launchPayhubPop()) {
          if (!openDirectModal(authUrl) && authUrl) {
            window.location.href = authUrl;
          }
        }
      };
      script.onerror = function () {
        if (!openDirectModal(authUrl) && authUrl) {
          window.location.href = authUrl;
        }
      };
      document.head.appendChild(script);
    });

    // Listen for direct PayHub checkout iframe messages
    window.addEventListener('message', async function (ev) {
      if (ev.data && ev.data.type === 'payhub_success') {
        const directOverlay = document.getElementById('bp-payhub-direct-overlay');
        if (directOverlay) directOverlay.remove();
        const payhubOverlay = document.getElementById('payhub-checkout-overlay');
        if (payhubOverlay) payhubOverlay.remove();

        const ref = ev.data.data && (ev.data.data.reference || ev.data.data.ref);
        if (ref) {
          toast('Payment confirmed! Crediting wallet...', 'info');
          const verifyRes = await runAction('prefund.payhub_verify', { reference: ref });
          if (verifyRes && verifyRes.ok) {
            toast(verifyRes.message || 'Prefund wallet credited successfully!', 'success');
            await runAction('refresh', {});
          } else {
            toast((verifyRes && verifyRes.error) || 'Payment verification in progress. Our webhook will update your balance shortly.', 'info');
          }
        }
      }
    });

    bindSpaForm('bp-form-crypto-topup', 'prefund.crypto_create', function (res) {
      if (res.checkout_path) {
        window.location.href = res.checkout_path;
      }
    });

    bindSpaForm('bp-form-profile', 'profile.update');
    bindSpaForm('bp-form-bf-settings', 'admin.bf_settings');
    bindSpaForm('bp-form-ip-rule', 'admin.ip_rule', function () {
      const f = document.getElementById('bp-form-ip-rule');
      if (f) f.reset();
    });
    bindSpaForm('bp-form-platform-settings', 'admin.platform_save');
    bindSpaForm('bp-form-admin-credit', 'admin.credit_merchant', function () {
      document.querySelectorAll('.bp-backdrop').forEach(function (b) { b.classList.add('bp-hidden'); });
    });
    bindSpaForm('bp-form-admin-edit-merchant', 'admin.update_merchant_details', function () {
      document.querySelectorAll('.bp-backdrop').forEach(function (b) { b.classList.add('bp-hidden'); });
    });
    bindSpaForm('bp-form-admin-reset-pwd', 'admin.reset_merchant_password', function (res) {
      if (res && res.new_password) {
        const resBox = document.getElementById('bp-adm-reset-pwd-result');
        const disp = document.getElementById('bp-adm-reset-pwd-display');
        if (resBox && disp) {
          disp.textContent = res.new_password;
          resBox.classList.remove('bp-hidden');
          toast('Password reset: ' + res.new_password, 'success');
        }
      } else {
        document.querySelectorAll('.bp-backdrop').forEach(function (b) { b.classList.add('bp-hidden'); });
      }
    });

    bindSpaForm('bp-form-request-prefund-refund', 'merchant.request_prefund_refund', function () {
      document.querySelectorAll('.bp-backdrop').forEach(function (b) { b.classList.add('bp-hidden'); });
    });

    const openRefundBtn = document.getElementById('bp-btn-open-refund-modal');
    if (openRefundBtn) {
      openRefundBtn.addEventListener('click', function () {
        const m = document.getElementById('bp-modal-request-prefund-refund');
        if (m) {
          const inp = document.getElementById('bp-refund-usd-amount');
          if (inp && state.prefund_balance) inp.value = state.prefund_balance;
          m.classList.remove('bp-hidden');
        }
      });
    }

    const toggleDerivBtn = document.getElementById('bp-toggle-derivation-tool');
    if (toggleDerivBtn) {
      toggleDerivBtn.addEventListener('click', function () {
        const tool = document.getElementById('bp-manual-derivation-tool');
        if (tool) tool.classList.toggle('bp-hidden');
      });
    }

    const runDerivBtn = document.getElementById('bp-run-test-derivation-btn');
    if (runDerivBtn) {
      runDerivBtn.addEventListener('click', async function () {
        const xpub = (document.getElementById('bp-test-xpub-input') || {}).value || '';
        const coin = (document.getElementById('bp-test-coin-select') || {}).value || 'BTC';
        const resWrap = document.getElementById('bp-test-derivation-results');
        if (!xpub) {
          toast('Paste an xPub/zPub extended key to test', 'warn');
          return;
        }
        runDerivBtn.disabled = true;
        const res = await runAction('wallet.verify_derivation', { xpub: xpub, coin_symbol: coin });
        runDerivBtn.disabled = false;
        if (res && res.addresses && resWrap) {
          resWrap.innerHTML = '<div style="background:#0f172a;border:1px solid #1e293b;border-radius:8px;padding:10px 14px;color:#cbd5e1;font-size:12px;">' +
            '<div style="color:#34d399;font-weight:700;margin-bottom:6px;">Verified Derived Addresses (Coin: ' + esc(res.coin) + '):</div>' +
            res.addresses.map(function(a) {
              return '<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:4px;">' +
                '<span class="bp-mono" style="color:#94a3b8;">#' + a.index + ' (' + a.path + '):</span> ' +
                '<code class="bp-mono" style="color:#38bdf8;word-break:break-all;">' + esc(a.address) + '</code> ' +
                '<button type="button" class="bp-btn bp-btn-ghost bp-btn-xs" style="padding:1px 6px;font-size:11px;" data-copy="' + esc(a.address) + '">Copy</button>' +
              '</div>';
            }).join('') +
          '</div>';
          resWrap.classList.remove('bp-hidden');
        }
      });
    }

    const genPwdBtn = document.getElementById('bp-adm-gen-pwd-btn');
    if (genPwdBtn) {
      genPwdBtn.addEventListener('click', function () {
        const chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#$%&*';
        let pwd = '';
        for (let i = 0; i < 16; i++) {
          pwd += chars.charAt(Math.floor(Math.random() * chars.length));
        }
        const inp = document.getElementById('bp-adm-reset-new-password');
        if (inp) inp.value = pwd;
      });
    }

    const copyPwdBtn = document.getElementById('bp-adm-copy-pwd-btn');
    if (copyPwdBtn) {
      copyPwdBtn.addEventListener('click', function () {
        const inp = document.getElementById('bp-adm-reset-new-password');
        const disp = document.getElementById('bp-adm-reset-pwd-display');
        const val = (inp && inp.value) || (disp && disp.textContent) || '';
        if (val) {
          navigator.clipboard.writeText(val);
          toast('Password copied to clipboard', 'success');
        }
      });
    }

    document.querySelectorAll('[data-unlock-admin-private]').forEach(function (btn) {
      btn.addEventListener('click', async function () {
        if (Number(state.security && state.security.unlocked_until || 0) > Date.now() / 1000
            || await promptSecurity(state.security && state.security.method)) await runAction('refresh', {});
      });
    });
    const revealBtn = document.getElementById('bp-btn-reveal-api');
    if (revealBtn) {
      revealBtn.addEventListener('click', function () {
        runAction('profile.credentials', {}, showCredentials);
      });
    }
    const hideBtn = document.getElementById('bp-btn-hide-api');
    if (hideBtn) {
      hideBtn.addEventListener('click', function () {
        hideCredentials();
        toast('Credentials hidden.');
      });
    }
    const convertRefBtn = document.getElementById('bp-btn-convert-referral');
    if (convertRefBtn) {
      convertRefBtn.addEventListener('click', async function () {
        convertRefBtn.disabled = true;
        await runAction('referral.convert_credit', {}, function () {
          setTab('referral');
        });
        convertRefBtn.disabled = false;
      });
    }

    // Interactive Website Ad & Banner Generator Controller
    var activeAdIdx = 0;
    var activeAdFmt = 'html';

    function updateAdDisplay() {
      var banners = window.__bpAdBanners || (state.referrals ? state.referrals.ad_banners : null) || [];
      if (!banners.length) return;
      var cur = banners[activeAdIdx] || banners[0];
      var previewInner = document.getElementById('bp-ad-preview-inner');
      if (previewInner) {
        previewInner.innerHTML = cur.html || '';
      }
      var codeArea = document.getElementById('bp-ad-code-snippet');
      if (codeArea) {
        if (activeAdFmt === 'iframe') {
          codeArea.value = cur.iframe || '';
        } else if (activeAdFmt === 'script') {
          codeArea.value = cur.script || '';
        } else {
          codeArea.value = cur.html || '';
        }
      }
      var standalone = document.getElementById('bp-ad-standalone-link');
      if (standalone && state.referrals) {
        standalone.href = url('referral/ad?design=' + (activeAdIdx + 1) + '&ref=' + encodeURIComponent(state.referrals.code || ''));
      }
    }
    window.__bpUpdateAdPreview = updateAdDisplay;

    document.querySelectorAll('.bp-ad-design-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.querySelectorAll('.bp-ad-design-btn').forEach(function (b) {
          b.classList.remove('bp-btn-primary');
          b.classList.add('bp-btn-secondary');
        });
        btn.classList.remove('bp-btn-secondary');
        btn.classList.add('bp-btn-primary');
        activeAdIdx = parseInt(btn.getAttribute('data-ad-idx') || '0', 10);
        updateAdDisplay();
      });
    });

    document.querySelectorAll('.bp-ad-fmt-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.querySelectorAll('.bp-ad-fmt-btn').forEach(function (b) {
          b.classList.remove('active');
          b.style.fontWeight = 'normal';
        });
        btn.classList.add('active');
        btn.style.fontWeight = '700';
        activeAdFmt = btn.getAttribute('data-ad-fmt') || 'html';
        updateAdDisplay();
      });
    });

    var copyAdBtn = document.getElementById('bp-btn-copy-ad-code');
    if (copyAdBtn) {
      copyAdBtn.addEventListener('click', async function () {
        var codeArea = document.getElementById('bp-ad-code-snippet');
        if (codeArea && codeArea.value) {
          await copyText(codeArea.value, 'Ad embed code');
          var lbl = document.getElementById('bp-copy-ad-code-label');
          if (lbl) {
            var orig = lbl.textContent;
            lbl.textContent = 'Copied to Clipboard!';
            setTimeout(function () { lbl.textContent = orig; }, 2000);
          }
        }
      });
    }

    var copyRefLinkBtn = document.getElementById('bp-btn-copy-ref-link');
    if (copyRefLinkBtn) {
      copyRefLinkBtn.addEventListener('click', async function () {
        var refUrlInp = document.getElementById('bp-ref-url-inp');
        if (refUrlInp && refUrlInp.value) {
          await copyText(refUrlInp.value, 'Referral link');
        }
      });
    }
    const reqDelBtn = document.getElementById('bp-btn-request-delete');
    if (reqDelBtn) {
      reqDelBtn.addEventListener('click', async function () {
        if (!window.confirm('Are you SURE you want to delete your merchant account? Once requested, your account and all live API access will be locked until an admin approves permanent deletion. You may revoke this request prior to approval.')) {
          return;
        }
        const res = await runAction('account.request_delete', {});
        if (res && res.ok) {
          toast(res.message || 'Deletion requested. Reloading...');
          setTimeout(function () { window.location.reload(); }, 1200);
        }
      });
    }
    const revDelBtn = document.getElementById('bp-btn-revoke-delete');
    if (revDelBtn) {
      revDelBtn.addEventListener('click', async function () {
        if (!window.confirm('Revoke your account deletion request and restore full access to your merchant account and API?')) {
          return;
        }
        revDelBtn.disabled = true;
        const res = await apiPost('api/spa', { action: 'account.revoke_delete' });
        if (res && res.ok) {
          toast(res.message || 'Deletion revoked! Account active.');
          setTimeout(function () { window.location.reload(); }, 1200);
        } else {
          toast((res && res.error) || 'Failed to revoke deletion request.', 'error');
          revDelBtn.disabled = false;
        }
      });
    }
    const regenBtn = document.getElementById('bp-btn-regen-apikey');
    if (regenBtn) {
      regenBtn.addEventListener('click', function () {
        if (window.confirm('Rotate the API key and webhook secret? Existing plugins will stop working until you update their credentials.')) {
          runAction('profile.update', { regenerate_api_key: 1 }, showCredentials);
        }
      });
    }

    const previewDerivBtn = document.getElementById('bp-btn-preview-derivation');
    if (previewDerivBtn) {
      previewDerivBtn.addEventListener('click', async function () {
        const inp = document.getElementById('bp-wallet-xpub-input');
        const coinSel = document.getElementById('bp-wallet-coin-select');
        const box = document.getElementById('bp-wallet-preview-box');
        if (!inp || !box) return;
        box.classList.remove('bp-hidden');
        box.innerHTML = '<div class="bp-muted">Deriving child addresses…</div>';
        const res = await apiPost('api/spa', {
          action: 'wallet.preview',
          xpub_key: inp.value,
          coin_symbol: coinSel ? coinSel.value : 'BTC'
        });
        if (!res.ok) {
          box.innerHTML = '<div style="color:#fca5a5;">' + esc(res.error) + '</div>';
          return;
        }
        box.innerHTML = (res.addresses || []).map(function (a) {
          return '<div class="bp-mono" style="font-size:12px;padding:3px 0;"><strong>' + esc(a.path) + ':</strong> ' + esc(a.address) + '</div>';
        }).join('');
      });
    }

    /* ─────────────── Admin Profile & Logo Branding Actions ─────────────── */
    function updateAllBrandLogos(newUrl) {
      if (!newUrl) return;
      document.querySelectorAll('.bp-brand-badge-img').forEach(function (img) {
        img.src = newUrl;
      });
      document.querySelectorAll('.bp-brand-row').forEach(function (row) {
        row.classList.add('bp-brand-has-logo');
      });
      document.querySelectorAll('.bp-brand-title').forEach(function (t) {
        t.classList.add('bp-sr-only');
      });
      const preview = document.getElementById('bp-admin-logo-preview');
      if (preview) preview.src = newUrl;
      const urlInput = document.getElementById('bp-admin-logo-url-input');
      if (urlInput) urlInput.value = newUrl;
    }

    BP.handleLogoUpload = function (fileInput) {
      if (!fileInput || !fileInput.files || !fileInput.files[0]) return;
      const file = fileInput.files[0];
      if (file.size > 3 * 1024 * 1024) {
        toast('Logo file must be under 3MB.', 'error');
        return;
      }
      const reader = new FileReader();
      reader.onload = function (e) {
        const b64 = e.target.result;
        const preview = document.getElementById('bp-admin-logo-preview');
        if (preview) preview.src = b64;
        runAction('admin.upload_logo', { logo_base64: b64 }, function (res) {
          if (res.logo_url) updateAllBrandLogos(res.logo_url);
        });
      };
      reader.readAsDataURL(file);
    };

    BP.resetLogoToDefault = function () {
      runAction('admin.upload_logo', { reset_to_default: 1 }, function () {
        updateAllBrandLogos('/assets/logo.png');
      });
    };

    BP.saveLogoUrl = function (form) {
      const input = form.querySelector('[name="custom_logo_url"]');
      const val = (input ? input.value : '').trim();
      runAction('admin.upload_logo', { custom_logo_url: val }, function (res) {
        if (res.logo_url) updateAllBrandLogos(res.logo_url);
      });
    };

    BP.saveAdminProfile = function (form) {
      const name = (form.querySelector('[name="name"]') || {}).value || '';
      const email = (form.querySelector('[name="email"]') || {}).value || '';
      const alertEmail = (form.querySelector('[name="admin_alert_email"]') || {}).value || '';
      runAction('admin.profile_save', { name: name, email: email, admin_alert_email: alertEmail });
    };

    BP.saveAdminSecurity = function (form) {
      const curPass = (form.querySelector('[name="current_password"]') || {}).value || '';
      const newPass = (form.querySelector('[name="new_password"]') || {}).value || '';
      const curPin = (form.querySelector('[name="current_pin"]') || {}).value || '';
      const newPin = (form.querySelector('[name="new_pin"]') || {}).value || '';
      runAction('admin.profile_save', {
        current_password: curPass,
        new_password: newPass,
        current_pin: curPin,
        new_pin: newPin
      }, function () {
        form.reset();
      });
    };

    BP.saveAdminTreasury = function (form) {
      const btc = (form.querySelector('[name="admin_btc_address"]') || {}).value || '';
      const ltc = (form.querySelector('[name="admin_ltc_address"]') || {}).value || '';
      const bch = (form.querySelector('[name="admin_bch_address"]') || {}).value || '';
      const eth = (form.querySelector('[name="admin_eth_address"]') || {}).value || '';
      const usdt = (form.querySelector('[name="admin_usdt_trc20_address"]') || {}).value || '';
      runAction('admin.profile_save', {
        admin_btc_address: btc,
        admin_ltc_address: ltc,
        admin_bch_address: bch,
        admin_eth_address: eth,
        admin_usdt_trc20_address: usdt
      });
    };

    BP.createCompany = function (form) {
      const companyName = (form.querySelector('[name="company_name"]') || {}).value || '';
      const email = (form.querySelector('[name="email"]') || {}).value || '';
      const cutPercent = (form.querySelector('[name="parent_cut_percent"]') || {}).value || '0.00';
      const cutMode = (form.querySelector('[name="parent_cut_mode"]') || {}).value || 'balance_credit';
      runAction('company.create', {
        company_name: companyName,
        email: email,
        parent_cut_percent: cutPercent,
        parent_cut_mode: cutMode
      }, function (res) {
        if (res && res.ok) {
          closeModals();
          window.location.href = res.redirect || url('onboarding');
        }
      });
    };

    BP.updateCompany = function (form) {
      const companyId = (form.querySelector('[name="company_id"]') || {}).value || 0;
      const companyName = (form.querySelector('[name="company_name"]') || {}).value || '';
      const cutPercent = (form.querySelector('[name="parent_cut_percent"]') || {}).value || '0.00';
      const cutMode = (form.querySelector('[name="parent_cut_mode"]') || {}).value || 'balance_credit';
      runAction('company.update', {
        company_id: companyId,
        company_name: companyName,
        parent_cut_percent: cutPercent,
        parent_cut_mode: cutMode
      }, function (res) {
        if (res && res.ok) {
          closeModals();
          window.location.reload();
        }
      });
    };

    BP.openEditCompanyModal = function (companyData) {
      if (!companyData) return;
      const modal = document.getElementById('bp-modal-edit-company');
      const idInput = document.getElementById('bp-edit-company-id');
      const nameInput = document.getElementById('bp-edit-company-name');
      const cutInput = document.getElementById('bp-edit-company-cut');
      const modeInput = document.getElementById('bp-edit-company-mode');

      if (idInput) idInput.value = companyData.id;
      if (nameInput) nameInput.value = companyData.company_name || companyData.name || '';
      if (cutInput) cutInput.value = companyData.parent_cut_percent || '0.00';
      if (modeInput) modeInput.value = companyData.parent_cut_mode || 'balance_credit';

      if (modal) modal.classList.remove('bp-hidden');
    };

    function closeModals() {
      document.querySelectorAll('.bp-backdrop').forEach(function (b) { b.classList.add('bp-hidden'); });
    }

    let activeKycCompany = null;
    let modalCameraStream = null;
    let modalSelfieBlob = null;
    let modalPreviewUrl = null;

    BP.openCompanyKycModal = function (companyData) {
      if (!companyData) return;
      activeKycCompany = companyData;
      const modal = document.getElementById('bp-modal-company-kyc');
      const nameEl = document.getElementById('bp-kyc-modal-company-name');
      const masterApprovedSec = document.getElementById('bp-kyc-master-approved-section');
      const masterUnapprovedSec = document.getElementById('bp-kyc-master-unapproved-section');
      const inlineFormWrap = document.getElementById('bp-master-kyc-inline-wrap');

      if (nameEl) {
        nameEl.textContent = companyData.company_name || companyData.name || 'Sub-Account';
      }

      // Hide inline form when modal opens
      if (inlineFormWrap) {
        inlineFormWrap.classList.add('bp-hidden');
      }

      // Check Master KYC status from multiple robust sources:
      // 1. companyData.master_kyc
      // 2. state.companies.master_account
      // 3. window.BP_SPA_STATE.companies.master_account
      const masterAcc = (companyData && companyData.master_kyc) ||
                        (state && state.companies && state.companies.master_account) ||
                        (window.BP_SPA_STATE && window.BP_SPA_STATE.companies && window.BP_SPA_STATE.companies.master_account) ||
                        {};

      const masterStatus = masterAcc.status || masterAcc.kyc_status || (masterAcc.summary && masterAcc.summary.status) || '';
      const hasMasterKyc = Boolean(
        masterAcc.approved === true ||
        masterAcc.kyc_approved === true ||
        masterStatus === 'approved' ||
        (companyData.master_kyc && (companyData.master_kyc.approved || companyData.master_kyc.status === 'approved'))
      );

      if (masterApprovedSec) {
        masterApprovedSec.classList.toggle('bp-hidden', !hasMasterKyc);
      }
      if (masterUnapprovedSec) {
        masterUnapprovedSec.classList.toggle('bp-hidden', hasMasterKyc);
      }

      // Populate camera nonce if not already populated
      const nonceInput = document.getElementById('bp-modal-camera-nonce');
      if (nonceInput && !nonceInput.value) {
        apiGet('api/kyc/camera-nonce').then(function (res) {
          if (res && res.camera_nonce) nonceInput.value = res.camera_nonce;
        }).catch(function () {});
      }

      if (modal) modal.classList.remove('bp-hidden');
    };

    BP.toggleMasterKycInlineForm = function () {
      const wrap = document.getElementById('bp-master-kyc-inline-wrap');
      if (!wrap) return;
      wrap.classList.toggle('bp-hidden');
      if (!wrap.classList.contains('bp-hidden')) {
        const nonceInput = document.getElementById('bp-modal-camera-nonce');
        if (nonceInput && !nonceInput.value) {
          apiGet('api/kyc/camera-nonce').then(function (res) {
            if (res && res.camera_nonce) nonceInput.value = res.camera_nonce;
          }).catch(function () {});
        }
      }
    };

    BP.goToMasterOnboarding = function () {
      window.location.href = url('dashboard?switch_company=0&goto=onboarding');
    };

    BP.syncModalKycEntity = function (select) {
      const isBusiness = select && select.value === 'business';
      const bizBox = document.getElementById('bp-modal-kyc-business-fields');
      if (bizBox) {
        bizBox.classList.toggle('bp-hidden', !isBusiness);
      }
      const form = document.getElementById('bp-modal-master-kyc-form');
      if (form) {
        const reg = form.querySelector('[name=registration_number]');
        const doc = form.querySelector('[name=business_document]');
        if (reg) reg.required = isBusiness;
        if (doc) doc.required = isBusiness;
      }
    };

    function stopModalCamera() {
      if (modalCameraStream) {
        modalCameraStream.getTracks().forEach(function (t) { t.stop(); });
        modalCameraStream = null;
      }
      const video = document.getElementById('bp-modal-cam-video');
      if (video) {
        video.srcObject = null;
        video.classList.add('bp-hidden');
      }
      const snapBtn = document.getElementById('bp-modal-cam-snap');
      if (snapBtn) snapBtn.disabled = true;
      const toggleBtn = document.getElementById('bp-modal-cam-toggle');
      if (toggleBtn) toggleBtn.textContent = 'Turn On Camera';
    }

    BP.toggleModalCamera = async function () {
      const video = document.getElementById('bp-modal-cam-video');
      const snapBtn = document.getElementById('bp-modal-cam-snap');
      const toggleBtn = document.getElementById('bp-modal-cam-toggle');
      const statusEl = document.getElementById('bp-modal-cam-status');

      if (modalCameraStream) {
        stopModalCamera();
        return;
      }

      if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        if (statusEl) statusEl.textContent = 'Camera capture requires HTTPS and device permission.';
        toast('Camera capture requires HTTPS and a supported browser.', 'error');
        return;
      }

      try {
        modalCameraStream = await navigator.mediaDevices.getUserMedia({
          audio: false,
          video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } }
        });
        if (video) {
          video.srcObject = modalCameraStream;
          await video.play();
          video.classList.remove('bp-hidden');
        }
        if (snapBtn) snapBtn.disabled = false;
        if (toggleBtn) toggleBtn.textContent = 'Turn Off Camera';
        if (statusEl) statusEl.textContent = 'Look at the camera and tap Take Snapshot.';
      } catch (_) {
        stopModalCamera();
        if (statusEl) statusEl.textContent = 'Camera permission denied or camera unavailable.';
        toast('Camera access denied or unavailable.', 'error');
      }
    };

    BP.takeModalSelfieSnapshot = function () {
      const video = document.getElementById('bp-modal-cam-video');
      const preview = document.getElementById('bp-modal-cam-preview');
      const previewWrap = document.getElementById('bp-modal-cam-preview-wrap');
      const statusEl = document.getElementById('bp-modal-cam-status');
      if (!modalCameraStream || !video || !video.videoWidth || !video.videoHeight) return;

      const canvas = document.createElement('canvas');
      const ratio = Math.min(1, 1280 / video.videoWidth);
      canvas.width = Math.round(video.videoWidth * ratio);
      canvas.height = Math.round(video.videoHeight * ratio);
      canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);

      canvas.toBlob(function (blob) {
        if (!blob) {
          toast('Could not capture selfie. Try again.', 'error');
          return;
        }
        modalSelfieBlob = blob;
        if (modalPreviewUrl) URL.revokeObjectURL(modalPreviewUrl);
        modalPreviewUrl = URL.createObjectURL(blob);
        if (preview) {
          preview.src = modalPreviewUrl;
        }
        if (previewWrap) {
          previewWrap.classList.remove('bp-hidden');
        }
        if (statusEl) statusEl.textContent = 'Fresh selfie captured. You can retake it if needed.';
        stopModalCamera();
      }, 'image/jpeg', 0.88);
    };

    BP.submitModalMasterKyc = async function (form) {
      if (!modalSelfieBlob) {
        toast('Please turn on the camera and take a selfie snapshot first.', 'error');
        return;
      }
      const idInput = form.querySelector('[name=identity_document]');
      const idFile = idInput && idInput.files && idInput.files[0];
      if (!idFile) {
        toast('Please select your government ID document.', 'error');
        return;
      }
      if (idFile.size > 5242880 || modalSelfieBlob.size > 5242880) {
        toast('Each document must be under 5 MB.', 'error');
        return;
      }

      const nonceInput = document.getElementById('bp-modal-camera-nonce');
      if (!nonceInput || !nonceInput.value) {
        try {
          const nRes = await apiGet('api/kyc/camera-nonce');
          if (nRes && nRes.camera_nonce && nonceInput) nonceInput.value = nRes.camera_nonce;
        } catch (_) {}
      }

      const submitBtn = document.getElementById('bp-btn-modal-submit-master-kyc');
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Uploading & Scanning...';
      }

      const body = new FormData(form);
      body.set('selfie', modalSelfieBlob, 'camera-selfie.jpg');

      async function postKyc() {
        const response = await fetch(url('api/kyc/submit'), {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Accept': 'application/json', 'X-CSRF-Token': CSRF },
          body: body
        });
        return response.json();
      }

      try {
        let res = await postKyc();
        if (res.security_required) {
          const authMethod = (state.security && state.security.method) || 'email';
          if (await promptSecurity(authMethod)) {
            res = await postKyc();
          }
        }
        if (res && res.ok) {
          toast('Primary Master Account KYC submitted successfully! Awaiting review.', 'success');
          closeModals();
          setTimeout(function () {
            window.location.reload();
          }, 1000);
        } else {
          toast(res.error || 'Failed to submit master KYC.', 'error');
        }
      } catch (_) {
        toast('Unable to submit KYC. Please check your connection and retry.', 'error');
      } finally {
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.textContent = 'Submit Master Account Identity for Review';
        }
      }
    };

    BP.submitCompanyKycChoice = function (choice) {
      if (!activeKycCompany) return;
      if (choice === 'separate') {
        window.location.href = url('dashboard?switch_company=' + encodeURIComponent(activeKycCompany.id));
        return;
      }
      if (choice === 'primary') {
        const btn = document.getElementById('bp-btn-verify-master');
        if (btn) {
          btn.disabled = true;
          btn.textContent = 'Verifying with Master KYC...';
        }
        runAction('company.verify_with_primary', {
          company_id: activeKycCompany.id
        }, function (res) {
          if (res && res.ok) {
            toast(res.message || 'Sub-company successfully verified with Primary KYC!', 'success');
            closeModals();
            setTimeout(function () {
              window.location.reload();
            }, 800);
          } else {
            if (btn) {
              btn.disabled = false;
              btn.textContent = 'Verify Instantly with Master KYC';
            }
          }
        });
      }
    };

    let activeTerminateCompany = null;

    BP.openTerminateCompanyModal = function (companyData) {
      if (!companyData) return;
      activeTerminateCompany = companyData;
      const modal = document.getElementById('bp-modal-terminate-company');
      const nameEl = document.getElementById('bp-term-company-name');
      const idInput = document.getElementById('bp-term-company-id');
      const confirmInput = document.getElementById('bp-term-confirm-text');
      const pinInput = document.getElementById('bp-term-security-pin');

      if (nameEl) {
        nameEl.textContent = companyData.company_name || companyData.name || 'Sub-Account';
      }
      if (idInput) {
        idInput.value = companyData.id;
      }
      if (confirmInput) {
        confirmInput.value = '';
      }
      if (pinInput) {
        pinInput.value = '';
      }

      if (modal) modal.classList.remove('bp-hidden');
    };

    BP.terminateCompany = function (form) {
      const companyId = (form.querySelector('[name="company_id"]') || {}).value || (activeTerminateCompany && activeTerminateCompany.id);
      const confirmText = ((document.getElementById('bp-term-confirm-text') || {}).value || '').trim();
      const pin = ((form.querySelector('[name="security_pin"]') || {}).value || '').trim();

      if (confirmText !== 'TERMINATE') {
        toast('Type TERMINATE in all caps to confirm sub-account termination.', 'error');
        const confirmInput = document.getElementById('bp-term-confirm-text');
        if (confirmInput) confirmInput.focus();
        return;
      }

      if (!pin) {
        toast('Security PIN is required to authorize termination.', 'error');
        const pinInput = document.getElementById('bp-term-security-pin');
        if (pinInput) pinInput.focus();
        return;
      }

      const submitBtn = document.getElementById('bp-btn-confirm-terminate');
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Terminating...';
      }

      runAction('company.terminate', {
        company_id: companyId,
        confirm_terminate: confirmText,
        security_pin: pin
      }, function (res) {
        if (res && res.ok) {
          toast(res.message || 'Sub-account permanently terminated.', 'success');
          closeModals();
          setTimeout(function () {
            window.location.reload();
          }, 800);
        } else {
          if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.textContent = 'Permanently Terminate Company';
          }
        }
      });
    };

    BP.switchCompany = function (companyId) {
      window.location.href = url('dashboard?switch_company=' + encodeURIComponent(companyId));
    };

    BP.toggleCompanyDropdown = function () {
      const menu = document.getElementById('bp-company-dropdown-menu');
      if (menu) menu.classList.toggle('bp-hidden');
    };

    /* ─────────────── Multi-Factor Security Policy & Granular Toggles ─────────────── */
    let currentPolicyScope = 'admin';
    let currentPolicyMerchantId = null;

    BP.switchPolicyScope = function (scope) {
      currentPolicyScope = scope;
      document.querySelectorAll('.bp-policy-tab').forEach(function (tab) {
        tab.classList.toggle('active', tab.getAttribute('data-policy-scope') === scope);
        tab.classList.toggle('bp-btn-ghost', tab.getAttribute('data-policy-scope') !== scope);
      });
      const wrap = document.getElementById('bp-policy-merchant-select-wrap');
      if (wrap) {
        wrap.classList.toggle('bp-hidden', scope !== 'merchant');
      }
      BP.renderPolicyControls();
    };

    BP.onMerchantPolicySelect = async function (merchantId) {
      currentPolicyMerchantId = merchantId ? Number(merchantId) : null;
      if (!currentPolicyMerchantId) {
        BP.renderPolicyControls();
        return;
      }
      const res = await apiPost('api/spa', {
        action: 'admin.security_policies_get',
        merchant_id: currentPolicyMerchantId
      });
      if (res && res.policies) {
        if (!state.admin) state.admin = {};
        state.admin.security_policies = res.policies;
        BP.renderPolicyControls();
      }
    };

    BP.renderPolicyControls = function () {
      const grid = document.getElementById('bp-policy-controls-grid');
      if (!grid) return;
      const polData = (state.admin && state.admin.security_policies) || (window.BP_SPA_STATE && window.BP_SPA_STATE.admin && window.BP_SPA_STATE.admin.security_policies) || {};

      let policiesMap = {};
      let scopeLabel = 'Super Admin Account';
      if (currentPolicyScope === 'admin') {
        policiesMap = polData.admin || {};
        scopeLabel = 'Super Admin Account';
      } else if (currentPolicyScope === 'all_merchants') {
        policiesMap = polData.all_merchants || {};
        scopeLabel = 'All Merchants (Global)';
      } else if (currentPolicyScope === 'merchant') {
        if (!currentPolicyMerchantId) {
          grid.innerHTML = '<div class="bp-card-compact" style="grid-column:span 2;text-align:center;padding:24px;color:var(--bp-muted);">Please select a merchant from the dropdown above to view or override their individual security controls.</div>';
          return;
        }
        policiesMap = polData.merchant || {};
        const sel = document.getElementById('bp-policy-merchant-select');
        scopeLabel = sel && sel.selectedOptions[0] ? sel.selectedOptions[0].text : 'Selected Merchant';
      }

      const featureDescs = {
        sec_pin: 'Requires the 6–12 digit security PIN for sign-in and protected operations.',
        sec_email_otp: 'Sends a 6-digit one-time code to verified account email for authentication.',
        sec_google_auth: 'Validates real-time 30-second rotating code from Google Authenticator (TOTP).',
        sec_confirm_link: 'Requires one-click cryptographic email link confirmation for sensitive security updates.'
      };

      const featureIcons = {
        sec_pin: '🔑',
        sec_email_otp: '✉️',
        sec_google_auth: '📱',
        sec_confirm_link: '🔗'
      };

      let html = '';
      const featKeys = ['sec_pin', 'sec_email_otp', 'sec_google_auth', 'sec_confirm_link'];
      featKeys.forEach(function (k) {
        const item = policiesMap[k] || { key: k, label: k, enabled: true };
        const isEnabled = Boolean(item.enabled);
        const icon = featureIcons[k] || '🛡️';
        const desc = featureDescs[k] || '';
        const isOverride = Boolean(item.is_override);

        html += '<div class="bp-card" style="border:1px solid ' + (isEnabled ? 'rgba(16,185,129,0.35)' : 'rgba(239,68,68,0.35)') + ';background:var(--bp-card);display:flex;flex-direction:column;justify-content:space-between;margin-bottom:0;">' +
          '<div>' +
            '<div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:8px;">' +
              '<div style="display:flex;align-items:center;gap:10px;">' +
                '<div style="font-size:20px;width:34px;height:34px;border-radius:8px;background:' + (isEnabled ? 'rgba(16,185,129,0.1)' : 'rgba(239,68,68,0.1)') + ';display:flex;align-items:center;justify-content:center;">' +
                  icon +
                '</div>' +
                '<div>' +
                  '<h3 style="margin:0;font-size:15px;color:#fff;">' + esc(item.label) + '</h3>' +
                  (isOverride ? '<span class="bp-badge bp-badge-info" style="font-size:10px;padding:1px 5px;margin-top:2px;">Custom Override</span>' : '') +
                '</div>' +
              '</div>' +
              '<span class="bp-badge ' + (isEnabled ? 'bp-badge-success' : 'bp-badge-danger') + '" style="font-size:11px;padding:3px 8px;">' +
                (isEnabled ? 'ACTIVE (ON)' : 'DISABLED (OFF)') +
              '</span>' +
            '</div>' +
            '<p class="bp-subtle" style="font-size:12px;margin:0 0 12px;line-height:1.5;">' + esc(desc) + '</p>' +
          '</div>' +
          '<div style="display:flex;justify-content:flex-end;border-top:1px solid var(--bp-border);padding-top:10px;margin-top:6px;">' +
            (isEnabled
              ? '<button type="button" class="bp-btn bp-btn-danger bp-btn-sm" onclick="BP.openToggleModal(\'' + k + '\', \'turn_off\', \'' + currentPolicyScope + '\', ' + (currentPolicyMerchantId || 'null') + ', \'' + esc(item.label) + '\', \'' + esc(scopeLabel) + '\');">' +
                  'Turn OFF' +
                '</button>'
              : '<button type="button" class="bp-btn bp-btn-primary bp-btn-sm" onclick="BP.openToggleModal(\'' + k + '\', \'turn_on\', \'' + currentPolicyScope + '\', ' + (currentPolicyMerchantId || 'null') + ', \'' + esc(item.label) + '\', \'' + esc(scopeLabel) + '\');">' +
                  'Turn ON' +
                '</button>'
            ) +
          '</div>' +
        '</div>';
      });

      grid.innerHTML = html;

      // Render pending requests
      const pendWrap = document.getElementById('bp-policy-pending-wrap');
      const pendTbody = document.getElementById('bp-policy-pending-tbody');
      const pendList = polData.pending_requests || [];
      if (pendWrap && pendTbody) {
        if (pendList.length === 0) {
          pendWrap.classList.add('bp-hidden');
        } else {
          pendWrap.classList.remove('bp-hidden');
          let pHtml = '';
          pendList.forEach(function (r) {
            const fName = (polData.features && polData.features[r.feature]) || r.feature;
            const actLabel = r.action_type === 'turn_on' ? '<span style="color:#10b981;font-weight:600;">Enable (ON)</span>' : '<span style="color:#ef4444;font-weight:600;">Disable (OFF)</span>';
            const scopeTxt = r.target_scope === 'admin' ? 'Admin' : (r.target_scope === 'all_merchants' ? 'All Merchants' : (r.target_merchant_name ? ('Merchant: ' + r.target_merchant_name) : ('Merchant #' + r.target_user_id)));
            pHtml += '<tr>' +
              '<td><strong>' + esc(fName) + '</strong></td>' +
              '<td>' + esc(scopeTxt) + '</td>' +
              '<td>' + actLabel + '</td>' +
              '<td class="bp-mono" style="font-size:11px;">' + esc(r.token.substring(0, 12)) + '…</td>' +
              '<td class="bp-subtle">' + esc(r.expires_at) + '</td>' +
              '<td><a href="' + url('security/confirm-toggle?token=' + encodeURIComponent(r.token)) + '" class="bp-btn bp-btn-primary bp-btn-sm" style="font-size:11px;padding:2px 8px;">Confirm Now</a></td>' +
            '</tr>';
          });
          pendTbody.innerHTML = pHtml;
        }
      }
    };

    BP.openToggleModal = function (feature, actionType, scope, targetUserId, featureTitle, targetDesc) {
      if (actionType === 'turn_on') {
        const m = document.getElementById('bp-modal-sec-turn-on');
        document.getElementById('bp-toggle-on-scope').value = scope;
        document.getElementById('bp-toggle-on-uid').value = targetUserId || '';
        document.getElementById('bp-toggle-on-feat-key').value = feature;
        document.getElementById('bp-toggle-on-target').textContent = targetDesc || scope;
        document.getElementById('bp-toggle-on-feature').textContent = featureTitle || feature;
        document.getElementById('bp-toggle-on-pin').value = '';
        if (m) m.classList.remove('bp-hidden');
      } else {
        const m = document.getElementById('bp-modal-sec-turn-off');
        document.getElementById('bp-toggle-off-scope').value = scope;
        document.getElementById('bp-toggle-off-uid').value = targetUserId || '';
        document.getElementById('bp-toggle-off-feat-key').value = feature;
        document.getElementById('bp-toggle-off-target').textContent = targetDesc || scope;
        document.getElementById('bp-toggle-off-feature').textContent = featureTitle || feature;
        document.getElementById('bp-toggle-off-pin').value = '';
        document.getElementById('bp-toggle-off-otp').value = '';
        document.getElementById('bp-toggle-off-ga').value = '';
        const notice = document.getElementById('bp-toggle-off-otp-notice');
        if (notice) notice.classList.remove('bp-hidden');
        if (m) m.classList.remove('bp-hidden');
        BP.sendToggleOtp();
      }
    };

    BP.sendToggleOtp = async function () {
      const btn = document.getElementById('bp-btn-send-toggle-otp');
      if (btn) {
        btn.disabled = true;
        btn.textContent = 'Sending...';
      }
      try {
        const res = await apiPost('api/spa', { action: 'admin.security_policy_otp' });
        if (res && res.ok) {
          toast('Email OTP code sent to administrator email! Please check your email.');
          const notice = document.getElementById('bp-toggle-off-otp-notice');
          if (notice) notice.classList.remove('bp-hidden');
        } else {
          toast((res && res.error) || 'Failed to send OTP code.', 'error');
        }
      } catch (_) {
        toast('Network error sending OTP code.', 'error');
      }
      if (btn) {
        btn.disabled = false;
        btn.textContent = 'Resend OTP';
      }
    };

    BP.submitToggleTurnOn = async function (form) {
      const payload = {
        action: 'admin.security_policy_toggle',
        target_scope: form.elements.target_scope.value,
        target_user_id: form.elements.target_user_id.value,
        feature: form.elements.feature.value,
        action_type: 'turn_on',
        security_pin: form.elements.security_pin.value
      };
      const res = await runAction('admin.security_policy_toggle', payload, function (data) {
        document.getElementById('bp-modal-sec-turn-on').classList.add('bp-hidden');
        if (data && data.message) toast(data.message, 'info');
      });
      if (res && res.ok) {
        document.getElementById('bp-modal-sec-turn-on').classList.add('bp-hidden');
        if (res.message) toast(res.message, 'info');
        BP.renderPolicyControls();
      }
    };

    BP.submitToggleTurnOff = async function (form) {
      const payload = {
        action: 'admin.security_policy_toggle',
        target_scope: form.elements.target_scope.value,
        target_user_id: form.elements.target_user_id.value,
        feature: form.elements.feature.value,
        action_type: 'turn_off',
        security_pin: form.elements.security_pin.value,
        email_otp: form.elements.email_otp.value,
        google_auth: form.elements.google_auth.value
      };
      const res = await runAction('admin.security_policy_toggle', payload, function (data) {
        document.getElementById('bp-modal-sec-turn-off').classList.add('bp-hidden');
        if (data && data.message) toast(data.message, 'info');
      });
      if (res && res.ok) {
        document.getElementById('bp-modal-sec-turn-off').classList.add('bp-hidden');
        if (res.message) toast(res.message, 'info');
        BP.renderPolicyControls();
      }
    };

    /* ─────────────── Command Palette (Ctrl+K / Cmd+K) ─────────────── */
    const cmdBackdrop = document.getElementById('bp-cmd-palette');
    const cmdInput = document.getElementById('bp-cmd-input');
    const cmdList = document.getElementById('bp-cmd-list');

    function getCommands() {
      const baseCmds = [
        { label: 'Create New Invoice', hint: 'Action', run: function () { document.getElementById('bp-modal-new-invoice').classList.remove('bp-hidden'); } },
        { label: 'Connect Wallet (xPub / Address)', hint: 'Action', run: function () { document.getElementById('bp-modal-add-wallet').classList.remove('bp-hidden'); } },
        { label: 'Open API Documentation', hint: 'Docs', run: function () { window.location.href = url('api-docs'); } },
        { label: 'View Pricing & Fees', hint: 'Guide', run: function () { window.location.href = url('pricing'); } },
        { label: 'Go to Overview', hint: 'Tab', run: function () { setTab('overview'); } },
        { label: 'Go to Invoices', hint: 'Tab', run: function () { setTab('invoices'); } },
        { label: 'Go to Wallets (xPub)', hint: 'Tab', run: function () { setTab('wallets'); } },
        { label: 'Go to Payment Links', hint: 'Tab', run: function () { setTab('links'); } },
        { label: 'Top Up Prefund Credit (Payhub / Crypto)', hint: 'Tab', run: function () { setTab('prefund'); } },
        { label: 'View Transaction History & Ledger', hint: 'Tab', run: function () { setTab('transactions'); } },
        { label: 'API Keys & Webhooks', hint: 'Tab', run: function () { setTab('api'); } },
        { label: 'Go to Companies & Branches', hint: 'Tab', run: function () { setTab('companies'); } },
        { label: 'Reveal Live Merchant API Key', hint: 'Secure', run: function () { setTab('api'); runAction('profile.credentials', {}, showCredentials); } },
        { label: 'Account & Alert Settings', hint: 'Tab', run: function () { setTab('settings'); } }
      ];
      if (state.admin) {
        baseCmds.push(
          { label: 'Admin: Merchants & Balances', hint: 'Admin', run: function () { setTab('admin_merchants'); } },
          { label: 'Admin: Platform Transaction History & Ledger', hint: 'Admin', run: function () { setTab('admin_transactions'); } },
          { label: 'Admin: Security Logs & Brute-Force (cPHulk)', hint: 'Admin', run: function () { setTab('admin_security'); } },
          { label: 'Admin: Country Firewall (Live Search)', hint: 'Admin', run: function () { setTab('admin_countries'); } },
          { label: 'Admin: Gateway, Payhub & Live Node Settings', hint: 'Admin', run: function () { setTab('admin_platform'); } },
          { label: 'Admin: Dedicated Profile & Brand Logo', hint: 'Admin', run: function () { setTab('admin_profile'); } }
        );
      }
      (state.invoices || []).slice(0, 15).forEach(function (inv) {
        baseCmds.push({
          label: 'Invoice ' + inv.invoice_id + ' ($' + inv.fiat_amount + ' · ' + inv.currency + ')',
          hint: inv.status,
          run: function () { window.location.href = inv.checkout_path; }
        });
      });
      return baseCmds;
    }

    function openCmdPalette() {
      if (!cmdBackdrop || !cmdInput) return;
      cmdBackdrop.classList.remove('bp-hidden');
      cmdInput.value = '';
      renderCmdItems('');
      setTimeout(function () { cmdInput.focus(); }, 20);
    }

    function renderCmdItems(q) {
      if (!cmdList) return;
      const query = q.toLowerCase().trim();
      const items = getCommands().filter(function (c) {
        return !query || c.label.toLowerCase().indexOf(query) !== -1 || c.hint.toLowerCase().indexOf(query) !== -1;
      }).slice(0, 10);

      cmdList.innerHTML = items.length === 0
        ? '<div class="bp-muted" style="padding:16px;">No matching commands or invoices.</div>'
        : items.map(function (c, idx) {
          return '<button type="button" class="bp-cmd-item' + (idx === 0 ? ' selected' : '') + '" data-cmd-idx="' + idx + '">' +
            '<span>' + esc(c.label) + '</span><span class="bp-kbd">' + esc(c.hint) + '</span></button>';
        }).join('');

      cmdList.querySelectorAll('[data-cmd-idx]').forEach(function (btn) {
        btn.addEventListener('click', function () {
          const item = items[Number(btn.getAttribute('data-cmd-idx'))];
          cmdBackdrop.classList.add('bp-hidden');
          if (item) item.run();
        });
      });

      cmdInput.onkeydown = function (ev) {
        if (ev.key === 'Enter' && items[0]) {
          ev.preventDefault();
          cmdBackdrop.classList.add('bp-hidden');
          items[0].run();
        } else if (ev.key === 'Escape') {
          cmdBackdrop.classList.add('bp-hidden');
        }
      };
    }

    if (cmdInput) {
      cmdInput.addEventListener('input', function () {
        renderCmdItems(cmdInput.value || '');
      });
    }

    document.addEventListener('keydown', function (ev) {
      if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 'k') {
        ev.preventDefault();
        openCmdPalette();
      } else if (ev.key === 'Escape') {
        document.querySelectorAll('.bp-backdrop').forEach(function (b) { b.classList.add('bp-hidden'); });
        closeDrawer();
      }
    });

    document.querySelectorAll('[data-open-cmd]').forEach(function (btn) {
      btn.addEventListener('click', openCmdPalette);
    });

    renderAll();
    setTab(activeTab);

    let isAutoRefreshing = false;
    setInterval(async function () {
      const hasPending = (state.invoices || []).some(function (i) {
        return i.status === 'pending' || i.status === 'detected';
      });
      if (hasPending && !document.hidden && !isAutoRefreshing) {
        isAutoRefreshing = true;
        try {
          await runAction('refresh', {});
        } finally {
          isAutoRefreshing = false;
        }
      }
    }, 10000);
  }

  /* ─────────────────────────── Responsive Mobile Navigation Menu ─────────────────────────── */
  const initMobileMenu = function () {
    const toggleBtns = document.querySelectorAll('.bp-mobile-menu-toggle');
    const panels = document.querySelectorAll('.bp-mobile-nav-panel');
    if (!toggleBtns.length) return;

    toggleBtns.forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        const header = btn.closest('.bp-topbar');
        const panel = header ? header.querySelector('.bp-mobile-nav-panel') : document.querySelector('.bp-mobile-nav-panel');
        if (!panel) return;

        const isHidden = panel.classList.contains('bp-hidden');
        if (isHidden) {
          panel.classList.remove('bp-hidden');
          panel.setAttribute('aria-hidden', 'false');
          btn.setAttribute('aria-expanded', 'true');
          const ham = btn.querySelector('.bp-hamburger-icon');
          const cls = btn.querySelector('.bp-close-icon');
          if (ham) ham.classList.add('bp-hidden');
          if (cls) cls.classList.remove('bp-hidden');
        } else {
          panel.classList.add('bp-hidden');
          panel.setAttribute('aria-hidden', 'true');
          btn.setAttribute('aria-expanded', 'false');
          const ham = btn.querySelector('.bp-hamburger-icon');
          const cls = btn.querySelector('.bp-close-icon');
          if (ham) ham.classList.remove('bp-hidden');
          if (cls) cls.classList.add('bp-hidden');
        }
      });
    });

    document.addEventListener('click', function (e) {
      panels.forEach(function (panel) {
        if (!panel.classList.contains('bp-hidden') && !panel.contains(e.target)) {
          panel.classList.add('bp-hidden');
          panel.setAttribute('aria-hidden', 'true');
          toggleBtns.forEach(function (btn) {
            btn.setAttribute('aria-expanded', 'false');
            const ham = btn.querySelector('.bp-hamburger-icon');
            const cls = btn.querySelector('.bp-close-icon');
            if (ham) ham.classList.remove('bp-hidden');
            if (cls) cls.classList.add('bp-hidden');
          });
        }
      });
    });

    document.querySelectorAll('.bp-mobile-nav-link').forEach(function (link) {
      link.addEventListener('click', function () {
        panels.forEach(function (panel) {
          panel.classList.add('bp-hidden');
          panel.setAttribute('aria-hidden', 'true');
        });
        toggleBtns.forEach(function (btn) {
          btn.setAttribute('aria-expanded', 'false');
          const ham = btn.querySelector('.bp-hamburger-icon');
          const cls = btn.querySelector('.bp-close-icon');
          if (ham) ham.classList.remove('bp-hidden');
          if (cls) cls.classList.add('bp-hidden');
        });
      });
    });

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        panels.forEach(function (panel) {
          if (!panel.classList.contains('bp-hidden')) {
            panel.classList.add('bp-hidden');
            panel.setAttribute('aria-hidden', 'true');
          }
        });
        toggleBtns.forEach(function (btn) {
          btn.setAttribute('aria-expanded', 'false');
          const ham = btn.querySelector('.bp-hamburger-icon');
          const cls = btn.querySelector('.bp-close-icon');
          if (ham) ham.classList.remove('bp-hidden');
          if (cls) cls.classList.add('bp-hidden');
        });
      }
    });

    window.addEventListener('resize', function () {
      if (window.innerWidth > 768) {
        panels.forEach(function (panel) {
          panel.classList.add('bp-hidden');
          panel.setAttribute('aria-hidden', 'true');
        });
        toggleBtns.forEach(function (btn) {
          btn.setAttribute('aria-expanded', 'false');
          const ham = btn.querySelector('.bp-hamburger-icon');
          const cls = btn.querySelector('.bp-close-icon');
          if (ham) ham.classList.remove('bp-hidden');
          if (cls) cls.classList.add('bp-hidden');
        });
      }
    });
  };
  initMobileMenu();

  /* ─────────────────────────── 5. Register Lightweight PWA Service Worker ─────────────────────────── */
  if ('serviceWorker' in navigator && window.location.protocol === 'https:') {
    navigator.serviceWorker.register(url('sw.js')).catch(function () {});
  }
})();
