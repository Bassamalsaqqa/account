# Small Trader Android · bilingual review

[Android #43](https://github.com/Bassamalsaqqa/small-trader-android/pull/43) at [df521289](https://github.com/Bassamalsaqqa/small-trader-android/commit/df5212895cbcd8fd281a008f7858b6ea97dafcc4). Synthetic data only. This packet excludes Assistant #44.

- [Main report](main/README.md) covers 551 candidate frames, 179 journeys, 20 filters and 40 timing trials. See [coverage](main/ANDROID.csv) and [journeys](main/JOURNEYS.csv).
- [Supplement](supplement/README.md) covers 84 tests. [Scene definitions](supplement/SCENES.csv) link 107 bilingual pairs. [Mappings](supplement/MAPPINGS.csv) distinguish individual components from complete workflows.
- [Download ZIP](https://github.com/Bassamalsaqqa/account/archive/refs/heads/evidence/android-df521289.zip) and open main/comparison/index.html locally. Verify each directory separately with `sha256sum -c SHA256SUMS` inside main and supplement.

Home journey images use 320×720 dp. Picker tests use 320×648 dp at 200% text with programmatic scrolling and a tap. Supplemental tests use swipes at 390×844 dp and check a 320×648 dp Home component without a separate screenshot.

The independent review of eight supplemental pairs found the earlier invoice, account identity, expense and duplicate capture issues resolved for these scenes. Earlier content is partly above the viewport in the scrolled English collection and expense scenes. Full design acceptance, physical devices, TalkBack, software keyboards and merchant trials remain open.
