<x-filament-widgets::widget wire:poll.10s>
    @php
        $snapshot = $this->getSnapshot();
        $summary = $snapshot['summary'];
        $outlets = $snapshot['outlets'];
        $recentIncidents = array_slice($snapshot['recent_incidents'], 0, 5);
        $jsonPayload = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    @endphp

    <x-filament::section>
        <x-slot name="heading">
            <div class="flex items-center gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg {{ $summary['offline_count'] > 0 ? 'bg-danger-50 text-danger-600 dark:bg-danger-500/10 dark:text-danger-400' : ($summary['pending_sync_count'] > 0 ? 'bg-warning-50 text-warning-600 dark:bg-warning-500/10 dark:text-warning-400' : 'bg-success-50 text-success-600 dark:bg-success-500/10 dark:text-success-400') }}">
                    @if ($summary['offline_count'] > 0)
                        <x-heroicon-o-signal-slash class="h-4 w-4" />
                    @else
                        <x-heroicon-o-signal class="h-4 w-4" />
                    @endif
                </span>
                <span>Detektor Outlet Offline</span>
            </div>
        </x-slot>
        <x-slot name="description">
            Pantau status koneksi perangkat kasir per outlet (batas tanpa heartbeat {{ $snapshot['stale_threshold_seconds'] }} detik saat shift aktif) dan metrik sinkronisasi offline.
        </x-slot>
        <x-slot name="afterHeader">
            <div
                x-data="{
                    copied: false,
                    copyDiagnostic() {
                        const text = this.$refs.diagnosticJson.textContent;
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(text).then(() => {
                                this.copied = true;
                                setTimeout(() => { this.copied = false; }, 2000);
                            });
                        }
                    }
                }"
                class="flex flex-wrap items-center gap-2"
            >
                <pre x-ref="diagnosticJson" class="hidden">{{ $jsonPayload }}</pre>
                <x-filament::button
                    size="xs"
                    color="gray"
                    icon="heroicon-o-clipboard-document"
                    x-on:click="copyDiagnostic()"
                >
                    <span x-text="copied ? 'JSON Tersalin' : 'Salin JSON'">Salin JSON</span>
                </x-filament::button>
                <x-filament::button
                    tag="a"
                    size="xs"
                    color="gray"
                    icon="heroicon-o-code-bracket"
                    href="{{ $this->getJsonUrl() }}"
                    target="_blank"
                >
                    JSON API
                </x-filament::button>
                <x-filament::button
                    tag="a"
                    size="xs"
                    color="primary"
                    icon="heroicon-o-clock"
                    href="{{ $this->getIncidentsUrl() }}"
                    wire:navigate
                >
                    Riwayat Insiden
                </x-filament::button>
            </div>
        </x-slot>

        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="rounded-lg border border-gray-200 bg-gray-50/70 p-3 dark:border-gray-700 dark:bg-gray-800/40">
                <div class="text-xs text-gray-500 dark:text-gray-400">Online</div>
                <div class="mt-1 text-lg font-semibold text-success-600 dark:text-success-400">
                    {{ $summary['online_count'] }} <span class="text-xs font-normal text-gray-500">/ {{ $summary['total_outlets'] }}</span>
                </div>
            </div>
            <div class="rounded-lg border border-gray-200 p-3 {{ $summary['offline_count'] > 0 ? 'border-danger-300 bg-danger-50/70 dark:border-danger-500/40 dark:bg-danger-500/10' : 'bg-gray-50/70 dark:border-gray-700 dark:bg-gray-800/40' }}">
                <div class="text-xs text-gray-500 dark:text-gray-400">Terdeteksi Offline</div>
                <div class="mt-1 text-lg font-semibold {{ $summary['offline_count'] > 0 ? 'text-danger-600 dark:text-danger-400' : 'text-gray-900 dark:text-white' }}">
                    {{ $summary['offline_count'] }}
                </div>
            </div>
            <div class="rounded-lg border border-gray-200 p-3 {{ $summary['pending_sync_count'] > 0 || $summary['total_failed_orders'] > 0 ? 'border-warning-300 bg-warning-50/70 dark:border-warning-500/40 dark:bg-warning-500/10' : 'bg-gray-50/70 dark:border-gray-700 dark:bg-gray-800/40' }}">
                <div class="text-xs text-gray-500 dark:text-gray-400">Antrian / Gagal Sync</div>
                <div class="mt-1 text-lg font-semibold {{ $summary['total_pending_orders'] > 0 || $summary['total_failed_orders'] > 0 ? 'text-warning-600 dark:text-warning-400' : 'text-gray-900 dark:text-white' }}">
                    {{ $summary['total_pending_orders'] }}
                    @if ($summary['total_failed_orders'] > 0)
                        <span class="text-xs font-semibold text-danger-600 dark:text-danger-400">({{ $summary['total_failed_orders'] }} gagal)</span>
                    @endif
                </div>
            </div>
            <div class="rounded-lg border border-gray-200 bg-gray-50/70 p-3 dark:border-gray-700 dark:bg-gray-800/40">
                <div class="text-xs text-gray-500 dark:text-gray-400">Order Offline Hari Ini</div>
                <div class="mt-1 text-lg font-semibold text-gray-900 dark:text-white">
                    {{ $summary['offline_orders_today'] }}
                    @if ($summary['incidents_today'] > 0)
                        <span class="text-xs font-normal text-gray-500">· {{ $summary['incidents_today'] }} insiden</span>
                    @endif
                </div>
            </div>
        </div>

        @if ($outlets === [])
            <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">Belum ada outlet aktif.</p>
        @else
            <div class="mt-4 overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                <table class="w-full divide-y divide-gray-200 text-left text-sm dark:divide-gray-700">
                    <thead class="bg-gray-50 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:bg-gray-800/60 dark:text-gray-400">
                        <tr>
                            <th class="px-3 py-2.5">Outlet</th>
                            <th class="px-3 py-2.5">Status</th>
                            <th class="px-3 py-2.5">Kasir / Shift</th>
                            <th class="px-3 py-2.5">Heartbeat Terakhir</th>
                            <th class="px-3 py-2.5">Offline &amp; Sync</th>
                            <th class="px-3 py-2.5">Catatan Diagnostik</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 bg-white dark:divide-gray-800 dark:bg-gray-900">
                        @foreach ($outlets as $row)
                            @php
                                $badgeClasses = match ($row['severity']) {
                                    'critical' => 'bg-danger-50 text-danger-700 ring-danger-600/20 dark:bg-danger-500/10 dark:text-danger-400',
                                    'warning' => 'bg-warning-50 text-warning-700 ring-warning-600/20 dark:bg-warning-500/10 dark:text-warning-400',
                                    'ok' => 'bg-success-50 text-success-700 ring-success-600/20 dark:bg-success-500/10 dark:text-success-400',
                                    default => 'bg-gray-100 text-gray-600 ring-gray-500/20 dark:bg-gray-800 dark:text-gray-400',
                                };
                                $isAndroid = (bool) ($row['client_info']['isAndroidPos'] ?? false);
                            @endphp
                            <tr class="{{ $row['severity'] === 'critical' ? 'bg-danger-50/30 dark:bg-danger-500/5' : '' }}">
                                <td class="px-3 py-2.5 font-medium text-gray-950 dark:text-white">
                                    <div>{{ $row['outlet_name'] }}</div>
                                    @if ($row['last_ip'])
                                        <div class="text-xs font-normal text-gray-500 dark:text-gray-400">
                                            {{ $row['last_ip'] }} · {{ $isAndroid ? 'Android POS' : 'Web/PWA' }}
                                        </div>
                                    @endif
                                </td>
                                <td class="px-3 py-2.5">
                                    <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $badgeClasses }}">
                                        {{ $row['state_label'] }}
                                    </span>
                                </td>
                                <td class="px-3 py-2.5 text-gray-700 dark:text-gray-300">
                                    <div>{{ $row['active_kasir_name'] ?? '—' }}</div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">
                                        {{ $row['has_open_shift'] ? 'Shift berjalan' : 'Tidak ada shift aktif' }}
                                    </div>
                                </td>
                                <td class="px-3 py-2.5 text-gray-700 dark:text-gray-300">
                                    <div>{{ $row['last_seen_label'] }}</div>
                                    @if ($row['last_seen_at'])
                                        <div class="text-xs text-gray-500 dark:text-gray-400">
                                            {{ \Carbon\Carbon::parse($row['last_seen_at'])->timezone(config('app.timezone', 'Asia/Jakarta'))->format('d M H:i:s') }}
                                        </div>
                                    @endif
                                </td>
                                <td class="px-3 py-2.5 text-xs text-gray-700 dark:text-gray-300">
                                    <div>Pending: <span class="font-semibold">{{ $row['pending_offline_count'] }}</span> · Gagal: <span class="font-semibold {{ $row['failed_offline_count'] > 0 ? 'text-danger-600 dark:text-danger-400' : '' }}">{{ $row['failed_offline_count'] }}</span></div>
                                    <div class="text-gray-500 dark:text-gray-400">
                                        OFF hari ini: {{ $row['offline_orders_today'] }} · Warning: {{ $row['warnings_today_count'] }}
                                    </div>
                                </td>
                                <td class="px-3 py-2.5 text-xs text-gray-600 dark:text-gray-300">
                                    @if ($row['diagnostics'] !== [])
                                        <ul class="list-disc space-y-0.5 pl-4">
                                            @foreach ($row['diagnostics'] as $note)
                                                <li>{{ $note }}</li>
                                            @endforeach
                                        </ul>
                                    @else
                                        <span class="text-gray-400">Normal</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($recentIncidents !== [])
            <div class="mt-4">
                <div class="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                    Insiden &amp; Sinkronisasi Offline Terbaru
                </div>
                <div class="divide-y divide-gray-100 rounded-lg border border-gray-200 bg-gray-50/40 dark:divide-gray-800 dark:border-gray-700 dark:bg-gray-800/30">
                    @foreach ($recentIncidents as $incident)
                        <div class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-xs">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-semibold text-gray-900 dark:text-white">{{ $incident['outlet_name'] }}</span>
                                <span class="rounded bg-gray-200/80 px-1.5 py-0.5 font-medium text-gray-700 dark:bg-gray-700 dark:text-gray-200">
                                    {{ $incident['event_label'] }}
                                </span>
                                @if ($incident['duration_label'])
                                    <span class="text-gray-500 dark:text-gray-400">durasi {{ $incident['duration_label'] }}</span>
                                @endif
                                @if ($incident['offline_orders_count'] > 0)
                                    <span class="text-gray-600 dark:text-gray-300">
                                        {{ $incident['synced_orders_count'] }}/{{ $incident['offline_orders_count'] }} sinkron
                                        @if ($incident['failed_orders_count'] > 0)
                                            · <span class="font-semibold text-danger-600 dark:text-danger-400">{{ $incident['failed_orders_count'] }} gagal</span>
                                        @endif
                                        @if ($incident['warnings_count'] > 0)
                                            · <span class="font-semibold text-warning-600 dark:text-warning-400">{{ $incident['warnings_count'] }} warning</span>
                                        @endif
                                    </span>
                                @endif
                            </div>
                            <span class="text-gray-500 dark:text-gray-400">
                                {{ $incident['created_at'] ? \Carbon\Carbon::parse($incident['created_at'])->timezone(config('app.timezone', 'Asia/Jakarta'))->format('d M H:i:s') : '—' }}
                            </span>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
