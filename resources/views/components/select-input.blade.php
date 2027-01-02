@props(['disabled' => false])

<select @disabled($disabled) {{ $attributes->merge(['class' => 'min-h-12 rounded-control px-3 text-base']) }}>
    {{ $slot }}
</select>
