# Small Trader Accounting — Setup & Operations Guide

Single authoritative procedure for fresh installation, CLI provisioning, disposable MariaDB testing, release qualification, and operational maintenance.

## 1. System Requirements

- **PHP:** `^8.4` with extensions `bcmath`, `curl`, `fileinfo`, `gd`, `intl`, `mbstring`, `openssl`, `pdo_mysql`, `tokenizer`, `xml`, `zip`.
- **Database:** MariaDB `10.4+` or MySQL `8.0+` (authoritative for decimal arithmetic, locking, and constraints). These are compatibility floors. Use a maintained release for production. The December 2026 deployment and restore used [MariaDB 12.3.4](https://mariadb.org/mariadb-server-12-3-11-8-11-4-and-10-11-q4-2026-maintenance-releases/).
- **Tooling:** Composer `2.x`; Node.js `^20.19.0 || >=22.12.0` (Vite 7 asset build only; zero Node runtime daemons, Redis, Docker, or Supervisor).

## 2. Fresh Local Setup

```bash
git clone https://github.com/Bassamalsaqqa/account.git
cd account
composer install --no-interaction --prefer-dist --optimize-autoloader
npm ci
cp .env.example .env
php artisan key:generate
```

Configure a **new empty** local database in `.env` (`APP_ENV=local`, `APP_DEBUG=true`, `SUBSCRIPTION_ENFORCEMENT_ENABLED=false`, `AI_ASSISTANT_ENABLED=false`, `MOBILE_API_ENABLED=false`, `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`), then migrate, build assets, and bootstrap an initial workspace:

```bash
php artisan migrate --force
npm run build
php artisan app:create-user --name="Admin User" --email="admin@example.com" --locale=ar
php artisan app:bootstrap-company --email="admin@example.com" --name-ar="شركة التجارة النموذجية" --name-en="Sample Trading Co" --base-currency=ILS --timezone=Asia/Hebron
```

- Both environment templates default mobile access to OFF. Preserve the approved effective settings, including AI. At the 18 December 2026 release, Mobile V1, merchant access, the V2 API and online sales and recovery were ON for authorized users. Offline sales and subscription enforcement remained OFF.
- **Local dev server:** `php artisan serve --port=8000` (optional `npm run dev` or `composer dev`). Unstamped dev builds display `Build unverified` alongside `VERSION` (`ReleaseIdentity`).
- For local support access, see [operator grants](#operator-grants).
- **Never run `composer setup` on existing data** (uses `npm install` and runs `migrate --force` against `.env`).
- **Never run `migrate:fresh`, `migrate:refresh`, `db:wipe`, or destructive reseeding** against persistent data.

## 3. Testing & Release Qualification

Full verification requires FFmpeg on the QA runner's PATH with the `lavfi` sine source and the `libopus` and `aac` encoders. On Ubuntu, install the `ffmpeg` package. These synthetic voice tests run with live providers disabled. Skipped tests prevent full qualification.

Build assets with `npm run build` before feature tests. [QA dependencies](../tools/requirements-qa.txt) include the mobile validators and software barcode decoder. Use Python 3.11 or newer. Keep the virtual environment active when testing. All DB tests MUST target an isolated **test-only loopback MariaDB** server (never production or any persistent application database). The test DB user requires `CREATE`, `DROP`, `ALTER`, `INDEX`, `INSERT`, `SELECT`, `UPDATE`, `DELETE`, and `TRIGGER` grants for temporary schemas (`accounting_p8_tmp_%`).

```bash
# QA only. Keep the environment outside the public tree.
python3 -m venv .venv
. .venv/bin/activate
python3 -m pip install -r tools/requirements-qa.txt
python3 tools/validate-mobile-contract.py
python3 -O tools/validate-mobile-contract.py

# Style, static analysis, JS unit tests and security audits (no DB)
vendor/bin/pint --test
vendor/bin/phpstan analyse --no-progress
node --test tests/Frontend/*.test.js tests/Frontend/*.test.mjs tests/JavaScript/*.test.mjs
composer audit && npm audit

# Standalone recovery preflight test suite (no DB / no Laravel boot)
php tests/Deployment/recovery-preflight.php

# Focused PHPUnit on disposable MariaDB (default timeout 900s; set PHASE8_TEST_TIMEOUT up to 14400)
(
  export APP_ENV=testing PHASE8_ALLOW_DISPOSABLE_DB=1 PHASE8_TEST_DB_HOST=127.0.0.1
  export PHASE8_TEST_DB_PORT=3306 PHASE8_TEST_DB_USERNAME=test_runner PHASE8_TEST_DB_EMPTY_PASSWORD=1
  php tests/Support/run-phase8-disposable.php -- tests/Feature/Phase1/CompanySettingsLivewireTest.php || exit 1
  # Set baseline_sha only to rehearse a reviewed additive migration chain.
  if [ -n "${baseline_sha:-}" ]; then
    php tests/Support/rehearse-disposable-migration-upgrade.php "$baseline_sha"
  fi
)
```

### Offline performance evidence (optional developer tooling)

Use `tools/performance/summarize.py` to summarize already-collected sanitized samples;
see `tools/performance/README.md` for schema, privacy, p50/p95 and explicit insufficiency
reporting. Python 3.10+ standard library only; no requests, DB work or runtime dependency.
Run focused self-tests from `tools/performance/` with
`python3 -B -m unittest -v test_summarize`. TEST-ONLY examples are synthetic.
An issue-free descriptive report does not qualify performance or authorize release.

### Phase G Local Qualification Runner (`tools/release/qualify`)

Executes disjoint batches against disposable MariaDB, checks clean Git state and lockfiles, and writes isolated JUnit/logs outside the repository:

```bash
php tools/release/qualify --preflight-only --expected-commit=$(git rev-parse HEAD)
php tools/release/qualify --static-only
php tools/release/qualify --list-batches

APP_ENV=testing PHASE8_ALLOW_DISPOSABLE_DB=1 PHASE8_TEST_DB_HOST=127.0.0.1 \
PHASE8_TEST_DB_PORT=3306 PHASE8_TEST_DB_USERNAME=test_runner PHASE8_TEST_DB_EMPTY_PASSWORD=1 \
php tools/release/qualify --expected-commit=$(git rev-parse HEAD) --batch-size=25
```

- **Windows notes:** Disable OS sleep during long runs; Windows symlink warnings/skips in `DeploymentScriptContractTest` do not certify Linux symlink behavior.

#### Mobile authority migration preflight

Before running `2026_11_25_100002_track_mobile_authority_and_offline_policy_revocation` on a release DB, rehearse it on a disposable DB matching server engine, `log_bin`, `sql_mode`, migration grants (`ALTER` + `TRIGGER` on `users` and `company_mobile_settings`), and runtime grants using a seeded bearer, lease, and committed receipt:

```sql
SELECT VERSION(), CURRENT_USER(), CURRENT_ROLE(), @@global.log_bin,
       @@global.log_bin_trust_function_creators, @@session.binlog_format,
       @@session.sql_mode;
SHOW GRANTS;
SHOW GLOBAL VARIABLES LIKE 'explicit_defaults_for_timestamp';
```

- MariaDB 10.4 strict-mode rehearsals require `--explicit-defaults-for-timestamp=ON` (prevents error 1067 on `mobile_auth_challenges.expires_at`).
- Migration `CURRENT_USER()` becomes the trigger definer; verify `SHOW CREATE TRIGGER` for all three triggers and test credential updates + mobile-settings updates/deletes under the runtime app account. Hold maintenance and quiesce legacy writers/mobile clients during migration; mobile auth fails closed until recorded.
- `MOBILE_V2_OFFLINE_SALES_ENABLED=false` pauses offline intake; disabling offline policy or changing approved cash/tax config retires company leases in the same transaction.

## 4. Operations, Reconciliation & Release Links

- [Reconcile the six domains](RECONCILIATION_OPERATIONAL_GUIDE.md) after economic changes. The command guide owns the options and aliases.
- [Rehearse recovery](PHASE_10_BACKUP_RESTORE_RUNBOOK.md) from a coherent off-host copy before touching the serving tree. A successful snapshot restore leaves historical compatibility and independent key-loss recovery unproved.
- Check the [release identity](../README.md#current-status), follow [Hostinger deployment](HOSTINGER_DEPLOYMENT_GUIDE.md) and keep maintenance held through the [reopening checks](CONTROLLED_RELEASE_CHECKLIST.md#4-explicit-reopening-gate).

### Operator grants

Run `php artisan platform:operator admin@example.com` only for an existing account in isolated development. Staging and production require explicit owner approval. Review the current grant before confirming. **The command replaces the complete permission set.** Omitting `--permission` grants the core set without diagnostic access. If authorized, include each intended core and diagnostic permission with a separate `--permission` argument. Diagnostic permissions are `support.bug_reports.view` and `support.bug_reports.manage`.

Signed-in staff and platform operators can report a problem. Omit secrets, names and real amounts. Treat submitted text as untrusted. Use `php artisan bugs:brief` to list open reports and `php artisan bugs:brief <ref>` to export one sanitized brief without the submitted text.

**Diagnostic retention.** Keep automatic pruning of support reports off until the owner approves a retention period and legal holds. For a dry run, group resolved cases by status and age, count rows and sum the byte lengths of optional diagnostic context without exporting notes or identifiers. Exclude open cases, duplicate chains, disputes, holds and audit evidence. After approval and a verified restore, process eligible optional context in bounded batches, recheck status under lock and record counts. Preserve support history, idempotency references and every accounting record. The hourly `ai-assistant:prune` command handles assistant data separately.

| Private Out-of-Band Artifact | Destination / Purpose |
|---|---|
| Production `.env` & `APP_PREVIOUS_KEYS` | Target app root `.env` (key history required to decrypt old issued docs) |
| Encrypted SQL dumps & tenant uploads | Off-host vault / `storage/app/private/companies/*/` (never in Git) |
