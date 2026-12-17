@php
    $invoice = $claim->deliveryInvoice;
    $invoice->loadMissing('outlet', 'items.ingredient');
    $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    $short = $invoice->varianceItems()->filter(fn ($i) => $i->variance() < 0);
@endphp

<div class="space-y-3 text-sm">
    <dl class="grid grid-cols-1 gap-x-6 gap-y-1 sm:grid-cols-2">
        <div><dt class="inline text-gray-500">Invoice:</dt> <dd class="inline font-medium">{{ $invoice->invoice_no }}</dd></div>
        <div><dt class="inline text-gray-500">Outlet:</dt> <dd class="inline">{{ $invoice->outlet?->name ?? '—' }}</dd></div>
        @if ($invoice->variance_note)
            <div class="sm:col-span-2"><dt class="inline text-gray-500">Catatan kasir outlet:</dt> <dd class="inline">{{ $invoice->variance_note }}</dd></div>
        @endif
        @if ($invoice->resolution_note)
            <div class="sm:col-span-2"><dt class="inline text-gray-500">Catatan Pusat:</dt> <dd class="inline">{{ $invoice->resolution_note }}</dd></div>
        @endif
    </dl>

    <div>
        <div class="mb-1 font-semibold text-gray-950 dark:text-white">Barang kurang</div>
        <ul>
            @foreach ($short as $i)
                <li>{{ $i->ingredient->name }}: dikirim {{ $fmt($i->qty_kirim) }}, diterima {{ $fmt($i->qty_real) }} → <span class="font-medium text-danger-600 dark:text-danger-400">kurang {{ $fmt(abs($i->variance())) }} {{ $i->ingredient->unit }}</span></li>
            @endforeach
        </ul>
    </div>

    @if (! empty($invoice->photo_paths))
        <div>
            <div class="mb-1 text-gray-500">Foto bukti dari outlet</div>
            <div class="flex flex-wrap gap-2">
                @foreach ($invoice->photo_paths as $p)
                    <a href="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($p) }}" target="_blank" rel="noopener"><img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($p) }}" alt="Foto outlet" class="h-24 rounded-md object-cover ring-1 ring-gray-200 dark:ring-gray-700"></a>
                @endforeach
            </div>
        </div>
    @endif

    @include('filament.partials.packing-evidence', ['invoice' => $invoice])
</div>
