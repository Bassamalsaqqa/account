# Browser timings and search requests

Web 105e0d29eff4311727d5a18cd9a112a053272b7f on the [same hosted worker](https://github.com/Bassamalsaqqa/account/actions/runs/52713284440) as the baseline. [Raw observations in trial order](profile.json) · [Measurement code](../tools/paired.cjs) · [Summary](request-profile.json)

The browser alternated the starting revision of each pair. It cleared the browser cache before each measured cold navigation and revisited the same page on the same origin for the warm sample. Both builds served content-hashed assets with the same [immutable cache rule](../tools/immutable.inc) in the private harness. The two navigation endpoints include font readiness and two animation frames. These are loopback measurements with synthetic records. Server latency, transfer and the browser work overlap.

| Language | Width | Revision | Cold median | Warm median | Warm bytes | Fonts | First byte median |
|---|---:|---|---:|---:|---:|---:|---:|
| ar | 390 | baseline | 195.0 | 173.0 | 160638.0 | 3.0 | 63.3 |
| ar | 390 | candidate | 195.5 | 169.5 | 171116.0 | 3.0 | 63.35 |
| ar | 1363 | baseline | 195.0 | 172.0 | 160638.0 | 4.0 | 65.8 |
| ar | 1363 | candidate | 211.0 | 172.0 | 171116.0 | 4.0 | 64.25 |
| en | 390 | baseline | 195.0 | 173.0 | 155649.0 | 3.0 | 64.3 |
| en | 390 | candidate | 195.0 | 172.0 | 166066.0 | 3.0 | 64.25 |
| en | 1363 | baseline | 179.0 | 177.0 | 155649.0 | 4.0 | 65.15 |
| en | 1363 | candidate | 195.0 | 185.0 | 166066.0 | 4.0 | 64.15 |

## Product search

A user focuses an empty invoice search field and fills a code. The harness times the first matching option. An empty browse call can occur before the exact query. The method counts distinguish that extra work even when the response times overlap. Chrome style and layout durations are measured within the current document. Timings are in ms.

| Language | Width | Revision | Searches | Empty lookups | Exact lookups | Median | p95 | Style median | Layout median |
|---|---:|---|---:|---:|---:|---:|---:|---:|---:|
| ar | 390 | baseline | 20 | 20 | 20 | 292.2 | 294.27 | 6.27 | 1.62 |
| ar | 390 | candidate | 20 | 0 | 20 | 293.82 | 295.54 | 9.84 | 1.64 |
| en | 1363 | baseline | 20 | 0 | 20 | 288.87 | 290.47 | 4.8 | 1.2 |
| en | 1363 | candidate | 20 | 0 | 20 | 294.18 | 296.99 | 10.89 | 1.51 |
