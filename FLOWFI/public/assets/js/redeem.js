(() => {
    const form = document.getElementById('redeem-form');
    const codeInput = document.getElementById('redeem-code');
    const emailInput = document.getElementById('redeem-email');
    const errorEl = document.getElementById('redeem-error');
    const statusEl = document.getElementById('redeem-status');
    const submitBtn = document.getElementById('redeem-submit');
    const macParam = (new URLSearchParams(window.location.search).get('mac') || '').trim();
    const deviceMac = /^([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2}$/.test(macParam) ? macParam : '';
    const businessSlug = (window.FLOWFI && typeof window.FLOWFI.businessSlug === 'string') ? window.FLOWFI.businessSlug : '';
    let busy = false;

    const show = (el, text) => { el.textContent = text; el.hidden = false; };
    const clear = () => { errorEl.hidden = true; statusEl.hidden = true; };

    codeInput.addEventListener('input', () => {
        const raw = codeInput.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 12);
        codeInput.value = raw.replace(/(.{4})/g, '$1-').replace(/-$/, '');
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (busy) return;
        clear();
        if (!codeInput.reportValidity() || !emailInput.reportValidity()) return;
        busy = true;
        submitBtn.disabled = true;
        show(statusEl, 'Checking your voucher…');
        try {
            const response = await fetch('/api/voucher.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({
                    csrf_token: window.FLOWFI.csrfToken,
                    code: codeInput.value,
                    email: emailInput.value.trim(),
                    device_mac: deviceMac || undefined,
                    business: businessSlug || undefined
                })
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok || !result.ok) {
                statusEl.hidden = true;
                show(errorEl, result.error || 'The voucher could not be redeemed. Please try again.');
                busy = false;
                submitBtn.disabled = false;
                return;
            }
            const ends = result.subscription_ends_at ? new Date(result.subscription_ends_at.replace(' ', 'T') + 'Z') : null;
            const until = ends && !isNaN(ends) ? ' until ' + ends.toLocaleString() : '';
            show(statusEl, 'Voucher accepted — ' + result.package_name + ' is active' + until + '. You can stay on this page or reconnect to the WiFi.');
            form.hidden = true;
            window.setTimeout(() => { window.location.href = '/payment.php?ref=' + encodeURIComponent(result.reference) + (businessSlug ? '&b=' + encodeURIComponent(businessSlug) : ''); }, 2500);
        } catch (err) {
            statusEl.hidden = true;
            show(errorEl, 'Could not reach the server. Check your connection and try again.');
            busy = false;
            submitBtn.disabled = false;
        }
    });
})();
