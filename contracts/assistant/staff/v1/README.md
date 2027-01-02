# Reviewed employee identity changes v1

This optional profile uses [Assistant v1](../../v1/README.md) authentication, private responses, errors, server time and canonical JSON. POST JSON to `/api/assistant/v1/staff/{verb}` on web or `/api/mobile/assistant/v1/companies/{companyId}/staff/{verb}` on native. Every message carries integer `protocol_version` and `staff_version` equal to 1. Reject other companion discriminators and unknown fields at every level. Salary, currency, notes, payroll and accounting effects are outside this profile.

## Access

Recheck the authenticated actor, active shop, channel, binding and current permissions on every request. Deny support-view sessions and all channels except web and native.

- `capabilities`, `prepare`, `revise` and `confirm` require active service policy, `employees.view`, `employees.manage` and `ai.assistant.use`. The server switch `assistant_platform.staff_enabled` defaults to off and must be strictly true. Offer only discovered actions the client supports. Missing routes, failed discovery and empty lists grant nothing.
- `status` and `cancel` remain available with current `employees.view` and the ordinary recovery checks even when stopped or disabled. Cancellation can only retire the exact pending approval.

## Forms and reviews

Use exact UTF-8 strings. For employee fields, reject empty strings, surrounding whitespace, Unicode control and format characters (including bidi controls), line separators and paragraph separators. Preserve leading zeroes. Limits in Unicode code points are 32 for code, 255 for name, 64 for phone and 255 for job title. Hire dates must be real Gregorian dates in ASCII YYYY-MM-DD format, years 1000 through 9999.

- `employee.create` requires all five keys `{code, name, phone, job_title, hire_date}`. Use null for absent phone, job title or hire date.
- `employee.edit` requires `{code, changes}`. Resolve the exact code in the active shop. Supply a nonempty subset of `name`, `phone`, `job_title` and `hire_date`. Every supplied value must differ from the current snapshot. Omission preserves the value. Explicit null clears only a nullable field.

Prepare a complete proposal. Revise replaces it for the same action and target using the exact operation_ref, review_ref and revision. Keep the original before snapshot. Replaying a revision restores the same successor and expiry. A new revision invalidates the earlier approval.

Review terms are `{form, code, before, after}` in that order. Echo the exact form and code. Before is null for creation or `{id, name, phone, job_title, hire_date}` for edits with a public ULID. After is `{name, phone, job_title, hire_date}` from the create form or the before snapshot with changes applied. Show the server terms, actor, shop and effects before deliberate human approval.

## Confirmation and recovery

Follow [records v1](../../records/v1/README.md) identity, expiry, time, confirmation and recovery rules in a separate staff namespace. Hash canonical `{action, terms}` for review_digest and the full confirmation except payload_digest for payload_digest. The target digest covers `{id: terms.before?.id ?? null, number: terms.code}`. Use distinct UUIDv4 identities. Confirm only the latest unchanged unexpired review with its transient action_ref. Commit the save, immutable evidence and approval consumption atomically.

Verify the receipt against all review, shop and event identifiers, action and digests. The saved record is `{id, number}` with the exact code as number and the original id on edits. For create, verify the assigned ULID and compare the target using null for id. The separate `X-Assistant-Record-Status` header reports active, changed or inactive. Missing or unsupported values are unverified.

Before dispatch persist only encrypted actor-, shop- and channel-bound attempt metadata including staff_version, server time and target digest. Never persist approvals, forms or employee details. Never retry automatically. Use original event evidence and a fresh lookup_id for status. Preserve unknown, in_progress, rejected and unrecognized outcomes for lookup. After known_absent cancel the exact parent before a new review. Only verified cancellation or a matching saved receipt resolves recovery. A saved receipt wins a cancellation race.

[Examples](examples.json) show independent English and Arabic scenarios, including explicit clears and alternative recovery outcomes. [Negative fixtures](invalid.json) identify the corresponding zero-based scenario. Earlier confirmations are validly hashed for revision 1 and must fail after revision 2.
