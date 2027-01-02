@php
    // Payroll posting requires the source and all allocations to use one currency.
    $payrollCurrency = in_array($kind, ['advance', 'salary', 'salary_payment'], true) ? ($rows[0]['currency_code'] ?? null) : null;
    $moneyFields = ['amount', 'net_payable', 'allocated_amount', 'payment_currency_amount', 'allocated_base'];
@endphp
<div class="divide-y divide-border border-y border-border">
    @foreach($rows as $row)
        @php
            // Only the server-authorized linked rows supply document numbers.
            $fields = array_filter($row, fn ($key) => $key !== 'record' && !str_ends_with($key, '_id'), ARRAY_FILTER_USE_KEY);
            // Pair the reviewed transaction with its inverse. Linked rows and unused credit are separate.
            if ($loop->first) {
                $movements = match ($kind) {
                    'transfer' => [
                        'from_amount' => ['from_currency_code', 'original_sent', 'from_amount'],
                        'to_amount' => ['to_currency_code', 'original_received', 'to_amount'],
                    ],
                    'salary' => ['net_payable' => ['currency_code', 'original_net_salary', 'salary_decrease']],
                    'customer' => ['amount' => ['currency_code', 'original_amount', 'account_decrease']],
                    'vendor', 'expense', 'advance', 'salary_payment' => ['amount' => ['currency_code', 'original_amount', 'account_increase']],
                };
                if ($kind === 'vendor') {
                    // The payment total applied across documents is in the payment's currency.
                    $movements['allocated_amount'] = ['currency_code', 'applied_payment', null];
                }
                foreach ($movements as $field => [$currency, $original, $change]) {
                    if (!isset($row[$field], $row[$currency])) {
                        continue;
                    }
                    $amount = \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($row[$field]).' '.$row[$currency];
                    unset($fields[$field], $fields[$currency]);
                    $fields[$original] = $amount;
                    if ($change !== null && !$blocked && !isset($row['reversed_at'])) {
                        $fields[$change] = $amount;
                    }
                }
            }
        @endphp
        @continue(!$fields)
        <dl @class([
            'gap-x-5 gap-y-2 py-2 text-sm',
            'grid grid-cols-2' => $loop->first,
            'md:grid-cols-3 md:grid-rows-2 md:grid-flow-col' => $loop->first && $kind === 'transfer' && count($fields) === 6,
            'md:grid-cols-4' => $loop->first && !in_array($kind, ['vendor', 'transfer'], true),
            'md:grid-cols-5' => $loop->first && $kind === 'vendor',
            'flex flex-wrap' => !$loop->first,
        ])>
            @foreach($fields as $field => $value)
                @php
                    $label = match ($field) {
                        'allocated_amount' => __($payrollCurrency ? 'standalone.fields.payroll_applied' : 'standalone.fields.allocated_amount'),
                        'account' => $row['record'],
                        'opening_reference' => __('accounting.opening_balance'),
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
                        'status', 'allocation_status' => __('standalone.status.'.$value),
                        default => in_array($field, $moneyFields, true)
                            ? \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($value)
                            : $value,
                    };
                    if ($field === 'allocated_amount' && $payrollCurrency) {
                        $display .= ' '.$payrollCurrency;
                    }
                @endphp
                <div class="min-w-0 grow basis-28 wrap-anywhere">
                    <dt class="text-text-secondary">{{ $label }}</dt>
                    <dd class="font-semibold text-text-primary">
                        <bdi dir="{{ in_array($field, ['account', 'status', 'allocation_status', 'is_reversed'], true) ? 'auto' : 'ltr' }}" class="tabular-nums">{{ $display }}</bdi>
                    </dd>
                </div>
            @endforeach
        </dl>
    @endforeach
</div>
