document.querySelectorAll('.installer-form').forEach((form) => {
    form.addEventListener('submit', () => {
        const submit = form.querySelector('button[type="submit"]');
        if (!submit || submit.disabled) return;
        submit.disabled = true;
        submit.setAttribute('aria-busy', 'true');
        submit.dataset.originalText = submit.textContent.trim();
        submit.textContent = 'Working…';
    });
});
