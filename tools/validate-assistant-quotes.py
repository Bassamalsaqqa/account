"""Validate the independently discoverable quotation status profile and its evidence."""
from copy import deepcopy
from datetime import date
from hashlib import sha256
import json
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker

from assistant_wire import digest, parse, require

VERBS = {"capabilities", "prepare", "revise", "confirm", "status", "cancel"}
TRANSITIONS = {
    "quotation.mark_sent": ("draft", "sent"),
    "quotation.reopen": ("sent", "draft"),
    "quotation.accept": ("sent", "accepted"),
    "quotation.reject": ("sent", "rejected"),
}
CURRENT_STATUSES = {"draft", "sent", "accepted", "rejected", "expired", "converted", "changed"}
EXPIRY_GUARDED_ACTIONS = {"quotation.mark_sent", "quotation.accept"}
ID_KEYS = ("operation_ref", "review_ref", "lookup_id", "request_key", "client_event_id")
SHOP_DATE = "2026-12-30"
EXPECTED_MANIFEST = "2181bbd3d1cdf0c37ee4c442ecd13f00ce551e29ba26c27f68c1f446136e05de"
MANIFEST_FILES = ["README.md", "examples.json", "quotes.json"]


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


def check_terms(action, terms, shop_date=SHOP_DATE):
    require(action in TRANSITIONS, "Unknown action")
    expected_before, expected_after = TRANSITIONS[action]
    require(terms["before_status"] == expected_before and terms["after_status"] == expected_after,
            "Transition drift")
    require(terms["currency"] == "ILS", "Currency drift")
    require(terms["effect"] == "status_only_no_contact", "Effect drift")
    source = terms["source"]
    issue = date.fromisoformat(source["issue_date"])
    expiry = date.fromisoformat(source["expiry_date"]) if source["expiry_date"] is not None else None
    today = date.fromisoformat(shop_date)
    require(expiry is None or expiry >= issue, "Expiry precedes issue")
    require(issue <= today, "Future issue date")
    if action in EXPIRY_GUARDED_ACTIONS:
        require(expiry is None or expiry >= today, "Expired quotation")


def check_review_pair(start, edit, shop_date=SHOP_DATE):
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
        require(response["action"] == entry["request"]["action"], "Action drift")
        require(terms["form"] == entry["request"]["form"], "Form drift")
        require(response["review_digest"] == digest({"action": response["action"], "terms": terms}),
                "Review drift")
        check_terms(response["action"], terms, shop_date)
    require(first["terms"]["form"]["quotation_number"] == review["terms"]["form"]["quotation_number"],
            "Quotation number changed")
    require(first["terms"]["source"]["id"] == review["terms"]["source"]["id"], "Source changed")
    for key in ("currency", "before_status", "after_status", "effect"):
        require(first["terms"][key] == review["terms"][key], f"{key} changed")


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
    require(result["action"] == review["action"], "Swapped receipt")
    expected_record = {
        "id": review["terms"]["source"]["id"],
        "number": review["terms"]["form"]["quotation_number"],
    }
    require(result["record"] == expected_record, "Quotation identity or number changed")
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
    folder = root / "quotes/v1"
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Quotes manifest mismatch")
    recomputed = "".join(
        f"{sha256((folder / name).read_bytes()).hexdigest()}  {name}\n" for name in MANIFEST_FILES
    ).encode("ascii")
    require(manifest == recomputed, "Quotes source mismatch")

    base = parse((root / "v1/openapi.json").read_bytes())
    profile = parse((folder / "quotes.json").read_bytes())
    fixtures = parse((folder / "examples.json").read_bytes())
    check_closed_local(profile)

    operations = profile["x-operations"]
    require(set(fixtures) == set(operations) == VERBS, "Incomplete exchange set")

    checked = rejected = 0
    invalid_numbers = (
        "", "   ", " Qt-00105", "Qt-00105 ", "\u00a000105", "00105\u00a0",
        "00105\t", "00105\n", "001\u00005", "001\u007f5", "001\u202e5", "001\u20665",
        "0" * 65, 105, None,
    )
    invalid_totals = (
        None, "", "5", "5.0", "5.000", "-1.00", "05.00", "100000000000000.00", 5.0, 5, "5.00\n",
    )
    invalid_labels = (
        None, "", "   ", "A" * 256, "A\u0000B", "A\u007fB", "A\u202eB", "A\u2066B", 123,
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
                    body | {"catalog_version": 1},
                    body | {"quote_version": 2},
                    body | {"quote_version": "1"},
                    body | {"quote_version": True},
                    body | {"protocol_version": 2},
                    *[{k: v for k, v in body.items() if k != key} for key in body],
                ]
                if "form" in body:
                    invalid += [
                        body | {"form": body["form"] | {"send": True}},
                        body | {"form": body["form"] | {"post": True}},
                        body | {"form": body["form"] | {"email": "owner@example.test"}},
                        body | {"form": body["form"] | {"whatsapp": True}},
                        body | {"form": body["form"] | {"warehouse": None}},
                        body | {"form": body["form"] | {"changes": {}}},
                        body | {"action": "product.edit"},
                        body | {"action": "quotation.convert"},
                        body | {"action": "quotation.send"},
                        body | {"action": "sale.draft"},
                    ]
                    for bad_num in invalid_numbers:
                        invalid.append(body | {"form": body["form"] | {"quotation_number": bad_num}})
                if "terms" in body:
                    terms = body["terms"]
                    expected_before, expected_after = TRANSITIONS[body["action"]]
                    invalid += [
                        body | {"terms": terms | {"send": True}},
                        body | {"terms": terms | {"notes": "hi"}},
                        body | {"terms": terms | {"lines": []}},
                        body | {"terms": terms | {"currency": "USD"}},
                        body | {"terms": terms | {"currency": None}},
                        body | {"terms": terms | {"effect": "send"}},
                        body | {"terms": terms | {"effect": "status_only"}},
                        body | {"terms": terms | {"effect": None}},
                        body | {"terms": terms | {"customer": terms["customer"] | {"id": "01JSZX6QRP3T8X14AA00000099"}}},
                        body | {"terms": terms | {"source": terms["source"] | {"id": "not-a-ulid"}}},
                        body | {"terms": terms | {"source": terms["source"] | {"issue_date": "2026-13-40"}}},
                        body | {"terms": terms | {"source": terms["source"] | {"expiry_date": "2026-02-30"}}},
                        body | {"terms": terms | {"before_status": "expired"}},
                        body | {"terms": terms | {"after_status": "converted"}},
                    ]
                    for status_val in ("draft", "sent", "accepted", "rejected"):
                        if status_val != expected_before:
                            invalid.append(body | {"terms": terms | {"before_status": status_val}})
                        if status_val != expected_after:
                            invalid.append(body | {"terms": terms | {"after_status": status_val}})
                    for bad_total in invalid_totals:
                        invalid.append(body | {"terms": terms | {"total": bad_total}})
                    for bad_label in invalid_labels:
                        invalid.append(body | {"terms": terms | {"customer": {"label": bad_label}}})
                    for bad_num in invalid_numbers:
                        invalid.append(body | {"terms": terms | {"form": {"quotation_number": bad_num}}})
                if "record" in body:
                    invalid += [
                        body | {"record": body["record"] | {"number": None}},
                        body | {"record": body["record"] | {"number": " " + body["record"]["number"]}},
                        body | {"record": body["record"] | {"number": ""}},
                        body | {"record": body["record"] | {"number": 105}},
                        body | {"record": body["record"] | {"status": "sent"}},
                        body | {"record": body["record"] | {"id": "bad-ulid"}},
                    ]
                if verb == "capabilities" and side == "response":
                    invalid += [
                        body | {"actions": ["product.edit"]},
                        body | {"actions": ["quotation.convert"]},
                        body | {"actions": ["quotation.mark_sent", "quotation.mark_sent"]},
                        body | {"actions": [*TRANSITIONS, "quotation.convert"]},
                    ]

                for bad in invalid:
                    require(not validator.is_valid(bad), f"Open {verb} {side}: {bad!r}")
                    rejected += 1

    # Positive & negative edge checks for forms, labels, capabilities and CurrentStatus header.
    form_validator = build_validator(profile, base, {"$ref": "#/$defs/QuotationForm"})
    for valid_form in (
        {"quotation_number": "0"},
        {"quotation_number": "0" + "A" * 63},
        {"quotation_number": "QT 2026 001"},
        {"quotation_number": "عرض-001"},
    ):
        form_validator.validate(valid_form)
        checked += 1

    label_validator = build_validator(profile, base, {"$ref": "#/$defs/CustomerLabel"})
    for valid_label in ("A", "A" * 201, "A" * 255, "مكتبة النور"):
        label_validator.validate(valid_label)
        checked += 1

    cap_validator = build_validator(profile, base, {"$ref": "#/$defs/Capabilities"})
    cap_validator.validate(fixtures["capabilities"][0]["response"] | {"actions": []})
    checked += 1

    status_hdr_validator = build_validator(profile, base, {"$ref": "#/$defs/CurrentStatus"})
    require(set(profile["$defs"]["CurrentStatus"]["enum"]) == CURRENT_STATUSES, "Header enum drift")
    for valid_hdr in sorted(CURRENT_STATUSES):
        status_hdr_validator.validate(valid_hdr)
        checked += 1
    for bad_hdr in ("posted", "active", "inactive", "pending", "", None):
        require(not status_hdr_validator.is_valid(bad_hdr), f"Accepted bad header status: {bad_hdr!r}")
        rejected += 1

    # Positive semantic checks.
    labels = set()
    for item in fixtures["capabilities"]:
        require(set(item["response"]["actions"]) == set(TRANSITIONS), "Discovery drift")
        labels.add(item["response"]["company"]["label"])
    require(labels == {"Test shop", "دكان الاختبار"}, "Missing EN/AR capabilities")

    results_by_review = {}
    seen_actions = set()
    seen_locales = set()
    saw_today_boundary = saw_null_expiry = saw_past_expiry_reject = saw_zero_total = False
    for start, edit, save in zip(fixtures["prepare"], fixtures["revise"], fixtures["confirm"], strict=True):
        check_review_pair(start, edit)
        review = edit["response"]
        check_confirm_receipt(review, save)
        result = save["response"]
        results_by_review[(result["operation_ref"], result["review_ref"], result["revision"])] = result
        require(any(row["response"] == result for row in fixtures["status"]), "No recovery example")
        seen_actions.add(review["action"])
        seen_locales.add("ar" if review["company"]["label"] == "دكان الاختبار" else "en")
        src = review["terms"]["source"]
        if src["issue_date"] == SHOP_DATE and src["expiry_date"] == SHOP_DATE:
            saw_today_boundary = True
        if src["expiry_date"] is None:
            saw_null_expiry = True
        if review["action"] == "quotation.reject" and src["expiry_date"] and src["expiry_date"] < SHOP_DATE:
            saw_past_expiry_reject = True
        if review["terms"]["total"] == "0.00":
            saw_zero_total = True

    require(seen_actions == set(TRANSITIONS), "Missing quotation actions")
    require(seen_locales == {"en", "ar"}, "Missing EN/AR flows")
    require(saw_today_boundary and saw_null_expiry and saw_past_expiry_reject and saw_zero_total,
            "Missing boundary examples")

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
        p["response"]["action"]: (p, r, c)
        for p, r, c in zip(fixtures["prepare"], fixtures["revise"], fixtures["confirm"], strict=True)
    }
    ms_start, ms_edit, ms_save = by_action["quotation.mark_sent"]

    def neg(fn, name):
        nonlocal semantic_negatives
        expect_rejected(fn, name)
        semantic_negatives += 1

    for action_name, (start_pair, _, _) in by_action.items():
        future = deepcopy(start_pair["response"]["terms"])
        future["source"]["issue_date"] = "2026-12-31"
        future["source"]["expiry_date"] = "2027-01-15"
        neg(lambda f=future, a=action_name: check_terms(a, f), f"future issue on {action_name}")

        expired = deepcopy(start_pair["response"]["terms"])
        expired["source"]["issue_date"] = "2026-12-10"
        expired["source"]["expiry_date"] = "2026-12-29"
        if action_name in EXPIRY_GUARDED_ACTIONS:
            neg(lambda e=expired, a=action_name: check_terms(a, e), f"past expiry on {action_name}")
        else:
            check_terms(action_name, expired)

    inverted_dates = deepcopy(by_action["quotation.reject"][0]["response"]["terms"])
    inverted_dates["source"]["issue_date"] = "2026-12-29"
    inverted_dates["source"]["expiry_date"] = "2026-12-20"
    neg(lambda: check_terms("quotation.reject", inverted_dates), "expiry precedes issue")

    # Transition & effect invariants.
    bad_transition = deepcopy(ms_start["response"]["terms"])
    bad_transition["before_status"] = "sent"
    neg(lambda: check_terms("quotation.mark_sent", bad_transition), "wrong before_status for mark_sent")

    bad_effect = deepcopy(ms_start["response"]["terms"])
    bad_effect["effect"] = "send"
    neg(lambda: check_terms("quotation.mark_sent", bad_effect), "wrong effect")

    # Revise target / approval / digest invariants.
    reused_rev = deepcopy(ms_edit)
    reused_rev["response"]["review_ref"] = ms_start["response"]["review_ref"]
    neg(lambda: check_review_pair(ms_start, reused_rev), "reused review_ref")

    reused_act = deepcopy(ms_edit)
    reused_act["response"]["action_ref"] = ms_start["response"]["action_ref"]
    neg(lambda: check_review_pair(ms_start, reused_act), "reused action_ref")

    stale_rev = deepcopy(ms_edit)
    stale_rev["request"]["revision"] = 2
    neg(lambda: check_review_pair(ms_start, stale_rev), "stale revise revision")

    changed_num = deepcopy(ms_edit)
    changed_num["request"]["form"]["quotation_number"] = "Qt-00999"
    changed_num["response"]["terms"]["form"]["quotation_number"] = "Qt-00999"
    changed_num["response"]["review_digest"] = digest({
        "action": changed_num["response"]["action"],
        "terms": changed_num["response"]["terms"],
    })
    neg(lambda: check_review_pair(ms_start, changed_num), "quotation_number changed on revise")

    changed_src = deepcopy(ms_edit)
    changed_src["response"]["terms"]["source"]["id"] = "01JSZX6QRP3T8X14AA00079999"
    changed_src["response"]["review_digest"] = digest({
        "action": changed_src["response"]["action"],
        "terms": changed_src["response"]["terms"],
    })
    neg(lambda: check_review_pair(ms_start, changed_src), "source.id changed on revise")

    bad_rev_digest = deepcopy(ms_edit)
    bad_rev_digest["response"]["review_digest"] = "sha256:" + "0" * 64
    neg(lambda: check_review_pair(ms_start, bad_rev_digest), "tampered review_digest")

    # Confirm receipt / record fidelity (case + leading zeros) / digest invariants.
    bad_payload = deepcopy(ms_save)
    bad_payload["request"]["payload_digest"] = "sha256:" + "0" * 64
    bad_payload["response"]["payload_digest"] = "sha256:" + "0" * 64
    neg(lambda: check_confirm_receipt(ms_edit["response"], bad_payload), "tampered payload_digest")

    case_folded = deepcopy(ms_save)
    case_folded["response"]["record"]["number"] = "qt-00105"
    neg(lambda: check_confirm_receipt(ms_edit["response"], case_folded), "case-folded record.number")

    dropped_zero = deepcopy(ms_save)
    dropped_zero["response"]["record"]["number"] = "Qt-105"
    neg(lambda: check_confirm_receipt(ms_edit["response"], dropped_zero), "dropped leading zero in record.number")

    wrong_id = deepcopy(ms_save)
    wrong_id["response"]["record"]["id"] = "01JSZX6QRP3T8X14AA00079999"
    neg(lambda: check_confirm_receipt(ms_edit["response"], wrong_id), "wrong record.id")

    # Identity overlap, status lookup, cancel race recovery.
    overlap = deepcopy(ms_save["request"])
    overlap["client_event_id"] = overlap["request_key"]
    neg(lambda: check_distinct_ids(overlap), "overlapping request_key and client_event_id")

    bad_lookup = deepcopy(next(p for p in fixtures["status"] if p["response"]["state"] == "known_absent"))
    bad_lookup["response"]["lookup_id"] = "c3d0e480-5a2f-4b18-8c20-00000000ffff"
    neg(lambda: check_status_pair(bad_lookup), "mismatched known_absent lookup_id")

    bad_cancel = deepcopy(fixtures["cancel"][1])
    bad_cancel["response"]["record"]["number"] = "Qt-00999"
    neg(lambda: check_cancel_pair(bad_cancel, results_by_review), "mismatched cancel race recovery")

    print(
        f"Assistant quotes {EXPECTED_MANIFEST}: {len(operations)} operations, "
        f"{checked} messages, {rejected} schema negative checks, "
        f"{semantic_negatives} semantic negative checks"
    )


if __name__ == "__main__":
    main()
