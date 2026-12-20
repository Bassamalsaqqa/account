@php
    $name = collect(['name_'.app()->getLocale(), 'name_ar', 'name_en'])
        ->map(fn ($key) => $snapshot[$key] ?? null)
        ->first(fn ($value) => is_string($value) && trim($value) !== '');
@endphp
<bdi>{{ $name ?? __('money.unavailable') }}</bdi>
