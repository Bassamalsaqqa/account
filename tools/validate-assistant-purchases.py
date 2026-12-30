"""Validate the independently discoverable purchase drafts profile and its synthetic evidence."""
from copy import deepcopy
from datetime import date, datetime
from decimal import Decimal, ROUND_HALF_UP, localcontext
from hashlib import sha256
import json
from pathlib import Path
import sys

from jsonschema import Draft202012Validator, FormatChecker

TOOLS_DIR = Path(__file__).resolve().parent
if str(TOOLS_DIR) not in sys.path:
    sys.path.insert(0, str(TOOLS_DIR))

from assistant_wire import digest, parse, require

ACTION = "purchase.draft"
VERBS = {"capabilities", "prepare", "revise", "confirm", "status", "cancel"}
ID_KEYS = ("operation_ref", "review_ref", "lookup_id", "request_key", "client_event_id")
STATUS_HEADERS = frozenset({"draft", "changed", "unverified", "posted", "cancelled"})
EXPECTED_MANIFEST = "d97916bb64be6d1ac1d6667471ae9a2eba8a846b124c4e335d1695c715a9b251"
MANIFEST_FILES = ["README.md", "examples.json", "purchases.json"]
FORBIDDEN_DISCRIMINATORS = ("record_version", "update_version", "catalog_version")
NOW = "2026-12-30T09:04:00Z"
DISPATCHED = "2026-12-30T09:01:55Z"
REQUESTED = "2026-12-30T09:02:55Z"


def payload_digest(confirm_request):
    return digest({k: v for k, v in confirm_request.items() if k != "payload_digest"})


def normalize_record_status_header(value):
    if isinstance(value, str) and value in STATUS_HEADERS:
        return value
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


def check_purchase_terms(terms):
    form = terms["form"]
    purchase_date = date.fromisoformat(terms["purchase_date"])
    require(terms["currency"] == "ILS", "Currency must be ILS")
    require(isinstance(terms["warehouse"], dict) and terms["warehouse"].get("id") and terms["warehouse"].get("label"),
            "Resolved warehouse required")
    require(isinstance(terms["vendor"], dict) and terms["vendor"].get("id") and terms["vendor"].get("label"),
            "Resolved vendor required")
    require(form["vendor_invoice_number"] != "0", "Literal '0' vendor invoice number forbidden")
    require(form["vendor_invoice_number"] == form["vendor_invoice_number"].strip(),
            "Untrimmed vendor invoice number")
    if form["due_date"] is not None:
        due_date = date.fromisoformat(form["due_date"])
        require(due_date >= purchase_date, "due_date precedes purchase_date")
    form_lines = form["lines"]
    lines = terms["lines"]
    require(len(form_lines) == len(lines) and 1 <= len(lines) <= 12, "Line count drift")

    subtotal = tax_total = total = Decimal(0)
    with localcontext() as ctx:
        ctx.prec = 64
        ctx.rounding = ROUND_HALF_UP
        unit = Decimal("0.01")
        for inp, line in zip(form_lines, lines, strict=True):
            require("basis" not in line, "Unexpected basis field on purchase review line")
            require("unit_price" not in line, "Unexpected unit_price field on purchase review line")
            require(Decimal(line["quantity"]) == Decimal(inp["quantity"]), "Quantity drift")
            require(Decimal(line["quantity"]) > 0, "Non-positive quantity")
            require(line["unit_cost"] == inp["unit_cost"], "Unit cost drift")
            cost = Decimal(line["unit_cost"])
            require(cost >= 0, "Negative unit cost")
            base = (Decimal(line["quantity"]) * cost).quantize(unit)
            detail = line["tax"]
            require(inp["tax_code"] == (detail["code"] if detail else None), "Tax code drift")
            rate = Decimal(detail["rate"]) / 100 if detail else Decimal(0)
            require(Decimal(0) <= rate, "Negative tax rate")
            inclusive = detail is not None and detail["calculation"] == "inclusive"
            if inclusive:
                net = (base / (1 + rate)).quantize(unit)
                line_tax = base - net
                gross = base
            else:
                line_tax = (base * rate).quantize(unit)
                gross = base + line_tax
            if cost == 0:
                require(line_tax == 0 and gross == 0, "Zero-cost line must have zero tax and total")
            require(line_tax == Decimal(line["tax_amount"]), "Line tax drift")
            require(gross == Decimal(line["total"]), "Line total drift")
            subtotal += base
            tax_total += line_tax
            total += gross
    for key, expected in (("subtotal", subtotal), ("tax_amount", tax_total), ("total", total)):
        require(Decimal(terms[key]) == expected, f"Document {key} drift")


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
        require(terms["form"]["vendor_invoice_number"] == entry["request"]["form"]["vendor_invoice_number"],
                "Vendor invoice number mutated")
        require(resp["review_digest"] == digest({"action": resp["action"], "terms": terms}),
                "Review digest drift")
        check_purchase_terms(terms)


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
    require(result["record"]["number"] is None, "Purchase draft record number must be null")
    require(result["record"]["id"] != review["company"]["id"], "Purchase id collided with company id")


def check_unique_vendor_invoices(saved_pairs):
    seen = set()
    for review, _save in saved_pairs:
        key = (review["company"]["id"], review["terms"]["vendor"]["id"],
               review["terms"]["form"]["vendor_invoice_number"])
        require(key not in seen, f"Colliding vendor invoice number: {key!r}")
        seen.add(key)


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
            or not facts.get("cost_view", True)
            or facts.get("support_view", False)):
        return "DENIED_WITHOUT_DATA"
    if not facts.get("purchases_enabled", True):
        return "STOPPED"
    if facts.get("committed") or facts.get("in_flight"):
        if command == approved:
            return "ORIGINAL_RECEIPT" if facts.get("committed") else "PENDING"
        if any(command[k] == approved[k] for k in ("request_key", "client_event_id", "action_ref")):
            return "CONFLICT"
        return "STALE_REVIEW"
    if (facts.get("cancelled")
            or facts.get("invoice_collision", False)
            or not facts.get("dependency_current", True)
            or facts.get("shop_date", review["terms"]["purchase_date"]) != review["terms"]["purchase_date"]
            or facts.get("now", NOW) >= review["expires_at"]
            or not all(command[k] == review[k] for k in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"))):
        return "STALE_REVIEW"
    return "COMMIT_ONCE"


def recovery_decision(review, lookup_req, body, validator, facts):
    if (facts.get("http") in (401, 403)
            or not facts.get("authorized", True)
            or not facts.get("binding_current", True)
            or not facts.get("scope_current", True)
            or not facts.get("cost_view", True)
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
        if (body["action"] != ACTION
                or body["review_digest"] != review["review_digest"]
                or body["record"]["number"] is not None):
            return "lookup_only"
        return "keep_original"
    if body["state"] == "known_absent":
        if (body["review_ref"] != review["review_ref"]
                or body["revision"] != review["revision"]
                or body["review_digest"] != review["review_digest"]
                or body["expires_at"] != review["expires_at"]
                or body["lookup_id"] != lookup_req["lookup_id"]
                or not all(facts.get(k, True) for k in ("can_commit", "purchases_enabled", "review_current"))):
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
    folder = root / "purchases/v1"
    require(folder.is_dir() and not folder.is_symlink(), "Invalid purchases directory")
    for name in MANIFEST_FILES:
        require(not (folder / name).is_symlink(), f"Symlink not allowed: {name}")
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Purchases manifest mismatch")
    recomputed = "".join(
        f"{sha256((folder / name).read_bytes()).hexdigest()}  {name}\n" for name in MANIFEST_FILES
    ).encode()
    require(manifest == recomputed, "Purchases source mismatch")

    base = parse((root / "v1/openapi.json").read_bytes())
    profile = parse((folder / "purchases.json").read_bytes())
    fixtures = parse((folder / "examples.json").read_bytes())
    check_closed_local(profile)

    operations = profile["x-operations"]
    require(set(fixtures) == set(operations) == VERBS, "Incomplete exchange set")

    checked = rejected = 0
    invalid_invoice_numbers = (
        "", "   ", "0", " 0 ", " 00042", "00042 ", "\u00a000042", "00042\u00a0",
        "0" * 129, "001\n", "001\u202e", 42, None, True,
    )
    invalid_costs = (
        None, "", "5", "5.0", "5.000", "-1.00", "05.00", "00.00",
        "100000000000000.00", 5.0, 5,
    )
    invalid_quantities = (
        "0", "0.0", "0.000000", "-1", "01", "1.0000001", "100000000000000", 1, None,
    )
    invalid_labels = ("", "   ", "A" * 201, "A\u0000B", "A\u202eB", 123)
    invalid_codes = ("", "   ", "U" * 33, "U\n", "U\u202e", 1)
    forbidden_actions = (
        "sale.draft", "quotation.draft", "purchase.post", "purchase.edit",
        "purchase.pay", "goods.receive", "attachment.add", "vendor.create",
    )
    forbidden_form_fields = {
        "post": True, "pay": True, "receive": True, "attachments": [],
        "discount": "1.00", "discount_type": "fixed", "discount_value": "1.00",
        "discount_scope": "document", "currency": "USD", "exchange_rate": "1",
        "purchase_date": "2026-12-30", "notes": "x", "lots": [],
        "status": "posted", "company_id": 1, "created_by": 1,
        "vendor_id": 1, "warehouse_id": 1,
    }
    forbidden_line_fields = {
        "unit_price": "1.00", "basis": "manual", "discount": "1.00",
        "discount_type": "fixed", "discount_value": "1.00", "lots": [],
        "barcode": "0001", "stock_movement_id": 1,
        "inventory_unit_cost_base": "1.00", "product_id": 1,
        "product_unit_id": 1, "tax_rate_id": 1,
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
                    body | {"record_version": 1},
                    body | {"update_version": 1},
                    body | {"catalog_version": 1},
                    body | {"purchase_version": 2},
                    body | {"purchase_version": "1"},
                    body | {"purchase_version": True},
                    body | {"protocol_version": 2},
                    *[{k: v for k, v in body.items() if k != key} for key in body],
                ]
                if "form" in body:
                    form = body["form"]
                    for bad_action in forbidden_actions:
                        invalid.append(body | {"action": bad_action})
                    for fk, fv in forbidden_form_fields.items():
                        invalid.append(body | {"form": form | {fk: fv}})
                    for bad_inv in invalid_invoice_numbers:
                        invalid.append(body | {"form": form | {"vendor_invoice_number": bad_inv}})
                    for bad_lbl in invalid_labels:
                        invalid.append(body | {"form": form | {"vendor": bad_lbl}})
                    for bad_lbl in (*invalid_labels,):
                        invalid.append(body | {"form": form | {"warehouse": bad_lbl}})
                    for bad_loc in ("fr", "EN", None):
                        invalid.append(body | {"form": form | {"document_locale": bad_loc}})
                    for bad_date in ("2026-13-01", "2026-02-30", "30-12-2026", ""):
                        invalid.append(body | {"form": form | {"due_date": bad_date}})
                    invalid.append(body | {"form": form | {"lines": []}})
                    invalid.append(body | {"form": form | {"lines": [form["lines"][0]] * 13}})
                    line0 = form["lines"][0]
                    for lk, lv in forbidden_line_fields.items():
                        invalid.append(body | {"form": form | {"lines": [line0 | {lk: lv}]}})
                    for bad_cost in invalid_costs:
                        invalid.append(body | {"form": form | {"lines": [line0 | {"unit_cost": bad_cost}]}})
                    for bad_qty in invalid_quantities:
                        invalid.append(body | {"form": form | {"lines": [line0 | {"quantity": bad_qty}]}})
                    for bad_lbl in invalid_labels:
                        invalid.append(body | {"form": form | {"lines": [line0 | {"product": bad_lbl}]}})
                    for bad_code in invalid_codes:
                        invalid.append(body | {"form": form | {"lines": [line0 | {"unit_code": bad_code}]}})
                        invalid.append(body | {"form": form | {"lines": [line0 | {"tax_code": bad_code}]}})
                if "terms" in body:
                    terms = body["terms"]
                    rline0 = terms["lines"][0]
                    invalid += [
                        body | {"terms": terms | {"currency": "USD"}},
                        body | {"terms": terms | {"warehouse": None}},
                        body | {"terms": terms | {"issue_date": terms["purchase_date"]}},
                        body | {"terms": terms | {"discount": "1.00"}},
                        body | {"terms": terms | {"lines": [rline0 | {"basis": "manual"}]}},
                        body | {"terms": terms | {"lines": [rline0 | {"unit_price": rline0["unit_cost"]}]}},
                        body | {"terms": terms | {"lines": [rline0 | {"discount": "0.00"}]}},
                        body | {"terms": terms | {"lines": [rline0 | {"unit_cost": None}]}},
                    ]
                if "record" in body:
                    invalid += [
                        body | {"record": body["record"] | {"number": "PO-001"}},
                        body | {"record": body["record"] | {"number": ""}},
                        body | {"record": body["record"] | {"number": 1}},
                        body | {"record": body["record"] | {"extra": True}},
                    ]
                if verb == "capabilities" and side == "response":
                    invalid += [
                        body | {"actions": ["sale.draft"]},
                        body | {"actions": ["purchase.post"]},
                        body | {"actions": ["purchase.draft", "purchase.draft"]},
                    ]
                for bad in invalid:
                    require(not validator.is_valid(bad), f"Open {verb} {side}: {bad!r}")
                    rejected += 1

    # Positive schema edge checks.
    form_validator = build_validator(profile, base, {"$ref": "#/$defs/Purchase"})
    sample_line = {
        "product": "Exercise book",
        "unit_code": None,
        "quantity": "0.000001",
        "unit_cost": "0.00",
        "tax_code": None,
    }
    for valid_form in (
        {"vendor": "V-01", "vendor_invoice_number": "00", "warehouse": None, "document_locale": "en", "due_date": None, "lines": [sample_line]},
        {"vendor": "V-01", "vendor_invoice_number": "000", "warehouse": None, "document_locale": "en", "due_date": None, "lines": [sample_line]},
        {"vendor": "V-01", "vendor_invoice_number": "00042", "warehouse": "Main", "document_locale": "ar", "due_date": "2026-12-30", "lines": [sample_line | {"quantity": "99999999999999.999999", "unit_cost": "99999999999999.99"}]},
        {"vendor": "V-01", "vendor_invoice_number": "0" * 128, "warehouse": None, "document_locale": "en", "due_date": None, "lines": [sample_line] * 12},
        {"vendor": "V-01", "vendor_invoice_number": "INV 0001", "warehouse": None, "document_locale": "en", "due_date": None, "lines": [sample_line]},
    ):
        form_validator.validate(valid_form)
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
    saved_pairs = []
    locales = set()
    calculations = set()
    saw_null_tax = saw_zero_cost = saw_null_warehouse = saw_null_unit = saw_null_due = saw_dated_due = False
    saw_triple_zero = False
    leading_zeros = set()

    for start, edit, save in zip(fixtures["prepare"], fixtures["revise"], fixtures["confirm"], strict=True):
        check_review_pair(start, edit)
        for entry in (start, edit):
            terms = entry["response"]["terms"]
            form = terms["form"]
            locales.add(form["document_locale"])
            if form["vendor_invoice_number"] == "000":
                saw_triple_zero = True
            if form["vendor_invoice_number"].startswith("0"):
                leading_zeros.add(form["vendor_invoice_number"])
            if form["warehouse"] is None:
                saw_null_warehouse = True
            if form["due_date"] is None:
                saw_null_due = True
            else:
                saw_dated_due = True
            for inp, line in zip(form["lines"], terms["lines"], strict=True):
                if inp["unit_code"] is None:
                    saw_null_unit = True
                if Decimal(line["unit_cost"]) == 0:
                    saw_zero_cost = True
                if line["tax"] is None:
                    saw_null_tax = True
                else:
                    calculations.add(line["tax"]["calculation"])
        review = edit["response"]
        check_confirm_receipt(review, save)
        result = save["response"]
        results_by_review[(result["operation_ref"], result["review_ref"], result["revision"])] = result
        saved_pairs.append((review, save))
        require(any(row["response"] == result for row in fixtures["status"]), "Missing lost-response recovery")

    check_unique_vendor_invoices(saved_pairs)
    require(locales == {"en", "ar"}, "Missing EN/AR document locales")
    require(calculations == {"inclusive", "exclusive"}, "Missing inclusive/exclusive tax coverage")
    require(saw_null_tax and saw_zero_cost and saw_null_warehouse and saw_null_unit, "Missing canonical fallback/zero-cost cases")
    require(saw_null_due and saw_dated_due, "Missing due_date coverage")
    require(saw_triple_zero and len(leading_zeros) >= 3, "Missing leading-zero vendor_invoice_number coverage")
    require(all(len(p["response"]["terms"]["lines"]) >= 2 for p in fixtures["prepare"]), "Missing multi-product coverage")

    for pair in fixtures["status"]:
        check_status_pair(pair)
    require({"in_progress", "unknown", "rejected", "cancelled", "known_absent", "saved"}
            <= {pair["response"]["state"] for pair in fixtures["status"]}, "Missing status states")

    for pair in fixtures["cancel"]:
        check_cancel_pair(pair, results_by_review)
    require({"cancelled", "saved"} <= {pair["response"]["state"] for pair in fixtures["cancel"]},
            "Missing cancel outcomes")

    # Positive header normalization and policy oracle checks.
    for h in ("draft", "changed", "unverified", "posted", "cancelled"):
        require(normalize_record_status_header(h) == h, f"Header rejected: {h}")
    for h in (None, "", "active", "converted", "posted_paid", "DRAFT"):
        require(normalize_record_status_header(h) == "unverified", f"Unsupported header not unverified: {h!r}")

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
        ("DENIED_WITHOUT_DATA", en_save["request"], {"authorized": False}),
        ("DENIED_WITHOUT_DATA", en_save["request"], {"cost_view": False}),
        ("DENIED_WITHOUT_DATA", en_save["request"], {"support_view": True}),
        ("DENIED_WITHOUT_DATA", en_save["request"], {"binding_current": False}),
        ("STOPPED", en_save["request"], {"purchases_enabled": False}),
        ("STALE_REVIEW", en_save["request"], {"cancelled": True}),
        ("STALE_REVIEW", en_save["request"], {"invoice_collision": True}),
        ("STALE_REVIEW", en_save["request"], {"dependency_current": False}),
        ("STALE_REVIEW", en_save["request"], {"shop_date": "2026-12-31"}),
        ("STALE_REVIEW", en_save["request"], {"now": "2026-12-30T09:05:00Z"}),
        ("STALE_REVIEW", en_save["request"], {"now": "2026-12-30T09:06:00Z"}),
    ):
        require(confirm_decision(en_edit["response"], en_save["request"], cmd, facts) == expected_outcome,
                f"Confirm policy mismatch for {expected_outcome}")
        policy_checks += 1

    ar_saved_status = next(p for p in fixtures["status"] if p["response"]["state"] == "saved" and p["response"]["operation_ref"] == ar_edit["response"]["operation_ref"])
    ar_absent_status = next(p for p in fixtures["status"] if p["response"]["state"] == "known_absent")
    ar_unknown_status = next(p for p in fixtures["status"] if p["response"]["state"] == "unknown")
    ar_cancelled_status = next(p for p in fixtures["status"] if p["response"]["state"] == "cancelled")

    for expected_outcome, pair, facts in (
        ("keep_original", ar_saved_status, {}),
        ("keep_original", ar_unknown_status, {"previous_terminal": "saved"}),
        ("stop", ar_unknown_status, {"previous_terminal": "cancelled"}),
        ("clear_scope", ar_saved_status, {"http": 401}),
        ("clear_scope", ar_saved_status, {"http": 403}),
        ("clear_scope", ar_saved_status, {"cost_view": False}),
        ("clear_scope", ar_saved_status, {"support_view": True}),
        ("clear_scope", ar_saved_status, {"scope_current": False}),
        ("lookup_only", ar_saved_status, {"http": 503}),
        ("lookup_only", ar_saved_status, {"now": "2026-12-30T09:01:00Z"}),
        ("lookup_only", ar_saved_status, {"dispatched_at": "2026-12-30T09:02:01Z"}),
        ("lookup_only", ar_saved_status, {"now": "2026-12-30T09:01:59Z", "dispatched_at": "2026-12-30T09:01:55Z", "requested_at": "2026-12-30T09:01:58Z"}),
        ("lookup_only", ar_unknown_status, {"requested_at": "2026-12-30T09:03:01Z"}),
        ("lookup_only", ar_unknown_status, {}),
        ("stop", ar_cancelled_status, {}),
        ("cancel_then_reprepare", ar_absent_status, {}),
        ("stop", ar_absent_status, {"now": "2026-12-30T09:05:00Z"}),
        ("stop", ar_absent_status, {"request_retained": False}),
        ("lookup_only", ar_absent_status, {"purchases_enabled": False}),
        ("lookup_only", ar_absent_status, {"review_current": False}),
    ):
        require(recovery_decision(ar_edit["response"], pair["request"], pair["response"], status_validator, facts) == expected_outcome,
                f"Recovery policy mismatch for {expected_outcome}")
        policy_checks += 1

    # Tampered saved status body (non-null draft number) must stay lookup_only.
    tampered_saved = deepcopy(ar_saved_status["response"])
    tampered_saved["record"]["number"] = "PO-0001"
    require(recovery_decision(ar_edit["response"], ar_saved_status["request"], tampered_saved, status_validator, {}) == "lookup_only",
            "Tampered saved status number accepted")
    policy_checks += 1

    # Negative semantic checks.
    semantic_negatives = 0

    def neg(fn, name):
        nonlocal semantic_negatives
        expect_rejected(fn, name)
        semantic_negatives += 1

    bad_due = deepcopy(en_start["response"]["terms"])
    bad_due["form"]["due_date"] = "2026-12-29"
    neg(lambda: check_purchase_terms(bad_due), "due_date before purchase_date")

    zero_inv = deepcopy(en_start["response"]["terms"])
    zero_inv["form"]["vendor_invoice_number"] = "0"
    neg(lambda: check_purchase_terms(zero_inv), "literal '0' vendor invoice number")

    dropped_inv = deepcopy(en_edit)
    dropped_inv["response"]["terms"]["form"]["vendor_invoice_number"] = "42"
    neg(lambda: check_review_pair(en_start, dropped_inv), "dropped leading zero in vendor_invoice_number")

    bad_subtotal = deepcopy(en_start["response"]["terms"])
    bad_subtotal["subtotal"] = "48.00"
    neg(lambda: check_purchase_terms(bad_subtotal), "wrong document subtotal")

    bad_tax = deepcopy(en_start["response"]["terms"])
    bad_tax["lines"][1]["tax_amount"] = "3.30"
    neg(lambda: check_purchase_terms(bad_tax), "wrong inclusive tax calculation")

    bad_excl_tax = deepcopy(en_start["response"]["terms"])
    bad_excl_tax["lines"][0]["tax_amount"] = "4.01"
    neg(lambda: check_purchase_terms(bad_excl_tax), "wrong exclusive tax calculation")

    bad_zero_tax = deepcopy(en_start["response"]["terms"])
    bad_zero_tax["lines"][2]["tax_amount"] = "0.01"
    bad_zero_tax["lines"][2]["total"] = "0.01"
    neg(lambda: check_purchase_terms(bad_zero_tax), "non-zero tax on zero-cost line")

    bad_tax_code = deepcopy(en_start["response"]["terms"])
    bad_tax_code["lines"][0]["tax"]["code"] = "I16"
    neg(lambda: check_purchase_terms(bad_tax_code), "mismatched tax code")

    bad_currency = deepcopy(en_start["response"]["terms"])
    bad_currency["currency"] = "USD"
    neg(lambda: check_purchase_terms(bad_currency), "non-ILS currency")

    bad_wh = deepcopy(en_start["response"]["terms"])
    bad_wh["warehouse"] = None
    neg(lambda: check_purchase_terms(bad_wh), "unresolved null warehouse in terms")

    bad_basis = deepcopy(en_start["response"]["terms"])
    bad_basis["lines"][0]["basis"] = "manual"
    neg(lambda: check_purchase_terms(bad_basis), "unexpected basis on purchase line")

    bad_line_count = deepcopy(en_start["response"]["terms"])
    bad_line_count["lines"].pop()
    neg(lambda: check_purchase_terms(bad_line_count), "line count mismatch")

    reused_rev = deepcopy(en_edit)
    reused_rev["response"]["review_ref"] = en_start["response"]["review_ref"]
    neg(lambda: check_review_pair(en_start, reused_rev), "reused review_ref")

    reused_act = deepcopy(en_edit)
    reused_act["response"]["action_ref"] = en_start["response"]["action_ref"]
    neg(lambda: check_review_pair(en_start, reused_act), "reused action_ref")

    stale_rev = deepcopy(en_edit)
    stale_rev["request"]["revision"] = 2
    neg(lambda: check_review_pair(en_start, stale_rev), "stale revise revision")

    bad_review_digest = deepcopy(en_edit)
    bad_review_digest["response"]["review_digest"] = "sha256:" + "0" * 64
    neg(lambda: check_review_pair(en_start, bad_review_digest), "tampered review_digest")

    bad_payload = deepcopy(en_save)
    bad_payload["request"]["payload_digest"] = "sha256:" + "0" * 64
    bad_payload["response"]["payload_digest"] = "sha256:" + "0" * 64
    neg(lambda: check_confirm_receipt(en_edit["response"], bad_payload), "tampered payload_digest")

    numbered_rec = deepcopy(en_save)
    numbered_rec["response"]["record"]["number"] = "PO-0001"
    neg(lambda: check_confirm_receipt(en_edit["response"], numbered_rec), "non-null purchase draft number")

    wrong_company = deepcopy(en_save)
    wrong_company["response"]["company_id"] = "01JSZX6QRP3T8X14AA00099999"
    neg(lambda: check_confirm_receipt(en_edit["response"], wrong_company), "wrong company_id in result")

    wrong_action = deepcopy(en_save)
    wrong_action["response"]["action"] = "sale.draft"
    neg(lambda: check_confirm_receipt(en_edit["response"], wrong_action), "swapped action in result")

    colliding_pairs = deepcopy(saved_pairs)
    colliding_pairs[1][0]["terms"]["form"]["vendor_invoice_number"] = colliding_pairs[0][0]["terms"]["form"]["vendor_invoice_number"]
    neg(lambda: check_unique_vendor_invoices(colliding_pairs), "colliding vendor invoice number for same supplier")

    overlap = deepcopy(en_save["request"])
    overlap["client_event_id"] = overlap["request_key"]
    neg(lambda: check_distinct_ids(overlap), "overlapping request_key and client_event_id")

    bad_lookup = deepcopy(ar_absent_status)
    bad_lookup["response"]["lookup_id"] = "c3d0b281-5e4f-4a23-8b21-00020000ffff"
    neg(lambda: check_status_pair(bad_lookup), "mismatched known_absent lookup_id")

    bad_cancel = deepcopy(fixtures["cancel"][1])
    bad_cancel["response"]["record"]["id"] = "01JSZX6QRP3T8X14AA00099999"
    neg(lambda: check_cancel_pair(bad_cancel, results_by_review), "mismatched cancel race recovery")

    print(
        f"Assistant purchases {EXPECTED_MANIFEST}: {len(operations)} operations, "
        f"{checked} messages, {rejected} schema negative checks, "
        f"{semantic_negatives} semantic negative checks, {policy_checks} policy checks"
    )


if __name__ == "__main__":
    main()
