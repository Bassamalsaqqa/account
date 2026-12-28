<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Domain\Inventory\Exceptions\IdempotencyConflictException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\MobileApiBoundary;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Policies\ProductPolicy;
use App\Policies\WarehousePolicy;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Money\CurrencyMinorUnitsResolver;
use App\Support\Mobile\CatalogSnapshot;
use App\Support\Mobile\ProductCreationInput;
use App\Support\Mobile\ProductCreationRejected;
use App\Support\Mobile\Receipt\NativeCommandReceiptManager;
use App\Support\Mobile\Receipt\NativeWriteContextResolver;
use App\Support\Mobile\WireResponse;
use App\Support\Tenancy\CompanyContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ProductController extends Controller
{
    private const string ULID_PATTERN = '/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/';

    private const int MAX_LOOKUP_IDS = 30;

    private const int MAX_DECODED_IDS_BYTES = 809; // 30 * 26 + 29 commas

    private const int MAX_RAW_IDS_BYTES = 867; // 30 * 26 + 29 * 3 (%2C)

    private const int MAX_RAW_WAREHOUSE_BYTES = 78; // 26 * 3

    private const int MAX_RAW_LOOKUP_QUERY_BYTES = 2048;

    /** @var list<string> */
    private const array LOOKUP_CONFLICTING_PARAMS = [
        'limit',
        'search',
        'cursor',
        'catalog_snapshot_version',
    ];

    /**
     * GET /api/mobile/v1/companies/{companyId}/products
     */
    public function index(Request $request, string $companyId): JsonResponse
    {
        /** @var Company $company */
        $company = $request->attributes->get('mobile_company');
        /** @var User $user */
        $user = $request->attributes->get('mobile_user');

        // 1. Authorize permission
        if (! $this->canReadProducts($user, $company)) {
            return MobileApiBoundary::buildErrorResponse(
                code: 'FORBIDDEN',
                message: 'Action is unauthorized. Missing required catalog permissions.',
                status: 403
            );
        }

        // 1b. Opt-in exact-ID warehouse-scoped lookup mode (leaves legacy catalog requests untouched)
        $lookupQuery = $this->resolveLookupQuery($request);
        if ($lookupQuery instanceof JsonResponse) {
            return $lookupQuery;
        }
        if ($lookupQuery !== null) {
            return $this->executeExactIdLookup($company, $user, $lookupQuery);
        }

        // 2. Resolve bounded limit (absolute cap 30 per specification, OpenAPI 1..100)
        if ($request->has('limit')) {
            $rawLimit = $request->query('limit');
            if (is_array($rawLimit) || ! is_scalar($rawLimit) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', (string) $rawLimit) !== 1) {
                return MobileApiBoundary::buildErrorResponse(
                    code: 'VALIDATION_FAILED',
                    message: 'Limit must be a valid integer.',
                    status: 422
                );
            }
            $intLimit = (int) $rawLimit;
            if ($intLimit < 1 || $intLimit > 100) {
                return MobileApiBoundary::buildErrorResponse(
                    code: 'VALIDATION_FAILED',
                    message: 'Limit must be an integer between 1 and 100.',
                    status: 422
                );
            }
            $limit = min($intLimit, 30);
        } else {
            $configDefault = (int) config('mobile.max_page_limit', 30);
            if ($configDefault < 1) {
                $configDefault = 30;
            }
            $limit = min($configDefault, 30);
        }

        // 3. Resolve search (max 100 characters, literal prefix only - no leading wildcard)
        if ($request->has('search')) {
            $rawSearch = $request->query('search');
            if (is_array($rawSearch) || ! is_string($rawSearch)) {
                return MobileApiBoundary::buildErrorResponse(
                    code: 'VALIDATION_FAILED',
                    message: 'Search query must be a valid string.',
                    status: 422
                );
            }
            if (mb_strlen($rawSearch) > 100) {
                return MobileApiBoundary::buildErrorResponse(
                    code: 'VALIDATION_FAILED',
                    message: 'Search parameter cannot exceed 100 characters.',
                    status: 422
                );
            }
            $search = trim($rawSearch) !== '' ? trim($rawSearch) : null;
        } else {
            $search = null;
        }

        // 4. Resolve cursor (must be 26-char Crockford ULID uppercase pattern)
        if ($request->has('cursor')) {
            $rawCursor = $request->query('cursor');
            if (is_array($rawCursor) || ! is_string($rawCursor)) {
                return MobileApiBoundary::buildErrorResponse(
                    code: 'VALIDATION_FAILED',
                    message: 'Cursor must be a valid ULID string.',
                    status: 422
                );
            }
            if (strlen($rawCursor) > 255) {
                return MobileApiBoundary::buildErrorResponse(
                    code: 'VALIDATION_FAILED',
                    message: 'Cursor exceeds maximum length of 255 characters.',
                    status: 422
                );
            }
            if ($rawCursor !== '') {
                if (preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $rawCursor) !== 1) {
                    return MobileApiBoundary::buildErrorResponse(
                        code: 'VALIDATION_FAILED',
                        message: 'Cursor must match canonical Crockford ULID format.',
                        status: 422
                    );
                }
                $cursor = $rawCursor;
            } else {
                $cursor = null;
            }
        } else {
            $cursor = null;
        }

        // Bind page query, related DTO reads, and catalog fingerprint in ONE verified consistent read
        return CatalogSnapshot::withConsistentRead(function () use ($company, $limit, $search, $cursor): JsonResponse {
            // 5. Query Products without cost columns (Strict Server-Side Redaction)
            $query = Product::where('company_id', $company->id)
                ->where('active', true)
                ->select([
                    'id',
                    'public_id',
                    'company_id',
                    'sku',
                    'name_ar',
                    'name_en',
                    'track_stock',
                    'product_type',
                    'default_sale_price_base',
                    'base_unit_id',
                    'updated_at',
                ])
                ->with([
                    'baseUnit' => fn ($q) => $q->where('company_id', $company->id)->where('active', true),
                    'barcodes' => fn ($q) => $q->where('company_id', $company->id),
                    'balances' => $this->physicalBalances($company),
                    'productUnits' => fn ($q) => $q->where('company_id', $company->id)
                        ->where('active', true)
                        ->with(['unit' => fn ($uq) => $uq->where('company_id', $company->id)->where('active', true)]),
                ]);

            if ($search !== null) {
                $escapedSearch = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $query->where(function ($q) use ($escapedSearch, $company): void {
                    $q->where('name_ar', 'like', "{$escapedSearch}%")
                        ->orWhere('name_en', 'like', "{$escapedSearch}%")
                        ->orWhere('sku', 'like', "{$escapedSearch}%")
                        ->orWhereHas('barcodes', function ($bq) use ($escapedSearch, $company): void {
                            $bq->where('company_id', $company->id)
                                ->where('barcode', 'like', "{$escapedSearch}%");
                        });
                });
            }

            if ($cursor !== null) {
                $query->where('public_id', '>', $cursor);
            }

            $records = $query->orderBy('public_id', 'asc')
                ->limit($limit + 1)
                ->get();

            $hasMore = $records->count() > $limit;
            if ($hasMore) {
                $records = $records->slice(0, $limit);
                $nextCursor = $records->last()?->public_id;
            } else {
                $nextCursor = null;
            }

            $productsPayload = $this->projectProductDtos($records, $company);

            return $this->buildValidatedProductResponse([
                'company_id' => $company->public_id,
                'catalog_snapshot_version' => CatalogSnapshot::computeVersion($company),
                'generated_at' => now()->format('Y-m-d\TH:i:s\Z'),
                'next_cursor' => $nextCursor,
                'has_more' => $hasMore,
                'products' => $productsPayload,
            ]);
        });
    }

    /**
     * Detect and validate opt-in exact-ID lookup query parameters from the raw QUERY_STRING.
     *
     * Returns null when neither `ids` nor `warehouse_id` is targeted so legacy catalog requests
     * retain their exact historical parameter tolerance and response envelope.
     *
     * @return array{ids: list<string>, warehouse_id: string}|JsonResponse|null
     */
    private function resolveLookupQuery(Request $request): array|JsonResponse|null
    {
        $rawQueryString = $request->server->get('QUERY_STRING');
        $queryParams = $request->query->all();
        $hasQueryBagLookupKey = array_key_exists('ids', $queryParams) || array_key_exists('warehouse_id', $queryParams);

        if (! is_string($rawQueryString) || $rawQueryString === '') {
            if (! $hasQueryBagLookupKey) {
                return null;
            }

            if (array_diff(array_keys($queryParams), ['ids', 'warehouse_id']) !== []) {
                return $this->lookupValidationFailure('Unknown or conflicting query parameters are not allowed in exact-ID lookup mode.');
            }

            $rawIds = $queryParams['ids'] ?? null;
            $rawWarehouseId = $queryParams['warehouse_id'] ?? null;
            if (! is_string($rawIds) || ! is_string($rawWarehouseId)) {
                return $this->lookupValidationFailure('Both ids and warehouse_id are required scalar strings in exact-ID lookup mode.');
            }

            return $this->validateLookupValues($rawIds, $rawWarehouseId);
        }

        $pairs = explode('&', $rawQueryString);
        $targetsLookup = $hasQueryBagLookupKey;
        if (! $targetsLookup) {
            foreach ($pairs as $pair) {
                if ($pair === '') {
                    continue;
                }
                $eqPos = strpos($pair, '=');
                $rawKey = $eqPos === false ? $pair : substr($pair, 0, $eqPos);
                $decodedKey = urldecode($rawKey);
                if (
                    $decodedKey === 'ids'
                    || str_starts_with($decodedKey, 'ids[')
                    || $decodedKey === 'warehouse_id'
                    || str_starts_with($decodedKey, 'warehouse_id[')
                ) {
                    $targetsLookup = true;
                    break;
                }
            }
        }

        if (! $targetsLookup) {
            return null;
        }

        if (strlen($rawQueryString) > self::MAX_RAW_LOOKUP_QUERY_BYTES) {
            return $this->lookupValidationFailure('Lookup query string exceeds maximum allowed byte length.');
        }

        if (is_array($queryParams['ids'] ?? null) || is_array($queryParams['warehouse_id'] ?? null)) {
            return $this->lookupValidationFailure('Lookup parameters must be scalar strings, not arrays.');
        }

        if (array_diff(array_keys($queryParams), ['ids', 'warehouse_id']) !== []) {
            foreach (self::LOOKUP_CONFLICTING_PARAMS as $conflicting) {
                if (array_key_exists($conflicting, $queryParams)) {
                    return $this->lookupValidationFailure('Parameters limit, search, cursor, and catalog_snapshot_version cannot be combined with exact-ID lookup.');
                }
            }

            return $this->lookupValidationFailure('Unknown query parameters are not allowed in exact-ID lookup mode.');
        }

        $seenRaw = [];
        foreach ($pairs as $pair) {
            if ($pair === '') {
                return $this->lookupValidationFailure('Malformed empty query parameter in exact-ID lookup request.');
            }

            $eqPos = strpos($pair, '=');
            $rawKey = $eqPos === false ? $pair : substr($pair, 0, $eqPos);
            $rawVal = $eqPos === false ? '' : substr($pair, $eqPos + 1);
            $decodedKey = urldecode($rawKey);

            if (str_starts_with($decodedKey, 'ids[') || str_starts_with($decodedKey, 'warehouse_id[')) {
                return $this->lookupValidationFailure('Lookup parameters must be scalar strings, not arrays.');
            }

            if ($decodedKey !== 'ids' && $decodedKey !== 'warehouse_id') {
                if (in_array($decodedKey, self::LOOKUP_CONFLICTING_PARAMS, true)) {
                    return $this->lookupValidationFailure('Parameters limit, search, cursor, and catalog_snapshot_version cannot be combined with exact-ID lookup.');
                }

                return $this->lookupValidationFailure('Unknown query parameters are not allowed in exact-ID lookup mode.');
            }

            if (array_key_exists($decodedKey, $seenRaw)) {
                return $this->lookupValidationFailure("Duplicate query parameter '{$decodedKey}' is not allowed.");
            }

            if ($eqPos === false) {
                return $this->lookupValidationFailure("Query parameter '{$decodedKey}' must include a non-empty value.");
            }

            $seenRaw[$decodedKey] = $rawVal;
        }

        if (! array_key_exists('ids', $seenRaw)) {
            return $this->lookupValidationFailure('The ids parameter is required when warehouse_id is provided.');
        }

        if (! array_key_exists('warehouse_id', $seenRaw)) {
            return $this->lookupValidationFailure('The warehouse_id parameter is required when ids is provided.');
        }

        return $this->validateLookupValues($seenRaw['ids'], $seenRaw['warehouse_id']);
    }

    /**
     * Validate raw and decoded exact-ID lookup values.
     *
     * @return array{ids: list<string>, warehouse_id: string}|JsonResponse
     */
    private function validateLookupValues(string $rawIds, string $rawWarehouseId): array|JsonResponse
    {
        if (strlen($rawIds) < 26 || strlen($rawIds) > self::MAX_RAW_IDS_BYTES) {
            return $this->lookupValidationFailure('The ids parameter must contain 1 to 30 canonical Crockford ULIDs within raw length bounds.');
        }

        if (strlen($rawWarehouseId) < 26 || strlen($rawWarehouseId) > self::MAX_RAW_WAREHOUSE_BYTES) {
            return $this->lookupValidationFailure('The warehouse_id parameter must be a canonical Crockford ULID.');
        }

        $decodedIds = urldecode($rawIds);
        $decodedWarehouseId = urldecode($rawWarehouseId);

        if (strlen($decodedWarehouseId) !== 26 || preg_match(self::ULID_PATTERN, $decodedWarehouseId) !== 1) {
            return $this->lookupValidationFailure('The warehouse_id must match canonical Crockford ULID format.');
        }

        if (strlen($decodedIds) < 26 || strlen($decodedIds) > self::MAX_DECODED_IDS_BYTES) {
            return $this->lookupValidationFailure('The ids parameter must contain 1 to 30 comma-separated Crockford ULIDs.');
        }

        $parts = explode(',', $decodedIds);
        if (count($parts) > self::MAX_LOOKUP_IDS) {
            return $this->lookupValidationFailure('The ids parameter must contain between 1 and 30 items.');
        }

        foreach ($parts as $part) {
            if (preg_match(self::ULID_PATTERN, $part) !== 1) {
                return $this->lookupValidationFailure('Each id in ids must match canonical Crockford ULID format.');
            }
        }

        if (count(array_unique($parts)) !== count($parts)) {
            return $this->lookupValidationFailure('Duplicate product IDs are not allowed in ids.');
        }

        return [
            'ids' => $parts,
            'warehouse_id' => $decodedWarehouseId,
        ];
    }

    private function lookupValidationFailure(string $message): JsonResponse
    {
        return MobileApiBoundary::buildErrorResponse(
            code: 'VALIDATION_FAILED',
            message: $message,
            status: 422
        );
    }

    /**
     * Execute bounded exact-ID product lookup scoped to one active, non-transit company warehouse.
     *
     * @param  array{ids: list<string>, warehouse_id: string}  $lookupQuery
     */
    private function executeExactIdLookup(Company $company, User $user, array $lookupQuery): JsonResponse
    {
        return CatalogSnapshot::withConsistentRead(function () use ($company, $user, $lookupQuery): JsonResponse {
            $warehouse = Warehouse::where('company_id', $company->id)
                ->where('public_id', $lookupQuery['warehouse_id'])
                ->where('active', true)
                ->where('is_transit', false)
                ->first();

            if ($warehouse === null) {
                return $this->lookupValidationFailure('The specified warehouse is invalid, inactive, or in-transit.');
            }

            if (! app(WarehousePolicy::class)->view($user, $warehouse)) {
                return MobileApiBoundary::buildErrorResponse(
                    code: 'FORBIDDEN',
                    message: 'Action is unauthorized. Missing required warehouse read permissions.',
                    status: 403
                );
            }

            $records = Product::where('company_id', $company->id)
                ->where('active', true)
                ->whereIn('public_id', $lookupQuery['ids'])
                ->select([
                    'id',
                    'public_id',
                    'company_id',
                    'sku',
                    'name_ar',
                    'name_en',
                    'track_stock',
                    'product_type',
                    'default_sale_price_base',
                    'base_unit_id',
                    'updated_at',
                ])
                ->with([
                    'baseUnit' => fn ($q) => $q->where('company_id', $company->id)->where('active', true),
                    'barcodes' => fn ($q) => $q->where('company_id', $company->id),
                    'balances' => fn ($q) => $q->where('company_id', $company->id)->where('warehouse_id', $warehouse->id),
                    'productUnits' => fn ($q) => $q->where('company_id', $company->id)
                        ->where('active', true)
                        ->with(['unit' => fn ($uq) => $uq->where('company_id', $company->id)->where('active', true)]),
                ])
                ->orderBy('public_id', 'asc')
                ->limit(count($lookupQuery['ids']))
                ->get();

            $productsPayload = $this->projectProductDtos($records, $company, (int) $warehouse->id);

            return $this->buildValidatedProductResponse([
                'company_id' => $company->public_id,
                'generated_at' => now()->format('Y-m-d\TH:i:s\Z'),
                'lookup_context' => [
                    'mode' => 'exact_ids',
                    'schema_version' => '1',
                    'warehouse_id' => $warehouse->public_id,
                    'requested_ids' => $lookupQuery['ids'],
                ],
                'products' => $productsPayload,
            ]);
        });
    }

    /**
     * Project company-scoped product models into Mobile V1 product DTOs without cost fields.
     *
     * @param  EloquentCollection<int, Product>  $records
     * @return list<array<string, mixed>>
     */
    private function projectProductDtos(EloquentCollection $records, Company $company, ?int $scopedWarehouseId = null): array
    {
        $productsPayload = [];
        foreach ($records as $product) {
            // 1. Price validation
            if ($product->default_sale_price_base !== null) {
                try {
                    $baseUnitPrice = (string) BigDecimal::of((string) $product->default_sale_price_base)
                        ->toScale(6, RoundingMode::UNNECESSARY);
                } catch (Throwable) {
                    throw new HttpResponseException(MobileApiBoundary::buildErrorResponse(
                        code: 'CONTRACT_INCOMPATIBLE',
                        message: 'Product unit price cannot be represented in exact 6 decimal scale without rounding.',
                        status: 409
                    ));
                }
            } else {
                $baseUnitPrice = null;
            }

            // 2. Base unit validation (Finding 3)
            $baseUnit = $product->baseUnit;
            if ($baseUnit === null || (int) $baseUnit->company_id !== (int) $company->id || ! $baseUnit->active) {
                throw new HttpResponseException(MobileApiBoundary::buildErrorResponse(
                    code: 'CONTRACT_INCOMPATIBLE',
                    message: 'Product declared base unit is missing, inactive, or belongs to another company.',
                    status: 409
                ));
            }

            // 3. ProductUnits validation (Finding 3: Canonical SalesDocumentRules::selectedUnit invariants)
            $activeUnits = $product->productUnits->where('company_id', $company->id)->where('active', true);
            if ($activeUnits->isEmpty()) {
                throw new HttpResponseException(MobileApiBoundary::buildErrorResponse(
                    code: 'CONTRACT_INCOMPATIBLE',
                    message: 'Product has no active product units.',
                    status: 409
                ));
            }

            // Verify each active product unit has an active, same-company unit and valid conversion factor
            foreach ($activeUnits as $pu) {
                if ($pu->unit === null || (int) $pu->unit->company_id !== (int) $company->id || ! $pu->unit->active) {
                    throw new HttpResponseException(MobileApiBoundary::buildErrorResponse(
                        code: 'CONTRACT_INCOMPATIBLE',
                        message: 'Product unit references missing, inactive, or foreign unit.',
                        status: 409
                    ));
                }
                try {
                    $conv = BigDecimal::of((string) $pu->conversion_to_base);
                    if (! $conv->isPositive()) {
                        throw new \InvalidArgumentException;
                    }
                    $conv->toScale(6, RoundingMode::UNNECESSARY);
                } catch (Throwable) {
                    throw new HttpResponseException(MobileApiBoundary::buildErrorResponse(
                        code: 'CONTRACT_INCOMPATIBLE',
                        message: 'Unit conversion factor must be positive and representable in 6 decimal scale.',
                        status: 409
                    ));
                }
            }

            // Exactly one base unit invariant matching products.base_unit_id with conversion 1.000000
            $baseRows = $activeUnits->where('is_base', true);
            if ($baseRows->count() !== 1) {
                throw new HttpResponseException(MobileApiBoundary::buildErrorResponse(
                    code: 'CONTRACT_INCOMPATIBLE',
                    message: 'Product must have exactly one active base ProductUnit row.',
                    status: 409
                ));
            }
            /** @var ProductUnit $basePu */
            $basePu = $baseRows->first();
            if ((int) $basePu->unit_id !== (int) $product->base_unit_id) {
                throw new HttpResponseException(MobileApiBoundary::buildErrorResponse(
                    code: 'CONTRACT_INCOMPATIBLE',
                    message: 'Base ProductUnit unit_id does not match product base_unit_id.',
                    status: 409
                ));
            }
            if (! BigDecimal::of((string) $basePu->conversion_to_base)->isEqualTo(BigDecimal::one())) {
                throw new HttpResponseException(MobileApiBoundary::buildErrorResponse(
                    code: 'CONTRACT_INCOMPATIBLE',
                    message: 'Base ProductUnit must have conversion factor of exactly 1.000000.',
                    status: 409
                ));
            }

            // Exactly one active default sales unit invariant
            $defaultRows = $activeUnits->where('is_default_sale', true);
            if ($defaultRows->count() !== 1) {
                throw new HttpResponseException(MobileApiBoundary::buildErrorResponse(
                    code: 'CONTRACT_INCOMPATIBLE',
                    message: 'Exactly one active default sales unit is required.',
                    status: 409
                ));
            }
            /** @var ProductUnit $defaultPu */
            $defaultPu = $defaultRows->first();

            // Default unit payload calculation
            try {
                if ($defaultPu->default_sale_price_base !== null) {
                    $defaultSalePrice = (string) BigDecimal::of((string) $defaultPu->default_sale_price_base)
                        ->toScale(6, RoundingMode::UNNECESSARY);
                } elseif ($product->default_sale_price_base !== null) {
                    $defaultSalePrice = (string) BigDecimal::of((string) $product->default_sale_price_base)
                        ->multipliedBy(BigDecimal::of((string) $defaultPu->conversion_to_base))
                        ->toScale(6, RoundingMode::UNNECESSARY);
                } else {
                    $defaultSalePrice = null;
                }
            } catch (Throwable) {
                throw new HttpResponseException(MobileApiBoundary::buildErrorResponse(
                    code: 'CONTRACT_INCOMPATIBLE',
                    message: 'Default sales unit price cannot be represented without rounding.',
                    status: 409
                ));
            }

            $defaultUnitPayload = [
                'unit_id' => $defaultPu->unit->public_id,
                'product_unit_id' => $defaultPu->unit->public_id,
                'conversion_to_base' => (string) BigDecimal::of((string) $defaultPu->conversion_to_base)->toScale(6, RoundingMode::UNNECESSARY),
                'sale_price' => $defaultSalePrice,
            ];

            // Build units payload
            $unitsPayload = [];
            foreach ($activeUnits as $pu) {
                try {
                    if ($pu->default_sale_price_base !== null) {
                        $puSalePrice = (string) BigDecimal::of((string) $pu->default_sale_price_base)->toScale(6, RoundingMode::UNNECESSARY);
                    } elseif ($product->default_sale_price_base !== null) {
                        $puSalePrice = (string) BigDecimal::of((string) $product->default_sale_price_base)
                            ->multipliedBy(BigDecimal::of((string) $pu->conversion_to_base))
                            ->toScale(6, RoundingMode::UNNECESSARY);
                    } else {
                        $puSalePrice = null;
                    }
                } catch (Throwable) {
                    throw new HttpResponseException(MobileApiBoundary::buildErrorResponse(
                        code: 'CONTRACT_INCOMPATIBLE',
                        message: 'Unit sale price cannot be represented without rounding.',
                        status: 409
                    ));
                }

                $unitsPayload[] = [
                    'product_unit_id' => $pu->unit->public_id,
                    'unit_id' => $pu->unit->public_id,
                    'code' => (string) $pu->unit->code,
                    'name' => (string) $pu->unit->displayName(),
                    'conversion_to_base' => (string) BigDecimal::of((string) $pu->conversion_to_base)->toScale(6, RoundingMode::UNNECESSARY),
                    'is_base' => (bool) $pu->is_base,
                    'is_default_sale' => (bool) $pu->is_default_sale,
                    'sale_price' => $puSalePrice,
                ];
            }

            $availableQuantity = $this->availableQuantity($product, $company, $scopedWarehouseId);

            $productsPayload[] = [
                'id' => $product->public_id,
                'sku' => (string) $product->sku,
                'barcode' => $this->saleBarcode($product, $defaultPu),
                'name' => (string) $product->displayName(),
                'unit_price' => $baseUnitPrice,
                'tax_rate' => null,
                'tax_rate_id' => null,
                'is_tracked' => (bool) $product->track_stock,
                'available_quantity' => $availableQuantity,
                'base_unit' => [
                    'id' => $baseUnit->public_id,
                    'code' => (string) $baseUnit->code,
                    'name' => (string) $baseUnit->displayName(),
                ],
                'default_unit' => $defaultUnitPayload,
                'units' => $unitsPayload,
            ];
        }

        return $productsPayload;
    }

    /**
     * Build JSON response and enforce authoritative product-catalog-response boundary schema.
     *
     * @param  array<string, mixed>  $payload
     */
    private function buildValidatedProductResponse(array $payload): JsonResponse
    {
        $response = response()->json($payload, 200, [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
        ]);

        if (! WireResponse::accepts(json_decode((string) $response->getContent()), 'product-catalog-response')) {
            throw new HttpResponseException(MobileApiBoundary::buildErrorResponse(
                code: 'CONTRACT_INCOMPATIBLE',
                message: 'Existing data cannot be represented by Mobile V1.',
                status: 409
            ));
        }

        return $response;
    }

    private function saleBarcode(Product $product, ProductUnit $sale): ?string
    {
        // A null unit identifies the product only. It does not prove which package was scanned.
        $matching = $product->barcodes->filter(fn (ProductBarcode $row) => $row->company_id === $product->company_id
            && $row->unit_id !== null && $row->unit_id === $sale->unit_id
            && trim($row->barcode) !== '' && trim($row->barcode) === $row->barcode)->sortBy('id');

        return ($matching->firstWhere('is_primary', true) ?? $matching->first())?->barcode;
    }

    private function supportsSalePriceChange(Product $product, ProductUnit $sale): bool
    {
        return $product->active && $sale->active && $sale->is_default_sale && $sale->is_base
            && $sale->unit_id === $product->base_unit_id && $sale->default_sale_price_base === null
            && BigDecimal::of((string) $sale->conversion_to_base)->isEqualTo(1);
    }

    private function physicalBalances(Company $company): Closure
    {
        return fn ($query) => $query->where('company_id', $company->id)
            ->whereHas('warehouse', fn ($warehouse) => $warehouse->where('company_id', $company->id)
                ->where('is_transit', false)->where('active', true));
    }

    private function availableQuantity(Product $product, Company $company, ?int $scopedWarehouseId = null): string
    {
        $qty = BigDecimal::zero();
        if ($product->track_stock) {
            foreach ($product->balances as $balance) {
                if (
                    (int) $balance->company_id === (int) $company->id
                    && ($scopedWarehouseId === null || (int) $balance->warehouse_id === $scopedWarehouseId)
                ) {
                    $qty = $qty->plus((string) $balance->quantity_base);
                }
            }
        }
        if ($qty->isNegative()) {
            $qty = BigDecimal::zero();
        }
        try {
            return (string) $qty->toScale(6, RoundingMode::UNNECESSARY);
        } catch (Throwable) {
            throw new HttpResponseException(MobileApiBoundary::buildErrorResponse(
                code: 'CONTRACT_INCOMPATIBLE',
                message: 'Available quantity cannot be represented without rounding.',
                status: 409
            ));
        }
    }

    /**
     * GET /api/mobile/v1/companies/{companyId}/products/{productId}
     */
    public function show(
        Request $request,
        string $companyId,
        string $productId,
        CurrencyMinorUnitsResolver $minorUnitsResolver
    ): JsonResponse {
        /** @var Company $company */
        $company = $request->attributes->get('mobile_company');
        /** @var User $user */
        $user = $request->attributes->get('mobile_user');

        if (! $this->canReadProducts($user, $company)) {
            return MobileApiBoundary::buildErrorResponse(
                code: 'FORBIDDEN',
                message: 'Action is unauthorized. Missing required products permission.',
                status: 403
            );
        }

        if (preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $productId) !== 1) {
            return MobileApiBoundary::buildErrorResponse(
                code: 'NOT_FOUND',
                message: 'The requested product was not found.',
                status: 404
            );
        }

        $product = Product::where('company_id', $company->id)
            ->where('public_id', $productId)
            ->with([
                'baseUnit' => fn ($q) => $q->where('company_id', $company->id),
                'productUnits' => fn ($q) => $q->where('company_id', $company->id),
                'productUnits.unit' => fn ($q) => $q->where('company_id', $company->id),
                'balances' => $this->physicalBalances($company),
                'barcodes' => fn ($q) => $q->where('company_id', $company->id),
            ])
            ->first();

        if ($product === null) {
            return MobileApiBoundary::buildErrorResponse(
                code: 'NOT_FOUND',
                message: 'The requested product was not found.',
                status: 404
            );
        }

        app(CompanyContext::class)->setCompany($company, $user);
        $canViewCost = app(ProductPolicy::class)->viewCost($user);
        $cmu = $minorUnitsResolver->resolve((string) $company->base_currency_code, $company);

        $salePrice = $product->default_sale_price_base !== null
            ? (string) BigDecimal::of((string) $product->default_sale_price_base)->toScale(6, RoundingMode::UNNECESSARY)
            : null;

        $purchaseCost = ($canViewCost && $product->default_purchase_cost_base !== null)
            ? (string) BigDecimal::of((string) $product->default_purchase_cost_base)->toScale(6, RoundingMode::UNNECESSARY)
            : null;

        $stock = $this->availableQuantity($product, $company);
        $minStock = $product->minimum_stock_base !== null
            ? (string) BigDecimal::of((string) $product->minimum_stock_base)->toScale(6, RoundingMode::UNNECESSARY)
            : null;

        $units = $product->productUnits->map(function (ProductUnit $pu): array {
            $u = $pu->unit;

            return [
                'id' => $u ? (string) $u->public_id : (string) $pu->id,
                'unit_id' => $u ? (string) $u->public_id : null,
                'unit_code' => $u ? (string) $u->code : '',
                'unit_name' => $u ? (string) $u->displayName() : '',
                'conversion_factor' => (string) BigDecimal::of((string) ($pu->conversion_to_base ?? '1.000000'))->toScale(6, RoundingMode::HALF_UP),
                'sale_price' => $pu->default_sale_price_base !== null ? (string) BigDecimal::of((string) $pu->default_sale_price_base)->toScale(6, RoundingMode::UNNECESSARY) : null,
                'is_base' => (bool) $pu->is_base,
                'is_default_sale' => (bool) $pu->is_default_sale,
            ];
        })->values()->all();

        $defaults = $product->productUnits->filter(fn (ProductUnit $pu) => $pu->company_id === $company->id
            && $pu->active && $pu->is_default_sale);
        $sale = $defaults->count() === 1 ? $defaults->first() : null;
        if (! $product->active || ! $product->baseUnit?->active || $product->baseUnit->company_id !== $company->id
            || ! $sale?->unit?->active || $sale->unit->company_id !== $company->id) {
            $sale = null;
        }

        $canEdit = $user->hasPermissionTo('inventory.product.manage') && $product->active && $product->baseUnit?->active
            && $product->productUnits->contains(fn (ProductUnit $unit) => $unit->active && $unit->is_base
                && $unit->unit_id === $product->base_unit_id && BigDecimal::of((string) $unit->conversion_to_base)->isEqualTo(1));

        return response()->json([
            'id' => (string) $product->public_id,
            'sku' => (string) $product->sku,
            'name' => (string) $product->displayName(),
            'name_ar' => $product->name_ar,
            'name_en' => $product->name_en,
            'sale_unit_id' => $sale?->unit?->public_id,
            'sale_barcode' => $sale ? $this->saleBarcode($product, $sale) : null,
            'can_edit_sale_price' => $canEdit && $sale && $this->supportsSalePriceChange($product, $sale),
            'can_edit_names' => $canEdit,
            'can_edit_cost' => $canViewCost && $canEdit,
            'can_edit_barcode' => $canEdit
                && $this->editableBarcode($product, $product->barcodes),
            'barcode' => $product->barcodes->firstWhere('is_primary', true)->barcode ?? '',
            'currency' => (string) $company->base_currency_code,
            'currency_minor_units' => $cmu,
            'sale_price' => $salePrice,
            'price_ils' => $salePrice,
            'purchase_cost' => $purchaseCost,
            'cost_ils' => $purchaseCost,
            'base_unit' => $product->baseUnit ? [
                'id' => (string) $product->baseUnit->public_id,
                'code' => (string) $product->baseUnit->code,
                'name' => (string) $product->baseUnit->displayName(),
                'symbol' => $product->baseUnit->symbol_en ?? $product->baseUnit->symbol_ar,
                'allows_fraction' => (bool) $product->baseUnit->allows_fraction,
                'decimal_places' => (int) $product->baseUnit->decimal_places,
            ] : null,
            'units' => $units,
            'available_quantity' => $stock,
            'stock_count' => $stock,
            'min_stock_threshold' => $minStock,
            'is_stock_tracked' => (bool) $product->track_stock,
            'is_weighted' => false,
            'active' => (bool) $product->active,
        ], 200, [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
        ]);
    }

    /**
     * POST /api/mobile/v1/companies/{companyId}/products
     */
    public function store(Request $request, string $companyId, ProductCatalogService $catalogService): JsonResponse
    {
        /** @var Company $company */
        $company = $request->attributes->get('mobile_company');
        /** @var User $user */
        $user = $request->attributes->get('mobile_user');

        if (! $user->hasPermissionTo('inventory.product.manage')) {
            return MobileApiBoundary::buildErrorResponse(
                code: 'FORBIDDEN',
                message: 'Action is unauthorized. Missing required inventory.product.manage permission.',
                status: 403
            );
        }

        $rawKey = $request->header('Idempotency-Key') ?? $request->header('X-Idempotency-Key');
        $idempotencyKey = is_string($rawKey) ? trim($rawKey) : '';
        if ($idempotencyKey === '') {
            return MobileApiBoundary::buildErrorResponse(
                code: 'MISSING_IDEMPOTENCY_KEY',
                message: 'Idempotency-Key header is required for this operation.',
                status: 422
            );
        }

        if (! preg_match('/\A[\x20-\x7e]{1,128}\z/', $idempotencyKey)) {
            return MobileApiBoundary::buildErrorResponse(
                code: 'VALIDATION_FAILED',
                message: 'Use an Idempotency-Key of up to 128 printable ASCII characters.',
                status: 422
            );
        }

        $recovery = $request->headers->has('X-Product-Create-Recovery');
        if ($recovery && ($request->headers->all('X-Product-Create-Recovery') !== ['v1']
            || $request->headers->all('Idempotency-Key') !== [$idempotencyKey]
            || $request->headers->has('X-Idempotency-Key'))) {
            return MobileApiBoundary::buildErrorResponse(code: 'VALIDATION_FAILED', message: 'Invalid product recovery headers.', status: 422);
        }

        try {
            $raw = (string) $request->getContent();
            $digest = $recovery ? hash('sha256', $raw) : null;
            $fields = ProductCreationInput::fieldsFromJson($raw);
            $permissions = ['inventory.product.manage'];
            if (array_key_exists('cost_ils', $fields) || array_key_exists('default_purchase_cost_base', $fields)) {
                $permissions[] = 'inventory.cost.view';
            }

            try {
                $input = ProductCreationInput::validate($fields);
            } catch (ValidationException $e) {
                // A phone can send invalid text. Keep ambiguous legacy aliases out of recovery.
                if (! $recovery || array_diff(array_keys($fields), ['name_ar', 'name_en', 'barcode', 'base_unit_id', 'price_ils', 'cost_ils'])) {
                    throw $e;
                }
                $input = null;
            }

            $result = app(NativeCommandReceiptManager::class)->execute(
                companyId: (int) $company->id,
                actor: $user,
                token: $request->attributes->get('mobile_token'),
                device: $request->attributes->get('mobile_device'),
                commandType: 'product_create',
                idempotencyKey: $idempotencyKey,
                canonicalPayload: $input ?? ['request_sha256' => $digest],
                requiredPermissions: $permissions,
                executor: function (Company $company, User $user) use ($input, $catalogService, $recovery): array {
                    if ($input === null) {
                        throw ProductCreationRejected::withMessages(['product' => 'Invalid product input.']);
                    }
                    app(CompanyContext::class)->setCompany($company, $user);

                    $units = Unit::where('company_id', $company->id)->where('active', true);
                    $publicId = $input['base_unit_id'];
                    if ($publicId !== null) {
                        $units->where('public_id', $publicId);
                    }
                    $unit = $units->orderBy('id')->lockForUpdate()->first();
                    if ($unit === null || ! preg_match(self::ULID_PATTERN, (string) $unit->public_id)
                        || ($publicId !== null && $unit->public_id !== $publicId)) {
                        throw ProductCreationRejected::withMessages(['base_unit_id' => 'Refresh the catalog and select an active unit.']);
                    }

                    $barcode = $input['barcode'];
                    unset($input['barcode']);
                    $input['base_unit_id'] = $unit->id;
                    // V1 catalog reads require a nonempty SKU even when the phone omits it.
                    $requestedSku = $input['sku'];
                    $input['sku'] ??= 'M-'.Str::ulid();
                    try {
                        $product = $catalogService->createProduct($company, $input, (int) $user->id);
                    } catch (UniqueConstraintViolationException $e) {
                        if ($recovery && ($requestedSku === null || ! Product::withTrashed()->where('company_id', $company->id)
                            ->where('sku', $requestedSku)->lockForUpdate()->exists())) {
                            throw $e;
                        }
                        throw ProductCreationRejected::withMessages(['sku' => 'This SKU is already in use. Enter a different SKU.']);
                    }
                    if ($barcode !== null) {
                        try {
                            $catalogService->addBarcode($product, $barcode, (int) $unit->id, true);
                        } catch (UniqueConstraintViolationException $e) {
                            if ($recovery && ! ProductBarcode::where('company_id', $company->id)->where('barcode', $barcode)->lockForUpdate()->exists()) {
                                throw $e;
                            }
                            throw ProductCreationRejected::withMessages(['barcode' => 'This barcode is already in use. Enter a different barcode.']);
                        }
                    }

                    return [
                        'status' => 201,
                        'entity_type' => 'product',
                        'entity_id' => (int) $product->id,
                        'entity_public_id' => $product->public_id,
                        'snapshot' => [
                            'id' => (string) $product->public_id,
                            'name' => $product->displayName(),
                            'sku' => $product->sku,
                            'price_ils' => $product->default_sale_price_base === null ? null
                                : (string) BigDecimal::of($product->default_sale_price_base)->toScale(2, RoundingMode::Unnecessary),
                            'stock_count' => '0.0000',
                        ],
                    ];
                },
                productRecoveryDigest: $digest,
            );
        } catch (ValidationException $e) {
            return MobileApiBoundary::buildErrorResponse(
                code: 'VALIDATION_FAILED',
                message: $e->validator->errors()->first(),
                status: 422,
                details: $e->errors(),
            );
        } catch (IdempotencyConflictException) {
            return MobileApiBoundary::buildErrorResponse(code: 'IDEMPOTENCY_KEY_CONFLICT', message: 'This key was already used for a different request.', status: 409);
        } catch (AuthorizationException) {
            return MobileApiBoundary::buildErrorResponse(code: 'FORBIDDEN', message: 'Product creation is restricted.', status: 403);
        }

        $headers = ['Cache-Control' => 'no-store', 'Idempotency-Key' => $idempotencyKey];
        if ($result['outcome'] === 'replay') {
            $headers['X-Idempotent-Replay'] = 'true';
        }

        if ($result['receipt']->status === 'rejected') {
            return MobileApiBoundary::buildErrorResponse(
                code: 'PRODUCT_CREATE_REJECTED',
                message: 'Product creation was rejected.',
                status: 422,
                details: $result['snapshot'],
                headers: $headers,
            );
        }

        return response()->json($result['snapshot'], $result['status'], $headers);
    }

    /** @param array<string,mixed> $edit */
    private function editCatalog(Company $company, Product $product, User $user, array $edit, ProductCatalogService $catalog): JsonResponse
    {
        $invalid = fn () => MobileApiBoundary::buildErrorResponse(code: 'VALIDATION_FAILED', message: 'Check the product details.', status: 422);
        $conflict = fn () => MobileApiBoundary::buildErrorResponse(code: 'CATALOG_CHANGED', message: 'Refresh the product or edit it on the web.', status: 409);
        $cost = array_key_exists('cost', $edit);
        $barcode = array_key_exists('barcode', $edit);
        if (array_diff_key($edit, array_flip(['name_ar', 'name_en', 'unit_id', 'cost', 'barcode']))
            || count($edit) < 2
            || ! is_string($edit['unit_id'] ?? null) || ! preg_match(self::ULID_PATTERN, $edit['unit_id'])) {
            return $invalid();
        }
        if ($cost && ! app(ProductPolicy::class)->viewCost($user)) {
            return MobileApiBoundary::buildErrorResponse(code: 'FORBIDDEN', message: 'Cost editing is restricted.', status: 403);
        }
        foreach (['name_ar', 'name_en', 'cost', 'barcode'] as $field) {
            if (array_key_exists($field, $edit) && (! is_array($edit[$field]) || count($edit[$field]) !== 2 || ! array_key_exists('previous', $edit[$field])
                || ! is_string($edit[$field]['value'] ?? null) || ($edit[$field]['previous'] !== null && ! is_string($edit[$field]['previous'])))) {
                return $invalid();
            }
        }
        try {
            $data = [];
            $prior = $edit['cost']['previous'] ?? null;
            if ($cost) {
                $decimal = static fn (mixed $value, int $scale) => BigDecimal::of(NativeWriteContextResolver::validateDecimalString($value, 'cost', $scale, false, true));
                $value = $decimal($edit['cost']['value'], 2);
                if ($value->isNegative()) {
                    return $invalid();
                }
                $prior = $prior === null ? null : $decimal($prior, 6);
                $data['default_purchase_cost_base'] = (string) $value->toScale(6);
            }
            $code = $barcode ? trim($edit['barcode']['value']) : null;
            if ($code !== null && ($code === '' || mb_strlen($code) > 128)) {
                return $invalid();
            }

            $current = Product::where('company_id', $company->id)->lockForUpdate()->findOrFail($product->id);
            foreach (['name_ar', 'name_en'] as $field) {
                if (isset($edit[$field])) {
                    if ($current->getAttribute($field) !== $edit[$field]['previous']) {
                        return $conflict();
                    }
                    $data[$field] = $edit[$field]['value'];
                }
            }
            $stored = $current->default_purchase_cost_base;
            if ($cost && ($stored === null ? $prior !== null : ! $prior?->isEqualTo($stored))) {
                return $conflict();
            }
            if (! $current->active || ! Unit::where('company_id', $company->id)->whereKey($current->base_unit_id)
                ->where('active', true)->where('public_id', $edit['unit_id'])->lockForUpdate()->first()
                || ! $current->productUnits()->where('company_id', $company->id)->where('unit_id', $current->base_unit_id)
                    ->where('active', true)->where('is_base', true)->where('conversion_to_base', 1)->lockForUpdate()->first()) {
                return $conflict();
            }
            if ($code !== null) {
                $rows = $current->barcodes()->where('company_id', $company->id)->lockForUpdate()->get();
                $primary = $rows->firstWhere('is_primary', true);
                if (! $this->editableBarcode($current, $rows) || $primary?->barcode !== $edit['barcode']['previous']) {
                    return $conflict();
                }
                if ($primary?->barcode !== $code) {
                    if ($primary !== null) {
                        $catalog->removeBarcode($current, $primary->id);
                    }
                    $catalog->addBarcode($current, $code, $current->base_unit_id, true);
                }
            }
            $updated = $catalog->updateProduct($current, $data, (int) $user->id);

            return response()->json(['id' => $updated->public_id, 'catalog_saved' => true] + ($code === null ? [] : ['barcode' => $code]), 200, ['Cache-Control' => 'no-store']);
        } catch (Throwable) {
            return $invalid();
        }
    }

    /** @param EloquentCollection<int,ProductBarcode> $rows */
    private function editableBarcode(Product $product, EloquentCollection $rows): bool
    {
        $primary = $rows->where('is_primary', true);
        $row = $primary->first();

        return $rows->isEmpty() || ($primary->count() === 1 && $row !== null
            && $row->unit_id === $product->base_unit_id && strtoupper((string) $row->type) === 'CODE128');
    }

    /** A price edit must never resubmit translated names, a barcode or a cost from the phone. */
    private function changeSalePrice(Company $company, Product $product, User $user, mixed $change, ProductCatalogService $catalog): JsonResponse
    {
        if (! is_array($change) || count($change) !== 3 || ! is_string($change['unit_id'] ?? null)
            || ! preg_match(self::ULID_PATTERN, $change['unit_id']) || ! array_key_exists('previous', $change)) {
            return MobileApiBoundary::buildErrorResponse(code: 'VALIDATION_FAILED', message: 'Select the product unit again.', status: 422);
        }

        $scale = app(CurrencyMinorUnitsResolver::class)->resolveForCompany($company, (string) $company->base_currency_code);
        try {
            $price = BigDecimal::of(NativeWriteContextResolver::validateDecimalString($change['price'] ?? null, 'price', $scale));
            $previous = $change['previous'] === null ? null : BigDecimal::of(NativeWriteContextResolver::validateDecimalString($change['previous'], 'previous', 6, false, true));
        } catch (\InvalidArgumentException) {
            return MobileApiBoundary::buildErrorResponse(code: 'VALIDATION_FAILED', message: 'Check the sale price.', status: 422);
        }

        app(CompanyContext::class)->setCompany($company, $user);

        $current = Product::where('company_id', $company->id)->lockForUpdate()->findOrFail($product->id);
        $units = ProductUnit::where('company_id', $company->id)->where('product_id', $current->id)
            ->where('is_default_sale', true)->where('active', true)->lockForUpdate()->get();
        $unit = $units->first();
        $stored = $current->default_sale_price_base;
        $unchanged = $stored === null ? $previous === null : $previous?->isEqualTo($stored);
        $alreadyApplied = $stored !== null && $price->isEqualTo($stored);
        if ($units->count() !== 1 || ! $unit || ! $this->supportsSalePriceChange($current, $unit)
            || ! Unit::where('company_id', $company->id)->whereKey($unit->unit_id)->where('active', true)
                ->where('public_id', $change['unit_id'])->lockForUpdate()->first(['id'])
            || ! $unchanged) {
            return MobileApiBoundary::buildErrorResponse(code: 'CATALOG_CHANGED', message: 'Refresh the product or edit its unit price on the web.', status: 409);
        }
        if (! $alreadyApplied) {
            $catalog->updateProduct($current, ['default_sale_price_base' => (string) $price->toScale(6)], (int) $user->id);
        }

        return response()->json(['id' => $current->public_id, 'sale_price' => (string) $price->toScale(6)], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * PUT /api/mobile/v1/companies/{companyId}/products/{productId}
     */
    public function update(Request $request, string $companyId, string $productId, ProductCatalogService $catalogService): JsonResponse
    {
        /** @var Company $company */
        $company = $request->attributes->get('mobile_company');
        /** @var User $user */
        $user = $request->attributes->get('mobile_user');

        if (! $user->hasPermissionTo('inventory.product.manage')) {
            return MobileApiBoundary::buildErrorResponse(
                code: 'FORBIDDEN',
                message: 'Action is unauthorized. Missing required inventory.product.manage permission.',
                status: 403
            );
        }

        $rawKey = $request->header('Idempotency-Key') ?? $request->header('X-Idempotency-Key');
        $idempotencyKey = is_string($rawKey) ? trim($rawKey) : '';
        if ($idempotencyKey === '') {
            return MobileApiBoundary::buildErrorResponse(
                code: 'MISSING_IDEMPOTENCY_KEY',
                message: 'Idempotency-Key header is required for this operation.',
                status: 422
            );
        }

        if (preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $productId) !== 1) {
            return MobileApiBoundary::buildErrorResponse(
                code: 'NOT_FOUND',
                message: 'The requested product was not found.',
                status: 404
            );
        }

        $product = Product::where('company_id', $company->id)
            ->where('public_id', $productId)
            ->first();

        if ($product === null) {
            return MobileApiBoundary::buildErrorResponse(
                code: 'NOT_FOUND',
                message: 'The requested product was not found.',
                status: 404
            );
        }

        // Preserve exact originals before Laravel's string normalization.
        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload) || $payload === [] || strlen($idempotencyKey) > 128) {
            return $this->invalidEdit();
        }
        $permissions = ['inventory.product.manage'];
        if (array_key_exists('cost_ils', $payload) || array_key_exists('default_purchase_cost_base', $payload)
            || (is_array($payload['catalog_edit'] ?? null) && array_key_exists('cost', $payload['catalog_edit']))) {
            $permissions[] = 'inventory.cost.view';
        }

        try {
            $result = app(NativeCommandReceiptManager::class)->execute(
                (int) $company->id, $user, $request->attributes->get('mobile_token'), $request->attributes->get('mobile_device'),
                'product_update', $idempotencyKey, ['product_id' => $productId, 'command' => $payload], $permissions,
                function (Company $company, User $user) use ($product, $payload, $catalogService): array {
                    app(CompanyContext::class)->setCompany($company, $user);
                    $response = match (true) {
                        array_key_exists('catalog_edit', $payload) => count($payload) === 1 && is_array($payload['catalog_edit'])
                            ? $this->editCatalog($company, $product, $user, $payload['catalog_edit'], $catalogService)
                            : $this->invalidEdit(),
                        array_key_exists('sale_price_change', $payload) => count($payload) === 1
                            ? $this->changeSalePrice($company, $product, $user, $payload['sale_price_change'], $catalogService)
                            : $this->invalidEdit(),
                        default => $this->legacyEcho($company, $product, $payload),
                    };
                    if (! $response->isSuccessful()) {
                        throw new HttpResponseException($response);
                    }

                    return ['snapshot' => $response->getData(true), 'status' => 200, 'entity_type' => 'product',
                        'entity_id' => $product->id, 'entity_public_id' => $product->public_id];
                }
            );
        } catch (HttpResponseException $e) {
            /** @var JsonResponse $error */
            $error = $e->getResponse();

            return $error;
        } catch (IdempotencyConflictException) {
            return MobileApiBoundary::buildErrorResponse(code: 'IDEMPOTENCY_KEY_CONFLICT', message: 'This key was already used.', status: 409);
        } catch (AuthorizationException) {
            return MobileApiBoundary::buildErrorResponse(code: 'FORBIDDEN', message: 'Product editing is restricted.', status: 403);
        }

        return response()->json($result['snapshot'], 200, ['Cache-Control' => 'no-store', 'Idempotency-Key' => $idempotencyKey]);
    }

    private function invalidEdit(): JsonResponse
    {
        return MobileApiBoundary::buildErrorResponse(code: 'VALIDATION_FAILED', message: 'Invalid product edit.', status: 422);
    }

    /** @param array<string,mixed> $payload */
    private function legacyEcho(Company $company, Product $product, array $payload): JsonResponse
    {
        // Flat clients send display fields without originals. Never persist
        // translated fallbacks or rounded amounts.
        if (array_diff_key($payload, array_flip(['name_ar', 'name_en', 'barcode', 'price_ils', 'cost_ils']))) {
            return $this->invalidEdit();
        }
        $current = Product::where('company_id', $company->id)->lockForUpdate()->findOrFail($product->id);
        $rows = $current->barcodes()->where('company_id', $company->id)->lockForUpdate()->get();
        $display = $rows->firstWhere('is_primary', true) ?? $rows->first();
        $rounded = static fn (?string $value) => $value === null ? null : (string) BigDecimal::of($value)->toScale(2, RoundingMode::HALF_UP);
        $price = $rounded($current->getRawOriginal('default_sale_price_base'));
        foreach ($payload as $field => $value) {
            $matches = match ($field) {
                'barcode' => $value === ($display->barcode ?? '') || ($display === null && $value === $current->sku),
                'price_ils' => $value === $price,
                'cost_ils' => $value === $rounded($current->getRawOriginal('default_purchase_cost_base')),
                default => $value === ($current->getAttribute($field) ?? ''),
            };
            if (! $matches || ! is_string($value) || ! $current->active) {
                return MobileApiBoundary::buildErrorResponse(code: 'CATALOG_CHANGED', message: 'Refresh and use the updated app or web editor.', status: 409);
            }
        }

        return response()->json(['id' => $current->public_id, 'name' => $current->displayName(), 'sku' => $current->sku, 'price_ils' => $price]);
    }

    /**
     * Check if actor has permission to read products.
     */
    private function canReadProducts(User $user, Company $company): bool
    {
        return app(ProductPolicy::class)->viewAny($user);
    }
}
