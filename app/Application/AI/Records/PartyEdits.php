<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\Platform\SupportViewContext;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Vendor;
use App\Services\Purchasing\VendorCatalogService;
use App\Services\Sales\CustomerCatalogService;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\TeamPermissionNames;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class PartyEdits
{
    private const GRANTS = [
        'customer.edit' => ['customers.view', 'customers.manage'],
        'vendor.edit' => ['vendors.view', 'vendors.manage'],
    ];

    private const FIELDS = ['name_ar', 'name_en', 'phone', 'preferred_locale'];

    private const LIMITS = [
        'name_ar' => 200,
        'name_en' => 200,
        'phone' => 64,
    ];

    private const PUBLIC_ID = '/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/';

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (! in_array($who->channel, ['web', 'native'], true)
            || (! $viewOnly && ! in_array('ai.assistant.use', $permissions, true))) {
            return [];
        }

        $actions = [];
        foreach (self::GRANTS as $action => [$view, $manage]) {
            if (in_array($view, $permissions, true) && ($viewOnly || in_array($manage, $permissions, true))) {
                $actions[] = $action;
            }
        }

        return $actions;
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array{party:string,changes:array<string,string>}
     */
    public static function normalize(string $action, array $form): array
    {
        if (! isset(self::GRANTS[$action]) || count($form) !== 2
            || ! array_key_exists('party', $form) || ! array_key_exists('changes', $form)) {
            throw new InvalidArgumentException;
        }
        $party = self::text($form['party'], 200);
        $rawChanges = $form['changes'];
        if (! is_array($rawChanges) || $rawChanges === [] || array_is_list($rawChanges)) {
            throw new InvalidArgumentException;
        }
        foreach (array_keys($rawChanges) as $field) {
            if (! is_string($field) || ! in_array($field, self::FIELDS, true)) {
                throw new InvalidArgumentException;
            }
        }
        $changes = [];
        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $rawChanges)) {
                continue;
            }
            $value = $rawChanges[$field];
            if ($field === 'preferred_locale') {
                if (! is_string($value) || ! in_array($value, ['ar', 'en'], true)) {
                    throw new InvalidArgumentException;
                }
                $changes[$field] = $value;
            } else {
                $changes[$field] = self::text($value, self::LIMITS[$field]);
            }
        }

        return ['party' => $party, 'changes' => $changes];
    }

    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): Company
    {
        if (! isset(self::GRANTS[$action])) {
            throw new InvalidArgumentException;
        }
        if (! DB::transactionLevel() || app(SupportViewContext::class)->active()) {
            throw new AuthorizationException;
        }
        $company = app(SalesActorGuard::class)->lockAndAuthorize($who->company->id, $who->actor, self::GRANTS[$action][0]);
        $permissions = app(TeamPermissionNames::class)->forActor($who->actor, [...self::GRANTS[$action], 'ai.assistant.use']);
        if (! in_array($action, $this->available($who, $permissions, $viewOnly), true)) {
            throw new AuthorizationException;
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
        $form = self::normalize($action, $form);
        $party = $this->findActiveParty($company, $action, $form['party']);
        $before = [
            'name_ar' => $party->name_ar,
            'name_en' => $party->name_en,
            'phone' => $party->phone,
            'preferred_locale' => $party->preferred_locale,
        ];
        foreach (['name_ar', 'name_en', 'phone'] as $field) {
            if ($before[$field] !== null) {
                self::text($before[$field], self::LIMITS[$field]);
            }
        }
        if ($party->code !== null) {
            self::text($party->code, 64);
        }
        if (! in_array($before['preferred_locale'], [null, 'en', 'ar'], true)) {
            throw new InvalidArgumentException;
        }
        $after = $before;
        $changed = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $form['changes'])) {
                $after[$field] = $form['changes'][$field];
                if ($after[$field] !== $before[$field]) {
                    $changed[$field] = $after[$field];
                }
            }
        }
        if ($changed === []) {
            throw new InvalidArgumentException;
        }
        $language = null;
        $currentLanguage = null;
        if (array_key_exists('preferred_locale', $form['changes'])) {
            $locale = $form['changes']['preferred_locale'];
            $language = $company->languages()->where('locale', $locale)->where('enabled', true)->lockForUpdate()->first();
            if (! $language || $language->locale !== $locale) {
                throw new InvalidArgumentException;
            }
        } elseif ($action === 'vendor.edit' && $party->preferred_locale !== null) {
            $currentLanguage = $company->languages()->where('locale', $party->preferred_locale)->lockForUpdate()->first();
            if (! $currentLanguage || ! $currentLanguage->enabled || $currentLanguage->locale !== $party->preferred_locale) {
                throw new InvalidArgumentException;
            }
        }
        $currencyRow = null;
        if ($party->default_currency_code !== null) {
            $currencyRow = $company->currencies()->where('currency_code', $party->default_currency_code)->lockForUpdate()->first();
            if ($action === 'vendor.edit' && (! $currencyRow || ! $currencyRow->enabled || $currencyRow->currency_code !== $party->default_currency_code)) {
                throw new InvalidArgumentException;
            }
        }
        $this->requireUniqueNames($company, $action, (int) $party->id, $changed);
        $labelSource = is_string($party->name_ar) && trim($party->name_ar) !== '' ? $party->name_ar : $party->name_en;
        $terms = [
            'form' => $form,
            'party' => [
                'id' => $party->public_id,
                'label' => SaleCandidates::label($labelSource, 200),
            ],
            'code' => $party->code,
            'before' => $before,
            'after' => $after,
            'currency' => self::normalizeCurrency($party->default_currency_code),
        ];
        $private = [
            'company_id' => (int) $company->id,
            'party_id' => (int) $party->id,
            'party_public_id' => $party->public_id,
            'changed' => $changed,
            'source' => hash('sha256', json_encode($party->getRawOriginal(), JSON_THROW_ON_ERROR)),
            'dependencies' => hash('sha256', json_encode([
                'company' => Arr::only($company->getRawOriginal(), ['id', 'status', 'default_locale']),
                'party' => $party->getRawOriginal(),
                'language' => $language?->getRawOriginal(),
                'current_language' => $currentLanguage?->getRawOriginal(),
                'currency' => $currencyRow?->getRawOriginal(),
            ], JSON_THROW_ON_ERROR)),
        ];

        return ['action' => $action, 'terms' => $terms, 'private' => $private];
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{id:string,number:?string}
     */
    public function save(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        if (! DB::transactionLevel()) {
            throw new AuthorizationException;
        }
        $action = $quote['action'] ?? null;
        $form = $quote['terms']['form'] ?? null;
        if (! is_string($action) || ! is_array($form)) {
            throw new InvalidArgumentException;
        }
        $fresh = $this->prepare($who, $action, $form);
        if ($quote !== $fresh) {
            throw new InvalidArgumentException;
        }
        $approval->consume($who, $quote, $key);
        $company = Company::whereKey($fresh['private']['company_id'])->lockForUpdate()->firstOrFail();
        $partyId = (int) $fresh['private']['party_id'];
        $beforeParty = $this->modelQuery($action)
            ->where('company_id', $company->id)
            ->whereKey($partyId)
            ->lockForUpdate()
            ->first();
        if (! $beforeParty || $beforeParty->public_id !== $fresh['terms']['party']['id']) {
            throw new InvalidArgumentException;
        }
        $beforeRow = $beforeParty->getRawOriginal();
        $changed = $fresh['private']['changed'];
        $saved = $action === 'customer.edit'
            ? app(CustomerCatalogService::class)->save($company, $who->actor, $changed, $partyId)
            : app(VendorCatalogService::class)->save($company, $who->actor, $changed, $partyId);

        $record = ['id' => $saved->public_id, 'number' => $fresh['terms']['code']];
        $current = $this->load($company, $action, $fresh['terms'], $record);
        if ($saved->wasRecentlyCreated
            || (int) $saved->id !== $partyId
            || (int) $current->id !== $partyId
            || (int) $current->company_id !== (int) $company->id
            || $this->status($current, $fresh['terms']) !== 'active') {
            throw new InvalidArgumentException;
        }
        $this->assertOnlyChangedColumns($beforeRow, $current->getRawOriginal(), $changed, (int) $who->actor->id);

        return $record;
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record): string
    {
        $company = $this->authorize($who, $action, true);

        return $this->status($this->load($company, $action, $terms, $record), $terms);
    }

    private function findActiveParty(Company $company, string $action, string $selector): Customer|Vendor
    {
        $aliases = ['name_ar', 'name_en', 'code'];
        if ($action === 'customer.edit') {
            array_push($aliases, 'business_name_ar', 'business_name_en');
        }
        $matches = $this->modelQuery($action)
            ->where('company_id', $company->id)
            ->where('status', 'active')
            ->whereAny($aliases, '=', $selector)
            ->limit(2)
            ->lockForUpdate()
            ->get();
        /** @var Customer|Vendor|null $party */
        $party = $matches->first();
        if (! $party || $matches->count() !== 1 || ! $party->active
            || ! in_array($selector, $party->only(['name_ar', 'name_en', 'code']), true)
            || preg_match(self::PUBLIC_ID, $party->public_id) !== 1) {
            throw new InvalidArgumentException;
        }

        return $party;
    }

    /** @param array<string,string> $changed */
    private function requireUniqueNames(Company $company, string $action, int $partyId, array $changed): void
    {
        $aliases = [];
        foreach (['name_ar', 'name_en'] as $field) {
            if (array_key_exists($field, $changed)) {
                $aliases[] = $changed[$field];
            }
        }
        if ($aliases === []) {
            return;
        }
        $aliases = array_values(array_unique($aliases));
        $query = $action === 'customer.edit' ? Customer::withTrashed() : Vendor::withTrashed();
        $collision = $query
            ->where('company_id', $company->id)
            ->where('id', '!=', $partyId)
            ->where(fn ($q) => $q->whereIn('name_ar', $aliases)->orWhereIn('name_en', $aliases)->orWhereIn('code', $aliases)
                ->when($action === 'customer.edit', fn ($customers) => $customers
                    ->orWhereIn('business_name_ar', $aliases)->orWhereIn('business_name_en', $aliases)))
            ->lockForUpdate()
            ->first(['id']);
        if ($collision !== null) {
            throw new InvalidArgumentException;
        }
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    private function load(Company $company, string $action, array $terms, array $record): Customer|Vendor
    {
        if (! is_string($record['id'] ?? null) || preg_match(self::PUBLIC_ID, $record['id']) !== 1
            || ! array_key_exists('number', $record)
            || ($record['number'] !== null && ! is_string($record['number']))
            || ! array_key_exists('code', $terms) || $terms['code'] !== $record['number']
            || ! is_array($terms['party'] ?? null) || ($terms['party']['id'] ?? null) !== $record['id']
            || ! array_key_exists('currency', $terms) || ($terms['currency'] !== null && ! is_string($terms['currency']))
            || ! self::validSnapshot($terms['after'] ?? null)) {
            throw new InvalidArgumentException;
        }
        $current = $this->modelQuery($action)
            ->where('company_id', $company->id)
            ->where('public_id', $record['id'])
            ->lockForUpdate()
            ->first();
        if (! $current || $current->public_id !== $record['id']) {
            throw new InvalidArgumentException;
        }

        return $current;
    }

    /** @param array<string,mixed> $terms */
    private function status(Customer|Vendor $current, array $terms): string
    {
        if (! $current->active) {
            return 'inactive';
        }
        $after = $terms['after'];

        return $current->name_ar === $after['name_ar']
            && $current->name_en === $after['name_en']
            && $current->code === $terms['code']
            && $current->phone === $after['phone']
            && $current->preferred_locale === $after['preferred_locale']
            && self::normalizeCurrency($current->default_currency_code) === $terms['currency']
            ? 'active' : 'changed';
    }

    /**
     * @param  array<string,mixed>  $beforeRow
     * @param  array<string,mixed>  $afterRow
     * @param  array<string,string>  $changed
     */
    private function assertOnlyChangedColumns(array $beforeRow, array $afterRow, array $changed, int $actorId): void
    {
        if (array_keys($afterRow) !== array_keys($beforeRow)) {
            throw new InvalidArgumentException;
        }
        foreach ($beforeRow as $column => $value) {
            if (array_key_exists($column, $changed)) {
                if ($afterRow[$column] !== $changed[$column]) {
                    throw new InvalidArgumentException;
                }
            } elseif ($column === 'updated_at') {
                continue;
            } elseif ($column === 'updated_by') {
                if ($afterRow[$column] === null || (int) $afterRow[$column] !== $actorId) {
                    throw new InvalidArgumentException;
                }
            } elseif ($afterRow[$column] !== $value) {
                throw new InvalidArgumentException;
            }
        }
    }

    /** @return Builder<Customer>|Builder<Vendor> */
    private function modelQuery(string $action): Builder
    {
        return match ($action) {
            'customer.edit' => Customer::query(),
            'vendor.edit' => Vendor::query(),
            default => throw new InvalidArgumentException,
        };
    }

    private static function validSnapshot(mixed $snapshot): bool
    {
        if (! is_array($snapshot) || count($snapshot) !== count(self::FIELDS) || array_diff(self::FIELDS, array_keys($snapshot))) {
            return false;
        }
        foreach (self::FIELDS as $field) {
            if ($snapshot[$field] !== null && ! is_string($snapshot[$field])) {
                return false;
            }
        }

        return true;
    }

    private static function normalizeCurrency(?string $currency): ?string
    {
        if ($currency === null) {
            return null;
        }
        $code = strtoupper(trim($currency));
        if (! preg_match('/^[A-Z]{3}$/D', $code)) {
            throw new InvalidArgumentException;
        }

        return $code;
    }

    private static function text(mixed $value, int $limit): string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException;
        }
        $text = Str::trim(SaleCandidates::label($value, $limit));
        if ($text === '') {
            throw new InvalidArgumentException;
        }

        return $text;
    }
}
