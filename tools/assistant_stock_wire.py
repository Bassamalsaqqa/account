"""Offline schema, evidence and policy checks for reviewed stock profiles."""
from datetime import date, datetime
from decimal import Decimal, localcontext
import json
import re

from jsonschema import Draft202012Validator, FormatChecker

from assistant_wire import digest, require

ACTIONS = (
    "stock.increase",
    "stock.increase_priced",
    "stock.decrease",
    "stock.damage",
    "stock.dispose",
)
INCREASES = {"stock.increase", "stock.increase_priced"}
REDUCTIONS = {"stock.decrease", "stock.damage", "stock.dispose"}
VERBS = {"capabilities", "prepare", "revise", "confirm", "status", "cancel"}
ID_KEYS = ("operation_ref", "review_ref", "lookup_id", "request_key", "client_event_id")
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
    "workflow_version",
)
ALLOWED_KEYWORDS = {
    "$defs", "$ref", "$schema", "additionalProperties", "allOf", "const", "enum", "if",
    "items", "maxItems", "maxLength", "maximum", "minLength", "minimum", "not", "oneOf",
    "pattern", "properties", "request", "required", "response", "then", "title", "type",
    "uniqueItems", "x-operations",
}
RESERVED_WAREHOUSE_CODE = "wh-transit"
MAX_QTY_6 = Decimal("99999999999999.999999")
QTY_STEP = Decimal("0.000001")
RAW_QTY_RE = re.compile(r"^(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,6})?\Z")
FIXED_QTY6_RE = re.compile(r"^(?:0|[1-9][0-9]{0,13})\.[0-9]{6}\Z")
MONEY_RE = re.compile(r"^(?:0|[1-9][0-9]{0,13})\.[0-9]{2}\Z")
NOW = "2026-12-30T09:04:00Z"
DISPATCHED = "2026-12-30T09:01:55Z"
REQUESTED = "2026-12-30T09:02:55Z"


def payload_digest(confirm_request):
    return digest({k: v for k, v in confirm_request.items() if k != "payload_digest"})


def normalize_record_status_header(value):
    return "posted" if value == "posted" else "unverified"


def check_closed_local(node):
    if isinstance(node, list):
        for item in node:
            check_closed_local(item)
    elif isinstance(node, dict):
        require(not node.keys() & {"$id", "$dynamicRef", "else", "dependentSchemas"}, "Unexpected schema resource")
        for forbidden in FORBIDDEN_DISCRIMINATORS:
            require(forbidden not in node, f"Foreign discriminator in schema: {forbidden}")
        if node.get("type") == "object":
            require(node.get("additionalProperties") is False, "Open object schema")
        for key, value in node.items():
            if key == "$schema":
                require(value == "https://json-schema.org/draft/2020-12/schema", "Unexpected dialect")
            elif key in ("properties", "$defs", "x-operations") and isinstance(value, dict):
                for child in value.values():
                    check_closed_local(child)
            else:
                require(key in ALLOWED_KEYWORDS, f"Unsupported restricted-validator keyword: {key}")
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
        require(not (code <= 0x1F or 0x7F <= code <= 0x9F or code in (0x061C, 0x200E, 0x200F)
                     or 0x202A <= code <= 0x202E or 0x2066 <= code <= 0x2069),
                f"{label} contains forbidden control or bidi character")


def check_stock_terms(action, terms, *, opening=False):
    require(action == "stock.opening" if opening else action in ACTIONS, f"Unknown action: {action}")
    require(terms["currency"] == "ILS", "Currency must be ILS")
    form = terms["form"]
    movement_date = date.fromisoformat(terms["movement_date"])

    check_clean_text(form["product"], 100, "product")
    check_clean_text(form["warehouse"], 100, "warehouse")
    check_clean_text(form["unit_code"], 32, "unit_code")
    check_clean_text(form["reason"], 200, "reason")
    require(form["warehouse"].casefold() != RESERVED_WAREHOUSE_CODE, "Warehouse cannot be transit warehouse")

    for name in ("product", "warehouse", "unit", "base_unit"):
        check_named_record(terms[name], name)
    require(len({terms["product"]["id"], terms["warehouse"]["id"], terms["unit"]["id"]}) == 3,
            "Overlapping entity identities in terms")

    if opening or action == "stock.increase_priced":
        cost = form["unit_cost_base"]
        require(isinstance(cost, str) and MONEY_RE.fullmatch(cost) is not None, "Priced increase requires ILS Money cost")
        require(Decimal(cost) >= 0, "Cost must be nonnegative")
    else:
        require(form["unit_cost_base"] is None, "unit_cost_base must be null for non-priced action")

    raw_qty = form["quantity"]
    require(isinstance(raw_qty, str) and RAW_QTY_RE.fullmatch(raw_qty) is not None, "Invalid quantity syntax")
    for label in ("conversion_to_base", "quantity_base", "warehouse_after"):
        require(isinstance(terms[label], str) and FIXED_QTY6_RE.fullmatch(terms[label]) is not None,
                f"Invalid fixed-6 quantity syntax for {label}")

    with localcontext() as ctx:
        ctx.prec = 64
        qty = Decimal(raw_qty)
        conv = Decimal(terms["conversion_to_base"])
        qty_base = Decimal(terms["quantity_base"])
        wh_after = Decimal(terms["warehouse_after"])
        require(qty > 0 and conv > 0 and qty_base > 0, "Quantities must be positive")
        require(conv <= MAX_QTY_6 and qty_base <= MAX_QTY_6 and 0 <= wh_after <= MAX_QTY_6, "Quantity out of bounds")

        exact_base = qty * conv
        require(exact_base <= MAX_QTY_6, "quantity_base overflow")
        require(exact_base == exact_base.quantize(QTY_STEP), "Inexact quantity * conversion_to_base")
        require(exact_base == qty_base, "quantity_base mismatch")
        if opening:
            require(wh_after == qty_base, "Opening must start at zero")
        elif action in INCREASES:
            require(wh_after >= qty_base, "warehouse_after below quantity_base on increase")
        if terms["unit"]["id"] == terms["base_unit"]["id"]:
            require(terms["conversion_to_base"] == "1.000000", "Base unit conversion must be 1.000000")
            require(terms["unit"]["label"] == terms["base_unit"]["label"], "Base unit label drift")
            require(qty_base == qty, "Base unit quantity_base mismatch")

    lot_number = form["lot_number"]
    form_expiry = form["expiry_date"]
    lot = terms["lot"]
    lot_after = terms["lot_after"]
    require((lot_number is None) == (lot is None) == (lot_after is None), "Lot nullability drift")

    if lot is None:
        require(form_expiry is None, "Untracked correction requires null expiry_date")
        require(action != "stock.dispose", "Disposal requires an expired lot")
        return

    check_clean_text(lot_number, 100, "lot_number")
    require(isinstance(lot, dict) and set(lot) == {"id", "number", "expiry_date"}, "Invalid lot object")
    require(lot["number"] == lot_number, "Lot number drift")
    require(isinstance(lot_after, str) and FIXED_QTY6_RE.fullmatch(lot_after) is not None, "Invalid lot_after syntax")
    expiry = date.fromisoformat(lot["expiry_date"])

    with localcontext() as ctx:
        ctx.prec = 64
        lot_after_d = Decimal(lot_after)
        qty_base = Decimal(terms["quantity_base"])
        require(0 <= lot_after_d <= MAX_QTY_6, "lot_after out of bounds")
        if opening:
            require(lot["id"] is None, "Opening requires a new lot")
        if lot["id"] is None:
            require(opening or action in INCREASES, "New lot only allowed on stock increase")
            require(form_expiry is not None and date.fromisoformat(form_expiry) == expiry, "New lot expiry_date mismatch")
            require(expiry >= movement_date, "New lot expiry_date must not be expired")
            require(lot_after_d == qty_base, "New lot lot_after must equal quantity_base")
        else:
            require(form_expiry is None, "Existing lot requires null form expiry_date")
            require(lot["id"] not in {
                terms["product"]["id"],
                terms["warehouse"]["id"],
                terms["unit"]["id"],
                terms["base_unit"]["id"],
            }, "Lot ID collided with entity")
            if action == "stock.dispose":
                require(expiry < movement_date, "Disposal requires strictly expired lot")
            else:
                require(expiry >= movement_date, "Non-disposal requires non-expired lot")
            if action in INCREASES:
                require(lot_after_d >= qty_base, "lot_after below quantity_base on increase")


def check_review_pair(start, edit, *, opening=False):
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
        terms = resp["terms"]
        require(resp["action"] == entry["request"]["action"], "Action drift")
        require(terms["form"] == entry["request"]["form"], "Form drift")
        require(resp["review_digest"] == digest({"action": resp["action"], "terms": terms}),
                "Review digest drift")
        check_stock_terms(resp["action"], terms, opening=opening)
    sign = 1 if opening or first["action"] in INCREASES else -1
    with localcontext() as ctx:
        ctx.prec = 64
        t1, t2 = first["terms"], review["terms"]
        before1 = Decimal(t1["warehouse_after"]) - sign * Decimal(t1["quantity_base"])
        before2 = Decimal(t2["warehouse_after"]) - sign * Decimal(t2["quantity_base"])
        require(before1 == before2, "Warehouse before balance drift across revise")
        if t1["lot"] is not None:
            l1 = Decimal(t1["lot_after"]) - sign * Decimal(t1["quantity_base"])
            l2 = Decimal(t2["lot_after"]) - sign * Decimal(t2["quantity_base"])
            require(l1 == l2, "Lot before balance drift across revise")


def check_confirm_receipt(review, save, *, opening=False):
    event = save["request"]
    result = save["response"]
    require(event["payload_digest"] == payload_digest(event), "Payload digest drift")
    for key in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"):
        require(review[key] == event[key], "Confirm parent drift")
    for key in ("operation_ref", "review_ref", "revision", "request_key", "client_event_id",
                "payload_digest", "review_digest"):
        require(event[key] == result[key], "Receipt drift")
    actions = ("stock.opening",) if opening else ACTIONS
    require(result["action"] == review["action"] and result["action"] in actions, "Swapped receipt action")
    require(result["company_id"] == review["company"]["id"], "Company drift")
    record = result["record"]
    require(set(record) == {"id", "number"} and record["number"] is None, "Unexpected record shape")
    terms = review["terms"]
    forbidden_ids = {
        review["company"]["id"],
        review["actor"]["id"],
        terms["product"]["id"],
        terms["warehouse"]["id"],
        terms["unit"]["id"],
        terms["base_unit"]["id"],
    }
    if terms["lot"] is not None and terms["lot"]["id"] is not None:
        forbidden_ids.add(terms["lot"]["id"])
    require(record["id"] not in forbidden_ids, "Movement ID reused by entity")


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


def confirm_decision(review, approved, command, facts, *, opening=False):
    need_cost = opening or review["action"] == "stock.increase_priced"
    if (not facts.get("authorized", True)
            or not facts.get("binding_current", True)
            or not facts.get("stock_view", True)
            or not facts.get("stock_adjust", True)
            or not facts.get("assistant_use", True)
            or (need_cost and not facts.get("cost_view", True))
            or facts.get("support_view", False)):
        return "DENIED_WITHOUT_DATA"
    if opening and not all(facts.get(key, True) for key in ("workflows", "records", "inventory")):
        return "STOPPED"
    if not facts.get("stock_openings_enabled" if opening else "corrections_enabled", True):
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
            or (opening and facts.get("prior_movement"))
            or facts.get("insufficient_stock", False)
            or facts.get("missing_positive_stock", False)
            or facts.get("lot_collision", False)
            or facts.get("expiry_mismatch", False)
            or not facts.get("dependency_current", True)
            or facts.get("shop_date", review["terms"]["movement_date"]) != review["terms"]["movement_date"]
            or facts.get("now", NOW) >= review["expires_at"]
            or not all(command[k] == review[k] for k in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"))):
        return "STALE_REVIEW"
    return "COMMIT_ONCE"


def recovery_decision(review, lookup_req, body, validator, facts, *, opening=False):
    if (facts.get("http") in (401, 403)
            or not facts.get("authorized", True)
            or not facts.get("binding_current", True)
            or (opening and not facts.get("cost_view", True))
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
    if opening and body["state"] in ("saved", "known_absent"):
        if any(body[key] != review[key] for key in ("operation_ref", "review_ref", "revision")):
            return "lookup_only"
    if body["state"] == "saved":
        terms = review["terms"]
        forbidden_ids = {
            review["company"]["id"], review["actor"]["id"],
            terms["product"]["id"], terms["warehouse"]["id"],
            terms["unit"]["id"], terms["base_unit"]["id"],
        }
        if terms["lot"] is not None and terms["lot"]["id"] is not None:
            forbidden_ids.add(terms["lot"]["id"])
        if (body["action"] != review["action"]
                or body["review_digest"] != review["review_digest"]
                or body["record"]["number"] is not None
                or body["record"]["id"] in forbidden_ids
                or normalize_record_status_header(facts.get("record_status_header", None if opening else "posted")) != "posted"):
            return "lookup_only"
        return "keep_original"
    if body["state"] == "known_absent":
        switch = "stock_openings_enabled" if opening else "corrections_enabled"
        if (body["review_ref"] != review["review_ref"]
                or body["revision"] != review["revision"]
                or body["review_digest"] != review["review_digest"]
                or body["expires_at"] != review["expires_at"]
                or body["lookup_id"] != lookup_req["lookup_id"]
                or not all(facts.get(k, True) for k in ("can_commit", switch, "review_current"))):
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


def check_exchanges(profile, base, fixtures, *, opening=False):
    version = "stock_opening_version" if opening else "correction_version"
    operations = profile["x-operations"]
    require(set(fixtures) == set(operations) == VERBS, "Incomplete exchange set")

    checked = rejected = 0
    invalid_code100 = (
        "", "   ", " A", "A ", "\u00a0A", "A\u00a0", "\u2003A", "A\u2003",
        "\ufeffA", "A\ufeff", "A" * 101, "A\u0000B", "A\n", "A\tB",
        "A\u0085B", "A\u061cB", "A\u200eB", "A\u200fB", "\u200bA", "A\u2060",
        "A\u202eB", "A\u2066B", "\U0001d159A", "A\U0001d173", "\U0001d17aA",
        "A\U000e0020", 123, True, None,
    )
    invalid_warehouses = (*invalid_code100, "WH-TRANSIT", "wh-transit", "Wh-Transit")
    invalid_unit_codes = (
        "", "   ", " U", "U ", "\u00a0U", "U\u00a0", "\ufeffU", "U\ufeff",
        "U" * 33, "U\n", "U\u0085", "U\u202e", "\U0001d179U", 1, None, True,
    )
    invalid_reasons = (
        "", "   ", " R", "R ", "\u00a0R", "R\u00a0", "\ufeffR", "R\ufeff",
        "R" * 201, "R\u0000", "R\n", "R\u0085", "R\u202e", "R\u2069",
        "R\U000e0020", 1, None, True,
    )
    invalid_quantities = (
        "0", "0.0", "0.000000", "-1", "+1", "01", "00.5", "1.", ".5",
        "1.0000001", "100000000000000", "1e2", "٢", 1, 1.5, None, True,
    )
    invalid_money = (
        "", "-0.01", "-1.00", "+1.00", "0", "0.0", "0.000", "01.00",
        "100000000000000.00", "1e2", 1, 1.5, True,
    )
    invalid_dates = ("2026-02-30", "2026-13-01", "30-12-2026", "", 1, True)
    forbidden_actions = (
        "stock.transfer", "stock.adjust", "stock.receive", "sale.draft",
        "purchase.draft", "quotation.draft", "warehouse.create", "unit.create",
    )

    if opening:
        forbidden_actions += ACTIONS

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
                    body | {"batch_id": "01JSZX6QRP3T8X14AA00099999"},
                    body | {"internal_id": 1},
                    body | {version: 2},
                    body | {version: "1"},
                    body | {version: True},
                    body | {"protocol_version": 2},
                    *[{k: v for k, v in body.items() if k != key} for key in body],
                    *[body | {disc: 1} for disc in FORBIDDEN_DISCRIMINATORS],
                ]
                if opening:
                    invalid.append(body | {"correction_version": 1})
                    if "actions" in body:
                        invalid.extend(body | {"actions": a} for a in (["stock.opening"] * 2, list(ACTIONS[:1])))
                    if "action" in body:
                        invalid.append(body | {"action": "stock.increase_priced"})
                    if "form" in body:
                        form = body["form"]
                        for key, value in (("lot_number", None if form["lot_number"] else "001"),
                                           ("expiry_date", None if form["expiry_date"] else "2027-01-01"),
                                           ("lot_id", None), ("movement_date", "2026-12-30")):
                            invalid.append(body | {"form": form | {key: value}})
                        for key in form:
                            invalid.append(body | {"form": {k: v for k, v in form.items() if k != key}})
                    if "terms" in body and body["terms"]["lot"]:
                        terms = body["terms"]
                        lot = terms["lot"] | {"id": terms["product"]["id"]}
                        invalid.append(body | {"terms": terms | {"lot": lot}})
                if "form" in body:
                    form = body["form"]
                    for bad_action in forbidden_actions:
                        invalid.append(body | {"action": bad_action})
                    for bad_prod in invalid_code100:
                        invalid.append(body | {"form": form | {"product": bad_prod}})
                    for bad_wh in invalid_warehouses:
                        invalid.append(body | {"form": form | {"warehouse": bad_wh}})
                    for bad_unit in invalid_unit_codes:
                        invalid.append(body | {"form": form | {"unit_code": bad_unit}})
                    for bad_qty in invalid_quantities:
                        invalid.append(body | {"form": form | {"quantity": bad_qty}})
                    for bad_reason in invalid_reasons:
                        invalid.append(body | {"form": form | {"reason": bad_reason}})
                    for bad_cost in invalid_money:
                        invalid.append(body | {"form": form | {"unit_cost_base": bad_cost}})
                    for bad_date in invalid_dates:
                        invalid.append(body | {"form": form | {"expiry_date": bad_date}})
                    invalid.append(body | {"form": form | {"extra": True}})
                    if opening or body["action"] == "stock.increase_priced":
                        invalid.append(body | {"form": form | {"unit_cost_base": None}})
                    else:
                        invalid.append(body | {"form": form | {"unit_cost_base": "1.00"}})
                    if body["action"] in REDUCTIONS:
                        invalid.append(body | {"form": form | {"expiry_date": "2027-06-30"}})
                if "terms" in body:
                    terms = body["terms"]
                    for bad_cur in ("USD", "JOD", "ils", "", None):
                        invalid.append(body | {"terms": terms | {"currency": bad_cur}})
                    if opening or body["action"] == "stock.increase_priced":
                        invalid.append(body | {"terms": terms | {"form": terms["form"] | {"unit_cost_base": None}}})
                    else:
                        invalid.append(body | {"terms": terms | {"form": terms["form"] | {"unit_cost_base": "0.00"}}})
                    if body["action"] in REDUCTIONS:
                        invalid.append(body | {"terms": terms | {"form": terms["form"] | {"expiry_date": "2027-06-30"}}})
                    if terms["lot"] is None:
                        invalid.append(body | {"terms": terms | {"lot_after": "0.000000"}})
                    else:
                        invalid.append(body | {"terms": terms | {"lot_after": None}})
                if "record" in body:
                    rec = body["record"]
                    invalid += [
                        body | {"record": rec | {"incoming_id": "01JSZX6QRP3T8X14AA00090999"}},
                        body | {"record": rec | {"batch_id": "01JSZX6QRP3T8X14AA00090998"}},
                        body | {"record": rec | {"number": "ADJ-001"}},
                        body | {"record": rec | {"id": "BAD"}},
                    ]
                for bad in invalid:
                    require(not validator.is_valid(bad), f"Open {verb} {side}: {bad!r}")
                    rejected += 1

    # Positive capability edge check: empty actions list.
    cap_validator = build_validator(profile, base, {"$ref": "#/$defs/Capabilities"})
    cap_validator.validate(fixtures["capabilities"][0]["response"] | {"actions": []})
    checked += 1

    return checked, rejected
