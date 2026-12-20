@php
    $prefix = $area.'-payment-'.$this->getId();
    $documentId = $area === 'sales' ? 'sales_invoice_id' : 'purchase_id';
    $documentNumber = $area === 'sales' ? 'invoice_number' : 'purchase_number';
@endphp

@error('allocations')
    <p id="{{ $prefix }}-allocations-error" role="alert" class="text-danger text-sm font-semibold">{{ $message }}</p>
@enderror

@if (! $simplePayment && $partyId && $money_account_id)
    <section class="space-y-2" aria-labelledby="{{ $prefix }}-apply">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="{{ $prefix }}-apply" class="text-base font-semibold text-text-primary">{{ __('payment_entry.apply') }}</h2>
            @if ($sourceAllocation !== null)
                <p class="text-sm text-text-secondary">{{ __('money.payment_both_amounts') }}</p>
            @elseif (collect($allocations)->contains('document_currency_code', $currency_code))
                <button type="button" wire:click="autoAllocate" :disabled="documentBusy || saving" wire:loading.attr="disabled"
                        class="min-h-11 lg:min-h-9.5 rounded-control border border-border-control px-3 text-sm font-semibold text-primary hover:bg-primary-50 focus-visible:ring-2 focus-visible:ring-primary">
                    {{ __($area.'.auto_allocate') }} <bdi dir="ltr">{{ $currency_code }}</bdi>
                </button>
            @endif
        </div>
        @forelse ($allocations as $idx => $alloc)
            @php
                $opening = ! empty($alloc['is_opening']);
                $key = $opening ? 'opening-'.$alloc['opening_trade_item_id'] : $documentId.'-'.$alloc[$documentId];
                $code = $alloc['document_currency_code'];
                $inputs = ['allocated_amount' => [__('money.document_amount'), $code]];
                if ($code !== $currency_code) {
                    $inputs['payment_currency_amount'] = [__('money.payment_consumed'), $currency_code];
                }
            @endphp
            <fieldset wire:key="allocation-{{ $key }}-{{ $currency_code }}" class="min-w-0 space-y-2 border-t border-border py-2">
                <legend class="sr-only">{{ $alloc[$documentNumber] }}</legend>
                <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                    <span class="min-w-0 wrap-anywhere">
                        @if ($opening) {{ __('accounting.opening_balance') }} @endif
                        <bdi dir="ltr" class="font-mono font-semibold">{{ $alloc[$documentNumber] }}</bdi>
                    </span>
                    <span @if ($fromDocument) x-cloak x-show="previewCurrent" @endif class="text-text-secondary wrap-anywhere">
                        {{ __('payment_entry.due') }}
                        @if (! $sourceOpen && (! $fromDocument || $alloc === $sourceAllocation))
                            {{ __('money.unavailable') }}
                        @else
                            <bdi dir="ltr" class="font-mono tabular-nums text-text-primary">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatMoneyInput($alloc['outstanding']) }} {{ $code }}</bdi>
                        @endif
                    </span>
                </div>
                <div class="grid items-end gap-2 sm:grid-cols-2">
                    @foreach ($inputs as $field => [$label, $unit])
                        @php
                            $id = $prefix.'-allocations-'.$idx.'-'.$field;
                            $model = 'allocations.'.$idx.'.'.$field;
                        @endphp
                        <div class="min-w-0">
                            <label for="{{ $id }}" class="mb-1 block text-sm font-semibold text-text-primary">{{ $label }} (<bdi dir="ltr">{{ $unit }}</bdi>)</label>
                            <input id="{{ $id }}" type="text" inputmode="decimal" dir="ltr"
                                   @if ($fromDocument)
                                       wire:model="{{ $model }}" wire:change="$refresh"
                                   @else
                                       wire:model.blur="{{ $model }}" wire:change="recalculateAllocations"
                                   @endif
                                   @error($model) aria-invalid="true" aria-describedby="{{ $id }}-error" @enderror
                                   class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums focus:border-primary focus:ring-1 focus:ring-primary"
                                   :disabled="documentBusy || saving" />
                            @error($model) <p id="{{ $id }}-error" role="alert" class="mt-1 text-sm text-danger">{{ $message }}</p> @enderror
                        </div>
                    @endforeach
                    @if ($code === $currency_code)
                        <button type="button" @click="run('payRemaining', [{{ $idx }}])" :disabled="saving || window.isDocumentBlocked($wire)" wire:loading.attr="disabled"
                                class="min-h-11 lg:min-h-9.5 justify-self-start rounded-control border border-border-control px-3 text-sm font-semibold text-primary hover:bg-primary-50 focus-visible:ring-2 focus-visible:ring-primary">
                            {{ __('refinement.pay_remaining') }}
                        </button>
                    @endif
                </div>
                @if ($previewValid && ($code !== $company->base_currency_code || $currency_code !== $company->base_currency_code) && isset($alloc['preview_fx']))
                    <p @if ($fromDocument) x-cloak x-show="previewCurrent" @endif class="text-sm text-text-secondary">{{ __('money.fx_preview') }}
                        <bdi dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($alloc['preview_fx'], $company->base_currency_code) }} {{ $company->base_currency_code }}</bdi>
                    </p>
                @endif
            </fieldset>
        @empty
            @unless ($errors->has('allocations'))
                <p class="text-sm text-text-secondary">{{ $area === 'sales' ? __('sales.no_open_invoices', ['currency' => $currency_code]) : __('purchasing.no_open_purchases') }}</p>
            @endunless
        @endforelse
        @if ($allocations && $previewValid && ! $errors->has('allocations.*'))
            <p @if ($fromDocument) x-cloak x-show="previewCurrent" @endif class="flex flex-wrap justify-between gap-1 border-t border-border pt-2 text-sm text-text-secondary" role="status">
                {{ $area === 'sales' ? __('sales.allocated_total') : __('purchasing.allocated') }}
                <bdi dir="ltr" class="font-mono font-semibold tabular-nums text-text-primary">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::formatMoneyInput($allocatedTotal) }} {{ $currency_code }}</bdi>
            </p>
        @endif
    </section>
@endif
