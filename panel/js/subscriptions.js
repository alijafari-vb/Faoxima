const subscriptionLink = document.getElementById('subscription-url');
const copySubscription = document.querySelector('[data-copy-subscription]');

copySubscription?.addEventListener('click', async () => {
    try {
        await navigator.clipboard.writeText(subscriptionLink.value);
        copySubscription.textContent = 'کپی شد';
    } catch {
        subscriptionLink.focus();
        subscriptionLink.select();
    }
});

const operationForm = document.querySelector('[data-subscription-action]');
const operation = operationForm?.elements.operation;
const amountGroup = operationForm?.querySelector('[data-subscription-amount]');
if (operation && amountGroup) {
    const updateAmount = () => {
        const needsAmount = ['vol', 'days'].includes(operation.value);
        amountGroup.hidden = !needsAmount;
        amountGroup.querySelector('input').required = needsAmount;
        amountGroup.querySelector('span').textContent = operation.value === 'vol' ? 'مقدار (گیگابایت)' : 'مقدار (روز)';
    };
    operation.addEventListener('change', updateAmount);
    updateAmount();
}
