<x-badge :variant="match ($state) { 'active' => 'success', 'paused' => 'warning', 'revoked' => 'danger', default => 'neutral' }">
    {{ __('catalogs.status_'.$state) }}
</x-badge>
