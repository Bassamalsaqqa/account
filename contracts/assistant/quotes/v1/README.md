# Reviewed quotation status changes

Use this optional profile to record an explicit quotation status change in the active shop. It uses [Assistant v1](../../v1/README.md) authentication, errors, canonical JSON and time headers. Send JSON POST under `/api/assistant/v1/quotes/` on web or `/api/mobile/assistant/v1/companies/{companyId}/quotes/` on native. Both protocol_version and quote_version are integer 1. The [records profile](../../records/v1/README.md), [updates profile](../../updates/v1/README.md) and [catalog profile](../../catalog/v1/README.md) stay unchanged.

## Scope and approval

Discover with capabilities. Offer only the returned actions supported by the client. An absent route, failed discovery or empty result grants nothing. All work requires the current actor, shop, channel, effective service policy and Assistant permission. Support-view sessions are denied. Keep server identifiers and `quotation_number` verbatim, preserving case and leading zeroes.

Prepare and revise use complete proposals for one action. On revise, supply the exact operation_ref, review_ref and revision. A different target quotation requires a new proposal. A replay restores the exact successor and expiry. Show server terms, actor, shop and the `status_only_no_contact` effect before the user deliberately confirms. The status change, current result evidence and approval consumption commit atomically.

These actions never send email, SMS, WhatsApp or any message or contact to anyone. `quotation.mark_sent` only records that a quotation was already sent outside the Assistant. None of these actions alter lines, prices, taxes, inventory, postings or create invoices.

## Permissions and transitions

View and status checks require `customers.view` and `sales.quote.view`. Work (`prepare`, `revise` and `confirm`) adds `ai.assistant.use`, `ai.sales.use`, and `sales.quote.send` for `quotation.mark_sent` or `sales.quote.edit` for `quotation.reopen`, `quotation.accept` and `quotation.reject`.

| Action | Transition | Extra work permission |
|---|---|---|
| `quotation.mark_sent` | `draft` -> `sent` (already sent only; never sends) | `sales.quote.send` |
| `quotation.reopen` | `sent` -> `draft` | `sales.quote.edit` |
| `quotation.accept` | `sent` -> `accepted` | `sales.quote.edit` |
| `quotation.reject` | `sent` -> `rejected` | `sales.quote.edit` |

## Form, terms and date rules

Submit the exact form `{quotation_number}`. `quotation_number` must be an exact nonblank UTF-8 string of 1 to 64 characters with no leading or trailing whitespace and no control or bidirectional override characters; case and leading zeroes are preserved.

Review terms return `{form, source: {id, issue_date, expiry_date}, customer: {label}, currency: "ILS", total, before_status, after_status, effect: "status_only_no_contact"}`. `source.id` is the quotation ULID, `source.issue_date` is an ISO business date, and `source.expiry_date` is an ISO business date or `null`. `customer.label` is a nonblank string up to 255 characters without control or bidirectional override characters. `total` is a canonical nonnegative ILS decimal string with exactly 2 fractional digits and up to 14 integer digits.

Check quotation dates against `X-Assistant-Shop-Date`: reject a future `source.issue_date` (`> shop_date`) and a past `source.expiry_date` (`< shop_date`) on `quotation.mark_sent` and `quotation.accept`. The saved record is `{id: source.id, number: quotation_number}`.

## Recovery and status header

Use the [records confirmation, status and cancellation rules](../../records/v1/README.md) with `quote_version` as the sole companion discriminator throughout. `review_digest` covers the canonical object `{action, terms}`. `payload_digest` covers the complete confirmation except `payload_digest` itself. Never mix routes, discriminators or approvals across profiles.

Persist only encrypted, actor-, shop- and channel-bound attempt metadata, including `quote_version` and target digest. Never store an approval reference, form, customer label or totals on the client. Status during a pause requires current view grants (`customers.view` and `sales.quote.view`) and the exact original evidence. Preserve unknown outcomes. A missing response never permits another save.

`X-Assistant-Record-Status` describes the current lifecycle separately from the immutable `record_result`: `draft`, `sent`, `accepted`, `rejected`, `expired`, `converted` or `changed`. Treat unsupported or absent values as unverified.

## Recovery examples

The status fixtures describe mutually exclusive outcomes for the same hypothetical dispatch. They are independent examples. A verified saved result always wins. Only verified cancellation or a matching saved result ends recovery. Preserve a rejected, unknown or pending result for read-only lookup. For known absence, explicitly cancel the matching parent before starting a new review.
