(() => {
    const printButton = document.getElementById('voucher-print');
    if (printButton) {
        printButton.addEventListener('click', () => window.print());
    }
    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm(form.getAttribute('data-confirm'))) {
                event.preventDefault();
            }
        });
    });
})();
