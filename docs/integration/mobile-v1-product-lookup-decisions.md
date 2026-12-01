# Mobile V1 Exact-ID Warehouse-Scoped Product Lookup Decisions

- **Branch / Baseline**: `t3/mobile-exact-product-lookup-20261201` from `d2deb9fe33a17654b95b9ec917021a8daa5b41e8` (reviewed patch originally authored against `75f2f4f09714ebf29107a627192b0e4f1fc81980`)
- **Scope**: Additive read-only reliability extension on `GET /api/mobile/v1/companies/{companyId}/products` for POS draft restoration. Zero financial writer, ledger posting, stock reservation, migration, or `contracts/mobile-revision3/**` changes.

## API Feature Matrix (`GET /api/mobile/v1/companies/{companyId}/products*`)

| Mode / Surface | Gate & Auth | Permissions | Response Envelope | Stock Scope | Global Snapshot Scan |
| --- | --- | --- | --- | --- | --- |
| Legacy catalog (`GET /products`, optional `limit`/`search`/`cursor`, tolerates legacy unknown params) | `MOBILE_API_ENABLED` (`mobile.v1`), `MobileAuthenticate` | `ProductPolicy::viewAny` | 6 keys (`company_id`, `catalog_snapshot_version`, `generated_at`, `next_cursor`, `has_more`, `products`) | Sum across active, non-transit company warehouses | Yes (`CatalogSnapshot::computeVersion` $O(n)$ 256-chunk scan) |
| Opt-in exact-ID lookup (`GET /products?ids=<1..30 ULIDs>&warehouse_id=<ULID>`, strict raw `QUERY_STRING`) | `MOBILE_API_ENABLED` (`mobile.v1`), `MobileAuthenticate` | `ProductPolicy::viewAny` + `WarehousePolicy::view` | 4 keys (`company_id`, `generated_at`, `lookup_context`, `products`) | Single requested active, non-transit company warehouse (advisory, unlocked) | Skipped (bounded indexed lookup + eager loads; 8 domain queries) |
| Product detail (`GET /products/{productId}`) | `MOBILE_API_ENABLED` + `MOBILE_MERCHANT_API_ENABLED` | `ProductPolicy::viewAny` (+ `viewCost` for cost fields) | Single product detail object | `totalStockBase()` | No |

## Key Decisions

1. **Opt-In Exact-ID Mode Only (Legacy Preserved)**
   - Both `ids` (1–30 distinct canonical Crockford ULIDs) and `warehouse_id` (canonical Crockford ULID) are required together; `warehouse_id` alone and `ids` alone are rejected with `422 VALIDATION_FAILED`.
   - Raw `QUERY_STRING` inspection rejects duplicate keys (e.g. `ids=...&ids=...` or `%69ds=...`), array syntax (`ids[]`/`warehouse_id[]`), raw/decoded length overflows (`26..867` raw bytes / `26..809` decoded bytes for `ids`; `26..78` raw bytes / `26` decoded bytes for `warehouse_id`), conflicting params (`limit`, `search`, `cursor`, `catalog_snapshot_version`), and unknown params in lookup mode.
   - When neither `ids` nor `warehouse_id` is targeted, legacy catalog/search/cursor requests, tolerated legacy parameters, `CatalogSnapshot::computeVersion`, all-active-non-transit warehouse stock sums, and `golden-product-catalog.json` remain byte-semantically unchanged.

2. **Authorization, Tenancy & Consistent Read**
   - Preserves `MobileAuthenticate` fresh token/device/epoch/membership/permission validation (`ProductPolicy::viewAny`).
   - Inside `CatalogSnapshot::withConsistentRead` (`REPEATABLE READ`), resolves `Warehouse` scoped to `company_id`, `active = true`, `is_transit = false` (uniform `422` on missing/foreign/inactive/in-transit to avoid existence oracles) and verifies `WarehousePolicy::view($user, $warehouse)` without adding any permission grants.
   - Executes indexed `Product::where('company_id', ...)->where('active', true)->whereIn('public_id', $ids)->orderBy('public_id', 'asc')->limit(count($ids))` and eager-loads `balances` strictly for the requested `warehouse_id`. Missing, inactive, soft-deleted, or foreign product IDs are omitted from `products[]` in `200 OK`.
   - Reuses the exact redacted product DTO projection (`BigDecimal` scale 6 `RoundingMode::UNNECESSARY`, cost columns never selected or serialized).

3. **Distinct Mutually Exclusive Envelope & `oneOf` Schema**
   - Lookup responses emit `{ company_id, generated_at, lookup_context: { mode: "exact_ids", schema_version: "1", warehouse_id, requested_ids }, products }` and deliberately omit `catalog_snapshot_version`, `next_cursor`, `has_more`, and `CatalogSnapshot::computeVersion` (no O(n) company catalog scan).
   - `docs/integration/mobile-v1/schemas/product-catalog-response.json` uses a `oneOf` envelope without `$ref`, `$defs`, or `not`: root `properties` holds shared `company_id`, `generated_at`, and `products` item validation, while the two `oneOf` branches define mutually exclusive full envelopes with `additionalProperties: false` (rejecting hybrid legacy+lookup payloads). Both `ProductController::index` and `MobileApiBoundary` validate against this same schema via `WireResponse::accepts`.

4. **Contract Evolution Boundary (No Economic Bump)**
   - Evolved **only** current V1 read artifacts under `docs/integration/mobile-v1/` and `tools/validate-mobile-contract.py`.
   - Preserved `contracts/mobile-revision3/**` frozen bytes, all canonical economic profiles, and `CONTRACT_REVISION` semantics unchanged (no global economic revision bump).
   - Updated `docs/integration/mobile-v1/manifest.sha256` (manifest SHA-256: `a6f6581cdf5f8e7ef8c96b5b9fa60a30b4835974e51dca2de8c6b9368f19d537`, 40 tracked contract files).

## Current V1 Artifacts Needed for Later Android Implementation

No Android source is modified in this backend patch. When implementing the Android follow-up, consume these current V1 artifacts from Account:

- `docs/integration/mobile-v1/schemas/product-catalog-response.json` — current V1 `oneOf` read schema (`lookup_context` with `mode: "exact_ids"`, `schema_version: "1"`, `warehouse_id`, `requested_ids` 1..30 unique ULIDs).
- `docs/integration/mobile-v1/openapi.json` — `getProducts` query parameters (`ids`, `warehouse_id`) and `422` error response.
- `docs/integration/mobile-v1/fixtures/golden-product-lookup.json` — positive lookup golden fixture (preserving `golden-product-catalog.json` unchanged).
- `docs/integration/mobile-v1/manifest.sha256` — updated current V1 manifest (`a6f6581cdf5f8e7ef8c96b5b9fa60a30b4835974e51dca2de8c6b9368f19d537`) for Android's current-document drift pin (`ContractConstants.MANIFEST_SHA256`), without altering frozen Revision 3 witness constants or `CONTRACT_REVISION`.
- `tools/validate-mobile-contract.py` — 239-check validator including hybrid-envelope and lookup boundary cases.

## Local Verification Scope & Limitations

- Verified on disposable `11.8.6-MariaDB` (`accounting_p8_tmp_*`, cleaned) across focused Mobile suites (`WireResponseTest`, `ProductLookupTest`, `ProductCatalogTest`, `CatalogConsistencyTest`: 29 tests / 353 assertions), `validate-mobile-contract.py` (normal and `python3 -O`, 239 checks), `vendor/bin/pint --test`, `vendor/bin/phpstan analyse`, and `composer audit --locked`.
- Bounded 1/10/30-ID probe on 30-product vs 10,030-product MariaDB catalogs held domain queries constant at 8 (warm total queries 20; cold 23 including Spatie permission cache load + `last_used_at` update), used `products_public_id_unique` (`const` 1 row / `range` 10 and 30 rows) and `warehouses_public_id_unique` (`const` 1 row), and skipped `CatalogSnapshot::computeVersion`.
- Does **not** claim full-repo qualification, live production deployment, Hostinger verification, or paired Android integration (deferred to independent root review and paired Android work).
