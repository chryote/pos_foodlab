<x-filament-widgets::widget wire:poll.10s>
    <x-filament::section>
        <x-slot name="heading">
            <div class="flex items-center gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-success-50 text-success-600 dark:bg-success-500/10 dark:text-success-400">
                    <x-heroicon-o-wallet class="h-4 w-4" />
                </span>
                Rekap Setoran Kas
            </div>
        </x-slot>

        @php
            $data = $this->getKasRecap();
            // max(1, ...array_column($data, 'total')) meledak (TypeError) kalau
            // $data kosong (belum ada setoran sama sekali) — spread dari array
            // kosong bikin max() cuma dapat 1 argumen, bukan array yang
            // diharapkan. Ditemukan lewat verifikasi Playwright.
            $max = max(array_merge([1], array_column($data, 'total')));
            $labels = ['diambil' => 'Diambil', 'disetor' => 'Disetor', 'lunas' => 'Lunas'];
            $colors = ['diambil' => 'bg-warning-500', 'disetor' => 'bg-info-500', 'lunas' => 'bg-success-500'];
            $textColors = ['diambil' => 'text-warning-600', 'disetor' => 'text-info-600', 'lunas' => 'text-success-600'];
        @endphp

        <div class="flex flex-col gap-4">
            @forelse ($data as $k)
                <div class="flex flex-col gap-1.5">
                    <div class="flex items-center justify-between text-sm">
                        <span class="font-medium {{ $textColors[$k['status']] ?? '' }}">
                            {{ $labels[$k['status']] ?? $k['status'] }} ({{ $k['jumlah'] }})
                        </span>
                        <span class="font-semibold text-gray-950 dark:text-white">{{ \App\Filament\Support\Idr::format($k['total']) }}</span>
                    </div>
                    <div class="h-2.5 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-gray-800">
                        <div class="h-full rounded-full {{ $colors[$k['status']] ?? 'bg-gray-400' }}" style="width: {{ ($k['total'] / $max) * 100 }}%"></div>
                    </div>
                </div>
            @empty
                <div class="flex flex-col items-center gap-2 py-6 text-center">
                    <span class="flex h-10 w-10 items-center justify-center rounded-full bg-gray-100 text-gray-400 dark:bg-gray-800 dark:text-gray-500">
                        <x-heroicon-o-inbox class="h-5 w-5" />
                    </span>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada setoran kas hari ini.</p>
                </div>
            @endforelse
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
