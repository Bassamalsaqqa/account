<div>
    <x-card>
        <p role="status" class="font-semibold text-success">{{ __('money.check_recorded') }}</p>
        <a href="{{ route($createRoute) }}" class="touch-action mt-3 inline-flex min-h-11 items-center rounded-control border border-border-control bg-surface px-3 text-text-primary hover:bg-surface-soft">
            {{ __('money.record_another_check') }}
        </a>
    </x-card>
</div>
