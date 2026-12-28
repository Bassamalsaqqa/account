<x-dialog-shell :title="__('catalogs.new_link_title')" title-id="catalog-new-link-title" max-width="max-w-lg"
                wire:key="catalog-new-link" close-action="closeNewLink" save-target="issueNewLink">
    <x-form-attention />
    <div x-ref="firstInput" tabindex="-1" class="rounded-control border border-danger/30 bg-danger-bg p-3 text-sm text-danger">
        <strong>{{ __('catalogs.terminal_warning_title') }}</strong>
        <p>{{ __('catalog_workflow.replace') }}</p>
    </div>
    @include('livewire.pages.catalogs.access-fields', ['prefix' => 'newLink', 'group' => 'new-link'])
    <div class="flex flex-wrap justify-end gap-2">
        <x-secondary-button wire:click="closeNewLink" wire:loading.attr="disabled">{{ __('catalogs.cancel') }}</x-secondary-button>
        <x-danger-button type="button" class="whitespace-normal!" wire:click="issueNewLink" wire:loading.attr="disabled">
            <span wire:loading.remove wire:target="issueNewLink">{{ __('catalogs.new_link_confirm') }}</span>
            <span wire:loading wire:target="issueNewLink">{{ __('catalogs.saving') }}</span>
        </x-danger-button>
    </div>
</x-dialog-shell>
