<x-dynamic-component :component="$getEntryWrapperView()" :entry="$entry">
    @include('filament.partials.shipment-incidents', ['shipment' => $getRecord()])
</x-dynamic-component>
