(() => {
    const link = document.getElementById('subscription-url');
    const copy = document.querySelector('[data-copy-subscription]');
    const notice = document.querySelector('[data-copy-notice]');

    copy?.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(link.value);
            copy.querySelector('span').textContent = 'کپی شد';
            notice.textContent = 'لینک اشتراک کپی شد.';
        } catch {
            link.focus();
            link.select();
            notice.textContent = 'لینک انتخاب شد. آن را کپی کنید.';
        }
    });

    const form = document.querySelector('[data-subscription-action]');
    const amount = form?.querySelector('[data-subscription-amount]');
    if (amount) {
        const updateAmount = () => {
            const value = form.elements.operation.value;
            const required = value === 'vol' || value === 'days';
            amount.hidden = !required;
            amount.querySelector('input').required = required;
            amount.querySelector('span').textContent = value === 'vol' ? 'مقدار (گیگابایت)' : 'مقدار (روز)';
        };
        form.addEventListener('change', updateAmount);
        updateAmount();
    }
})();
