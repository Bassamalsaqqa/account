@php
    $moneyFields = ['amount', 'net_payable', 'from_amount', 'to_amount', 'allocated_amount', 'payment_currency_amount', 'allocated_base'];
@endphp
<div class="divide-y divide-border border-y border-border">
    @foreach($rows as $row)
        @php
            // Only the server-authorized linked rows supply document numbers.
            $fields = array_filter($row, fn ($key) => $key !== 'record' && !str_ends_with($key, '_id'), ARRAY_FILTER_USE_KEY);
        @endphp
        @continue(!$fields)
        <dl class="flex flex-wrap gap-x-5 gap-y-2 py-2 text-sm">
            @foreach($fields as $field => $value)
                @php
                    $label = match ($field) {
                        'account' => $row['record'],
                        'amount' => ($row['record'] ?? null) === __('standalone.credit')
                            ? $row['record'] : __('standalone.fields.amount'),
                        'is_reversed' => __('standalone.fields.status'),
                        'payment_number' => match ($kind) {
                            'customer' => __('standalone.receipt'),
                            'salary', 'salary_payment' => __('payroll.salary_payment'),
                            default => __('standalone.fields.payment_number'),
                        },
                        default => __('standalone.fields.'.$field),
                    };
                    $display = match ($field) {
                        'status' => __('standalone.status.'.$value),
                        default => in_array($field, $moneyFields, true)
                            ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($value)
                            : $value,
                    };
                @endphp
                <div class="min-w-0 grow basis-28 wrap-anywhere">
                    <dt class="text-text-secondary">{{ $label }}</dt>
                    <dd class="font-semibold text-text-primary">
                        <bdi dir="{{ in_array($field, ['account', 'status', 'is_reversed'], true) ? 'auto' : 'ltr' }}" class="tabular-nums">{{ $display }}</bdi>
                    </dd>
                </div>
            @endforeach
        </dl>
    @endforeach
</div>
