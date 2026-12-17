<x-filament-widgets::widget wire:poll.60s>
    @php
        $s = $this->getSnapshot();
        $idr = fn ($v) => \App\Filament\Support\Idr::format($v);
        $tiles = [
            ['label' => 'Pendapatan', 'value' => $idr($s['revenue']), 'hint' => 'penjualan ke pelanggan, sampai hari ini', 'tone' => ''],
            ['label' => 'Laba bersih konsolidasi', 'value' => $idr($s['net']), 'hint' => $s['payrollDraft'] ? 'gaji bulan ini belum final' : 'setelah HPP, operasional, dan gaji', 'tone' => $s['net'] < 0 ? 'danger' : 'success'],
            ['label' => 'Kas terkonfirmasi', 'value' => $idr($s['cash']), 'hint' => 'setoran sudah dinyatakan lunas', 'tone' => ''],
            ['label' => 'Setoran tertahan', 'value' => $idr($s['pending']), 'hint' => $s['pendingCount'].' setoran menunggu konfirmasi', 'tone' => $s['pendingCount'] > 0 ? 'warning' : ''],
        ];
        $tone = ['' => 'text-gray-950 dark:text-white', 'danger' => 'text-danger-600 dark:text-danger-400', 'success' => 'text-success-600 dark:text-success-400', 'warning' => 'text-warning-600 dark:text-warning-400'];
    @endphp

    <div>
        <div class="mb-2 flex items-center justify-between">
            <div class="text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">Keuangan {{ $s['label'] }}</div>
            <a href="{{ $s['url'] }}" wire:navigate class="text-xs font-medium text-primary-600 hover:underline dark:text-primary-400">Buka Laporan Keuangan</a>
        </div>
        <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
            @foreach ($tiles as $t)
                <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $t['label'] }}</div>
                    <div class="mt-1 text-xl font-semibold {{ $tone[$t['tone']] }}">{{ $t['value'] }}</div>
                    <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $t['hint'] }}</div>
                </div>
            @endforeach
        </div>
    </div>
</x-filament-widgets::widget>
