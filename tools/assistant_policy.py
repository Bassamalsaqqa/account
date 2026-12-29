"""Test-only policy oracle. Inputs are server facts, never client claims."""
from assistant_wire import require

PAID = {"dispatch", "delivery", "alert", "retry", "fallback"}
SALE = {"draft", "revise", "confirm"}
EXEMPT = {"ordinary", "cancel", "status", "suppress"}
ENTRIES = PAID | SALE | {"capabilities", "turn", "local_choice", "report", "media_prepare",
                         "media_process", "resume", "legacy_turn", "direct_component"}


def admit(channel, entry, facts):
    if channel not in ("web", "native", "messaging") or entry not in ENTRIES | EXEMPT:
        return "DENIED_WITHOUT_DATA"
    if not facts["authenticated"]:
        return "UNAUTHENTICATED"
    if not all(facts[k] for k in ("company_active", "member", "scope_matches",
                                  "binding_current", "role_current", "operator_allowed")):
        return "DENIED_WITHOUT_DATA"
    if entry == "suppress":
        return "ALLOW"
    if not facts["read_allowed"]:
        return "DENIED_WITHOUT_DATA"
    if entry in EXEMPT:
        return "ALLOW"
    if not facts["action_allowed"]:
        return "DENIED_WITHOUT_DATA"
    if entry in SALE and not facts["cash_allowed"]:
        return "DENIED_WITHOUT_DATA"
    if entry in ("revise", "confirm") and not facts["price_allowed"]:
        return "DENIED_WITHOUT_DATA"
    if channel == "native" and entry in SALE and not facts["device_capable"]:
        return "DENIED_WITHOUT_DATA"
    if (entry == "alert" and not facts["alerts_on"]) or (
            entry in ("alert", "delivery") and not facts["recipient_consent"]):
        return "SUPPRESSED"
    if not facts["enabled"] or not facts["entitled"] or facts["funding"] != "verified":
        return "STOPPED"
    if not all(type(facts[k]) is int and facts[k] >= 0
               for k in ("global_free", "company_free", "buffer")):
        return "STOPPED"
    free = min(facts["global_free"] - facts["buffer"], facts["company_free"])
    if free <= 0:
        return "STOPPED"
    if entry in PAID:
        if not all(facts[k] for k in ("terms_verified", "purpose_eligible", "primary_constraints_met")):
            return "DENIED_WITHOUT_DATA"
        if entry in ("dispatch", "retry", "fallback") and not facts["provider_consent"]:
            return "DENIED_WITHOUT_DATA"
        previous = "failed" if entry in ("retry", "fallback") else "none"
        if (facts["prior_disposition"] != previous or not facts["price_current"]
                or type(facts["remaining_attempts"]) is not int or facts["remaining_attempts"] <= 0
                or type(facts["reserve"]) is not int or not 0 < facts["reserve"] <= free):
            return "STOPPED"
    return "ALLOW"


def check_admission(vectors):
    count = 0
    defaults, entries = vectors["prerequisites"], vectors["entries"]
    require(set(entries) == ENTRIES, "Incomplete admission inventory")
    for scenario in vectors["cases"]:
        require(scenario["facts"].keys() <= defaults.keys(), "Unrecognized fact")
        channels = [scenario["channel"]] if "channel" in scenario else vectors["channels"]
        actions = entries if scenario["entry"] == "*" else [scenario["entry"]]
        for channel in channels:
            require(channel in vectors["channels"], "Channel")
            for entry in actions:
                facts = {**defaults, **vectors["by_entry"].get(entry, {}), **scenario["facts"]}
                require(admit(channel, entry, facts) == scenario["result"],
                        f"{scenario['name']} {channel} {entry}")
                count += 1
    print(f"PASS {count} admission decisions")


class Budget:
    """Logical jobs competing for two counters, in a specified lock order."""

    def __init__(self, case):
        self.limit = min(case["global"] - case["buffer"], case["company"])
        self.jobs = case["jobs"]
        self.attempt_limit = case["attempt_limit"]
        self.attempts = {}
        self.settled = {}
        self.unreconciled = set()

    def totals(self):
        held = sum(amount for key, (_, amount) in self.attempts.items() if key not in self.settled)
        return [held, sum(amount for _, amount in self.settled.values()), len(self.attempts)]

    def apply(self, event, key, amount):
        require(type(amount) is int and amount >= 0, "Invalid micro-units")
        if event in {"reserve", "retry", "fallback"}:
            if key in self.attempts:
                return "DUPLICATE" if (event, amount) == self.attempts[key] else "CONFLICT"
            job = self.jobs[key]
            prior = [k for k in self.attempts if self.jobs[k] == job]
            if (self.unreconciled or amount <= 0 or sum(self.totals()[:2]) + amount > self.limit
                    or len(prior) >= self.attempt_limit or (event == "reserve") != (not prior)):
                return "STOPPED"
            # Only definitive failure with a settled charge can lead to a new attempt.
            if prior and any(k not in self.settled or self.settled[k][0] != "settle_failed" for k in prior):
                return "STOPPED"
            self.attempts[key] = (event, amount)
            return "HELD"
        if key not in self.attempts:
            return "NOT_FOUND"
        if key in self.settled:
            return "DUPLICATE" if self.settled[key] == (event, amount) else "CONFLICT"
        if event in {"timeout", "expire"}:
            return "UNCERTAIN"
        if event == "release":
            return "NO_PROOF"
        require(event in ("settle", "settle_failed"), "Unknown attempt event")
        if amount > self.attempts[key][1]:
            self.unreconciled.add(key)
            return "RECONCILE"
        self.unreconciled.discard(key)
        self.settled[key] = (event, amount)
        return "SETTLED"


def check_budget(vectors):
    count = 0
    for case in vectors["cases"]:
        budget = Budget(case)
        for event, key, amount, result, *totals in case["steps"]:
            require(budget.apply(event, key, amount) == result and budget.totals() == totals,
                    f"{case['name']} {event} {key}")
            require(sum(totals[:2]) <= budget.limit, "Overbooked")
            count += 1
    print(f"PASS {count} reservation, timeout and settlement steps")
