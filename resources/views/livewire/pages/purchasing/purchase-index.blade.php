<div class="space-y-3" data-trade-page="{{ $purchases->currentPage() }}"
     @if ($requestedPage > $purchases->currentPage()) data-trade-clamped-from="{{ $requestedPage }}" @endif>
    <x-page-heading :title="__('purchasing.purchases')" :count="$purchases->total()"
                    :create-href="$canCreate ? route('purchases.create') : null" :create-label="__('purchasing.new_purchase')" />

    <x-refinement-filters :active-count="(int) filled($vendorFilter)" :status="$statusFilter"
                          :status-options="['all' => __('sales.all'), 'draft' => __('purchasing.draft'), 'posted' => __('purchasing.posted'), 'void' => __('purchasing.void')]">
        <x-slot:search>
            <input id="purchases-search" type="search" wire:model.live.debounce.300ms="search"
                   aria-label="{{ __('refinement_lists.find_purchase') }}" placeholder="{{ __('refinement_lists.find_purchase') }}"
                   class="min-h-11 w-full min-w-0 rounded-control border border-border-control bg-surface px-3 text-base lg:min-h-9.5 lg:text-sm focus:border-primary focus:ring-primary" />
        </x-slot:search>
        <select id="purchases-vendorFilter" aria-label="{{ __('purchasing.vendor') }}" wire:model.live="vendorFilter"
                class="min-h-11 min-w-0 rounded-control border border-border-control bg-surface px-3 lg:min-h-9.5">
            <option value="">{{ __('purchasing.all_vendors') }}</option>
            @foreach ($vendors as $vendor)
                <option value="{{ $vendor->id }}">{{ $vendor->displayName() }}</option>
            @endforeach
        </select>
    </x-refinement-filters>

    @if(session()->has('success'))<p role="status" class="text-sm text-success font-semibold bg-success-bg p-3 rounded-control border border-success/20">{{ session('success') }}</p>@endif
    @if(session()->has('error'))<p role="alert" class="text-sm text-danger font-semibold bg-danger-bg p-3 rounded-control border border-danger/20">{{ session('error') }}</p>@endif
    @error('postPurchase') <p role="alert" class="text-sm text-danger font-semibold bg-danger-bg p-3 rounded-control border border-danger/20">{{ $message }}</p> @enderror

    @error('deleteDraft') <p role="alert" class="text-danger text-sm">{{ $message }}</p> @enderror
    @include('livewire.partials.trade-register', ['documents' => $purchases, 'sales' => false])
    @include('livewire.pages.purchasing.partials.payment-modal')
</div>
