<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Payroll;

use App\Actions\Money\IssueCheckAction;
use App\Actions\Payroll\PostEmployeeAdvanceAction;
use App\Exceptions\IdempotencyConflictException;
use App\Livewire\Pages\Expenses\Concerns\SelectsOutgoingAccount;
use App\Livewire\Pages\Payroll\Concerns\CompletesPayrollForms;
use App\Models\CompanyCurrency;
use App\Models\Employee;
use App\Rules\PayrollExchangeRate;
use App\Services\Payroll\PayrollReadService;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\Exception\MathException;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
class EmployeeAdvanceForm extends Component
{
    use CompletesPayrollForms;
    use SelectsOutgoingAccount;

    #[Locked]
    public bool $checkRecorded = false;

    #[Locked]
    public bool $loadedSalaryCurrency = false;

    #[Locked]
    public bool $reviewRequired = false;

    #[Locked]
    public string $requestKey;

    #[Url(as: 'employee')]
    public ?string $employeePublicId = null;

    public ?int $employeeId = null;

    public string $advanceDate = '';

    public string $amount = '';

    public string $currencyCode = '';

    public string $exchangeRate = '1';

    public string $paymentMethod = 'cash';

    public ?int $moneyAccountId = null;

    // Check fields
    public string $checkNumber = '';

    public string $bankName = '';

    public string $dueDate = '';

    public ?int $drawnMoneyAccountId = null;

    public string $notes = '';

    private ?int $priorEmployeeId = null;

    public function hydrate(): void
    {
        $this->priorEmployeeId = $this->employeeId;
    }

    public function mount(?string $employee = null): void
    {
        $this->authorizeMoney('payroll.advance.manage');

        if ($employee !== null) {
            $this->employeePublicId = $employee;
        }

        $company = app(CompanyContext::class)->company();
        $this->currencyCode = $company->base_currency_code;
        $this->advanceDate = Carbon::now($company->timezone)->toDateString();
        $this->dueDate = Carbon::now($company->timezone)->toDateString();
        $this->requestKey = (string) Str::uuid();

        if ($this->employeePublicId !== null) {
            $emp = Employee::where('company_id', $this->pageCompanyId)->when(! $this->canMoney('payroll.salary.view'), fn ($q) => $q->select(app(PayrollReadService::class)->identityColumns()))
                ->where('public_id', $this->employeePublicId)
                ->first();
            if ($emp !== null) {
                $this->employeeId = $emp->id;
                if ($this->canMoney('payroll.salary.view') && $emp->salary_currency_code) {
                    $this->currencyCode = $emp->salary_currency_code;
                    $this->loadedSalaryCurrency = true;
                }
            }
        }

        $this->updatedCurrencyCode();
    }

    public function updatedCurrencyCode(): void
    {
        if ($this->currencyCode === $this->priorCurrency) {
            return;
        }

        if ($this->priorCurrency !== null && $this->loadedSalaryCurrency && $this->canMoney('payroll.salary.view')) {
            $this->loadedSalaryCurrency = false;
        }
        $this->resetValidation('exchangeRate');
        $this->resetExchangeRate();
        $this->updatedPaymentMethod();
    }

    public function updatedEmployeeId(): void
    {
        if ($this->priorEmployeeId !== $this->employeeId) {
            $this->resetValidation(['employeeId', 'exchangeRate']);
            $this->resetExchangeRate();
        }
    }

    private function resetExchangeRate(): void
    {
        $company = app(CompanyContext::class)->company();
        if ($this->currencyCode === $company->base_currency_code) {
            $this->exchangeRate = '1';
        } else {
            $this->exchangeRate = '';
        }
    }

    private function checkDraftAccess(): void
    {
        if (! $this->loadedSalaryCurrency || $this->canMoney('payroll.salary.view')) {
            return;
        }

        $this->loadedSalaryCurrency = false;
        $this->currencyCode = app(CompanyContext::class)->company()->base_currency_code;
        $this->exchangeRate = '1';
        $this->moneyAccountId = $this->drawnMoneyAccountId = null;
        $this->reviewRequired = true;
    }

    public function reviewAdvance(): void
    {
        $this->authorizeMoney('payroll.advance.manage');
        $this->reviewRequired = false;
    }

    public function save(): void
    {
        $this->authorizeMoney('payroll.advance.manage');
        $this->checkDraftAccess();
        if ($this->checkRecorded || $this->reviewRequired) {
            return;
        }

        if ($this->currencyCode === app(CompanyContext::class)->company()->base_currency_code) {
            $this->exchangeRate = '1';
        }
        if ($this->paymentMethod === 'check') {
            $this->authorizeMoney('money.check.outgoing.manage');
        }
        $this->requireReviewedAccount();

        $rules = [
            'employeeId' => ['required', 'integer', Rule::exists('employees', 'id')->where('company_id', $this->pageCompanyId)],
            'advanceDate' => 'required|date_format:Y-m-d',
            'amount' => 'required|numeric|gt:0',
            'currencyCode' => 'required|string|size:3',
            'exchangeRate' => ['required', new PayrollExchangeRate],
            'paymentMethod' => 'required|in:cash,bank,check',
            'notes' => 'nullable|string|max:2000',
        ];

        if ($this->paymentMethod === 'check') {
            $rules['checkNumber'] = 'required|string|max:64';
            $rules['dueDate'] = 'required|date_format:Y-m-d';
            $rules['drawnMoneyAccountId'] = ['required', 'integer', Rule::exists('money_accounts', 'id')->where('company_id', $this->pageCompanyId)];
        } else {
            $rules['moneyAccountId'] = ['required', 'integer', Rule::exists('money_accounts', 'id')->where('company_id', $this->pageCompanyId)];
        }

        $this->validate($rules, attributes: [
            ...$this->paymentAttributes(),
            'employeeId' => __('payroll.employee'),
            'advanceDate' => __('payroll.advance_date'),
        ]);

        $company = app(CompanyContext::class)->company();
        $user = auth()->user();

        try {
            if ($this->paymentMethod === 'check') {
                $check = app(IssueCheckAction::class)->execute($company, $user, [
                    'source_type' => 'employee_advance',
                    'employee_id' => $this->employeeId,
                    'amount' => $this->amount,
                    'currency_code' => $this->currencyCode,
                    'exchange_rate' => $this->exchangeRate,
                    'date' => $this->advanceDate,
                    'due_date' => $this->dueDate,
                    'check_number' => $this->checkNumber,
                    'bank_name' => $this->bankName ?: 'Bank',
                    'money_account_id' => $this->drawnMoneyAccountId,
                    'notes' => $this->notes,
                    'idempotency_key' => $this->requestKey,
                ]);

                if (! $this->canMoney('money.check.view')) {
                    $this->checkRecorded = true;

                    return;
                }

                session()->flash('success', __('payroll.advance_check_success'));
                $this->redirect(route('money.checks.show', $check->public_id), navigate: true);

                return;
            }

            $advance = app(PostEmployeeAdvanceAction::class)->execute($company, $user, [
                'employee_id' => $this->employeeId,
                'amount' => $this->amount,
                'currency_code' => $this->currencyCode,
                'exchange_rate' => $this->exchangeRate,
                'advance_date' => $this->advanceDate,
                'payment_method' => $this->paymentMethod,
                'money_account_id' => $this->moneyAccountId,
                'notes' => $this->notes,
                'idempotency_key' => $this->requestKey,
            ]);

            $this->finishForEmployee((int) $this->employeeId, 'payroll.advance_success');
        } catch (IdempotencyConflictException) {
            $this->addError('payment', __('payroll.review_previous'));
        } catch (\InvalidArgumentException|MathException|ModelNotFoundException) {
            $this->addError('payment', __('payroll.review_advance'));
        }
    }

    public function render(): View
    {
        $this->authorizeMoney('payroll.advance.manage');
        if ($this->checkRecorded) {
            return view('livewire.pages.money.payment-recorded', [
                'createRoute' => 'payroll.advances.create',
                'createLabel' => __('payroll.create_advance'),
            ]);
        }

        $this->checkDraftAccess();
        $employees = Employee::where('company_id', $this->pageCompanyId)
            ->select(app(PayrollReadService::class)->identityColumns())
            ->where('active', true)
            ->orderBy('name')
            ->get();

        $currencies = CompanyCurrency::where('company_id', $this->pageCompanyId)
            ->where('enabled', true)
            ->get();

        return view('livewire.pages.payroll.employee-advance-form', [
            'baseCurrency' => app(CompanyContext::class)->company()->base_currency_code,
            'employees' => $employees,
            'paymentMethods' => $this->outgoingPaymentMethods(),
            'currencies' => $currencies,
            'accounts' => $this->settlementAccounts()->get(),
            'currencyChanged' => $this->priorCurrency !== null && $this->priorCurrency !== $this->currencyCode,
        ]);
    }
}
