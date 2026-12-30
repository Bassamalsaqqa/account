# Small Trader · Ink & Jade v2

**Independent review in progress.** This collection contains synthetic examples for [web #152](https://github.com/Bassamalsaqqa/account/pull/152) and [Android #43](https://github.com/Bassamalsaqqa/small-trader-android/pull/43). It does not establish design or release acceptance. The separate Assistant changes are outside these captures.

Use **Code → Download ZIP** on this evidence branch. Extract it and open `index.html` locally. The gallery supports keyboard navigation and searching by filename. Raw images, measurements, checks and differences are included. [Reproduction instructions](tools/README.md) · [Comparison index](comparison-index.csv) · [Coverage index](coverage-index.csv)

| Revision | Baseline | Candidate | Evidence |
|---|---|---|---|
| Web | [6a5656ec](https://github.com/Bassamalsaqqa/account/tree/6a5656ecc33d4a7855edc20b84f5c6808099fd7d) | [bd5433df](https://github.com/Bassamalsaqqa/account/tree/bd5433dfba6b5625fcebe9fa4beaedd1afa8dfca) | [Environment](web152/environment.json) · [Hosted workflows](https://github.com/Bassamalsaqqa/account/actions/runs/52639529039) · [Build check](web152/asset-compare.log) |
| Android | [3b961573](https://github.com/Bassamalsaqqa/small-trader-android/tree/3b96157333094630d7f5952a7dee68aae56852f1) | [06763a1e](https://github.com/Bassamalsaqqa/small-trader-android/tree/06763a1e478b99c6a712f92d17f9e59a3832c4b5) | [Native capture notes](recheck/README.md) · [Test inventory](recheck/checks.json) · [Frame hashes](recheck/frames.json) |

The [draft editor rerun](https://github.com/Bassamalsaqqa/account/actions/runs/52639881017) checks the same application commit. The original probe expected a copy of the detailed field error in the summary. The updated probe requires a localized summary, exactly one detailed instruction and a focused field linked to that instruction.

[Targeted regression tests](web152/reversal-summary.json) passed 473 tests and 9,099 assertions under disposable MariaDB. The [test job](https://github.com/Bassamalsaqqa/account/actions/runs/52639529039/job/162897576028) includes reversal and cheque lifecycles. This is separate from the repository-wide verification job.

The current hosted checks include both the synthetic stock clerk in the expanded movement history and deliberate lost responses when changing return sources. The browser receives the server headers and then loses the body. The test denies a second attempt without recovery and verifies where cancellation leaves the merchant.

## Review a sale

| Earlier web submission | Current web candidate | Approved reference |
|---|---|---|
| ![Earlier web invoice](web-before/sale__en__1363x936.png) | ![Current web invoice](assessed-web/actual/sale__en__1363x936.png) | ![Approved web invoice](expected/sale__en__1363x936.png) |

[Arabic desktop invoice](assessed-web/actual/sale__ar__1363x936.png) · [Phone purchase](assessed-web/actual/purchase__ar__390x844.png) · [Discard changes](assessed-web/actual/sale-discard__en__390x844.png) · [Keyboard order](web-extra/keys.json) · [Desktop visibility](web-extra/desktop.json) · [Print amounts](web-extra/pdf-values.json)

The web sale starts at 172.00. The discount of 2.00 is allocated once. The first line is 4 × 25.00 less its share of 1.16, leaving 98.84. Paying 100.00 leaves 70.00. The purchase totals 125.30 after discount and leaves 25.30 payable. See the [sale](web-extra/decision/posting-en-sale.json) and [purchase](web-extra/decision/posting-ar-purchase.json) records for the payment, allocation, batches and stock checks.

| Earlier Android submission | Current Android candidate |
|---|---|
| ![Previous partial payment](recheck/vs-2309c567/reference/jade-en-light-360dp-200-partial.png) | ![Current partial payment](recheck/frames/jade-en-light-360dp-200-partial.png) |

[Arabic partial payment](recheck/frames/jade-ar-dark-360dp-200-partial.png) · [Narrow catalog](recheck/frames/shell-en-light-320dp-PRODUCTS_CATALOG.png) · [Purchase directory](recheck/frames/shell-ar-light-320dp-PURCHASES.png)

The Android example has no invoice discount. Paying 100.00 on 172.00 leaves 72.00. These are native Canvas renders under Robolectric. The included test inventory records 67 passes, 0 skips, 0 failures and 0 errors.

[The independent review](recheck/SUPPLEMENT-REVIEW.md) flags presentation issues. The [Android supplement](recheck/supplement/README.md) adds 214 English and Arabic frames from 84 focused tests. [Mappings](recheck/supplement/MAPPINGS.csv) connect it to 180 register entries. The gallery includes repeat captures, component examples and restricted states. These links document what the tests displayed. They leave each review decision unchanged. The original checks.json records the inventory before scoped reviews.

Review the [invalid bill allocation](recheck/supplement/frames/allocation-error-en.png), [corrected amount](recheck/supplement/frames/allocation-corrected-ar.png), [inventory preset](recheck/supplement/frames/stock-ar.png) and [invoice status filters](recheck/supplement/frames/invoice-partial-en.png) together with the test notes. This Android revision still shows a projected credit for a rejected allocation. It also retains an English preset on a language change, and the final filter is partly outside the initial viewport.

## How to interpret the numbers

- [Approved web design](https://github.com/Bassamalsaqqa/account/tree/b89953d4cd20d092be82bff18137e8424be02191/references/ui/ink-jade) against [the web candidate](assessed-web/comparison/results.json) includes all 556 pairs. 0 are pixel-identical. 556 differ and 0 changed dimensions. Inspect [reasons and open geometry checks](assessed-web/differences.csv). The measurements use full original RGBA pixels without masks, tolerance or scaling.
- [Old and new web implementations](web152/comparison/results.json) include 6 pairs, of which 0 are identical. The earlier submission is a separate comparison from the design.
- [Android baseline](recheck/comparison/results.json) covers 551 candidate frames. 0 match, 264 differ, 12 changed dimensions and 275 lack a baseline frame. The [comparison to the previous submission](recheck/vs-2309c567/results.json) reports 30 identical frames. Neither Android comparison implies parity with the approved design.
- [Web performance](performance/README.md) and [Android timing](recheck/README.md) give the actual sample conditions. No device or production timing can be inferred from test-host timings.

## Acceptance register

- [Web routes](assessed-web/coverage/WEB.csv) and [journeys](assessed-web/coverage/JOURNEYS.csv) cover 188 checks, 51 passed within their recorded scope, 0 excluded and 137 open.
- [Android surfaces](recheck/coverage/ANDROID.csv) and [journeys](recheck/coverage/JOURNEYS.csv) cover 268 checks, 35 passed within their recorded scope, 0 excluded and 233 open.

An open entry means remaining verification. It may reflect missing screens, partial assertions or a required human judgment. A screenshot alone cannot prove a completed transaction. The source registers, findings and limitations remain available. [Physical-device qualification](https://github.com/Bassamalsaqqa/small-trader-android/issues/26), merchant observation, screen readers, hardware input and independent design acceptance remain open.
