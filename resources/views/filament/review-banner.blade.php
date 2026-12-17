{{-- Banner masa review klien — dimatikan lewat REVIEW_BANNER=false sebelum go-live. --}}
<div class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-warning-200 bg-warning-50 px-4 py-2.5 text-sm text-warning-800 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-300">
    <span class="flex items-center gap-2">
        <x-heroicon-o-beaker class="h-4 w-4 shrink-0" />
        <span><strong>Mode Review</strong> — data yang tampil adalah data contoh. Menemukan sesuatu yang kurang tepat atau punya ide?</span>
    </span>
    <button type="button" x-data x-on:click="$dispatch('open-feedback')" class="font-semibold underline hover:no-underline">Beri Masukan</button>
</div>
