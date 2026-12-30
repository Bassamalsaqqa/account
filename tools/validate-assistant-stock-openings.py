"""Check the frozen optional stock opening profile and synthetic exchanges offline."""
from hashlib import sha256
from pathlib import Path
import sys

TOOLS_DIR = Path(__file__).resolve().parent
if str(TOOLS_DIR) not in sys.path:
    sys.path.insert(0, str(TOOLS_DIR))

from assistant_wire import mutate, parse, require
from assistant_stock_wire import (
    build_validator, check_cancel_pair, check_closed_local, check_confirm_receipt,
    check_exchanges, check_review_pair, check_status_pair, check_stock_terms,
    confirm_decision, expect_rejected, payload_digest, recovery_decision,
)

EXPECTED_MANIFEST = "2b486650a84ff4c6b0db0beb7dc823154f4039c31c6331c1514956fa80bb87d3"
FILES = ("README.md", "stock_openings.json", "examples.json")
ACTION = "stock.opening"


def check_examples(examples):
    caps = [pair["response"] for pair in examples["capabilities"]]
    require([c["actions"] for c in caps] == [[ACTION], [ACTION], [], []], "Discovery drift")
    for allowed, denied in zip(caps[:2], caps[2:], strict=True):
        require(allowed["actor"]["id"] != denied["actor"]["id"], "Missing independent denied actor")
        require(allowed["company"] == denied["company"], "Denied shop drift")

    results = {}
    languages = set()
    modes = set()
    for start, edit, save in zip(examples["prepare"], examples["revise"], examples["confirm"], strict=True):
        check_review_pair(start, edit, opening=True)
        review = edit["response"]
        check_confirm_receipt(review, save, opening=True)
        for entry in (start, edit):
            terms = entry["response"]["terms"]
            require(terms["movement_date"] == "2026-12-30", "Wrong synthetic shop day")
            languages.add(review["company"]["label"])
            if terms["lot"]:
                modes.add("tracked")
                if terms["lot"]["expiry_date"] == terms["movement_date"]:
                    modes.add("today")
            else:
                modes.add("untracked")
            if terms["conversion_to_base"] != "1.000000":
                modes.add("converted")
        modes.add("zero" if review["terms"]["form"]["unit_cost_base"] == "0.00" else "priced")
        result = save["response"]
        key = (result["operation_ref"], result["review_ref"], result["revision"])
        require(key not in results, "Repeated opening")
        results[key] = result

    require(languages == {"Test shop", "دكان الاختبار"}, "Missing bilingual examples")
    require(modes == {"tracked", "today", "untracked", "converted", "zero", "priced"}, "Missing opening cases")
    saved = []
    for pair in examples["status"]:
        check_status_pair(pair)
        if pair["response"]["state"] == "saved":
            saved.append(pair["response"])
    require(saved == list(results.values()), "Lost-response receipt drift")
    for pair in examples["cancel"]:
        check_cancel_pair(pair, results)
    for verb, states in (("status", {"saved", "in_progress", "unknown", "known_absent", "rejected", "cancelled"}),
                         ("cancel", {"saved", "cancelled"})):
        require({p["response"]["state"] for p in examples[verb]} == states, "Missing recovery outcomes")


def check_negatives(examples):
    review = examples["revise"][0]["response"]
    terms = review["terms"]
    cases = [
        ("form.unit_cost_base", None), ("currency", "USD"), ("warehouse_after", "37.000000"),
        ("lot_after", "35.000000"), ("lot.number", "91-NEW"), ("lot.id", review["actor"]["id"]),
        ("form.expiry_date", None), ("form.quantity", "3.01"), ("quantity_base", "35.000000"),
        ("conversion_to_base", "0.000001"), ("form.quantity", "99999999999999"),
    ]
    for path, value in cases:
        expect_rejected(lambda: check_stock_terms(ACTION, mutate(terms, path, value), opening=True), path)
    expired = mutate(mutate(terms, "lot.expiry_date", "2026-12-29"), "form.expiry_date", "2026-12-29")
    expect_rejected(lambda: check_stock_terms(ACTION, expired, opening=True), "expired lot")
    fractional = mutate(examples["prepare"][3]["response"]["terms"], "form.quantity", "0.000001")
    expect_rejected(lambda: check_stock_terms(ACTION, fractional, opening=True), "inexact conversion")
    entities = [review["actor"], review["company"], *(terms[k] for k in ("product", "warehouse", "unit", "base_unit"))]
    for entity in entities:
        bad = mutate(examples["confirm"][0], "response.record.id", entity["id"])
        expect_rejected(lambda: check_confirm_receipt(review, bad, opening=True), "movement ID collision")
    return len(cases) + 2 + len(entities)


def check_policy(examples, validator):
    review = examples["revise"][1]["response"]
    approved = examples["confirm"][1]["request"]
    checks = 0
    for outcome, facts in (
        ("COMMIT_ONCE", {"corrections_enabled": False}),
        ("ORIGINAL_RECEIPT", {"committed": True, "prior_movement": True}),
        ("PENDING", {"in_flight": True}),
        ("CONFLICT", {"prior_key_conflict": True}),
        ("DENIED_WITHOUT_DATA", {"support_view": True}),
        ("STALE_REVIEW", {"shop_date": "2026-12-31"}),
        ("STALE_REVIEW", {"now": review["expires_at"]}),
        *(("STOPPED", {k: False}) for k in ("workflows", "records", "inventory", "stock_openings_enabled")),
        *(("DENIED_WITHOUT_DATA", {k: False}) for k in
          ("binding_current", "authorized", "assistant_use", "stock_view", "cost_view", "stock_adjust")),
        *(("STALE_REVIEW", {k: True}) for k in ("prior_movement", "lot_collision", "expiry_mismatch", "cancelled")),
    ):
        require(confirm_decision(review, approved, approved, facts, opening=True) == outcome, f"Confirm drift {facts}")
        checks += 1
    zero = examples["confirm"][3]["request"]
    require(confirm_decision(examples["revise"][3]["response"], zero, zero, {"cost_view": False},
                             opening=True) == "DENIED_WITHOUT_DATA", "Zero cost bypassed authority")
    checks += 1
    changed = approved | {"review_digest": examples["prepare"][1]["response"]["review_digest"]}
    changed["payload_digest"] = payload_digest(changed)
    for facts, outcome in (({}, "STALE_REVIEW"), ({"committed": True}, "CONFLICT"), ({"in_flight": True}, "CONFLICT")):
        require(confirm_decision(review, approved, changed, facts, opening=True) == outcome, "Changed approval")
        checks += 1

    pairs = {p["response"]["state"]: p for p in examples["status"]
             if p["request"]["operation_ref"] == review["operation_ref"]}
    paused = {"stock_openings_enabled": False, "stock_adjust": False, "assistant_use": False}
    for outcome, state, facts in (
        ("keep_original", "saved", paused | {"record_status_header": "posted"}),
        ("clear_scope", "saved", paused | {"cost_view": False}),
        ("clear_scope", "saved", paused | {"stock_view": False}),
        ("clear_scope", "saved", {"support_view": True}),
        ("clear_scope", "saved", {"scope_current": False}),
        ("lookup_only", "saved", {}),
        ("lookup_only", "saved", {"record_status_header": None}),
        ("lookup_only", "saved", {"record_status_header": "draft"}),
        ("lookup_only", "unknown", {}), ("lookup_only", "in_progress", {}),
        ("stop", "cancelled", paused), ("stop", "rejected", {}),
        ("lookup_only", "known_absent", paused), ("cancel_then_reprepare", "known_absent", {}),
    ):
        pair = pairs[state]
        actual = recovery_decision(review, pair["request"], pair["response"], validator, facts, opening=True)
        require(actual == outcome, f"Recovery drift {state} {facts}")
        checks += 1
    pair = pairs["saved"]
    for path, value in (("record.id", review["actor"]["id"]), ("revision", 1), ("review_ref", review["operation_ref"])):
        bad = mutate(pair["response"], path, value)
        require(recovery_decision(review, pair["request"], bad, validator, {"record_status_header": "posted"}, opening=True) == "lookup_only",
                f"Accepted substituted {path}")
        checks += 1
    return checks


def main():
    root = TOOLS_DIR.parent / "contracts/assistant"
    folder = root / "stock_openings/v1"
    for path in (folder.parent, folder, *(folder / name for name in (*FILES, "manifest.sha256"))):
        require(not path.is_symlink(), f"Symlink not allowed {path.name}")
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Stock openings manifest mismatch")
    require(manifest == "".join(f"{sha256((folder / name).read_bytes()).hexdigest()}  {name}\n"
                                 for name in FILES).encode(), "Stock openings source mismatch")
    profile = parse((folder / "stock_openings.json").read_bytes())
    examples = parse((folder / "examples.json").read_bytes())
    base = parse((root / "v1/openapi.json").read_bytes())
    check_closed_local(profile)
    checked, rejected = check_exchanges(profile, base, examples, opening=True)
    check_examples(examples)
    negatives = check_negatives(examples)
    policy = check_policy(examples, build_validator(profile, base, profile["x-operations"]["status"]["response"]))
    print(f"Assistant stock openings {EXPECTED_MANIFEST}: {len(profile['x-operations'])} operations, "
          f"{checked} messages, {rejected} schema negative checks, "
          f"{negatives} semantic negative checks, {policy} policy checks")


if __name__ == "__main__":
    main()
