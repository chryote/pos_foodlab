<div wire:poll.30s class="flex items-center">
    {{-- wire:key membuat panel `wire:ignore.self`: tetap terbuka saat Livewire me-render ulang
         (klik tandai-dibaca & polling 30 dtk). Tanpa ini panel menutup tiap pembaruan. --}}
    <x-filament::dropdown placement="bottom-end" width="sm" wire:key="task-bell-dropdown">
        <x-slot name="trigger">
            <button
                type="button"
                class="relative flex h-9 w-9 items-center justify-center rounded-lg text-gray-500 transition hover:bg-gray-100 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-gray-200"
                aria-label="Tugas dan pemberitahuan"
                title="Tugas Anda"
            >
                <x-heroicon-o-bell class="h-5 w-5" />
                @if ($unread > 0)
                    <span class="absolute -end-0.5 -top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full px-1 text-[10px] font-semibold leading-none text-white {{ $unread_overdue > 0 ? 'bg-danger-600' : 'bg-primary-600' }}">
                        {{ $unread > 99 ? '99+' : $unread }}
                    </span>
                @endif
            </button>
        </x-slot>

        <div class="w-full">
            <div class="flex items-center justify-between gap-2 border-b border-gray-100 px-4 py-3 dark:border-white/10">
                <span class="flex items-center gap-2 text-sm font-semibold text-gray-950 dark:text-white">
                    Tugas Anda
                    @if ($overdue > 0)
                        <span class="rounded-full bg-danger-50 px-2 py-0.5 text-xs font-medium text-danger-700 dark:bg-danger-500/10 dark:text-danger-400">{{ $overdue }} terlambat</span>
                    @endif
                </span>
                @if ($unread > 0)
                    <button type="button" wire:click="markAllRead" class="text-xs font-medium text-primary-600 hover:underline dark:text-primary-400">
                        Tandai semua dibaca
                    </button>
                @endif
            </div>

            <div class="max-h-96 overflow-y-auto">
                @forelse ($tasks as $task)
                    <div class="group flex items-start gap-1 transition hover:bg-gray-50 dark:hover:bg-white/5 {{ $task['read'] ? 'opacity-70' : '' }}">
                        <a href="{{ $task['url'] }}" wire:navigate class="flex min-w-0 flex-1 items-start gap-3 py-3 ps-4">
                            <span class="relative mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg {{ $task['overdue'] ? 'bg-danger-50 text-danger-600 dark:bg-danger-500/10 dark:text-danger-400' : 'bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400' }}">
                                <x-dynamic-component :component="'heroicon-o-'.$task['icon']" class="h-4 w-4" />
                                @unless ($task['read'])
                                    <span class="absolute -start-1 -top-1 h-2.5 w-2.5 rounded-full border-2 border-white bg-primary-600 dark:border-gray-900" title="Belum dibaca"></span>
                                @endunless
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm {{ $task['read'] ? 'font-normal text-gray-700 dark:text-gray-300' : 'font-semibold text-gray-950 dark:text-white' }}">{{ $task['label'] }}</span>
                                <span class="block text-xs {{ $task['overdue'] ? 'font-medium text-danger-600 dark:text-danger-400' : 'text-gray-500 dark:text-gray-400' }}">
                                    tertua {{ $task['age_label'] }}{{ $task['overdue'] ? ' · terlambat' : '' }}
                                </span>
                            </span>
                            <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $task['overdue'] ? 'bg-danger-50 text-danger-700 dark:bg-danger-500/10 dark:text-danger-400' : 'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-300' }}">{{ $task['count'] }}</span>
                        </a>
                        <span class="flex w-9 shrink-0 justify-center py-3 pe-2">
                            @unless ($task['read'])
                                <button type="button" wire:click="markRead('{{ $task['key'] }}')" title="Tandai sudah dibaca" aria-label="Tandai {{ $task['label'] }} sudah dibaca"
                                    class="flex h-7 w-7 items-center justify-center rounded-md text-gray-400 transition hover:bg-gray-200 hover:text-primary-600 dark:hover:bg-white/10 dark:hover:text-primary-400">
                                    <x-heroicon-o-check class="h-4 w-4" />
                                </button>
                            @else
                                <span class="flex h-7 w-7 items-center justify-center text-gray-300 dark:text-gray-600" title="Sudah dibaca"><x-heroicon-o-check-circle class="h-4 w-4" /></span>
                            @endunless
                        </span>
                    </div>
                @empty
                    <div class="flex flex-col items-center gap-1 px-4 py-6 text-center">
                        <x-heroicon-o-check-circle class="h-8 w-8 text-success-500" />
                        <span class="text-sm font-medium text-gray-950 dark:text-white">Semua tugas selesai</span>
                        <span class="text-xs text-gray-500 dark:text-gray-400">Tidak ada pekerjaan yang menunggu Anda.</span>
                    </div>
                @endforelse

                @if (count($alerts) > 0)
                    <div class="border-t border-gray-100 px-4 pb-1 pt-3 text-xs font-semibold uppercase tracking-wider text-gray-500 dark:border-white/10 dark:text-gray-400">Perlu perhatian</div>
                    @foreach ($alerts as $alert)
                        <div class="group flex items-start gap-1 {{ $alert['read'] ? 'opacity-70' : '' }}">
                            @php $tag = $alert['url'] ? 'a' : 'div'; @endphp
                            <{{ $tag }} @if ($alert['url']) href="{{ $alert['url'] }}" wire:navigate @endif class="flex min-w-0 flex-1 items-start gap-3 py-3 ps-4 {{ $alert['url'] ? 'transition hover:bg-gray-50 dark:hover:bg-white/5' : '' }}">
                                <span class="relative mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-warning-50 text-warning-600 dark:bg-warning-500/10 dark:text-warning-400">
                                    <x-dynamic-component :component="'heroicon-o-'.$alert['icon']" class="h-4 w-4" />
                                    @unless ($alert['read'])
                                        <span class="absolute -start-1 -top-1 h-2.5 w-2.5 rounded-full border-2 border-white bg-warning-500 dark:border-gray-900" title="Belum dibaca"></span>
                                    @endunless
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm {{ $alert['read'] ? 'font-normal text-gray-700 dark:text-gray-300' : 'font-semibold text-gray-950 dark:text-white' }}">{{ $alert['label'] }}</span>
                                    <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $alert['detail'] }}</span>
                                </span>
                                <span class="rounded-full bg-warning-50 px-2 py-0.5 text-xs font-semibold text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">{{ $alert['count'] }}</span>
                            </{{ $tag }}>
                            <span class="flex w-9 shrink-0 justify-center py-3 pe-2">
                                @unless ($alert['read'])
                                    <button type="button" wire:click="markRead('{{ $alert['key'] }}')" title="Tandai sudah dibaca" aria-label="Tandai {{ $alert['label'] }} sudah dibaca"
                                        class="flex h-7 w-7 items-center justify-center rounded-md text-gray-400 transition hover:bg-gray-200 hover:text-primary-600 dark:hover:bg-white/10 dark:hover:text-primary-400">
                                        <x-heroicon-o-check class="h-4 w-4" />
                                    </button>
                                @else
                                    <span class="flex h-7 w-7 items-center justify-center text-gray-300 dark:text-gray-600" title="Sudah dibaca"><x-heroicon-o-check-circle class="h-4 w-4" /></span>
                                @endunless
                            </span>
                        </div>
                    @endforeach
                @endif
            </div>

            <div class="border-t border-gray-100 px-4 py-2.5 text-center dark:border-white/10">
                <a href="{{ \App\Filament\Pages\MyTasks::getUrl() }}" wire:navigate class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-400">Lihat semua tugas &rarr;</a>
            </div>
        </div>
    </x-filament::dropdown>
</div>

