@php
    $record = $getRecord();
    $documents = app(\App\Services\DocumentService::class);
    $checkinUrl = $documents->url($record->photo_path);
    $checkoutUrl = $documents->url($record->checkout_photo_path);
    $reference = $record->user?->latestFaceEnrollment;
    $referenceUrl = $documents->url($reference?->photo_path);
@endphp

<div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
    <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
        <div class="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
            Foto Check-In ({{ $record->verified_at?->format('d M Y H:i') ?? '—' }})
        </div>
        @if ($checkinUrl)
            <a href="{{ $checkinUrl }}" target="_blank" rel="noopener">
                <img src="{{ $checkinUrl }}" alt="Foto Check-In" class="max-h-72 w-full rounded-lg object-contain bg-gray-50 dark:bg-gray-900">
            </a>
        @else
            <p class="text-sm text-gray-500 dark:text-gray-400">Tidak ada foto check-in.</p>
        @endif
    </div>

    <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
        <div class="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
            Foto Check-Out ({{ $record->checked_out_at?->format('d M Y H:i') ?? 'Belum check-out' }})
        </div>
        @if ($checkoutUrl)
            <a href="{{ $checkoutUrl }}" target="_blank" rel="noopener">
                <img src="{{ $checkoutUrl }}" alt="Foto Check-Out" class="max-h-72 w-full rounded-lg object-contain bg-gray-50 dark:bg-gray-900">
            </a>
        @else
            <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada foto check-out.</p>
        @endif
    </div>

    <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
        <div class="mb-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
            Foto Referensi (Daftar Wajah){{ $reference?->enrolled_at ? ' · '.$reference->enrolled_at->format('d M Y H:i') : '' }}
        </div>
        @if ($referenceUrl)
            <a href="{{ $referenceUrl }}" target="_blank" rel="noopener">
                <img src="{{ $referenceUrl }}" alt="Foto Referensi" class="max-h-72 w-full rounded-lg object-contain bg-gray-50 dark:bg-gray-900">
            </a>
        @else
            <p class="text-sm text-gray-500 dark:text-gray-400">Belum ada foto referensi di Akun Pengguna (Daftar Wajah).</p>
        @endif
    </div>
</div>
