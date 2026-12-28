@include('livewire.partials.return-register', [
    'sales' => false,
    'parties' => $vendors,
    'partyFilter' => 'vendorFilter',
    'selectedParty' => $vendorFilter,
    'createHref' => route('purchases.index', ['status' => 'posted']),
    'createLabel' => __('return_workflow.choose_purchase'),
])
