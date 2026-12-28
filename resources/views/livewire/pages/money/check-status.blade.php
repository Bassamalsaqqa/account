<x-badge :variant="match ($check->status) { 'cleared' => 'success', 'deposited' => 'info', 'returned', 'cancelled' => 'danger', default => 'neutral' }">
    <bdi>{{ __($check->direction === 'outgoing' && $check->status === 'cleared' ? 'check_transfer.outgoing_cleared' : 'money.'.$check->status) }}</bdi>
</x-badge>
