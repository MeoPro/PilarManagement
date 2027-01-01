const themePreferenceKey = 'pilar-management-theme';
const systemThemePreference = window.matchMedia('(prefers-color-scheme: dark)');
const rootElement = document.documentElement;

const updateThemeToggleButtons = () => {
    const isDark = rootElement.dataset.theme === 'dark';

    document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
        button.setAttribute('aria-pressed', String(isDark));
        button.setAttribute('title', isDark ? 'Aktifkan mode terang' : 'Aktifkan mode gelap');
    });

    document.querySelectorAll('[data-theme-choice]').forEach((button) => {
        const choice = button.dataset.themeChoice;
        button.setAttribute('aria-pressed', String(
            choice === 'system'
                ? rootElement.dataset.themePreference === 'system'
                : choice === rootElement.dataset.theme,
        ));
    });

    const selectedChoice = rootElement.dataset.themePreference === 'system'
        ? 'system'
        : rootElement.dataset.theme;

    document.querySelectorAll('[data-theme-choice-group]').forEach((group) => {
        group.dataset.selectedChoice = selectedChoice;
    });
};

const applyTheme = (theme) => {
    rootElement.dataset.theme = theme;
    updateThemeToggleButtons();
};

let hasManualThemePreference = rootElement.dataset.themePreference === 'manual';

systemThemePreference.addEventListener('change', ({ matches }) => {
    if (!hasManualThemePreference) {
        applyTheme(matches ? 'dark' : 'light');
    }
});

document.addEventListener('click', (event) => {
    const target = event.target instanceof Element
        ? event.target.closest('[data-theme-choice], [data-theme-toggle]')
        : null;

    if (!target) {
        return;
    }

    const choice = target.dataset.themeChoice;
    if (choice === 'system') {
        hasManualThemePreference = false;
        rootElement.dataset.themePreference = 'system';
        applyTheme(systemThemePreference.matches ? 'dark' : 'light');

        try {
            window.localStorage.removeItem(themePreferenceKey);
        } catch (error) {
            console.warn('Preferensi tema tidak dapat dihapus dari penyimpanan.', error);
        }

        return;
    }

    const theme = choice ?? (rootElement.dataset.theme === 'dark' ? 'light' : 'dark');
    if (theme !== 'dark' && theme !== 'light') {
        return;
    }

    hasManualThemePreference = true;
    rootElement.dataset.themePreference = 'manual';
    applyTheme(theme);

    try {
        window.localStorage.setItem(themePreferenceKey, theme);
    } catch (error) {
        console.warn('Preferensi tema tidak dapat disimpan.', error);
    }
});

document.addEventListener('pilar:navigated', updateThemeToggleButtons);
updateThemeToggleButtons();
