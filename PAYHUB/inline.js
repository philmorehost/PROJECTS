/**
 * Payhub Inline Checkout JS
 */
(function (global) {
    let scriptBaseUrl = '';
    let scriptCheckoutOrigin = null;

    try {
        const curScript = document.currentScript || (function () {
            const scripts = document.getElementsByTagName('script');
            for (let i = scripts.length - 1; i >= 0; i--) {
                const src = scripts[i].src || '';
                if (src.indexOf('inline.js') !== -1 || src.indexOf('payhub') !== -1) {
                    return scripts[i];
                }
            }
            return scripts[scripts.length - 1];
        })();

        if (curScript && curScript.src) {
            scriptBaseUrl = curScript.src.substring(0, curScript.src.lastIndexOf('/') + 1);
            scriptCheckoutOrigin = new URL(scriptBaseUrl, window.location.href).origin;
        }
    } catch (e) {}

    const PayhubPop = {
        setup: function (options) {
            options = options || {};

            let baseUrl = options.baseUrl || scriptBaseUrl;
            if (!baseUrl && (options.authorization_url || options.url)) {
                try {
                    const u = new URL(options.authorization_url || options.url);
                    baseUrl = u.origin + u.pathname.substring(0, u.pathname.lastIndexOf('/') + 1);
                } catch (e) {}
            }
            if (!baseUrl) {
                baseUrl = 'https://merchant.payhub.com.ng/';
            }

            return {
                openIframe: function () {
                    console.log("Opening Payhub Inline Checkout for", options.email);

                    // Create overlay
                    const overlay = document.createElement('div');
                    overlay.style.position = 'fixed';
                    overlay.style.top = '0';
                    overlay.style.left = '0';
                    overlay.style.width = '100%';
                    overlay.style.height = '100%';
                    overlay.style.backgroundColor = 'rgba(0, 0, 0, 0.5)';
                    overlay.style.backdropFilter = 'blur(4px)';
                    overlay.style.webkitBackdropFilter = 'blur(4px)';
                    overlay.style.zIndex = '999999';
                    overlay.style.display = 'flex';
                    overlay.style.alignItems = 'center';
                    overlay.style.justifyContent = 'center';
                    overlay.id = 'payhub-checkout-overlay';

                    // Create iframe container
                    const container = document.createElement('div');
                    container.style.width = '100%';
                    container.style.maxWidth = '450px';
                    container.style.height = '600px';
                    container.style.maxHeight = '92vh';
                    container.style.backgroundColor = '#fff';
                    container.style.borderRadius = '24px';
                    container.style.overflow = 'hidden';
                    container.style.boxShadow = '0 25px 50px -12px rgba(0, 0, 0, 0.25)';
                    container.style.position = 'relative';

                    // Close button
                    const closeBtn = document.createElement('button');
                    closeBtn.innerHTML = '&times;';
                    closeBtn.setAttribute('aria-label', 'Close PayHub Checkout');
                    closeBtn.style.position = 'absolute';
                    closeBtn.style.top = '20px';
                    closeBtn.style.right = '20px';
                    closeBtn.style.width = '32px';
                    closeBtn.style.height = '32px';
                    closeBtn.style.borderRadius = '50%';
                    closeBtn.style.border = 'none';
                    closeBtn.style.backgroundColor = '#f1f5f9';
                    closeBtn.style.color = '#64748b';
                    closeBtn.style.fontSize = '24px';
                    closeBtn.style.lineHeight = '1';
                    closeBtn.style.cursor = 'pointer';
                    closeBtn.style.zIndex = '10';
                    closeBtn.onclick = () => {
                        if (overlay.parentNode) {
                            document.body.removeChild(overlay);
                        }
                        if (options.onClose) options.onClose();
                    };

                    // Compute checkoutUrl
                    let checkoutUrl = '';
                    if (options.authorization_url || options.url) {
                        const rawUrl = options.authorization_url || options.url;
                        const separator = rawUrl.indexOf('?') === -1 ? '?' : '&';
                        checkoutUrl = rawUrl
                            + (rawUrl.indexOf('origin=') === -1 ? separator + 'origin=' + encodeURIComponent(window.location.origin) : '')
                            + (rawUrl.indexOf('embed=1') === -1 ? '&embed=1' : '');
                    } else {
                        checkoutUrl = baseUrl + 'checkout.php'
                            + '?amount=' + encodeURIComponent(options.amount ? (options.amount / 100) : '')
                            + '&email=' + encodeURIComponent(options.email || '')
                            + '&ref=' + encodeURIComponent(options.ref || '')
                            + '&origin=' + encodeURIComponent(window.location.origin)
                            + '&embed=1';
                    }

                    // The origin the result must come from — derived from where
                    // this script itself was served or checkoutUrl.
                    let checkoutOrigin = scriptCheckoutOrigin;
                    if (!checkoutOrigin && checkoutUrl) {
                        try {
                            checkoutOrigin = new URL(checkoutUrl, window.location.href).origin;
                        } catch (e) {
                            checkoutOrigin = null;
                        }
                    }

                    const iframe = document.createElement('iframe');
                    iframe.src = checkoutUrl;
                    iframe.style.width = '100%';
                    iframe.style.height = '100%';
                    iframe.style.border = 'none';
                    iframe.setAttribute('allow', 'clipboard-read; clipboard-write; payment');

                    container.appendChild(closeBtn);
                    container.appendChild(iframe);
                    overlay.appendChild(container);
                    document.body.appendChild(overlay);

                    // Listen for messages from the checkout iframe.
                    function onCheckoutMessage(event) {
                        if (checkoutOrigin && event.origin !== checkoutOrigin) { return; }
                        if (event.source !== iframe.contentWindow) { return; }
                        if (!event.data || event.data.type !== 'payhub_success') { return; }

                        window.removeEventListener('message', onCheckoutMessage, false);

                        if (overlay.parentNode) { document.body.removeChild(overlay); }
                        if (options.callback) options.callback(event.data.data);
                    }

                    window.addEventListener('message', onCheckoutMessage, false);

                    // Drop the listener if the customer just closes the popup.
                    const previousOnClose = options.onClose;
                    options.onClose = function () {
                        window.removeEventListener('message', onCheckoutMessage, false);
                        if (previousOnClose) previousOnClose();
                    };
                }
            };
        }
    };

    global.PayhubPop = PayhubPop;
})(typeof window !== 'undefined' ? window : this);
