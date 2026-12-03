<script>
    (() => {
        let savedTheme = null;
        try {
            savedTheme = window.localStorage.getItem('pilar-management-theme');
        } catch (error) {
            console.warn('Tema tidak dapat dibaca dari penyimpanan lokal.', error);
        }

        const followsSystem = savedTheme !== 'dark' && savedTheme !== 'light';
        const systemPrefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
        document.documentElement.dataset.theme = followsSystem
            ? (systemPrefersDark ? 'dark' : 'light')
            : savedTheme;
        document.documentElement.dataset.themePreference = followsSystem ? 'system' : 'manual';
    })();
</script>
