"""Offline payroll v1 wire, evidence and policy checks against synthetic scenarios."""
from datetime import date
from decimal import Decimal
from hashlib import sha256
import json
from pathlib import Path
from unicodedata import category

from assistant_stock_wire import (
    VERBS, build_validator, check_cancel_pair, check_distinct_ids, check_status_pair,
    expect_rejected, payload_digest,
)
from assistant_wire import digest, mutate, parse, require

EXPECTED_MANIFEST = "c9484d0c837aff65b686108d50b8ffd837b2d0d570eab9256b7e073ecd9a0d1c"
FILES = ("README.md", "examples.json", "invalid.json", "payroll.json")
ADVANCE, ENTRY, PAYMENT = ACTIONS = ("employee.advance", "salary.entry", "salary.payment")
PARENT = ("operation_ref", "review_ref", "revision")
EVENT = ("request_key", "client_event_id", "payload_digest")
TODAY = "2026-12-30"
DISPATCH = TODAY + "T09:01:55Z"
LOOKUP = TODAY + "T09:02:55Z"
NOW = TODAY + "T09:04:00Z"
STATES = {"saved", "cancelled", "in_progress", "known_absent", "unknown", "rejected"}
VIEW_SALARY = "payroll.salary.view"
MANAGE = "payroll.advance.manage"
CASH = "money.cash.view"
NEW = {ADVANCE: {MANAGE, CASH}, ENTRY: {VIEW_SALARY, "payroll.salary.post"},
       PAYMENT: {VIEW_SALARY, CASH, "payroll.salary.pay"}}


def match(left, right, fields):
    for key in fields:
        require(left[key] == right[key], f"Mismatch in {key}")


def authorized(action, grants, *, recovery=False, channel="web", private=True, enabled=False):
    if not private or channel not in ("web", "native") or "employees.view" not in grants:
        return False
    if recovery:
        if action == ADVANCE:
            return CASH in grants and bool({MANAGE, VIEW_SALARY} & grants)
        return VIEW_SALARY in grants and (action == ENTRY or CASH in grants)
    return enabled and "ai.assistant.use" in grants and NEW[action] <= grants


def check_policy():
    for action, extra in NEW.items():
        grants = extra | {"employees.view", "ai.assistant.use"}
        require(authorized(action, grants, enabled=True), "Minimal grant set denied")
        require(not authorized(action, grants), "Enabled by default")
        for grant in grants:
            require(not authorized(action, grants - {grant}, enabled=True), f"Missing {grant}")
        views = {ADVANCE: [{CASH, MANAGE}, {CASH, VIEW_SALARY}],
                 ENTRY: [{VIEW_SALARY}], PAYMENT: [{CASH, VIEW_SALARY}]}
        for view in views[action]:
            current = view | {"employees.view"}
            require(authorized(action, current, channel="native", recovery=True), "Stopped recovery")
            for grant in current:
                require(not authorized(action, current - {grant}, recovery=True), "Missing view")
        for recovery in (True, False):
            require(not authorized(action, grants, recovery=recovery, enabled=True, private=False)
                    and not authorized(action, grants, recovery=recovery, enabled=True, channel="messaging"),
                    "Untrusted access")


def clean(value):
    require(value and value == value.strip() and
            all(category(c) not in {"Cc", "Cf", "Zl", "Zp"} for c in value), "Unclean text")


def check_terms(action, terms):
    form, employee = terms["form"], terms["employee"]
    require(terms["date"] == TODAY and terms["currency"] == "ILS", "Wrong shop day or currency")
    require(employee["code"] == form["employee_code"], "Employee drift")
    clean(employee["code"])
    clean(employee["label"])
    account = terms["account"]
    if account:
        clean(account["label"])
        require(account["label"] == form["account"], "Account drift")
    if action == ENTRY:
        require(date.fromisoformat(form["period_start"]) <= date.fromisoformat(form["period_end"])
                <= date.fromisoformat(TODAY), "Invalid period")
        earned = Decimal(form["base_salary"]) + Decimal(form["bonus"]) - Decimal(form["deduction"])
        net = earned - Decimal(form["advance_amount"] or "0.00")
        require(0 < earned <= Decimal("999999999999.99") and net >= 0, "Salary out of range")
        require(earned == Decimal(terms["earned"]) and net == Decimal(terms["net"]), "Salary drift")
    source = terms["advance"] or terms["salary"]
    if source:
        clean(source["number"])
        key, amount = ("advance_number", "advance_amount") if action == ENTRY else ("salary_number", "amount")
        require(form[key] == source["number"], "Source number drift")
        balance = Decimal(source["outstanding"]) - Decimal(form[amount])
        require(balance >= 0 and balance == Decimal(source["remaining"]), "Allocation drift")


def identities(review):
    terms = review["terms"]
    entities = [review["company"], review["actor"], terms["employee"], terms["account"],
                terms["advance"], terms["salary"]]
    ids = [entity["id"] for entity in entities if entity]
    require(len(ids) == len(set(ids)), "Entity collision")
    return ids


def check_revision(first, latest):
    match(first, latest, ("operation_ref", "company", "actor", "action"))
    before, after = first["terms"], latest["terms"]
    match(before, after, ("employee", "account", "date", "currency"))
    for key in ("advance", "salary"):
        require(bool(before[key]) == bool(after[key]), "Changed source selection")
        if before[key]:
            match(before[key], after[key], ("id", "number", "outstanding"))
    require((first["revision"], latest["revision"]) == (1, 2), "Revision sequence")
    require(all(first[k] != latest[k] for k in ("review_ref", "action_ref")), "Reused approval")


def check_approval(review, command):
    match(review, command, (*PARENT, "review_digest", "action_ref"))
    require(payload_digest(command) == command["payload_digest"], "Payload digest drift")
    require(DISPATCH < review["expires_at"], "Expired approval")


def recovery_proof(review):
    return {
        "action_digest": digest({"action": review["action"], "review_digest": review["review_digest"]}),
        "target_digest": digest({"id": None, "number": None}),
        "entity_digests": [digest({"review_digest": review["review_digest"], "id": entity})
                           for entity in identities(review)],
    }


def check_proof(proof, result):
    require(proof["target_digest"] == digest({"id": None, "number": None}), "Unexpected known target")
    require(proof["action_digest"] == digest({"action": result["action"], "review_digest": result["review_digest"]}),
            "Changed recovery action")
    document = digest({"review_digest": result["review_digest"], "id": result["record"]["id"]})
    require(document not in proof["entity_digests"], "Document reuses entity identity")


def check_receipt(review, command, result, header, *, recovery=False):
    match(command, result, (*PARENT, *EVENT, "review_digest"))
    require(result["company_id"] == review["company"]["id"] and result["action"] == review["action"],
            "Wrong shop or action")
    require(DISPATCH <= result["saved_at"] <= NOW and result["saved_at"] < review["expires_at"],
            "Invalid save time")
    require(header == "posted" or (recovery and header == "reversed"), "Unverified lifecycle")
    clean(result["record"]["number"])
    check_proof(recovery_proof(review), result)


def check_flow(start, edit, save):
    first, latest = start["response"], edit["response"]
    match(first, edit["request"], PARENT)
    check_revision(first, latest)
    for pair in (start, edit):
        req, review = pair["request"], pair["response"]
        terms = review["terms"]
        require(req["action"] == review["action"] and req["form"] == terms["form"], "Proposal drift")
        require(digest({"action": review["action"], "terms": terms}) == review["review_digest"],
                "Review digest drift")
        identities(review)
        check_terms(review["action"], terms)
    check_approval(latest, save["request"])
    check_receipt(latest, save["request"], save["response"], "posted")


def check_recovery(examples, flows):
    results = {tuple(result[k] for k in PARENT): result for _, _, result in flows.values()}
    states = {op: set() for op in flows}
    cancels = {op: set() for op in flows}
    for pair in examples["status"]:
        req, resp = pair["request"], pair["response"]
        review, command, result = flows[req["operation_ref"]]
        match(command, req, EVENT)
        check_status_pair(pair)
        match(result, resp, ("company_id",))
        states[req["operation_ref"]].add(resp["state"])
        if resp["state"] == "saved":
            require(resp == result, "Changed receipt")
            check_receipt(review, command, resp, "reversed", recovery=True)
        else:
            require(LOOKUP <= resp["checked_at"] <= NOW, "Stale lookup")
            if resp["state"] == "known_absent":
                match(review, resp, (*PARENT, "review_digest", "expires_at"))
                require(NOW < resp["expires_at"], "Expired absence proof")
    for pair in examples["cancel"]:
        req = pair["request"]
        match(flows[req["operation_ref"]][0], req, PARENT)
        check_cancel_pair(pair, results)
        cancels[req["operation_ref"]].add(pair["response"]["state"])
    for op in flows:
        require(states[op] == STATES and cancels[op] == {"saved", "cancelled"}, "Recovery gaps")


def invalid_messages(body):
    for key in body:
        yield {k: v for k, v in body.items() if k != key}
    for key in ("protocol_version", "payroll_version"):
        for wrong in (True, 2, "1", None):
            yield body | {key: wrong}
    for key in ("record_version", "staff_version", "opening_version", "return_version", "notes"):
        yield body | {key: 1}
    for path in ("form", "terms", "record"):
        if path in body:
            yield mutate(body, path + ".phone", "private")
    if "terms" in body:
        yield mutate(body, "terms.employee.pay_rate", "100.00")
        yield mutate(body, "terms.currency", "USD")
        yield mutate(body, "terms.employee.label", "س" * 256)
    if "action" in body:
        yield body | {"action": "salary.reverse"}
        if "form" in body or "terms" in body:
            for other in set(ACTIONS) - {body["action"]}:
                yield body | {"action": other}
    if "record" in body:
        for wrong in (None, "", "X" * 121, "A\u2028B"):
            yield mutate(body, "record.number", wrong)


def main():
    root = Path(__file__).resolve().parents[1] / "contracts/assistant"
    folder = root / "payroll/v1"
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Manifest drift")
    require(manifest == "".join(f"{sha256((folder / f).read_bytes()).hexdigest()}  {f}\n"
                                 for f in FILES).encode(), "Payroll source mismatch")
    profile = parse((folder / "payroll.json").read_bytes())
    base = parse((root / "v1/openapi.json").read_bytes())
    raw = (folder / "examples.json").read_bytes()
    examples = parse(raw)
    invalid = parse((folder / "invalid.json").read_bytes())
    operations = profile["x-operations"]
    require(set(examples) == set(operations) == VERBS, "Incomplete exchanges")
    require(profile["$defs"]["Action"]["enum"] == list(ACTIONS), "Action drift")
    for verb, pairs in json.loads(raw).items():
        if verb in ("prepare", "revise"):
            for pair in pairs:
                require(list(pair["response"]["terms"]) ==
                        ["form", "employee", "currency", "date", "account", "advance", "salary", "earned", "net"],
                        "Wrong terms order")
    checked = rejected = semantic = 0
    schemas = {}
    for verb, pairs in examples.items():
        for side in ("request", "response"):
            schema = schemas[verb, side] = build_validator(profile, base, operations[verb][side])
            for pair in pairs:
                body = pair[side]
                schema.validate(body)
                check_distinct_ids(body)
                checked += 1
                for bad in invalid_messages(body):
                    require(not schema.is_valid(bad), f"Accepted invalid {verb} {side}")
                    rejected += 1

    def negative(fn, reason):
        nonlocal semantic
        expect_rejected(fn, reason)
        semantic += 1

    prepare = schemas["prepare", "request"]
    advance = examples["prepare"][0]["request"]
    entry = examples["prepare"][2]["request"]
    for field, values in {
        "employee_code": ("", "a" * 33, "a\u2029b", "a\u200bb", "a ", " a"),
        "account": ("", "a" * 121, "a\n", "a\u202eb", "a\ufeffb", "a\u0085b"),
        "amount": ("0.00", "-0.01", "+1.00", "1.0", "1.001", "1e2", "١.٠٠", 1, None, "1.00\n"),
        "period_start": ("0999-12-31", "1900-02-29", "2026-04-31", "٢٠٢٦-١٢-٠١"),
    }.items():
        for value in values:
            request = entry if field == "period_start" else advance
            require(not prepare.is_valid(mutate(request, "form." + field, value)), f"Accepted bad {field}")
            rejected += 1
    for amount in ("0.01", "999999999999.99"):
        prepare.validate(advance | {"form": {"employee_code": "م" * 32, "account": "a" * 120, "amount": amount}})
    for day in ("1000-01-01", "2000-02-29", "9999-12-31"):
        prepare.validate(mutate(entry, "form.period_start", day))

    check_policy()
    flows, seen, ids = {}, set(), []
    for caps, start, edit, save in zip(*(examples[k] for k in
                                         ("capabilities", "prepare", "revise", "confirm")), strict=True):
        check_flow(start, edit, save)
        first, review = start["response"], edit["response"]
        command, result = save["request"], save["response"]
        match(caps["response"], first, ("company", "actor"))
        require(caps["response"]["actions"] == list(ACTIONS), "Discovery drift")
        action, terms = review["action"], review["terms"]
        seen.add((action, review["company"]["label"], bool(terms["advance"])))
        flows[review["operation_ref"]] = review, command, result
        ids.extend([first["operation_ref"], first["review_ref"], review["review_ref"],
                    command["client_event_id"], *(p["request"]["request_key"] for p in (start, edit, save))])
        proof = recovery_proof(review)
        negative(lambda: check_proof(proof | {"target_digest": digest(result["record"])}, result),
                 "preassigned target")
        negative(lambda: check_proof(proof, result | {"action": "other"}), "changed action")
        negative(lambda: check_receipt(review, command, result | {"company_id": review["actor"]["id"]},
                                       "posted", recovery=True), "wrong recovery scope")
        for entity in identities(review):
            bad = mutate(result, "record.id", entity)
            negative(lambda: check_receipt(review, command, bad, "posted"), "entity reused")
        for header in ("reversed", None, "draft"):
            negative(lambda: check_receipt(review, command, result, header), "unverified save")
        for field in ("employee", "account", "salary", "advance"):
            if terms[field]:
                bad = mutate(review, f"terms.{field}.id", result["record"]["id"])
                negative(lambda: check_revision(first, bad), "changed target")
        changes = [("employee.code", "other"), ("date", "2026-12-29")]
        if terms["account"]:
            changes.append(("account.label", "other"))
        if action == ENTRY:
            changes.extend([("form.period_start", "2026-12-31"), ("form.period_end", "2026-12-31"),
                            ("form.base_salary", "999999999999.99"), ("form.deduction", "200.00"),
                            ("net", "0.01"), ("earned", "0.01")])
        for source, amount in (("advance", "advance_amount"), ("salary", "amount")):
            if terms[source]:
                changes.extend([(source + ".number", "other"), (source + ".remaining", "0.01"),
                                ("form." + amount, "150.26")])
                bad = mutate(review, f"terms.{source}.outstanding", "200.00")
                negative(lambda: check_revision(first, bad), "changed balance")
        for path, value in changes:
            negative(lambda: check_terms(action, mutate(terms, path, value)), path)
    require(seen == {(a, shop, offset) for a in ACTIONS for shop in ("Test shop", "دكان الاختبار")
                     for offset in ([False, True] if a == ENTRY else [False])}, "Bilingual coverage")
    ids.extend(p["request"]["lookup_id"] for p in examples["status"])
    ids.extend({p["request"]["request_key"] for p in examples["cancel"]})
    require(len(ids) == len(set(ids)), "UUID reused")
    check_recovery(examples, flows)
    for case in invalid:
        i, req = case["scenario"], case["request"]
        if case["reason"] == "stale_approval":
            schemas["confirm", "request"].validate(req)
            check_approval(examples["prepare"][i]["response"], req)
            negative(lambda: check_approval(examples["revise"][i]["response"], req), "superseded")
        else:
            require(not schemas["prepare", "request"].is_valid(req), case["reason"])
            rejected += 1
    print(f"Assistant payroll {EXPECTED_MANIFEST}: {len(operations)} operations, {len(flows)} flows, "
          f"{checked} messages, {rejected} schema negative checks, {semantic} semantic negative checks, "
          "grant checks passed")


if __name__ == "__main__":
    main()
