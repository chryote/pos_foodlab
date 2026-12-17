<x-filament-panels::page>
    @php
        $report = $this->getReport();
        [$from, $to] = $this->getRange();
        $t = $report['totals'];
        $idr = fn ($v) => \App\Filament\Support\Idr::format($v);
        $tiles = [
            ['label' => 'Penjualan', 'value' => $idr($t['sales']), 'hint' => $t['transactions'].' transaksi', 'accent' => 'primary'],
            ['label' => 'Dibatalkan', 'value' => $t['cancelled'], 'hint' => $t['cancelWaiting'].' permintaan menunggu', 'accent' => $t['cancelWaiting'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Selisih kas', 'value' => $idr($t['cashVariance']), 'hint' => 'jumlah selisih shift ditutup', 'accent' => abs($t['cashVariance']) >= (int) config('tasks.cash_variance_alert') ? 'danger' : 'gray'],
            ['label' => 'Setoran menunggu', 'value' => $t['handoverWaiting'], 'hint' => 'shift ditutup, kas belum diambil', 'accent' => $t['handoverWaiting'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Kerugian stok', 'value' => $idr($t['stockLoss']), 'hint' => 'stok kurang saat closing (perkiraan)', 'accent' => $t['stockLoss'] > 0 ? 'danger' : 'gray'],
            ['label' => 'Stok kritis', 'value' => $t['criticalStock'], 'hint' => 'bahan di bawah minimum (sekarang)', 'accent' => $t['criticalStock'] > 0 ? 'danger' : 'gray'],
            ['label' => 'Segera kedaluwarsa', 'value' => $t['expiringLots'], 'hint' => 'lot ≤ '.$report['warnDays'].' hari atau lewat', 'accent' => $t['expiringLots'] > 0 ? 'warning' : 'gray'],
            ['label' => 'PO menunggu', 'value' => $t['poWaiting'], 'hint' => 'menunggu persetujuan Anda', 'accent' => $t['poWaiting'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Retur menunggu', 'value' => $t['returWaiting'], 'hint' => 'menunggu persetujuan Anda', 'accent' => $t['returWaiting'] > 0 ? 'warning' : 'gray'],
        ];
        $accent = [
            'primary' => 'text-primary-600 dark:text-primary-400',
            'success' => 'text-success-600 dark:text-success-400',
            'warning' => 'text-warning-600 dark:text-warning-400',
            'danger' => 'text-danger-600 dark:text-danger-400',
            'gray' => 'text-gray-950 dark:text-white',
        ];
    @endphp

    <div class="flex flex-col gap-6">
        <div class="flex flex-wrap items-end gap-3">
            <div>
                <label for="period" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Periode</label>
                <select id="period" wire:model.live="period" class="fi-input block rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800">
                    @foreach (\App\Services\Dsh\ProductionReportService::PERIODS as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            @if (\App\Filament\Pages\LaporanRegion::isManagement())
                <div>
                    <label for="wilayah" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Wilayah</label>
                    <select id="wilayah" wire:model.live="wilayah" class="fi-input block rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800">
                        <option value="">Semua wilayah</option>
                        @foreach ($this->wilayahOptions() as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            @if ($period === 'kustom')
                <div>
                    <label for="from" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Dari</label>
                    <input type="date" id="from" wire:model.live="from" class="fi-input block rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800" />
                </div>
                <div>
                    <label for="to" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Sampai</label>
                    <input type="date" id="to" wire:model.live="to" class="fi-input block rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800" />
                </div>
            @endif
            <p class="pb-2 text-sm text-gray-500 dark:text-gray-400">{{ $from->translatedFormat('d M Y') }} – {{ $to->translatedFormat('d M Y') }} ({{ $report['days'] }} hari) · {{ count($report['rows']) }} outlet {{ \App\Filament\Pages\LaporanRegion::isManagement() ? (filled($wilayah) ? 'wilayah terpilih' : 'semua wilayah') : 'region Anda' }}</p>
        </div>

        <div class="grid grid-cols-2 gap-4 md:grid-cols-4">
            @foreach ($tiles as $tile)
                <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $tile['label'] }}</div>
                    <div class="mt-1 text-2xl font-semibold {{ $accent[$tile['accent']] }}">{{ $tile['value'] }}</div>
                    <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $tile['hint'] }}</div>
                </div>
            @endforeach
        </div>

        <x-filament::section>
            <x-slot name="heading">Per outlet</x-slot>
            <x-slot name="description">Penjualan, pembatalan, dan kas mengikuti periode; stok kritis, kedaluwarsa, dan antrean adalah kondisi sekarang.</x-slot>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                        <tr>
                            <th class="py-1 pr-4">Outlet</th>
                            <th class="py-1 pr-4 text-right">Penjualan</th>
                            <th class="py-1 pr-4 text-right">Transaksi</th>
                            <th class="py-1 pr-4 text-right">Batal</th>
                            <th class="py-1 pr-4 text-right">Selisih kas</th>
                            <th class="py-1 pr-4 text-right">Setoran menunggu</th>
                            <th class="py-1 pr-4 text-right">Kerugian stok</th>
                            <th class="py-1 pr-4 text-right">Stok kritis</th>
                            <th class="py-1 pr-4 text-right">Segera kedaluwarsa</th>
                            <th class="py-1 pr-4 text-right">PO (menunggu / ditolak)</th>
                            <th class="py-1 text-right">Retur menunggu</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach ($report['rows'] as $r)
                            <tr>
                                <td class="py-1.5 pr-4 font-medium text-gray-950 dark:text-white">{{ $r['outlet'] }}</td>
                                <td class="py-1.5 pr-4 text-right">{{ $idr($r['sales']) }}</td>
                                <td class="py-1.5 pr-4 text-right">{{ $r['transactions'] }}{{ $r['coupons'] ? ' ('.$r['coupons'].' kupon)' : '' }}</td>
                                <td class="py-1.5 pr-4 text-right">{{ $r['cancelled'] }}{{ $r['cancelWaiting'] ? ' ('.$r['cancelWaiting'].' menunggu)' : '' }}</td>
                                <td class="py-1.5 pr-4 text-right {{ abs($r['cashVariance']) >= (int) config('tasks.cash_variance_alert') ? 'font-semibold text-danger-600 dark:text-danger-400' : '' }}">{{ $idr($r['cashVariance']) }}</td>
                                <td class="py-1.5 pr-4 text-right {{ $r['handoverWaiting'] ? 'font-semibold text-warning-600 dark:text-warning-400' : '' }}">{{ $r['handoverWaiting'] }}</td>
                                <td class="py-1.5 pr-4 text-right {{ $r['stockLoss'] > 0 ? 'font-semibold text-danger-600 dark:text-danger-400' : '' }}">{{ $idr($r['stockLoss']) }}</td>
                                <td class="py-1.5 pr-4 text-right {{ $r['criticalStock'] ? 'font-semibold text-danger-600 dark:text-danger-400' : '' }}">{{ $r['criticalStock'] }}</td>
                                <td class="py-1.5 pr-4 text-right {{ $r['expiringLots'] ? 'font-semibold text-warning-600 dark:text-warning-400' : '' }}">{{ $r['expiringLots'] }}</td>
                                <td class="py-1.5 pr-4 text-right">{{ $r['poWaiting'] }} / {{ $r['poRejected'] }}</td>
                                <td class="py-1.5 text-right {{ $r['returWaiting'] ? 'font-semibold text-warning-600 dark:text-warning-400' : '' }}">{{ $r['returWaiting'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
