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
5. Run the paired benchmark with two independent exports. Use the baseline commit from web152/environment.json under tools/base/app and the candidate under tools/app. Build each revision with its own lockfiles. Apply the same synthetic fixture patch separately. Copy start-local, end-local and fixture.json into tools/base. Add immutable.inc immediately after the strict types declaration in tests/Support/ReleaseUi/router.php in each disposable export as shown in the runner. Only content-hashed assets get this test cache policy. The baseline supervisor uses port 3393 and serves on 8096. The candidate uses 3342 and 8088. See the [exact runner](https://github.com/Bassamalsaqqa/account/blob/c4d3769d3a6a75c9dc79757acce9d5e2f6a503e2/run-capture) for port setup and shutdown. Run `node paired.cjs paired-final` from tools. The runner alternates the order across 20 pairs per locale and width in separate browser contexts. Each cleared-cache load has a following warm navigation. The endpoint for readiness is the visible product search, loaded fonts and two animation frames. These are laboratory timings on loopback.
6. For J17 and J19 export the candidate again. Apply synthetic-fixtures.patch followed by supplier-fixtures.patch inside that disposable copy. Start a fresh supervisor. Run `node supplier.cjs supplier-final` under tools. The tests use real business commands with disposable inventory, bills and receipts. For the browser zoom procedure follow the [hosted configuration](https://github.com/Bassamalsaqqa/account/blob/c4d3769d3a6a75c9dc79757acce9d5e2f6a503e2/.github/workflows/capture.yml) under Xvfb with the dedicated zoom fixture. Never use live merchant records.

Synthetic account IDs, current dates and browser timing can differ on a subsequent run. Original captured files, per-frame geometry, exact versions, baseline context and comparison output are supplied for independent inspection. Browser content does not include the operating system's native confirmation surface. The lifecycle evidence records dialog events and cancellation and discard outcomes separately.


7. Exercise public documents, sign-in and expenses on three separate disposable exports. In each export first apply synthetic-fixtures.patch. Then apply the matching gates.patch, identity-fixtures.patch or expense-fixtures.patch. From tools, export CANDIDATE as the exact web SHA and run the matching command with its own supervisor. Use `node gates.cjs gates-final`, `node identity.cjs identity-final` or `node expense.cjs expense-final`. The [hosted workflow](https://github.com/Bassamalsaqqa/account/actions/runs/52713284440) checks for sensitive material before exporting any records. Only disposable test accounts may be used. Identity recovery images show the saved line, and expense images show the merchant workspace. They are supplementary to the unaltered full-frame comparison series.
8. For the additional navigation test use `node drawer.cjs drawer-final` on a fresh main fixture. It opens and closes the drawer at four widths. It then opens Quick Add, resizes to a desktop and sends Escape. Each behavior file contains the recorded focus and open states. Run `register.cjs` separately for the complete nine-width register suite.


## Exact field comparison

Run `python3 tools/field-recount.py ../fields.csv` with Pillow installed. This reads the original PNG pixels inside the integer rectangles derived from the exported input, selector and notes bounds. Both original fractional rectangles are recorded. Size changes are reported separately. No resizing, search for a best match, or masks are used. Currency uses different application markup and is covered in the complete frame comparison. The full-frame results remain authoritative.

## Additional verification

For the repeat-selection, unit and tender scenarios, use a separate, freshly exported candidate with the main synthetic patch already applied. In that disposable app directory, apply `git apply ../extended-fixtures.patch` before starting the supervisor. The extended fixture registers one barcode, an eligible fractional product and a limited clerk. In tools run `CHECKOUT_BARCODE=0000000301 CHECKOUT_FRACTION_SKU=ST-975 node checkout-flows.cjs checkout-flows-final`. Login details are generated inside the disposable supervisor directory. Keep this directory private. End the session using the cleanup command above.

The decision runner executes `bash document-proof` on the supervisor's owned MariaDB socket after reloading each posted sale or purchase. It checks the loopback datadir and port, then runs read-only queries using the document's public ID. The four JSON observations include payment and allocation counts, the unpaid amount, balanced batch count and per-line stock movement matches. The operator must be allowed to read that disposable database with socket authentication. Never point these scripts at a shared or persistent database.

Use fresh main datasets for each group in order to keep the results independent. The other groups cover decision, register/payments/controls, sheets/lifecycle/deeper/interactions, business/reports and paired timing. Keep the comparison outputs, shut down each owned session, and move its end log aside before starting the next. The supervisor may need extra time to seed on heavily loaded machines.

## Workflow groups for this revision

The [hosted run](https://github.com/Bassamalsaqqa/account/actions/runs/52713284440) used the [workflow and runner at c4d3769d3a6a75c9dc79757acce9d5e2f6a503e2](https://github.com/Bassamalsaqqa/account/tree/c4d3769d3a6a75c9dc79757acce9d5e2f6a503e2) against [web revision 105e0d29eff4311727d5a18cd9a112a053272b7f](https://github.com/Bassamalsaqqa/account/tree/105e0d29eff4311727d5a18cd9a112a053272b7f). The evidence branch contains the browser probes next to this document. Each group uses independent disposable data. No production application, live company or connected provider is required.

The [funds rerun](https://github.com/Bassamalsaqqa/account/actions/runs/52713416861) at [the corrected probe revision](https://github.com/Bassamalsaqqa/account/tree/049b437fb46d89c3339f1edec19eee357dfea817) used the same application revision. Use the included funds.cjs to exercise the corrected account-menu selector and the original role check. [Compressed timings and legibility](https://github.com/Bassamalsaqqa/account/actions/runs/52713323916) use a [separate runner](https://github.com/Bassamalsaqqa/account/tree/b9fcdd71a90e41079d4fc536965bad94dac4410e). To recheck the eight original PDFs, install Poppler and PyMuPDF and run `python3 tools/validate-document-text.py` from the archive root.

For a local repeat of one of the groups below, use the setup above with a new export per group. After applying the main fixture, apply the extra patch shown in the table from inside the disposable app. Then start its supervisor. In the tools directory set `export CANDIDATE=105e0d29eff4311727d5a18cd9a112a053272b7f` and `group=inventory`, replacing the group name as appropriate. Run `node "$group.cjs" "$group-final"` and close the supervisor as described above. Evaluate each result in both languages, including assertions, exceptions and screenshots. A successful run can include partially exercised cases.

| Group | Additional fixture | What to inspect |
|---|---|---|
| inventory | inventory-fixtures.patch | Units, item creation and warehouse stock |
| funds | funds-fixtures.patch | Accounts, transfers and reversals |
| quotation | quotation-fixtures.patch | Preview, validation, retention and conversion |
| statements | statements-fixtures.patch | Dated customer and supplier activity and credit |
| settings | settings-fixtures.patch | Business roles and company settings |
| limits | settings-fixtures.patch | Access limits and confirmation requirements |
| operator | operator-fixtures.patch | Report search, triage, return and permissions |
| insights | insights-fixtures.patch | Dashboard, filters and exported rows |
| drafts | drafts-fixtures.patch | Return to a saved sale and purchase, editing and cancellation |

The reversal group runs the PHP tests listed in the hosted workflow on an unmodified checkout. It has no screenshot artifact. The decision group covers in-app Back, Cancel, Escape, the saved sale destination after preview, payment, post, reopen, line allocation and the separate print paths. In the 172.00 example, the 2.00 invoice discount is apportioned across the lines. The remaining balance after a 100.00 payment is 70.00 on web. The independent Android fixture has no discount, so 72.00 remains.



### Interrupted returns

The drafts and supplier probes run on disposable synthetic records. They intentionally interrupt a response body after a source selection and again during refresh. A successful review must restore the original source. A change requires a separate selection. The probes record the result, check for unexpected writes and use the actual in-app discard dialog. The source switch never approves a return.

The draft validation checks require one linked, localized error message and separate summary text. The [current workflow](https://github.com/Bassamalsaqqa/account/tree/c4d3769d3a6a75c9dc79757acce9d5e2f6a503e2) contains the updated probe. The salary review must show its own identifier only once alongside the linked payment and advance. The browser measures cheque disclosures and payment links in the rendered page.

The [prior publication](https://github.com/Bassamalsaqqa/account/tree/4c5e3182898dcc020c14fe5f5fa1e5bda81f611b) preserves evidence at bd5433df and 06763a1e.
