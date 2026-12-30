# 0014. Human confirmation for an assistant proposal

**Proposed, disabled by default.** This decision does not authorize any release, entitlement, provider connection, outbound message or change to the existing assistant. The product rule limiting the model to authorized reads and editable proposals still applies.

## Decision

An authenticated person must deliberately confirm the latest server review for a specific shop, actor and channel. A model, attachment, transcription, link, background worker, resumed session or network retry cannot give that permission. No text, including “yes”, counts as a decision. Editing, changing the shop, changing relevant authority or transferring a review invalidates the old decision. A previously saved document and an unposted assistant review have different lifecycles.

1. Negotiate the supported operations for this actor. Recheck identity, tenant, current grants, channel policy, service availability and budget at the server. A capability list is a display aid. The client cannot provide authority or trusted amounts.
2. Resolve an explicit instruction into a server quote. Show the party, direction, amounts, currency and relevant accounts, stock, source documents and allocations before the final action. Require clarification for uncertain inputs. Leave unsupported cases unavailable. Preparing or editing a review does not use a document number or write accounting or inventory history.
3. Save the original confirmation identity on the client before dispatch. Bind the human decision to the current operation, review, revision, digest and one-time action reference. Recheck the locked dependencies and recompute the quote. Reject stale or expired terms. Only the scoped confirmation boundary can construct permission to invoke a canonical business command.
4. Commit the official document, associated effects, evidence of the result and intent to deliver the result in one database transaction. Recheck the returned record. A failed delivery must never repeat the business event.
5. After an interruption, look up the original decision under current authorization. A committed result must match the original identity and official record. An unknown outcome stays unresolved. A verified absence permits deliberate retry of the same valid decision or a new review. Editing creates a new review. An old retired decision cannot authorize it.

## Limits and recovery

The [base contract](../../contracts/assistant/v1/README.md) covers online partial cash sales. Separate [profile](../../contracts/assistant/profiles/v1/README.md) and [cash workflow](../../contracts/assistant/workflows/v1/README.md) contracts require explicit negotiation. The cash workflow currently supports an ILS customer receipt, supplier payment, operating expense or internal transfer on the web and native transports. Unallocated payments require an explicit choice. The signed messaging path exercises these actions on a private synthetic device only. External delivery remains unqualified.

The optional [reviewed records profile](../../contracts/assistant/records/v1/README.md) requires both the workflow and records switches for new work. It supports customer, supplier and stock product creation and ILS quotation and sale drafts on web and native transports. An explicit save creates a real record. No draft posts, moves stock or collects payment. A quotation consumes its number only at save. Commit that number, the document, the sealed result and the delivery intent together. Preserve the exact original receipt after later changes. Report current lifecycle separately after a fresh check of view access.

A revision can replace an expired proposal while its exact parent, authority and session remain current. It requires another review and a new decision. A replay of an earlier edit preserves that edit’s deadline. A customer, product, unit or warehouse selector cannot silently resolve to another identity when the user changes a quantity. Web recovery keeps record evidence separate from financial attempts and allows navigation between them without automatic submission.

New work requires an enabled company master policy, a funded platform after explicit cutover, a current entitlement and current actor permissions. The workflow switch governs both partial sales and cash actions. A signed sender binding alone cannot approve a posting. The original event must identify the human decision. A delivery worker must check the current recipient and policy again after reserving funds. A known pre-dispatch failure and an uncertain delivery have different billing and recovery requirements.

An authenticated person can recover their exact original result after signing in again for the same shop. The session-bound approval cannot travel with that lookup. A later reversal is a separate event and the original receipt is immutable. A disabled profile accepts genuine withdrawal, cleanup of remaining private context and exact replay without recording fresh empty erasures.

Keep the deployment switches off. Suspending funded work must block new suggestions, approvals and delivery, including shortcuts. Preserve authenticated lookup of an existing outcome, suppression and withdrawal where supported. Keep ordinary checkout and offline work independent. A rollback of application availability must retain operation evidence, keys, documents and pending reservations. Do not drop the evidence tables or treat a provider timeout as a refund.

## Verification

Use an isolated disposable MariaDB database with synthetic companies and no external routes. Run the four validators under `tools/validate-assistant-*.py` against the committed files. Exercise the HTTP workflows in `tests/Feature/AI/AssistantOperationTest.php`, the five creation paths in `tests/Feature/AI/AssistantRecordsTest.php`, the dedicated disposable native and messaging tests, the media and platform suites and the JavaScript recovery tests. Inject failures after effects have begun, compare the original official document after a lost reply and run all six domain reconciliations. A passing wire example alone proves neither a posting nor a delivery.
