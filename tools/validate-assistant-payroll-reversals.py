"""Offline payroll reversal v1 wire, evidence and policy checks against synthetic scenarios."""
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

EXPECTED_MANIFEST = "669d385ea5d59c73570c327d779b085c11b4efa3e3c37939e196a0983ff0aa05"
FILES = ("README.md", "examples.json", "payroll_reversals.json")
ADVANCE, ENTRY, PAYMENT = ACTIONS = ("employee.advance.reverse", "salary.entry.reverse", "salary.payment.reverse")
PARENT = ("operation_ref", "review_ref", "revision")
EVENT = ("request_key", "client_event_id", "payload_digest")
TODAY = "2026-12-31"
DISPATCH = TODAY + "T09:01:55Z"
LOOKUP = TODAY + "T09:02:55Z"
NOW = TODAY + "T09:04:00Z"
STATES = {"saved", "cancelled", "in_progress", "known_absent", "unknown", "rejected"}
VIEW_SALARY = "payroll.salary.view"
MANAGE = "payroll.advance.manage"
CASH = "money.cash.view"
NEW = {ADVANCE: {MANAGE, CASH}, ENTRY: {VIEW_SALARY, "payroll.salary.reverse"},
       PAYMENT: {VIEW_SALARY, CASH, "payroll.salary.reverse"}}


def match(left, right, fields):
    for key in fields:
        require(left[key] == right[key], f"Mismatch in {key}")


GATES = dict(platform=True, policy=True, budget=True, workflows=True, records=True, payroll=True,
             payroll_reversals_enabled=True, ils=True)


def authorized(action, grants, *, recovery=False, channel="web", private=True, gates=None):
    if not private or channel not in ("web", "native") or "employees.view" not in grants:
        return False
    if recovery:
        if action == ADVANCE:
            return CASH in grants and bool({MANAGE, VIEW_SALARY} & grants)
        return VIEW_SALARY in grants and (action == ENTRY or CASH in grants)
    return (all((gates or {}).get(k) is True for k in GATES) and "ai.assistant.use" in grants and NEW[action] <= grants)


def check_policy():
    for action, extra in NEW.items():
        grants = extra | {"employees.view", "ai.assistant.use"}
        require(authorized(action, grants, gates=GATES), "Minimal grant set denied")
        require(not authorized(action, grants), "Enabled by default")
        for key in GATES:
            for off in (False, 1, "true", None):
                require(not authorized(action, grants, gates=GATES | {key: off}), f"Invalid gate {key}")
        for grant in grants:
            require(not authorized(action, grants - {grant}, gates=GATES), f"Missing {grant}")
        views = {ADVANCE: [{CASH, MANAGE}, {CASH, VIEW_SALARY}],
                 ENTRY: [{VIEW_SALARY}], PAYMENT: [{CASH, VIEW_SALARY}]}
        for view in views[action]:
            current = view | {"employees.view"}
            require(authorized(action, current, channel="native", recovery=True), "Stopped recovery")
            for grant in current:
                require(not authorized(action, current - {grant}, recovery=True), "Missing view")
        for recovery in (True, False):
            require(not authorized(action, grants, recovery=recovery, gates=GATES, private=False)
                    and not authorized(action, grants, recovery=recovery, gates=GATES, channel="messaging"),
                    "Untrusted access")


def clean(value):
    require(value and value == value.strip() and
            all(category(c) not in {"Cs", "Cc", "Cf", "Zl", "Zp"} for c in value), "Unclean text")


def check_economics(action, terms):
    source, period, allocation = terms["source"], terms["period"], terms["allocation"]
    require(terms["date"] == TODAY and terms["currency"] == "ILS", "Wrong shop date or currency")
    require(terms["form"]["number"] == source["number"], "Number drift")
    require(date.fromisoformat(source["date"]) <= date.fromisoformat(TODAY), "Future original")
    amount = Decimal(terms["amount"])
    if action == ENTRY:
        require(date.fromisoformat(period["start"]) <= date.fromisoformat(period["end"])
                <= date.fromisoformat(source["date"]), "Invalid salary period")
        offset = Decimal(allocation["amount"]) if allocation else Decimal("0.00")
        require(amount + offset == Decimal(period["earned"]), "Salary release drift")
    elif action == PAYMENT:
        require(allocation["amount"] == terms["amount"], "Payment release drift")


def check_source(review, original, receipt):
    terms, sealed = review["terms"], original["terms"]
    match(review, original, ("actor", "company"))
    require(review["action"] == original["action"] + ".reverse", "Wrong payroll type")
    require(terms["source"] == receipt["record"] | {"date": sealed["date"]}, "Wrong source")
    match(terms, sealed, ("employee", "account", "currency"))
    form = sealed["form"]
    require(terms["amount"] == (sealed["net"] or form["amount"]), "Changed original amount")
    dependency = sealed["advance"] or sealed["salary"]
    allocation = terms["allocation"]
    require(bool(dependency) == bool(allocation), "Changed dependency")
    if dependency:
        match(dependency, allocation, ("id", "number"))
        require(Decimal(dependency["outstanding"]) - Decimal(dependency["remaining"])
                == Decimal(allocation["amount"]), "Wrong allocation release")
    if sealed["earned"]:
        require(terms["period"] == {"start": form["period_start"], "end": form["period_end"],
                                    "earned": sealed["earned"]}, "Changed salary period")


def identities(review):
    terms = review["terms"]
    entities = [review["company"], review["actor"], terms["employee"], terms["account"],
                terms["source"], terms["allocation"]]
    ids = [entity["id"] for entity in entities if entity]
    require(len(ids) == len(set(ids)), "Entity collision")
    return ids


def check_revision(first, latest):
    match(first, latest, ("operation_ref", "company", "actor", "action"))
    reason = latest["terms"]["form"]["reason"]
    require(mutate(first["terms"], "form.reason", reason) == latest["terms"], "Changed target")
    require((first["revision"], latest["revision"]) == (1, 2), "Revision sequence")
    require(all(first[k] != latest[k] for k in ("review_ref", "action_ref")), "Reused approval")


def check_approval(review, command):
    match(review, command, (*PARENT, "review_digest", "action_ref"))
    require(payload_digest(command) == command["payload_digest"], "Payload digest drift")
    require(DISPATCH < review["expires_at"], "Expired approval")


def confirm_decision(review, command, *, prior=None, committed=False, **facts):
    # Caller has already checked current authorization and workspace binding.
    if prior is not None:
        require(command == prior, "Conflict with previously consumed approval")
        return "receipt" if committed else "pending"
    check_approval(review, command)
    require(all(facts.get(key) is True for key in (
        "named_confirmation", "current_parent", "sealed_source", "same_workspace", "posted",
        "unreversed", "no_active_dependents", "release_chronology", "unchanged_dependencies",
    )), "Approval or source unavailable")
    return "apply_once"


def recovery_decision(state):
    if state in ("saved", "cancelled"):
        return "resolved"
    if state == "known_absent":
        return "cancel_parent"
    return "lookup"


def recovery_proof(review):
    return {
        "action_digest": digest({"action": review["action"], "review_digest": review["review_digest"]}),
        "target_digest": digest({"id": None, "number": review["terms"]["source"]["number"]}),
        "entity_digests": [digest({"review_digest": review["review_digest"], "id": entity})
                           for entity in identities(review)],
    }


def check_proof(proof, result):
    require(proof["target_digest"] == digest({"id": None, "number": result["record"]["number"]}), "Changed original number")
    require(proof["action_digest"] == digest({"action": result["action"], "review_digest": result["review_digest"]}),
            "Changed recovery action")
    document = digest({"review_digest": result["review_digest"], "id": result["record"]["id"]})
    require(document not in proof["entity_digests"], "Document reuses entity identity")


def check_receipt(review, command, result, header):
    match(command, result, (*PARENT, *EVENT, "review_digest"))
    require(result["company_id"] == review["company"]["id"] and result["action"] == review["action"],
            "Wrong shop or action")
    require(DISPATCH <= result["saved_at"] <= NOW and result["saved_at"] < review["expires_at"],
            "Invalid save time")
    require(header == "posted", "Unverified lifecycle")
    clean(result["record"]["number"])
    check_proof(recovery_proof(review), result)


def check_flow(start, edit, save, original, receipt):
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
        check_source(review, original, receipt)
        check_economics(review["action"], terms)
        for value in (*terms["form"].values(), terms["employee"]["label"], terms["employee"]["code"]):
            clean(value)
        if terms["account"]:
            clean(terms["account"]["label"])
        if terms["allocation"]:
            clean(terms["allocation"]["number"])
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
            check_receipt(review, command, resp, "posted")
        else:
            require(LOOKUP <= resp["checked_at"] <= NOW, "Stale lookup")
            if resp["state"] == "known_absent":
                match(review, resp, (*PARENT, "review_digest", "expires_at"))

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
    for key in ("protocol_version", "payroll_reversal_version"):
        for wrong in (True, 2, "1", None):
            yield body | {key: wrong}
    for key in ("payroll_version", "record_version", "staff_version", "opening_version", "return_version", "notes"):
        yield body | {key: 1}
    if "actions" in body:
        yield body | {"actions": [ADVANCE, ADVANCE]}
        yield body | {"actions": ["salary.entry"]}
    for path in ("form", "terms", "record"):
        if path in body:
            yield mutate(body, path + ".phone", "private")
    if "terms" in body:
        for key, value in body["terms"].items():
            if isinstance(value, dict):
                yield mutate(body, "terms." + key + ".private", "extra")
                yield mutate(body, "terms." + key, {k: v for k, v in value.items() if k != next(iter(value))})
        yield mutate(body, "terms.employee.pay_rate", "100.00")
        yield mutate(body, "terms.currency", "USD")
        yield mutate(body, "terms.employee.label", "س" * 256)
    if "action" in body:
        yield body | {"action": "salary.reverse"}
        if "terms" in body:
            for other in set(ACTIONS) - {body["action"]}:
                yield body | {"action": other}
    if "record" in body:
        for wrong in (None, "", "X" * 121, "A\u2028B"):
            yield mutate(body, "record.number", wrong)


def main():
    root = Path(__file__).resolve().parents[1] / "contracts/assistant"
    folder = root / "payroll_reversals/v1"
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Manifest drift")
    require(manifest == "".join(f"{sha256((folder / f).read_bytes()).hexdigest()}  {f}\n"
                                 for f in FILES).encode(), "Reversal source mismatch")
    profile = parse((folder / "payroll_reversals.json").read_bytes())
    base = parse((root / "v1/openapi.json").read_bytes())
    raw = (folder / "examples.json").read_bytes()
    examples = parse(raw)
    source = (root / "payroll/v1/examples.json").read_bytes()
    require(sha256(source).hexdigest() == "0d2aac720ce455d868c08b6c951abdd61e7229d750bae2bbb0ad8b4ed05ebb0c",
            "Payroll source scenarios changed")
    originals = parse(source)
    operations = profile["x-operations"]
    require(set(examples) == set(operations) == VERBS, "Incomplete exchanges")
    require(profile["$defs"]["Action"]["enum"] == list(ACTIONS), "Action drift")
    for verb, pairs in json.loads(raw).items():
        if verb in ("prepare", "revise"):
            for pair in pairs:
                require(list(pair["response"]["terms"]) ==
                        ["form", "date", "currency", "source", "employee", "account", "amount", "period", "allocation"],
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

    for raw_bad in (b'{"number":"a","number":"b"}', b'{"reason":"\\ud800"}', b'{"revision":1.0}'):
        negative(lambda: parse(raw_bad), "invalid JSON wire value")

    prepare = schemas["prepare", "request"]
    request = examples["prepare"][0]["request"]
    for field, limit in (("number", 120), ("reason", 200)):
        prepare.validate(mutate(request, "form." + field, "𐐀" * limit))
        for value in ("", " ", " a", "a\u00a0", "\ufeffa", "a\n", "a\0b", "a\u0085b", "a\u200bb",
                      "a\u202eb", "a\u2028b", "a\u2029b", "a\U000e0020b", "س" * (limit + 1), True, 1, None):
            require(not prepare.is_valid(mutate(request, "form." + field, value)), f"Accepted bad {field}")
            rejected += 1

    check_policy()
    flows, seen, ids = {}, set(), []
    for i, (caps, start, edit, save) in enumerate(zip(*(examples[k] for k in
            ("capabilities", "prepare", "revise", "confirm")), strict=True)):
        original = originals["revise"][i]["response"]
        receipt = originals["confirm"][i]["response"]
        check_flow(start, edit, save, original, receipt)
        first, review = start["response"], edit["response"]
        command, result = save["request"], save["response"]
        match(caps["response"], first, ("company", "actor"))
        require(caps["response"]["actions"] == list(ACTIONS), "Discovery drift")
        action, terms = review["action"], review["terms"]
        seen.add((action, review["company"]["label"], bool(terms["allocation"])))
        flows[review["operation_ref"]] = review, command, result
        ids.extend([first["operation_ref"], first["review_ref"], review["review_ref"],
                    command["client_event_id"], *(p["request"]["request_key"] for p in (start, edit, save))])
        require(receipt["saved_at"] < DISPATCH, "Reversal before payroll save")

        schema = schemas["revise", "response"]
        paths = ["amount"]
        if terms["allocation"]:
            paths.append("allocation.amount")
        if terms["period"]:
            paths.append("period.earned")
        for path in paths:
            for value in ("0.01", "999999999999.99"):
                schema.validate(mutate(review, "terms." + path, value))
            for value in ("-0.01", "+1.00", "1.0", "1.001", "1e2", "١.٠٠", 1, True, None,
                          "1.00\n", "01.00", "1000000000000.00", "0.00"):
                if value == "0.00" and path == "amount" and action == ENTRY and terms["allocation"]:
                    continue
                require(not schema.is_valid(mutate(review, "terms." + path, value)), f"Bad money {path}")
                rejected += 1
        for day in ("0999-12-31", "1900-02-29", "2026-04-31", "٢٠٢٦-١٢-٠١"):
            require(not schema.is_valid(mutate(review, "terms.source.date", day)), "Invalid date")
            rejected += 1

        changes = [("date", "2026-12-30"), ("source.date", "2027-01-01"), ("form.number", "other")]
        if action == ENTRY:
            changes.extend([("period.start", TODAY), ("period.end", TODAY), ("period.earned", "0.01")])
        if terms["allocation"]:
            changes.append(("allocation.amount", "0.01"))
        for path, value in changes:
            negative(lambda: check_economics(action, mutate(terms, path, value)), path)
        drift = ["source.id", "source.number", "employee.code", "employee.label", "amount"]
        if terms["account"]:
            drift.append("account.label")
        if terms["allocation"]:
            drift.extend(["allocation.number", "allocation.id"])
        for path in drift:
            bad = mutate(review, "terms." + path, "0.01")
            negative(lambda: check_revision(first, bad), path)
            negative(lambda: check_source(bad, original, receipt), path)
        for key in ("actor", "company", "action"):
            bad = review | {key: "other"}
            negative(lambda: check_source(bad, original, receipt), key)
        for entity in identities(review):
            bad = mutate(result, "record.id", entity)
            negative(lambda: check_receipt(review, command, bad, "posted"), "inverse identity collision")
        negative(lambda: identities(mutate(review, "terms.source.id", review["actor"]["id"])), "actor collision")
        for header in ("reversed", None, "draft"):
            negative(lambda: check_receipt(review, command, result, header), "unverified save")
        for path, value in (("record.number", "other"), ("company_id", review["actor"]["id"]),
                            ("saved_at", "2026-12-31T09:01:00Z"), ("saved_at", review["expires_at"]),
                            ("payload_digest", review["review_digest"]), ("action", original["action"])):
            negative(lambda: check_receipt(review, command, mutate(result, path, value), "posted"), path)

        stale = command | {k: first[k] for k in (*PARENT, "review_digest", "action_ref")}
        stale["payload_digest"] = payload_digest(stale)
        schemas["confirm", "request"].validate(stale)
        check_approval(first, stale)
        negative(lambda: check_approval(review, stale), "superseded approval")
        negative(lambda: check_approval(review | {"expires_at": DISPATCH}, command), "expired approval")
        negative(lambda: check_approval(review, command | {"payload_digest": first["review_digest"]}), "digest")
        negative(lambda: check_distinct_ids(command | {"client_event_id": command["request_key"]}), "event reuse")
        facts = dict(named_confirmation=True, current_parent=True, sealed_source=True, same_workspace=True,
                     posted=True, unreversed=True, no_active_dependents=True, release_chronology=True,
                     unchanged_dependencies=True)
        require(confirm_decision(review, command, **facts) == "apply_once", "Confirmation blocked")
        for key in facts:
            negative(lambda: confirm_decision(review, command, **(facts | {key: False})), key)
        for committed, expected in ((False, "pending"), (True, "receipt")):
            require(confirm_decision(review, command.copy(), prior=command, committed=committed) == expected,
                    "Duplicate dispatch")
            negative(lambda: confirm_decision(review, stale, prior=command, committed=committed), "changed replay")
        for key in ("request_key", "client_event_id"):
            changed = command | {key: first["review_ref"]}
            changed["payload_digest"] = payload_digest(changed)
            check_approval(review, changed)
            negative(lambda: confirm_decision(review, changed, prior=command), "reused key")
            negative(lambda: check_receipt(review, changed, result, "posted"), "changed replay evidence")

    require(seen == {(a, shop, release) for a in ACTIONS for shop in ("Test shop", "دكان الاختبار")
                     for release in ([False, True] if a == ENTRY else [a == PAYMENT])}, "Bilingual coverage")
    ids.extend(p["request"]["lookup_id"] for p in examples["status"])
    ids.extend({p["request"]["request_key"] for p in examples["cancel"]})
    require(len(ids) == len(set(ids)) and all(key.encode() not in source for key in ids), "UUID reused")
    check_recovery(examples, flows)
    require({state for state in STATES if recovery_decision(state) == "lookup"}
            == {"unknown", "rejected", "in_progress"}, "Lost uncertain outcome")
    require(recovery_decision("unverified") == "lookup"
            and recovery_decision("known_absent") == "cancel_parent"
            and all(recovery_decision(s) == "resolved" for s in ("saved", "cancelled")), "Unsafe recovery")
    for i, pair in enumerate(examples["status"]):
        state = pair["response"]["state"]
        paths = ["payload_digest", "company_id"]
        if state == "known_absent":
            paths.extend(["lookup_id", "expires_at", "review_digest", "review_ref", "revision"])
        if state != "saved":
            paths.append("checked_at")
        for path in paths:
            bad = mutate(pair, "response." + path, DISPATCH)
            statuses = examples["status"].copy()
            statuses[i] = bad
            negative(lambda: check_recovery(examples | {"status": statuses}, flows), path)
    results = {tuple(r[k] for k in PARENT): r for _, _, r in flows.values()}
    for pair in examples["cancel"]:
        bad = mutate(pair, "response.review_ref", pair["request"]["operation_ref"])
        negative(lambda: check_cancel_pair(bad, results), "cancel race")
    print(f"Assistant payroll reversals {EXPECTED_MANIFEST}: {len(operations)} operations, {len(flows)} flows, "
          f"{checked} messages, {rejected} schema negative checks, {semantic} semantic negative checks, "
          "grant checks passed")


if __name__ == "__main__":
    main()
