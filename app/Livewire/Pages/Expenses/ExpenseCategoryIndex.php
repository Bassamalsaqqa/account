<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Expenses;

use App\Actions\Expenses\CreateExpenseCategoryAction;
use App\Livewire\Concerns\HasTablePageSize;
use App\Livewire\Pages\Money\Concerns\AuthorizesMoneyPages;
use App\Models\ExpenseCategory;
use App\Models\LedgerAccount;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class ExpenseCategoryIndex extends Component
{
    use AuthorizesMoneyPages;
    use HasTablePageSize;
    use WithPagination;

    public string $nameAr = '';

    public string $nameEn = '';

    public string $code = '';

    public ?int $ledgerAccountId = null;

    public bool $active = true;

    public function mount(): void
    {
        $this->authorizeMoney('money.expense.manage');

        $this->ledgerAccountId = $this->onlyLedgerAccountId();
    }

    /** @return Builder<LedgerAccount> */
    private function ledgerAccounts(): Builder
    {
        $parent = LedgerAccount::where('company_id', $this->pageCompanyId)
            ->where('system_key', 'operating_expense_parent')->where('active', true);

        return LedgerAccount::where('company_id', $this->pageCompanyId)
            ->where('account_type', 'expense')
            ->where('normal_balance', 'debit')->where('is_control', false)->where('active', true)
            ->whereIn('parent_id', $parent->select('id'));
    }

    private function onlyLedgerAccountId(): ?int
    {
        $ids = $this->ledgerAccounts()->limit(2)->pluck('id');

        return $ids->count() === 1 ? $ids->first() : null;
    }

    public function createCategory(): void
    {
        $this->authorizeMoney('money.expense.manage');

        $this->validate([
            'nameAr' => 'required|string|max:128',
            'nameEn' => 'nullable|string|max:128',
            'code' => 'required|string|max:32',
            'ledgerAccountId' => ['required', 'integer', Rule::exists('ledger_accounts', 'id')->where('company_id', $this->pageCompanyId)],
        ], attributes: [
            'nameAr' => __('expenses.name_ar'),
            'nameEn' => __('expenses.name_en'),
            'code' => __('expenses.code'),
            'ledgerAccountId' => __('expenses.ledger_account'),
        ]);

        try {
            app(CreateExpenseCategoryAction::class)->execute(
                app(CompanyContext::class)->company(),
                auth()->user(),
                [
                    'name_ar' => $this->nameAr,
                    'name_en' => $this->nameEn,
                    'code' => $this->code,
                    'ledger_account_id' => $this->ledgerAccountId,
                    'active' => $this->active,
                ]
            );

            $this->nameAr = '';
            $this->nameEn = '';
            $this->code = '';
            $this->ledgerAccountId = $this->onlyLedgerAccountId();

            session()->flash('success', __('expenses.category_created'));
        } catch (\InvalidArgumentException|ModelNotFoundException $e) {
            $this->addError('ledgerAccountId', __('expenses.review_category'));
        }
    }

    public function render(): View
    {
        $this->authorizeMoney('money.expense.manage');

        $categories = ExpenseCategory::where('company_id', $this->pageCompanyId)
            ->with('ledgerAccount')
            ->orderBy('id')
            ->paginate($this->tablePageSize());

        $accounts = $this->ledgerAccounts()->orderBy('code')->get();

        return view('livewire.pages.expenses.expense-category-index', [
            'categories' => $categories,
            'accounts' => $accounts,
        ]);
    }
}
