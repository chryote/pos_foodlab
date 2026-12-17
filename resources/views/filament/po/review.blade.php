@php
    $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');
@endphp

<div class="mb-4 space-y-2 rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm dark:border-gray-700 dark:bg-white/5">
    <div class="text-gray-600 dark:text-gray-300">
        <span class="font-semibold text-gray-950 dark:text-white">{{ $po->outlet?->name }}</span>
        &middot; diajukan {{ $po->created_at->translatedFormat('d M Y H:i') }}
        &middot; total nilai (est.) <span class="font-semibold text-gray-950 dark:text-white">{{ \App\Filament\Support\Idr::format($ctx['total']) }}</span>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-left text-xs">
            <thead class="text-gray-500 dark:text-gray-400">
                <tr>
                    <th class="py-1 pr-3">Bahan</th>
                    <th class="py-1 pr-3 text-right">Stok sekarang</th>
                    <th class="py-1 pr-3 text-right">Minimum</th>
                    <th class="py-1 pr-3 text-right">Par</th>
                    <th class="py-1 pr-3 text-right">Diminta</th>
                    <th class="py-1 text-right">Nilai</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                @foreach ($ctx['items'] as $i)
                    <tr>
                        <td class="py-1 pr-3 font-medium text-gray-950 dark:text-white">{{ $i['name'] }}</td>
                        <td class="py-1 pr-3 text-right {{ $i['min'] !== null && $i['stock'] < $i['min'] ? 'font-semibold text-danger-600 dark:text-danger-400' : '' }}">{{ $fmt($i['stock']) }} {{ $i['unit'] }}</td>
                        <td class="py-1 pr-3 text-right">{{ $i['min'] === null ? '—' : $fmt($i['min']) }}</td>
                        <td class="py-1 pr-3 text-right">{{ $i['par'] === null ? '—' : $fmt($i['par']) }}</td>
                        <td class="py-1 pr-3 text-right font-medium">{{ $fmt($i['qty_diminta']) }}</td>
                        <td class="py-1 text-right">{{ \App\Filament\Support\Idr::format($i['value']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
