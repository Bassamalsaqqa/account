<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Actions\Accounting\PostOpeningTradeItemAction;
use App\Application\AI\Operations\AssistantFault;
use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Platform\AssistantAccess;
use App\Application\Platform\SupportViewContext;
use App\Application\Platform\TenantWriteAccess;
use App\Models\Company;
use App\Models\CompanyMobileSetting;
use App\Models\Customer;
use App\Models\LedgerAccount;
use App\Models\OpeningTradeItem;
use App\Models\PlatformOperatorGrant;
use App\Models\Vendor;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\TeamPermissionNames;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

final class TradeOpenings implements PostedRecord
{
    use ResolvesRecord;

    public const ACTIONS = ['customer.opening', 'vendor.opening'];

    private const GRANTS = [
        'customer.opening' => ['customers.view', 'customers.manage'],
        'vendor.opening' => ['vendors.view', 'vendors.manage', 'purchasing.cost.view'],
    ];

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (app(SupportViewContext::class)->active() || ! in_array($who->channel, ['web', 'native'], true)
            || ($who->channel === 'native' && config('mobile.merchant_api_enabled') !== true)
            || ! in_array('settings.accounting.manage', $permissions, true)
            || PlatformOperatorGrant::where('user_id', $who->actor->id)->lockForUpdate()->value('active')
            || (! $viewOnly && (! in_array('ai.assistant.use', $permissions, true)
                || $who->company->base_currency_code !== 'ILS' || ! RecordProfile::Openings->enabled()))) {
            return [];
        }

        return array_values(array_filter(self::ACTIONS, static fn (string $action) => ! array_diff(self::GRANTS[$action], $permissions)));
    }

    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): Company
    {
        if (! isset(self::GRANTS[$action]) || app(SupportViewContext::class)->active()) {
            throw new AuthorizationException;
        }
        $company = app(SalesActorGuard::class)->lockAndAuthorize($who->company->id, $who->actor, 'settings.accounting.manage');
        $permissions = app(TeamPermissionNames::class)->forActor($who->actor,
            [...self::GRANTS[$action], 'settings.accounting.manage', 'ai.assistant.use']);
        if ((! $viewOnly && $company->base_currency_code !== 'ILS') || ! in_array($action, $this->available($who, $permissions, $viewOnly), true)) {
            throw new AuthorizationException;
        }
        if (! $viewOnly) {
            app(AssistantAccess::class)->requireAvailable($company, $who->actor, $who->channel, true);
            app(TenantWriteAccess::class)->assertWritable($company->id);
        }

        return $company;
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array{action:string,terms:array<string,mixed>,private:array<string,mixed>}
     */
    public function prepare(AssistantIdentity $who, string $action, array $form): array
    {
        $company = $this->authorize($who, $action);
        $today = now($company->timezone)->toDateString();
        $form = TradeOpeningForm::normalize($action, $form);
        $customer = $action === 'customer.opening';
        $side = $customer ? 'customer' : 'vendor';
        $party = $customer
            ? self::exact(Customer::where('company_id', $company->id), 'code', $form['party_code'])
            : self::exact(Vendor::where('company_id', $company->id), 'code', $form['party_code']);
        self::requireId($party->public_id);
        if ($party->status !== 'active' || in_array($party->public_id, [$company->public_id, $who->actor->public_id], true)
            || app(CurrencyMinorUnitsResolver::class)->resolveFreshForCompany($company, 'ILS', lockForUpdate: true) !== 2
            || $form['opening_date'] > $today
            || ($customer && CompanyMobileSetting::where('company_id', $company->id)->lockForUpdate()->value('walk_in_customer_id') === $party->id)) {
            throw new InvalidArgumentException;
        }
        $accounts = [];
        foreach ([$customer ? 'accounts_receivable' : 'accounts_payable', 'opening_balance_equity'] as $key) {
            $ledger = self::exact(LedgerAccount::where('company_id', $company->id)->where('active', true), 'system_key', $key);
            $accounts[$key] = self::version($ledger);
        }
        if (PostOpeningTradeItemAction::hasLegacyOverlap($company->id, $side)) {
            throw new InvalidArgumentException;
        }

        // The company lock serializes this check with both ordinary and assistant opening commands.
        $prior = OpeningTradeItem::where('company_id', $company->id)->where($side.'_id', $party->id);
        $reference = $form['original_reference'];
        $matches = (clone $prior)->where(function ($query) use ($form, $reference) {
            $query->where(['opening_date' => $form['opening_date'], 'currency_code' => 'ILS', 'amount_currency' => $form['amount']]);
            if ($reference !== null) {
                // The same reference always conflicts for this party, even on a different date or amount.
                // Equal dated amounts may coexist only with two distinct explicit references.
                $query->whereNull('original_reference')->orWhere('original_reference', $reference);
            }
        })->lockForUpdate()->get();
        foreach ($matches as $item) {
            if (! TradeOpeningMatch::reversed($item, $today)) {
                throw new InvalidArgumentException;
            }
        }

        $label = self::label($party->name_ar, $party->name_en, $form['party_code'], app()->getLocale());
        $terms = ['form' => $form, 'party' => ['id' => $party->public_id, 'code' => $form['party_code'], 'label' => $label],
            'side' => $side, 'direction' => $customer ? 'receivable' : 'payable', 'currency' => 'ILS'];
        $private = ['company' => $company->id, 'party' => $party->id, 'version' => self::version($party),
            'accounts' => $accounts, 'latest' => $prior->orderByDesc('id')->lockForUpdate()->value('id')];

        return compact('action', 'terms', 'private');
    }

    private static function label(?string $arabic, ?string $english, string $code, string $locale): string
    {
        foreach ($locale === 'ar' ? [$arabic, $english] : [$english, $arabic] as $name) {
            if ($name !== null && $name !== '') {
                return TradeOpeningForm::text($name, 200);
            }
        }

        return $code;
    }

    /**
     * @param  array<string,mixed>  $oldQuote
     * @param  array<string,mixed>  $newQuote
     */
    public static function checkSelections(array $oldQuote, array $newQuote): void
    {
        if ($oldQuote['action'] !== $newQuote['action'] || $oldQuote['private'] !== $newQuote['private']
            || $oldQuote['terms']['party'] !== $newQuote['terms']['party']) {
            throw AssistantFault::stale();
        }
    }

    public static function hasEvidence(int $company, string $key): bool
    {
        return TradeOpeningMatch::items($company, $key)->lockForUpdate()->first() !== null;
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{id:string,number:null}
     */
    public function post(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        $approval->consumePost($who, $quote, $key, RecordProfile::Openings);
        $terms = $quote['terms'];
        $form = $terms['form'];
        $item = app(PostOpeningTradeItemAction::class)->execute(
            company: $who->company, side: $terms['side'], partyId: $quote['private']['party'],
            openingDate: $form['opening_date'], amount: $form['amount'], currencyCode: 'ILS',
            actor: $who->actor, idempotencyKey: $key, originalReference: $form['original_reference'],
            dueDate: $form['due_date'], sourceIdentity: TradeOpeningMatch::source($who->channel, $key),
        );

        return ['id' => $item->public_id, 'number' => null];
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, string $key): string
    {
        $company = $this->authorize($who, $action, true);
        try {
            self::requireId($record['id'] ?? null);
            self::requireId($terms['party']['id'] ?? null);
            if (count($record) !== 2 || ! array_key_exists('number', $record) || $record['number'] !== null
                || count(array_unique([$company->public_id, $who->actor->public_id, $terms['party']['id'], $record['id']])) !== 4) {
                throw AssistantFault::unavailable();
            }
            $party = $action === 'customer.opening'
                ? self::exact(Customer::withTrashed()->where('company_id', $company->id), 'public_id', $terms['party']['id'])
                : self::exact(Vendor::withTrashed()->where('company_id', $company->id), 'public_id', $terms['party']['id']);

            return TradeOpeningMatch::verify($who, $action, $terms, $record['id'], $key, $party->id, now($company->timezone)->toDateString());
        } catch (InvalidArgumentException) {
            throw AssistantFault::unavailable();
        }
    }
}
