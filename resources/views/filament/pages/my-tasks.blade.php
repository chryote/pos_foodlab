<x-filament-panels::page>
    @php $inbox = $this->getInbox(); @endphp

    <div wire:poll.30s class="flex flex-col gap-6">
        <x-filament::section>
            <x-slot name="heading">Pekerjaan yang menunggu Anda</x-slot>
            <x-slot name="description">Daftar ini dihitung langsung dari data — tugas hilang sendiri begitu selesai. Batas waktu (SLA) per jenis tugas diatur di konfigurasi.</x-slot>

            @if ($inbox['unread'] > 0)
                <div class="mb-3 flex items-center justify-between rounded-lg bg-primary-50 px-3 py-2 text-sm dark:bg-primary-500/10">
                    <span class="text-primary-800 dark:text-primary-300">{{ $inbox['unread'] }} item belum dibaca. Menandai dibaca tidak menyelesaikan tugas — hanya menghapus penanda baru.</span>
                    <button type="button" wire:click="markAllRead" class="shrink-0 font-medium text-primary-700 hover:underline dark:text-primary-300">Tandai semua dibaca</button>
                </div>
            @endif

            @if (count($inbox['tasks']) === 0)
                <div class="flex flex-col items-center gap-1 py-6 text-center">
                    <x-heroicon-o-check-circle class="h-10 w-10 text-success-500" />
                    <span class="text-sm font-medium text-gray-950 dark:text-white">Semua tugas selesai</span>
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 text-left text-xs uppercase tracking-wider text-gray-500 dark:border-white/10 dark:text-gray-400">
                                <th class="py-2 pe-3 font-semibold">Tugas</th>
                                <th class="px-3 py-2 text-right font-semibold">Jumlah</th>
                                <th class="px-3 py-2 font-semibold">Tertua</th>
                                <th class="px-3 py-2 font-semibold">Batas</th>
                                <th class="px-3 py-2 font-semibold">Status</th>
                                <th class="px-3 py-2 font-semibold">Dibaca</th>
                                <th class="py-2 ps-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                            @foreach ($inbox['tasks'] as $task)
                                <tr>
                                    <td class="py-3 pe-3">
                                        <span class="flex items-center gap-2 font-medium text-gray-950 dark:text-white">
                                            <x-dynamic-component :component="'heroicon-o-'.$task['icon']" class="h-4 w-4 text-gray-400" />
                                            {{ $task['label'] }}
                                        </span>
                                    </td>
                                    <td class="px-3 py-3 text-right font-semibold">{{ $task['count'] }}</td>
                                    <td class="px-3 py-3 text-gray-600 dark:text-gray-300">{{ $task['age_label'] }}</td>
                                    <td class="px-3 py-3 text-gray-600 dark:text-gray-300">{{ $task['sla_hours'] }} jam</td>
                                    <td class="px-3 py-3">
                                        @if ($task['overdue'])
                                            <span class="rounded-full bg-danger-50 px-2 py-1 text-xs font-medium text-danger-700 dark:bg-danger-500/10 dark:text-danger-400">Terlambat</span>
                                        @else
                                            <span class="rounded-full bg-success-50 px-2 py-1 text-xs font-medium text-success-700 dark:bg-success-500/10 dark:text-success-400">Dalam batas</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-3">
                                        @if ($task['read'])
                                            <span class="text-xs text-gray-400">Sudah dibaca</span>
                                        @else
                                            <button type="button" wire:click="markRead('{{ $task['key'] }}')" class="text-xs font-medium text-primary-600 hover:underline dark:text-primary-400">Tandai dibaca</button>
                                        @endif
                                    </td>
                                    <td class="py-3 ps-3 text-right">
                                        <a href="{{ $task['url'] }}" wire:navigate class="font-medium text-primary-600 hover:underline dark:text-primary-400">Buka</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>

        @if (count($inbox['alerts']) > 0)
            <x-filament::section>
                <x-slot name="heading">Perlu perhatian</x-slot>
                <x-slot name="description">Bukan tugas eksekusi, tapi sebaiknya diketahui.</x-slot>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($inbox['alerts'] as $alert)
                        <div class="flex items-start gap-3 rounded-lg border border-gray-200 p-3 dark:border-white/10">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-warning-50 text-warning-600 dark:bg-warning-500/10 dark:text-warning-400">
                                <x-dynamic-component :component="'heroicon-o-'.$alert['icon']" class="h-5 w-5" />
                            </span>
                            <div class="min-w-0">
                                <div class="text-sm font-medium text-gray-950 dark:text-white">{{ $alert['label'] }}: {{ $alert['count'] }}</div>
                                <div class="text-xs text-gray-500 dark:text-gray-400">{{ $alert['detail'] }}</div>
                                @if ($alert['url'])
                                    <a href="{{ $alert['url'] }}" wire:navigate class="text-xs font-medium text-primary-600 hover:underline dark:text-primary-400">Buka &rarr;</a>
                                @endif
                                @if ($alert['read'])
                                    <span class="ms-2 text-xs text-gray-400">Sudah dibaca</span>
                                @else
                                    <button type="button" wire:click="markRead('{{ $alert['key'] }}')" class="ms-2 text-xs font-medium text-primary-600 hover:underline dark:text-primary-400">Tandai dibaca</button>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
