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
                'hint' => $summary['outletMenipis'].' item menipis di bawah minimum',
                'accent' => $summary['outletHabis'] > 0 ? 'danger' : ($summary['outletMenipis'] > 0 ? 'warning' : 'success'),
            ],
            [
                'label' => 'Lot outlet kedaluwarsa',
                'value' => $summary['outletExpiredLots'],
                'hint' => $summary['outletSoonLots'].' lot segera kedaluwarsa (≤ '.config('tasks.outlet_expiry_warning_days').' hari)',
                'accent' => $summary['outletExpiredLots'] > 0 ? 'danger' : ($summary['outletSoonLots'] > 0 ? 'warning' : 'gray'),
            ],
            [
                'label' => 'Stok gudang kosong',
                'value' => $summary['warehouseKosong'],
                'hint' => $summary['warehouseMenipis'].' bahan gudang menipis',
                'accent' => $summary['warehouseKosong'] > 0 ? 'danger' : ($summary['warehouseMenipis'] > 0 ? 'warning' : 'success'),
            ],
            [
                'label' => 'Lot gudang segera ED',
                'value' => $summary['warehouseExpiringLots'],
                'hint' => 'lewat atau ≤ '.config('tasks.expiry_warning_days').' hari',
                'accent' => $summary['warehouseExpiringLots'] > 0 ? 'warning' : 'gray',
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
            'mutasi' => 'Mutasi Stok Outlet',
            'lot_outlet' => 'Lot & Kedaluwarsa',
            'stok_gudang' => 'Stok Gudang Pusat',
            'closing' => 'Closing Stock',
        ];
        $inputClass = 'fi-input block rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800';
    @endphp

    <div class="flex flex-col gap-6">
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Pantau ketersediaan stok bahan di seluruh outlet dan gudang pusat, mutasi penjualan kasir/penerimaan/penyesuaian, lot kedaluwarsa, serta selisih closing stock.
        </p>

        {{-- Ringkasan KPI --}}
        <div class="grid grid-cols-2 gap-4 md:grid-cols-5">
            @foreach ($tiles as $tile)
                <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $tile['label'] }}</div>
                    <div class="mt-1 text-2xl font-semibold {{ $accent[$tile['accent']] }}">{{ $tile['value'] }}</div>
                    <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $tile['hint'] }}</div>
                </div>
            @endforeach
        </div>

        {{-- Navigasi Tab --}}
        <div class="flex flex-wrap items-center gap-2 border-b border-gray-200 pb-3 dark:border-gray-700">
            @foreach ($tabs as $key => $label)
                <button
                    type="button"
                    wire:click="$set('tab', '{{ $key }}')"
                    class="rounded-lg px-3.5 py-2 text-sm font-medium transition-colors {{ $tab === $key
                        ? 'bg-primary-600 text-white shadow-sm'
                        : 'bg-gray-100 text-gray-700 hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700' }}"
                >
                    {{ $label }}
                </button>
            @endforeach
        </div>

        {{-- Filter Kontekstual --}}
        <div class="flex flex-wrap items-end gap-3">
            @if ($tab !== 'stok_gudang')
                <div>
                    <label for="filter-outlet" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Outlet</label>
                    <select id="filter-outlet" wire:model.live="outletId" class="{{ $inputClass }}">
                        <option value="">Semua outlet</option>
                        @foreach ($outlets as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif

            @if (in_array($tab, ['stok_outlet', 'stok_gudang'], true))
                <div>
                    <label for="filter-cat" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Kategori</label>
                    <select id="filter-cat" wire:model.live="category" class="{{ $inputClass }}">
                        <option value="">Semua kategori</option>
                        @foreach (\App\Filament\Resources\Ingredients\Schemas\IngredientForm::CATEGORIES as $cat)
                            <option value="{{ $cat }}">{{ $cat }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="filter-status" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Status</label>
                    <select id="filter-status" wire:model.live="status" class="{{ $inputClass }}">
                        <option value="semua">Semua status</option>
                        <option value="bermasalah">Habis &amp; menipis</option>
                        <option value="habis">Habis / kosong</option>
                        <option value="menipis">Menipis (&lt; min)</option>
                        <option value="aman">Aman</option>
                        <option value="kedaluwarsa">Segera / lewat ED</option>
                    </select>
                </div>
            @endif

            @if ($tab === 'mutasi')
                <div>
                    <label for="filter-type" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Jenis mutasi</label>
                    <select id="filter-type" wire:model.live="movementType" class="{{ $inputClass }}">
                        <option value="">Semua jenis</option>
                        @foreach (\App\Services\Dsh\ConsolidatedStockService::MOVEMENT_LABELS as $k => $v)
                            <option value="{{ $k }}">{{ $v }}</option>
                        @endforeach
                    </select>
                </div>
            @endif

            @if ($tab === 'lot_outlet')
                <div>
                    <label for="filter-expiry" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Kedaluwarsa</label>
                    <select id="filter-expiry" wire:model.live="expiryFilter" class="{{ $inputClass }}">
                        <option value="semua">Semua lot aktif</option>
                        <option value="lewat">Sudah lewat ED</option>
                        <option value="segera">Segera ED (≤ {{ config('tasks.outlet_expiry_warning_days') }} hari)</option>
                    </select>
                </div>
            @endif

            @if (in_array($tab, ['mutasi', 'closing'], true))
                <div>
                    <label for="filter-from" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Dari</label>
                    <input type="date" id="filter-from" wire:model.live="from" class="{{ $inputClass }}" />
                </div>
                <div>
                    <label for="filter-to" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Sampai</label>
                    <input type="date" id="filter-to" wire:model.live="to" class="{{ $inputClass }}" />
                </div>
            @endif

            @if ($tab === 'closing')
                <label class="flex items-center gap-2 pb-2 text-sm text-gray-700 dark:text-gray-300">
                    <input type="checkbox" wire:model.live="onlyLoss" class="rounded border-gray-300 text-primary-600 focus:ring-primary-500" />
                    Hanya yang ada selisih kurang
                </label>
            @endif

            @if ($tab !== 'closing')
                <div class="min-w-[220px] flex-1">
                    <label for="filter-search" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Cari bahan / kode{{ $tab === 'lot_outlet' ? ' / no. lot' : '' }}</label>
                    <input id="filter-search" type="search" wire:model.live.debounce.350ms="search" placeholder="Ketik nama atau kode item..." class="{{ $inputClass }} w-full max-w-xs" />
                </div>
            @endif

            <button
                type="button"
                wire:click="resetFilters"
                class="rounded-lg border border-gray-300 px-3 py-2 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300 dark:hover:bg-gray-800"
            >
                Reset filter
            </button>
        </div>

        {{-- TAB 1: STOK OUTLET --}}
        @if ($tab === 'stok_outlet')
            @php $rows = $this->getOutletStocks(); @endphp
            <x-filament::section>
                <x-slot name="heading">Ketersediaan stok per outlet ({{ $rows->count() }} baris)</x-slot>
                <x-slot name="description">Menampilkan saldo stok terkini (`ingredient_stocks`), batas minimum/par, kedaluwarsa terdekat, dan mutasi terakhir.</x-slot>

                @if ($rows->isEmpty())
                    <p class="text-sm text-gray-500 dark:text-gray-400">Tidak ada data stok outlet yang cocok dengan filter.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-2 pr-4 font-medium">Outlet</th>
                                    <th class="py-2 pr-4 font-medium">Bahan</th>
                                    <th class="py-2 pr-4 font-medium">Kategori</th>
                                    <th class="py-2 pr-4 text-right font-medium">Stok Saat Ini</th>
                                    <th class="py-2 pr-4 text-right font-medium">Min / Par</th>
                                    <th class="py-2 pr-4 font-medium">Status</th>
                                    <th class="py-2 pr-4 font-medium">Kedaluwarsa Terdekat</th>
                                    <th class="py-2 {{ \App\Filament\Support\AdminPusatAccess::check() ? 'pr-4' : '' }} font-medium">Mutasi Terakhir</th>
                                    @if (\App\Filament\Support\AdminPusatAccess::check())
                                        <th class="py-2 text-right font-medium">Aksi</th>
                                    @endif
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
                                    @endphp
                                    <tr>
                                        <td class="py-2 pr-4 font-medium text-gray-950 dark:text-white">{{ $r['outlet_name'] }}</td>
                                        <td class="py-2 pr-4">
                                            <div class="font-medium text-gray-950 dark:text-white">{{ $r['name'] }}</div>
                                            <div class="font-mono text-xs text-gray-500 dark:text-gray-400">{{ $r['code'] }}</div>
                                        </td>
                                        <td class="py-2 pr-4 text-gray-600 dark:text-gray-300">{{ $r['category'] }}</td>
                                        <td class="py-2 pr-4 text-right">
                                            <div class="font-semibold {{ $r['current_stock'] <= 0 ? 'text-danger-600 dark:text-danger-400' : 'text-gray-950 dark:text-white' }}">
                                                {{ $fmt($r['current_stock']) }} {{ $r['unit'] }}
                                            </div>
                                            @if ($r['expired_qty'] > 0)
                                                <div class="text-xs text-danger-600 dark:text-danger-400">
                                                    {{ $fmt($r['expired_qty']) }} {{ $r['unit'] }} lewat ED
                                                </div>
                                            @endif
                                        </td>
                                        <td class="py-2 pr-4 text-right text-gray-600 dark:text-gray-300">
                                            @if ($r['min_qty'] !== null)
                                                {{ $fmt($r['min_qty']) }} / {{ $fmt($r['par_qty']) }} {{ $r['unit'] }}
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td class="py-2 pr-4">
                                            <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColor }}">{{ $statusLabel }}</span>
                                        </td>
                                        <td class="py-2 pr-4">
                                            @if ($r['nearest_expiry'])
                                                <div class="{{ $r['days_to_expiry'] < 0 ? 'font-semibold text-danger-600 dark:text-danger-400' : ($r['expiry_warning'] ? 'font-semibold text-warning-600 dark:text-warning-400' : 'text-gray-700 dark:text-gray-300') }}">
                                                    {{ $r['nearest_expiry']->translatedFormat('d M Y') }}
                                                </div>
                                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                                    {{ $r['days_to_expiry'] < 0 ? 'Lewat '.abs($r['days_to_expiry']).' hari' : $r['days_to_expiry'].' hari lagi' }} · {{ $r['lot_count'] }} lot
                                                </div>
                                            @else
                                                <span class="text-gray-400">—</span>
                                            @endif
                                        </td>
                                        <td class="py-2 {{ \App\Filament\Support\AdminPusatAccess::check() ? 'pr-4' : '' }} text-xs text-gray-500 dark:text-gray-400">
                                            @if ($r['last_movement_at'])
                                                <div class="text-gray-700 dark:text-gray-300">
                                                    {{ \App\Services\Dsh\ConsolidatedStockService::MOVEMENT_LABELS[$r['last_movement_type']] ?? $r['last_movement_type'] }}
                                                    ({{ $r['last_movement_qty'] > 0 ? '+' : '' }}{{ $fmt($r['last_movement_qty']) }})
                                                </div>
                                                <div>{{ $r['last_movement_at']->format('d M Y H:i') }}</div>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        @if (\App\Filament\Support\AdminPusatAccess::check())
                                            <td class="py-2 text-right">
                                                <button
                                                    type="button"
                                                    wire:click="openAdjust({{ $r['outlet_id'] }}, {{ $r['ingredient_id'] }})"
                                                    class="rounded-md border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800"
                                                >
                                                    Koreksi
                                                </button>
                                            </td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>

        {{-- TAB 2: MUTASI STOK OUTLET --}}
        @elseif ($tab === 'mutasi')
            @php $moves = $this->getOutletMovements(); @endphp
            <x-filament::section>
                <x-slot name="heading">Riwayat mutasi stok outlet ({{ $moves->count() }} catatan terbaru)</x-slot>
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
                                        <td class="py-2 pr-4 font-mono text-xs text-gray-700 dark:text-gray-300">{{ $m['reference'] }}</td>
                                        <td class="py-2 text-xs text-gray-500 dark:text-gray-400">{{ $m['note'] ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>

        {{-- TAB 3: LOT & KEDALUWARSA OUTLET --}}
        @elseif ($tab === 'lot_outlet')
            @php $lots = $this->getOutletLots(); @endphp
            <x-filament::section>
                <x-slot name="heading">Lot aktif di outlet ({{ $lots->count() }} lot)</x-slot>
                <x-slot name="description">Daftar batch/lot bahan berkedaluwarsa yang masih tersisa di outlet (pengurangan penjualan memakai urutan FEFO).</x-slot>

                @if ($lots->isEmpty())
                    <p class="text-sm text-gray-500 dark:text-gray-400">Tidak ada lot aktif yang cocok dengan filter.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <tr>
                                    <th class="py-2 pr-4 font-medium">Outlet</th>
                                    <th class="py-2 pr-4 font-medium">Bahan</th>
                                    <th class="py-2 pr-4 font-medium">No. Lot</th>
                                    <th class="py-2 pr-4 font-medium">Sumber</th>
                                    <th class="py-2 pr-4 text-right font-medium">Sisa / Awal</th>
                                    <th class="py-2 pr-4 font-medium">Kedaluwarsa</th>
                                    <th class="py-2 font-medium">Masuk Outlet</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                @foreach ($lots as $l)
                                    <tr>
                                        <td class="py-2 pr-4 font-medium text-gray-950 dark:text-white">{{ $l['outlet'] }}</td>
                                        <td class="py-2 pr-4">
                                            <div class="font-medium text-gray-950 dark:text-white">{{ $l['name'] }}</div>
                                            <div class="font-mono text-xs text-gray-500 dark:text-gray-400">{{ $l['code'] }}</div>
                                        </td>
                                        <td class="py-2 pr-4 font-mono text-xs text-gray-700 dark:text-gray-300">{{ $l['lot_no'] }}</td>
                                        <td class="py-2 pr-4 text-gray-600 dark:text-gray-300">{{ $l['source'] }}</td>
                                        <td class="py-2 pr-4 text-right">
                                            <span class="font-semibold text-gray-950 dark:text-white">{{ $fmt($l['qty_remaining']) }}</span>
                                            <span class="text-xs text-gray-500 dark:text-gray-400">/ {{ $fmt($l['qty_received']) }} {{ $l['unit'] }}</span>
                                        </td>
                                        <td class="py-2 pr-4">
                                            @if ($l['expiry_date'])
                                                <div class="{{ $l['state'] === 'lewat' ? 'font-semibold text-danger-600 dark:text-danger-400' : ($l['state'] === 'segera' ? 'font-semibold text-warning-600 dark:text-warning-400' : 'text-gray-700 dark:text-gray-300') }}">
                                                    {{ $l['expiry_date']->translatedFormat('d M Y') }}
                                                </div>
                                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                                    {{ $l['days'] < 0 ? 'Lewat '.abs($l['days']).' hari' : $l['days'].' hari lagi' }}
                                                </div>
                                            @else
                                                <span class="text-gray-400">Tanpa ED</span>
                                            @endif
                                        </td>
                                        <td class="py-2 text-xs text-gray-500 dark:text-gray-400">{{ $l['received_at']?->format('d M Y H:i') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>

        {{-- TAB 4: STOK GUDANG PUSAT --}}
        @elseif ($tab === 'stok_gudang')
            @php $wh = $this->getWarehouseData(); @endphp
            <div class="flex flex-col gap-6">
                <x-filament::section>
                    <x-slot name="heading">Stok gudang PT Produksi ({{ $wh['items']->count() }} bahan)</x-slot>
                    <x-slot name="description">Tampilan baca-saja saldo gudang pusat, stok layak kemas, jumlah yang dicadangkan untuk PO, dan batas minimum.</x-slot>

                    @if ($wh['items']->isEmpty())
                        <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada data stok gudang yang cocok dengan filter.</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-sm">
                                <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    <tr>
                                        <th class="py-2 pr-4 font-medium">Bahan</th>
                                        <th class="py-2 pr-4 font-medium">Kategori</th>
                                        <th class="py-2 pr-4 text-right font-medium">Stok Saat Ini</th>
                                        <th class="py-2 pr-4 text-right font-medium">Dicadangkan PO</th>
                                        <th class="py-2 pr-4 text-right font-medium">Minimum</th>
                                        <th class="py-2 pr-4 font-medium">Status</th>
                                        <th class="py-2 font-medium">Kedaluwarsa Terdekat</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                    @foreach ($wh['items'] as $w)
                                        @php
                                            $badgeColor = match ($w['status']) {
                                                'kosong' => 'bg-danger-50 text-danger-700 dark:bg-danger-500/15 dark:text-danger-400',
                                                'menipis' => 'bg-warning-50 text-warning-700 dark:bg-warning-500/15 dark:text-warning-400',
                                                default => 'bg-success-50 text-success-700 dark:bg-success-500/15 dark:text-success-400',
                                            };
                                            $statusLabel = ['kosong' => 'Kosong', 'menipis' => 'Menipis', 'aman' => 'Aman'][$w['status']];
                                        @endphp
                                        <tr>
                                            <td class="py-2 pr-4">
                                                <div class="font-medium text-gray-950 dark:text-white">{{ $w['name'] }}</div>
                                                <div class="font-mono text-xs text-gray-500 dark:text-gray-400">{{ $w['code'] }}</div>
                                            </td>
                                            <td class="py-2 pr-4 text-gray-600 dark:text-gray-300">{{ $w['category'] }}</td>
                                            <td class="py-2 pr-4 text-right">
                                                <div class="font-semibold text-gray-950 dark:text-white">{{ $fmt($w['current_stock']) }} {{ $w['unit'] }}</div>
                                                @if ($w['expired_qty'] > 0)
                                                    <div class="text-xs text-danger-600 dark:text-danger-400">{{ $fmt($w['expired_qty']) }} {{ $w['unit'] }} kedaluwarsa</div>
                                                @endif
                                            </td>
                                            <td class="py-2 pr-4 text-right text-gray-600 dark:text-gray-300">
                                                {{ $w['reserved_qty'] > 0 ? $fmt($w['reserved_qty']).' '.$w['unit'] : '—' }}
                                            </td>
                                            <td class="py-2 pr-4 text-right text-gray-600 dark:text-gray-300">
                                                {{ $w['min_qty'] !== null ? $fmt($w['min_qty']).' '.$w['unit'] : '—' }}
                                            </td>
                                            <td class="py-2 pr-4">
                                                <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColor }}">{{ $statusLabel }}</span>
                                            </td>
                                            <td class="py-2">
                                                @if ($w['nearest_expiry'])
                                                    <div class="{{ $w['days_to_expiry'] < 0 ? 'font-semibold text-danger-600 dark:text-danger-400' : ($w['expiry_warning'] ? 'font-semibold text-warning-600 dark:text-warning-400' : 'text-gray-700 dark:text-gray-300') }}">
                                                        {{ $w['nearest_expiry']->translatedFormat('d M Y') }}
                                                    </div>
                                                    <div class="text-xs text-gray-500 dark:text-gray-400">
                                                        {{ $w['days_to_expiry'] < 0 ? 'Lewat '.abs($w['days_to_expiry']).' hari' : $w['days_to_expiry'].' hari lagi' }}
                                                    </div>
                                                @else
                                                    <span class="text-gray-400">—</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-filament::section>

                <x-filament::section>
                    <x-slot name="heading">Mutasi stok gudang terbaru ({{ $wh['movements']->count() }})</x-slot>
                    @if ($wh['movements']->isEmpty())
                        <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada mutasi gudang.</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-sm">
                                <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    <tr>
                                        <th class="py-2 pr-4 font-medium">Waktu</th>
                                        <th class="py-2 pr-4 font-medium">Bahan</th>
                                        <th class="py-2 pr-4 font-medium">Jenis</th>
                                        <th class="py-2 pr-4 text-right font-medium">Perubahan</th>
                                        <th class="py-2 pr-4 font-medium">Referensi</th>
                                        <th class="py-2 font-medium">Oleh</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                    @foreach ($wh['movements'] as $wm)
                                        <tr>
                                            <td class="py-2 pr-4 whitespace-nowrap text-xs text-gray-600 dark:text-gray-300">{{ $wm['created_at']?->format('d M Y H:i') }}</td>
                                            <td class="py-2 pr-4 font-medium text-gray-950 dark:text-white">{{ $wm['ingredient'] }}</td>
                                            <td class="py-2 pr-4 text-gray-700 dark:text-gray-300">{{ $wm['type_label'] }}</td>
                                            <td class="py-2 pr-4 text-right font-semibold {{ $wm['qty'] < 0 ? 'text-danger-600 dark:text-danger-400' : 'text-success-600 dark:text-success-400' }}">
                                                {{ $wm['qty'] > 0 ? '+' : '' }}{{ $fmt($wm['qty']) }} {{ $wm['unit'] }}
                                            </td>
                                            <td class="py-2 pr-4 text-xs text-gray-600 dark:text-gray-300">{{ $wm['reference'] }}</td>
                                            <td class="py-2 text-xs text-gray-500 dark:text-gray-400">{{ $wm['actor'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-filament::section>
            </div>

        {{-- TAB 5: CLOSING STOCK OUTLET --}}
        @else
            @php $closings = $this->getClosingStocks(); @endphp
            <x-filament::section>
                <x-slot name="heading">Riwayat closing stock outlet ({{ $closings->count() }} shift)</x-slot>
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
                @endif
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
