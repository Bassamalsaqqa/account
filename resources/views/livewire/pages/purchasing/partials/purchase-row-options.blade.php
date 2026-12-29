<button type="button" :disabled="documentBusy || saving" wire:click="toggleRowOptions('{{ $line['row_key'] }}')" aria-expanded="{{ $isRowOptionsOpen ? 'true' : 'false' }}" aria-controls="purchase-line-options-{{ $index }}" class="line-options min-h-11 lg:min-h-9.5 px-2.5 text-sm font-semibold text-text-secondary hover:text-text-primary border border-border-control rounded-control hover:bg-surface-soft transition-colors cursor-pointer">
    <x-icon name="tune" class="hidden size-5" />
    <span>{{ __('purchasing.row_options') }}</span>
</button>
