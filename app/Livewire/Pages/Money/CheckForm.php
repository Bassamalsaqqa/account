<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Money;

use App\Actions\Money\IssueCheckAction;
use App\Actions\Money\ReceiveCheckAction;
use App\Domain\Money\Queries\SettlementTargetsQuery;
use App\Exceptions\IdempotencyConflictException;
use App\Livewire\Pages\Money\Concerns\AuthorizesMoneyPages;
use App\Models\Check;
use App\Models\Company;
use App\Models\CompanyCurrency;
use App\Models\Customer;
use App\Models\Purchase;
use App\Models\SalesInvoice;
use App\Models\Vendor;
use App\Services\Money\EligibleMoneyAccounts;
use Brick\Math\Exception\MathException;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class CheckForm extends Component
{
    use AuthorizesMoneyPages;
    use CheckTransferRegister;
    use CheckTransferValues;

    #[Locked]
    public string $direction;

    #[Locked]
    public string $requestKey;

    #[Locked]
    public bool $checkRecorded = false;

    #[Locked]
    public bool $amountClearedForCurrency = false;

    #[Locked]
    public bool $detailsClearedForCurrency = false;

    private string $previousCurrency = '';

    private ?int $previousPartyId = null;

    public ?int $partyId = null;

    public ?int $bankId = null;

    public string $date = '';

    public string $dueDate = '';

    public string $number = '';

    public string $bankName = '';

    public string $drawer = '';

    public string $currency = '';

    public string $amount = '';

    public string $rate = '';

    public string $notes = '';

    /** @var array<int|string, mixed> */
    public array $allocations = [];

    public function mount(string $direction): void
    {
        $this->direction = $direction;
        $company = $this->authorizeForm();
        $this->date = $this->dueDate = Carbon::now($company->timezone)->toDateString();
        $this->currency = $company->base_currency_code;
        $this->rate = '1';
        $this->requestKey = (string) Str::uuid();
    }

    private function authorizeForm(): Company
    {
        $company = $this->authorizeCheckDirection($this->direction, true);
        if ($this->direction === 'outgoing') {
            $this->authorizeMoney('purchasing.cost.view');
        }
        $this->authorizeMoney($this->direction === 'incoming' ? 'money.receipt.create' : 'money.vendor_payment.create');

        return $company;
    }

    public function updatingPartyId(): void
    {
        $this->previousPartyId = $this->partyId;
    }

    public function updatedPartyId(): void
    {
        $this->authorizeForm();
        if ($this->previousPartyId === $this->partyId) {
            return;
        }

        $this->resetValidation('partyId');
        $this->clearAllocationErrors();
        $this->allocations = [];
    }

    public function updatingCurrency(): void
    {
        $this->previousCurrency = $this->currency;
    }

    public function updatedCurrency(): void
    {
        $company = $this->authorizeForm();
        if ($this->previousCurrency === $this->currency) {
            return;
        }

        $this->resetValidation(['currency', 'bankId', 'amount', 'rate']);
        $this->clearAllocationErrors();
        $this->amountClearedForCurrency = filled($this->amount);
        $this->detailsClearedForCurrency = $this->bankId !== null || $this->allocations !== [];
        $this->amount = '';
        $this->bankId = null;
        $this->rate = $this->currency === $company->base_currency_code ? '1' : '';
        $this->allocations = [];
    }

    public function save(): mixed
    {
        $company = $this->authorizeForm();
        $this->checkRecorded = false;
        $this->clearAllocationErrors();
        $this->resetValidation('checkRetryConflict');
        // Keep recorded requests replayable after a currency is disabled; the canonical writer gates new checks.
        $companyCurrencies = CompanyCurrency::where('company_id', $company->id)->pluck('currency_code')->all();
        if (! in_array($this->currency, $companyCurrencies, true)) {
            $this->addError('check', __('money.invalid_request'));

            return null;
        }
        if ($this->currency === $company->base_currency_code) {
            $this->rate = '1';
        }
        $this->validate(['partyId' => 'required|integer', 'date' => 'required|date_format:Y-m-d', 'dueDate' => 'required|date_format:Y-m-d',
            'number' => 'required|string|max:100', 'bankName' => 'required|string|max:200', 'drawer' => 'nullable|string|max:200',
            'bankId' => $this->direction === 'outgoing' ? 'required|integer|min:1' : 'nullable',
            'amount' => ['required', 'string', $this->amountRule($this->currency)],
            'rate' => ['required', 'string', $this->rateRule($this->currency, $company->base_currency_code)],
            'notes' => 'nullable|string|max:2000'], [], [
                'partyId' => __('check_transfer.'.$this->direction.'_party'), 'bankId' => __('money.drawn_bank'),
                'date' => __('money.date'), 'dueDate' => __('money.due_date'), 'number' => __('money.check_number'),
                'bankName' => __('money.bank_name'), 'drawer' => __('money.drawer'), 'amount' => __('money.amount'),
                'rate' => __('money.rate'), 'notes' => __('money.notes'),
            ]);
        $allocations = $this->resolveAllocations($company);
        if ($allocations === null) {
            return null;
        }
        $data = ['party_id' => $this->partyId, 'money_account_id' => $this->bankId, 'date' => $this->date, 'due_date' => $this->dueDate,
            'check_number' => $this->number, 'bank_name' => $this->bankName, 'drawer' => $this->drawer, 'currency_code' => $this->currency,
            'amount' => $this->amount, 'exchange_rate' => $this->rate, 'notes' => $this->notes, 'idempotency_key' => $this->requestKey, 'allocations' => $allocations];
        try {
            $check = $this->direction === 'incoming' ? app(ReceiveCheckAction::class)->execute($company, auth()->user(), $data) : app(IssueCheckAction::class)->execute($company, auth()->user(), $data);
        } catch (IdempotencyConflictException) {
            $this->addError('checkRetryConflict', __('money.check_retry_conflict'));

            return null;
        } catch (\InvalidArgumentException|MathException) {
            $this->addError('check', __('money.invalid_request'));

            return null;
        }

        if ($this->canMoney('money.check.view')) {
            return redirect()->route('money.checks.show', ['publicId' => $check->public_id] + $this->registerQuery);
        }

        $this->checkRecorded = true;

        return null;
    }

    /**
     * Resolve allocation inputs against authoritative same-company documents, deriving
     * same-currency payment consumption from the document lexeme without trusting client currency metadata.
     *
     * @return list<array<string, int|string>>|null
     */
    private function resolveAllocations(Company $company): ?array
    {
        $documentKey = $this->direction === 'incoming' ? 'sales_invoice_id' : 'purchase_id';
        $nonEmptyRows = [];

        foreach ($this->allocations as $id => $row) {
            if (! is_array($row) || array_diff(array_keys($row), ['document', 'payment']) !== []) {
                $this->addError('check', __('money.invalid_request'));

                return null;
            }

            $rawDocument = $row['document'] ?? '';
            if (! is_string($rawDocument)) {
                $this->addError('check', __('money.invalid_request'));

                return null;
            }

            $documentLexeme = trim($rawDocument);

            $rawPayment = $row['payment'] ?? '';
            if (! is_string($rawPayment)) {
                $this->addError('check', __('money.invalid_request'));

                return null;
            }

            if (! is_int($id) || $id <= 0 || array_key_exists($id, $nonEmptyRows)) {
                $this->addError('check', __('money.invalid_request'));

                return null;
            }

            $paymentLexeme = trim($rawPayment);
            if ($documentLexeme === '' && $paymentLexeme === '') {
                continue;
            }

            $nonEmptyRows[$id] = [
                'document' => $documentLexeme,
                'payment' => $paymentLexeme,
            ];
        }

        if ($nonEmptyRows === []) {
            return [];
        }

        // Query authoritative documents directly by company/id so fully paid or closed targets remain replayable.
        $targetModel = $this->direction === 'incoming' ? SalesInvoice::class : Purchase::class;
        $targetCurrencies = $targetModel::where('company_id', $company->id)
            ->whereIn('id', array_keys($nonEmptyRows))
            ->pluck('currency_code', 'id');

        $allocations = [];
        foreach ($nonEmptyRows as $targetId => $row) {
            if (! $targetCurrencies->has($targetId)) {
                $this->addError('check', __('money.invalid_request'));

                return null;
            }

            $documentCurrency = (string) $targetCurrencies->get($targetId);
            if ($row['document'] === '') {
                $this->addAllocationInputError($company, $targetId, 'document');

                return null;
            }
            if ($documentCurrency !== $this->currency && $row['payment'] === '') {
                $this->addAllocationInputError($company, $targetId, 'payment');

                return null;
            }
            $paymentLexeme = $documentCurrency === $this->currency
                ? $row['document']
                : $row['payment'];

            $allocations[] = [
                $documentKey => $targetId,
                'allocated_amount' => $row['document'],
                'payment_currency_amount' => $paymentLexeme,
            ];
        }

        return $allocations;
    }

    private function clearAllocationErrors(): void
    {
        foreach ($this->getErrorBag()->keys() as $key) {
            if (str_starts_with($key, 'allocations.')) {
                $this->resetValidation($key);
            }
        }
    }

    private function addAllocationInputError(Company $company, int $targetId, string $field): void
    {
        $targets = app(SettlementTargetsQuery::class)->forParty(
            $company->id, (int) $this->partyId, $this->direction === 'incoming' ? 'customer' : 'vendor',
        );
        if (in_array($targetId, array_column($targets, 'id'), true)) {
            $this->addError('allocations.'.$targetId.'.'.$field, __('money.allocation_'.$field.'_required'));

            return;
        }

        $this->addError('check', __('money.invalid_request'));
    }

    public function render(): View
    {
        $company = $this->authorizeForm();
        $canView = $this->canMoney('money.check.view');
        if ($this->checkRecorded) {
            return view('livewire.pages.money.check-form', compact('canView'));
        }

        $parties = $this->direction === 'incoming' ? Customer::where('company_id', $this->pageCompanyId)->where('status', 'active')->orderBy('name_ar')->get()
            : Vendor::withTrashed()->where('company_id', $this->pageCompanyId)->orderBy('name_ar')->get();
        $targets = $this->partyId === null ? [] : app(SettlementTargetsQuery::class)->forParty($this->pageCompanyId, $this->partyId, $this->direction === 'incoming' ? 'customer' : 'vendor');

        return view('livewire.pages.money.check-form', [
            'canView' => $canView, 'baseCurrency' => $company->base_currency_code, 'parties' => $parties, 'targets' => $targets,
            'recordedCheckUrl' => $this->recordedCheckUrl(),
            'banks' => $this->direction === 'outgoing' ? app(EligibleMoneyAccounts::class)->query($this->pageCompanyId, 'bank')->where('currency_code', $this->currency)->get() : collect(),
            'currencies' => CompanyCurrency::where('company_id', $this->pageCompanyId)->where('enabled', true)->pluck('currency_code')]);
    }

    private function recordedCheckUrl(): ?string
    {
        if (! $this->getErrorBag()->has('checkRetryConflict') || ! $this->canMoney('money.check.view')) {
            return null;
        }

        $publicId = Check::where('company_id', $this->pageCompanyId)
            ->where('created_by', auth()->id())
            ->where('direction', $this->direction)
            ->where('idempotency_key', $this->requestKey)
            ->whereHas($this->direction === 'incoming' ? 'customerPayment' : 'vendorPayment')
            ->value('public_id');

        return is_string($publicId) ? route('money.checks.show', $publicId) : null;
    }
}
