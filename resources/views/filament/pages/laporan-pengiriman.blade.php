<x-filament-panels::page>
    @php
        $report = $this->getReport();
        [$from, $to] = $this->getRange();
        $k = $report['kpi'];
        $maxDaily = max(1, collect($report['daily'])->max('count'));
        $tiles = [
            ['label' => 'Pengiriman dimulai', 'value' => $k['dikirim'], 'hint' => $k['tiba'].' sudah tiba', 'accent' => 'success'],
            ['label' => 'Rata-rata waktu tempuh', 'value' => $k['avgTempuhJam'] === null ? '—' : $k['avgTempuhJam'].' jam', 'hint' => 'dari dikirim sampai tiba', 'accent' => 'primary'],
            ['label' => 'Terlambat', 'value' => $k['terlambat'], 'hint' => 'lebih dari '.$report['sla'].' jam di jalan', 'accent' => $k['terlambat'] > 0 ? 'danger' : 'gray'],
            ['label' => 'Kendala dilaporkan', 'value' => $k['kendala'], 'hint' => 'rusak, hilang, tertunda, dst.', 'accent' => $k['kendala'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Paket ditolak', 'value' => $k['ditolak'], 'hint' => 'dikembalikan ke Packing saat serah terima', 'accent' => $k['ditolak'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Tiba dikonfirmasi kasir', 'value' => $k['tibaOlehOutlet'], 'hint' => $k['tibaOlehSpv'].' dikonfirmasi SPV Pengiriman', 'accent' => 'gray'],
            ['label' => 'Siap diambil sekarang', 'value' => $k['siapDiambil'], 'hint' => 'lolos QC, menunggu diambil', 'accent' => $k['siapDiambil'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Di jalan sekarang', 'value' => $k['diJalanSekarang'], 'hint' => $k['lewatBatasSekarang'].' lewat batas waktu', 'accent' => $k['lewatBatasSekarang'] > 0 ? 'danger' : 'primary'],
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
            <p class="pb-2 text-sm text-gray-500 dark:text-gray-400">{{ $from->translatedFormat('d M Y') }} – {{ $to->translatedFormat('d M Y') }} ({{ $report['days'] }} hari)</p>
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
            <x-slot name="heading">Pengiriman dimulai per hari</x-slot>
            <div class="flex h-32 items-end gap-1" role="img" aria-label="Grafik pengiriman per hari">
                @foreach ($report['daily'] as $d)
                    <div class="group relative flex h-full min-w-0 flex-1 flex-col justify-end" title="{{ $d['label'] }}: {{ $d['count'] }} pengiriman">
                        <div class="w-full rounded-t bg-primary-500/80 {{ $d['count'] === 0 ? 'opacity-20' : '' }}" style="height: {{ $d['count'] === 0 ? 3 : max(6, $d['count'] / $maxDaily * 100) }}%"></div>
                    </div>
                @endforeach
            </div>
            <div class="mt-1 flex justify-between text-xs text-gray-500 dark:text-gray-400">
                <span>{{ $report['daily'][0]['label'] ?? '' }}</span>
                <span>puncak {{ $maxDaily }} pengiriman/hari</span>
                <span>{{ $report['daily'][count($report['daily']) - 1]['label'] ?? '' }}</span>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Kinerja per ekspedisi</x-slot>
            @if (count($report['perVendor']) === 0)
                <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada pengiriman pada periode ini.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs text-gray-500 dark:text-gray-400">
                            <tr><th class="py-1 pr-4">Ekspedisi</th><th class="py-1 pr-4 text-right">Dikirim</th><th class="py-1 pr-4 text-right">Tiba</th><th class="py-1 pr-4 text-right">Rata-rata (jam)</th><th class="py-1 pr-4 text-right">Terlambat</th><th class="py-1 text-right">Kendala</th></tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($report['perVendor'] as $v)
                                <tr>
                                    <td class="py-1.5 pr-4 font-medium text-gray-950 dark:text-white">{{ $v['vendor'] }}</td>
                                    <td class="py-1.5 pr-4 text-right">{{ $v['count'] }}</td>
                                    <td class="py-1.5 pr-4 text-right">{{ $v['delivered'] }}</td>
                                    <td class="py-1.5 pr-4 text-right">{{ $v['avgHours'] ?? '—' }}</td>
                                    <td class="py-1.5 pr-4 text-right {{ $v['late'] > 0 ? 'font-semibold text-danger-600 dark:text-danger-400' : '' }}">{{ $v['late'] }}</td>
                                    <td class="py-1.5 text-right {{ $v['incidents'] > 0 ? 'font-semibold text-warning-600 dark:text-warning-400' : '' }}">{{ $v['incidents'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            @foreach ([['Kendala per jenis', $report['incidentTypes'], 'Tidak ada kendala dilaporkan pada periode ini.', 'bg-warning-500'], ['Alasan paket ditolak saat serah terima', $report['rejectReasons'], 'Tidak ada paket yang ditolak pada periode ini.', 'bg-danger-500']] as [$heading, $reasons, $empty, $bar])
                <x-filament::section>
                    <x-slot name="heading">{{ $heading }}</x-slot>
                    @if (count($reasons) === 0)
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ $empty }}</p>
                    @else
                        @php $maxReason = max(1, collect($reasons)->max('count')); @endphp
                        <div class="flex flex-col gap-3">
                            @foreach ($reasons as $reason)
                                <div>
                                    <div class="mb-1 flex items-baseline justify-between text-sm">
                                        <span class="text-gray-950 dark:text-white">{{ $reason['label'] }}</span>
                                        <span class="font-semibold">{{ $reason['count'] }}</span>
                                    </div>
                                    <div class="h-2 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-gray-800">
                                        <div class="h-2 rounded-full {{ $bar }}" style="width: {{ $reason['count'] / $maxReason * 100 }}%"></div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </x-filament::section>
            @endforeach
        </div>
    </div>
</x-filament-panels::page>
