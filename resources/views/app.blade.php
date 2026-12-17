<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#eef1f5">
        <link id="site-manifest" rel="manifest" href="/manifest-light.webmanifest">
        <link id="theme-favicon" rel="icon" href="/icons/black-android-chrome-192x192.png">
        <link id="theme-apple-icon" rel="apple-touch-icon" href="/icons/black-apple-touch-icon.png">
        <script>
            (() => {
                const root = document.documentElement;
                const media = window.matchMedia('(prefers-color-scheme: dark)');

                const applyThemeIcons = () => {
                    const dark = root.classList.contains('dark') || media.matches;
                    const theme = dark ? 'white' : 'black';
                    const manifest = dark ? '/manifest-dark.webmanifest' : '/manifest-light.webmanifest';

                    document.querySelector('#site-manifest')?.setAttribute('href', manifest);
                    document.querySelector('#theme-favicon')?.setAttribute('href', `/icons/${theme}-android-chrome-192x192.png`);
                    document.querySelector('#theme-apple-icon')?.setAttribute('href', `/icons/${theme}-apple-touch-icon.png`);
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

        <title inertia>{{ config('app.name', 'Laravel') }}</title>

        @routes
        {{-- Vite::fonts() ternyata belum pernah dipanggil sejak awal — jadi selama
             ini "Instrument Sans" (font yang sengaja disiapkan lewat bunny() di
             vite.config.js) tidak pernah benar-benar ter-load, browser diam-diam
             fallback ke font sistem. --}}
        {{ Vite::fonts() }}
        @vite(['resources/css/app.css', 'resources/js/app.jsx'])
        @inertiaHead
    </head>
    <body class="antialiased">
        @inertia
    </body>
</html>
