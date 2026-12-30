# Reviewed sales returns v1

Use this optional profile to prepare, revise, confirm, inspect and cancel a human-approved partial or remaining **restock-only** sales return against one exact line of an exact posted invoice in the active shop. It is a synthetic development profile only, gated by the independent default-off switch `ASSISTANT_RETURNS_ENABLED` (`assistant_platform.returns_enabled`) beneath `workflows` and `records`. It reuses [Assistant v1](../../v1/README.md) authentication, closed errors, canonical JSON, server time headers and `no-store` caching, and mirrors the [openings profile](../../openings/v1/README.md) envelope, proof, digests, review state machine, six verbs, timing and headers.

Send JSON POST under `/api/assistant/v1/returns/{verb}` on web or `/api/mobile/assistant/v1/companies/{companyId}/returns/{verb}` on native. The only verbs are `capabilities`, `prepare`, `revise`, `confirm`, `status` and `cancel`. When enabled alongside other record profiles, web discovery may include the `returns` card via `POST /api/assistant/v1/records/menu`. No messaging channels, administrators, support-view or impersonation sessions are admitted. Both `protocol_version` and `return_version` (singular) are the integer `1`. Do not send `returns_version`, `opening_version`, `stock_opening_version`, `record_version`, `update_version`, `draft_version`, `catalog_version`, `directory_version`, `purchase_version`, `quote_version`, `inventory_version`, `amendment_version`, `correction_version`, `receiving_version`, `posting_version`, `workflow_version` or `menu_version` on this profile, and never mix routes, discriminators or approvals across profiles.

A sales return records goods returned to stock (`disposition: "restock"`) with **no cash refund**, reducing the source invoice's receivable outstanding balance (`outstanding_after = outstanding_before - total`). It applies only to simple non-expiry tracked stock products and `ILS` invoices with exact two-decimal money amounts and exact six-decimal quantities (zero binary floats). No void command exists in this profile.

## Scope and authorization

Discover with `capabilities` (standalone or via `records/menu` when web config `returns` is enabled). Offer only actions returned for the current actor, shop, channel, permissions and active service. Support-view, administrator-override and impersonation sessions are denied. An absent route, disabled switch, failed discovery or empty `actions` list grants nothing. Recheck authority on every request and under lock.

- Fixed action list: `sale.return` only. No other actions are admitted.
- New work (`capabilities`, `prepare`, `revise`, `confirm`) requires active service policy, `assistant_platform.workflows_enabled`, `assistant_platform.records_enabled`, `assistant_platform.returns_enabled`, `ai.assistant.use`, matching active company, active membership, web or native channel admission and `sales.return.create`, `sales.return.post`, `sales.invoice.view`, `customers.view`, `inventory.stock.view` and `sales.return.view`.
- Outcome lookup (`status`) and pending review cancellation (`cancel`) remain available during a stop or pause with exact actor, company, membership and channel checks plus `sales.invoice.view`, `customers.view`, `inventory.stock.view` and `sales.return.view`, without requiring `ai.assistant.use` or `returns_enabled`.
- Only a locked final confirmation posts the return atomically (creating, numbering and posting the `SalesReturn` via canonical sales return actions, restocking via `InventoryMovementService`, and writing GL via `AccountingPostingService`). Roll back all effects on failure.
- Reject draft or void invoices, ambiguous duplicate SKU lines on the invoice, inactive or expiry-tracked products, ineligible warehouses, non-`ILS` invoices, quantities exceeding remaining returnable quantity, non-positive totals, lost grants, identity mismatches and conflicting existing keys or evidence.
- On retry/replay, verify immutable receipt and canonical sales return evidence under current recovery grants without writing again.

## Sales return form and review terms

Submit exact closed `form` keys `{invoice_number, sku, quantity, reason}`:

- `invoice_number`: exact stored invoice number, 1..100 printable Unicode characters, no surrounding whitespace or hidden/control/bidi characters. Preserve leading zeros and exact casing/characters.
- `sku`: exact stored product SKU matching one unique line on the resolved posted invoice, 1..100 printable Unicode characters.
- `quantity`: strictly positive canonical ASCII decimal string with 1 to 14 integer digits and 0 to 6 fractional digits, no leading zeros (other than single `0` before `.`), signs, whitespace padding, exponents or rounding, using frozen Assistant v1 `Quantity`.
- `reason`: required return reason, 1..200 printable Unicode characters.
- Every text field (`invoice_number`, `sku`, `reason`, `invoice.number`, `customer.label`, `product.label`, `warehouse.label`, `unit_label`, `record.number`, `company.label` and `actor.label`) rejects empty strings, leading or trailing whitespace (including Unicode whitespace and BOM `\ufeff`), ASCII/C1 control characters and line/paragraph separators, directional marks, embeddings, overrides and isolates, hidden formatting characters, unsafe brackets (`<` and `>`), non-NFC text, wrong types, mixed profile discriminators and extra keys.

`prepare` resolves the source invoice and unique line. `revise` replaces the complete form against the exact `operation_ref`, `review_ref` and `revision`, keeping the source invoice, line, customer, product, warehouse, unit and `outstanding_before` unchanged while changing only `quantity` and/or `reason`, and issuing a fresh approval.

Review `terms` contain exact closed keys `{form, invoice, customer, product, warehouse, unit_label, line_id, return_date, currency, disposition, sold, returned, remaining, quantity_base, subtotal, discount, tax, total, outstanding_before, outstanding_after}`:

- `form`: exact echo of the submitted `form`.
- `invoice`: exact `{id, number, date}` where `id` is the invoice uppercase ULID, `number` matches `form.invoice_number`, and `date` is a valid ISO calendar date `<= return_date`.
- `customer`, `product`, `warehouse`: exact `{id, label}` with uppercase ULIDs and clean labels (1..200 characters).
- `unit_label`: clean label (1..200 characters) for the original invoice line unit.
- `line_id`: uppercase ULID of the original invoice line. All 7 reviewed ULIDs (`company.id`, `actor.id`, `invoice.id`, `customer.id`, `product.id`, `warehouse.id`, `line_id`) must be distinct.
- `return_date`: shop today (`X-Assistant-Shop-Date`).
- `currency`: constant `"ILS"`.
- `disposition`: constant `"restock"`.
- `sold`, `returned` (prior posted returns), `remaining` (after proposed return in original unit), `quantity_base`: canonical fixed 6-decimal-place strings with up to 14 integer digits. Require `sold > 0`, `quantity_base > 0`, `returned >= 0`, `remaining >= 0` and exact `sold - returned - form.quantity = remaining`.
- `subtotal`, `discount`, `tax`, `total`, `outstanding_before`, `outstanding_after`: unsigned canonical 2-decimal-place strings with up to 14 integer digits. Require `total > 0`, `discount <= subtotal`, exact `subtotal - discount + tax = total` and exact `outstanding_before - total = outstanding_after`.

Display the action label, source invoice, customer, product, SKU, warehouse, unit, sold/prior-returned/proposed/remaining quantities, restock-only notice (no cash refund), exact `ILS` breakdown, outstanding impact, return date and reason before deliberate named-button confirmation. Never accept conversational assent or reuse a stale approval.

## Confirmation, immutable receipt and void distinction

- `review_digest` is `"sha256:" + sha256(canonical_json({action, terms}))`.
- `payload_digest` is `"sha256:" + sha256(canonical_json(confirm_request_without_payload_digest))`.
- Canonical JSON follows Assistant v1 rules (UTF-8, compact separators, object keys sorted by UTF-16-BE code units, safe integers only, no floats, no duplicate keys).
- All `request_key`, `operation_ref`, `review_ref`, `client_event_id` and `lookup_id` values are distinct lowercase UUIDv4 strings.
- `record_result` with `state: "saved"` carries exact `record: {id, number}` where `id` is the public `SalesReturn` uppercase ULID (distinct from all 7 reviewed ULIDs) and `number` is the actual assigned `return_number` (clean text, 1..100 characters).
- `X-Assistant-Record-Status` reports current authorized lifecycle separately from the immutable `record_result`:
  - `posted` on initial verified save and while posted.
  - `void` verified only on subsequent `status`/replay after a real canonical void (`VoidSalesReturnAction`).
  - Any absent or unsupported value is treated as `unverified`.
- Voiding a posted sales return never mutates the historical `record_result` (`state: "saved"` stays immutable) and is performed only through the ordinary sales return void workflow — never through this Assistant profile.
- Persist only encrypted, actor-, shop- and channel-bound recovery metadata (including `return_version`) before dispatch. Reconcile exact `saved` results or verified cancellations; preserve `unknown`, `in_progress` and `rejected`; cancel the exact original parent after `known_absent` before starting a new explicit review.

## Artifacts and offline validation

- `returns.json`: restricted Draft 2020-12 profile definition compatible with `resources/js/assistant/protocol.js`, referencing frozen Assistant v1 base schemas.
- `examples.json`: bilingual synthetic fixtures for all 6 verbs, `sale.return`, shop day `2026-12-30`, valid response times, `revise` changing only `quantity`, only `reason` or both, exact base-unit quantities, discount/tax/zero-balance cases, leading-zero references and mutually exclusive recovery states.
- `manifest.sha256`: SHA-256 hashes of `README.md`, `examples.json` and `returns.json`.

Run `python3 -B -O tools/validate-assistant-returns.py` from the repository root. This profile does not modify any existing contract profile, shared helper or manifest.
