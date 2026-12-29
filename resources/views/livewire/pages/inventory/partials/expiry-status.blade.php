@if ($isExpired)
    <x-badge variant="danger">{{ __('inventory.expired') }}</x-badge>
@elseif ($days === null)
    <x-badge variant="neutral">{{ __('inventory.lot_unknown_expiry') }}</x-badge>
@elseif ($days === 0)
    <x-badge variant="warn">{{ __('inventory.lot_today_status') }}</x-badge>
@else
    <x-badge class="gap-1" :variant="$days <= $savedWarningDays ? 'warn' : 'success'">
        <bdi dir="ltr" class="tabular-nums">{{ $days }}</bdi> {{ __('inventory.days') }}
    </x-badge>
@endif
