<div class="space-y-3" data-trade-page="{{ $invoices->currentPage() }}"
     @if ($requestedPage > $invoices->currentPage()) data-trade-clamped-from="{{ $requestedPage }}" @endif>
    <x-page-heading :title="__('sales.sales_invoices')" :count="$invoices->total()"
                    :create-href="$canCreate ? route('invoices.create') : null" :create-label="__('sales.new_invoice')" />

    <x-refinement-filters :active-count="(int) filled($customerFilter) + (int) filled($dateFilter)" :status="$statusFilter"
                          :status-options="['all' => __('sales.all'), 'outstanding' => __('refinement_lists.outstanding'), 'partial' => __('sales.partially_paid'), 'draft' => __('sales.draft'), 'posted' => __('sales.posted'), 'void' => __('sales.voided')]">
        <x-slot:search>
            <x-list-search id="invoices-search" :label="__('refinement_lists.find_invoice')" />
        </x-slot:search>
        <div class="grid gap-1">
            <label for="invoices-customerFilter" class="text-sm font-semibold">{{ __('sales.invoice_customer') }}</label>
            <select id="invoices-customerFilter" aria-label="{{ __('sales.invoice_customer') }}" wire:model.live="customerFilter"
                    class="min-h-11 min-w-0 rounded-control bg-surface px-3 lg:min-h-9.5">
                <option value="">{{ __('sales.select_customer') }}</option>
                @foreach ($customers as $customer)
                    <option value="{{ $customer->id }}">{{ $customer->displayName() }}</option>
                @endforeach
            </select>
        </div>
        <div class="grid gap-1">
            <label for="invoices-dateFilter" class="text-sm font-semibold">{{ __('sales.invoice_date') }}</label>
            <input type="date" id="invoices-dateFilter" dir="ltr" wire:model.live.change="dateFilter"
                   @if ($invalidDate) aria-invalid="true" aria-describedby="invoice-date-error" @endif
                   class="min-h-11 min-w-0 w-full rounded-control px-3 lg:min-h-9.5" />
            @if ($invalidDate)
                <p role="alert" id="invoice-date-error" class="text-danger">{{ __('validation.date', ['attribute' => __('sales.invoice_date')]) }}</p>
                <button type="button" wire:click="$set('dateFilter', '')" class="min-h-11 font-semibold text-primary">{{ __('camera.clear_filter') }}</button>
            @endif
        </div>
    </x-refinement-filters>

    @if(session()->has('error'))<p role="alert" class="text-sm text-danger font-semibold bg-danger-bg p-3 rounded-control border border-danger/20">{{ session('error') }}</p>@endif
    @error('postInvoice') <p role="alert" class="text-sm text-danger font-semibold bg-danger-bg p-3 rounded-control border border-danger/20">{{ $message }}</p> @enderror
    @error('deleteDraft') <p role="alert" class="text-sm text-danger font-semibold bg-danger-bg p-3 rounded-control border border-danger/20">{{ $message }}</p> @enderror
    @if(session()->has('success'))<p role="status" class="text-sm text-success font-semibold bg-success-bg p-3 rounded-control border border-success/20">{{ session('success') }}</p>@endif
    @include('livewire.partials.trade-register', ['documents' => $invoices, 'sales' => true])
    @include('livewire.pages.sales.partials.payment-modal')
</div>
