    <section aria-labelledby="settlement-review-heading" class="space-y-1 border-t border-border pt-2 wrap-anywhere">
        <h3 id="settlement-review-heading" class="text-base font-bold text-text-primary">{{ __('fin1.review') }}</h3>
        <dl class="grid gap-x-5 gap-y-1 text-sm sm:grid-cols-2">
            @php
                $sameCurrency = $review['invoice_currency'] === $review['payment_currency'];
                $showRate = !$sameCurrency || ($baseCurrency ?? null) !== $review['payment_currency']
                    || !preg_match('/^1(?:\.0+)?$/D', $review['exchange_rate'] ?? '');
                $hasCredit = \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($review['unallocated_payment_amount']);
                $amounts = ['received_amount' => [$tendered ?? $review['received_amount'], $review['payment_currency']]];
                if (!$sameCurrency && isset($review['payment_currency_amount'])) {
                    $amounts['payment_currency_amount'] = [$review['payment_currency_amount'], $review['payment_currency']];
                }
                if (!$sameCurrency || $hasCredit || isset($change)) {
                    $amounts['invoice_amount'] = [$review['invoice_amount'], $review['invoice_currency']];
                }
                if (isset($change)) {
                    $amounts['return_change'] = [$change, $review['payment_currency']];
                } elseif ($hasCredit) {
                    $amounts['customer_credit'] = [$review['unallocated_payment_amount'], $review['payment_currency']];
                }
                if ((!isset($change) && !$hasCredit) || \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($review['outstanding_invoice_amount'])) {
                    $amounts['outstanding_invoice_amount'] = [$review['outstanding_invoice_amount'], $review['invoice_currency']];
                }
            @endphp
            @foreach ($amounts as $field => [$amount, $code])
                <div data-sale-outcome="{{ $field }}" @class(['flex flex-wrap justify-between gap-x-3', 'rounded-control bg-primary-50 p-2 text-base font-bold text-text-primary sm:col-span-2' => in_array($field, ['outstanding_invoice_amount', 'return_change', 'customer_credit'], true)])>
                    <dt>{{ __('fin1.'.$field) }}</dt>
                    <dd><bdi dir="ltr" class="font-semibold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($amount) }} {{ $code }}</bdi></dd>
                </div>
            @endforeach
            <div class="flex flex-wrap justify-between gap-x-3"><dt class="text-text-secondary">{{ __('fin1.payment_method') }}</dt><dd class="font-semibold">{{ __('fin1.'.$review['payment_method']) }}</dd></div>
            <div class="flex flex-wrap justify-between gap-x-3"><dt class="text-text-secondary">{{ __('fin1.money_account_id') }}</dt><dd class="font-semibold">{{ $review['payment_method'] === 'check' ? __('fin1.check_control') : (app()->getLocale() === 'ar' ? ($review['account_name_ar'] ?: $review['account_name_en']) : ($review['account_name_en'] ?: $review['account_name_ar'])) }}</dd></div>
            @foreach (['payment_date', ...($showRate ? ['exchange_rate'] : []), ...($review['payment_method'] === 'check' ? ['check_number', 'bank_name', 'drawer', 'due_date'] : [])] as $field)
                <div class="flex flex-wrap justify-between gap-x-3"><dt class="text-text-secondary">{{ __('fin1.'.$field) }}</dt><dd class="font-semibold"><bdi dir="{{ in_array($field, ['bank_name', 'drawer'], true) ? 'auto' : 'ltr' }}">{{ $review[$field] ?? '—' }}</bdi></dd></div>
            @endforeach
        </dl>
        <p class="text-sm text-text-secondary">
            {{ __('fin1.atomic_help') }}
            @if ($review['payment_method'] === 'check')
                {{ __('fin1.check_receipt_help') }}
            @endif
        </p>
    </section>
