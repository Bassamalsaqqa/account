# Web Assistant checks

Use an isolated checkout with the repository's locked dependencies. These checks use synthetic data. They do not authorize a rollout. The [previous paired result](../assistant-pair-d74af9b1/README.md) applies only to its two recorded trees.

## Camera input

Use PHP with GD and EXIF, the checkout's npm dependencies, and Playwright resolvable by Node. The local setup used Playwright 1.62.1 with sandboxed Chromium 159. Set `CHROME_BIN` to the Chromium executable. Run the following from the repository root with a new private output path.

```sh
node tests/Support/check-invoice-photo.cjs "$output"
```

Inspect the saved crops at actual size for upright, separate rows, Arabic digits and decimal separators. The red corner should be at the top left. The check compares the preview bytes with the prepared file, checks local removal, blocks network requests and passes the bytes through the real server decoder. It does not exercise a physical camera or measure peak memory on mobile. Use the JavaScript suite for late callbacks, replacement, cancellation and deliberate transfer. The server's image bounds and authorization still apply.

## Application rollback after writes

Start a dedicated synthetic MariaDB instance on numeric loopback. Use the test-only environment described in the setup guide, with `APP_ENV=testing`, `PHASE8_ALLOW_DISPOSABLE_DB=1` and the four `PHASE8_TEST_DB_*` connection values. Keep these out of logs. Supply an absolute `COMPOSER_CACHE_DIR` with all production archives for both lockfiles. Use a full Git history, a reviewed clean HEAD and an empty temporary directory.

```sh
php tests/Support/rehearse-historical-web-upgrade.php "$(git rev-parse HEAD)"
```

The harness archives b1.6 at `6a5656ecc33d4a7855edc20b84f5c6808099fd7d` and the supplied commit. It installs production packages offline without plugins or scripts. It posts a new service invoice in each of four stages, starting on b1.6, upgrading, returning to b1.6 with the expanded schema and moving forward again. It checks numbering, existing rows, rollout flags and six reconciliation domains at each stage. Require four healthy summaries, successful exit and unchanged database inventory. Check for remnants following any interruption. No down migration occurs. This covers application-level sales and accounting compatibility. It does not rehearse a host deployment, backup restore, stock or payment rollback.

## Performance

Use the same isolated disposable runner, one worker, the same database version, catalogue and permissions, and a quiet host. Keep the complete JSON rows and pressure readings. The idle test interleaves disabled, idle and basic-record states and checks that loading ordinary pages creates no Assistant operation. The long pricing run compares 100 repeated and 100 distinct products sharing one unit with history access. It includes a warm-up and uses a new buyer for each confirmation.

```sh
ASSISTANT_ORDINARY_SAMPLES=30 php tests/Support/run-phase8-disposable.php -- --no-progress tests/Benchmarks/MatchedIdleTest.php
SALE_PRICING_SAMPLES=3 SALE_PRICING_LONG_ONLY=1 php tests/Support/run-phase8-disposable.php -- --no-progress tests/Benchmarks/SalePricingBenchmarkTest.php
```

For comparison, keep the same benchmark files on both revisions. Use query counts and uncompressed HTML bytes as deterministic diagnostics. Three measured samples cannot establish a reliable tail-latency improvement. Application timings exclude device rendering and network costs.

### Local development measurements

The comparison starts at `2e0d716dfff71545d5afe1d3d635efc492f5d2ca`. The value after each arrow reflects the Assistant changes on that base before the ordinary web update. These numbers describe the isolated development runs only. For a new comparison, copy the benchmark files into both disposable checkouts and rerun the same commands above.

| Sale with 100 lines | Preview SQL | Correction SQL | Confirmation SQL |
| --- | ---: | ---: | ---: |
| One product | 84 → 82 | 136 → 128 | 4,300 → 4,294 |
| Distinct products | 1,173 → 676 | 2,310 → 1,316 | 6,375 → 5,878 |

These are median query counts with price history enabled. The baseline came from the current-code arm of a paired trace. The new run used the long-only benchmark. Confirmation still took a median 5.13 seconds for distinct products on the test host. This remains a performance limitation.

| Page and Assistant state | Median extra HTML bytes over disabled | Extra SQL on both revisions |
| --- | ---: | ---: |
| Dashboard, idle | 164,887 → 108,683 | 3 |
| Dashboard, basic records | 188,873 → 157,556 | 4 |
| Invoices, idle | 164,883 → 108,679 | 3 |
| Invoices, basic records | 188,869 → 157,552 | 4 |

The idle comparison uses 30 samples per state. Hiding inactive review controls reduced server-rendered markup. The counts exclude asset transfers, and host load varied between runs.
