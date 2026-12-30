# Web performance

The hosted runner compared the main baseline and the review candidate in alternating order on the same machine. Each language and width has 20 paired trials. Times are milliseconds, including fonts and two animation frames for page readiness. Search includes the application debounce. The cold and warm navigations used a disposable local server. These measurements do not predict performance on a merchant’s network.

[Builds and exact commits](../web152/environment.json) · [Runner](../tools/paired.cjs) · [Resource sizes and hashes](assets.json)

## Cold navigation

[Raw observations](trial.json) · [Summary](trial-summary.json)

| Locale | Width | Baseline median | Candidate median | Baseline p95 | Candidate p95 | Median paired change | Slower pairs of 20 |
|---|---:|---:|---:|---:|---:|---:|---:|
| AR | 390 | 195.5 | 196 | 213 | 213 | 1 | 12 |
| AR | 1363 | 196 | 213 | 246 | 230 | 16 | 12 |
| EN | 390 | 196 | 196.5 | 197 | 213 | 9 | 11 |
| EN | 1363 | 183.5 | 196 | 213 | 229 | 16 | 16 |

## Warm navigation

[Raw observations](warm.json) · [Summary](warm-summary.json)

| Locale | Width | Baseline median | Candidate median | Baseline p95 | Candidate p95 | Median paired change | Slower pairs of 20 |
|---|---:|---:|---:|---:|---:|---:|---:|
| AR | 390 | 185 | 196 | 201 | 214 | 9 | 15 |
| AR | 1363 | 179 | 196 | 196 | 228 | 16.5 | 15 |
| EN | 390 | 179.5 | 179.5 | 196 | 196 | 0 | 8 |
| EN | 1363 | 189.5 | 197 | 210 | 210 | 4 | 13 |

## Product search

[Raw observations](search.json) · [Summary](search-summary.json)

| Locale | Width | Baseline median | Candidate median | Baseline p95 | Candidate p95 | Median paired change | Slower pairs of 20 |
|---|---:|---:|---:|---:|---:|---:|---:|
| AR | 390 | 291 | 295 | 294 | 299 | 4 | 16 |
| EN | 1363 | 287 | 294 | 293 | 297 | 6.5 | 19 |

## Transfer in bytes

The browser recorded transfer sizes on loopback. The app served uncompressed JS and CSS in this test. Gzip sizes below are estimates at level six and exclude headers. No production measurements were taken.

| Locale | Width | Baseline | Candidate | Change |
|---|---:|---:|---:|---:|
| AR | 390 | 892,331 | 936,803 | +44,472 |
| AR | 1363 | 968,567 | 1,013,039 | +44,472 |
| EN | 390 | 887,342 | 931,785 | +44,443 |
| EN | 1363 | 963,578 | 1,008,021 | +44,443 |

| App asset | Raw change | Gzip change |
|---|---:|---:|
| .css | +32,984 | +6,412 |
| .js | +1,422 | +518 |

The largest transfer increase is in shared CSS. Checkout layout, field styling, financial states and narrow-screen rules are included in this bundle. The change retains the current loading model. A timing or payload increase is recorded as remaining overhead.

[Android benchmark methodology and separate results](../recheck/README.md)

## Measuring the extra transfer

Each cell is a median across 20 cold visits. Values include the resource timing header allowance. The page requests the same three font weights on each mobile build and four on each desktop build. All font files match the baseline byte for byte. The earlier mobile load of one additional weight did not recur.

| Language and width | HTML change | CSS change | JS change | Font change | Other | Requests before and after | HTML duration before and after, ms |
|---|---:|---:|---:|---:|---:|---:|---:|
| AR 390 | +10,066 | +32,984 | +1,422 | +0 | +0 | 8 → 8 | 133.5 → 138.0 |
| AR 1363 | +10,066 | +32,984 | +1,422 | +0 | +0 | 9 → 9 | 140.0 → 154.0 |
| EN 390 | +10,037 | +32,984 | +1,422 | +0 | +0 | 8 → 8 | 135.0 → 137.5 |
| EN 1363 | +10,037 | +32,984 | +1,422 | +0 | +0 | 9 → 9 | 139.5 → 141.0 |

Resource durations overlap. Median changes may not add up exactly to the difference between total medians. Font readiness and animation frames are part of the page-ready test. These observations do not attribute the timing difference to one resource.
