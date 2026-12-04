(() => {
    'use strict';

    const profile = document.querySelector('[data-profile-view]');
    if (!profile) return;

    // Saved links to a section predate the dedicated profile views.
    const legacySection = {
        '#activity-history': 'history',
        '#user-access': 'settings',
        '#reseller-credit': 'settings',
    }[location.hash];
    if (profile.dataset.profileView === 'overview' && legacySection
        && profile.querySelector(`.user-profile-nav a[href*="profile_view=${legacySection}"]`)) {
        const url = new URL(location.href);
        url.searchParams.set('profile_view', legacySection);
        location.replace(url);
    }

    const money = window.FaoximaMoneyInput;
    const figure = new Intl.NumberFormat('fa-IR');
    const copy = profile.querySelector('[data-copy-user]');
    const copyStatus = profile.querySelector('.user-profile-copy-status');
    copy.hidden = !navigator.clipboard?.writeText;
    copy.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(copy.dataset.copyUser);
            copyStatus.textContent = 'شناسه کپی شد.';
        } catch {
            copyStatus.textContent = 'کپی نشد. شناسه را انتخاب و کپی کنید.';
        }
    });

    function fillEditForm(dialog, trigger) {
        const form = dialog.querySelector('form');
        const data = trigger.dataset;
        const values = trigger.hasAttribute('data-edit-discount')
            ? {id: data.id, codeDiscount: data.code, value_type: data.vt, section: data.section, price: data.price, limitDiscount: data.limit}
            : {id: data.id, code: data.code, gift_price: money?.format(data.price) ?? data.price, gift_limit: data.limit};
        for (const [name, value] of Object.entries(values)) form.elements.namedItem(name).value = value;
        const amount = form.elements.namedItem('price');
        if (amount) money?.setMode(amount, data.vt === 'amount');
    }

    profile.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-profile-dialog]');
        if (!trigger) return;
        const dialog = document.getElementById(trigger.dataset.profileDialog);
        if (!dialog || dialog.open) return;
        if (trigger.matches('[data-edit-discount], [data-edit-gift]')) fillEditForm(dialog, trigger);
        dialog.showModal();
    });

    document.querySelectorAll('.user-profile-dialog').forEach((dialog) => {
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog || event.target.closest('[data-profile-close]')) dialog.close();
        });
    });

    document.querySelectorAll('[data-discount-money]').forEach((select) => {
        select.addEventListener('change', () => {
            money?.setMode(document.getElementById(select.dataset.discountMoney), select.value === 'amount');
        });
    });

    document.querySelectorAll('[data-wallet-adjustment]').forEach((form) => {
        const amount = form.querySelector('[data-money]');
        const preview = form.querySelector('.user-profile-wallet-preview');
        const label = preview.querySelector('span');
        const output = preview.querySelector('output');
        amount.addEventListener('input', () => {
            const digits = money?.rawValue(amount) ?? amount.value;
            const value = Number(digits);
            const balance = Number(form.dataset.balance);
            const debit = form.dataset.walletAdjustment === 'debit';
            const next = debit ? balance - value : balance + value;
            const valid = digits.length <= 10 && Number.isSafeInteger(value) && value > 0 && Number.isSafeInteger(next);
            const error = !valid && amount.value !== '' ? 'مبلغ معتبر وارد کنید.'
                : debit && value > balance ? 'موجودی برای این کسر کافی نیست.' : '';
            amount.setCustomValidity(error);
            preview.hidden = !valid && !error;
            if (!preview.hidden) {
                label.hidden = error !== '';
                output.value = error || `${figure.format(next)} تومان`;
                output.dataset.negative = String(error !== '' || next < 0);
            }
        });
    });
})();
