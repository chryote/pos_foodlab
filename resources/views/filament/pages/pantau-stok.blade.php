<x-filament-panels::page>
    @php
        $summary = $this->getSummary();
        $outlets = $this->outletOptions();
        $fmt = fn ($v) => \App\Filament\Pages\PantauStok::formatQty($v);
        $idr = fn ($v) => \App\Filament\Pages\PantauStok::formatIdr($v);
        $tiles = [
            [
                'label' => 'Stok outlet habis',
                'value' => $summary['outletHabis'],
                'hint' => 'bahan dengan stok kosong',
                'accent' => $summary['outletHabis'] > 0 ? 'danger' : 'success',
            ],
            [
                'label' => 'Stok outlet menipis',
                'value' => $summary['outletMenipis'],
                'hint' => 'bahan di bawah stok minimum',
                'accent' => $summary['outletMenipis'] > 0 ? 'warning' : 'success',
            ],
            [
                'label' => 'Kerugian closing (30 hari)',
                'value' => $idr($summary['closingLossValue']),
                'hint' => $summary['closingLossCount'].' shift dengan selisih kurang',
                'accent' => $summary['closingLossValue'] > 0 ? 'danger' : 'gray',
            ],
        ];
        $accent = [
            'primary' => 'text-primary-600 dark:text-primary-400',
            'success' => 'text-success-600 dark:text-success-400',
            'warning' => 'text-warning-600 dark:text-warning-400',
            'danger' => 'text-danger-600 dark:text-danger-400',
            'gray' => 'text-gray-950 dark:text-white',
        ];
        $tabs = [
            'stok_outlet' => 'Stok Outlet',
            'invoice_outlet' => 'Invoice Outlet',
            'mutasi' => 'Mutasi Stok Outlet',
            'closing' => 'Plus Minus Stok',
        ];
    @endphp

    <div class="flex flex-col gap-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-gray-500 dark:text-gray-400">
                Pantau ketersediaan stok bahan di outlet dan gudang pusat, mutasi penjualan kasir/penerimaan/penyesuaian, serta selisih closing stock.
            </p>
            <x-filament::button
                tag="a"
                href="{{ \App\Filament\Pages\StockAlertSettings::getUrl() }}"
                color="gray"
                outlined
            >
                Pengaturan notifikasi
            </x-filament::button>
        </div>

        {{-- Ringkasan KPI --}}
        <div class="grid grid-cols-2 gap-4 md:grid-cols-3">
            @foreach ($tiles as $tile)
                <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $tile['label'] }}</div>
                    <div class="mt-1 text-2xl font-semibold {{ $accent[$tile['accent']] }}">{{ $tile['value'] }}</div>
                    <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $tile['hint'] }}</div>
                </div>
            @endforeach
        </div>

        {{-- Navigasi Tab --}}
        <x-filament::tabs label="Navigasi pantau stok">
            @foreach ($tabs as $key => $label)
                <x-filament::tabs.item
                    :active="$tab === $key"
                    wire:key="tab-btn-{{ $key }}"
                    wire:click="$set('tab', '{{ $key }}')"
                >
                    {{ $label }}
                </x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>

        {{-- Filter Kontekstual --}}
        <div class="flex flex-wrap items-end gap-3">
            @if (! in_array($tab, ['stok_outlet', 'invoice_outlet'], true))
                <div wire:key="filter-outlet">
                    <label for="filter-outlet" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Outlet</label>
                    <x-filament::input.select id="filter-outlet" wire:model.live="outletId">
                        <option value="">Semua outlet</option>
                        @foreach ($outlets as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </x-filament::input.select>
                </div>
            @endif

            @if (in_array($tab, ['stok_outlet', 'invoice_outlet'], true))
                <div wire:key="filter-cat">
                    <label for="filter-cat" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Kategori</label>
                    <x-filament::input.select id="filter-cat" wire:model.live="category">
                        <option value="">Semua kategori</option>
                        @foreach (\App\Filament\Resources\Ingredients\Schemas\IngredientForm::CATEGORIES as $cat)
                            <option value="{{ $cat }}">{{ $cat }}</option>
                        @endforeach
                    </x-filament::input.select>
                </div>

                @if ($tab === 'stok_outlet')
                    <div wire:key="filter-status">
                        <label for="filter-status" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Status</label>
                        <x-filament::input.select id="filter-status" wire:model.live="status">
                            <option value="semua">Semua status</option>
                            <option value="bermasalah">Habis &amp; menipis</option>
                            <option value="habis">Habis / kosong</option>
                            <option value="menipis">Menipis (&lt; min)</option>
                            <option value="aman">Aman</option>
                        </x-filament::input.select>
                    </div>
                @endif
            @endif

            @if ($tab === 'mutasi')
                <div wire:key="filter-type">
                    <label for="filter-type" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Jenis mutasi</label>
                    <x-filament::input.select id="filter-type" wire:model.live="movementType">
                        <option value="">Semua jenis</option>
                        @foreach (\App\Services\Dsh\ConsolidatedStockService::MOVEMENT_LABELS as $k => $v)
                            <option value="{{ $k }}">{{ $v }}</option>
                        @endforeach
                    </x-filament::input.select>
                </div>
            @endif

            @if (in_array($tab, ['mutasi', 'closing'], true))
                <div wire:key="filter-from">
                    <label for="filter-from" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Dari</label>
                    <x-filament::input id="filter-from" type="date" wire:model.live="from" />
                </div>
                <div wire:key="filter-to">
                    <label for="filter-to" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Sampai</label>
                    <x-filament::input id="filter-to" type="date" wire:model.live="to" />
                </div>
            @endif

            @if ($tab === 'closing')
                <label wire:key="filter-only-loss" class="flex items-center gap-2 pb-2 text-sm text-gray-700 dark:text-gray-300">
                    <x-filament::input.checkbox wire:model.live="onlyLoss" />
                    Hanya yang ada selisih kurang
                </label>
            @endif

            @if ($tab !== 'closing')
                <div wire:key="filter-search" class="min-w-[220px] flex-1">
                    <label for="filter-search" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Cari bahan / kode</label>
                    <x-filament::input id="filter-search" type="search" wire:model.live.debounce.350ms="search" placeholder="Ketik nama atau kode item..." class="w-full max-w-xs" />
                </div>
            @endif

            <x-filament::button
                size="sm"
                color="gray"
                outlined
                wire:key="filter-reset"
                wire:click="resetFilters"
            >
                Reset filter
            </x-filament::button>
        </div>

        {{-- TAB STOK OUTLET --}}
        @if ($tab === 'stok_outlet')
            @php $rows = $this->getOutletStocksPaginated(); @endphp
            <x-filament::tabs label="Pilih outlet">
                @foreach ($outlets as $id => $name)
                    <x-filament::tabs.item
                        :active="(string) $stockOutletId === (string) $id"
                        wire:key="stock-outlet-tab-{{ $id }}"
                        wire:click="$set('stockOutletId', '{{ $id }}')"
                    >
                        {{ $name }}
                    </x-filament::tabs.item>
                @endforeach
            </x-filament::tabs>

            <x-filament::section wire:key="tab-panel-stok-outlet" wire:poll.60s="checkLowStock">
                <x-slot name="heading">Ketersediaan stok {{ $outlets[$stockOutletId] ?? 'outlet' }} ({{ $rows->total() }} bahan)</x-slot>
                <x-slot name="description">
                    Checklist ada di kolom Stok. Order default dihitung dari Max dikurangi stok.
                    @if (\App\Filament\Support\AdminPusatAccess::check())
                        Isi Min dan Max melalui form input stok jika checklist belum aktif.
                    @endif
                </x-slot>

                @if ($rows->isEmpty())
                    <p class="text-sm text-gray-500 dark:text-gray-400">Tidak ada data stok outlet yang cocok dengan filter.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-2 pr-4 font-medium">Bahan</th>
                                    <th class="py-2 pr-4 font-medium">Kode</th>
                                    <th class="py-2 pr-4 font-medium">Kategori</th>
                                    <th class="py-2 pr-4 text-right font-medium">Stok</th>
                                    <th class="py-2 pr-4 text-right font-medium">Min</th>
                                    <th class="py-2 pr-4 text-right font-medium">Max</th>
                                    <th class="py-2 pr-4 text-right font-medium">Order</th>
                                    <th class="py-2 pr-4 font-medium">Status</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                @foreach ($rows as $r)
                                    @php
                                        $badgeColor = match ($r['status']) {
                                            'habis' => 'bg-danger-50 text-danger-700 dark:bg-danger-500/15 dark:text-danger-400',
                                            'menipis' => 'bg-warning-50 text-warning-700 dark:bg-warning-500/15 dark:text-warning-400',
                                            default => 'bg-success-50 text-success-700 dark:bg-success-500/15 dark:text-success-400',
                                        };
                                        $statusLabel = ['habis' => 'Habis', 'menipis' => 'Menipis', 'aman' => 'Aman'][$r['status']];
                                        $defaultOrderQty = $r['par_qty'] === null
                                            ? ''
                                            : max(0, round((float) $r['par_qty'] - (float) $r['current_stock'], 4));
                                        $unitSuffix = $r['unit'] === 'unit' ? '' : ' '.$r['unit'];
                                        $ingredientId = $r['ingredient_id'];
                                        $isRestockSelected = ! empty($restockSelection[$ingredientId]);
                                        $canRestock = $r['outlet_active'] && $r['ingredient_active'] && $r['min_qty'] !== null && $r['par_qty'] !== null && (float) $r['par_qty'] > (float) $r['min_qty'];
                                    @endphp
                                    <tr wire:key="stock-row-{{ $r['outlet_id'] }}-{{ $ingredientId }}">
                                        <td class="py-2 pr-4 font-medium text-gray-950 dark:text-white">{{ $r['name'] }}</td>
                                        <td class="py-2 pr-4 font-mono text-xs text-gray-600 dark:text-gray-300">{{ $r['code'] }}</td>
                                        <td class="py-2 pr-4 text-gray-600 dark:text-gray-300">{{ $r['category'] }}</td>
                                        <td class="py-2 pr-4 text-right">
                                            <label class="inline-flex items-center gap-2">
                                                @if (\App\Filament\Support\AdminPusatAccess::check())
                                                    <x-filament::input.checkbox
                                                        aria-label="Pilih {{ $r['name'] }} untuk re-stok"
                                                        wire:click="toggleRestockItem({{ $ingredientId }})"
                                                        :checked="$isRestockSelected"
                                                        :disabled="! $canRestock"
                                                        title="{{ $r['min_qty'] === null || $r['par_qty'] === null ? 'Isi Min dan Max di Master Item terlebih dahulu.' : 'Pilih bahan untuk re-stok.' }}"
                                                    />
                                                @endif
                                                <span class="font-semibold {{ $r['current_stock'] <= 0 ? 'text-danger-600 dark:text-danger-400' : 'text-gray-950 dark:text-white' }}">
                                                    {{ $fmt($r['current_stock']) }}{{ $unitSuffix }}
                                                </span>
                                            </label>
                                        </td>
                                        <td class="py-2 pr-4 text-right text-gray-600 dark:text-gray-300">{{ $r['min_qty'] === null ? '—' : $fmt($r['min_qty']).$unitSuffix }}</td>
                                        <td class="py-2 pr-4 text-right text-gray-600 dark:text-gray-300">{{ $r['par_qty'] === null ? '—' : $fmt($r['par_qty']).$unitSuffix }}</td>
                                        <td class="py-2 pr-4 text-right">
                                            <x-filament::input.wrapper class="ml-auto w-20">
                                                <x-filament::input
                                                    type="number"
                                                    min="0"
                                                    step="1"
                                                    inputmode="numeric"
                                                    aria-label="Jumlah order {{ $r['name'] }}"
                                                    value="{{ $restockQuantities[$ingredientId] ?? $defaultOrderQty }}"
                                                    wire:model.live.debounce.250ms="restockQuantities.{{ $ingredientId }}"
                                                    :disabled="! $isRestockSelected || ! \App\Filament\Support\AdminPusatAccess::check()"
                                                    class="w-full text-right"
                                                />
                                            </x-filament::input.wrapper>
                                        </td>
                                        <td class="py-2 pr-4">
                                            <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColor }}">{{ $statusLabel }}</span>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if (\App\Filament\Support\AdminPusatAccess::check())
                        @php $hasRestockSelection = collect($restockSelection)->filter()->isNotEmpty(); @endphp
                        <div class="mt-4 flex flex-wrap items-center justify-end gap-3 border-t border-gray-200 pt-4 dark:border-gray-700">
                            <x-filament::button
                                wire:click="openRestockConfirmation"
                                :disabled="! $hasRestockSelection"
                            >
                                Simpan re-stok
                            </x-filament::button>
                        </div>
                    @endif

                    <div class="mt-4 border-t border-gray-200 pt-4 dark:border-gray-700">
                        <x-filament::pagination
                            :paginator="$rows"
                            :page-options="\App\Filament\Pages\PantauStok::PAGE_OPTIONS"
                            current-page-option-property="perPage"
                        />
                    </div>
                @endif
            </x-filament::section>

            @php $restockOrders = $this->getRestockOrdersPaginated(); @endphp
            <x-filament::section heading="Dokumen re-stok">
                <x-slot name="description">Order dan invoice re-stok yang sudah dibuat untuk outlet ini. Mencetak dokumen tidak mengubah stok.</x-slot>
                @if ($restockOrders->isEmpty())
                    <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada dokumen re-stok untuk outlet ini.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs uppercase text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-2 pr-4 font-medium">Nomor invoice</th>
                                    <th class="py-2 pr-4 font-medium">Tanggal</th>
                                    <th class="py-2 pr-4 text-right font-medium">Total</th>
                                    <th class="py-2 text-right font-medium">Dokumen</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                @foreach ($restockOrders as $restockOrder)
                                    <tr wire:key="restock-order-{{ $restockOrder->id }}">
                                        <td class="py-2 pr-4 font-mono text-xs">{{ $restockOrder->invoice_code }}</td>
                                        <td class="py-2 pr-4">{{ $restockOrder->created_at?->translatedFormat('d M Y H:i') }}</td>
                                        <td class="py-2 pr-4 text-right">{{ $idr($restockOrder->total()) }}</td>
                                        <td class="py-2 text-right">
                                            <x-filament::button
                                                tag="a"
                                                size="xs"
                                                color="gray"
                                                outlined
                                                :href="\App\Support\Documents::printUrl('outlet_restock', $restockOrder)"
                                                target="_blank"
                                                rel="noopener"
                                            >
                                                Print
                                            </x-filament::button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="mt-4 border-t border-gray-200 pt-4 dark:border-gray-700">
                        <x-filament::pagination
                            :paginator="$restockOrders"
                            :page-options="\App\Filament\Pages\PantauStok::PAGE_OPTIONS"
                            current-page-option-property="perPage"
                        />
                    </div>
                @endif
            </x-filament::section>

            @php $selectedRestockRows = $this->getSelectedRestockRows(); @endphp
            <x-filament::modal
                id="confirm-outlet-restock"
                width="2xl"
                heading="Konfirmasi re-stok"
                :description="'Buat dokumen order dan invoice re-stok untuk '.($outlets[$stockOutletId] ?? 'outlet terpilih').'? Stok outlet tidak akan berubah.'"
            >
                @error('restockSelection') <p class="mb-3 text-sm text-danger-600">{{ $message }}</p> @enderror
                <div class="max-h-72 overflow-y-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs uppercase text-gray-500 dark:text-gray-400">
                            <tr><th class="py-2 pr-3">Bahan</th><th class="py-2 pr-3 text-right">Order</th></tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($selectedRestockRows as $restockRow)
                                @php $restockIngredientId = $restockRow['ingredient_id']; @endphp
                                <tr>
                                    <td class="py-2 pr-3">{{ $restockRow['name'] }}</td>
                                    <td class="py-2 pr-3 text-right">{{ $fmt($restockQuantities[$restockIngredientId] ?? 0) }} {{ $restockRow['unit'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-slot name="footer">
                    <div class="flex justify-end gap-3">
                        <x-filament::button wire:click="closeRestockConfirmation" color="gray" outlined>
                            Tidak
                        </x-filament::button>
                        <x-filament::button wire:click="confirmRestock" wire:loading.attr="disabled" wire:target="confirmRestock">
                            <span wire:loading.remove wire:target="confirmRestock">Ya, buat PDF</span>
                            <span wire:loading wire:target="confirmRestock">Membuat dokumen...</span>
                        </x-filament::button>
                    </div>
                </x-slot>
            </x-filament::modal>


        {{-- TAB INVOICE OUTLET --}}
        @elseif ($tab === 'invoice_outlet')
            @php $invoiceSections = $this->getInvoiceOutletSections(); @endphp
            <x-filament::tabs label="Pilih outlet untuk invoice">
                @foreach ($outlets as $id => $name)
                    <x-filament::tabs.item
                        :active="(string) $invoiceOutletId === (string) $id"
                        wire:key="invoice-outlet-tab-{{ $id }}"
                        wire:click="$set('invoiceOutletId', '{{ $id }}')"
                    >
                        {{ $name }}
                    </x-filament::tabs.item>
                @endforeach
            </x-filament::tabs>

            @if ($invoiceSections->isEmpty())
                <x-filament::section wire:key="tab-panel-invoice-outlet-empty">
                    <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada invoice dengan stok masuk untuk outlet ini.</p>
                </x-filament::section>
            @else
                <div class="flex flex-col gap-4">
                    @foreach ($invoiceSections as $section)
                        @php
                            $invoiceRows = $section['rows'];
                        @endphp
                        <x-filament::section wire:key="invoice-outlet-{{ $section['key'] }}">
                            <x-slot name="heading">
                                <span class="block break-all line-clamp-2" title="Invoice {{ $section['invoice_no'] }}">
                                    Invoice {{ $section['invoice_no'] }}
                                </span>
                            </x-slot>
                            <x-slot name="description">
                                <span class="flex flex-wrap gap-x-1.5 gap-y-1">
                                    <span class="whitespace-nowrap">{{ $outlets[$section['outlet_id']] ?? 'Outlet' }}</span>
                                    <span class="whitespace-nowrap">· {{ $section['date']?->translatedFormat('d M Y H:i') }}</span>
                                    <span class="whitespace-nowrap">· {{ $invoiceRows->count() }} item</span>
                                </span>
                            </x-slot>
                            @if (\App\Filament\Support\AdminPusatAccess::check())
                                <x-slot name="afterHeader">
                                    <x-filament::button
                                        tag="a"
                                        color="warning"
                                        outlined
                                        :href="\App\Filament\Pages\OutletStockAdjustment::getUrl(array_filter(['outlet_id' => $section['outlet_id'], 'mode' => 'set', 'reason' => 'stock_opname', 'invoice_id' => $section['invoice_id'], 'invoice_code' => $section['invoice_code']]))"
                                    >
                                        Koreksi
                                    </x-filament::button>
                                </x-slot>
                            @endif

                            <div class="overflow-x-auto">
                                <table class="w-full text-left text-sm">
                                    <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                        <tr>
                                            <th class="py-2 pr-4 font-medium">Bahan</th>
                                            <th class="py-2 pr-4 font-medium">Kode</th>
                                            <th class="py-2 pr-4 font-medium">Kategori</th>
                                            <th class="py-2 pr-4 text-right font-medium">Jumlah</th>
                                            <th class="py-2 pr-4 text-right font-medium">Min</th>
                                            <th class="py-2 pr-4 text-right font-medium">Max</th>
                                            <th class="py-2 pr-4 text-right font-medium">Per Unit</th>
                                            <th class="py-2 text-right font-medium">Harga Total</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                        @foreach ($invoiceRows as $r)
                                            <tr wire:key="invoice-outlet-row-{{ $section['key'] }}-{{ $r['ingredient_id'] }}">
                                                <td class="py-2 pr-4 font-medium text-gray-950 dark:text-white">{{ $r['name'] }}</td>
                                                <td class="py-2 pr-4 font-mono text-xs text-gray-600 dark:text-gray-300">{{ $r['code'] }}</td>
                                                <td class="py-2 pr-4 text-gray-600 dark:text-gray-300">{{ $r['category'] }}</td>
                                                <td class="py-2 pr-4 text-right font-semibold text-gray-950 dark:text-white">
                                                    {{ $fmt($r['qty']) }}{{ $r['unit'] === 'unit' ? '' : ' '.$r['unit'] }}
                                                </td>
                                                <td class="py-2 pr-4 text-right text-gray-600 dark:text-gray-300">{{ $r['min_qty'] === null ? '—' : $fmt($r['min_qty']).($r['unit'] === 'unit' ? '' : ' '.$r['unit']) }}</td>
                                                <td class="py-2 pr-4 text-right text-gray-600 dark:text-gray-300">{{ $r['par_qty'] === null ? '—' : $fmt($r['par_qty']).($r['unit'] === 'unit' ? '' : ' '.$r['unit']) }}</td>
                                                <td class="py-2 pr-4 text-right text-gray-600 dark:text-gray-300">{{ $r['unit_price'] === null ? '—' : $idr($r['unit_price']) }}</td>
                                                <td class="py-2 text-right font-semibold text-gray-950 dark:text-white">{{ $r['total_price'] === null ? '—' : $idr($r['total_price']) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </x-filament::section>
                    @endforeach
                </div>
            @endif

        {{-- TAB MUTASI STOK OUTLET --}}
        @elseif ($tab === 'mutasi')
            @php $moves = $this->getOutletMovementsPaginated(); @endphp
            <x-filament::section wire:key="tab-panel-mutasi">
                <x-slot name="heading">Riwayat mutasi stok outlet ({{ $moves->total() }} catatan)</x-slot>
                <x-slot name="description">Mencatat seluruh pengurangan dan penambahan stok di outlet: penjualan kasir via resep, penerimaan invoice, belanja manual, penyesuaian closing, buang lot, dan retur.</x-slot>

                @if ($moves->isEmpty())
                    <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada riwayat mutasi stok yang cocok dengan filter.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-2 pr-4 font-medium">Waktu</th>
                                    <th class="py-2 pr-4 font-medium">Outlet</th>
                                    <th class="py-2 pr-4 font-medium">Bahan</th>
                                    <th class="py-2 pr-4 font-medium">Jenis Mutasi</th>
                                    <th class="py-2 pr-4 text-right font-medium">Perubahan</th>
                                    <th class="py-2 pr-4 font-medium">Kode Invoice</th>
                                    <th class="py-2 pr-4 font-medium">Referensi</th>
                                    <th class="py-2 font-medium">Catatan</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                @foreach ($moves as $m)
                                    @php
                                        $typeColor = match ($m['type']) {
                                            'masuk_invoice', 'masuk_manual' => 'bg-success-50 text-success-700 dark:bg-success-500/15 dark:text-success-400',
                                            'keluar_penjualan' => 'bg-primary-50 text-primary-700 dark:bg-primary-500/15 dark:text-primary-300',
                                            'buang', 'keluar_retur_rusak', 'keluar_retur_kelebihan' => 'bg-danger-50 text-danger-700 dark:bg-danger-500/15 dark:text-danger-400',
                                            default => 'bg-warning-50 text-warning-700 dark:bg-warning-500/15 dark:text-warning-400',
                                        };
                                    @endphp
                                    <tr>
                                        <td class="py-2 pr-4 whitespace-nowrap text-xs text-gray-600 dark:text-gray-300">{{ $m['created_at']?->format('d M Y H:i') }}</td>
                                        <td class="py-2 pr-4 font-medium text-gray-950 dark:text-white">{{ $m['outlet'] }}</td>
                                        <td class="py-2 pr-4">
                                            <div class="font-medium text-gray-950 dark:text-white">{{ $m['ingredient'] }}</div>
                                            <div class="font-mono text-xs text-gray-500 dark:text-gray-400">{{ $m['code'] }}</div>
                                        </td>
                                        <td class="py-2 pr-4">
                                            <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $typeColor }}">{{ $m['type_label'] }}</span>
                                        </td>
                                        <td class="py-2 pr-4 text-right font-semibold {{ $m['qty'] < 0 ? 'text-danger-600 dark:text-danger-400' : 'text-success-600 dark:text-success-400' }}">
                                            {{ $m['qty'] > 0 ? '+' : '' }}{{ $fmt($m['qty']) }} {{ $m['unit'] }}
                                        </td>
                                        <td class="py-2 pr-4 font-mono text-xs text-gray-700 dark:text-gray-300">{{ $m['invoice_code'] ?: '—' }}</td>
                                        <td class="py-2 pr-4 font-mono text-xs text-gray-700 dark:text-gray-300">{{ $m['reference'] }}</td>
                                        <td class="py-2 text-xs text-gray-500 dark:text-gray-400">{{ $m['note'] ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-4 border-t border-gray-200 pt-4 dark:border-gray-700">
                        <x-filament::pagination
                            :paginator="$moves"
                            :page-options="\App\Filament\Pages\PantauStok::PAGE_OPTIONS"
                            current-page-option-property="perPage"
                        />
                    </div>
                @endif
            </x-filament::section>

        {{-- TAB 3: CLOSING STOCK OUTLET --}}
        @else
            @php $closings = $this->getClosingStocksPaginated(); @endphp
            <x-filament::section wire:key="tab-panel-closing">
                <x-slot name="heading">Riwayat closing stock outlet ({{ $closings->total() }} shift)</x-slot>
                <x-slot name="description">Hasil hitung fisik kasir saat tutup shift dibanding stok sistem beserta nilai perkiraan kerugian bila stok real lebih kecil.</x-slot>

                @if ($closings->isEmpty())
                    <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada data closing stock yang cocok dengan filter.</p>
                @else
                    <div class="flex flex-col gap-4">
                        @foreach ($closings as $c)
                            <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <span class="font-semibold text-gray-950 dark:text-white">{{ $c['outlet'] }}</span>
                                        <span class="ml-2 text-xs text-gray-500 dark:text-gray-400">
                                            {{ $c['created_at']?->translatedFormat('d M Y H:i') }} · Kasir: {{ $c['kasir'] }} · {{ $c['total_items'] }} bahan diperiksa
                                        </span>
                                    </div>
                                    <div class="flex items-center gap-2">
                                        @if ($c['has_kerugian'])
                                            <span class="inline-flex rounded-full bg-danger-50 px-2.5 py-0.5 text-xs font-semibold text-danger-700 dark:bg-danger-500/15 dark:text-danger-400">
                                                Selisih kurang {{ $idr($c['kerugian_nilai']) }}
                                            </span>
                                        @elseif ($c['diff_count'] > 0)
                                            <span class="inline-flex rounded-full bg-warning-50 px-2.5 py-0.5 text-xs font-medium text-warning-700 dark:bg-warning-500/15 dark:text-warning-400">
                                                {{ $c['diff_count'] }} item disesuaikan (tanpa kerugian)
                                            </span>
                                        @else
                                            <span class="inline-flex rounded-full bg-success-50 px-2.5 py-0.5 text-xs font-medium text-success-700 dark:bg-success-500/15 dark:text-success-400">
                                                Sesuai sistem
                                            </span>
                                        @endif
                                    </div>
                                </div>

                                @if (count($c['items']) > 0)
                                    <div class="mt-3 overflow-x-auto">
                                        <table class="w-full text-left text-xs">
                                            <thead class="text-gray-500 dark:text-gray-400">
                                                <tr>
                                                    <th class="py-1 pr-3 font-medium">Bahan</th>
                                                    <th class="py-1 pr-3 text-right font-medium">Stok Sistem</th>
                                                    <th class="py-1 pr-3 text-right font-medium">Stok Fisik</th>
                                                    <th class="py-1 text-right font-medium">Selisih</th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                                @foreach ($c['items'] as $it)
                                                    <tr>
                                                        <td class="py-1 pr-3 font-medium text-gray-900 dark:text-white">{{ $it['name'] }}</td>
                                                        <td class="py-1 pr-3 text-right">{{ $fmt($it['stok_sistem']) }} {{ $it['unit'] }}</td>
                                                        <td class="py-1 pr-3 text-right">{{ $fmt($it['stok_real']) }} {{ $it['unit'] }}</td>
                                                        <td class="py-1 text-right font-semibold {{ $it['selisih'] < 0 ? 'text-danger-600 dark:text-danger-400' : 'text-success-600 dark:text-success-400' }}">
                                                            {{ $it['selisih'] > 0 ? '+' : '' }}{{ $fmt($it['selisih']) }} {{ $it['unit'] }}
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>

                    <div class="mt-4 border-t border-gray-200 pt-4 dark:border-gray-700">
                        <x-filament::pagination
                            :paginator="$closings"
                            :page-options="\App\Filament\Pages\PantauStok::PAGE_OPTIONS"
                            current-page-option-property="perPage"
                        />
                    </div>
                @endif
            </x-filament::section>
        @endif
    </div>
    @assets
        <script src="{{ asset('js/stock-alerts.js') }}"></script>
    @endassets

    @script
        <script>
            window.posFoodlabStockAlerts.handleLowStock(@js($this->getLowStockAlerts()));
            $wire.on('stock-alerts-checked', (event) => {
                window.posFoodlabStockAlerts.handleLowStock(event.detail?.items ?? event.items ?? []);
            });
        </script>
    @endscript
</x-filament-panels::page>
