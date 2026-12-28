@props(['draft' => false, 'compact' => false])
<details class="max-w-full text-start" x-data
         @click.outside="$el.open = false"
         @keydown.escape.stop="if ($el.open) { $el.open = false; $refs.toggle.focus() }">
    <summary x-ref="toggle" @class(['cursor-pointer list-inside rounded-control text-sm font-semibold text-text-secondary hover:text-text-primary focus-visible:outline-2 focus-visible:outline-primary',
             'min-h-11 lg:min-h-9 py-2 px-2' => !$compact, 'row-action' => $compact])>
        @if ($compact)<span aria-hidden="true" class="text-xl leading-none">…</span>@endif
        <span @class(['sr-only' => $compact])>{{ $draft ? __('refinement_lists.draft_options') : __('corrections.options') }}</span>
    </summary>
    <div class="mt-1 flex flex-wrap gap-2 border-s-2 border-border-control ps-2">{{ $slot }}</div>
</details>
