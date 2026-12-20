@include('livewire.partials.return-register', [
    'sales' => true,
    'withCost' => true,
    'parties' => $customers,
    'partyFilter' => 'customerFilter',
    'selectedParty' => $customerFilter,
    'createHref' => route('returns.create'),
    'createLabel' => __('sales.new_return'),
])
