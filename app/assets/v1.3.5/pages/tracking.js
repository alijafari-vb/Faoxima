import { call } from '../api.js?v=0.0.53';
import { escapeHtml, fmtPrice, normalizeDigits } from '../utils.js?v=0.0.53';

export function tracking(view) {
    view.innerHTML = `
        <a href="#/account" class="page-back">بازگشت به حساب</a>
        <article class="card card-body">
            <h1>پیگیری عملیات</h1>
            <form id="tracking-form">
                <label for="tracking-reference">شمارهٔ پیگیری یا شمارهٔ سفارش</label>
                <input id="tracking-reference" maxlength="80" dir="ltr" autocomplete="off" required>
                <button type="submit" class="btn btn-primary">بررسی وضعیت</button>
            </form>
            <div id="tracking-result" aria-live="polite"></div>
        </article>
    `;
    const input = view.querySelector('#tracking-reference');
    const result = view.querySelector('#tracking-result');
    const form = view.querySelector('#tracking-form');
    const button = form.querySelector('button');
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const reference = normalizeDigits(input.value.trim());
        if (!reference || button.disabled) return;
        button.disabled = true;
        result.textContent = 'در حال دریافت وضعیت…';
        try {
            const response = await call('operation_tracking', { method: 'POST', body: { reference }, timeoutMs: 12000 });
            if (!view.isConnected) return;
            const item = response.obj;
            const resume = item.kind === 'payment' && ['awaiting_payment', 'processing', 'paid', 'review'].includes(item.state);
            const subjects = { relocation: 'تغییر موقعیت', transfer: 'انتقال مالکیت', wallet: 'گردش کیف پول', payment: 'پرداخت', subscription: 'اشتراک' };
            result.innerHTML = `<h2>${escapeHtml(subjects[item.kind] || 'عملیات')}</h2>
                <p><bdi>${escapeHtml(item.reference)}</bdi> · ${escapeHtml(item.label)}</p>
                ${Number(item.amount) > 0 ? `<p>${escapeHtml(fmtPrice(item.amount))}</p>` : ''}
                ${resume ? `<a class="btn btn-outline" href="#/watch/${encodeURIComponent(item.reference)}">جزئیات پرداخت</a>` : ''}`;
        } catch (error) {
            result.textContent = error.message || 'دریافت وضعیت ممکن نشد. دوباره تلاش کنید.';
        } finally {
            button.disabled = false;
        }
    });
}
