<div class="space-y-3" data-trade-page="{{ $invoices->currentPage() }}"
     @if ($requestedPage > $invoices->currentPage()) data-trade-clamped-from="{{ $requestedPage }}" @endif>
    <x-page-heading :title="__('sales.sales_invoices')" :count="$invoices->total()"
                    :create-href="$canCreate ? route('invoices.create') : null" :create-label="__('sales.new_invoice')" />

    <x-refinement-filters :active-count="(int) filled($customerFilter)" :status="$statusFilter"
                          :status-options="['all' => __('sales.all'), 'outstanding' => __('refinement_lists.unpaid'), 'draft' => __('sales.draft'), 'posted' => __('sales.posted'), 'void' => __('sales.voided')]">
        <x-slot:search>
            <input id="invoices-search" type="search" wire:model.live.debounce.300ms="search"
                   aria-label="{{ __('refinement_lists.find_invoice') }}" placeholder="{{ __('refinement_lists.find_invoice') }}"
                   class="min-h-11 w-full min-w-0 rounded-control border border-border-control bg-surface px-3 text-base lg:min-h-9.5 lg:text-sm focus:border-primary focus:ring-primary" />
        </x-slot:search>
        <select id="invoices-customerFilter" aria-label="{{ __('sales.invoice_customer') }}" wire:model.live="customerFilter"
                class="min-h-11 min-w-0 rounded-control border border-border-control bg-surface px-3 lg:min-h-9.5">
            <option value="">{{ __('sales.select_customer') }}</option>
            @foreach ($customers as $customer)
                <option value="{{ $customer->id }}">{{ $customer->displayName() }}</option>
            @endforeach
        </select>
    </x-refinement-filters>

    @if(session()->has('error'))<p role="alert" class="text-sm text-danger font-semibold bg-danger-bg p-3 rounded-control border border-danger/20">{{ session('error') }}</p>@endif
    @error('postInvoice') <p role="alert" class="text-sm text-danger font-semibold bg-danger-bg p-3 rounded-control border border-danger/20">{{ $message }}</p> @enderror
    @error('deleteDraft') <p role="alert" class="text-sm text-danger font-semibold bg-danger-bg p-3 rounded-control border border-danger/20">{{ $message }}</p> @enderror
    @if(session()->has('success'))<p role="status" class="text-sm text-success font-semibold bg-success-bg p-3 rounded-control border border-success/20">{{ session('success') }}</p>@endif
    @include('livewire.partials.trade-register', ['documents' => $invoices, 'sales' => true])
    @include('livewire.pages.sales.partials.payment-modal')
</div>
