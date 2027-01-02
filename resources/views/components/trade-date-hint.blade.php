@props(['field'])
{{-- Native date controls use the browser's numeric order. Repeat the day and month in the shop language. --}}
<bdi dir="auto" class="ms-1 empty:hidden text-xs font-medium text-text-secondary"
     x-text="$wire.{{ $field }} ? new Date($wire.{{ $field }} + 'T00:00:00Z').toLocaleDateString('{{ app()->getLocale() }}', { day: 'numeric', month: 'short', timeZone: 'UTC' }) : ''"></bdi>
