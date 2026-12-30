# Reviewed stock corrections v1

Use this optional profile to prepare, revise, confirm, inspect and cancel human-approved stock correction operations in the active shop. It is a synthetic development profile only, gated by the independent default-off switch `assistant_platform.corrections_enabled` beneath `workflows`, `records` and `inventory`. It reuses [Assistant v1](../../v1/README.md) authentication, closed errors, canonical JSON, server time headers and `no-store` caching, and reuses the [records profile](../../records/v1/README.md) review state machine, verbs, proof, states, timing, headers and digest semantics.

Send JSON POST under `/api/assistant/v1/corrections/` on web or `/api/mobile/assistant/v1/companies/{companyId}/corrections/` on native. No messaging channels are admitted. Both `protocol_version` and `correction_version` are the integer `1`. Do not send `record_version`, `update_version`, `draft_version`, `catalog_version`, `directory_version`, `purchase_version`, `quote_version`, `inventory_version`, `amendment_version` or `workflow_version` on this profile, and never mix routes, discriminators or approvals across profiles.

Base currency for this profile is `ILS`. Do not expose economic state, derived weighted-average cost, batch IDs, internal IDs or extra personal fields anywhere in public wire data.

## Scope and authorization

Discover with `capabilities` (standalone or via `records/menu` when web config `corrections` is enabled). Offer only actions returned for the current actor, shop, channel, permissions and active service. Support-view sessions are denied. An absent route, disabled switch, failed discovery or empty `actions` list grants nothing. Recheck authority on every request and under lock.

- Fixed action order: `stock.increase`, `stock.increase_priced`, `stock.decrease`, `stock.damage`, `stock.dispose`. No other positive or negative movement types are admitted.
- New work (`capabilities`, `prepare`, `revise`, `confirm`) requires active service policy, `inventory.stock.view`, `inventory.stock.adjust`, `ai.assistant.use`, matching active company/membership, tenant write admission and `assistant_platform.corrections_enabled`. `stock.increase_priced` additionally requires `inventory.cost.view`.
- Outcome lookup (`status`) and pending review cancellation (`cancel`) remain available during a pause with current `inventory.stock.view` and ordinary recovery checks.
- Only a locked final confirmation commits via `AdjustStockAction` (`stock.increase`, `stock.increase_priced`, `stock.decrease`, `stock.damage`) or `DisposeExpiredStockAction` (`stock.dispose`) using canonical idempotency key `assistant-record:<request_key>` (with `:inv` and optional `:gl` suffixes) after deliberate human approval. No alternative writer, charge or payment is allowed.
- Reject any prior conflicting or existing `InventoryOperation`, `StockMovement` (`:inv` and line suffixes) or `PostingBatch` evidence on first confirm. On retry, verify immutable evidence (rebuilt command hash and exact two-line GL batch, or no GL on zero value) under current view authority without writing again.
- Block stale reviews, insufficient stock or lot quantity, missing positive stock for unpriced `stock.increase`, lot collisions, expiry mismatches, lost grants, identity mismatch, cross-company references and `WH-TRANSIT`.

## Stock correction form and review terms

Submit exact `form` keys `{product, warehouse, unit_code, quantity, lot_number, expiry_date, unit_cost_base, reason}`:

- `product`: exact active stock SKU, 1..100 Unicode characters.
- `warehouse`: exact active physical warehouse code, 1..100 Unicode characters, no transit warehouses (`WH-TRANSIT` reserved case-insensitively at the wire layer; physical non-transit status enforced server-side).
- `unit_code`: explicit exact active unit code on this product, 1..32 Unicode characters.
- `quantity`: canonical positive ASCII decimal string matching `^(?:0|[1-9][0-9]{0,13})(?:[.][0-9]{1,6})?$` and greater than zero. No inferred default or silent rounding.
- `lot_number`: `null` or exact 1..100 character lot number scoped to the product (including leading zeros). Required when expiry-tracked; `null` for untracked products.
- `expiry_date`: `null` or ISO date `YYYY-MM-DD`. Always `null` except when intentionally adding a NEW lot on `stock.increase` or `stock.increase_priced` for an expiry-tracked product (`>= movement_date`, rejecting collisions). Existing lots require `expiry_date: null` on `form` even for adjustments in. Untracked products require `lot_number: null` and `expiry_date: null`.
- `unit_cost_base`: canonical nonnegative two-decimal `ILS` Money string (including `"0.00"`) only for `stock.increase_priced`; required `null` for every other action. Never invent a price, quantity, unit, warehouse, lot or conversion.
- `reason`: required 1..200 character text.
- Every text field rejects empty strings, leading or trailing whitespace (including invisible padding, Unicode whitespace and BOM `\ufeff`), ASCII/C1 control characters (`U+0000`–`U+001F`, `U+007F`–`U+009F`), bidirectional marks, embedding, overrides and isolates (`U+061C`, `U+200E`, `U+200F`, `U+202A`–`U+202E`, `U+2066`–`U+2069`), wrong types, extra keys and unknown codes. Movement date is shop today (`X-Assistant-Shop-Date`) only.

Review `terms` contain exact keys `{form, movement_date, product, warehouse, unit, base_unit, conversion_to_base, quantity_base, warehouse_after, lot, lot_after, currency}`:

- `movement_date`: shop ISO business date `YYYY-MM-DD`.
- `product`, `warehouse`, `unit` and `base_unit`: each exact `{id, label}` with public ULID and localized name.
- `conversion_to_base` and `quantity_base`: positive ASCII decimal strings fixed to 6 fractional places with up to 14 integer digits. `quantity_base` must equal the exact product `quantity * conversion_to_base` with no rounding or overflow (`<= 99999999999999.999999`). When `unit.id` equals `base_unit.id`, `conversion_to_base` must be `"1.000000"` and labels must agree.
- `warehouse_after`: nonnegative ASCII decimal string fixed to 6 fractional places representing projected base-unit stock for the whole product at the warehouse after the correction.
- `lot`: `null` or exact `{id, number, expiry_date}` with `id` public ULID for existing lots or `null` for a NEW lot only. Disposal requires an existing strictly expired lot (`expiry_date < movement_date`); all other operations require non-expired lots (`expiry_date >= movement_date`).
- `lot_after`: nonnegative ASCII decimal string fixed to 6 fractional places iff `lot` is non-null, else `null`. For a NEW lot, `lot_after` equals `quantity_base`.
- `currency`: constant `"ILS"`.
- Show date, reason, product, warehouse, clear direction (increase, priced increase, decrease, damage, disposal), requested and base quantities with exact conversion, new/existing lot and balances, explicit cost and authority when supplied, and posted stock plus related accounting based on inventory valuation (never imply all stock changes have a nonzero journal). No receipt ID before final approval. Require a deliberate named button, never text approval. Allow only same-action revisions.

## Confirmation, sole movement receipt and recovery

- `review_digest` is `"sha256:" + sha256(canonical_json({action, terms}))`.
- `payload_digest` is `"sha256:" + sha256(canonical_json(confirm_request_without_payload_digest))`.
- Canonical JSON follows Assistant v1 rules (UTF-8, compact separators, object keys sorted by UTF-16-BE code units, safe integers only, no floats, no duplicate keys).
- All `request_key`, `operation_ref`, `review_ref`, `client_event_id` and `lookup_id` values are distinct UUIDv4 strings.
- `record_result` with `state: "saved"` carries exact `record: {id, number: null}` where `id` is the sole public movement ULID. It must not reuse company, actor, product, warehouse, unit, base_unit or lot IDs. No `incoming_id`, cost or batch ID appears on the wire.
- `X-Assistant-Record-Status` must be `posted` for success. Any absent or unsupported value is treated as `unverified`.
- Persist only encrypted, actor-, shop- and channel-bound recovery metadata (including `correction_version`) before dispatch. Reconcile exact `saved` results or verified cancellations; preserve `unknown`, `in_progress` and `rejected`; cancel the exact original parent after `known_absent` before starting a new explicit review.

## Server integration notes

The server profile class `StockCorrections implements StockRecord` exposes `public const ACTIONS` in fixed order and methods `available(AssistantIdentity $who, array $permissions, bool $viewOnly = false): array`, `prepare(AssistantIdentity $who, string $action, array $form): array`, `static checkSelections(array $oldQuote, array $newQuote): void`, `static hasEvidence(int $company, string $key): bool`, `post(AssistantIdentity $who, array $quote, string $key, RecordApproval $approval): array` (calling `$approval->consumeStock($who, $quote, $key)` before any writes) and `lifecycle(AssistantIdentity $who, string $action, array $terms, array $record, string $key): string` (returning `'posted'` only after all immutable evidence checks pass, otherwise `AssistantFault::unavailable()`). Reuse `ResolvesStock` helpers without mutating existing contracts or files.

Run `python3 -B -O tools/validate-assistant-corrections.py` from the repository root. This profile references the frozen Assistant v1 schemas without modifying any existing contract or manifest.
