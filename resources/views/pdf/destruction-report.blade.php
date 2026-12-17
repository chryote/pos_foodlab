@extends('pdf.layout')

@section('title', 'Berita Acara')
@section('subtitle', $kind === 'paket' ? 'Berita Acara Pemusnahan Paket' : 'Berita Acara Pembuangan Lot Gudang')

@section('content')
    @php
        $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    @endphp

    @if ($kind === 'paket')
        @php
            $batch = $packing->productionBatch;
            $po = $batch->purchaseOrder;
        @endphp
        <h1>Berita Acara Pemusnahan Paket</h1>
        <div class="muted" style="margin-bottom: 12px;">Paket tidak lolos QC dinyatakan dimusnahkan dan diproduksi ulang.</div>

        <table class="kv">
            <tr><td>Tanggal pemusnahan</td><td><strong>{{ $packing->disposition_at?->translatedFormat('d F Y H:i') ?? '—' }}</strong></td></tr>
            <tr><td>No. batch</td><td>{{ $batch->batch_no }}</td></tr>
            @if ($po)
                <tr><td>Purchase Order</td><td>{{ $po->po_no }} — {{ $po->outlet->name }}</td></tr>
            @endif
            <tr><td>Alasan QC gagal</td><td>{{ \App\Services\Scm\PackingOrderService::QC_FAIL_REASONS[$packing->qc_fail_reason] ?? '—' }}@if ($packing->qc_note) — {{ $packing->qc_note }}@endif</td></tr>
            <tr><td>Kemas ulang sebelumnya</td><td>{{ $packing->repack_count }}×</td></tr>
            <tr><td>Keterangan pemusnahan</td><td>{{ $packing->disposition_note ?? '—' }}</td></tr>
            <tr><td>Dimusnahkan oleh</td><td>{{ $packing->dispositionBy?->name ?? '—' }}</td></tr>
        </table>

        <h2>Barang yang dimusnahkan</h2>
        <table>
            <thead><tr><th>#</th><th>Bahan</th><th>Satuan</th><th class="num">Jumlah</th></tr></thead>
            <tbody>
                @foreach ($packing->items as $i => $item)
                    <tr>
                        <td>{{ $i + 1 }}</td>
                        <td>{{ $item->ingredient->name }}</td>
                        <td>{{ $item->ingredient->unit }}</td>
                        <td class="num">{{ $fmt($item->qty_dikemas) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        @php $thumbs = \App\Support\ImageThumb::many($packing->qc_fail_photo_paths); @endphp
        @if ($thumbs)
            <h2>Foto bukti QC gagal</h2>
            @foreach ($thumbs as $src)
                <img src="{{ $src }}" style="height: 120px; margin-right: 6px; border: 1px solid #e5e7eb;" alt="Foto QC gagal">
            @endforeach
        @endif
    @else
        <h1>Berita Acara Pembuangan Lot Gudang</h1>
        <div class="muted" style="margin-bottom: 12px;">Lot dibuang dari gudang PT Produksi dan dicatat sebagai susut.</div>

        <table class="kv">
            <tr><td>Tanggal</td><td><strong>{{ $movement->created_at->translatedFormat('d F Y H:i') }}</strong></td></tr>
            <tr><td>Bahan</td><td>{{ $movement->ingredient->name }} ({{ $movement->ingredient->code }})</td></tr>
            <tr><td>Lot</td><td>{{ $lot?->lot_no ?? '—' }}</td></tr>
            <tr><td>Kedaluwarsa lot</td><td>{{ $lot?->expiry_date?->translatedFormat('d F Y') ?? '—' }}</td></tr>
            <tr><td>Jumlah dibuang</td><td><strong>{{ $fmt(abs($movement->qty)) }} {{ $movement->ingredient->unit }}</strong></td></tr>
            <tr><td>Alasan</td><td>{{ $movement->note }}</td></tr>
            <tr><td>Dibuang oleh</td><td>{{ $movement->createdBy?->name ?? '—' }}</td></tr>
        </table>
    @endif

    <table class="sign">
        <tr>
            <td><span class="line">Pelaksana</span></td>
            <td><span class="line">Saksi 1</span></td>
            <td><span class="line">Saksi 2 / SPV</span></td>
        </tr>
    </table>
@endsection
