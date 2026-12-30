const initializeKanbanBoard = () => {
    const kanbanBoard = document.querySelector('[data-kanban-board]');

    if (!kanbanBoard || kanbanBoard.dataset.kanbanInitialized === 'true') {
        return;
    }

    kanbanBoard.dataset.kanbanInitialized = 'true';
    const errorMessage = document.querySelector('[data-kanban-error]');
    const photoStatuses = new Set(['selesai']);
    const reopeningStatuses = new Set(['plan', 'proses']);
    let draggedTask = null;

    const isReopening = (fromStatus, toStatus) => (
        fromStatus === 'selesai' && reopeningStatuses.has(toStatus)
    );

    const requiresPhoto = (fromStatus, toStatus) => (
        photoStatuses.has(toStatus) && !isReopening(fromStatus, toStatus)
    );

    const updateColumnCount = (column) => {
        const count = column.querySelectorAll('[data-kanban-task]').length;
        const badge = column.closest('.kanban-column')?.querySelector('[data-kanban-count]');

        if (badge) {
            badge.textContent = String(count);
        }
    };

    const showError = (message) => {
        errorMessage.textContent = message;
        errorMessage.hidden = false;
    };

    const updatePhotoPicker = (form, status) => {
        const task = form.closest('[data-kanban-task]');
        const picker = form.querySelector('[data-kanban-photo-picker]');
        const photo = form.querySelector('[data-kanban-photo]');
        const isRequired = requiresPhoto(task.dataset.status, status);

        picker.hidden = !isRequired;
        photo.required = isRequired;
    };

    const requestReopenReason = () => new Promise((resolve) => {
        const dialog = document.querySelector('[data-kanban-reopen-dialog]');
        const form = dialog?.querySelector('[data-kanban-reopen-form]');
        const input = dialog?.querySelector('[data-kanban-reopen-reason]');
        const cancel = dialog?.querySelector('[data-kanban-reopen-cancel]');

        if (!(dialog instanceof HTMLDialogElement)
            || !(form instanceof HTMLFormElement)
            || !(input instanceof HTMLTextAreaElement)
            || !(cancel instanceof HTMLButtonElement)) {
            resolve(null);
            return;
        }

        input.value = '';
        const submitReason = (event) => {
            event.preventDefault();
            const reason = input.value.trim();
            if (!reason) {
                input.setCustomValidity('Alasan wajib diisi.');
                input.reportValidity();
                return;
            }

            dialog.close('save');
        };
        const clearReasonError = () => input.setCustomValidity('');
        const cancelDialog = () => dialog.close('cancel');
        const finish = () => {
            form.removeEventListener('submit', submitReason);
            input.removeEventListener('input', clearReasonError);
            cancel.removeEventListener('click', cancelDialog);
            resolve(dialog.returnValue === 'save' ? input.value.trim() : null);
        };

        form.addEventListener('submit', submitReason);
        input.addEventListener('input', clearReasonError);
        cancel.addEventListener('click', cancelDialog);
        dialog.addEventListener('close', finish, { once: true });
        dialog.showModal();
        input.focus();
    });

    const updateTaskStatus = async (form, status) => {
        const task = form.closest('[data-kanban-task]');
        const originalStatus = task.dataset.status;
        const token = document.querySelector('meta[name="csrf-token"]')?.content;
        const button = form.querySelector('button[type="submit"]');
        const reasonInput = form.querySelector('[data-kanban-reason]');

        if (!token) {
            showError('Token keamanan tidak tersedia. Muat ulang halaman lalu coba lagi.');
            return false;
        }

        if (status === originalStatus) {
            updatePhotoPicker(form, status);
            return true;
        }

        reasonInput.value = '';
        if (isReopening(originalStatus, status)) {
            const reason = await requestReopenReason();
            if (reason === null) {
                form.querySelector('[data-kanban-status]').value = originalStatus;
                updatePhotoPicker(form, originalStatus);
                return false;
            }

            reasonInput.value = reason;
        }

        const photo = form.querySelector('[data-kanban-photo]');
        if (requiresPhoto(originalStatus, status) && photo.files.length === 0) {
            updatePhotoPicker(form, status);
            showError('Foto wajib dipilih untuk status ini.');
            photo.focus();
            return false;
        }

        errorMessage.hidden = true;
        button.disabled = true;
        task.setAttribute('aria-busy', 'true');

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': token,
                },
                body: new FormData(form),
            });
            const result = await response.json();

            if (!response.ok) {
                const validationMessage = Object.values(result.errors ?? {}).flat()[0];
                throw new Error(validationMessage ?? result.message ?? 'Status tugas gagal diperbarui.');
            }

            const destination = kanbanBoard.querySelector(`[data-kanban-column="${result.task.status}"]`);
            if (!destination) {
                throw new Error('Kolom tujuan tidak ditemukan. Muat ulang halaman untuk menyegarkan papan.');
            }

            task.dataset.status = result.task.status;
            form.querySelector('[data-kanban-status]').value = result.task.status;
            const statusLabel = task.querySelector('.kanban-task-status-label');
            statusLabel.textContent = result.task.status_label;
            statusLabel.classList.toggle('is-reopened', result.task.is_reopened);
            reasonInput.value = '';
            updatePhotoPicker(form, result.task.status);
            destination.append(task);
            updateColumnCount(destination);

            const previousColumn = kanbanBoard.querySelector(`[data-kanban-column="${originalStatus}"]`);
            if (previousColumn && previousColumn !== destination) {
                updateColumnCount(previousColumn);
            }

            if (result.task.status_change) {
                let history = task.querySelector('.kanban-status-history');
                if (!history) {
                    history = document.createElement('div');
                    history.className = 'kanban-status-history';
                    const heading = document.createElement('strong');
                    heading.textContent = 'Riwayat perubahan';
                    history.append(heading);
                    history.append(document.createElement('ul'));
                    task.insertBefore(history, form);
                }

                const item = document.createElement('li');
                const transition = document.createElement('span');
                transition.textContent = `${result.task.status_change.from_status_label} → ${result.task.status_change.to_status_label}`;
                const details = document.createElement('small');
                details.textContent = `${result.task.status_change.changed_by} · ${result.task.status_change.changed_at}`;
                item.append(transition, details);

                if (result.task.status_change.reason) {
                    const reason = document.createElement('span');
                    reason.className = 'kanban-status-reason';
                    reason.textContent = `Alasan: ${result.task.status_change.reason}`;
                    item.append(reason);
                }

                if (result.task.status_change.photo_url) {
                    const photoLink = document.createElement('a');
                    photoLink.href = result.task.status_change.photo_url;
                    photoLink.target = '_blank';
                    photoLink.rel = 'noopener';
                    photoLink.textContent = 'Lihat foto';
                    item.append(photoLink);
                }

                history.querySelector('ul').append(item);
            }

            return true;
        } catch (error) {
            reasonInput.value = '';
            updatePhotoPicker(form, status);
            showError(error.message || 'Status tugas gagal diperbarui.');
            return false;
        } finally {
            button.disabled = false;
            task.removeAttribute('aria-busy');
        }
    };

    kanbanBoard.addEventListener('dragstart', (event) => {
        const task = event.target.closest('[data-kanban-task]');

        if (!task) {
            return;
        }

        draggedTask = task;
        task.classList.add('is-dragging');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', task.dataset.statusUrl);
    });

    kanbanBoard.addEventListener('dragend', () => {
        draggedTask?.classList.remove('is-dragging');
        draggedTask = null;
    });

    kanbanBoard.addEventListener('dragover', (event) => {
        if (event.target.closest('[data-kanban-column]')) {
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
        }
    });

    kanbanBoard.addEventListener('drop', (event) => {
        const column = event.target.closest('[data-kanban-column]');

        if (!column || !draggedTask) {
            return;
        }

        event.preventDefault();
        const form = draggedTask.querySelector('[data-kanban-status-form]');
        form.querySelector('[data-kanban-status]').value = column.dataset.kanbanColumn;
        form.requestSubmit();
    });

    kanbanBoard.querySelectorAll('[data-kanban-status-form]').forEach((form) => {
        const status = form.querySelector('[data-kanban-status]');
        updatePhotoPicker(form, status.value);
        status.addEventListener('change', () => updatePhotoPicker(form, status.value));
    });

    kanbanBoard.addEventListener('submit', (event) => {
        const form = event.target.closest('[data-kanban-status-form]');

        if (!form) {
            return;
        }

        event.preventDefault();
        updateTaskStatus(form, form.querySelector('[data-kanban-status]').value);
    });
};

document.addEventListener('pilar:navigated', initializeKanbanBoard);
initializeKanbanBoard();
