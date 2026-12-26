document.querySelectorAll('.webhook-copy').forEach((button) => {
    button.addEventListener('click', async () => {
        const input = document.getElementById(button.dataset.copyTarget);
        const status = document.querySelector('.copy-status');
        if (!(input instanceof HTMLInputElement) || !status) return;

        try {
            await navigator.clipboard.writeText(input.value);
            status.textContent = 'Webhook URL copied.';
        } catch {
            input.focus();
            input.select();
            status.textContent = 'Select and copy the webhook URL.';
        }
    });
});
