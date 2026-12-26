(() => {
    const dialog = document.querySelector('#checkout-dialog');
    const emailInput = document.querySelector('#buyer-email');
    const planLabel = document.querySelector('#dialog-plan');
    const errorMessage = document.querySelector('#dialog-error');
    const statusMessage = document.querySelector('#dialog-status');
    const cryptoNote = document.querySelector('#crypto-note');
    const paymentOptions = document.querySelector('#payment-options');
    const retryAction = document.querySelector('#retry-action');
    let selectedPackageId = null;
    let checkoutBusy = false;
    let activeReference = null;
    let activeOrder = null;
    let activeGateway = null;
    let activeCheckout = null;
    let verificationStarted = false;
    let verificationInProgress = false;
    let pendingVerification = null;
    let pollStartedAt = 0;
    let activeIdempotencyKey = null;
    let retryHandler = null;
    const MAX_POLL_MS = 45 * 60 * 1000;
    // Captive portal URLs from the router adapter carry ?mac=AA:BB:… so the plan can be
    // bound to the device that was blocked (device claim).
    const deviceMacParam = (new URLSearchParams(window.location.search).get('mac') || '').trim();
    const deviceMac = /^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/.test(deviceMacParam) ? deviceMacParam : '';

    const showMessage = (element, text) => {
        element.textContent = text;
        element.hidden = false;
    };

    const clearMessages = () => {
        errorMessage.hidden = true;
        statusMessage.hidden = true;
        retryAction.hidden = true;
        retryHandler = null;
        errorMessage.textContent = '';
        statusMessage.textContent = '';
    };

    const setRetryAction = (label, handler) => {
        retryAction.textContent = label;
        retryHandler = handler;
        retryAction.hidden = false;
    };

    document.querySelectorAll('[data-plan-id]').forEach((button) => {
        button.addEventListener('click', () => {
            selectedPackageId = Number(button.dataset.planId);
            planLabel.textContent = `${button.dataset.planName} · ₦${button.dataset.planPrice}`;
            clearMessages();
            cryptoNote.hidden = true;
            activeReference = null;
            activeOrder = null;
            activeGateway = null;
            activeCheckout = null;
            verificationStarted = false;
            checkoutBusy = false;
            activeIdempotencyKey = null;
            pendingVerification = null;
            pollStartedAt = 0;
            paymentOptions.hidden = false;
            paymentOptions.querySelectorAll('button').forEach((option) => { option.disabled = false; });
            dialog.showModal();
            emailInput.focus();
        });
    });

    document.querySelector('.dialog-close-form').addEventListener('submit', (event) => {
        if (checkoutBusy) event.preventDefault();
    });
    dialog.addEventListener('cancel', (event) => {
        if (checkoutBusy) event.preventDefault();
    });
    retryAction.addEventListener('click', async () => {
        if (!retryHandler) return;
        const retry = retryHandler;
        retryAction.hidden = true;
        retryAction.disabled = true;
        try {
            await retry();
        } finally {
            retryAction.disabled = false;
        }
    });

    const loadScript = (url, globalName) => new Promise((resolve, reject) => {
        if (window[globalName]) {
            resolve(window[globalName]);
            return;
        }
        const existing = document.querySelector(`script[src="${url}"]`);
        const script = existing || document.createElement('script');
        const handleLoad = () => {
            if (window[globalName]) resolve(window[globalName]);
            else reject(new Error('The secure checkout could not be loaded. Please try again.'));
        };
        script.addEventListener('load', handleLoad, { once: true });
        script.addEventListener('error', () => reject(new Error('The secure checkout could not be loaded. Please check your connection.')), { once: true });
        if (!existing) {
            script.src = url;
            script.async = true;
            document.head.appendChild(script);
        }
    });

    const post = async (url, data) => {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ ...data, csrf_token: window.FLOWFI.csrfToken }),
        });
        const result = await response.json().catch(() => ({}));
        if (!response.ok) {
            const error = new Error(result.error || 'The request could not be completed.');
            error.details = result;
            throw error;
        }
        return result;
    };

    const businessSlug = (window.FLOWFI && typeof window.FLOWFI.businessSlug === 'string') ? window.FLOWFI.businessSlug : '';
    const statusPageUrl = (reference) => '/payment.php?ref=' + encodeURIComponent(reference) + (businessSlug ? '&b=' + encodeURIComponent(businessSlug) : '');

    const finishCheckout = (message, linkReference) => {
        showMessage(statusMessage, message);
        paymentOptions.hidden = true;
        checkoutBusy = false;
        if (linkReference) {
            setRetryAction('Open your order status page', () => { window.location.href = statusPageUrl(linkReference); });
        }
        activeReference = null;
        activeOrder = null;
        activeCheckout = null;
    };

    const verifyOrder = async (reference) => {
        if (verificationInProgress) {
            pendingVerification = reference;
            return;
        }
        verificationStarted = true;
        if (!pollStartedAt) pollStartedAt = Date.now();
        retryAction.hidden = true;
        verificationInProgress = true;
        showMessage(statusMessage, 'Checking your payment securely…');
        try {
            const result = await post('/api/payment-status.php', { reference });
            if (result.status === 'paid') {
                finishCheckout('Payment confirmed. You’re all set — your venue can now activate your WiFi access.', reference);
                return;
            }
            if (['pending', 'detected', 'processing'].includes(result.status)) {
                if (Date.now() - pollStartedAt > MAX_POLL_MS) {
                    showMessage(statusMessage, 'This payment is still waiting for confirmation. Keep reference ' + reference + ' and check your order status page later.');
                    setRetryAction('Open your order status page', () => { window.location.href = statusPageUrl(reference); });
                    return;
                }
                showMessage(statusMessage, 'We’re still waiting for the payment confirmation. This page will check again shortly.');
                setRetryAction(
                    activeGateway === 'blockpayne_crypto' ? 'Continue the same crypto checkout' : 'Continue the same Naira checkout',
                    () => activeCheckout?.()
                );
                window.setTimeout(() => verifyOrder(reference), 5000);
                return;
            }
            if (result.status === 'failed' || result.status === 'expired') {
                showMessage(errorMessage, result.status === 'expired'
                    ? 'This checkout expired before payment was confirmed. You can start a new checkout when you’re ready.'
                    : 'This payment did not complete. You can start a new checkout when you’re ready.');
                checkoutBusy = false;
                activeReference = null;
                activeOrder = null;
                activeCheckout = null;
                activeIdempotencyKey = null;
                pollStartedAt = 0;
                verificationStarted = false;
                paymentOptions.hidden = false;
                paymentOptions.querySelectorAll('button').forEach((option) => { option.disabled = false; });
                return;
            }
            if (result.status === 'partially_paid') {
                showMessage(errorMessage, 'This crypto invoice is only partially paid. Do not start another payment; contact the venue with reference ' + reference + '.');
                setRetryAction('Open your order status page', () => { window.location.href = statusPageUrl(reference); });
                return;
            }
            if (result.status === 'refunded') {
                showMessage(errorMessage, 'This order was refunded and its plan is no longer active.');
                return;
            }
            showMessage(errorMessage, 'This payment needs more time to verify. Keep reference ' + reference + ' and contact the venue before starting another payment.');
            if (result.status !== 'verification_required') {
                setRetryAction('Check payment status again', () => verifyOrder(reference));
            }
        } catch (error) {
            if (error.details?.status === 'verification_required') {
                showMessage(errorMessage, 'This invoice needs operator reconciliation. Do not start another payment. Contact the venue with reference ' + reference + '.');
            } else if (error.details?.status) {
                showMessage(errorMessage, error.message + ' Keep reference ' + reference + '.');
                setRetryAction('Check payment status again', () => verifyOrder(reference));
            } else {
                showMessage(errorMessage, error.message + ' Your order is still pending; do not pay again.');
                setRetryAction('Check payment status again', () => verifyOrder(reference));
            }
        } finally {
            verificationInProgress = false;
            if (pendingVerification) {
                const next = pendingVerification;
                pendingVerification = null;
                verifyOrder(next);
            }
        }
    };

    const openGatewayCheckout = async () => {
        const order = activeOrder;
        if (!order) throw new Error('The saved checkout details are unavailable. Contact the venue.');

        if (activeGateway === 'payhub_ngn') {
            const PayhubPop = await loadScript('https://merchant.payhub.com.ng/inline.js', 'PayhubPop');
            const handler = PayhubPop.setup({
                key: order.public_key,
                email: order.email,
                amount: order.amount_kobo,
                ref: order.reference,
                callback: (response) => {
                    if (response?.reference !== order.reference) {
                        showMessage(errorMessage, 'The payment reference did not match your order. Do not retry; contact the venue with reference ' + order.reference + '.');
                        setRetryAction('Check this order with Payhub', () => verifyOrder(order.reference));
                        return;
                    }
                    verifyOrder(order.reference);
                },
                onClose: () => {
                    if (activeReference === null) return;
                    if (verificationStarted) {
                        showMessage(statusMessage, 'Your order remains pending. Continue the same checkout or wait for verification.');
                        setRetryAction('Continue Naira checkout', () => activeCheckout?.());
                        return;
                    }
                    showMessage(statusMessage, 'This order is still pending. Continue the same checkout or wait for the payment status to be checked.');
                    verifyOrder(order.reference);
                },
            });
            activeCheckout = () => handler.openIframe();
        } else {
            const BlockPayne = await loadScript('https://blockpayne.payhub.com.ng/inline.js', 'BlockPayne');
            const handler = BlockPayne.setup({
                invoice_id: order.invoice_id,
                onDetected: () => showMessage(statusMessage, 'Payment detected on the network. Waiting for confirmation…'),
                onSuccess: () => verifyOrder(order.reference),
                onClose: () => {
                    if (activeReference === null) return;
                    if (verificationStarted) {
                        showMessage(statusMessage, 'This invoice remains pending. Continue the same crypto checkout or keep checking its status.');
                        setRetryAction('Continue crypto checkout', () => activeCheckout?.());
                        return;
                    }
                    showMessage(statusMessage, 'This invoice remains pending. Continue the same crypto checkout or keep checking its status.');
                    verifyOrder(order.reference);
                },
                onError: (error) => {
                    showMessage(errorMessage, error?.message || 'The crypto checkout encountered an error. Your saved order remains pending.');
                    setRetryAction('Reopen the same crypto checkout', () => activeCheckout?.());
                },
            });
            activeCheckout = () => handler.open();
        }
        retryAction.hidden = true;
        activeCheckout();
    };

    const startPayment = async (gateway) => {
        if (checkoutBusy) return;
        clearMessages();
        if (!emailInput.reportValidity()) return;
        checkoutBusy = true;
        paymentOptions.querySelectorAll('button').forEach((option) => { option.disabled = true; });
        showMessage(statusMessage, 'Preparing your secure checkout…');
        try {
            if (!activeIdempotencyKey) {
                activeIdempotencyKey = (window.crypto && typeof window.crypto.randomUUID === 'function')
                    ? window.crypto.randomUUID()
                    : 'k' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12);
            }
            const order = await post('/api/checkout.php', {
                package_id: selectedPackageId,
                email: emailInput.value.trim(),
                gateway,
                idempotency_key: activeIdempotencyKey,
                device_mac: deviceMac || undefined,
                business: businessSlug || undefined,
            });
            activeOrder = order;
            activeReference = order.reference;
            activeGateway = gateway;
            paymentOptions.hidden = true;
            cryptoNote.hidden = gateway !== 'blockpayne_crypto';
            await openGatewayCheckout();
        } catch (error) {
            showMessage(errorMessage, error.message);
            if (error.details?.status === 'paid' && error.details.reference) {
                checkoutBusy = false;
                activeReference = error.details.reference;
                verifyOrder(error.details.reference);
                return;
            }
            if (error.details?.reference) {
                activeReference = error.details.reference;
                paymentOptions.hidden = true;
                showMessage(errorMessage, error.message + ' Keep reference ' + activeReference + '.');
            } else if (activeReference) {
                setRetryAction('Try opening the same checkout again', () => openGatewayCheckout());
            } else {
                checkoutBusy = false;
                paymentOptions.hidden = false;
            }
        } finally {
            if (!checkoutBusy) {
                paymentOptions.querySelectorAll('button').forEach((option) => { option.disabled = false; });
            }
        }
    };

    paymentOptions.querySelectorAll('[data-gateway]').forEach((button) => {
        button.addEventListener('click', () => startPayment(button.dataset.gateway));
    });
})();
