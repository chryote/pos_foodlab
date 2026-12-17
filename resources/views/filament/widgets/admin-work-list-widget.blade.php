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
        <x-slot name="description">Pekerjaan Admin Pusat yang menunggu: validasi penerimaan, konfirmasi setoran, tagihan, gaji, dan masukan. Yang lewat batas waktu ada di atas.</x-slot>

        @php $items = $this->getItems(); @endphp

        @if ($items->isEmpty())
            <p class="py-3 text-sm text-gray-500 dark:text-gray-400">Tidak ada yang menunggu — semua sudah ditangani.</p>
        @else
            <div class="divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($items as $i)
                    <a href="{{ $i['link'] }}" class="flex flex-wrap items-center justify-between gap-2 py-2.5 text-sm hover:bg-gray-50 dark:hover:bg-gray-800/50">
                        <div class="flex min-w-0 items-center gap-2">
                            <span class="inline-flex min-w-7 justify-center rounded-md px-2 py-0.5 text-xs font-semibold {{ $i['overdue'] ? 'bg-danger-50 text-danger-700 dark:bg-danger-500/10 dark:text-danger-400' : 'bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-400' }}">{{ $i['count'] }}</span>
                            <span class="font-medium text-gray-950 dark:text-white">{{ $i['label'] }}</span>
                        </div>
                        @if ($i['age_label'])
                            <span class="text-xs {{ $i['overdue'] ? 'font-semibold text-danger-600 dark:text-danger-400' : 'text-gray-500 dark:text-gray-400' }}">
                                tertua {{ $i['age_label'] }}{{ $i['overdue'] ? ' · lewat batas' : '' }}
                            </span>
                        @endif
                    </a>
                @endforeach
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
