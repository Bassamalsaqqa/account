@props(['purchase' => false, 'tax' => false, 'discount' => false])
<div class="trade-headings" aria-hidden="true">
    <span>{{ __('sales.product') }}</span>
    <span>{{ __('sales.unit') }}</span>
    <span>{{ __('sales.quantity') }}</span>
    <span>{{ __($purchase ? 'purchasing.unit_cost' : 'sales.unit_price') }}</span>
    @if ($tax)
        <span>{{ __('sales.tax') }}</span>
    @endif
    <span>{{ __($discount ? 'documents.after_discount' : 'sales.total') }}</span>
</div>
