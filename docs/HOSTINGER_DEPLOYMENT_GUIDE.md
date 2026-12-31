# Hostinger Production Deployment Guide

Use the [release index](../README.md#current-status) and the latest private operator receipt. Match the serving source, release metadata and both manifests before staging. Record the replacement pins after verification. The b1.4 deployment at `f458c3e16516d1bec2f69267642e177001d37fda` on 19 December 2026 is historical.

- **Target Account / Subdomain:** `u556956644` / `account.palsync.net` (parent `palsync.net`, Hostinger Shared/Cloud Hosting, lifetime SSL + HTTPS redirect active).
- **Authoritative Release Gates:** Complete [Controlled Release Checklist](CONTROLLED_RELEASE_CHECKLIST.md) before any live change and before bringing the site out of maintenance.

## 1. Filesystem Layout & Public Root Rule

Keep the Laravel root **outside** `public_html`. `bin/deploy.sh` requires `PUBLIC_DIR` to be a separate, real (non-symlinked) directory and refuses symlinked public roots.

```text
/home/u556956644/domains/palsync.net/
├── accounting/                 # Private Laravel root (never web-accessible; holds .env, storage, vendor)
│   └── public/build/           # Staged Vite assets + manifest.json (0755 dirs, 0644 files, zero .map)
└── public_html/account/        # Public docroot (index.php, .htaccess, manifest.webmanifest, sw.js, icons/, build/)
```

`public/index.php` resolves `../../accounting` automatically (or `LARAVEL_APP_PATH`) and calls `$app->usePublicPath(__DIR__)`. Keep `.git`, `node_modules`, `tests`, `docs`, dumps, `.env`, and staging archives out of `public_html/account`.

## 2. Clean Server Initial Setup

1. **PHP 8.4:** Select PHP 8.4 for `account.palsync.net` in hPanel (or isolate via `SetHandler application/x-httpd-alt-php84` in `public_html/account/.htaccess` while preserving sibling PHP 8.3 subdomains). Use `/opt/alt/php84/usr/bin/php` for all SSH CLI commands (`php -v` in SSH may point to an older version).
2. **MySQL Database:** Create DB + user in hPanel → Databases → Management. Connect from PHP via `127.0.0.1:3306` (never `srv*.hstgr.io`).
3. **Clone & Install Dependencies:**
   ```bash
   cd /home/u556956644/domains/palsync.net
   git clone https://github.com/Bassamalsaqqa/account.git accounting
   cd accounting
   /opt/alt/php84/usr/bin/php $(which composer) install --no-dev --prefer-dist --optimize-autoloader --no-interaction
   ```
4. **Configure `.env` & App Key:**
   ```bash
   cp .env.production.example .env
   # Set exact DB_DATABASE, DB_USERNAME, DB_PASSWORD, SMTP settings, REGISTRATION_ENABLED=false
   /opt/alt/php84/usr/bin/php artisan key:generate
   ```
5. **Migrations:** Complete [mobile authority migration preflight](SETUP_AND_OPERATIONS_GUIDE.md#mobile-authority-migration-preflight) if pending, then run `/opt/alt/php84/usr/bin/php artisan migrate --force`.
6. Prepare the [verified source, build and identity](#update) before deploying.
7. **Bootstrap User & Deploy:**
   ```bash
   /opt/alt/php84/usr/bin/php artisan app:create-user --name="<Full Name>" --email="<email>" --locale=ar
   ```
   Deploy with the [update command](#update).
   `bin/deploy.sh` leaves **maintenance mode held**. Only reopen after passing [Controlled Release Checklist](CONTROLLED_RELEASE_CHECKLIST.md) and explicit Owner authorization: `/opt/alt/php84/usr/bin/php artisan up`.
8. **Cron (`* * * * *` in hPanel):**
   ```bash
   /opt/alt/php84/usr/bin/php /home/u556956644/domains/palsync.net/accounting/artisan schedule:run >> /dev/null 2>&1
   ```

## 3. Standard Update & Safe Rollback

### Update

For the b1.8 Assistant candidate, complete the [mandatory schema and release checks](CONTROLLED_RELEASE_CHECKLIST.md#assistant-b18) even with rollout disabled. Check the exact pending migration list before authorizing DDL. The default command below skips migrations and will stop in maintenance if required schema is absent. A missing sharing or alias structure also blocks reopening. For an interrupted upgrade or restore, follow the same checklist and rerun `php artisan assistant:check-schema` before promotion. Keep the qualified metadata generated with the complete build. The b1.8 checker compares the private and staged asset trees against that same digest before switching directories.

1. Follow the [maintenance, backup and fingerprint checklist](CONTROLLED_RELEASE_CHECKLIST.md) and [restore rehearsal](PHASE_10_BACKUP_RESTORE_RUNBOOK.md). Record the MariaDB version, isolation level and capture time. Keep key custody separate. Complete the [mobile authority preflight](SETUP_AND_OPERATIONS_GUIDE.md#mobile-authority-migration-preflight) before any approved DDL.
2. Set `RELEASE_EXPECTED_CODE` to the approved full commit ID in both environments. Build on a clean local checkout of that commit.

```bash
test -n "$RELEASE_EXPECTED_CODE" &&
test "$(git rev-parse HEAD)" = "$RELEASE_EXPECTED_CODE" &&
test -z "$(git status --porcelain)" &&
npm run build &&
php bin/release-identity.php --write --expected-code="$RELEASE_EXPECTED_CODE"
```

3. With writers stopped, check out the exact accepted commit on the server. Stage the matching private `bootstrap/cache/release.json` and complete `public/build`. Replace the build directory as a unit. Reject source maps, leftover chunks or mismatched identity. An unstamped development build displays “Build unverified”.
4. Run from the existing application root with the same approved ID. The script verifies source, version and assets before mutation. Leave maintenance held through the [reopening checks](CONTROLLED_RELEASE_CHECKLIST.md#4-explicit-reopening-gate).

```bash
cd /home/u556956644/domains/palsync.net/accounting &&
test -n "$RELEASE_EXPECTED_CODE" &&
test "$(git rev-parse HEAD)" = "$RELEASE_EXPECTED_CODE" &&
RELEASE_EXPECTED_CODE="$RELEASE_EXPECTED_CODE" PHP_BIN=/opt/alt/php84/usr/bin/php ./bin/deploy.sh
```

Use the verified predecessor's own build and matching identity for rollback. Never reuse another release's identity.

Defaults skip migrations and bootstraps; pass `--run-migrations`, `--run-purchasing-bootstrap`, `--run-documents-bootstrap`, or `--run-bootstrap` only for explicitly reviewed releases. `bin/deploy.sh` preserves live `.htaccess` byte-for-byte (requiring `x-httpd-alt-php84` and `application/manifest+json` for `.webmanifest`), atomically swaps `public_html/account/build`, and leaves maintenance held until `/opt/alt/php84/usr/bin/php artisan up`.

### Rollback

Before changing code, hold maintenance, stop all writers and follow the [explicit reopening gate](CONTROLLED_RELEASE_CHECKLIST.md#4-explicit-reopening-gate). The deployment script checks release identity only for this decision. A matching SHA cannot prove unchanged business history. Do not reuse an operator script that checks fingerprints only after restoring old code.

- If service has reopened, a business write was accepted, fingerprints differ or evidence is incomplete, keep writes held and roll forward a compatible fix. Preserve the accepted database, keys and receipts. Rehearse replay on an isolated copy.
- Only before reopening, with verified unchanged economic history and authorized rollback, restore the pinned source, matching production dependencies, complete build and release metadata. Retain forward migrations. Never restore an older SQL dump over accepted activity or run `migrate:fresh` or `migrate:rollback`.

Repeat the held deployment checks, full fingerprint comparison and all six reconciliations. Reopen only through the checklist with explicit Owner authorization.
