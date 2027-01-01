const initializeFilterMenuTabs = () => {
    if (document.body.dataset.businessUnit !== 'bali') {
        return;
    }

    const filterForms = document.querySelectorAll(
        'form.search-form[method="GET"], form.order-list-filters[method="GET"], form.popular-categories-filter[method="GET"]',
    );

    filterForms.forEach((form) => {
        const selects = [...form.querySelectorAll('select[data-filter-tabs][name]')];
        const filterControls = [...form.querySelectorAll('input:not([type="hidden"]), select, textarea')];

        selects.forEach((select) => {
            const options = [...select.options].filter((option) => !option.disabled);

            if (options.length < 2) {
                return;
            }

            const menu = document.createElement('nav');
            const label = select.getAttribute('aria-label')
                || form.querySelector(`label[for="${CSS.escape(select.id)}"]`)?.textContent.trim()
                || 'Filter';

            menu.className = 'employee-filter-tabs filter-menu-tabs';
            menu.setAttribute('aria-label', label);

            options.forEach((option) => {
                const link = document.createElement('a');
                const url = new URL(form.action, window.location.origin);
                const parameters = new URLSearchParams(new FormData(form));

                parameters.set(select.name, option.value);

                if (option.value === '') {
                    parameters.delete(select.name);
                }

                url.search = parameters.toString();
                link.href = url.toString();
                link.className = 'employee-filter-tab';
                link.textContent = option.textContent.trim();

                if (option.value === select.value) {
                    link.classList.add('is-active');
                    link.setAttribute('aria-current', 'page');
                }

                menu.append(link);
            });

            select.classList.add('filter-menu-select');

            const fieldLabel = select.closest('label')
                || form.querySelector(`label[for="${CSS.escape(select.id)}"]`);

            if (fieldLabel) {
                fieldLabel.classList.add('filter-menu-field');
                fieldLabel.after(menu);
            } else {
                select.after(menu);
            }
        });

        if (selects.length > 0 && filterControls.length > 0
            && filterControls.every((control) => control instanceof HTMLSelectElement
                && control.hasAttribute('data-filter-tabs'))) {
            form.classList.add('filter-menu-only');
        }
    });
};

initializeFilterMenuTabs();
document.addEventListener('pilar:navigated', initializeFilterMenuTabs);
