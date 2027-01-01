# Ink & Jade · Web review · January 1

[Web #152](https://github.com/Bassamalsaqqa/account/pull/152) at [579ccb583c871cb47cd1f8495ef425391af4a0f3](https://github.com/Bassamalsaqqa/account/commit/579ccb583c871cb47cd1f8495ef425391af4a0f3). Synthetic shops only. This is a review snapshot. Release, complete visual acceptance and paired Assistant qualification remain open.

Download the ZIP for this evidence branch, extract the archive and open index.html locally. Use Tab and Enter to expand each screen and size. Select either image for the original resolution. Individual examples on GitHub include [English purchase](current/purchase__en__390x844.png), [Arabic invoice](current/sale-review__ar__390x844.png), [English review](current/sale-review__en__320x720.png) and [Arabic unit recovery](unit-recovery/ar-blocked.png).

## Visual review

The 556 [references](reference) match every Git blob in [the earlier collection](https://github.com/Bassamalsaqqa/account/tree/93a7258703daba002eb289e6341f986f65202573/assessed-web/comparison/reference). The [current captures](current) cover 32 screen states and 5,760 sampled controls. All 1,112 image links were checked. No reference was replaced.

[File and layout classifications](file-differences.csv) compare each PNG with the approved reference and the prior application build 1a8d7396. Relative to that build, 223 files had identical bytes and sampled geometry, 305 changed bytes with stable sampled geometry, and 28 changed sampled geometry. Two of those 28 had identical screenshot bytes. Sampling includes offscreen elements. File equality, sampled geometry and visual acceptance are separate judgments. The [initial comparison](initial.csv) records current digests and differences against the previous published gallery at 105e0d29. Independent approval of the entire set is open.

Independent sample review found the editable price cue and mobile heading fragmentation fixed. At 320 px with 200% text the fixed purchase actions use about 48% of a 900 px viewport. Arabic SKU wrapping merits further inspection. [Earlier partial and disabled cases](open.csv) retain their own revision, scope and status. They are not counted as passes here.

## Workflow evidence

- [Register, controls, payments and zoom](https://github.com/Bassamalsaqqa/account/actions/runs/53064022570). The two PHP groups passed 37 tests with 487 assertions and 587 with 14,738. All eight zoom checks passed from 100% to 300%. Initial draft and decision probes picked a hidden recovery button.
- [Draft and unit checks](https://github.com/Bassamalsaqqa/account/actions/runs/53064392972). Corrected selectors. Drafts passed 532 assertions. A dropped unit change blocked both writes and restored focus for explicit reselection. Price retry restored the correct amount. A subsequent test assumed three discount labels even when one row absorbed the entire 2.00.
- [Bilingual decision and supplementary review](https://github.com/Bassamalsaqqa/account/actions/runs/53064758116) used exact per-phase counts. Delayed optimistic steps kept stale amounts hidden through the intermediate response. The supplementary path invoked Livewire review programmatically before confirming through the UI. [Results](results.log) include 12 payment checks, 32 review regions and verification of two paths × two languages × two document types. Every document had one payment, one allocation, two balanced posting batches and three matching stock movements. The printable document shows discount shares. The print probe found no paid or due snapshot.
- To inspect the harness, see the pinned [register](https://github.com/Bassamalsaqqa/account/tree/584c378e864376603b3725c85fc8b30acd26e600), [draft](https://github.com/Bassamalsaqqa/account/tree/9c84fb3b87a28776c0c280f9ce54fe5d16f02ec2) and [decision](https://github.com/Bassamalsaqqa/account/tree/4ce43ae3f00f2dd6d72263c28828861ad5d9a8da) workflow revisions. Use only disposable synthetic data. Hosted artifacts expire.

## Measured server paths

Warm local MariaDB pairs alternating baseline and candidate. Elapsed time excludes browser rendering and network. Raw durations are nanoseconds.

- [Inventory](inventory.csv) columns are pair, variant, initial list, exact SKU search. With 5,000 balances and cost states, 20 pairs, list median 149.44 → 65.85 ms and search median 146.72 → 64.24 ms. Change 628ac0b3.
- [Sales return draft restore](return-restore.csv) columns are lines, pair, variant, elapsed time, SQL count. With 30 pairs per size, one line 22.73 → 19.04 ms, 25 lines 49.30 → 44.38 ms, 100 lines 150.24 → 136.57 ms. SQL count 17 → 13. Change dd7d9060.

No general application speedup is established. This gallery excludes production, external providers, Android devices and the final Assistant integration.

## Follow-up review

[Decoded pixel comparisons](verified-pixels.csv) cover all 556 captures. Against application build 1a8d7396, 225 match exactly in RGB, 252 differ only in the top 55 pixels where the synthetic account identifier varies, 10 purchase detail views include a changing confirmation time, and 69 invoice entry or review captures need closer inspection. The [review groups](review-groups.csv) classify the changed area without masking any pixels. None of the 556 match the design references exactly. A difference can reflect content, layout or rendering. These counts do not establish approval.

[Scroll coverage at 900 px height](https://github.com/Bassamalsaqqa/account/actions/runs/53065526242/job/164320514258) found all 769 text rectangles in 32 sampled invoice and payment regions reachable across 68 scroll positions. The smallest reading area was 335 CSS px. This probe opened review programmatically and used browser scrolling with a center hit test. It does not cover physical touch or screen readers.

[Shorter screens](https://github.com/Bassamalsaqqa/account/actions/runs/53067427820/job/164326739011) passed at widths 320 and 390 and heights 568 and 720 CSS px in English and Arabic with 100% and 200% text. The minimum available height was 155 CSS px. All 1,538 rectangles across 64 regions were reachable over 194 positions. The [96 region records](scroll) include every sampled position. For each file the union of seen indices across windows covers zero through count minus one. No unreachable rectangles or reported errors. Filenames without an explicit height use 900 px.
