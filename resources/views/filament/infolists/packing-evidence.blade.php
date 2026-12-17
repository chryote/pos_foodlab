<x-dynamic-component :component="$getEntryWrapperView()" :entry="$entry">
    @php $rec = $getRecord(); @endphp
    @include('filament.partials.packing-evidence', ['invoice' => $rec instanceof \App\Models\ReceivingClaim ? $rec->deliveryInvoice : $rec])
</x-dynamic-component>
