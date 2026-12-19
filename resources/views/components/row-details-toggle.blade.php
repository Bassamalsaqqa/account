@props(['detailsId' => null, 'labelled' => false])

<button
    data-row-details-toggle
    type="button"
    @click.stop="expanded = !expanded"
    :aria-expanded="expanded.toString()"
    @if ($detailsId) aria-controls="{{ $detailsId }}" @endif
    :aria-label="expanded ? @js(__('refinement_lists.hide_details')) : @js(__('refinement_lists.show_details'))"
    @unless ($labelled)
        :title="expanded ? @js(__('refinement_lists.hide_details')) : @js(__('refinement_lists.show_details'))"
    @endunless
    {{ $attributes->merge(['class' => 'lg:hidden touch-action touch-manipulation inline-flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-control border border-border bg-surface text-text-secondary hover:bg-surface-soft hover:text-text-primary transition-colors cursor-pointer']) }}
>
    @if ($labelled)
        <span class="font-sans text-sm">{{ __('mobile.view_details') }}</span>
    @endif
    <x-icon name="chevron-down" class="h-4 w-4 shrink-0 transition-transform duration-150" ::class="expanded ? 'rotate-180' : ''" aria-hidden="true" />
</button>
