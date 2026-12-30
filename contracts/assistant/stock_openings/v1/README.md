# Reviewed opening stock v1

This optional Assistant v2 development profile freezes synthetic wire examples only. It leaves all release holds in place. The independent switch `assistant_platform.stock_openings_enabled` defaults to false and requires `workflows`, `records` and `inventory`. There is no dependency on the corrections switch. No messaging, offline execution or automatic posting is allowed.

Use JSON POST at `/api/assistant/v1/stock_openings/{verb}` on web and `/api/mobile/assistant/v1/companies/{companyId}/stock_openings/{verb}` on native. The only verbs are `capabilities`, `prepare`, `revise`, `confirm`, `status` and `cancel`. Every request and successful response carries integer `protocol_version: 1` and `stock_opening_version: 1`. Never mix profiles, approvals or version fields. Follow [Assistant v1](../../v1/README.md) authentication, server time, closed errors and `no-store` rules and [records v1](../../records/v1/README.md) review timing, proof, states and headers. The [schema](stock_openings.json) fixes every key and kind.

## Authority and scope

- Discover independently with `capabilities`. Only `["stock.opening"]` offers the action. Empty actions, missing routes, failed discovery and disabled service grant nothing. Deny support-view sessions. Recheck the real actor, channel, active company and membership, tenant write admission, current dependencies and grants on each new request and under lock.
- New work requires active service and all of `inventory.stock.view`, `inventory.stock.adjust`, `inventory.cost.view` and `ai.assistant.use`, even at zero cost. During a pause allow `status` and `cancel` under current recovery authority with both `inventory.stock.view` and `inventory.cost.view`. Deny without disclosing data on scope or grant loss.
- Open one first balance for the product in this physical warehouse today. Any previous stock movement for that product in this warehouse disqualifies it, even if reversed or the balance is now zero. History in another warehouse alone does not disqualify it. Never adjust or replace prior stock. Reject stale selections, ambiguous codes, cross-company references and lot collisions.

## Form and review

Use the exact priced increase fields from [corrections v1](../../corrections/v1/README.md), with these opening constraints. Supply every key to `prepare`. For `revise` replace the complete form against the exact operation, review and revision, invalidating the old approval. Never infer inputs.

- `product` and `warehouse` are exact active stock SKU and physical warehouse code, each 1–100 characters. Exclude transit warehouses and reserve `WH-TRANSIT` case-insensitively. `unit_code` is an explicit active unit on this product, 1–32 characters. `reason` is required, 1–200 characters. Preserve leading zeros. Reject invisible or whitespace padding, controls and bidi marks, overrides, embeddings and isolates as specified by the schema.
- `quantity` is a positive ASCII decimal string with up to 14 integer and 6 fractional digits. `unit_cost_base` is an explicit nonnegative ILS Money string with up to 14 integer digits and exactly two fractional digits, including `"0.00"`. No signs, redundant leading zeros, exponents, rounding or inferred prices.
- For expiry tracking require both an exact new product-scoped `lot_number` (1–100 characters) and `expiry_date` (YYYY-MM-DD) on or after the shop day. Otherwise both are null. No existing lot is eligible.
- Review `terms` include the exact `form`, `movement_date` equal to today's `X-Assistant-Shop-Date`, `currency` equal to `ILS`, and `product`, `warehouse`, `unit` and `base_unit` as localized `{id, label}` records with public ULIDs.
- `conversion_to_base`, `quantity_base`, `warehouse_after` and non-null `lot_after` are positive fixed-six decimal strings with up to 14 integer digits. Require exact `quantity_base = quantity × conversion_to_base` without rounding or overflow. Matching unit IDs require identical labels and `1.000000` conversion. Require `warehouse_after = quantity_base`. For tracked stock require `lot` equal to `{id: null, number: lot_number, expiry_date}` and `lot_after = quantity_base`. Otherwise both review lot fields are null.
- Show the actor, shop, date, reason, product, warehouse, quantities, units, conversion, projected balances, lot details, explicit cost and accounting effect before separate deliberate human approval. Never accept conversational assent or reuse a stale approval.

## Confirmation and recovery

Bind the current unexpired review to its transient `action_ref`. Use distinct UUIDv4 values for `operation_ref`, `review_ref`, `request_key`, `client_event_id` and `lookup_id`. Compute `review_digest` over `{action, terms}` and `payload_digest` over the full confirm request omitting only `payload_digest`. Both are `sha256:` followed by lowercase SHA-256 hex of canonical UTF-8 JSON with compact separators, UTF-16-BE key order, safe integers only and no duplicate keys.

Only `confirm` may post via `PostOpeningStockAction`. Atomically recheck eligibility, consume the approval and record one opening stock movement. For positive value debit Inventory and credit Opening Balance Equity. An explicitly approved zero creates the movement without a journal. Roll back all effects on failure. Concurrent identical attempts converge on the original evidence. Reject conflicting keys or economic payloads. Verify an exact retry against immutable movement and accounting evidence before applying first-movement eligibility to new work.

A saved `record_result` carries only `{id, number: null}` in `record`. The ID is the sole public movement ULID, distinct from all reviewed entity IDs. Never expose internal IDs, batch IDs, valuation or additional receipt fields. Verify all parent, event and digest evidence. Require `X-Assistant-Record-Status: posted` for verified success. Treat absent or unsupported values as unverified.

Before dispatch persist only encrypted actor-, shop- and channel-bound recovery metadata in the stock opening version namespace. Never persist approval, form or labels there. Use original attempt evidence and a fresh lookup ID for each status request. Never replay automatically. Preserve unknown and in-progress outcomes, stop on rejection or verified cancellation, and cancel the exact original parent after proven absence before a fresh explicit review. A racing cancel may return only the exact saved receipt.

[Examples](examples.json) use shop day 2026-12-30. English and Arabic discovery include independent actors denied the action. Four review flows cover new lots, same-day expiry, untracked stock, fractional conversions and explicit zero cost. Status and cancellation outcomes are alternative scenarios for the same evidence, never a sequence of state transitions.

Run `python3 -B -O tools/validate-assistant-stock-openings.py` from the repository root.
