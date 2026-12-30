# Reviewed stock transfers v1

Use this optional profile to prepare, revise, confirm, inspect and cancel human-approved `stock.transfer` operations in the active shop. It is a synthetic development profile only, gated by the independent default-off switch `assistant_platform.inventory_enabled` beneath the `records` profile. It reuses [Assistant v1](../../v1/README.md) authentication, closed errors, canonical JSON, server time headers and `no-store` caching, and reuses the [records profile](../../records/v1/README.md) review state machine, verbs, proof, states, timing, headers and digest semantics.

Send JSON POST under `/api/assistant/v1/inventory/` on web or `/api/mobile/assistant/v1/companies/{companyId}/inventory/` on native. No messaging channels are admitted. Both `protocol_version` and `inventory_version` are the integer `1`. Do not send `record_version`, `update_version`, `draft_version`, `catalog_version`, `directory_version`, `purchase_version`, `quote_version` or `workflow_version` on this profile, and never mix routes, discriminators or approvals across profiles.

No money, cost, stock value, internal IDs, extra personal fields or valuation appear anywhere in public wire data.

## Scope and authorization

Discover with `capabilities`. Offer `stock.transfer` only when returned for the current actor, shop, channel, permissions and active service. Support-view sessions are denied. An absent route, disabled switch, failed discovery or empty `actions` list grants nothing. Recheck authority on every request.

- New work (`capabilities`, `prepare`, `revise`, `confirm`) requires active service policy, `inventory.stock.view`, `inventory.stock.transfer`, `ai.assistant.use`, matching actor, tenant write admission and `assistant_platform.inventory_enabled`.
- Outcome lookup (`status`) and pending review cancellation (`cancel`) remain available during a pause with current `inventory.stock.view` and the ordinary recovery checks.
- Only a locked final confirmation posts via `InventoryMovementService::transfer` and `reviewedUnit` after deliberate human approval.
- Reject any prior conflicting or existing inventory operation key on first confirm. On retry, verify the exact original receipt under current view authority without writing again.
- Block stale reviews, insufficient stock or lot quantity, expired lots, lost grants, identity mismatch and cross-company references.

## Domain interface

- `App\Application\AI\Records\StockTransferForm::normalize(array $form): array` performs strict wire normalization.
- `App\Application\AI\Records\StockTransfers`:
  - `available($who, array $permissions, bool $viewOnly = false): array`
  - `prepare($who, string $action, array $form): array` returning exact `['action' => $action, 'terms' => ..., 'private' => ...]`
  - `static checkSelections(array $oldQuote, array $newQuote): void` rejects stale identity, unit mapping, lot or changed physical snapshot on revision even when the same code is reused
  - `post($who, array $quote, string $key, RecordApproval $approval): array` returns the paired `record` after `$approval->consumeTransfer($who, $quote, $key)`
  - `lifecycle($who, string $action, array $terms, array $record, string $key): string` returns `posted` only after fresh proof of both official movements, company, actor, canonical inventory operation, quantities, value conservation, paired shape, date, reason, product, unit, warehouse, lot and other frozen effects; otherwise throws `AssistantFault::unavailable`
- Canonical inventory operation key: `'assistant-record:' . $input['request_key']`.

## Stock transfer form and review terms

Submit exact `form` keys `{product, source, destination, unit_code, quantity, lot_number, reason}`:

- `product`: exact active stock SKU, 1..100 Unicode characters.
- `source` and `destination`: exact active physical warehouse codes, 1..100 Unicode characters each, distinct (including case-insensitively), no transit warehouses (`WH-TRANSIT` reserved case-insensitively at the wire layer; the server enforces non-transit physical status for every warehouse).
- `unit_code`: explicit exact active unit code on this product, 1..32 Unicode characters.
- `quantity`: canonical positive ASCII decimal string matching `^(?:0|[1-9][0-9]{0,13})(?:[.][0-9]{1,6})?$` and greater than zero (e.g. `0.000001` or `2`). No inferred default or silent rounding.
- `lot_number`: `null` or exact 1..100 character lot number scoped to the product, resolving unambiguously. Required with a valid non-expired `expiry_date` (`>= movement_date`) when expiry-tracked; `null` for products without lot tracking.
- `reason`: required 1..200 character text.
- Every text field rejects empty strings, leading or trailing whitespace (including Unicode whitespace and BOM `\ufeff`), ASCII/C1 control characters (`U+0000`–`U+001F`, `U+007F`–`U+009F`), bidirectional embedding/override/isolate characters (`U+202A`–`U+202E`, `U+2066`–`U+2069`), wrong types, extra keys and unknown codes. No fuzzy matching or fallbacks. Movement date is shop today (`X-Assistant-Shop-Date`) only.

Review `terms` contain exact keys `{form, movement_date, product, source, destination, unit, base_unit, conversion_to_base, quantity_base, source_after, destination_after, lot}`:

- `movement_date`: shop ISO business date `Y-m-d`.
- `product`, `source`, `destination`, `unit` and `base_unit`: each exact `{id, label}` with public ULID and localized name. `source.id` and `destination.id` must be distinct.
- `conversion_to_base` and `quantity_base`: positive ASCII decimal strings fixed to 6 fractional places with up to 14 integer digits.
- `quantity_base` must equal the exact product `quantity * conversion_to_base` with no rounding or overflow (`<= 99999999999999.999999`). When `unit.id` equals `base_unit.id`, `conversion_to_base` must be `"1.000000"` and labels must agree.
- `source_after` and `destination_after`: nonnegative ASCII decimal strings fixed to 6 fractional places with up to 14 integer digits, representing projected base-unit stock for the whole product at each warehouse after transfer (`destination_after >= quantity_base`).
- `lot`: `null` or exact `{id, number, expiry_date}` with public ULID, exact `form.lot_number` (including leading zeros) and non-expired ISO `expiry_date` (`>= movement_date`).
- The review UI displays both warehouses, unit conversion and reason, with a bilingual explicit **Transfer stock** button only. Never imply a draft or undo.

## Confirmation, paired receipt and recovery

- `review_digest` is `"sha256:" + sha256(canonical_json({action, terms}))`.
- `payload_digest` is `"sha256:" + sha256(canonical_json(confirm_request_without_payload_digest))`.
- Canonical JSON follows Assistant v1 rules (UTF-8, compact separators, object keys sorted by UTF-16-BE code units, safe integers only, no floats, no duplicate keys).
- All `request_key`, `operation_ref`, `review_ref`, `client_event_id` and `lookup_id` values are distinct UUIDv4 strings.
- For this profile only, `record_result` with `state: "saved"` identifies an immutable stock transfer via exact `record: {id, incoming_id, number: null}` where `id` is the outbound movement public ULID and `incoming_id` is the inbound movement public ULID. Both are required and distinct, and neither may collide with entity IDs.
- `X-Assistant-Record-Status` must be `posted` for success. Any absent or unsupported value is treated as `unverified`. A saved receipt is distinct from a proposal. Display both movement references and never show posting success without verified paired evidence.
- Persist only encrypted, actor-, shop- and channel-bound recovery metadata (including `inventory_version`) before dispatch. Never store approvals, forms, labels or merchant content on the client.
- The `status` fixtures in `examples.json` represent mutually exclusive hypothetical outcomes for recovery verification. Reconcile exact `saved` results or verified cancellations; preserve `unknown`, `in_progress` and `rejected`; cancel the exact original parent after `known_absent` before starting a new explicit review.

Run `python3 -B -O tools/validate-assistant-inventory.py` from the repository root. This profile references the frozen Assistant v1 schemas without modifying any existing contract or manifest.
