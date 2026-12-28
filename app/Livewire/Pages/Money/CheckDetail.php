<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Money;

use App\Actions\Money\TransitionCheckAction;
use App\Domain\Money\Queries\MoneySourceLinksQuery;
use App\Exceptions\IdempotencyConflictException;
use App\Livewire\Pages\Money\Concerns\AuthorizesMoneyPages;
use App\Models\Check;
use App\Models\MoneyAccount;
use App\Services\Money\CheckFinancialSourceResolver;
use App\Services\Money\Contracts\CheckFinancialSourceAdapter;
use App\Services\Money\EligibleMoneyAccounts;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\Exception\MathException;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class CheckDetail extends Component
{
    use AuthorizesMoneyPages;
    use CheckTransferRegister;
    use CheckTransferValues;

    #[Locked]
    public string $publicId;

    #[Locked]
    public string $requestKey;

    #[Locked]
    public string $reviewedStatus = '';

    public string $eventDate = '';

    public ?int $bankId = null;

    public string $rate = '';

    public string $notes = '';

    public function mount(string $publicId): void
    {
        $this->publicId = $publicId;
        [$check] = $this->instrument();
        $company = app(CompanyContext::class)->company();
        $this->eventDate = Carbon::now($company->timezone)->toDateString();
        $this->rate = $check->currency_code === $company->base_currency_code ? '1' : '';
        $this->requestKey = (string) Str::uuid();
    }

    /** @return array{Check, CheckFinancialSourceAdapter} */
    private function instrument(): array
    {
        $this->authorizeMoney('money.check.view');
        $check = Check::where('company_id', $this->pageCompanyId)->where('public_id', $this->publicId)->firstOrFail();
        $this->authorizeCheckDirection($check->direction);

        $adapter = app(CheckFinancialSourceResolver::class)->resolve($check);
        $adapter->authorizeRead($this->pageCompanyId, auth()->user());

        return [$check, $adapter];
    }

    public function recordTransition(string $type): void
    {
        [$check, $adapter] = $this->instrument();
        $company = $this->authorizeMoney('money.check.'.$check->direction.'.manage');
        $undo = in_array($type, ['return', 'cancel'], true);
        if ($undo) {
            $adapter->authorizeReverse($this->pageCompanyId, auth()->user());
        }

        $rules = ['eventDate' => 'required|date_format:Y-m-d', 'notes' => $undo ? 'nullable|string|max:500' : 'nullable|string|max:2000'];
        if ($type === 'deposit') {
            $rules['bankId'] = 'required|integer|min:1';
        }
        if ($type === 'clear') {
            if ($check->currency_code === $company->base_currency_code) {
                $this->rate = '1';
            }
            $rules['rate'] = ['required', 'string', $this->rateRule($check->currency_code, $company->base_currency_code)];
            $rules['eventDate'] .= '|after_or_equal:'.$check->due_date->toDateString();
        }
        $this->validate($rules, ['eventDate.after_or_equal' => __('check_transfer.too_early')], [
            'eventDate' => __('money.date'), 'notes' => __('money.notes'),
            'bankId' => __('money.settlement_bank'), 'rate' => __('money.clearing_rate'),
        ]);

        try {
            app(TransitionCheckAction::class)->execute($check, auth()->user(), [
                'event_type' => $type, 'event_date' => $this->eventDate, 'idempotency_key' => $this->requestKey,
                'money_account_id' => $type === 'deposit' ? $this->bankId : null, 'exchange_rate' => $this->rate, 'notes' => $this->notes,
            ], reviewedStatus: $this->reviewedStatus);
            $this->requestKey = (string) Str::uuid();
        } catch (IdempotencyConflictException) {
            $this->addError('check', __('check_transfer.transition_conflict'));
        } catch (\InvalidArgumentException|MathException) {
            $this->addError('check', __('check_transfer.transition_failed'));
        }
    }

    public function render(): View
    {
        [$check, $adapter] = $this->instrument();
        // Bind the next confirmation to the status that determines the displayed consequences.
        $this->reviewedStatus = $check->status;
        $events = $check->events()->where('company_id', $this->pageCompanyId)->get();
        $canManage = $this->canMoney('money.check.'.$check->direction.'.manage');
        $canUndo = false;
        if ($canManage && (in_array($check->status, ['received', 'deposited', 'issued'], true)
            || ($check->direction === 'incoming' && $check->status === 'cleared'))) {
            try {
                $adapter->authorizeReverse($this->pageCompanyId, auth()->user());
                $canUndo = true;
            } catch (AuthorizationException) {
                $canUndo = false;
            }
        }

        $canDeposit = $canManage && $check->direction === 'incoming' && $check->status === 'received';
        $canClear = $canManage && in_array($check->status, ['deposited', 'issued'], true);
        $deposit = $events->firstWhere('event_type', 'deposit');
        $canViewBank = $canManage || $this->canMoney('money.bank.view');
        // Deposit events store a bank ID only. Label the current name separately from frozen check details.
        $depositAccount = $deposit?->money_account_id && $canViewBank
            ? MoneyAccount::withTrashed()->where('company_id', $this->pageCompanyId)->where('account_type', 'bank')
                ->where('currency_code', $check->currency_code)->find($deposit->money_account_id)
            : null;

        $links = app(MoneySourceLinksQuery::class)->forRows($this->pageCompanyId, [(object) [
            'id' => $check->id, 'source_type' => $adapter->sourceType(), 'source_id' => $adapter->sourceId(), 'reversal_of_id' => null,
        ]]);

        return view('livewire.pages.money.check-detail', [
            'check' => $check, 'events' => $events, 'sourceType' => $adapter->sourceType(), 'sourceUrl' => $links[$check->id] ?? null,
            'canViewFx' => $this->canMoney('reports.financial.view'), 'canViewBank' => $canViewBank, 'depositAccount' => $depositAccount,
            'banks' => $canDeposit ? app(EligibleMoneyAccounts::class)->query($this->pageCompanyId, 'bank')->where('currency_code', $check->currency_code)->get() : collect(),
            'canDeposit' => $canDeposit, 'canClear' => $canClear, 'canUndo' => $canUndo,
        ]);
    }
}
