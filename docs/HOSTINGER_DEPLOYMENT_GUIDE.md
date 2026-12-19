# Hostinger Production Deployment Guide

- **Release baseline.** Web release `b1.4` was deployed from `main` at `f458c3e16516d1bec2f69267642e177001d37fda` on 2026-12-19. Verify the live source, release metadata and both asset manifest hashes against the latest operator receipt before each update. Record the new verified identity in operator custody after release.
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
6. **Qualified Artifacts:** On the final clean accepted revision, run `npm run build`, then `php bin/release-identity.php --write --expected-code=<accepted-full-SHA>`. Transfer its complete `public/build` and private `bootstrap/cache/release.json` together; never overlay hashed chunks. Source maps are refused before maintenance.
7. **Bootstrap User & Deploy:**
   ```bash
   /opt/alt/php84/usr/bin/php artisan app:create-user --name="<Full Name>" --email="<email>" --locale=ar
   chmod +x bin/deploy.sh
   RELEASE_EXPECTED_CODE=<accepted-full-SHA> PHP_BIN=/opt/alt/php84/usr/bin/php ./bin/deploy.sh
   ```
   `bin/deploy.sh` leaves **maintenance mode held**. Only reopen after passing [Controlled Release Checklist](CONTROLLED_RELEASE_CHECKLIST.md) and explicit Owner authorization: `/opt/alt/php84/usr/bin/php artisan up`.
8. **Cron (`* * * * *` in hPanel):**
   ```bash
   /opt/alt/php84/usr/bin/php /home/u556956644/domains/palsync.net/accounting/artisan schedule:run >> /dev/null 2>&1
   ```

## 3. Standard Update & Safe Rollback

### Update
Follow pre-change backup, fingerprint, and maintenance rules in [Controlled Release Checklist](CONTROLLED_RELEASE_CHECKLIST.md), checkout the exact accepted release commit (never blind `git pull`), transfer its matching `public/build`, complete [mobile authority migration preflight](SETUP_AND_OPERATIONS_GUIDE.md#mobile-authority-migration-preflight) if needed, and run:

```bash
cd /home/u556956644/domains/palsync.net/accounting
RELEASE_EXPECTED_CODE=<accepted-full-SHA> PHP_BIN=/opt/alt/php84/usr/bin/php ./bin/deploy.sh
```

After the final clean source commit and `npm run build`, generate artifact identity with `php bin/release-identity.php --write --expected-code=<accepted-full-SHA>`. Transfer its private `bootstrap/cache/release.json` alongside the matching build. Deployment checks source/version/assets before mutation and cached identity before publication. `VERSION` advances the web release independently of Android; unstamped development builds show “Build unverified”. Never generate identity from the latest remote revision or reuse stale metadata on rollback.

Before each release, capture and verify a fresh coherent recovery point for the deployed revision, including SQL, matching source and complete build, configuration, public media and private files. Keep key custody separate and complete the isolated restoration in the [Backup & Restore Runbook](PHASE_10_BACKUP_RESTORE_RUNBOOK.md). Record a timestamped MariaDB version and session isolation settings with the capture.

Defaults skip migrations and bootstraps; pass `--run-migrations`, `--run-purchasing-bootstrap`, `--run-documents-bootstrap`, or `--run-bootstrap` only for explicitly reviewed releases. `bin/deploy.sh` preserves live `.htaccess` byte-for-byte (requiring `x-httpd-alt-php84` and `application/manifest+json` for `.webmanifest`), atomically swaps `public_html/account/build`, and leaves maintenance held until `/opt/alt/php84/usr/bin/php artisan up`.

### Rollback

Before changing code, hold maintenance, stop all writers and follow the [explicit reopening gate](CONTROLLED_RELEASE_CHECKLIST.md#4-explicit-reopening-gate). The deployment script checks release identity only for this decision. A matching SHA cannot prove unchanged business history. Do not reuse an operator script that checks fingerprints only after restoring old code.

- If service has reopened, a business write was accepted, fingerprints differ or evidence is incomplete, keep writes held and roll forward a compatible fix. Preserve the accepted database, keys and receipts. Rehearse replay on an isolated copy.
- Only before reopening, with verified unchanged economic history and authorized rollback, restore the pinned source, matching production dependencies, complete build and release metadata. Retain forward migrations. Never restore an older SQL dump over accepted activity or run `migrate:fresh` or `migrate:rollback`.

Repeat the held deployment checks, full fingerprint comparison and all six reconciliations. Reopen only through the checklist with explicit Owner authorization.
