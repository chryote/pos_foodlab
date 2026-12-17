<x-filament-panels::page>
    @php
        $report = $this->getReport();
        [$from, $to] = $this->getRange();
        $k = $report['kpi'];
        $maxDaily = max(1, collect($report['daily'])->max('count'));
        $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
        $fmtMin = fn ($m) => \App\Services\Dsh\ProductionReportService::formatMinutes($m);
        $tiles = [
            ['label' => 'Batch selesai', 'value' => $k['batchSelesai'], 'hint' => $k['batchStok'].' produksi stok · '.$k['dariStok'].' dipenuhi dari stok', 'accent' => 'success'],
            ['label' => 'Rata-rata waktu proses', 'value' => $fmtMin($k['avgDurationMinutes']), 'hint' => 'mulai sampai selesai', 'accent' => 'primary'],
            ['label' => 'Capaian vs rencana PO', 'value' => $k['avgYield'] === null ? '—' : $k['avgYield'].'%', 'hint' => 'rata-rata hasil / diminta', 'accent' => ($k['avgYield'] !== null && $k['avgYield'] < 95) ? 'warning' : 'primary'],
            ['label' => 'QC gagal', 'value' => $k['qcGagalPct'] === null ? '—' : $k['qcGagalPct'].'%', 'hint' => $k['qcGagal'].' dari '.$k['qcDiperiksa'].' paket diperiksa', 'accent' => ($k['qcGagalPct'] ?? 0) > 5 ? 'danger' : 'success'],
            ['label' => 'Kemas ulang', 'value' => $k['kemasUlang'], 'hint' => 'paket QC gagal dikemas ulang', 'accent' => 'warning'],
            ['label' => 'Dimusnahkan', 'value' => $k['dimusnahkan'], 'hint' => 'batch, diproduksi ulang', 'accent' => $k['dimusnahkan'] > 0 ? 'danger' : 'gray'],
            ['label' => 'Dibatalkan', 'value' => $k['dibatalkan'], 'hint' => 'batch dibatalkan sebelum selesai', 'accent' => 'gray'],
            ['label' => 'Nilai pengiriman', 'value' => \App\Filament\Support\Idr::format($k['nilaiPengiriman']), 'hint' => 'invoice disetujui (harga serah)', 'accent' => 'primary'],
            ['label' => 'Nilai susut (est.)', 'value' => \App\Filament\Support\Idr::format($k['nilaiSusut']), 'hint' => 'dimusnahkan + dibuang × biaya produksi', 'accent' => $k['nilaiSusut'] > 0 ? 'danger' : 'gray'],
            ['label' => 'Nilai nota kredit', 'value' => \App\Filament\Support\Idr::format($k['nilaiKredit']), 'hint' => 'retur barang rusak dikreditkan', 'accent' => $k['nilaiKredit'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Tagihan selisih (kurang)', 'value' => \App\Filament\Support\Idr::format($report['receiving']['kurangNilai']), 'hint' => $report['receiving']['kurangJumlah'].' penerimaan · belum diselesaikan '.\App\Filament\Support\Idr::format($report['receiving']['tagihanBukaNilai']).' ('.$report['receiving']['tagihanBukaJumlah'].')', 'accent' => $report['receiving']['tagihanBukaNilai'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Kelebihan diterima', 'value' => $report['receiving']['lebihJumlah'], 'hint' => 'penerimaan, nilai '.\App\Filament\Support\Idr::format($report['receiving']['lebihNilai']).' (info)', 'accent' => 'gray'],
            ['label' => 'Lot dibuang', 'value' => $k['lotDibuang'], 'hint' => 'kedaluwarsa / rusak (susut gudang)', 'accent' => $k['lotDibuang'] > 0 ? 'danger' : 'gray'],
            ['label' => 'Retur barang rusak', 'value' => $k['returRusak'], 'hint' => $k['returGanti'].' ganti baru · '.$k['returKredit'].' kredit · '.$k['returTolak'].' ditolak', 'accent' => $k['returRusak'] > 0 ? 'warning' : 'gray'],
            ['label' => 'Retur kelebihan stok', 'value' => $k['returKelebihan'], 'hint' => $k['returKembali'].' diterima kembali ke gudang', 'accent' => 'gray'],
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
            <x-slot name="heading">Batch selesai per hari</x-slot>
            <div class="flex h-32 items-end gap-1" role="img" aria-label="Grafik batch selesai per hari">
                @foreach ($report['daily'] as $d)
                    <div class="group relative flex h-full min-w-0 flex-1 flex-col justify-end" title="{{ $d['label'] }}: {{ $d['count'] }} batch">
                        <div class="w-full rounded-t bg-primary-500/80 {{ $d['count'] === 0 ? 'opacity-20' : '' }}" style="height: {{ $d['count'] === 0 ? 3 : max(6, $d['count'] / $maxDaily * 100) }}%"></div>
                    </div>
                @endforeach
            </div>
            <div class="mt-1 flex justify-between text-xs text-gray-500 dark:text-gray-400">
                <span>{{ $report['daily'][0]['label'] ?? '' }}</span>
                <span>puncak {{ $maxDaily }} batch/hari</span>
                <span>{{ $report['daily'][count($report['daily']) - 1]['label'] ?? '' }}</span>
            </div>
        </x-filament::section>

        <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
            <div class="xl:col-span-2">
                <x-filament::section>
                    <x-slot name="heading">Realisasi per bahan</x-slot>
                    <x-slot name="description">Target = target harian × jumlah hari. Capaian rencana = hasil dibanding jumlah yang diminta PO.</x-slot>

                    @if (count($report['perIngredient']) === 0)
                        <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada produksi atau target pada periode ini.</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                        <th class="py-1.5 pr-3 font-medium">Bahan</th>
                                        <th class="py-1.5 pr-3 text-right font-medium">Target</th>
                                        <th class="py-1.5 pr-3 text-right font-medium">Dihasilkan</th>
                                        <th class="py-1.5 pr-3 text-right font-medium">vs Target</th>
                                        <th class="py-1.5 pr-3 text-right font-medium">vs Rencana</th>
                                        <th class="py-1.5 pr-3 text-right font-medium">Dimusnahkan</th>
                                        <th class="py-1.5 text-right font-medium">Dibuang</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                    @foreach ($report['perIngredient'] as $r)
                                        <tr>
                                            <td class="py-1.5 pr-3 font-medium text-gray-950 dark:text-white">{{ $r['name'] }}</td>
                                            <td class="py-1.5 pr-3 text-right">{{ $fmt($r['target']) }} {{ $r['unit'] }}</td>
                                            <td class="py-1.5 pr-3 text-right">{{ $fmt($r['hasil']) }} {{ $r['unit'] }}</td>
                                            <td class="py-1.5 pr-3 text-right font-semibold {{ ($r['pct'] ?? 100) < 70 ? 'text-warning-600 dark:text-warning-400' : '' }}">{{ $r['pct'] === null ? '—' : $r['pct'].'%' }}</td>
                                            <td class="py-1.5 pr-3 text-right {{ ($r['capaianRencana'] ?? 100) < 95 ? 'text-danger-600 dark:text-danger-400' : '' }}">{{ $r['capaianRencana'] === null ? '—' : $r['capaianRencana'].'%' }}</td>
                                            <td class="py-1.5 pr-3 text-right {{ $r['dimusnahkan'] > 0 ? 'text-danger-600 dark:text-danger-400' : 'text-gray-400' }}">{{ $r['dimusnahkan'] > 0 ? $fmt($r['dimusnahkan']).' '.$r['unit'] : '—' }}</td>
                                            <td class="py-1.5 text-right {{ $r['dibuang'] > 0 ? 'text-danger-600 dark:text-danger-400' : 'text-gray-400' }}">{{ $r['dibuang'] > 0 ? $fmt($r['dibuang']).' '.$r['unit'] : '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-filament::section>
            </div>

            <x-filament::section>
                <x-slot name="heading">Penyebab QC gagal</x-slot>
                @if (count($report['failReasons']) === 0)
                    <p class="text-sm text-gray-500 dark:text-gray-400">Tidak ada QC gagal pada periode ini.</p>
                @else
                    @php $maxReason = max(1, collect($report['failReasons'])->max('count')); @endphp
                    <div class="flex flex-col gap-3">
                        @foreach ($report['failReasons'] as $reason)
                            <div>
                                <div class="mb-1 flex items-baseline justify-between text-sm">
                                    <span class="text-gray-950 dark:text-white">{{ $reason['label'] }}</span>
                                    <span class="font-semibold">{{ $reason['count'] }}</span>
                                </div>
                                <div class="h-2 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-gray-800">
                                    <div class="h-2 rounded-full bg-danger-500" style="width: {{ $reason['count'] / $maxReason * 100 }}%"></div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-filament::section>
        </div>
    </div>
</x-filament-panels::page>
