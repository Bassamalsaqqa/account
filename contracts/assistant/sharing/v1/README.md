# Optional Assistant sharing v1

Simulate sharing a frozen customer statement. No real delivery, provider call or ledger change occurs. Use [Assistant v1](../../v1/README.md) HTTPS JSON POST, canonical input limits, first-party session and CSRF or native device bearer, current company binding, server time headers, closed errors and private no-store responses. Append `sharing/{operation}` to `/api/assistant/v1/` or `/api/mobile/assistant/v1/companies/{companyId}/`. Use the closed request and success schemas in [sharing.json](sharing.json) under `x-operations`, including format checks and these cross-field rules.

Both versions are integer 1. Every success identifies the current company and actor by public ULID and label. Verify both against active scope and every echo against the original request before use. Clear displayed data on scope change. Treat text as plain text. Never expose raw addresses, URLs, passwords, internal IDs or consent records.

## capabilities

Send only the versions. Return `sharing_capabilities` with boolean `available`. Default to unavailable, including on missing routes, failures or incompatible responses. Discovery grants no authority. Recheck current actor, company, channel and permissions on every operation. Require [customer statement admission](../../statements/v1/README.md) including Owner opt-in, `reports.sales.view`, `customers.view`, `customers.statement.view`, plus `sales.statement.view` and `sales.document.share`.

## review

Obtain explicit opt-in to the full all-currency snapshot before requesting it. Use a fresh lowercase UUIDv4 request_key, required customer ULID and exact case-sensitive code (preserve leading zeros). Apply statements code and date rules, including 1–366 inclusive Gregorian shop days ending no later than today in the shop. Require an exact same-company match and distinct party, actor and company IDs. Only `synthetic_whatsapp` and `all_currencies` are supported.

Require an active actor-issued password-protected `deliberate_v1` link. Verify synthetic consent for that exact share, customer, WhatsApp address and epoch, including suppression checks. Recheck eligibility under lock before simulation. The existing web share manager owns revocation.

Return `sharing_review` echoing every request field, with matching party, share ID, masked recipient (four bullets, space, four ASCII digits), locale, opaque review digest and whole-second UTC timestamps. Review validity is at most five minutes from review creation and cannot outlast the link. Show the frozen statement, period, all rows and summaries, channel, masked recipient, issue time and both expiries before explicit approval. Never imply current ledger data or real delivery.

Include 1–8 unique supported ISO currency codes in ascending order and at most 100 rows overall. Reject overflow without truncation. Within each currency order in-period rows by date with stable canonical ties. Carry forward opening, add each debit and subtract each credit to get each running balance. Sum each column independently. Closing equals opening plus total debits minus total credits, including unchanged opening for empty rows. Never combine currencies. Use exact decimals with 1–18 ASCII integer digits and exactly two fractional digits, no leading zeros or negative zero. Only balances may be negative. Never round to fit.

## approve and status

After explicit approval, protect the exact pending proof bound to the actor and company before submitting. Send a fresh approval request_key, review_ref equal to the review request_key, unchanged review_digest, share_id, channel, scope, versions and literal approved true. Do not compute the digest on the client. Bind the review to the exact frozen content and scope. Reject mismatches, expired or closed reviews for new simulation. Serialize approval and status on the same review under lock. Commit one simulation and its receipt atomically. Identical retries converge on the recorded outcome.

On uncertainty never blindly retry approval. POST status with the exact approval fields including its original key, omitting approved. Status never dispatches. Both successes echo the status fields with kind sharing_receipt and the current identities. A simulated receipt carries the original UTC simulated_at. If a valid matching review has no approval, status atomically closes it against later approval and returns not_simulated with null simulated_at. Preserve that outcome on repeat status. Only this matching negative receipt proves absence. Missing records return the standard Assistant 404. Retain protected proof on 404, other errors, interruption or mismatched replies. Resolve only with a verified terminal receipt in the original scope.

Run `python3 -OB tools/validate-assistant-sharing.py` with repository validator dependencies. The synthetic English case shows approval and recovery. The Arabic case shows status winning before approval. Both reviews are created at 2026-02-01T09:00:00Z in the fixtures.
