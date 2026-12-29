@props(['messages'])

@if ($messages)
    <ul {{ $attributes->merge(['class' => 'text-xs font-semibold text-danger space-y-0.5 mt-1']) }} role="alert">
        @foreach ((array) $messages as $message)
            <li><span aria-hidden="true" class="me-1 before:content-['⚠']"></span>{{ $message }}</li>
        @endforeach
    </ul>
@endif
