# Reviewed edits to existing Assistant drafts v1

Use this optional profile to reopen and edit an unchanged, same-day ILS sales invoice draft or quotation draft originally created through the Assistant. It uses [Assistant v1](../../v1/README.md) authentication, private responses, errors, canonical JSON and time headers. Send JSON POST under `/api/assistant/v1/drafts/` on web or `/api/mobile/assistant/v1/companies/{companyId}/drafts/` on native. Both `protocol_version` and `draft_version` are integer `1`. `draft_version` is the sole companion discriminator. Omit `record_version` or `update_version`. Existing [records](../../records/v1/README.md) and [updates](../../updates/v1/README.md) profiles remain unchanged.

## Scope and authorization

Discover with `capabilities`. Offer only the returned actions supported by the client (`sale.edit`, `quotation.edit`). An absent route, failed discovery or empty list grants nothing. Every operation requires the current authenticated actor, active ILS shop, supported channel (`web` or `native`), active service policy and effective permissions:

- `sale.edit` requires the `sale.draft` grants (`ai.assistant.use`, `ai.sales.use`, `customers.view`, `sales.invoice.view`, `sales.invoice.create`) plus `sales.invoice.edit_draft`.
- `quotation.edit` requires the `quotation.draft` grants (`ai.assistant.use`, `ai.sales.use`, `customers.view`, `sales.quote.view`, `sales.quote.create`) plus `sales.quote.edit`.
- Any manual `unit_price` in `proposed` requires `sales.invoice.change_price`.
- Status recovery during a pause requires current view grants (`customers.view` plus the document view grant), without requiring edit or Assistant-use grants.
- Support view-only contexts are denied. Only the original creator may open or edit their own unedited (or self-updated) draft.

## Reopening a draft (`open`)

Send POST `open` with `protocol_version`, `draft_version`, `action` and `source` (the UUIDv4 `operation_ref` of the latest committed Assistant draft or edit receipt for that document). The response has `kind: "draft_source"`, `company_id`, `action`, `source: {id, number, operation_ref}` and `terms` using the exact [records v1](../../records/v1/README.md) `SaleTerms` or `QuotationTerms` shape.

For `sale.edit`, `source.number` is always `null` (unnumbered draft invoice). For `quotation.edit`, `source.number` is the assigned quotation number string (up to 64 characters). The server verifies the encrypted receipt digest, document ownership, draft status, same shop business date (`issue_date` matches today in the shop timezone) and ILS currency before returning terms.

## Preparing and revising an edit

`prepare` and `revise` accept `form: {source, proposed}` where `source` is the committed UUIDv4 `operation_ref` and `proposed` is a complete [records v1](../../records/v1/README.md) `Sale` or `Quotation` draft form (1–12 lines, exact names or codes, two-place ILS prices or `null` for catalogue suggestion, `null` tax for no tax). On `revise`, supply the exact `operation_ref`, `review_ref` and `revision` of the current review; each revision returns a fresh `review_ref`, incremented `revision` and new transient `action_ref`. Replays of the exact edit return its exact successor.

The server returns `terms: {source: {id, number, operation_ref}, before, after}` where `before` and `after` use the exact records v1 `SaleTerms` or `QuotationTerms` shapes and arithmetic:

- `before.issue_date` and `after.issue_date` must match the current shop business date.
- `before.currency` and `after.currency` must be `ILS`.
- `after.customer.id` must equal the exact original `before.customer.id`.
- For `sale.edit`, `after.form.document_locale` must equal `before.form.document_locale` (immutable). For `quotation.edit`, changing `document_locale` to an enabled shop language is permitted while keeping `customer.id` unchanged.
- At least one real change is required (`before` must not equal `after`).
- Unchanged warehouse, product, unit or tax selectors must not silently remap to different underlying records, unit mappings or tax rates.
- Editing a draft never posts, numbers a sales invoice, reserves inventory, collects money or contacts anyone.

Show the server-computed `before` and `after` terms, actor, shop, source reference and effect before the user deliberately confirms.

## Confirmation, results and recovery

Use the [records v1](../../records/v1/README.md) `confirm`, `status` and `cancel` shapes with `draft_version: 1` as the sole companion discriminator:

- `review_digest` covers canonical `{action, terms}`.
- `payload_digest` covers the complete `confirm` request except `payload_digest` itself.
- Every identifier (`request_key`, `operation_ref`, `review_ref`, `client_event_id`, `lookup_id` and `source` `operation_ref`) must be a distinct UUIDv4.
- `confirm` binds `source` revision and draft revision, consumes the exact unexpired `action_ref` once, and commits the document update and sealed receipt atomically.
- `record_result` must return `record.id === terms.source.id` and `record.number === terms.source.number` (`null` for `sale.edit`, the original quotation number for `quotation.edit`).
- Persist only encrypted, actor-, shop- and channel-bound recovery metadata in a separate `drafts` v1 namespace before dispatch. Never store `action_ref`, forms, labels or document terms on the client.
- Preserve `unknown` outcomes. A missing response never authorizes another save. `known_absent` must match the exact review and `lookup_id`. A late `cancel` racing a committed save may recover the exact `record_result`.
- `X-Assistant-Record-Status` reports current authorized lifecycle separately from the immutable `record_result`. Treat absent or unsupported values as unverified.

## Recovery examples

The status fixtures describe mutually exclusive outcomes for the same hypothetical dispatch. They are independent examples. A verified saved result always wins. Only verified cancellation or a matching saved result ends recovery. Preserve a rejected, unknown or pending result for read-only lookup. For known absence, explicitly cancel the matching parent before starting a new review.

Only a current draft may be reopened. Require the original receipt or latest edit, and use the server shop date returned in X-Assistant-Shop-Date. Editing A creates the new receipt B for the same document. Editing B creates C. A and B remain valid for receipt lookup. Attempting to reopen an earlier link returns HTTP 409 STALE_REVIEW even if C restores the original amounts. A manual price in the original or proposed form requires the price change grant. If the grant was withdrawn, refuse with HTTP 403 DENIED_WITHOUT_DATA. Never replace a reviewed manual price with a catalogue suggestion.
