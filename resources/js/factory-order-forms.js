const findOrderItemRow = (selector, itemId) => [...document.querySelectorAll(selector)]
    .find((row) => row.dataset.orderItemId === String(itemId));

const createFactoryMockupItem = (imageUrl, imageIndex, productName) => {
    const item = document.createElement('div');
    item.className = imageIndex === 0
        ? 'order-mockup-item'
        : 'order-mockup-item order-mockup-additional-pf';
    if (imageIndex === 0) {
        item.dataset.factoryMockup = '';
    } else {
        item.dataset.additionalFactoryMockup = '';
        item.hidden = true;
    }

    const label = document.createElement('span');
    label.textContent = 'Gambar 2 · Mockup PF';

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'order-mockup-image-button';
    button.dataset.openOrderImage = '';
    button.setAttribute('aria-label', `Buka gambar PF ${productName}`);
    button.addEventListener('click', () => window.openOrderImagePopup(button));

    const image = document.createElement('img');
    image.className = 'product-catalog-photo product-catalog-photo-large';
    image.src = imageUrl;
    image.alt = `Gambar kerja PF ${productName}`;
    if (imageIndex === 0) {
        image.dataset.factoryImage = '';
        button.dataset.factoryImageLink = '';
    }

    button.append(image);
    item.append(label, button);

    return item;
};

const createFactoryWorkImageItem = (imageUrl, imageIndex, productName, deleteUrl, imageCount) => {
    const item = createFactoryMockupItem(imageUrl, imageIndex, productName);
    const image = item.querySelector('img');
    image.dataset.factorySavedImage = '';

    if (deleteUrl) {
        const form = document.createElement('form');
        form.action = deleteUrl;
        form.method = 'POST';
        form.dataset.factoryImageDelete = '';
        form.dataset.confirmMessage = 'Hapus gambar PF ini dari order dan katalog produk?';

        const token = document.querySelector('meta[name="csrf-token"]')?.content;
        if (token) {
            const csrfInput = document.createElement('input');
            csrfInput.type = 'hidden';
            csrfInput.name = '_token';
            csrfInput.value = token;
            form.append(csrfInput);
        }

        const methodInput = document.createElement('input');
        methodInput.type = 'hidden';
        methodInput.name = '_method';
        methodInput.value = 'DELETE';
        form.append(methodInput);

        const deleteButton = document.createElement('button');
        deleteButton.type = 'submit';
        deleteButton.className = 'icon-button delete-button';
        deleteButton.setAttribute('aria-label', `Hapus gambar PF ${productName}`);
        deleteButton.title = 'Hapus gambar PF';
        const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        icon.setAttribute('class', 'nav-icon');
        icon.setAttribute('viewBox', '0 0 24 24');
        icon.setAttribute('fill', 'none');
        icon.setAttribute('stroke', 'currentColor');
        icon.setAttribute('stroke-width', '1.7');
        icon.setAttribute('stroke-linecap', 'round');
        icon.setAttribute('stroke-linejoin', 'round');
        icon.setAttribute('aria-hidden', 'true');
        const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        path.setAttribute('d', 'M4 7h16M10 11v6M14 11v6M5 7l1 14h12l1-14M9 7V4h6v3');
        icon.append(path);
        deleteButton.append(icon);
        form.append(deleteButton);
        item.append(form);
    }

    if (imageIndex === 0 && imageCount > 1) {
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'btn order-mockup-gallery-toggle';
        toggle.dataset.factoryMockupToggle = '';
        toggle.setAttribute('aria-expanded', 'false');
        toggle.textContent = 'Gambar lain PF';
        item.append(toggle);
    }

    return item;
};

const updateFactoryImagePreview = (preview, payload, altText) => {
    let link = preview.querySelector('[data-factory-image-link]');
    let image = preview.querySelector('[data-factory-image]');
    let emptyLabel = preview.querySelector('[data-factory-empty-image]');

    if (!link) {
        link = document.createElement('button');
        link.type = 'button';
        link.className = 'order-mockup-image-button';
        link.dataset.factoryImageLink = '';
        link.dataset.openOrderImage = '';
        link.addEventListener('click', () => window.openOrderImagePopup(link));
        image = document.createElement('img');
        image.className = 'product-catalog-photo product-catalog-photo-large';
        image.dataset.factoryImage = '';
        link.append(image);
        preview.prepend(link);
    }

    if (!emptyLabel && !preview.matches('[data-factory-mockup]')) {
        emptyLabel = document.createElement('span');
        emptyLabel.className = 'muted';
        emptyLabel.dataset.factoryEmptyImage = '';
        preview.append(emptyLabel);
    }

    const imageUrl = payload.factory_drawing_url;
    if (imageUrl) {
        link.hidden = false;
        image.src = imageUrl;
        image.alt = altText;
    } else {
        link.hidden = true;
        image.removeAttribute('src');
        image.alt = '';
    }

    const factoryMockup = preview.closest('[data-factory-mockup]');
    if (factoryMockup) {
        factoryMockup.hidden = !imageUrl;
        const deleteForm = factoryMockup.querySelector('[data-factory-image-delete]');
        if (deleteForm) {
            deleteForm.hidden = !imageUrl;
        }
    }

    if (emptyLabel) {
        emptyLabel.textContent = payload.factory_drawing_empty_label;
        emptyLabel.hidden = Boolean(imageUrl);
    }
};

const updateFactoryMockupGallery = (productRow, payload) => {
    const gallery = productRow.querySelector('[data-order-product-gallery]');
    if (!gallery) {
        return;
    }

    let factoryGroup = gallery.querySelector('[data-factory-mockup-group]');
    if (!factoryGroup) {
        factoryGroup = document.createElement('div');
        factoryGroup.className = 'order-mockup-image-group order-pf-image-group';
        factoryGroup.dataset.factoryMockupGroup = '';
        gallery.append(factoryGroup);
    }

    const imageUrls = payload.factory_drawing_urls
        ?? (payload.factory_drawing_url ? [payload.factory_drawing_url] : []);
    factoryGroup.querySelectorAll('[data-additional-factory-mockup]').forEach((item) => item.remove());
    const emptyGalleryLabel = gallery.querySelector('[data-no-mockup]');
    if (emptyGalleryLabel) {
        emptyGalleryLabel.hidden = imageUrls.length > 0;
    }

    let firstImage = factoryGroup.querySelector('[data-factory-mockup]');
    if (!firstImage && imageUrls.length > 0) {
        firstImage = createFactoryMockupItem(
            imageUrls[0],
            0,
            productRow.dataset.orderProductName,
        );
        factoryGroup.append(firstImage);
    }
    if (firstImage) {
        firstImage.hidden = imageUrls.length === 0;
        if (imageUrls.length > 0) {
            updateFactoryImagePreview(firstImage, {
                ...payload,
                factory_drawing_url: imageUrls[0],
            }, `Gambar kerja PF ${productRow.dataset.orderProductName}`);
        }

        let toggle = factoryGroup.querySelector('[data-factory-mockup-toggle]');
        if (imageUrls.length > 1 && !toggle) {
            toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'btn order-mockup-gallery-toggle';
            toggle.dataset.factoryMockupToggle = '';
            factoryGroup.append(toggle);
        }
        if (toggle) {
            toggle.hidden = imageUrls.length < 2;
            toggle.setAttribute('aria-expanded', 'false');
            toggle.textContent = 'Gambar lain PF';
        }
    }

    imageUrls.slice(1).forEach((imageUrl, index) => {
        factoryGroup.append(createFactoryMockupItem(
            imageUrl,
            index + 1,
            productRow.dataset.orderProductName,
        ));
    });

    const toggle = productRow.querySelector('[data-factory-mockup-toggle]');
    if (toggle) {
        toggle.hidden = imageUrls.length < 2;
        toggle.setAttribute('aria-expanded', 'false');
        toggle.textContent = 'Gambar lain PF';
    }
};

const updateFactoryWorkGallery = (workRow, payload) => {
    const preview = workRow.querySelector('[data-factory-image-preview]');
    const gallery = preview?.querySelector('[data-factory-work-gallery]');
    const emptyLabel = preview?.querySelector('[data-factory-empty-image]');
    if (!gallery) {
        return;
    }

    const imageUrls = payload.factory_drawing_urls
        ?? (payload.factory_drawing_url ? [payload.factory_drawing_url] : []);
    const deleteUrls = payload.factory_drawing_delete_urls ?? [];
    gallery.replaceChildren();

    imageUrls.forEach((imageUrl, index) => {
        gallery.append(createFactoryWorkImageItem(
            imageUrl,
            index,
            workRow.dataset.orderProductName,
            deleteUrls[index],
            imageUrls.length,
        ));
    });

    if (emptyLabel) {
        emptyLabel.textContent = payload.factory_drawing_empty_label;
        emptyLabel.hidden = imageUrls.length > 0;
    }

    const fileInput = workRow.querySelector('.factory-data-form [data-status-photo-input]');
    const filePicker = fileInput?.closest('.factory-image-picker');
    const filePickerButton = filePicker?.querySelector('[data-factory-file-trigger]');
    const fileCountHint = fileInput?.closest('.factory-image-upload')?.querySelector(':scope > span');
    if (fileInput && filePickerButton && fileCountHint) {
        const imageCount = imageUrls.length;
        const remainingCount = Math.max(0, 10 - imageCount);
        fileInput.dataset.maxFiles = String(remainingCount);
        fileInput.disabled = remainingCount === 0;
        filePickerButton.disabled = remainingCount === 0;
        fileCountHint.textContent = remainingCount === 0
            ? 'Hapus salah satu foto untuk menambahkan foto lagi.'
            : `${imageCount}/10 foto · Maks. 5 MB/foto`;
    }
};

document.addEventListener('click', (event) => {
    const trigger = event.target.closest('[data-factory-file-trigger]');
    const fileInput = trigger?.closest('.factory-image-picker')?.querySelector('[data-status-photo-input]');
    if (fileInput && !fileInput.disabled) {
        fileInput.click();
    }
});

const updateFactoryOrderView = (itemId, payload) => {
    const productRow = findOrderItemRow('[data-order-product-row]', itemId);
    if (productRow) {
        updateFactoryMockupGallery(productRow, payload);

        const emptyMockup = productRow.querySelector('[data-no-mockup]');
        const gallery = productRow.querySelector('[data-order-product-gallery]');
        if (emptyMockup && gallery) {
            emptyMockup.hidden = Boolean(gallery.querySelector('.order-mockup-item:not([hidden])'));
        }

        const status = productRow.querySelector('[data-factory-summary-status]');
        if (status) {
            status.textContent = payload.factory_status_label;
        }
        const unitPrice = productRow.querySelector('[data-factory-unit-price]');
        const totalPrice = productRow.querySelector('[data-factory-total-price]');
        if (unitPrice) {
            unitPrice.textContent = payload.factory_sale_price_label;
        }
        if (totalPrice) {
            totalPrice.textContent = payload.factory_total_price_label;
        }
    }

    const workRow = findOrderItemRow('[data-factory-work-row]', itemId);
    if (workRow) {
        updateFactoryWorkGallery(workRow, payload);
        const progressLabel = workRow.querySelector('[data-factory-stage-label]');
        if (progressLabel) {
            progressLabel.textContent = ['New', 'Siap Produksi'].includes(payload.factory_status_label)
                ? payload.factory_status_label
                : 'Produksi';
        }
        const price = workRow.querySelector('[data-factory-sale-price]');
        if (price) {
            price.textContent = payload.factory_sale_price_label;
        }
    }
};

document.addEventListener('submit', async (event) => {
    if (!(event.target instanceof HTMLFormElement)) {
        return;
    }

    const form = event.target;
    const isDeleteForm = form.matches('[data-factory-image-delete]');
    if (!isDeleteForm && !form.matches('[data-factory-data-form]')) {
        return;
    }

    event.preventDefault();
    if (isDeleteForm && !window.confirm(form.dataset.confirmMessage ?? 'Hapus gambar PF?')) {
        return;
    }

    const submitButton = form.querySelector('button[type="submit"]');
    const feedback = form.querySelector('[data-factory-feedback]');
    const originalButtonLabel = submitButton?.textContent ?? '';

    if (feedback) {
        feedback.hidden = true;
        feedback.classList.remove('error');
    }
    if (submitButton) {
        submitButton.disabled = true;
        submitButton.textContent = isDeleteForm ? 'Menghapus...' : 'Menyimpan...';
    }

    try {
        const response = await fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });
        let payload;

        try {
            payload = await response.json();
        } catch {
            throw new Error(`Perubahan PF gagal disimpan (HTTP ${response.status}).`);
        }

        if (!response.ok) {
            const validationMessage = Object.values(payload.errors ?? {}).flat()[0];
            throw new Error(validationMessage ?? payload.message ?? `Perubahan PF gagal disimpan (HTTP ${response.status}).`);
        }

        updateFactoryOrderView(form.dataset.factoryItemId ?? form.closest('[data-order-item-id]')?.dataset.orderItemId, payload);
        const fileInput = form.querySelector('input[type="file"]');
        if (fileInput) {
            fileInput.value = '';
            fileInput.dispatchEvent(new Event('change', { bubbles: true }));
        }

        if (feedback) {
            feedback.textContent = payload.message;
            feedback.hidden = false;
        }
    } catch (error) {
        console.error('Factory order update failed.', error);
        if (feedback) {
            feedback.textContent = error instanceof Error ? error.message : 'Perubahan PF gagal disimpan. Coba lagi.';
            feedback.classList.add('error');
            feedback.hidden = false;
            feedback.setAttribute('role', 'alert');
        }
    } finally {
        if (submitButton) {
            submitButton.disabled = false;
            submitButton.textContent = originalButtonLabel;
        }
    }
});
