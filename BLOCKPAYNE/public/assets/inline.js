/**
 * BlockPayne Inline Checkout SDK (v1.0.0)
 * Non-custodial cryptocurrency checkout modal & embedded iframe widget for merchant websites.
 *
 * Zero dependencies. Works in all modern browsers.
 *
 * Usage:
 *   <script src="https://gateway.example.com/inline.js"></script>
 *
 * Server-side invoice flow (Recommended):
 *   const handler = BlockPayne.setup({
 *     invoice_id: 'bp_inv_xxxxxxxxxxxx',
 *     onSuccess: (invoice) => console.log('Payment confirmed', invoice),
 *     onDetected: (invoice) => console.log('Payment detected in mempool', invoice),
 *     onClose: () => console.log('Checkout closed')
 *   });
 *   handler.open();
 *
 * Direct client-side flow:
 *   BlockPayne.open({
 *     key: 'bp_live_xxxxxxxxxxxxxxxxxxxxxx',
 *     amount: 49.99,
 *     fiat_currency: 'USD',
 *     currency: 'AUTO',
 *     order_id: 'ORD-1001',
 *     title: 'Store Checkout #1001',
 *     buyer_email: 'buyer@example.com',
 *     onSuccess: (invoice) => alert('Payment confirmed!')
 *   });
 *
 * Declarative HTML button:
 *   <button data-blockpayne-checkout data-key="bp_live_..." data-amount="25.00" data-currency="USD">Pay with Crypto</button>
 */
(function (global) {
  'use strict';

  if (global.BlockPayne) {
    return; // Already initialized
  }

  // Determine gateway baseUrl automatically from currentScript or window.location
  function detectBaseUrl() {
    try {
      if (document.currentScript && document.currentScript.src) {
        const u = new URL(document.currentScript.src);
        return u.origin + u.pathname.replace(/\/(?:public\/assets\/)?inline\.js.*$/i, '');
      }
      const scripts = document.getElementsByTagName('script');
      for (let i = scripts.length - 1; i >= 0; i--) {
        const src = scripts[i].src || '';
        if (/inline\.js(\?.*)?$/i.test(src)) {
          const u = new URL(src);
          return u.origin + u.pathname.replace(/\/(?:public\/assets\/)?inline\.js.*$/i, '');
        }
      }
    } catch (_) {}
    return (global.location ? global.location.origin : '');
  }

  const DEFAULT_BASE_URL = detectBaseUrl();

  // Injected CSS styles for the modal overlay, iframe, animations and spinner
  const STYLES = `
    .bp-inline-backdrop {
      position: fixed;
      top: 0;
      left: 0;
      right: 0;
      bottom: 0;
      width: 100vw;
      height: 100vh;
      background: rgba(2, 6, 23, 0.78);
      -webkit-backdrop-filter: blur(8px);
      backdrop-filter: blur(8px);
      z-index: 2147483640;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 16px;
      box-sizing: border-box;
      opacity: 0;
      transition: opacity 0.22s cubic-bezier(0.16, 1, 0.3, 1);
      overflow-y: auto;
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
    }
    .bp-inline-backdrop.bp-inline-visible {
      opacity: 1;
    }
    .bp-inline-modal {
      position: relative;
      width: 100%;
      max-width: 480px;
      min-height: 580px;
      max-height: 94vh;
      background: #090d16;
      border: 1px solid rgba(255, 255, 255, 0.12);
      border-radius: 18px;
      box-shadow: 0 25px 60px -12px rgba(0, 0, 0, 0.85), 0 0 0 1px rgba(255, 255, 255, 0.04);
      display: flex;
      flex-direction: column;
      overflow: hidden;
      transform: scale(0.94) translateY(12px);
      transition: transform 0.24s cubic-bezier(0.16, 1, 0.3, 1);
      box-sizing: border-box;
    }
    .bp-inline-backdrop.bp-inline-visible .bp-inline-modal {
      transform: scale(1) translateY(0);
    }
    .bp-inline-close-btn {
      position: absolute;
      top: 12px;
      right: 12px;
      width: 32px;
      height: 32px;
      border-radius: 50%;
      background: rgba(255, 255, 255, 0.08);
      border: 1px solid rgba(255, 255, 255, 0.14);
      color: #94a3b8;
      font-size: 20px;
      font-weight: 300;
      line-height: 1;
      display: flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      z-index: 20;
      transition: all 0.18s ease;
      outline: none;
      padding: 0;
      user-select: none;
    }
    .bp-inline-close-btn:hover {
      background: rgba(239, 68, 68, 0.2);
      border-color: rgba(239, 68, 68, 0.35);
      color: #f87171;
      transform: scale(1.06);
    }
    .bp-inline-iframe {
      width: 100%;
      height: 100%;
      min-height: 580px;
      border: none;
      background: transparent;
      flex: 1;
      border-radius: 18px;
      display: block;
    }
    .bp-inline-loader {
      position: absolute;
      top: 0;
      left: 0;
      right: 0;
      bottom: 0;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      background: #090d16;
      color: #e2e8f0;
      z-index: 10;
      gap: 14px;
      transition: opacity 0.2s ease, visibility 0.2s ease;
    }
    .bp-inline-loader.bp-inline-hidden {
      opacity: 0;
      visibility: hidden;
      pointer-events: none;
    }
    .bp-inline-spinner {
      width: 38px;
      height: 38px;
      border: 3px solid rgba(16, 185, 129, 0.2);
      border-top-color: #10b981;
      border-radius: 50%;
      animation: bp-inline-spin 0.75s linear infinite;
    }
    @keyframes bp-inline-spin {
      to { transform: rotate(360deg); }
    }
    .bp-inline-error-box {
      padding: 24px;
      text-align: center;
      color: #fca5a5;
      font-size: 14px;
    }
    .bp-inline-error-title {
      font-weight: 700;
      color: #ef4444;
      margin-bottom: 6px;
      font-size: 16px;
    }
    .bp-inline-error-btn {
      margin-top: 14px;
      padding: 8px 18px;
      border-radius: 8px;
      border: 1px solid rgba(255, 255, 255, 0.15);
      background: rgba(255, 255, 255, 0.08);
      color: #fff;
      cursor: pointer;
      font-size: 13px;
    }
    .bp-inline-embedded-wrap {
      position: relative;
      width: 100%;
      min-height: 560px;
      border-radius: 14px;
      overflow: hidden;
      border: 1px solid rgba(255, 255, 255, 0.1);
      background: #090d16;
    }
    @media (max-width: 520px) {
      .bp-inline-backdrop {
        padding: 0;
      }
      .bp-inline-modal {
        max-width: 100vw;
        height: 100vh;
        max-height: 100vh;
        border-radius: 0;
        border: none;
      }
      .bp-inline-iframe {
        border-radius: 0;
        height: 100vh;
      }
    }
  `;

  function injectStyles() {
    if (document.getElementById('blockpayne-inline-css')) return;
    const styleEl = document.createElement('style');
    styleEl.id = 'blockpayne-inline-css';
    styleEl.type = 'text/css';
    styleEl.appendChild(document.createTextNode(STYLES));
    (document.head || document.documentElement).appendChild(styleEl);
  }

  // Active instances management
  let activeModal = null;
  let prevBodyOverflow = '';

  /**
   * BlockPayne Instance constructor
   */
  function BlockPayneInstance(options) {
    this.options = Object.assign({
      baseUrl: DEFAULT_BASE_URL,
      mode: 'modal', // 'modal' | 'inline'
      container: null,
      theme: 'dark',
      closeOnOverlayClick: true,
      autoCloseOnSuccess: false,
      autoCloseDelay: 2500,
      currency: 'AUTO',
      fiat_currency: 'USD',
      onSuccess: null,
      onDetected: null,
      onClose: null,
      onError: null,
      onLoad: null,
      onCoinSwitch: null,
    }, options || {});

    this.baseUrl = (this.options.baseUrl || DEFAULT_BASE_URL || '').replace(/\/+$/, '');
    this.invoice = null;
    this.isOpen = false;
    this.elements = {};
    this.boundMessageListener = null;
    this.boundKeydownListener = null;
  }

  /**
   * Open the checkout interface
   */
  BlockPayneInstance.prototype.open = function () {
    if (this.isOpen) return this;
    injectStyles();

    if (this.options.mode === 'inline' && this.options.container) {
      this._openEmbedded();
    } else {
      this._openModal();
    }

    this._bindEvents();
    this.isOpen = true;

    // Determine invoice URL
    if (this.options.invoice_id) {
      this._loadInvoice(this.options.invoice_id);
    } else if (this.options.key || this.options.apiKey) {
      this._createAndLoadInvoice();
    } else {
      this._showError('Configuration Error: either "invoice_id" or merchant "key" with "amount" must be provided.');
    }

    return this;
  };

  /**
   * Close checkout
   */
  BlockPayneInstance.prototype.close = function () {
    if (!this.isOpen) return;

    this._unbindEvents();

    if (this.elements.backdrop && this.elements.backdrop.parentNode) {
      this.elements.backdrop.classList.remove('bp-inline-visible');
      setTimeout(() => {
        if (this.elements.backdrop && this.elements.backdrop.parentNode) {
          this.elements.backdrop.parentNode.removeChild(this.elements.backdrop);
        }
      }, 250);
    }

    if (this.elements.embeddedWrap && this.elements.embeddedWrap.parentNode) {
      this.elements.embeddedWrap.parentNode.removeChild(this.elements.embeddedWrap);
    }

    if (document.body && prevBodyOverflow !== undefined) {
      document.body.style.overflow = prevBodyOverflow;
    }

    this.isOpen = false;
    activeModal = null;

    if (typeof this.options.onClose === 'function') {
      try { this.options.onClose(); } catch (e) { console.error('[BlockPayne] onClose error:', e); }
    }
  };

  /**
   * Get current invoice data
   */
  BlockPayneInstance.prototype.getInvoice = function () {
    return this.invoice;
  };

  /**
   * Render Modal DOM
   */
  BlockPayneInstance.prototype._openModal = function () {
    if (activeModal && activeModal !== this) {
      activeModal.close();
    }
    activeModal = this;

    if (document.body) {
      prevBodyOverflow = document.body.style.overflow;
      document.body.style.overflow = 'hidden';
    }

    const backdrop = document.createElement('div');
    backdrop.className = 'bp-inline-backdrop';
    backdrop.setAttribute('role', 'dialog');
    backdrop.setAttribute('aria-modal', 'true');
    backdrop.setAttribute('aria-label', 'Crypto Checkout');

    const modal = document.createElement('div');
    modal.className = 'bp-inline-modal';

    const closeBtn = document.createElement('button');
    closeBtn.className = 'bp-inline-close-btn';
    closeBtn.type = 'button';
    closeBtn.innerHTML = '&times;';
    closeBtn.setAttribute('title', 'Close Checkout');
    closeBtn.setAttribute('aria-label', 'Close');
    closeBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      this.close();
    });

    const loader = document.createElement('div');
    loader.className = 'bp-inline-loader';
    loader.innerHTML = '<div class="bp-inline-spinner"></div><div style="font-size:13px;font-weight:600;letter-spacing:-0.01em;">Securing crypto checkout...</div>';

    const iframe = document.createElement('iframe');
    iframe.className = 'bp-inline-iframe';
    iframe.setAttribute('title', 'BlockPayne Checkout');
    iframe.setAttribute('allow', 'payment; camera; clipboard-write');
    iframe.setAttribute('frameborder', '0');

    modal.appendChild(closeBtn);
    modal.appendChild(loader);
    modal.appendChild(iframe);
    backdrop.appendChild(modal);

    if (this.options.closeOnOverlayClick) {
      backdrop.addEventListener('click', (e) => {
        if (e.target === backdrop) {
          this.close();
        }
      });
    }

    document.body.appendChild(backdrop);
    // Trigger transition next frame
    requestAnimationFrame(() => {
      backdrop.classList.add('bp-inline-visible');
    });

    this.elements = { backdrop, modal, closeBtn, loader, iframe };
  };

  /**
   * Render Embedded DOM inside container
   */
  BlockPayneInstance.prototype._openEmbedded = function () {
    const containerEl = typeof this.options.container === 'string'
      ? document.querySelector(this.options.container)
      : this.options.container;

    if (!containerEl) {
      console.warn('[BlockPayne] Container element not found: ' + this.options.container);
      return this._openModal();
    }

    const embeddedWrap = document.createElement('div');
    embeddedWrap.className = 'bp-inline-embedded-wrap';

    const loader = document.createElement('div');
    loader.className = 'bp-inline-loader';
    loader.innerHTML = '<div class="bp-inline-spinner"></div><div style="font-size:13px;font-weight:600;">Securing crypto checkout...</div>';

    const iframe = document.createElement('iframe');
    iframe.className = 'bp-inline-iframe';
    iframe.setAttribute('title', 'BlockPayne Checkout');
    iframe.setAttribute('allow', 'payment; camera; clipboard-write');
    iframe.setAttribute('frameborder', '0');

    embeddedWrap.appendChild(loader);
    embeddedWrap.appendChild(iframe);
    containerEl.innerHTML = '';
    containerEl.appendChild(embeddedWrap);

    this.elements = { embeddedWrap, loader, iframe };
  };

  /**
   * Bind window postMessage and ESC listeners
   */
  BlockPayneInstance.prototype._bindEvents = function () {
    this.boundMessageListener = (e) => {
      this._handleMessage(e);
    };
    window.addEventListener('message', this.boundMessageListener, false);

    this.boundKeydownListener = (e) => {
      if (e.key === 'Escape' || e.keyCode === 27) {
        this.close();
      }
    };
    window.addEventListener('keydown', this.boundKeydownListener, false);
  };

  /**
   * Unbind window listeners
   */
  BlockPayneInstance.prototype._unbindEvents = function () {
    if (this.boundMessageListener) {
      window.removeEventListener('message', this.boundMessageListener, false);
      this.boundMessageListener = null;
    }
    if (this.boundKeydownListener) {
      window.removeEventListener('keydown', this.boundKeydownListener, false);
      this.boundKeydownListener = null;
    }
  };

  /**
   * Handle postMessage from checkout iframe
   */
  BlockPayneInstance.prototype._handleMessage = function (e) {
    const data = e.data;
    if (!data || typeof data !== 'object') return;

    const type = data.type || '';

    // Ignore messages not originating from BlockPayne
    if (!type.startsWith('blockpayne:')) return;

    if (type === 'blockpayne:ready') {
      if (this.elements.loader) {
        this.elements.loader.classList.add('bp-inline-hidden');
      }
      if (typeof this.options.onLoad === 'function') {
        try { this.options.onLoad(data); } catch (err) { console.error(err); }
      }
    } else if (type === 'blockpayne:detected') {
      this.invoice = data.invoice || data;
      if (typeof this.options.onDetected === 'function') {
        try { this.options.onDetected(this.invoice); } catch (err) { console.error(err); }
      }
    } else if (type === 'blockpayne:confirmed' || type === 'blockpayne:success') {
      this.invoice = data.invoice || data;
      if (typeof this.options.onSuccess === 'function') {
        try { this.options.onSuccess(this.invoice); } catch (err) { console.error(err); }
      }
      if (this.options.autoCloseOnSuccess) {
        setTimeout(() => this.close(), Number(this.options.autoCloseDelay) || 2500);
      }
    } else if (type === 'blockpayne:switch_coin') {
      if (typeof this.options.onCoinSwitch === 'function') {
        try { this.options.onCoinSwitch(data); } catch (err) { console.error(err); }
      }
    } else if (type === 'blockpayne:close') {
      this.close();
    } else if (type === 'blockpayne:resize' && data.height && this.elements.iframe) {
      this.elements.iframe.style.height = Math.max(500, parseInt(data.height, 10)) + 'px';
    }
  };

  /**
   * Load existing invoice by ID
   */
  BlockPayneInstance.prototype._loadInvoice = function (invoiceId) {
    const cleanId = encodeURIComponent(String(invoiceId).trim());
    const checkoutUrl = `${this.baseUrl}/pay/${cleanId}?inline=1`;
    if (this.elements.iframe) {
      this.elements.iframe.src = checkoutUrl;
    }
  };

  /**
   * Create invoice on-the-fly via REST API using client key & load it
   */
  BlockPayneInstance.prototype._createAndLoadInvoice = function () {
    const key = this.options.key || this.options.apiKey;
    const amount = this.options.amount || this.options.fiat_amount || 0;
    const fiatCurrency = (this.options.fiat_currency || this.options.currency_code || 'USD').toUpperCase();
    const coin = (this.options.currency || this.options.coin || 'AUTO').toUpperCase();

    const payload = {
      key: key,
      fiat_amount: Number(amount),
      fiat_currency: fiatCurrency,
      currency: coin,
      order_id: this.options.order_id || this.options.reference || '',
      title: this.options.title || 'Crypto Checkout',
      buyer_email: this.options.buyer_email || this.options.email || '',
      metadata: this.options.metadata || {},
      callback_url: this.options.callback_url || '',
      redirect_url: this.options.redirect_url || ''
    };

    const apiUrl = `${this.baseUrl}/api/v1/invoices`;

    fetch(apiUrl, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Authorization': 'Bearer ' + key,
        'X-API-Key': key
      },
      body: JSON.stringify(payload)
    })
    .then((res) => res.json())
    .then((res) => {
      if (res.ok && res.invoice_id) {
        this.invoice = res;
        this._loadInvoice(res.invoice_id);
      } else {
        const msg = res.error || 'Failed to initialize invoice.';
        this._showError(msg);
        if (typeof this.options.onError === 'function') {
          try { this.options.onError(res); } catch (e) { console.error(e); }
        }
      }
    })
    .catch((err) => {
      const msg = 'Network error connecting to payment gateway: ' + (err.message || err);
      this._showError(msg);
      if (typeof this.options.onError === 'function') {
        try { this.options.onError(err); } catch (e) { console.error(e); }
      }
    });
  };

  /**
   * Display inline error inside modal
   */
  BlockPayneInstance.prototype._showError = function (message) {
    if (this.elements.loader) {
      this.elements.loader.innerHTML = `
        <div class="bp-inline-error-box">
          <div class="bp-inline-error-title">Checkout Initialization Error</div>
          <p style="margin:0;line-height:1.5;">${escapeHtml(message)}</p>
          <button type="button" class="bp-inline-error-btn" onclick="BlockPayne.close()">Close</button>
        </div>
      `;
    }
  };

  function escapeHtml(str) {
    return String(str || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  /**
   * Main BlockPayne Global API
   */
  const BlockPayne = {
    version: '1.0.0',
    baseUrl: DEFAULT_BASE_URL,

    /**
     * Setup a reusable checkout handler
     */
    setup: function (options) {
      const inst = new BlockPayneInstance(options);
      return {
        open: function () { inst.open(); return this; },
        close: function () { inst.close(); return this; },
        getInvoice: function () { return inst.getInvoice(); },
        instance: inst
      };
    },

    /**
     * Immediately open checkout
     */
    open: function (options) {
      const inst = new BlockPayneInstance(options);
      inst.open();
      return inst;
    },

    /**
     * Alias for open
     */
    checkout: function (options) {
      return this.open(options);
    },

    /**
     * Close any currently open checkout
     */
    close: function () {
      if (activeModal) {
        activeModal.close();
      }
    },

    /**
     * Auto-bind click handlers to declarative HTML buttons:
     *   <button data-blockpayne-checkout data-key="..." data-amount="50.00" data-currency="USD">Pay</button>
     */
    initDataAttributes: function () {
      if (typeof document === 'undefined') return;
      const elements = document.querySelectorAll('[data-blockpayne-checkout], [data-bp-checkout]');
      elements.forEach(function (el) {
        if (el.__bp_bound) return;
        el.__bp_bound = true;
        el.addEventListener('click', function (e) {
          e.preventDefault();
          const d = el.dataset;
          BlockPayne.open({
            key: d.key || d.apiKey,
            invoice_id: d.invoiceId,
            amount: d.amount || d.fiatAmount,
            fiat_currency: d.fiatCurrency || d.currencyCode || 'USD',
            currency: d.currency || d.coin || 'AUTO',
            order_id: d.orderId || d.reference,
            title: d.title,
            buyer_email: d.buyerEmail || d.email,
            callback_url: d.callbackUrl,
            redirect_url: d.redirectUrl,
            mode: d.mode || 'modal',
            container: d.container || null,
            theme: d.theme || 'dark'
          });
        });
      });
    }
  };

  // Auto-init on DOMContentLoaded
  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', function () {
        BlockPayne.initDataAttributes();
      });
    } else {
      BlockPayne.initDataAttributes();
    }
  }

  // Export
  if (typeof module !== 'undefined' && module.exports) {
    module.exports = BlockPayne;
  }
  global.BlockPayne = BlockPayne;

})(typeof window !== 'undefined' ? window : this);
