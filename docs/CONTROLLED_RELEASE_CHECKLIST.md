# Controlled Release & Reopening Checklist

Record the approved source, build, restoration and checks in the private release receipt.

Run the clean-source qualification runner for the accepted commit; its PHPUnit inventory includes the offline recovery inspector harness. This is local evidence, not proof of a live restore.

### Assistant b1.8

This candidate includes the b1.7 design changes. Qualify its own clean source, production dependencies, build and release metadata. Verify the actual serving predecessor and retain the matching recovery set privately. Do not assume that the separate b1.7 candidate has shipped.

- Review the [Assistant schema inventory](../app/Support/Assistant/AssistantSchema.php). The three October 11 migrations establish request history and AI governance. The twelve December 29–31 migrations add 21 tables, including statement consents, reviews, simulations and customer aliases. Both December 31 migrations are mandatory even when the features are disabled.
- Preserve existing request history and the widened encrypted receipt column for multi-line drafts. Never shrink that column if any evidence exceeds 65,535 bytes. Draft edits also require a source fingerprint and a unique, nullable foreign key to the earlier operation. Keep both columns while any review, cancellation or committed document depends on them. Ordinary mobile sale deduplication, legacy AI availability and scheduled cleanup use this schema even when rollout is off. Obtain explicit migration authorization for an upgrade. With writers stopped, verify the migration list and use `--run-migrations` only for the approved set. Require `php artisan assistant:check-schema` to pass before asset promotion and reopening. It verifies each migration file and ledger entry, required tables and columns, types, nullability, declared defaults, full-length ordered indexes, uniqueness, foreign keys, the platform row and evidence of prior activation.
- On failure keep maintenance active and writers stopped. Compare the reported object with the approved migration, `php artisan migrate:status` and the actual table definition. MariaDB may have committed only part of a migration. Preserve the backup and migration ledger, investigate duplicate or orphaned rows before restoring constraints, and obtain approval for forward repair. Never mark a migration complete by hand. Rerun the preflight after repair and on the isolated restore before reopening.
- Keep `ASSISTANT_PLATFORM_ENABLED`, `ASSISTANT_CATALOGUE_PRICES_ENABLED`, `ASSISTANT_PROFILES_ENABLED`, `ASSISTANT_ALIASES_ENABLED`, `ASSISTANT_STATEMENTS_ENABLED`, `ASSISTANT_STAFF_REPORTS_ENABLED`, `ASSISTANT_WORKFLOWS_ENABLED`, `ASSISTANT_RECORDS_ENABLED`, `ASSISTANT_UPDATES_ENABLED`, `ASSISTANT_DRAFTS_ENABLED`, `ASSISTANT_CATALOG_ENABLED`, `ASSISTANT_DIRECTORIES_ENABLED`, `ASSISTANT_STAFF_ENABLED`, `ASSISTANT_PAYROLL_ENABLED`, `ASSISTANT_PAYROLL_REVERSALS_ENABLED`, `ASSISTANT_QUOTES_ENABLED`, `ASSISTANT_PURCHASES_ENABLED`, `ASSISTANT_INVENTORY_ENABLED`, `ASSISTANT_STOCK_OPENINGS_ENABLED`, `ASSISTANT_CORRECTIONS_ENABLED`, `ASSISTANT_OPENINGS_ENABLED`, `ASSISTANT_RETURNS_ENABLED`, `ASSISTANT_PURCHASE_RETURNS_ENABLED`, `ASSISTANT_POSTING_ENABLED`, `ASSISTANT_RECEIVING_ENABLED` and `ASSISTANT_AMENDMENTS_ENABLED` false, `ASSISTANT_PLATFORM_SOURCE` unset, synthetic media and messaging disabled, and new funding, entitlements, providers and alerts inactive. Preserve existing merchant policy and all prior holds. Preparing funding, routes or a shop must leave legacy service unchanged. Explicit activation records a durable cutover. Turning off an activated service cannot restore unmetered legacy access.
- Compare the full build inventory and SHA-256 digests against the qualified artifact, including both Assistant entry points. Keep the original build metadata. The release checker verifies each manifest asset and rejects missing, changed, extra or linked files and source maps. Verify the live script, both source-map denials and a real Livewire refresh using the controls below.
- Check customer and vendor balance answers with only the relevant directory available. The server returns `X-Assistant-Balance-Role` (`customer` or `vendor`) with the authorized `record.balance` answer, including after a reviewed audio retry. Preserve this header through the HTTP stack. Verify the record ID and current permission for that role. A zero balance does not identify the role. Choices and refusals must omit the header.
- On an isolated pair, repeat the ordinary sale and offline regression checks, a corrected three-line sale, a lost response followed by login, a stopped company, an exhausted budget and all six reconciliations. Preserve the original sealed decisions, delivery records and charges. A provider timeout cannot authorize a refund or a repeat post.

For b1.8, consider only a verified compatible immediate predecessor under maintenance with no intervening writes and explicit authorization. Retain forward schema, activation evidence, encryption key custody, operations, media protections and all unsettled reservations. Preserve statement consent, withdrawal, review and simulation evidence together with the referenced public shares. Retain customer aliases and memory revisions so users can still remove shortcuts. Disable the features without dropping populated tables or replaying deliveries. Never run the disposable rollback rehearsal on a serving installation. After reopening, accepted writes or uncertain evidence, hold writers and recover forward.

### Ink & Jade b1.7

Verify the serving b1.6 installation against the private release record and `6a5656ecc33d4a7855edc20b84f5c6808099fd7d`. Retain its matching dependencies, metadata and both builds. The standalone redesign changes the Livewire dependency. Install the reviewed production lockfile in the isolated build, verify the complete vendor and asset inventories, and check their file hashes again after staging. Leave migrations, bootstraps and existing feature settings unchanged. Requalify any later release with schema changes separately.

Check both languages and the operator console. In a disposable environment, confirm a discounted three-line sale and purchase, recover a dropped response and reconcile the recorded amounts and inventory. Apply a different currency in a report, download the CSV and compare it with the visible rows, then clear the filter and repeat. Test stale and invalid report triage submissions. Keep these write tests off the live company.

## 1. Before Any Source or Asset Change

For the b1.5 cutover, check any reported product creation with a lost reply against the catalog first. Android code 20 used a new key per attempt and b1.5 stored no create receipt. Search by name, unit and barcode before entering a missing product. Preserve possible duplicates for owner review.

1. Obtain Owner authorization and exact accepted release identity (pin deployed SHA, replacement SHA, build digest, and rollback artifact externally). Stage replacement `public/build` privately.
2. Establish a coherent off-host recovery point (SQL + code/build + public media + private files + config + separate `APP_KEY`/`APP_PREVIOUS_KEYS` custody) with completeness manifest and ciphertext SHA-256. Local archives do not prove off-host recovery.
3. Using the **currently deployed code**, enter maintenance (`artisan down --render="errors.503" --retry=60`) or preserve existing maintenance/bypass ownership, and verify unauthenticated 503 response. Stop on failure.
4. Hold all writers including scheduled jobs, in-flight requests and bypass sessions before taking the baseline. Capture schema + full business-row fingerprints (not row counts alone), config, public/private file fingerprints, and `.htaccess` custody.
5. Check out the exact accepted revision and stage its matching `public/build` and generated `bootstrap/cache/release.json`. Supply `RELEASE_EXPECTED_CODE` to deployment; verify the cached version/SHA/asset digest and visible version. Refuse symlinked public roots.

## 2. Deployment Preparation (`bin/deploy.sh`)

Follow the [Hostinger update sequence](HOSTINGER_DEPLOYMENT_GUIDE.md#update) for the qualified build, identity and exact source check. Keep maintenance held. Complete the [mobile authority preflight](SETUP_AND_OPERATIONS_GUIDE.md#mobile-authority-migration-preflight) before any approved DDL.

Defaults skip migrations and bootstraps; pass `--run-migrations`, `--run-purchasing-bootstrap`, `--run-documents-bootstrap`, or `--run-bootstrap` (`--skip-migrate` retained) only for reviewed scope. The script backs up and validates live `.htaccess` (requiring `application/manifest+json` and Alt-PHP 8.4 handler without overwriting), stages and atomically swaps `public/build`, and leaves **maintenance held**.

## 3. Verification While Maintenance Remains Held

- Match exact source/build identity, migration state, full business-row/schema fingerprints, and file/`.htaccess` checksums (`0755` dirs, `0644` files; restricted backups `0700`/`0600`; never `777`).
- Run all six read-only domain reconciliations across every company (`0 failed`, inspect findings):
  - Run `php artisan reconciliation:run --force`. For individual commands, follow the [command guide](RECONCILIATION_OPERATIONAL_GUIDE.md), including `inventory:reconcile --all` for all companies.
- Verify authenticated AR/EN dashboard, Settings, reports, Sales/Purchasing creation, API/feature flags, and fresh logs via authorized bypass (no live financial writes or billable AI calls).
- After warming caches, verify the effective environment is `production` and debug is off. With an authorized maintenance bypass, read the rendered Livewire script URL and runtime update URL (`data-update-uri`). Require GET and HEAD to return 200 for the script and 404 for both sibling files `livewire.min.js.map` and `livewire.csp.min.js.map`. POST a harmless component refresh to the update URL with the session, CSRF token and snapshot. Require 200 with a valid component snapshot and refreshed HTML.
- Verify live HTTPS delivery of Vite manifest CSS/JS and `/manifest.webmanifest` (`Content-Type: application/manifest+json`, served from public root, not `/build/`).
- **Additive schema rollback safety:** Retain forward purchase/sales-discount columns and data during code rollback. Null invoice/quotation precision snapshots preserve pre-feature currency rules (`3` decimals JOD/KWD/BHD/OMR, `2` others); never deploy qualification intermediates `c9c1ad7` or `74cd44ed`.

### Mobile V1 compatibility before reopening

- Verify current product edits with a stable key and exact originals. Use `catalog_edit` with unit and previous/value pairs, or `sale_price_change` with unit, previous price and replacement. A conflict requires a fresh read and review. Product creation uses its own key and the selected bootstrap unit.
- Older Android clients `19f04eb` and `257313f` omit the PUT key and receive 422. Route these users to web editing. A flat display echo is a no-op. A changed legacy payload receives 409. Never infer originals from rounded amounts or add a key to bypass review.

## 4. Explicit Reopening Gate

For b1.7, only the verified b1.6 predecessor is a rollback candidate while maintenance is held and no intervening writes have occurred. Confirm the entire business history and file fingerprints before changing code. Restore the matching dependencies and build with the source and metadata. Recheck the held deployment before reopening. Once service has reopened or writes are possible, preserve accepted history and roll forward.

On failure hold or restore maintenance and stop all writers. **The prior release has reopened. The old rollback window to `4430e39d` has expired.** For a future release, consider only its independently verified immediate predecessor, with explicit approval before reopening and proven unchanged economic history. Compare full pre-change fingerprints including purchase hashes, payments, catalog rows and command receipts. Only then restore matching code/build and release metadata against the retained database and repeat verification.

For b1.6 the only rollback candidate is the verified b1.5 build. It cannot replay new product creates or distinguish every new expense date intent. Earlier builds also lack purchase cash-account binding and product update receipts. If service has reopened, any write was accepted or the evidence is incomplete, keep writes held and roll forward a compatible fix. Preserve the accepted database, original keys, payloads and receipts. Verify replay on an isolated copy and repeat all six reconciliations and release checks. Never replace accepted history with an older database or reopen automatically.

Only after all gates pass and the Owner authorizes reopening, run

```bash
/opt/alt/php84/usr/bin/php artisan up
```

After reopening, repeat GET and HEAD publicly without bypass or cache-busting queries on both canonical map URLs. Require 404 for each. Previously cached 200 responses may persist until expiry. If applicable, obtain authorization to invalidate intermediary copies and retest the same URLs.

Then confirm public login, authorized AR/EN sessions, HTTPS assets, logs, and the approved effective feature flags. Check each gate independently. Preserve the approved effective settings, including AI. At the 18 December 2026 release, Mobile V1, merchant access, the V2 API and online sales and recovery were ON for authorized users. Offline sales and subscription enforcement remained OFF. See [Hostinger Deployment Guide](HOSTINGER_DEPLOYMENT_GUIDE.md), [Backup & Restore Runbook](PHASE_10_BACKUP_RESTORE_RUNBOOK.md), [Setup & Operations Guide](SETUP_AND_OPERATIONS_GUIDE.md), and [ADR-0005](adr/0005-purchasing-vendors-and-ap.md).
