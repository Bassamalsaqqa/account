@if ($preReturnTotal !== null)
    <section class="space-y-2 rounded-card border border-border bg-surface p-4" data-testid="return-totals-summary">
        @if ($returnCalculationError && !$errors->any())
            <p role="alert" class="text-sm font-semibold text-danger" data-testid="return-totals-error">{{ $returnCalculationError }}</p>
        @endif
        <dl class="grid gap-3 text-sm sm:grid-cols-3">
            @foreach (['before' => $preReturnTotal, 'total' => $returnTotal, 'after' => $postReturnTotal] as $key => $amount)
                <div class="min-w-0">
                    <dt class="text-text-secondary">{{ __('return_workflow.'.$key) }}</dt>
                    <dd @class(['wrap-anywhere font-bold tabular-nums', 'text-2xl' => $key === 'total', 'text-base' => $key !== 'total'])>
                        @if ($amount === null)
                            —
                        @else
                            <bdi dir="ltr">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($amount, $currencyCode) }} {{ $currencyCode }}</bdi>
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
        <div class="flex flex-wrap gap-x-4 gap-y-1 text-sm text-text-secondary">
            @foreach (['sales.discount' => $returnDiscount, 'sales.tax' => $returnTax] as $label => $amount)
                @if (\App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($amount))
                    <span>{{ __($label) }} <bdi dir="ltr" class="tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($amount, $currencyCode) }} {{ $currencyCode }}</bdi></span>
                @endif
            @endforeach
            <p>{{ __('return_workflow.value_basis') }}</p>
        </div>
    </section>
@endif
<p wire:loading role="status" class="text-sm font-semibold text-primary">{{ __('refinement.working') }}</p>
<div data-mobile-actions class="mobile-form-actions sticky z-20 flex flex-wrap items-center justify-end gap-2 border-t border-border bg-surface p-3 shadow-sm md:static md:shadow-none">
    <button type="button"
            @if ($sales) @click="run('save', [false], true)" @else @click="run('saveDraft', [], true)" @endif
            :disabled="saving || window.isDocumentBlocked($wire)" wire:loading.attr="disabled"
            class="inline-flex min-h-11 cursor-pointer items-center justify-center rounded-control border px-4 text-sm font-bold disabled:opacity-50 lg:min-h-9.5 {{ $mayConfirm ? 'border-border-control text-primary hover:bg-surface-soft' : 'border-primary bg-primary text-white hover:bg-primary-hover' }}">
        {{ __($sales ? 'sales.save_draft' : 'purchasing.save_draft') }}
    </button>
    @if ($mayConfirm)
        <button type="button" data-mobile-confirm
                @if ($sales) @click="run('save', [true], true)" @else @click="run('saveAndConfirm', [], true)" @endif
                :disabled="saving || window.isDocumentBlocked($wire)" wire:loading.attr="disabled"
                class="inline-flex min-h-11 cursor-pointer items-center justify-center rounded-control bg-primary px-4 text-sm font-bold text-white hover:bg-primary-hover disabled:opacity-50 lg:min-h-9.5">
            {{ __('return_workflow.confirm') }}
        </button>
    @endif
</div>
