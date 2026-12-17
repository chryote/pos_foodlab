<x-dynamic-component :component="$getEntryWrapperView()" :entry="$entry">
    @include('filament.partials.qc-history', ['pack' => $getRecord()])
</x-dynamic-component>
