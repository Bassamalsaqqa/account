# Ink & Jade v2 · Visual acceptance

The owner has chosen this design. Implementation starts now. Keep the approved reference immutable. Compare rendered examples on the same operating system, engine build, fonts, locale, density and viewport. Follow the actual cascade and visible geometry when a summary token is rounded. The demo illustrates a fictional shop. Keep real grants, workflow prerequisites, accounting, posting, recovery, printing and device capabilities intact.

## Exactness by surface

1. **Direct matches.** For identical rendering conditions and fixture, target zero differing RGBA pixels. This applies to shared web component states and comparable screens. Compare full frames, then the exact regions to locate differences. A 1px displacement is a defect to investigate. Do not resize a reference, round a percentage to zero, accept an arbitrary tolerance or regenerate an expected image from the candidate.
2. **Platform adaptations.** An Android glyph rasterizer, system picker, IME, font scale, feature restriction or real business field may require a different frame. Match the named colour, icon silhouette, size in dp, text role in sp, logical edge alignment, spacing, hierarchy and interaction state. Document the observed difference with reason and evidence. Review the first native frame independently against the design, then freeze that exact native frame to detect subsequent drift. Never score a Chromium screenshot as native acceptance.
3. **Pages beyond the prototype.** Apply the closest recipe below. Record every new state. Capture a representative shape, get independent review and freeze it before using it as a baseline. An unmapped screen is an open requirement. Screenshots can be shared across inventory rows when the same evidence really covers them.
4. **Real content.** Never remove a critical control, change permissions, alter a financial label, force a fake date or give an assistant new capabilities to make a picture match. No sample tag, guide, gallery, debug widget, sample shop data or decorative camera affordance in production. Distinguish authorized variance from an accidental mismatch in the report.

## Dimensions at 100% with a 16px root

| Region | Approved treatment |
|---|---|
| Shell | Logical start rail, opposite edge for the working total. At 1450px and above use 260px, at 1251–1449 use 244px, at 1091–1250 use 213.6px. Up to 1090 switch to the drawer. Keep the existing user-selected collapsed option. Standard header minimum 76px, compact 65.6px. Page width cap 1536px including padding. |
| Canvas | #E3EBF4. White 16px-radius content surfaces, shadow 0 3px 12px rgba(34,63,96,.043). Gap 20px, gutter clamp(20px,2.4vw,42px). At 1250 and below use 16px gaps and 20.48px gutters. At 720 and below use 15.2px gaps and 16px gutters. At 380 and below use 12.16px gaps and 11.2px gutters. |
| Navigation | Ink #102440, text #E0EBFA, secondary #ADBFDB, 21.76px icon #BCD2EB. Current row #2558D8 with white label and icon, weight 600, minimum height 46.08px. Keep section and profile areas distinct. Desktop header white. Phone top and bottom navy. Drawer width min(320px,88%). |
| Typography | IBM Plex Sans Arabic 400/500/600/700 locally. Body 16px at 1.55, labels 15.36px at 1.6, H1 29.6px at 1.38, H2 19.52px, phone H1 24.8px and phone editor 22.4px. Keep Arabic letter spacing natural. LTR numbers within RTL, tabular, currency nonbreaking. |
| Fields | 12px radius, min 48px, 14.72px inline padding, label gap 5.76px. Ordinary amount input 18.4px / 600, dialog amount 23.2px. One background covers prefix, suffix and chevron. Use the focus treatment on the container. Preserve visible caret, text selection and OS high contrast. |
| Panels | First-level panels only. Use a section fill and spacing for subdivisions. Header #D9E5F3, tray #EDF3FA. Ledger heading #E2EAF4 over #304A68 text, item heading #DCE7F3 over #314C6D text. Alternating list #F3F7FB, hover #E1EDFC. Never draw a spreadsheet grid. |
| Invoice | Column gap follows shell. Summary width clamp(304px,26vw,372px), compact 300px at 857–1010 and 1091–1260. Items fill remaining width. Total strip #102E50, caption #DAEAFF, amount 28.8px bold. Settlement #F6F9FD, balance #D6F1E9 with #07564C. 136px quantity group with three independent targets. |
| Compact editing | Up to 856px use one column and a single fixed bottom total/action on navy. Use #70E6C8 with #092C42 for review. Hide the general app dock within this editor. Up to 720px stack party and date, keep unit price beside each item, quantity under the name and total on the opposite edge. Below 360px wrap unit price to its own row. |
| Dialog | 480px maximum standard width with 16px viewport clearance on each side. Radius 18.88px, max 90dvh. Scrim rgba(8,24,48,.59). Title band #E6EEF8, body white with 20.8px by 24px padding, footer #EDF3FA. On phones use a full-width bottom sheet, top corners 18.4px, max 92dvh. Respect insets and keyboard. |
| Search | Anchor to the trigger with a 6px gap and separate white elevation. Flip to fit. Cap results to the available space. Selected fill #D9E7FF. Keep query, code, on-hand unit, price and current option visible. No divider around the query. |
| Status | Paid #075E43 on #D2F3E5, partial #774200 on #FFEBC5, unpaid #553589 on #EAE5FB. Text and contextual icon required. Red #A12532 on #FFE0E3 for an error. A balance alone is never an error. |
| Motion | 110ms field and approximately 120ms other colour change. Immediate press feedback. No layout animation or automatic motion on entry. Remove transitions for reduced motion. |

**CSS precedence matters.** In the approved render the store mark is #64E0C2, the active navigation weight is 600, the secondary button ink is #113DA3 and ledger status corners are 9.6px. Keep these local treatments even though the general tokens describe a different mark, general selection text, or pill. The supplied CSS variables include the exceptions. Avoid global substitutions. The reference design guide is also an interactive state sheet.

## Every field, every state

| State | Background | Value | Other cues |
|---|---|---|---|
| Idle | #E4EDF8 | #112543 | Persistent label and #445D79 hint. Empty fields still need an affordance. |
| Hover | #D5E4F7 | #112543 | Whole input. Avoid hover-only actions. |
| Focus | #153F70 | #FFFFFF | #DBE9FA hint, #DBEEFF icons, #FFDD87 caret. Keep invalid explanation visible while typing. |
| Invalid and blurred | #FFE0E3 | #A12532 | Icon and short corrective text, announced and linked. Bring the first actionable error into view. |
| Disabled | #EEF1F6 | #526781 | Preserve disabled semantics. Never confuse read-only facts and editable controls. |
| More contrast | #395D81 | #FFFFFF | Hover #2D5073, focus #FFDC86 with #102440. OS forced colours take precedence. |

No 1px edges, underline, surrounding ring, inner shadow, suffix box or simulated border around text-like controls. Include native selects, date, code, password, numeric, search, combobox, notes, guests, modals, sheets and platform screens. Preserve checkbox, radio, switch, keyboard focus on buttons and links, and OS focus. Do not suppress focus globally. Inspect computed styles, wrappers, pseudo-elements, autofill and keyboard navigation. Check discoverability in sunlight and low vision. Low idle fill contrast against paper needs the persistent label and an explicit affordance. Retain stronger filled controls for high contrast.

## Recipes for the coverage files

| Key | Layout and state rules |
|---|---|
| A · Access | Place company, identity and language before the task. One focused form and one named action. Keep password managers, paste, retry, expiry and lost-session recovery. Show the selected workspace and scope. |
| H · Home | Page title and period, two trading actions, then the three approved metrics in a 1.35 / 1 / 1 grid. Lead with the store illustration and jade sales. Blue purchases and sand receivables. Keep current balances separate from period totals. Recent invoices plus authorized balances and quick actions. On phones use a full-width lead metric and two supporting metrics. Reflow long amounts. Preserve true reporting basis and conditional visibility. |
| D · Documents | Party, date and contextual warehouse/currency, inline items, then discount where permitted, total, settlement and balance. Preserve issue/expiry dates, FX, taxes, permissions, lot details and price editing. Use one summary in detail. Separate draft, preview, posted, returned and reversed. Never allow a stale confirmation to post. |
| C · People | Search and status first. Distinguish money owed to us, money we owe and credit per currency. Include recent documents, statement action, permitted payment and opening balance. Use the same hierarchy for suppliers with correct direction. |
| I · Inventory | Name, barcode or code, unit, authorized stock, warehouse, status. Keep cost redacted on the server. Make lot and expiry context reachable. Preserve exact barcode input, stock warnings and supported movements. |
| M · Money | Source, destination and effective date, entered amount, account, allocation, computed remainder and confirm. Preserve cheque state, change, prior balance, credit, refunds and reversal rules. Employee, expense and payroll forms reuse this pattern with their own grants. |
| R · Reports | State question, period, basis and currency. Give the total, drill-down, authorized detail and export parity. Use labelled bars only when comparable. Keep income, turnover, receipts and account balances semantically distinct. |
| P · Output | Review the permitted document and actions. Plain high-contrast print, including backgrounds off. No sidebar, dock or clipped totals. Public pages expose the minimum permitted content. Provisional receipts stay visibly provisional. |
| S · Settings and operator | One group at a time. Visible active section and unsaved status. Preserve saved preferences, document preview and company identity. Keep tenant support banner and exit explicit with correct authority and audit. |
| X · Shared and exceptional | Apply the same shell, components and overlay patterns to menus, diagnostics, assistant, help, loading, empty, no match, unavailable, locked, offline and unknown outcomes. Give the safest next action and preserve input. Toast for routine success only. |

## Accessibility and commercial use

Always provide readable names, keyboard navigation, visible focus, correct direction and two-decimal monetary displays. Keep 44 CSS px web touch targets and 48dp native touch targets, with no overlap. Enlarge hit areas independently of glyphs. Let text grow and wrap before clipping. TalkBack and keyboard order must follow logical reading order. Preserve actual language settings, strongest privacy, account isolation, offline recovery and permissions over sample geometry. Document any required adaptation in the evidence report.
