# Receipt lifecycle v1

Use the existing authenticated web or mobile Assistant v1 POST routes. Send the optional header `X-Assistant-Receipt-Lifecycle` exactly once with value `1` on confirm, cancel or status for the four profiles below. Other requests and the immutable receipt body are unchanged. The option grants no additional permission.

| Profile | Action | Additional current status |
|---|---|---|
| records | sale.draft | removed |
| drafts | sale.edit | removed |
| posting | sale.post_credit | void |
| receiving | purchase.receive_unpaid | void |

Require the exact header echo `1` when using an additional status in `X-Assistant-Record-Status`. Verify the original saved record_result against pending proof before clearing it. Show the original save time and number when present, and state separately that the draft was later deleted or the posting voided. Never reopen a deleted draft, offer to post it or imply a voided posting is current. Do not submit a new operation. Existing returns retain their own void semantics without this option.

When the extension is absent the server refuses to return a receipt requiring an additional status. Missing or inconsistent evidence remains unresolved. Preserve the original pending proof and use the existing status lookup. All existing scope, no-store, authentication, time and closed error rules still apply.
