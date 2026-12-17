<x-filament-widgets::widget>
    @php $actions = $this->getActions(); @endphp

    @if (count($actions) > 0)
        <div>
            <div class="mb-2 text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">Aksi cepat</div>
            <div class="flex flex-wrap gap-3">
                @foreach ($actions as $action)
                    <a href="{{ $action['url'] }}" wire:navigate
                       class="group flex min-w-[13rem] flex-1 items-center gap-3 rounded-xl border border-gray-200 bg-white p-3 shadow-sm transition hover:border-primary-300 hover:shadow dark:border-white/10 dark:bg-gray-900 dark:hover:border-primary-500/50 sm:flex-none">
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                            <x-dynamic-component :component="'heroicon-o-'.$action['icon']" class="h-5 w-5" />
                        </span>
                        <span class="min-w-0">
                            <span class="block text-sm font-semibold text-gray-950 group-hover:text-primary-700 dark:text-white dark:group-hover:text-primary-300">{{ $action['label'] }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $action['hint'] }}</span>
                        </span>
                    </a>
                @endforeach
            </div>
        </div>
    @endif
</x-filament-widgets::widget>
