@foreach ([$discountKey ?? 'discount' => $discount, 'tax' => $tax] as $adjustment => $amount)
    @if (\App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($amount))
        <br><span>{{ __('documents.'.$adjustment) }} <span dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($amount) }}</span></span>
    @endif
@endforeach
