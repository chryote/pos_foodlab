<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Label lot {{ $batch->batch_no }}</title>
    <style>
        @page { margin: 22px 26px; }
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #111827; }
        table.sheet { width: 100%; border-collapse: separate; border-spacing: 8px 8px; table-layout: fixed; }
        table.sheet td.cell { width: 50%; height: 160px; padding: 0; vertical-align: top; }
        table.sheet tr { page-break-inside: avoid; }
        .label { border: 1.2px solid #111827; border-radius: 6px; padding: 8px 10px; height: 160px; }
        .label table { width: 100%; border-collapse: collapse; }
        .label td { border: 0; padding: 0; vertical-align: top; }
        .brand { font-size: 8px; letter-spacing: .08em; text-transform: uppercase; color: #6b7280; }
        .name { font-size: 14px; font-weight: bold; line-height: 1.15; margin: 2px 0 1px; }
        .code { font-size: 9px; color: #4b5563; margin-bottom: 5px; }
        .row { margin: 1px 0; font-size: 10px; }
        .row b { display: inline-block; width: 74px; font-weight: normal; color: #6b7280; }
        .exp { font-size: 12px; font-weight: bold; }
        .lot { font-family: 'DejaVu Sans Mono', monospace; font-size: 11px; font-weight: bold; }
        .qr { width: 78px; height: 78px; }
        .qrbox { width: 86px; text-align: center; font-size: 7px; color: #6b7280; }
    </style>
</head>
<body>
@php $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ','); @endphp
<table class="sheet">
    @foreach (array_chunk($labels, 2) as $pair)
        <tr>
            @foreach ($pair as $label)
                @php $it = $label['item']; @endphp
                <td class="cell">
                    <div class="label">
                        <table>
                            <tr>
                                <td>
                                    <div class="brand">{{ config('app.name') }}</div>
                                    <div class="name">{{ $it->ingredient->name }}</div>
                                    <div class="code">{{ $it->ingredient->code ?? '—' }} · {{ $it->ingredient->category }}</div>
                                    <div class="row"><b>Lot</b> <span class="lot">{{ $batch->batch_no }}</span></div>
                                    <div class="row"><b>Jumlah</b> {{ $fmt($it->qty_dihasilkan) }} {{ $it->ingredient->unit }}</div>
                                    <div class="row"><b>Diproduksi</b> {{ ($batch->finished_at ?? $batch->started_at)->translatedFormat('d M Y') }}</div>
                                    <div class="row"><b>Kedaluwarsa</b>
                                        @if ($it->expiry_date)
                                            <span class="exp">{{ $it->expiry_date->translatedFormat('d M Y') }}</span>
                                        @else
                                            <span>—</span>
                                        @endif
                                    </div>
                                </td>
                                <td class="qrbox">
                                    <img class="qr" src="{{ $label['qr'] }}" alt="QR">
                                    <div>Pindai untuk telusur lot</div>
                                </td>
                            </tr>
                        </table>
                    </div>
                </td>
            @endforeach
            @if (count($pair) === 1)
                <td class="cell"></td>
            @endif
        </tr>
    @endforeach
</table>
</body>
</html>
