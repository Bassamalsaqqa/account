# Reviewed sales and purchase returns v1

Use this optional profile to prepare, revise, confirm, inspect and cancel a human-approved partial or remaining return against one exact line of an exact posted sales invoice (`sale.return`, **restock-only**) or an exact posted ordinary purchase (`purchase.return`, **supplier return only**) in the active shop. It is a synthetic development profile only, gated by the independent default-off switch `ASSISTANT_RETURNS_ENABLED` (`assistant_platform.returns_enabled`) beneath `workflows` and `records`. Purchase returns additionally require the independent default-off switch `ASSISTANT_PURCHASE_RETURNS_ENABLED` (`assistant_platform.purchase_returns_enabled`) beneath `returns_enabled`. It reuses [Assistant v1](../../v1/README.md) authentication, closed errors, canonical JSON, server time headers and `no-store` caching, and mirrors the [openings profile](../../openings/v1/README.md) envelope, proof, digests, review state machine, six verbs, timing and headers.

Send JSON POST under `/api/assistant/v1/returns/{verb}` on web or `/api/mobile/assistant/v1/companies/{companyId}/returns/{verb}` on native. The only verbs are `capabilities`, `prepare`, `revise`, `confirm`, `status` and `cancel`. When enabled alongside other record profiles, web discovery may include the `returns` card via `POST /api/assistant/v1/records/menu`. No messaging channels, administrators, support-view or impersonation sessions are admitted. Both `protocol_version` and `return_version` (singular) are the integer `1`. Do not send `returns_version`, `opening_version`, `stock_opening_version`, `record_version`, `update_version`, `draft_version`, `catalog_version`, `directory_version`, `purchase_version`, `quote_version`, `inventory_version`, `amendment_version`, `correction_version`, `receiving_version`, `posting_version`, `workflow_version` or `menu_version` on this profile, and never mix routes, discriminators, shapes or approvals across profiles or actions.

- A **sales return** (`sale.return`) records goods returned to stock (`disposition: "restock"`) with **no cash refund**, reducing the source invoice's receivable outstanding balance (`outstanding_after = outstanding_before - total`).
- A **purchase return** (`purchase.return`) records immediate goods returned to the vendor (`disposition: "supplier_return"`) leaving the original purchase warehouse with **no refund**, reducing the source purchase's payable outstanding balance (`outstanding_after = outstanding_before - total`).
- Both actions apply only to ordinary non-expiry tracked stock products and `ILS` documents with one unique matching SKU line, exact two-decimal money amounts and exact six-decimal quantities (zero binary floats). No void command exists in this profile.

## Scope and authorization

Discover with `capabilities` (standalone or via `records/menu` when web config `returns` is enabled). Offer only actions returned for the current actor, shop, channel, permissions and active service. `capabilities.actions` contains only unique subsets of `["sale.return", "purchase.return"]` (up to 2 items). Support-view, administrator-override and impersonation sessions are denied. An absent route, disabled switch, failed discovery or empty `actions` list grants nothing. Recheck authority on every request and under lock.

- Fixed action enum: `sale.return` and `purchase.return` only. No other actions are admitted.
- Shared new-work prerequisites (`capabilities`, `prepare`, `revise`, `confirm`): active service policy, `assistant_platform.workflows_enabled`, `assistant_platform.records_enabled`, `assistant_platform.returns_enabled`, `ai.assistant.use`, matching active company, active membership and web or native channel admission.
- `sale.return` new work additionally requires `sales.return.create`, `sales.return.post`, `sales.invoice.view`, `customers.view`, `inventory.stock.view` and `sales.return.view`.
- `purchase.return` new work additionally requires `ASSISTANT_PURCHASE_RETURNS_ENABLED` (`assistant_platform.purchase_returns_enabled`) **and** `assistant_platform.returns_enabled`, plus `vendors.view`, `purchasing.purchase.view`, `purchasing.cost.view`, `purchasing.return.view`, `inventory.stock.view`, `purchasing.return.manage` and `ai.purchases.use`.
- Outcome lookup (`status`) and pending review cancellation (`cancel`) remain available during a stop or pause with exact actor, company, membership and channel checks:
  - For `sale.return`: `sales.invoice.view`, `customers.view`, `inventory.stock.view` and `sales.return.view`, without requiring `ai.assistant.use` or `returns_enabled`.
  - For `purchase.return`: `vendors.view`, `purchasing.purchase.view`, `purchasing.cost.view`, `purchasing.return.view` and `inventory.stock.view`, without requiring `purchasing.return.manage`, `ai.purchases.use`, `ai.assistant.use`, `returns_enabled` or `purchase_returns_enabled`.
- Only a locked final confirmation posts the return atomically (creating, numbering and posting the return via canonical sales/purchasing return actions, moving stock via `InventoryMovementService`, and writing GL via `AccountingPostingService`). Roll back all effects on failure.
- Reject draft or void source documents, supplier invoice numbers used in place of the posted internal `purchase_number`, ambiguous duplicate SKU lines on the source document, inactive or expiry-tracked products, ineligible warehouses (or warehouses other than the original purchase warehouse), non-`ILS` documents, quantities exceeding remaining returnable quantity, non-positive totals, lost grants, identity mismatches, cross-action shape/approval substitutions and conflicting existing keys or evidence.
- On retry/replay, verify immutable receipt and canonical return evidence under current recovery grants without writing again.

## Return form and review terms

Each action has a strict closed `form` and `terms` shape bound to `action` via `oneOf` definitions and `allOf` `if`/`then` constraints (supported by `resources/js/assistant/protocol.js`). Cross-action shapes and mixed keys are rejected.

### `sale.return` form

Submit exact closed `form` keys `{invoice_number, sku, quantity, reason}`:

- `invoice_number`: exact stored posted invoice number, 1..100 printable Unicode characters, no surrounding whitespace or hidden/control/bidi characters. Preserve leading zeros and exact casing/characters.
- `sku`: exact stored product SKU matching one unique line on the resolved posted invoice, 1..100 printable Unicode characters.
- `quantity`: strictly positive canonical ASCII decimal string with 1 to 14 integer digits and 0 to 6 fractional digits, no leading zeros (other than single `0` before `.`), signs, whitespace padding, exponents or rounding, using frozen Assistant v1 `Quantity`.
- `reason`: required return reason, 1..200 printable Unicode characters.

### `purchase.return` form

Submit exact closed `form` keys `{purchase_number, sku, quantity, reason}`:

- `purchase_number`: exact stored **posted internal purchase number** (never the supplier invoice number), same character/length/normalization rules as `invoice_number`. Preserve leading zeros and exact casing/characters.
- `sku`, `quantity`, `reason`: exact same rules as `sale.return`.

Every text field (`invoice_number`, `purchase_number`, `sku`, `reason`, `invoice.number`, `purchase.number`, `customer.label`, `vendor.label`, `product.label`, `warehouse.label`, `unit_label`, `record.number`, `company.label` and `actor.label`) rejects empty strings, leading or trailing whitespace (including Unicode whitespace and BOM `\ufeff`), Unicode category `C` (control/format) characters and line/paragraph separators, directional marks, embeddings, overrides and isolates, hidden formatting characters, unsafe brackets (`<` and `>`), non-NFC text, wrong types, mixed profile discriminators and extra keys.

`prepare` resolves the source document and unique line. `revise` replaces the complete form against the exact `operation_ref`, `review_ref` and `revision`, keeping the action, source document, line, counterparty (`customer` or `vendor`), product, warehouse, unit and `outstanding_before` unchanged while changing only `quantity` and/or `reason`, and issuing a fresh approval. When only `reason` changes, all economic fields (`remaining`, `quantity_base`, `subtotal`, `discount`, `tax`, `total`, `outstanding_after`) must remain unchanged.

### Review `terms`

`sale.return` review `terms` contain exact closed keys `{form, invoice, customer, product, warehouse, unit_label, line_id, return_date, currency, disposition, sold, returned, remaining, quantity_base, subtotal, discount, tax, total, outstanding_before, outstanding_after}`.

`purchase.return` review `terms` use the exact same structure with `{form, purchase, vendor, product, warehouse, unit_label, line_id, return_date, currency, disposition, purchased, returned, remaining, quantity_base, subtotal, discount, tax, total, outstanding_before, outstanding_after}`:

- `form`: exact echo of the submitted action-matching `form`.
- `invoice` (for `sale.return`) / `purchase` (for `purchase.return`): exact `{id, number, date}` where `id` is the source document uppercase ULID, `number` matches `form.invoice_number` / `form.purchase_number`, and `date` is a valid ISO calendar date `<= return_date`.
- `customer` (for `sale.return`) / `vendor` (for `purchase.return`), `product`, `warehouse`: exact `{id, label}` with uppercase ULIDs and clean labels (1..200 characters). For `purchase.return`, `warehouse` is the original purchase warehouse where stock leaves.
- `unit_label`: clean label (1..200 characters) for the original source line unit.
- `line_id`: uppercase ULID of the original source line. All 7 reviewed ULIDs (`company.id`, `actor.id`, `invoice.id`/`purchase.id`, `customer.id`/`vendor.id`, `product.id`, `warehouse.id`, `line_id`) must be distinct.
- `return_date`: shop today (`X-Assistant-Shop-Date`).
- `currency`: constant `"ILS"`.
- `disposition`: constant `"restock"` for `sale.return`, constant `"supplier_return"` for `purchase.return`.
- `sold` (for `sale.return`) / `purchased` (for `purchase.return`), `returned` (prior posted returns), `remaining` (after proposed return in original unit), `quantity_base`: canonical fixed 6-decimal-place strings with up to 14 integer digits. Require `sold`/`purchased > 0`, `quantity_base > 0`, `returned >= 0`, `remaining >= 0` and exact `sold|purchased - returned - form.quantity = remaining`.
- `subtotal`, `discount`, `tax`, `total`, `outstanding_before`, `outstanding_after`: unsigned canonical 2-decimal-place strings with up to 14 integer digits. Require `total > 0`, `discount <= subtotal`, exact `subtotal - discount + tax = total` and exact `outstanding_before - total = outstanding_after`.

Display the action label, source document, counterparty (`customer` or `vendor`), product, SKU, warehouse, unit, sold/purchased, prior-returned, proposed and remaining quantities, restock-only or supplier-return-only notice (no refund), exact `ILS` breakdown, receivable/payable outstanding impact, return date and reason before deliberate named-button confirmation. Never accept conversational assent or reuse a stale approval.

## Confirmation, immutable receipt and void distinction

- `review_digest` is `"sha256:" + sha256(canonical_json({action, terms}))`.
- `payload_digest` is `"sha256:" + sha256(canonical_json(confirm_request_without_payload_digest))`.
- Canonical JSON follows Assistant v1 rules (UTF-8, compact separators, object keys sorted by UTF-16-BE code units, safe integers only, no floats, no duplicate keys).
- All `request_key`, `operation_ref`, `review_ref`, `client_event_id` and `lookup_id` values are distinct lowercase UUIDv4 strings.
- `record_result` with `state: "saved"` carries exact `record: {id, number}` where `id` is the public return uppercase ULID (distinct from all 7 reviewed ULIDs) and `number` is the actual assigned `return_number` (clean text, 1..100 characters).
- `X-Assistant-Record-Status` reports current authorized lifecycle separately from the immutable `record_result`:
  - `posted` on initial verified save and while posted.
  - `void` verified only on subsequent `status`/replay after a real canonical void.
  - Any absent or unsupported value is treated as `unverified`.
- Voiding a posted return never mutates the historical `record_result` (`state: "saved"` stays immutable) and is performed only through the ordinary return void workflow — never through this Assistant profile.
- Persist only encrypted, actor-, shop- and channel-bound recovery metadata (including `return_version`) before dispatch. Reconcile exact `saved` results or verified cancellations; preserve `unknown`, `in_progress` and `rejected`; cancel the exact original parent after `known_absent` before starting a new explicit review.

## Artifacts and offline validation

- `returns.json`: restricted Draft 2020-12 profile definition compatible with `resources/js/assistant/protocol.js`, referencing frozen Assistant v1 base schemas, with strict closed `SaleReturnForm`/`PurchaseReturnForm`, `SaleReturnTerms`/`PurchaseReturnTerms` and `action`-bound `allOf` `if`/`then` constraints.
- `examples.json`: preserved bilingual synthetic fixtures for `sale.return` across all 6 verbs (unchanged bytes and individual SHA-256 so existing indexed tests remain stable).
- `purchase-examples.json`: separate bilingual synthetic fixtures for `purchase.return` across all 6 verbs, including unique capability subsets up to 2, shop day `2026-12-30`, valid response times, `revise` changing only `quantity`, only `reason` or both, exact base-unit quantities, discount/tax/zero-payable cases, leading-zero internal `purchase_number` and SKU references, Arabic return number and mutually exclusive recovery states.
- `manifest.sha256`: SHA-256 hashes of `README.md`, `examples.json`, `purchase-examples.json` and `returns.json`.

Run `python3 -B -O tools/validate-assistant-returns.py` from the repository root. This profile does not modify any existing contract profile, shared helper or manifest.
