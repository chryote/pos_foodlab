@extends('pdf.layout')

@section('title', 'Nota Retur')
@section('subtitle', 'Nota Retur Outlet')

@section('content')
    @php
        $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
        $reasons = \App\Services\Scm\ReturnRequestService::RUSAK_REASONS;
        $statusLabels = ['diajukan' => 'Diajukan', 'disetujui_spv' => 'Disetujui SPV Regional', 'diambil_pengiriman' => 'Diambil Pengiriman', 'selesai' => 'Selesai', 'ditolak' => 'Ditolak'];
        $no = 'RET-'.str_pad((string) $return->id, 5, '0', STR_PAD_LEFT);
        $rusak = $return->type === 'barang_rusak';
    @endphp

    <h1>Nota Retur {{ $no }}</h1>
    <div class="muted" style="margin-bottom: 12px;">
        {{ $rusak ? 'Barang rusak / tidak sesuai' : 'Kelebihan stok' }} ·
        <span class="badge {{ $return->status === 'selesai' ? 'ok' : 'warn' }}">{{ $statusLabels[$return->status] ?? $return->status }}</span>
    </div>

    <table class="kv">
        <tr><td>Outlet</td><td><strong>{{ $return->outlet->name }}</strong></td></tr>
        <tr><td>Diajukan</td><td>{{ $return->requestedBy->name }}, {{ $return->created_at->translatedFormat('d F Y H:i') }}</td></tr>
        @if ($return->deliveryInvoice)
            <tr><td>Terkait invoice</td><td>{{ $return->deliveryInvoice->invoice_no }}</td></tr>
        @endif
        <tr><td>Disetujui Regional</td><td>{{ $return->approvedBy?->name ?? '—' }}</td></tr>
        @if ($return->note)
            <tr><td>Catatan outlet</td><td>{{ $return->note }}</td></tr>
        @endif
    </table>

    <h2>Barang yang diretur</h2>
    <table>
        <thead>
            <tr>
                <th>#</th><th>Bahan</th><th>Satuan</th><th class="num">Diretur</th>
                @if ($rusak)<th>Alasan</th>@endif
                <th class="num">{{ $rusak ? 'Diakui' : 'Layak masuk gudang' }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($return->items as $i => $item)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $item->ingredient->name }}</td>
                    <td>{{ $item->ingredient->unit }}</td>
                    <td class="num">{{ $fmt($item->qty) }}</td>
                    @if ($rusak)<td>{{ $reasons[$item->reason] ?? '—' }}</td>@endif
                    <td class="num">{{ $item->qty_diterima === null ? '—' : $fmt($item->qty_diterima) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($return->disposition)
        <h2>Keputusan PT Produksi</h2>
        <table class="kv">
            <tr><td>Keputusan</td><td><strong>{{ \App\Services\Scm\ReturnRequestService::DISPOSITIONS[$return->disposition] ?? $return->disposition }}</strong></td></tr>
            <tr><td>Oleh</td><td>{{ $return->dispositionBy?->name ?? '—' }}, {{ $return->disposition_at?->translatedFormat('d F Y H:i') }}</td></tr>
            @if ($return->replacementPo)
                <tr><td>PO pengganti</td><td>{{ $return->replacementPo->po_no }}</td></tr>
            @endif
            @if ($return->disposition_note)
                <tr><td>Catatan</td><td>{{ $return->disposition_note }}</td></tr>
            @endif
        </table>
    @endif

    @if ($return->disposition === 'kredit')
        <h2>Nota Kredit</h2>
        <table>
            <thead><tr><th>Bahan</th><th class="num">Diakui</th><th class="num">Harga satuan</th><th class="num">Nilai kredit</th></tr></thead>
            <tbody>
                @foreach ($return->items as $item)
                    <tr>
                        <td>{{ $item->ingredient->name }}</td>
                        <td class="num">{{ $fmt($item->qty_diterima) }} {{ $item->ingredient->unit }}</td>
                        <td class="num">Rp{{ number_format((float) $item->unit_price, 0, ',', '.') }}</td>
                        <td class="num">Rp{{ number_format($item->creditValue(), 0, ',', '.') }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot><tr class="total"><td colspan="3" class="num">Total nilai kredit</td><td class="num">Rp{{ number_format($return->creditValue(), 0, ',', '.') }}</td></tr></tfoot>
        </table>
        <p class="muted" style="margin-top: 6px;">Nilai kredit mengurangi tagihan outlet ke PT Produksi sebesar total di atas.</p>
    @elseif ($return->disposition === 'ganti_baru')
        <p class="muted" style="margin-top: 10px;">Barang pengganti dikirim melalui PO {{ $return->replacementPo?->po_no ?? '—' }} dengan harga Rp0 (tidak ditagihkan).</p>
    @endif

    <table class="sign">
        <tr>
            <td><span class="line">Kasir / pengaju</span></td>
            <td><span class="line">SPV Regional</span></td>
            <td><span class="line">PT Produksi</span></td>
        </tr>
    </table>
@endsection
