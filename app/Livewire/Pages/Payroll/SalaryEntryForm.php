<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Payroll;

use App\Actions\Payroll\PostSalaryEntryAction;
use App\Domain\Sales\Formatters\SalesMoneyFormatter;
use App\Exceptions\IdempotencyConflictException;
use App\Livewire\Pages\Payroll\Concerns\CompletesPayrollForms;
use App\Livewire\Pages\Payroll\Concerns\PreviewsAllocations;
use App\Models\CompanyCurrency;
use App\Models\Employee;
use App\Rules\PayrollExchangeRate;
use App\Services\Payroll\PayrollReadService;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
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
class SalaryEntryForm extends Component
{
    use CompletesPayrollForms;
    use PreviewsAllocations;

    #[Locked]
    public string $requestKey;

    #[Url(as: 'employee')]
    public ?string $employeePublicId = null;

    public ?int $employeeId = null;

    public string $recognitionDate = '';

    public string $periodStart = '';

    public string $periodEnd = '';

    public string $currencyCode = '';

    public string $exchangeRate = '1';

    #[Locked]
    public bool $loadedSalaryDefaults = false;

    #[Locked]
    public bool $loadedSalaryCurrency = false;

    #[Locked]
    public bool $reviewRequired = false;

    // A debounced manual edit may have completed before the employee change.
    #[Locked]
    public bool $salarySelected = false;

    public string $baseSalary = '';

    public string $bonus = '0.00';

    public string $deduction = '0.00';

    public string $notes = '';

    /** @var array<int, string> */
    public array $advanceAllocations = [];

    private bool $hadAdvanceSelection = false;

    private bool $hadSalaryCurrency = false;

    private bool $hadSalaryDefaults = false;

    private bool $currencySelected = false;

    private ?int $priorEmployeeId = null;

    private ?string $priorCurrency = null;

    public function hydrate(): void
    {
        if ($this->baseSalary === '') {
            $this->salarySelected = false;
        }
        $this->hadSalaryCurrency = $this->loadedSalaryCurrency;
        $this->hadSalaryDefaults = $this->loadedSalaryDefaults;
        $this->hadAdvanceSelection = $this->advanceAllocations !== [];
        $this->priorEmployeeId = $this->employeeId;
        $this->priorCurrency = $this->currencyCode;
    }

    public function mount(?string $employee = null): void
    {
        $this->authorizeMoney('payroll.salary.post');

        if ($employee !== null) {
            $this->employeePublicId = $employee;
        }

        $company = app(CompanyContext::class)->company();
        $this->currencyCode = $company->base_currency_code;
        $now = Carbon::now($company->timezone);
        $this->recognitionDate = $now->toDateString();
        $this->periodStart = $now->startOfMonth()->toDateString();
        $this->periodEnd = $now->endOfMonth()->toDateString();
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
                if ($this->canMoney('payroll.salary.view') && $emp->default_salary) {
                    $this->baseSalary = SalesMoneyFormatter::formatMoneyInput((string) $emp->default_salary);
                    $this->loadedSalaryDefaults = true;
                }
            }
        }

        $this->updatedCurrencyCode();
    }

    // Livewire stages every field before running the updated hooks. A typed value
    // takes priority over an employee default in either order of the same request.
    public function updatingCurrencyCode(string $value): void
    {
        $this->currencySelected = true;
        if ($value !== $this->currencyCode) {
            $this->loadedSalaryCurrency = false;
        }
    }

    public function updatingBaseSalary(): void
    {
        $this->salarySelected = true;
    }

    public function updatedEmployeeId(): void
    {
        if ($this->employeeId === $this->priorEmployeeId) {
            return;
        }

        $this->resetAdvances();
        $this->resetValidation(['employeeId', 'advanceAllocations.*', 'salary']);
        if ($this->loadedSalaryDefaults && ! $this->salarySelected) {
            $this->baseSalary = '';
        }
        $this->loadedSalaryDefaults = false;
        if ($this->canMoney('payroll.salary.view')) {
            $employee = Employee::where('company_id', $this->pageCompanyId)->find($this->employeeId);
            if (! $this->currencySelected && $employee?->salary_currency_code) {
                $this->currencyCode = $employee->salary_currency_code;
                $this->loadedSalaryCurrency = true;
            }
            if (! $this->salarySelected && $employee?->default_salary
                && ($employee->salary_currency_code === null || $this->currencyCode === $employee->salary_currency_code)) {
                $this->baseSalary = SalesMoneyFormatter::formatMoneyInput((string) $employee->default_salary);
                $this->loadedSalaryDefaults = true;
            }
        }
        $this->updatedCurrencyCode();
    }

    public function updatedCurrencyCode(): void
    {
        if ($this->currencyCode === $this->priorCurrency) {
            return;
        }

        $this->resetValidation(['exchangeRate', 'advanceAllocations.*', 'salary']);
        $company = app(CompanyContext::class)->company();
        if ($this->currencyCode === $company->base_currency_code) {
            $this->exchangeRate = '1';
        } else {
            $this->exchangeRate = '';
        }
        $this->resetAdvances();
    }

    private function resetAdvances(): void
    {
        // Livewire applies the whole batch before the first updated hook. This
        // includes a first allocation that was not present at hydration time.
        $this->hadAdvanceSelection = $this->hadAdvanceSelection || $this->advanceAllocations !== [];
        $this->advanceAllocations = [];
    }

    public function reviewSalary(): void
    {
        $this->authorizeMoney('payroll.salary.post');
        $this->reviewRequired = false;
    }

    public function save(): void
    {
        $this->authorizeMoney('payroll.salary.post');
        $this->checkDraftAccess();
        // The operator has not yet seen the recalculation if Save was in
        // the same request as a change of employee or currency.
        $employeeChanged = $this->priorEmployeeId !== $this->employeeId;
        $currencyChanged = $this->priorCurrency !== $this->currencyCode;
        $inheritedTerms = $employeeChanged && ($this->loadedSalaryDefaults
            || ($currencyChanged && $this->loadedSalaryCurrency && ! $this->currencySelected));
        $lostAdvance = $this->hadAdvanceSelection && $this->advanceAllocations === []
            && ($employeeChanged || $currencyChanged);
        if ($inheritedTerms || $lostAdvance) {
            $this->reviewRequired = true;
        }
        if ($this->reviewRequired) {
            return;
        }

        if ($this->currencyCode === app(CompanyContext::class)->company()->base_currency_code) {
            $this->exchangeRate = '1';
        }

        $this->validate([
            'employeeId' => ['required', 'integer', Rule::exists('employees', 'id')->where('company_id', $this->pageCompanyId)],
            'recognitionDate' => 'required|date_format:Y-m-d',
            'periodStart' => 'required|date_format:Y-m-d',
            'periodEnd' => 'required|date_format:Y-m-d|after_or_equal:periodStart',
            'currencyCode' => 'required|string|size:3',
            'exchangeRate' => ['required', new PayrollExchangeRate],
            'baseSalary' => 'required|numeric|gte:0',
            'bonus' => 'nullable|numeric|gte:0',
            'deduction' => 'nullable|numeric|gte:0',
            'notes' => 'nullable|string|max:2000',
            'advanceAllocations' => 'array',
            'advanceAllocations.*' => 'nullable|numeric|gte:0',
        ], attributes: [
            'employeeId' => __('payroll.employee'),
            'recognitionDate' => __('payroll.recognition_date'),
            'periodStart' => __('payroll.period_start'),
            'periodEnd' => __('payroll.period_end'),
            'currencyCode' => __('payroll.currency'),
            'exchangeRate' => __('validation.attributes.exchange_rate'),
            'baseSalary' => __('payroll.base_salary'),
            'bonus' => __('payroll.bonus'),
            'advanceAllocations.*' => __('payroll.allocate_advance'),
        ]);

        $advancesPayload = [];
        foreach ($this->advanceAllocations as $advId => $allocatedAmt) {
            if (trim((string) $allocatedAmt) !== '' && BigDecimal::of($allocatedAmt)->isPositive()) {
                $advancesPayload[] = [
                    'advance_id' => (int) $advId,
                    'allocated_amount' => (string) $allocatedAmt,
                ];
            }
        }

        $company = app(CompanyContext::class)->company();
        $user = auth()->user();

        try {
            app(PostSalaryEntryAction::class)->execute($company, $user, [
                'employee_id' => $this->employeeId,
                'recognition_date' => $this->recognitionDate,
                'period_start' => $this->periodStart,
                'period_end' => $this->periodEnd,
                'currency_code' => $this->currencyCode,
                'exchange_rate' => $this->exchangeRate,
                'base_salary' => $this->baseSalary,
                'bonus' => $this->bonus ?: '0',
                'deduction' => $this->deduction ?: '0',
                'advances' => $advancesPayload,
                'notes' => $this->notes,
                'idempotency_key' => $this->requestKey,
            ]);

            $this->finishForEmployee((int) $this->employeeId, 'payroll.entry_success');
        } catch (IdempotencyConflictException) {
            $this->addError('salary', __('payroll.review_previous'));
        } catch (\InvalidArgumentException|MathException|ModelNotFoundException) {
            $this->addError('salary', __('payroll.review_salary'));
        }
    }

    private function checkDraftAccess(): bool
    {
        $canReadSalary = $this->canMoney('payroll.salary.view');
        $canReadAdvances = $this->canMoney('employees.view') && ($canReadSalary || $this->canMoney('payroll.advance.manage'));
        // Check both the displayed draft and the submitted fields. A batched update
        // may already have cleared the old allocations before save() runs.
        if (! $canReadAdvances && ($this->hadAdvanceSelection || $this->advanceAllocations !== [])) {
            $this->reviewRequired = true;
            $this->advanceAllocations = [];
            $this->resetValidation('advanceAllocations.*');
        }
        $inheritedSalary = $this->hadSalaryDefaults || $this->loadedSalaryDefaults;
        if (! $canReadSalary && ($inheritedSalary || $this->hadSalaryCurrency || $this->loadedSalaryCurrency)) {
            $this->reviewRequired = true;
            $this->currencyCode = app(CompanyContext::class)->company()->base_currency_code;
            $this->exchangeRate = '1';
            if ($inheritedSalary) {
                $this->baseSalary = '';
                $this->salarySelected = false;
                $this->bonus = '0';
                $this->deduction = '0';
            }
            $this->advanceAllocations = [];
            $this->loadedSalaryDefaults = false;
            $this->loadedSalaryCurrency = false;
        }

        return $canReadAdvances;
    }

    public function render(): View
    {
        $this->authorizeMoney('payroll.salary.post');

        $canReadAdvances = $this->checkDraftAccess();
        $employees = Employee::where('company_id', $this->pageCompanyId)->select(app(PayrollReadService::class)->identityColumns())
            ->where('active', true)
            ->orderBy('name')
            ->get();

        $currencies = CompanyCurrency::where('company_id', $this->pageCompanyId)
            ->where('enabled', true)
            ->get();

        $availableAdvances = [];
        $emp = $employees->find($this->employeeId);
        if ($emp !== null && $canReadAdvances) {
            $positions = app(PayrollReadService::class)->advancePositions($emp, auth()->user());
            $availableAdvances = array_filter($positions, fn ($p) => $p['is_available'] && $p['currency_code'] === $this->currencyCode);
        }

        [$availableAdvances, $applied] = $this->previewAllocations(
            $availableAdvances, $this->advanceAllocations, 'advance', 'remaining_amount'
        );

        $earned = $netPayable = null;
        $base = $this->baseSalary === '' ? null : $this->previewAmount($this->baseSalary);
        $bonus = $this->previewAmount($this->bonus);
        $deduction = $this->previewAmount($this->deduction);
        if ($base !== null && $bonus !== null && $deduction !== null) {
            $earned = $base->plus($bonus)->minus($deduction);
            $netPayable = $applied === null ? null : $earned->minus($applied);
        }

        return view('livewire.pages.payroll.salary-entry-form', [
            'baseCurrency' => app(CompanyContext::class)->company()->base_currency_code,
            'employees' => $employees,
            'currencies' => $currencies,
            'availableAdvances' => $availableAdvances,
            'canReadAdvances' => $canReadAdvances,
            'currencyChanged' => $this->priorCurrency !== null && $this->priorCurrency !== $this->currencyCode,
            'previewEarned' => $earned,
            'previewApplied' => $applied,
            'previewNetPayable' => $netPayable,
        ]);
    }
}
