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
