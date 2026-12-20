<a href="{{ $fallback }}" wire:ignore.self x-data
   data-list="{{ route('quotations.index') }}"
   @if ($row) data-row="return-quotation-{{ $row }}" @endif
   @if (isset($customerHref)) data-customer="{{ $customerHref }}" @endif
   x-init="if (document.referrer) {
       const from = new URL(document.referrer);
       if (from.origin === location.origin && from.pathname === new URL($el.dataset.list).pathname) {
           const list = new URL($el.dataset.list);
           list.search = from.search;
           list.hash = $el.dataset.row || '';
           $el.href = list.href;
       } else if ($el.dataset.customer && from.origin === location.origin && from.pathname === new URL($el.dataset.customer).pathname) {
           $el.href = from.href;
       }
   }"
   class="touch-action shrink-0 rounded-control border border-border-control bg-surface text-sm font-semibold text-text-secondary hover:bg-surface-soft focus-visible:ring-2 focus-visible:ring-primary">
    {{ __('sales.back') }}
</a>
