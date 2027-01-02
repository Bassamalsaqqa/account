<?php

declare(strict_types=1);

namespace App\Application\AI\Records;

use App\Application\AI\Operations\AssistantIdentity;
use App\Application\AI\Sales\SaleCandidates;
use App\Application\Platform\SupportViewContext;
use App\Domain\Inventory\Exceptions\InvalidUnitConversionException;
use App\Domain\Inventory\Services\UnitConversionService;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Unit;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Services\Sales\SalesActorGuard;
use App\Support\Tenancy\TeamPermissionNames;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class ProductEdits
{
    private const ACTION = 'product.edit';

    private const GRANTS = ['inventory.stock.view', 'inventory.product.manage', 'ai.assistant.use'];

    private const PUBLIC_ID = '/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/';

    private const PRICE = '/\A(?:0|[1-9][0-9]{0,13})\.[0-9]{2}\z/';

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array
    {
        $required = $viewOnly ? [self::GRANTS[0]] : self::GRANTS;

        return ($viewOnly || $who->company->base_currency_code === 'ILS')
            && in_array($who->channel, ['web', 'native'], true) && ! array_diff($required, $permissions)
            ? [self::ACTION] : [];
    }

    private function authorize(AssistantIdentity $who, string $action, bool $viewOnly = false): Company
    {
        if ($action !== self::ACTION) {
            throw new InvalidArgumentException;
        }
        if (! DB::transactionLevel() || app(SupportViewContext::class)->active()) {
            throw new AuthorizationException;
        }
        $company = app(SalesActorGuard::class)->lockAndAuthorize($who->company->id, $who->actor, self::GRANTS[0]);
        $permissions = app(TeamPermissionNames::class)->forActor($who->actor, self::GRANTS);
        if (! $this->available($who, $permissions, $viewOnly)) {
            throw new AuthorizationException;
        }

        return $company;
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array{sku:string,changes:array<string,string>}
     */
    public static function normalize(string $action, array $form): array
    {
        $sku = $form['sku'] ?? null;
        $raw = $form['changes'] ?? null;
        if ($action !== self::ACTION || count($form) !== 2 || ! is_string($sku)
            || ! mb_check_encoding($sku, 'UTF-8') || Str::trim($sku) !== $sku || ! is_array($raw) || $raw === []) {
            throw new InvalidArgumentException;
        }
        $changes = [];
        foreach (['name_ar', 'name_en', 'sale_price'] as $field) {
            if (! array_key_exists($field, $raw)) {
                continue;
            }
            $value = $raw[$field];
            if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
                throw new InvalidArgumentException;
            }
            if ($field === 'sale_price') {
                if (! preg_match(self::PRICE, $value)) {
                    throw new InvalidArgumentException;
                }
                $changes[$field] = $value;
            } else {
                $name = Str::trim(SaleCandidates::label($value));
                if ($name === '') {
                    throw new InvalidArgumentException;
                }
                $changes[$field] = $name;
            }
        }
        if (count($changes) !== count($raw)) {
            throw new InvalidArgumentException;
        }

        return ['sku' => SaleCandidates::label($sku, 64), 'changes' => $changes];
    }

    /**
     * @param  array<string,mixed>  $form
     * @return array{action:string,terms:array<string,mixed>,private:array<string,mixed>}
     */
    public function prepare(AssistantIdentity $who, string $action, array $form): array
    {
        $company = $this->authorize($who, $action);
        $form = self::normalize($action, $form);
        $product = Product::where('company_id', $company->id)->where('sku', $form['sku'])->lockForUpdate()->first();
        if (! $product || ! $product->active || $product->sku !== $form['sku'] || ! preg_match(self::PUBLIC_ID, $product->public_id)) {
            throw new InvalidArgumentException;
        }
        [$code, $mapping] = $this->mapping($company, $product);
        $before = $this->snapshot($product);
        $after = array_replace($before, $form['changes']);
        if ($before === $after) {
            throw new InvalidArgumentException;
        }
        $aliases = array_values(array_filter([$product->sku, $after['name_ar'], $after['name_en']], 'is_string'));
        if (Product::withTrashed()->where('company_id', $company->id)->where('id', '!=', $product->id)
            ->where(fn ($q) => $q->whereIn('sku', $aliases)->orWhereIn('name_ar', $aliases)->orWhereIn('name_en', $aliases))
            ->lockForUpdate()->first(['id'])
            || ProductBarcode::where('company_id', $company->id)->whereIn('barcode', $aliases)->lockForUpdate()->first(['id'])) {
            throw new InvalidArgumentException;
        }
        $terms = [
            'form' => $form,
            'product' => ['id' => $product->public_id, 'label' => SaleCandidates::label($before['name_ar'] ?? $before['name_en'])],
            'sku' => $product->sku, 'before' => $before, 'after' => $after,
            'currency' => 'ILS', 'unit_code' => $code,
        ];
        $private = [
            'company_id' => $company->id, 'product_id' => $product->id,
            'revision' => hash('sha256', json_encode($product->getRawOriginal(), JSON_THROW_ON_ERROR)),
            'mapping' => $mapping,
        ];

        return ['action' => $action, 'terms' => $terms, 'private' => $private];
    }

    /** @return array{name_ar:?string,name_en:?string,sale_price:?string} */
    private function snapshot(Product $product): array
    {
        $price = $product->default_sale_price_base;
        if ($price !== null) {
            $decimal = BigDecimal::of($price)->stripTrailingZeros();
            if ($decimal->getScale() > 2 || $decimal->isNegative()) {
                throw new InvalidArgumentException;
            }
            $price = (string) $decimal->toScale(2);
        }

        return [
            'name_ar' => $product->name_ar === null ? null : SaleCandidates::label($product->name_ar),
            'name_en' => $product->name_en === null ? null : SaleCandidates::label($product->name_en),
            'sale_price' => $price,
        ];
    }

    /** @return array{string,string} */
    private function mapping(Company $company, Product $product): array
    {
        if (! $product->isStock() || ! $product->track_stock || $company->base_currency_code !== 'ILS'
            || app(CurrencyMinorUnitsResolver::class)->resolveFreshForCompany($company, 'ILS') !== 2) {
            throw new InvalidArgumentException;
        }
        $currencies = $company->currencies()->where('is_base', true)->limit(2)->lockForUpdate()->get();
        $currency = $currencies->first();
        if (! $currency || $currencies->count() !== 1 || $currency->currency_code !== 'ILS') {
            throw new InvalidArgumentException;
        }
        try {
            $base = app(UnitConversionService::class)->getHealthyBaseUnitWithLockedDeclaredUnit($product);
        } catch (InvalidUnitConversionException) {
            throw new InvalidArgumentException;
        }
        $unit = $base->getRelation('unit');
        $units = $product->productUnits()->where('company_id', $company->id)->orderBy('id')->lockForUpdate()->get();
        if (! $unit instanceof Unit || ! $base->is_default_sale || $base->default_sale_price_base !== null
            || $units->where('is_default_sale', true)->count() !== 1) {
            throw new InvalidArgumentException;
        }
        $declared = Unit::where('company_id', $company->id)->whereIn('id', $units->pluck('unit_id'))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($units as $link) {
            $definition = $declared->get($link->unit_id);
            if (! $definition || ($link->active && ! $definition->active) || ! BigDecimal::of($link->conversion_to_base)->isPositive()) {
                throw new InvalidArgumentException;
            }
        }
        $barcodes = $product->barcodes()->where('company_id', $company->id)->orderBy('id')->lockForUpdate()->get();
        foreach ($barcodes as $barcode) {
            if ($barcode->unit_id !== null && ! $units->contains('unit_id', $barcode->unit_id)) {
                throw new InvalidArgumentException;
            }
        }

        return [SaleCandidates::label($unit->code, 32), hash('sha256', json_encode([
            $currency->getRawOriginal(), $declared->map->getRawOriginal()->all(),
            $units->map->getRawOriginal()->all(), $barcodes->map->getRawOriginal()->all(),
        ], JSON_THROW_ON_ERROR))];
    }

    /**
     * @param  array<string,mixed>  $quote
     * @return array{id:string,number:string}
     */
    public function save(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array
    {
        if (! DB::transactionLevel()) {
            throw new AuthorizationException;
        }
        $form = $quote['terms']['form'] ?? null;
        if (($quote['action'] ?? null) !== self::ACTION || ! is_array($form)
            || $quote !== $this->prepare($who, self::ACTION, $form)) {
            throw new InvalidArgumentException;
        }
        $approval->consume($who, $quote, $key);
        $product = Product::where('company_id', $who->company->id)->whereKey($quote['private']['product_id'])->lockForUpdate()->firstOrFail();
        $before = $product->getRawOriginal();
        $changes = [];
        foreach (['name_ar' => 'name_ar', 'name_en' => 'name_en', 'sale_price' => 'default_sale_price_base'] as $field => $column) {
            if ($quote['terms']['before'][$field] !== $quote['terms']['after'][$field]) {
                $changes[$column] = $quote['terms']['after'][$field];
            }
        }
        $saved = app(ProductCatalogService::class)->updateProduct($product, $changes, $who->actor->id);
        $current = Product::where('company_id', $who->company->id)->whereKey($product->id)->lockForUpdate()->firstOrFail();
        $ignored = [...array_keys($changes), 'updated_at', 'updated_by'];
        if (! $saved->is($current) || (int) $current->updated_by !== (int) $who->actor->id
            || Arr::except($before, $ignored) !== Arr::except($current->getRawOriginal(), $ignored)
            || $this->snapshot($current) !== $quote['terms']['after']
            || $this->mapping($who->company, $current)[1] !== $quote['private']['mapping']) {
            throw new InvalidArgumentException;
        }

        return ['id' => $current->public_id, 'number' => $quote['terms']['sku']];
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  array<string,mixed>  $record
     */
    public function lifecycle(AssistantIdentity $who, string $action, array $terms, array $record): string
    {
        $company = $this->authorize($who, $action, true);
        $id = $record['id'] ?? null;
        if (! is_string($id) || ! preg_match(self::PUBLIC_ID, $id) || ($terms['product']['id'] ?? null) !== $id
            || ! is_string($record['number'] ?? null) || ($terms['sku'] ?? null) !== $record['number']
            || ! is_array($terms['after'] ?? null) || ($terms['currency'] ?? null) !== 'ILS' || ! is_string($terms['unit_code'] ?? null)) {
            throw new InvalidArgumentException;
        }
        $current = Product::where('company_id', $company->id)->where('public_id', $id)->lockForUpdate()->first();
        if (! $current || $current->public_id !== $id) {
            throw new InvalidArgumentException;
        }
        if (! $current->active) {
            return 'inactive';
        }
        try {
            return $current->sku === $terms['sku'] && $this->snapshot($current) === $terms['after']
                && $this->mapping($company, $current)[0] === $terms['unit_code'] ? 'active' : 'changed';
        } catch (InvalidArgumentException) {
            return 'changed';
        }
    }
}
