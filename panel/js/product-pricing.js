(() => {
    document.querySelector('.product-tools')?.addEventListener('click', event => {
        if (event.target.closest('button')) event.currentTarget.open = false;
    });

    const rtlMoney = new Intl.NumberFormat('fa-IR');
    const read = input => window.FaoximaMoneyInput?.rawValue(input) ?? input.value;
    for (const block of document.querySelectorAll('[data-product-pricing]')) {
        const base = block.querySelector('[data-price-base]');
        const effective = block.querySelector('[data-price-effective]');
        const switches = Array.from(block.querySelectorAll('[role="switch"]'));
        const overrides = block.querySelectorAll('[data-price-override] input');
        const error = block.querySelector('[data-pricing-error]');
        const sync = () => {
            const rawBase = read(base);
            const label = rawBase ? rtlMoney.format(Number(rawBase)) + ' تومان' : 'قیمت پایه';
            effective.textContent = label;
            for (const input of overrides) input.placeholder = rawBase ? rtlMoney.format(Number(rawBase)) : 'قیمت پایه';
            if (switches.some(toggle => toggle.checked)) {
                switches[0].setCustomValidity('');
                error.hidden = true;
            }
        };
        block.addEventListener('input', sync);
        block.addEventListener('change', sync);
        block.closest('form').addEventListener('submit', event => {
            if (switches.some(toggle => toggle.checked)) return;
            event.preventDefault();
            error.textContent = 'حداقل یک گروه خریدار را فعال کنید.';
            error.hidden = false;
            switches[0].setCustomValidity(error.textContent);
            switches[0].reportValidity();
        });
        sync();
    }
})();

document.addEventListener('invalid', (event) => {
    const details = event.target.closest('.product-editor__options');
    if (details) details.open = true;
}, true);
