@php
    $addenda = collect($pack->qc_addenda ?? []);
    $history = collect($pack->qc_history ?? []);
    $users = \App\Models\User::whereIn('id', $addenda->pluck('by')->merge($history->pluck('by'))->filter()->unique())->pluck('name', 'id');
    $when = fn ($iso) => \Illuminate\Support\Carbon::parse($iso)->format('d M Y H:i');
    $thumbs = fn ($paths) => collect($paths ?? [])->map(fn ($p) => \App\Support\QcPhotos::url($p))->filter();
@endphp

@if ($addenda->isNotEmpty() || $history->isNotEmpty())
    <div class="space-y-3 text-sm">
        @if ($addenda->isNotEmpty())
            <div>
                <div class="mb-1 font-semibold text-gray-950 dark:text-white">Koreksi / tambahan bukti setelah QC lolos</div>
                @foreach ($addenda as $a)
                    <div class="mb-2 rounded-md border border-gray-200 p-2 dark:border-gray-700">
                        <div class="text-xs text-gray-500">{{ $when($a['at']) }} · {{ $users[$a['by'] ?? 0] ?? '—' }}</div>
                        @if (! empty($a['note']))<div>{{ $a['note'] }}</div>@endif
                        <div class="mt-1 flex flex-wrap gap-2">
                            @foreach ($thumbs($a['photos'] ?? []) as $url)
                                <a href="{{ $url }}" target="_blank" rel="noopener"><img src="{{ $url }}" alt="Foto tambahan" class="h-20 rounded-md object-cover ring-1 ring-gray-200 dark:ring-gray-700"></a>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        @endif

        @if ($history->isNotEmpty())
            <div>
                <div class="mb-1 font-semibold text-gray-950 dark:text-white">Riwayat: QC lolos yang dibatalkan (Tarik ke QC)</div>
                @foreach ($history as $h)
                    <div class="mb-2 rounded-md border border-gray-200 p-2 dark:border-gray-700">
                        <div class="text-xs text-gray-500">Ditarik {{ $when($h['at']) }} oleh {{ $users[$h['by'] ?? 0] ?? '—' }} — {{ \App\Services\Scm\PackingOrderService::RECALL_REASONS[$h['reason'] ?? ''] ?? ($h['reason'] ?? '—') }}{{ ! empty($h['note']) ? ' — '.$h['note'] : '' }}</div>
                        @if (! empty($h['box_count']))<div class="text-xs">Kardus saat itu: {{ $h['box_count'] }}</div>@endif
                        <div class="mt-1 flex flex-wrap gap-2">
                            @foreach ($thumbs($h['photos'] ?? []) as $url)
                                <a href="{{ $url }}" target="_blank" rel="noopener"><img src="{{ $url }}" alt="Foto sebelum ditarik" class="h-20 rounded-md object-cover opacity-80 ring-1 ring-gray-200 dark:ring-gray-700"></a>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
@endif
