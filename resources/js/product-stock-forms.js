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
