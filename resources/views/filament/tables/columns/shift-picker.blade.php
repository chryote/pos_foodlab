@php
    $record = $getRecord();
    $selectedShift = $this->getSelectedShift($record);
    $shifts = $this->getShiftOptions();
@endphp
<div class="px-3 py-2">
    <select
        wire:model.live="selectedShifts.{{ $record->id }}"
        onclick="event.stopPropagation()"
        aria-label="Pilih shift untuk {{ $record->name }}"
        class="fi-select-input block w-full min-w-[130px] rounded-lg border border-gray-300 bg-white px-2.5 py-1.5 text-sm text-gray-900 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-white/10 dark:bg-white/5 dark:text-white"
    >
        <option value="">-- Pilih Shift --</option>
        @foreach ($shifts as $value => $label)
            <option value="{{ $value }}" @selected((string) $selectedShift === (string) $value)>{{ $label }}</option>
        @endforeach
    </select>
</div>
