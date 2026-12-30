# Reviewed payroll v1

This optional, synthetic profile inherits [Assistant v1](../../v1/README.md) authentication, closed errors, canonical JSON, server time and private no-store responses. It uses the [records v1](../../records/v1/README.md) state machine in a separate payroll namespace. No external provider or normal application workflow changes are involved.

POST JSON to `/api/assistant/v1/payroll/{verb}` on web or `/api/mobile/assistant/v1/companies/{companyId}/payroll/{verb}` on native. Use integer `protocol_version: 1` and `payroll_version: 1` on all six operations. Reject foreign discriminators, duplicate or additional keys, missing fields and wrong types. Every nullable key must be present.

## Access and discovery

Recheck the authenticated actor, active membership, active company, channel and binding on every operation and under lock. Admit only private web and native sessions. Deny messaging, support, platform overrides and impersonation.

For `capabilities`, `prepare`, `revise` and `confirm`, require active platform service and policy, workflows, records and `assistant_platform.payroll_enabled` (default off), plus `ai.assistant.use`, `employees.view` and all additional grants below. Discover only authorized actions in table order. Missing routes, failed discovery and an empty list grant nothing. For `status` and `cancel`, maintain recovery during a stop without assistant use or write authority, subject to the same private binding, current `employees.view` and the recovery column.

| Action | Additional new work grants | Additional recovery grants |
| --- | --- | --- |
| `employee.advance` | `payroll.advance.manage` and `money.cash.view` | `money.cash.view` and either `payroll.advance.manage` or `payroll.salary.view` |
| `salary.entry` | `payroll.salary.view` and `payroll.salary.post` | `payroll.salary.view` |
| `salary.payment` | `payroll.salary.view`, `payroll.salary.pay` and `money.cash.view` | `payroll.salary.view` and `money.cash.view` |

## Exact inputs and effects

Require an ILS shop with enabled two-place ILS. Dates are real ASCII Gregorian YYYY-MM-DD, years 1000–9999. Today is the company timezone date in `X-Assistant-Shop-Date`. Money is a positive ASCII decimal string with exactly two places and up to twelve integer digits, without signs or redundant leading zeroes. Permit `0.00` only for bonus, deduction, a fully applied net or a fully settled remaining balance. Use exact arithmetic and reject overflow or excess precision. Never round to fit.

Require nonempty exact UTF-8 text without surrounding whitespace, Unicode control or format characters, line or paragraph separators. Preserve case and leading zeroes. Never trim, normalize or truncate. Limits in Unicode code points are 32 for employee code, 255 for employee name and 120 for account names, account labels and document numbers. Resolve one active employee by exact code in this company. Resolve an explicit account against both English and Arabic aliases to exactly one active ILS cash account in this company. Reject ambiguity even across languages.

- `employee.advance` takes `{employee_code, account, amount}`. Cash leaves the account as a new employee advance. There is no salary settlement or salary view requirement. Block another identical posted advance for this employee, day and amount pending deliberate resolution outside this flow.
- `salary.entry` takes `{employee_code, period_start, period_end, base_salary, bonus, deduction, advance_number, advance_amount}`. Require start ≤ end ≤ today and no overlap with a posted salary period for this employee. Both advance fields are null or both are explicit with one exact number and positive allocation. Earned equals base salary plus bonus minus deduction and must be positive. Net equals earned less the selected allocation, if any, and must be nonnegative. This records salary owed without cash payment.
- `salary.payment` takes `{employee_code, account, salary_number, amount}`. Cash leaves the account to pay one exact open salary up to its outstanding amount. Never infer another allocation.

## Review and confirmation

Review terms are `{form, employee, currency, date, account, advance, salary, earned, net}` in that order. Echo the exact form. Employee is `{id, code, label}` with the requested code and stored name. Currency is ILS and date is today. Account is `{id, label}` with the exact requested label for both cash actions. Earned and net apply only to salary entry. Advance applies only to entry with an offset and salary only to payment. All inapplicable fields are null.

Each selected source is `{id, number, outstanding, remaining}` with the exact requested number. Require an active posted source issued by today in this company for this employee and currency. Outstanding is the verified open amount immediately before allocation. Remaining equals outstanding minus the allocation and cannot be negative. Lock and validate history, effective allocations and dependencies at revision and confirmation. Use distinct public ULIDs for company, actor, employee, account, source and resulting document. Exclude phones, notes, pay defaults, internal IDs and private snapshots.

Show the actor, shop, employee, date, exact terms, balance changes and cash effect before explicit human approval. Use a distinct named confirmation for each action. A typed instruction never authorizes posting. Revise replaces the full form on the exact current operation_ref, review_ref and revision. Only amounts and permitted period dates can change. Preserve action, employee, account, exact source, original economic dependencies and company date. Require fresh review after a day or target change. Issue a new review_ref and transient action_ref and supersede the prior approval.

Use distinct lowercase UUIDv4 request, event, lookup, operation and review identifiers. Compute review_digest over canonical `{action, terms}` and payload_digest over the complete confirm request excluding only payload_digest. Use the standard SHA-256 digest of canonical UTF-8 JSON. Under lock recheck all grants and dependencies and confirm only the latest unchanged unexpired approval. Commit through the canonical payroll action with numbering, allocation, cash, accounting, evidence and approval consumption atomic. Roll back every leg on failure. Concurrent identical requests converge. Return the original successor and expiry or immutable receipt on verified identical replay. Reject key reuse with changed payload or evidence.

## Receipt and recovery

Before dispatch retain only encrypted actor-, company- and channel-bound records proof in the payroll namespace. Include payroll_version, server-derived timing, exact event and review references and digests, action digest over `{action, review_digest}` and the new-document target digest over `{id: null, number: null}`. Neither generated value is known before posting. For collision checks use review-bound comparisons over `{review_digest, id}`. Never persist forms, salary details, names, reusable approvals or credentials.

Verify the complete matching record proof, action, company, event, review and timestamps. The immutable saved result has `record: {id, number}` from the official generated document. Verify committed evidence on lookup. Require `X-Assistant-Record-Status: posted` for initial success. Subsequent lookup or replay may report `reversed` only after verified canonical reversal. Preserve the original saved receipt. Missing or unsupported headers remain unverified. There is no reversal operation here.

Use original evidence and a fresh lookup_id for status. Keep unknown, in_progress, rejected or unverified outcomes unresolved for lookup. Never retry automatically. A fresh known_absent proof must bind the lookup and exact parent. Cancel that pending parent before starting a new explicit review. Only verified cancellation or an exact saved receipt resolves the attempt. A committed receipt wins a cancellation race.

[Examples](examples.json) pair each request and response. The eight independent English and Arabic flows cover both salary entry choices, partial and full allocation, all six status outcomes and both cancellation outcomes as mutually exclusive alternatives. [Negative cases](invalid.json) use zero-based scenario indexes. A stale approval is correctly hashed for the superseded first review. Other cases are malformed prepare requests. Run `python3 -B -O tools/validate-assistant-payroll.py` from the repository root for offline validation. These checks do not exercise live authorization, locks or posting.
