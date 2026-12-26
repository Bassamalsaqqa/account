@can('purchasing.purchase.view')
    <a href="{{ route('purchases.index') }}" target="_blank" rel="noopener noreferrer"
       class="inline-flex min-h-11 items-center font-semibold underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-primary lg:min-h-9.5">
        {{ __('purchase_entry.check_purchases') }}
    </a>
@else
    <p class="font-semibold">{{ __('purchase_entry.ask_to_check') }}</p>
@endcan
