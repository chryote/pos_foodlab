<x-filament-panels::page>
    @php
        $report = $this->getReport();
        [$from, $to] = $this->getRange();
        $outlets = $this->outletOptions();
        $t = $report['totals'];
        $days = $report['days'];
        $idr = fn ($v) => \App\Filament\Support\Idr::format($v);
        $fmtQty = fn ($v) => \App\Filament\Pages\PerhitunganLaba::formatQty($v);
        $pct = fn (float $part, float $base) => $base > 0 ? number_format($part / $base * 100, 1, ',', '.').'%' : '—';
        $inputClass = 'fi-input block rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800';

        $tiles = [
            [
                'label' => 'Harga Jual',
                'value' => $idr($t['harga_jual']),
                'hint' => number_format($t['qty'], 0, ',', '.').' item'.($t['kupon_qty'] > 0 ? ' ('.$t['kupon_qty'].' kupon)' : '').' · '.$t['shift_count'].' shift ditutup',
                'accent' => 'primary',
            ],
            [
                'label' => 'HPP',
                'value' => $idr($t['hpp']),
                'hint' => 'bahan kelompok HPP · '.$pct($t['hpp'], $t['harga_jual']).' dari Harga Jual',
                'accent' => 'gray',
            ],
            [
                'label' => 'Margin',
                'value' => $idr($t['margin']),
                'hint' => 'Harga Jual − HPP · '.$pct($t['margin'], $t['harga_jual']),
                'accent' => $t['margin'] < 0 ? 'danger' : 'info',
            ],
            [
                'label' => 'Biaya Operasional',
                'value' => $idr($t['biaya_operasional']),
                'hint' => 'rugi closing bahan operasional · '.$pct($t['biaya_operasional'], $t['harga_jual']),
                'accent' => 'warning',
            ],
            [
                'label' => 'Laba Bersih',
                'value' => $idr($t['laba_bersih']),
                'hint' => 'Margin − Biaya Operasional · '.$pct($t['laba_bersih'], $t['harga_jual']),
                'accent' => $t['laba_bersih'] < 0 ? 'danger' : 'success',
            ],
        ];

        $accentClasses = [
            'primary' => 'text-primary-600 dark:text-primary-400',
            'info' => 'text-primary-700 dark:text-primary-300',
            'success' => 'text-success-600 dark:text-success-400',
            'warning' => 'text-warning-600 dark:text-warning-400',
            'danger' => 'text-danger-600 dark:text-danger-400',
            'gray' => 'text-gray-950 dark:text-white',
        ];
    @endphp

    <div class="flex flex-col gap-6">
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Rekap perhitungan laba harian seluruh outlet berdasarkan shift yang sudah ditutup:
            <strong>Harga Menu</strong> sebagai Harga Jual dan <strong>HPP</strong> (bahan kelompok HPP) dihitung per item terjual,
            <strong>Margin</strong> = Harga Jual − HPP, sedangkan <strong>Biaya Operasional</strong> dihitung di ringkasan outlet/hari dari selisih kurang (Rugi) closing stock bahan operasional untuk menghasilkan <strong>Laba Bersih</strong> (Margin − Biaya Operasional).
        </p>

        {{-- Filter --}}
        <div class="flex flex-wrap items-end gap-3">
            <div>
                <label for="laba-period" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Periode</label>
                <select id="laba-period" wire:model.live="period" class="{{ $inputClass }}">
                    @foreach (\App\Services\Keu\ProfitCalculationService::PERIODS as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            @if ($period === 'kustom')
                <div>
                    <label for="laba-from" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Dari</label>
                    <input type="date" id="laba-from" wire:model.live="from" class="{{ $inputClass }}" />
                </div>
                <div>
                    <label for="laba-to" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Sampai</label>
                    <input type="date" id="laba-to" wire:model.live="to" class="{{ $inputClass }}" />
                </div>
            @endif

            <div>
                <label for="laba-outlet" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Outlet</label>
                <select id="laba-outlet" wire:model.live="outletId" class="{{ $inputClass }}">
                    <option value="">Semua outlet</option>
                    @foreach ($outlets as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </select>
            </div>

            <p class="pb-2 text-xs text-gray-500 dark:text-gray-400">
                {{ $from->translatedFormat('d M Y') }} – {{ $to->translatedFormat('d M Y') }}
                · {{ $t['days_count'] }} hari · {{ $t['outlet_count'] }} outlet · {{ $t['shift_count'] }} shift ditutup
            </p>
        </div>

        {{-- Ringkasan Total Periode (Per Total) --}}
        <div class="grid grid-cols-2 gap-4 md:grid-cols-5">
            @foreach ($tiles as $tile)
                <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $tile['label'] }}</div>
                    <div class="mt-1 text-xl font-semibold {{ $accentClasses[$tile['accent']] }}">{{ $tile['value'] }}</div>
                    <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $tile['hint'] }}</div>
                </div>
            @endforeach
        </div>

        {{-- Tabel Per Hari + Drill-down Per Outlet & Per Item --}}
        <x-filament::section>
            <x-slot name="heading">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span>Perhitungan Laba Harian ({{ $t['days_count'] }} hari)</span>
                    @if (count($days) > 0)
                        <div class="flex items-center gap-2">
                            <button
                                type="button"
                                wire:click="expandAllDays"
                                class="rounded-lg border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800"
                            >
                                Buka semua hari
                            </button>
                            @if (count($expandedDays) > 0)
                                <button
                                    type="button"
                                    wire:click="collapseAllDays"
                                    class="rounded-lg border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800"
                                >
                                    Tutup semua
                                </button>
                            @endif
                        </div>
                    @endif
                </div>
            </x-slot>
            <x-slot name="description">Klik baris tanggal untuk menampilkan rincian per outlet dan per item menu yang terjual beserta potongan Biaya Operasional dari closing stock.</x-slot>

            @if (count($days) === 0)
                <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada shift yang ditutup pada periode dan filter outlet ini.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[820px] text-left text-sm">
                        <thead class="border-b border-gray-200 text-xs uppercase tracking-wide text-gray-500 dark:border-gray-700 dark:text-gray-400">
                            <tr>
                                <th class="py-2.5 pr-4 font-medium">Tanggal</th>
                                <th class="py-2.5 pr-4 text-right font-medium">Qty</th>
                                <th class="py-2.5 pr-4 text-right font-medium">Harga Jual</th>
                                <th class="py-2.5 pr-4 text-right font-medium">HPP</th>
                                <th class="py-2.5 pr-4 text-right font-medium">Margin</th>
                                <th class="py-2.5 pr-4 text-right font-medium">Biaya Operasional</th>
                                <th class="py-2.5 text-right font-medium">Laba Bersih</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                            @foreach ($days as $day)
                                @php $isDayOpen = in_array($day['date'], $expandedDays, true); @endphp
                                <tr
                                    wire:key="day-row-{{ $day['date'] }}"
                                    wire:click="toggleDay('{{ $day['date'] }}')"
                                    class="cursor-pointer transition-colors hover:bg-gray-50 dark:hover:bg-gray-800/60 {{ $isDayOpen ? 'bg-primary-50/40 dark:bg-primary-500/5' : '' }}"
                                >
                                    <td class="py-3 pr-4">
                                        <div class="flex items-center gap-2">
                                            <span class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded border border-gray-300 text-xs text-gray-600 dark:border-gray-600 dark:text-gray-300">
                                                {{ $isDayOpen ? '−' : '+' }}
                                            </span>
                                            <div>
                                                <div class="font-semibold text-gray-950 dark:text-white">{{ $day['label'] }}</div>
                                                <div class="text-xs text-gray-500 dark:text-gray-400">
                                                    {{ $day['day_name'] }} · {{ $day['outlet_count'] }} outlet · {{ $day['shift_count'] }} shift
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="py-3 pr-4 text-right text-gray-700 dark:text-gray-300">
                                        {{ number_format($day['qty'], 0, ',', '.') }}
                                        @if ($day['kupon_qty'] > 0)
                                            <span class="block text-xs text-gray-400">({{ $day['kupon_qty'] }} kupon)</span>
                                        @endif
                                    </td>
                                    <td class="py-3 pr-4 text-right font-medium text-gray-950 dark:text-white">{{ $idr($day['harga_jual']) }}</td>
                                    <td class="py-3 pr-4 text-right text-gray-700 dark:text-gray-300">{{ $idr($day['hpp']) }}</td>
                                    <td class="py-3 pr-4 text-right font-medium {{ $day['margin'] < 0 ? 'text-danger-600 dark:text-danger-400' : 'text-gray-950 dark:text-white' }}">{{ $idr($day['margin']) }}</td>
                                    <td class="py-3 pr-4 text-right text-warning-700 dark:text-warning-400">{{ $idr($day['biaya_operasional']) }}</td>
                                    <td class="py-3 text-right font-semibold {{ $day['laba_bersih'] < 0 ? 'text-danger-600 dark:text-danger-400' : 'text-success-600 dark:text-success-400' }}">{{ $idr($day['laba_bersih']) }}</td>
                                </tr>

                                @if ($isDayOpen)
                                    <tr wire:key="day-detail-{{ $day['date'] }}" class="bg-gray-50/70 dark:bg-gray-900/60">
                                        <td colspan="7" class="p-3 sm:p-4">
                                            <div class="flex flex-col gap-3">
                                                @foreach ($day['outlets'] as $outlet)
                                                    <div
                                                        x-data="{ open: true }"
                                                        wire:key="outlet-box-{{ $day['date'] }}-{{ $outlet['outlet_id'] }}"
                                                        class="overflow-hidden rounded-lg border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900"
                                                    >
                                                        {{-- Header Outlet + Subtotal Outlet --}}
                                                        <button
                                                            type="button"
                                                            x-on:click="open = !open"
                                                            class="flex w-full flex-wrap items-center justify-between gap-2 bg-gray-100/80 px-3 py-2 text-left text-xs transition-colors hover:bg-gray-100 dark:bg-gray-800 dark:hover:bg-gray-800/80"
                                                        >
                                                            <div class="flex items-center gap-2">
                                                                <span class="font-mono text-gray-500 dark:text-gray-400" x-text="open ? '▾' : '▸'">▾</span>
                                                                <span class="text-sm font-semibold text-gray-950 dark:text-white">{{ $outlet['outlet_name'] }}</span>
                                                                <span class="text-gray-500 dark:text-gray-400">({{ $outlet['shift_count'] }} shift · {{ number_format($outlet['qty'], 0, ',', '.') }} item)</span>
                                                            </div>
                                                            <div class="flex flex-wrap items-center gap-3 text-right sm:gap-4">
                                                                <span><span class="text-gray-500 dark:text-gray-400">Jual:</span> <strong class="text-gray-950 dark:text-white">{{ $idr($outlet['harga_jual']) }}</strong></span>
                                                                <span><span class="text-gray-500 dark:text-gray-400">HPP:</span> <strong class="text-gray-700 dark:text-gray-200">{{ $idr($outlet['hpp']) }}</strong></span>
                                                                <span><span class="text-gray-500 dark:text-gray-400">Margin:</span> <strong class="text-gray-950 dark:text-white">{{ $idr($outlet['margin']) }}</strong></span>
                                                                <span><span class="text-gray-500 dark:text-gray-400">Ops:</span> <strong class="text-warning-700 dark:text-warning-400">{{ $idr($outlet['biaya_operasional']) }}</strong></span>
                                                                <span><span class="text-gray-500 dark:text-gray-400">Laba:</span> <strong class="{{ $outlet['laba_bersih'] < 0 ? 'text-danger-600 dark:text-danger-400' : 'text-success-600 dark:text-success-400' }}">{{ $idr($outlet['laba_bersih']) }}</strong></span>
                                                            </div>
                                                        </button>

                                                        {{-- Rincian Per Item Menu + Potongan Biaya Operasional di Outlet --}}
                                                        <div x-show="open" class="divide-y divide-gray-200 dark:divide-gray-700">
                                                            <div class="overflow-x-auto">
                                                                @if (count($outlet['items']) === 0)
                                                                    <p class="px-3 py-2 text-xs text-gray-500 dark:text-gray-400">Tidak ada item terjual pada shift ini.</p>
                                                                @else
                                                                    <table class="w-full min-w-[640px] text-left text-xs">
                                                                        <thead class="border-b border-gray-100 text-gray-500 dark:border-gray-800 dark:text-gray-400">
                                                                            <tr>
                                                                                <th class="px-3 py-2 font-medium">Menu</th>
                                                                                <th class="px-3 py-2 text-right font-medium">Harga Menu</th>
                                                                                <th class="px-3 py-2 text-right font-medium">Qty</th>
                                                                                <th class="px-3 py-2 text-right font-medium">Harga Jual</th>
                                                                                <th class="px-3 py-2 text-right font-medium">HPP</th>
                                                                                <th class="px-3 py-2 text-right font-medium">Margin</th>
                                                                            </tr>
                                                                        </thead>
                                                                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                                                            @foreach ($outlet['items'] as $item)
                                                                                <tr>
                                                                                    <td class="px-3 py-1.5 font-medium text-gray-900 dark:text-white">{{ $item['product_name'] }}</td>
                                                                                    <td class="px-3 py-1.5 text-right text-gray-600 dark:text-gray-300">{{ $idr($item['harga_menu']) }}</td>
                                                                                    <td class="px-3 py-1.5 text-right text-gray-700 dark:text-gray-300">
                                                                                        {{ number_format($item['qty'], 0, ',', '.') }}
                                                                                        @if ($item['kupon_qty'] > 0)
                                                                                            <span class="text-gray-400">({{ $item['kupon_qty'] }} kupon)</span>
                                                                                        @endif
                                                                                    </td>
                                                                                    <td class="px-3 py-1.5 text-right font-medium text-gray-900 dark:text-white">{{ $idr($item['harga_jual']) }}</td>
                                                                                    <td class="px-3 py-1.5 text-right text-gray-700 dark:text-gray-300">{{ $idr($item['hpp']) }}</td>
                                                                                    <td class="px-3 py-1.5 text-right font-medium {{ $item['margin'] < 0 ? 'text-danger-600 dark:text-danger-400' : 'text-gray-900 dark:text-white' }}">{{ $idr($item['margin']) }}</td>
                                                                                </tr>
                                                                            @endforeach
                                                                        </tbody>
                                                                        <tfoot class="border-t border-gray-200 bg-gray-50 font-semibold dark:border-gray-700 dark:bg-gray-800/50">
                                                                            <tr>
                                                                                <td class="px-3 py-1.5 text-gray-700 dark:text-gray-200" colspan="2">Subtotal Penjualan {{ $outlet['outlet_name'] }}</td>
                                                                                <td class="px-3 py-1.5 text-right text-gray-700 dark:text-gray-200">{{ number_format($outlet['qty'], 0, ',', '.') }}</td>
                                                                                <td class="px-3 py-1.5 text-right text-gray-950 dark:text-white">{{ $idr($outlet['harga_jual']) }}</td>
                                                                                <td class="px-3 py-1.5 text-right text-gray-700 dark:text-gray-200">{{ $idr($outlet['hpp']) }}</td>
                                                                                <td class="px-3 py-1.5 text-right text-gray-950 dark:text-white">{{ $idr($outlet['margin']) }}</td>
                                                                            </tr>
                                                                        </tfoot>
                                                                    </table>
                                                                @endif
                                                            </div>

                                                            {{-- Ringkasan Biaya Operasional (dari closing stock) & Laba Bersih Outlet --}}
                                                            <div class="bg-gray-50/60 px-3 py-2.5 text-xs dark:bg-gray-800/30">
                                                                @if (count($outlet['operational_items']) > 0)
                                                                    <div class="mb-2 font-medium text-gray-700 dark:text-gray-300">
                                                                        Biaya Operasional (Closing Stock — selisih kurang bahan operasional):
                                                                    </div>
                                                                    <div class="mb-2 flex flex-col gap-1">
                                                                        @foreach ($outlet['operational_items'] as $op)
                                                                            <div class="flex items-center justify-between text-gray-600 dark:text-gray-300">
                                                                                <span>
                                                                                    {{ $op['ingredient_name'] }}
                                                                                    <span class="text-gray-400">({{ $fmtQty($op['rugi_qty']) }} {{ $op['unit'] }} × {{ $idr($op['unit_price']) }})</span>
                                                                                </span>
                                                                                <span class="font-medium text-warning-700 dark:text-warning-400">−{{ $idr($op['biaya_operasional']) }}</span>
                                                                            </div>
                                                                        @endforeach
                                                                    </div>
                                                                @endif

                                                                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-200 pt-2 font-semibold dark:border-gray-700">
                                                                    <span class="text-gray-700 dark:text-gray-200">
                                                                        Total Biaya Operasional:
                                                                        <span class="text-warning-700 dark:text-warning-400">{{ $idr($outlet['biaya_operasional']) }}</span>
                                                                    </span>
                                                                    <span class="{{ $outlet['laba_bersih'] < 0 ? 'text-danger-600 dark:text-danger-400' : 'text-success-600 dark:text-success-400' }}">
                                                                        Laba Bersih {{ $outlet['outlet_name'] }}: {{ $idr($outlet['laba_bersih']) }}
                                                                    </span>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                @endforeach
                                            </div>
                                        </td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                        <tfoot class="border-t-2 border-gray-300 bg-gray-50 font-semibold dark:border-gray-600 dark:bg-gray-800/60">
                            <tr>
                                <td class="py-3 pr-4 text-gray-950 dark:text-white">
                                    Total ({{ $t['days_count'] }} hari · {{ $t['shift_count'] }} shift)
                                </td>
                                <td class="py-3 pr-4 text-right text-gray-950 dark:text-white">{{ number_format($t['qty'], 0, ',', '.') }}</td>
                                <td class="py-3 pr-4 text-right text-gray-950 dark:text-white">{{ $idr($t['harga_jual']) }}</td>
                                <td class="py-3 pr-4 text-right text-gray-700 dark:text-gray-200">{{ $idr($t['hpp']) }}</td>
                                <td class="py-3 pr-4 text-right {{ $t['margin'] < 0 ? 'text-danger-600 dark:text-danger-400' : 'text-gray-950 dark:text-white' }}">{{ $idr($t['margin']) }}</td>
                                <td class="py-3 pr-4 text-right text-warning-700 dark:text-warning-400">{{ $idr($t['biaya_operasional']) }}</td>
                                <td class="py-3 text-right {{ $t['laba_bersih'] < 0 ? 'text-danger-600 dark:text-danger-400' : 'text-success-600 dark:text-success-400' }}">{{ $idr($t['laba_bersih']) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>
