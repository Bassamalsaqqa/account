<div class="flex items-center gap-3">
    <a href="{{ $backUrl }}" aria-label="{{ $backLabel }}"
       class="min-h-11 min-w-11 shrink-0 lg:min-w-9.5 lg:min-h-9.5 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary p-2 rounded-control border border-border-control bg-surface text-text-secondary hover:text-text-primary hover:bg-surface-soft transition-colors">
        <x-icon name="arrow-right" class="w-4 h-4 rtl:rotate-0 ltr:rotate-180" />
    </a>
    <div>
        <h1 class="text-xl font-extrabold text-text-primary flex items-center gap-2">
            <span>{{ $title }}</span>
        </h1>
        <p class="text-sm text-text-secondary mt-0.5">{{ $hint }}</p>
    </div>
</div>

<!-- Messages -->
@if ($successMessage)
    <div class="p-3.5 rounded-control bg-success-bg border border-success/30 text-success text-sm font-semibold flex items-center justify-between">
        <span role="status">{{ $successMessage }}</span>
        <button type="button" wire:click="$set('successMessage', null)" aria-label="{{ __('inventory.close') }}" class="min-h-11 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary text-success hover:opacity-75" wire:loading.attr="disabled" :disabled="documentBusy || saving">&times;</button>
    </div>
@endif
@if ($errorMessage && !$errors->any())
    <div class="p-3.5 rounded-control bg-danger-bg border border-danger/30 text-danger text-sm font-semibold flex items-center justify-between">
        <span role="alert">{{ $errorMessage }}</span>
        <button type="button" wire:click="$set('errorMessage', null)" aria-label="{{ __('inventory.close') }}" class="min-h-11 inline-flex items-center justify-center gap-2 px-3 active:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary text-danger hover:opacity-75" wire:loading.attr="disabled" :disabled="documentBusy || saving">&times;</button>
    </div>
@endif
