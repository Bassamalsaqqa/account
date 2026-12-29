<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\Platform\SupportViewContext;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Domain\Inventory\Services\UnitConversionService;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Unit;
use App\Models\Vendor;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Purchasing\VendorCatalogService;
use App\Services\Sales\CustomerCatalogService;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\TeamPermissionNames;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class MasterRecords
{
    private const GRANTS = [
        'customer.create' => ['customers.view', 'customers.manage'],
        'vendor.create' => ['vendors.view', 'vendors.manage'],
        'product.create' => ['inventory.stock.view', 'inventory.product.manage'],
    ];

    private const PARTY = ['name_ar', 'name_en', 'code', 'phone', 'preferred_locale', 'currency'];

    private const PRODUCT = ['name_ar', 'name_en', 'sku', 'unit_code', 'barcode', 'sale_price', 'track_expiry'];

    private const PUBLIC_ID = '/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/';

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        if (! in_array($who->channel, ['web', 'native'], true)
            || (! $viewOnly && ($who->company->base_currency_code !== 'ILS' || ! in_array('ai.assistant.use', $permissions, true)))) {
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

    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): Company
    {
        if (! isset(self::GRANTS[$action])) {
            throw new InvalidArgumentException;
        }
        if (app(SupportViewContext::class)->active()) {
            throw new AuthorizationException;
        }
        $company = app(SalesActorGuard::class)->lockAndAuthorize($who->company->id, $who->actor, self::GRANTS[$action][0]);
        $permissions = app(TeamPermissionNames::class)->forActor($who->actor, [...self::GRANTS[$action], 'ai.assistant.use']);
        if (! in_array($action, $this->available($who, $permissions, $viewOnly), true)) {
            throw new AuthorizationException;
        }
        if (! $viewOnly && $company->base_currency_code !== 'ILS') {
            throw new InvalidArgumentException;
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
        $product = $action === 'product.create';
        $fields = $product ? self::PRODUCT : self::PARTY;
        if (count($form) !== count($fields) || array_diff($fields, array_keys($form))) {
            throw new InvalidArgumentException;
        }
        $names = ['name_ar' => $this->text($form['name_ar'], 200), 'name_en' => $this->text($form['name_en'], 200)];
        if ($names['name_ar'] === null && $names['name_en'] === null) {
            throw new InvalidArgumentException;
        }
        if (app(CurrencyMinorUnitsResolver::class)->resolveFreshForCompany($company, 'ILS') !== 2) {
            throw new InvalidArgumentException;
        }
        $currencies = $company->currencies()->where('is_base', true)->limit(2)->lockForUpdate()->get();
        $currency = $currencies->first();
        if (! $currency || $currencies->count() !== 1 || $currency->currency_code !== 'ILS') {
            throw new InvalidArgumentException;
        }
        $private = [
            'company_id' => $company->id, 'default_locale' => $company->default_locale,
            'currency' => Arr::only($currency->getRawOriginal(), ['id', 'updated_at']),
        ];
        if ($product) {
            [$terms, $private['unit']] = $this->productTerms($company, $names, $form);
        } else {
            if ($form['currency'] !== 'ILS' || ! in_array($form['preferred_locale'], ['en', 'ar'], true)) {
                throw new InvalidArgumentException;
            }
            $language = $company->languages()->where('locale', $form['preferred_locale'])->where('enabled', true)->lockForUpdate()->first();
            if (! $language || $language->locale !== $form['preferred_locale']) {
                throw new InvalidArgumentException;
            }
            $code = $this->text($form['code'], 64);
            $terms = $names + [
                'code' => $action === 'vendor.create' && $code !== null ? strtoupper($code) : $code,
                'phone' => $this->text($form['phone'], 64), 'preferred_locale' => $language->locale, 'currency' => 'ILS',
            ];
            $private['language'] = Arr::only($language->getRawOriginal(), ['id', 'is_default', 'updated_at']);
        }
        $this->requireUnique($company, $action, $terms);
        $private['form'] = Arr::only($terms, $fields);

        return ['action' => $action, 'terms' => $terms, 'private' => $private];
    }

    private function text(mixed $value, int $limit): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException;
        }
        $text = Str::trim(SaleCandidates::label($value, $limit));
        if ($text === '') {
            throw new InvalidArgumentException;
        }

        return $text;
    }

    /**
     * @param  array<string,?string>  $names
     * @param  array<string,mixed>  $form
     * @return array{array<string,mixed>,array<string,mixed>}
     */
    private function productTerms(Company $company, array $names, array $form): array
    {
        $sku = $this->text($form['sku'], 64);
        $code = $this->text($form['unit_code'], 32);
        $barcode = $this->text($form['barcode'], 64);
        $price = $form['sale_price'];
        if ($code === null || ! is_bool($form['track_expiry']) || ($price !== null
            && (! is_string($price) || ! preg_match('/\A(?:0|[1-9][0-9]{0,13})\.[0-9]{2}\z/', $price)))) {
            throw new InvalidArgumentException;
        }
        // A unit-linked barcode must not also resolve directly to the same product by name or SKU.
        foreach ([...$names, $sku] as $alias) {
            if ($barcode !== null && $alias !== null && mb_strtolower($barcode) === mb_strtolower($alias)) {
                throw new InvalidArgumentException;
            }
        }
        $units = Unit::where('company_id', $company->id)->where('code', $code)->limit(2)->lockForUpdate()->get();
        $unit = $units->first();
        if (! $unit || $units->count() !== 1 || ! $unit->active || $unit->code !== $code || ! preg_match(self::PUBLIC_ID, $unit->public_id)) {
            throw new InvalidArgumentException;
        }

        return [$names + [
            'sku' => $sku, 'unit_code' => $code, 'barcode' => $barcode, 'sale_price' => $price, 'track_expiry' => $form['track_expiry'],
            'unit' => SaleCandidates::named($unit, app()->getLocale()), 'currency' => 'ILS',
        ], Arr::only($unit->getRawOriginal(), [
            'id', 'name_ar', 'name_en', 'symbol_ar', 'symbol_en', 'allows_fraction', 'decimal_places', 'updated_at',
        ])];
    }

    /** @param array<string,mixed> $terms */
    private function requireUnique(Company $company, string $action, array $terms): void
    {
        // A code can also be used as a name in a lookup. Include inactive and reserved codes.
        $product = $action === 'product.create';
        $column = $product ? 'sku' : 'code';
        $aliases = array_values(array_filter([$terms['name_ar'], $terms['name_en'], $terms[$column], $terms['barcode'] ?? null],
            static fn ($value) => $value !== null));
        $query = match ($action) {
            'customer.create' => Customer::withTrashed(),
            'vendor.create' => Vendor::withTrashed(),
            'product.create' => Product::withTrashed(),
        };
        if ($query->where('company_id', $company->id)
            ->where(fn ($q) => $q->whereIn('name_ar', $aliases)->orWhereIn('name_en', $aliases)->orWhereIn($column, $aliases))
            ->lockForUpdate()->first(['id'])
            || ($product && ProductBarcode::where('company_id', $company->id)->whereIn('barcode', $aliases)->lockForUpdate()->first(['id']))) {
            throw new InvalidArgumentException;
        }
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
        $approval->consume($who, $quote, $key);
        $action = $quote['action'];
        $company = $this->authorize($who, $action);
        $terms = $quote['terms'];
        if ($action === 'product.create') {
            $catalog = app(ProductCatalogService::class);
            $unitId = (int) $quote['private']['unit']['id'];
            $saved = $catalog->createProduct($company, Arr::only($terms, ['name_ar', 'name_en', 'sku', 'track_expiry']) + [
                'product_type' => Product::TYPE_STOCK, 'track_stock' => true, 'active' => true, 'base_unit_id' => $unitId,
                'default_sale_price_base' => $terms['sale_price'],
            ], $who->actor->id);
            if ($terms['barcode'] !== null) {
                $catalog->addBarcode($saved, $terms['barcode'], $unitId, true);
            }
        } else {
            $data = Arr::only($terms, ['name_ar', 'name_en', 'code', 'phone', 'preferred_locale'])
                + ['default_currency_code' => $terms['currency'], 'active' => true];
            $saved = $action === 'customer.create'
                ? app(CustomerCatalogService::class)->save($company, $who->actor, $data)
                : app(VendorCatalogService::class)->save($company, $who->actor, $data);
        }

        $record = ['id' => $saved->public_id, 'number' => $saved instanceof Product ? $saved->sku : $saved->code];
        $current = $this->load($company, $action, $terms, $record);
        if (! $saved->wasRecentlyCreated || $current->id !== $saved->id || $current->created_by !== $who->actor->id
            || ($current instanceof Customer && $current->credit_limit !== null)
            || ($current instanceof Product && ($current->default_purchase_cost_base !== null || $current->hasMovements()))
            || $this->status($company, $current, $terms) !== 'active') {
            throw new InvalidArgumentException;
        }

        return $record;
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record): string
    {
        $company = $this->authorize($who, $action, true);

        return $this->status($company, $this->load($company, $action, $terms, $record), $terms);
    }

    /**
     * The original number belongs to the sealed terms. The current code may have been edited.
     *
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    private function load(Company $company, string $action, array $terms, array $record): Customer|Vendor|Product
    {
        $column = $action === 'product.create' ? 'sku' : 'code';
        if (! is_string($record['id'] ?? null) || ! preg_match(self::PUBLIC_ID, $record['id']) || ! array_key_exists('number', $record)
            || ! array_key_exists($column, $terms) || $terms[$column] !== $record['number']) {
            throw new InvalidArgumentException;
        }
        $query = match ($action) {
            'customer.create' => Customer::query(),
            'vendor.create' => Vendor::query(),
            'product.create' => Product::query(),
        };
        $current = $query->where('company_id', $company->id)->where('public_id', $record['id'])->lockForUpdate()->first();
        if (! $current || $current->public_id !== $record['id']) {
            throw new InvalidArgumentException;
        }

        return $current;
    }

    /** @param array<string,mixed> $terms */
    private function status(Company $company, Customer|Vendor|Product $current, array $terms): string
    {
        if (! $current->active) {
            return 'inactive';
        }
        if ($current->name_ar !== $terms['name_ar'] || $current->name_en !== $terms['name_en']) {
            return 'changed';
        }
        if ($current instanceof Product) {
            return $this->matchesProduct($company, $current, $terms) ? 'active' : 'changed';
        }

        return $current->code === $terms['code'] && $current->phone === $terms['phone']
            && $current->preferred_locale === $terms['preferred_locale'] && $current->default_currency_code === $terms['currency']
            ? 'active' : 'changed';
    }

    /** @param array<string,mixed> $terms */
    private function matchesProduct(Company $company, Product $product, array $terms): bool
    {
        $price = $product->default_sale_price_base;
        if (! $product->isStock() || ! $product->track_stock || $product->track_expiry !== $terms['track_expiry']
            || $product->sku !== $terms['sku'] || $company->base_currency_code !== $terms['currency']
            || ($price === null) !== ($terms['sale_price'] === null)
            || ($price !== null && ! BigDecimal::of($price)->isEqualTo($terms['sale_price']))) {
            return false;
        }
        try {
            $base = app(UnitConversionService::class)->getHealthyBaseUnitWithLockedDeclaredUnit($product);
        } catch (InvalidUnitConversionException) {
            return false;
        }
        $unit = $base->getRelation('unit');
        if (! $unit instanceof Unit || $unit->public_id !== $terms['unit']['id'] || $unit->code !== $terms['unit_code']
            || ! in_array($terms['unit']['label'], [$unit->name_ar, $unit->name_en], true)
            || ! $base->is_default_sale || ! $base->is_default_purchase || $base->default_sale_price_base !== null) {
            return false;
        }
        $barcodes = $product->barcodes()->where('company_id', $company->id)->limit(2)->lockForUpdate()->get();
        $barcode = $barcodes->first();

        return $terms['barcode'] === null ? $barcodes->isEmpty()
            : $barcode && $barcodes->count() === 1 && $barcode->is_primary && $barcode->unit_id === $unit->id
                && $barcode->barcode === $terms['barcode'];
    }
}
