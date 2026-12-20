# Routes, permissions and acceptance

Use `php artisan route:list` in an isolated checkout to see the enabled routes. Match the active company and grants on each request. [Design](../DESIGN.md) and [workflow rules](UI_WORKFLOW_RULES.md) own the interface standards. The [release index](../README.md#current-status) records the verified baseline. This table describes how to check a workflow.

## Roles

[CompanyRoleService](../app/Services/Tenancy/CompanyRoleService.php) seeds eight roles. Recheck individual grants, revocation and membership. Permission to open a document does not grant cost access or permission to post.

| Default role | Check allowed work | Check restriction |
|---|---|---|
| Owner | Company settings, governance and operations | Other companies and platform administration |
| Administrator | Daily operations, audit, payroll and settings | Governance and assistant grants are separate |
| Manager | Operations, reports and delegated settings | Company or team changes outside granted settings |
| Sales | Customers, invoices, quotes, returns and receipts | Price overrides, discounts and profit |
| Purchasing | Suppliers, purchases, payments and outgoing checks | Sales and inventory cost |
| Warehouse | Products, stock, lots and transfers | Prices protected by cost permissions, money and trade documents |
| Cashier | Invoice drafts, collections, cash and customer statements | Invoice posting and edits to saved drafts, bank accounts and reports |
| Viewer | Authorized lists and basic reports | Mutations, costs, profit and supplier statements |

[PlatformAccess](../app/Application/Platform/PlatformAccess.php) uses separate operator grants. Check recent password proof where required, explicit tenant context, an expiry and an audit trail for support. Keep diagnostic permissions separate from the core grants.

## Workflows

| Entry | Verify on a disposable business |
|---|---|
| Login, MFA, recovery, company selection | Confirm the right user and workspace. Test expired sessions, an invalid challenge and a retry. Keep signup disabled. Switch only between authorized workspaces. |
| Dashboard, menus and assistant | Check dates, reporting basis and authorized actions. A clerk must never receive protected totals in HTML, JSON or a component snapshot. Closed panels must not read records. |
| Invoices, quotations and purchases | Check party, date and currency. Verify the warehouse on invoices and purchases. Check issue date, expiry and language on quotations. Test exact barcode and unit, item creation, inline quantity, tax, one applicable discount, missing FX, draft retry and stale edits. Enter in search cannot post. Confirm against the saved revision. |
| Sale and purchase returns | Use a posted source and remaining quantity. For staged purchases select transit or one receipt. Check expiry allocations, unknown expiry policy, reversal authority, original valuation and warehouse. |
| Lists, details and corrections | Open the row directly. Return to the prior filter, page, scroll and focus. Separate edits, draft deletion and posted corrections. Recheck permission after opening a menu. |
| Customers, suppliers and opening debt | Search by phone and either name. Show owed and credit directions by currency. Return to the selected party. Reconcile the opening item with the statement without creating a trade document. |
| Collections, supplier payments, transfers and checks | Verify party, date, amount, direction, eligible account, check metadata, allocation, exchange and reversal. Distinguish change, credit, document remainder and party balance. |
| Products, inventory, units, labels and catalogues | Check opening, count, transfer, lot, movement and source. Never add quantities across different units. Hide costs on the server. Verify restricted, expired and revoked public links. |
| Expenses, employees and payroll | Keep amount, classification, date, account and conditional inputs visible. Reopen optional fields on error. Check private attachments, payment and reversal. |
| Reports, exports, statements and PDFs | Match period, currency, original and base amounts, tax, returns, late reversals and signs across the answer, detailed rows and export. Require selectors before showing results. Distinguish unavailable, restricted and zero. |
| Settings, profile and platform | Retain the section through password confirmation. Check delegated fields, manual plan, renewal, grace, read-only state, support exit, diagnostic privacy and audit. |
| API and Android | Check current token, company, device, idempotency key and exact payload. Compare paging with exact warehouse lookup. Exercise restart, uncertain delivery and in-place upgrade. Follow the [Android release checks](https://github.com/Bassamalsaqqa/small-trader-android/blob/main/docs/RELEASING.md). |

## Acceptance

Start in Arabic RTL, then English LTR. Exercise 320, 390, 430, 768, 820, 1024 and 1440 px, native 200% zoom, keyboards and screen readers. Test long text, blocked, missing, empty and failed states. Keep a focused field and its error visible when the action bar wraps. Move actions into normal flow when the field needs the space.

Record the exact tree, role, fixture, viewport, observed outcome and gaps. A route count, synthetic test or browser capture alone cannot establish merchant, physical-device or production performance acceptance. Keep [the merchant checks](https://github.com/Bassamalsaqqa/account/issues/112) and [device checks](https://github.com/Bassamalsaqqa/small-trader-android/issues/26) open until their evidence is available. See [product holds](../PRODUCT.md) before changing assistant delivery or performance features.

[The b1.5 matrix](https://github.com/Bassamalsaqqa/account/blob/9fcea74361470aeabd02a8ff7429ac1bd6ccabcb/docs/UX_ROUTE_WORKFLOW_MATRIX.md) preserves earlier b1.3, Android, mobile focus, expense and browser measurements at their original revisions.
