"""Cross-message invariants for the synthetic partial-cash sale, without posting."""
from copy import deepcopy
from datetime import datetime
from decimal import Decimal, ROUND_HALF_UP, localcontext

from assistant_wire import digest, mutate, require, validator

EVENT = ("operation_ref", "request_key", "client_event_id", "payload_digest")
REVIEW = ("operation_ref", "revision", "review_ref", "review_digest")
AMOUNTS = ("currency", "minor_units", "total", "cash_received", "due")
NOW = "2026-12-29T08:02:06Z"


def matches(left, right, keys):
    return all(left[k] == right[k] for k in keys)


def fingerprint(command):
    return digest({k: v for k, v in command.items() if k != "payload_digest"})


def check_terms(terms):
    lines = terms["lines"]
    require(len({line["line_ref"] for line in lines}) == len(lines), "Ambiguous line")
    total = tax = Decimal(0)
    with localcontext() as context:
        context.prec = 64
        context.rounding = ROUND_HALF_UP
        unit = Decimal("0.01")
        for line in lines:
            for prior in (line.get("offer"), line["basis"]):
                if not prior or "source" not in prior:
                    continue
                source = prior["source"]
                require(source["customer_id"] == terms["customer"]["id"]
                        and source["product_id"] == line["product"]["id"]
                        and source["unit_id"] == line["unit"]["id"]
                        and source["unit_label"] == line["unit"]["label"]
                        and Decimal(source["conversion"]) == Decimal(line["conversion"])
                        and source["currency"] == terms["currency"]
                        and source["source_date"] <= terms["business_date"], "Ineligible price")
                if prior is line["basis"]:
                    require(line["unit_price"] == source["unit_price"], "Unselected price")
            quantity = Decimal(line["quantity"])
            base_quantity = quantity * Decimal(line["conversion"])
            require(0 < base_quantity <= Decimal("99999999999999.999999")
                    and base_quantity == base_quantity.quantize(Decimal(".000001")), "Base quantity")
            subtotal = (quantity * Decimal(line["unit_price"])).quantize(unit)
            rate = Decimal(line["tax_rate"]) / 100
            if line["tax_inclusive"]:
                line_tax = subtotal - (subtotal / (1 + rate)).quantize(unit)
                gross = subtotal
            else:
                line_tax = (subtotal * rate).quantize(unit)
                gross = subtotal + line_tax
            require(gross == Decimal(line["line_total"]) and line_tax == Decimal(line["tax"]),
                    "Line mismatch")
            total += gross
            tax += line_tax
        require(tax == Decimal(terms["tax"]) and total == Decimal(terms["total"]), "Bad total")
        paid = Decimal(terms["cash_received"])
        require(0 < paid < total and total - paid == Decimal(terms["due"]), "Bad settlement")


def sale_chain(data):
    before, after = data["prior"], data["revised"]
    for card, cmd in [(before, data["stale_confirm"]), (after, data["confirm"])]:
        check_terms(card["terms"])
        require(digest(card["terms"]) == card["review_digest"], "Review fingerprint")
        require(matches(card, cmd, (*REVIEW, "action_ref")), "Action binding")
        require(cmd["client_event_id"] != cmd["request_key"]
                and cmd["payload_digest"] == fingerprint(cmd), "Event fingerprint")
    edit = data["edit"]
    require(matches(before, edit, REVIEW[:3]) and edit["change"]["kind"] == "choose",
            "Parent review")
    require(before["operation_ref"] == after["operation_ref"]
            and after["revision"] == before["revision"] + 1
            and before["review_ref"] != after["review_ref"]
            and before["action_ref"] != after["action_ref"], "Supersession")
    expected = deepcopy(before["terms"])
    require((expected["currency"], expected["total"], expected["cash_received"], expected["due"])
            == ("ILS", "172.00", "100.00", "72.00"), "Initial sale")
    require([(line["quantity"], line["unit_price"]) for line in expected["lines"]]
            == [("4", "25.00"), ("3", "12.00"), ("2", "18.00")], "Basket")
    line = expected["lines"][0]
    offer = line.pop("offer")
    require(edit["change"]["choice_ref"] == offer["choice_ref"], "Unrecognized choice")
    line.update(unit_price="24.00", line_total="96.00",
                basis={"kind": "selected_prior", "source": offer["source"]})
    expected.update(total="168.00", due="68.00")
    require(after["terms"] == expected and
            set(after["changes"]) == {"unit_price", "source", "total", "due"}, "Unexpected edit")
    require(matches(data["lookup"], data["confirm"], EVENT), "Original event required")
    require(data["lookup"]["lookup_id"] not in {
        data["confirm"]["request_key"], data["confirm"]["client_event_id"]
    }, "Lookup must have its own identity")
    require(matches(data["cancel"], after, REVIEW[:3]), "Cancel binding")
    require(len({data[k]["request_key"] for k in ("turn", "edit", "stale_confirm", "confirm", "cancel")})
            == 5, "Independent request keys")


def check_sale(data, cases):
    sale_chain(data)
    for case in cases:
        changed = dict(data)
        targets = ("prior", "revised") if case["example"] == "both_reviews" else (case["example"],)
        for name in targets:
            value = changed[name] = mutate(data[name], case["field"], case["value"])
            if name not in ("prior", "revised"):
                continue
            # Re-seal terms, so arithmetic and provenance checks stand on their own.
            event = "stale_confirm" if name == "prior" else "confirm"
            value["review_digest"] = digest(value["terms"])
            cmd = changed[event] = {**data[event], "review_digest": value["review_digest"]}
            cmd["payload_digest"] = fingerprint(cmd)
            if event == "confirm":
                changed["lookup"] = {**data["lookup"], "payload_digest": cmd["payload_digest"]}
        try:
            sale_chain(changed)
        except ValueError:
            continue
        raise ValueError(f"Undetected change in {name}.{case['field']}")
    print(f"PASS 172.00 → 168.00 ILS, paid 100.00, due 68.00; {len(cases)} inconsistent messages")


def decision(data, case):
    if not all(case.get(k, True) for k in ("authorized", "binding_current")):
        return "DENIED_WITHOUT_DATA"
    if not case.get("enabled", True):
        return "STOPPED"
    command, approved = data[case["request"]], data["confirm"]
    if "reuse" in case:
        command = {**command}
        collision = case["reuse"]
        identities = ("request_key", "client_event_id", "action_ref")
        for key in identities:
            command[key] = approved[key] if key == collision else data["stale_confirm"][key]
        command["payload_digest"] = fingerprint(command)
        require([k for k in identities if command[k] == approved[k]] == [collision],
                "A conflict probe must isolate one identity")
    if case.get("committed") or case.get("in_flight"):
        if command == approved:
            return "ORIGINAL_RECEIPT" if case.get("committed") else "PENDING"
        if any(command[k] == approved[k] for k in ("request_key", "client_event_id", "action_ref")):
            return "CONFLICT"
        return "STALE_REVIEW"
    current = data["revised"]
    if (case.get("cancelled") or not case.get("dependency_current", True)
            or case.get("now", NOW) >= current["expires_at"]
            or not matches(command, current, (*REVIEW, "action_ref"))):
        return "STALE_REVIEW"
    return "COMMIT_ONCE"


def check_confirm(data, cases):
    for case in cases:
        require(decision(data, case) == case["outcome"], case["name"])
    print(f"PASS {len(cases)} confirmation and replay outcomes")


def recover(data, case, schema, outcomes):
    if (case.get("http") in (401, 403) or
            not all(case.get(k, True) for k in ("authorized", "binding_current", "scope_current"))):
        return "clear_scope"
    if case.get("previous_terminal") == "committed":
        return "keep_original"
    if case.get("previous_terminal") in ("cancelled", "rejected"):
        return "stop"
    if case.get("http", 200) != 200 or not case.get("current_lookup", True):
        return "lookup_only"
    body = data.get(case["body"])
    if "field" in case:
        body = mutate(body, case["field"], case["value"])
    if not schema.is_valid(body):
        return "lookup_only"
    card = data["revised"]
    terms = card["terms"]
    if body["company_id"] != terms["company"]["id"] or not matches(body, data["lookup"], EVENT):
        return "lookup_only"
    # The scenario clock is trusted server time, never a claim from the request.
    timestamp = body["posted_at"] if body["state"] == "committed" else body["checked_at"]
    try:
        datetime.fromisoformat(timestamp)
    except ValueError:
        return "lookup_only"
    now = case.get("now", NOW)
    dispatched = case.get("dispatched_at", "2026-12-29T08:01:59Z")
    requested = case.get("requested_at", "2026-12-29T08:02:03Z")
    # A receipt records the original posting. A status records this particular read.
    earliest = dispatched if body["state"] == "committed" else requested
    if not dispatched <= requested <= now or not earliest <= timestamp <= now:
        return "lookup_only"
    if body["state"] == "committed":
        if (not matches(terms, body, AMOUNTS) or body["invoice_id"] == body["payment_id"]
                or card["review_digest"] != body["review_digest"]):
            return "lookup_only"
    if body["state"] == "known_absent":
        if (not matches(body, card, REVIEW) or body["expires_at"] != card["expires_at"]
                or body["lookup_id"] != data["lookup"]["lookup_id"]
                or not all(case.get(k, True) for k in ("can_commit", "enabled", "review_current"))):
            return "lookup_only"
        if not case.get("request_retained", True) or now >= body["expires_at"]:
            return outcomes["absent_without_reusable_command"]
    return outcomes[body["state"]]


def check_recovery(api, data, states, cases):
    status = api["components"]["responses"]["Status"]["content"]["application/json"]["schema"]
    schema = validator(api, status)
    for case in cases:
        require(recover(data, case, schema, states["recovery"]) == case["outcome"], case["name"])
    print(f"PASS {len(cases)} receipt and retry decisions")


def check_transitions(states, cases):
    edges = states["transitions"]
    covered = set()
    for case in cases:
        state, forbidden = states["initial"], None
        for index, event in enumerate(case["steps"]):
            if event not in edges[state]:
                require(index == len(case["steps"]) - 1, "Actions after blocked transition")
                forbidden = event
                break
            covered.add((state, event))
            state = edges[state][event]
        require((state, forbidden) == (case["state"], case.get("forbidden")), case["name"])
    require(covered == {(s, e) for s, events in edges.items() for e in events},
            "Unexercised transition")
    print(f"PASS {len(cases)} lifecycle paths, {len(covered)} edges")
