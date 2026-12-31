# Small Trader Android · bilingual review

[Android #43](https://github.com/Bassamalsaqqa/small-trader-android/pull/43) at [1c88b512](https://github.com/Bassamalsaqqa/small-trader-android/commit/1c88b5124a8c96dd75666a6e8ec3415f8f0da5b2). All examples use synthetic data. Review is open. This snapshot excludes Assistant #44.

- [Main report](main/README.md) covers 551 candidate frames, 169 journey captures, 20 filter captures, timing and comparison limitations. See [coverage](main/ANDROID.csv) and [journeys](main/JOURNEYS.csv).
- [Supplement](supplement/README.md) includes 84 tests. Use [the scene list](supplement/SCENES.csv) to find matching Arabic and English images and read the scope of each test. [Mappings](supplement/MAPPINGS.csv) distinguish component captures from full workflows.
- [Download this evidence branch](https://github.com/Bassamalsaqqa/account/archive/refs/heads/evidence/android-1c88b512.zip) and open main/comparison/index.html locally for the comparison gallery. From each of the main and supplement directories run `sha256sum -c SHA256SUMS` to verify its files.

Only 276 of 316 historical targets have baseline coverage. A matching repeated capture establishes reproducibility. Prototype fidelity, physical device behavior and merchant acceptance still require separate review.
