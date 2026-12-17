<x-filament-widgets::widget wire:poll.10s>
    @php
        $data = $this->getSalesToday();

        $tiles = [
            [
                'label' => 'Penjualan Hari Ini',
                'value' => \App\Filament\Support\Idr::format($data['totalRevenue']),
                'description' => $data['orderCount'].' transaksi',
                'icon' => 'currency-dollar',
                'bg' => 'bg-primary-50 dark:bg-primary-500/10',
                'text' => 'text-primary-600 dark:text-primary-400',
            ],
            [
                'label' => 'Total Setoran Kas',
                'value' => \App\Filament\Support\Idr::format($data['totalKas']),
                'description' => $data['jumlahSetoran'].' setoran',
                'icon' => 'wallet',
                'bg' => 'bg-success-50 dark:bg-success-500/10',
                'text' => 'text-success-600 dark:text-success-400',
            ],
        ];
    @endphp

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        @foreach ($tiles as $tile)
            <div class="fi-section rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                <div class="flex items-center gap-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg {{ $tile['bg'] }} {{ $tile['text'] }}">
                        <x-dynamic-component :component="'heroicon-o-'.$tile['icon']" class="h-5 w-5" />
                    </span>
                    <div>
                        <div class="text-sm text-gray-500 dark:text-gray-400">{{ $tile['label'] }}</div>
                        <div class="text-xl font-semibold text-gray-950 dark:text-white">{{ $tile['value'] }}</div>
                    </div>
                </div>
                <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $tile['description'] }}</div>
            </div>
        @endforeach
    </div>
</x-filament-widgets::widget>
