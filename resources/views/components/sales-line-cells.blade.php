@props(['line', 'currency', 'returned' => false, 'sku' => null])

@php
    $unit = app()->getLocale() === 'en'
        ? ($line->unit_name_en ?: $line->unit_name_ar)
        : ($line->unit_name_ar ?: $line->unit_name_en);
    $quantity = \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatQuantity($line->quantity);
    $price = \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($line->unit_price, $currency);
@endphp
<td class="td-primary py-2.5 px-4">
    <div class="font-bold text-text-primary">{{ $line->item_description }}</div>
    @if (filled($sku))
        <div class="merchant-line-sku text-xs text-text-muted">
            {{ __('inventory.sku') }} <bdi dir="ltr" class="font-mono tabular-nums">{{ $sku }}</bdi>
        </div>
    @endif
    <div class="lg:hidden text-sm text-text-secondary mt-0.5">
        <bdi dir="ltr" class="font-mono tabular-nums">{{ $quantity }}@if(filled($unit))&nbsp;<bdi class="font-sans">{{ $unit }}</bdi>@endif &times; {{ $price }}</bdi>
    </div>
</td>
<td class="td-secondary py-2.5 px-4 font-mono tabular-nums {{ $returned ? 'font-bold text-danger' : '' }}"
    data-label="{{ __($returned ? 'sales.returned_quantity' : 'sales.quantity') }}">
    <bdi dir="ltr">{{ $quantity }}@if(filled($unit))&nbsp;<bdi class="font-sans">{{ $unit }}</bdi>@endif</bdi>
</td>
<td class="td-secondary py-2.5 px-4 font-mono tabular-nums" data-label="{{ __('sales.unit_price') }}">
    <bdi dir="ltr">{{ $price }}</bdi>
</td>
