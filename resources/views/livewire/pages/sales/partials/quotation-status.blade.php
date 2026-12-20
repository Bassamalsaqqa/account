@php
    $variant = match ($status) {
        'accepted', 'converted' => 'success',
        'sent' => 'info',
        'rejected' => 'danger',
        'expired' => 'warning',
        default => 'muted',
    };
@endphp
<x-badge :variant="$variant" class="max-w-full wrap-anywhere">{{ __('sales.status_'.$status) }}</x-badge>
