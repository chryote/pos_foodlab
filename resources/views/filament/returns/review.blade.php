@php
    /** @var \App\Models\ReturnRequest $record */
    $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    $reasons = \App\Services\Scm\ReturnRequestService::RUSAK_REASONS;
    $photos = $record->photoUrls();
@endphp

<div class="mb-4 flex flex-col gap-3 rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm dark:border-gray-700 dark:bg-white/5">
    <div class="text-gray-600 dark:text-gray-300">
        <span class="font-semibold text-gray-950 dark:text-white">{{ $record->outlet->name }}</span>
        &middot; diajukan {{ $record->requestedBy->name }}, {{ $record->created_at->translatedFormat('d M Y H:i') }}
        @if ($record->deliveryInvoice) &middot; invoice {{ $record->deliveryInvoice->invoice_no }} @endif
    </div>

    <ul class="list-disc pl-5">
        @foreach ($record->items->load('ingredient') as $item)
            <li>
                <span class="font-medium text-gray-950 dark:text-white">{{ $item->ingredient->name }}</span>
                &mdash; {{ $fmt($item->qty) }} {{ $item->ingredient->unit }}
                @if ($item->reason) <span class="text-gray-500 dark:text-gray-400">({{ $reasons[$item->reason] ?? $item->reason }})</span> @endif
            </li>
        @endforeach
    </ul>

    @if ($record->note)
        <p class="text-gray-700 dark:text-gray-200">Catatan outlet: {{ $record->note }}</p>
    @endif

    @if (count($photos) > 0)
        <div class="flex flex-wrap gap-2">
            @foreach ($photos as $url)
                <a href="{{ $url }}" target="_blank" rel="noopener">
                    <img src="{{ $url }}" alt="Foto bukti retur" class="h-24 w-24 rounded-md border border-gray-200 object-cover dark:border-gray-700" />
                </a>
            @endforeach
        </div>
    @endif
</div>
