document.querySelectorAll('[data-guide-group]').forEach((group) => {
    const guides = group.querySelectorAll('details');
    guides.forEach((selectedGuide) => {
        selectedGuide.addEventListener('toggle', () => {
            if (!selectedGuide.open) return;
            guides.forEach((guide) => {
                if (guide !== selectedGuide) guide.open = false;
            });
        });
    });
});
