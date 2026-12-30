document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element)) {
        return;
    }

    const trigger = event.target.closest('[data-piecework-action]');
    const dialog = document.querySelector('[data-piecework-action-dialog]');
    const form = dialog?.querySelector('[data-piecework-action-form]');

    if (trigger && dialog instanceof HTMLDialogElement && form instanceof HTMLFormElement) {
        const action = trigger.dataset.pieceworkAction;
        const context = trigger.dataset.pieceworkContext ?? 'borongan';
        const isCancellation = action === 'cancel';
        const isDamage = action === 'damage';
        const isCompletion = action === 'complete';
        const remaining = Math.max(Number.parseInt(trigger.dataset.pieceworkRemaining ?? '0', 10) || 0, 0);
        const quantity = form.querySelector('[data-piecework-action-quantity]');
        const quality = form.querySelector('[data-piecework-quality]');
        const cancellationReasonField = form.querySelector('[data-piecework-cancellation-reason-field]');
        const cancellationReason = form.querySelector('[data-piecework-cancellation-reason]');
        const note = form.querySelector('[data-piecework-action-note]');
        const methodOverride = form.querySelector('[data-piecework-method]');
        const fillAllButton = form.querySelector('[data-piecework-fill-all]');

        if (!(quantity instanceof HTMLInputElement)
            || !(quality instanceof HTMLSelectElement)
            || !(cancellationReasonField instanceof HTMLElement)
            || !(cancellationReason instanceof HTMLSelectElement)
            || !(note instanceof HTMLTextAreaElement)
            || !(methodOverride instanceof HTMLInputElement)) {
            return;
        }

        form.action = trigger.dataset.pieceworkUrl;
        methodOverride.disabled = !isCompletion;
        methodOverride.value = isCompletion ? 'PATCH' : '';
        quantity.min = isDamage ? '1' : (remaining === 0 ? '0' : '1');
        quantity.max = isDamage ? '1' : String(remaining);
        quantity.value = isDamage ? '1' : (remaining === 0 ? '0' : '');
        quantity.readOnly = isDamage;
        form.querySelector('[data-piecework-action-title]').textContent = isCancellation
            ? `Batalkan tugas ${context}`
            : (isDamage ? 'Catat produk rusak' : `Selesaikan tugas ${context}`);
        form.querySelector('[data-piecework-action-product]').textContent = trigger.dataset.pieceworkProduct;
        form.querySelector('[data-piecework-quantity-label]').textContent = isCancellation
            ? 'Jumlah yang dibatalkan'
            : (isDamage ? 'Jumlah rusak' : 'Jumlah yang diselesaikan');
        form.querySelector('[data-piecework-action-submit]').textContent = isCancellation
            ? 'Konfirmasi pembatalan'
            : (isDamage ? 'Catat kerusakan' : 'Konfirmasi penyelesaian');
        note.required = false;
        cancellationReasonField.hidden = !isCancellation;
        cancellationReason.disabled = !isCancellation;
        cancellationReason.required = isCancellation;
        quality.disabled = isCancellation || isDamage;
        quality.required = !isCancellation && !isDamage;
        form.querySelector('[data-piecework-quality-field]').hidden = isCancellation || isDamage;
        form.querySelector('[data-piecework-note-label]').textContent = isCancellation
            ? 'Catatan tambahan (opsional)'
            : (isDamage ? 'Catatan kerusakan (opsional)' : 'Catatan penyelesaian (opsional)');
        fillAllButton.hidden = isDamage;

        if (!dialog.open) {
            dialog.showModal();
        }

        quantity.focus();
        return;
    }

    const fillAllButton = event.target.closest('[data-piecework-fill-all]');
    if (fillAllButton) {
        const activeDialog = fillAllButton.closest('dialog');
        const quantity = activeDialog?.querySelector('[data-piecework-action-quantity]');
        if (quantity instanceof HTMLInputElement) {
            quantity.value = quantity.max;
        }

        return;
    }

    const closeButton = event.target.closest('[data-piecework-action-close]');
    if (closeButton) {
        const activeDialog = closeButton.closest('dialog');
        if (activeDialog instanceof HTMLDialogElement) {
            activeDialog.close();
        }
    }
});

document.addEventListener('click', (event) => {
    if (event.target instanceof HTMLDialogElement
        && event.target.matches('[data-piecework-action-dialog]')) {
        event.target.close();
    }
});

document.addEventListener('close', (event) => {
    if (!(event.target instanceof HTMLDialogElement)
        || !event.target.matches('[data-piecework-action-dialog]')) {
        return;
    }

    const form = event.target.querySelector('[data-piecework-action-form]');
    const methodOverride = form?.querySelector('[data-piecework-method]');
    if (form instanceof HTMLFormElement && methodOverride instanceof HTMLInputElement) {
        form.reset();
        methodOverride.disabled = true;
    }
}, true);
