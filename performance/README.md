# Web performance

The hosted runner compared the main baseline and the review candidate in alternating order on the same machine. Each language and width has 20 paired trials. Times are milliseconds, including fonts and two animation frames for page readiness. Search includes the application debounce. The cold and warm navigations used a disposable local server. These measurements do not predict performance on a merchant’s network.

[Builds and exact commits](../web152/environment.json) · [Runner](../tools/paired.cjs) · [Resource sizes and hashes](assets.json)

## Cold navigation

[Raw observations](trial.json) · [Summary](trial-summary.json)

| Locale | Width | Baseline median | Candidate median | Baseline p95 | Candidate p95 | Median paired change | Slower pairs of 20 |
|---|---:|---:|---:|---:|---:|---:|---:|
| AR | 390 | 195 | 195.5 | 196 | 212 | 16 | 14 |
| AR | 1363 | 195 | 211 | 227 | 228 | 16 | 14 |
| EN | 390 | 195 | 195 | 203 | 212 | 6 | 12 |
| EN | 1363 | 179 | 195 | 196 | 212 | 16.5 | 19 |

## Warm navigation

[Raw observations](warm.json) · [Summary](warm-summary.json)

| Locale | Width | Baseline median | Candidate median | Baseline p95 | Candidate p95 | Median paired change | Slower pairs of 20 |
|---|---:|---:|---:|---:|---:|---:|---:|
| AR | 390 | 173 | 169.5 | 191 | 202 | 4 | 11 |
| AR | 1363 | 172 | 172 | 189 | 204 | 1 | 11 |
| EN | 390 | 173 | 172 | 173 | 173 | 0 | 6 |
| EN | 1363 | 177 | 185 | 180 | 188 | 7.5 | 17 |

## Product search

[Raw observations](search.json) · [Summary](search-summary.json)

| Locale | Width | Baseline median | Candidate median | Baseline p95 | Candidate p95 | Median paired change | Slower pairs of 20 |
|---|---:|---:|---:|---:|---:|---:|---:|
| AR | 390 | 292 | 294 | 294 | 296 | 2 | 16 |
| EN | 1363 | 289 | 294 | 290 | 297 | 5 | 19 |

## Transfer in bytes

The browser recorded transfer sizes on loopback. The app served uncompressed JS and CSS in this test. Gzip sizes below are estimates at level six and exclude headers. No production measurements were taken.

| Locale | Width | Baseline | Candidate | Change |
|---|---:|---:|---:|---:|
| AR | 390 | 892,331 | 944,997 | +52,666 |
| AR | 1363 | 968,567 | 1,021,233 | +52,666 |
| EN | 390 | 887,342 | 939,947 | +52,605 |
| EN | 1363 | 963,578 | 1,016,183 | +52,605 |

| App asset | Raw change | Gzip change |
|---|---:|---:|
| .css | +39,901 | +7,642 |
| .js | +2,287 | +758 |

The largest transfer increase is in shared CSS. Checkout layout, field styling, financial states and narrow-screen rules are included in this bundle. The change retains the current loading model. A timing or payload increase is recorded as remaining overhead.

[Android benchmark methodology and separate results](../recheck/README.md)

## Measuring the extra transfer

Each cell is a median across 20 cold visits. Values include the resource timing header allowance. The page requests the same three font weights on each mobile build and four on each desktop build. All font files match the baseline byte for byte. The earlier mobile load of one additional weight did not recur.

| Language and width | HTML change | CSS change | JS change | Font change | Other | Requests before and after | HTML duration before and after, ms |
|---|---:|---:|---:|---:|---:|---:|---:|
| AR 390 | +10,478 | +39,901 | +2,287 | +0 | +0 | 8 → 8 | 131.5 → 134.0 |
| AR 1363 | +10,478 | +39,901 | +2,287 | +0 | +0 | 9 → 9 | 134.0 → 138.5 |
| EN 390 | +10,417 | +39,901 | +2,287 | +0 | +0 | 8 → 8 | 133.5 → 133.5 |
| EN 1363 | +10,417 | +39,901 | +2,287 | +0 | +0 | 9 → 9 | 130.5 → 136.0 |

Resource durations overlap. Median changes may not add up exactly to the difference between total medians. Font readiness and animation frames are part of the page-ready test. These observations do not attribute the timing difference to one resource.

## Per-request measurements

[Search calls, CPU time, fonts, warm cache and trial order](SEARCH.md) · [Date contrast and enlarged navigation](../measurements/README.md)
