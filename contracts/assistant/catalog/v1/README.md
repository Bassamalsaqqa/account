# Reviewed catalog changes

Use this optional profile to edit an active stock product in the active shop. It uses [Assistant v1](../../v1/README.md) authentication, errors, canonical JSON and time headers. Send JSON POST under `/api/assistant/v1/catalog/` on web or `/api/mobile/assistant/v1/companies/{companyId}/catalog/` on native. Both protocol_version and catalog_version are integer 1. The [records profile](../../records/v1/README.md) and [updates profile](../../updates/v1/README.md) stay unchanged.

## Scope and approval

Discover with capabilities. Offer only the returned actions supported by the client. An absent route, failed discovery or empty result grants nothing. All work requires the current actor, shop, channel, effective service policy and Assistant permission. Support-view sessions are denied. Keep the identifiers and SKU returned by the server verbatim, including leading zeroes.

Prepare and revise use complete proposals for product.edit. On revise, supply the exact operation_ref, review_ref and revision. A different target SKU requires a new proposal. A replay restores the exact successor and expiry. Show server terms, actor, shop and effects before the user deliberately confirms. Saving, current result evidence and approval consumption commit atomically. This action never changes costs, contact details, inventory quantities, taxes, units, barcodes, postings or messaging preferences, and never creates financial effects.

## Active stock product edits

For product.edit require inventory stock view, product management and Assistant permissions on web or native. Status checks require current inventory stock view permission. Submit the exact form `{sku, changes}`. The `sku` must be an exact nonblank UTF-8 string of 1 to 64 characters with no leading or trailing whitespace and no control or bidirectional override characters; leading zeroes are preserved.

Submit only the changed `name_ar`, `name_en` and `sale_price` fields in `changes`. Supply at least one real change. Changed names must be nonblank and at most 200 characters; the server trims surrounding whitespace into `terms.form`. `sale_price` must be a non-null canonical nonnegative ILS decimal string with exactly 2 fractional digits and up to 14 integer digits. Strict no-op proposals (`before == after`) are denied. Omitted fields remain intact; clearing existing values is not allowed.

The target must be an active, stock-tracked product in an ILS shop with a healthy base unit and default sale unit mapping, matching the exact SKU and free of alias collisions with other products (including trashed products) or barcodes. Review terms return `{form, product: {id, label}, sku, before, after, currency: "ILS", unit_code}`. Each snapshot contains nullable `{name_ar, name_en, sale_price}` with at least one non-null name. `product.label` uses `before.name_ar ?? before.name_en`. Compare all original and effective values before saving. The saved record is `{id, number: sku}` with the original product public id and exact SKU. Its current lifecycle can be active, changed or inactive.

## Recovery

Use the [records confirmation, status and cancellation rules](../../records/v1/README.md) with catalog_version as the sole companion discriminator throughout. review_digest covers the canonical object `{action, terms}`. payload_digest covers the complete confirmation except payload_digest itself. Never mix routes, discriminators or approvals across profiles. Persist only encrypted, actor-, shop- and channel-bound attempt metadata, including catalog_version and target digest. Never store an approval reference, form, labels, names or prices on the client. Status during a pause requires current view grants and the exact original evidence. Preserve unknown outcomes. A missing response never permits another save. X-Assistant-Record-Status describes current state separately from the immutable result. Treat unsupported or absent values as unverified.

## Recovery examples

The status fixtures describe mutually exclusive outcomes for the same hypothetical dispatch. They are independent examples. A verified saved result always wins. Only verified cancellation or a matching saved result ends recovery. Preserve a rejected, unknown or pending result for read-only lookup. For known absence, explicitly cancel the matching parent before starting a new review.
