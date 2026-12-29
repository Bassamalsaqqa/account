@props([
    'padding' => 'p-4',
    'tone' => 'default',
])

@php($surface = match ($tone) { 'info' => 'bg-surface border border-info/30', 'success' => 'bg-surface border border-success/30', 'warning' => 'bg-surface border border-warning/30', default => 'bg-surface' })

<div {{ $attributes->merge(['class' => "min-w-0 {$surface} rounded-card shadow-panel {$padding}"]) }}>
    {{ $slot }}
</div>
