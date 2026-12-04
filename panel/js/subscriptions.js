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
    for (const shortcut of document.querySelectorAll('[data-operation-shortcut]')) {
        shortcut.addEventListener('click', () => {
            const radio = Array.from(form?.querySelectorAll('input[name="operation"]') || []).find(r => r.value === shortcut.dataset.operationShortcut);
            if (radio) {
                radio.checked = true;
                radio.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });
    }
    document.querySelector('[data-copy-link-shortcut]')?.addEventListener('click', () => copy?.click());
    const amount = form?.querySelector('[data-subscription-amount]');
    if (amount) {
        const updateAmount = () => {
            const value = form.elements.operation.value;
            const isRenewal = value === 'renew' || value === 'reserve';
            const expiryField = form.querySelector('[data-expiry-field]');
            if (expiryField) {
                expiryField.hidden = value !== 'expiry';
                expiryField.querySelector('input').required = value === 'expiry';
            }
            const renewalPreset = form.querySelector('[data-renewal-preset]');
            if (renewalPreset) renewalPreset.hidden = !isRenewal;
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
        for (const button of form.querySelectorAll('[data-amount-preset]')) {
            button.addEventListener('click', () => {
                const input = amount.querySelector('input');
                input.value = button.dataset.amountPreset;
                input.dispatchEvent(new Event('input', { bubbles: true }));
                input.focus();
            });
        }
        for (const button of form.querySelectorAll('[data-plan-volume]')) {
            button.addEventListener('click', () => {
                form.elements.amount.value = button.dataset.planVolume;
                form.elements.days.value = button.dataset.planDays;
            });
        }
        for (const button of form.querySelectorAll('[data-days-preset]')) {
            button.addEventListener('click', () => {
                form.elements.days.value = button.dataset.daysPreset;
                form.elements.days.focus();
            });
        }
        form.addEventListener('change', updateAmount);
        updateAmount();
    }
})();
