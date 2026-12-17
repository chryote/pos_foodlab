<meta name="theme-color" content="#eef1f5">
<link id="filament-site-manifest" rel="manifest" href="/manifest-light.webmanifest">
<link id="filament-apple-icon" rel="apple-touch-icon" href="/icons/black-apple-touch-icon.png">
<script>
    (() => {
        const root = document.documentElement;
        const media = window.matchMedia('(prefers-color-scheme: dark)');

        const applyThemeIcons = () => {
            const dark = root.classList.contains('dark') || media.matches;
            const theme = dark ? 'white' : 'black';
            const manifest = dark ? '/manifest-dark.webmanifest' : '/manifest-light.webmanifest';

            document.querySelectorAll('link[rel="icon"]').forEach((link) => {
                link.setAttribute('href', `/icons/${theme}-android-chrome-192x192.png`);
            });
            document.querySelector('#filament-site-manifest')?.setAttribute('href', manifest);
            document.querySelector('#filament-apple-icon')?.setAttribute('href', `/icons/${theme}-apple-touch-icon.png`);
            document.querySelector('meta[name="theme-color"]')?.setAttribute('content', dark ? '#1e2530' : '#eef1f5');
        };

        applyThemeIcons();
        media.addEventListener('change', applyThemeIcons);
        new MutationObserver(applyThemeIcons).observe(root, {
            attributes: true,
            attributeFilter: ['class'],
        });
    })();
</script>
