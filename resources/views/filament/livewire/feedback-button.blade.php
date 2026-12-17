<div
    x-data
    x-on:open-feedback.window="$wire.openFeedback(window.location.href, document.title, navigator.userAgent, window.innerWidth + 'x' + window.innerHeight)"
    class="flex items-center"
>
    <button
        type="button"
        x-on:click="$dispatch('open-feedback')"
        class="me-1 flex h-9 items-center gap-1.5 rounded-lg px-2.5 text-sm font-medium text-gray-600 transition hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-white/5 dark:hover:text-white"
        title="Beri masukan, laporkan masalah, atau usulkan fitur"
    >
        <x-heroicon-o-chat-bubble-left-ellipsis class="h-5 w-5" />
        <span class="hidden lg:inline">Beri Masukan</span>
    </button>

    <x-filament-actions::modals />
</div>
