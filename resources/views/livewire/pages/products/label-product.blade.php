@php
    $product = $barcode->product;
    $unit = $barcode->unit_id === null ? $product?->baseUnit : $barcode->unit;
@endphp
<div class="min-w-0 flex-1 basis-32 wrap-anywhere">
    <h3 class="font-semibold"><bdi>{{ $product?->name() }}</bdi></h3>
    <div class="flex flex-wrap gap-x-3 text-sm text-text-secondary">
        <bdi>{{ $unit?->name() ?: __('catalog_workflow.unit_unavailable') }}</bdi>
        <bdi dir="ltr" class="font-mono tabular-nums">{{ $barcode->barcode }}</bdi>
        <span>{{ __('labels.sku') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ $product?->sku }}</bdi></span>
    </div>
</div>
