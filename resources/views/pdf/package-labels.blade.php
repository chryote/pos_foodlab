<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Label paket {{ $batch->batch_no }}</title>
    <style>
        @page { margin: 22px 26px; }
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #111827; }
        table.sheet { width: 100%; border-collapse: separate; border-spacing: 8px 8px; table-layout: fixed; }
        table.sheet td.cell { width: 50%; height: 250px; padding: 0; vertical-align: top; }
        table.sheet tr { page-break-inside: avoid; }
        .label { border: 1.6px solid #111827; border-radius: 6px; padding: 10px 12px; height: 250px; }
        .label table { width: 100%; border-collapse: collapse; }
        .label td { border: 0; padding: 0; vertical-align: top; }
        .brand { font-size: 8px; letter-spacing: .08em; text-transform: uppercase; color: #6b7280; }
        .to { font-size: 8px; color: #6b7280; margin-top: 6px; }
        .outlet { font-size: 16px; font-weight: bold; line-height: 1.15; margin: 1px 0 2px; }
        .addr { font-size: 9px; color: #4b5563; margin-bottom: 6px; }
        .row { margin: 2px 0; font-size: 10px; }
        .row b { display: inline-block; width: 70px; font-weight: normal; color: #6b7280; }
        .box { font-size: 18px; font-weight: bold; }
        .note { margin-top: 6px; padding: 4px 6px; border: 1px dashed #b45309; border-radius: 4px; background: #fffbeb; font-size: 10px; font-weight: bold; color: #92400e; }
        .qr { width: 92px; height: 92px; }
        .qrbox { width: 100px; text-align: center; font-size: 7px; color: #6b7280; }
    </style>
</head>
<body>
<table class="sheet">
    @foreach (array_chunk($labels, 2) as $pair)
        <tr>
            @foreach ($pair as $label)
                <td class="cell">
                    <div class="label">
                        <table>
                            <tr>
                                <td>
                                    <div class="brand">{{ config('app.name') }} · Paket kirim</div>
                                    <div class="to">KEPADA</div>
                                    <div class="outlet">{{ $outlet?->name ?? '—' }}</div>
                                    @if ($outlet?->address)<div class="addr">{{ $outlet->address }}</div>@endif
                                    <div class="row"><b>No. PO</b> <strong>{{ $po?->po_no ?? '—' }}</strong></div>
                                    <div class="row"><b>No. batch</b> {{ $batch->batch_no }}</div>
                                    <div class="row"><b>Dikemas</b> {{ $packedAt }}</div>
                                    <div class="row"><b>Isi</b> {{ $itemCount }} jenis bahan</div>
                                    <div class="row"><b>Dus</b> <span class="box">{{ $label['no'] }} / {{ $boxes }}</span></div>
                                </td>
                                <td class="qrbox">
                                    <img class="qr" src="{{ $label['qr'] }}" alt="QR">
                                    <div>Kode paket</div>
                                </td>
                            </tr>
                        </table>
                        @if ($note)
                            <div class="note">&#9888; {{ $note }}</div>
                        @endif
                    </div>
                </td>
            @endforeach
            @if (count($pair) === 1)<td class="cell"></td>@endif
        </tr>
    @endforeach
</table>
</body>
</html>
