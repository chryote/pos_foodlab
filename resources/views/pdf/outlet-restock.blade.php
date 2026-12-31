@extends('pdf.layout')

@section('title', 'Order dan Invoice Re-stok Outlet')
@section('subtitle', 'Dokumen re-stok bahan outlet')
@section('brand', $companyName)

@section('content')
    @php
        $fmtQty = fn ($value) => rtrim(rtrim(number_format((float) $value, 4, ',', '.'), '0'), ',');
        $fmtIdr = fn ($value) => 'Rp'.number_format((float) $value, 0, ',', '.');
    @endphp

    <h1>Order Re-stok &amp; Invoice {{ $invoiceCode }}</h1>
    <table class="kv" style="margin-top: 12px;">
        <tr><td>Outlet</td><td><strong>{{ $outlet->name }}</strong></td></tr>
        <tr><td>Tanggal order / invoice</td><td>{{ $issuedAt?->translatedFormat('d F Y H:i') ?? now()->translatedFormat('d F Y H:i') }} WIB</td></tr>
        <tr><td>Nomor invoice</td><td><strong>{{ $invoiceCode }}</strong></td></tr>
    </table>

    <h2>Rincian order dan invoice</h2>
    <table>
        <thead>
            <tr>
                <th>#</th>
                <th>Kode</th>
                <th>Bahan</th>
                <th>Satuan</th>
                <th class="num">Jumlah</th>
                <th class="num">Harga/unit</th>
                <th class="num">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($items as $index => $item)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>{{ $item['ingredient_code'] ?? '—' }}</td>
                    <td>{{ $item['ingredient_name'] }}</td>
                    <td>{{ $item['unit'] }}</td>
                    <td class="num">{{ $fmtQty($item['qty']) }}</td>
                    <td class="num">{{ $fmtIdr($item['unit_price']) }}</td>
                    <td class="num">{{ $fmtIdr($item['total']) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr class="total">
                <td colspan="6" class="num">Total invoice</td>
                <td class="num">{{ $fmtIdr($total) }}</td>
            </tr>
        </tfoot>
    </table>

    <table class="sign">
        <tr>
            <td colspan="2"><span class="line">Penyetuju / Pemesan</span></td>
        </tr>
    </table>
@endsection
