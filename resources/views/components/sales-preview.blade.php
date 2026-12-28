{{-- Keep the space occupied so an edit cannot move the action under a pointer. --}}
<div class="relative">
    <div x-bind:style="previewVisibility" {{ $attributes }}>{{ $slot }}</div>
    <span x-cloak x-show="!previewCurrent" role="status"
          class="absolute inset-0 flex items-center text-sm text-text-secondary"
          data-updating="{{ __('refinement.updating_balance') }}"
          x-text="pendingRates ? $el.dataset.updating : '—'"></span>
</div>
