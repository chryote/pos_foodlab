<x-filament-panels::page>
    @php
        $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
        $results = $this->getResults();
    @endphp

    <div class="flex flex-col gap-6">
        <div>
            <label for="search" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Nomor lot / batch</label>
            <input
                id="search"
                type="search"
                wire:model.live.debounce.400ms="search"
                placeholder="mis. BATCH-20260930-AB12 — atau tempel isi kode QR label"
                class="fi-input block w-full max-w-xl rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800"
            />
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Minimal 3 karakter. Hasil menampilkan ke mana barang lot itu pergi dan berapa sisanya di tiap tempat.</p>
        </div>

        @if (mb_strlen(\App\Services\Dsh\LotTraceService::normalize($search)) >= 3 && count($results) === 0)
            <p class="text-sm text-gray-500 dark:text-gray-400">Tidak ada lot dengan nomor itu.</p>
        @endif

        @foreach ($results as $r)
            @php
                $lot = $r['lot'];
                $ing = $r['ingredient'];
                $days = $lot->expiry_date ? (int) now()->startOfDay()->diffInDays($lot->expiry_date, false) : null;
            @endphp
            <x-filament::section>
                <x-slot name="heading">
                    {{ $ing->name }} <span class="ml-2 font-mono text-sm font-normal text-gray-500 dark:text-gray-400">{{ $lot->lot_no }}</span>
                </x-slot>
                <x-slot name="description">
                    {{ $ing->code }} ·
                    @if ($r['batch']) diproduksi {{ ($r['batch']->finished_at ?? $r['batch']->started_at)->translatedFormat('d M Y') }} (batch {{ ['pesanan' => 'pesanan', 'stok' => 'produksi stok', 'dari_stok' => 'dari stok'][$r['batch']->kind] ?? '' }}) @else sumber {{ $lot->source }} @endif
                    ·
                    @if ($lot->expiry_date)
                        kedaluwarsa {{ $lot->expiry_date->translatedFormat('d M Y') }}
                        ({{ $days < 0 ? 'lewat '.abs($days).' hari' : $days.' hari lagi' }})
                    @else
                        tanpa kedaluwarsa
                    @endif
                </x-slot>

                <div class="grid grid-cols-2 gap-3 sm:grid-cols-5">
                    @foreach ([
                        ['Diterima gudang', $r['received'], ''],
                        ['Dikemas / dikirim', $r['packedTotal'], ''],
                        ['Sisa di gudang', $r['warehouseRemaining'], ''],
                        ['Sisa di outlet', $r['outletRemaining'], ''],
                        ['Dibuang', $r['discardedWarehouse'] + $r['discardedOutlets'], $r['discardedWarehouse'] + $r['discardedOutlets'] > 0 ? 'text-danger-600 dark:text-danger-400' : ''],
                    ] as [$label, $value, $cls])
                        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</div>
                            <div class="mt-0.5 text-lg font-semibold text-gray-950 dark:text-white {{ $cls }}">{{ $fmt($value) }} <span class="text-xs font-normal text-gray-500">{{ $ing->unit }}</span></div>
                        </div>
                    @endforeach
                </div>

                <h3 class="mt-4 text-sm font-semibold text-gray-950 dark:text-white">Perjalanan ke outlet</h3>
                @if (count($r['outlets']) === 0)
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Lot ini belum dikemas ke outlet mana pun.</p>
                @else
                    <div class="mt-2 overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    <th class="py-1.5 pr-4 font-medium">Outlet</th>
                                    <th class="py-1.5 pr-4 text-right font-medium">Dikemas</th>
                                    <th class="py-1.5 pr-4 text-right font-medium">Diterima</th>
                                    <th class="py-1.5 pr-4 text-right font-medium">Sisa di outlet</th>
                                    <th class="py-1.5 font-medium">Status kirim</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                @foreach ($r['outlets'] as $o)
                                    <tr>
                                        <td class="py-1.5 pr-4 font-medium text-gray-950 dark:text-white">{{ $o['outlet'] }}</td>
                                        <td class="py-1.5 pr-4 text-right">{{ $fmt($o['packed']) }}</td>
                                        <td class="py-1.5 pr-4 text-right">{{ isset($o['received']) ? $fmt($o['received']) : '—' }}</td>
                                        <td class="py-1.5 pr-4 text-right">{{ isset($o['remaining']) ? $fmt($o['remaining']) : '—' }}</td>
                                        <td class="py-1.5 text-gray-500 dark:text-gray-400">{{ implode(', ', array_map(fn ($s) => str_replace('_', ' ', $s), array_keys($o['status']))) ?: '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>
        @endforeach
    </div>
</x-filament-panels::page>
