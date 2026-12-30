# Reviewed unpaid purchase goods receipt and posting v1

Use this optional profile to prepare, confirm, inspect and cancel human-approved full physical receipt and unpaid posting of an existing unnumbered, same-shop-day Assistant purchase draft (`purchase.draft` or `purchase.edit`). It is a synthetic contract profile gated by the independent default-off switch `assistant_platform.receiving_enabled` beneath `workflows`, `records`, `purchases` and `amendments`. It reuses [Assistant v1](../../v1/README.md) authentication, closed errors, canonical JSON, server time headers and `no-store` caching, verbatim `PurchaseTerms` from [purchases v1](../../purchases/v1/README.md), and the closed review, event, approval and recovery identities of the posting profile.

Send JSON POST under `/api/assistant/v1/receiving/` on web or `/api/mobile/assistant/v1/companies/{companyId}/receiving/` on native. Both `protocol_version` and `receiving_version` are the integer `1`. Do not send `record_version`, `update_version`, `draft_version`, `catalog_version`, `directory_version`, `purchase_version`, `quote_version`, `inventory_version`, `amendment_version`, `correction_version`, `workflow_version`, `menu_version`, `opening_version`, `profile_version` or `posting_version` on this profile, and never mix routes, discriminators or approvals across profiles.

## Verbs and lifecycle

Exactly five POST verbs exist:

- `capabilities`
- `prepare`
- `confirm`
- `status`
- `cancel`

There is no `open` verb and no `revise` verb. A receiving review always has `revision: 1`. To change invoice terms before receiving and posting, withdraw (`cancel`) the active receiving review first and edit the draft through the existing `amendments` routes, then start a new receiving review from the latest saved `operation_ref`.

No partial receipt, in-transit warehouse, staged bill, landed cost allocation, opening allocation, payment, supplier allocation, messaging channel, provider call, generic route or text confirmation is admitted here.

## Scope, authorization and physical-receipt acknowledgement

- Single exact action: `purchase.receive_unpaid`. No other action is admitted.
- Discover with `capabilities`. Offer only returned actions supported by the client. An absent route, disabled switch, failed discovery or empty `actions` array grants nothing.
- Launch only from the latest, unchanged, unnumbered, same-shop-day Assistant `purchase.draft` or `purchase.edit` in the same active workspace, created by the original author holding every required grant.
- Support-view, administrator-override and impersonation sessions are denied.
- Receiving work (`capabilities`, `prepare`, `confirm`) requires active service policy, `workflows`, `records`, `purchases`, `amendments` and `receiving` (`assistant_platform.receiving_enabled`, default off) enabled, `ai.assistant.use`, `ai.purchases.use`, matching active company, active membership, platform/channel admission, original draft authorship and every required purchasing grant (`vendors.view`, `purchasing.purchase.view`, `purchasing.cost.view`, `purchasing.purchase.create`, `purchasing.purchase.edit_draft`, `purchasing.purchase.post`).
- Outcome lookup (`status`) and pending review cancellation (`cancel`) remain available during a stop or pause under current actor, company, membership, channel and recovery view grants (`vendors.view`, `purchasing.purchase.view`, `purchasing.cost.view`) without returning `STOPPED`.
- **Two distinct human confirmations are mandatory**: the user must first explicitly acknowledge physical receipt in full (`received_in_full: true`) before requesting review, and then separately approve posting via deliberate confirmation on the exact review (`confirm`). A paper invoice, photo, upload or saved draft never implies physical delivery, stock receipt or settlement.
- Execute canonically through `PostPurchaseAction::execute` with matching draft revision under lock after rechecking authority, supersession, identity, non-transit/non-staged state, absence of landed costs/goods receipts/opening allocations, unit conversion, tax calculation, business date, source receipt and exact unmodified totals.

## Form and review terms

Submit exact `form: {source, received_in_full}`:

- `source`: lowercase UUIDv4 `operation_ref` of the latest saved Assistant `purchase.draft` or `purchase.edit` receipt.
- `received_in_full`: boolean constant `true`. Missing or `false` values fail closed.

Review `terms` contain exact keys `{source, invoice, received_in_full, settlement, paid, amount_due}`:

- `source`: exact `{id, number, operation_ref}` where `id` is the draft purchase uppercase ULID, `number` is `null`, and `operation_ref` equals `form.source`.
- `invoice`: verbatim [purchases v1](../../purchases/v1/purchases.json) `PurchaseTerms` (`{form, vendor, warehouse, purchase_date, currency, lines, subtotal, tax_amount, total}`), preserving warehouse and lines, supplier, trimmed non-`"0"` supplier invoice reference, unit costs, tax details, due date (or `null`), `currency: "ILS"`, `purchase_date` equal to `X-Assistant-Shop-Date`, and unmodified original exact totals (`ROUND_HALF_UP` to 2 decimals, independent column sums). Legitimate zero-cost purchases follow ADR 0013.
- `received_in_full`: boolean constant `true`.
- `settlement`: constant `"unpaid"`.
- `paid`: constant `"0.00"`.
- `amount_due`: canonical nonnegative ASCII `ILS` 2-decimal string equal to `invoice.total`, including legitimate `"0.00"` per ADR 0013.

No payments, allocations, discounts, warnings, FX, landed costs or internal database IDs may appear in `terms`. Before deliberate confirmation on `confirm`, display the supplier, supplier reference, non-transit warehouse, every line with named product, unit, quantity, unit cost and tax, due date (or none), full-receipt confirmation, unpaid `amount_due`, and unmodified totals.

## Confirmation, immutable receipt and recovery

- `review_digest` is `"sha256:" + sha256(canonical_json({action, terms}))`.
- `payload_digest` is `"sha256:" + sha256(canonical_json(confirm_request_without_payload_digest))`.
- Canonical JSON follows Assistant v1 rules (UTF-8, compact separators, object keys sorted by UTF-16-BE code units, safe integers only, no floats, no duplicate keys, depth `< 32`).
- Every UUIDv4 identity (`request_key`, `operation_ref`, `review_ref`, `client_event_id`, `lookup_id`, and `source`/`source.operation_ref`) must be distinct within a message.
- `record_result` with `state: "saved"` carries exact `record: {id, number}` where `id` is the **same** original purchase uppercase ULID as `terms.source.id` and `number` is the permanent non-null purchase number (`DocumentNumber`, nonblank, no surrounding whitespace, no control or bidirectional override characters).
- `X-Assistant-Record-Status` emits `posted` **only** on a proved commit. Missing, unknown or unsupported proof/values are treated as `unresolved`.
- The saved receipt records the original receipt-and-posting event only and never implies a current unpaid balance or later settlement state.
- Persist only encrypted, actor-, shop- and channel-bound recovery metadata (including `receiving_version`) before dispatch. On `status`: a verified `saved` result with consistent original receipt, permanent purchase, stock movement, accounting posting (or ADR 0013 zero-cost receipt proof) and command proof wins; missing or conflicting proof remains `unresolved`. Preserve `in_progress`, `unknown` and `rejected`; cancel the exact original parent after verified `known_absent` before starting a new explicit review. Late `cancel` racing a committed post recovers the exact original `saved` receipt.

## Artifacts and fixture layout

- `receiving.json`: closed Draft 2020-12 profile schema referencing frozen Assistant v1 primitives and verbatim `purchases/v1` `PurchaseTerms`.
- `openapi.json`: standalone OpenAPI 3.1.0 specification covering the 5 web routes and 5 native routes with closed errors, `no-store` caching, `X-Assistant-Shop-Date` on `prepare`, and optional `X-Assistant-Record-Status: posted` on `confirm`, `status` and `cancel`.
- `examples.json`: pure wire bilingual (`en`/`ar`) synthetic fixtures for all 5 verbs, covering `purchase.draft` and `purchase.edit` sources, exclusive/inclusive/zero tax, legitimate all-zero-cost purchase (`"0.00"`), fractional quantities, `due_date` present and `null`, resolved and explicit non-transit warehouses, `confirm` receipts with permanent purchase numbers, all 6 `status` outcomes (`saved`, `in_progress`, `unknown`, `rejected`, `cancelled`, `known_absent`), and `cancel` (`cancelled` and race-recovery `saved`).
- `manifest.sha256`: SHA-256 hashes of `README.md`, `examples.json`, `openapi.json` and `receiving.json`.

Run `python3 -B -O tools/validate-assistant-receiving.py` from the repository root (standard library only, offline). Existing release holds stand.
