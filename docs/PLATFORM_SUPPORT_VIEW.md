# Platform access, plans and support

A company Owner has no platform access by default. An explicit operator grant applies to an existing identity. Password login or confirmation binds the session to the real operator, credentials and current grant. A remembered login alone is insufficient. MFA remains optional. See [setup](SETUP_AND_OPERATIONS_GUIDE.md) for separate diagnostic grants.

## Manual plans

Only a platform operator with `subscription.manage` can record a plan, fee, currency, charge, renewal or receipt. Keep charges and receipts immutable and preserve the audit trail. Review the company before confirming. No gateway is involved.

Renewal is the first unpaid date in company-local time. [Defaults](../config/subscriptions.php) give reminders 14, 7 and 1 days ahead and seven calendar days of grace. An October 29 renewal with that grace becomes read-only November 5 only when both global and company enforcement are enabled. Leave both off. Administrative suspension is independent. Check [the timeline](../app/Application/Platform/SubscriptionTimeline.php) and [write admission](../app/Application/Platform/TenantWriteAccess.php) before changing access.

## Authority & Session Lifecycle

- **Entry:** Requires explicit `company.impersonate` platform grant (via `php artisan platform:operator`), fresh platform session proof, real admin's current password, and operational reason. Old `company.support` and tenant Owner roles confer zero access. MFA remains optional.
- **Actor isolation:** Persistent login/DB session/remember identity stays the real administrator; only request-local actor and `CompanyContext` become the company's active Owner, unconditionally cleared/restored in `finally`. No target credentials/membership change.
- **Expiry & revocation:** Sessions rotate on entry/exit and expire after `15` minutes. Every request rechecks grant/revision, credential proof, selected company, and active Owner membership; personal security/platform browsing remain real-admin actions. Banner displays both actors, company, and deadline with CSRF exit (deny-only cache + append-only audit).

## Canonical Writes & Trusted-Host Import

- `TenantWriteAccess` binds both effective Owner and locked real-admin DB session, rechecking delegation at admission and immediately before root PDO commit (preserving company-first lock order; expiry/revocation/audit failure rolls back atomically).
- Business `created_by`/`posted_by` track effective actor; immutable `AuditService` events, stock movements, and posting batches separately log the real administrator without credentials/session IDs.
- `inventory:opening-import --as-owner` requires trusted shell custody, `company.impersonate`, exact source/plan hashes, and interactive confirmation (see [Controlled Opening Inventory Import](CONTROLLED_OPENING_INVENTORY_IMPORT.md)).
