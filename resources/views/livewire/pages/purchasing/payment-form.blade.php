@php
    $sourceAllocation = $sourcePurchaseId !== null ? collect($allocations)->firstWhere('purchase_id', $sourcePurchaseId) : null;
    $simplePayment = $sourceAllocation !== null && ($sourceAllocation['document_currency_code'] ?? null) === $currency_code;
@endphp
<div data-entry-form class="{{ $isModal ? 'space-y-5' : 'max-w-4xl mx-auto space-y-6 pb-28 md:pb-6' }}" x-data="{
        saving: false, documentBusy: false, operationFailed: false,
        run(method, args = [], terminal = false) {
            if (this.saving || window.isDocumentBlocked($wire)) return;
            if (terminal &amp;&amp; [...this.$el.querySelectorAll('[role=dialog]')].some(el => el.getClientRects().length > 0)) return;
            if (terminal) this.saving = true;
            this.operationFailed = false;
            window.enqueueDocumentOperation($wire, method, args)
                .catch(() => { this.operationFailed = true; })
                .finally(() => { if (terminal) this.saving = false; });
        }
    }" :aria-busy="saving || documentBusy" @document-operation-state.window="if ($event.detail.id === $wire.$id) documentBusy = $event.detail.busy">
    <x-draft-operation-feedback />
    <p x-cloak x-show="operationFailed" role="alert" class="text-sm text-danger">{{ __('camera.network_error') }}</p>
    <x-form-attention />
    <!-- Header -->
    @if(! $isModal)
    <div class="flex items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-text-primary">
                {{ __('purchasing.new_vendor_payment') }}
            </h1>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($sourcePurchasePublicId && auth()->user()?->hasPermissionTo('purchasing.purchase.view'))
                <a href="{{ route('purchases.show', $sourcePurchasePublicId) }}"
                   class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary rounded-control border border-border-control bg-surface text-text-secondary hover:text-text-primary hover:bg-surface-soft text-sm font-semibold transition-colors">
                    <x-icon name="arrow-right" class="w-4 h-4 rtl:rotate-0 ltr:rotate-180 text-primary" />
                    <span>{{ __('release_b1_workflow.back_to_purchase') }}: {{ $sourcePurchaseNumber }}</span>
                </a>
            @endif
            <a href="{{ route('vendor-payments.index') }}"
               class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary rounded-control border border-border-control bg-surface text-text-secondary hover:text-text-primary hover:bg-surface-soft text-sm font-semibold transition-colors">
                {{ __('purchasing.cancel') }}
            </a>
        </div>
    </div>
    @endif

    <!-- Main Form -->
    <form @unless($isModal) data-entry-start="{{ $vendor_id ? 'amount' : 'party' }}" @endunless
          novalidate @submit.prevent="run('save', [], true)" class="{{ $isModal ? 'space-y-5' : 'bg-surface rounded-card border border-border shadow-xs p-4 sm:p-6 space-y-6' }}">

        @include('livewire.partials.payment-entry-fields', [
            'area' => 'purchasing',
            'partyType' => 'vendor',
            'partyContext' => 'payment',
            'partyId' => $vendor_id,
            'parties' => $vendors,
            'fromDocument' => $sourcePurchaseId !== null,
            'amountMinimum' => $paymentAmountMinimum,
            'dateLabel' => __('purchasing.payment_date'),
        ])

        @if ($sourceAllocation !== null)
            <x-payment-source-summary :allocation="$sourceAllocation" :number="$sourcePurchaseNumber"
                                      :currency="$sourceAllocation['document_currency_code'] ?? $currency_code"
                                      :unallocated="$unallocatedAmount" :payment-currency="$currency_code" />
        @endif
        @if (! $simplePayment)
        <!-- Purchase Allocations Section -->
        <div>
            <div class="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-border">
                <h2 class="text-sm font-bold text-text-primary">
                    {{ __('purchasing.open_purchases') }} (<bdi dir="ltr">{{ $currency_code }}</bdi>)
                </h2>
                @if ($sourceAllocation !== null)
                    <p class="text-sm text-text-secondary">{{ __('money.payment_both_amounts') }}</p>
                @elseif (! empty($allocations))
                    <button type="button"
                            wire:click="autoAllocate"
                            class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary rounded-control bg-surface-soft hover:bg-primary-50 border border-border-control text-text-secondary hover:text-primary text-sm font-semibold transition-colors cursor-pointer" wire:loading.attr="disabled" :disabled="documentBusy || saving">
                        {{ __('purchasing.auto_allocate') }}
                    </button>
                @endif
            </div>

            @error('allocations') <span id="purchasing-payment-{{ $this->getId() }}-allocations-error" role="alert" class="text-danger text-xs font-bold mt-2 block">{{ $message }}</span> @enderror

            @if (empty($allocations))
                <div class="py-8 text-center text-text-muted text-xs">
                    {{ $vendor_id ? __('purchasing.no_open_purchases') : __('purchasing.select_vendor') }}
                </div>
            @else
                <div class="space-y-3 mt-4">
                    @foreach ($allocations as $idx => $alloc)
                    <section class="rounded-control border border-border p-3 space-y-2" wire:key="allocation-{{ !empty($alloc['is_opening']) ? 'opening-'.$alloc['opening_trade_item_id'] : 'po-'.$alloc['purchase_id'] }}">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2">
                                <span dir="ltr" class="font-mono text-sm">{{ $alloc['purchase_number'] }}</span>
                                @if(!empty($alloc['is_opening']))
                                    <span class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-warning-bg text-warning">
                                        {{ __('accounting.opening_balance') }}
                                    </span>
                                @endif
                            </div>
                            <span dir="ltr" class="font-mono tabular-nums text-sm">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($alloc['outstanding']) }} {{ $alloc['document_currency_code'] }}</span>
                        </div>
                        <div class="grid sm:grid-cols-2 gap-3">
                            <div>
                                <label for="purchasing-payment-{{ $this->getId() }}-allocations-{{ $idx }}-allocated_amount" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('money.document_amount') }} (<bdi dir="ltr">{{ $alloc['document_currency_code'] }}</bdi>)</label>
                                <input id="purchasing-payment-{{ $this->getId() }}-allocations-{{ $idx }}-allocated_amount"
                                       type="text"
                                       inputmode="decimal"
                                       wire:model.blur="allocations.{{ $idx }}.allocated_amount"
                                       wire:change="recalculateAllocations"
                                       @error('allocations.'.$idx.'.allocated_amount') aria-invalid="true" aria-describedby="purchasing-payment-{{ $this->getId() }}-allocations-{{ $idx }}-allocated_amount-error" @enderror
                                       dir="ltr"
                                       class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums"
                                       :disabled="documentBusy || saving"/>
                                @error('allocations.'.$idx.'.allocated_amount') <p id="purchasing-payment-{{ $this->getId() }}-allocations-{{ $idx }}-allocated_amount-error" role="alert" class="text-danger text-xs mt-1">{{ $message }}</p> @enderror
                            </div>
                            @if($alloc['document_currency_code'] !== $currency_code)
                            <div>
                                <label for="purchasing-payment-{{ $this->getId() }}-allocations-{{ $idx }}-payment_currency_amount" class="block text-sm font-semibold text-text-primary mb-1.5">{{ __('money.payment_consumed') }} (<bdi dir="ltr">{{ $currency_code }}</bdi>)</label>
                                <input id="purchasing-payment-{{ $this->getId() }}-allocations-{{ $idx }}-payment_currency_amount"
                                       type="text"
                                       inputmode="decimal"
                                       wire:model.blur="allocations.{{ $idx }}.payment_currency_amount"
                                       wire:change="recalculateAllocations"
                                       @error('allocations.'.$idx.'.payment_currency_amount') aria-invalid="true" aria-describedby="purchasing-payment-{{ $this->getId() }}-allocations-{{ $idx }}-payment_currency_amount-error" @enderror
                                       dir="ltr"
                                       class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm font-mono tabular-nums"
                                       :disabled="documentBusy || saving"/>
                                @error('allocations.'.$idx.'.payment_currency_amount') <p id="purchasing-payment-{{ $this->getId() }}-allocations-{{ $idx }}-payment_currency_amount-error" role="alert" class="text-danger text-xs mt-1">{{ $message }}</p> @enderror
                            </div>
                            @endif
                        </div>
                        @if ($alloc['document_currency_code'] === $currency_code)
                            <button type="button" @click="run('payRemaining', [{{ $idx }}])" :disabled="saving || window.isDocumentBlocked($wire)" wire:loading.attr="disabled" class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center rounded-control border border-primary px-3 text-sm font-semibold text-primary hover:bg-primary-50 disabled:opacity-50 cursor-pointer">{{ __('refinement.pay_remaining') }}</button>
                        @endif
                        <p class="text-xs text-text-muted">{{ __('money.fx_preview') }}: <span dir="ltr" class="font-mono tabular-nums">{{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($alloc['preview_fx'] ?? null, $company->base_currency_code) }} {{ $company->base_currency_code }}</span></p>
                    </section>
                    @endforeach
                </div>
            @endif

            <!-- Allocation Summary -->
            <div class="mt-4 p-4 rounded-control bg-surface-soft border border-border flex flex-col sm:flex-row items-center justify-between gap-4 text-xs">
                <div>
                    <span class="text-text-muted">{{ __('purchasing.allocated') }}:</span>
                    <span class="font-mono tabular-nums font-bold text-primary mx-1" dir="ltr">
                        {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($allocatedTotal, $currency_code) }} {{ $currency_code }}
                    </span>
                </div>
                <div>
                    <span class="text-text-muted">{{ __('purchasing.unallocated_advance') }}:</span>
                    <span class="font-mono tabular-nums font-bold mx-1 {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::isPositive($unallocatedAmount) ? 'text-info' : 'text-text-primary' }}" dir="ltr">
                        {{ \App\Domain\Sales\Formatters\SalesMoneyFormatter::displayMoney($unallocatedAmount, $currency_code) }} {{ $currency_code }}
                    </span>
                </div>
            </div>
        </div>

        @endif

        @php
            $hasOptionalErrors = $errors->hasAny(['reference_number', 'notes']);
            $optionalDetailsOpen = $hasOptionalErrors
                || trim((string) ($reference_number ?? '')) !== ''
                || trim((string) ($notes ?? '')) !== '';
        @endphp
        <details id="purchasing-payment-{{ $this->getId() }}-optional-details"
                 class="entry-options"
                 data-entry-disclosure
                 data-auto-open="{{ $optionalDetailsOpen ? '1' : '0' }}"
                 @if ($optionalDetailsOpen) open @endif>
            <summary>{{ __('workflow.more_options') }}</summary>
            <div class="grid grid-cols-1 gap-4 pt-3">
                <div>
                    <label for="purchasing-payment-{{ $this->getId() }}-reference_number" class="block text-sm font-semibold text-text-primary mb-1.5">
                        {{ __('purchasing.vendor_invoice_number') }} / {{ __('purchasing.payment_number') }}
                    </label>
                    <input id="purchasing-payment-{{ $this->getId() }}-reference_number"
                           type="text"
                           wire:model="reference_number"
                           @error('reference_number') aria-invalid="true" aria-describedby="purchasing-payment-{{ $this->getId() }}-reference_number-error" @enderror
                           class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary outline-hidden"
                           :disabled="documentBusy || saving"/>
                    @error('reference_number') <span id="purchasing-payment-{{ $this->getId() }}-reference_number-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
                </div>
                <div>
                    <label for="purchasing-payment-{{ $this->getId() }}-notes" class="block text-sm font-semibold text-text-primary mb-1.5">
                        {{ __('purchasing.notes') }}
                    </label>
                    <textarea id="purchasing-payment-{{ $this->getId() }}-notes"
                              wire:model="notes"
                              rows="2"
                              @error('notes') aria-invalid="true" aria-describedby="purchasing-payment-{{ $this->getId() }}-notes-error" @enderror
                              class="w-full p-2.5 rounded-control border border-border-control bg-canvas text-base lg:text-sm text-text-primary focus:border-primary focus:ring-1 focus:ring-primary outline-hidden"
                              :disabled="documentBusy || saving"></textarea>
                    @error('notes') <span id="purchasing-payment-{{ $this->getId() }}-notes-error" role="alert" class="text-danger text-xs mt-1 block">{{ $message }}</span> @enderror
                </div>
            </div>
        </details>

        <!-- Buttons -->
        <p wire:loading role="status" class="text-sm font-semibold text-primary">{{ __('refinement.working') }}</p>
            <div @if(! $isModal) data-mobile-actions @endif class="{{ $isModal ? 'flex flex-wrap items-center justify-end gap-3 pt-3 border-t border-border bg-surface' : 'mobile-form-actions sticky z-20 flex flex-wrap items-center justify-end gap-3 border-t border-border bg-surface p-3 shadow-sm md:static md:shadow-none' }}">
            @if ($isModal)
                <button type="button" @click="$dispatch('dialog-close')" class="min-h-11 lg:min-h-9.5 rounded-control border border-border-control px-4 text-sm font-semibold text-text-secondary hover:bg-surface-soft transition-colors cursor-pointer">{{ __('workflow.close') }}</button>
            @else
            <a href="{{ route('vendor-payments.index') }}"
               class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary px-4 rounded-control border border-border-control text-sm font-semibold text-text-secondary hover:bg-surface-soft transition-colors">
                {{ __('purchasing.cancel') }}
            </a>
            @endif
            <button type="submit" :disabled="saving || window.isDocumentBlocked($wire)"
                    class="min-h-11 lg:min-h-9.5 inline-flex items-center justify-center gap-2 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary px-5 rounded-control bg-primary text-white text-sm font-bold hover:bg-primary-hover transition-colors shadow-sm cursor-pointer" wire:loading.attr="disabled" wire:target="save">
                {{ __('purchasing.post_payment') }}
            </button>
        </div>
    </form>
</div>
