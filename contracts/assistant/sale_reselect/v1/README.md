# Sale line reselection v1

Both Assistant v1 transports accept the optional request header X-Assistant-Sale-Reselect with the single value 1. A successful opted-in response echoes it exactly once with value 1. All other response bodies and status rules stay unchanged. Ordinary requests omit both the header and the extension field.

Offer the header on records/capabilities and drafts/capabilities with unchanged bodies. No echo means unavailable. Leave records/menu unchanged. A client may discover support on demand before an affected edit. Never downgrade a flagged edit. A lost or invalid success acknowledgement permits only identical replay with the same request key, mask and header.

For records/revise sale.draft and drafts/prepare or drafts/revise sale.edit only, send the header together with the top-level reselect_lines array. A legacy strict parser rejects the extra field. Each index addresses form.lines or form.proposed.lines in the submitted order. Require a nonempty strictly increasing list of JSON integers from zero through eleven, each below the submitted line count. No product IDs are accepted. The mask participates in request deduplication.

Mark new, recreated, moved and product-edited rows, even when the final selector equals its earlier text. Do not mark unchanged rows solely because quantity or price changed. A discarded original position cannot regain its sealed product selection on later revisions or confirmation. Resolve marked selectors using normal active company product, SKU, barcode and unit checks. Never use a position to choose between ambiguous matches. Preserve existing review, source, conversion and approval checks. Ambiguous input cannot replace the previous review.
