<x-filament-widgets::widget wire:poll.30s>
    <x-filament::section>
        <x-slot name="heading">
            <div class="flex items-center gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-warning-50 text-warning-600 dark:bg-warning-500/10 dark:text-warning-400">
                    <x-heroicon-o-exclamation-triangle class="h-4 w-4" />
                </span>
                Perlu perhatian
            </div>
        </x-slot>
        <x-slot name="description">Hal yang tertahan atau bermasalah di seluruh rantai. Hanya untuk dilihat; klik untuk membuka laporan yang menjelaskannya. Yang lewat batas waktu ada di atas.</x-slot>

        @php $items = $this->getItems(); @endphp

        @if ($items->isEmpty())
            <p class="py-3 text-sm text-gray-500 dark:text-gray-400">Tidak ada yang perlu perhatian saat ini.</p>
        @else
            <div class="divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($items as $i)
                    @php $tag = $i['url'] ? 'a' : 'div'; @endphp
                    <{{ $tag }} @if ($i['url']) href="{{ $i['url'] }}" wire:navigate @endif class="flex flex-wrap items-center justify-between gap-2 py-2.5 text-sm {{ $i['url'] ? 'hover:bg-gray-50 dark:hover:bg-gray-800/50' : '' }}">
                        <div class="flex min-w-0 items-center gap-2">
                            <span class="inline-flex min-w-7 justify-center rounded-md px-2 py-0.5 text-xs font-semibold {{ $i['overdue'] ? 'bg-danger-50 text-danger-700 dark:bg-danger-500/10 dark:text-danger-400' : 'bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-400' }}">{{ $i['count'] }}</span>
                            <span class="font-medium text-gray-950 dark:text-white">{{ $i['label'] }}</span>
                        </div>
                        @if ($i['note'])
                            <span class="text-xs {{ $i['overdue'] ? 'font-semibold text-danger-600 dark:text-danger-400' : 'text-gray-500 dark:text-gray-400' }}">{{ $i['note'] }}</span>
                        @endif
                    </{{ $tag }}>
                @endforeach
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
