<?php

declare(strict_types=1);

namespace App\Livewire\Pages\Sales\Settings;

use App\Actions\Sales\CreateMoneyAccountAction;
use App\Actions\Sales\UpdateMoneyAccountAction;
use App\Livewire\Concerns\HasTablePageSize;
use App\Models\MoneyAccount;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class MoneyAccountSettings extends Component
{
    use HasTablePageSize;
    use WithPagination;

    #[Locked]
    public int $settingsCompanyId;

    public bool $showFormModal = false;

    public ?int $editingAccountId = null;

    public string $account_type = MoneyAccount::TYPE_CASH;

    public string $name_ar = '';

    public ?string $name_en = null;

    public string $currency_code = 'ILS';

    public ?string $bank_name = null;

    public ?string $account_number = null;

    public ?string $iban = null;

    public int $sort_order = 0;

    public bool $is_active = true;

    public function mount(CompanyContext $context): void
    {
        $this->settingsCompanyId = (int) $context->companyId();
        $user = auth()->user();
        $this->authorizeSettings();

        $company = $context->company();
        $this->currency_code = $company->base_currency_code;
    }

    public function newAccount(): void
    {
        $this->authorizeSettings();
        $company = app(CompanyContext::class)->company();

        $this->editingAccountId = null;
        $this->account_type = MoneyAccount::TYPE_CASH;
        $this->name_ar = '';
        $this->name_en = null;
        $this->currency_code = $company->base_currency_code;
        $this->bank_name = null;
        $this->account_number = null;
        $this->iban = null;
        $this->sort_order = 0;
        $this->is_active = true;

        $this->showFormModal = true;
    }

    public function editAccount(int $id): void
    {
        $this->authorizeSettings();
        $company = app(CompanyContext::class)->company();
        $acc = MoneyAccount::where('company_id', $company->id)->findOrFail($id);

        $this->editingAccountId = $acc->id;
        $this->account_type = $acc->account_type;
        $this->name_ar = $acc->name_ar;
        $this->name_en = $acc->name_en;
        $this->currency_code = $acc->currency_code;
        $this->bank_name = $acc->bank_name;
        $this->account_number = $acc->account_number;
        $this->iban = $acc->iban;
        $this->sort_order = (int) $acc->sort_order;
        $this->is_active = (bool) $acc->is_active;

        $this->showFormModal = true;
    }

    public function save(CreateMoneyAccountAction $createAction): void
    {
        $this->authorizeSettings();
        $company = app(CompanyContext::class)->company();
        $user = auth()->user();

        $enabledCurrencies = $company->currencies()->where('enabled', true)->pluck('currency_code')->all();

        // A new account can switch back to cash while the bank fields still hold draft values.
        $newCash = $this->editingAccountId === null && $this->account_type === MoneyAccount::TYPE_CASH;
        $validated = $this->validate([
            'account_type' => ['required', 'string', 'in:cash,bank'],
            'name_ar' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'currency_code' => ['required', 'string', Rule::in($enabledCurrencies)],
            'bank_name' => [Rule::excludeIf($newCash), 'nullable', 'string', 'max:255'],
            'account_number' => [Rule::excludeIf($newCash), 'nullable', 'string', 'max:'.MoneyAccount::BANK_IDENTIFIER_LIMIT],
            'iban' => [Rule::excludeIf($newCash), 'nullable', 'string', 'max:'.MoneyAccount::BANK_IDENTIFIER_LIMIT],
            'sort_order' => ['required', 'integer', 'min:0'],
            'is_active' => ['boolean'],
        ]);

        if ($this->editingAccountId !== null) {
            $acc = MoneyAccount::where('company_id', $company->id)->findOrFail($this->editingAccountId);
            app(UpdateMoneyAccountAction::class)->execute($company, $user, $acc->id, [
                'account_type' => $this->account_type,
                'currency_code' => $this->currency_code,
                'name_ar' => trim($this->name_ar),
                'name_en' => $this->name_en ? trim($this->name_en) : null,
                'bank_name' => $this->bank_name,
                'account_number' => $this->account_number,
                'iban' => $this->iban,
                'sort_order' => $this->sort_order,
                'is_active' => $this->is_active,
            ]);
            session()->flash('success', __('sales.updated_successfully'));
        } else {
            $createAction->execute($company, $user, [
                'account_type' => $this->account_type,
                'name_ar' => trim($this->name_ar),
                'name_en' => $this->name_en ? trim($this->name_en) : null,
                'currency_code' => $this->currency_code,
                'bank_name' => $validated['bank_name'] ?? null,
                'account_number' => $validated['account_number'] ?? null,
                'iban' => $validated['iban'] ?? null,
                'sort_order' => $this->sort_order,
                'is_active' => $this->is_active,
            ]);
            session()->flash('success', __('sales.created_successfully'));
        }

        $this->showFormModal = false;
    }

    private function authorizeSettings(): void
    {
        try {
            DB::transaction(function (): void {
                app(SalesActorGuard::class)->lockAndAuthorize(
                    $this->settingsCompanyId, auth()->user(), 'settings.money_accounts.manage');
            });
        } catch (AuthorizationException $e) {
            abort(403);
        }
    }

    public function render(CompanyContext $context): View
    {
        $this->authorizeSettings();
        $company = $context->company();
        $accounts = MoneyAccount::with('ledgerAccount')
            ->where('company_id', $company->id)
            ->orderBy('sort_order')
            ->orderBy('id')->paginate($this->tablePageSize());

        $currencies = $company->currencies()->where('enabled', true)->get();

        return view('livewire.pages.sales.settings.money-account-settings', [
            'accounts' => $accounts,
            'currencies' => $currencies,
        ]);
    }
}
