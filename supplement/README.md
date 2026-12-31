# Supplementary Android review evidence

**Independent review pending.** This packet is a set of synthetic UI tests for Android #43 at commit `1c88b5124a8c96dd75666a6e8ec3415f8f0da5b2`. It does not change an acceptance status, authorize a pilot or qualify a release.

## Start here

- [MAPPINGS.csv](MAPPINGS.csv) retains A001–A225, including original symbols, their current calls and source lines. Paths start at the Android repository root. Both evidence columns are relative to this directory. Multiple paths use ` | `. Empty paths mean this supplement makes no capture claim. The reviewer column is intentionally blank.
- [SCENES.csv](SCENES.csv) links each English and Arabic pair to one test method, its line in the added Kotlin file, the IDs it supports, dimensions, grant fixtures, SHA-256 values and the exact scope of the interaction. The capture order uses file write times during the serial run. A shared component can appear in several frames. An ID link alone does not demonstrate every state or full entry flow.
- [RESULTS.xml](RESULTS.xml) contains JUnit outcomes and durations for the final run. The machine name and console streams were removed. [test-only.patch](test-only.patch) adds one file under `app/src/test`. [GRADLE.log](GRADLE.log) records the final build with the local cache path replaced. [SHA256SUMS](SHA256SUMS) covers the other files in this directory.

## Results

**84 JUnit tests passed** with no failures, errors or skips in the focused class. JUnit does not report individual assertion counts. There are 107 EN/AR scene pairs (214 PNG files, 211 distinct hashes) linked to 180 of 225 register IDs, including 39 of the 41 window calls and all nine component IDs A217–A225. These are supplementary links only.

The following capture steps yielded identical pixels and file bytes. Each step is retained under its own capture name for reproducibility.

- `cash-count-ar.png`, `reports-ar.png`
- `cash-count-en.png`, `reports-en.png`
- `receipt-actions-ar.png`, `receipt-controls-ar.png`

The Android register window calls span A176–A216. The two held calls are A176 (offline pilot controls) and A177 (leaving an unsaved offline basket). The authenticated shell checks the pilot flag before offering access. A002 and A006 remain held as well. The restricted workspace also returns no workspace with that flag off. A005 covers a direct mount of the no-access screen. A003 and A004 are isolated real row and expiry composables. They do not establish an active lease, permission to sell offline or access to either held dialog.

A015 refers to the renamed `SelectAllNumericField` with `NumericEditor` (A218). A188 is currently the `TraderDialog` call at `CashPaymentScreen.kt:1730`. A217–A225 include the shared fields, dialog, filters, total, Home metrics and grouped search. The search tests use local data for customers, suppliers and invoices. They check an idle field, typed query, empty result and clear action. Invoice history adds partial INV-1048. The collection test separately uses a 480.00 invoice fixture to check a rejected 500.00 allocation and a correction to ١٠٠٫٥٠ with 379.50 remaining. These are independent fixtures, with no posted invoice or payment.

## Points for independent review

- Check the [English review](frames/partial-en.png) and [Arabic review](frames/partial-ar.png). The invoice total is 172.00, cash received is 100.00 and the remaining balance is 72.00. This harness cancels and verifies the retained tender. The native checkout tests verify all three amounts and the full confirmation button together at double text size before submitting to a test callback.
- This supplementary harness renders the missing-server staff view directly. The main packet exercises the launch branch body in both languages with a simulated device configuration. No physical cold launch was run.
- Look for the selected underline in [authenticator mode](frames/mfa-en.png), [recovery mode](frames/mfa-recovery-ar.png), [paper width](frames/printer-en.png), [purchase mode](frames/purchase-en.png), [stock adjustment](frames/stock-ar.png) and [invoice history](frames/invoice-partial-ar.png). Each choice retains its accessible selected state. The separate native packet contains touch tests at double text size and follows one newly completed demo invoice through Home and History.
- The [stock preview](frames/transfer-en.png) records 16.50 per 500g pack. The cheese price is 32.00 per 1 kg tub. Check the Arabic wording and word order of both units as well as the price. The region containing the 1 kg unit matches the separately tested native workflow image at the same resolution. The merchandise flag does not establish a kilogram conversion. Compare [Arabic warehouse names](frames/transfer-ar.png) including #1 and the first four expiry items with [the expiry editor](frames/product-ar.png). The [Arabic return preview](frames/purchase-return-ar.png) and [English preview](frames/purchase-return-en.png) explain the supplier payable, possible credit and stock effect.
- [English statement](frames/statement-en.png) and [Arabic statement](frames/statement-ar.png) show a stored 85.00 charge and matching payment. The running balance remains 185.00. Inspect one demo label and the signs on both movements. The [Arabic held draft](frames/drafts-ar.png) can reach the viewport edge. The focused suite separately scrolls a draft fully into view and checks date and time ordering in both directions.
- Compare [English](frames/allocation-error-en.png) and [Arabic](frames/allocation-error-ar.png) after a 500.00 allocation against 480.00. Check the field caption “Amount to apply” or “المبلغ المخصّص” with the currency symbol. The remaining balance and the correction should identify the limit, with no projected credit. [English correction](frames/allocation-corrected-en.png) and [Arabic correction](frames/allocation-corrected-ar.png) show the 379.50 remainder after ١٠٠٫٥٠.
- Compare the [English stock adjustment](frames/stock-en.png) to [the same dialog in Arabic](frames/stock-ar.png). The first preset should stay selected and follow the locale. The committed focused tests also change stock direction and preserve a typed reason.
- [English partial invoices](frames/invoice-partial-en.png) and [Arabic partial invoices](frames/invoice-partial-ar.png) show the filter arrangement after a selection. The focused tests separately check all five available choices at 320 dp and 2× text, including settled returns.
- Inspect availability and the basket amount on the [English scanner](frames/scanner-en.png) and [Arabic scanner](frames/scanner-ar.png). Check the [statement](frames/statement-ar.png), [quotation](frames/quotation-ar.png) and [transfer](frames/transfer-en.png) for telephone numbers, dates, references and monetary signs. Check the [customer name](frames/receipt-actions-en.png), [Current badge](frames/picker-en.png), [warehouse](frames/product-en.png), [receipt default and units](frames/goods-en.png), [return explanation](frames/purchase-return-en.png) and [void notice](frames/bill-void-en.png).
- The [English expense dialog](frames/expense-en.png) and [Arabic expense dialog](frames/expense-ar.png) wrap amount presets and category choices. Inspect the default Transport selection. Separate native workflow images cover changing it at double text size, signed-in category retry, a missing category and resend.
- The [cash count view](frames/cash-count-en.png) and [report](frames/reports-en.png) show the same unavailable drawer. This fixture intentionally has no approved drawer ID. The separate native workflow images include a synthetic approved drawer, the actual entry dialog, error and read-only recovery states. The 214-image supplement alone does not demonstrate cash count entry.

## Capture environment

The source and the tested candidate are the same commit, with Git tree `d33b5681e97162ec53117c297a5729488300dd87` before the test addition. There is no separate reference image set in this packet. The runner used Linux x86-64, Eclipse Adoptium JDK 21.0.13, Gradle 9.3.1, Android Gradle Plugin 9.1.1, Kotlin 2.2.10, Compose BOM 2024.09.00, native runtime 1.0.18 and UTC. The app version is 1.4.15 (21), targeting API 36 and compiling with SDK 36.1. [FONTS.sha256](FONTS.sha256) records the five bundled application fonts relative to the source tree. System font fallback can vary.

## What these frames can show

The class uses Robolectric 4.16.1 native Android graphics at API 35, 390 × 844 dp, xhdpi, normal font scale and light theme. It runs English/LTR and Arabic/RTL via the app’s language and theme controls. This does not switch the host system locale. Screens capture the activity decor. Sheets and dialogs capture the actual active dialog window, which can be smaller than the activity and omit the underlying screen. Menus capture their own Android Compose view. Fragments mount actual application composables in a test host without the surrounding page. PNG files are unedited.

The demo repository, synthetic read models, local state and inert callbacks avoid external services. The `shell` helper reuses the demo view model and composition across languages. The `pair` helper remounts the supplied screen or window for each language. A shell transition can retain input when a dialog stays mounted. A direct view of a permission or error state tests its presentation only. It cannot prove real authorization, redaction at the server, staff authentication, company isolation or launch routing. Demo-only and pilot-only features retain their normal gates. The suite checks that `OFFLINE_OWNER_PILOT`, `STAFF_READ_WORKSPACE` and `STAFF_ALLOW_HTTP_LOOPBACK` remain false.

There is no device, TalkBack, hardware/soft keyboard, actual IME resize, full focus-return, dark mode, alternate-viewport, accessibility, full navigation or complete scrolling qualification here. The retained captures include partial views of scrollable content. Cancellation, selection and retained-input checks apply only where specified. No network, live records, real hardware, signing, publication, deployment, financial posting, export or persistent recovery flow was exercised. No comparison to an approved visual baseline or independent visual verdict is included.

## Verify and reproduce

Run from the packet directory with Python 3 on Linux.

```sh
sha256sum --check --quiet SHA256SUMS
python3 verify.py
bash reproduce.sh "$TRUSTED_ANDROID_REPO" "$NEW_PRIVATE_WORK_DIRECTORY"
```

The optional last command requires a local trusted repository containing the pinned commit and a new directory path that does not exist. It exports the commit without touching that repository, checks and applies the patch, runs only `com.example.ExpandedNativeTest` with one Gradle worker on up to two CPUs, and checks the result against both indexes. It disables Gradle build-cache reuse for a fresh run. Use a compatible local JDK 21 (`JAVA_HOME`), Android SDK 36.1 (`ANDROID_HOME`), Gradle 9.3.1 cached in the Gradle wrapper directory, the project’s cached dependencies, and the SDK 35 and 36 instrumented Android jars listed in [reproduce.sh](reproduce.sh) in the local Maven cache. Both Gradle and Robolectric run offline. The patch was replayed on a fresh archive. The recorded run used the isolated candidate worktree, a temporary copy of the single test file, two available CPUs, Serial GC, a private disk-backed temporary directory, 1920 MiB Gradle heap, project low-thread mode and the cached toolchain. The complete reproduction script has not been run on a second clean machine. The script leaves temporary build outputs and fresh captures under the chosen private directory. Keep them separate from the packet.

A fresh run verifies test names, outcomes, frame set, dimensions and language pairs. It reports byte differences. Demo dates, draft times, fonts, rendering and focus animations can change bytes. Compare differences with the test state and the raw frames. A matching hash establishes byte identity only.

## Inputs and audit notes

- All 407 tracked files matched Git at the pinned candidate. The [test-only patch](test-only.patch) keeps all 84 tests and all 107 pairs. The former 72.00 substring assertion also matched the newly visible 172.00 invoice total on d65a8d2. The updated harness checks each complete isolated currency token, including 172.00, 100.00 and 72.00, and verifies the new receipt label in both languages. The old run had 83 passes and one ambiguous selector failure. That incomplete run is excluded from the comparison. Applying it to a fresh export reproduced the same Kotlin file. No tracked app or build file was modified for capture.
- [PNG comparison](delta.json) against the last complete supplement at `5552fd33ad5afb7c4dd13cbbcdc33fbe5bec3a6d` found 33 changed and 181 identical PNGs across the same 214 names. The timestamps and dates of synthetic data can differ.
- The native inventory at this SHA supplied the primary keys and source locations. Its `ANDROID.csv` SHA-256 is `f5074c303041034c063d1f69893c567ff4e41c00b97a12b6372a89e13088b870`.
- The independent brief `Small-Trader-Independent-Review.md` SHA-256 is `81df91e8840b4e02e338ed2369d8c15cfb12e9c458c710009430f57521aa2ee7`.
