# Android bootstrap correction and core activation qualification — 2026-11-29

This is a local qualification and proposed cutover plan, not permission to change
production. No flags, account credentials, MFA, device bindings, or production
financial data were changed. No deployment, push, merge, signing, or CI launch.

## Independently reviewable correction

Baseline: `f64d5c988145c1f1ae91190c7fdb9f34d56ff96f`.
Correction: `f4cde0b97376f8d01f0368b4c1b81d4bc2946d00`.

The native bootstrap parser requires authoritative base-currency precision when
requesting `include=currency_minor_units`. The baseline returns 200 without that
field. The new regression failed before the fix (1 test, 2 assertions); after the
fix bootstrap passes 15 tests / 82 assertions, including default response shape,
synthetic precision 3 for ILS, boundaries 0/6, requested invalid precision 7,
non-opt-in compatibility with invalid precision, exact include token handling,
merchant OFF, tenant binding, and revoked permission.

The correction reads the active Currency row inside `CatalogSnapshot`'s existing
consistent read and validates raw precision before integer serialization. Existing
company currency eligibility and bootstrap authorization remain mandatory. No
migration or economic payload/digest changes. Only the live V1 optional response
schema/OpenAPI/manifest change; Revision 3 copies remain unchanged.

## Actual Android path and minimum gates

`ProductionTraderRepository.recordSaleLocked` builds `OnlineSaleIntent` for
`full`, `partial`, and `unpaid`, captures the encrypted outbox entry before
network submission, then uses `HttpSaleSyncGateway`:

- Submit: `POST /api/mobile/v2/companies/{companyId}/sales/online-cash`.
- Recover: `GET /api/mobile/v2/companies/{companyId}/offline-events/{clientEventId}/status`.

V1 `sales/invoices/{id}/execute` deliberately returns 410
`DURABLE_EVENT_REQUIRED`; it is not the current Android finalization path.
The status path's historical name does not make online recovery offline capture.

| Effective configuration | Bootstrap fix only | Full supported online core |
| --- | --- | --- |
| `MOBILE_API_ENABLED` | preserve true | true |
| `MOBILE_MERCHANT_API_ENABLED` | preserve false | true |
| `MOBILE_V2_API_ENABLED` | preserve false | true |
| `MOBILE_V2_CASH_SLICE_ENABLED` | preserve false | true |
| `MOBILE_V2_OFFLINE_SALES_ENABLED` | preserve false | false |
| Per-company offline policy | preserve disabled | disabled |
| Subscription enforcement | preserve OFF | OFF |
| Public registration | preserve OFF | OFF |
| Existing AI feature flags | preserve current values | preserve current values |

Merchant ON alone enables home and merchant reads, but sales still cannot commit
or recover with V2/cash OFF. These switches are global, not an owner-only pilot
allowlist: existing authorized members of other companies gain the same route
availability. Existing per-request permissions and company isolation remain in
force. Explicit approval must cover this real scope; do not advertise owner-only
isolation that the current flags do not provide.

Repository auto-refresh reads products, customers, suppliers, purchases, expenses,
expense categories, invoice history, home, shift summary, and treasury. Bootstrap,
product/customer lookup, and business settings retain their existing independent
V1 boundary. Merchant gating covers the other shell routes, sessions, party and
catalog mutation, payments, purchasing/receipts/returns, inventory adjustments,
expenses, and reporting. Enabling merchant is broader than read-only home access.

### Critical route inventory

Paths below are relative to `/api/mobile/v1/companies/{companyId}` unless noted.
Every company endpoint retains bearer/company/permission checks.

| Surface | Method and path | Additional gate |
| --- | --- | --- |
| Login | `POST /api/mobile/v1/auth/challenge`, `/auth/login` | V1 master |
| Bootstrap | `GET /bootstrap?include=currency_minor_units` | V1 master, invoice create |
| Catalog and customers | `GET /products`, `/customers` | V1 master, scoped read permissions |
| Business configuration | `GET /settings/business` | V1 master |
| Home | `GET /home` | merchant |
| Supplier and purchase lists | `GET /suppliers`, `/purchases` | merchant |
| Invoice history/detail | `GET /sales/invoices`, `/sales/invoices/{id}` | merchant |
| Expenses and categories | `GET /expenses`, `/expenses/categories` | merchant |
| Reports | `GET /reports/shift-summary`, `/reports/treasury` | merchant |
| Settlement targets | `GET /customers/{id}/settlement-targets`, `/suppliers/{id}/settlement-targets` | merchant |
| V1 durable command recovery | `GET /receipts/{idempotencyKey}/status` | merchant |
| Current session | `GET /api/mobile/v1/session` | merchant |
| Online sale submit | `POST /api/mobile/v2/companies/{companyId}/sales/online-cash` | merchant + V2 + cash slice |
| Online sale recovery | `GET /api/mobile/v2/companies/{companyId}/offline-events/{eventId}/status` | merchant + V2 + cash slice |

Root's supplied immutable release context is signed Android code 9 APK SHA-256
`c912783fb598d6362965d1e9e007f9f3602784dcf82e5d19206d8868fda1ef77`,
with the `account.palsync.net` origin. This work did not rebuild or sign that APK.
The compiled baseline parser witness comes from Android source
`306558ea805fee419618cb04927faed394f9fee1`; its classes hash is retained privately.

The same compiled Android bootstrap parser used in the baseline probe accepted
both the unchanged golden response with legacy parsing (`include=false`) and the
extended golden response with precision 3 and opted parsing (`include=true`).
The opted parser rejected the missing-field golden response at its baseline
line 478. These are synthetic cross-contract witnesses, not a live HTTPS retest
or a signed APK/device launch. Root owns APK hash/source provenance and final
post-release HTTPS verification.

## Canonical authority and qualification boundary

`AppServiceProvider` binds the production
`NativeOnlineCashFinancialExecutionAdapter`; its four flags guard execution,
replay and lookup. No testing adapter is needed. Unpaid requires invoice
create/post permissions; partial/full additionally require receipt create and
allocate. Replay/status require current invoice view and (for paid sales) receipt
view. Actor/device/tenant and revocation checks are retained.

`MobileEventReceiptManager` admits the original event and exact economic intent
under locks, issues a bounded capability, and validates canonical completion.
`ExecuteImmediateOnlineCashSaleAction` requires a root transaction and the
capability; canonical draft/post/payment actions commit with inventory,
numbering, allocations and the durable receipt. Native V1 payments and other
writes use `NativeCommandReceiptManager`, economic payload hashes, fresh locked
admission, and canonical domain actions. The qualification suites include partial
commit attacks, injected rollback, replay/conflict, concurrency, permission and
scope revocation, immutable snapshots, and six-domain reconciliations.

Passing local qualification does not certify every application feature or replace
live environment cutover checks. Historical read-release notes contain holds;
this report supersedes only the runtime cases actually executed here. No claim
of physical-device or emulator validation is made.

## Proposed cutover, after independent review and explicit approval

Use [Controlled Release Checklist](../CONTROLLED_RELEASE_CHECKLIST.md) and
[Hostinger Deployment Guide](../HOSTINGER_DEPLOYMENT_GUIDE.md). Do not improvise
public roots, overlay chunks, or run destructive migration commands.

1. Pin accepted source SHA, build digest and rollback artifacts. Preserve a coherent,
   verified off-host recovery point including key history. Record existing flags,
   migration state and pending durable events without exporting credentials or PII.
2. Enter maintenance with deployed code; verify 503 and capture complete schema,
   business-row and file fingerprints. Preserve current subdomain/document root.
3. Stage the accepted source with matching complete build and release identity.
   This correction has no migrations. Compare actual pending migrations before
   authorizing any other DDL; apply the authority-trigger preflight if required.
4. Bootstrap-only release can preserve all current flags. Full online core needs
   the four true flags above, separately approved. Keep offline, per-company
   offline policy and subscriptions OFF. Do not alter MFA, roles, passwords or
   device ownership to make testing pass.
5. Under maintenance run the reviewed deployment script with the accepted SHA.
   It rebuilds config cache before route cache. Cash routes are conditionally
   registered, so a cached old route table must not survive a flag change.
   Verify the submit/status routes are present and offline intake/lease routes
   remain absent. Verify actual effective cached values and production adapter.
6. Verify release identity, fingerprints, permissions and six reconciliations for
   every company. With authorized owner auth, verify exact native login and
   requested bootstrap parsing over HTTPS and actual shell reads; compare
   default bootstrap shape. Do not record raw bodies, credentials, nonce or tokens.
   Revoke any temporary probe token. Preserve no-store responses.
7. Local disposable tests prove economic writes. Live financial smoke writes
   require separate explicit authorization; never create fictional transactions
   to qualify production. Hold maintenance on failures or unexplained changes.
8. Reopen only through the approved explicit owner gate. Preserve original
   client_event_id and original outbox payload on retry. If containment is needed,
   disabling the cash/merchant gates also blocks replay/status: retain pending
   encrypted entries, classify outcomes from durable receipts, and recover using
   the original events after the approved service restoration. Never clear the
   outbox or invent a new event ID to work around an unknown outcome.

### Flag-specific containment and rollback

Record prior values privately before editing environment configuration. To restore
the current containment after an approved online-core pilot, restore merchant,
V2 master and cash slice to false together, retain V1 master true, keep offline
and subscriptions false, and rebuild config then routes under maintenance using
the reviewed procedure. Verify legacy challenge/login/bootstrap and lookups still
work, merchant routes return `MOBILE_MERCHANT_DISABLED`, and V2 returns its master
boundary 404. Previously submitted durable events remain stored; disabled gates
prevent lookup/replay until a controlled restoration. Do not interpret a 403/404
as proof an earlier submission did not commit.

For source rollback use the pinned known-good code/build/release identity and
retained forward schema. Never restore pre-pilot SQL over real business activity,
never roll back business history, and never drop event receipts. The bootstrap
correction adds no schema and is backward compatible; rolling it back makes the
old signed client's requested metadata unavailable again. Therefore restoring
flags for containment can retain the corrected bootstrap source.

## Executed evidence

Private logs live outside the repository with restricted permissions. Exact
regression totals and remaining objections are recorded after completion below.

- Bootstrap baseline: expected failure, 1 test / 2 assertions, schema cleaned.
- Final bootstrap: PASS, 15 tests / 82 assertions, schema cleaned.
- Contract validator normal and `python3 -O`: PASS, 219 checks each; manifest exact.
- Full PHPStan: PASS, no errors. Full Pint: PASS.
- `composer audit --locked --no-interaction`: no security advisories.
- Frontend build not required: no frontend/runtime asset edits in this correction.
- Minimal online core configuration with persisted disabled company policy: PASS,
  3 tests / 417 assertions; full, partial,
  unpaid each commit/replay/status/containment/recovery and six reconciliations;
  offline global/per-company policy disabled, production adapter. Owned schemas cleaned.
- Initial new-test attempt: 3 failures / 372 assertions, because Laravel `getJson`
  sent a body on status GET (strict V2 correctly refused 400). Corrected the test
  to match Android's bodyless GET; no production code change. Failed log retained.
- Route-cache/bootstrap proof: PASS, 4 tests / 32 assertions; isolated temporary
  cache paths and no database queries (not MariaDB economic evidence).
- Compiled Android parser synthetic fixtures: legacy without precision and opted
  with authoritative precision both accepted; opted missing precision rejected.
- Initial broad MariaDB run: 409 tests / 5529 assertions, 52 errors after the shared
  MariaDB server performed a normal shutdown. There were no assertion failures;
  357 cases completed without errors, but this is not a passing whole-suite run.
  Saved server log confirms normal shutdown, not a diagnosed code regression.
- Root restored the same server. Under explicit two-schema authorization, cleaned
  only the logged random-name primary and active fixture orphan. The runner's
  failed DROP finally block had already removed its temporary crypto-proof files;
  cleanup used preserved runtime ownership evidence and exact allowed schema names.
  Both drops and absence were verified; no other schema or server lifecycle changes.
- Affected-case rerun: PASS, 53 tests / 6924 assertions, owned schema cleaned.
  Only the 39 affected V2 methods ran (52 errored datasets plus one previously
  passed dataset sharing the first method). No unrelated passed suites repeated.
  All 409 unique cases in the original broad inventory are now covered by
  successful cases across the interrupted run and targeted recovery. This is
  not reported as a single uninterrupted green 409-test run.

The broad inventory comprised AuthChallenge, AuthLogin (including MFA),
AuthAdmissionRetry, AuthLogoutAndRevoke, SessionSecurityAndRevalidation,
SecurityCorrections, MobileCompanyBinding, MobileMerchantReleaseGate,
MerchantReadHttp, MerchantReportHttp, all `tests/Feature/Mobile/V1`,
`V2/OnlineCashSaleQualificationTest`, and `tests/Unit/Mobile/Contract`.
The saved failure-method list selects the recovery rerun; the failed log remains
unchanged. Standard execution uses the disposable runner and explicit loopback
connection settings in the Setup & Operations Guide.

## Bounded readiness verdict

Local source/contract GO for the bootstrap correction. Local qualification GO for
the existing online core paths with V1 master + merchant + V2 master + cash slice
ON and offline capture/per-company offline/subscription/registration OFF. No
additional financial production-code correction or changed semantics was needed.
The new explicit configuration test proves full, partial and unpaid commits,
exact replay, durable status, containment/restoration, no duplication, and six
reconciliations with a persisted disabled company offline policy.

The concrete remaining release work belongs to the release operator: review the
qualification follow-up, pin the final combined source/build, verify the fresh
complete off-host recovery point, live migration state/fingerprints/effective
cached flags and conditional routes, and execute owner HTTPS login/bootstrap
strict parsing plus shell read checks after the accepted release. Global route
availability must be part of the accepted activation scope; there is no owner-only
feature allowlist. Physical-device/emulator validation remains unavailable.
Do not claim deployment, live finalization, a live restore, or physical-device
success from these local results. The shared-test-server shutdown's caller remains
unknown; its failure evidence is retained and all affected cases have been rerun.

