# Offline performance evidence summary

Offline, standard-library tooling for summarizing already-collected sanitized observations. No application requests, database access or performance qualification are performed.

## Proven gap and bounded scope

`docs/evidence/refinement-a1/PERFORMANCE.md` describes three sequential page samples and one sample for actions; `performance-baseline.json` retains raw per-sample wall/SQL/server metrics. `docs/evidence/release-b1/performance.md` describes means of two warm samples and explicitly excludes its temporary collector from source. These historical reports candidly disclose their limits. The committed `tools/release/AccountQualificationRunner.php` orchestrates correctness qualification, not latency statistics. `tests/Feature/Search/SearchableSelector10kPerformanceTest.php` exercises bounded search against synthetic data, not input-to-visible timing.

This tool fills only the offline summary/reproducibility gap: reusable descriptive nearest-rank p50/p95, exact sample counts, missing measurements and declared source/environment metadata. It consumes the existing `samples` array shape. It does not replace the existing tests or collect new requests. Root should check for overlapping tooling introduced by the current sole writer before applying.

## Usage (Python 3.10+, standard library only; tested here on 3.13.5)

From `tools/performance/`:

```bash
python3 -B -m unittest -v test_summarize
python3 -B summarize.py test-only-evidence.json test-only-context.json
```

The second command intentionally exits **1**: synthetic tiny samples are insufficient, an error and missing duration are retained. Its numbers are TEST ONLY, not observations of the app. There are no chart, benchmark, production or passing-target claims.

From the repository root:

```bash
python3 -B tools/performance/summarize.py /private/run/evidence.json /private/run/context.json
```

Save stdout externally if desired, preserving the process exit code. The tool only reads its two inputs and writes JSON to stdout; it does not overwrite them. Malformed inputs exit **2** and emit a generic, payload-free error to stderr; no partial report. Exit **1** means declared evidence has issues (insufficient successful observations, missing metric/provenance, unknown cache, or any error). Exit **0** means those mechanical checks found no issue; it **never means a performance budget passed**, provenance was independently verified, or Phase B is complete. No automatic acceptance budget or speedup comparison exists.

## Input contract

`evidence.json` is an object containing `samples`, an array. Every row needs HTTP `status` (100..599), explicit boolean `ok` for non-HTTP observations, or a truthy `error` indicator. HTTP status >=400, `ok:false`, or a truthy `error` marks failure even if other fields indicate success. **Collectors must set `ok:false` for login redirects, 200 error envelopes, stale/missing results, cancelled requests or unusable content**; the summarizer cannot infer business success. Do not infer usable content from HTTP 200. Retain every attempted sample, including timeout rows with null durations.

Only a selected allowlisted metric is read from each row (see `METRICS` in the script). Metrics must be finite nonnegative JSON numbers or null/missing; booleans and numeric strings are rejected. These are measurement values, never economic values. Missing duration is not zero and is not imputed from a timeout threshold. Keep timeout threshold/procedure in sanitized protocol documentation.

`context.json` has integer `schema_version:1`, optional integer `minimum_samples` (default 60, cannot lower), `provenance`, and nonempty `groups`. The minimum is a reporting floor inspired by the owner's Phase B example, not proof that a sample is representative or statistically conclusive.

Provenance string keys: `source_sha` (full lowercase 40-char SHA), `source_state` (e.g. clean or exact private diff identity), `environment` (`lab`/`field`), `runtime`, `database` (actual version), `build` (identity/digest), `device`, `network`, `cache_protocol`, `dataset` (safe fixture identity/counts/history/1/10/100-line coverage), `order_protocol` (randomized/matched procedure and safe manifest identity), and `captured_at` (UTC interval). Missing/blank fields produce issues; remaining strings are **collector declarations**, not verified facts. No git, host or environment introspection is performed. A SHA alone cannot establish the measured tree. Never fill unknown values with invented facts; omit and disclose. Field samples must be kept separate from lab samples; p50/p95 here do not replace field Web Vitals p75 methodology.

Each group requires:

- `id`: unique safe label (`A-Z`, `a-z`, `0-9`, `.`, `_`, `-`, max 100 chars); no URLs/party identifiers.
- `cache`: explicit `cold`, `warm`, or `unknown`; sample number is never used to guess it.
- `metric`: one supported measurement key, in its named units.
- `boundary`: concise sanitized definition of start/end and success, e.g. `tap to usable results including debounce/render`; distinguish protocol wall time from actual browser interaction.
- `indices`: zero-based indices into the raw `samples` array, exactly once across all groups. Empty groups explicitly represent planned but absent measurements. Unassigned, duplicate or invalid indices are rejected so failures cannot silently disappear.

Use one invocation per homogeneous source/run/environment/network/device/dataset/scenario. Declare separate operation/cache groups; do not pool desktop/mobile, variants, line counts, full loads/navigation swaps or HTTP-only/browser timing. For more than one metric, rerun using a separate context selecting that metric while still assigning all rows. Planned operation/cache coverage must be explicitly declared (including empty groups); the tool cannot discover omitted experiments. Historical A.1 labels contain search text: do **not** copy raw operation/path strings into context. Historical samples have inadequate sizes/provenance for current Phase B acceptance; this tool does not repair that evidence.

## Statistics, retention and privacy

`all_observed` includes every measured duration including failures; `successful_observed` includes only measured successful attempts. Both report count/min/p50/p95/max, using sorted value at `ceil(p*n)-1`, null when empty. There is no interpolation, trimming, first-sample discard, outlier filter or warmup exclusion. Successful timed count must meet the minimum independently per group. All rows remain in `samples` with raw index, status, error flag and measured value, including missing values and outliers. Sparse p95 is descriptive and explicitly flagged, not an acceptable target result. No confidence intervals or significance claim.

Raw input and context byte SHA-256 hashes bind the summary to the exact files. Keep both original inputs beside the report in the private evidence record: the summary deliberately does **not** copy arbitrary raw fields or raw error messages. These hashes are not authenticity proofs. Use sanitized error codes in the private raw file rather than payloads, stack arguments, SQL bindings, tokens, names, amounts, phone numbers or URLs with record IDs. Allowlisted provenance/boundary strings are echoed as supplied and must also be sanitized. The script is not an arbitrary-text redaction service. Unknown source row fields are never echoed. No private artifact is automatically published.

## Scope

This tooling is outside application runtime and CI. Run its standalone self-tests after changes. Application, browser/device and release qualification remain separate gates.
