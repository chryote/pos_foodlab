@extends('pdf.layout')

@section('title', 'Daftar Ambil')
@section('subtitle', 'Daftar Ambil Barang — lot yang harus diambil untuk dikemas (FEFO)')

@section('content')
    @php
        $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
        $batch = $packing->productionBatch;
        $po = $batch->purchaseOrder;
        $n = 0;
        $anyShort = collect($rows)->contains(fn ($r) => $r['short'] > 0.0001);
    @endphp

    <h1>Daftar Ambil {{ $batch->batch_no }}</h1>
    <div class="muted" style="margin-bottom: 12px;">Ambil bahan dari lot di bawah ini, urut kedaluwarsa terdekat. Pengambilan dengan lot lain membuat stok per lot tidak cocok dengan catatan sistem.</div>

    <table class="kv">
        <tr><td>No. batch</td><td><strong>{{ $batch->batch_no }}</strong></td></tr>
        @if ($po)
            <tr><td>Purchase Order</td><td>{{ $po->po_no }}</td></tr>
            <tr><td>Outlet tujuan</td><td><strong>{{ $po->outlet->name }}</strong></td></tr>
        @endif
        <tr><td>Paket menunggu sejak</td><td>{{ $packing->created_at->translatedFormat('d F Y H:i') }}</td></tr>
    </table>

    @if ($anyShort)
        <p style="margin-top: 8px; color: #b91c1c;"><strong>Perhatian:</strong> stok layak kemas (belum kedaluwarsa) untuk sebagian bahan KURANG dari yang akan dikemas — periksa stok gudang sebelum mengambil.</p>
    @endif

    <h2>Barang yang diambil</h2>
    <table>
        <thead>
            <tr><th>#</th><th>Bahan</th><th>Satuan</th><th class="num">Total ambil</th><th>Lot</th><th class="num">Dari lot</th><th>Kedaluwarsa</th><th>Cek</th></tr>
        </thead>
        <tbody>
            @foreach ($rows as $r)
                @php $lots = count($r['lots']) ? $r['lots'] : [null]; @endphp
                @foreach ($lots as $k => $lot)
                    <tr>
                        @if ($k === 0)
                            <td rowspan="{{ count($lots) }}">{{ ++$n }}</td>
                            <td rowspan="{{ count($lots) }}"><strong>{{ $r['name'] }}</strong><br><span class="muted" style="font-size: 9px;">{{ $r['code'] }}</span></td>
                            <td rowspan="{{ count($lots) }}">{{ $r['unit'] }}</td>
                            <td rowspan="{{ count($lots) }}" class="num"><strong>{{ $fmt($r['qty']) }}</strong></td>
                        @endif
                        <td>{{ $lot['lot_no'] ?? '—' }}</td>
                        <td class="num">{{ $lot ? $fmt($lot['qty']) : '—' }}</td>
                        <td>{{ ! empty($lot['expiry']) ? \Carbon\Carbon::parse($lot['expiry'])->translatedFormat('d M Y') : '—' }}</td>
                        <td style="width: 30px;">&#9744;</td>
                    </tr>
                @endforeach
                @if ($r['short'] > 0.0001)
                    <tr><td colspan="8" style="color: #b91c1c; font-size: 10px;">Stok layak kemas kurang {{ $fmt($r['short']) }} {{ $r['unit'] }}.</td></tr>
                @endif
            @endforeach
        </tbody>
    </table>

    <table class="sign">
        <tr>
            <td><span class="line">Petugas pengambil</span></td>
            <td><span class="line">SPV Packing</span></td>
        </tr>
    </table>
@endsection
