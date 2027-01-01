    <section aria-labelledby="settlement-review-heading" class="space-y-1 border-t border-border pt-2 wrap-anywhere">
        <h3 id="settlement-review-heading" class="text-base font-bold text-text-primary">{{ __('fin1.review') }}</h3>
        <dl class="grid gap-x-5 gap-y-1 text-sm sm:grid-cols-2">
            @foreach (['received_amount' => 'payment_currency', 'outstanding_invoice_amount' => 'invoice_currency', 'invoice_amount' => 'invoice_currency', 'unallocated_payment_amount' => 'payment_currency'] as $field => $currencyField)
                <div class="flex flex-wrap justify-between gap-x-3"><dt class="text-text-secondary">{{ __('fin1.'.$field) }}</dt><dd><bdi dir="ltr" class="font-semibold tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayDecisionMoney($review[$field]) }} {{ $review[$currencyField] }}</bdi></dd></div>
            @endforeach
            <div class="flex flex-wrap justify-between gap-x-3"><dt class="text-text-secondary">{{ __('fin1.payment_method') }}</dt><dd class="font-semibold">{{ __('fin1.'.$review['payment_method']) }}</dd></div>
            <div class="flex flex-wrap justify-between gap-x-3"><dt class="text-text-secondary">{{ __('fin1.money_account_id') }}</dt><dd class="font-semibold">{{ $review['payment_method'] === 'check' ? __('fin1.check_control') : (app()->getLocale() === 'ar' ? ($review['account_name_ar'] ?: $review['account_name_en']) : ($review['account_name_en'] ?: $review['account_name_ar'])) }}</dd></div>
            @foreach (['payment_date', 'exchange_rate', ...($review['payment_method'] === 'check' ? ['check_number', 'bank_name', 'drawer', 'due_date'] : [])] as $field)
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
