# Reproduce the visual review

Use a throwaway directory, unprivileged account and synthetic data. Start from the exact candidate revision in web152/environment.json. Work from a trusted checkout with the PHP, Node and MariaDB versions supported by that commit. Use the normal setup guide and production asset build. Keep tools, browser profiles and database state outside every public directory. No real account, application key or external service is required.

## Inspect the evidence without an application

Open the downloaded gallery in a browser. Each comparison directory includes index.html and results.json with the raw reference and build directories. The red image marks changed RGBA pixels. A changed pixel alone gives no information about acceptability.

From the extracted root install the locked comparison utilities using `npm ci --prefix tools/checks --ignore-scripts`. Use a fresh directory for every result.

```sh
node tools/checks/compare.cjs expected assessed-web/actual ../new-web-comparison
node tools/checks/compare.cjs baseline-shell/frames recheck/frames ../new-native-comparison
node tools/checks/compare.cjs web152/comparison/reference web152/comparison/build ../new-revision-comparison
python3 tools/checks/coverage.py Web assessed-web/coverage
python3 tools/checks/coverage.py Android recheck/coverage
```

The web specification is the approved design. The other two comparisons show implementation changes. A non-zero exit is expected for changes, gaps or unreviewed rows. No tolerance, resizing or content masks are used.

For an independent recount install Pillow and NumPy locally and repackage the directory contents without the enclosing GitHub directory. Repack inside the extracted directory and write the new ZIP outside it. Do not include any local test session or dependency directory.

```sh
python3 - <<'PY'
from pathlib import Path
from zipfile import ZipFile
with ZipFile('../recount.zip','x') as z:
    for folder in ['expected','assessed-web','recheck','baseline-shell','web152','web-extra','web-journeys','performance']:
        for f in Path(folder).rglob('*'):
            if f.is_file():
                z.write(f, f.as_posix())
PY
python3 tools/check-evidence.py ../recount.zip ../recount-audit --require-complete
```

## Exercise the web workflows

Use a fresh copy of the tools directory outside the product tree. Set CHROME_BIN to a sandbox-capable Chrome headless shell. Use Node 24, the supplied Playwright dependency and the Chromium build recorded in the reference manifest. Use a clean environment with no project .env, no persistent database configuration and no active production credentials.

1. Install the normal locked application dependencies and build assets in the trusted candidate checkout. Set MARIADB_ROOT to a local MariaDB installation containing bin/mariadb-install-db, bin/mariadb and sbin/mariadbd. Reserve loopback ports 3393 and 8096 for the journey tests. From the candidate checkout run `bash /absolute/path/to/tools/journeys/reproduce "$(git rev-parse HEAD)"` after verifying that HEAD matches the published web hash. This creates a private temporary checkout and disposable schema. Check summary.json and the test output, including any open cases. Do not share the session directory.
2. Export MARIADB_ROOT in each terminal used for a capture. For the main captures place a fresh disposable export of that built revision under tools/app. Keep the original tested checkout intact. Apply synthetic-fixtures.patch only inside the disposable export using `git apply ../synthetic-fixtures.patch`. This changes test fixtures only. The shared control exercise requires the prepared HTML from `mkdir -p ../rendered && APP_ENV=testing php ../fields.php ../rendered` in that export.
3. Run `bash start-local` in tools from a separate terminal. It creates a private MariaDB session and runs the repository supervisor from the disposable export. Wait for SERVER_STARTED_OK in tools/serve.log. Keep that session open during captures. Use the same temporary root for cleanup.
4. In the tools directory run `node decision.cjs decision-final` and repeat for interactions, register, payments, controls, sheets, lifecycle, deeper, business and reports, each with a new output directory. Run only once per fresh dataset. The scripts expect the isolated loopback application at 8088. The checkout scripts post synthetic records. Do not point these at a hosted environment. Stop the supervisor with `bash end-local` from tools. Confirm that its owned session has ended.
5. For the separate performance trial only, use a dedicated disposable copy and stage original resources/views, resources/lang, production public/build and a separate storage/framework/views under tools/perf-base. The paired runner swaps these four directories between the original and revised versions while the server is isolated. No other clients or build processes may use those copies. The experiment controls browser, route, backend code, database and host. It does not measure field latency on production hosting.

Synthetic account IDs, current dates and browser timing can differ on a subsequent run. Original captured files, per-frame geometry, exact versions, baseline context and comparison output are supplied for independent inspection. Browser content does not include the operating system's native confirmation surface. The lifecycle evidence records dialog events and cancellation and discard outcomes separately.


## Exact field comparison

Run `python3 tools/field-recount.py ../fields.csv` with Pillow installed. This reads the original PNG pixels inside the integer rectangles derived from the exported input, selector and notes bounds. Both original fractional rectangles are recorded. Size changes are reported separately. No resizing, search for a best match, or masks are used. Currency uses different application markup and is covered in the complete frame comparison. The full-frame results remain authoritative.

## Additional verification

For the repeat-selection, unit and tender scenarios, use a separate, freshly exported candidate with the main synthetic patch already applied. In that disposable app directory, apply `git apply ../extended-fixtures.patch` before starting the supervisor. The extended fixture registers one barcode, an eligible fractional product and a limited clerk. In tools run `CHECKOUT_BARCODE=0000000301 CHECKOUT_FRACTION_SKU=ST-975 node checkout-flows.cjs checkout-flows-final`. Login details are generated inside the disposable supervisor directory. Keep this directory private. End the session using the cleanup command above.

The decision runner executes `bash document-proof` on the supervisor's owned MariaDB socket after reloading each posted sale or purchase. It checks the loopback datadir and port, then runs read-only queries using the document's public ID. The four JSON observations include payment and allocation counts, the unpaid amount, balanced batch count and per-line stock movement matches. The operator must be allowed to read that disposable database with socket authentication. Never point these scripts at a shared or persistent database.

Use fresh main datasets for each group in order to keep the results independent. The groups used here are decision, register/payments/controls, sheets/lifecycle/deeper/interactions, business/reports, and paired. Keep the comparison outputs, shut down each owned session, and move its end log aside before starting the next. The supervisor may need extra time to seed on heavily loaded machines.
