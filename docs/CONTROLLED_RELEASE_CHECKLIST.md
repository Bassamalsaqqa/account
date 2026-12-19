# Controlled Release & Reopening Checklist

Operational procedure only — **not** evidence that a release, backup, restore, or reconciliation has occurred.

Run the clean-source qualification runner for the accepted commit; its PHPUnit inventory includes the offline recovery inspector harness. This is local evidence, not proof of a live restore.

## 1. Before Any Source or Asset Change

1. Obtain Owner authorization and exact accepted release identity (pin deployed SHA, replacement SHA, build digest, and rollback artifact externally). Stage replacement `public/build` privately.
2. Establish a coherent off-host recovery point (SQL + code/build + public media + private files + config + separate `APP_KEY`/`APP_PREVIOUS_KEYS` custody) with completeness manifest and ciphertext SHA-256. Local archives do not prove off-host recovery.
3. Using the **currently deployed code**, enter maintenance (`artisan down --render="errors.503" --retry=60`) or preserve existing maintenance/bypass ownership, and verify unauthenticated 503 response. Stop on failure.
4. Hold all writers including scheduled jobs, in-flight requests and bypass sessions before taking the baseline. Capture schema + full business-row fingerprints (not row counts alone), config, public/private file fingerprints, and `.htaccess` custody.
5. Check out the exact accepted revision and stage its matching `public/build` and generated `bootstrap/cache/release.json`. Supply `RELEASE_EXPECTED_CODE` to deployment; verify the cached version/SHA/asset digest and visible version. Refuse symlinked public roots.

## 2. Deployment Preparation (`bin/deploy.sh`)

Complete [mobile authority migration preflight](SETUP_AND_OPERATIONS_GUIDE.md#mobile-authority-migration-preflight) before any release DDL if pending, then run under Hostinger PHP 8.4:

```bash
PHP_BIN=/opt/alt/php84/usr/bin/php ./bin/deploy.sh
```

Defaults skip migrations and bootstraps; pass `--run-migrations`, `--run-purchasing-bootstrap`, `--run-documents-bootstrap`, or `--run-bootstrap` (`--skip-migrate` retained) only for reviewed scope. The script backs up and validates live `.htaccess` (requiring `application/manifest+json` and Alt-PHP 8.4 handler without overwriting), stages and atomically swaps `public/build`, and leaves **maintenance held**.

## 3. Verification While Maintenance Remains Held

- Match exact source/build identity, migration state, full business-row/schema fingerprints, and file/`.htaccess` checksums (`0755` dirs, `0644` files; restricted backups `0700`/`0600`; never `777`).
- Run all six read-only domain reconciliations across every company (`0 failed`, inspect findings):
  - `php artisan reconciliation:run --force` (or individual CLIs: `accounting:reconcile`, `inventory:reconcile`, `sales:reconcile`, `payables:reconcile`, `money:reconcile`, `phase7:reconcile`).
- Verify authenticated AR/EN dashboard, Settings, reports, Sales/Purchasing creation, API/feature flags, and fresh logs via authorized bypass (no live financial writes or billable AI calls).
- After warming caches, verify the effective environment is `production` and debug is off. With an authorized maintenance bypass, read the rendered Livewire script URL and runtime update URL (`data-update-uri`). Require GET and HEAD to return 200 for the script and 404 for both sibling files `livewire.min.js.map` and `livewire.csp.min.js.map`. POST a harmless component refresh to the update URL with the session, CSRF token and snapshot. Require 200 with a valid component snapshot and refreshed HTML.
- Verify live HTTPS delivery of Vite manifest CSS/JS and `/manifest.webmanifest` (`Content-Type: application/manifest+json`, served from public root, not `/build/`).
- **Additive schema rollback safety:** Retain forward purchase/sales-discount columns and data during code rollback. Null invoice/quotation precision snapshots preserve pre-feature currency rules (`3` decimals JOD/KWD/BHD/OMR, `2` others); never deploy qualification intermediates `c9c1ad7` or `74cd44ed`.

### Mobile V1 compatibility before reopening

- Android `19f04eb` and `257313f` omit the idempotency header on product PUT. Deployed `4430e39d` already returned 422 `MISSING_IDEMPOTENCY_KEY` for this path. For authorized **keyed** flat updates, the old server could apply changes. The candidate accepts matching display echoes as no-ops and returns 409 `CATALOG_CHANGED` for changed supported fields.
- Route edits to the web until a compatible client can refresh exact originals and submit a stable key per operation with either `catalog_edit` (unit ID and previous/value pairs for changed fields) or `sale_price_change` (unit ID, previous and price). On conflict refresh and review again. Never add a key to force a flat edit, infer originals from rounded values or bypass permissions.

## 4. Explicit Reopening Gate

On failure hold or restore maintenance and stop all writers. **The prior release has reopened. The old rollback window to `4430e39d` has expired.** For a future release, consider only its independently verified immediate predecessor, with explicit approval before reopening and proven unchanged economic history. Compare full pre-change fingerprints including purchase hashes, payments, catalog rows and command receipts. Only then restore matching code/build and release metadata against the retained database and repeat verification.

New paid purchase hashes bind the explicit cash account or automatic selection (null). The old code computes only the unbound hash and can reject a genuine retry. It also ignores `product_update` receipts and can reapply a flat write. If service has reopened, any write was accepted or the evidence is incomplete, keep writes held and roll forward a compatible fix. Preserve the accepted database, original keys, payloads and receipts. Verify replay on an isolated copy and repeat all six reconciliations and release checks. Never replace accepted history with an older database or reopen automatically.

Only after all gates pass and the Owner authorizes reopening, run

```bash
/opt/alt/php84/usr/bin/php artisan up
```

After reopening, repeat GET and HEAD publicly without bypass or cache-busting queries on both canonical map URLs. Require 404 for each. Previously cached 200 responses may persist until expiry. If applicable, obtain authorization to invalidate intermediary copies and retest the same URLs.

Then confirm public login, authorized AR/EN sessions, HTTPS assets, logs, and the approved effective feature flags. Check each gate independently. Preserve the approved effective settings, including AI. At the 18 December 2026 release, Mobile V1, merchant access, the V2 API and online sales and recovery were ON for authorized users. Offline sales and subscription enforcement remained OFF. See [Hostinger Deployment Guide](HOSTINGER_DEPLOYMENT_GUIDE.md), [Backup & Restore Runbook](PHASE_10_BACKUP_RESTORE_RUNBOOK.md), [Setup & Operations Guide](SETUP_AND_OPERATIONS_GUIDE.md), and [ADR-0005](adr/0005-purchasing-vendors-and-ap.md).
