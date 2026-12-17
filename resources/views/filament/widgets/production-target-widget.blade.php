<x-filament-widgets::widget wire:poll.30s>
    <x-filament::section>
        <x-slot name="heading">
            <div class="flex items-center gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                    <x-heroicon-o-flag class="h-4 w-4" />
                </span>
                Target Produksi 7 Hari
            </div>
        </x-slot>
        <x-slot name="description">Realisasi batch selesai vs target harian × 7. Target diatur di menu Target &amp; Stok Minimum.</x-slot>

        @php $rows = $this->getRows(); @endphp

        @if (count($rows) === 0)
            <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada target produksi. Isi di menu Target &amp; Stok Minimum.</p>
        @else
            <div class="flex flex-col gap-3">
                @foreach ($rows as $row)
                    @php
                        $bar = $row['pct'] >= 100 ? 'bg-success-500' : ($row['pct'] >= 70 ? 'bg-primary-500' : 'bg-warning-500');
                    @endphp
                    <div>
                        <div class="mb-1 flex items-baseline justify-between gap-2 text-sm">
                            <span class="font-medium text-gray-950 dark:text-white">{{ $row['name'] }}</span>
                            <span class="text-xs text-gray-500 dark:text-gray-400">
                                {{ number_format($row['realisasi'], 0, ',', '.') }} / {{ number_format($row['target'], 0, ',', '.') }} {{ $row['unit'] }}
                                <span class="ml-1 font-semibold text-gray-950 dark:text-white">{{ $row['pct'] }}%</span>
                            </span>
                        </div>
                        <div class="h-2 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-gray-800">
                            <div class="h-2 rounded-full {{ $bar }}" style="width: {{ min(100, $row['pct']) }}%"></div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
