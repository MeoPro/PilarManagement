const previewUrls = new WeakMap();

const imageDialogId = 'order-image-lightbox';

const openImageLightbox = (image) => {
    let overlay = document.getElementById(imageDialogId);
    if (!overlay) {
        overlay = document.createElement('div');
        overlay.id = imageDialogId;
        overlay.className = 'order-image-lightbox';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.setAttribute('aria-label', 'Pratinjau gambar');
        overlay.hidden = true;
        overlay.innerHTML = `
            <button type="button" class="order-image-lightbox-close" aria-label="Tutup gambar">×</button>
            <img alt="">
        `;
        document.body.append(overlay);
        overlay.querySelector('.order-image-lightbox-close').addEventListener('click', () => {
            overlay.hidden = true;
        });
        overlay.addEventListener('click', (event) => {
            if (event.target === overlay) {
                overlay.hidden = true;
            }
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                overlay.hidden = true;
            }
        });
    }

    const fullImage = overlay.querySelector('img');
    fullImage.src = image.currentSrc || image.src;
    fullImage.alt = image.alt;
    overlay.hidden = false;
};

window.openOrderImagePopup = (button) => {
    const image = button?.querySelector('img');
    if (image) {
        openImageLightbox(image);
    }
};

const clearPreviewUrls = (preview) => {
    const urls = previewUrls.get(preview) ?? [];
    urls.forEach((url) => URL.revokeObjectURL(url));
    previewUrls.delete(preview);
};

const updateStatusPhotoPreview = (input) => {
    const preview = input.closest('[data-photo-management-row]')?.querySelector('[data-status-photo-preview]')
        ?? input.closest('td')?.querySelector('[data-status-photo-preview]');
    if (!preview) {
        return;
    }

    const selectedFiles = [...(input.files ?? [])];
    const maxFiles = Number.parseInt(input.dataset.maxFiles ?? '', 10);
    if (Number.isInteger(maxFiles) && selectedFiles.length > maxFiles) {
        input.value = '';
        clearPreviewUrls(preview);
        preview.replaceChildren();
        preview.hidden = true;

        const feedback = input.closest('form')?.querySelector('[data-factory-feedback]');
        if (feedback) {
            feedback.textContent = `Kapasitas tersisa ${maxFiles} foto. Hapus foto lama atau pilih maksimal ${maxFiles} foto.`;
            feedback.classList.add('error');
            feedback.hidden = false;
            feedback.setAttribute('role', 'alert');
        }

        return;
    }

    clearPreviewUrls(preview);
    preview.replaceChildren();

    const files = selectedFiles.slice(0, 10);
    files.forEach((file) => {
        if (!file.type.startsWith('image/')) {
            return;
        }

        const url = URL.createObjectURL(file);
        const image = document.createElement('img');
        image.src = url;
        image.alt = `Pratinjau foto dipilih ${file.name}`;
        preview.append(image);
    });

    previewUrls.set(preview, [...preview.querySelectorAll('img')].map((image) => image.src));
    preview.hidden = preview.childElementCount === 0;

    const emptyFactoryImageLabel = input.closest('td')?.querySelector('[data-factory-empty-image]');
    if (emptyFactoryImageLabel) {
        const hasSavedFactoryImage = input.closest('td')?.querySelector('[data-factory-saved-image]');
        emptyFactoryImageLabel.hidden = preview.childElementCount > 0 || Boolean(hasSavedFactoryImage);
    }
};

document.addEventListener('change', (event) => {
    if (event.target instanceof HTMLInputElement && event.target.matches('[data-status-photo-input]')) {
        updateStatusPhotoPreview(event.target);
    }
});

document.addEventListener('change', (event) => {
    const statusSelect = event.target.closest('[data-status-photo-select]');
    if (!statusSelect || statusSelect.value !== 'Produksi') {
        return;
    }

    const form = statusSelect.closest('form');
    const paidPercentage = Number(form?.dataset.orderPaidPercentage ?? 100);
    if (paidPercentage < 10) {
        statusSelect.value = statusSelect.dataset.originalStatus || 'None';
        alert('DP minimal 10% untuk mulai produksi.');
    }
});

document.addEventListener('click', (event) => {
    const pbToggle = event.target.closest('[data-pb-mockup-toggle]');
    if (pbToggle) {
        const gallery = pbToggle.closest('[data-order-product-row]')?.querySelector('[data-order-product-gallery]');
        if (!gallery) {
            return;
        }
        const isExpanded = pbToggle.getAttribute('aria-expanded') !== 'true';
        gallery.querySelectorAll('[data-additional-pb-mockup]').forEach((image) => {
            image.hidden = !isExpanded;
        });
        pbToggle.setAttribute('aria-expanded', String(isExpanded));
        pbToggle.textContent = isExpanded ? 'Sembunyikan PB' : 'Gambar lain PB';
        return;
    }

    const factoryToggle = event.target.closest('[data-factory-mockup-toggle]');
    if (factoryToggle) {
        const row = factoryToggle.closest('[data-order-product-row], [data-factory-work-row]');
        const gallery = row?.querySelector('[data-order-product-gallery]');
        if (!gallery) {
            return;
        }
        const isExpanded = factoryToggle.getAttribute('aria-expanded') !== 'true';
        gallery.querySelectorAll('[data-additional-factory-mockup]').forEach((image) => {
            image.hidden = !isExpanded;
        });
        factoryToggle.setAttribute('aria-expanded', String(isExpanded));
        factoryToggle.textContent = isExpanded ? 'Sembunyikan PF' : 'Gambar lain PF';
        return;
    }

    const image = event.target.closest('.order-mockup-gallery img, .order-status-photo-preview img, .order-product-inline-images img');
    if (image?.closest('[data-open-order-image]')) {
        return;
    }
    if (image) {
        openImageLightbox(image);
    }
});

document.addEventListener('pilar:navigated', () => {
    document.querySelectorAll('[data-status-photo-input]').forEach(updateStatusPhotoPreview);
});

const initializeProductionDepositGuard = () => {
    document.querySelectorAll('[data-status-photo-select]').forEach((statusSelect) => {
        const form = statusSelect.closest('.order-edit-page')?.querySelector('[data-order-paid-percentage]')
            ? statusSelect.closest('form')
            : null;
        const paidPercentage = Number(form?.dataset.orderPaidPercentage ?? 100);
        if (paidPercentage >= 10) {
            return;
        }

        const row = statusSelect.closest('tr');
        const photoInput = row?.querySelector('[data-status-photo-input]');
        if (photoInput) {
            photoInput.disabled = true;
            photoInput.closest('label')?.setAttribute('aria-disabled', 'true');
        }
    });
};

document.addEventListener('pilar:navigated', initializeProductionDepositGuard);
initializeProductionDepositGuard();
