<div class="fi-modal-content grid grid-cols-2 gap-2 sm:grid-cols-3">
    @forelse ($dates as $date)
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-2 text-sm dark:border-gray-700 dark:bg-gray-800">
            {{ \Illuminate\Support\Carbon::parse($date)->translatedFormat('D, j M Y') }}
        </div>
    @empty
        <p class="col-span-full text-sm text-gray-500">Tidak ada absensi tercatat pada periode ini.</p>
    @endforelse
</div>
