const stockLossProductSelect = document.querySelector('[data-stock-loss-product]');
const stockLossStageSelect = document.querySelector('[data-stock-loss-stage]');
const stockLossStageValue = document.querySelector('[data-stock-loss-stage-value]');

if (stockLossProductSelect instanceof HTMLSelectElement
    && stockLossStageSelect instanceof HTMLSelectElement
    && stockLossStageValue instanceof HTMLInputElement) {
    const stockStageLabels = {
        finished: 'Selesai finishing',
        raw: 'Mentah / belum finishing',
    };

    const updateStockLossStageOptions = () => {
        const selectedProduct = stockLossProductSelect.selectedOptions[0];
        const availableStages = (selectedProduct?.dataset.stockStages ?? '')
            .split(',')
            .filter((stage) => Object.prototype.hasOwnProperty.call(stockStageLabels, stage));
        const previouslySelectedStage = stockLossStageSelect.value
            || stockLossStageSelect.dataset.initialStage
            || '';

        stockLossStageSelect.replaceChildren();

        if (availableStages.length === 0) {
            const placeholder = document.createElement('option');
            placeholder.value = '';
            placeholder.textContent = selectedProduct?.value
                ? 'Stok produk tidak tersedia'
                : 'Pilih produk terlebih dahulu';
            stockLossStageSelect.append(placeholder);
            stockLossStageSelect.disabled = true;
            stockLossStageSelect.required = false;
            stockLossStageValue.value = '';

            return;
        }

        availableStages.forEach((stage) => {
            const option = document.createElement('option');
            option.value = stage;
            option.textContent = stockStageLabels[stage];
            stockLossStageSelect.append(option);
        });

        stockLossStageSelect.value = availableStages.includes(previouslySelectedStage)
            ? previouslySelectedStage
            : availableStages[0];
        stockLossStageSelect.disabled = availableStages.length === 1;
        stockLossStageSelect.required = availableStages.length > 1;
        stockLossStageValue.value = stockLossStageSelect.value;
    };

    stockLossProductSelect.addEventListener('change', updateStockLossStageOptions);
    stockLossStageSelect.addEventListener('change', () => {
        stockLossStageValue.value = stockLossStageSelect.value;
    });
    updateStockLossStageOptions();
}

const updateDestinationStage = (form) => {
    const sourceStage = form.querySelector('[data-stock-source-stage]');
    const destinationStage = form.querySelector('[data-stock-destination-stage]');

    if (sourceStage instanceof HTMLSelectElement
        && destinationStage instanceof HTMLSelectElement
        && !destinationStage.dataset.userSelected) {
        destinationStage.value = sourceStage.value;
    }
};

document.querySelectorAll('[data-stock-transfer-form]').forEach(updateDestinationStage);

const sourceSelect = document.querySelector('[data-stock-entry-source]');
const subcontractorField = document.querySelector('[data-stock-entry-subcontractor-field]');
const subcontractorSelect = document.querySelector('[data-stock-entry-subcontractor]');

if (sourceSelect instanceof HTMLSelectElement
    && subcontractorField instanceof HTMLElement
    && subcontractorSelect instanceof HTMLSelectElement) {
    const updateSubcontractorField = () => {
        const isSubcontractorSource = sourceSelect.value === 'subcontractor';
        subcontractorField.hidden = !isSubcontractorSource;
        subcontractorSelect.disabled = !isSubcontractorSource;
        subcontractorSelect.required = isSubcontractorSource;

        if (!isSubcontractorSource) {
            subcontractorSelect.value = '';
        }
    };

    sourceSelect.addEventListener('change', updateSubcontractorField);
    updateSubcontractorField();
}

document.addEventListener('change', (event) => {
    if (!(event.target instanceof HTMLSelectElement)) {
        return;
    }

    const form = event.target.closest('[data-stock-transfer-form]');
    if (!form) {
        return;
    }

    if (event.target.matches('[data-stock-destination-stage]')) {
        event.target.dataset.userSelected = 'true';
        return;
    }

    if (event.target.matches('[data-stock-source-stage]')) {
        updateDestinationStage(form);
    }
});
