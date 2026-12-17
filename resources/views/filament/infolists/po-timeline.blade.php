<x-dynamic-component :component="$getEntryWrapperView()" :entry="$entry">
    @php $rows = $getState() ?? []; @endphp

    <ol class="divide-y divide-gray-100 dark:divide-gray-800">
        @foreach ($rows as $row)
            @php
                $icon = match ($row['state']) {
                    'Selesai' => ['heroicon-s-check-circle', 'text-success-600 dark:text-success-400'],
                    'Sedang berjalan' => ['heroicon-s-clock', 'text-warning-600 dark:text-warning-400'],
                    default => ['heroicon-o-minus-circle', 'text-gray-300 dark:text-gray-600'],
                };
            @endphp
            <li class="flex flex-wrap items-center gap-x-3 gap-y-0.5 py-1.5 text-sm">
                <x-dynamic-component :component="$icon[0]" class="h-5 w-5 shrink-0 {{ $icon[1] }}" />
                <span class="w-56 shrink-0 font-medium {{ $row['state'] === 'Belum' ? 'text-gray-400 dark:text-gray-500' : 'text-gray-950 dark:text-white' }}">
                    {{ $row['label'] }}
                    @if ($row['state'] === 'Sedang berjalan')
                        <span class="ml-1 rounded-md bg-warning-50 px-1.5 py-0.5 text-xs font-semibold text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">sekarang</span>
                    @endif
                </span>
                <span class="w-36 shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $row['at'] }}</span>
                <span class="min-w-0 flex-1 text-xs text-gray-500 dark:text-gray-400">{{ $row['detail'] !== '—' ? $row['detail'] : '' }}</span>
            </li>
        @endforeach
    </ol>
</x-dynamic-component>
