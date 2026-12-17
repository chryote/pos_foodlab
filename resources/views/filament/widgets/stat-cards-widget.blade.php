<x-filament-widgets::widget wire:poll.10s>
    @php
        $accents = [
            'primary' => ['bg-primary-50 dark:bg-primary-500/10', 'text-primary-600 dark:text-primary-400'],
            'success' => ['bg-success-50 dark:bg-success-500/10', 'text-success-600 dark:text-success-400'],
            'warning' => ['bg-warning-50 dark:bg-warning-500/10', 'text-warning-600 dark:text-warning-400'],
            'danger' => ['bg-danger-50 dark:bg-danger-500/10', 'text-danger-600 dark:text-danger-400'],
            'gray' => ['bg-gray-100 dark:bg-gray-800', 'text-gray-600 dark:text-gray-400'],
        ];
        $cards = $this->cards();
    @endphp

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 {{ count($cards) >= 5 ? 'lg:grid-cols-5' : (count($cards) === 4 ? 'lg:grid-cols-4' : (count($cards) === 3 ? 'lg:grid-cols-3' : '')) }}">
        @foreach ($cards as $card)
            @php
                [$bg, $text] = $accents[$card['accent']] ?? $accents['primary'];
                $url = $card['url'] ?? null;
            @endphp
            <{{ $url ? 'a' : 'div' }} @if ($url) href="{{ $url }}" @endif class="fi-section block rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900 {{ $url ? 'transition hover:border-primary-400 hover:shadow-md dark:hover:border-primary-500' : '' }}">
                <div class="flex items-center gap-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg {{ $bg }} {{ $text }}">
                        <x-dynamic-component :component="'heroicon-o-'.$card['icon']" class="h-5 w-5" />
                    </span>
                    <div class="min-w-0">
                        <div class="text-sm text-gray-500 dark:text-gray-400">{{ $card['label'] }}</div>
                        <div class="{{ count($cards) >= 5 ? 'text-lg' : 'text-xl' }} font-semibold text-gray-950 dark:text-white">{{ $card['value'] }}</div>
                    </div>
                </div>
                <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $card['description'] }}</div>
            </{{ $url ? 'a' : 'div' }}>
        @endforeach
    </div>
</x-filament-widgets::widget>
