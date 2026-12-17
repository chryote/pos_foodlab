@extends('pdf.layout')

@section('title', 'Invoice Pengiriman')
@section('subtitle', 'Invoice / Surat Jalan Pengiriman Bahan')

@section('content')
    @php
        $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
        $shipment = $invoice->shipment;
    @endphp

    <h1>Invoice Pengiriman {{ $invoice->invoice_no }}</h1>
    <div class="muted" style="margin-bottom: 12px;">
        Status:
        <span class="badge {{ $invoice->status === 'disetujui' ? 'ok' : 'warn' }}">{{ $invoice->status === 'disetujui' ? ($invoice->validation === 'otomatis' ? ($invoice->hasExcess() ? 'Sah otomatis (kelebihan dicatat)' : 'Sah otomatis (tanpa selisih)') : 'Divalidasi Pusat') : ($invoice->status === 'cek_ulang' ? 'Menunggu cek ulang kasir' : 'Menunggu validasi Pusat') }}</span>
    </div>

    <table class="kv">
        <tr><td>Outlet tujuan</td><td><strong>{{ $invoice->outlet->name }}</strong></td></tr>
        <tr><td>Tanggal invoice</td><td>{{ \Carbon\Carbon::parse($invoice->tanggal)->translatedFormat('d F Y') }}</td></tr>
        @if ($poNo)<tr><td>Order bahan (PO)</td><td>{{ $poNo }}</td></tr>@endif
        @if ($shipment)
            <tr><td>Ekspedisi</td><td>{{ $shipment->vendor_logistik ?: '—' }}</td></tr>
            <tr><td>Dikirim</td><td>{{ $shipment->shipped_at ? \Carbon\Carbon::parse($shipment->shipped_at)->translatedFormat('d F Y H:i') : '—' }}</td></tr>
            <tr><td>Tiba</td><td>{{ $shipment->delivered_at ? \Carbon\Carbon::parse($shipment->delivered_at)->translatedFormat('d F Y H:i') : '—' }}</td></tr>
        @endif
        @if ($invoice->approved_at)
            <tr><td>Disahkan</td><td>{{ \Carbon\Carbon::parse($invoice->approved_at)->translatedFormat('d F Y H:i') }}{{ $approver ? ' oleh '.$approver->name : ($invoice->validation === 'otomatis' ? ' (otomatis, jumlah sesuai kiriman)' : '') }}</td></tr>
        @endif
        @if ($invoice->responsible)
            <tr><td>Penanggung selisih</td><td>{{ \App\Services\Pos\DeliveryInvoiceService::RESPONSIBLE[$invoice->responsible] ?? $invoice->responsible }}@if ($invoice->resolution_note) — {{ $invoice->resolution_note }}@endif</td></tr>
        @endif
    </table>

    <h2>Rincian barang</h2>
    <table>
        <thead>
            <tr><th>#</th><th>Bahan</th><th>Satuan</th><th class="num">Qty dikirim</th><th class="num">Qty diterima</th><th class="num">Selisih</th>@if (! empty($expiry))<th>Kedaluwarsa</th>@endif<th class="num">Harga</th><th class="num">Subtotal</th></tr>
        </thead>
        <tbody>
            @foreach ($invoice->items as $i => $item)
                @php $diff = (float) $item->qty_real - (float) $item->qty_kirim; @endphp
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $item->ingredient->name }}</td>
                    <td>{{ $item->ingredient->unit }}</td>
                    <td class="num">{{ $fmt($item->qty_kirim) }}</td>
                    <td class="num">{{ $fmt($item->qty_real) }}</td>
                    <td class="num" @if ($diff < 0) style="color:#b91c1c" @endif>{{ $diff == 0 ? '—' : ($diff > 0 ? '+' : '').$fmt($diff) }}</td>
                    @if (! empty($expiry))<td>{{ isset($expiry[$item->ingredient_id]) ? $expiry[$item->ingredient_id]->translatedFormat('d M Y') : '—' }}</td>@endif
                    <td class="num">{{ (float) $item->unit_price > 0 ? 'Rp'.number_format((float) $item->unit_price, 0, ',', '.') : 'Rp0' }}</td>
                    <td class="num">Rp{{ number_format($item->subtotal(), 0, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr class="total"><td colspan="{{ empty($expiry) ? 7 : 8 }}" class="num">Total tagihan (harga serah × jumlah diterima)</td><td class="num">Rp{{ number_format($invoice->total(), 0, ',', '.') }}</td></tr>
        </tfoot>
    </table>

    <table class="sign">
        <tr>
            <td><span class="line">Pengirim</span></td>
            <td><span class="line">Penerima (Outlet)</span></td>
        </tr>
    </table>
@endsection
