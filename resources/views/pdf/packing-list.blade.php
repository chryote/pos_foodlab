@extends('pdf.layout')

@section('title', 'Packing List')
@section('subtitle', 'Packing List — isi paket dan lot')

@section('content')
    @php
        $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
        $batch = $packing->productionBatch;
        $po = $batch->purchaseOrder;
        $ordered = $po ? $po->items->mapWithKeys(fn ($i) => [$i->ingredient_id => (float) ($i->qty_disetujui ?? $i->qty_diminta)]) : collect();
        $notPacked = $batch->items->whereNotIn('ingredient_id', $packing->items->pluck('ingredient_id'))->groupBy('ingredient_id');
        $shortReasons = \App\Services\Scm\PackingOrderService::SHORTFALL_REASONS;
        $labels = ['menunggu' => 'Menunggu dikemas', 'dikemas' => 'Dikemas, menunggu QC', 'qc_lolos' => 'QC lolos', 'qc_gagal' => 'QC gagal (karantina)', 'handover_pengiriman' => 'Diserahkan ke pengiriman', 'dimusnahkan' => 'Dimusnahkan'];
    @endphp

    <h1>Packing List {{ $batch->batch_no }}</h1>
    <div class="muted" style="margin-bottom: 12px;">
        Status: <span class="badge {{ in_array($packing->status, ['qc_lolos', 'handover_pengiriman']) ? 'ok' : 'warn' }}">{{ $labels[$packing->status] ?? $packing->status }}</span>
    </div>

    <table class="kv">
        <tr><td>No. batch</td><td><strong>{{ $batch->batch_no }}</strong></td></tr>
        @if ($po)
            <tr><td>Purchase Order</td><td>{{ $po->po_no }}</td></tr>
            <tr><td>Outlet tujuan</td><td><strong>{{ $po->outlet->name }}</strong></td></tr>
        @endif
        <tr><td>Dikemas oleh</td><td>{{ $packing->packedBy?->name ?? '—' }}@if ($packing->packed_at), {{ $packing->packed_at->translatedFormat('d F Y H:i') }}@endif</td></tr>
        <tr><td>Diperiksa QC oleh</td><td>{{ $packing->qcBy?->name ?? '—' }}</td></tr>
        @if ($packing->repack_count > 0)
            <tr><td>Kemas ulang</td><td>{{ $packing->repack_count }}×</td></tr>
        @endif
    </table>

    <h2>Isi paket</h2>
    <table>
        <thead>
            <tr><th>#</th><th>Bahan</th><th>Satuan</th><th class="num">Dipesan</th><th class="num">Dikemas</th><th>Lot</th><th class="num">Dari lot</th><th>Kedaluwarsa</th></tr>
        </thead>
        <tbody>
            @php $n = 0; @endphp
            @foreach ($packing->items as $item)
                @php $lots = $item->lots->isNotEmpty() ? $item->lots : collect([null]); @endphp
                @foreach ($lots as $k => $alloc)
                    <tr>
                        @if ($k === 0)
                            <td rowspan="{{ $lots->count() }}">{{ ++$n }}</td>
                            <td rowspan="{{ $lots->count() }}"><strong>{{ $item->ingredient->name }}</strong><br><span class="muted" style="font-size: 9px;">{{ $item->ingredient->code }}</span></td>
                            <td rowspan="{{ $lots->count() }}">{{ $item->ingredient->unit }}</td>
                            <td rowspan="{{ $lots->count() }}" class="num">{{ $ordered->has($item->ingredient_id) ? $fmt($ordered[$item->ingredient_id]) : '—' }}</td>
                            <td rowspan="{{ $lots->count() }}" class="num"><strong>{{ $fmt($item->qty_dikemas) }}</strong></td>
                        @endif
                        <td>{{ $alloc?->lot?->lot_no ?? '—' }}</td>
                        <td class="num">{{ $alloc ? $fmt($alloc->qty) : '—' }}</td>
                        <td>{{ $alloc?->expiry_date ? $alloc->expiry_date->translatedFormat('d M Y') : '—' }}</td>
                    </tr>
                @endforeach
            @endforeach
            @if ($packing->status !== 'menunggu')
                @foreach ($notPacked as $ingredientId => $rows)
                    @php $first = $rows->first(); @endphp
                    <tr>
                        <td>{{ ++$n }}</td>
                        <td><strong>{{ $first->ingredient->name }}</strong><br><span class="muted" style="font-size: 9px;">{{ $first->ingredient->code }}</span></td>
                        <td>{{ $first->ingredient->unit }}</td>
                        <td class="num">{{ $ordered->has($ingredientId) ? $fmt($ordered[$ingredientId]) : '—' }}</td>
                        <td class="num"><strong>0</strong></td>
                        <td colspan="3" class="muted">tidak dikemas</td>
                    </tr>
                @endforeach
            @endif
        </tbody>
    </table>

    @if ($packing->shortfall_reason)
        <p style="margin-top: 8px;"><strong>Dikemas kurang dari hasil produksi:</strong> {{ $shortReasons[$packing->shortfall_reason] ?? $packing->shortfall_reason }}@if ($packing->shortfall_note) — {{ $packing->shortfall_note }}@endif.</p>
    @endif

    @if ($packing->qc_by)
        <h2>Bukti QC</h2>
        <table class="kv">
            <tr><td>Diperiksa oleh</td><td>{{ $packing->qcBy?->name ?? '—' }}@if ($packing->qc_passed_at), {{ $packing->qc_passed_at->translatedFormat('d F Y H:i') }}@endif</td></tr>
            @if ($packing->qc_checklist)
                <tr><td>Daftar periksa</td><td>
                    @foreach (\App\Support\QcChecklist::items() as $key => $label)
                        {!! in_array($key, $packing->qc_checklist, true) ? '&#10003;' : '&#10007;' !!} {{ $label }}<br>
                    @endforeach
                </td></tr>
            @endif
            @if ($packing->qc_note)<tr><td>Catatan QC</td><td>{{ $packing->qc_note }}</td></tr>@endif
            @if ($packing->box_count)<tr><td>Jumlah kardus</td><td><strong>{{ $packing->box_count }}</strong></td></tr>@endif
            @if ($packing->handover_note)<tr><td>Catatan serah terima</td><td><strong>{{ $packing->handover_note }}</strong></td></tr>@endif
        </table>
        @php $thumbs = \App\Support\ImageThumb::many($packing->qc_photo_paths); @endphp
        @if ($thumbs)
            <div style="margin-top: 6px;">
                @foreach ($thumbs as $src)
                    <img src="{{ $src }}" style="height: 110px; margin-right: 6px; border: 1px solid #e5e7eb;" alt="Foto QC">
                @endforeach
            </div>
        @endif
    @endif

    <table class="sign">
        <tr>
            <td><span class="line">Pengemas</span></td>
            <td><span class="line">Pemeriksa QC</span></td>
            <td><span class="line">Penerima (Pengiriman)</span></td>
        </tr>
    </table>
@endsection
