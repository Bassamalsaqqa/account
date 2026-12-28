<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Money;

use App\Actions\Money\PostMoneyTransferAction;
use App\Exceptions\IdempotencyConflictException;
use App\Livewire\Pages\Money\Concerns\AuthorizesMoneyPages;
use App\Models\MoneyAccount;
use App\Services\Money\EligibleMoneyAccounts;
use Brick\Math\Exception\MathException;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class TransferForm extends Component
{
    use AuthorizesMoneyPages;
    use CheckTransferRegister;
    use CheckTransferValues;

    #[Locked]
    public string $requestKey;

    #[Locked]
    public bool $transferRecorded = false;

    #[Locked]
    public ?string $fromCurrency = null;

    #[Locked]
    public ?string $toCurrency = null;

    #[Locked]
    public bool $fromCleared = false;

    #[Locked]
    public bool $toCleared = false;

    public string $date = '';

    public ?int $fromId = null;

    public ?int $toId = null;

    public string $fromAmount = '';

    public string $toAmount = '';

    public string $fromRate = '';

    public string $toRate = '';

    public string $notes = '';

    public function mount(): void
    {
        $company = $this->authorizeMoney('money.transfer.create');
        $this->date = Carbon::now($company->timezone)->toDateString();
        $this->requestKey = (string) Str::uuid();
    }

    public function updatedFromId(): void
    {
        $this->changeAccount('from');
    }

    public function updatedToId(): void
    {
        $this->changeAccount('to');
    }

    private function changeAccount(string $side): void
    {
        $company = $this->authorizeMoney('money.transfer.create');
        $currency = app(EligibleMoneyAccounts::class)->query($this->pageCompanyId)
            ->whereKey($this->{$side.'Id'})->value('currency_code');
        $this->resetValidation([$side.'Id', $side.'Amount', $side.'Rate', 'transfer']);

        // Keep the previous unit through a temporary blank selection.
        if ($currency === null) {
            return;
        }

        $previous = $this->{$side.'Currency'};
        if ($previous !== $currency) {
            $shared = $previous !== null && $this->fromCurrency === $this->toCurrency;
            // Splitting one shared amount must leave the unchanged account's value intact.
            if ($side === 'from' && $shared) {
                $this->toAmount = $this->fromAmount;
                $this->toRate = $this->fromRate;
            }
            $this->{$side.'Cleared'} = $previous !== null && filled($shared ? $this->fromAmount : $this->{$side.'Amount'});
            $this->{$side.'Amount'} = '';
            $this->{$side.'Currency'} = $currency;
            if ($this->fromCurrency === $this->toCurrency) {
                // Retain the unchanged leg's amount, already in the shared currency.
                if ($side === 'from') {
                    $this->fromAmount = $this->toAmount;
                }
                $this->toAmount = '';
                $this->resetValidation(['toAmount', 'toRate']);
            }
        }
        $this->{$side.'Rate'} = $currency === $company->base_currency_code ? '1' : '';
    }

    public function save(): mixed
    {
        $company = $this->authorizeMoney('money.transfer.create');
        $this->transferRecorded = false;
        // Recheck tenant and currency, including archived accounts for exact retries.
        // The posting action separately enforces current eligibility for new transfers.
        $currencies = MoneyAccount::withTrashed()->where('company_id', $this->pageCompanyId)
            ->whereIn('id', [$this->fromId, $this->toId])->pluck('currency_code', 'id');
        foreach (['from', 'to'] as $side) {
            $id = $this->{$side.'Id'};
            if ($id === null) {
                continue;
            }
            $currency = $currencies->get($id);
            if ($currency === null || $currency !== $this->{$side.'Currency'}) {
                $this->addError($side.'Id', __('check_transfer.reselect_account'));

                return null;
            }
            if ($currency === $company->base_currency_code) {
                $this->{$side.'Rate'} = '1';
            }
        }

        $sameCurrency = $this->fromCurrency !== null && $this->fromCurrency === $this->toCurrency;
        $rules = [
            'date' => 'required|date_format:Y-m-d', 'fromId' => 'required|integer',
            'toId' => 'required|integer|different:fromId', 'notes' => 'nullable|string|max:2000',
        ];
        if ($this->fromId !== null && $this->fromCurrency !== null) {
            $rules['fromAmount'] = ['required', 'string', $this->amountRule($this->fromCurrency)];
            $rules['fromRate'] = ['required', 'string', $this->rateRule($this->fromCurrency, $company->base_currency_code)];
        }
        if (! $sameCurrency && $this->toId !== null && $this->toCurrency !== null) {
            $rules['toAmount'] = ['required', 'string', $this->amountRule($this->toCurrency)];
            $rules['toRate'] = ['required', 'string', $this->rateRule($this->toCurrency, $company->base_currency_code)];
        }
        $this->validate($rules, ['toId.different' => __('check_transfer.different_accounts')], [
            'date' => __('money.date'), 'fromId' => __('money.from_account'), 'toId' => __('money.to_account'),
            'fromAmount' => __('money.from_amount'), 'toAmount' => __('money.to_amount'),
            'fromRate' => __('money.rate'), 'toRate' => __('money.rate'), 'notes' => __('money.notes'),
        ]);

        try {
            $transfer = app(PostMoneyTransferAction::class)->execute($company, auth()->user(), [
                'transfer_date' => $this->date,
                'from_money_account_id' => $this->fromId, 'to_money_account_id' => $this->toId,
                'from_amount' => $this->fromAmount, 'to_amount' => $sameCurrency ? $this->fromAmount : $this->toAmount,
                'from_exchange_rate' => $this->fromRate, 'to_exchange_rate' => $sameCurrency ? $this->fromRate : $this->toRate,
                'notes' => $this->notes, 'idempotency_key' => $this->requestKey,
            ]);
        } catch (IdempotencyConflictException) {
            $this->addError('transfer', __('check_transfer.transfer_conflict'));

            return null;
        } catch (\InvalidArgumentException|MathException) {
            $this->addError('transfer', __('money.invalid_request'));

            return null;
        }

        if ($this->canMoney('money.transfer.view')) {
            return redirect()->route('money.transfers.show', ['publicId' => $transfer->public_id] + $this->registerQuery);
        }

        $this->transferRecorded = true;

        return null;
    }

    public function render(): View
    {
        $company = $this->authorizeMoney('money.transfer.create');
        $accounts = app(EligibleMoneyAccounts::class)->query($this->pageCompanyId)->get();

        return view('livewire.pages.money.transfer-form', [
            'accounts' => $accounts, 'baseCurrency' => $company->base_currency_code,
            'canView' => $this->canMoney('money.transfer.view'),
            'sameCurrency' => $this->fromCurrency !== null && $this->fromCurrency === $this->toCurrency,
        ]);
    }
}
