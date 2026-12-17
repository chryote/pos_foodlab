<x-filament-widgets::widget wire:poll.10s>
    <x-filament::section>
        <x-slot name="heading">
            <div class="flex items-center gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                    <x-heroicon-o-cloud class="h-4 w-4" />
                </span>
                Cuaca vs Pendapatan
            </div>
        </x-slot>
        <x-slot name="description">Rata-rata pendapatan per transaksi, 30 hari terakhir.</x-slot>

        @php
            $data = $this->getWeatherVsRevenue();
            // Pola aman yang sama dengan kas-recap-widget — DashboardService
            // selalu isi 2 baris (normal/hujan) jadi ini belum pernah kosong
            // di praktiknya, tapi dijaga juga supaya tidak diam-diam rapuh
            // kalau logic service berubah nanti.
            $max = max(array_merge([1], array_column($data, 'avgRevenue')));
            $labels = ['normal' => 'Cerah/Normal', 'hujan' => 'Hujan'];
        @endphp

        <div class="flex flex-col gap-4">
            @forelse ($data as $w)
                <div class="flex flex-col gap-1.5">
                    <div class="flex items-center justify-between text-sm">
                        <span>{{ $labels[$w['status']] ?? $w['status'] }} <span class="text-xs text-gray-500 dark:text-gray-400">({{ $w['orderCount'] }} transaksi)</span></span>
                        <span class="font-semibold text-gray-950 dark:text-white">{{ \App\Filament\Support\Idr::format($w['avgRevenue']) }}</span>
                    </div>
                    <div class="h-2.5 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-gray-800">
                        <div class="h-full rounded-full bg-primary-500" style="width: {{ ($w['avgRevenue'] / $max) * 100 }}%"></div>
                    </div>
                </div>
            @empty
                <div class="flex flex-col items-center gap-2 py-6 text-center">
                    <span class="flex h-10 w-10 items-center justify-center rounded-full bg-gray-100 text-gray-400 dark:bg-gray-800 dark:text-gray-500">
                        <x-heroicon-o-inbox class="h-5 w-5" />
                    </span>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada data transaksi.</p>
                </div>
            @endforelse
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
