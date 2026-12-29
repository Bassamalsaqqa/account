@props([
    'variant' => 'default', // default, alert, warn, success, info, draft, posted, void, partial, paid
])

@php
$icon = match ($variant) {
    'paid', 'settled' => 'check-circle',
    'partial', 'partially_paid' => 'half',
    'unpaid' => 'clock',
    'credit' => 'money',
    'partially_returned', 'fully_returned', 'settled_after_return' => 'history',
    default => null,
};
$classes = match($variant) {
    'alert', 'danger', 'void' => 'bg-danger-bg text-danger',
    'warn', 'warning', 'pending' => 'bg-warning-bg text-warning',
    'success', 'posted', 'paid', 'settled' => 'bg-success-bg text-success',
    'partial', 'partially_paid' => 'bg-warning-bg text-warning',
    'unpaid' => 'bg-[var(--ij-unpaid)] text-[var(--ij-on-unpaid)]',
    'info', 'primary', 'credit' => 'bg-primary-50 text-primary',
    'draft', 'muted', 'neutral' => 'bg-surface-soft text-text-secondary',
    default => 'bg-surface-soft text-text-secondary',
};
@endphp

<span {{ $attributes->merge(['class' => "inline-flex items-center justify-center px-2.5 py-0.5 rounded-full text-xs font-bold leading-normal {$classes}"]) }}>
    @if ($icon)
        <x-icon :name="$icon" class="size-4 shrink-0 me-1" aria-hidden="true" />
    @endif
    {{ $slot }}
</span>
