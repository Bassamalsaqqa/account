# Mobile V2 Online Cash Sale Terminal Rejection Contract

- **Scope:** Strictly `POST /api/mobile/v2/companies/{companyId}/sales/online-cash` (`v2_online_sale_intent`) and `GET /api/mobile/v2/companies/{companyId}/offline-events/{clientEventId}/status`.
- **Frozen Contract Integrity:** `docs/integration/mobile-v1/**`, `contracts/mobile-revision3/**`, `tools/validate-mobile-contract.py`, and `offline_sale_intake` (`OfflineSaleController`, no-receipt `409` with `conflict_evidence.reason`) are unchanged.

## 1. Wire Projections

### `POST /api/mobile/v2/companies/{companyId}/sales/online-cash`

When an admitted online cash sale is refused by an allowlisted business/stock/entity rule (either on initial submission or on exact-digest replay of an already-rejected `client_event_id`), the endpoint returns the existing generic `409 CONFLICT` envelope matching `docs/integration/mobile-v1/schemas/error-response.json` with **no** extra `conflict_evidence` keys:

```json
{
  "error": {
    "code": "CONFLICT",
    "message": "Resource state conflict."
  }
}
```

Because altered-digest retries against the same `client_event_id` also return `409 CONFLICT`, the mobile client must NOT infer rejection from HTTP `409` alone. It must independently call `GET /api/mobile/v2/companies/{companyId}/offline-events/{clientEventId}/status` and verify:

1. `client_event_id` and `company_id` match;
2. `payload_digest` equals the client's local SHA-256 canonical payload digest (`sha256:<64-hex>`);
3. `status === "parked_conflict"`, `official_invoice === null`, and `conflict.resolution_status === "rejected"`.

### `GET /api/mobile/v2/companies/{companyId}/offline-events/{clientEventId}/status`

Reuses the existing `sale-event-status-response.json` schema (`OnlineSaleWireResponseProjection::projectStatusWireDto`):

```json
{
  "client_event_id": "3fa85f64-5717-4562-b3fc-2c963f66afa6",
  "company_id": "01JCV8X9M2NQW3TYZ4R5S6789A",
  "status": "parked_conflict",
  "payload_digest": "sha256:d442ce49a7609a9a42bb5165990d481d1c7c563cb8030403487099a9919728d9",
  "official_invoice": null,
  "conflict": {
    "conflict_code": "INSUFFICIENT_STOCK",
    "conflict_reason": "Insufficient stock available to fulfill one or more items.",
    "parked_at": "2026-12-02T10:30:00Z",
    "resolution_status": "rejected"
  },
  "queried_at": "2026-12-02T10:30:01Z"
}
```

## 2. Closed Business Rejection Code Catalog

Only explicit typed domain-check refusals (`OnlineSaleBusinessRejectionException`) and downstream `InsufficientStockException` (e.g. canonical FEFO exclusion of expired lots) inside the `mobile_v2_exec` savepoint produce an immutable `'rejected'` `mobile_event_receipts` row (with `sales_invoice_id`, `sales_invoice_public_id`, `customer_payment_id`, `customer_payment_public_id`, and `command_receipt_id` all `NULL`). Messages are fixed safe English strings with zero raw stock numbers or internal SQL IDs:

| `conflict_code` | Fixed `conflict_reason` | Trigger Condition |
|---|---|---|
| `INSUFFICIENT_STOCK` | `Insufficient stock available to fulfill one or more items.` | Cumulative multi-line/unit base-demand precheck shortfall (`S1`), or downstream `InsufficientStockException` (including expired FEFO lot shortage) |
| `ENTITY_UNAVAILABLE` | `A selected product, unit, customer, tax rate, warehouse, or cash account is unavailable.` | Missing master record by `public_id` in company (`Warehouse`, `Customer`, `Product`, `ProductUnit`, `Unit`, `TaxRate`, `MoneyAccount`, or product `base_unit_id`) |
| `INACTIVE_ENTITY` | `A selected product, unit, customer, tax rate, warehouse, or cash account is inactive or unavailable.` | Inactive entity or `is_transit` warehouse, including `units.active = false` (`S2`), `product_units.active = false`, inactive `baseUnit`, inactive `TaxRate`, or inactive `MoneyAccount` |
| `QUANTITY_INVALID` | `Requested quantity violates unit precision rules.` | Quantity violates selected unit or product base unit fraction/decimal precision constraints |
| `UNIT_CONVERSION_CONFLICT` | `Selected product unit configuration is inactive or unavailable.` | Missing/inactive base `ProductUnit` or missing unique active default sale `ProductUnit` |

## 3. Non-Rejected Failures (No Terminal Receipt)

All pre-admission validation errors, snapshot drift mismatches (`conversion_to_base`, `tax_rate`, `tax_inclusive`), auth/permission/scope/capability failures, DB/PDO/savepoint errors, and injected stage faults (`after_draft`, `after_posting`, `after_payment`, `after_composite_completion`) roll back the outer transaction completely, persist **zero** `mobile_event_receipts` row, and leave `/status` returning `status: "unknown"`.

For an authenticated online cash POST, HTTP 403 with `{"error":{"code":"SALE_PERMISSION_DENIED","message":"Action is unauthorized."}}` means the caller lacks a required execute grant for the submitted settlement mode. The same response covers an unused key and a key belonging to another actor or device. It proves neither absence nor ownership. After grants return, check status using the original company, actor, device and event before an explicit retry of the unchanged intent. A foreign key still returns generic `403 FORBIDDEN` with grants. Own replays retain their view checks.

## 4. Own Online-Event Status Recovery (`S4`)

Owner authorization on 2026-12-02 permits narrowly scoped own-event status recovery without general invoice/receipt view grants. The manager revalidates and locks the active company, membership, principal, device and token, then scopes native receipt reads to that company, actor, device and event. Only native `v2_online_sale_intent` version 2 receipts use the receipt-specific recovery gate. Missing events return the existing `unknown` proof with null digest, invoice and conflict; inaccessible actor/device receipts return exactly the same unknown response as missing events, with no digest, invoice or conflict proof. Other-company events are never searched.

The wire response is unchanged. Clients must verify exact event, company and local canonical payload digest before accepting posted or rejected proof; `unknown` or ambiguous responses remain unresolved. Full, partial and unpaid results project stored canonical values, including real null payment identifiers for unpaid invoices. No list/detail viewing or new submission permission is granted. Existing execute/replay authorization, feature gates, token/device revocation, membership checks, offline lease issuance and own offline/legacy receipt lookup authorization remain enforced. Alternative/DENY adapters authorize before receipt reads and retain their scope-denial distinctions. No schema, posting or financial-history mutation changes are involved.
