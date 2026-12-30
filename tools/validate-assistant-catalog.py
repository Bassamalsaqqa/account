"""Validate the independently discoverable catalog profile and its evidence."""
from copy import deepcopy
from hashlib import sha256
import json
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker

from assistant_wire import digest, parse, require

ACTION = "product.edit"
VERBS = {"capabilities", "prepare", "revise", "confirm", "status", "cancel"}
ID_KEYS = ("operation_ref", "review_ref", "lookup_id", "request_key", "client_event_id")
EXPECTED_MANIFEST = "73c089a8a403f0c75605aa73916525c730ea280ba2db7ba5854f9adad1d5dc91"
MANIFEST_FILES = ["README.md", "catalog.json", "examples.json"]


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


def check_product(terms):
    form = terms["form"]
    changes = form["changes"]
    require(terms["sku"] == form["sku"], "SKU drift")
    require(terms["currency"] == "ILS", "Currency drift")
    require(terms["before"] | changes == terms["after"], "Unrequested or dropped changes")
    require(terms["before"] != terms["after"], "No changes")
    expected_label = terms["before"]["name_ar"] if terms["before"]["name_ar"] is not None else terms["before"]["name_en"]
    require(terms["product"]["label"] == expected_label, "Wrong label")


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
    for entry in (start, edit):
        response = entry["response"]
        terms = response["terms"]
        require(response["action"] == entry["request"]["action"] == ACTION, "Action drift")
        require(terms["form"] == entry["request"]["form"], "Form drift")
        require(response["review_digest"] == digest({"action": response["action"], "terms": terms}),
                "Review drift")
        check_product(terms)
    for key in ("product", "sku", "before", "currency", "unit_code"):
        require(first["terms"][key] == review["terms"][key], "Target changed")
    require(first["terms"]["form"]["sku"] == review["terms"]["form"]["sku"], "SKU changed")


def check_confirm_receipt(review, save):
    event = save["request"]
    result = save["response"]
    require(digest({k: v for k, v in event.items() if k != "payload_digest"}) == event["payload_digest"],
            "Save drift")
    for key in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"):
        require(review[key] == event[key], "Parent drift")
    for key in ("operation_ref", "review_ref", "revision", "request_key", "client_event_id",
                "payload_digest", "review_digest"):
        require(event[key] == result[key], "Receipt drift")
    require(result["action"] == review["action"] == ACTION, "Swapped receipt")
    require(result["record"] == {"id": review["terms"]["product"]["id"], "number": review["terms"]["sku"]},
            "Product identity or SKU changed")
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
    folder = root / "catalog/v1"
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Catalog manifest mismatch")
    recomputed = "".join(
        f"{sha256((folder / name).read_bytes()).hexdigest()}  {name}\n" for name in MANIFEST_FILES
    ).encode()
    require(manifest == recomputed, "Catalog source mismatch")

    base = parse((root / "v1/openapi.json").read_bytes())
    profile = parse((folder / "catalog.json").read_bytes())
    fixtures = parse((folder / "examples.json").read_bytes())
    check_closed_local(profile)

    operations = profile["x-operations"]
    require(set(fixtures) == set(operations) == VERBS, "Incomplete exchange set")

    checked = rejected = 0
    invalid_skus = (
        "", "   ", " 00105", "00105 ", "\u00a000105", "00105\u00a0",
        "0" * 65, 105, None, "001\n", "001\u202e",
    )
    invalid_changes = (
        {},
        {"cost": "1.00"},
        {"purchase_price": "1.00"},
        {"default_purchase_price_base": "1.00"},
        {"phone": "00501"},
        {"email": "owner@example.test"},
        {"sku": "00999"},
        {"unit_code": "BOX"},
        {"barcode": "123456"},
        {"stock": "10"},
        {"quantity": "1"},
        {"track_stock": False},
        {"track_expiry": True},
        {"active": False},
        {"currency": "USD"},
        {"credit": "1"},
        {"discount": "1"},
        {"sale_price": None},
        {"sale_price": ""},
        {"sale_price": "5"},
        {"sale_price": "5.0"},
        {"sale_price": "5.000"},
        {"sale_price": "-1.00"},
        {"sale_price": "05.00"},
        {"sale_price": "100000000000000.00"},
        {"sale_price": 5.0},
        {"sale_price": 5},
        {"name_ar": None},
        {"name_ar": ""},
        {"name_ar": "   "},
        {"name_ar": "أ" * 201},
        {"name_ar": "أ\u0000ب"},
        {"name_ar": "أ\u202eب"},
        {"name_en": None},
        {"name_en": ""},
        {"name_en": "   "},
        {"name_en": "A" * 201},
    )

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
                    body | {"catalog_version": 2},
                    body | {"catalog_version": "1"},
                    body | {"catalog_version": True},
                    body | {"protocol_version": 2},
                    *[{k: v for k, v in body.items() if k != key} for key in body],
                ]
                if "form" in body:
                    invalid += [
                        body | {"form": body["form"] | {"post": True}},
                        body | {"form": body["form"] | {"cost": "1.00"}},
                        body | {"form": body["form"] | {"phone": "00501"}},
                        body | {"form": body["form"] | {"track_stock": False}},
                        body | {"action": "sale.draft"},
                        body | {"action": "customer.edit"},
                        body | {"action": "vendor.edit"},
                        body | {"action": "quotation.convert"},
                    ]
                    for bad_sku in invalid_skus:
                        invalid.append(body | {"form": body["form"] | {"sku": bad_sku}})
                    for bad_change in invalid_changes:
                        invalid.append(body | {"form": body["form"] | {"changes": bad_change}})
                if "terms" in body:
                    terms = body["terms"]
                    invalid += [
                        body | {"terms": terms | {"cost": "1.00"}},
                        body | {"terms": terms | {"phone": "00501"}},
                        body | {"terms": terms | {"total": "5.00"}},
                        body | {"terms": terms | {"currency": "USD"}},
                        body | {"terms": terms | {"sku": " " + terms["sku"]}},
                        body | {"terms": terms | {"sku": ""}},
                        body | {"terms": terms | {"unit_code": ""}},
                        body | {"terms": terms | {"unit_code": "U" * 33}},
                        body | {"terms": terms | {"before": terms["before"] | {"name_ar": None, "name_en": None}}},
                        body | {"terms": terms | {"after": terms["after"] | {"name_ar": None, "name_en": None}}},
                        body | {"terms": terms | {"before": terms["before"] | {"sale_price": "5"}}},
                        body | {"terms": terms | {"after": terms["after"] | {"sale_price": "-1.00"}}},
                        body | {"terms": terms | {"after": terms["after"] | {"sale_price": "05.00"}}},
                    ]
                if "record" in body:
                    invalid += [
                        body | {"record": body["record"] | {"number": None}},
                        body | {"record": body["record"] | {"number": " " + body["record"]["number"]}},
                        body | {"record": body["record"] | {"number": ""}},
                        body | {"record": body["record"] | {"number": 105}},
                        body | {"record": body["record"] | {"sku": body["record"]["number"]}},
                    ]
                if verb == "capabilities" and side == "response":
                    invalid += [
                        body | {"actions": ["customer.edit"]},
                        body | {"actions": ["product.edit", "product.edit"]},
                        body | {"actions": ["product.edit", "vendor.edit"]},
                    ]

                for bad in invalid:
                    require(not validator.is_valid(bad), f"Open {verb} {side}: {bad!r}")
                    rejected += 1

    # Positive schema edge checks.
    form_validator = build_validator(profile, base, {"$ref": "#/$defs/ProductChange"})
    for valid_form in (
        {"sku": "0", "changes": {"sale_price": "0.00"}},
        {"sku": "0" + "A" * 63, "changes": {"sale_price": "99999999999999.99"}},
        {"sku": "SKU 01", "changes": {"name_en": "A" * 200}},
        {"sku": "00042", "changes": {"name_ar": "أ" * 200}},
        {"sku": "00042", "changes": {"name_en": " Notebook "}},
    ):
        form_validator.validate(valid_form)
        checked += 1

    cap_validator = build_validator(profile, base, {"$ref": "#/$defs/Capabilities"})
    cap_validator.validate(fixtures["capabilities"][0]["response"] | {"actions": []})
    checked += 1

    # Positive semantic checks.
    labels = set()
    for item in fixtures["capabilities"]:
        require(item["response"]["actions"] == [ACTION], "Discovery drift")
        labels.add(item["response"]["company"]["label"])
    require(labels == {"Test shop", "دكان الاختبار"}, "Missing EN/AR capabilities")

    results_by_review = {}
    leading_zero_skus = set()
    saw_ar_precedence = False
    for start, edit, save in zip(fixtures["prepare"], fixtures["revise"], fixtures["confirm"], strict=True):
        check_review_pair(start, edit)
        review = edit["response"]
        check_confirm_receipt(review, save)
        result = save["response"]
        results_by_review[(result["operation_ref"], result["review_ref"], result["revision"])] = result
        require(any(row["response"] == result for row in fixtures["status"]), "No recovery example")
        if review["terms"]["sku"].startswith("0"):
            leading_zero_skus.add(review["terms"]["sku"])
        if review["terms"]["before"]["name_ar"] is not None and review["terms"]["before"]["name_en"] is not None:
            saw_ar_precedence = True
    require(len(leading_zero_skus) >= 2, "Missing leading-zero SKUs")
    require(saw_ar_precedence, "Missing Arabic label precedence case")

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
    en_start, en_edit, en_save = fixtures["prepare"][0], fixtures["revise"][0], fixtures["confirm"][0]
    ar_start = fixtures["prepare"][1]

    def neg(fn, name):
        nonlocal semantic_negatives
        expect_rejected(fn, name)
        semantic_negatives += 1

    # Strict no-op denials (single-field and multi-field).
    noop_price = deepcopy(en_start["response"]["terms"])
    noop_price["form"]["changes"] = {"sale_price": "4.50"}
    noop_price["after"] = deepcopy(noop_price["before"])
    neg(lambda: check_product(noop_price), "single-field price no-op")

    noop_ar = deepcopy(ar_start["response"]["terms"])
    noop_ar["form"]["changes"] = {"name_ar": "دفتر مدرسي"}
    noop_ar["after"] = deepcopy(noop_ar["before"])
    neg(lambda: check_product(noop_ar), "single-field name_ar no-op")

    noop_multi = deepcopy(ar_start["response"]["terms"])
    noop_multi["form"]["changes"] = {"name_ar": "دفتر مدرسي", "name_en": "School notebook"}
    noop_multi["after"] = deepcopy(noop_multi["before"])
    neg(lambda: check_product(noop_multi), "multi-field no-op")

    # Unrequested / ignored changes.
    unreq = deepcopy(en_start["response"]["terms"])
    unreq["after"]["name_ar"] = "دفتر"
    neg(lambda: check_product(unreq), "unrequested after change")

    ignored = deepcopy(en_start["response"]["terms"])
    ignored["after"]["sale_price"] = "4.50"
    neg(lambda: check_product(ignored), "ignored form change")

    # SKU and label fidelity.
    dropped_sku = deepcopy(en_start["response"]["terms"])
    dropped_sku["sku"] = "105"
    neg(lambda: check_product(dropped_sku), "dropped leading zero in terms.sku")

    wrong_label = deepcopy(ar_start["response"]["terms"])
    wrong_label["product"]["label"] = "School notebook"
    neg(lambda: check_product(wrong_label), "EN label used over AR label")

    wrong_currency = deepcopy(en_start["response"]["terms"])
    wrong_currency["currency"] = "USD"
    neg(lambda: check_product(wrong_currency), "non-ILS currency")

    # Revise target / approval / digest invariants.
    reused_rev = deepcopy(en_edit)
    reused_rev["response"]["review_ref"] = en_start["response"]["review_ref"]
    neg(lambda: check_review_pair(en_start, reused_rev), "reused review_ref")

    reused_act = deepcopy(en_edit)
    reused_act["response"]["action_ref"] = en_start["response"]["action_ref"]
    neg(lambda: check_review_pair(en_start, reused_act), "reused action_ref")

    stale_rev = deepcopy(en_edit)
    stale_rev["request"]["revision"] = 2
    neg(lambda: check_review_pair(en_start, stale_rev), "stale revise revision")

    changed_target = deepcopy(en_edit)
    changed_target["response"]["terms"]["form"]["sku"] = "00999"
    changed_target["response"]["terms"]["sku"] = "00999"
    changed_target["response"]["review_digest"] = digest({
        "action": changed_target["response"]["action"],
        "terms": changed_target["response"]["terms"],
    })
    neg(lambda: check_review_pair(en_start, changed_target), "target SKU changed on revise")

    changed_unit = deepcopy(en_edit)
    changed_unit["response"]["terms"]["unit_code"] = "BOX"
    changed_unit["response"]["review_digest"] = digest({
        "action": changed_unit["response"]["action"],
        "terms": changed_unit["response"]["terms"],
    })
    neg(lambda: check_review_pair(en_start, changed_unit), "unit_code changed on revise")

    bad_review_digest = deepcopy(en_edit)
    bad_review_digest["response"]["review_digest"] = "sha256:" + "0" * 64
    neg(lambda: check_review_pair(en_start, bad_review_digest), "tampered review_digest")

    # Confirm receipt / record / digest invariants.
    bad_payload = deepcopy(en_save)
    bad_payload["request"]["payload_digest"] = "sha256:" + "0" * 64
    bad_payload["response"]["payload_digest"] = "sha256:" + "0" * 64
    neg(lambda: check_confirm_receipt(en_edit["response"], bad_payload), "tampered payload_digest")

    dropped_rec_sku = deepcopy(en_save)
    dropped_rec_sku["response"]["record"]["number"] = "105"
    neg(lambda: check_confirm_receipt(en_edit["response"], dropped_rec_sku), "dropped leading zero in record.number")

    wrong_rec_id = deepcopy(en_save)
    wrong_rec_id["response"]["record"]["id"] = "01JSZX6QRP3T8X14AA00099999"
    neg(lambda: check_confirm_receipt(en_edit["response"], wrong_rec_id), "wrong record.id")

    # Identity overlap, status lookup, cancel race recovery.
    overlap = deepcopy(en_save["request"])
    overlap["client_event_id"] = overlap["request_key"]
    neg(lambda: check_distinct_ids(overlap), "overlapping request_key and client_event_id")

    bad_lookup = deepcopy(next(p for p in fixtures["status"] if p["response"]["state"] == "known_absent"))
    bad_lookup["response"]["lookup_id"] = "b2c0a170-4d3e-4f12-9a10-00000000ffff"
    neg(lambda: check_status_pair(bad_lookup), "mismatched known_absent lookup_id")

    bad_cancel = deepcopy(fixtures["cancel"][1])
    bad_cancel["response"]["record"]["number"] = "00999"
    neg(lambda: check_cancel_pair(bad_cancel, results_by_review), "mismatched cancel race recovery")

    print(
        f"Assistant catalog {EXPECTED_MANIFEST}: {len(operations)} operations, "
        f"{checked} messages, {rejected} schema negative checks, "
        f"{semantic_negatives} semantic negative checks"
    )


if __name__ == "__main__":
    main()
