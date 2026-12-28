<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Money;

use App\Actions\Money\ReverseMoneyTransferAction;
use App\Livewire\Concerns\ReviewsStandaloneReversal;
use App\Livewire\Pages\Money\Concerns\AuthorizesMoneyPages;
use App\Models\MoneyTransfer;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class TransferDetail extends Component
{
    use AuthorizesMoneyPages;
    use CheckTransferRegister;
    use ReviewsStandaloneReversal;

    #[Locked]
    public string $publicId;

    public string $reason = '';

    public function mount(string $publicId): void
    {
        $this->publicId = $publicId;
        $this->transfer();
    }

    private function transfer(): MoneyTransfer
    {
        $this->authorizeMoney('money.transfer.view');

        return MoneyTransfer::where('company_id', $this->pageCompanyId)->where('public_id', $this->publicId)->firstOrFail();
    }

    protected function applyReviewedReversal(string $kind, int $id): void
    {
        $this->authorizeMoney('money.transfer.reverse');
        $transfer = $this->transfer();
        abort_unless($kind === 'transfer' && (int) $transfer->id === $id, 403);
        $this->validate(['reason' => 'nullable|string|max:500']);
        try {
            app(ReverseMoneyTransferAction::class)->execute($transfer, auth()->user(), reason: $this->reason);
        } catch (\InvalidArgumentException $exception) {
            $this->addError('transfer', __('money.invalid_request'));
        }
    }

    public function render(): View
    {
        return view('livewire.pages.money.transfer-detail', ['transfer' => $this->transfer(), 'canReverse' => $this->canMoney('money.transfer.reverse'), 'canViewFx' => $this->canMoney('reports.financial.view')]);
    }
}
