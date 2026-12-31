# Small Trader Android review · df521289

[Source identities, review scope and exact keyboard-inset timing](acceptance/review/pinned-sources.md)

[Android #43](https://github.com/Bassamalsaqqa/small-trader-android/pull/43) at [df521289](https://github.com/Bassamalsaqqa/small-trader-android/commit/df5212895cbcd8fd281a008f7858b6ea97dafcc4) · [Hosted Verify passed](https://github.com/Bassamalsaqqa/small-trader-android/actions/runs/52930970290/job/163883525086) · **Acceptance remains open**

[Download the gallery](https://github.com/Bassamalsaqqa/account/archive/refs/heads/evidence/android-acceptance-df521289.zip), extract the ZIP and open [index.html](index.html) locally. It works offline. Use the keyboard to filter by screen, workflow, evidence source, ID or language. Select an image to open its original pixels.

[الصور الكاملة](acceptance/images.md) · [الشاشات وخطوات العمل](acceptance/coverage/README.md) · [ملاحظات المراجعة](acceptance/review/findings.md)

## Browse on GitHub

- [All 964 original renders](acceptance/images.md) and the [image manifest](acceptance/images.csv)
- [225 screen and component entries plus 55 business journeys](acceptance/coverage/README.md), with the [classification table](acceptance/coverage/classification.csv) and the [original checker output](acceptance/coverage/coverage.log)
- [All 23 review decisions](acceptance/review/findings.md), [verification methods and limits](acceptance/review/method.md) and the [manifest](acceptance/manifest.json)
- [Main evidence](main/README.md) and [supplemental scenarios](supplement/README.md) retained unchanged from the [original packet](https://github.com/Bassamalsaqqa/account/tree/4b77dea5f177668e81e878221d30bd3a6a52c469)

At this revision the shortest collapsed basket omits the total, the expanded Review button follows the item list and a dialog action can clip in a very short window. A later fix requires separate evidence. The 214 entries with bilingual examples and 43 Android-related journeys are associations with test evidence, not final approval. The 12 Web-only journeys are listed for traceability.

All rendered images use synthetic test data. The emulator inventory was checked, but no preinstalled target could be tied to this revision and confirmed as an isolated demo. Physical Android, TalkBack, live keyboard and merchant qualification remain outstanding. Assistant #44 is separate. No distribution or activation is approved.

To verify file integrity, run `sha256sum -c SHA256SUMS` at the extracted root. The original main and supplement manifests are also included.
