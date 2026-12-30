"""Validate the independently discoverable stock transfer profile and its synthetic evidence."""
from copy import deepcopy
from datetime import date, datetime
from decimal import Decimal, localcontext
from hashlib import sha256
import json
from pathlib import Path
import re
import sys

from jsonschema import Draft202012Validator, FormatChecker

TOOLS_DIR = Path(__file__).resolve().parent
if str(TOOLS_DIR) not in sys.path:
    sys.path.insert(0, str(TOOLS_DIR))

from assistant_wire import digest, parse, require

ACTION = "stock.transfer"
VERBS = {"capabilities", "prepare", "revise", "confirm", "status", "cancel"}
ID_KEYS = ("operation_ref", "review_ref", "lookup_id", "request_key", "client_event_id")
EXPECTED_MANIFEST = "3d008eafb9ee7f959ea48643a767c6429854807a08d858d3fd58ab924b789f50"
MANIFEST_FILES = ["README.md", "examples.json", "inventory.json"]
FORBIDDEN_DISCRIMINATORS = (
    "record_version",
    "update_version",
    "draft_version",
    "catalog_version",
    "directory_version",
    "purchase_version",
    "quote_version",
    "workflow_version",
)
RESERVED_WAREHOUSE_CODE = "wh-transit"
MAX_QTY_6 = Decimal("99999999999999.999999")
QTY_STEP = Decimal("0.000001")
RAW_QTY_RE = re.compile(r"^(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,6})?\Z")
FIXED_QTY6_RE = re.compile(r"^(?:0|[1-9][0-9]{0,13})\.[0-9]{6}\Z")
NOW = "2026-12-30T09:04:00Z"
DISPATCHED = "2026-12-30T09:01:55Z"
REQUESTED = "2026-12-30T09:02:55Z"


def payload_digest(confirm_request):
    return digest({k: v for k, v in confirm_request.items() if k != "payload_digest"})


def normalize_record_status_header(value):
    if value == "posted":
        return "posted"
    return "unverified"


def check_closed_local(node):
    if isinstance(node, list):
        for item in node:
            check_closed_local(item)
    elif isinstance(node, dict):
        require(not node.keys() & {"$id", "$dynamicRef"}, "Unexpected schema resource")
        for forbidden in FORBIDDEN_DISCRIMINATORS:
            require(forbidden not in node, f"Foreign discriminator in schema: {forbidden}")
        if node.get("type") == "object":
            require(node.get("additionalProperties") is False, "Open object schema")
        for key, value in node.items():
            if key == "$schema":
                require(value == "https://json-schema.org/draft/2020-12/schema", "Unexpected dialect")
            else:
                check_closed_local(value)


def check_distinct_ids(body):
    ids = [body[key] for key in ID_KEYS if key in body]
    require(len(ids) == len(set(ids)), "Overlapping identities")


def check_named_record(value, name):
    require(isinstance(value, dict) and set(value) == {"id", "label"}, f"Invalid {name} object")
    require(isinstance(value["id"], str) and value["id"] and isinstance(value["label"], str) and value["label"],
            f"Incomplete {name} object")


def check_clean_text(value, limit, label):
    require(isinstance(value, str), f"{label} must be a string")
    require(1 <= len(value) <= limit, f"{label} length out of bounds")
    require(value == value.strip() and not value.startswith("\ufeff") and not value.endswith("\ufeff"),
            f"{label} has leading/trailing whitespace")
    for ch in value:
        code = ord(ch)
        require(not (code <= 0x1F or 0x7F <= code <= 0x9F or code in (0x061C, 0x200E, 0x200F) or 0x202A <= code <= 0x202E or 0x2066 <= code <= 0x2069),
                f"{label} contains forbidden control or bidi character")


def check_transfer_terms(terms):
    form = terms["form"]
    movement_date = date.fromisoformat(terms["movement_date"])

    check_clean_text(form["product"], 100, "product")
    check_clean_text(form["source"], 100, "source")
    check_clean_text(form["destination"], 100, "destination")
    check_clean_text(form["unit_code"], 32, "unit_code")
    check_clean_text(form["reason"], 200, "reason")
    require(form["source"].casefold() != form["destination"].casefold(), "Source and destination must differ")
    require(form["source"].casefold() != RESERVED_WAREHOUSE_CODE, "Source cannot be transit warehouse")
    require(form["destination"].casefold() != RESERVED_WAREHOUSE_CODE, "Destination cannot be transit warehouse")

    for name in ("product", "source", "destination", "unit", "base_unit"):
        check_named_record(terms[name], name)
    require(terms["source"]["id"] != terms["destination"]["id"], "Source and destination IDs must differ")
    require(len({terms["product"]["id"], terms["source"]["id"], terms["destination"]["id"], terms["unit"]["id"]}) == 4,
            "Overlapping entity identities in terms")

    raw_qty = form["quantity"]
    require(isinstance(raw_qty, str) and RAW_QTY_RE.fullmatch(raw_qty) is not None, "Invalid quantity syntax")
    conv_str = terms["conversion_to_base"]
    qty_base_str = terms["quantity_base"]
    src_after_str = terms["source_after"]
    dst_after_str = terms["destination_after"]
    for label, value in (
        ("conversion_to_base", conv_str),
        ("quantity_base", qty_base_str),
        ("source_after", src_after_str),
        ("destination_after", dst_after_str),
    ):
        require(isinstance(value, str) and FIXED_QTY6_RE.fullmatch(value) is not None,
                f"Invalid fixed-6 quantity syntax for {label}")

    with localcontext() as ctx:
        ctx.prec = 64
        qty = Decimal(raw_qty)
        conv = Decimal(conv_str)
        qty_base = Decimal(qty_base_str)
        src_after = Decimal(src_after_str)
        dst_after = Decimal(dst_after_str)
        require(qty > 0, "Quantity must be positive")
        require(conv > 0, "conversion_to_base must be positive")
        require(qty_base > 0, "quantity_base must be positive")
        require(conv <= MAX_QTY_6, "conversion_to_base overflow")
        require(qty_base <= MAX_QTY_6, "quantity_base overflow")
        require(0 <= src_after <= MAX_QTY_6, "source_after out of bounds")
        require(0 <= dst_after <= MAX_QTY_6, "destination_after out of bounds")

        exact_base = qty * conv
        require(exact_base <= MAX_QTY_6, "quantity_base overflow from quantity * conversion_to_base")
        require(exact_base == exact_base.quantize(QTY_STEP), "Inexact quantity * conversion_to_base")
        require(exact_base == qty_base, "quantity_base does not match exact quantity * conversion_to_base")
        require(dst_after >= qty_base, "destination_after must be at least quantity_base")

        if terms["unit"]["id"] == terms["base_unit"]["id"]:
            require(conv_str == "1.000000", "Base unit conversion must be 1.000000")
            require(terms["unit"]["label"] == terms["base_unit"]["label"], "Base unit label drift")
            require(qty_base == qty, "Base unit quantity_base must equal quantity")

    lot_number = form["lot_number"]
    lot = terms["lot"]
    require((lot_number is None) == (lot is None), "Lot nullability drift")
    if lot is not None:
        check_clean_text(lot_number, 100, "lot_number")
        require(isinstance(lot, dict) and set(lot) == {"id", "number", "expiry_date"}, "Invalid lot object")
        require(lot["number"] == lot_number, "Lot number drift")
        require(lot["id"] not in {
            terms["product"]["id"],
            terms["source"]["id"],
            terms["destination"]["id"],
            terms["unit"]["id"],
            terms["base_unit"]["id"],
        }, "Lot ID collided with another entity")
        expiry = date.fromisoformat(lot["expiry_date"])
        require(expiry >= movement_date, "Lot is expired on movement_date")


def check_review_pair(start, edit):
    first = start["response"]
    review = edit["response"]
    require(first["revision"] == 1 and review["revision"] == 2, "Revision drift")
    require(first["review_ref"] != review["review_ref"] and first["action_ref"] != review["action_ref"],
            "Reused approval")
    for key in ("operation_ref", "review_ref", "revision"):
        require(edit["request"][key] == first[key], "Stale edit parent")
    for key in ("operation_ref", "actor", "company", "action"):
        require(first[key] == review[key], "Identity drift across revise")
    for entry in (start, edit):
        resp = entry["response"]
        terms = resp["terms"]
        require(resp["action"] == entry["request"]["action"] == ACTION, "Action drift")
        require(terms["form"] == entry["request"]["form"], "Form drift")
        require(terms["form"]["lot_number"] == entry["request"]["form"]["lot_number"], "Lot number mutated")
        require(resp["review_digest"] == digest({"action": resp["action"], "terms": terms}),
                "Review digest drift")
        check_transfer_terms(terms)
    with localcontext() as ctx:
        ctx.prec = 64
        t1, t2 = first["terms"], review["terms"]
        total1 = Decimal(t1["source_after"]) + Decimal(t1["destination_after"])
        total2 = Decimal(t2["source_after"]) + Decimal(t2["destination_after"])
        require(total1 == total2, "Warehouse stock conservation drift across revise")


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
    require(set(record) == {"id", "incoming_id", "number"}, "Unexpected record shape")
    require(record["number"] is None, "Stock transfer record number must be null")
    require(record["id"] != record["incoming_id"], "Movement IDs must be distinct")
    terms = review["terms"]
    forbidden_ids = {
        review["company"]["id"],
        review["actor"]["id"],
        terms["product"]["id"],
        terms["source"]["id"],
        terms["destination"]["id"],
        terms["unit"]["id"],
        terms["base_unit"]["id"],
    }
    if terms["lot"] is not None:
        forbidden_ids.add(terms["lot"]["id"])
    require(record["id"] not in forbidden_ids and record["incoming_id"] not in forbidden_ids,
            "Movement ID collided with entity ID")


def check_status_pair(pair):
    req, resp = pair["request"], pair["response"]
    for key in ("operation_ref", "request_key", "client_event_id", "payload_digest"):
        require(req[key] == resp[key], "Status evidence drift")
    if resp["state"] == "known_absent":
        require(req["lookup_id"] == resp["lookup_id"], "Lookup id drift")


def check_cancel_pair(pair, results_by_review):
    req, resp = pair["request"], pair["response"]
    if resp["kind"] == "record_status":
        for key in ("operation_ref", "review_ref", "revision"):
            require(req[key] == resp[key], "Cancel status drift")
    else:
        expected = results_by_review.get((req["operation_ref"], req["review_ref"], req["revision"]))
        require(expected == resp, "Cancel race recovery drift")


def confirm_decision(review, approved, command, facts):
    if (not facts.get("authorized", True)
            or not facts.get("binding_current", True)
            or not facts.get("stock_view", True)
            or not facts.get("stock_transfer", True)
            or not facts.get("assistant_use", True)
            or facts.get("support_view", False)):
        return "DENIED_WITHOUT_DATA"
    if not facts.get("inventory_enabled", True):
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
            or facts.get("insufficient_stock", False)
            or facts.get("expired_lot", False)
            or not facts.get("dependency_current", True)
            or facts.get("shop_date", review["terms"]["movement_date"]) != review["terms"]["movement_date"]
            or facts.get("now", NOW) >= review["expires_at"]
            or not all(command[k] == review[k] for k in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"))):
        return "STALE_REVIEW"
    return "COMMIT_ONCE"


def recovery_decision(review, lookup_req, body, validator, facts):
    if (facts.get("http") in (401, 403)
            or not facts.get("authorized", True)
            or not facts.get("binding_current", True)
            or not facts.get("scope_current", True)
            or not facts.get("stock_view", True)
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
        record = body["record"]
        if (body["action"] != ACTION
                or body["review_digest"] != review["review_digest"]
                or record["number"] is not None
                or record["id"] == record["incoming_id"]
                or normalize_record_status_header(facts.get("record_status_header", "posted")) != "posted"):
            return "lookup_only"
        return "keep_original"
    if body["state"] == "known_absent":
        if (body["review_ref"] != review["review_ref"]
                or body["revision"] != review["revision"]
                or body["review_digest"] != review["review_digest"]
                or body["expires_at"] != review["expires_at"]
                or body["lookup_id"] != lookup_req["lookup_id"]
                or not all(facts.get(k, True) for k in ("can_commit", "inventory_enabled", "review_current"))):
            return "lookup_only"
        if not facts.get("request_retained", True) or now >= body["expires_at"]:
            return "stop"
        return "cancel_then_reprepare"
    if body["state"] in ("cancelled", "rejected"):
        return "stop"
    return "lookup_only"


def expect_rejected(fn, label):
    try:
        fn()
    except ValueError:
        return
    raise ValueError(f"Accepted semantic violation: {label}")


def build_validator(profile, base, schema):
    resolved = json.loads(json.dumps(schema | {
        "$defs": profile["$defs"],
        "components": base["components"],
    }).replace("../../v1/openapi.json#", "#"))
    Draft202012Validator.check_schema(resolved)
    return Draft202012Validator(resolved, format_checker=FormatChecker())


def main():
    root = Path(__file__).resolve().parents[1] / "contracts/assistant"
    folder = root / "inventory/v1"
    require(folder.is_dir() and not folder.is_symlink(), "Invalid inventory directory")
    for name in MANIFEST_FILES:
        require(not (folder / name).is_symlink(), f"Symlink not allowed: {name}")
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Inventory manifest mismatch")
    recomputed = "".join(
        f"{sha256((folder / name).read_bytes()).hexdigest()}  {name}\n" for name in MANIFEST_FILES
    ).encode()
    require(manifest == recomputed, "Inventory source mismatch")

    base = parse((root / "v1/openapi.json").read_bytes())
    profile = parse((folder / "inventory.json").read_bytes())
    fixtures = parse((folder / "examples.json").read_bytes())
    check_closed_local(profile)

    operations = profile["x-operations"]
    require(set(fixtures) == set(operations) == VERBS, "Incomplete exchange set")

    checked = rejected = 0
    invalid_code100 = (
        "", "   ", " A", "A ", "\u00a0A", "A\u00a0", "\u2003A", "A\u2003",
        "\ufeffA", "A\ufeff", "A" * 101, "A\u0000B", "A\n", "A\tB",
        "A\u0085B", "A\u061cB", "A\u200eB", "A\u200fB", "\u200bA", "A\u2060", "A\u202eB", "A\u2066B", "\U0001d159A", "A\U0001d173", "\U0001d17aA", "A\U000e0020", 123, True, None,
    )
    invalid_warehouses = (*invalid_code100, "WH-TRANSIT", "wh-transit", "Wh-Transit")
    invalid_unit_codes = (
        "", "   ", " U", "U ", "\u00a0U", "U\u00a0", "\ufeffU", "U\ufeff",
        "U" * 33, "U\n", "U\u0085", "U\u202e", "\U0001d179U", 1, None, True,
    )
    invalid_reasons = (
        "", "   ", " R", "R ", "\u00a0R", "R\u00a0", "\ufeffR", "R\ufeff",
        "R" * 201, "R\u0000", "R\n", "R\u0085", "R\u202e", "R\u2069", "R\U000e0020", 1, None, True,
    )
    invalid_quantities = (
        "0", "0.0", "0.000000", "-1", "+1", "01", "00.5", "1.", ".5",
        "1.0000001", "100000000000000", "1e2", "٢", 1, 1.5, None, True,
    )
    invalid_pos_qty6 = (
        "0.000000", "1", "1.0", "1.00000", "1.0000000", "01.000000",
        "-1.000000", "100000000000000.000000", "1e0", 1, None,
    )
    invalid_nonneg_qty6 = (
        "-0.000001", "0", "0.0", "0.00000", "0.0000000", "00.000000",
        "100000000000000.000000", 0, None,
    )
    forbidden_actions = (
        "sale.draft", "purchase.draft", "quotation.draft", "stock.adjust",
        "stock.dispose", "stock.receive", "warehouse.create", "unit.create",
        "transfer.post",
    )
    forbidden_form_fields = {
        "movement_date": "2026-12-30", "cost": "1.00", "unit_cost": "1.00",
        "stock_value": "1.00", "valuation": "1.00", "currency": "ILS",
        "amount": "1.00", "price": "1.00", "unit_price": "1.00",
        "tax_code": "E16", "discount": "0.00", "notes": "x", "post": True,
        "draft": False, "undo": False, "company_id": 1, "actor_id": 1,
        "product_id": 1, "source_id": 1, "destination_id": 1, "unit_id": 1,
        "lot_id": 1, "base_unit_id": 1, "conversion_to_base": "1.000000",
        "expiry_date": "2027-06-30", "allow_expired": False,
        "allow_negative": False, "warehouse": "WH-01", "transit": False,
    }
    forbidden_terms_fields = {
        "cost": "1.00", "unit_cost": "1.00", "stock_value": "1.00",
        "valuation": "1.00", "currency": "ILS", "total": "1.00",
        "subtotal": "1.00", "tax_amount": "0.00", "internal_id": 1,
    }

    for verb, messages in fixtures.items():
        require(len(messages) >= 2, f"Missing exchanges for {verb}")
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
                    body | {"cost": "1.00"},
                    body | {"stock_value": "1.00"},
                    body | {"internal_id": 1},
                    body | {"valuation": "1.00"},
                    body | {"inventory_version": 2},
                    body | {"inventory_version": "1"},
                    body | {"inventory_version": True},
                    body | {"inventory_version": None},
                    body | {"protocol_version": 2},
                    *[{k: v for k, v in body.items() if k != key} for key in body],
                    *[body | {disc: 1} for disc in FORBIDDEN_DISCRIMINATORS],
                ]
                if "form" in body:
                    form = body["form"]
                    for bad_action in forbidden_actions:
                        invalid.append(body | {"action": bad_action})
                    for fk, fv in forbidden_form_fields.items():
                        invalid.append(body | {"form": form | {fk: fv}})
                    for bad_prod in invalid_code100:
                        invalid.append(body | {"form": form | {"product": bad_prod}})
                    for bad_wh in invalid_warehouses:
                        invalid.append(body | {"form": form | {"source": bad_wh}})
                        invalid.append(body | {"form": form | {"destination": bad_wh}})
                    for bad_unit in invalid_unit_codes:
                        invalid.append(body | {"form": form | {"unit_code": bad_unit}})
                    for bad_qty in invalid_quantities:
                        invalid.append(body | {"form": form | {"quantity": bad_qty}})
                    for bad_lot in (v for v in invalid_code100 if v is not None):
                        invalid.append(body | {"form": form | {"lot_number": bad_lot}})
                    for bad_reason in invalid_reasons:
                        invalid.append(body | {"form": form | {"reason": bad_reason}})
                if "terms" in body:
                    terms = body["terms"]
                    for tk, tv in forbidden_terms_fields.items():
                        invalid.append(body | {"terms": terms | {tk: tv}})
                    for bad_date in ("2026-02-30", "2026-13-01", "30-12-2026", "", None):
                        invalid.append(body | {"terms": terms | {"movement_date": bad_date}})
                    for bad_q6 in invalid_pos_qty6:
                        invalid.append(body | {"terms": terms | {"conversion_to_base": bad_q6}})
                        invalid.append(body | {"terms": terms | {"quantity_base": bad_q6}})
                    for bad_after in invalid_nonneg_qty6:
                        invalid.append(body | {"terms": terms | {"source_after": bad_after}})
                        invalid.append(body | {"terms": terms | {"destination_after": bad_after}})
                    invalid += [
                        body | {"terms": terms | {"lot": {}}},
                        body | {"terms": terms | {"lot": {"id": "01JSZX6QRP3T8X14AA00080401", "number": "00042-A", "expiry_date": None}}},
                        body | {"terms": terms | {"lot": {"id": "01JSZX6QRP3T8X14AA00080401", "number": "00042-A", "expiry_date": "2026-02-30"}}},
                        body | {"terms": terms | {"lot": {"id": "BAD", "number": "00042-A", "expiry_date": "2027-06-30"}}},
                        body | {"terms": terms | {"lot": {"id": "01JSZX6QRP3T8X14AA00080401", "number": "00042-A", "expiry_date": "2027-06-30", "extra": True}}},
                    ]
                if "record" in body:
                    rec = body["record"]
                    invalid += [
                        body | {"record": {k: v for k, v in rec.items() if k != "incoming_id"}},
                        body | {"record": {k: v for k, v in rec.items() if k != "id"}},
                        body | {"record": {k: v for k, v in rec.items() if k != "number"}},
                        body | {"record": rec | {"number": "TR-001"}},
                        body | {"record": rec | {"number": ""}},
                        body | {"record": rec | {"number": 1}},
                        body | {"record": rec | {"id": "NOT-A-ULID"}},
                        body | {"record": rec | {"incoming_id": "NOT-A-ULID"}},
                        body | {"record": rec | {"extra": True}},
                    ]
                if verb == "capabilities" and side == "response":
                    invalid += [
                        body | {"actions": ["purchase.draft"]},
                        body | {"actions": ["sale.draft"]},
                        body | {"actions": ["stock.adjust"]},
                        body | {"actions": ["stock.transfer", "stock.transfer"]},
                    ]
                for bad in invalid:
                    require(not validator.is_valid(bad), f"Open {verb} {side}: {bad!r}")
                    rejected += 1

    # Positive schema edge checks.
    form_validator = build_validator(profile, base, {"$ref": "#/$defs/TransferForm"})
    terms_validator = build_validator(profile, base, {"$ref": "#/$defs/TransferTerms"})
    base_form = {
        "product": "SKU-001",
        "source": "WH-01",
        "destination": "WH-02",
        "unit_code": "PCS",
        "quantity": "0.000001",
        "lot_number": None,
        "reason": "Move",
    }
    for valid_form in (
        base_form,
        base_form | {"quantity": "2"},
        base_form | {"quantity": "99999999999999.999999"},
        base_form | {"product": "P" * 100, "source": "S" * 100, "destination": "D" * 100,
                     "unit_code": "U" * 32, "lot_number": "L" * 100, "reason": "R" * 200},
    ):
        form_validator.validate(valid_form)
        checked += 1

    edge_terms = deepcopy(fixtures["prepare"][0]["response"]["terms"])
    edge_terms["form"]["quantity"] = "2.5"
    edge_terms["conversion_to_base"] = "0.250000"
    edge_terms["quantity_base"] = "0.625000"
    edge_terms["source_after"] = "0.000000"
    edge_terms["destination_after"] = "0.625000"
    edge_terms["lot"]["expiry_date"] = edge_terms["movement_date"]
    terms_validator.validate(edge_terms)
    check_transfer_terms(edge_terms)
    checked += 1

    cap_validator = build_validator(profile, base, {"$ref": "#/$defs/Capabilities"})
    cap_validator.validate(fixtures["capabilities"][0]["response"] | {"actions": []})
    checked += 1

    # Positive semantic checks.
    cap_labels = set()
    for item in fixtures["capabilities"]:
        require(item["response"]["actions"] == [ACTION], "Discovery drift")
        cap_labels.add(item["response"]["company"]["label"])
    require(cap_labels == {"Test shop", "دكان الاختبار"}, "Missing EN/AR capabilities")

    results_by_review = {}
    saw_lot = saw_null_lot = saw_conversion = saw_base_unit = saw_zero_after = saw_micro_qty = saw_int_qty = False

    for start, edit, save in zip(fixtures["prepare"], fixtures["revise"], fixtures["confirm"], strict=True):
        check_review_pair(start, edit)
        for entry in (start, edit):
            terms = entry["response"]["terms"]
            form = terms["form"]
            if terms["lot"] is not None:
                saw_lot = True
            else:
                saw_null_lot = True
            if terms["unit"]["id"] != terms["base_unit"]["id"]:
                saw_conversion = True
            else:
                saw_base_unit = True
            if terms["source_after"] == "0.000000":
                saw_zero_after = True
            if form["quantity"] == "0.000001":
                saw_micro_qty = True
            if form["quantity"] == "2":
                saw_int_qty = True
        review = edit["response"]
        check_confirm_receipt(review, save)
        result = save["response"]
        results_by_review[(result["operation_ref"], result["review_ref"], result["revision"])] = result
        require(any(row["response"] == result for row in fixtures["status"]), "Missing lost-response recovery")

    require(saw_lot and saw_null_lot, "Missing lot-tracked and non-lot coverage")
    require(saw_conversion and saw_base_unit, "Missing unit conversion and base-unit coverage")
    require(saw_zero_after and saw_micro_qty and saw_int_qty, "Missing boundary quantity coverage")

    for pair in fixtures["status"]:
        check_status_pair(pair)
    require({"in_progress", "unknown", "rejected", "cancelled", "known_absent", "saved"}
            <= {pair["response"]["state"] for pair in fixtures["status"]}, "Missing status states")

    for pair in fixtures["cancel"]:
        check_cancel_pair(pair, results_by_review)
    require({"cancelled", "saved"} <= {pair["response"]["state"] for pair in fixtures["cancel"]},
            "Missing cancel outcomes")

    # Header normalization checks (only "posted" is verified success).
    require(normalize_record_status_header("posted") == "posted", "posted header rejected")
    for h in (None, "", "draft", "changed", "active", "converted", "cancelled", "POSTED", "posted_ok"):
        require(normalize_record_status_header(h) == "unverified", f"Non-posted header accepted: {h!r}")

    # Policy oracle checks.
    en_start, en_edit, en_save = fixtures["prepare"][0], fixtures["revise"][0], fixtures["confirm"][0]
    ar_edit, ar_save = fixtures["revise"][1], fixtures["confirm"][1]
    status_validator = build_validator(profile, base, operations["status"]["response"])

    def single_identity_conflict(approved, other, key):
        cmd = {k: (approved[k] if k == key else other[k]) for k in approved if k != "payload_digest"}
        cmd["payload_digest"] = payload_digest(cmd)
        return cmd

    policy_checks = 0
    for expected_outcome, cmd, facts in (
        ("COMMIT_ONCE", en_save["request"], {}),
        ("ORIGINAL_RECEIPT", en_save["request"], {"committed": True}),
        ("PENDING", en_save["request"], {"in_flight": True}),
        ("CONFLICT", single_identity_conflict(en_save["request"], ar_save["request"], "request_key"), {"committed": True}),
        ("CONFLICT", single_identity_conflict(en_save["request"], ar_save["request"], "client_event_id"), {"committed": True}),
        ("CONFLICT", single_identity_conflict(en_save["request"], ar_save["request"], "action_ref"), {"in_flight": True}),
        ("CONFLICT", en_save["request"], {"prior_key_conflict": True}),
        ("DENIED_WITHOUT_DATA", en_save["request"], {"authorized": False}),
        ("DENIED_WITHOUT_DATA", en_save["request"], {"stock_view": False}),
        ("DENIED_WITHOUT_DATA", en_save["request"], {"stock_transfer": False}),
        ("DENIED_WITHOUT_DATA", en_save["request"], {"assistant_use": False}),
        ("DENIED_WITHOUT_DATA", en_save["request"], {"support_view": True}),
        ("DENIED_WITHOUT_DATA", en_save["request"], {"binding_current": False}),
        ("STOPPED", en_save["request"], {"inventory_enabled": False}),
        ("STALE_REVIEW", en_save["request"], {"cancelled": True}),
        ("STALE_REVIEW", en_save["request"], {"insufficient_stock": True}),
        ("STALE_REVIEW", en_save["request"], {"expired_lot": True}),
        ("STALE_REVIEW", en_save["request"], {"dependency_current": False}),
        ("STALE_REVIEW", en_save["request"], {"shop_date": "2026-12-31"}),
        ("STALE_REVIEW", en_save["request"], {"now": "2026-12-30T09:05:00Z"}),
    ):
        require(confirm_decision(en_edit["response"], en_save["request"], cmd, facts) == expected_outcome,
                f"Confirm policy mismatch for {expected_outcome}")
        policy_checks += 1

    ar_saved_status = next(p for p in fixtures["status"] if p["response"]["state"] == "saved" and p["response"]["operation_ref"] == ar_edit["response"]["operation_ref"])
    ar_absent_status = next(p for p in fixtures["status"] if p["response"]["state"] == "known_absent")
    ar_unknown_status = next(p for p in fixtures["status"] if p["response"]["state"] == "unknown")
    ar_cancelled_status = next(p for p in fixtures["status"] if p["response"]["state"] == "cancelled")

    for expected_outcome, pair, facts in (
        ("keep_original", ar_saved_status, {"record_status_header": "posted"}),
        ("lookup_only", ar_saved_status, {"record_status_header": "draft"}),
        ("lookup_only", ar_saved_status, {"record_status_header": None}),
        ("lookup_only", ar_saved_status, {"record_status_header": "unverified"}),
        ("keep_original", ar_unknown_status, {"previous_terminal": "saved"}),
        ("stop", ar_unknown_status, {"previous_terminal": "cancelled"}),
        ("clear_scope", ar_saved_status, {"http": 401}),
        ("clear_scope", ar_saved_status, {"http": 403}),
        ("clear_scope", ar_saved_status, {"stock_view": False}),
        ("clear_scope", ar_saved_status, {"support_view": True}),
        ("clear_scope", ar_saved_status, {"scope_current": False}),
        ("lookup_only", ar_saved_status, {"http": 503}),
        ("lookup_only", ar_saved_status, {"now": "2026-12-30T09:01:00Z"}),
        ("lookup_only", ar_saved_status, {"dispatched_at": "2026-12-30T09:02:01Z"}),
        ("lookup_only", ar_unknown_status, {}),
        ("stop", ar_cancelled_status, {}),
        ("cancel_then_reprepare", ar_absent_status, {}),
        ("stop", ar_absent_status, {"now": "2026-12-30T09:05:00Z"}),
        ("stop", ar_absent_status, {"request_retained": False}),
        ("lookup_only", ar_absent_status, {"inventory_enabled": False}),
        ("lookup_only", ar_absent_status, {"review_current": False}),
    ):
        require(recovery_decision(ar_edit["response"], pair["request"], pair["response"], status_validator, facts) == expected_outcome,
                f"Recovery policy mismatch for {expected_outcome}")
        policy_checks += 1

    tampered_same_ids = deepcopy(ar_saved_status["response"])
    tampered_same_ids["record"]["incoming_id"] = tampered_same_ids["record"]["id"]
    require(recovery_decision(ar_edit["response"], ar_saved_status["request"], tampered_same_ids, status_validator, {}) == "lookup_only",
            "Tampered equal movement IDs accepted")
    policy_checks += 1

    # Negative semantic checks.
    semantic_negatives = 0

    def neg(fn, name):
        nonlocal semantic_negatives
        expect_rejected(fn, name)
        semantic_negatives += 1

    same_wh = deepcopy(en_start["response"]["terms"])
    same_wh["form"]["destination"] = same_wh["form"]["source"]
    neg(lambda: check_transfer_terms(same_wh), "same source and destination")

    same_wh_ci = deepcopy(en_start["response"]["terms"])
    same_wh_ci["form"]["destination"] = same_wh_ci["form"]["source"].lower()
    neg(lambda: check_transfer_terms(same_wh_ci), "case-insensitive same source and destination")

    transit_src = deepcopy(en_start["response"]["terms"])
    transit_src["form"]["source"] = "wh-transit"
    neg(lambda: check_transfer_terms(transit_src), "transit source warehouse")

    transit_dst = deepcopy(en_start["response"]["terms"])
    transit_dst["form"]["destination"] = "WH-TRANSIT"
    neg(lambda: check_transfer_terms(transit_dst), "transit destination warehouse")

    same_wh_id = deepcopy(en_start["response"]["terms"])
    same_wh_id["destination"]["id"] = same_wh_id["source"]["id"]
    neg(lambda: check_transfer_terms(same_wh_id), "same warehouse ULID")

    inexact = deepcopy(en_start["response"]["terms"])
    inexact["form"]["quantity"] = "0.5"
    inexact["conversion_to_base"] = "0.000001"
    inexact["quantity_base"] = "0.000001"
    neg(lambda: check_transfer_terms(inexact), "inexact quantity * conversion_to_base")

    overflow = deepcopy(en_start["response"]["terms"])
    overflow["form"]["quantity"] = "99999999999999"
    overflow["conversion_to_base"] = "2.000000"
    overflow["quantity_base"] = "99999999999999.000000"
    neg(lambda: check_transfer_terms(overflow), "overflow quantity * conversion_to_base")

    bad_base_qty = deepcopy(en_start["response"]["terms"])
    bad_base_qty["quantity_base"] = "30.000001"
    neg(lambda: check_transfer_terms(bad_base_qty), "mismatched quantity_base")

    bad_base_conv = deepcopy(fixtures["prepare"][1]["response"]["terms"])
    bad_base_conv["conversion_to_base"] = "2.000000"
    bad_base_conv["quantity_base"] = "0.000002"
    neg(lambda: check_transfer_terms(bad_base_conv), "non-unit conversion for base unit")

    bad_base_label = deepcopy(fixtures["prepare"][1]["response"]["terms"])
    bad_base_label["base_unit"]["label"] = "كغ"
    neg(lambda: check_transfer_terms(bad_base_label), "mismatched base unit label")

    bad_dst_after = deepcopy(en_start["response"]["terms"])
    bad_dst_after["destination_after"] = "29.999999"
    neg(lambda: check_transfer_terms(bad_dst_after), "destination_after below quantity_base")

    missing_lot = deepcopy(en_start["response"]["terms"])
    missing_lot["lot"] = None
    neg(lambda: check_transfer_terms(missing_lot), "missing lot object when lot_number provided")

    extra_lot = deepcopy(fixtures["prepare"][1]["response"]["terms"])
    extra_lot["lot"] = {"id": "01JSZX6QRP3T8X14AA00080401", "number": "LOT-1", "expiry_date": "2027-06-30"}
    neg(lambda: check_transfer_terms(extra_lot), "unexpected lot object when lot_number is null")

    dropped_lot_zero = deepcopy(en_start["response"]["terms"])
    dropped_lot_zero["lot"]["number"] = "42-A"
    neg(lambda: check_transfer_terms(dropped_lot_zero), "dropped leading zero in lot number")

    expired_lot = deepcopy(en_start["response"]["terms"])
    expired_lot["lot"]["expiry_date"] = "2026-12-29"
    neg(lambda: check_transfer_terms(expired_lot), "expired lot on movement_date")

    reused_rev = deepcopy(en_edit)
    reused_rev["response"]["review_ref"] = en_start["response"]["review_ref"]
    neg(lambda: check_review_pair(en_start, reused_rev), "reused review_ref")

    reused_act = deepcopy(en_edit)
    reused_act["response"]["action_ref"] = en_start["response"]["action_ref"]
    neg(lambda: check_review_pair(en_start, reused_act), "reused action_ref")

    stale_rev = deepcopy(en_edit)
    stale_rev["request"]["revision"] = 2
    neg(lambda: check_review_pair(en_start, stale_rev), "stale revise revision")

    drift_stock = deepcopy(en_edit)
    drift_stock["response"]["terms"]["source_after"] = "83.000000"
    drift_stock["response"]["review_digest"] = digest({"action": ACTION, "terms": drift_stock["response"]["terms"]})
    neg(lambda: check_review_pair(en_start, drift_stock), "stock conservation drift across revise")

    bad_review_digest = deepcopy(en_edit)
    bad_review_digest["response"]["review_digest"] = "sha256:" + "0" * 64
    neg(lambda: check_review_pair(en_start, bad_review_digest), "tampered review_digest")

    bad_payload = deepcopy(en_save)
    bad_payload["request"]["payload_digest"] = "sha256:" + "0" * 64
    bad_payload["response"]["payload_digest"] = "sha256:" + "0" * 64
    neg(lambda: check_confirm_receipt(en_edit["response"], bad_payload), "tampered payload_digest")

    numbered_rec = deepcopy(en_save)
    numbered_rec["response"]["record"]["number"] = "TR-0001"
    neg(lambda: check_confirm_receipt(en_edit["response"], numbered_rec), "non-null stock transfer number")

    equal_movements = deepcopy(en_save)
    equal_movements["response"]["record"]["incoming_id"] = equal_movements["response"]["record"]["id"]
    neg(lambda: check_confirm_receipt(en_edit["response"], equal_movements), "equal out and in movement IDs")

    company_collision = deepcopy(en_save)
    company_collision["response"]["record"]["incoming_id"] = company_collision["response"]["company_id"]
    neg(lambda: check_confirm_receipt(en_edit["response"], company_collision), "movement ID collided with company_id")

    wrong_company = deepcopy(en_save)
    wrong_company["response"]["company_id"] = "01JSZX6QRP3T8X14AA00099999"
    neg(lambda: check_confirm_receipt(en_edit["response"], wrong_company), "wrong company_id in result")

    wrong_action = deepcopy(en_save)
    wrong_action["response"]["action"] = "purchase.draft"
    neg(lambda: check_confirm_receipt(en_edit["response"], wrong_action), "swapped action in result")

    overlap = deepcopy(en_save["request"])
    overlap["client_event_id"] = overlap["request_key"]
    neg(lambda: check_distinct_ids(overlap), "overlapping request_key and client_event_id")

    bad_lookup = deepcopy(ar_absent_status)
    bad_lookup["response"]["lookup_id"] = "d4e1c392-6f5a-4b34-9c32-00020000ffff"
    neg(lambda: check_status_pair(bad_lookup), "mismatched known_absent lookup_id")

    bad_cancel = deepcopy(fixtures["cancel"][1])
    bad_cancel["response"]["record"]["incoming_id"] = "01JSZX6QRP3T8X14AA00099999"
    neg(lambda: check_cancel_pair(bad_cancel, results_by_review), "mismatched cancel race recovery incoming_id")

    print(
        f"Assistant inventory {EXPECTED_MANIFEST}: {len(operations)} operations, "
        f"{checked} messages, {rejected} schema negative checks, "
        f"{semantic_negatives} semantic negative checks, {policy_checks} policy checks"
    )


if __name__ == "__main__":
    main()
