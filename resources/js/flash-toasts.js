const initializeFlashToast = () => {
    const toast = document.querySelector('[data-flash-toast]');
    if (!toast || toast.dataset.initialized === 'true') {
        return;
    }

    toast.dataset.initialized = 'true';
    const message = toast.querySelector('[data-flash-toast-message]')?.textContent.trim();
    if (message) {
        document.querySelectorAll('.page-container .message').forEach((inlineMessage) => {
            if (inlineMessage !== toast && inlineMessage.textContent.trim() === message) {
                inlineMessage.remove();
            }
        });
    }

    let dismissTimeout;
    const dismiss = () => {
        if (toast.classList.contains('is-dismissing')) {
            return;
        }

        window.clearTimeout(dismissTimeout);
        toast.classList.add('is-dismissing');
        window.setTimeout(() => toast.remove(), 180);
    };

    toast.querySelector('[data-flash-toast-dismiss]')?.addEventListener('click', dismiss, { once: true });
    dismissTimeout = window.setTimeout(dismiss, 5000);
};

document.addEventListener('pilar:navigated', initializeFlashToast);
initializeFlashToast();
