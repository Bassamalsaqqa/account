<?php

declare(strict_types=1);

namespace App\Application\AI\Workflows;

use App\Actions\Expenses\PostExpenseAction;
use App\Actions\Money\PostMoneyTransferAction;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\Platform\SupportViewContext;
use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\LedgerAccount;
use App\Models\MoneyAccount;
use App\Models\MoneyTransfer;
use App\Services\Expenses\ExpenseLedger;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Money\EligibleMoneyAccounts;
use App\Services\Money\MoneyAccountLedger;
use App\Services\Money\MoneyActorGuard;
use App\Services\Money\MoneyTransferHistory;
use App\Services\Money\MoneyValues;
use App\Services\Phase7\Phase7History;
use App\Services\Sales\SalesActorGuard;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class ExpenseTransfer
{
    private const GRANTS = [
        'expense.cash' => ['money.expense.view', 'money.expense.manage'],
        'account.transfer' => ['money.transfer.view', 'money.transfer.create'],
    ];

    // Full labels only, including the two defaults provisioned by EnsurePhase7FoundationAction.
    private const DELIVERY_LABELS = ['توصيل', 'Delivery', 'delivery', 'خدمات التوصيل والشحن', 'Delivery & Shipping'];

    /** @param list<string> $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (! $viewOnly && $who->company->base_currency_code !== 'ILS') {
            return [];
        }

        return array_values(array_filter(array_keys(self::GRANTS),
            fn (string $kind) => $this->accountTypes($kind, $permissions, $viewOnly) !== []));
    }

    /** @param list<string> $permissions
     * @return list<string>
     */
    private function accountTypes(string $kind, array $permissions, bool $viewOnly): array
    {
        [$view, $create] = self::GRANTS[$kind];
        if (! in_array($view, $permissions, true) || (! $viewOnly && ! in_array($create, $permissions, true))) {
            return [];
        }
        $types = [];
        if (in_array('money.cash.view', $permissions, true)) {
            $types[] = MoneyAccount::TYPE_CASH;
        }
        if ($kind === 'account.transfer' && in_array('money.bank.view', $permissions, true)) {
            $types[] = MoneyAccount::TYPE_BANK;
        }

        return $types;
    }

    /** @return array{Company,list<string>} */
    private function authorize(AssistantIdentity $who, string $kind, bool $viewOnly = false): array
    {
        if (! isset(self::GRANTS[$kind]) || app(SupportViewContext::class)->active()) {
            throw new AuthorizationException;
        }
        $company = app(SalesActorGuard::class)->lockAndAuthorize($who->company->id, $who->actor, self::GRANTS[$kind][0]);
        $access = app(MoneyActorGuard::class)->allowedPermissions($company->id, [...self::GRANTS[$kind], 'money.cash.view', 'money.bank.view']);
        $types = $this->accountTypes($kind, array_keys(array_filter($access)), $viewOnly);
        if ($types === []) {
            throw new AuthorizationException;
        }

        return [$company, $types];
    }

    /** @return array<string,mixed>|null */
    public function prepare(AssistantIdentity $who, string $text): ?array
    {
        $input = ExpenseTransferText::parse($text);
        if ($input === null) {
            return null;
        }
        [$company, $types] = $this->authorize($who, $input->kind);
        // This review has no exchange-rate field. A rate of one is authoritative only for base currency.
        if ($company->base_currency_code !== 'ILS' || ($input->currency !== null && $input->currency !== $company->base_currency_code)) {
            throw new InvalidArgumentException;
        }
        $scale = app(CurrencyMinorUnitsResolver::class)->resolveFreshForCompany($company, $company->base_currency_code);
        $date = $input->date ?? now($company->timezone)->toDateString();
        $expense = $input->kind === 'expense.cash';
        $category = $expense ? $this->category($company, $input) : null;
        [$from, $to] = $this->accounts($company, $input, $types);
        $amount = (string) MoneyValues::amount($input->amount, $from->currency_code)->toScale(2);
        $other = $category ?? $to ?? throw new InvalidArgumentException;
        if (! Str::isUlid($from->public_id) || ! Str::isUlid($other->public_id)) {
            throw new InvalidArgumentException;
        }
        $fromLabel = $this->label($from, $input->account, $input);
        $otherLabel = $this->label($other, $input->counterparty, $input);
        $description = $expense ? $otherLabel : ($input->locale === 'ar' ? 'تحويل داخلي' : 'Internal transfer');

        return [
            'kind' => $input->kind,
            'terms' => [
                'direction' => $expense ? 'out' : 'transfer', 'amount' => $amount, 'currency' => $from->currency_code, 'date' => $date,
                'account' => ['id' => $from->public_id, 'label' => $fromLabel],
                'counterparty' => ['id' => $other->public_id, 'label' => $otherLabel],
                'description' => $description, 'allocations' => [], 'unallocated' => null,
            ],
            'private' => [
                'input' => ['locale' => $input->locale, 'amount' => $amount, 'currency' => $input->currency, 'date' => $date],
                'minor_units' => $scale,
                'account' => $from->only(['id', 'ledger_account_id', 'account_type', 'name_ar', 'name_en']),
                'counterparty' => $other->only(['id', 'ledger_account_id', $expense ? 'code' : 'account_type', 'name_ar', 'name_en']),
            ],
        ];
    }

    private function label(MoneyAccount|ExpenseCategory $record, string $name, ExpenseTransferText $input): string
    {
        if ($input->genericAccounts) {
            $name = $input->locale === 'en' && $record->name_en ? $record->name_en : $record->name_ar;
            if (preg_match('/[<>\p{C}\p{Zl}\p{Zp}]/u', $name) !== 0) {
                throw new InvalidArgumentException;
            }
        }

        return SaleCandidates::label($name, 120);
    }

    private function category(Company $company, ExpenseTransferText $input): ExpenseCategory
    {
        $names = $input->genericAccounts && in_array($input->counterparty, self::DELIVERY_LABELS, true)
            ? self::DELIVERY_LABELS : [$input->counterparty];
        $matches = ExpenseCategory::where('company_id', $company->id)->where('active', true)
            ->where(fn ($q) => $q->whereIn('name_en', $names)->orWhereIn('name_ar', $names))
            ->orderBy('id')->limit(2)->lockForUpdate()->get();
        $category = $matches->first();
        if ($matches->count() !== 1 || ! $category) {
            throw new InvalidArgumentException;
        }
        $exact = $input->genericAccounts
            ? in_array($category->displayName($input->locale), $names, true)
            : in_array($input->counterparty, [$category->name_ar, $category->name_en], true);
        if (! $exact) {
            throw new InvalidArgumentException;
        }

        $ledger = LedgerAccount::where('company_id', $company->id)->whereKey($category->ledger_account_id)->lockForUpdate()->first();
        $identity = str_replace(['_', '-'], ' ', $category->code.' '.$category->name_ar.' '.$category->name_en);
        if (! $ledger || $ledger->system_key === 'salary_expense'
            || preg_match('/\b(?:tax(?:es)?|vat|fees?|commissions?|payroll|salar(?:y|ies)|landed\s+costs?|attachments?|'
                .'(?:ال)?(?:ضريبة|ضرائب|رسوم|عمولة|عمولات|رواتب|راتب|مرفق|مرفقات))\b/iu', $identity) !== 0) {
            throw new InvalidArgumentException;
        }
        app(ExpenseLedger::class)->validate($ledger, true);

        return $category;
    }

    /** @param list<string> $types
     * @return array{MoneyAccount,MoneyAccount|null}
     */
    private function accounts(Company $company, ExpenseTransferText $input, array $types): array
    {
        $expense = $input->kind === 'expense.cash';
        $targets = $expense ? [$input->account] : [$input->account, $input->counterparty];
        if ($input->genericAccounts && array_diff($targets, $types)) {
            throw new AuthorizationException;
        }
        $query = app(EligibleMoneyAccounts::class)->query($company->id)->whereIn('account_type', $types);
        // An omitted currency must leave every eligible drawer or bank in the locked candidate set.
        if ($input->currency !== null) {
            $query->where('currency_code', $input->currency);
        }
        if (! $input->genericAccounts) {
            $query->where(fn ($q) => $q->whereIn('name_ar', $targets)->orWhereIn('name_en', $targets));
        }
        $accounts = $query->limit(count($targets) + 1)->lockForUpdate()
            ->get(['id', 'company_id', 'public_id', 'name_ar', 'name_en', 'account_type', 'currency_code', 'ledger_account_id', 'is_active', 'deleted_at']);
        // A caller with partial visibility cannot distinguish a hidden account from a missing one.
        if (! $expense && count($types) < 2 && $accounts->count() < count($targets)) {
            throw new AuthorizationException;
        }
        if ($accounts->count() !== count($targets)) {
            throw new InvalidArgumentException;
        }
        $resolved = [];
        foreach ($targets as $target) {
            $matches = $accounts->filter(fn (MoneyAccount $a) => $input->genericAccounts
                ? $target === $a->account_type
                : in_array($target, [$a->name_en, $a->name_ar], true));
            $account = $matches->first();
            if ($matches->count() !== 1 || ! $account || $account->currency_code !== $company->base_currency_code || isset($resolved[$account->id])) {
                throw new InvalidArgumentException;
            }
            $resolved[$account->id] = $account;
        }
        foreach ($accounts as $account) {
            app(MoneyAccountLedger::class)->validate($account, true);
        }
        $ordered = array_values($resolved);

        return [$ordered[0], $ordered[1] ?? null];
    }

    /** @param array<string,mixed> $quote
     * @return array{id:string,number:string}
     */
    public function post(AssistantIdentity $who, array $quote, string $key, WorkflowApproval $approval): array
    {
        $approval->consume($who, $quote, $key);
        [$company] = $this->authorize($who, $quote['kind']);
        $this->requireKey($key);
        // Replay belongs to the sealed operation. Never adopt an earlier canonical event as a new approval.
        if (Expense::where('company_id', $company->id)->where('idempotency_key', $key)->lockForUpdate()->first(['id'])
            || MoneyTransfer::where('company_id', $company->id)->where('idempotency_key', $key)->lockForUpdate()->first(['id'])) {
            throw new InvalidArgumentException;
        }

        $terms = $quote['terms'];
        $from = $quote['private']['account'];
        $other = $quote['private']['counterparty'];
        if ($quote['kind'] === 'expense.cash') {
            $record = app(PostExpenseAction::class)->execute($company, $who->actor, [
                'idempotency_key' => $key, 'expense_date' => $terms['date'], 'category_id' => $other['id'],
                'money_account_id' => $from['id'], 'description' => $terms['description'],
                'classification' => Expense::CLASSIFICATION_OPERATING, 'payment_method' => Expense::METHOD_CASH,
                'currency_code' => $terms['currency'], 'amount' => $terms['amount'], 'exchange_rate' => '1',
            ]);
        } else {
            app(MoneyActorGuard::class)->authorizeAccountTypes($company->id, [$from['account_type'], $other['account_type']]);
            $record = app(PostMoneyTransferAction::class)->execute($company, $who->actor, [
                'idempotency_key' => $key, 'transfer_date' => $terms['date'], 'notes' => $terms['description'],
                'from_money_account_id' => $from['id'], 'to_money_account_id' => $other['id'],
                'from_amount' => $terms['amount'], 'to_amount' => $terms['amount'],
                'from_exchange_rate' => '1', 'to_exchange_rate' => '1',
            ]);
        }

        return $this->document($record);
    }

    private function requireKey(string $key): void
    {
        if (! preg_match('/\Aassistant-work:[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/', $key)) {
            throw new InvalidArgumentException;
        }
    }

    /** @return array{id:string,number:string} */
    private function document(Expense|MoneyTransfer $record): array
    {
        if (! Str::isUlid($record->public_id)) {
            throw new InvalidArgumentException;
        }
        $number = $record instanceof Expense ? $record->expense_number : $record->transfer_number;

        return ['id' => $record->public_id, 'number' => SaleCandidates::label($number, 120)];
    }

    /** @param array<string,mixed> $terms
     * @param  array<string,mixed>  $document
     */
    public function verify(AssistantIdentity $who, string $kind, array $terms, array $document, string $key): string
    {
        [$company] = $this->authorize($who, $kind, true);
        $this->requireKey($key);
        $query = $kind === 'expense.cash'
            ? Expense::where('classification', Expense::CLASSIFICATION_OPERATING)->where('payment_method', Expense::METHOD_CASH)
            : MoneyTransfer::query();
        $record = $query->where('company_id', $company->id)->where('idempotency_key', $key)
            ->where('posted_by', $who->actor->id)->where('created_by', $who->actor->id)->lockForUpdate()->first();
        if (! $record || $record->idempotency_key !== $key || ! $record->posting_batch_id || ! $record->posted_at
            || $document !== $this->document($record) || ($terms['currency'] ?? null) !== $company->base_currency_code
            || ! is_string($terms['amount'] ?? null) || ! preg_match('/\A(?:0|[1-9][0-9]{0,13})\.[0-9]{2}\z/', $terms['amount'])
            || ($terms['allocations'] ?? null) !== [] || ! array_key_exists('unallocated', $terms) || $terms['unallocated'] !== null) {
            throw new InvalidArgumentException;
        }
        if ($record instanceof Expense) {
            $this->verifyExpense($record, $terms);

            return $record->status;
        }
        $this->verifyTransfer($record, $terms);

        return $record->is_reversed ? 'reversed' : 'posted';
    }

    /** @param array<string,mixed> $terms */
    private function verifyExpense(Expense $expense, array $terms): void
    {
        // Expenses freeze the category, but only reference the cash account. Its current name may have changed.
        $account = MoneyAccount::withTrashed()->where('company_id', $expense->company_id)
            ->where('account_type', MoneyAccount::TYPE_CASH)->whereKey($expense->money_account_id)->value('public_id');
        $category = ExpenseCategory::withTrashed()->where('company_id', $expense->company_id)
            ->whereKey($expense->category_id)->value('public_id');
        if (! in_array($expense->status, [Expense::STATUS_POSTED, Expense::STATUS_REVERSED], true) || $expense->classification !== Expense::CLASSIFICATION_OPERATING
            || $expense->payment_method !== Expense::METHOD_CASH || $expense->vendor_id !== null || $expense->payee_name !== null
            || $expense->notes !== null || $expense->attachment_path !== null || $expense->attachment_name !== null
            || $expense->attachment_mime !== null || $expense->attachment_size !== null
            || ($terms['direction'] ?? null) !== 'out' || $expense->expense_date->toDateString() !== ($terms['date'] ?? null)
            || $expense->currency_code !== $terms['currency'] || ! BigDecimal::of($expense->amount)->isEqualTo($terms['amount'])
            || ! $account || $account !== ($terms['account']['id'] ?? null) || ! $category || $category !== ($terms['counterparty']['id'] ?? null)
            || $expense->description !== ($terms['description'] ?? null) || $expense->description !== ($terms['counterparty']['label'] ?? null)
            || ! $this->matchesName($expense->category_snapshot, $expense->description)) {
            throw new InvalidArgumentException;
        }
        app(Phase7History::class)->validate($expense);
    }

    /** @param array<string,mixed> $terms */
    private function verifyTransfer(MoneyTransfer $transfer, array $terms): void
    {
        $accounts = MoneyAccount::withTrashed()->where('company_id', $transfer->company_id)
            ->whereIn('id', [$transfer->from_money_account_id, $transfer->to_money_account_id])
            ->get(['id', 'public_id', 'account_type'])->keyBy('id');
        app(MoneyActorGuard::class)->authorizeAccountTypes($transfer->company_id, $accounts->pluck('account_type')->all());
        if (($terms['direction'] ?? null) !== 'transfer'
            || $transfer->transfer_date->toDateString() !== ($terms['date'] ?? null)
            || $transfer->from_currency_code !== $terms['currency'] || $transfer->to_currency_code !== $terms['currency']
            || ! BigDecimal::of($transfer->from_amount)->isEqualTo($terms['amount']) || ! BigDecimal::of($transfer->to_amount)->isEqualTo($terms['amount'])
            || $accounts->count() !== 2 || $accounts->get($transfer->from_money_account_id)?->public_id !== ($terms['account']['id'] ?? null)
            || $accounts->get($transfer->to_money_account_id)?->public_id !== ($terms['counterparty']['id'] ?? null)
            || ! $this->matchesName($transfer->getAttribute('from_account_snapshot'), $terms['account']['label'] ?? null)
            || ! $this->matchesName($transfer->getAttribute('to_account_snapshot'), $terms['counterparty']['label'] ?? null)
            || $transfer->getAttribute('notes') !== ($terms['description'] ?? null)) {
            throw new InvalidArgumentException;
        }
        app(MoneyTransferHistory::class)->validate($transfer);
    }

    private function matchesName(mixed $snapshot, mixed $label): bool
    {
        return is_array($snapshot) && is_string($label) && $label !== ''
            && in_array($label, [$snapshot['name_en'] ?? null, $snapshot['name_ar'] ?? null], true);
    }
}
