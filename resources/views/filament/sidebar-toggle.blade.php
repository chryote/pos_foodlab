{{-- Tombol ciut/luas sidebar di baris atas sidebar (desktop). Di mobile tetap
     memakai ikon hamburger bawaan di topbar. Memakai store Alpine sidebar
     bawaan Filament, jadi status ciut/luas tetap diingat browser. --}}
<div
    x-data
    class="cbms-sidebar-toggle hidden items-center lg:flex"
    x-bind:class="$store.sidebar.isOpen ? 'justify-between' : 'justify-center'"
>
    <span
        x-show="$store.sidebar.isOpen"
        class="cbms-sidebar-toggle-label text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400"
    >
        Menu
    </span>

    <button
        type="button"
        x-on:click="$store.sidebar.isOpen ? $store.sidebar.close() : $store.sidebar.open()"
        x-bind:aria-label="$store.sidebar.isOpen ? 'Persempit menu' : 'Perluas menu'"
        x-bind:title="$store.sidebar.isOpen ? 'Persempit menu' : 'Perluas menu'"
        class="cbms-sidebar-toggle-btn flex h-8 w-8 items-center justify-center rounded-lg text-gray-500 transition hover:bg-gray-100 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-gray-200"
    >
        <x-heroicon-o-chevron-double-left class="h-5 w-5" x-show="$store.sidebar.isOpen" />
        <x-heroicon-o-chevron-double-right class="h-5 w-5" x-show="! $store.sidebar.isOpen" x-cloak />
    </button>
</div>
