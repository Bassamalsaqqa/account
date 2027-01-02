# Reviewed amendments to existing purchase drafts v1

Use this optional profile to reopen and edit the latest, unchanged, same-shop-day ILS supplier invoice draft originally created by the same actor and workspace through `purchase.draft` (or its latest `purchase.edit`). It reuses [Assistant v1](../../v1/README.md) authentication, closed errors, canonical JSON, server time headers and `no-store` caching, follows the [drafts v1](../../drafts/v1/README.md) lifecycle and envelope, and reuses the complete [purchases v1](../../purchases/v1/README.md) form and review-term types without modifying earlier profiles.

Send JSON POST under `/api/assistant/v1/amendments/` on web or `/api/mobile/assistant/v1/companies/{companyId}/amendments/` on native. `GET` is not allowed (`405`). Both `protocol_version` and `amendment_version` are the integer `1`. `amendment_version` is the sole companion discriminator; omit `draft_version`, `record_version`, `update_version`, `purchase_version` and `catalog_version`.

## Scope and authorization

Discover with `capabilities`. Offer `purchase.edit` only when returned for the current actor, active ILS shop, supported channel (`web` or `native`), region, active service policy and effective permissions. An absent route, disabled switch, failed discovery or empty `actions` list grants nothing. All defaults are off, with no grant widening:

- Work requires both `purchases` and `amendments` enabled under `records`.
- `purchase.edit` requires fresh `purchase.draft` grants plus `purchasing.purchase.edit_draft`, tenant, actor, active shop, channel, region and service checks.
- Scoped recovery on suspension (`status` lookup) requires current `vendors.view`, `purchasing.purchase.view` and `purchasing.cost.view`, without requiring edit or Assistant-use grants.
- Support view-only contexts are denied. Only the original actor in the same workspace may open or edit their own latest, unchanged `purchase.draft` (or latest `purchase.edit`).
- No stock movements, posting, document numbering, payments, approval by text or new application permissions are permitted.

## Reopening a purchase draft (`open`)

Send POST `open` with `protocol_version`, `amendment_version`, `action: "purchase.edit"` and `source` (the UUIDv4 `operation_ref` of the latest committed `purchase.draft` or `purchase.edit` receipt, never the purchase invoice ID). The response returns `kind: "draft_source"`, `company_id`, `action: "purchase.edit"`, `source: {id, number: null, operation_ref}` (where `id` is the public purchase ULID) and `terms` matching the exact [purchases v1](../../purchases/v1/README.md) `PurchaseTerms` shape.

The server verifies receipt integrity, actor and workspace ownership, latest unedited status, draft lifecycle, absence of landed costs or goods receipts, same shop business date (`purchase_date` equals `X-Assistant-Shop-Date`) and `ILS` currency before returning terms.

## Preparing and revising an edit

`prepare` and `revise` accept `form: {source, proposed}` where `source` is the committed UUIDv4 `operation_ref` and `proposed` is the complete [purchases v1](../../purchases/v1/README.md) `Purchase` form with the same strict costs, quantities, dates, trimmed non-`"0"` vendor invoice references and selector semantics (1–12 lines, required non-nullable two-place `unit_cost` including valid `"0.00"` per ADR 0013, nullable `unit_code` defaulting to the product's purchase unit, nullable `tax_code`, no discounts, FX or attachments).

On `revise`, supply the exact `operation_ref`, `review_ref` and `revision` of the current review; each revision mints a fresh `review_ref`, incremented `revision` and new transient `action_ref`. Replays of the exact edit return its exact successor.

The server returns `terms: {source, before, after}` where `source` matches `open` and both `before` and `after` use exact [purchases v1](../../purchases/v1/README.md) `PurchaseTerms`:

- Keep the same purchase ID, vendor identity, `ILS` currency, `purchase_date` (current shop day) and `document_locale`.
- Changing `vendor_invoice_number` is permitted if uniquely valid (excluding only the bound purchase itself, and excluding voided duplicates as in ordinary purchasing). Changing `due_date`, `warehouse` via explicit selection, and the full `lines` list is permitted. Clearing the warehouse selector is allowed only when the shop default resolves to the same warehouse. Changing only a selector spelling or trailing quantity zeros is not a substantive edit.
- Reject no-op edits (`before == after`), stale sources or dependencies, ambiguous vendors or products, remapped selectors across edits, changed snapshots or unit conversions, posted or deleted drafts, drafts populated with landed costs or goods receipts, and lost grants.
- Catalog comparison preserves the same product and unit conversion despite aliases and line reordering.

## Confirmation, results and recovery

Use the [drafts v1](../../drafts/v1/README.md) `confirm`, `status` and `cancel` shapes with `amendment_version: 1` as the sole companion discriminator:

- `review_digest` is `"sha256:" + sha256(canonical_json({action, terms}))`.
- `payload_digest` is `"sha256:" + sha256(canonical_json(confirm_request_without_payload_digest))`.
- The `source` `operation_ref` must be distinct from every new `request_key`, `operation_ref`, `review_ref`, `client_event_id` and `lookup_id` (all lowercase UUIDv4).
- `confirm` executes through canonical `PurchaseDraftBuilder` against the locked purchase and `UpdatePurchaseDraftAction::execute` with matching revision, consuming the exact unexpired `action_ref` once and committing the update and sealed predecessor-linked receipt atomically.
- `record_result` returns immutable `record: {id: <purchase public ULID>, number: null}` matching `terms.source`.
- `X-Assistant-Record-Status` reports current authorized lifecycle separately: `draft` on save, `changed` for a superseded original on subsequent lookup, `posted` or `cancelled` for official later transitions, and `unverified` when absent or unsupported.
- Original evidence and lifecycle remain separate. Persist only encrypted, actor-, shop- and channel-bound recovery metadata in a separate `amendments` v1 namespace before dispatch. Never store `action_ref`, forms, invoice numbers, labels, costs or terms on the client.
- A lost response never authorizes re-dispatch with a new key. `known_absent` must match the exact review and `lookup_id`; cancel the exact parent before starting a new review. A late `cancel` racing a committed save recovers the exact `record_result`.

## Verification

Run `python3 -B -O tools/validate-assistant-amendments.py` from the repository root. The status fixtures in `examples.json` are mutually exclusive hypothetical outcomes for the same hypothetical dispatch.
