# Reproduce the visual comparisons

Run these development tools outside production and outside both app bundles. Use the ZIP root or the complete GitHub reference checkout. The offline copy reads ../reference/index.html. In the reference branch the runner locates ../../index.html and the repo's local fonts. Use a disposable directory with a clean working checkout and no production information. Keep local captures private to the task. Review all scripts before use.

## 1 · Prepare

Use the project's Node 24 environment. Copy this checks directory together with its surrounding reference files to a writable QA location. Use an approved Playwright Chromium installation with local fonts. The isolated package declares exact versions. Keep its lockfile with QA evidence. If the installed QA environment has a different Playwright release, pin one supported version there and recapture both sides with it. No dependency belongs in either product.

```bash
cd checks
npm install --ignore-scripts
npx playwright install chromium
node selftest.cjs
node capture.cjs --list
OUT=expected-smoke node capture.cjs --smoke
OUT=expected node capture.cjs
```

Smoke generates 20 frames. The full plan has 32 states × two languages × nine viewports, excluding two phone-only states at five larger widths, for 556 cases. The capture runs locally from a file. It uses light theme and a scale of 1 with reduced motion, hidden caret and fresh fictional data per frame. Require loaded IBM Plex fonts, correct direction, ready content and no sideways page overflow. The manifest lists all intended cases. Failed captures and style warnings remain in issues.json. Inspect and surface issues instead of deleting them. On a constrained worker run serially. A capture folder must be new.

## 2 · Render the application with equivalent data

Use the product’s own authorized test harness with a disposable business. Seed the named values from fixture.json through test factories or component fixtures. Prices are decimal strings. Snapshot balances and stock are expected display values. Replaying historical invoices on top of those balances would count them twice. Never seed a persistent company, fabricate historical posting, replace real user settings or add mock production routes.

For each supported scene match the manifest's language, locale, time zone, CSS viewport, DPR, business date, font files, engine, scrollbar policy and initial scroll. Use the same app mode, clean state and relevant grants. Reach the state through real UI actions. The state key identifies a desired presentation and is not an application URL. Adapt to the product’s auth, identifiers, layouts and test setup. Keep a simple mapping of scene key → actual test URL or component → role → evidence. Use the following in a local Playwright test after navigation, data readiness and explicit application assertions.

```js
// These paths resolve in your test runner. Create the output folder first.
const audit = require('/absolute/path/to/checks/audit.cjs')
const fs = require('node:fs')
const path = require('node:path')
await page.evaluate(async () => {
  await document.fonts.ready
  await new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done)))
})
const measured = await page.evaluate(audit)
fs.writeFileSync(path.join(out, key + '.json'), JSON.stringify(measured, null, 2))
await page.screenshot({ path: path.join(out, key + '.png'), fullPage: false,
  scale: 'css', animations: 'disabled', caret: 'hide' })
if (measured.overflow || measured.fields.some(f => f.problems.length)) {
  throw new Error(key + ' needs visual inspection')
}
```

Use simple file names such as sale__ar__1363x936.png. A blank or missing field is a failure even when no border warning fires. Assert expected field counts and state colours separately. The audit inspects input styles, direct wrappers, nearby compact containers and pseudo-elements, and records selected layout geometry. It cannot see every decorated ancestor, bitmap, IME or clipped character. Inspect in the actual UI. Run separate full-page and scrolled-bottom evidence for long pages. Recheck browser zoom, native picker, autofill, input error, real font scaling and soft keyboard.

## 3 · Compare without hiding defects

```bash
node compare.cjs expected actual review-web
node compare.cjs native-approved native-candidate review-android
```

The tool compares all RGBA channels in same-sized, 8-bit PNG screenshots. Keep each run in its own flat directory. Never use the compressed presentation JPEGs as pixel baselines. Open the resulting index.html locally and switch between Reference, Build, Overlay and Difference. Use Actual size for 1:1. Results include changed count, peak channel difference and the bounding rectangle. A changed pixel, size change, missing or extra capture, or open capture issue returns 1. Tool failure returns 2. Exact returns 0. Different account names, legal text, OS-specific controls, access scopes and demo-only controls can legitimately prevent whole-frame equality. Keep the original difference and document its cause. For these regions compare equivalent cropped components and measured anchors as additional evidence. Do not auto-accept variance or silently filter missing cases.

Verify the first native light baseline manually against the responsive reference, including shapes, hierarchy and amount alignment. Have a second reviewer approve the native frame before using it. Use the approved native environment for subsequent exact regression comparisons. Group different OS, density, orientation, locale, font, theme and scale separately. A web capture cannot serve as Android proof.

## 4 · Close the inventory

Copy coverage/ into your own evidence folder. Keep the source immutable. Add extra routes, dynamic variants, reports, dialogs or destinations that discovery uncovers and give each a distinct ID. Use one completed copy per platform and a stable evidence name or link for each language. Run from checks/.

```bash
python3 coverage.py Web ../completed-web
python3 coverage.py Android ../completed-android
```

PASS requires both evidence columns, the actual outcome or deviation and the reviewer. EXCLUDED requires an independently checked reason and evidence for both language contexts, such as a held capability or verified redirect. OPEN, BLOCKED and FAIL remain unresolved. The checker only verifies the register's structure and completion. Reviewers must inspect the files, test results, exclusions and new omissions. No screenshot score proves permission, correct posting, recovery or usable touch targets.
