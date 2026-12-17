<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#1e2530">
        <link rel="manifest" href="/manifest.webmanifest">
        <link rel="icon" href="/icons/icon-192.png">
        <link rel="apple-touch-icon" href="/icons/icon-192.png">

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
