const themePreferenceKey = 'pilar-management-theme';
const systemThemePreference = window.matchMedia('(prefers-color-scheme: dark)');
const rootElement = document.documentElement;

const updateThemeToggleButtons = () => {
    const isDark = rootElement.dataset.theme === 'dark';

    document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
        button.setAttribute('aria-pressed', String(isDark));
        button.setAttribute('title', isDark ? 'Aktifkan mode terang' : 'Aktifkan mode gelap');
    });
};

const applyTheme = (theme) => {
    rootElement.dataset.theme = theme;
    updateThemeToggleButtons();
};

let hasManualThemePreference = rootElement.dataset.themePreference === 'manual';

if (!hasManualThemePreference) {
    systemThemePreference.addEventListener('change', ({ matches }) => {
        applyTheme(matches ? 'dark' : 'light');
    });
}

document.addEventListener('click', (event) => {
    const target = event.target instanceof Element
        ? event.target.closest('[data-theme-toggle]')
        : null;

    if (!target) {
        return;
    }

    const theme = rootElement.dataset.theme === 'dark' ? 'light' : 'dark';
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
