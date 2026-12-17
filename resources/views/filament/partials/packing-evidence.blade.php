@php
    $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    $pack = $invoice->shipment?->packingOrder;
    $ship = $invoice->shipment;
    $pack?->loadMissing('items.ingredient', 'packedBy', 'qcBy');
    $photos = collect($pack?->qc_photo_paths ?? [])->map(fn ($p) => \App\Support\QcPhotos::url($p))->filter();
@endphp

<div class="space-y-3 rounded-lg border border-gray-200 p-3 text-sm dark:border-gray-700">
    <div class="font-semibold text-gray-950 dark:text-white">Bukti dari Packing &amp; Pengiriman</div>

    @if (! $pack)
        <p class="text-gray-500 dark:text-gray-400">Input manual tanpa pengiriman — tidak ada bukti Packing.</p>
    @else
        <dl class="grid grid-cols-1 gap-x-6 gap-y-1 sm:grid-cols-2">
            <div><dt class="inline text-gray-500">Dikemas oleh:</dt> <dd class="inline">{{ $pack->packedBy?->name ?? '—' }}{{ $pack->packed_at ? ', '.$pack->packed_at->format('d M Y H:i') : '' }}</dd></div>
            <div><dt class="inline text-gray-500">QC oleh:</dt> <dd class="inline">{{ $pack->qcBy?->name ?? '—' }}{{ $pack->qc_passed_at ? ', '.$pack->qc_passed_at->format('d M Y H:i') : '' }}</dd></div>
            <div><dt class="inline text-gray-500">Ekspedisi:</dt> <dd class="inline">{{ $ship->vendor_logistik ?: '—' }}</dd></div>
            @if ($ship->tracking_no)
                <div><dt class="inline text-gray-500">Resi / kendaraan:</dt> <dd class="inline">{{ $ship->tracking_no }}</dd></div>
            @endif
            @if ($ship->boxes_picked)
                <div><dt class="inline text-gray-500">Kardus diambil kurir:</dt> <dd class="inline font-medium">{{ $ship->boxes_picked }}</dd></div>
            @endif
            @if ($ship->delivered_at)
                <div><dt class="inline text-gray-500">Tiba:</dt> <dd class="inline">{{ $ship->delivered_at->format('d M Y H:i') }} ({{ $ship->delivered_source === 'outlet' ? 'dikonfirmasi kasir outlet' : 'dikonfirmasi SPV Pengiriman' }})</dd></div>
            @endif
            <div><dt class="inline text-gray-500">Dikirim:</dt> <dd class="inline">{{ $ship->shippedBy?->name ?? '—' }}{{ $ship->shipped_at ? ', '.$ship->shipped_at->format('d M Y H:i') : '' }}</dd></div>
            @if ($pack->shortfall_reason)
                <div class="sm:col-span-2"><dt class="inline text-gray-500">Kemas kurang:</dt> <dd class="inline">{{ \App\Services\Scm\PackingOrderService::SHORTFALL_REASONS[$pack->shortfall_reason] ?? $pack->shortfall_reason }}{{ $pack->shortfall_note ? ' — '.$pack->shortfall_note : '' }}</dd></div>
            @endif
            @if ($pack->box_count)
                <div><dt class="inline text-gray-500">Jumlah kardus:</dt> <dd class="inline font-medium">{{ $pack->box_count }}</dd></div>
            @endif
            @if ($pack->repack_count > 0)
                <div><dt class="inline text-gray-500">Kemas ulang:</dt> <dd class="inline">{{ $pack->repack_count }}×</dd></div>
            @endif
        </dl>

        <div>
            <div class="mb-1 text-gray-500">Isi paket saat dikemas</div>
            <ul class="grid grid-cols-1 gap-x-6 sm:grid-cols-2">
                @foreach ($pack->items as $i)
                    <li>{{ $i->ingredient->name }}: <span class="font-medium">{{ $fmt($i->qty_dikemas) }} {{ $i->ingredient->unit }}</span></li>
                @endforeach
            </ul>
        </div>

        @if (! empty($pack->qc_checklist))
            <div>
                <div class="mb-1 text-gray-500">Daftar periksa QC</div>
                @foreach (\App\Support\QcChecklist::items() as $key => $label)
                    <div>{{ in_array($key, $pack->qc_checklist, true) ? '✓' : '✗' }} {{ $label }}</div>
                @endforeach
            </div>
        @endif

        @if ($pack->handover_note)
            <div><span class="text-gray-500">Catatan serah terima:</span> <span class="font-medium text-warning-600 dark:text-warning-400">{{ $pack->handover_note }}</span></div>
        @endif

        @if ($photos->isNotEmpty())
            <div>
                <div class="mb-1 text-gray-500">Foto paket saat QC (klik untuk memperbesar)</div>
                <div class="flex flex-wrap gap-2">
                    @foreach ($photos as $url)
                        <a href="{{ $url }}" target="_blank" rel="noopener"><img src="{{ $url }}" alt="Foto QC" class="h-24 rounded-md object-cover ring-1 ring-gray-200 dark:ring-gray-700"></a>
                    @endforeach
                </div>
            </div>
        @endif
        @include('filament.partials.qc-history', ['pack' => $pack])
        @include('filament.partials.shipment-incidents', ['shipment' => $ship])
    @endif
</div>
