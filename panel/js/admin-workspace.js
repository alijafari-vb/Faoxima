'use strict';

const period = document.querySelector('[data-report-period]');
if (period) {
    const customDates = period.form.querySelectorAll('[data-report-custom]');
    const showCustomDates = () => {
        for (const field of customDates) {
            field.hidden = period.value !== 'custom';
            field.querySelector('input').required = !field.hidden;
        }
    };
    period.addEventListener('change', showCustomDates);
    showCustomDates();
}
