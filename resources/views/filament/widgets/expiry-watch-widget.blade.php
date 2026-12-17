<x-filament-widgets::widget wire:poll.60s>
    <x-filament::section>
        <x-slot name="heading">
            <div class="flex items-center gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-warning-50 text-warning-600 dark:bg-warning-500/10 dark:text-warning-400">
                    <x-heroicon-o-clock class="h-4 w-4" />
                </span>
                Lot Segera Kedaluwarsa
            </div>
        </x-slot>
        <x-slot name="description">Lot gudang yang sudah lewat atau kedaluwarsa dalam {{ config('tasks.expiry_warning_days') }} hari. Pengemasan otomatis mengambil yang paling dulu kedaluwarsa (FEFO).</x-slot>

        @php $lots = $this->getLots(); @endphp

        <div class="divide-y divide-gray-100 dark:divide-gray-800">
            @foreach ($lots as $lot)
                @php
                    $days = $lot->daysToExpiry();
                    $badge = $days < 0 ? 'bg-danger-50 text-danger-700 dark:bg-danger-500/10 dark:text-danger-400' : 'bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-400';
                @endphp
                <div class="flex flex-wrap items-center justify-between gap-2 py-2.5 text-sm">
                    <div>
                        <span class="font-medium text-gray-950 dark:text-white">{{ $lot->ingredient->name }}</span>
                        <span class="ml-1 text-xs text-gray-500 dark:text-gray-400">Lot {{ $lot->lot_no }} · sisa {{ rtrim(rtrim(number_format((float) $lot->qty_remaining, 4, ',', '.'), '0'), ',') }} {{ $lot->ingredient->unit }}</span>
                    </div>
                    <span class="rounded-md px-2 py-0.5 text-xs font-semibold {{ $badge }}">
                        {{ $lot->expiry_date->translatedFormat('d M Y') }} · {{ $days < 0 ? 'lewat '.abs($days).' hari' : $days.' hari lagi' }}
                    </span>
                </div>
            @endforeach
        </div>

        @if ($this->getTotal() > $lots->count())
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">+ {{ $this->getTotal() - $lots->count() }} lot lainnya.</p>
        @endif

        <div class="mt-3 text-right">
            <a href="{{ $this->getUrl() }}" class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-400">Lihat di Stok Gudang →</a>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
