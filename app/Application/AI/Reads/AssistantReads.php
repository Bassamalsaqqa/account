<?php

declare(strict_types=1);

namespace App\Application\AI\Reads;

use App\Application\AI\Insights\StatementPolicy;
use App\Application\Reporting\Queries\CustomerBalancesReportQuery;
use App\Application\Reporting\Queries\VendorBalancesReportQuery;
use App\Application\Reporting\Security\ReportingGuard;
use App\Exceptions\NoActiveCompanyException;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Customer;
use App\Models\User;
use App\Models\Vendor;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** The channel owns admission, service policy and the authority transaction. */
final class AssistantReads
{
    private const GRANTS = [
        'customer' => ['customers.view', 'reports.sales.view'],
        'vendor' => ['vendors.view', 'vendors.statement.view', 'reports.purchases.view', 'purchasing.cost.view'],
    ];

    public function __construct(private ReportingGuard $guard) {}

    public function available(Company $company, User $actor): bool
    {
        return $this->permitted($company, $actor) !== [];
    }

    public function historyAvailable(Company $company, User $actor): bool
    {
        try {
            $this->guard->readPermissions($company, $actor, [
                'ai.assistant.use', ...self::GRANTS['customer'], 'reports.money.view', 'money.receipt.view',
            ]);

            return true;
        } catch (AuthorizationException|NoActiveCompanyException) {
            return false;
        }
    }

    /** @return list<string> */
    private function permitted(Company $company, User $actor): array
    {
        try {
            $permissions = $this->guard->readPermissions($company, $actor, 'ai.assistant.use');
        } catch (AuthorizationException|NoActiveCompanyException) {
            return [];
        }

        return array_keys(array_filter(self::GRANTS, fn ($required) => ! array_diff($required, $permissions)));
    }

    /**
     * @param  array<string,mixed>|null  $context
     * @return array<string,mixed>|null
     */
    public function answer(Company $company, User $actor, string $text, ?array $context = null, ?BalanceChoices $choices = null, ?Request $request = null, bool $history = false): ?array
    {
        $question = $history ? BalanceQuestion::customerHistory($text) : BalanceQuestion::parse($text);
        if ($question === null) {
            return null;
        }
        if (! DB::transactionLevel() || ! $this->available($company, $actor)) {
            throw new AuthorizationException;
        }

        $company = Company::whereKey($company->id)->where('status', 'active')->sharedLock()->first();
        $actor = User::whereKey($actor->id)->sharedLock()->first();
        if (! $company || ! $actor || ! CompanyUser::where('company_id', $company->id)
            ->where('user_id', $actor->id)->where('status', 'active')->sharedLock()->first()) {
            throw new AuthorizationException;
        }
        if ($history && ! $this->historyAvailable($company, $actor)) {
            throw new AuthorizationException;
        }
        $party = $this->resolve($company, $question, $context, $this->permitted($company, $actor), $choices, $text);
        if (is_array($party)) {
            return ['protocol_version' => 1, 'card_version' => 1,
                'company' => self::identity($company->public_id, $company->displayName()),
                'actor' => self::identity($actor->public_id, $actor->name)] + $party;
        }
        $vendor = $party instanceof Vendor;
        $type = $vendor ? 'vendor' : 'customer';
        $query = $vendor ? app(VendorBalancesReportQuery::class) : app(CustomerBalancesReportQuery::class);
        $result = $query->execute($company, [$type.'_id' => $party->id], $actor);
        if (! in_array($type, $this->permitted($company, $actor), true)) {
            throw new AuthorizationException;
        }
        if (($result->pagination['total'] ?? 0) !== 1) {
            throw new InvalidArgumentException('A single currency is required.');
        }
        $row = $result->rows[0];
        $amount = BigDecimal::of($row[$vendor ? 'balance' : 'outstanding_balance']);
        if ($amount->stripTrailingZeros()->getScale() > 2 || $amount->abs()->isGreaterThan('99999999999999.99')
            || ! preg_match('/^[A-Z]{3}$/D', $row['currency_code'])) {
            throw new InvalidArgumentException('Unsupported balance.');
        }

        if ($history) {
            if (! $party instanceof Customer || ! $party->active || ! $this->historyAvailable($company, $actor)) {
                throw new AuthorizationException;
            }
            $shopDate = now($company->timezone)->toDateString();
            $date = DB::table('customer_payments as p')
                ->join('posting_batches as b', 'b.id', '=', 'p.posting_batch_id')
                ->where('p.company_id', $company->id)->where('p.customer_id', $party->id)
                ->where('p.currency_code', $row['currency_code'])->where('p.is_reversed', false)
                ->whereNull('p.reversal_posting_batch_id')->whereNull('p.reversed_at')
                ->where('b.company_id', $company->id)->where('b.source_type', 'customer_payment')
                ->whereColumn('b.source_id', 'p.id')->whereColumn('b.posting_date', 'p.payment_date')
                ->where('b.status', 'posted')->whereNull('b.reversed_by_batch_id')
                ->where('p.payment_date', '<=', $shopDate)
                ->orderByDesc('p.payment_date')->value('p.payment_date');
            $request?->attributes->set('assistant_customer_history', [
                'id' => $party->public_id, 'date' => $date ?? 'none', 'shop_date' => $shopDate,
                'code' => StatementPolicy::reference($party->code, 64) ? $party->code : null,
            ]);
        }

        // Bind response metadata to the authorized result, never the wording or sign.
        $request?->attributes->set('assistant_balance_party', [$party->public_id, $type]);

        return [
            'protocol_version' => 1, 'kind' => 'answer', 'card_version' => 1,
            'company' => self::identity($company->public_id, $company->displayName()),
            'actor' => self::identity($actor->public_id, $actor->name),
            'metric' => 'record.balance',
            'record' => self::identity($party->public_id, $party->displayName()),
            'balance' => (string) $amount->abs()->toScale(2),
            'direction' => $amount->isZero() ? 'settled' : ($amount->isPositive() === $vendor ? 'owed_by_shop' : 'owed_to_shop'),
            'currency' => $row['currency_code'],
            'as_of' => CarbonImmutable::parse($result->generatedAt)->utc()->toIso8601ZuluString(),
            'basis' => 'posted_ledger',
        ];
    }

    /**
     * @param  array<string,mixed>|null  $context
     * @param  list<string>  $allowed
     * @return Customer|Vendor|array<string,mixed>
     */
    private function resolve(Company $company, BalanceQuestion $question, ?array $context, array $allowed, ?BalanceChoices $choices, string $text): Customer|Vendor|array
    {
        $type = $question->type ?? $context['type'] ?? null;
        if (! $allowed || ($type !== null && ! in_array($type, $allowed, true))) {
            throw new AuthorizationException;
        }
        if (($context !== null && (($context['type'] ?? null) !== $type || ! is_string($context['public_id'] ?? null)))
            || ($context === null && $question->name === null)) {
            throw new InvalidArgumentException('Select a customer or vendor.');
        }

        /** @var list<Customer|Vendor> $matches */
        $matches = [];
        foreach ($type ? [$type] : $allowed as $kind) {
            $query = $kind === 'vendor' ? Vendor::query() : Customer::query();
            $query->where('company_id', $company->id);
            if ($context !== null) {
                $query->where('public_id', $context['public_id']);
            }
            if ($question->name !== null) {
                $query->where(fn ($q) => $q->where('name_ar', $question->name)
                    ->orWhere('name_en', $question->name)->orWhere('code', $question->name));
            }
            array_push($matches, ...$query->orderBy('id')->limit($choices ? 6 : 2)->sharedLock()->get());
        }
        if ($choices !== null && $type !== null) {
            return $choices->resolve($matches, $type, $text);
        }
        if (count($matches) !== 1) {
            throw new InvalidArgumentException('Select a customer or vendor.');
        }

        return $matches[0];
    }

    /** @return array{id:string,label:string} */
    public static function identity(string $id, string $label): array
    {
        if (! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $id)
            || ! preg_match('/^(?=.*\S)[^\x00-\x1f\x7f\x{202a}-\x{202e}\x{2066}-\x{2069}]{1,200}$/uD', $label)) {
            throw new InvalidArgumentException('Unsupported record label.');
        }

        return compact('id', 'label');
    }
}
