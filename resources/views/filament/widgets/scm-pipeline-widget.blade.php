<x-filament-widgets::widget wire:poll.10s>
    <x-filament::section>
        <x-slot name="heading">
            <div class="flex items-center gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                    <x-heroicon-o-truck class="h-4 w-4" />
                </span>
                Pantau SCM
            </div>
        </x-slot>
        <x-slot name="description">Jumlah item per status, tiap tahap pipeline.</x-slot>

        @php
            $pipeline = $this->getScmPipeline();
            $labels = [
                'purchaseOrders' => 'Purchase Order',
                'productionBatches' => 'Batch Produksi',
                'packingOrders' => 'Packing Order',
                'shipments' => 'Pengiriman',
            ];

            // Klasifikasi warna per status berdasar kata kunci (bukan mapping
            // exact-match per model) — 4 model SCM ini masing-masing punya
            // daftar status enum sendiri (lihat migration), jadi pendekatan
            // kata kunci ini otomatis benar untuk semuanya tanpa perlu peta
            // per-model yang gampang basi kalau statusnya berubah.
            $statusColor = function (string $status): array {
                return match (true) {
                    str_contains($status, 'ditolak') || str_contains($status, 'gagal') => ['bg-danger-50 dark:bg-danger-500/10', 'text-danger-700 dark:text-danger-400'],
                    str_contains($status, 'selesai') || str_contains($status, 'diterima') || str_contains($status, 'terkirim') || str_contains($status, 'disetujui') || str_contains($status, 'lolos') => ['bg-success-50 dark:bg-success-500/10', 'text-success-700 dark:text-success-400'],
                    str_contains($status, 'menunggu') || $status === 'draft' => ['bg-gray-100 dark:bg-gray-800', 'text-gray-600 dark:text-gray-400'],
                    default => ['bg-primary-50 dark:bg-primary-500/10', 'text-primary-700 dark:text-primary-400'],
                };
            };

            $statusLabel = fn (string $status) => str_replace('_', ' ', ucfirst($status));
        @endphp

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($pipeline as $stage => $counts)
                <div class="rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-900">
                    <div class="mb-2 text-sm font-medium text-gray-950 dark:text-white">{{ $labels[$stage] ?? $stage }}</div>
                    @if (count($counts) === 0)
                        <p class="text-xs text-gray-500 dark:text-gray-400">Belum ada data.</p>
                    @else
                        <div class="flex flex-wrap gap-2">
                            @foreach ($counts as $status => $count)
                                @php [$bg, $text] = $statusColor($status); @endphp
                                <span class="rounded-full {{ $bg }} {{ $text }} px-2 py-1 text-xs">
                                    {{ $statusLabel($status) }}: <span class="font-semibold">{{ $count }}</span>
                                </span>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
