@if ($discount_scope === 'document')
    <div>
        <button type="button" wire:click="toggleDiscountControl" wire:loading.attr="disabled" wire:target="toggleDiscountControl"
                aria-expanded="{{ $showDiscountControl ? 'true' : 'false' }}" aria-controls="quote-document-discount-container"
                @if ($showDiscountControl) @click="edited = true" @endif :disabled="documentBusy || saving"
                class="touch-action text-sm font-semibold hover:underline focus-visible:ring-2 focus-visible:ring-primary {{ $showDiscountControl ? 'text-danger' : 'text-primary' }}">
            {{ $showDiscountControl ? __('sales.remove_discount') : '+ '.__('sales.add_discount') }}
        </button>
        <div id="quote-document-discount-container" class="grid grid-cols-2 gap-2">
            @if ($showDiscountControl)
                <div @class(['col-span-full' => $discount_type === 'none'])>
                    <label for="quote-discount-type" class="block text-sm font-semibold mb-1">{{ __('sales.document_discount') }}</label>
                    <select id="quote-discount-type" wire:model.live="discount_type" wire:change="recalculate" :disabled="documentBusy || saving"
                            class="w-full min-h-11 lg:min-h-9.5 px-2.5 border border-border-control bg-canvas rounded-control text-base lg:text-sm">
                        <option value="none">{{ __('sales.discount_none') }}</option>
                        <option value="percent">{{ __('sales.discount_percent') }}</option>
                        <option value="fixed">{{ __('sales.discount_fixed') }}</option>
                    </select>
                </div>
                @if ($discount_type !== 'none')
                    <div>
                        <label for="quote-discount-value" class="block text-sm font-semibold mb-1">{{ __('sales.discount_value') }}</label>
                        <input id="quote-discount-value" type="text" inputmode="decimal" dir="ltr" wire:model="discount_value" wire:change="recalculate"
                               @error('discount_value') aria-invalid="true" aria-describedby="quote-discount-value-error" @enderror
                               class="w-full min-h-11 lg:min-h-9.5 px-2.5 border border-border-control bg-canvas rounded-control text-base lg:text-sm font-mono tabular-nums" placeholder="0.00" :disabled="documentBusy || saving" />
                    </div>
                @endif
                @error('discount_value') <span id="quote-discount-value-error" role="alert" class="col-span-full text-danger text-sm">{{ $message }}</span> @enderror
            @endif
        </div>
    </div>
@endif
