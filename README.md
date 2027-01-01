# Small Trader acceptance · 1 January 2027

Draft review snapshot. No release approval. The [approved reference and implementation gallery](https://github.com/Bassamalsaqqa/account/tree/2cae8709bea301835d2ada62bac491b78b2e7ebb) is the base for the image paths below. [Open comparison index](pairs.md).

## Original design comparison

Independent reviewers inspected 190 distinct image pairs across all 32 screen families at [4d46cff8](https://github.com/Bassamalsaqqa/account/commit/4d46cff8b709cbe8dac3a9ac03c948deb5215f6c). These are sampled visual findings for investigation. Different fixture states, permissions or data can prevent an equivalent comparison. Proposed justifications are subject to validation. The remaining 366 pairs have no new individual verdict here.

- [Sales and purchasing](trade.csv) covers 24 pairs.
- [Money, payments, expenses and reports](payments.csv) covers 18 pairs.
- [Navigation, settings and directories](directory.csv) covers 20 pairs.

The 244 identical, 275 header-only and 37 body differences compare successive application builds. They establish no match to the original prototype. The separate [workflow register](https://github.com/Bassamalsaqqa/account/blob/2cae8709bea301835d2ada62bac491b78b2e7ebb/coverage-disposition.csv) retains 46 partial and two disabled language entries.

The [additional invoice and purchase comparisons](visual-0.csv) cover 48 more viewport pairs. The saved review screens compare partial payment with an excess receipt. The first viewport omits confirmation and cancellation in these captures. Matched payment states and interactive checks are still required.

The [sale workflow comparisons](visual-1.csv) include 80 additional pairs. Five lookup captures show the results overlapping the warehouse row. The proposed fix still needs fresh screenshots.

## Acceptance matrix

| Area | Scoped evidence | Remaining |
|---|---|---|
| Schema | 15 migration prerequisites and changes, 26 tables and 289 columns compared on disposable MariaDB | Combined regression |
| Pricing | Repeated selections reduced confirmation queries from 6,278 to 5,292 | Distinct items and canonical confirmation overhead |
| Sales | Hidden SKU and barcode collision corrections independently inspected, 35 database tests and 83 simulated native checks | Four fresh and saved cross-client cases and posting |
| Arabic | Successive corrections and payment changes tested separately | Combined conversation, lost acknowledgements and connectivity |
| Recovery | Focus repair passed four scoped cases, renewal and currency checks exercised | Integrated refusal, unavailable sharing, retention and recovery |
| Photos | Generated image and simulated extraction | Actual camera, picker and live extraction unavailable in this evidence |
| Ink & Jade web | [Review 6581849439](https://github.com/Bassamalsaqqa/account/pull/152#pullrequestreview-6581849439) open | Invoice hierarchy, action wording, cash outcome, enlarged purchase footer and sampled findings |
| Android | Host tests and generated images only for merchant workflows | Authenticated device, keyboard, rotation, offline, TalkBack and hardware |
| Speed | See measured scope below | End-to-end performance and idle overhead across final builds |
| Integration | Earlier synthetic run passed six reconciliations | Final combined builds and reconciliation |

Snapshot inputs are [web](https://github.com/Bassamalsaqqa/account/pull/152) 4d46cff8, [Account](https://github.com/Bassamalsaqqa/account/pull/153) 2e0d716d, [Android](https://github.com/Bassamalsaqqa/small-trader-android/pull/43) f1b5baf9 and [Android Assistant](https://github.com/Bassamalsaqqa/small-trader-android/pull/44) 3607dc93. The Assistant branches lack 19 web and four native redesign commits respectively. Individual results cannot qualify the combined builds.

## Earlier controlled measurements

These worker results are supporting evidence. No application-wide speedup established. Timings exclude live service and device latency.

| Operation | Baseline median | Candidate median | Scope |
|---|---:|---:|---|
| Inventory | 149.44 ms | 65.85 ms | Server component, 5,000 balances, 50 displayed rows |
| Confirm with history | 5.470 s | 4.165 s | Same product and unit repeated 100 times, reuse disabled versus enabled |
| Confirm without history | 5.041 s | 4.243 s | Same repeated-product workload |

Each confirmation group used 20 measured observations after warmups. One overlapping batch was excluded and replaced. With history enabled p95 fell from 6.133 to 4.655 seconds. Distinct products did not show equivalent gains. The Android calculation experiment was withheld because complete edits slowed.
