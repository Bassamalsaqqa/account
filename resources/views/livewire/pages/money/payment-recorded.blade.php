<div>
    <x-card wire:key="recorded-payment-{{ $this->getId() }}">
        <p role="status" class="font-semibold text-success">{{ __($message ?? 'money.check_recorded') }}</p>
        <a href="{{ $recordUrl ?? route($createRoute) }}" class="touch-action mt-3 inline-flex min-h-11 items-center rounded-control border border-border-control bg-surface px-3 text-text-primary hover:bg-surface-soft">
            {{ $createLabel }}
        </a>
        @if (! empty($closeEvent))
            <button type="button" class="touch-action mt-3 inline-flex min-h-11 items-center rounded-control px-3 font-semibold text-primary hover:bg-surface-soft"
                    @click="$dispatch('{{ $closeEvent }}'); $dispatch('close-payment-modal')">
                {{ __('workflow.close') }}
            </button>
        @endif
    </x-card>
</div>
