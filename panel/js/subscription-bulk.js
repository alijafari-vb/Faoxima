(() => {
    'use strict';
    const selection = document.querySelector('#batch-selection');
    if (selection) {
        const checkboxes = [...document.querySelectorAll('[form="batch-selection"][name="ids[]"]')];
        const selectPage = selection.querySelector('[data-select-batch]');
        const submit = selection.querySelector('button');
        function updateSelection() {
            const count = checkboxes.filter(input => input.checked).length;
            selectPage.checked = count === checkboxes.length;
            selectPage.indeterminate = count > 0 && count < checkboxes.length;
            submit.disabled = count === 0;
        }
        selectPage.addEventListener('change', () => {
            checkboxes.forEach(input => { input.checked = selectPage.checked; });
            updateSelection();
        });
        checkboxes.forEach(input => input.addEventListener('change', updateSelection));
        updateSelection();
    }

    const batch = document.querySelector('[data-batch]');
    if (!batch) return;
    const rows = [...batch.querySelectorAll('[data-batch-row]')];
    const status = batch.querySelector('[data-batch-status]');
    const buttons = [...batch.querySelectorAll('[data-batch-run]')];
    const validState = {preview_row: 'selected', confirm_row: 'ready'};
    const countByState = state => rows.filter(row => row.dataset.state === state).length;
    let running = false;

    function updateSummary() {
        buttons.forEach(button => { button.disabled = running || countByState(validState[button.dataset.batchRun]) === 0; });
        status.textContent = ['آمادهٔ تأیید', 'موفق', 'ناموفق', 'در حال پیگیری']
            .map((label, index) => `${label} ${countByState(['ready', 'success', 'failed', 'pending'][index]).toLocaleString('fa-IR')}`)
            .join(' · ');
    }

    async function processRow(row, action) {
        const form = row.querySelector('form');
        const data = new FormData(form);
        data.set('action', action);
        const response = await fetch(window.location.href, {method: 'POST', headers: {Accept: 'application/json'}, body: data});
        const result = await response.json();
        if (!response.ok || result.error) throw new Error(result.error || 'پاسخ سرور نامعتبر بود.');
        row.dataset.state = result.state;
        row.querySelector('[data-row-label]').textContent = result.label;
        row.querySelector('[data-row-message]').textContent = result.message;
        form.hidden = !['selected', 'ready'].includes(result.state);
        form.querySelectorAll('button').forEach(button => { button.hidden = validState[button.value] !== result.state; });
    }

    buttons.forEach(button => button.addEventListener('click', async () => {
        if (running) return;
        const action = button.dataset.batchRun;
        const selected = rows.filter(row => row.dataset.state === validState[action]);
        if (action === 'confirm_row' && !window.confirm(`هدیه برای ${selected.length.toLocaleString('fa-IR')} اشتراک آماده ثبت شود؟`)) return;
        running = true;
        const controls = [...batch.querySelectorAll('button')];
        controls.forEach(control => { control.disabled = true; });
        try {
            for (const [index, row] of selected.entries()) {
                status.textContent = `در حال بررسی ${Number(index + 1).toLocaleString('fa-IR')} از ${selected.length.toLocaleString('fa-IR')}`;
                await processRow(row, action);
            }
            updateSummary();
        } catch (error) {
            status.textContent = `${error.message} صفحه را تازه کنید تا نتیجهٔ ثبت‌شده را ببینید.`;
        } finally {
            running = false;
            controls.forEach(control => { control.disabled = false; });
            buttons.forEach(control => { control.disabled = countByState(validState[control.dataset.batchRun]) === 0; });
        }
    }));
    batch.querySelector('[data-batch-actions]').hidden = false;
    updateSummary();
})();
