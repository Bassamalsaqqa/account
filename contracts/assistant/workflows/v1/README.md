# Cash workflows 1

This optional contract shares the authenticated web and mobile v1 transport. Append `workflows/` and a verb from `workflows.json`. Negotiate separately. No permissions, recipients, shop, model output or computed amounts are accepted as approval authority. Errors and transport clocks follow the frozen base contract.

Capabilities identify explicitly supported actions. Require an intentional cash workflow. Prepare a complete statement with quoted names, exact amount, currency, direction and date. A revision replaces the full statement under the exact original parent and action. Render all terms before deliberate approval. Changed terms always require a new approval. A preparation never posts.

- The review digest covers the canonical JSON object containing action and terms. For a confirmation compute the payload digest over every input field except payload_digest including both version fields.
- An outgoing supplier payment is distinct from an incoming customer receipt. An allocation identifies the internal document, amount and outstanding amount before application. An unallocated receipt or payment must say so. For expenses and internal transfers unallocated is null and allocations are empty. Counterparty is the expense category or the destination account respectively.
- Require the actor and shop to match, all controls to be available, terms to match the explicit instruction, and the correct current operation, revision, digest and unexpired approval. Each operation can post only once. Preserve the original confirmation identity for recovery. Retain an unknown outcome and never issue a new approval automatically.
- After known absence, only deliberately retry the original unexpired prepared confirmation or replace the statement and review anew. Never approve from the status card. Recovery, cancellation and ordinary checkout remain separate from funded access.

All examples are synthetic independent HTTP exchanges. They do not authorize real transfers, disbursements, messages or any external bank call.
