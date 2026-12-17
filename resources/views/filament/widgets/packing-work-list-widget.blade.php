<x-filament-widgets::widget wire:poll.15s>
    <x-filament::section>
        <x-slot name="heading">
            <div class="flex items-center gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                    <x-heroicon-o-clipboard-document-list class="h-4 w-4" />
                </span>
                Perlu dikerjakan sekarang
            </div>
        </x-slot>
        <x-slot name="description">Paket yang menunggu tindakan Anda, yang paling mendesak di atas. Paket baru muncul otomatis saat batch produksi selesai.</x-slot>

        @php $packages = $this->getPackages(); @endphp

        @if ($packages->isEmpty())
            <p class="py-3 text-sm text-gray-500 dark:text-gray-400">Tidak ada paket yang menunggu — semua sudah ditangani.</p>
        @else
            <div class="divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($packages as $p)
                    @php
                        $badge = [
                            'danger' => 'bg-danger-50 text-danger-700 dark:bg-danger-500/10 dark:text-danger-400',
                            'warning' => 'bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-400',
                            'gray' => 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300',
                        ][\App\Support\PackingStatus::COLORS[$p->status] ?? 'gray'] ?? 'bg-gray-100 text-gray-700';
                        $since = $p->waitingSince();
                    @endphp
                    <a href="{{ $this->urlFor($p) }}" class="flex flex-wrap items-center justify-between gap-2 py-2.5 text-sm hover:bg-gray-50 dark:hover:bg-gray-800/50">
                        <div class="min-w-0">
                            <span class="font-medium text-gray-950 dark:text-white">{{ $p->productionBatch->batch_no }}</span>
                            <span class="ml-1 text-xs text-gray-500 dark:text-gray-400">{{ $p->productionBatch->purchaseOrder?->outlet?->name }} · {{ $p->nextActionLabel() }}</span>
                        </div>
                        <div class="flex items-center gap-2">
                            @if ($since)
                                <span class="text-xs {{ $p->isOverdue() ? 'font-semibold text-danger-600 dark:text-danger-400' : 'text-gray-500 dark:text-gray-400' }}">
                                    {{ \App\Services\Dsh\TaskInboxService::ageLabel($since) }}{{ $p->isOverdue() ? ' · lewat batas' : '' }}
                                </span>
                            @endif
                            <span class="rounded-md px-2 py-0.5 text-xs font-semibold {{ $badge }}">{{ \App\Support\PackingStatus::label($p->status) }}</span>
                        </div>
                    </a>
                @endforeach
            </div>

            @if ($this->getTotal() > $packages->count())
                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">+ {{ $this->getTotal() - $packages->count() }} paket lainnya.</p>
            @endif
        @endif

        <div class="mt-3 text-right">
            <a href="{{ $this->listUrl() }}" class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-400">Lihat semua di Packing &amp; QC →</a>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
