<x-filament-widgets::widget wire:poll.15s>
    @php $packages = $this->getPackages(); @endphp

    <x-filament::section :compact="true">
        <x-slot name="heading">
            <div class="flex items-center gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-warning-50 text-warning-600 dark:bg-warning-500/10 dark:text-warning-400">
                    <x-heroicon-o-archive-box class="h-4 w-4" />
                </span>
                Siap diambil dari Packing ({{ $packages->count() }})
            </div>
        </x-slot>
        <x-slot name="description">Lolos QC, belum punya pengiriman. Klik "Mulai Pengiriman" untuk mengambilnya, atau "Tolak Paket" bila kemasan/kardus bermasalah.</x-slot>

        @if ($packages->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">Tidak ada paket yang menunggu diambil.</p>
        @else
            <div class="divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($packages as $p)
                    @php $late = $p->isOverdue(); @endphp
                    <div class="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                        <div class="min-w-0">
                            <span class="font-medium text-gray-950 dark:text-white">{{ $p->productionBatch->batch_no }}</span>
                            <span class="ml-1 text-xs text-gray-500 dark:text-gray-400">{{ $p->productionBatch->purchaseOrder?->outlet?->name }} · {{ $p->box_count ? $p->box_count.' kardus' : 'kardus belum dicatat' }}</span>
                            @if ($p->handover_note)<span class="ml-1 text-xs font-medium text-warning-600 dark:text-warning-400">⚠ {{ $p->handover_note }}</span>@endif
                        </div>
                        <span class="text-xs {{ $late ? 'font-semibold text-danger-600 dark:text-danger-400' : 'text-gray-500 dark:text-gray-400' }}">
                            menunggu {{ \App\Services\Dsh\TaskInboxService::ageLabel($p->qc_passed_at ?? $p->updated_at) }}{{ $late ? ' · lewat batas' : '' }}
                        </span>
                    </div>
                @endforeach
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
