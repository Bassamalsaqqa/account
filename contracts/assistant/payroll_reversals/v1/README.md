# Reviewed payroll reversals v1

This optional synthetic profile inherits [Assistant v1](../../v1/README.md) authentication, canonical JSON, closed errors, server timing and private no-store headers, the [records state machine](../../records/v1/README.md) and [payroll v1](../../payroll/v1/README.md) precision and receipt rules. It changes no earlier profile. Existing holds remain in force.

POST JSON to `/api/assistant/v1/payroll_reversals/{verb}` on private web or `/api/mobile/assistant/v1/companies/{companyId}/payroll_reversals/{verb}` on native. Every message requires integer `protocol_version` and `payroll_reversal_version` equal to 1. Reject duplicate, missing, additional or foreign keys and wrong types. Include every nullable key. Use the [schema](payroll_reversals.json) operation for the exact verb and direction.

## Authority

Recheck the authenticated human operator, active company, membership, channel, workspace binding and grants on every operation and under lock. Deny messaging, support, platform overrides and impersonation. Require current `employees.view` throughout. Directory access alone grants no payroll authority.

For capabilities, prepare, revise and confirm, require `ai.assistant.use`, active platform service, applicable policy, budget and funding, workflows, records, `payroll_enabled` and independent `assistant_platform.payroll_reversals_enabled` (strict boolean, default false). Reports are independent. Require enabled two-place ILS in an ILS company. Offer only currently authorized actions in table order. Missing routes, discovery failure and empty actions grant nothing. Status and cancel retain the historical read grants below during a stop without requiring assistant use, funding, platform availability or write privileges.

| Action | Additional new work grants | Additional recovery grants |
| --- | --- | --- |
| `employee.advance.reverse` | `payroll.advance.manage` and `money.cash.view` | `money.cash.view` and either `payroll.advance.manage` or `payroll.salary.view` |
| `salary.entry.reverse` | `payroll.salary.view` and `payroll.salary.reverse` | `payroll.salary.view` |
| `salary.payment.reverse` | `payroll.salary.view`, `payroll.salary.reverse` and `money.cash.view` | `payroll.salary.view` and `money.cash.view` |

## Source and review

Prepare one exact form `{number, reason}`. Require a deliberately supplied original document number (1–120 Unicode scalars) and reason (1–200). Apply PayrollForm::text to both. Reject surrounding whitespace, controls, format characters and line or paragraph separators. Preserve exact UTF-8 including case and leading zeros. Never trim, normalize or truncate.

Resolve the exact number and type against one immutable posted payroll document and its sealed approved Assistant payroll receipt for this operator and workspace. Match company, public ID and original action. Block missing or ambiguous evidence, an existing reversal, changed employee or account aliases, active dependencies, invalid release chronology and related state drift. Never combine actions, unwind dependencies automatically, void, delete or edit history. These corrections affect the ledger only. They never contact anyone or transfer money.

Review terms in order are `{form,date,currency,source,employee,account,amount,period,allocation}`. Echo the exact form. Use company today from `X-Assistant-Shop-Date`, currency ILS and real ASCII Gregorian dates YYYY-MM-DD in years 1000–9999. Source is `{id,number,date}` with original date no later than today. Use original sealed employee `{id,code,label}` and cash account `{id,label}`. All public ULIDs including operator, shop, employee, source, account, allocation and inverse must be distinct. Use exact positive ASCII decimal strings with 1–12 integer digits, no redundant leading zeros or signs and exactly two fractional digits. Never round. Only fully offset entry net may be `0.00`.

- **Reverse employee advance** restores the original cash amount to the account in the books and removes the advance receivable. Period and allocation are null.
- **Reverse salary entry** removes earned salary expense and net payable without cash. Account is null. Period is `{start,end,earned}` with start ≤ end ≤ original date. Amount is net payable. Restore the original advance offset through allocation `{id,number,amount}` or use null without an offset. Net plus restored offset equals earned.
- **Reverse salary payment** restores the original cash amount in the books and reopens that exact amount on the original salary payable. Allocation is `{id,number,amount}` for that salary. Period is null.

Show the operator, shop, employee, account if applicable, original number and date, today, reason, exact amounts, direction, period and release effects and the ledger-only warning before explicit named confirmation of each reversal. An instruction cannot confirm. Revise sends the complete form against the exact current operation_ref, review_ref and revision. Only reason may change. Bind unchanged source, date and dependencies. Issue a fresh review_ref and transient action_ref, increment revision and supersede the old approval. Require fresh review after a day change.

## Confirmation and recovery

Use distinct lowercase UUIDv4 request keys, operation, review, event and lookup IDs independent of original payroll evidence. Compute SHA-256 review_digest over canonical UTF-8 JSON `{action,terms}` and payload_digest over the complete confirm request excluding only payload_digest. Under lock revalidate all authority, evidence, economics and dependencies. Consume only the latest unchanged unexpired one-use RecordApproval with RecordProfile::PayrollReversals before invoking the matching ReverseEmployeeAdvanceAction, ReverseSalaryEntryAction or ReverseSalaryPaymentAction. Verify operator, distinct event keys, exact reason, dates, cash direction, allocation releases, active period dependencies and canonical inverse journal before sealing. Commit approval consumption, all effects and evidence atomically. Roll back every leg on failure. Concurrent identical submissions converge. Verified identical replays return the original successor and expiry or immutable receipt. Reject reused keys with changed payload or proof.

Before dispatch persist only encrypted actor-, workspace-, company- and channel-bound records evidence in this version namespace. Include server timing, version, parent, event and review proof, action digest over `{action,review_digest}`, target digest over `{id:null,number:original number}` and collision checks over `{review_digest,id}`. Keep no forms, labels, raw numbers, reasons, salary details, credentials or reusable approvals.

Verify all evidence and historical source, inverse and dependencies on recovery. The immutable record_result has `record: {id,number}` with the new inverse public ID and the exact original number. Require `X-Assistant-Record-Status: posted` for that verified inverse including on replay. The original payroll receipt independently reports `reversed`. Missing or unsupported headers leave the outcome unverified.

Use the original evidence and a fresh lookup_id for each status request. Accept only the latest matching lookup on the trusted server timeline. Keep unknown, rejected, in_progress and all unverified outcomes pending for continued lookup. Never automatically redispatch. Only a verified known_absent matching that lookup and exact parent permits withdrawing that pending parent after uncertain dispatch. Cancel it before new work. Resolve only a verified cancellation or exact saved receipt. A committed save wins a cancel race.

## Offline evidence

Run `python3 -B -O tools/validate-assistant-payroll-reversals.py` from the repository root. [Examples](examples.json) follow the eight synthetic [payroll scenarios](../../payroll/v1/examples.json) in order on the following shop day. Each English and Arabic flow has six alternative status outcomes and two alternative cancel outcomes. Negative mutations run in memory. This checks the contract and synthetic decisions only. Runtime access, locking, journal effects and persistence require separate verification.
