@props(['successMessage', 'errorMessage'])

@foreach (['successMessage' => $successMessage, 'errorMessage' => $errorMessage] as $property => $message)
    @if ($message)
        <div wire:key="catalog-{{ $property }}" x-show="$wire.{{ $property }}"
             role="{{ $property === 'errorMessage' ? 'alert' : 'status' }}"
             @class([
                 'flex items-center justify-between gap-3 rounded-control ps-3 pe-1 py-1 text-sm font-semibold',
                 'bg-danger-bg text-danger' => $property === 'errorMessage',
                 'bg-success-bg text-success' => $property === 'successMessage',
             ])>
            <span class="min-w-0 wrap-anywhere">{{ $message }}</span>
            <button type="button" aria-label="{{ __('inventory.close') }}" wire:loading.attr="disabled"
                    @click="$wire.$set('{{ $property }}', null, false)" class="touch-action shrink-0">
                <x-icon name="close" aria-hidden="true" class="size-5" />
            </button>
        </div>
    @endif
@endforeach
