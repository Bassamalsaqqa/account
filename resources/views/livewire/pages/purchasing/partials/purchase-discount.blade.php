@if ($discount_scope === 'document')
    <div class="flex flex-wrap items-center justify-between gap-x-2">
        <span class="font-semibold">{{ __('purchasing.document_discount') }}</span>
        <button type="button" data-purchase-discount wire:click="toggleDiscountControl"
                aria-expanded="{{ $showDiscountControl ? 'true' : 'false' }}" aria-controls="purchase-document-discount-container"
                :disabled="documentBusy || saving" wire:loading.attr="disabled" wire:target="toggleDiscountControl"
                @class(['min-h-11 lg:min-h-9.5 px-2 rounded-control font-semibold hover:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary',
                    'text-primary' => $showDiscountControl, 'border border-border-control text-primary' => ! $showDiscountControl])>
            {{ $showDiscountControl ? __('purchasing.remove_discount') : '+ '.__('purchasing.add_discount') }}
        </button>
    </div>
    <div id="purchase-document-discount-container" @if (! $showDiscountControl) hidden @endif>
        @if ($showDiscountControl)
            <div class="grid @if($discount_type !== 'none') min-[360px]:grid-cols-2 @else grid-cols-1 @endif gap-2">
                <div>
                    <label for="purchase-discount-type" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('purchasing.discount') }}</label>
                    <select id="purchase-discount-type" wire:model.live="discount_type" data-purchase-preview-change class="w-full min-h-11 lg:min-h-9.5 px-2.5 bg-surface rounded-control text-base lg:text-sm" :disabled="documentBusy || saving">
                        <option value="none">{{ __('purchasing.discount_none') }}</option>
                        <option value="percent">{{ __('purchasing.discount_percent') }}</option>
                        <option value="fixed">{{ __('purchasing.discount_fixed') }}</option>
                    </select>
                </div>
                @if ($discount_type !== 'none')
                    <div>
                        <label for="purchase-discount-value" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('purchasing.discount_value') }} <bdi dir="ltr">({{ $discount_type === 'percent' ? '%' : $currency_code }})</bdi></label>
                        <input id="purchase-discount-value" @error('discount_value') aria-invalid="true" aria-describedby="purchase-discount-value-error" @enderror type="text" inputmode="decimal" dir="ltr" wire:model="discount_value" data-purchase-preview-input class="w-full min-h-11 lg:min-h-9.5 px-2.5 bg-surface rounded-control text-base lg:text-sm font-mono tabular-nums" placeholder="0.00" :disabled="documentBusy || saving" />
                    </div>
                @endif
            </div>
            @error('discount_value')
                @if ($focusFormErrors)
                    <span x-init="$nextTick(() => document.getElementById('purchase-discount-value')?.focus())"></span>
                @endif
                <span id="purchase-discount-value-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span>
            @enderror
        @endif
    </div>
@endif
