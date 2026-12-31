@php
    $request->loadMissing(['outlet', 'requestedBy', 'items.ingredient']);
    $liveStocks = \App\Models\IngredientStock::query()
        ->where('outlet_id', $request->outlet_id)
        ->whereIn('ingredient_id', $request->items->pluck('ingredient_id'))
        ->pluck('current_stock', 'ingredient_id');
    $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    $hasDrifted = $request->status === 'menunggu' && $request->items->contains(function ($item) use ($liveStocks): bool {
        $live = (float) ($liveStocks[$item->ingredient_id] ?? 0);

        return abs($live - (float) $item->expected_current_stock) > 1e-6;
    });
@endphp

<div class="mb-4 space-y-3 rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm dark:border-gray-700 dark:bg-white/5">
    <div class="text-gray-600 dark:text-gray-300">
        <span class="font-semibold text-gray-950 dark:text-white">{{ $request->outlet?->name ?? '—' }}</span>
        &middot; diajukan oleh <span class="font-medium text-gray-950 dark:text-white">{{ $request->requestedBy?->name ?? '—' }}</span>
        &middot; {{ $request->created_at?->translatedFormat('d M Y H:i') }}
    </div>

    @if ($hasDrifted)
        <div class="rounded-md border border-warning-300 bg-warning-50 px-3 py-2 text-xs text-warning-800 dark:border-warning-500/40 dark:bg-warning-500/10 dark:text-warning-300">
            Perhatian: stok sistem saat ini berbeda dari saat pengajuan dibuat. Menyetujui pengajuan ini akan menyetel stok outlet ke jumlah fisik yang diajukan.
        </div>
    @endif

    <div class="overflow-x-auto">
        <table class="w-full text-left text-xs">
            <thead class="text-gray-500 dark:text-gray-400">
                <tr>
                    <th class="py-1 pr-3">Bahan</th>
                    <th class="py-1 pr-3 text-right">Stok Saat Pengajuan</th>
                    <th class="py-1 pr-3 text-right">Stok Sekarang</th>
                    <th class="py-1 pr-3 text-right">Stok Fisik Diajukan</th>
                    <th class="py-1 text-right">Selisih</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                @foreach ($request->items as $item)
                    @php
                        $unit = $item->ingredient?->unit ?? '';
                        $live = (float) ($liveStocks[$item->ingredient_id] ?? 0);
                        $reference = $request->status === 'menunggu' ? $live : (float) $item->expected_current_stock;
                        $delta = $request->status === 'disetujui' && $item->applied_delta !== null
                            ? (float) $item->applied_delta
                            : round((float) $item->counted_qty - $reference, 4);
                        $sign = $delta > 0 ? '+' : '';
                    @endphp
                    <tr>
                        <td class="py-1.5 pr-3 font-medium text-gray-950 dark:text-white">
                            {{ $item->ingredient?->name ?? '—' }}
                            @if ($item->ingredient?->code)
                                <span class="font-mono text-[11px] text-gray-500 dark:text-gray-400">({{ $item->ingredient->code }})</span>
                            @endif
                        </td>
                        <td class="py-1.5 pr-3 text-right">{{ $fmt($item->expected_current_stock) }} {{ $unit }}</td>
                        <td class="py-1.5 pr-3 text-right">{{ $fmt($live) }} {{ $unit }}</td>
                        <td class="py-1.5 pr-3 text-right font-semibold text-gray-950 dark:text-white">{{ $fmt($item->counted_qty) }} {{ $unit }}</td>
                        <td class="py-1.5 text-right font-semibold {{ $delta < 0 ? 'text-danger-600 dark:text-danger-400' : ($delta > 0 ? 'text-success-600 dark:text-success-400' : 'text-gray-500') }}">
                            {{ $sign }}{{ $fmt($delta) }} {{ $unit }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
