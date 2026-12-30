# Supplementary Android review evidence

**Independent review pending.** This packet is a set of synthetic UI tests for Android #43 at commit `06763a1e478b99c6a712f92d17f9e59a3832c4b5`. It does not change an acceptance status, authorize a pilot or qualify a release.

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

- [Arabic stock adjustment](frames/stock-ar.png) retains the English reason “New stock received” while the presets switch to Arabic. The test reuses the demo shell when switching languages. The initial reason uses unkeyed Compose state at `ProductsCatalogScreen.kt:1845`. A fresh Arabic launch and the normal user path for a locale change while editing were not tested.
- [English](frames/allocation-error-en.png) and [Arabic](frames/allocation-error-ar.png) invalid allocations show a projected 20.00 credit alongside the rejection of 500.00 on a 480.00 bill. Submission is disabled. The English correction also wraps the currency sign onto its own line. Review these messages together. No credit or payment was issued.
- In [English partial invoice history](frames/invoice-partial-en.png) the last displayed filter is partly outside the horizontally scrollable row. The test selects Partial. It does not establish access to every filter.

## Capture environment

The source and the tested candidate are the same commit, with Git tree `2c82f1d2ed7ebb9946f85fd42bbee746009fd523` before the test addition. There is no separate reference image set in this packet. The runner used Linux x86-64, Eclipse Adoptium JDK 21.0.13, Gradle 9.3.1, Android Gradle Plugin 9.1.1, Kotlin 2.2.10, Compose BOM 2024.09.00, native runtime 1.0.18 and UTC. The app version is 1.4.15 (21), targeting API 36 and compiling with SDK 36.1. [FONTS.sha256](FONTS.sha256) records the five bundled application fonts relative to the source tree. System font fallback can vary.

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

The optional last command requires a local trusted repository containing the pinned commit and a new directory path that does not exist. It exports the commit without touching that repository, checks and applies the patch, runs only `com.example.ExpandedNativeTest` with one Gradle worker on up to two CPUs, and checks the result against both indexes. It disables Gradle build-cache reuse for a fresh run. Use a compatible local JDK 21 (`JAVA_HOME`), Android SDK 36.1 (`ANDROID_HOME`), Gradle 9.3.1 cached in the Gradle wrapper directory, the project’s cached dependencies, and the SDK 35 and 36 instrumented Android jars listed in [reproduce.sh](reproduce.sh) in the local Maven cache. Both Gradle and Robolectric run offline. The patch was replayed on a fresh archive. The recorded run used the previously prepared isolated source and cached toolchain. The complete reproduction script has not been run on a second clean machine. The script leaves temporary build outputs and fresh captures under the chosen private directory. Keep them separate from the packet.

A fresh run verifies test names, outcomes, frame set, dimensions and language pairs. It reports byte differences. Demo dates, draft times, fonts, rendering and focus animations can change bytes. Compare differences with the test state and the raw frames. A matching hash establishes byte identity only.

## Inputs and audit notes

- The working copy was compared with all 405 tracked files at the pinned commit. Applying the added test to a fresh export reproduced the test file exactly. No tracked source file or build property changed.
- The previous run contained 36 tests and 72 PNGs. All its cases are included in the final class. 72 of 72 prior PNGs matched byte for byte in the final run. The frames directory contains the final run only.
- During expansion the first 75-test run had three harness failures. A demo session could not enter catalog creation, a compact-only tools button was absent on this viewport, and PixelCopy timed out on a popup. The tests now supply a synthetic non-demo product manager without cost access, use the visible transfer action, and draw the actual popup view. These three tests passed in the next run. It exposed a test selector that also found 72.00 inside 172.00. The final version matches each complete, directionally isolated USD amount and adds four restricted-state tests.
- Source register `ANDROID.csv` SHA-256 `f1f2f92eb870fbb827695f27d9be1b403c4a24e1e9635667eae1b8a68e1c4a76`.
- Review brief `Small-Trader-Independent-Review.md` SHA-256 `81df91e8840b4e02e338ed2369d8c15cfb12e9c458c710009430f57521aa2ee7`.
