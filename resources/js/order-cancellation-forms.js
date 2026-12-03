const updateCancellationStockFields = (form) => {
    const decision = form.querySelector('[data-cancellation-decision]');
    const stockFields = form.querySelector('[data-cancellation-stock-fields]');
    const quantity = stockFields?.querySelector('[name="stock_factory_quantity"]');
    const stage = stockFields?.querySelector('[data-cancellation-stock-stage]');
    const stageFields = stockFields?.querySelector('[data-cancellation-stock-stage-fields]');
    const useStock = decision?.value === 'stock';

    if (!(stockFields instanceof HTMLElement) || !(quantity instanceof HTMLInputElement)) {
        return;
    }

    stockFields.hidden = !useStock;
    quantity.disabled = !useStock;
    quantity.required = useStock;

    if (stage instanceof HTMLSelectElement) {
        stage.disabled = !useStock || Number(quantity.max) === 0;
        stage.required = useStock && Number(quantity.max) > 0;
    }

    if (stageFields instanceof HTMLElement) {
        stageFields.hidden = Number(quantity.max) === 0;
    }
};

document.querySelectorAll('[data-cancellation-decision]').forEach((decision) => {
    if (decision instanceof HTMLSelectElement && decision.form instanceof HTMLFormElement) {
        updateCancellationStockFields(decision.form);
    }
});

document.addEventListener('change', (event) => {
    if (event.target instanceof HTMLSelectElement
        && event.target.matches('[data-cancellation-decision]')
        && event.target.form) {
        updateCancellationStockFields(event.target.form);
    }
});
