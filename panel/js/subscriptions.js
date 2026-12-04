(() => {
    const url = new URL(location.href);
    const legacyViews = new Map([
        ['#subscription-operations', 'operations'],
        ['#subscription-reservations', 'operations'],
        ['#activity-history', 'history'],
    ]);
    const legacyView = legacyViews.get(url.hash);
    if (legacyView && !url.searchParams.has('detail_view')) {
        const tab = document.querySelector(`[data-subscription-view="${legacyView}"]`);
        if (tab) {
            url.searchParams.set('detail_view', legacyView);
            location.replace(url.href);
            return;
        }
    }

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
            const isRenewal = value === 'renew' || value === 'reserve';
            const required = value === 'vol' || value === 'days' || isRenewal;
            amount.hidden = !required;
            amount.querySelector('input').required = required;
            amount.querySelector('span').textContent = isRenewal ? 'حجم تمدید (گیگابایت)' : (value === 'vol' ? 'مقدار (گیگابایت)' : 'مقدار (روز)');
            for (const field of form.querySelectorAll('[data-renewal-field]')) {
                field.hidden = !isRenewal;
                field.querySelector('input,select').required = isRenewal;
            }
            for (const field of form.querySelectorAll('[data-reservation-field], [data-reservation-date]')) {
                const visible = value === 'reserve' && (!field.hasAttribute('data-reservation-date') || form.elements.trigger.value === 'date');
                field.hidden = !visible;
                field.querySelector('input,select').required = visible;
            }
        };
        form.addEventListener('change', updateAmount);
        updateAmount();
    }
})();
