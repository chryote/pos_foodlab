<x-filament-widgets::widget wire:poll.15s>
    <x-filament::section>
        <x-slot name="heading">
            <div class="flex items-center gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                    <x-heroicon-o-clipboard-document-list class="h-4 w-4" />
                </span>
                Perlu diputuskan sekarang
            </div>
        </x-slot>
        <x-slot name="description">Order bahan dan retur dari outlet region Anda yang menunggu keputusan. Yang paling lama menunggu di atas.</x-slot>

        @php $items = $this->getItems(); @endphp

        @if ($items->isEmpty())
            <p class="py-3 text-sm text-gray-500 dark:text-gray-400">Tidak ada order bahan atau retur yang menunggu.</p>
        @else
            <div class="divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($items as $i)
                    <a href="{{ $i['url'] }}" class="flex flex-wrap items-center justify-between gap-2 py-2.5 text-sm hover:bg-gray-50 dark:hover:bg-gray-800/50">
                        <div class="min-w-0">
                            <span class="font-medium text-gray-950 dark:text-white">{{ $i['title'] }}</span>
                            <span class="ml-1 text-xs text-gray-500 dark:text-gray-400">{{ $i['sub'] }}</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="text-xs {{ $i['late'] ? 'font-semibold text-danger-600 dark:text-danger-400' : 'text-gray-500 dark:text-gray-400' }}">
                                {{ \App\Services\Dsh\TaskInboxService::ageLabel($i['since']) }}{{ $i['late'] ? ' · lewat batas' : '' }}
                            </span>
                            <span class="rounded-md px-2 py-0.5 text-xs font-semibold {{ $i['kind'] === 'po' ? 'bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-400' : 'bg-primary-50 text-primary-700 dark:bg-primary-500/10 dark:text-primary-400' }}">
                                {{ $i['kind'] === 'po' ? 'Order bahan' : 'Retur' }}
                            </span>
                        </div>
                    </a>
                @endforeach
            </div>

            @if ($this->getTotal() > $items->count())
                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">+ {{ $this->getTotal() - $items->count() }} lainnya.</p>
            @endif
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
