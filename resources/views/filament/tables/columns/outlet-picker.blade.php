@php
    $record = $getRecord();
    $selectedOutletId = $this->getSelectedOutletId($record);
    $outlets = $this->getOutletOptions();
@endphp
<div class="px-3 py-2">
    <select
        wire:model.live="selectedOutlets.{{ $record->id }}"
        onclick="event.stopPropagation()"
        aria-label="Pilih outlet untuk {{ $record->name }}"
        class="fi-select-input block w-full min-w-[180px] rounded-lg border border-gray-300 bg-white px-2.5 py-1.5 text-sm text-gray-900 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-white/10 dark:bg-white/5 dark:text-white"
    >
        <option value="">-- Pilih Outlet --</option>
        @foreach ($outlets as $id => $label)
            <option value="{{ $id }}" @selected((string) $selectedOutletId === (string) $id)>{{ $label }}</option>
        @endforeach
    </select>
</div>
