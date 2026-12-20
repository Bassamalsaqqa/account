<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Money;

use Livewire\Attributes\Locked;

trait CheckTransferRegister
{
    /** @var array<string, string> */
    #[Locked]
    public array $registerQuery = [];

    public function mountCheckTransferRegister(): void
    {
        // Only return to a named local register. Never accept a redirect URL.
        $this->registerQuery = array_filter(
            request()->only(['q', 'flow', 'status', 'attention', 'from', 'to', 'page', 'per_page']),
            'is_string',
        );
    }
}
