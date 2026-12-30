@php
    $statusKey = $coupon->displayStatus();
    $statusLabel = \App\Filament\Resources\Coupons\Tables\CouponsTable::DISPLAY_STATUSES[$statusKey] ?? $statusKey;
    $statusBadgeClass = match ($statusKey) {
        'aktif' => 'bg-success-50 text-success-700 dark:bg-success-500/15 dark:text-success-400',
        'terpakai' => 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300',
        'kedaluwarsa' => 'bg-warning-50 text-warning-700 dark:bg-warning-500/15 dark:text-warning-400',
        default => 'bg-danger-50 text-danger-700 dark:bg-danger-500/15 dark:text-danger-400',
    };
@endphp

<div class="flex flex-col gap-5 text-sm">
    <div class="grid grid-cols-2 gap-3 rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5 sm:grid-cols-3">
        <div>
            <div class="text-xs text-gray-500 dark:text-gray-400">Kode Kupon</div>
            <div class="mt-0.5 font-mono text-base font-bold text-gray-950 dark:text-white">{{ $coupon->displayCode() }}</div>
        </div>
        <div>
            <div class="text-xs text-gray-500 dark:text-gray-400">Status</div>
            <div class="mt-1">
                <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $statusBadgeClass }}">
                    {{ $statusLabel }}
                </span>
            </div>
        </div>
        <div>
            <div class="text-xs text-gray-500 dark:text-gray-400">Karyawan</div>
            <div class="mt-0.5 font-medium text-gray-950 dark:text-white">
                @if ($coupon->employee)
                    {{ $coupon->employee->name }}
                    <span class="text-xs text-gray-500 dark:text-gray-400">({{ ucfirst((string) $coupon->employee->employee_type) }})</span>
                @else
                    —
                @endif
            </div>
        </div>
        <div>
            <div class="text-xs text-gray-500 dark:text-gray-400">Berlaku</div>
            <div class="mt-0.5 font-medium text-gray-950 dark:text-white">
                {{ $coupon->is_daily ? 'Tiap Hari' : ($coupon->expires_on?->translatedFormat('d M Y') ?? '—') }}
            </div>
        </div>
        <div>
            <div class="text-xs text-gray-500 dark:text-gray-400">Kuota Pakai</div>
            <div class="mt-0.5 font-medium text-gray-950 dark:text-white">
                {{ $coupon->displayUsage() }}
                @if ($coupon->is_daily)
                    <span class="text-xs text-gray-500 dark:text-gray-400">({{ $coupon->used_count }} total)</span>
                @endif
            </div>
        </div>
        <div>
            <div class="text-xs text-gray-500 dark:text-gray-400">Outlet</div>
            <div class="mt-0.5 font-medium text-gray-950 dark:text-white">{{ $coupon->outlet?->name ?? 'Semua outlet' }}</div>
        </div>
        @if (filled($coupon->note))
            <div class="col-span-2 sm:col-span-3">
                <div class="text-xs text-gray-500 dark:text-gray-400">Catatan</div>
                <div class="mt-0.5 text-gray-700 dark:text-gray-300">{{ $coupon->note }}</div>
            </div>
        @endif
    </div>

    <div>
        <h3 class="mb-2 text-sm font-semibold text-gray-950 dark:text-white">
            Riwayat Pemakaian Harian ({{ $orders->where('status', '!=', 'dibatalkan')->count() }} transaksi aktif)
        </h3>

        @if ($dailySummary->isEmpty())
            <div class="rounded-xl border border-dashed border-gray-300 p-6 text-center text-sm text-gray-500 dark:border-white/15 dark:text-gray-400">
                Belum ada riwayat pemakaian untuk kupon ini.
            </div>
        @else
            <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-white/10">
                <table class="w-full text-left text-xs">
                    <thead class="bg-gray-50 text-gray-600 dark:bg-white/5 dark:text-gray-300">
                        <tr>
                            <th class="px-3 py-2 font-semibold">Tanggal</th>
                            <th class="px-3 py-2 font-semibold">Pemakaian Hari Ini</th>
                            <th class="px-3 py-2 text-right font-semibold">Nilai Ditanggung</th>
                            <th class="px-3 py-2 font-semibold">Rincian Transaksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($dailySummary as $day)
                            <tr>
                                <td class="whitespace-nowrap px-3 py-2.5 align-top font-medium text-gray-950 dark:text-white">
                                    {{ $day['date_label'] }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 align-top text-gray-800 dark:text-gray-200">
                                    {{ $day['used_count'] }} / {{ $day['quota'] ?? '∞' }}
                                    @if ($day['cancelled_count'] > 0)
                                        <div class="text-[11px] text-gray-500 dark:text-gray-400">
                                            ({{ $day['cancelled_count'] }} dibatalkan)
                                        </div>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap px-3 py-2.5 align-top text-right font-semibold text-gray-950 dark:text-white">
                                    {{ \App\Filament\Support\Idr::format($day['total_nominal']) }}
                                </td>
                                <td class="px-3 py-2.5 align-top">
                                    <div class="flex flex-col gap-1.5">
                                        @foreach ($day['orders'] as $order)
                                            @php
                                                $itemsLabel = $order->items
                                                    ->map(fn ($item) => ($item->product?->name ?? 'Menu').' ×'.$item->qty)
                                                    ->implode(', ');
                                            @endphp
                                            <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 {{ $order->status === 'dibatalkan' ? 'opacity-60 line-through' : '' }}">
                                                <span class="font-mono font-semibold text-gray-900 dark:text-white">{{ $order->invoice_no }}</span>
                                                <span class="text-gray-500 dark:text-gray-400">· {{ $order->created_at?->format('H:i') }}</span>
                                                <span class="text-gray-600 dark:text-gray-300">· {{ $order->outlet?->name ?? '—' }}</span>
                                                <span class="text-gray-500 dark:text-gray-400">(Kasir: {{ $order->kasir?->name ?? '—' }})</span>
                                                @if ($itemsLabel !== '')
                                                    <span class="text-gray-700 dark:text-gray-300">— {{ $itemsLabel }}</span>
                                                @endif
                                                @if ($order->status === 'dibatalkan')
                                                    <span class="rounded bg-danger-50 px-1.5 py-0.5 text-[10px] font-medium text-danger-700 dark:bg-danger-500/15 dark:text-danger-400">
                                                        Dibatalkan
                                                    </span>
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
