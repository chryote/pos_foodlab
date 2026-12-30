<x-filament-panels::page>
    @php
        $outlets = $this->outletOptions();
        $inputClass = 'fi-input block rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800';
    @endphp

    <div class="flex flex-col gap-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <a
                href="{{ \App\Filament\Pages\PantauStok::getUrl() }}"
                class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800"
            >
                Kembali ke Pantau Stok
            </a>
        </div>

        <x-filament::section>
            {{ $this->getSchema('stockControlsForm') }}
        </x-filament::section>

        @if ($stockFormData['outlet_id'] !== '')
            <x-filament::section>
                <x-slot name="heading">Tambah bahan / item</x-slot>
                {{ $this->getSchema('ingredientPickerForm') }}
            </x-filament::section>

            <x-filament::section>
                <x-slot name="heading">Rincian stok</x-slot>

                @error('rows') <p class="mb-3 text-sm text-danger-600">{{ $message }}</p> @enderror

                @if ($rows === [])
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        Belum ada item untuk outlet ini. Cari lalu tambahkan bahan/item di atas.
                    </p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[980px] table-fixed text-left text-sm">
                            <colgroup>
                                <col style="width: 16%">
                                <col style="width: 13%">
                                <col style="width: 10%">
                                <col style="width: 31%">
                                <col style="width: 13%">
                                <col style="width: 10%">
                                <col style="width: 7%">
                            </colgroup>
                            <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-2 pr-4 font-medium">Outlet</th>
                                    <th class="py-2 pr-4 font-medium">Bahan</th>
                                    <th class="py-2 pr-4 font-medium">Kategori</th>
                                    <th class="py-2 pr-4 font-medium">Unit / Stok Saat Ini</th>
                                    <th class="py-2 pr-4 text-right font-medium">Harga per Unit</th>
                                    <th class="py-2 pr-4 text-right font-medium">Total</th>
                                    <th class="py-2 text-right font-medium">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                @foreach ($rows as $ingredientId => $row)
                                    @php
                                        $quantity = is_numeric($row['qty'] ?? null) ? (float) $row['qty'] : 0;
                                        $unitPrice = is_numeric($row['unit_price'] ?? null) ? (float) $row['unit_price'] : 0;
                                    @endphp
                                    <tr wire:key="stock-adjustment-row-{{ $ingredientId }}">
                                        <td class="whitespace-nowrap py-3 pr-4 font-medium text-gray-950 dark:text-white">
                                            {{ $outlets[$stockFormData['outlet_id']] ?? '—' }}
                                        </td>
                                        <td class="whitespace-nowrap py-3 pr-4 font-medium text-gray-950 dark:text-white">
                                            {{ $row['name'] }} <span class="font-mono text-xs text-gray-500 dark:text-gray-400">({{ $row['code'] }})</span>
                                            @if ($row['track_expiry'])
                                                <details class="relative ml-1 inline-block align-middle text-xs font-normal">
                                                    <summary class="cursor-pointer text-primary-600 dark:text-primary-400">Lot / ED</summary>
                                                    <div class="absolute left-0 top-full z-10 mt-1 grid min-w-56 gap-2 rounded-lg border border-gray-200 bg-white p-3 shadow-lg dark:border-gray-700 dark:bg-gray-900">
                                                        <label class="text-xs text-gray-500 dark:text-gray-400">
                                                            Tanggal kedaluwarsa
                                                            <input
                                                                type="date"
                                                                min="{{ today()->toDateString() }}"
                                                                wire:model.live="rows.{{ $ingredientId }}.expiry_date"
                                                                class="{{ $inputClass }} mt-1 w-full"
                                                            />
                                                        </label>
                                                        <label class="text-xs text-gray-500 dark:text-gray-400">
                                                            Nomor lot
                                                            <input
                                                                type="text"
                                                                maxlength="50"
                                                                wire:model.live="rows.{{ $ingredientId }}.lot_no"
                                                                class="{{ $inputClass }} mt-1 w-full"
                                                            />
                                                        </label>
                                                        @error("rows.{$ingredientId}.expiry_date") <span class="text-xs text-danger-600">{{ $message }}</span> @enderror
                                                    </div>
                                                </details>
                                            @endif
                                        </td>
                                        <td class="whitespace-nowrap py-3 pr-4 text-gray-600 dark:text-gray-300">{{ $row['category'] }}</td>
                                        <td class="whitespace-nowrap py-3 pr-4">
                                            <div class="flex min-w-0 items-center rounded-lg border border-gray-300 bg-white shadow-sm dark:border-gray-600 dark:bg-gray-800">
                                                <input
                                                    id="stock-qty-{{ $ingredientId }}"
                                                    type="number"
                                                    min="0"
                                                    step="1"
                                                    inputmode="numeric"
                                                    aria-label="{{ $stockFormData['mode'] === 'add' ? 'Jumlah tambah' : 'Stok fisik' }}"
                                                    value="{{ $row['qty'] }}"
                                                    wire:model.live.debounce.250ms="rows.{{ $ingredientId }}.qty"
                                                    class="min-w-0 flex-1 border-0 bg-transparent px-3 py-2 text-sm shadow-none focus:ring-0 dark:bg-transparent"
                                                />
                                                <span class="shrink-0 border-l border-gray-200 px-3 py-2 text-xs text-gray-600 dark:border-gray-700 dark:text-gray-300">
                                                    {{ $row['unit'] }}
                                                </span>
                                            </div>
                                            @error("rows.{$ingredientId}.qty") <span class="mt-1 block text-xs text-danger-600">{{ $message }}</span> @enderror
                                        </td>
                                        <td class="whitespace-nowrap py-3 pr-4 text-right">
                                            <div class="ml-auto flex w-36 items-center rounded-lg border border-gray-300 bg-white shadow-sm dark:border-gray-600 dark:bg-gray-800">
                                                <span class="shrink-0 border-r border-gray-200 px-3 py-2 text-xs text-gray-600 dark:border-gray-700 dark:text-gray-300">Rp</span>
                                                <input
                                                    id="stock-price-{{ $ingredientId }}"
                                                    type="number"
                                                    min="0"
                                                    step="0.01"
                                                    inputmode="decimal"
                                                    aria-label="Harga per unit"
                                                    value="{{ $row['unit_price'] }}"
                                                    wire:model.live.debounce.250ms="rows.{{ $ingredientId }}.unit_price"
                                                    class="min-w-0 flex-1 border-0 bg-transparent px-2 py-2 text-right text-sm shadow-none focus:ring-0 dark:bg-transparent"
                                                />
                                            </div>
                                            @error("rows.{$ingredientId}.unit_price") <span class="mt-1 block text-xs text-danger-600">{{ $message }}</span> @enderror
                                        </td>
                                        <td class="whitespace-nowrap py-3 pr-4 text-right font-semibold text-gray-950 dark:text-white">
                                            {{ \App\Filament\Pages\PantauStok::formatIdr($quantity * $unitPrice) }}
                                        </td>
                                        <td class="whitespace-nowrap py-3 text-right">
                                            <button
                                                type="button"
                                                wire:click="removeIngredient({{ $ingredientId }})"
                                                class="rounded-md border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800"
                                            >
                                                Hapus
                                            </button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-5 flex flex-wrap items-center justify-end gap-3 border-t border-gray-200 pt-4 dark:border-gray-700">
                        <button
                            type="button"
                            wire:click="save"
                            wire:loading.attr="disabled"
                            wire:target="save"
                            class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-500 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            <span wire:loading.remove wire:target="save">Simpan Pembaruan</span>
                            <span wire:loading wire:target="save">Menyimpan...</span>
                        </button>
                    </div>
                @endif
            </x-filament::section>
        @else
            <x-filament::section>
                <p class="text-sm text-gray-500 dark:text-gray-400">Pilih outlet terlebih dahulu untuk memuat stok dan menambahkan item.</p>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
