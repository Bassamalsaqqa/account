"""Validate the independently discoverable directories profile and its evidence."""
from copy import deepcopy
from hashlib import sha256
import json
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker

from assistant_wire import digest, parse, require

ACTIONS = {"unit.create", "unit.edit", "warehouse.create", "warehouse.edit"}
CREATE_ACTIONS = {"unit.create", "warehouse.create"}
EDIT_ACTIONS = {"unit.edit", "warehouse.edit"}
UNIT_ACTIONS = {"unit.create", "unit.edit"}
WAREHOUSE_ACTIONS = {"warehouse.create", "warehouse.edit"}
VERBS = {"capabilities", "prepare", "revise", "confirm", "status", "cancel"}
ID_KEYS = ("operation_ref", "review_ref", "lookup_id", "request_key", "client_event_id")
TERMS_ORDER = ["form", "code", "before", "after"]
RESERVED_WAREHOUSE_CODE = "wh-transit"
EXPECTED_MANIFEST = "0155098c5c687ca1bc9edb90a95576196e342a7f09dbd610b44c4660615971c4"
MANIFEST_FILES = ["README.md", "directories.json", "examples.json"]


def check_closed_local(node):
    if isinstance(node, list):
        for item in node:
            check_closed_local(item)
    elif isinstance(node, dict):
        require(not node.keys() & {"$id", "$dynamicRef"}, "Unexpected schema resource")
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


def check_unit_precision(snapshot):
    places = snapshot["decimal_places"]
    require(type(places) is int and 0 <= places <= 6, "Invalid decimal_places")
    require(type(snapshot["allows_fraction"]) is bool, "Invalid allows_fraction")
    if not snapshot["allows_fraction"]:
        require(places == 0, "Non-fractional unit must have decimal_places 0")


def check_terms(action, terms):
    form = terms["form"]
    code = terms["code"]
    before = terms["before"]
    after = terms["after"]
    require(code == form["code"], "Code drift")
    if action in WAREHOUSE_ACTIONS:
        require(code.casefold() != RESERVED_WAREHOUSE_CODE, "Reserved warehouse code")
    if action in CREATE_ACTIONS:
        require(before is None, "Create must have null before")
        expected_after = {k: v for k, v in form.items() if k != "code"}
        require(after == expected_after, "Create after drift")
        if action == "unit.create":
            check_unit_precision(after)
    else:
        changes = form["changes"]
        require(isinstance(before, dict) and "id" in before, "Edit requires before snapshot with id")
        require(all(value is not None for value in changes.values()), "Null edit forbidden")
        require(all(before[key] != value for key, value in changes.items()), "No-op field in changes")
        before_without_id = {k: v for k, v in before.items() if k != "id"}
        require(before_without_id | changes == after, "Unrequested or dropped changes")
        require(before_without_id != after, "No changes")
        if action == "unit.edit":
            check_unit_precision(before)
            check_unit_precision(after)


def check_review_pair(start, edit):
    first = start["response"]
    review = edit["response"]
    require(first["revision"] == 1 and review["revision"] == 2, "Revision drift")
    require(first["review_ref"] != review["review_ref"] and first["action_ref"] != review["action_ref"],
            "Reused approval")
    for key in ("operation_ref", "review_ref", "revision"):
        require(edit["request"][key] == first[key], "Stale edit")
    for key in ("operation_ref", "actor", "company", "action"):
        require(first[key] == review[key], "Identity drift")
    action = first["action"]
    require(action in ACTIONS, "Unknown action")
    for entry in (start, edit):
        response = entry["response"]
        terms = response["terms"]
        require(response["action"] == entry["request"]["action"] == action, "Action drift")
        require(terms["form"] == entry["request"]["form"], "Form drift")
        require(response["review_digest"] == digest({"action": response["action"], "terms": terms}),
                "Review drift")
        check_terms(action, terms)
    require(first["terms"]["code"] == review["terms"]["code"], "Target code changed")
    require(first["terms"]["form"]["code"] == review["terms"]["form"]["code"], "Form code changed")
    if action in EDIT_ACTIONS:
        require(first["terms"]["before"] == review["terms"]["before"], "Target before snapshot changed")
    else:
        require(first["terms"]["before"] is None and review["terms"]["before"] is None, "Create before drift")


def check_confirm_receipt(review, save):
    event = save["request"]
    result = save["response"]
    action = review["action"]
    require(digest({k: v for k, v in event.items() if k != "payload_digest"}) == event["payload_digest"],
            "Save drift")
    for key in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"):
        require(review[key] == event[key], "Parent drift")
    for key in ("operation_ref", "review_ref", "revision", "request_key", "client_event_id",
                "payload_digest", "review_digest"):
        require(event[key] == result[key], "Receipt drift")
    require(result["action"] == action, "Swapped receipt")
    require(result["record"]["number"] == review["terms"]["code"], "Record code changed")
    if action in WAREHOUSE_ACTIONS:
        require(result["record"]["number"].casefold() != RESERVED_WAREHOUSE_CODE, "Reserved warehouse code")
    if action in EDIT_ACTIONS:
        require(result["record"] == {"id": review["terms"]["before"]["id"], "number": review["terms"]["code"]},
                "Edited record identity or code changed")
    require(result["company_id"] == review["company"]["id"], "Company drift")


def check_status_pair(pair):
    req, resp = pair["request"], pair["response"]
    for key in ("operation_ref", "request_key", "client_event_id", "payload_digest"):
        require(req[key] == resp[key], "Status drift")
    if resp["state"] == "known_absent":
        require(req["lookup_id"] == resp["lookup_id"], "Lookup drift")


def check_cancel_pair(pair, results_by_review):
    req, resp = pair["request"], pair["response"]
    if resp["kind"] == "record_status":
        for key in ("operation_ref", "review_ref", "revision"):
            require(req[key] == resp[key], "Cancel status drift")
    else:
        expected = results_by_review.get((req["operation_ref"], req["review_ref"], req["revision"]))
        require(expected == resp, "Cancel race recovery drift")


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
    folder = root / "directories/v1"
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Directories manifest mismatch")
    recomputed = "".join(
        f"{sha256((folder / name).read_bytes()).hexdigest()}  {name}\n" for name in MANIFEST_FILES
    ).encode()
    require(manifest == recomputed, "Directories source mismatch")

    base = parse((root / "v1/openapi.json").read_bytes())
    profile = parse((folder / "directories.json").read_bytes())
    raw_fixtures = json.loads((folder / "examples.json").read_text(encoding="utf-8"))
    for verb in ("prepare", "revise"):
        for pair in raw_fixtures[verb]:
            require(list(pair["response"]["terms"].keys()) == TERMS_ORDER,
                    f"Unexpected terms key order in {verb}")

    fixtures = parse((folder / "examples.json").read_bytes())
    check_closed_local(profile)

    operations = profile["x-operations"]
    require(set(fixtures) == set(operations) == VERBS, "Incomplete exchange set")

    checked = rejected = 0
    invalid_codes = (
        "", "   ", " 001", "001 ", "\u00a0001", "001\u00a0",
        "0" * 33, 1, None, "001\n", "001\r", "001\t",
        "001\u0000", "001\u007f", "001\u202a", "001\u202e",
        "001\u2066", "001\u2069",
    )
    reserved_warehouse_codes = ("WH-TRANSIT", "wh-transit", "Wh-Transit", "wH-tRaNsIt")

    def invalid_names(limit):
        return (
            "", "   ", " Name", "Name ", "\u00a0Name", "Name\u00a0",
            "أ" * (limit + 1), "A" * (limit + 1), 123,
            "أ\u0000ب", "أ\u007fب", "أ\u202aب", "أ\u202eب",
            "أ\u2066ب", "أ\u2069ب", "Name\n",
        )

    def invalid_changes(limit):
        base_bad = [
            {},
            {"name_ar": None},
            {"name_en": None},
            {"code": "099"},
            {"id": "01JSZX6QRP3T8X14AA00099999"},
            {"allows_fraction": True},
            {"decimal_places": 2},
            {"is_default": True},
            {"active": False},
            {"symbol_ar": "ك"},
            {"address_ar": "عنوان"},
            {"stock": "1"},
            {"quantity": "1"},
        ]
        for bad_name in invalid_names(limit):
            base_bad.append({"name_ar": bad_name})
            base_bad.append({"name_en": bad_name})
        return base_bad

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
                    body | {"record_version": 1},
                    body | {"update_version": 1},
                    body | {"draft_version": 1},
                    body | {"catalog_version": 1},
                    body | {"directory_version": 2},
                    body | {"directory_version": "1"},
                    body | {"directory_version": True},
                    body | {"protocol_version": 2},
                    *[{k: v for k, v in body.items() if k != key} for key in body],
                ]
                if "form" in body:
                    action = body["action"]
                    form = body["form"]
                    limit = 128 if action in UNIT_ACTIONS else 255
                    invalid += [
                        body | {"form": form | {"post": True}},
                        body | {"form": form | {"active": False}},
                        body | {"action": "product.edit"},
                        body | {"action": "customer.edit"},
                        body | {"action": "vendor.edit"},
                        body | {"action": "sale.draft"},
                        body | {"action": "unit.delete"},
                        body | {"action": "warehouse.delete"},
                    ]
                    for bad_code in invalid_codes:
                        invalid.append(body | {"form": form | {"code": bad_code}})
                    if action in WAREHOUSE_ACTIONS:
                        for bad_code in reserved_warehouse_codes:
                            invalid.append(body | {"form": form | {"code": bad_code}})
                    if action in CREATE_ACTIONS:
                        invalid.append(body | {"form": {k: v for k, v in form.items() if k != "name_en"}})
                        invalid.append(body | {"form": {k: v for k, v in form.items() if k != "name_ar"}})
                        invalid.append(body | {"form": form | {"name_ar": None}})
                        for bad_name in invalid_names(limit):
                            invalid.append(body | {"form": form | {"name_ar": bad_name}})
                            invalid.append(body | {"form": form | {"name_en": bad_name}})
                        if action == "unit.create":
                            invalid += [
                                body | {"form": form | {"allows_fraction": False, "decimal_places": 1}},
                                body | {"form": form | {"allows_fraction": False, "decimal_places": 6}},
                                body | {"form": form | {"decimal_places": -1}},
                                body | {"form": form | {"decimal_places": 7}},
                                body | {"form": form | {"decimal_places": 1.5}},
                                body | {"form": form | {"decimal_places": "0"}},
                                body | {"form": form | {"decimal_places": True}},
                                body | {"form": form | {"decimal_places": None}},
                                body | {"form": form | {"allows_fraction": "true"}},
                                body | {"action": "warehouse.create"},
                            ]
                        else:
                            invalid += [
                                body | {"form": form | {"is_default": True}},
                                body | {"form": form | {"address_ar": "عنوان"}},
                                body | {"action": "unit.create"},
                            ]
                    else:
                        for bad_change in invalid_changes(limit):
                            invalid.append(body | {"form": form | {"changes": bad_change}})
                        if action == "unit.edit":
                            invalid.append(body | {"action": "warehouse.edit", "form": form | {"code": "WH-TRANSIT"}})
                        else:
                            invalid.append(body | {"action": "unit.edit", "form": form | {"changes": {"name_ar": "أ" * 129}}})
                if "terms" in body:
                    action = body["action"]
                    terms = body["terms"]
                    invalid += [
                        body | {"terms": terms | {"extra": True}},
                        body | {"terms": terms | {"code": ""}},
                        body | {"terms": terms | {"code": " " + terms["code"]}},
                    ]
                    if action in WAREHOUSE_ACTIONS:
                        for bad_code in reserved_warehouse_codes:
                            invalid.append(body | {"terms": terms | {"code": bad_code}})
                    if action == "unit.create":
                        invalid.append(body | {"terms": terms | {"before": {"name_ar": "ك"}}})
                        invalid.append(body | {"terms": terms | {"after": terms["after"] | {"allows_fraction": False, "decimal_places": 2}}})
                    elif action == "warehouse.create":
                        invalid.append(body | {"terms": terms | {"before": {"name_ar": "م"}}})
                    elif action == "unit.edit":
                        invalid.append(body | {"terms": terms | {"before": None}})
                        invalid.append(body | {"terms": terms | {"before": terms["before"] | {"allows_fraction": False, "decimal_places": 2}}})
                        invalid.append(body | {"terms": terms | {"after": terms["after"] | {"allows_fraction": False, "decimal_places": 2}}})
                    elif action == "warehouse.edit":
                        invalid.append(body | {"terms": terms | {"before": None}})
                if "record" in body:
                    invalid += [
                        body | {"record": body["record"] | {"number": None}},
                        body | {"record": body["record"] | {"number": " " + body["record"]["number"]}},
                        body | {"record": body["record"] | {"number": ""}},
                        body | {"record": body["record"] | {"number": 1}},
                        body | {"record": body["record"] | {"code": body["record"]["number"]}},
                    ]
                    if body["action"] in WAREHOUSE_ACTIONS:
                        for bad_code in reserved_warehouse_codes:
                            invalid.append(body | {"record": body["record"] | {"number": bad_code}})
                if verb == "capabilities" and side == "response":
                    invalid += [
                        body | {"actions": ["product.edit"]},
                        body | {"actions": ["unit.create", "unit.create"]},
                        body | {"actions": ["unit.create", "unit.edit", "warehouse.create", "warehouse.edit", "product.edit"]},
                    ]

                for bad in invalid:
                    require(not validator.is_valid(bad), f"Open {verb} {side}: {bad!r}")
                    rejected += 1

    # Positive schema edge checks.
    unit_create_validator = build_validator(profile, base, {"$ref": "#/$defs/UnitCreateForm"})
    for valid_form in (
        {"code": "0", "name_ar": "حبة", "name_en": None, "allows_fraction": False, "decimal_places": 0},
        {"code": "0" + "A" * 31, "name_ar": "أ" * 128, "name_en": "A" * 128, "allows_fraction": True, "decimal_places": 6},
        {"code": "U 01", "name_ar": "متر مكعب", "name_en": "Cubic meter", "allows_fraction": True, "decimal_places": 0},
        {"code": "WH-TRANSIT", "name_ar": "وحدة اختبار", "name_en": "Test unit", "allows_fraction": False, "decimal_places": 0},
    ):
        unit_create_validator.validate(valid_form)
        checked += 1

    wh_create_validator = build_validator(profile, base, {"$ref": "#/$defs/WarehouseCreateForm"})
    for valid_form in (
        {"code": "0", "name_ar": "مخزن", "name_en": None},
        {"code": "0" + "W" * 31, "name_ar": "م" * 255, "name_en": "W" * 255},
        {"code": "WH 01", "name_ar": "مخزن رئيسي", "name_en": "Main warehouse"},
        {"code": "WH-TRANSIT-2", "name_ar": "مخزن إضافي", "name_en": "Extra warehouse"},
    ):
        wh_create_validator.validate(valid_form)
        checked += 1

    cap_validator = build_validator(profile, base, {"$ref": "#/$defs/Capabilities"})
    cap_validator.validate(fixtures["capabilities"][0]["response"] | {"actions": []})
    checked += 1

    # Positive semantic checks.
    labels = set()
    for item in fixtures["capabilities"]:
        require(set(item["response"]["actions"]) == ACTIONS, "Discovery drift")
        labels.add(item["response"]["company"]["label"])
    require(labels == {"Test shop", "دكان الاختبار"}, "Missing EN/AR capabilities")

    results_by_review = {}
    seen_actions = set()
    leading_zero_codes = set()
    saw_null_create_name_en = False
    saw_null_edit_before_name_en = False
    for start, edit, save in zip(fixtures["prepare"], fixtures["revise"], fixtures["confirm"], strict=True):
        check_review_pair(start, edit)
        review = edit["response"]
        action = review["action"]
        seen_actions.add(action)
        check_confirm_receipt(review, save)
        result = save["response"]
        results_by_review[(result["operation_ref"], result["review_ref"], result["revision"])] = result
        require(any(row["response"] == result for row in fixtures["status"]), "No recovery example")
        if review["terms"]["code"].startswith("0"):
            leading_zero_codes.add(review["terms"]["code"])
        if action in CREATE_ACTIONS and (
            start["response"]["terms"]["form"]["name_en"] is None
            or review["terms"]["form"]["name_en"] is None
        ):
            saw_null_create_name_en = True
        if action in EDIT_ACTIONS and start["response"]["terms"]["before"]["name_en"] is None:
            saw_null_edit_before_name_en = True
    require(seen_actions == ACTIONS, "Missing directory actions")
    require(len(leading_zero_codes) >= 4, "Missing leading-zero codes")
    require(saw_null_create_name_en, "Missing nullable name_en create case")
    require(saw_null_edit_before_name_en, "Missing nullable name_en edit before case")

    for pair in fixtures["status"]:
        check_status_pair(pair)
    require({"in_progress", "unknown", "rejected", "cancelled", "known_absent", "saved"}
            <= {pair["response"]["state"] for pair in fixtures["status"]}, "Missing status states")

    for pair in fixtures["cancel"]:
        check_cancel_pair(pair, results_by_review)
    require({"cancelled", "saved"} <= {pair["response"]["state"] for pair in fixtures["cancel"]},
            "Missing cancel outcomes")

    # Negative semantic checks.
    semantic_negatives = 0
    by_action = {
        entry["response"]["action"]: (entry, rev, conf)
        for entry, rev, conf in zip(fixtures["prepare"], fixtures["revise"], fixtures["confirm"], strict=True)
    }

    def neg(fn, name):
        nonlocal semantic_negatives
        expect_rejected(fn, name)
        semantic_negatives += 1

    uc_start, uc_edit, uc_save = by_action["unit.create"]
    ue_start, ue_edit, ue_save = by_action["unit.edit"]
    wc_start, wc_edit, wc_save = by_action["warehouse.create"]
    we_start, we_edit, we_save = by_action["warehouse.edit"]

    # unit.create semantic negatives.
    t = deepcopy(uc_start["response"]["terms"])
    t["before"] = {"id": "01JSZX6QRP3T8X14AA00070100"}
    neg(lambda: check_terms("unit.create", t), "unit.create non-null before")

    t = deepcopy(uc_start["response"]["terms"])
    t["code"] = "1"
    neg(lambda: check_terms("unit.create", t), "unit.create dropped leading zero")

    t = deepcopy(uc_start["response"]["terms"])
    t["after"]["decimal_places"] = 4
    neg(lambda: check_terms("unit.create", t), "unit.create after drift")

    t = deepcopy(uc_start["response"]["terms"])
    t["form"]["allows_fraction"] = False
    t["after"]["allows_fraction"] = False
    neg(lambda: check_terms("unit.create", t), "unit.create non-fractional with nonzero decimals")

    # warehouse.create semantic negatives.
    t = deepcopy(wc_start["response"]["terms"])
    t["before"] = {"id": "01JSZX6QRP3T8X14AA00080100"}
    neg(lambda: check_terms("warehouse.create", t), "warehouse.create non-null before")

    t = deepcopy(wc_start["response"]["terms"])
    t["code"] = "10"
    neg(lambda: check_terms("warehouse.create", t), "warehouse.create dropped leading zero")

    t = deepcopy(wc_start["response"]["terms"])
    t["after"]["name_ar"] = "مخزن آخر"
    neg(lambda: check_terms("warehouse.create", t), "warehouse.create after drift")

    for reserved in reserved_warehouse_codes:
        t = deepcopy(wc_start["response"]["terms"])
        t["form"]["code"] = reserved
        t["code"] = reserved
        neg(lambda: check_terms("warehouse.create", t), f"warehouse.create reserved {reserved}")

    # unit.edit semantic negatives.
    t = deepcopy(ue_start["response"]["terms"])
    t["form"]["changes"] = {"name_ar": t["before"]["name_ar"]}
    t["after"] = {k: v for k, v in t["before"].items() if k != "id"}
    neg(lambda: check_terms("unit.edit", t), "unit.edit single-field no-op")

    t = deepcopy(ue_edit["response"]["terms"])
    t["form"]["changes"] = {"name_ar": t["before"]["name_ar"], "name_en": "New Carton"}
    t["after"] = {k: v for k, v in t["before"].items() if k != "id"} | t["form"]["changes"]
    neg(lambda: check_terms("unit.edit", t), "unit.edit partial no-op")

    t = deepcopy(ue_edit["response"]["terms"])
    t["form"]["changes"] = {"name_en": None}
    t["after"]["name_en"] = None
    neg(lambda: check_terms("unit.edit", t), "unit.edit null edit")

    t = deepcopy(ue_start["response"]["terms"])
    t["after"]["name_ar"] = "اسم غير مطلوب"
    neg(lambda: check_terms("unit.edit", t), "unit.edit unrequested after change")

    t = deepcopy(ue_start["response"]["terms"])
    t["after"]["name_en"] = t["before"]["name_en"]
    neg(lambda: check_terms("unit.edit", t), "unit.edit ignored change")

    t = deepcopy(ue_start["response"]["terms"])
    t["after"]["allows_fraction"] = True
    t["after"]["decimal_places"] = 2
    neg(lambda: check_terms("unit.edit", t), "unit.edit mutated precision")

    t = deepcopy(ue_start["response"]["terms"])
    t["before"]["decimal_places"] = 1
    t["after"]["decimal_places"] = 1
    neg(lambda: check_terms("unit.edit", t), "unit.edit invalid before precision")

    # warehouse.edit semantic negatives.
    t = deepcopy(we_start["response"]["terms"])
    t["form"]["changes"] = {"name_ar": t["before"]["name_ar"]}
    t["after"] = {k: v for k, v in t["before"].items() if k != "id"}
    neg(lambda: check_terms("warehouse.edit", t), "warehouse.edit single-field no-op")

    t = deepcopy(we_edit["response"]["terms"])
    t["form"]["changes"] = {"name_ar": t["before"]["name_ar"], "name_en": t["before"]["name_en"]}
    t["after"] = {k: v for k, v in t["before"].items() if k != "id"}
    neg(lambda: check_terms("warehouse.edit", t), "warehouse.edit multi-field no-op")

    t = deepcopy(we_edit["response"]["terms"])
    t["form"]["changes"] = {"name_ar": t["before"]["name_ar"], "name_en": "South wing"}
    t["after"] = {k: v for k, v in t["before"].items() if k != "id"} | t["form"]["changes"]
    neg(lambda: check_terms("warehouse.edit", t), "warehouse.edit partial no-op")

    t = deepcopy(we_start["response"]["terms"])
    t["form"]["changes"] = {"name_en": None}
    t["after"]["name_en"] = None
    neg(lambda: check_terms("warehouse.edit", t), "warehouse.edit null edit")

    t = deepcopy(we_start["response"]["terms"])
    t["form"]["code"] = "wh-transit"
    t["code"] = "wh-transit"
    neg(lambda: check_terms("warehouse.edit", t), "warehouse.edit reserved WH-TRANSIT")

    # Revise target / approval / digest invariants.
    reused_rev = deepcopy(uc_edit)
    reused_rev["response"]["review_ref"] = uc_start["response"]["review_ref"]
    neg(lambda: check_review_pair(uc_start, reused_rev), "reused review_ref")

    reused_act = deepcopy(uc_edit)
    reused_act["response"]["action_ref"] = uc_start["response"]["action_ref"]
    neg(lambda: check_review_pair(uc_start, reused_act), "reused action_ref")

    stale_rev = deepcopy(uc_edit)
    stale_rev["request"]["revision"] = 2
    neg(lambda: check_review_pair(uc_start, stale_rev), "stale revise revision")

    changed_code = deepcopy(uc_edit)
    changed_code["response"]["terms"]["form"]["code"] = "099"
    changed_code["response"]["terms"]["code"] = "099"
    changed_code["response"]["review_digest"] = digest({
        "action": changed_code["response"]["action"],
        "terms": changed_code["response"]["terms"],
    })
    neg(lambda: check_review_pair(uc_start, changed_code), "target code changed on revise")

    changed_id = deepcopy(ue_edit)
    changed_id["response"]["terms"]["before"]["id"] = "01JSZX6QRP3T8X14AA00099999"
    changed_id["response"]["review_digest"] = digest({
        "action": changed_id["response"]["action"],
        "terms": changed_id["response"]["terms"],
    })
    neg(lambda: check_review_pair(ue_start, changed_id), "before.id changed on revise")

    bad_review_digest = deepcopy(uc_edit)
    bad_review_digest["response"]["review_digest"] = "sha256:" + "0" * 64
    neg(lambda: check_review_pair(uc_start, bad_review_digest), "tampered review_digest")

    # Confirm receipt / record / digest invariants.
    bad_payload = deepcopy(uc_save)
    bad_payload["request"]["payload_digest"] = "sha256:" + "0" * 64
    bad_payload["response"]["payload_digest"] = "sha256:" + "0" * 64
    neg(lambda: check_confirm_receipt(uc_edit["response"], bad_payload), "tampered payload_digest")

    dropped_rec_code = deepcopy(ue_save)
    dropped_rec_code["response"]["record"]["number"] = "2"
    neg(lambda: check_confirm_receipt(ue_edit["response"], dropped_rec_code), "dropped leading zero in record.number")

    wrong_rec_id = deepcopy(we_save)
    wrong_rec_id["response"]["record"]["id"] = "01JSZX6QRP3T8X14AA00099999"
    neg(lambda: check_confirm_receipt(we_edit["response"], wrong_rec_id), "wrong record.id on warehouse.edit")

    # Identity overlap, status lookup, cancel race recovery.
    overlap = deepcopy(uc_save["request"])
    overlap["client_event_id"] = overlap["request_key"]
    neg(lambda: check_distinct_ids(overlap), "overlapping request_key and client_event_id")

    bad_lookup = deepcopy(next(p for p in fixtures["status"] if p["response"]["state"] == "known_absent"))
    bad_lookup["response"]["lookup_id"] = "d1a0c170-4d3e-4f12-9a10-00000000ffff"
    neg(lambda: check_status_pair(bad_lookup), "mismatched known_absent lookup_id")

    bad_cancel = deepcopy(fixtures["cancel"][1])
    bad_cancel["response"]["record"]["number"] = "099"
    neg(lambda: check_cancel_pair(bad_cancel, results_by_review), "mismatched cancel race recovery")

    print(
        f"Assistant directories {EXPECTED_MANIFEST}: {len(operations)} operations, "
        f"{checked} messages, {rejected} schema negative checks, "
        f"{semantic_negatives} semantic negative checks"
    )


if __name__ == "__main__":
    main()
