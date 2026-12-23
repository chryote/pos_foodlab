<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <title>CBMS — Coffee Booth Management System</title>
        <link rel="icon" href="/icons/black-android-chrome-192x192.png">
        {{ Vite::fonts() }}
        @vite(['resources/css/app.css'])
    </head>
    <body class="relative flex min-h-screen flex-col overflow-x-hidden bg-neutral-50 font-sans text-neutral-900 antialiased">
        {{-- Latar halus: cahaya lembut di atas + pola titik tipis yang memudar ke bawah (dekorasi saja). --}}
        <div aria-hidden="true" class="pointer-events-none absolute inset-x-0 top-0 h-[560px] bg-[radial-gradient(ellipse_70%_100%_at_50%_0%,rgb(226_232_240/0.75),transparent_70%)]"></div>
        <div aria-hidden="true" class="pointer-events-none absolute inset-x-0 top-0 h-[560px] bg-[radial-gradient(rgb(148_163_184/0.4)_1px,transparent_1px)] bg-size-[22px_22px] mask-[linear-gradient(to_bottom,black,transparent_85%)]"></div>

        @php
            $cards = [
                [
                    'title' => 'Admin',
                    'description' => 'Area login admin & back-office',
                    'action' => 'Masuk Admin',
                    'url' => route('staff.login'),
                    'icon' => 'squares-2x2',
                    'iconClasses' => 'bg-blue-50 text-blue-600 ring-blue-600/15',
                ],
                [
                    'title' => 'POS',
                    'description' => 'Area kasir & transaksi outlet',
                    'action' => 'Buka POS',
                    'url' => route('pos.home'),
                    'icon' => 'credit-card',
                    'iconClasses' => 'bg-emerald-50 text-emerald-600 ring-emerald-600/15',
                ],
            ];

            if (! app()->isProduction()) {
                $cards[] = [
                    'title' => 'Preview',
                    'description' => 'Ringkasan modul & akun demo',
                    'action' => 'Lihat Preview',
                    'url' => route('erp.overview'),
                    'icon' => 'eye',
                    'iconClasses' => 'bg-amber-50 text-amber-600 ring-amber-600/15',
                ];
            }

            $isProduction = app()->isProduction();
        @endphp

        <main class="relative mx-auto flex w-full {{ $isProduction ? 'max-w-2xl' : 'max-w-4xl' }} flex-1 flex-col items-center justify-center px-6 py-12">
            <div class="mb-8 flex flex-col items-center gap-3 text-center">
                <span class="flex size-12 items-center justify-center rounded-xl border border-neutral-200 bg-white p-2 shadow-[0_1px_2px_rgba(16,24,40,0.04)]">
                    <img src="{{ asset('icons/black-android-chrome-192x192.png') }}" alt="CBMS" class="h-full w-full object-contain">
                </span>
                <div>
                    <h1 class="text-xl font-semibold tracking-tight text-neutral-900">CBMS</h1>
                    <p class="mt-0.5 text-sm text-neutral-500">Coffee Booth Management System</p>
                </div>
            </div>

            <div class="grid w-full gap-4 {{ $isProduction ? 'sm:grid-cols-2' : 'sm:grid-cols-3' }}">
                @foreach ($cards as $card)
                    <a href="{{ $card['url'] }}"
                        class="group flex flex-col justify-between rounded-2xl border border-neutral-200 bg-white p-6 shadow-[0_1px_2px_rgba(16,24,40,0.04)] transition hover:-translate-y-0.5 hover:border-neutral-300 hover:shadow-[0_12px_28px_-12px_rgba(16,24,40,0.18)] active:translate-y-0 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-900">
                        <div>
                            <span class="inline-flex size-11 items-center justify-center rounded-xl ring-1 ring-inset {{ $card['iconClasses'] }}">
                                <x-dynamic-component :component="'heroicon-o-'.$card['icon']" class="size-5" />
                            </span>
                            <h2 class="mt-5 text-lg font-semibold tracking-tight text-neutral-900">{{ $card['title'] }}</h2>
                            <p class="mt-1 text-sm text-neutral-500">{{ $card['description'] }}</p>
                        </div>

                        <div class="mt-6 flex items-center justify-between border-t border-neutral-100 pt-4 text-sm font-medium text-neutral-900">
                            <span>{{ $card['action'] }}</span>
                            <x-heroicon-o-arrow-right class="size-4 text-neutral-400 transition-transform group-hover:translate-x-1 group-hover:text-neutral-900" />
                        </div>
                    </a>
                @endforeach
            </div>
        </main>
    </body>
</html>
