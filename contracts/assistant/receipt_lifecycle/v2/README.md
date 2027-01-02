# Purchase draft receipt lifecycle v2

This optional extension applies only to [purchase draft creation](../../purchases/v1/README.md) on existing authenticated web and mobile Assistant v1 routes. It grants no permission and enables no profile. Continue using [v1](../v1/README.md) for its four profiles. Neither version covers purchase amendments.

Send exactly one `X-Assistant-Receipt-Lifecycle: 2` on `purchases/confirm`, `purchases/cancel` or `purchases/status`. All request bodies, ordinary statuses, receipt fields, time headers, no-store rules and closed errors remain unchanged. Other lifecycle values or verbs on purchases are invalid.

After current scope and receipt verification, a missing purchase requires unique matching same-company owner deletion evidence for its exact public ID and purchase subject, a preceding creation audit for that subject and original actor, and no surviving purchase at that subject ID. Missing or inconsistent evidence cannot establish deletion. Without opt-in the server withholds a receipt requiring this status.

For a proven deletion, return the original saved `purchase.draft` `record_result` unchanged, including the original `record.id` and null `record.number`. Send `X-Assistant-Record-Status: removed` and echo `X-Assistant-Receipt-Lifecycle: 2` together only for this additional status. Verify both headers and the saved result against pending proof before clearing it. Show the original save acknowledgement and time, then separately state that the draft was later deleted. Offer no link, edit, receiving, retry or recreation. When evidence is unresolved retain pending proof for status lookup.
