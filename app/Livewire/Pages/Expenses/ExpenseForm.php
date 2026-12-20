<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Expenses;

use App\Actions\Expenses\PostExpenseAction;
use App\Actions\Money\IssueCheckAction;
use App\Exceptions\IdempotencyConflictException;
use App\Livewire\Pages\Expenses\Concerns\SelectsOutgoingAccount;
use App\Livewire\Pages\Money\Concerns\AuthorizesMoneyPages;
use App\Models\Check;
use App\Models\CompanyCurrency;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Vendor;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\Exception\MathException;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('layouts.app')]
class ExpenseForm extends Component
{
    use AuthorizesMoneyPages;
    use SelectsOutgoingAccount;
    use WithFileUploads;

    #[Locked]
    public ?string $completionMessage = null;

    #[Locked]
    public string $requestKey;

    public ?int $categoryId = null;

    public string $classification = 'operating';

    public string $description = '';

    public string $expenseDate = '';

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

    // Optional Payee / Vendor
    public ?int $vendorId = null;

    public string $payeeName = '';

    public string $notes = '';

    public mixed $attachment = null;

    public function mount(): void
    {
        $this->authorizeMoney('money.expense.manage');

        $company = app(CompanyContext::class)->company();
        $this->currencyCode = $company->base_currency_code;
        $this->expenseDate = Carbon::now($company->timezone)->toDateString();
        $this->dueDate = Carbon::now($company->timezone)->toDateString();
        $this->requestKey = (string) Str::uuid();

        // Default to first active category
        $firstCat = ExpenseCategory::where('company_id', $this->pageCompanyId)
            ->where('active', true)
            ->orderBy('id')
            ->first();
        if ($firstCat !== null) {
            $this->categoryId = $firstCat->id;
        }

        $this->moneyAccountId = $this->settlementAccounts()->value('id');
    }

    public function updatedAttachment(): void
    {
        $this->resetValidation('attachment');
    }

    public function discardAttachment(): bool
    {
        $this->authorizeMoney('money.expense.manage');
        $this->attachment = null;
        $this->resetValidation('attachment');

        return true;
    }

    public function updatedCurrencyCode(): void
    {
        if ($this->currencyCode === $this->priorCurrency) {
            return;
        }

        $this->resetValidation('exchangeRate');
        $company = app(CompanyContext::class)->company();
        if ($this->currencyCode === $company->base_currency_code) {
            $this->exchangeRate = '1';
        } else {
            $this->exchangeRate = '';
        }

        $this->updatedPaymentMethod();
    }

    public function save(): void
    {
        $this->authorizeMoney('money.expense.manage');
        if ($this->completionMessage !== null) {
            return;
        }

        if ($this->currencyCode === app(CompanyContext::class)->company()->base_currency_code) {
            $this->exchangeRate = '1';
        }
        if ($this->paymentMethod === 'check') {
            $this->authorizeMoney('money.check.outgoing.manage');
        }
        $this->requireReviewedAccount();

        $vendorRule = Rule::exists('vendors', 'id')->where('company_id', $this->pageCompanyId);
        $categoryRule = Rule::exists('expense_categories', 'id')->where('company_id', $this->pageCompanyId);
        $requests = $this->paymentMethod === 'check' ? Check::query() : Expense::query();
        $recordedRequest = $requests->where('company_id', $this->pageCompanyId)
            ->where('created_by', auth()->id())
            ->where('idempotency_key', $this->requestKey)->exists();
        // Historical retries must reach canonical payload comparison even after archival.
        if (! $recordedRequest) {
            $vendorRule->where('status', 'active')->whereNull('deleted_at');
            $categoryRule->where('active', true)->whereNull('deleted_at');
        }

        $rules = [
            'categoryId' => ['required', 'integer', $categoryRule],
            'classification' => 'required|in:operating,landed_cost',
            'description' => 'required|string|max:500',
            'expenseDate' => 'required|date_format:Y-m-d',
            'amount' => 'required|numeric|gt:0',
            'currencyCode' => 'required|string|size:3',
            'exchangeRate' => 'required|numeric|gt:0',
            'paymentMethod' => 'required|in:cash,bank,check',
            'vendorId' => ['nullable', 'integer', $vendorRule],
            'payeeName' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
            'attachment' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ];

        if ($this->paymentMethod === 'check') {
            $rules['checkNumber'] = 'required|string|max:64';
            $rules['dueDate'] = 'required|date_format:Y-m-d';
            $rules['drawnMoneyAccountId'] = ['required', 'integer', Rule::exists('money_accounts', 'id')->where('company_id', $this->pageCompanyId)];
        } else {
            $rules['moneyAccountId'] = ['required', 'integer', Rule::exists('money_accounts', 'id')->where('company_id', $this->pageCompanyId)];
        }

        $this->validate($rules, [
            'categoryId.exists' => __('expenses.category_unavailable'),
            'vendorId.exists' => __('expenses.vendor_unavailable'),
            'attachment.mimes' => __('expenses.attachment_hint'),
            'attachment.max' => __('expenses.attachment_hint'),
        ], [
            ...$this->paymentAttributes(),
            'vendorId' => __('expenses.vendor'),
            'categoryId' => __('expenses.category'),
            'classification' => __('expenses.classification'),
            'expenseDate' => __('expenses.expense_date'),
            'description' => __('expenses.description'),
            'payeeName' => __('expenses.payee'),
            'attachment' => __('expenses.attachment'),
        ]);
        if ($this->classification === 'landed_cost') {
            $this->authorizeMoney('purchasing.cost.view');
            $this->authorizeMoney('purchasing.landed_cost.manage');
        }

        $attachmentPath = null;
        $attachmentName = null;
        $attachmentMime = null;
        $attachmentSize = null;

        $attachmentOwned = false;
        $company = app(CompanyContext::class)->company();
        $user = auth()->user();

        try {
            if ($this->attachment !== null) {
                $attachmentName = $this->attachment->getClientOriginalName();
                $attachmentMime = $this->attachment->getMimeType();
                $attachmentSize = $this->attachment->getSize();
                $attachmentPath = "expenses/{$this->pageCompanyId}/".Str::uuid().'.'.$this->attachment->extension();
                $this->attachment->storeAs("expenses/{$this->pageCompanyId}", basename($attachmentPath), 'local');
            }

            $attachmentMetadata = [
                'attachment_path' => $attachmentPath,
                'attachment_name' => $attachmentName,
                'attachment_mime' => $attachmentMime,
                'attachment_size' => $attachmentSize,
            ];

            if ($this->paymentMethod === 'check') {
                // Check request identity includes attachment metadata. Preserve the
                // original attachment on retries; the action still validates every
                // financial intent field and the existing canonical Check history.
                $existingCheck = Check::where('company_id', $company->id)
                    ->where('idempotency_key', $this->requestKey)->first();
                if ($existingCheck !== null) {
                    $existingExpense = Expense::where('company_id', $company->id)
                        ->where('check_id', $existingCheck->id)->sole();
                    $attachmentMetadata = $existingExpense->only(array_keys($attachmentMetadata));
                }
                $check = app(IssueCheckAction::class)->execute($company, $user, [
                    'source_type' => 'expense',
                    'category_id' => $this->categoryId,
                    'amount' => $this->amount,
                    'currency_code' => $this->currencyCode,
                    'exchange_rate' => $this->exchangeRate,
                    'date' => $this->expenseDate,
                    'due_date' => $this->dueDate,
                    'check_number' => $this->checkNumber,
                    'bank_name' => $this->bankName ?: 'Bank',
                    'money_account_id' => $this->drawnMoneyAccountId,
                    'vendor_id' => $this->vendorId,
                    'payee_name' => $this->payeeName,
                    'classification' => $this->classification,
                    'description' => $this->description,
                    'notes' => $this->notes,
                    ...$attachmentMetadata,
                    'idempotency_key' => $this->requestKey,
                ]);

                if ((int) $check->company_id !== (int) $company->id) {
                    throw new \LogicException('Expense Check Company mismatch.');
                }
                $expense = Expense::where('company_id', $company->id)->where('check_id', $check->id)->sole();
                $attachmentOwned = $attachmentPath !== null && $expense->attachment_path === $attachmentPath;

                if (! $this->canMoney('money.check.view') || ! $this->canMoney('money.expense.view')) {
                    $this->completionMessage = 'money.check_recorded';

                    return;
                }

                session()->flash('success', __('expenses.created_successfully'));
                $this->redirect(route('money.checks.show', $check->public_id), navigate: true);

                return;
            }

            $expense = app(PostExpenseAction::class)->execute($company, $user, [
                'category_id' => $this->categoryId,
                'amount' => $this->amount,
                'currency_code' => $this->currencyCode,
                'exchange_rate' => $this->exchangeRate,
                'expense_date' => $this->expenseDate,
                'payment_method' => $this->paymentMethod,
                'money_account_id' => $this->moneyAccountId,
                'vendor_id' => $this->vendorId,
                'payee_name' => $this->payeeName,
                'classification' => $this->classification,
                'description' => $this->description,
                'notes' => $this->notes,
                'attachment_path' => $attachmentPath,
                'attachment_name' => $attachmentName,
                'attachment_mime' => $attachmentMime,
                'attachment_size' => $attachmentSize,
                'idempotency_key' => $this->requestKey,
            ]);

            if ((int) $expense->company_id !== (int) $company->id) {
                throw new \LogicException('Expense Company mismatch.');
            }
            $attachmentOwned = $attachmentPath !== null && $expense->attachment_path === $attachmentPath;

            if (! $this->canMoney('money.expense.view')) {
                $this->completionMessage = 'expenses.created_successfully';

                return;
            }

            session()->flash('success', __('expenses.created_successfully'));
            $this->redirect(route('expenses.show', $expense->public_id), navigate: true);
        } catch (IdempotencyConflictException) {
            $this->addError('payment', __('expenses.review_previous'));
        } catch (\InvalidArgumentException|MathException|ModelNotFoundException) {
            $this->addError('payment', __('expenses.review_payment'));
        } finally {
            // Delete only this attempt's upload, never a previously owned file.
            // Unexpected exceptions propagate after this ownership cleanup.
            if ($attachmentPath !== null && ! $attachmentOwned) {
                Storage::disk('local')->delete($attachmentPath);
            }
        }
    }

    public function render(): View
    {
        $this->authorizeMoney('money.expense.manage');
        if ($this->completionMessage !== null) {
            return view('livewire.pages.money.payment-recorded', [
                'message' => $this->completionMessage,
                'createRoute' => 'expenses.create',
                'createLabel' => __('expenses.create_expense'),
            ]);
        }

        $categories = ExpenseCategory::where('company_id', $this->pageCompanyId)
            ->where('active', true)
            ->orderBy('name_ar')
            ->get();

        $currencies = CompanyCurrency::where('company_id', $this->pageCompanyId)
            ->where('enabled', true)
            ->get();

        $vendors = Vendor::where('company_id', $this->pageCompanyId)
            ->where('status', 'active')
            ->orderBy('name_ar')
            ->get();

        return view('livewire.pages.expenses.expense-form', [
            'baseCurrency' => app(CompanyContext::class)->company()->base_currency_code,
            'paymentMethods' => $this->outgoingPaymentMethods(),
            'categories' => $categories,
            'currencies' => $currencies,
            'vendors' => $vendors,
            'accounts' => $this->settlementAccounts()->get(),
            'currencyChanged' => $this->priorCurrency !== null && $this->priorCurrency !== $this->currencyCode,
            'canViewExpenses' => $this->canMoney('money.expense.view'),
            'canLandedCost' => $this->canMoney('purchasing.cost.view') && $this->canMoney('purchasing.landed_cost.manage'),
        ]);
    }
}
