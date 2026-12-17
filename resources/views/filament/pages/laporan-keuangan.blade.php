<x-filament-panels::page>
    <div class="flex flex-col gap-6">
        <div class="flex items-center gap-2">
            <label for="periodMonth" class="text-sm font-medium text-gray-700 dark:text-gray-300">Periode</label>
            <input
                type="month"
                id="periodMonth"
                wire:model.live="periodMonth"
                class="fi-input block rounded-lg border-gray-300 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800"
            />
        </div>

        <x-filament::section>
            <x-slot name="heading">
                <div class="flex items-center gap-2.5">
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-success-50 text-success-600 dark:bg-success-500/10 dark:text-success-400">
                        <x-heroicon-o-document-chart-bar class="h-4 w-4" />
                    </span>
                    Rekap Konsolidasi Holding
                </div>
            </x-slot>
            <x-slot name="description">Jumlah semua PT, termasuk beban gaji PT Holding.</x-slot>

            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-5">
                @php
                    $isLoss = $consolidated['totalNetProfit'] < 0;
                    $tiles = [
                        ['label' => 'Total Pendapatan', 'value' => $consolidated['totalRevenue'], 'prev' => $previous['totalRevenue'] ?? null, 'icon' => 'currency-dollar', 'accent' => 'primary'],
                        ['label' => 'Total HPP', 'value' => $consolidated['totalCogs'], 'prev' => $previous['totalCogs'] ?? null, 'icon' => 'receipt-percent', 'accent' => 'primary'],
                        ['label' => 'Total Beban Operasional', 'value' => $consolidated['totalOperationalExpenses'], 'prev' => $previous['totalOperationalExpenses'] ?? null, 'icon' => 'building-office-2', 'accent' => 'primary'],
                        ['label' => 'Total Beban Payroll', 'value' => $consolidated['totalPayrollExpenses'], 'prev' => $previous['totalPayrollExpenses'] ?? null, 'icon' => 'banknotes', 'accent' => 'primary'],
                        ['label' => 'Total Laba Bersih', 'value' => $consolidated['totalNetProfit'], 'prev' => $previous['totalNetProfit'] ?? null, 'icon' => 'chart-bar', 'accent' => $isLoss ? 'danger' : 'success', 'profit' => true],
                    ];
                    // Pembanding bulan sebelumnya: persen untuk angka biasa; laba (bisa negatif) memakai selisih rupiah. Abu-abu: naik/turun bukan selalu baik/buruk.
                    // Bulan berjalan baru sebagian: membandingkannya dengan bulan penuh menyesatkan, jadi tampilkan angka bulan lalu saja.
                    $isCurrentMonth = \Carbon\Carbon::parse($periodMonth)->isSameMonth(now());
                    $delta = function ($tile) use ($isCurrentMonth) {
                        $prev = $tile['prev'] ?? null;
                        if ($prev === null) {
                            return null;
                        }
                        if ($isCurrentMonth) {
                            return 'bulan lalu (penuh): '.((float) $prev < 0 ? '−' : '').\App\Filament\Support\Idr::format(abs((float) $prev));
                        }
                        if ((float) $prev == 0.0) {
                            return 'bulan lalu: Rp0';
                        }
                        $diff = (float) $tile['value'] - (float) $prev;
                        $arrow = $diff > 0 ? '▲' : ($diff < 0 ? '▼' : '■');
                        $amount = ($tile['profit'] ?? false)
                            ? \App\Filament\Support\Idr::format(abs($diff))
                            : number_format(abs($diff) / abs((float) $prev) * 100, 1, ',', '.').'%';

                        return $arrow.' '.$amount.' dibanding bulan lalu';
                    };
                    $accentClasses = [
                        'primary' => ['bg-primary-50 dark:bg-primary-500/10', 'text-primary-600 dark:text-primary-400'],
                        'success' => ['bg-success-50 dark:bg-success-500/10', 'text-success-600 dark:text-success-400'],
                        'danger' => ['bg-danger-50 dark:bg-danger-500/10', 'text-danger-600 dark:text-danger-400'],
                    ];
                @endphp
                @foreach ($tiles as $tile)
                    @php [$bg, $text] = $accentClasses[$tile['accent']]; @endphp
                    <div class="rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                        <span class="flex h-8 w-8 items-center justify-center rounded-lg {{ $bg }} {{ $text }}">
                            <x-dynamic-component :component="'heroicon-o-'.$tile['icon']" class="h-4 w-4" />
                        </span>
                        <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $tile['label'] }}</div>
                        <div @class([
                            'text-xl font-semibold text-gray-950 dark:text-white',
                            'text-success-600 dark:text-success-400' => ($tile['profit'] ?? false) && $tile['value'] >= 0,
                            'text-danger-600 dark:text-danger-400' => ($tile['profit'] ?? false) && $tile['value'] < 0,
                        ])>
                            {{ \App\Filament\Support\Idr::format($tile['value']) }}
                        </div>
                        @if ($d = $delta($tile))
                            <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $d }}</div>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Laporan per PT</x-slot>

            <div class="overflow-x-auto">
                <table class="fi-ta-table w-full min-w-[820px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-gray-700">
                            <th class="p-2 font-medium text-gray-500 dark:text-gray-400">PT</th>
                            <th class="p-2 text-right font-medium text-gray-500 dark:text-gray-400">Pendapatan</th>
                            <th class="p-2 text-right font-medium text-gray-500 dark:text-gray-400">HPP</th>
                            <th class="p-2 text-right font-medium text-gray-500 dark:text-gray-400">Beban Ops.</th>
                            <th class="p-2 text-right font-medium text-gray-500 dark:text-gray-400">Beban Payroll</th>
                            <th class="p-2 text-right font-medium text-gray-500 dark:text-gray-400">Kas Lunas</th>
                            <th class="p-2 text-right font-medium text-gray-500 dark:text-gray-400" title="Nilai pengiriman PT Produksi ke outlet (harga serah). Informasi saja, tidak masuk pendapatan/HPP konsolidasi.">Kirim Internal*</th>
                            <th class="p-2 text-right font-medium text-gray-500 dark:text-gray-400">Laba Bersih</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($consolidated['perCompany'] as $report)
                            <tr class="border-b border-gray-100 last:border-0 dark:border-gray-800">
                                <td class="p-2">
                                    <div class="font-medium text-gray-950 dark:text-white">{{ $report['companyName'] }}</div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ ucfirst($report['companyType']) }}</div>
                                </td>
                                <td class="p-2 text-right">{{ \App\Filament\Support\Idr::format($report['revenue']) }}</td>
                                <td class="p-2 text-right">{{ \App\Filament\Support\Idr::format($report['cogs']) }}</td>
                                <td class="p-2 text-right">{{ \App\Filament\Support\Idr::format($report['operationalExpenses']) }}</td>
                                <td class="p-2 text-right">{{ \App\Filament\Support\Idr::format($report['payrollExpenses']) }}@if ($report['payrollDraft'] ?? false) <span class="block text-xs text-warning-600 dark:text-warning-400">gaji belum final</span>@endif</td>
                                <td class="p-2 text-right">{{ \App\Filament\Support\Idr::format($report['cashConfirmed']) }}</td>
                                <td class="p-2 text-right text-gray-500 dark:text-gray-400">{{ in_array($report['companyType'], ['produksi', 'penjualan']) ? \App\Filament\Support\Idr::format($report['internalValue'] ?? 0) : '—' }}</td>
                                <td @class([
                                    'p-2 text-right font-semibold',
                                    'text-success-600 dark:text-success-400' => $report['netProfit'] >= 0,
                                    'text-danger-600 dark:text-danger-400' => $report['netProfit'] < 0,
                                ])>
                                    {{ \App\Filament\Support\Idr::format($report['netProfit']) }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($consolidated['payrollDraft'] ?? false)
                <p class="mt-3 rounded-lg bg-warning-50 p-2 text-xs text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">Ada periode gaji yang belum difinalkan; beban payroll dan laba bersih bulan ini belum angka akhir.</p>
            @endif
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                * HPP PT Penjualan memakai harga serah dari PT Produksi dan masih dummy (resep belum final). PT Produksi mencatat
                pengiriman ke outlet sebagai pendapatan (harga serah) dan HPP-nya sebesar biaya produksi bahan.
                Di total konsolidasi, penjualan internal sebesar <strong>{{ \App\Filament\Support\Idr::format($consolidated['eliminasiInternal'] ?? 0) }}</strong>
                dieliminasi dari pendapatan dan HPP agar tidak terhitung dua kali; laba bersih tidak berubah oleh eliminasi.
                Selisih waktu antara pengiriman dan pemakaian di outlet (stok di outlet) belum diperhitungkan.
            </p>
        </x-filament::section>
    </div>
</x-filament-panels::page>
