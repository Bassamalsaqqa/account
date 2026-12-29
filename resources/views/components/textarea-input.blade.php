@props(['disabled' => false])

<textarea @disabled($disabled) {{ $attributes->merge(['class' => 'min-h-20 rounded-control px-3 py-2 text-base']) }}>{{ $slot }}</textarea>
