<x-filament-panels::page>
    @php
        $outlets = $this->outletOptions();
    @endphp

    <div class="flex flex-col gap-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <x-filament::button
                tag="a"
                href="{{ \App\Filament\Pages\PantauStok::getUrl() }}"
                color="gray"
                outlined
            >
                Kembali ke Pantau Stok
            </x-filament::button>
        </div>

        <x-filament::section>
            {{ $this->getSchema('stockControlsForm') }}
        </x-filament::section>

        @if ($this->requiresHoldingApproval())
            <div class="rounded-xl border border-warning-300 bg-warning-50 px-4 py-3 text-sm text-warning-900 dark:border-warning-500/40 dark:bg-warning-500/10 dark:text-warning-200">
                Koreksi / set stok fisik oleh Admin Pusat akan dikirim ke <strong>Manajer Holding</strong> untuk disetujui terlebih dahulu sebelum stok sistem berubah.
                @if ($this->pendingCorrectionRequestsCount() > 0)
                    <a href="{{ \App\Filament\Resources\StockCorrectionRequests\StockCorrectionRequestResource::getUrl('index') }}" class="ml-1 font-semibold underline">
                        Lihat {{ $this->pendingCorrectionRequestsCount() }} pengajuan menunggu di outlet ini
                    </a>
                @endif
            </div>
        @elseif ($this->pendingCorrectionRequestsCount() > 0)
            <div class="rounded-xl border border-primary-200 bg-primary-50 px-4 py-3 text-sm text-primary-900 dark:border-primary-500/40 dark:bg-primary-500/10 dark:text-primary-200">
                Terdapat {{ $this->pendingCorrectionRequestsCount() }} pengajuan koreksi stok yang sedang menunggu persetujuan Holding untuk outlet ini.
                <a href="{{ \App\Filament\Resources\StockCorrectionRequests\StockCorrectionRequestResource::getUrl('index') }}" class="ml-1 font-semibold underline">
                    Buka Persetujuan Koreksi Stok
                </a>
            </div>
        @endif

        @if ($stockFormData['outlet_id'] !== '')
            @if ($this->isInvoiceScoped())
                <x-filament::section>
                    <p class="text-sm text-gray-600 dark:text-gray-300">
                        Koreksi ini dibatasi pada bahan yang tercantum di invoice penerimaan.
                    </p>
                </x-filament::section>
            @else
                <x-filament::section>
                    <x-slot name="heading">Tambah bahan / item</x-slot>
                    {{ $this->getSchema('ingredientPickerForm') }}
                </x-filament::section>
            @endif

            <x-filament::section>
                <x-slot name="heading">Rincian stok</x-slot>

                @error('rows') <p class="mb-3 text-sm text-danger-600">{{ $message }}</p> @enderror

                @if ($rows === [])
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        Belum ada item untuk outlet ini. Cari lalu tambahkan bahan/item di atas.
                    </p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[1360px] table-auto text-left text-sm">
                            <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-2 pr-4 font-medium">Outlet</th>
                                    <th class="py-2 pr-4 font-medium">Bahan</th>
                                    <th class="py-2 pr-4 font-medium">Kategori</th>
                                    <th class="py-2 pr-4 font-medium">Unit / Stok Saat Ini</th>
                                    <th class="py-2 pr-4 text-right font-medium">Min</th>
                                    <th class="py-2 pr-4 text-right font-medium">Max</th>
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
                                        </td>
                                        <td class="whitespace-nowrap py-3 pr-4 text-gray-600 dark:text-gray-300">{{ $row['category'] }}</td>
                                        <td class="whitespace-nowrap py-3 pr-4">
                                            <x-filament::input.wrapper suffix="{{ $row['unit'] }}" class="min-w-0">
                                                <x-filament::input
                                                    id="stock-qty-{{ $ingredientId }}"
                                                    type="number"
                                                    min="0"
                                                    step="1"
                                                    inputmode="numeric"
                                                    aria-label="{{ $stockFormData['mode'] === 'add' ? 'Jumlah tambah' : 'Stok fisik' }}"
                                                    value="{{ $row['qty'] }}"
                                                    wire:model.live.debounce.250ms="rows.{{ $ingredientId }}.qty"
                                                    class="min-w-0"
                                                />
                                            </x-filament::input.wrapper>
                                            @error("rows.{$ingredientId}.qty") <span class="mt-1 block text-xs text-danger-600">{{ $message }}</span> @enderror
                                        </td>
                                        <td class="whitespace-nowrap py-3 pr-4 text-right">
                                            <x-filament::input.wrapper class="ml-auto w-28">
                                                <x-filament::input
                                                    id="stock-min-{{ $ingredientId }}"
                                                    type="number"
                                                    min="0"
                                                    step="any"
                                                    inputmode="decimal"
                                                    aria-label="Stok minimum {{ $row['name'] }}"
                                                    wire:model.live.debounce.250ms="rows.{{ $ingredientId }}.min_qty"
                                                    class="w-full text-right"
                                                />
                                            </x-filament::input.wrapper>
                                            @error("rows.{$ingredientId}.min_qty") <span class="mt-1 block text-xs text-danger-600">{{ $message }}</span> @enderror
                                        </td>
                                        <td class="whitespace-nowrap py-3 pr-4 text-right">
                                            <x-filament::input.wrapper class="ml-auto w-28">
                                                <x-filament::input
                                                    id="stock-max-{{ $ingredientId }}"
                                                    type="number"
                                                    min="0"
                                                    step="any"
                                                    inputmode="decimal"
                                                    aria-label="Stok maksimum {{ $row['name'] }}"
                                                    wire:model.live.debounce.250ms="rows.{{ $ingredientId }}.par_qty"
                                                    class="w-full text-right"
                                                />
                                            </x-filament::input.wrapper>
                                            @error("rows.{$ingredientId}.par_qty") <span class="mt-1 block text-xs text-danger-600">{{ $message }}</span> @enderror
                                        </td>
                                        <td class="whitespace-nowrap py-3 pr-4 text-right">
                                            <x-filament::input.wrapper prefix="Rp" class="ml-auto w-36">
                                                <x-filament::input
                                                    id="stock-price-{{ $ingredientId }}"
                                                    type="number"
                                                    min="0"
                                                    step="0.01"
                                                    inputmode="decimal"
                                                    aria-label="Harga per unit"
                                                    value="{{ $row['unit_price'] }}"
                                                    wire:model.live.debounce.250ms="rows.{{ $ingredientId }}.unit_price"
                                                    class="min-w-0 text-right"
                                                />
                                            </x-filament::input.wrapper>
                                            @error("rows.{$ingredientId}.unit_price") <span class="mt-1 block text-xs text-danger-600">{{ $message }}</span> @enderror
                                        </td>
                                        <td class="whitespace-nowrap py-3 pr-4 text-right font-semibold text-gray-950 dark:text-white">
                                            {{ \App\Filament\Pages\PantauStok::formatIdr($quantity * $unitPrice) }}
                                        </td>
                                        <td class="whitespace-nowrap py-3 text-right">
                                            @if (! $this->isInvoiceScoped())
                                                <x-filament::button
                                                    size="xs"
                                                    color="gray"
                                                    outlined
                                                    wire:click="removeIngredient({{ $ingredientId }})"
                                                >
                                                    Hapus
                                                </x-filament::button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-5 flex flex-wrap items-center justify-end gap-3 border-t border-gray-200 pt-4 dark:border-gray-700">
                        <x-filament::button
                            wire:click="save"
                            wire:loading.attr="disabled"
                            wire:target="save"
                        >
                            <span wire:loading.remove wire:target="save">Simpan Pembaruan</span>
                            <span wire:loading wire:target="save">Menyimpan...</span>
                        </x-filament::button>
                        @if ($this->restockPrintUrl())
                            <x-filament::button
                                tag="a"
                                :href="$this->restockPrintUrl()"
                                target="_blank"
                                rel="noopener"
                                color="gray"
                                outlined
                            >
                                Print order &amp; invoice
                            </x-filament::button>
                        @endif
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
