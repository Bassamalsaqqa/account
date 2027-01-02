# Optional Assistant staff reports v1

Use [Assistant v1](../../v1/README.md) canonical HTTPS JSON POST, private no-store responses, server time and shop date headers, and closed errors. Validate each request and success against the local operation in [staff_reports.json](staff_reports.json) with format checks and the rules below. Both `protocol_version` and `staff_report_version` are integer 1.

Append `capabilities`, `search` or `read` to either prefix.

- Web uses `/api/assistant/v1/staff_reports/` with first-party session and CSRF.
- Native uses `/api/mobile/assistant/v1/companies/{companyId}/staff_reports/` with bound device bearer and all mobile guards.

## Access

Require all [statements](../../statements/v1/README.md) service, entitlement, budget, grant, binding and questions gates plus strict `assistant_platform.staff_reports_enabled` (default false), explicit Owner opt-in for `payroll.statement` under `settings.questions.statement_reports`, and current `ai.assistant.use`, `employees.view`, `payroll.salary.view` and `reports.payroll.view`. Recheck every operation before lookup and disclosure. Only active private first-party sessions qualify. Deny support, impersonation and platform overrides. Discovery takes only versions and reports either no metrics or this one. Hide the feature on failure or incompatibility.

Validate company and actor against current scope. Use distinct public ULIDs for company, actor and employees. Fail closed without revealing unavailable, ambiguous or foreign records. Claim a fresh unique lowercase UUIDv4 request_key per search and per page. Verify all echoes against the current request and discard stale replies. Clear prior data on edits, loading, invalidation or scope loss. Keep data in memory only. No recordings, caches, provider calls, messaging, payroll changes, private notes, contacts, default salaries or internal IDs.

## Select and read

Search active employees in the current shop by literal code or name prefix. Preserve case, leading zeros and input exactly. No wildcard expansion. Query length is 2–64 Unicode code points, employee code 1–32, employee label 1–255 and document number 1–120. Reject surrounding whitespace and Unicode Cc, Cf, Zl and Zp characters. Render as plain text. Return up to five matches ordered by code then ID. Set more only when additional matches exist. Require explicit selection even for a single match.

Send exact party_code and party_id. Only a direct first page without search may send null. Bind selections and continuations to their employee ID, code and label. Resolve the active employee under lock and recheck after reporting. Reject reassigned codes or changed scope. Use one supported uppercase ISO currency and 1–366 inclusive Gregorian days ending by today's shop date. Verify UTC as_of and shop timezone. Keep period, currency and employee fixed when paging. Each page is a fresh read. Replace previous results and never combine pages.

Use the canonical payroll.statement order by ascending date. For page 1–10,000 skip five rows per preceding page and return up to five remaining rows from total 0–50,000. Reject empty later pages and overflow. Report separate nonnegative salary and advance outstanding as of period end, both zero for absent currency history. Never infer these from page rows or net them together. Salary entries show net salary recognized. No running balance or implied cash effect. Ordinary amounts are positive and reversals negative. Only salary entries and their reversals may be zero when fully offset. Use exact ASCII decimal strings with 1–14 integer digits and two fractional digits. Reject redundant leading zeros, negative zero and rounding.

Run `python3 -B tools/validate-assistant-staff-reports.py` from the repository root with the existing validator dependencies. The synthetic English and Arabic searches lead to explicit selections. The first two reads share an unchanged fixture across pages. The last read uses a direct code with no currency history. Offline checks do not exercise live permissions or persistence.
