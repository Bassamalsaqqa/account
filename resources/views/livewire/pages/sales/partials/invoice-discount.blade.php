@if($canChangeDiscount && $discount_scope === 'document')
    <div class="min-w-0">
        @if (! $showDiscountControl)
            <button type="button" wire:click="toggleDiscountControl" :disabled="documentBusy || saving" aria-expanded="false" class="inline-flex items-center gap-1 text-sm font-semibold text-primary hover:underline cursor-pointer min-h-[44px] min-w-[44px] py-2">
                + {{ __('sales.add_discount') }}
            </button>
        @else
            <div id="sales-document-discount-container" class="space-y-2">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="text-xs font-bold text-text-primary">{{ __('sales.document_discount') }}</span>
                    <button type="button" wire:click="toggleDiscountControl" :disabled="documentBusy || saving" @click="edited = true" aria-expanded="true" aria-controls="sales-document-discount-container" class="text-xs text-danger hover:underline cursor-pointer min-h-[44px] min-w-[44px] inline-flex items-center justify-center p-2">
                        ✕ {{ __('sales.remove_discount') }}
                    </button>
                </div>
                <div class="grid @if($discount_type !== 'none') grid-cols-2 @else grid-cols-1 @endif gap-2">
                    <div>
                        <label for="sales-discount-type" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('sales.discount') }}</label>
                        <select id="sales-discount-type" wire:model.live="discount_type" wire:change="recalculate" class="w-full min-h-11 lg:min-h-9.5 px-2.5 border border-border-control bg-canvas rounded-control text-base lg:text-sm" :disabled="documentBusy || saving">
                            <option value="none">{{ __('sales.discount_none') }}</option>
                            <option value="percent">{{ __('sales.discount_percent') }}</option>
                            <option value="fixed">{{ __('sales.discount_fixed') }}</option>
                        </select>
                    </div>
                    @if ($discount_type !== 'none')
                        <div>
                            <label for="sales-discount-value" class="block text-xs font-semibold text-text-secondary mb-1">{{ __('sales.discount_value') }}</label>
                            <input id="sales-discount-value" @error('discount_value') aria-invalid="true" aria-describedby="sales-discount-value-error" @enderror type="text" inputmode="decimal" dir="ltr" wire:model="discount_value" wire:change="recalculate" class="w-full min-h-11 lg:min-h-9.5 px-2.5 border border-border-control bg-canvas rounded-control text-base lg:text-sm font-mono tabular-nums" placeholder="0.00" :disabled="documentBusy || saving" />
                        </div>
                    @endif
                </div>
                @error('discount_value')
                    <span x-init="$nextTick(() => document.getElementById('sales-discount-value')?.focus())"></span>
                    <span id="sales-discount-value-error" role="alert" class="text-danger text-xs block mt-1">{{ $message }}</span>
                @enderror
            </div>
        @endif
    </div>
@endif
