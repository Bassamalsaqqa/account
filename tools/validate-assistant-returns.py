"""Validate the optional sales and purchase returns v1 profile and synthetic evidence offline."""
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

SALE_ACTION = "sale.return"
PURCHASE_ACTION = "purchase.return"
ACTION_SPECS = {
    SALE_ACTION: {
        "doc_number_key": "invoice_number",
        "source_key": "invoice",
        "party_key": "customer",
        "qty_key": "sold",
        "disposition": "restock",
        "other_action": PURCHASE_ACTION,
        "form_def": "#/$defs/SaleReturnForm",
        "terms_def": "#/$defs/SaleReturnTerms",
        "posted_fact": "invoice_posted",
        "record_prefix": "SR",
    },
    PURCHASE_ACTION: {
        "doc_number_key": "purchase_number",
        "source_key": "purchase",
        "party_key": "vendor",
        "qty_key": "purchased",
        "disposition": "supplier_return",
        "other_action": SALE_ACTION,
        "form_def": "#/$defs/PurchaseReturnForm",
        "terms_def": "#/$defs/PurchaseReturnTerms",
        "posted_fact": "purchase_posted",
        "record_prefix": "PR",
    },
}
ACTIONS = tuple(ACTION_SPECS)
VERBS = {"capabilities", "prepare", "revise", "confirm", "status", "cancel"}
EXPECTED_SALE_EXAMPLES_SHA256 = "35c7def4caf864dab516288432a3fefc1f7ee38aef2c001ea3a61deb81483738"
EXPECTED_MANIFEST = "e3a2d829ae97bd427099e5fb0186c6a15cb624e06ad86bff42c8302953ba6595"
MANIFEST_FILES = ["README.md", "examples.json", "purchase-examples.json", "returns.json"]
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
COMMON_TERMS_KEYS = {
    "form", "product", "warehouse", "unit_label", "line_id",
    "return_date", "currency", "disposition", "returned", "remaining",
    "quantity_base", "subtotal", "discount", "tax", "total",
    "outstanding_before", "outstanding_after",
}


def spec_for(action):
    require(action in ACTION_SPECS, f"Unknown action: {action}")
    return ACTION_SPECS[action]


def form_keys(action):
    spec = spec_for(action)
    return {spec["doc_number_key"], "sku", "quantity", "reason"}


def terms_keys(action):
    spec = spec_for(action)
    return COMMON_TERMS_KEYS | {spec["source_key"], spec["party_key"], spec["qty_key"]}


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


def check_action_binding(schema_def, field_name, target_key):
    expected = [
        {
            "if": {"properties": {"action": {"const": action}}, "required": ["action"]},
            "then": {
                "properties": {field_name: {"$ref": spec[target_key]}},
                "required": [field_name],
            },
        }
        for action, spec in ACTION_SPECS.items()
    ]
    require(schema_def.get("allOf") == expected, f"Action binding drift for {field_name}")


def check_correspondence(profile, openings):
    defs = profile["$defs"]
    require(profile["x-operations"] == openings["x-operations"], "x-operations drift against openings/v1")
    for schema_name in (
        "CapabilitiesRequest", "Capabilities", "PrepareRequest", "ReviseRequest",
        "Review", "ConfirmRequest", "Result", "StatusRequest", "Status",
        "ProvenAbsence", "CancelRequest", "Cancelled",
    ):
        ret_req = {k.replace("return_version", "opening_version")
                   for k in defs[schema_name]["required"]}
        open_req = set(openings["$defs"][schema_name]["required"])
        require(ret_req == open_req, f"Envelope required keys drift for {schema_name}")
    require(defs["Action"]["enum"] == list(ACTIONS), "Action enum drift")
    cap_actions = defs["Capabilities"]["properties"]["actions"]
    require(cap_actions["maxItems"] == len(ACTIONS) and cap_actions["uniqueItems"] is True,
            "Capabilities actions constraints drift")
    require(defs["ReturnForm"] == {"oneOf": [{"$ref": s["form_def"]} for s in ACTION_SPECS.values()]},
            "ReturnForm oneOf drift")
    require(defs["ReturnTerms"] == {"oneOf": [{"$ref": s["terms_def"]} for s in ACTION_SPECS.values()]},
            "ReturnTerms oneOf drift")
    check_action_binding(defs["PrepareRequest"], "form", "form_def")
    check_action_binding(defs["ReviseRequest"], "form", "form_def")
    check_action_binding(defs["Review"], "terms", "terms_def")
    rec = defs["ReturnRecord"]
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
    spec = spec_for(review["action"])
    terms = review["terms"]
    src_key, party_key = spec["source_key"], spec["party_key"]
    return {
        "company": review["company"]["id"],
        "actor": review["actor"]["id"],
        src_key: terms[src_key]["id"],
        party_key: terms[party_key]["id"],
        "product": terms["product"]["id"],
        "warehouse": terms["warehouse"]["id"],
        "line_id": terms["line_id"],
    }


def check_return_terms(action, terms, shop_date=SHOP_DATE):
    spec = spec_for(action)
    doc_key = spec["doc_number_key"]
    src_key = spec["source_key"]
    party_key = spec["party_key"]
    qty_key = spec["qty_key"]

    require(isinstance(terms, dict) and set(terms) == terms_keys(action), "Unexpected terms keys")
    require(terms["currency"] == "ILS", "Currency must be ILS")
    require(terms["disposition"] == spec["disposition"], f"Disposition must be {spec['disposition']}")

    form = terms["form"]
    require(isinstance(form, dict) and set(form) == form_keys(action), "Unexpected form keys")
    check_clean_text(form[doc_key], 100, doc_key)
    check_clean_text(form["sku"], 100, "sku")
    check_clean_text(form["reason"], 200, "reason")

    src = terms[src_key]
    require(isinstance(src, dict) and set(src) == {"id", "number", "date"}, f"Invalid {src_key} object")
    check_ulid(src["id"], f"{src_key}.id")
    check_clean_text(src["number"], 100, f"{src_key}.number")
    require(src["number"] == form[doc_key], f"{src_key}.number must match form.{doc_key}")
    src_date = check_calendar_date(src["date"], f"{src_key}.date")
    ret_date = check_calendar_date(terms["return_date"], "return_date")
    shop_d = check_calendar_date(shop_date, "shop_date")
    require(ret_date == shop_d, "return_date must equal shop today")
    require(src_date <= ret_date, f"{src_key}.date cannot be after return_date")

    for name in (party_key, "product", "warehouse"):
        check_named(terms[name], name)
    check_clean_text(terms["unit_label"], 200, "unit_label")
    check_ulid(terms["line_id"], "line_id")

    term_ids = [src["id"], terms[party_key]["id"], terms["product"]["id"],
                terms["warehouse"]["id"], terms["line_id"]]
    require(len(term_ids) == len(set(term_ids)), "Overlapping ULIDs in terms")

    raw_qty = form["quantity"]
    require(isinstance(raw_qty, str) and RAW_QTY_RE.fullmatch(raw_qty) is not None, "Invalid quantity syntax")
    for name in (qty_key, "quantity_base"):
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
        source_qty = Decimal(terms[qty_key])
        returned = Decimal(terms["returned"])
        remaining = Decimal(terms["remaining"])
        qty_base = Decimal(terms["quantity_base"])
        require(0 < qty <= MAX_QTY_6, "quantity out of bounds")
        require(0 < source_qty <= MAX_QTY_6 and 0 < qty_base <= MAX_QTY_6,
                f"{qty_key}/quantity_base must be positive")
        require(0 <= returned <= MAX_QTY_6 and 0 <= remaining <= MAX_QTY_6, "returned/remaining out of bounds")
        require(source_qty - returned - qty == remaining,
                f"{qty_key} - returned - form.quantity must equal remaining")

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


def check_review_pair(action, start, edit):
    spec = spec_for(action)
    doc_key = spec["doc_number_key"]
    src_key = spec["source_key"]
    party_key = spec["party_key"]
    qty_key = spec["qty_key"]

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
        require(resp["action"] == entry["request"]["action"] == action, "Action drift")
        terms = resp["terms"]
        require(terms["form"] == entry["request"]["form"], "Form drift")
        require(resp["review_digest"] == digest({"action": resp["action"], "terms": terms}),
                "Review digest drift")
        check_return_terms(resp["action"], terms)
        ids = list(reviewed_ulids(resp).values())
        require(len(ids) == len(set(ids)), "Overlapping reviewed ULIDs")

    t1, t2 = first["terms"], review["terms"]
    for key in (src_key, party_key, "product", "warehouse", "unit_label", "line_id",
                "return_date", "currency", "disposition", qty_key, "returned", "outstanding_before"):
        require(t1[key] == t2[key], f"Source drift across revise: {key}")
    f1, f2 = t1["form"], t2["form"]
    require(f1[doc_key] == f2[doc_key] and f1["sku"] == f2["sku"],
            "Source selector changed across revise")
    qty_changed = f1["quantity"] != f2["quantity"]
    reason_changed = f1["reason"] != f2["reason"]
    require(qty_changed or reason_changed, "Revise changed neither quantity nor reason")
    if not qty_changed:
        for key in ("remaining", "quantity_base", "subtotal", "discount", "tax", "total", "outstanding_after"):
            require(t1[key] == t2[key], f"Economic field drifted on reason-only revise: {key}")


def check_confirm_receipt(action, review, save):
    spec_for(action)
    event = save["request"]
    result = save["response"]
    require(event["payload_digest"] == payload_digest(event), "Payload digest drift")
    for key in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"):
        require(review[key] == event[key], "Confirm parent drift")
    for key in ("operation_ref", "review_ref", "revision", "request_key", "client_event_id",
                "payload_digest", "review_digest"):
        require(event[key] == result[key], "Receipt drift")
    require(result["action"] == review["action"] == action, "Swapped receipt action")
    require(result["company_id"] == review["company"]["id"], "Company drift")
    record = result["record"]
    require(isinstance(record, dict) and set(record) == {"id", "number"}, "Unexpected record shape")
    check_ulid(record["id"], "record.id")
    check_clean_text(record["number"], 100, "record.number")
    require(record["id"] not in set(reviewed_ulids(review).values()),
            "Return ID reused by reviewed entity")


def has_recovery_grants(action, facts):
    spec_for(action)
    if action == SALE_ACTION:
        return (
            facts.get("customers_view", True)
            and facts.get("inventory_stock_view", True)
            and facts.get("sales_invoice_view", True)
            and facts.get("sales_return_view", True)
        )
    return (
        facts.get("vendors_view", True)
        and facts.get("purchasing_purchase_view", True)
        and facts.get("purchasing_cost_view", True)
        and facts.get("purchasing_return_view", True)
        and facts.get("inventory_stock_view", True)
    )


def has_return_grants(action, facts):
    if not has_recovery_grants(action, facts):
        return False
    if action == SALE_ACTION:
        return facts.get("sales_return_create", True) and facts.get("sales_return_post", True)
    return facts.get("purchasing_return_manage", True) and facts.get("ai_purchases_use", True)


def confirm_decision(review, approved, command, facts):
    action = review["action"]
    spec = spec_for(action)
    channel = facts.get("channel", "web")
    if (channel not in ("web", "native")
            or not facts.get("authorized", True)
            or not facts.get("membership_active", True)
            or not facts.get("binding_current", True)
            or not facts.get("assistant_use", True)
            or not has_return_grants(action, facts)
            or facts.get("admin_override", False)
            or facts.get("impersonating", False)
            or facts.get("support_view", False)):
        return "DENIED_WITHOUT_DATA"
    if (not facts.get("workflows_enabled", True)
            or not facts.get("records_enabled", True)
            or not facts.get("returns_enabled", True)
            or (action == PURCHASE_ACTION and not facts.get("purchase_returns_enabled", True))):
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
            or not facts.get(spec["posted_fact"], True)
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
    action = review["action"]
    spec_for(action)
    channel = facts.get("channel", "web")
    if (facts.get("http") in (401, 403)
            or channel not in ("web", "native")
            or not facts.get("authorized", True)
            or not facts.get("membership_active", True)
            or not facts.get("binding_current", True)
            or not facts.get("scope_current", True)
            or not has_recovery_grants(action, facts)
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
        if (body["action"] != action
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
        gates_ok = (
            facts.get("can_commit", True)
            and facts.get("returns_enabled", True)
            and (action != PURCHASE_ACTION or facts.get("purchase_returns_enabled", True))
            and facts.get("review_current", True)
        )
        if (body["review_ref"] != review["review_ref"]
                or body["revision"] != review["revision"]
                or body["review_digest"] != review["review_digest"]
                or body["expires_at"] != review["expires_at"]
                or body["lookup_id"] != lookup_req["lookup_id"]
                or not gates_ok):
            return "lookup_only"
        if not facts.get("request_retained", True) or now >= body["expires_at"]:
            return "stop"
        return "cancel_then_reprepare"
    if body["state"] in ("cancelled", "rejected"):
        return "stop"
    return "lookup_only"


def validate_fixture_set(action, fixtures, other_fixtures, profile, base, invalid_sets):
    spec = spec_for(action)
    other_spec = spec_for(spec["other_action"])
    doc_key = spec["doc_number_key"]
    src_key = spec["source_key"]
    party_key = spec["party_key"]
    qty_key = spec["qty_key"]
    other_form = other_fixtures["prepare"][0]["request"]["form"]
    other_terms = other_fixtures["prepare"][0]["response"]["terms"]

    operations = profile["x-operations"]
    require(set(fixtures) == set(operations) == VERBS, f"Incomplete exchange set for {action}")

    forbidden_actions = (
        "sale.void", "sale.draft", "sale.cash.partial", "purchase.draft",
        "purchase.void", "customer.opening", "vendor.opening", "stock.opening",
        "stock.increase", "stock.increase_priced",
    )
    bad_disps = ("refund", "cash", "exchange", "scrap", other_spec["disposition"], "", None)

    checked = rejected = 0
    for verb, messages in fixtures.items():
        require(len(messages) >= 3, f"Missing exchanges for {action} {verb}")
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
                    body | {"purchase_return_id": "01JSZX6QRP3T8X14AA00099996"},
                    body | {"cash_refund": "0.00"},
                    body | {"return_version": 2},
                    body | {"return_version": "1"},
                    body | {"return_version": True},
                    body | {"protocol_version": 2},
                    *[{k: v for k, v in body.items() if k != key} for key in body],
                    *[body | {disc: 1} for disc in FORBIDDEN_DISCRIMINATORS],
                ]
                if "actions" in body:
                    for bad_actions in (
                        [SALE_ACTION, SALE_ACTION],
                        [PURCHASE_ACTION, PURCHASE_ACTION],
                        [SALE_ACTION, PURCHASE_ACTION, SALE_ACTION],
                        ["sale.void"],
                        ["purchase.draft"],
                        ["stock.increase_priced"],
                    ):
                        invalid.append(body | {"actions": bad_actions})
                if "form" in body:
                    form = body["form"]
                    for bad_action in (*forbidden_actions, spec["other_action"]):
                        invalid.append(body | {"action": bad_action})
                    # Cross-action form substitutions.
                    invalid.append(body | {"form": other_form})
                    invalid.append(body | {"form": form | {other_spec["doc_number_key"]: "CROSS-001"}})
                    if action == PURCHASE_ACTION:
                        invalid.append(body | {"form": form | {"supplier_invoice_number": "SUP-001"}})
                    for bad_txt in invalid_sets["text_100"]:
                        invalid.append(body | {"form": form | {doc_key: bad_txt}})
                        invalid.append(body | {"form": form | {"sku": bad_txt}})
                    for bad_qty in invalid_sets["raw_qty"]:
                        invalid.append(body | {"form": form | {"quantity": bad_qty}})
                    for bad_reason in invalid_sets["text_200"]:
                        invalid.append(body | {"form": form | {"reason": bad_reason}})
                    invalid += [
                        body | {"form": form | {"extra": True}},
                        body | {"form": form | {"currency": "ILS"}},
                        body | {"form": form | {"disposition": spec["disposition"]}},
                        body | {"form": form | {"cash_refund": "10.00"}},
                        body | {"form": form | {"warehouse": "MAIN"}},
                    ]
                if "terms" in body:
                    terms = body["terms"]
                    # Cross-action terms substitutions.
                    invalid.append(body | {"terms": other_terms})
                    invalid.append(body | {"terms": terms | {"form": other_form}})
                    invalid.append(body | {"terms": terms | {other_spec["source_key"]: other_terms[other_spec["source_key"]]}})
                    invalid.append(body | {"terms": terms | {other_spec["party_key"]: other_terms[other_spec["party_key"]]}})
                    invalid.append(body | {"terms": terms | {other_spec["qty_key"]: other_terms[other_spec["qty_key"]]}})
                    swapped_src = {k: v for k, v in terms.items() if k != src_key} | {other_spec["source_key"]: terms[src_key]}
                    swapped_party = {k: v for k, v in terms.items() if k != party_key} | {other_spec["party_key"]: terms[party_key]}
                    swapped_qty = {k: v for k, v in terms.items() if k != qty_key} | {other_spec["qty_key"]: terms[qty_key]}
                    invalid.extend([body | {"terms": swapped_src}, body | {"terms": swapped_party}, body | {"terms": swapped_qty}])
                    for bad_cur in ("USD", "JOD", "ils", "", None):
                        invalid.append(body | {"terms": terms | {"currency": bad_cur}})
                    for bad_disp in bad_disps:
                        invalid.append(body | {"terms": terms | {"disposition": bad_disp}})
                    for bad_date in invalid_sets["dates"]:
                        invalid.append(body | {"terms": terms | {"return_date": bad_date}})
                        invalid.append(body | {"terms": terms | {src_key: terms[src_key] | {"date": bad_date}}})
                    for bad_fixed in invalid_sets["fixed6"]:
                        for qk in (qty_key, "returned", "remaining", "quantity_base"):
                            invalid.append(body | {"terms": terms | {qk: bad_fixed}})
                    for qk in (qty_key, "quantity_base"):
                        invalid.append(body | {"terms": terms | {qk: "0.000000"}})
                    for bad_amt in invalid_sets["amounts"]:
                        for mk in ("subtotal", "discount", "tax", "total", "outstanding_before", "outstanding_after"):
                            invalid.append(body | {"terms": terms | {mk: bad_amt}})
                    invalid += [
                        body | {"terms": terms | {"total": "0.00"}},
                        body | {"terms": terms | {"line_id": "BAD"}},
                        body | {"terms": terms | {"unit_label": "X<Y"}},
                        body | {"terms": terms | {src_key: terms[src_key] | {"id": "BAD"}}},
                        body | {"terms": terms | {src_key: terms[src_key] | {"number": " INV"}}},
                        body | {"terms": terms | {party_key: terms[party_key] | {"label": " Bad"}}},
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
                        body | {"record": rec | {"number": f"{spec['record_prefix']}<1"}},
                        body | {"record": rec | {"posting_batch_id": "01JSZX6QRP3T8X14AA00099998"}},
                        body | {"record": rec | {"refund_id": "01JSZX6QRP3T8X14AA00099997"}},
                    ]
                for bad in invalid:
                    require(not validator.is_valid(bad), f"Open {action} {verb} {side}: {bad!r}")
                    rejected += 1
    return checked, rejected


def validate_flow_set(action, fixtures):
    spec = spec_for(action)
    src_key = spec["source_key"]
    results_by_review = {}
    languages = set()
    revise_modes = set()
    saw_prior = saw_fresh = saw_discount = saw_no_discount = saw_tax = saw_no_tax = False
    saw_full_zero = saw_same_day = saw_leading_zero_sku = saw_leading_zero_doc = saw_ar_ret_num = False

    for start, edit, save in zip(fixtures["prepare"], fixtures["revise"], fixtures["confirm"], strict=True):
        check_review_pair(action, start, edit)
        check_confirm_receipt(action, edit["response"], save)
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
                require(t["return_date"] == SHOP_DATE, f"Wrong synthetic shop date for {action}")
                require(Decimal(t["quantity_base"]) == Decimal(t["form"]["quantity"]),
                        f"Expected exact base-unit fixture quantity_base == form.quantity for {action}")
                saw_prior = saw_prior or Decimal(t["returned"]) > 0
                saw_fresh = saw_fresh or Decimal(t["returned"]) == 0
                saw_discount = saw_discount or Decimal(t["discount"]) > 0
                saw_no_discount = saw_no_discount or Decimal(t["discount"]) == 0
                saw_tax = saw_tax or Decimal(t["tax"]) > 0
                saw_no_tax = saw_no_tax or Decimal(t["tax"]) == 0
                saw_full_zero = saw_full_zero or (Decimal(t["remaining"]) == 0 and Decimal(t["outstanding_after"]) == 0)
                saw_same_day = saw_same_day or t[src_key]["date"] == t["return_date"]
                saw_leading_zero_sku = saw_leading_zero_sku or t["form"]["sku"].startswith("00")
                saw_leading_zero_doc = saw_leading_zero_doc or t[src_key]["number"].startswith("00")

        res = save["response"]
        saw_ar_ret_num = saw_ar_ret_num or any(0x0600 <= ord(c) <= 0x06FF for c in res["record"]["number"])
        key = (res["operation_ref"], res["review_ref"], res["revision"])
        require(key not in results_by_review, f"Repeated return receipt for {action}")
        results_by_review[key] = res

    require(languages == {"Test shop", "دكان الاختبار"}, f"Missing bilingual flows for {action}")
    require(revise_modes == {"qty", "reason", "both"}, f"Missing revise mode coverage for {action}")
    require(saw_prior and saw_fresh, f"Missing prior/fresh return coverage for {action}")
    require(saw_discount and saw_no_discount, f"Missing discount coverage for {action}")
    require(saw_tax and saw_no_tax, f"Missing tax coverage for {action}")
    require(saw_full_zero and saw_same_day, f"Missing full-return or same-day coverage for {action}")
    require(saw_leading_zero_sku and saw_leading_zero_doc and saw_ar_ret_num,
            f"Missing reference coverage for {action}")

    saved_status = []
    for pair in fixtures["status"]:
        check_status_pair(pair)
        if pair["response"]["state"] == "saved":
            saved_status.append(pair["response"])
    require(saved_status == list(results_by_review.values()), f"Lost-response receipt drift for {action}")
    require({"saved", "in_progress", "unknown", "rejected", "cancelled", "known_absent"}
            == {p["response"]["state"] for p in fixtures["status"]}, f"Missing status states for {action}")

    for pair in fixtures["cancel"]:
        check_cancel_pair(pair, results_by_review)
    require({"cancelled", "saved"} == {p["response"]["state"] for p in fixtures["cancel"]},
            f"Missing cancel outcomes for {action}")

    return results_by_review


def validate_policy_for_action(action, fixtures, other_action, status_validator):
    r0, s0 = fixtures["revise"][0], fixtures["confirm"][0]
    r1, s1 = fixtures["revise"][1], fixtures["confirm"][1]
    spec = spec_for(action)

    def conflict_cmd(approved, other, key):
        cmd = {k: (approved[k] if k == key else other[k]) for k in approved if k != "payload_digest"}
        cmd["payload_digest"] = payload_digest(cmd)
        return cmd

    if action == SALE_ACTION:
        grant_denials = (
            {"sales_return_create": False},
            {"sales_return_post": False},
            {"sales_invoice_view": False},
            {"customers_view": False},
            {"inventory_stock_view": False},
            {"sales_return_view": False},
        )
        recovery_denials = (
            {"sales_return_view": False},
            {"sales_invoice_view": False},
            {"customers_view": False},
            {"inventory_stock_view": False},
        )
        stop_cases = (
            {"returns_enabled": False},
            {"records_enabled": False},
            {"workflows_enabled": False},
        )
        extra_saved_ok = {"assistant_use": False, "returns_enabled": False}
    else:
        grant_denials = (
            {"vendors_view": False},
            {"purchasing_purchase_view": False},
            {"purchasing_cost_view": False},
            {"purchasing_return_view": False},
            {"inventory_stock_view": False},
            {"purchasing_return_manage": False},
            {"ai_purchases_use": False},
        )
        recovery_denials = (
            {"vendors_view": False},
            {"purchasing_purchase_view": False},
            {"purchasing_cost_view": False},
            {"purchasing_return_view": False},
            {"inventory_stock_view": False},
        )
        stop_cases = (
            {"returns_enabled": False},
            {"purchase_returns_enabled": False},
            {"records_enabled": False},
            {"workflows_enabled": False},
        )
        extra_saved_ok = {
            "assistant_use": False,
            "ai_purchases_use": False,
            "purchasing_return_manage": False,
            "returns_enabled": False,
            "purchase_returns_enabled": False,
        }

    checks = 0
    confirm_cases = [
        ("COMMIT_ONCE", s0["request"], {}),
        *[("DENIED_WITHOUT_DATA", s0["request"], g) for g in grant_denials],
        ("DENIED_WITHOUT_DATA", s0["request"], {"assistant_use": False}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"channel": "messaging"}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"admin_override": True}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"impersonating": True}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"support_view": True}),
        ("DENIED_WITHOUT_DATA", s0["request"], {"membership_active": False}),
        *[("STOPPED", s0["request"], st) for st in stop_cases],
        ("ORIGINAL_RECEIPT", s0["request"], {"committed": True}),
        ("PENDING", s0["request"], {"in_flight": True}),
        ("CONFLICT", conflict_cmd(s0["request"], s1["request"], "request_key"), {"committed": True}),
        ("CONFLICT", conflict_cmd(s0["request"], s1["request"], "client_event_id"), {"committed": True}),
        ("CONFLICT", conflict_cmd(s0["request"], s1["request"], "action_ref"), {"in_flight": True}),
        ("CONFLICT", s0["request"], {"prior_key_conflict": True}),
        ("STALE_REVIEW", s0["request"], {"cancelled": True}),
        ("STALE_REVIEW", s0["request"], {spec["posted_fact"]: False}),
        ("STALE_REVIEW", s0["request"], {"ambiguous_sku": True}),
        ("STALE_REVIEW", s0["request"], {"product_inactive": True}),
        ("STALE_REVIEW", s0["request"], {"expiry_tracked": True}),
        ("STALE_REVIEW", s0["request"], {"warehouse_ineligible": True}),
        ("STALE_REVIEW", s0["request"], {"exceeds_remaining": True}),
        ("STALE_REVIEW", s0["request"], {"currency": "USD"}),
        ("STALE_REVIEW", s0["request"], {"shop_date": "2026-12-31"}),
        ("STALE_REVIEW", s0["request"], {"now": "2026-12-30T09:05:00Z"}),
    ]
    for expected_outcome, cmd, facts in confirm_cases:
        require(confirm_decision(r0["response"], s0["request"], cmd, facts) == expected_outcome,
                f"Confirm policy mismatch for {action} {expected_outcome} ({facts})")
        checks += 1

    f2_status = {p["response"]["state"]: p for p in fixtures["status"]
                 if p["request"]["operation_ref"] == r1["response"]["operation_ref"]}
    recovery_cases = [
        ("keep_original", "saved", {"record_status_header": "posted", "allow_void": False}),
        ("lookup_only", "saved", {"record_status_header": "void", "allow_void": False}),
        ("keep_original", "saved", {"record_status_header": "void", "allow_void": True}),
        ("keep_original", "saved", {"record_status_header": "posted", **extra_saved_ok}),
        ("keep_original", "saved", {"record_status_header": "void", **extra_saved_ok}),
        ("lookup_only", "saved", {"record_status_header": "reversed"}),
        ("lookup_only", "saved", {"record_status_header": "draft"}),
        ("lookup_only", "saved", {"record_status_header": None}),
        ("clear_scope", "saved", {"http": 401}),
        ("clear_scope", "saved", {"http": 403}),
        *[("clear_scope", "saved", g) for g in recovery_denials],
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
    ]
    if action == PURCHASE_ACTION:
        recovery_cases.append(("lookup_only", "known_absent", {"purchase_returns_enabled": False}))
    for expected_outcome, state, facts in recovery_cases:
        pair = f2_status[state]
        require(recovery_decision(r1["response"], pair["request"], pair["response"], status_validator, facts) == expected_outcome,
                f"Recovery policy mismatch for {action} {expected_outcome} ({state}, {facts})")
        checks += 1

    saved_f2 = f2_status["saved"]
    # Cross-action receipt swap must fail recovery.
    swapped_action = mutate(saved_f2["response"], "action", other_action)
    require(recovery_decision(r1["response"], saved_f2["request"], swapped_action, status_validator, {}) == "lookup_only",
            f"Accepted cross-action receipt swap for {action}")
    checks += 1

    # Timestamp bounds checks (future / pre-dispatch / pre-request).
    for bad_ts in ("2026-12-30T09:01:54Z", "2026-12-30T09:04:01Z"):
        bad_time = mutate(saved_f2["response"], "saved_at", bad_ts)
        require(recovery_decision(r1["response"], saved_f2["request"], bad_time, status_validator, {}) == "lookup_only",
                f"Accepted out-of-window saved_at {bad_ts} for {action}")
        checks += 1

    for role, bad_id in reviewed_ulids(r1["response"]).items():
        bad = mutate(saved_f2["response"], "record.id", bad_id)
        require(recovery_decision(r1["response"], saved_f2["request"], bad, status_validator, {}) == "lookup_only",
                f"Accepted reused {role} ULID during recovery for {action}")
        checks += 1

    return checks


def validate_semantic_negatives_for_action(action, fixtures, other_fixtures):
    spec = spec_for(action)
    other_action = spec["other_action"]
    other_spec = spec_for(other_action)
    doc_key = spec["doc_number_key"]
    src_key = spec["source_key"]
    party_key = spec["party_key"]
    qty_key = spec["qty_key"]

    semantic_negatives = 0

    def neg(fn, label):
        nonlocal semantic_negatives
        expect_rejected(fn, f"{action}: {label}")
        semantic_negatives += 1

    base_terms = fixtures["prepare"][0]["response"]["terms"]
    other_terms = other_fixtures["prepare"][0]["response"]["terms"]
    economic_mutations = [
        ("remaining", "7.000000"),
        ("remaining", "9.000000"),
        ("form.quantity", "11"),
        ("returned", "9.000000"),
        (qty_key, "0.000000"),
        ("quantity_base", "0.000000"),
        ("subtotal", "99.00"),
        ("discount", "11.00"),
        ("tax", "15.00"),
        ("total", "104.41"),
        ("outstanding_after", "417.59"),
        ("outstanding_before", "100.00"),
        ("currency", "USD"),
        ("disposition", "cash"),
        ("disposition", other_spec["disposition"]),
        ("return_date", "2026-12-29"),
        (f"{src_key}.date", "2026-12-31"),
        (f"{src_key}.date", "2026-02-30"),
        (f"{src_key}.date", "2026-02-29"),
        (f"{src_key}.number", "WRONG-412"),
        ("form.sku", "e\u0301-1"),
        ("form.reason", "cafe\u0301"),
        (f"{party_key}.label", "ش\u064a\u0654"),
        ("form.reason", "bad<reason>"),
        ("line_id", base_terms[src_key]["id"]),
        ("warehouse.id", base_terms["product"]["id"]),
    ]
    for path, value in economic_mutations:
        neg(lambda p=path, v=value: check_return_terms(action, mutate(base_terms, p, v)), f"{path}={value!r}")

    # Cross-action terms passed to wrong action.
    neg(lambda: check_return_terms(action, other_terms), "cross-action terms")

    zero_total = deepcopy(base_terms)
    zero_total.update({"subtotal": "10.00", "discount": "10.00", "tax": "0.00", "total": "0.00",
                       "outstanding_after": zero_total["outstanding_before"]})
    neg(lambda: check_return_terms(action, zero_total), "zero total")

    excess_discount = deepcopy(base_terms)
    excess_discount.update({"subtotal": "5.00", "discount": "10.00", "tax": "109.40", "total": "104.40"})
    neg(lambda: check_return_terms(action, excess_discount), "discount > subtotal")

    # Unicode category C / hidden format chars.
    for hidden in ("\u0000", "\u0085", "\u061c", "\u200b", "\u200e", "\u200f", "\u202e", "\u2066",
                   "\u180b", "\ufe0f", "\U000e0020", "\U000e0100"):
        neg(lambda h=hidden: check_return_terms(action, mutate(base_terms, "form.reason", "r" + h)),
            f"hidden/category-C char U+{ord(hidden):04X}")

    # Revise invariants.
    def bad_revise(mutator):
        pair = deepcopy(fixtures["revise"][0])
        mutator(pair)
        pair["response"]["review_digest"] = digest({
            "action": pair["response"]["action"],
            "terms": pair["response"]["terms"],
        })
        return pair

    neg(lambda: check_review_pair(action, fixtures["prepare"][0], bad_revise(
        lambda p: (
            p["request"]["form"].__setitem__("sku", "OTHER"),
            p["response"]["terms"]["form"].__setitem__("sku", "OTHER"),
        )
    )), "revise changed sku")
    neg(lambda: check_review_pair(action, fixtures["prepare"][0], bad_revise(
        lambda p: (
            p["request"]["form"].__setitem__(doc_key, "OTHER-999"),
            p["response"]["terms"]["form"].__setitem__(doc_key, "OTHER-999"),
            p["response"]["terms"][src_key].__setitem__("number", "OTHER-999"),
        )
    )), f"revise changed {doc_key}")
    neg(lambda: check_review_pair(action, fixtures["prepare"][0], bad_revise(
        lambda p: p["response"]["terms"]["warehouse"].__setitem__("id", "01JSZX6QRP3T8X14AA00099991")
    )), "revise changed warehouse")
    neg(lambda: check_review_pair(action, fixtures["prepare"][0], bad_revise(
        lambda p: p["response"]["terms"].__setitem__("outstanding_before", "600.00")
    )), "revise changed outstanding_before")
    neg(lambda: check_review_pair(action, fixtures["prepare"][0], bad_revise(
        lambda p: (
            p["request"].__setitem__("form", deepcopy(fixtures["prepare"][0]["request"]["form"])),
            p["response"].__setitem__("terms", deepcopy(fixtures["prepare"][0]["response"]["terms"])),
        )
    )), "revise no-op")
    neg(lambda: check_review_pair(action, fixtures["prepare"][1], bad_revise(
        lambda p: (
            p.__setitem__("request", deepcopy(fixtures["revise"][1]["request"])),
            p.__setitem__("response", deepcopy(fixtures["revise"][1]["response"])),
            p["response"]["terms"].__setitem__("tax", "2.41"),
            p["response"]["terms"].__setitem__("total", "17.41"),
            p["response"]["terms"].__setitem__("outstanding_after", "69.59"),
        )
    )), "reason-only revise changed amounts")
    neg(lambda: check_review_pair(other_action, fixtures["prepare"][0], fixtures["revise"][0]),
        "cross-action review pair")

    # Receipt record collisions, cross-action receipt swap and invalid return_number.
    r0, s0 = fixtures["revise"][0], fixtures["confirm"][0]
    neg(lambda: check_confirm_receipt(other_action, r0["response"], s0), "cross-action confirm receipt")
    for role, bad_id in reviewed_ulids(r0["response"]).items():
        neg(lambda bi=bad_id: check_confirm_receipt(action, r0["response"], mutate(s0, "response.record.id", bi)),
            f"record.id reused {role}")
    for bad_num in (None, "", f"{spec['record_prefix']}<1", "cafe\u0301"):
        neg(lambda bn=bad_num: check_confirm_receipt(action, r0["response"], mutate(s0, "response.record.number", bn)),
            f"invalid record.number {bad_num!r}")

    return semantic_negatives


def main():
    root = TOOLS_DIR.parent / "contracts/assistant"
    folder = root / "returns/v1"
    require(folder.is_dir() and not folder.is_symlink(), "Invalid returns directory")
    actual_files = sorted(p.name for p in folder.iterdir() if p.name != "manifest.sha256")
    require(actual_files == MANIFEST_FILES, f"Unexpected files in returns/v1: {actual_files}")
    for name in MANIFEST_FILES:
        require(not (folder / name).is_symlink(), f"Symlink not allowed: {name}")
    sale_examples_bytes = (folder / "examples.json").read_bytes()
    require(sha256(sale_examples_bytes).hexdigest() == EXPECTED_SALE_EXAMPLES_SHA256,
            "Original sale examples.json hash changed")
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Returns manifest mismatch")
    recomputed = "".join(
        f"{sha256((folder / name).read_bytes()).hexdigest()}  {name}\n" for name in MANIFEST_FILES
    ).encode("ascii")
    require(manifest == recomputed, "Returns source mismatch")

    base = parse((root / "v1/openapi.json").read_bytes())
    openings = parse((root / "openings/v1/openings.json").read_bytes())
    profile = parse((folder / "returns.json").read_bytes())
    sale_fixtures = parse(sale_examples_bytes)
    purchase_fixtures = parse((folder / "purchase-examples.json").read_bytes())
    check_closed_local(profile)
    check_correspondence(profile, openings)

    invalid_text_base = (
        "", " ", "   ", " A", "A ", "\u00a0A", "A\u00a0", "\u2003A", "A\u2003",
        "\ufeffA", "A\ufeff", "A<B", "A>B", "A\u0000B", "A\n", "A\tB",
        "A\u0085B", "A\u061cB", "A\u200eB", "A\u200fB", "A\u200bB", "A\u2060B",
        "A\u2028B", "A\u2029B", "A\u202eB", "A\u2066B", "A\u00adB",
        "\U0001d159A", "A\U0001d173", "\U0001d17aA", "A\U000e0020",
    )
    invalid_sets = {
        "text_100": (*invalid_text_base, "A" * 101, 123, True, None),
        "text_200": (*invalid_text_base, "A" * 201, 123, True, None),
        "raw_qty": (
            "", "0", "0.0", "0.00", "0.000000", "01", "00.5", "-1", "+1", "1.", ".5",
            "1.1234567", "100000000000000", " 1", "1 ", "1,0", "1e2", "١", 1, 1.5, None, True,
        ),
        "fixed6": (
            "", "1", "1.0", "1.00000", "1.0000000", "01.000000", "00.500000",
            "-1.000000", "+1.000000", "100000000000000.000000", " 1.000000", "1.000000 ",
            "1e0", 1, 1.0, None, True,
        ),
        "amounts": (
            "", "0", "0.0", "0.1", "00.50", "01.00", "1", "1.5", "1.000",
            "100000000000000.00", "-1.00", "+1.00", "1,000.00", "1e2", "١٠.٠٠",
            "1.00 ", " 1.00", 1, 1.5, None, True,
        ),
        "dates": ("2026-13-01", "30-12-2026", "2026/12/30", "", None, 1, True),
    }

    c1, r1 = validate_fixture_set(SALE_ACTION, sale_fixtures, purchase_fixtures, profile, base, invalid_sets)
    c2, r2 = validate_fixture_set(PURCHASE_ACTION, purchase_fixtures, sale_fixtures, profile, base, invalid_sets)
    checked, rejected = c1 + c2, r1 + r2

    # Capabilities coverage (preserved sale + purchase + both orders + denied).
    sale_caps = [p["response"] for p in sale_fixtures["capabilities"]]
    require([c["actions"] for c in sale_caps] == [[SALE_ACTION], [SALE_ACTION], [], []],
            "Sale discovery drift")
    for allowed, denied in zip(sale_caps[:2], sale_caps[2:], strict=True):
        require(allowed["actor"]["id"] != denied["actor"]["id"], "Missing independent denied actor (sale)")
        require(allowed["company"] == denied["company"], "Denied shop drift (sale)")
        check_named(allowed["company"], "company")
        check_named(allowed["actor"], "actor")
        check_named(denied["actor"], "denied_actor")

    purchase_caps = [p["response"] for p in purchase_fixtures["capabilities"]]
    require([c["actions"] for c in purchase_caps] == [
        [PURCHASE_ACTION],
        [PURCHASE_ACTION],
        [SALE_ACTION, PURCHASE_ACTION],
        [PURCHASE_ACTION, SALE_ACTION],
        [],
        [],
    ], "Purchase discovery drift")
    for allowed, denied in zip(purchase_caps[:2], purchase_caps[4:], strict=True):
        require(allowed["actor"]["id"] != denied["actor"]["id"], "Missing independent denied actor (purchase)")
        require(allowed["company"] == denied["company"], "Denied shop drift (purchase)")
        check_named(allowed["company"], "company")
        check_named(allowed["actor"], "actor")
        check_named(denied["actor"], "denied_actor")

    # Flow, digest, revise, status, and cancel validation for both actions.
    validate_flow_set(SALE_ACTION, sale_fixtures)
    validate_flow_set(PURCHASE_ACTION, purchase_fixtures)

    # Distinct operation/request/review/event/lookup UUIDs across sale and purchase fixture sets.
    def collect_uuids(fixture_set):
        seen = set()
        for messages in fixture_set.values():
            for pair in messages:
                for side in ("request", "response"):
                    for key in ("request_key", "operation_ref", "review_ref", "client_event_id", "lookup_id"):
                        if key in pair[side]:
                            seen.add(pair[side][key])
        return seen

    require(not (collect_uuids(sale_fixtures) & collect_uuids(purchase_fixtures)),
            "UUID collision between sale and purchase fixture sets")

    # Header normalization checks (void distinction).
    require(normalize_record_status_header("posted") == "posted", "posted header rejected")
    require(normalize_record_status_header("void") == "void", "void header rejected")
    for h in (None, "", "reversed", "draft", "POSTED", "VOID", "cancelled", "unverified"):
        require(normalize_record_status_header(h) == "unverified", f"Unsupported header accepted: {h!r}")

    status_validator = build_validator(profile, base, profile["x-operations"]["status"]["response"])
    policy_checks = (
        validate_policy_for_action(SALE_ACTION, sale_fixtures, PURCHASE_ACTION, status_validator)
        + validate_policy_for_action(PURCHASE_ACTION, purchase_fixtures, SALE_ACTION, status_validator)
    )
    semantic_negatives = (
        validate_semantic_negatives_for_action(SALE_ACTION, sale_fixtures, purchase_fixtures)
        + validate_semantic_negatives_for_action(PURCHASE_ACTION, purchase_fixtures, sale_fixtures)
    )

    print(
        f"Assistant returns {EXPECTED_MANIFEST}: {len(profile['x-operations'])} operations, "
        f"{len(ACTIONS)} actions, {checked} messages, {rejected} schema negative checks, "
        f"{semantic_negatives} semantic negative checks, {policy_checks} policy checks"
    )


if __name__ == "__main__":
    main()
