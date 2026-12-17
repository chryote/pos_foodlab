<x-dynamic-component :component="$getEntryWrapperView()" :entry="$entry">
    @include('filament.po.review', ['po' => $getRecord(), 'ctx' => \App\Services\Scm\PurchaseOrderContext::for($getRecord())])
</x-dynamic-component>
