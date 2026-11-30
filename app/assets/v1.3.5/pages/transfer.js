import { call, ApiError } from '../api.js?v=0.0.53';
import { escapeHtml, fmtPrice, toast, wireAmountInput, amountValue, normalizeDigits } from '../utils.js?v=0.0.53';
import { getUser, setUser } from '../state.js?v=0.0.52';
import { getInitDataUnsafe } from '../telegram.js?v=0.0.52';
import { icon } from '../icons.js?v=0.0.52';

export async function transfer(view) {
    const user = getUser();
    const telegramId = getInitDataUnsafe()?.user?.id;
    const recoveryKey = telegramId ? `faoxima.wallet-transfer.${telegramId}` : null;

    view.innerHTML = `
        <a href="#/account" class="page-back">${icon('chevronRight')} بازگشت به حساب</a>
        <article class="transfer-page">
            <header class="transfer-hero"><span class="transfer-hero-icon">${icon('transfer')}</span><div><span>از کیف پول تو</span><h1>انتقال موجودی</h1><p>موجودی کیف پول خود را به کاربر دیگری منتقل کنید.</p></div></header>
            <div class="transfer-balance"><span>${icon('wallet')} موجودی قابل انتقال</span><strong>${escapeHtml(fmtPrice(user?.balance ?? 0))}</strong></div>
            <div id="transfer-form-host" class="transfer-form">
                <div class="transfer-field"><label for="transfer-recipient">شناسهٔ عددی تلگرام گیرنده</label><div>${icon('user')}<input id="transfer-recipient" type="text" inputmode="numeric" autocomplete="off" placeholder="مثلاً 123456789" dir="ltr" /></div><small>شناسهٔ عددی تلگرام گیرنده را وارد کنید.</small></div>
                <div class="transfer-field"><label for="transfer-amount">مبلغ انتقال</label><div>${icon('coin')}<input id="transfer-amount" type="text" inputmode="numeric" autocomplete="off" placeholder="مبلغ دلخواه" /><span>تومان</span></div></div>
                <button id="transfer-submit" type="button" class="btn btn-primary btn-block">بررسی گیرنده و ادامه ${icon('arrowLeft')}</button>
            </div>
            <section id="transfer-confirm-host" class="transfer-confirm hidden" aria-label="تأیید انتقال">
                <div class="transfer-confirm-heading"><span>${icon('user')}</span><div><small>گیرندهٔ انتقال</small><strong id="confirm-recipient"></strong><span id="confirm-recipient-id" dir="ltr"></span></div>${icon('checkCircle')}</div>
                <div class="transfer-confirm-amount"><span>مبلغ انتقال</span><strong id="confirm-amount"></strong></div><p class="transfer-confirm-hint">نام گیرنده و مبلغ را بررسی کن؛ با تأیید، مبلغ از کیف پولت منتقل می‌شود.</p>
                <div class="transfer-confirm-actions"><button id="confirm-submit" type="button" class="btn btn-primary">${icon('transfer')} تأیید و انتقال</button><button id="confirm-cancel" type="button" class="btn btn-ghost">ویرایش</button></div>
            </section>
            <div id="transfer-feedback" aria-live="polite"></div>
        </article>`;

    const $formHost = view.querySelector('#transfer-form-host');
    const $recipient = view.querySelector('#transfer-recipient');
    const $amount = view.querySelector('#transfer-amount');
    const $submit = view.querySelector('#transfer-submit');
    const $confirmHost = view.querySelector('#transfer-confirm-host');
    const $confirmRecipient = view.querySelector('#confirm-recipient');
    const $confirmAmount = view.querySelector('#confirm-amount');
    const $confirmSubmit = view.querySelector('#confirm-submit');
    const $confirmCancel = view.querySelector('#confirm-cancel');

    const $feedback = view.querySelector('#transfer-feedback');
    wireAmountInput($amount);

    let pendingRecipientId = '';
    let pendingAmount = 0;
    let pendingOperationId = '';

    function savePending() {
        if (!recoveryKey) return;
        try {
            localStorage.setItem(recoveryKey, JSON.stringify({
                recipient: pendingRecipientId, amount: pendingAmount, operation: pendingOperationId, at: Date.now(),
            }));
        } catch (_) { /* The operation can still be retried in the current form. */ }
    }

    function clearPending() {
        if (!recoveryKey) return;
        try { localStorage.removeItem(recoveryKey); } catch (_) { /* Storage is optional. */ }
    }

    function showPending(recovered) {
        $confirmRecipient.textContent = recovered?.recipient || $confirmRecipient.textContent;
        $confirmAmount.textContent = fmtPrice(pendingAmount);
        view.querySelector('#confirm-recipient-id').textContent = pendingRecipientId;
        $formHost.classList.add('hidden');
        $confirmHost.classList.remove('hidden');
    }

    function showSuccess(obj) {
        clearPending();
        if (!view.isConnected) return;
        if (obj.new_balance !== undefined) {
            setUser({ ...getUser(), balance: obj.new_balance });
        }
        view.querySelector('.transfer-page').innerHTML = `<section class="payment-outcome transfer-success" data-outcome="success" role="status">
            <div class="payment-result-symbol">${icon('check')}</div>
            <h2>موجودی با موفقیت منتقل شد</h2>
            <p>${escapeHtml(fmtPrice(pendingAmount))} به ${escapeHtml($confirmRecipient.textContent || pendingRecipientId)} منتقل شد.</p>
            ${obj.new_balance !== undefined ? `<p>موجودی جدید کیف پول ${escapeHtml(fmtPrice(obj.new_balance))}</p>` : ''}
            <p>شمارهٔ پیگیری <bdi>${escapeHtml(obj.operation_id || pendingOperationId)}</bdi></p>
            <a href="#/tracking" class="btn btn-outline">پیگیری عملیات</a>
            <button type="button" class="btn btn-ghost" id="transfer-again">انتقال جدید</button>
        </section>`;
        view.querySelector('#transfer-again').addEventListener('click', () => transfer(view));
    }

    async function recover() {
        if (!recoveryKey) return;
        let item;
        try { item = JSON.parse(localStorage.getItem(recoveryKey)); } catch (_) { return; }
        if (!item || !/^[0-9]+$/.test(item.recipient) || !/^[A-Za-z0-9_-]{8,64}$/.test(item.operation)
            || !Number.isSafeInteger(item.amount) || item.amount <= 0) return;
        pendingRecipientId = item.recipient;
        pendingAmount = item.amount;
        pendingOperationId = item.operation;
        showPending(item);
        $confirmCancel.disabled = true;
        $confirmSubmit.disabled = true;
        $feedback.textContent = 'در حال بررسی نتیجهٔ انتقال قبلی…';
        try {
            const res = await call('operation_tracking', { method: 'POST', body: { reference: item.operation }, timeoutMs: 10000 });
            if (res?.obj?.kind === 'wallet' && res.obj.state === 'completed' && res.obj.direction === 'debit') {
                showSuccess({ operation_id: item.operation });
                return;
            }
        } catch (_) { /* Keep the exact confirmed intent available for safe replay. */ }
        if (!view.isConnected) return;
        $feedback.textContent = `نتیجه هنوز تأیید نشده است. همین درخواست را دوباره بررسی کنید. شمارهٔ پیگیری ${item.operation}`;
        $confirmSubmit.disabled = false;
        $confirmSubmit.textContent = 'بررسی و تلاش مجدد';
    }

    function newOperationId() {
        try {
            if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                return window.crypto.randomUUID();
            }
        } catch (e) {  }
        return 'op' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12);
    }

    $submit.addEventListener('click', async () => {
        const recipientId = normalizeDigits($recipient.value.trim());
        const amount = parseInt(amountValue($amount) || '0', 10);

        if (!/^\d+$/.test(recipientId)) {
            $recipient.setAttribute('aria-invalid', 'true');
            $feedback.textContent = 'شناسهٔ عددی تلگرام گیرنده را وارد کنید.';
            $recipient.focus();
            return;
        }
        if (!Number.isSafeInteger(amount) || amount <= 0) {
            toast('مبلغ نامعتبر است', 'error');
            return;
        }

        $recipient.removeAttribute('aria-invalid');
        $feedback.innerHTML = '';
        $submit.disabled = true;
        $submit.textContent = 'در حال بررسی گیرنده…';
        try {
            const res = await call('wallet_transfer_quote', {
                method: 'POST',
                body: { recipient_id: recipientId, amount },
            });
            const obj = res?.obj || {};
            if (amount < Number(obj.min_amount || 0)) {
                toast(`حداقل مبلغ انتقال ${fmtPrice(obj.min_amount)} است`, 'error');
                return;
            }
            pendingRecipientId = recipientId;
            pendingAmount = amount;
            pendingOperationId = newOperationId();
            $confirmRecipient.textContent = obj.recipient_username || recipientId;
            $confirmAmount.textContent = fmtPrice(amount);
            showPending();
        } catch (err) {
            const msg = err instanceof ApiError ? err.message : 'خطا در استعلام گیرنده';
            $feedback.innerHTML = `<div class="transfer-error" role="alert">${icon('alert')}<div><b>گیرنده بررسی نشد</b><p>${escapeHtml(msg)}</p></div></div>`;
        } finally {
            $submit.disabled = false;
            $submit.innerHTML = `بررسی گیرنده و ادامه ${icon('arrowLeft')}`;
        }
    });

    $confirmCancel.addEventListener('click', () => {
        $feedback.innerHTML = '';
        $confirmHost.classList.add('hidden');
        $formHost.classList.remove('hidden');
    });

    $confirmSubmit.addEventListener('click', async () => {
        if ($confirmSubmit.disabled) return;
        $confirmSubmit.disabled = true;
        $confirmCancel.disabled = true;
        savePending();
        $feedback.innerHTML = '';
        $confirmSubmit.textContent = 'در حال انتقال…';
        try {
            const res = await call('wallet_transfer_confirm', {
                method: 'POST',
                body: { recipient_id: pendingRecipientId, amount: pendingAmount, operation_id: pendingOperationId },
            });
            const obj = res?.obj || {};
            showSuccess(obj);
        } catch (err) {
            const known = err instanceof ApiError && [400, 404, 409, 422].includes(err.status);
            if (known) clearPending();
            $feedback.textContent = known ? err.message
                : `نتیجهٔ انتقال هنوز تأیید نشده است. همین درخواست را دوباره بررسی کنید. شمارهٔ پیگیری ${pendingOperationId}`;
            $confirmSubmit.disabled = false;
            $confirmCancel.disabled = !known;
            $confirmSubmit.innerHTML = `${icon('refresh')} بررسی و تلاش مجدد`;
        }
    });
    recover();
}
