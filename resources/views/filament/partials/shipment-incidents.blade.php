@php
    $incidents = $shipment->incidents()->with('reportedBy')->latest()->get();
    $thumbs = fn ($paths) => collect($paths ?? [])->map(fn ($p) => \App\Support\QcPhotos::url($p))->filter();
    $deliveredPhotos = $thumbs($shipment->delivered_photo_paths);
@endphp

@if ($incidents->isNotEmpty() || $deliveredPhotos->isNotEmpty() || $shipment->delivered_note)
    <div class="space-y-3 text-sm">
        @if ($shipment->delivered_note || $deliveredPhotos->isNotEmpty())
            <div>
                <div class="mb-1 font-semibold text-gray-950 dark:text-white">Bukti tiba</div>
                @if ($shipment->delivered_note)<div>{{ $shipment->delivered_note }}</div>@endif
                <div class="mt-1 flex flex-wrap gap-2">
                    @foreach ($deliveredPhotos as $url)
                        <a href="{{ $url }}" target="_blank" rel="noopener"><img src="{{ $url }}" alt="Foto tiba" class="h-20 rounded-md object-cover ring-1 ring-gray-200 dark:ring-gray-700"></a>
                    @endforeach
                </div>
            </div>
        @endif

        @if ($incidents->isNotEmpty())
            <div>
                <div class="mb-1 font-semibold text-warning-600 dark:text-warning-400">Kendala pengiriman dilaporkan ({{ $incidents->count() }})</div>
                @foreach ($incidents as $i)
                    <div class="mb-2 rounded-md border border-warning-300 bg-warning-50/40 p-2 dark:border-warning-700 dark:bg-warning-500/5">
                        <div class="text-xs text-gray-500">{{ $i->created_at->format('d M Y H:i') }} · {{ $i->reportedBy?->name ?? '—' }} · <span class="font-medium">{{ \App\Services\Scm\ShipmentService::INCIDENT_TYPES[$i->type] ?? $i->type }}</span></div>
                        <div>{{ $i->note }}</div>
                        <div class="mt-1 flex flex-wrap gap-2">
                            @foreach ($thumbs($i->photo_paths) as $url)
                                <a href="{{ $url }}" target="_blank" rel="noopener"><img src="{{ $url }}" alt="Foto kendala" class="h-20 rounded-md object-cover ring-1 ring-gray-200 dark:ring-gray-700"></a>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
@endif
