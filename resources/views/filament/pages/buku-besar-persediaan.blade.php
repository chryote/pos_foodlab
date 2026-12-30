<x-filament-panels::page>
    @php
        $entriesByIngredient = $this->entriesByIngredient();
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

        @if ($outlets !== [])
            <div class="flex flex-wrap gap-2 border-b border-gray-200 pb-3 dark:border-gray-700" role="tablist" aria-label="Pilih outlet">
                @foreach ($outlets as $id => $name)
                    <button
                        type="button"
                        wire:key="ledger-outlet-tab-{{ $id }}"
                        wire:click="$set('outletId', {{ $id }})"
                        role="tab"
                        aria-selected="{{ (string) $outletId === (string) $id ? 'true' : 'false' }}"
                        class="rounded-lg px-3.5 py-2 text-sm font-medium transition-colors {{ (string) $outletId === (string) $id
                            ? 'bg-primary-600 text-white shadow-sm'
                            : 'bg-gray-100 text-gray-700 hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700' }}"
                    >
                        {{ $name }}
                    </button>
                @endforeach
            </div>
        @endif

        <div class="flex flex-wrap items-end gap-3">
            <div>
                <label for="ledger-from" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Dari</label>
                <input id="ledger-from" type="date" wire:model.live="from" class="{{ $inputClass }}" />
            </div>

            <div>
                <label for="ledger-to" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Sampai</label>
                <input id="ledger-to" type="date" wire:model.live="to" class="{{ $inputClass }}" />
            </div>

            <div>
                <label for="ledger-sort" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Urutkan tanggal</label>
                <select id="ledger-sort" wire:model.live="sortDirection" class="{{ $inputClass }}">
                    <option value="desc">Terbaru dahulu (descending)</option>
                    <option value="asc">Terlama dahulu (ascending)</option>
                </select>
            </div>

            <div
                class="relative min-w-[260px] flex-1"
                x-data="{ open: false, query: '', selected: @entangle('ingredientIds').live, options: @js($ingredients) }"
                @click.outside="open = false"
            >
                <label class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Cari bahan / kode</label>
                <button
                    type="button"
                    class="{{ $inputClass }} flex w-full max-w-sm items-center justify-between gap-3 text-left"
                    aria-haspopup="listbox"
                    :aria-expanded="open"
                    @click="open = !open"
                >
                    <span x-text="selected.length ? `${selected.length} bahan dipilih` : 'Semua bahan'"></span>
                    <span aria-hidden="true">v</span>
                </button>
                <div
                    x-cloak
                    x-show="open"
                    x-transition
                    class="absolute z-20 mt-1 w-full max-w-sm rounded-lg border border-gray-200 bg-white p-2 shadow-lg dark:border-gray-700 dark:bg-gray-900"
                >
                    <input
                        type="search"
                        x-model="query"
                        @keydown.escape.stop="open = false"
                        placeholder="Cari kode atau nama bahan..."
                        class="{{ $inputClass }} w-full"
                    />
                    <div class="mt-2 max-h-60 overflow-y-auto" role="listbox" aria-multiselectable="true">
                        <template x-for="[id, label] in Object.entries(options).filter(([id, label]) => label.toLowerCase().includes(query.toLowerCase()))" :key="id">
                            <label class="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800">
                                <input
                                    type="checkbox"
                                    :checked="selected.map(String).includes(String(id))"
                                    @change="selected = $event.target.checked
                                        ? [...new Set([...selected.map(String), String(id)])]
                                        : selected.map(String).filter(selectedId => selectedId !== String(id))"
                                    class="rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                                />
                                <span x-text="label"></span>
                            </label>
                        </template>
                        <p
                            x-show="Object.entries(options).filter(([id, label]) => label.toLowerCase().includes(query.toLowerCase())).length === 0"
                            class="px-2 py-2 text-sm text-gray-500"
                        >
                            Bahan tidak ditemukan.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="mt-2 text-xs font-medium text-primary-600 hover:text-primary-500"
                        @click="selected = []; query = ''"
                    >
                        Hapus pilihan (tampilkan semua)
                    </button>
                </div>
            </div>

            <button type="button" wire:click="resetFilters" class="rounded-lg border border-gray-300 px-3 py-2 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300 dark:hover:bg-gray-800">
                Reset filter
            </button>
        </div>

        @if ($entriesByIngredient->isEmpty())
            <x-filament::section>
                <p class="text-sm text-gray-500 dark:text-gray-400">Tidak ada mutasi persediaan untuk filter yang dipilih.</p>
            </x-filament::section>
        @else
            @foreach ($entriesByIngredient as $ingredientEntries)
                @php $ingredient = $ingredientEntries->first(); @endphp
                <x-filament::section wire:key="ledger-ingredient-{{ $ingredient['ingredient_id'] }}">
                    <x-slot name="heading">{{ $ingredient['ingredient_code'] }} — {{ $ingredient['ingredient'] }}</x-slot>
                    <x-slot name="description">{{ $ingredientEntries->count() }} mutasi · Datang dan keluar menunjukkan perubahan unit; sisa adalah saldo setelah mutasi.</x-slot>

                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[1050px] text-left text-sm">
                            <thead>
                                <tr class="border-b border-gray-200 text-xs uppercase text-gray-500 dark:border-gray-700 dark:text-gray-400">
                                    <th rowspan="2" class="px-3 py-3">Tanggal</th>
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
                                @foreach ($ingredientEntries as $entry)
                                    <tr wire:key="ledger-entry-{{ $entry['id'] }}" class="text-gray-700 dark:text-gray-300">
                                        <td class="whitespace-nowrap px-3 py-3">{{ $entry['date']?->format('d/m/Y H:i') ?? '—' }}</td>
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
                </x-filament::section>
            @endforeach
        @endif
    </div>
</x-filament-panels::page>
