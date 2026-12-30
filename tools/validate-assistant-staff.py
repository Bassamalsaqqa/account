"""Offline checks for the optional reviewed employee identity profile."""
from hashlib import sha256
import json
from pathlib import Path
from unicodedata import category

from assistant_wire import digest, mutate, parse, require
from assistant_stock_wire import (
    VERBS, build_validator, check_cancel_pair, check_distinct_ids, check_status_pair,
    expect_rejected, payload_digest,
)

EXPECTED_MANIFEST = "6aa6e49bacb60a2e503b2915cc0146bc63f4281d124ab204563fa8d1e4ae550a"
FILES = ("README.md", "examples.json", "invalid.json", "staff.json")
ACTIONS = {"employee.create", "employee.edit"}
PARENT = ("operation_ref", "review_ref", "revision")
EVENT = ("request_key", "client_event_id", "payload_digest")


def match(left, right, fields):
    for key in fields:
        require(left[key] == right[key], f"Mismatch in {key}")


def target(record_id, code):
    return digest({"id": record_id, "number": code})


def check_terms(action, terms):
    form, before = terms["form"], terms["before"]
    require(form["code"] == terms["code"], "Code drift")
    for fields in (before or {}, terms["after"], {"code": terms["code"]}):
        for value in fields.values():
            require(value is None or all(category(c) not in {"Cc", "Cf", "Zl", "Zp"} for c in value),
                    "Control or separator in employee identity")
    if action == "employee.create":
        require(before is None, "Unexpected creation snapshot")
        expected = {k: v for k, v in form.items() if k != "code"}
    else:
        changes = form["changes"]
        require(changes and all(before[k] != v for k, v in changes.items()), "No-op change")
        expected = {k: v for k, v in before.items() if k != "id"} | changes
    require(expected == terms["after"], "Unexpected employee changes")
    return target(before and before["id"], terms["code"])


def check_approval(review, command):
    require(payload_digest(command) == command["payload_digest"], "Payload digest drift")
    match(review, command, (*PARENT, "review_digest", "action_ref"))


def check_flow(start, edit, save):
    first, latest = start["response"], edit["response"]
    match(first, edit["request"], PARENT)
    match(first, latest, ("operation_ref", "company", "actor", "action"))
    match(first["terms"], latest["terms"], ("before", "code"))
    require((first["revision"], latest["revision"]) == (1, 2), "Revision drift")
    require(all(first[k] != latest[k] for k in ("review_ref", "action_ref")), "Approval reused")
    for pair in (start, edit):
        req, review = pair["request"], pair["response"]
        terms = review["terms"]
        require(req["action"] == review["action"] and req["form"] == terms["form"], "Proposal drift")
        require(digest({"action": review["action"], "terms": terms}) == review["review_digest"],
                "Review digest drift")
        intended = check_terms(review["action"], terms)

    command, result = save["request"], save["response"]
    check_approval(latest, command)
    match(command, result, (*PARENT, *EVENT, "review_digest"))
    require(result["company_id"] == latest["company"]["id"] and
            result["action"] == latest["action"], "Wrong receipt")
    record = result["record"]
    actual = target(record["id"] if terms["before"] else None, record["number"])
    require(actual == intended, "Wrong employee target")


def invalid_messages(body):
    yield body | {"directory_version": 1}
    for v in (True, "1", 2):
        yield body | {"staff_version": v}
    for key in body:
        yield {k: v for k, v in body.items() if k != key}
    if "form" in body:
        form = body["form"]
        for key in form:
            yield body | {"form": {k: v for k, v in form.items() if k != key}}
        yield body | {"action": "unit.create"}
        editing = "changes" in form
        if editing:
            yield mutate(body, "form.changes", {})
            yield mutate(body, "form.changes.code", "001")
        prefix = "form.changes." if editing else "form."
        for key in ("salary", "currency", "notes", "active", "id"):
            yield mutate(body, prefix + key, "1")
        for key, limit in (("code", 32), ("name", 255), ("phone", 64), ("job_title", 255)):
            path = "form.code" if key == "code" else prefix + key
            for value in ("", 1, " أ", "A ", "أ" * (limit + 1), "A\n", "A\x80B",
                          "A\u200bB", "A\u00adB", "A\u2060B", "A\U000e0001B", "A\u061cB", "A\u200fB", "A\u202eB", "A\u2066B"):
                yield mutate(body, path, value)
            if key in ("code", "name"):
                yield mutate(body, path, None)
        for date in ("0000-01-01", "0001-01-01", "0999-12-31", "1900-02-29", "2026-04-31", "2025-2-01", "2024-02-29\n"):
            yield mutate(body, prefix + "hire_date", date)
    if "terms" in body:
        yield mutate(body, "terms.after.name", "A\u200bB")
        yield mutate(body, "terms.code", "0\u00ad1")
        for key in ("form", "before", "after"):
            if body["terms"][key]:
                yield mutate(body, f"terms.{key}.salary", "1")
    if "record" in body:
        yield mutate(body, "record.notes", "extra")
        yield mutate(body, "record.number", "0\u20601")


def main():
    root = Path(__file__).resolve().parents[1] / "contracts/assistant"
    folder = root / "staff/v1"
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Staff manifest mismatch")
    require(manifest == "".join(f"{sha256((folder / f).read_bytes()).hexdigest()}  {f}\n"
                                 for f in FILES).encode(), "Staff source mismatch")
    profile = parse((folder / "staff.json").read_bytes())
    base = parse((root / "v1/openapi.json").read_bytes())
    raw = (folder / "examples.json").read_bytes()
    examples = parse(raw)
    invalid = parse((folder / "invalid.json").read_bytes())
    operations = profile["x-operations"]
    require(set(operations) == set(examples) == VERBS, "Missing operation")
    for verb, pairs in json.loads(raw).items():
        if verb in ("prepare", "revise"):
            for pair in pairs:
                require(list(pair["response"]["terms"]) == ["form", "code", "before", "after"],
                        "Wrong terms order")

    checked = rejected = semantic = 0
    requests = {}
    for verb, pairs in examples.items():
        for side in ("request", "response"):
            schema = build_validator(profile, base, operations[verb][side])
            if side == "request":
                requests[verb] = schema
            for pair in pairs:
                body = pair[side]
                schema.validate(body)
                check_distinct_ids(body)
                checked += 1
                for bad in invalid_messages(body):
                    require(not schema.is_valid(bad), f"Accepted invalid {verb} {side}")
                    rejected += 1

    create = examples["prepare"][0]["request"]
    for day in ("1000-01-01", "2000-02-29", "2026-04-30", "9999-12-31"):
        requests["prepare"].validate(create | {"form": {
            "code": "0" * 32, "name": "أ" * 255, "phone": "0" * 64,
            "job_title": "A" * 255, "hire_date": day,
        }})
        checked += 1
    for pair in examples["capabilities"]:
        require(set(pair["response"]["actions"]) == ACTIONS, "Discovery drift")
    results, seen = {}, set()
    for start, edit, save in zip(examples["prepare"], examples["revise"], examples["confirm"], strict=True):
        check_flow(start, edit, save)
        review, result = edit["response"], save["response"]
        seen.add((review["action"], review["company"]["label"]))
        results[tuple(result[k] for k in PARENT)] = result
        require(any(p["response"] == result for p in examples["status"]), "Missing recovery")
        bad = mutate(save, "response.record.number", result["record"]["number"].lstrip("0"))
        expect_rejected(lambda: check_flow(start, edit, bad), "lost leading zero")
        semantic += 1
        invisible = mutate(review["terms"], "form.code", "0\u200b1")
        invisible["code"] = invisible["form"]["code"]
        expect_rejected(lambda: check_terms(review["action"], invisible), "invisible code")
        semantic += 1
        if review["action"] == "employee.edit":
            terms = review["terms"]
            changes = terms["form"]["changes"]
            require(None in changes.values(), "Missing explicit clear")
            bad = mutate(terms, "form.changes.name", terms["before"]["name"])
            bad["after"]["name"] = terms["before"]["name"]
            expect_rejected(lambda: check_terms(review["action"], bad), "partial no-op")
            semantic += 1
    require(seen == {(a, shop) for a in ACTIONS for shop in ("Test shop", "دكان الاختبار")},
            "Missing bilingual examples")
    attempts = {p["request"]["operation_ref"]: p["request"] for p in examples["confirm"]}
    for pair in examples["status"]:
        req = pair["request"]
        match(attempts[req["operation_ref"]], req, EVENT)
        check_status_pair(pair)
        resp = pair["response"]
        if resp["state"] == "saved":
            require(resp == results[tuple(resp[k] for k in PARENT)], "Wrong recovered result")
    require({p["response"]["state"] for p in examples["status"]} ==
            {"saved", "cancelled", "in_progress", "known_absent", "unknown", "rejected"}, "Status gaps")
    for pair in examples["cancel"]:
        check_cancel_pair(pair, results)
    require({p["response"]["state"] for p in examples["cancel"]} == {"saved", "cancelled"},
            "Missing cancellation race")
    for case in invalid:
        i, request = case["scenario"], case["request"]
        if case["reason"] == "stale_approval":
            requests["confirm"].validate(request)
            check_approval(examples["prepare"][i]["response"], request)
            expect_rejected(lambda: check_approval(examples["revise"][i]["response"], request),
                            "superseded approval")
            semantic += 1
        else:
            require(not requests["prepare"].is_valid(request), "Accepted forbidden form")
            rejected += 1
    print(f"Assistant staff {EXPECTED_MANIFEST}: {len(operations)} operations, {checked} messages, "
          f"{rejected} schema negative checks, {semantic} semantic negative checks")


if __name__ == "__main__":
    main()
