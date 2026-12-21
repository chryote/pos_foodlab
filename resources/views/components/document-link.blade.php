@props([
    'document',
    'label' => null,
    'download' => false,
    'ttl' => null,
])

@php
    $service = app(\App\Services\DocumentService::class);
    $href = $download ? $service->downloadUrl($document, $ttl) : $service->url($document, $ttl);
    $text = $label ?? ($document instanceof \App\Models\Document ? $document->original_name : basename((string) $document));
@endphp

@if ($href)
    <a {{ $attributes->merge(['href' => $href, 'target' => '_blank', 'rel' => 'noopener']) }}>{{ $slot->isNotEmpty() ? $slot : $text }}</a>
@endif
