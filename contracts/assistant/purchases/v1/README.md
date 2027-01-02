# Reviewed purchase drafts v1

Use this optional profile to prepare, revise, confirm, inspect and cancel unposted `purchase.draft` proposals in the active shop. It is a prospective internal capability only, gated by the independent default-off switch `assistant_platform.purchases_enabled` beneath the `records` profile. It reuses [Assistant v1](../../v1/README.md) authentication, closed errors, canonical JSON, server time headers and `no-store` caching, and reuses the [records profile](../../records/v1/README.md) verbs, proof, states, timing, headers, SHA conventions and `DocumentRecord` link rather than defining parallel endpoints.

Send JSON POST under `/api/assistant/v1/purchases/` on web or `/api/mobile/assistant/v1/companies/{companyId}/purchases/` on native. Both `protocol_version` and `purchase_version` are the integer `1`. Do not send `record_version`, `update_version` or `catalog_version` on this profile, and never mix routes, discriminators or approvals across profiles. All existing APIs, normal permissions, server-side cost redaction and all holds remain in force.

## Scope and approval

Discover with `capabilities`. Offer `purchase.draft` only when returned for the current actor, shop, channel, permissions (including `purchasing.cost.view` and purchase creation) and active service. Support-view sessions are denied. An absent route, disabled switch, failed discovery or empty `actions` list grants nothing. Recheck authority on every request.

Prepare and revise submit the complete `purchase.draft` form. Revise replaces the complete form of the same action using its exact `operation_ref`, `review_ref` and `revision`, minting a new `review_ref` and `action_ref` and incrementing `revision`. Confirm executes only the exact unexpired review using canonical `PurchaseDraftBuilder` followed by `CreatePurchaseDraftAction::execute` after deliberate human approval. Drafts have no stock, payable, document number or settlement effects. No posting, payment, goods receipt, discount, FX or attachments are admitted here.

## Purchase draft form and review terms

Submit exact `form` keys `{vendor, vendor_invoice_number, warehouse, document_locale, due_date, lines}`:

- `vendor`: exact active vendor code or EN/AR label (nonblank UTF-8 string, 1..200 chars, no control or bidirectional override characters).
- `vendor_invoice_number`: required trimmed nonblank UTF-8 string (1..128 chars, no leading/trailing whitespace, no control or bidirectional override characters). Reject literal `"0"` because canonical `PurchaseDraftBuilder` treats PHP-falsy `"0"` as `null`. Longer leading-zero strings such as `"00"`, `"000"` and `"00042"` are accepted and retained verbatim. Reject references already used on a draft or posted purchase for this supplier. As in ordinary purchasing, a voided invoice permits a replacement. The Assistant cannot override a duplicate warning.
- `warehouse`: nullable exact non-transit warehouse code or label (1..200 chars). When `null`, default to the ordinary purchase receiving warehouse first, then the inventory fallback warehouse (non-transit), returning the resolved `{id, label}` in `terms.warehouse`.
- `document_locale`: `"en"` or `"ar"`, must be enabled for the shop.
- `due_date`: `null` or ISO business date `Y-m-d` on or after `purchase_date`.
- `lines`: 1 to 12 items of `{product, unit_code, quantity, unit_cost, tax_code}`:
  - `product`: strict nonblank string (1..200 chars), matching `SalesDraftForm` policies; an optional barcode must agree.
  - `unit_code`: nullable nonblank string (1..32 chars); when `null`, use the product's actual PURCHASE default unit, never the default sale unit.
  - `quantity`: positive decimal string up to 14 integer and 6 fractional digits.
  - `unit_cost`: required non-nullable nonnegative ILS decimal string matching `^(?:0|[1-9][0-9]{0,13})\.[0-9]{2}$` (no leading zeros except `0`). Valid zero-cost items (`"0.00"`) follow canonical zero-cost policy (ADR 0013).
  - `tax_code`: nullable nonblank string (1..32 chars); `null` explicitly means no tax.

Review `terms` contain exact keys `{form, vendor, warehouse, purchase_date, currency, lines, subtotal, tax_amount, total}`:

- `vendor`, `warehouse`, and each line `product` and `unit` are `{id, label}` objects with canonical public ULID and selected name.
- `purchase_date` is the shop's ISO business date (`X-Assistant-Shop-Date`).
- `currency` is `"ILS"`.
- `lines` contain exact keys `{product, unit, quantity, unit_cost, tax, tax_amount, total}` (required `unit_cost`, no `basis`, no `discount`). `tax` is `null` or `{code, rate, calculation}` with `calculation` in `{"inclusive", "exclusive"}`.
- Compute line base as `round_half_up(quantity * unit_cost, 2)`. Divide percentage `rate` by `100` exactly. For `inclusive`, `tax_amount = base - round_half_up(base / (1 + rate), 2)` and `total = base`. For `exclusive`, `tax_amount = round_half_up(base * rate, 2)` and `total = base + tax_amount`. Sum `base`, `tax_amount` and `total` independently into `subtotal`, `tax_amount` and `total`, reported as two-place decimal strings.

Duplicate, ambiguous, invalid, colliding or contradictory data fail closed.

## Confirmation, status and recovery

- `review_digest` is `"sha256:" + sha256(canonical_json({action, terms}))`.
- `payload_digest` is `"sha256:" + sha256(canonical_json(confirm_request_without_payload_digest))`.
- Canonical JSON follows Assistant v1 rules (UTF-8, no HTML/unicode escaping beyond JSON requirements, compact separators, object keys sorted by UTF-16-BE code units, safe integers only, no floats, no duplicate keys).
- All request keys, `operation_ref`, `review_ref`, `client_event_id` and `lookup_id` values are distinct UUIDv4 strings.
- `record_result` reports `record: {id: <purchase public ULID>, number: null}` and is immutable evidence of the original save.
- `X-Assistant-Record-Status` separately reports the current authorized lifecycle: `draft`, `changed`, `unverified`, `posted` or `cancelled`. Treat any absent or unsupported header value as `unverified`. Never infer posting from a save.
- Persist only encrypted, actor-, shop- and channel-bound recovery metadata (including `purchase_version`) before dispatch. Never store an approval reference, form, invoice number, labels or costs on the client.
- A lost response never permits re-dispatch with a new key. Replay with the exact original confirmation returns the original receipt; reusing a single identity with a different payload conflicts. Status checks require current view/cost authority and original lookup evidence plus a fresh `lookup_id`. For `known_absent`, cancel the exact original parent before starting a new explicit review. A late cancel racing a successful save recovers the exact `record_result`.
- The status fixtures in `examples.json` represent mutually exclusive hypothetical outcomes for recovery verification.

Run `python3 -B -O tools/validate-assistant-purchases.py` from the repository root. This profile references the frozen Assistant v1 schemas without modifying any existing contract or manifest.
