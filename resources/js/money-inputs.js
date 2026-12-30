const initializeMoneyInputs = () => {
    document.querySelectorAll('[data-money-input]').forEach((input) => {
        if (input.dataset.moneyInputInitialized === 'true') {
            return;
        }

        const formatCurrency = (trimTrailingZeroes = false) => {
            if (input.hasAttribute('data-money-integer')) {
                const digits = input.value.replace(/\D/g, '');
                input.value = digits.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
                return;
            }

            const parts = input.value.replace(/[^\d.]/g, '').split('.');
            const whole = parts.shift() ?? '';
            const fraction = parts.join('').slice(0, 2);
            const displayFraction = trimTrailingZeroes ? fraction.replace(/0+$/, '') : fraction;
            const keepDecimal = input.value.includes('.') && (!trimTrailingZeroes || displayFraction !== '');

            input.value = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',')
                + (keepDecimal ? `.${displayFraction}` : '');
        };

        input.addEventListener('input', () => formatCurrency());
        input.addEventListener('blur', () => formatCurrency(true));
        input.dataset.moneyInputInitialized = 'true';
        formatCurrency(true);
    });
};

document.addEventListener('focusin', (event) => {
    const input = event.target;
    if (!(input instanceof HTMLInputElement) || !input.matches('[data-clear-zero-on-focus]')) {
        return;
    }

    const normalizedValue = input.value.replace(/,/g, '').trim();
    if (!/^0+(?:\.0+)?$/.test(normalizedValue)) {
        return;
    }

    input.dataset.zeroClearedOnFocus = 'true';
    input.value = '';
});

document.addEventListener('focusout', (event) => {
    const input = event.target;
    if (
        !(input instanceof HTMLInputElement)
        || input.dataset.zeroClearedOnFocus !== 'true'
    ) {
        return;
    }

    delete input.dataset.zeroClearedOnFocus;

    if (input.value.trim() === '') {
        input.value = '0';
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }
});

document.addEventListener('pilar:navigated', initializeMoneyInputs);
initializeMoneyInputs();
