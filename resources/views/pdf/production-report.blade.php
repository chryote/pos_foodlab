@extends('pdf.layout')

@section('title', 'Laporan Produksi')
@section('subtitle', 'Laporan Produksi PT Produksi')

@section('content')
    @php
        $k = $report['kpi'];
        $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
        $fmtMin = fn ($m) => \App\Services\Dsh\ProductionReportService::formatMinutes($m);
    @endphp

    <h1>Laporan Produksi</h1>
    <div class="muted" style="margin-bottom: 12px;">{{ $from->translatedFormat('d F Y') }} — {{ $to->translatedFormat('d F Y') }} ({{ $report['days'] }} hari)</div>

    <h2>Ringkasan</h2>
    <table class="kv">
        <tr><td>Batch selesai</td><td><strong>{{ $k['batchSelesai'] }}</strong> ({{ $k['batchStok'] }} produksi stok, {{ $k['dariStok'] }} PO dipenuhi dari stok)</td></tr>
        <tr><td>Nilai pengiriman ke outlet</td><td>Rp{{ number_format($k['nilaiPengiriman'], 0, ',', '.') }} (invoice disetujui, harga serah)</td></tr>
        <tr><td>Nilai susut (estimasi)</td><td>Rp{{ number_format($k['nilaiSusut'], 0, ',', '.') }} (dimusnahkan + dibuang × biaya produksi estimasi)</td></tr>
        <tr><td>Nilai nota kredit retur</td><td>Rp{{ number_format($k['nilaiKredit'], 0, ',', '.') }}</td></tr>
        <tr><td>Tagihan selisih penerimaan (kurang)</td><td>Rp{{ number_format($report['receiving']['kurangNilai'], 0, ',', '.') }} ({{ $report['receiving']['kurangJumlah'] }} penerimaan; belum diselesaikan Rp{{ number_format($report['receiving']['tagihanBukaNilai'], 0, ',', '.') }})</td></tr>
        @foreach ($report['receiving']['rows'] as $r)
            <tr><td>&nbsp;&nbsp;— {{ $r['label'] }}</td><td>{{ $r['jumlah'] }} penerimaan · Rp{{ number_format($r['nilai'], 0, ',', '.') }} (belum diselesaikan Rp{{ number_format($r['buka'], 0, ',', '.') }})</td></tr>
        @endforeach
        <tr><td>Kelebihan diterima (info)</td><td>{{ $report['receiving']['lebihJumlah'] }} penerimaan · Rp{{ number_format($report['receiving']['lebihNilai'], 0, ',', '.') }}</td></tr>
        <tr><td>Rata-rata waktu proses</td><td>{{ $fmtMin($k['avgDurationMinutes']) }}</td></tr>
        <tr><td>Capaian vs rencana</td><td>{{ $k['avgYield'] === null ? '—' : $k['avgYield'].'%' }}</td></tr>
        <tr><td>QC gagal</td><td>{{ $k['qcGagal'] }} dari {{ $k['qcDiperiksa'] }} paket ({{ $k['qcGagalPct'] === null ? '—' : $k['qcGagalPct'].'%' }}); {{ $k['kemasUlang'] }} dikemas ulang</td></tr>
        <tr><td>Batch dimusnahkan / dibatalkan</td><td>{{ $k['dimusnahkan'] }} / {{ $k['dibatalkan'] }}</td></tr>
        <tr><td>Lot dibuang</td><td>{{ $k['lotDibuang'] }}</td></tr>
        <tr><td>Retur barang rusak</td><td>{{ $k['returRusak'] }} ({{ $k['returGanti'] }} ganti baru, {{ $k['returKredit'] }} kredit, {{ $k['returTolak'] }} ditolak)</td></tr>
        <tr><td>Retur kelebihan stok</td><td>{{ $k['returKelebihan'] }} ({{ $k['returKembali'] }} diterima kembali)</td></tr>
    </table>

    <h2>Realisasi per bahan</h2>
    <table>
        <thead>
            <tr>
                <th>Bahan</th><th class="num">Target</th><th class="num">Dihasilkan</th><th class="num">vs Target</th>
                <th class="num">vs Rencana</th><th class="num">Dimusnahkan</th><th class="num">Dibuang</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['perIngredient'] as $r)
                <tr>
                    <td>{{ $r['name'] }}</td>
                    <td class="num">{{ $fmt($r['target']) }} {{ $r['unit'] }}</td>
                    <td class="num">{{ $fmt($r['hasil']) }} {{ $r['unit'] }}</td>
                    <td class="num">{{ $r['pct'] === null ? '—' : $r['pct'].'%' }}</td>
                    <td class="num">{{ $r['capaianRencana'] === null ? '—' : $r['capaianRencana'].'%' }}</td>
                    <td class="num">{{ $r['dimusnahkan'] > 0 ? $fmt($r['dimusnahkan']) : '—' }}</td>
                    <td class="num">{{ $r['dibuang'] > 0 ? $fmt($r['dibuang']) : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="muted">Belum ada produksi atau target pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if (count($report['failReasons']) > 0)
        <h2>Penyebab QC gagal</h2>
        <table>
            <thead><tr><th>Alasan</th><th class="num">Jumlah</th></tr></thead>
            <tbody>
                @foreach ($report['failReasons'] as $reason)
                    <tr><td>{{ $reason['label'] }}</td><td class="num">{{ $reason['count'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif
@endsection
