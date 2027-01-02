"""Validate the optional existing-drafts edit profile and its bilingual evidence."""
from copy import deepcopy
from decimal import ROUND_HALF_UP, localcontext
from hashlib import sha256
import importlib.util
import json
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker

from assistant_wire import digest, parse, require

TOOLS = Path(__file__).resolve().parent
spec = importlib.util.spec_from_file_location(
    "validate_assistant_records", TOOLS / "validate-assistant-records.py"
)
require(spec is not None and spec.loader is not None, "Missing records validator")
records_mod = importlib.util.module_from_spec(spec)
spec.loader.exec_module(records_mod)

REUSED_DEFS = ("InputLine", "Quotation", "Sale", "ReviewLine", "QuotationTerms", "SaleTerms")
EXPECTED_MANIFEST = "d9b4c173698267625f5667c196155ca12031814a2c536a1aeef25f3256ffe900"
ACTIONS = {"sale.edit", "quotation.edit"}
OPERATIONS = {"capabilities", "open", "prepare", "revise", "confirm", "status", "cancel"}
ID_KEYS = ("operation_ref", "review_ref", "lookup_id", "request_key", "client_event_id")


def check_edit(action, terms):
    before, after = terms["before"], terms["after"]
    with localcontext() as ctx:
        ctx.prec = 64
        ctx.rounding = ROUND_HALF_UP
        records_mod.amounts(before)
        records_mod.amounts(after)
    require(before["issue_date"] == after["issue_date"], "Issue date changed")
    require(before["currency"] == after["currency"] == "ILS", "Currency must stay ILS")
    require(before["customer"]["id"] == after["customer"]["id"], "Customer changed")
    if action == "sale.edit":
        require(
            before["form"]["document_locale"] == after["form"]["document_locale"],
            "Sale locale changed",
        )
        require(before["warehouse"] is not None and after["warehouse"] is not None, "Missing warehouse")
        require(terms["source"]["number"] is None, "Sale draft must be unnumbered")
    else:
        require(before["warehouse"] is None and after["warehouse"] is None, "Quotation warehouse present")
        require(isinstance(terms["source"]["number"], str), "Quotation number required")
    require(before != after, "No real changes")


def check_result_matches_source(result, source):
    require(
        result["record"] == {"id": source["id"], "number": source["number"]},
        "Result does not match source record",
    )


def distinct_ids(body):
    ids = [body[k] for k in ID_KEYS if k in body]
    src = body.get("source")
    if isinstance(src, str):
        ids.append(src)
    elif isinstance(src, dict) and "operation_ref" in src:
        ids.append(src["operation_ref"])
    form = body.get("form")
    if isinstance(form, dict) and isinstance(form.get("source"), str):
        ids.append(form["source"])
    terms = body.get("terms")
    if isinstance(terms, dict) and isinstance(terms.get("source"), dict):
        ids.append(terms["source"]["operation_ref"])
    # For revise/open/prepare responses, source.operation_ref is the prior committed op,
    # distinct from the new edit operation_ref and all other UUIDs in the same message.
    require(len(ids) == len(set(ids)), "Overlapping identities")


def expect_rejected(fn, label):
    try:
        fn()
    except ValueError:
        return
    raise ValueError(f"Accepted semantic violation: {label}")


def main():
    root = Path(__file__).resolve().parents[1] / "contracts/assistant"
    folder = root / "drafts/v1"
    require(folder.is_dir() and not folder.is_symlink(), "Invalid drafts directory")
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Drafts manifest mismatch")
    files = ["README.md", "drafts.json", "examples.json"]
    for name in files:
        require(not (folder / name).is_symlink(), f"Symlink not allowed: {name}")
    require(
        manifest
        == "".join(f"{sha256((folder / f).read_bytes()).hexdigest()}  {f}\n" for f in files).encode(),
        "Drafts source mismatch",
    )

    base = parse((root / "v1/openapi.json").read_bytes())
    profile = parse((folder / "drafts.json").read_bytes())
    fixtures = parse((folder / "examples.json").read_bytes())
    rec_defs = records_mod.records["$defs"]
    for name in REUSED_DEFS:
        require(profile["$defs"][name] == rec_defs[name], f"Drift from records/v1 $defs/{name}")

    operations = profile["x-operations"]
    require(set(fixtures) == set(operations) == OPERATIONS, "Incomplete exchange set")

    checked = rejected = 0
    for verb, messages in fixtures.items():
        require(len(messages) >= 2, f"Missing exchanges for {verb}")
        for side in ("request", "response"):
            schema = json.loads(
                json.dumps(
                    operations[verb][side]
                    | {"$defs": profile["$defs"], "components": base["components"]}
                ).replace("../../v1/openapi.json#", "#")
            )
            Draft202012Validator.check_schema(schema)
            validator = Draft202012Validator(schema, format_checker=FormatChecker())
            for pair in messages:
                body = pair[side]
                validator.validate(body)
                checked += 1
                distinct_ids(body)

                invalid = [
                    body | {"model": "suggest"},
                    body | {"record_version": 1},
                    body | {"update_version": 1},
                    body | {"draft_version": 2},
                    body | {"protocol_version": 2},
                    *[{k: v for k, v in body.items() if k != key} for key in body],
                ]
                if verb == "capabilities" and side == "response":
                    invalid += [
                        body | {"actions": ["sale.draft"]},
                        body | {"actions": ["quotation.convert"]},
                        body | {"actions": ["sale.edit", "sale.edit"]},
                    ]
                if verb == "open" and side == "request":
                    invalid += [
                        body | {"action": "sale.draft"},
                        body | {"action": "quotation.convert"},
                        body | {"source": "not-a-uuid"},
                    ]
                if verb == "open" and side == "response":
                    invalid += [
                        body | {"kind": "record_review"},
                        body | {"source": body["source"] | {"extra": "x"}},
                        body | {"source": body["source"] | {
                            "number": "INV-1" if body["action"] == "sale.edit" else None
                        }},
                    ]
                    if body["action"] == "quotation.edit":
                        invalid.append(body | {"source": body["source"] | {"number": ""}})
                if "form" in body:
                    invalid += [
                        body | {"action": "sale.draft"},
                        body | {"action": "quotation.convert"},
                        body | {"action": "customer.edit"},
                        body | {"form": body["form"] | {"post": True}},
                        body | {"form": body["form"] | {
                            "proposed": body["form"]["proposed"] | {"post": True}
                        }},
                        body | {"form": {k: v for k, v in body["form"].items() if k != "source"}},
                        body | {"form": {k: v for k, v in body["form"].items() if k != "proposed"}},
                    ]
                    swapped = deepcopy(body["form"]["proposed"])
                    if body["action"] == "sale.edit":
                        swapped.pop("warehouse")
                        swapped.pop("due_date")
                        swapped["expiry_date"] = None
                    else:
                        swapped.pop("expiry_date")
                        swapped["warehouse"] = None
                        swapped["due_date"] = None
                    invalid.append(body | {"form": body["form"] | {"proposed": swapped}})
                if verb in ("prepare", "revise") and side == "response":
                    invalid += [
                        body | {"terms": body["terms"] | {
                            "source": body["terms"]["source"] | {
                                "number": "INV-1" if body["action"] == "sale.edit" else None
                            }
                        }},
                        body | {"terms": {k: v for k, v in body["terms"].items() if k != "before"}},
                        body | {"terms": {k: v for k, v in body["terms"].items() if k != "after"}},
                        body | {"terms": body["terms"] | {"extra": True}},
                    ]
                if "record" in body:
                    invalid.append(
                        body | {"record": body["record"] | {
                            "number": "INV-1" if body["action"] == "sale.edit" else None
                        }}
                    )
                for bad in invalid:
                    require(not validator.is_valid(bad), f"Open {verb} {side}")
                    rejected += 1

    for item in fixtures["capabilities"]:
        require(set(item["response"]["actions"]) == ACTIONS, "Discovery drift")
    require({p["request"]["action"] for p in fixtures["open"]} == ACTIONS, "Missing open actions")
    require({p["request"]["action"] for p in fixtures["prepare"]} == ACTIONS, "Missing prepare actions")

    sale_locales = set()
    quote_locales = set()
    quote_locale_changed = False
    reviews = {}
    results_by_review = {}

    for opened, start, edit, save in zip(
        fixtures["open"], fixtures["prepare"], fixtures["revise"], fixtures["confirm"], strict=True
    ):
        open_req, open_res = opened["request"], opened["response"]
        first, review = start["response"], edit["response"]
        require(open_req["action"] == open_res["action"] == first["action"] == review["action"], "Action drift")
        require(open_req["source"] == open_res["source"]["operation_ref"], "Open source drift")
        require(open_res["company_id"] == first["company"]["id"] == review["company"]["id"], "Company drift")
        require(open_res["source"] == first["terms"]["source"] == review["terms"]["source"], "Source mismatch")
        require(open_res["terms"] == first["terms"]["before"] == review["terms"]["before"], "Before terms mismatch")
        require(start["request"]["form"]["source"] == edit["request"]["form"]["source"] == open_req["source"],
                "Form source drift")
        require(first["revision"] == 1 and review["revision"] == 2, "Revision drift")
        require(first["review_ref"] != review["review_ref"] and first["action_ref"] != review["action_ref"],
                "Reused approval")
        for key in ("operation_ref", "review_ref", "revision"):
            require(edit["request"][key] == first[key], "Stale edit")
        for key in ("operation_ref", "actor", "company", "action"):
            require(first[key] == review[key], "Identity drift")

        for entry in (start, edit):
            resp = entry["response"]
            terms = resp["terms"]
            require(terms["after"]["form"] == entry["request"]["form"]["proposed"], "Proposed form drift")
            require(resp["review_digest"] == digest({"action": resp["action"], "terms": terms}), "Review drift")
            check_edit(resp["action"], terms)
            reviews[resp["review_ref"]] = resp

        before_loc = first["terms"]["before"]["form"]["document_locale"]
        after_loc = review["terms"]["after"]["form"]["document_locale"]
        if review["action"] == "sale.edit":
            sale_locales.add(before_loc)
        else:
            quote_locales.add(before_loc)
            if before_loc != after_loc:
                quote_locale_changed = True

        event, result = save["request"], save["response"]
        require(digest({k: v for k, v in event.items() if k != "payload_digest"}) == event["payload_digest"],
                "Save digest drift")
        for key in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"):
            require(review[key] == event[key], "Parent drift")
        for key in ("operation_ref", "review_ref", "revision", "request_key",
                    "client_event_id", "payload_digest", "review_digest"):
            require(event[key] == result[key], "Receipt drift")
        require(result["action"] == review["action"], "Swapped receipt")
        require(result["company_id"] == review["company"]["id"], "Result company drift")
        check_result_matches_source(result, review["terms"]["source"])
        require(any(row["response"] == result for row in fixtures["status"]), "No recovery example")
        results_by_review[review["review_ref"]] = (review, result, event)

        # Negative semantic probes against check_edit and check_result_matches_source.
        base_terms = deepcopy(review["terms"])
        bad_date = deepcopy(base_terms)
        bad_date["after"]["issue_date"] = "2026-12-30"
        expect_rejected(lambda: check_edit(review["action"], bad_date), "changed issue_date")
        rejected += 1

        bad_currency = deepcopy(base_terms)
        bad_currency["after"]["currency"] = "USD"
        expect_rejected(lambda: check_edit(review["action"], bad_currency), "non-ILS currency")
        rejected += 1

        bad_customer = deepcopy(base_terms)
        bad_customer["after"]["customer"]["id"] = "01JSZX6QRP3T8X14AA99999999"
        expect_rejected(lambda: check_edit(review["action"], bad_customer), "changed customer id")
        rejected += 1

        noop = deepcopy(base_terms)
        noop["after"] = deepcopy(noop["before"])
        expect_rejected(lambda: check_edit(review["action"], noop), "no-op edit")
        rejected += 1

        bad_total = deepcopy(base_terms)
        bad_total["after"]["total"] = "999.99"
        expect_rejected(lambda: check_edit(review["action"], bad_total), "arithmetic drift")
        rejected += 1

        if review["action"] == "sale.edit":
            bad_locale = deepcopy(base_terms)
            bad_locale["after"]["form"]["document_locale"] = "ar" if before_loc == "en" else "en"
            expect_rejected(lambda: check_edit("sale.edit", bad_locale), "sale locale change")
            rejected += 1

        bad_id = deepcopy(result)
        bad_id["record"]["id"] = "01JSZX6QRP3T8X14AA99999999"
        expect_rejected(lambda: check_result_matches_source(bad_id, review["terms"]["source"]), "wrong record id")
        rejected += 1

        bad_num = deepcopy(result)
        bad_num["record"]["number"] = "QT-WRONG" if review["action"] == "quotation.edit" else "INV-1"
        expect_rejected(lambda: check_result_matches_source(bad_num, review["terms"]["source"]), "wrong record number")
        rejected += 1

    # Verify status states and exact proven-absence recovery binding.
    seen_states = set()
    seen_absent = 0
    for row in fixtures["status"]:
        req, resp = row["request"], row["response"]
        for key in ("request_key", "operation_ref", "client_event_id", "payload_digest"):
            require(resp[key] == req[key], "Status lookup drift")
        if resp["kind"] == "record_status":
            seen_states.add(resp["state"])
            if resp["state"] == "known_absent":
                rev = reviews[resp["review_ref"]]
                require(resp["lookup_id"] == req["lookup_id"], "Absent lookup drift")
                for key in ("operation_ref", "review_ref", "revision", "review_digest", "expires_at"):
                    require(resp[key] == rev[key], "Absent review drift")
                require(resp["company_id"] == rev["company"]["id"], "Absent company drift")
                seen_absent += 1
    require(seen_states == {"in_progress", "unknown", "rejected", "cancelled", "known_absent"},
            "Missing status state")
    require(seen_absent >= 2, "Missing bilingual known_absent examples")

    # Verify cancel returns cancelled or exact race-winner result.
    seen_cancelled = seen_race = 0
    for row in fixtures["cancel"]:
        req, resp = row["request"], row["response"]
        rev = reviews[req["review_ref"]]
        for key in ("operation_ref", "review_ref", "revision"):
            require(req[key] == resp[key] == rev[key], "Cancel binding drift")
        if resp["kind"] == "record_status":
            require(resp["state"] == "cancelled", "Unexpected cancel state")
            seen_cancelled += 1
        else:
            _, saved, _ = results_by_review[req["review_ref"]]
            require(resp == saved, "Cancel race mismatch")
            seen_race += 1
    require(seen_cancelled >= 4 and seen_race >= 2, "Incomplete cancel coverage")

    require(sale_locales == {"en", "ar"} and quote_locales == {"en", "ar"}, "Missing language coverage")
    require(quote_locale_changed, "Missing quotation locale-change example")

    print(
        f"Assistant drafts {EXPECTED_MANIFEST}: {len(operations)} operations, "
        f"{checked} messages, {rejected} negative checks"
    )


if __name__ == "__main__":
    main()
