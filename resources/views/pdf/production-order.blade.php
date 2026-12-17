@extends('pdf.layout')

@section('title', 'Surat Perintah Produksi')
@section('subtitle', 'Surat Perintah Produksi (lembar kerja)')

@section('content')
    @php
        $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
        $kind = ['pesanan' => 'Pesanan outlet', 'stok' => 'Produksi stok (di luar pesanan)', 'dari_stok' => 'Dipenuhi dari stok'][$batch->kind] ?? $batch->kind;
        $po = $batch->purchaseOrder;
    @endphp

    <h1>Surat Perintah Produksi {{ $batch->batch_no }}</h1>
    <div class="muted" style="margin-bottom: 12px;">{{ $kind }}</div>

    <table class="kv">
        <tr><td>No. batch</td><td><strong>{{ $batch->batch_no }}</strong></td></tr>
        <tr><td>Jenis</td><td>{{ $kind }}</td></tr>
        @if ($po)
            <tr><td>Purchase Order</td><td>{{ $po->po_no }}@if ($po->source !== 'auto') ({{ ['manual' => 'manual', 'retur' => 'penggantian retur', 'susulan' => 'susulan kekurangan'][$po->source] ?? $po->source }})@endif</td></tr>
            <tr><td>Outlet tujuan</td><td>{{ $po->outlet->name }}</td></tr>
        @else
            <tr><td>Tujuan</td><td>Stok gudang PT Produksi</td></tr>
        @endif
        <tr><td>Mulai</td><td>{{ $batch->started_at->translatedFormat('d F Y H:i') }}</td></tr>
        <tr><td>Penanggung jawab</td><td>{{ $batch->producedBy->name }}</td></tr>
    </table>

    <h2>Rencana produksi</h2>
    <table>
        <thead>
            <tr>
                <th>#</th><th>Kode</th><th>Bahan</th><th>Satuan</th><th class="num">Rencana</th>
                <th class="num">Hasil (isi manual)</th><th>Kedaluwarsa</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $i => $row)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $row['ingredient']->code ?? '—' }}</td>
                    <td>{{ $row['ingredient']->name }}</td>
                    <td>{{ $row['ingredient']->unit }}</td>
                    <td class="num">{{ $fmt($row['qty']) }}</td>
                    <td class="num" style="width: 90px;">&nbsp;</td>
                    <td style="width: 90px;">
                        @if ($row['ingredient']->track_expiry)
                            <span class="muted" style="font-size: 9px;">default +{{ $row['ingredient']->shelf_life_days ?? '—' }} hari</span>
                        @else
                            <span class="muted">—</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>Catatan produksi</h2>
    <div style="border: 1px solid #d1d5db; border-radius: 4px; height: 70px;"></div>

    <table class="sign">
        <tr>
            <td><span class="line">SPV Produksi</span></td>
            <td><span class="line">Operator / pelaksana</span></td>
        </tr>
    </table>
@endsection
