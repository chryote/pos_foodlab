<x-filament-widgets::widget wire:poll.30s>
    <x-filament::section>
        <x-slot name="heading">
            <div class="flex items-center gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                    <x-heroicon-o-archive-box class="h-4 w-4" />
                </span>
                Stok Gudang vs Minimum
            </div>
        </x-slot>
        <x-slot name="description">Stok bahan jadi di gudang PT Produksi. Yang kosong atau menipis tampil paling atas.</x-slot>

        @php
            $rows = $this->getRows();
            $badge = [
                'kosong' => ['Kosong', 'bg-danger-50 text-danger-700 dark:bg-danger-500/10 dark:text-danger-400'],
                'menipis' => ['Menipis', 'bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-400'],
                'aman' => ['Aman', 'bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-400'],
            ];
        @endphp

        @if (count($rows) === 0)
            <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada stok minimum. Isi di menu Target &amp; Stok Minimum.</p>
        @else
            <div class="flex flex-col divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($rows as $row)
                    @php [$label, $cls] = $badge[$row['status']]; @endphp
                    <div class="flex items-center justify-between gap-2 py-2 text-sm">
                        <div>
                            <div class="font-medium text-gray-950 dark:text-white">{{ $row['name'] }}</div>
                            <div class="text-xs text-gray-500 dark:text-gray-400">
                                {{ number_format($row['stock'], 0, ',', '.') }} {{ $row['unit'] }}
                                · minimum {{ number_format($row['min'], 0, ',', '.') }}
                                @if (($row['expired'] ?? 0) > 0)
                                    · <span class="text-danger-600 dark:text-danger-400">{{ number_format($row['expired'], 0, ',', '.') }} kedaluwarsa</span>
                                @endif
                            </div>
                        </div>
                        <span class="rounded-full px-2 py-1 text-xs font-medium {{ $cls }}">{{ $label }}</span>
                    </div>
                @endforeach
            </div>
        @endif

        <div class="mt-3 text-right">
            <a href="{{ \App\Filament\Resources\WarehouseStocks\WarehouseStockResource::getUrl() }}" class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-400">
                Lihat semua stok &amp; riwayat &rarr;
            </a>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
