<x-filament-panels::page>
    @php
        $report = $this->getReport();
        [$from, $to] = $this->getRange();
        $k = $report['kpi'];
        $maxDaily = max(1, collect($report['daily'])->max('count'));
        $fmtMin = fn ($m) => \App\Services\Dsh\ProductionReportService::formatMinutes($m);
        $tiles = [
            ['label' => 'Paket dikemas', 'value' => $k['dikemas'], 'hint' => 'hasil kemas dicatat pada periode ini', 'accent' => 'success'],
            ['label' => 'QC gagal', 'value' => $k['qcGagalPct'] === null ? '—' : $k['qcGagalPct'].'%', 'hint' => $k['qcGagal'].' gagal dari '.$k['qcDiperiksa'].' pemeriksaan', 'accent' => ($k['qcGagalPct'] ?? 0) > 5 ? 'danger' : 'success'],
            ['label' => 'Kemas ulang', 'value' => $k['kemasUlang'], 'hint' => 'paket QC gagal dikemas ulang', 'accent' => 'warning'],
            ['label' => 'Dimusnahkan', 'value' => $k['dimusnahkan'], 'hint' => 'paket dimusnahkan, diproduksi ulang', 'accent' => $k['dimusnahkan'] > 0 ? 'danger' : 'gray'],
            ['label' => 'Kemas kurang', 'value' => $k['kemasKurang'], 'hint' => $k['poSusulan'].' PO susulan dibuat', 'accent' => $k['kemasKurang'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Menunggu → dikemas', 'value' => $fmtMin($k['avgMenungguDikemas']), 'hint' => 'rata-rata sejak paket muncul', 'accent' => 'primary'],
            ['label' => 'Dikemas → QC lolos', 'value' => $fmtMin($k['avgDikemasKeQc']), 'hint' => 'rata-rata sampai lolos QC', 'accent' => 'primary'],
            ['label' => 'Antrean sekarang', 'value' => $k['antreanSekarang'], 'hint' => $k['lewatBatasSekarang'].' lewat batas waktu', 'accent' => $k['lewatBatasSekarang'] > 0 ? 'danger' : 'gray'],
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
            <x-slot name="heading">Paket dikemas per hari</x-slot>
            <div class="flex h-32 items-end gap-1" role="img" aria-label="Grafik paket dikemas per hari">
                @foreach ($report['daily'] as $d)
                    <div class="group relative flex h-full min-w-0 flex-1 flex-col justify-end" title="{{ $d['label'] }}: {{ $d['count'] }} paket">
                        <div class="w-full rounded-t bg-primary-500/80 {{ $d['count'] === 0 ? 'opacity-20' : '' }}" style="height: {{ $d['count'] === 0 ? 3 : max(6, $d['count'] / $maxDaily * 100) }}%"></div>
                    </div>
                @endforeach
            </div>
            <div class="mt-1 flex justify-between text-xs text-gray-500 dark:text-gray-400">
                <span>{{ $report['daily'][0]['label'] ?? '' }}</span>
                <span>puncak {{ $maxDaily }} paket/hari</span>
                <span>{{ $report['daily'][count($report['daily']) - 1]['label'] ?? '' }}</span>
            </div>
        </x-filament::section>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            @foreach ([['Penyebab QC gagal', $report['failReasons'], 'Tidak ada QC gagal pada periode ini.', 'bg-danger-500'], ['Alasan kemas kurang dari hasil produksi', $report['shortReasons'], 'Tidak ada paket yang dikemas kurang pada periode ini.', 'bg-warning-500']] as [$heading, $reasons, $empty, $bar])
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
