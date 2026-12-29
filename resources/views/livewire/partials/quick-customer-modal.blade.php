@if ($showQuickCustomerModal)
    <x-dialog-shell
        :title="__('workflow.quick_customer')"
        title-id="quick-customer-modal-title"
        max-width="max-w-md"
        close-action="closeQuickCustomerModal"
        save-target="saveQuickCustomer">
        <div class="space-y-3">
            @include('livewire.partials.quick-party-name-fields', [
                'kind' => 'customer',
                'nameAr' => $quick_customer_name_ar,
                'nameEn' => $quick_customer_name_en,
            ])
            <div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,11rem),1fr))] gap-3">
                <div>
                    <label for="quick-customer-phone" class="block text-sm font-bold text-text-primary mb-1">{{ __('workflow.phone') }}</label>
                    <input id="quick-customer-phone" type="tel" wire:model="quick_customer_phone"
                           @error('quick_customer_phone') aria-invalid="true" aria-describedby="quick-customer-phone-error" @enderror
                           maxlength="64" dir="ltr" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control bg-canvas text-base lg:text-sm text-text-primary" :disabled="isSaving || (typeof documentBusy !== 'undefined' && documentBusy) || (typeof saving !== 'undefined' && saving)" />
                    @error('quick_customer_phone') <span id="quick-customer-phone-error" class="text-danger text-xs block mt-1" role="alert">{{ $message }}</span> @enderror
                </div>
                <div>
                    <label for="quick-customer-code" class="block text-sm font-bold text-text-primary mb-1">{{ __('workflow.code') }}</label>
                    <input id="quick-customer-code" type="text" wire:model="quick_customer_code"
                           @error('quick_customer_code') aria-invalid="true" aria-describedby="quick-customer-code-error" @enderror
                           maxlength="64" dir="ltr" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control bg-canvas text-base lg:text-sm text-text-primary" :disabled="isSaving || (typeof documentBusy !== 'undefined' && documentBusy) || (typeof saving !== 'undefined' && saving)" />
                    @error('quick_customer_code') <span id="quick-customer-code-error" class="text-danger text-xs block mt-1" role="alert">{{ $message }}</span> @enderror
                </div>
            </div>
        </div>

        <x-slot:footer>
            <button type="button" @click="dismiss()" class="min-h-11 lg:min-h-9.5 px-4 rounded-control border border-border-control text-sm font-semibold text-text-secondary hover:bg-surface-soft cursor-pointer" :disabled="isSaving" wire:loading.attr="disabled" wire:target="closeQuickCustomerModal">{{ __('workflow.cancel') }}</button>
            <button type="button" wire:click="saveQuickCustomer" wire:loading.attr="disabled" wire:target="saveQuickCustomer" class="min-h-11 lg:min-h-9.5 px-5 rounded-control bg-primary text-white text-sm font-bold hover:bg-primary-hover cursor-pointer">
                <span wire:loading.remove wire:target="saveQuickCustomer">{{ __('workflow.save_customer') }}</span>
                <span wire:loading wire:target="saveQuickCustomer">...</span>
            </button>
        </x-slot:footer>
    </x-dialog-shell>
@endif
