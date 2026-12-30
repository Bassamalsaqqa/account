# Reviewed unit and warehouse directory changes v1

Use this optional profile to create or rename units and warehouses in the active shop. It uses [Assistant v1](../../v1/README.md) authentication, private responses, errors, canonical JSON and time headers. Send JSON POST under `/api/assistant/v1/directories/` on web or `/api/mobile/assistant/v1/companies/{companyId}/directories/` on native. Both `protocol_version` and `directory_version` are integer `1`. `directory_version` is the sole companion discriminator throughout. Omit `record_version`, `update_version`, `draft_version` and `catalog_version`. Existing [records](../../records/v1/README.md), [updates](../../updates/v1/README.md), [drafts](../../drafts/v1/README.md) and [catalog](../../catalog/v1/README.md) profiles stay unchanged.

## Scope and authorization

Discover with `capabilities`. Offer only the returned actions supported by the client (`unit.create`, `unit.edit`, `warehouse.create`, `warehouse.edit`). An absent route, failed discovery or empty list grants nothing. Every request requires the current authenticated actor, active shop, supported channel (`web` or `native`) and current permissions.

- New work (`capabilities`, `prepare`, `revise` and `confirm`) requires active service policy, `inventory.stock.view`, `inventory.product.manage` and `ai.assistant.use`.
- Looking up a previous result or cancelling an exact pending review remains available during a pause with `inventory.stock.view` and the ordinary recovery checks. Cancellation cannot change an already saved record.
- Support-view sessions are denied.

Show server terms, actor, shop and effects before the user deliberately confirms. Saving, current result evidence and approval consumption commit atomically. These actions never create stock movements, change inventory quantities, alter product mappings, symbols, addresses, default flags, active flags, barcodes, taxes or postings, and never produce financial effects.

## Codes, names and precision

Every code and name is validated as an exact UTF-8 string with no leading or trailing whitespace and no ASCII control characters (U+0000–U+001F), DEL (U+007F), or bidirectional embedding/override or isolate characters (U+202A–U+202E, U+2066–U+2069):

- **Code**: 1 to 32 Unicode characters. Leading zeroes are preserved verbatim.
- **Warehouse code reservation**: `WH-TRANSIT` is reserved case-insensitively and rejected for both `warehouse.create` and `warehouse.edit`. (This reservation applies only to warehouses, not units.)
- **Unit names**: 1 to 128 Unicode characters.
- **Warehouse names**: 1 to 255 Unicode characters.
- **Nullability**: `name_ar` is always required and non-null. `name_en` is nullable on creation and in `before`/`after` snapshots; both `name_ar` and `name_en` keys are mandatory on creation. On edits, neither `name_ar` nor `name_en` may be `null` (clearing a name is not allowed).
- **Unit precision**: `allows_fraction` is a boolean and `decimal_places` is an integer from `0` to `6`. When `allows_fraction` is `false`, `decimal_places` must be `0`.

## Actions and review terms

Prepare and revise submit complete proposals for a single action. On `revise`, supply the exact `operation_ref`, `review_ref` and `revision`. A different target `code` or action requires a new proposal. A replay restores the exact successor and expiry.

Every review returns ordered `terms` with keys `{form, code, before, after}` where `terms.code` equals `form.code`:

- **`warehouse.create`**: `form` is `{code, name_ar, name_en}`. `before` is `null`. `after` is `{name_ar, name_en}` (same as `form` without `code`).
- **`unit.create`**: `form` is `{code, name_ar, name_en, allows_fraction, decimal_places}`. `before` is `null`. `after` is `{name_ar, name_en, allows_fraction, decimal_places}` (same as `form` without `code`).
- **`unit.edit`**: `form` is `{code, changes}` where `changes` contains at least one of `name_ar` or `name_en`. `before` is `{id, name_ar, name_en, allows_fraction, decimal_places}`. `after` equals `before` minus `id` with `changes` applied. Precision and `allows_fraction` cannot be edited here.
- **`warehouse.edit`**: `form` is `{code, changes}` where `changes` contains at least one of `name_ar` or `name_en`. `before` is `{id, name_ar, name_en}`. `after` equals `before` minus `id` with `changes` applied. Renaming the default warehouse is excluded.

For edits, supply only real name changes (`changes` must contain at least one key, contain no `null` values, differ from `before` on every supplied field, and produce `before` minus `id` != `after`).

The saved `record` is `{id, number: code}` with the directory record's public id and exact `code` (including leading zeroes). `X-Assistant-Record-Status` reports the current authorized lifecycle separately from the immutable `record_result` using `active`, `changed` or `inactive`. Treat absent or unsupported values as unverified.

## Recovery

Use the [records confirmation, status and cancellation rules](../../records/v1/README.md) with `directory_version` as the sole companion discriminator throughout. `review_digest` covers the canonical object `{action, terms}`. `payload_digest` covers the complete confirmation request except `payload_digest` itself. Never mix routes, discriminators or approvals across profiles.

Persist only encrypted, actor-, shop- and channel-bound attempt metadata, including `directory_version` and target digest. Never store `action_ref`, forms or names on the client. Preserve `unknown` outcomes; a missing response never authorizes another save.

## Recovery examples

The `status` fixtures describe mutually exclusive outcomes for the same hypothetical dispatch. They are independent examples. A verified `saved` result always wins. Only verified cancellation or a matching `saved` result ends recovery. Preserve a `rejected`, `unknown` or `in_progress` result for read-only lookup. For `known_absent`, explicitly cancel the matching parent before starting a new review.
