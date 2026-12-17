<x-filament-panels::page>
    @php
        $results = $this->getResults();
        $dur = function ($from, $to) {
            if (! $from || ! $to) { return null; }
            $m = (int) $from->diffInMinutes($to);
            return $m < 60 ? $m.' mnt' : ($m < 2880 ? round($m / 60, 1).' jam' : round($m / 1440, 1).' hari');
        };
    @endphp

    <div class="flex flex-col gap-6">
        <div>
            <label for="search" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Nomor PO / nama outlet</label>
            <input id="search" type="search" wire:model.live.debounce.400ms="search" placeholder="kosongkan untuk melihat 8 PO terbaru"
                class="fi-input block w-full max-w-xl rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800" />
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Tampilan pantau saja. Menampilkan waktu tiap tahap dan lamanya.</p>
        </div>

        @forelse ($results as $r)
            @php $po = $r['po']; @endphp
            <x-filament::section>
                <x-slot name="heading">{{ $po->po_no }} <span class="ml-2 text-sm font-normal text-gray-500 dark:text-gray-400">{{ $po->outlet->name }} · {{ \App\Support\PoStatus::label($po->status) }}</span></x-slot>
                <x-slot name="description">
                    {{ $po->items->map(fn ($i) => $i->ingredient->name.' '.rtrim(rtrim(number_format((float) ($i->qty_disetujui ?? $i->qty_diminta), 2, ',', '.'), '0'), ',').' '.$i->ingredient->unit)->implode(', ') }}
                    @if ($po->parentPo) · susulan dari {{ $po->parentPo->po_no }} @endif
                    @if ($r['total'] !== null) · total {{ $r['total'] < 48 ? $r['total'].' jam' : round($r['total'] / 24, 1).' hari' }} @endif
                </x-slot>

                <ol class="relative ml-2 border-l border-gray-200 dark:border-gray-700">
                    @foreach ($r['steps'] as $i => $s)
                        <li class="mb-3 ml-4">
                            <span class="absolute -left-1.5 mt-1.5 h-3 w-3 rounded-full bg-primary-500"></span>
                            <div class="text-sm font-medium text-gray-950 dark:text-white">{{ $s['label'] }}
                                @if ($i > 0 && ($d = $dur($r['steps'][$i - 1]['at'], $s['at'])))
                                    <span class="ml-1 text-xs font-normal text-gray-500 dark:text-gray-400">+{{ $d }}</span>
                                @endif
                            </div>
                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $s['at']?->translatedFormat('d M Y H:i') }}{{ $s['note'] ? ' · '.$s['note'] : '' }}</div>
                        </li>
                    @endforeach
                </ol>
            </x-filament::section>
        @empty
            <p class="text-sm text-gray-500 dark:text-gray-400">Tidak ada PO yang cocok.</p>
        @endforelse
    </div>
</x-filament-panels::page>
