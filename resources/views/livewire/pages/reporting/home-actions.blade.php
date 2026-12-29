@if ($canSell || $canBuy)
    <div class="home-actions flex flex-wrap items-center gap-2">
        @if ($canSell)
            <a href="{{ route('invoices.create') }}" class="home-action home-action-primary">
                <x-icon name="plus" aria-hidden="true" />
                <span>{{ __('dashboard.new_sale') }}</span>
            </a>
        @endif
        @if ($canBuy)
            <a href="{{ route('purchases.create') }}" class="home-action {{ $canSell ? 'home-action-secondary' : 'home-action-primary' }}">
                <x-icon name="cart" aria-hidden="true" />
                <span>{{ __('dashboard.new_purchase') }}</span>
            </a>
        @endif
    </div>
@endif
