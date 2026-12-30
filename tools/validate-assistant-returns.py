"""Validate the optional sales returns v1 profile and synthetic evidence offline."""
from copy import deepcopy
from datetime import date, datetime
from decimal import Decimal, localcontext
from hashlib import sha256
from pathlib import Path
import re
import sys
import unicodedata

TOOLS_DIR = Path(__file__).resolve().parent
if str(TOOLS_DIR) not in sys.path:
    sys.path.insert(0, str(TOOLS_DIR))

from assistant_wire import digest, mutate, parse, require
from assistant_stock_wire import (
    build_validator,
    check_cancel_pair,
    check_closed_local as check_base_closed_local,
    check_distinct_ids,
    check_status_pair,
    expect_rejected,
    payload_digest,
)

ACTION = "sale.return"
VERBS = {"capabilities", "prepare", "revise", "confirm", "status", "cancel"}
EXPECTED_MANIFEST = "dee3f4cd5668a0aa87135c2c0e56adcf28dcf3a849d264f76cabe6754ea43288"
MANIFEST_FILES = ["README.md", "examples.json", "returns.json"]
FORBIDDEN_DISCRIMINATORS = (
    "record_version",
    "update_version",
    "draft_version",
    "catalog_version",
    "directory_version",
    "purchase_version",
    "quote_version",
    "inventory_version",
    "amendment_version",
    "correction_version",
    "opening_version",
    "stock_opening_version",
    "receiving_version",
    "posting_version",
    "workflow_version",
    "menu_version",
    "returns_version",
)
HIDDEN_FORMAT_CHARS = {
    0x00AD, 0x034F, 0x061C, 0x06DD, 0x070F, 0x0890, 0x0891, 0x08E2,
    0x115F, 0x1160, 0x17B4, 0x17B5, *range(0x180B, 0x1810), 0x2028, 0x2029,
    *range(0xFE00, 0xFE10), *range(0xE0100, 0xE01F0),
    0x2800, 0x3164, 0xFEFF, 0xFFA0, 0xFFF9, 0xFFFA, 0xFFFB, 0x1D159,
}
RAW_QTY_RE = re.compile(r"^(?:0\.(?=[0-9]{1,6}\Z)[0-9]*[1-9][0-9]*|[1-9][0-9]{0,13}(?:\.[0-9]{1,6})?)\Z")
POS_QTY6_RE = re.compile(r"^(?:0\.(?=[0-9]{6}\Z)[0-9]*[1-9][0-9]*|[1-9][0-9]{0,13}\.[0-9]{6})\Z")
NONNEG_QTY6_RE = re.compile(r"^(?:0|[1-9][0-9]{0,13})\.[0-9]{6}\Z")
MONEY_RE = re.compile(r"^(?:0|[1-9][0-9]{0,13})\.[0-9]{2}\Z")
POS_MONEY_RE = re.compile(r"^(?:0\.(?:0[1-9]|[1-9][0-9])|[1-9][0-9]{0,13}\.[0-9]{2})\Z")
ISO_DATE_RE = re.compile(r"^[0-9]{4}-[0-9]{2}-[0-9]{2}\Z")
ULID_RE = re.compile(r"^[0-7][0-9A-HJKMNP-TV-Z]{25}\Z")
SHOP_DATE = "2026-12-30"
NOW = "2026-12-30T09:04:00Z"
DISPATCHED = "2026-12-30T09:01:55Z"
REQUESTED = "2026-12-30T09:02:55Z"
MAX_QTY_6 = Decimal("99999999999999.999999")
MAX_MONEY = Decimal("99999999999999.99")
TERMS_KEYS = {
    "form", "invoice", "customer", "product", "warehouse", "unit_label", "line_id",
    "return_date", "currency", "disposition", "sold", "returned", "remaining",
    "quantity_base", "subtotal", "discount", "tax", "total",
    "outstanding_before", "outstanding_after",
}
FORM_KEYS = {"invoice_number", "sku", "quantity", "reason"}


def normalize_record_status_header(value):
    return value if value in ("posted", "void") else "unverified"


def check_extra_closed(node):
    if isinstance(node, list):
        for item in node:
            check_extra_closed(item)
    elif isinstance(node, dict):
        for forbidden in FORBIDDEN_DISCRIMINATORS:
            require(forbidden not in node, f"Foreign discriminator in schema: {forbidden}")
        if "pattern" in node and isinstance(node["pattern"], str):
            require(r"\Z" not in node["pattern"], "Python-only \\Z anchor incompatible with protocol.js")
            re.compile(node["pattern"])
        for value in node.values():
            check_extra_closed(value)


def check_closed_local(profile):
    check_base_closed_local(profile)
    check_extra_closed(profile)


def check_correspondence(profile, openings):
    require(profile["x-operations"] == openings["x-operations"], "x-operations drift against openings/v1")
    for schema_name in (
        "CapabilitiesRequest", "Capabilities", "PrepareRequest", "ReviseRequest",
        "Review", "ConfirmRequest", "Result", "StatusRequest", "Status",
        "ProvenAbsence", "CancelRequest", "Cancelled",
    ):
        ret_req = {k.replace("return_version", "opening_version")
                   for k in profile["$defs"][schema_name]["required"]}
        open_req = set(openings["$defs"][schema_name]["required"])
        require(ret_req == open_req, f"Envelope required keys drift for {schema_name}")
    require(profile["$defs"]["Action"]["enum"] == [ACTION], "Action enum drift")
    require(profile["$defs"]["Capabilities"]["properties"]["actions"]["maxItems"] == 1,
            "Capabilities actions maxItems drift")
    rec = profile["$defs"]["ReturnRecord"]
    require(set(rec["required"]) == {"id", "number"}
            and rec["properties"]["number"] == {"$ref": "#/$defs/Reference100"},
            "ReturnRecord schema drift")


def check_clean_text(value, limit, label):
    require(isinstance(value, str), f"{label} must be a string")
    require(1 <= len(value) <= limit, f"{label} length out of bounds")
    require(value == value.strip(), f"{label} has leading/trailing whitespace")
    require(unicodedata.is_normalized("NFC", value), f"{label} is not NFC normalized")
    for ch in value:
        cp = ord(ch)
        cat = unicodedata.category(ch)
        require(cat[0] != "C", f"{label} contains control or format character U+{cp:04X}")
        require(ch not in "<>", f"{label} contains unsafe bracket")
        require(cp not in HIDDEN_FORMAT_CHARS, f"{label} contains hidden formatting character U+{cp:04X}")
        require(not (0x0600 <= cp <= 0x0605 or 0x200B <= cp <= 0x200F
                     or 0x202A <= cp <= 0x202E or 0x2060 <= cp <= 0x206F
                     or 0x1D173 <= cp <= 0x1D17A or 0xE0000 <= cp <= 0xE007F),
                f"{label} contains forbidden directional or formatting character U+{cp:04X}")


def check_ulid(value, label):
    require(isinstance(value, str) and ULID_RE.fullmatch(value) is not None, f"Invalid ULID for {label}")


def check_calendar_date(value, label):
    require(isinstance(value, str) and ISO_DATE_RE.fullmatch(value) is not None, f"Invalid date syntax for {label}")
    return date.fromisoformat(value)


def check_named(value, label):
    require(isinstance(value, dict) and set(value) == {"id", "label"}, f"Invalid {label} object")
    check_ulid(value["id"], f"{label}.id")
    check_clean_text(value["label"], 200, f"{label}.label")


def reviewed_ulids(review):
    terms = review["terms"]
    return {
        "company": review["company"]["id"],
        "actor": review["actor"]["id"],
        "invoice": terms["invoice"]["id"],
        "customer": terms["customer"]["id"],
        "product": terms["product"]["id"],
        "warehouse": terms["warehouse"]["id"],
        "line_id": terms["line_id"],
    }


def check_return_terms(action, terms, shop_date=SHOP_DATE):
    require(action == ACTION, f"Unknown action: {action}")
    require(set(terms) == TERMS_KEYS, "Unexpected terms keys")
    require(terms["currency"] == "ILS", "Currency must be ILS")
    require(terms["disposition"] == "restock", "Disposition must be restock")

    form = terms["form"]
    require(isinstance(form, dict) and set(form) == FORM_KEYS, "Unexpected form keys")
    check_clean_text(form["invoice_number"], 100, "invoice_number")
    check_clean_text(form["sku"], 100, "sku")
    check_clean_text(form["reason"], 200, "reason")

    inv = terms["invoice"]
    require(isinstance(inv, dict) and set(inv) == {"id", "number", "date"}, "Invalid invoice object")
    check_ulid(inv["id"], "invoice.id")
    check_clean_text(inv["number"], 100, "invoice.number")
    require(inv["number"] == form["invoice_number"], "invoice.number must match form.invoice_number")
    inv_date = check_calendar_date(inv["date"], "invoice.date")
    ret_date = check_calendar_date(terms["return_date"], "return_date")
    shop_d = check_calendar_date(shop_date, "shop_date")
    require(ret_date == shop_d, "return_date must equal shop today")
    require(inv_date <= ret_date, "invoice.date cannot be after return_date")

    for name in ("customer", "product", "warehouse"):
        check_named(terms[name], name)
    check_clean_text(terms["unit_label"], 200, "unit_label")
    check_ulid(terms["line_id"], "line_id")

    term_ids = [inv["id"], terms["customer"]["id"], terms["product"]["id"],
                terms["warehouse"]["id"], terms["line_id"]]
    require(len(term_ids) == len(set(term_ids)), "Overlapping ULIDs in terms")

    raw_qty = form["quantity"]
    require(isinstance(raw_qty, str) and RAW_QTY_RE.fullmatch(raw_qty) is not None, "Invalid quantity syntax")
    for name in ("sold", "quantity_base"):
        require(isinstance(terms[name], str) and POS_QTY6_RE.fullmatch(terms[name]) is not None,
                f"Invalid positive 6dp quantity for {name}")
    for name in ("returned", "remaining"):
        require(isinstance(terms[name], str) and NONNEG_QTY6_RE.fullmatch(terms[name]) is not None,
                f"Invalid nonnegative 6dp quantity for {name}")
    for name in ("subtotal", "discount", "tax", "outstanding_before", "outstanding_after"):
        require(isinstance(terms[name], str) and MONEY_RE.fullmatch(terms[name]) is not None,
                f"Invalid 2dp amount for {name}")
    require(isinstance(terms["total"], str) and POS_MONEY_RE.fullmatch(terms["total"]) is not None,
            "Invalid positive 2dp amount for total")

    with localcontext() as ctx:
        ctx.prec = 64
        qty = Decimal(raw_qty)
        sold = Decimal(terms["sold"])
        returned = Decimal(terms["returned"])
        remaining = Decimal(terms["remaining"])
        qty_base = Decimal(terms["quantity_base"])
        require(0 < qty <= MAX_QTY_6, "quantity out of bounds")
        require(0 < sold <= MAX_QTY_6 and 0 < qty_base <= MAX_QTY_6, "sold/quantity_base must be positive")
        require(0 <= returned <= MAX_QTY_6 and 0 <= remaining <= MAX_QTY_6, "returned/remaining out of bounds")
        require(sold - returned - qty == remaining, "sold - returned - form.quantity must equal remaining")

        subtotal = Decimal(terms["subtotal"])
        discount = Decimal(terms["discount"])
        tax = Decimal(terms["tax"])
        total = Decimal(terms["total"])
        ob = Decimal(terms["outstanding_before"])
        oa = Decimal(terms["outstanding_after"])
        for label, value in (("subtotal", subtotal), ("discount", discount), ("tax", tax),
                             ("total", total), ("outstanding_before", ob), ("outstanding_after", oa)):
            require(0 <= value <= MAX_MONEY, f"{label} out of bounds")
        require(total > 0, "total must be positive")
        require(discount <= subtotal, "discount cannot exceed subtotal")
        require(subtotal - discount + tax == total, "subtotal - discount + tax must equal total")
        require(ob - total == oa, "outstanding_before - total must equal outstanding_after")


def check_review_pair(start, edit):
    first = start["response"]
    review = edit["response"]
    require(first["revision"] == 1 and review["revision"] == 2, "Revision drift")
    require(first["review_ref"] != review["review_ref"] and first["action_ref"] != review["action_ref"],
            "Reused approval")
    for key in ("operation_ref", "review_ref", "revision"):
        require(edit["request"][key] == first[key], "Stale edit parent")
    for key in ("operation_ref", "actor", "company", "action"):
        require(first[key] == review[key], "Action/identity drift across revise")
    for entry in (start, edit):
        resp = entry["response"]
        check_named(resp["company"], "company")
        check_named(resp["actor"], "actor")
        ids = list(reviewed_ulids(resp).values())
        require(len(ids) == len(set(ids)), "Overlapping reviewed ULIDs")
        terms = resp["terms"]
        require(resp["action"] == entry["request"]["action"] == ACTION, "Action drift")
        require(terms["form"] == entry["request"]["form"], "Form drift")
        require(resp["review_digest"] == digest({"action": resp["action"], "terms": terms}),
                "Review digest drift")
        check_return_terms(resp["action"], terms)

    t1, t2 = first["terms"], review["terms"]
    for key in ("invoice", "customer", "product", "warehouse", "unit_label", "line_id",
                "return_date", "currency", "disposition", "sold", "returned", "outstanding_before"):
        require(t1[key] == t2[key], f"Source drift across revise: {key}")
    f1, f2 = t1["form"], t2["form"]
    require(f1["invoice_number"] == f2["invoice_number"] and f1["sku"] == f2["sku"],
            "Source selector changed across revise")
    qty_changed = f1["quantity"] != f2["quantity"]
    reason_changed = f1["reason"] != f2["reason"]
    require(qty_changed or reason_changed, "Revise changed neither quantity nor reason")
    if not qty_changed:
        for key in ("remaining", "quantity_base", "subtotal", "discount", "tax", "total", "outstanding_after"):
            require(t1[key] == t2[key], f"Economic field drifted on reason-only revise: {key}")


def check_confirm_receipt(review, save):
    event = save["request"]
    result = save["response"]
    require(event["payload_digest"] == payload_digest(event), "Payload digest drift")
    for key in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"):
        require(review[key] == event[key], "Confirm parent drift")
    for key in ("operation_ref", "review_ref", "revision", "request_key", "client_event_id",
                "payload_digest", "review_digest"):
        require(event[key] == result[key], "Receipt drift")
    require(result["action"] == review["action"] == ACTION, "Swapped receipt action")
    require(result["company_id"] == review["company"]["id"], "Company drift")
    record = result["record"]
    require(isinstance(record, dict) and set(record) == {"id", "number"}, "Unexpected record shape")
    check_ulid(record["id"], "record.id")
    check_clean_text(record["number"], 100, "record.number")
    require(record["id"] not in set(reviewed_ulids(review).values()),
            "Sales return ID reused by reviewed entity")


def has_return_grants(facts):
    return (
        facts.get("sales_return_create", True)
        and facts.get("sales_return_post", True)
        and facts.get("customers_view", True)
        and facts.get("inventory_stock_view", True)
        and facts.get("sales_invoice_view", True)
        and facts.get("sales_return_view", True)
    )


def confirm_decision(review, approved, command, facts):
    channel = facts.get("channel", "web")
    if (channel not in ("web", "native")
            or not facts.get("authorized", True)
            or not facts.get("membership_active", True)
            or not facts.get("binding_current", True)
            or not facts.get("assistant_use", True)
            or not has_return_grants(facts)
            or facts.get("admin_override", False)
            or facts.get("impersonating", False)
            or facts.get("support_view", False)):
        return "DENIED_WITHOUT_DATA"
    if (not facts.get("workflows_enabled", True)
            or not facts.get("records_enabled", True)
            or not facts.get("returns_enabled", True)):
        return "STOPPED"
    if facts.get("committed") or facts.get("in_flight"):
        if command == approved:
            return "ORIGINAL_RECEIPT" if facts.get("committed") else "PENDING"
        if any(command[k] == approved[k] for k in ("request_key", "client_event_id", "action_ref")):
            return "CONFLICT"
        return "STALE_REVIEW"
    if facts.get("prior_key_conflict", False):
        return "CONFLICT"
    if (facts.get("cancelled")
            or not facts.get("invoice_posted", True)
            or facts.get("ambiguous_sku", False)
            or facts.get("product_inactive", False)
            or facts.get("expiry_tracked", False)
            or facts.get("warehouse_ineligible", False)
            or facts.get("exceeds_remaining", False)
            or facts.get("currency", "ILS") != "ILS"
            or facts.get("shop_date", SHOP_DATE) != review["terms"]["return_date"]
            or not facts.get("dependency_current", True)
            or facts.get("now", NOW) >= review["expires_at"]
            or not all(command[k] == review[k] for k in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"))):
        return "STALE_REVIEW"
    return "COMMIT_ONCE"


def recovery_decision(review, lookup_req, body, validator, facts):
    channel = facts.get("channel", "web")
    if (facts.get("http") in (401, 403)
            or channel not in ("web", "native")
            or not facts.get("authorized", True)
            or not facts.get("membership_active", True)
            or not facts.get("binding_current", True)
            or not facts.get("scope_current", True)
            or not facts.get("sales_invoice_view", True)
            or not facts.get("customers_view", True)
            or not facts.get("inventory_stock_view", True)
            or not facts.get("sales_return_view", True)
            or facts.get("admin_override", False)
            or facts.get("impersonating", False)
            or facts.get("support_view", False)):
        return "clear_scope"
    if facts.get("previous_terminal") == "saved":
        return "keep_original"
    if facts.get("previous_terminal") in ("cancelled", "rejected"):
        return "stop"
    if facts.get("http", 200) != 200 or not facts.get("current_lookup", True):
        return "lookup_only"
    if not validator.is_valid(body):
        return "lookup_only"
    if body["company_id"] != review["company"]["id"]:
        return "lookup_only"
    for key in ("operation_ref", "request_key", "client_event_id", "payload_digest"):
        if body[key] != lookup_req[key]:
            return "lookup_only"
    timestamp = body["saved_at"] if body["state"] == "saved" else body["checked_at"]
    try:
        datetime.fromisoformat(timestamp)
    except ValueError:
        return "lookup_only"
    now = facts.get("now", NOW)
    dispatched = facts.get("dispatched_at", DISPATCHED)
    requested = facts.get("requested_at", REQUESTED)
    earliest = dispatched if body["state"] == "saved" else requested
    if not (dispatched <= requested <= now and earliest <= timestamp <= now):
        return "lookup_only"
    if body["state"] == "saved":
        status_header = normalize_record_status_header(facts.get("record_status_header", "posted"))
        allowed_headers = ("posted", "void") if facts.get("allow_void", True) else ("posted",)
        if (body["action"] != ACTION
                or body["review_ref"] != review["review_ref"]
                or body["revision"] != review["revision"]
                or body["review_digest"] != review["review_digest"]
                or body["record"]["id"] in set(reviewed_ulids(review).values())
                or status_header not in allowed_headers):
            return "lookup_only"
        try:
            check_clean_text(body["record"]["number"], 100, "record.number")
        except ValueError:
            return "lookup_only"
        return "keep_original"
    if body["state"] == "known_absent":
        if (body["review_ref"] != review["review_ref"]
                or body["revision"] != review["revision"]
                or body["review_digest"] != review["review_digest"]
                or body["expires_at"] != review["expires_at"]
                or body["lookup_id"] != lookup_req["lookup_id"]
                or not all(facts.get(k, True) for k in ("can_commit", "returns_enabled", "review_current"))):
            return "lookup_only"
        if not facts.get("request_retained", True) or now >= body["expires_at"]:
            return "stop"
        return "cancel_then_reprepare"
    if body["state"] in ("cancelled", "rejected"):
        return "stop"
    return "lookup_only"


def main():
    root = TOOLS_DIR.parent / "contracts/assistant"
    folder = root / "returns/v1"
    require(folder.is_dir() and not folder.is_symlink(), "Invalid returns directory")
    actual_files = sorted(p.name for p in folder.iterdir() if p.name != "manifest.sha256")
    require(actual_files == MANIFEST_FILES, f"Unexpected files in returns/v1: {actual_files}")
    for name in MANIFEST_FILES:
        require(not (folder / name).is_symlink(), f"Symlink not allowed: {name}")
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Returns manifest mismatch")
    recomputed = "".join(
        f"{sha256((folder / name).read_bytes()).hexdigest()}  {name}\n" for name in MANIFEST_FILES
    ).encode("ascii")
    require(manifest == recomputed, "Returns source mismatch")

    base = parse((root / "v1/openapi.json").read_bytes())
    openings = parse((root / "openings/v1/openings.json").read_bytes())
    profile = parse((folder / "returns.json").read_bytes())
    fixtures = parse((folder / "examples.json").read_bytes())
    check_closed_local(profile)
    check_correspondence(profile, openings)

    operations = profile["x-operations"]
    require(set(fixtures) == set(operations) == VERBS, "Incomplete exchange set")

    invalid_text_base = (
        "", " ", "   ", " A", "A ", "\u00a0A", "A\u00a0", "\u2003A", "A\u2003",
        "\ufeffA", "A\ufeff", "A<B", "A>B", "A\u0000B", "A\n", "A\tB",
        "A\u0085B", "A\u061cB", "A\u200eB", "A\u200fB", "A\u200bB", "A\u2060B",
        "A\u2028B", "A\u2029B", "A\u202eB", "A\u2066B", "A\u00adB",
        "\U0001d159A", "A\U0001d173", "\U0001d17aA", "A\U000e0020",
    )
    invalid_text_100 = (*invalid_text_base, "A" * 101, 123, True, None)
    invalid_text_200 = (*invalid_text_base, "A" * 201, 123, True, None)
    invalid_raw_qty = (
        "", "0", "0.0", "0.00", "0.000000", "01", "00.5", "-1", "+1", "1.", ".5",
        "1.1234567", "100000000000000", " 1", "1 ", "1,0", "1e2", "١", 1, 1.5, None, True,
    )
    invalid_fixed6 = (
        "", "1", "1.0", "1.00000", "1.0000000", "01.000000", "00.500000",
        "-1.000000", "+1.000000", "100000000000000.000000", " 1.000000", "1.000000 ",
        "1e0", 1, 1.0, None, True,
    )
    invalid_amounts = (
        "", "0", "0.0", "0.1", "00.50", "01.00", "1", "1.5", "1.000",
        "100000000000000.00", "-1.00", "+1.00", "1,000.00", "1e2", "١٠.٠٠",
        "1.00 ", " 1.00", 1, 1.5, None, True,
    )
    invalid_dates = ("2026-13-01", "30-12-2026", "2026/12/30", "", None, 1, True)
    forbidden_actions = (
        "sale.void", "sale.draft", "sale.cash.partial", "purchase.return",
        "customer.opening", "vendor.opening", "stock.opening", "stock.increase",
    )

    checked = rejected = 0
    for verb, messages in fixtures.items():
        require(len(messages) >= 3, f"Missing exchanges for {verb}")
        for side in ("request", "response"):
            validator = build_validator(profile, base, operations[verb][side])
            for pair in messages:
                body = pair[side]
                validator.validate(body)
                checked += 1
                check_distinct_ids(body)

                invalid = [
                    body | {"model": "suggest"},
                    body | {"grant": True},
                    body | {"internal_id": 1},
                    body | {"posting_batch_id": 12},
                    body | {"sales_return_id": "01JSZX6QRP3T8X14AA00099999"},
                    body | {"cash_refund": "0.00"},
                    body | {"return_version": 2},
                    body | {"return_version": "1"},
                    body | {"return_version": True},
                    body | {"protocol_version": 2},
                    *[{k: v for k, v in body.items() if k != key} for key in body],
                    *[body | {disc: 1} for disc in FORBIDDEN_DISCRIMINATORS],
                ]
                if "form" in body:
                    form = body["form"]
                    for bad_action in forbidden_actions:
                        invalid.append(body | {"action": bad_action})
                    for bad_txt in invalid_text_100:
                        invalid.append(body | {"form": form | {"invoice_number": bad_txt}})
                        invalid.append(body | {"form": form | {"sku": bad_txt}})
                    for bad_qty in invalid_raw_qty:
                        invalid.append(body | {"form": form | {"quantity": bad_qty}})
                    for bad_reason in invalid_text_200:
                        invalid.append(body | {"form": form | {"reason": bad_reason}})
                    invalid += [
                        body | {"form": form | {"extra": True}},
                        body | {"form": form | {"currency": "ILS"}},
                        body | {"form": form | {"disposition": "restock"}},
                        body | {"form": form | {"cash_refund": "10.00"}},
                        body | {"form": form | {"warehouse": "MAIN"}},
                    ]
                if "terms" in body:
                    terms = body["terms"]
                    for bad_cur in ("USD", "JOD", "ils", "", None):
                        invalid.append(body | {"terms": terms | {"currency": bad_cur}})
                    for bad_disp in ("refund", "cash", "exchange", "scrap", "", None):
                        invalid.append(body | {"terms": terms | {"disposition": bad_disp}})
                    for bad_date in invalid_dates:
                        invalid.append(body | {"terms": terms | {"return_date": bad_date}})
                        invalid.append(body | {"terms": terms | {"invoice": terms["invoice"] | {"date": bad_date}}})
                    for bad_fixed in invalid_fixed6:
                        for qk in ("sold", "returned", "remaining", "quantity_base"):
                            invalid.append(body | {"terms": terms | {qk: bad_fixed}})
                    for qk in ("sold", "quantity_base"):
                        invalid.append(body | {"terms": terms | {qk: "0.000000"}})
                    for bad_amt in invalid_amounts:
                        for mk in ("subtotal", "discount", "tax", "total", "outstanding_before", "outstanding_after"):
                            invalid.append(body | {"terms": terms | {mk: bad_amt}})
                    invalid += [
                        body | {"terms": terms | {"total": "0.00"}},
                        body | {"terms": terms | {"line_id": "BAD"}},
                        body | {"terms": terms | {"unit_label": "X<Y"}},
                        body | {"terms": terms | {"invoice": terms["invoice"] | {"id": "BAD"}}},
                        body | {"terms": terms | {"invoice": terms["invoice"] | {"number": " INV"}}},
                        body | {"terms": terms | {"customer": terms["customer"] | {"label": " Bad"}}},
                        body | {"terms": terms | {"product": terms["product"] | {"id": "BAD"}}},
                        body | {"terms": terms | {"warehouse": terms["warehouse"] | {"extra": 1}}},
                        body | {"terms": terms | {"extra": True}},
                    ]
                if "record" in body:
                    rec = body["record"]
                    invalid += [
                        body | {"record": rec | {"id": "BAD"}},
                        body | {"record": rec | {"number": None}},
                        body | {"record": rec | {"number": ""}},
                        body | {"record": rec | {"number": "SR<1"}},
                        body | {"record": rec | {"posting_batch_id": "01JSZX6QRP3T8X14AA00099998"}},
                        body | {"record": rec | {"refund_id": "01JSZX6QRP3T8X14AA00099997"}},
                    ]
                for bad in invalid:
                    require(not validator.is_valid(bad), f"Open {verb} {side}: {bad!r}")
                    rejected += 1

    # Capabilities coverage.
    caps = [p["response"] for p in fixtures["capabilities"]]
    require([c["actions"] for c in caps] == [[ACTION], [ACTION], [], []], "Discovery drift")
    for allowed, denied in zip(caps[:2], caps[2:], strict=True):
        require(allowed["actor"]["id"] != denied["actor"]["id"], "Missing independent denied actor")
        require(allowed["company"] == denied["company"], "Denied shop drift")
        check_named(allowed["company"], "company")
        check_named(allowed["actor"], "actor")
        check_named(denied["actor"], "denied_actor")

    # Flows, revise modes, exact base-unit quantities, EN/AR coverage and receipts.
    results_by_review = {}
    languages = set()
    revise_modes = set()
    saw_prior = saw_fresh = saw_discount = saw_no_discount = saw_tax = saw_no_tax = False
    saw_full_zero = saw_same_day_invoice = saw_leading_zero_sku = saw_leading_zero_inv = saw_ar_ret_num = False

    for start, edit, save in zip(fixtures["prepare"], fixtures["revise"], fixtures["confirm"], strict=True):
        check_review_pair(start, edit)
        check_confirm_receipt(edit["response"], save)
        f1 = start["response"]["terms"]["form"]
        f2 = edit["response"]["terms"]["form"]
        qty_changed = f1["quantity"] != f2["quantity"]
        reason_changed = f1["reason"] != f2["reason"]
        revise_modes.add(("both" if qty_changed and reason_changed else ("qty" if qty_changed else "reason")))
        languages.add(edit["response"]["company"]["label"])

        with localcontext() as ctx:
            ctx.prec = 64
            for entry in (start, edit):
                t = entry["response"]["terms"]
                require(t["return_date"] == SHOP_DATE, "Wrong synthetic shop date")
                require(Decimal(t["quantity_base"]) == Decimal(t["form"]["quantity"]),
                        "Expected exact base-unit fixture quantity_base == form.quantity")
                saw_prior = saw_prior or Decimal(t["returned"]) > 0
                saw_fresh = saw_fresh or Decimal(t["returned"]) == 0
                saw_discount = saw_discount or Decimal(t["discount"]) > 0
                saw_no_discount = saw_no_discount or Decimal(t["discount"]) == 0
                saw_tax = saw_tax or Decimal(t["tax"]) > 0
                saw_no_tax = saw_no_tax or Decimal(t["tax"]) == 0
                saw_full_zero = saw_full_zero or (Decimal(t["remaining"]) == 0 and Decimal(t["outstanding_after"]) == 0)
                saw_same_day_invoice = saw_same_day_invoice or t["invoice"]["date"] == t["return_date"]
                saw_leading_zero_sku = saw_leading_zero_sku or t["form"]["sku"].startswith("00")
                saw_leading_zero_inv = saw_leading_zero_inv or t["invoice"]["number"].startswith("00")

        res = save["response"]
        saw_ar_ret_num = saw_ar_ret_num or any(0x0600 <= ord(c) <= 0x06FF for c in res["record"]["number"])
        key = (res["operation_ref"], res["review_ref"], res["revision"])
        require(key not in results_by_review, "Repeated return receipt")
        results_by_review[key] = res

    require(languages == {"Test shop", "دكان الاختبار"}, "Missing bilingual flows")
    require(revise_modes == {"qty", "reason", "both"}, "Missing revise mode coverage")
    require(saw_prior and saw_fresh, "Missing prior/fresh return coverage")
    require(saw_discount and saw_no_discount, "Missing discount coverage")
    require(saw_tax and saw_no_tax, "Missing tax coverage")
    require(saw_full_zero and saw_same_day_invoice, "Missing full-return or same-day invoice coverage")
    require(saw_leading_zero_sku and saw_leading_zero_inv and saw_ar_ret_num, "Missing reference coverage")

    saved_status = []
    for pair in fixtures["status"]:
        check_status_pair(pair)
        if pair["response"]["state"] == "saved":
            saved_status.append(pair["response"])
    require(saved_status == list(results_by_review.values()), "Lost-response receipt drift")
    require({"saved", "in_progress", "unknown", "rejected", "cancelled", "known_absent"}
            == {p["response"]["state"] for p in fixtures["status"]}, "Missing status states")

    for pair in fixtures["cancel"]:
        check_cancel_pair(pair, results_by_review)
    require({"cancelled", "saved"} == {p["response"]["state"] for p in fixtures["cancel"]},
            "Missing cancel outcomes")

    # Header normalization checks (void distinction).
    require(normalize_record_status_header("posted") == "posted", "posted header rejected")
    require(normalize_record_status_header("void") == "void", "void header rejected")
    for h in (None, "", "reversed", "draft", "POSTED", "VOID", "cancelled", "unverified"):
        require(normalize_record_status_header(h) == "unverified", f"Unsupported header accepted: {h!r}")

    # Policy oracle checks.
    r0, s0 = fixtures["revise"][0], fixtures["confirm"][0]
    r1, s1 = fixtures["revise"][1], fixtures["confirm"][1]
    status_validator = build_validator(profile, base, operations["status"]["response"])

    def conflict_cmd(approved, other, key):
        cmd = {k: (approved[k] if k == key else other[k]) for k in approved if k != "payload_digest"}
        cmd["payload_digest"] = payload_digest(cmd)
        return cmd

    policy_checks = 0
    for expected_outcome, cmd, facts in (
        ("COMMIT_ONCE", s0["request"], {}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"sales_return_create": False}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"sales_return_post": False}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"sales_invoice_view": False}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"customers_view": False}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"inventory_stock_view": False}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"sales_return_view": False}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"assistant_use": False}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"channel": "messaging"}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"admin_override": True}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"impersonating": True}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"support_view": True}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"membership_active": False}),
        ("STOPPED", s0["request"], {"returns_enabled": False}),
        ("STOPPED", s0["request"], {"records_enabled": False}),
        ("STOPPED", s0["request"], {"workflows_enabled": False}),
        ("ORIGINAL_RECEIPT", s0["request"], {"committed": True}),
        ("PENDING", s0["request"], {"in_flight": True}),
        ("CONFLICT", conflict_cmd(s0["request"], s1["request"], "request_key"), {"committed": True}),
        ("CONFLICT", conflict_cmd(s0["request"], s1["request"], "client_event_id"), {"committed": True}),
        ("CONFLICT", conflict_cmd(s0["request"], s1["request"], "action_ref"), {"in_flight": True}),
        ("CONFLICT", s0["request"], {"prior_key_conflict": True}),
        ("STALE_REVIEW", s0["request"], {"cancelled": True}),
        ("STALE_REVIEW", s0["request"], {"invoice_posted": False}),
        ("STALE_REVIEW", s0["request"], {"ambiguous_sku": True}),
        ("STALE_REVIEW", s0["request"], {"product_inactive": True}),
        ("STALE_REVIEW", s0["request"], {"expiry_tracked": True}),
        ("STALE_REVIEW", s0["request"], {"warehouse_ineligible": True}),
        ("STALE_REVIEW", s0["request"], {"exceeds_remaining": True}),
        ("STALE_REVIEW", s0["request"], {"currency": "USD"}),
        ("STALE_REVIEW", s0["request"], {"shop_date": "2026-12-31"}),
        ("STALE_REVIEW", s0["request"], {"now": "2026-12-30T09:05:00Z"}),
    ):
        require(confirm_decision(r0["response"], s0["request"], cmd, facts) == expected_outcome,
                f"Confirm policy mismatch for {expected_outcome} ({facts})")
        policy_checks += 1

    f2_status = {p["response"]["state"]: p for p in fixtures["status"]
                 if p["request"]["operation_ref"] == r1["response"]["operation_ref"]}
    for expected_outcome, state, facts in (
        ("keep_original", "saved", {"record_status_header": "posted", "allow_void": False}),
        ("lookup_only", "saved", {"record_status_header": "void", "allow_void": False}),
        ("keep_original", "saved", {"record_status_header": "void", "allow_void": True}),
        ("keep_original", "saved", {"record_status_header": "posted", "assistant_use": False, "returns_enabled": False}),
        ("keep_original", "saved", {"record_status_header": "void", "assistant_use": False, "returns_enabled": False}),
        ("lookup_only", "saved", {"record_status_header": "reversed"}),
        ("lookup_only", "saved", {"record_status_header": "draft"}),
        ("lookup_only", "saved", {"record_status_header": None}),
        ("clear_scope", "saved", {"http": 401}),
        ("clear_scope", "saved", {"http": 403}),
        ("clear_scope", "saved", {"sales_return_view": False}),
        ("clear_scope", "saved", {"sales_invoice_view": False}),
        ("clear_scope", "saved", {"customers_view": False}),
        ("clear_scope", "saved", {"inventory_stock_view": False}),
        ("clear_scope", "saved", {"channel": "messaging"}),
        ("clear_scope", "saved", {"impersonating": True}),
        ("clear_scope", "saved", {"support_view": True}),
        ("lookup_only", "saved", {"http": 503}),
        ("lookup_only", "unknown", {}),
        ("lookup_only", "in_progress", {}),
        ("stop", "cancelled", {}),
        ("stop", "rejected", {}),
        ("cancel_then_reprepare", "known_absent", {}),
        ("stop", "known_absent", {"now": "2026-12-30T09:05:00Z"}),
        ("lookup_only", "known_absent", {"returns_enabled": False}),
    ):
        pair = f2_status[state]
        require(recovery_decision(r1["response"], pair["request"], pair["response"], status_validator, facts) == expected_outcome,
                f"Recovery policy mismatch for {expected_outcome} ({state}, {facts})")
        policy_checks += 1

    saved_f2 = f2_status["saved"]
    for role, bad_id in reviewed_ulids(r1["response"]).items():
        bad = mutate(saved_f2["response"], "record.id", bad_id)
        require(recovery_decision(r1["response"], saved_f2["request"], bad, status_validator, {}) == "lookup_only",
                f"Accepted reused {role} ULID during recovery")
        policy_checks += 1

    # Negative economic and semantic checks.
    semantic_negatives = 0

    def neg(fn, label):
        nonlocal semantic_negatives
        expect_rejected(fn, label)
        semantic_negatives += 1

    base_terms = fixtures["prepare"][0]["response"]["terms"]
    economic_mutations = [
        ("remaining", "7.000000"),
        ("remaining", "9.000000"),
        ("form.quantity", "11"),
        ("returned", "9.000000"),
        ("sold", "0.000000"),
        ("quantity_base", "0.000000"),
        ("subtotal", "99.00"),
        ("discount", "11.00"),
        ("tax", "15.00"),
        ("total", "104.41"),
        ("outstanding_after", "417.59"),
        ("outstanding_before", "100.00"),
        ("currency", "USD"),
        ("disposition", "cash"),
        ("return_date", "2026-12-29"),
        ("invoice.date", "2026-12-31"),
        ("invoice.date", "2026-02-30"),
        ("invoice.date", "2026-02-29"),
        ("invoice.number", "INV-2026-412"),
        ("form.sku", "e\u0301-1"),
        ("form.reason", "cafe\u0301"),
        ("customer.label", "ش\u064a\u0654"),
        ("form.reason", "bad<reason>"),
        ("line_id", base_terms["invoice"]["id"]),
        ("warehouse.id", base_terms["product"]["id"]),
    ]
    for path, value in economic_mutations:
        neg(lambda p=path, v=value: check_return_terms(ACTION, mutate(base_terms, p, v)), f"{path}={value!r}")

    zero_total = deepcopy(base_terms)
    zero_total.update({"subtotal": "10.00", "discount": "10.00", "tax": "0.00", "total": "0.00",
                       "outstanding_after": zero_total["outstanding_before"]})
    neg(lambda: check_return_terms(ACTION, zero_total), "zero total")

    excess_discount = deepcopy(base_terms)
    excess_discount.update({"subtotal": "5.00", "discount": "10.00", "tax": "109.40", "total": "104.40"})
    neg(lambda: check_return_terms(ACTION, excess_discount), "discount > subtotal")

    for hidden in ("\u180b", "\ufe0f", "\U000e0100"):
        neg(lambda h=hidden: check_return_terms(ACTION, mutate(base_terms, "form.reason", "r" + h)),
            f"hidden selector U+{ord(hidden):04X}")

    # Revise invariants.
    def bad_revise(mutator):
        pair = deepcopy(fixtures["revise"][0])
        mutator(pair)
        pair["response"]["review_digest"] = digest({
            "action": pair["response"]["action"],
            "terms": pair["response"]["terms"],
        })
        return pair

    neg(lambda: check_review_pair(fixtures["prepare"][0], bad_revise(
        lambda p: (
            p["request"]["form"].__setitem__("sku", "OTHER"),
            p["response"]["terms"]["form"].__setitem__("sku", "OTHER"),
        )
    )), "revise changed sku")
    neg(lambda: check_review_pair(fixtures["prepare"][0], bad_revise(
        lambda p: p["response"]["terms"]["warehouse"].__setitem__("id", "01JSZX6QRP3T8X14AA00099991")
    )), "revise changed warehouse")
    neg(lambda: check_review_pair(fixtures["prepare"][0], bad_revise(
        lambda p: p["response"]["terms"].__setitem__("outstanding_before", "600.00")
    )), "revise changed outstanding_before")
    neg(lambda: check_review_pair(fixtures["prepare"][0], bad_revise(
        lambda p: (
            p["request"].__setitem__("form", deepcopy(fixtures["prepare"][0]["request"]["form"])),
            p["response"].__setitem__("terms", deepcopy(fixtures["prepare"][0]["response"]["terms"])),
        )
    )), "revise no-op")
    neg(lambda: check_review_pair(fixtures["prepare"][1], bad_revise(
        lambda p: (
            p.__setitem__("request", deepcopy(fixtures["revise"][1]["request"])),
            p.__setitem__("response", deepcopy(fixtures["revise"][1]["response"])),
            p["response"]["terms"].__setitem__("tax", "2.41"),
            p["response"]["terms"].__setitem__("total", "17.41"),
            p["response"]["terms"].__setitem__("outstanding_after", "69.59"),
        )
    )), "reason-only revise changed amounts")

    # Receipt record collisions and invalid return_number.
    for role, bad_id in reviewed_ulids(r0["response"]).items():
        neg(lambda bi=bad_id: check_confirm_receipt(r0["response"], mutate(s0, "response.record.id", bi)),
            f"record.id reused {role}")
    for bad_num in (None, "", "SR<1", "cafe\u0301"):
        neg(lambda bn=bad_num: check_confirm_receipt(r0["response"], mutate(s0, "response.record.number", bn)),
            f"invalid record.number {bad_num!r}")

    print(
        f"Assistant returns {EXPECTED_MANIFEST}: {len(operations)} operations, "
        f"{checked} messages, {rejected} schema negative checks, "
        f"{semantic_negatives} semantic negative checks, {policy_checks} policy checks"
    )


if __name__ == "__main__":
    main()
