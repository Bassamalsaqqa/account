# Sale corrections and account selection v1

These extensions use the web and mobile company Assistant v1 POST prefixes, authenticated workspace or device, private no-store replies, standard time headers and existing error envelopes. Send each discovery header with value `1`. Only an exact echo of `1` enables that feature. Keep prior clients and all existing v1 manifests unchanged.

## Choosing an account

Send `X-Assistant-Balance-Choices` on `profiles/capabilities` and eligible `profiles/ask` requests. Discovery can include other discovery headers. Use a typed question without context, operation reference or follow-up. A unique answer uses the existing Answer. A directional question with two to five distinguishable active matches in one role can return the closed choices schema. Never show money on that card. Show the role, labels and codes. Give focus to the heading. Never pick a default.

After deliberate selection, repeat the exact question with a fresh request key, the same opt-in and `X-Assistant-Balance-Choice` containing the chosen opaque token. Validate the scoped record.balance Answer against the chosen public ID and label. Do not accept new choices as an answer. Drop choices on cancellation, expiry (at most 300 seconds by server time), workspace or authority change. Tokens bind the full current match set, role, text, locale and authority, including session or device. Never persist or log them. A rejected selection requires new discovery and a fresh question. Never fall back to another role.

## Changing a partial cash sale to credit

Send `X-Assistant-Sale-Handoff` on base `capabilities` and `sale-handoff`. Require a current named partial cash review and access to both sale.draft and sale.post_credit. Ask for an explicit switch before sending the handoff body. Text alone never approves. Disable the old approval immediately and reuse the identical request on uncertain response.

A successful exchange atomically retires the cash review and produces a fresh records v1 sale.draft Review with X-Assistant-Shop-Date. Verify identity, date, currency, warehouse, customer and ordered basket including units, quantities, exact prices, line totals and zero taxes and discounts. A selected prior price becomes an explicit manual price. This review has no collection and saves nothing. Saving the draft and posting on credit each require separate approval. If cash approval won instead, accept only the original v1 Receipt with matching operation, digest, company and amounts plus X-Assistant-Document-Status. Never create another sale on retry.
