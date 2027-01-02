# Reviewed changes to existing records

Use this optional profile to convert an accepted quotation or change a customer or vendor in the active shop. It uses [Assistant v1](../../v1/README.md) authentication, errors, canonical JSON and time headers. Send JSON POST under `/api/assistant/v1/updates/` on web or `/api/mobile/assistant/v1/companies/{companyId}/updates/` on native. Both protocol_version and update_version are integer 1. The [records profile](../../records/v1/README.md) stays unchanged.

## Scope and approval

Discover with capabilities. Offer only the returned actions supported by the client. An absent route, failed discovery or empty result grants nothing. All work requires the current actor, shop, channel, effective service policy and Assistant permission. Keep the identifiers returned by the server, including leading zeroes.

Prepare and revise use complete proposals for one action. On revise, supply the exact operation_ref, review_ref and revision. A different target requires a new proposal. A replay restores the exact successor and expiry. After expiry or a shop date change, old document reviews can only be edited or cancelled. Show server terms, actor, shop and effects before the user deliberately confirms. Saving, current result evidence and any required business links commit atomically. These actions never post, reserve inventory, collect money or contact anyone.

## Accepted quotations

For quotation.convert require sales Assistant, customer view, quotation view and conversion, invoice view and creation. Supply an exact quotation number and warehouse name or code. Null selects only the current shop default. Require active references, one to twelve lines and an unconverted, unexpired, regular ILS quotation with no discounts, notes, terms or product images.

Show the quoted customer and lines, original number, issue and expiry, chosen warehouse, language, draft date, due date, taxes and totals. Use [records arithmetic](../../records/v1/README.md) on the quoted values. No catalogue repricing. The draft date is the shop date and due date is 30 calendar days later. Only the warehouse can change on revision. Confirmation changes the accepted quotation to converted and links a new unnumbered and unposted sales draft. The returned record identifies the new invoice and has a null number. Its current lifecycle can be draft, changed, posted or cancelled.

## Customers and suppliers

For customer.edit or vendor.edit require the respective view and manage grants. Resolve party by an exact unambiguous active name or code in the specified directory. Submit only the changed name_ar, name_en, phone and preferred_locale fields in changes. Supply at least one real change. Omitted values stay intact. No deletion, clearing, financial changes, messaging preferences or directory switching. Only a currently enabled language may be selected. Show the matched party, code and currency, and compare all original and effective values before saving. The record id and code must be the original party id and code. The current lifecycle can be active, changed or inactive.

## Recovery

Use the [records confirmation, status and cancellation rules](../../records/v1/README.md) with update_version as the sole companion discriminator throughout. review_digest covers the canonical object {action, terms}. payload_digest covers the complete confirmation except payload_digest itself. Never mix routes or approvals. Persist only encrypted, actor-, shop- and channel-bound attempt metadata, including the version and target digest. Never store an approval reference, form, contact details, labels or quoted terms on the client. Status during a pause requires current view grants and the exact original evidence. Preserve unknown outcomes. A missing response never permits another save. X-Assistant-Record-Status describes current state separately from the immutable result. Treat unsupported or absent values as unverified.
