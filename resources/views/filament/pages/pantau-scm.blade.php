<x-filament-panels::page>
    @php
        $pipeline = $this->getPipeline();
        $stock = $this->getStock();
        $q = $this->getQuality();
        $card = 'rounded-lg border border-gray-200 p-3 dark:border-gray-700';
    @endphp

    <div class="flex flex-col gap-6">
        <p class="text-sm text-gray-500 dark:text-gray-400">Tampilan pantau saja — tidak ada tombol aksi di sini. Tindakan dilakukan SPV tiap tahap.</p>

        <x-filament::section heading="Posisi pipeline sekarang" description="Jumlah antrean di tiap tahap dan umur yang tertua. Merah = melewati batas wajar (SLA).">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <th class="py-1.5 pr-4 font-medium">Tahap</th>
                            <th class="py-1.5 pr-4 text-right font-medium">Jumlah</th>
                            <th class="py-1.5 pr-4 text-right font-medium">Tertua</th>
                            <th class="py-1.5 text-right font-medium">Batas</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach ($pipeline as $r)
                            <tr>
                                <td class="py-1.5 pr-4 text-gray-950 dark:text-white">{{ $r['label'] }}</td>
                                <td class="py-1.5 pr-4 text-right font-semibold">{{ $r['count'] }}</td>
                                <td class="py-1.5 pr-4 text-right {{ $r['late'] ? 'font-semibold text-danger-600 dark:text-danger-400' : '' }}">{{ $r['oldest'] === null ? '—' : $r['oldest'].' hari' }}</td>
                                <td class="py-1.5 text-right text-gray-500 dark:text-gray-400">{{ $r['slaDays'] ? $r['slaDays'].' hari' : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>

        <x-filament::section heading="Stok & kedaluwarsa">
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                @foreach ([
                    ['Gudang kosong', $stock['kosong'], $stock['kosong'] > 0],
                    ['Gudang menipis', $stock['menipis'], $stock['menipis'] > 0],
                    ['Lot gudang lewat', $stock['gudangLewat'], $stock['gudangLewat'] > 0],
                    ['Lot gudang segera', $stock['gudangSegera'], false],
                    ['Lot outlet lewat', $stock['outletLewat'], $stock['outletLewat'] > 0],
                    ['Lot outlet segera', $stock['outletSegera'], false],
                ] as [$label, $value, $bad])
                    <div class="{{ $card }}">
                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</div>
                        <div class="mt-0.5 text-lg font-semibold {{ $bad ? 'text-danger-600 dark:text-danger-400' : 'text-gray-950 dark:text-white' }}">{{ $value }}</div>
                    </div>
                @endforeach
            </div>

            @if (count($stock['bermasalah']))
                <h3 class="mt-4 text-sm font-semibold text-gray-950 dark:text-white">Stok gudang di bawah minimum</h3>
                <ul class="mt-1 text-sm text-gray-700 dark:text-gray-300">
                    @foreach ($stock['bermasalah'] as $b)
                        <li>{{ $b['name'] }} — {{ rtrim(rtrim(number_format($b['stock'], 2, ',', '.'), '0'), ',') }} / min {{ rtrim(rtrim(number_format($b['min'], 2, ',', '.'), '0'), ',') }} {{ $b['unit'] }} ({{ $b['status'] }})</li>
                    @endforeach
                </ul>
            @endif

            @if ($stock['outletLots']->isNotEmpty())
                <h3 class="mt-4 text-sm font-semibold text-gray-950 dark:text-white">Lot di outlet yang lewat / segera kedaluwarsa</h3>
                <div class="mt-2 overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <th class="py-1.5 pr-4 font-medium">Outlet</th>
                                <th class="py-1.5 pr-4 font-medium">Bahan</th>
                                <th class="py-1.5 pr-4 font-medium">Lot</th>
                                <th class="py-1.5 pr-4 text-right font-medium">Sisa</th>
                                <th class="py-1.5 font-medium">Kedaluwarsa</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($stock['outletLots'] as $l)
                                @php $over = $l->expiry_date->isBefore(today()); @endphp
                                <tr>
                                    <td class="py-1.5 pr-4">{{ $l->outlet->name }}</td>
                                    <td class="py-1.5 pr-4">{{ $l->ingredient->name }}</td>
                                    <td class="py-1.5 pr-4 font-mono text-xs">{{ $l->lot_no }}</td>
                                    <td class="py-1.5 pr-4 text-right">{{ rtrim(rtrim(number_format((float) $l->qty_remaining, 2, ',', '.'), '0'), ',') }} {{ $l->ingredient->unit }}</td>
                                    <td class="py-1.5 {{ $over ? 'font-semibold text-danger-600 dark:text-danger-400' : '' }}">{{ $l->expiry_date->translatedFormat('d M Y') }}{{ $over ? ' (lewat)' : '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>

        <x-filament::section heading="Mutu & susut — 30 hari terakhir">
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                @foreach ([
                    ['Batch selesai', $q['batchSelesai']],
                    ['QC gagal', $q['qcGagal'].($q['qcGagalPct'] !== null ? ' ('.$q['qcGagalPct'].'%)' : '')],
                    ['Dimusnahkan', $q['dimusnahkan']],
                    ['Lot dibuang', $q['lotDibuang']],
                    ['Nilai susut', $this->formatRupiah($q['nilaiSusut'])],
                    ['Nilai nota kredit', $this->formatRupiah($q['nilaiKredit'])],
                    ['Retur barang rusak', $q['returRusak']],
                    ['Retur kelebihan stok', $q['returKelebihan']],
                    ['Nilai pengiriman', $this->formatRupiah($q['nilaiPengiriman'])],
                ] as [$label, $value])
                    <div class="{{ $card }}">
                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</div>
                        <div class="mt-0.5 text-lg font-semibold text-gray-950 dark:text-white">{{ $value }}</div>
                    </div>
                @endforeach
            </div>
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Rincian per bahan dan cetak PDF/Excel ada di menu Laporan Produksi. Nilai pengiriman adalah nilai antar-PT (harga serah) dan tidak dihitung sebagai pendapatan konsolidasi.</p>
        </x-filament::section>
    </div>
</x-filament-panels::page>
