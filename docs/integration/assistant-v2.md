# Assistant v2 capability and evidence index

b1.8 is a disabled development candidate. This index describes the implemented subset and the checks that exercise it. A test link identifies a reproducible check. Execution records and the exact tested revisions belong in the qualification record for each build. No complete release qualification has been recorded.

Start with the [human confirmation decision](../adr/0014-assistant-human-confirmation.md), [base protocol](../../contracts/assistant/v1/README.md), [optional profiles](../../contracts/assistant/profiles/v1/README.md), [cash actions](../../contracts/assistant/workflows/v1/README.md) and [rollout and recovery checklist](../CONTROLLED_RELEASE_CHECKLIST.md). Only a deliberate, current human decision can authorize an economic event.

## Supported boundaries

| Operation | Server behavior | Evidence to run |
|---|---|---|
| Session, device and shop | Resolve the actor and company on each request. Check the session or device again under lock. Keep ordinary mobile event identities distinct from new assistant operations. | [HTTP cases](../../tests/Feature/AI/AssistantOperationTest.php), [native cases](../../tests/Feature/AI/AssistantNativeSaleTest.php), [record scope](../../tests/Unit/AssistantWorkspaceContextTest.php) |
| Owner controls and company stop | Require effective company policy, explicit cutover, active entitlement, funded capacity and fresh grants. Verify a bounded route before reserving its full cost. Preserve uncertain charges. | [Funding](../../tests/Feature/AssistantPlatform/AssistantPlatformTest.php), [cutover](../../tests/Feature/AssistantPlatform/AssistantLegacyCutoverTest.php), [schema](../../tests/Feature/AssistantPlatform/AssistantSchemaTest.php) |
| Private workspace | A user can withdraw a purpose, discard editable context and deliberately resume an eligible review with new authority. Recovery of an uncertain decision uses the original identifiers. | [Workspace](../../tests/JavaScript/assistant-workspace.test.mjs), [profiles](../../tests/JavaScript/assistant-workspace-profiles.test.mjs), [server](../../tests/Feature/AI/AssistantOperationTest.php) |
| Current position and reports | Resolve a selected or named customer or supplier. Keep directions, currencies, periods, basis, row limits and grant checks explicit. Only the available subset of the 24 registered Assistant metrics is eligible. | [Balances](../../tests/Feature/AssistantReadsTest.php), [reports](../../tests/Feature/AssistantInsightsTest.php), [question boundaries](../../tests/Unit/AssistantInsightsQuestionTest.php) |
| Partial cash sale | Resolve the customer, products, units, warehouse, cash account and prices for an ILS sale. Recalculate quantities, unit prices and the collection. Selecting a historical price requires matching evidence. Confirming posts a single invoice and allocated payment with their accounting and stock effects. | [Pricing](../../tests/Feature/AI/SaleQuoteTest.php), [language](../../tests/Feature/AI/AssistantSaleLanguageTest.php), [HTTP](../../tests/Feature/AI/AssistantOperationTest.php), [signed sale](../../tests/Feature/AI/AssistantMessagingSaleTest.php) |
| Customer receipt and supplier payment | Resolve the exact incoming or outgoing cash instruction for today in ILS. Require one eligible allocation or an explicit on-account instruction. | [Party and allocation](../../tests/Feature/AI/AssistantPartyPaymentTest.php), [cash messages](../../tests/Feature/AI/AssistantMessagingCashTest.php) |
| Operating expense and internal transfer | Require an eligible cash expense category or two eligible accounts in the same company. The transfer records an in-app movement. No banking instructions are issued. | [Expense and transfer](../../tests/Feature/AI/AssistantExpenseTransferTest.php), [client workflows](../../tests/JavaScript/assistant-workspace-workflows.test.mjs) |
| Audio and invoice evidence | Require separate consent, private media custody and explicit review. Uncertain audio needs correction. A photo cannot acknowledge goods, verify payment or authorize a purchase. | [Private upload](../../tests/Feature/AssistantMediaTest.php), [review and withdrawal](../../tests/Feature/AssistantReviewedMediaTest.php), [extraction](../../tests/Unit/AssistantReviewedMediaExtractionTest.php) |
| Synthetic messaging | Use one verified binding, an exact reply context and current grants. Text can replace a review. Only an authenticated button on a current review can authorize a post. Suppression survives a funding stop. Review outgoing content again after reserving its cost. | [Enrollment, scheduling and suppression](../../tests/Feature/AssistantMessagingTest.php), [sale](../../tests/Feature/AI/AssistantMessagingSaleTest.php), [cash](../../tests/Feature/AI/AssistantMessagingCashTest.php) |

## Cross-channel verification

Use only an isolated test runner with synthetic data and fake external adapters. Run the three committed validators with Python in optimized mode. Match every contract and validator file to the native checkout before pairing. The mobile API uses the authenticated company public identifier. A client capability or version label never proves access.

1. Use the owned disposable MariaDB procedure from the [setup guide](../SETUP_AND_OPERATIONS_GUIDE.md). The native, signed financial and [concurrency cases](../../tests/Feature/AI/AssistantConcurrencyTest.php) need the guarded runner and independent transaction roots. For contention, require simultaneous MariaDB lock observations before releasing the competing requests. Check the last budget unit across three channels and one canonical invoice after two approvals of the same event. A transaction-wrapped unit fixture cannot certify them.
2. For the three-line sale, require an initial ILS 172.00 and ILS 72.00 due. Select the source-backed same-unit price. Check the new total of ILS 168.00, collection of ILS 100.00 and remaining ILS 68.00. The superseded button must fail. Check invoice, collection, allocation, stock and journal identities. Repeat the lookup after a lost reply and a fresh login. Verify an ordinary later reversal separately from the historical receipt.
3. Exercise permission loss and same-name records in a second shop. Independently verify the Accounting, Inventory, Sales, Payables, Money and Phase7 reconciliations. Require the native paired run to identify both exact commits, the contract and real test count. Record skipped work explicitly.
4. Verify [release inventory](../../tests/Unit/ReleaseUi/ReleaseIdentityTest.php) and [stubbed preparation](../../tests/Deployment/purchasing-provisioning.sh) separately. Preserve new tables, the cutover marker, original posting evidence, unsettled costs and suppression during suspension or recovery.

## Remaining work

The following areas are open. Ordinary product support for an operation does not establish Assistant support.

- Product, unit, customer, supplier, warehouse and staff maintenance, opening balances, stock adjustment, physical transfers, lots and disposal.
- Quotations and conversion, durable business drafts, additional sale and tender combinations, discounts, returns, replacement and reversal commands.
- Supplier invoice entry and correction from evidence, staged goods receipts, landed costs and purchase returns.
- Advances, multiple allocations, foreign exchange, cheque lifecycle, register counts, expense attachments, payroll, settings and broader report and document workflows.
- Conversational follow-ups and aliases, richer ambiguity handling, attachment and reminder coverage across channels, and exact review of each recipient for any future sharing capability.
- Full old and new client compatibility, device interruption and offline evidence, concurrent approvals and budget contention, rendered bilingual phone and desktop checks, accessibility, load measurements and independently observed merchant usability.

Keep external processors, customer data, real sends, paid usage, pilots, signing, distribution and activation outside this qualification. No existing hold is removed.
