# Reviewed deferred sales invoice posting v1

Use this optional profile to prepare, confirm, inspect and cancel human-approved posting of an existing unnumbered, same-shop-day Assistant sales draft (`sale.draft` or `sale.edit`) as a deferred `ILS` invoice with zero collected payment. It is a synthetic contract profile gated by the independent default-off switch `ASSISTANT_POSTING_ENABLED` (`assistant_platform.posting_enabled`) beneath `workflows`, `records` and `drafts`. It reuses [Assistant v1](../../v1/README.md) authentication, closed errors, canonical JSON, server time headers and `no-store` caching, the [records profile](../../records/v1/README.md) `SaleTerms` shape and decimal arithmetic, and the closed record identities and recovery controls of [openings v1](../../openings/v1/README.md) and [quotes v1](../../quotes/v1/README.md).

Send JSON POST under `/api/assistant/v1/posting/` on web or `/api/mobile/assistant/v1/companies/{companyId}/posting/` on native. Web `records/menu` discovery may optionally include the `posting` card when enabled alongside other record profiles. Both `protocol_version` and `posting_version` are the integer `1`. Do not send `record_version`, `update_version`, `draft_version`, `catalog_version`, `directory_version`, `purchase_version`, `quote_version`, `inventory_version`, `amendment_version`, `correction_version`, `workflow_version`, `menu_version`, `opening_version` or `profile_version` on this profile, and never mix routes, discriminators or approvals across profiles.

## Verbs and lifecycle

Exactly five POST verbs exist:

- `capabilities`
- `prepare`
- `confirm`
- `status`
- `cancel`

There is no `open` verb and no `revise` verb. A posting review always has `revision: 1`. To change invoice terms before posting, withdraw (`cancel`) the active posting review first and edit the draft through the existing `drafts` routes, then start a new posting review from the latest saved `operation_ref`.

No messaging channel, provider call, generic route, text confirmation, collection, allocation, advance use, sending or sharing is admitted here.

## Scope, authorization and canonical execution

- Single exact action: `sale.post_credit`. No other action is admitted.
- Discover with `capabilities`. Offer only returned actions supported by the client. An absent route, disabled switch, failed discovery or empty `actions` array grants nothing.
- Launch only from the most recent unchanged saved receipt of an unnumbered, same-shop-day Assistant `sale.draft` or `sale.edit` in the same active workspace, created by the original author holding every required grant.
- Support-view, administrator-override and impersonation sessions are denied.
- Posting work (`capabilities`, `prepare`, `confirm`) requires active service policy, `workflows`, `records`, `drafts` and `posting` switches enabled, `ai.assistant.use`, matching active company, active membership, platform/channel admission, original draft authorship and every required sales/posting/pricing authority grant.
- Outcome lookup (`status`) and pending review cancellation (`cancel`) remain available during a stop or pause under current actor, company, membership, channel and recovery view grants without returning `STOPPED`.
- Use canonical `SalesInvoiceCommands` preview and execute. Never create another draft.
- Recheck authority, supersession, identity, stock availability, unit conversion, tax calculation, warnings, business date, pricing authority, actor, source receipt and exact terms under lock at confirmation time.
- Reject walk-in customers, changed or superseded drafts, unavailable stock or blockers, legacy unproven records, wrong party or scope, non-deferred or paid amounts, and zero-value totals.
- Recovery requires the original saved receipt together with immutable official invoice, stock movement, accounting posting and command proof. Unknown or conflicting proof remains unresolved.

## Form, review terms and warnings

Submit exact `form: {source}` where `source` is the lowercase UUIDv4 `operation_ref` of the last saved Assistant `sale.draft` or `sale.edit` receipt.

Review `terms` contain exact keys `{source, invoice, settlement, paid, amount_due, warnings}`:

- `source`: exact `{id, number, operation_ref}` where `id` is the draft invoice uppercase ULID, `number` is `null`, and `operation_ref` equals `form.source`.
- `invoice`: verbatim [records v1](../../records/v1/records.json) `SaleTerms` (`{form, warehouse, customer, issue_date, currency, lines, subtotal, tax_amount, total}`), preserving exact normalized `form`, `records/v1` line rounding and tax arithmetic (`ROUND_HALF_UP` to 2 decimals, independent column sums), `currency: "ILS"`, `issue_date` equal to `X-Assistant-Shop-Date`, named customer, warehouse, per-line product and unit, and named quantities. Never expose cost, valuation, margin, profit or internal database IDs.
- `settlement`: constant `"deferred"`.
- `paid`: constant `"0.00"`.
- `amount_due`: strictly positive canonical ASCII `ILS` 2-decimal string equal to `invoice.total` at posting (`^(?:0\.(?:0[1-9]|[1-9][0-9])|[1-9][0-9]{0,13}\.[0-9]{2})(?![\s\S])`). `"0.00"` is rejected.
- `warnings`: ordered, duplicate-free array of 0 to 2 advisory codes matching ordinary `SalesInvoiceCommands` preview semantics:
  - Optional credit warning (at most one of the two): `"credit_limit_exceeded"` or `"credit_limit_check_unavailable"`.
  - Optional due-date warning (always last when present): `"no_due_date"`, present if and only if `invoice.form.due_date` is `null`.
  - The six permitted arrays are: `[]`, `["no_due_date"]`, `["credit_limit_exceeded"]`, `["credit_limit_check_unavailable"]`, `["credit_limit_exceeded", "no_due_date"]`, `["credit_limit_check_unavailable", "no_due_date"]`.

Before deliberate confirmation via a named human button (never text confirmation), display the exact unpaid `amount_due`, customer, warehouse, named stock quantity changes per line, due date (or none), full invoice details and every warning.

## Confirmation, immutable receipt and recovery

- `review_digest` is `"sha256:" + sha256(canonical_json({action, terms}))`.
- `payload_digest` is `"sha256:" + sha256(canonical_json(confirm_request_without_payload_digest))`.
- Canonical JSON follows Assistant v1 rules (UTF-8, compact separators, object keys sorted by UTF-16-BE code units, safe integers only, no floats, no duplicate keys, depth `< 32`).
- Every UUIDv4 identity (`request_key`, `operation_ref`, `review_ref`, `client_event_id`, `lookup_id`, and `source`/`source.operation_ref`) must be distinct within a message.
- `record_result` with `state: "saved"` carries exact `record: {id, number}` where `id` is the **same** invoice uppercase ULID as `terms.source.id` and `number` is the permanent non-null invoice number (`DocumentNumber`, nonblank, no surrounding whitespace, no control or bidirectional override characters).
- `X-Assistant-Record-Status` reports `posted` separately from the immutable `record_result`; absent or unsupported values are treated as `unverified`.
- The saved receipt records the original posting event only and never implies a current outstanding balance.
- Persist only encrypted, actor-, shop- and channel-bound recovery metadata (including `posting_version`) before dispatch. On `status`: a verified `saved` result wins; preserve `in_progress`, `unknown` and `rejected`; cancel the exact original parent after verified `known_absent` before starting a new explicit review. Late `cancel` racing a committed post recovers the exact original `saved` receipt.

## Artifacts and fixture layout

- `posting.json`: closed Draft 2020-12 profile schema referencing frozen Assistant v1 primitives and verbatim `records/v1` `SaleTerms`.
- `openapi.json`: standalone OpenAPI 3.1.0 specification covering the 5 web routes and 5 native routes with closed errors, `no-store` caching, `X-Assistant-Shop-Date` on `prepare`, and `X-Assistant-Record-Status: posted` on `confirm`, `status` and `cancel`.
- `examples.json`: pure wire bilingual (`en`/`ar`) synthetic fixtures for all 5 verbs, covering all 6 valid warning arrays, `sale.draft` and `sale.edit` sources, exclusive/inclusive/zero tax, fractional quantities, `due_date` present and `null`, `confirm` receipts with permanent numbers, all 6 `status` outcomes (`saved`, `in_progress`, `unknown`, `rejected`, `cancelled`, `known_absent`), and `cancel` (`cancelled` and race-recovery `saved`).
  - Index pairing for `prepare` / `confirm`: `0` EN web `[]`, `1` AR web `["no_due_date"]`, `2` EN native `["credit_limit_exceeded"]`, `3` AR native `["credit_limit_check_unavailable"]`, `4` EN web `["credit_limit_exceeded", "no_due_date"]`, `5` AR native `["credit_limit_check_unavailable", "no_due_date"]`.
- `manifest.sha256`: SHA-256 hashes of `README.md`, `examples.json`, `openapi.json` and `posting.json`.

Run `python3 -B -O tools/validate-assistant-posting.py` from the repository root (standard library only, offline). Existing release holds stand.
