@props(['model', 'controls', 'label' => null])

<button type="button" aria-controls="{{ $controls }}" :aria-expanded="{{ $model }}.toString()"
        @click="{{ $model }} = !{{ $model }}"
        class="touch-action text-sm font-semibold text-primary hover:underline">
    <span>{{ $label ?? __('workflow.more_options') }}</span>
    <x-icon name="chevron-down" aria-hidden="true" class="size-5 shrink-0" ::class="{ 'rotate-180': {{ $model }} }" />
</button>
