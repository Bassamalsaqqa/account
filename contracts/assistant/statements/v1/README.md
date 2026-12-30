# Optional Assistant statements v1

Read one customer's or vendor's statement online in one shop and one currency. Use [Assistant v1](../../v1/README.md) HTTPS JSON POST, canonical input limits, first-party web session and CSRF or native device bearer, current shop binding, server time headers, closed errors and private no-store responses. Both `protocol_version` and `statement_version` are integer 1. Each request and success body must satisfy its local `x-operations` schema in [statements.json](statements.json), including format checks and the rules below.

| Operation | Web | Native |
| --- | --- | --- |
| Discover | `/api/assistant/v1/statements/capabilities` | `/api/mobile/assistant/v1/companies/{companyId}/statements/capabilities` |
| Read | `/api/assistant/v1/statements/read` | `/api/mobile/assistant/v1/companies/{companyId}/statements/read` |

No provider, messaging, export, draft, approval or write operation is involved. Keep responses in memory only. Never include descriptions, notes, contacts, internal IDs, private fields or additional report data. Treat labels, codes and numbers as plain text.

## Admission

Default `assistant_platform.statements_enabled` to false. Require that switch, `assistant_platform.profiles_enabled`, platform cutover, active global service, current grants and capacity, enabled questions globally and for the shop, and `ai.assistant.use`. Require explicit Owner opt-in for each exact metric key under `settings.questions.statement_reports` and **all** its current permissions.

| Metric | Required permissions |
| --- | --- |
| `customers.statement` | `reports.sales.view`, `customers.view`, `customers.statement.view` |
| `vendors.statement` | `reports.purchases.view`, `vendors.view`, `vendors.statement.view`, `purchasing.cost.view` |

Discover with only the two versions. Return the authorized subset in table order, possibly empty. Hide unavailable metrics on missing routes, incompatible versions or failure. Recheck actor, active company, channel and all gates before lookup and disclosure on every page. Discovery grants no authority. Clear state on scope changes. Require distinct public ULIDs for company, actor and party. Reject mismatches and ambiguous, foreign or unavailable records without revealing existence.

## Read and display

Send a fresh lowercase UUIDv4 request_key per read. Resolve the exact party_code within the metric and active shop. Preserve case and leading zeros. Codes (1–64 characters) and row numbers (1–120) must have no padding, controls or bidi marks. Always supply party_id. Only page 1 may use null. Any supplied ID must match the resolved party. On subsequent pages retain the returned ID, code, metric, currency and period. Reject stale or reassigned codes. Verify actor and company against current scope and match all echoed request fields and party identity before display.

Use one supported uppercase three-letter ISO currency and Gregorian shop dates from start through end inclusive, 1–366 days, ending no later than the current shop date. Use the shop timezone and UTC as_of to identify each fresh read. Page numbers start at 1 and stop at 10,000. Count all in-period rows in total (0–50,000). Order by date ascending with stable canonical tie order. Skip five rows per preceding page and return the next five or all remaining rows if fewer. Refuse unrepresentable results without truncation. Display each refreshed page separately with its own period summary and time. Never stitch pages into a snapshot, add page summaries or sum across currencies.

Summary is null only when the requested currency has no records, which requires zero total and no rows. Otherwise carry forward the balance before the period, including when there is no movement in the period. Sum debits and credits over the whole period. Customer closing equals opening plus debits minus credits. Vendor closing equals opening plus credits minus debits. Apply the same direction to each running balance, including preceding pages in the current read. Use exact decimal arithmetic. Emit ASCII amounts with 1–14 integer digits and exactly two fractional digits, no leading zeros or negative zero. Only opening, closing and running balance may be negative. Never round unsupported precision into this profile.

Run `python3 -OB tools/validate-assistant-statements.py` from the repository root with the repository validator dependencies. The bilingual synthetic examples include unchanged underlying data across two separately refreshed pages. Fixtures and checks are offline development evidence only.
