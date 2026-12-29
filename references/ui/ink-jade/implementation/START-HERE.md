# Small Trader · approved Ink & Jade v2 implementation

**29 December 2026 · Owner approved the visual prototype for full implementation.** Deliver the real web application and native Android application on reviewable branches. Preserve the reference exactly. The design approval covers presentation and interaction. Merging, publishing, distribution, production changes and feature activation are separate decisions.

**ابدأ من النموذج المعتمد.** افتح فاتورة البيع وجرّب البحث والدفع الجزئي. راجع حالة التركيز ورسائل الخطأ على الهاتف. المطلوب تنفيذ التصميم في جميع شاشات الويب وأندرويد مع الحفاظ على الحسابات والصلاحيات والميزات المتاحة حاليًا.

## Start in two minutes

1. Open the reference first, in Arabic and English. Compare the sales invoice, phone Fields tab, dashboard and payment. Try the inputs, Back and review. Keep this copy unchanged.
2. Assign one product writer per isolated worktree and an independent reviewer. Read [Web](agents/WEB.md), [Android](agents/ANDROID.md) or [Review](agents/REVIEW.md) plus [the exact visual rules](design/FIDELITY.md).
3. Before editing, capture the real product baseline and inventory the missing or conditional variants. Use synthetic data only. Refresh both GitHub issues and current product heads. Coordinate existing work.
4. Implement shared primitives, then the complete first merchant workflow. Compare and repair it immediately. Continue across every supported feature and state, including areas absent from the demo. Do not treat the first slice as a stopping point.
5. Fill a working copy of [WEB.csv](coverage/WEB.csv) or [ANDROID.csv](coverage/ANDROID.csv) and [JOURNEYS.csv](coverage/JOURNEYS.csv). Follow the [capture and comparison instructions](checks/README.md). Submit evidence and independent review with each PR.

## Where the approved files live

| You have | Reference location |
|---|---|
| Extracted ZIP | Open reference/index.html or reference/gallery.html. Styles, JS, four font weights, licence, contrast table, design specification, two approved JPEG previews and tokens sit alongside them. Extract the complete ZIP first. |
| Read-only GitHub checkout | In references/ui/ink-jade/ open index.html or gallery.html, one folder above implementation/. Keep the checkout intact for the existing font paths. CSS and JS are embedded. Read Small-Trader-Design.md and tokens.json there. |
| Original frozen reference | [Approved GitHub revision 23e7c9b9](https://github.com/Bassamalsaqqa/account/tree/23e7c9b9fd3390f1f8489841274dd57895e8cc05/references/ui/ink-jade). The implementation kit adds companion files and leaves those four reference files untouched. |

| Inspect | Append to the local file |
|---|---|
| Counter and navigation | index.html#ar/home |
| Populated invoice | index.html#ar/edit/sale/example |
| Inline lookup | index.html#ar/edit/sale/search |
| Purchase | index.html#en/edit/buy/example |
| Collection and validation | index.html#ar/detail/INV-1048/payment and index.html#ar/detail/INV-1048/error |
| All field states | gallery.html#ar/fields and gallery.html#en/fields |
| Tokens and live controls | index.html#ar/design |
| Drawer and report comparisons | gallery.html#ar/menu |

## Files and ownership

- design/ink-jade.css and design/fields.css supply web variables and an opt-in filled field example. design/InkJade.kt supplies native light and proposed dark mappings and field state resolution. Adapt these at the product’s current theme boundary and compile there. Keep one authoritative definition per platform. These are integration sources, never bulk-copy instructions.
- design/icons.svg contains the approved vector paths as named symbols, e.g. `<svg width="20" height="20" aria-hidden="true"><use href="icons.svg#bill"/></svg>`. Use existing icon helpers or convert the source paths for Android. Match the 24-unit viewBox, 1.8-unit stroke, round caps and joins. Directional arrows follow locale. design/shop.svg belongs inside the sales metric only. Preserve aspect, anchor it to the logical end, fade the inward edge and mirror horizontally in LTR. Do not cover text.
- checks/fixture.json contains the bilingual presentation fixtures, eight products, thirteen documents, account displays and draft arithmetic. Values are synthetic. Match the reporting basis, do not substitute the sample ledger for application logic.
- checks/ contains the local screenshot generator, measurement audit, exact PNG comparison, interactive report template, self-test and evidence register checker. Every register starts OPEN. Test inventories are planned work, never test results.
- [Account #150](https://github.com/Bassamalsaqqa/account/issues/150) and [Android #42](https://github.com/Bassamalsaqqa/small-trader-android/issues/42) are the tracking issues. Keep the actual implementation in the respective product PRs. Keep the kit, comparison outputs, agent prompts and synthetic records out of main.

## Definition of done

One design across all authorized pages, states and dialogs. Zero unexplained visual differences. No application-drawn input border, underline, focus ring or shadow. Preserve visible focus, native system accessibility and functional controls. No clipped amounts, obstructed actions, missing workflows, duplicate submissions or reduced business safeguards. The exact objective for equivalent rendering is zero changed pixels. Required platform differences get an explicit independent review with evidence.

Provide before, target, after and difference evidence, baseline and head SHAs, actual tests, receipts, performance, open issues, physical-device gaps and next steps. No approval by screenshot alone. Never merge the reference branch, self-approve the evidence or release anything under this task.
