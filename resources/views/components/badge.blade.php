@props([
    'variant' => 'default', // default, alert, warn, success, info, draft, posted, void, partial, paid
])

@php
$classes = match($variant) {
    'alert', 'danger', 'void' => 'bg-danger-bg text-danger',
    'warn', 'warning', 'pending' => 'bg-warning-bg text-warning',
    'success', 'posted', 'paid' => 'bg-success-bg text-success',
    'info', 'primary', 'partial', 'partially_paid', 'credit' => 'bg-primary-50 text-primary',
    'draft', 'muted', 'neutral' => 'bg-surface-soft text-text-secondary',
    default => 'bg-surface-soft text-text-secondary',
};
@endphp

<span {{ $attributes->merge(['class' => "inline-flex items-center justify-center px-2.5 py-0.5 rounded-full text-xs font-bold leading-normal {$classes}"]) }}>
    {{ $slot }}
</span>
