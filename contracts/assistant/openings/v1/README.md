# Reviewed opening trade balances v1

Use this optional profile to prepare, revise, confirm, inspect and cancel human-approved prior opening trade balances for an active customer or supplier in the active shop. It is a synthetic development profile only, gated by the independent default-off switch `ASSISTANT_OPENINGS_ENABLED` (`assistant_platform.openings_enabled`) beneath `workflows` and `records`. It reuses [Assistant v1](../../v1/README.md) authentication, closed errors, canonical JSON, server time headers and `no-store` caching, and reuses the [records profile](../../records/v1/README.md) review state machine, verbs, proof, states, timing, headers and digest semantics.

Send JSON POST under `/api/assistant/v1/openings/` on web or `/api/mobile/assistant/v1/companies/{companyId}/openings/` on native. When enabled alongside other record profiles, web discovery may include the `openings` card via `POST /api/assistant/v1/records/menu`. No messaging channels, administrators, support-view or impersonation sessions are admitted. Both `protocol_version` and `opening_version` are the integer `1`. Do not send `record_version`, `update_version`, `draft_version`, `catalog_version`, `directory_version`, `purchase_version`, `quote_version`, `inventory_version`, `amendment_version`, `correction_version`, `workflow_version` or `menu_version` on this profile, and never mix routes, discriminators or approvals across profiles.

An opening trade balance records a reviewed prior amount owed by a customer **to** this shop (`customer.opening`, `side: "customer"`, `direction: "receivable"`) or owed **by** this shop to a supplier (`vendor.opening`, `side: "vendor"`, `direction: "payable"`). It is completely separate from any current sale, purchase, inventory movement, cash movement or settlement. No reversal command exists in this profile.

Base currency for this profile is `ILS` with exactly two decimal places and exact decimal arithmetic only (no binary floats). Do not expose internal database IDs, posting batch IDs, control account IDs, source identities or extra personal fields anywhere in public wire data.

## Scope and authorization

Discover with `capabilities` (standalone or via `records/menu` when web config `openings` is enabled). Offer only actions returned for the current actor, shop, channel, permissions and active service. Support-view, administrator-override and impersonation sessions are denied. An absent route, disabled switch, failed discovery or empty `actions` list grants nothing. Recheck authority on every request and under lock.

- Fixed action order: `customer.opening`, `vendor.opening`. No other actions are admitted.
- New work (`capabilities`, `prepare`, `revise`, `confirm`) requires active service policy, `assistant_platform.workflows_enabled`, `assistant_platform.records_enabled`, `assistant_platform.openings_enabled`, `ai.assistant.use`, matching active company, active membership, platform/channel admission and exact side grants:
  - `customer.opening`: `settings.accounting.manage`, `customers.manage`, `customers.view` (plus `ai.assistant.use`).
  - `vendor.opening`: `settings.accounting.manage`, `vendors.manage`, `vendors.view`, `purchasing.cost.view` (plus `ai.assistant.use`).
- Outcome lookup (`status`) and pending review cancellation (`cancel`) remain available during a stop or pause with the same side grants, exact actor/company/membership/channel checks and ordinary recovery checks, without requiring `ai.assistant.use`.
- Only a locked final confirmation commits via `PostOpeningTradeItemAction` with canonical idempotency key `assistant-record:<request_key>` after deliberate human approval. No alternative writer, inferred sale, stock movement, settlement or cash movement is allowed.
- Reject inactive or cross-company parties, the walk-in customer, legacy GL opening-balance overlap on Accounts Receivable or Accounts Payable, missing active control or Opening Balance Equity accounts, future opening dates, lost grants, identity mismatches and conflicting existing keys or evidence.
- On retry/replay, verify immutable receipt and canonical opening trade item / GL evidence under current recovery grants without writing again.

## Opening balance form and review terms

Submit exact `form` keys `{party_code, opening_date, due_date, amount, original_reference}` with explicit `null` for absent optional fields:

- `party_code`: exact stored ASCII or Arabic party code, 1..64 Unicode characters, no surrounding whitespace. Preserve leading zeros, digits and exact casing/characters; never coerce identifiers or silently normalize codes.
- `opening_date`: valid Gregorian calendar ISO date `YYYY-MM-DD`, never after shop today (`X-Assistant-Shop-Date`). No silent date normalization.
- `due_date`: explicit `null` or valid Gregorian calendar ISO date `YYYY-MM-DD`. May precede `opening_date` for an already-overdue prior balance.
- `amount`: strictly positive canonical ASCII decimal string with 1 to 12 whole digits (no extra leading zeros) and exactly two fractional digits, matching `^(?:0\.(?:0[1-9]|[1-9][0-9])|[1-9][0-9]{0,11}\.[0-9]{2})(?![\s\S])`. `"0.00"` is rejected. Never round or normalize money strings.
- `original_reference`: explicit `null` or 1..100 printable Unicode characters with no surrounding whitespace.
- Every text field (`party_code`, `original_reference`, and server `party.label`) rejects empty strings, leading or trailing whitespace (including Unicode whitespace and BOM `\ufeff`), ASCII/C1 control characters and line/paragraph separators (`U+0000`–`U+001F`, `U+007F`–`U+009F`, `U+2028`, `U+2029`), directional marks, embeddings, overrides and isolates (`U+061C`, `U+200E`, `U+200F`, `U+202A`–`U+202E`, `U+2066`–`U+2069`), hidden formatting characters (such as `U+00AD`, `U+034F`, `U+0600`–`U+0605`, `U+06DD`, `U+070F`, `U+0890`–`U+0891`, `U+08E2`, `U+115F`–`U+1160`, `U+17B4`–`U+17B5`, `U+180E`, `U+200B`–`U+200D`, `U+2060`–`U+2065`, `U+206A`–`U+206F`, `U+2800`, `U+3164`, `U+FEFF`, `U+FFA0`, `U+FFF9`–`U+FFFB`, `U+1D159`, `U+1D173`–`U+1D17A`, `U+E0000`–`U+E007F`), unsafe brackets (`<` and `>`), non-NFC text, wrong types, mixed profile discriminators and extra keys.

Review `terms` contain exact keys `{form, party, side, direction, currency}`:

- `form`: exact normalized echo of the submitted `form` with no silent alteration.
- `party`: exact `{id, code, label}` where `id` is the party's uppercase ULID, `code` matches `form.party_code` byte-for-byte, and `label` (1..200 clean printable NFC characters) prefers the localized stored name, then the alternate stored name, then `code`.
- `side`: `"customer"` for `customer.opening`, `"vendor"` for `vendor.opening`.
- `direction`: `"receivable"` for `customer.opening` (owed by customer to this shop), `"payable"` for `vendor.opening` (owed by this shop to supplier).
- `currency`: constant `"ILS"`.

Top-level `Review` matches `corrections` v1 with `opening_version: 1` as the sole companion discriminator. Display the clear action label keyed on `action`, party name and code, direction (owed to shop vs owed by shop), opening date, due date (or none), exact `ILS` amount and original reference (or none), noting that this posts a prior opening balance with no sale, purchase, stock or cash movement. Require a deliberate named button, never text approval. Allow only same-action revisions.

## Confirmation, immutable receipt and reversal distinction

- `review_digest` is `"sha256:" + sha256(canonical_json({action, terms}))`.
- `payload_digest` is `"sha256:" + sha256(canonical_json(confirm_request_without_payload_digest))`.
- Canonical JSON follows Assistant v1 rules (UTF-8, compact separators, object keys sorted by UTF-16-BE code units, safe integers only, no floats, no duplicate keys).
- All `request_key`, `operation_ref`, `review_ref`, `client_event_id` and `lookup_id` values are distinct lowercase UUIDv4 strings.
- `record_result` with `state: "saved"` carries exact `record: {id, number: null}` where `id` is the sole public `OpeningTradeItem` uppercase ULID. It must not reuse `company.id`, `actor.id` or `party.id`. No internal IDs, batch IDs or inferred sales appear on the wire.
- `X-Assistant-Record-Status` reports current authorized lifecycle separately from the immutable `record_result`:
  - `posted` on initial verified save and while posted.
  - `reversed` verified only on subsequent `status`/replay after a real canonical reversal (`ReverseOpeningTradeItemAction` with verified reciprocal posting batch linkage).
  - Any absent or unsupported value is treated as `unverified`.
- Reversing a posted opening trade balance never mutates the historical `record_result` (`state: "saved"` stays immutable) and is performed only through the ordinary accounting reversal workflow — never through this Assistant profile.
- Persist only encrypted, actor-, shop- and channel-bound recovery metadata (including `opening_version`) before dispatch. Reconcile exact `saved` results or verified cancellations; preserve `unknown`, `in_progress` and `rejected`; cancel the exact original parent after `known_absent` before starting a new explicit review.

## Artifacts and offline validation

- `openings.json`: restricted Draft 2020-12 profile definition referencing frozen Assistant v1 base schemas.
- `openapi.json`: standalone OpenAPI 3.1.0 specification covering all 6 web routes and 6 native routes with closed errors, security schemes and `no-store` headers.
- `examples.json`: bilingual synthetic fixtures for all 6 verbs, both actions, overdue/future/null due dates, Arabic/ASCII leading-zero codes, exact payment strings and mutually exclusive recovery states.
- `manifest.sha256`: SHA-256 hashes of `README.md`, `examples.json`, `openapi.json` and `openings.json`.

Run `python3 -B -O tools/validate-assistant-openings.py` from the repository root. This profile does not modify any existing contract profile, shared helper or manifest.
