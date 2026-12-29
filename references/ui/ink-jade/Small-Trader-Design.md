# Small Trader · التاجر الصغير
## Ink & Jade · v2 · Visual system and implementation brief · 29 December 2026

A shopkeeper should recognise the current workspace, find the next action and read the amount due without needing to learn accounting vocabulary. Apply this direction across the existing web and Android products. This is a presentation change. Keep current permission checks, server decisions, supported workflows and recovery behaviour.

### Start with the reference

Open `index.html` in a browser. Open `gallery.html` for four sets of phone layouts. Each phone runs independently. EN mirrors the layout. Choose **الحقول / Fields** in the gallery for the idle, focused and invalid examples side by side. The design guide in the sidebar opens working examples of search, destructive confirmation, validation, payment and sync feedback. The sample store resets on reload. Use only fictional data.

| Task | Starting fragment on index.html | Expected result |
|---|---|---|
| Inspect the counter | `#ar/home` | Net sales and net purchases follow the period. Customer balances cover all dates. Cash, bank and cheques stay separate. |
| Sell | `#ar/edit/sale/example` | Three lines total 172.00 ILS. One discount of 2.00 leaves 170.00. Partial and 100.00 are selected in this example. Check the balance, review and confirm. The new invoice shows 70.00 due. |
| Pay a supplier | `#ar/edit/buy` | Search الريان, select ST-308, choose جزئي, enter ٣٠٫٥٠ and review. The 68.00 purchase shows 37.50 due. |
| Collect on an existing invoice | `#ar/detail/INV-1048/payment` | 480.00 outstanding and 100.00 entered yield 380.00 remaining. Cancel leaves 480.00 due. |
| Fix an amount | `#ar/detail/INV-1048/error` | 500.00 is too high for 480.00 due. The typed amount remains editable. Enter ١٠٠٫٥٠ and check for 379.50 due. |
| Search in place | `#ar/edit/sale/search` | Type اقلام and choose ST-303 with Enter. Its quantity becomes 3. The total is 188.00, paid 100.00 and remaining 88.00. |
| Return to a result | `#ar/home` | Open net sales, search الندى, choose دفع جزئي and open INV-1048. Go back. The date, query, filter, list position and focus on INV-1048 must persist. |
| Read the statement | `#en/party/s0` | Match the party total to individual invoices in the same currency. |
| Find a product | `#ar/stock` | Search ST-304. The code, unit price and stock warning stay legible. |
| Inspect components | `#en/design` | Compare idle, focused, error and disabled controls, labels and enlarged text. |
| Inspect the phone menu | `#ar/home/drawer` | Dark drawer, selected destination and dismiss control remain distinct. |

The interactive sample covers representative workflows. Its demo storage, sample balances, whole-unit catalogue, simplified checkout and report export have no authority over the real ledger. The camera symbol demonstrates the search location. For real scanning use the existing camera path. Keep optional features and every permitted route, including those omitted from the sample. Never ship the sample data, gallery, demo controls, test date or prototype JavaScript.

### Visual contract

Use the semantic roles in [tokens.json](tokens.json). Map the values to the existing web theme and Compose theme. Keep one live definition per platform, with no copied palette per feature. The light theme is illustrated. The Android dark values are a proposed companion and need a native rendering pass. Keep Android theme selection intact. A new web dark mode is outside this change.

| Element | Treatment | Purpose |
|---|---|---|
| Navigation | Navy #102440, text #E0EBFA, selected #2558D8 and white bold label | Creates a fixed visual location at the logical start. Arabic puts it on the right. |
| Page and paper | Canvas #E3EBF4, white content, inset #EDF3FA, section band #D9E5F3 | Separate regions through filled surfaces and space. Remove unnecessary outer strokes and nested panels. |
| Input | #E4EDF8 with a persistent dark label, 12px radius and no edge lines | Use a continuous fill for all parts of a control, including icons, amounts and unit suffixes. |
| Copy | #112543 primary, #455C76 secondary | Keep instructions readable. Secondary copy may explain consequences or context. |
| Action | #194FC9 with white label, pressed #113DA3, secondary #D9E7FF with #153E8C | One dominant action per task or dialog. A new surface can replace the underlying primary action. |
| Dashboard | Jade sales, blue purchases, sand owed to us | Retain the labels, dates and counts. A receivable is a normal trading balance. Use the shop illustration only on the leading home metric, away from text. |
| Status | Text plus check, half-circle or clock on green, amber or lavender | Separate paid, partial and unpaid. Overdue requires a real due-date test and its own wording. Never imply an account is blocked. |
| Overlay | Dark navy scrim at 59%, white body, tinted header and footer | Keep the parent visible but inert. Use a single topmost task with its own title and exit. |

**Geometry.** Use a 4px spacing unit, 8px within tight groups, 12–16px between related controls, 16–24px between sections. Round fields by 12px and buttons by 10px, work surfaces by 16px and dialogs by 18px. Reserve pills for compact states. Keep shadows shallow and use them to separate elevation. Avoid a box around every row. Web desktop uses a 214–260px rail, 20–32px gutters and a reading width cap. The phone uses 12–16px gutters and a single content column. Grow heights with content. Let available width and text size decide when to stack.

**Type.** Reuse the bundled IBM Plex Sans Arabic family. Body and input text starts at 16px, routine labels and statuses at 14px, section headings at 18–20px and page headings at 24–30px. Use medium for actions, semibold for identities and bold for totals. Allow 1.5–1.65 line height for Arabic. Leave Arabic letter spacing untouched. Preserve text scaling. Use consistent 20–24px line icons with labels for common actions. Keep desktop controls compact and use at least 44 CSS px for web touch targets and 48dp on Android. Allow taps on the entire linked row while keeping real anchors and secondary actions independent.

**Numbers.** Use tabular digits. Isolate amount and currency together in LTR, including the minus sign. Align decimal columns consistently. Show two money decimals in screens, receipts, print and shares. Keep the canonical precision of prices, quantities, FX, taxes and intermediate arithmetic. Never convert accounting values to binary floats for display. Move the whole amount to a new row before clipping or splitting it. Prefer “لنا عند الزبون” and “علينا للمورّد” over an ambiguous signed balance. Show credit direction explicitly and keep currencies separate. A zero, a missing value and a value the actor cannot see are distinct.

### Field specification · applies across the product

No drawn edges around inputs in any app-controlled state. Remove outlines, underlines, strokes, inset shadows, rings, divider lines between icons and values, and separate suffix boxes. Use the same control for login, verification codes, global and inline search, dates, quantity, money, selects, notes, filters, dialogs, settings and administration. Preserve real focus and all native input semantics.

| State | Surface and content | Behaviour |
|---|---|---|
| Resting | #E4EDF8 with #112543 value, #445D79 hint, #365576 icon | Label above, 6px to value, 15px horizontal inset, minimum 48px or 48dp tall. Keep a visible text or icon cue when empty. Never rely on a tint alone to discover an editable area. |
| Hover | #D5E4F7 | Entire field responds. Never make a touch action depend on hover. |
| Focus or typing | #153F70 with white value, #DBE9FA hint and #FFDD87 caret | Switch the entire control including prefix and suffix. Keep the label outside. Text selection is #FFDC86 with #102440 ink. Ordinary keyboard focus must stay visible throughout editing. |
| Invalid | #FFE0E3 with #A12532 value | Add a visible icon and short correction under the field. Connect the explanation to the field. Keep the input and use the focus fill while editing. Never replace a failed price with zero. |
| Disabled | #EEF1F6 with #526781 ink | Remove action cues and mark disabled in semantics. Explain restrictions when helpful. Render static read-only facts as labelled text where possible. |
| Expanded | Focused field with a separate raised paper result list | Use the selected row fill with a clear current option, scroll the active option into view, and announce result count or no matches. Flip the list if necessary. |
| Increased contrast | #395D81 at rest, white value, gold focus with navy value | Respect user contrast settings. In forced colours allow system rendering, including its focus indicator. Keep magnification and text scaling. |

**Implementation.** On web apply styles to a shared field and its wrapper with focus-within, including autofill and validation. Replace the default ring only where the new focus indicator is present. Avoid a global outline reset. In Compose use the common filled control with all indicator colours transparent, a single shared container shape, and explicit text, selection and cursor colours for every state. Remove outlined variants and default bottom strokes. Preserve IME actions, TalkBack labels, errors, read-only semantics, paste, autofill and existing test tags.

**Contrast and discoverability.** Light field text measures 12.97 to 1, its hint 5.75 to 1 and focused text 10.62 to 1. The fill changes by 8.99 to 1 on focus. The idle tint has low contrast against white, so every editable area must also carry a legible label, value, hint or affordance. Check recognition with real merchants, empty fields, low vision, bright light and keyboard-only input. If the boundary is needed to identify a control, use the stronger filled treatment or add a clear, contrasting affordance. Verify rendered states before sign-off. The selected navigation label has its own white token even when Android primary buttons use dark ink.

### Reusable interaction rules

- **Navigation and menus.** Keep company, page and active group visible. Retain collapsed mode, expansion, scroll, URL, history and keyboard behaviour. Use a raised white action menu with a header only when context is needed, a selected fill and a separate destructive group. Give the mobile drawer the same dark background as the desktop rail. Preserve access to scan, global search, products, contacts and all authorised destinations. Keep native roots and deep links. A crowded phone bar moves lower priority entries to the drawer.
- **Forms and pickers.** Put labels above fields. Group warehouse, currency and due date closely. Use the existing inline searchable selector on roomy layouts, an anchored popup or short bottom sheet on phones. Keep the draft and totals visible where space permits. New party and scanner stay beside their fields. Match both languages, aliases, permitted phone numbers, product codes and exact barcodes. Handle stale results and no matches. Enter selects an option. Escape closes one layer. Return focus to the trigger or next line. Opening a picker must never submit a financial form.
- **Invoice workspace.** Lead with party and date, place warehouse and currency context underneath and keep items in a second work area. Show the unit price even in compact mode. Keep one applicable discount and the choices كامل / جزئي / آجل next to the balance. Expand only the necessary inputs and preserve the existing defaults and accounting rules. Distinguish the invoice total on navy, outstanding amount on jade tint and a single next action. On phones anchor the total and review action above the keyboard and safe area. Keep every last row and error reachable. The example uses a single confirmation. Preserve the existing review requirements for posting.
- **Tables and lists.** A single toolbar holds search and filters. Put headers on a filled strip. Use alternating white and #F3F7FB rows with aligned amounts. Avoid decorative grids. At narrow widths show identity, amount, state and reference first, with date and remaining available in detail. Preserve sorting, period, filters, search, pagination and scroll on system and in-app Back. Restore focus to the same row using its stable ID. If it has disappeared, focus the nearest result or empty state. Scope navigation state to the current user and business. Keep relevant shortcuts for PDF, edit, money and corrections. Avoid duplicate interactive trees.
- **Dialogs and sheets.** Use a 480–520px dialog for a short task. Put title and close control on a distinct header, the decision in the body and cancel plus a named action in the footer. Use a bottom sheet on a phone and a page for long work. Support back, Escape, focus containment and restoration, keyboard insets and scroll to error. Keep uncertain financial outcomes in the existing protected recovery path. Do not dismiss a pending operation into an editable duplicate. One deliberate confirmation is enough. Use a red action only for a destructive decision and describe the specific consequence.
- **Feedback.** Cover rest, hover, pressed, focus, selected, disabled, busy, empty, error, restricted, success, offline and unknown outcomes. For buttons, links and navigable rows use visible keyboard focus, for instance blue on white and gold on navy. Fields and quantity controls use a full fill change. Reserve space for pending feedback, preserve input, label the failed field and offer recovery. Toasts can acknowledge routine success. Keep important errors and unconfirmed outcomes persistent. Text and icon must carry every state. Keep colour changes around 120ms, disable transitions for reduced motion and never animate the shell geometry.

### Apply to every feature family

| Family | Required behaviour |
|---|---|
| Entry, account, recovery and workspace | One narrow task on the canvas. Make the company, user, language and next step explicit. Reuse the form treatment for challenges and errors. |
| Home, search and assistant | Keep period visible, distinguish current balances and surface the most common authorised actions. Suppress unavailable sections. Label assistant drafts as unsaved and keep the current read and draft limits. |
| Sales, purchases, quotes, receiving and returns | Mirror party, items, subtotal, one applicable discount, tax, total, payment and balance. Keep relevant dates, units, price overrides, FX and stock warnings. Preserve receipt selection and eligible return quantities. Show original, returned and remaining separately. |
| Documents and corrections | One consolidated summary of total, paid and remainder. Distinguish draft edits from corrections, reversals and returns. Preserve the history and existing confirmation and print routes. |
| People, supplier statements and opening debt | Name and direction first, amount by currency, recent activity and a contextual receipt or payment. Keep opening balances separate from revenue, expense and stock. No system-imposed credit ceiling or new warning. |
| Cash, bank, transfers, cheques, expenses and payroll | Name source, destination, direction, amount, account and effective date. Show only applicable cheque and allocation fields. Distinguish cash received, change, credit, remaining on the invoice and party balance. Respect attachment visibility. |
| Stock, warehouses, units, lots, labels and catalogues | Lead with item, code and available quantity in the right unit. Keep eligible warehouse, expiry, lot and movement context. Preserve scan and print. Never total unlike units. |
| Reports and exports | Start with a merchant question and show period, currency and reporting basis above the answer. Provide drill-down to supporting rows. Preserve authorised costs, reversals, returns, taxes, original currencies and export parity. Always expose the figures behind a graph. |
| Printing, receipts and public shares | White print surface, black text, legible state words, compact totals, no navigation or background dependency. Test A4, supported thermal widths, bilingual text, long values and page breaks. Retain revocation and access states. |
| Settings, profile, platform and support | Group settings by purpose. Show active section, saved state and print preview. Separate operator scope from merchant work and keep the support banner and exit visible. Preserve grants, plan state, read-only restrictions, problem reporting, version, audits and privacy. |
| Native Android and recovery | Preserve local-first capture. Clearly distinguish a local draft, waiting to sync, unresolved delivery and server-confirmed receipt. An unknown outcome must use the original recovery mechanism. Keep keyboard and system bars clear of totals. |

### Agent execution order

1. Read both repositories’ current instructions. Refresh actual branches, releases and open work. Use isolated worktrees with one writer each. Inventory enabled routes, roles, dialogs and Compose destinations against the existing workflow matrix. Use synthetic fixtures. Keep the previous baseline and reproducible captures.
2. Reconcile outdated visual guidance with this new direction. Update the existing sources of truth in place. On web start with `resources/css/app.css`, shared Blade components, app, platform, guest and mobile layouts, then the dashboard, table and mobile styles. Retain Laravel, Livewire, Alpine and Tailwind. On Android start under `app/src/main/java/com/example/ui/` with `theme/Color.kt`, typography, `CommonComponents.kt`, `StitchComponents.kt`, selectors, shell and navigation. Keep Compose native.
3. Deliver a complete first set in both languages covering home, sale, purchase, invoice list, receipt, payment, search and recovery. Compare the same fixture before and after. Then migrate remaining families using the same controls. Retire obsolete visual overrides only after checking consumers.
4. Verify web at 320, 360, 390, 768, 1024, 1366 and 1440 CSS px, with keyboard and 200% browser zoom. Verify Android at 360dp and tablet width, font scales 1.0, 1.5 and 2.0, both themes, TalkBack and keyboard shown. Test long mixed-script names, negative amounts, 12,345.67 ILS, Arabic numerals, empty and restricted roles, stale drafts, cancellation and lost responses. Report actual failures and any untested devices.
5. Add a regression test across normal, hover, focus, error, autofilled and disabled states, with zero field border widths, zero visible outline, zero inset or outer shadow, no underline and a clear full-fill focus change. Check both wrapper and control, including fields in portals and dialogs. Respect OS forced colours. Include corrected input, returning from a filtered invoice and the last phone row above the keyboard. Test visual contrast on rendered surfaces including overlays, disabled and active states. Measure task steps, focus, input response, p50 and p95 latency, payloads and query counts before and after on matched fixtures. Retain current financial, authorisation, sync, integration, build and regression checks. No second UI framework, extra runtime service or new query per row.
6. Return reviewable PRs with the commit, screen coverage, screenshots, test results, measured changes and known gaps. Keep deployment, merging, database changes and APK distribution separate. No automatic release is authorised by this design request.

### Reference notes

The examples use fictional records, a single currency and a fixed date. The illustration is an original inline vector. The app’s bundled IBM Plex Sans Arabic font includes its licence. The mobile gallery demonstrates responsive reference layouts. It does not certify a native build.

- [Frappe UI accounting shell](https://ui.frappe.io/) informed grouped navigation and list structure.
- [Daftra Arabic invoice terminology](https://docs.daftra.com/tutorial/عرض-قائمة-الفواتير-بالحساب/) and [Zoho Books filters](https://www.zoho.com/au/books/kb/invoices/filter-inv.html) informed the list toolbar.
- [Mohamed Gamal’s invoice study](https://dribbble.com/shots/26023985--Invoice-Management-Dashboard) informed status comparison and density.
- [Figma token guidance](https://www.figma.com/resource-library/design-tokens/) and [Stitch DESIGN.md](https://blog.google/innovation-and-ai/models-and-research/google-labs/stitch-design-md/) informed the handoff.
- [W3C dialog guidance](https://www.w3.org/WAI/ARIA/apg/patterns/dialog-modal/), [combobox guidance](https://www.w3.org/WAI/ARIA/apg/patterns/combobox/) and [WCAG 2.2](https://www.w3.org/TR/WCAG22/) inform keyboard and contrast acceptance.
