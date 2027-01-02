@if ($showQuickVendorModal)
    <x-dialog-shell
        :title="__('workflow.quick_vendor')"
        title-id="quick-vendor-modal-title"
        max-width="max-w-md"
        close-action="closeQuickVendorModal"
        save-target="saveQuickVendor">
        <div class="space-y-3">
            @include('livewire.partials.quick-party-name-fields', [
                'kind' => 'vendor',
                'nameAr' => $quick_vendor_name_ar,
                'nameEn' => $quick_vendor_name_en,
            ])
            <div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,11rem),1fr))] gap-3">
                <div>
                    <label for="quick-vendor-phone" class="block text-sm font-bold text-text-primary mb-1">{{ __('workflow.phone') }}</label>
                    <input id="quick-vendor-phone" type="tel" wire:model="quick_vendor_phone"
                           @error('quick_vendor_phone') aria-invalid="true" aria-describedby="quick-vendor-phone-error" @enderror
                           maxlength="64" dir="ltr" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control bg-canvas text-base lg:text-sm text-text-primary" :disabled="isSaving || (typeof documentBusy !== 'undefined' && documentBusy) || (typeof saving !== 'undefined' && saving)" />
                    @error('quick_vendor_phone') <span id="quick-vendor-phone-error" class="text-danger text-xs block mt-1" role="alert">{{ $message }}</span> @enderror
                </div>
                <div>
                    <label for="quick-vendor-code" class="block text-sm font-bold text-text-primary mb-1">{{ __('workflow.code') }}</label>
                    <input id="quick-vendor-code" type="text" wire:model="quick_vendor_code"
                           @error('quick_vendor_code') aria-invalid="true" aria-describedby="quick-vendor-code-error" @enderror
                           maxlength="64" dir="ltr" class="w-full min-h-11 lg:min-h-9.5 px-3 rounded-control bg-canvas text-base lg:text-sm text-text-primary" :disabled="isSaving || (typeof documentBusy !== 'undefined' && documentBusy) || (typeof saving !== 'undefined' && saving)" />
                    @error('quick_vendor_code') <span id="quick-vendor-code-error" class="text-danger text-xs block mt-1" role="alert">{{ $message }}</span> @enderror
                </div>
            </div>
        </div>

        <x-slot:footer>
            <button type="button" @click="dismiss()" class="min-h-11 lg:min-h-9.5 px-4 rounded-control border border-border-control text-sm font-semibold text-text-secondary hover:bg-surface-soft cursor-pointer" :disabled="isSaving" wire:loading.attr="disabled" wire:target="closeQuickVendorModal">{{ __('workflow.cancel') }}</button>
            <button type="button" wire:click="saveQuickVendor" wire:loading.attr="disabled" wire:target="saveQuickVendor" class="min-h-11 lg:min-h-9.5 px-5 rounded-control bg-primary text-white text-sm font-bold hover:bg-primary-hover cursor-pointer">
                <span wire:loading.remove wire:target="saveQuickVendor">{{ __('workflow.save_vendor') }}</span>
                <span wire:loading wire:target="saveQuickVendor">...</span>
            </button>
        </x-slot:footer>
    </x-dialog-shell>
@endif
