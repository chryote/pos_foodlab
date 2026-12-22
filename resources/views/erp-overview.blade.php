<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <title>CBMS — Ringkasan Modul ERP</title>
        {{ Vite::fonts() }}
        @vite(['resources/css/app.css'])
    </head>
    <body class="relative flex min-h-screen flex-col overflow-x-hidden bg-neutral-50 font-sans text-neutral-900 antialiased">
        {{-- Latar halus: cahaya lembut di atas + pola titik tipis yang memudar ke bawah (dekorasi saja). --}}
        <div aria-hidden="true" class="pointer-events-none absolute inset-x-0 top-0 h-[560px] bg-[radial-gradient(ellipse_70%_100%_at_50%_0%,rgb(226_232_240/0.75),transparent_70%)]"></div>
        <div aria-hidden="true" class="pointer-events-none absolute inset-x-0 top-0 h-[560px] bg-[radial-gradient(rgb(148_163_184/0.4)_1px,transparent_1px)] bg-size-[22px_22px] mask-[linear-gradient(to_bottom,black,transparent_85%)]"></div>
        @php
            // Penanda kebijakan wajah per bagian (kelas ditulis utuh agar terbaca Tailwind).
            $chipClasses = [
                'green' => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
                'amber' => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            ];
        @endphp

        <header class="relative border-b border-neutral-200 bg-white/80 backdrop-blur">
            <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-3 px-6 py-4">
                <div class="flex items-center gap-3">
                    <span class="flex size-9 items-center justify-center rounded-lg bg-white dark:bg-black">
                        <img src="{{ asset('icons/black-android-chrome-192x192.png') }}" alt="" class="h-full w-full object-contain dark:hidden">
                        <img src="{{ asset('icons/white-android-chrome-192x192.png') }}" alt="" class="hidden h-full w-full object-contain dark:block">
                    </span>
                    <div class="leading-tight">
                        <div class="text-sm font-semibold tracking-tight">CBMS</div>
                        <div class="text-xs text-neutral-500">Coffee Booth Management System</div>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <a href="{{ route('home') }}" class="inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-medium text-neutral-600 transition hover:bg-neutral-100 hover:text-neutral-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-900">
                        <x-heroicon-o-arrow-left class="size-4" />
                        Beranda
                    </a>
                    <span class="rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-700 ring-1 ring-inset ring-amber-600/20">Masa review</span>
                    <button type="button" data-toggle-all="open" class="rounded-lg px-3 py-1.5 text-sm font-medium text-neutral-600 transition hover:bg-neutral-100 hover:text-neutral-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-900">Buka semua</button>
                    <button type="button" data-toggle-all="close" class="rounded-lg px-3 py-1.5 text-sm font-medium text-neutral-600 transition hover:bg-neutral-100 hover:text-neutral-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-900">Tutup semua</button>
                </div>
            </div>
        </header>

        <main class="relative mx-auto w-full max-w-7xl flex-1 px-6 pb-12 pt-8">
            @foreach ($sections as $section)
                <section class="mt-10 first:mt-0">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <h2 class="text-lg font-semibold tracking-tight">{{ $section['title'] }}</h2>
                        @if (! empty($section['chip']))
                            <span class="rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset {{ $chipClasses[$section['tone']] ?? 'bg-neutral-100 text-neutral-600 ring-neutral-500/20' }}">{{ $section['chip'] }}</span>
                        @endif
                    </div>
                    @if (! empty($section['subtitle']))
                        <p class="mt-1 text-sm text-neutral-500">{{ $section['subtitle'] }}</p>
                    @endif

                    <div class="mt-4 grid items-start gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        @foreach ($section['modules'] as $module)
                            {{-- Kartu bisa dilipat (details/summary bawaan browser): tertutup = ikon + nama modul saja. --}}
                            <details data-module class="group rounded-xl border border-neutral-200 bg-white shadow-[0_1px_2px_rgba(16,24,40,0.04)] transition open:border-neutral-300 open:shadow-[0_10px_28px_-10px_rgba(16,24,40,0.18)]">
                                <summary class="flex cursor-pointer list-none items-center gap-3 rounded-xl px-4 py-3 transition hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-900 [&::-webkit-details-marker]:hidden">
                                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-neutral-100 text-neutral-700">
                                        <x-dynamic-component :component="'heroicon-o-'.$module['icon']" class="size-5" />
                                    </span>
                                    <span class="min-w-0 flex-1 text-sm font-medium">{{ $module['title'] }}</span>
                                    <x-heroicon-o-chevron-down class="size-4 shrink-0 text-neutral-400 transition-transform group-open:rotate-180" />
                                </summary>

                                <div class="flex flex-col gap-4 border-t border-neutral-100 px-4 pb-4 pt-4">
                                    @if (! empty($module['badge']))
                                        <span class="self-start rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-medium text-amber-700 ring-1 ring-inset ring-amber-600/20">{{ $module['badge'] }}</span>
                                    @endif

                                    @if (! empty($module['note']))
                                        <p class="text-sm text-neutral-500">{{ $module['note'] }}</p>
                                    @endif

                                    <ul class="list-disc space-y-1.5 pl-4 text-sm text-neutral-500 marker:text-neutral-300">
                                        @foreach ($module['features'] as $feature)
                                            <li>{{ $feature }}</li>
                                        @endforeach
                                    </ul>

                                    <dl class="divide-y divide-neutral-200 rounded-lg bg-neutral-50 ring-1 ring-inset ring-neutral-200">
                                        @foreach ([['Username', $module['username'], 'username'], ['Password', $module['password'], 'password']] as [$label, $value, $kind])
                                            <div class="flex items-center gap-2 px-3 py-2">
                                                <div class="min-w-0 flex-1">
                                                    <dt class="text-xs text-neutral-500">{{ $label }}</dt>
                                                    <dd class="break-all font-mono text-sm font-medium text-neutral-900">{{ $value }}</dd>
                                                </div>
                                                <button type="button" data-copy="{{ $value }}" data-kind="{{ $kind }}" aria-label="Salin {{ $kind }} {{ $module['title'] }}" title="Salin {{ $kind }}"
                                                    class="group/copy flex size-8 shrink-0 items-center justify-center rounded-md text-neutral-400 transition hover:bg-white hover:text-neutral-700 hover:ring-1 hover:ring-neutral-200 focus-visible:outline-2 focus-visible:outline-neutral-900">
                                                    <x-heroicon-o-clipboard-document class="size-4 group-data-[done]/copy:hidden" />
                                                    <x-heroicon-o-check class="hidden size-4 text-emerald-600 group-data-[done]/copy:block" />
                                                </button>
                                            </div>
                                        @endforeach
                                    </dl>

                                    <div class="grid gap-2">
                                        @if (! empty($module['secondaryUrl']))
                                            <a href="{{ $module['secondaryUrl'] }}" class="inline-flex items-center justify-center rounded-lg bg-white px-4 py-2.5 text-sm font-medium text-neutral-900 ring-1 ring-inset ring-neutral-200 transition hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-900">{{ $module['secondaryLabel'] }}</a>
                                            <a href="{{ $module['url'] }}" class="inline-flex items-center justify-center rounded-lg bg-neutral-900 px-4 py-2.5 text-sm font-medium text-white transition hover:bg-neutral-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-900">{{ $module['primaryLabel'] }}</a>
                                        @else
                                            <a href="{{ $module['url'] }}" class="inline-flex items-center justify-center rounded-lg bg-neutral-900 px-4 py-2.5 text-sm font-medium text-white transition hover:bg-neutral-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-900">{{ $module['primaryLabel'] ?? 'Masuk sebagai '.$module['title'] }}</a>
                                        @endif
                                    </div>
                                </div>
                            </details>
                        @endforeach
                    </div>
                </section>
            @endforeach

        </main>

        <footer class="relative mx-auto w-full max-w-7xl px-6 pb-8">
            <div class="border-t border-neutral-200 pt-6 text-sm text-neutral-400">
                Kredensial di halaman ini sementara untuk masa review dan akan dirotasi sebelum sistem live. Kredensial Kasir POS berganti tiap hari.
            </div>
        </footer>

        <script>
            // "Buka semua" / "Tutup semua": membuka atau menutup seluruh kartu modul sekaligus.
            document.querySelectorAll('[data-toggle-all]').forEach(function (button) {
                button.addEventListener('click', function () {
                    var open = button.dataset.toggleAll === 'open';
                    document.querySelectorAll('details[data-module]').forEach(function (d) { d.open = open; });
                });
            });

            // Tombol salin username/password.
            document.querySelectorAll('[data-copy]').forEach(function (button) {
                button.addEventListener('click', function () {
                    var value = button.dataset.copy;
                    var title = 'Salin ' + button.dataset.kind;
                    var done = function () {
                        button.setAttribute('data-done', '');
                        button.title = 'Tersalin';
                        setTimeout(function () { button.removeAttribute('data-done'); button.title = title; }, 1400);
                    };
                    if (navigator.clipboard && window.isSecureContext) {
                        navigator.clipboard.writeText(value).then(done);
                    } else {
                        var area = document.createElement('textarea');
                        area.value = value; area.style.position = 'fixed'; area.style.opacity = '0';
                        document.body.appendChild(area); area.select();
                        try { document.execCommand('copy'); done(); } catch (e) {}
                        document.body.removeChild(area);
                    }
                });
            });
        </script>
    </body>
</html>
