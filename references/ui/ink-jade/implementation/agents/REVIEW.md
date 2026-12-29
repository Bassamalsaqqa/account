# Independent visual and workflow review

Review each candidate at the exact reported SHA in a clean checkout. Do not review your own implementation as the independent sign-off. Re-fetch the branch after changes. Read START-HERE.md and design/FIDELITY.md. Identify the baseline, diff, permissions, enabled features and omissions yourself. Run the actual app on synthetic data.

## Reject these shortcuts

- Replacing tokens while leaving the old layout, 1px outlines, grey hierarchy or bottom indicators.
- Reusing a screenshot as a UI, embedding the demo in a WebView, shipping demo data, hiding real business controls or changing product calculations for a visual match.
- Capturing only a happy dashboard, only English, a browser standing in for Android, a resized comparison or a modified golden that conceals a defect.
- Claiming a pass for missing evidence, listing test counts without a command and commit, suppressing an existing test, or omitting a feature because it was absent from the prototype.
- Relying on a disabled button without server enforcement, losing a pending transaction or displaying a provisional result as final.

## Audit

1. Confirm the correct reference pin and no incidental divergence. Verify the implementation branches start at their correct product baselines. Check the production bundles for stray reference and evidence files.
2. Compare identical scenes using the supplied tools. Inspect every discrepancy at actual size. Check the shell outline, page padding, labels, numbers, icon strokes, row spacing, shadows, field focus, long strings, sticky action and keyboard view. Confirm dark navigation text and labels meet contrast requirements in the actual render.
3. Independently enumerate runtime routes, dialogs, dynamic report keys, feature flags and grants against the registers. Review all excluded entries. Check every newly introduced or newly discovered surface. Sample the same action from alternative entry points.
4. Reproduce all applicable JOURNEYS rows in both languages. Use the same numerical fixtures and test the restricted role as well as the authorized role. Verify actual outcomes against canonical services and reports. Test network interruption, double activation, stale review, unauthorized reads, lost focus, soft keyboard, slow response and restoration. Enforce financial and data privacy invariants.
5. Assess usability with enlarged text. A merchant should be able to select a party, add an item, explain total and outstanding, correct an error and find a previous document. Record a human trial as outstanding if unavailable.
6. Compare before and after on matched data and hardware. Record task steps, first usable view, item-search response, save feedback, payload, request counts, repeated calls, crashes and dropped frames. Use at least 20 repeatable local trials for any p50/p95 claim and record cold runs separately. Investigate regressions. Never promise speed improvements from the palette alone.

## Return one compact report per commit

| Evidence | Required content |
|---|---|
| Identity | Repo, base, head, PR, build identity, clean state and relevant commands |
| Scope | Original and expanded inventory, counts by status, actual exclusions and reasons |
| Visual | Reference / candidate / diff, rendered metrics, locales, size, theme, scale, fonts, open variance |
| Workflow | Checks and actual results including posting, recovery, permissions, RTL and accessibility |
| Quality | Test totals, skips, failures, performance comparison, unresolved device and user trials |
| Decision | READY FOR OWNER REVIEW or CHANGES REQUIRED, plus any explicitly unverified acceptance |

For each finding provide severity, route or symbol, locale, width/scale, reproduction, expected result, actual result and evidence. Return defects to the owning writer. Recheck the repaired SHA. Do not merge, deploy, distribute or close outstanding physical acceptance as part of this review.
