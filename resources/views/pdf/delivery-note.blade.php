@extends('pdf.layout')

@section('title', 'Surat Jalan')
@section('subtitle', 'Surat Jalan — bukti serah terima pengiriman')

@section('content')
    @php
        $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
        $pack = $shipment->packingOrder;
        $batch = $pack->productionBatch;
        $po = $batch->purchaseOrder;
        $outlet = $shipment->outlet;
    @endphp

    <table style="width: 100%; border: 0;">
        <tr>
            <td style="border: 0; padding: 0;">
                <h1>Surat Jalan {{ $batch->batch_no }}</h1>
                <div class="muted" style="margin-bottom: 10px;">Dicetak {{ now()->translatedFormat('d F Y H:i') }}</div>
            </td>
            <td style="border: 0; padding: 0; width: 90px; text-align: right;"><img src="{{ $qr }}" style="width: 80px; height: 80px;" alt="QR"></td>
        </tr>
    </table>

    <table class="kv">
        <tr><td>Kepada (outlet tujuan)</td><td><strong>{{ $outlet?->name ?? '—' }}</strong>@if ($outlet?->address)<br>{{ $outlet->address }}@endif</td></tr>
        <tr><td>No. PO</td><td>{{ $po?->po_no ?? '—' }}</td></tr>
        <tr><td>No. batch</td><td>{{ $batch->batch_no }}</td></tr>
        <tr><td>Ekspedisi</td><td>{{ $shipment->vendor_logistik ?: '—' }}@if ($shipment->tracking_no) · Resi / kendaraan: <strong>{{ $shipment->tracking_no }}</strong>@endif</td></tr>
        <tr><td>Jumlah kardus</td><td><strong>{{ $shipment->boxes_picked ?? $pack->box_count ?? '—' }}</strong></td></tr>
        <tr><td>Dikirim</td><td>{{ $shipment->shipped_at?->translatedFormat('d F Y H:i') }} oleh {{ $shipment->shippedBy?->name ?? '—' }}</td></tr>
        <tr><td>Dikemas / QC</td><td>{{ $pack->packedBy?->name ?? '—' }} / {{ $pack->qcBy?->name ?? '—' }}@if ($pack->qc_passed_at), QC lolos {{ $pack->qc_passed_at->translatedFormat('d M Y H:i') }}@endif</td></tr>
    </table>

    @if ($pack->handover_note)
        <p style="margin: 8px 0; padding: 6px 8px; border: 1px dashed #b45309; background: #fffbeb;"><strong>Perhatian:</strong> {{ $pack->handover_note }}</p>
    @endif

    <h2>Isi paket</h2>
    <table>
        <thead>
            <tr><th>#</th><th>Bahan</th><th>Satuan</th><th class="num">Jumlah</th><th>Kedaluwarsa terdekat</th><th style="width: 70px;">Cek (terima)</th></tr>
        </thead>
        <tbody>
            @foreach ($pack->items as $n => $item)
                <tr>
                    <td>{{ $n + 1 }}</td>
                    <td><strong>{{ $item->ingredient->name }}</strong></td>
                    <td>{{ $item->ingredient->unit }}</td>
                    <td class="num"><strong>{{ $fmt($item->qty_dikemas) }}</strong></td>
                    <td>{{ $item->earliestExpiry()?->translatedFormat('d M Y') ?? '—' }}</td>
                    <td>&nbsp;</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <p class="muted" style="margin-top: 10px;">Penerima wajib mencocokkan jumlah kardus dan isi paket sebelum menandatangani. Selisih dicatat pada konfirmasi penerimaan di aplikasi outlet.</p>

    <table style="width: 100%; margin-top: 28px; border: 0;">
        <tr>
            @foreach (['Diserahkan (Packing)', 'Diterima kurir / ekspedisi', 'Diterima outlet'] as $label)
                <td style="border: 0; width: 33%; text-align: center; vertical-align: bottom;">
                    <div style="height: 62px;"></div>
                    <div style="border-top: 1px solid #111827; margin: 0 14px; padding-top: 3px;">{{ $label }}</div>
                    <div class="muted" style="font-size: 9px;">Nama &amp; tanggal</div>
                </td>
            @endforeach
        </tr>
    </table>
@endsection
