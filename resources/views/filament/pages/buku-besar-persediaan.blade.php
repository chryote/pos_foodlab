<x-filament-panels::page>
    @php
        $entries = $this->entries();
        $outlets = $this->outletOptions();
        $ingredients = $this->ingredientOptions();
        $inputClass = 'fi-input block rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800';
        $quantity = fn ($value, $unit) => \App\Filament\Pages\BukuBesarPersediaan::formatQuantity($value, $unit);
        $price = fn ($value) => \App\Filament\Pages\BukuBesarPersediaan::formatPrice($value);
    @endphp

    <div class="flex flex-col gap-5">
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Mutasi persediaan per bahan dan outlet. HPP memakai rata-rata berjalan; saldo yang belum memiliki sumber harga ditampilkan tanpa nilai.
        </p>

        <div class="flex flex-wrap items-end gap-3">
            <div>
                <label for="ledger-outlet" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Outlet</label>
                <select id="ledger-outlet" wire:model.live="outletId" class="{{ $inputClass }}">
                    <option value="">Semua outlet</option>
                    @foreach ($outlets as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="ledger-ingredient" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Bahan</label>
                <select id="ledger-ingredient" wire:model.live="ingredientId" class="{{ $inputClass }}">
                    <option value="">Semua bahan</option>
                    @foreach ($ingredients as $id => $label)
                        <option value="{{ $id }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="ledger-from" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Dari</label>
                <input id="ledger-from" type="date" wire:model.live="from" class="{{ $inputClass }}" />
            </div>

            <div>
                <label for="ledger-to" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Sampai</label>
                <input id="ledger-to" type="date" wire:model.live="to" class="{{ $inputClass }}" />
            </div>

            <div class="min-w-[220px] flex-1">
                <label for="ledger-search" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Cari bahan / kode</label>
                <input id="ledger-search" type="search" wire:model.live.debounce.350ms="search" placeholder="Ketik nama atau kode bahan..." class="{{ $inputClass }} w-full max-w-xs" />
            </div>

            <button type="button" wire:click="resetFilters" class="rounded-lg border border-gray-300 px-3 py-2 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300 dark:hover:bg-gray-800">
                Reset filter
            </button>
        </div>

        <x-filament::section>
            <x-slot name="heading">Riwayat persediaan ({{ $entries->total() }} mutasi)</x-slot>
            <x-slot name="description">Datang dan keluar menunjukkan perubahan unit; sisa adalah saldo setelah mutasi.</x-slot>

            @if ($entries->isEmpty())
                <p class="text-sm text-gray-500 dark:text-gray-400">Tidak ada mutasi persediaan untuk filter yang dipilih.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[1150px] text-left text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 text-xs uppercase text-gray-500 dark:border-gray-700 dark:text-gray-400">
                                <th rowspan="2" class="px-3 py-3">Tanggal</th>
                                <th rowspan="2" class="px-3 py-3">Referensi</th>
                                <th rowspan="2" class="px-3 py-3">Keterangan</th>
                                <th colspan="3" class="px-3 py-3 text-center">Datang</th>
                                <th colspan="3" class="px-3 py-3 text-center">Keluar</th>
                                <th colspan="3" class="px-3 py-3 text-center">Sisa</th>
                            </tr>
                            <tr class="border-b border-gray-200 text-xs text-gray-500 dark:border-gray-700 dark:text-gray-400">
                                <th class="px-3 py-2 text-right">Unit</th>
                                <th class="px-3 py-2 text-right">Harga</th>
                                <th class="px-3 py-2 text-right">Total</th>
                                <th class="px-3 py-2 text-right">Unit</th>
                                <th class="px-3 py-2 text-right">Harga</th>
                                <th class="px-3 py-2 text-right">Total</th>
                                <th class="px-3 py-2 text-right">Unit</th>
                                <th class="px-3 py-2 text-right">Harga</th>
                                <th class="px-3 py-2 text-right">Total</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($entries as $entry)
                                <tr wire:key="ledger-entry-{{ $entry['id'] }}" class="text-gray-700 dark:text-gray-300">
                                    <td class="whitespace-nowrap px-3 py-3">{{ $entry['date']?->format('d/m/Y H:i') ?? '—' }}</td>
                                    <td class="whitespace-nowrap px-3 py-3 font-medium text-gray-950 dark:text-white">
                                        {{ $entry['reference'] }}
                                        <div class="text-xs font-normal text-gray-500 dark:text-gray-400">{{ $entry['ingredient_code'] }} · {{ $entry['ingredient'] }} · {{ $entry['outlet'] }}</div>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3">{{ $entry['description'] }}</td>
                                    <td class="whitespace-nowrap px-3 py-3 text-right">{{ $quantity($entry['incoming_unit'], $entry['unit']) }}</td>
                                    <td class="whitespace-nowrap px-3 py-3 text-right">{{ $price($entry['incoming_price']) }}</td>
                                    <td class="whitespace-nowrap px-3 py-3 text-right">{{ $price($entry['incoming_total']) }}</td>
                                    <td class="whitespace-nowrap px-3 py-3 text-right">{{ $quantity($entry['outgoing_unit'], $entry['unit']) }}</td>
                                    <td class="whitespace-nowrap px-3 py-3 text-right">{{ $price($entry['outgoing_price']) }}</td>
                                    <td class="whitespace-nowrap px-3 py-3 text-right">{{ $price($entry['outgoing_total']) }}</td>
                                    <td class="whitespace-nowrap px-3 py-3 text-right font-medium">{{ $quantity($entry['balance_unit'], $entry['unit']) }}</td>
                                    <td class="whitespace-nowrap px-3 py-3 text-right">{{ $price($entry['balance_price']) }}</td>
                                    <td class="whitespace-nowrap px-3 py-3 text-right font-medium">{{ $price($entry['balance_total']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="mt-4">{{ $entries->links() }}</div>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>
