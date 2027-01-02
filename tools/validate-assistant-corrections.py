"""Validate the independently discoverable stock corrections profile and its synthetic evidence."""
from copy import deepcopy
from hashlib import sha256
from pathlib import Path
import sys

TOOLS_DIR = Path(__file__).resolve().parent
if str(TOOLS_DIR) not in sys.path:
    sys.path.insert(0, str(TOOLS_DIR))

from assistant_wire import parse, require
from assistant_stock_wire import (
    ACTIONS, build_validator, check_cancel_pair, check_closed_local, check_confirm_receipt,
    check_exchanges, check_review_pair, check_status_pair, check_stock_terms as check_correction_terms,
    confirm_decision, expect_rejected, normalize_record_status_header, payload_digest, recovery_decision,
)

EXPECTED_MANIFEST = "d1b42f11c80128f3ba54968025ac3fdeeb883e1c4a48fd2681f00943053460c4"
MANIFEST_FILES = ["README.md", "corrections.json", "examples.json"]


def check_correspondence(profile, inventory):
    expected_defs = {
        name.replace("Transfer", "Correction") if name.startswith("Transfer") else name
        for name in inventory["$defs"]
    } | {"Action"}
    require(set(profile["$defs"]) == expected_defs, "Schema $defs drift against inventory/v1")
    require(profile["x-operations"] == inventory["x-operations"], "x-operations drift against inventory/v1")
    for shared in ("Code32", "Code100", "WarehouseCode", "Reason", "PositiveQuantity6", "NonNegativeQuantity6"):
        require(profile["$defs"][shared] == inventory["$defs"][shared], f"Shared def drift: {shared}")


def main():
    root = Path(__file__).resolve().parents[1] / "contracts/assistant"
    folder = root / "corrections/v1"
    require(folder.is_dir() and not folder.is_symlink(), "Invalid corrections directory")
    for name in MANIFEST_FILES:
        require(not (folder / name).is_symlink(), f"Symlink not allowed: {name}")
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Corrections manifest mismatch")
    recomputed = "".join(
        f"{sha256((folder / name).read_bytes()).hexdigest()}  {name}\n" for name in MANIFEST_FILES
    ).encode()
    require(manifest == recomputed, "Corrections source mismatch")

    base = parse((root / "v1/openapi.json").read_bytes())
    inventory = parse((root / "inventory/v1/inventory.json").read_bytes())
    profile = parse((folder / "corrections.json").read_bytes())
    fixtures = parse((folder / "examples.json").read_bytes())
    check_closed_local(profile)
    check_correspondence(profile, inventory)

    operations = profile["x-operations"]
    checked, rejected = check_exchanges(profile, base, fixtures)

    # Check EN and AR capabilities (with and without cost.view).
    require(fixtures["capabilities"][0]["response"]["actions"] == list(ACTIONS), "EN full action order drift")
    require(fixtures["capabilities"][1]["response"]["actions"] == list(ACTIONS), "AR full action order drift")
    expected_no_cost = [a for a in ACTIONS if a != "stock.increase_priced"]
    require(fixtures["capabilities"][2]["response"]["actions"] == expected_no_cost, "EN no-cost action list drift")
    require(fixtures["capabilities"][3]["response"]["actions"] == expected_no_cost, "AR no-cost action list drift")

    # Verify EN + AR coverage for all 5 directions and boundary scenarios.
    results_by_review = {}
    seen_action_lang = set()
    saw_new_lot = saw_existing_lot = saw_untracked = saw_zero_cost = saw_pos_cost = saw_zero_after = saw_micro = False
    for start, edit, save in zip(fixtures["prepare"], fixtures["revise"], fixtures["confirm"], strict=True):
        check_review_pair(start, edit)
        review = edit["response"]
        lang = "en" if review["company"]["label"] == "Test shop" else "ar"
        seen_action_lang.add((review["action"], lang))
        for entry in (start, edit):
            t = entry["response"]["terms"]
            f = t["form"]
            if t["lot"] is None:
                saw_untracked = True
            elif t["lot"]["id"] is None:
                saw_new_lot = True
            else:
                saw_existing_lot = True
            if f["unit_cost_base"] == "0.00":
                saw_zero_cost = True
            elif f["unit_cost_base"] is not None:
                saw_pos_cost = True
            if t["warehouse_after"] == "0.000000" or t["lot_after"] == "0.000000":
                saw_zero_after = True
            if f["quantity"] == "0.000001":
                saw_micro = True
        check_confirm_receipt(review, save)
        result = save["response"]
        results_by_review[(result["operation_ref"], result["review_ref"], result["revision"])] = result
        require(any(row["response"] == result for row in fixtures["status"]), "Missing lost-response recovery")

    require(seen_action_lang == {(a, lang) for a in ACTIONS for lang in ("en", "ar")},
            "Missing EN/AR coverage across all 5 actions")
    require(saw_new_lot and saw_existing_lot and saw_untracked, "Missing lot mode coverage")
    require(saw_zero_cost and saw_pos_cost, "Missing zero/positive cost coverage")
    require(saw_zero_after and saw_micro, "Missing boundary quantity coverage")

    for pair in fixtures["status"]:
        check_status_pair(pair)
    require({"in_progress", "unknown", "rejected", "cancelled", "known_absent", "saved"}
            <= {pair["response"]["state"] for pair in fixtures["status"]}, "Missing status states")

    for pair in fixtures["cancel"]:
        check_cancel_pair(pair, results_by_review)
    require({"cancelled", "saved"} <= {pair["response"]["state"] for pair in fixtures["cancel"]},
            "Missing cancel outcomes")

    # Header normalization checks.
    require(normalize_record_status_header("posted") == "posted", "posted header rejected")
    for h in (None, "", "draft", "POSTED", "unverified"):
        require(normalize_record_status_header(h) == "unverified", f"Non-posted header accepted: {h!r}")

    # Policy oracle checks (replays, auth/cost.view/grant loss, stale, lots, movement ID reuse).
    en_inc_rev, en_inc_save = fixtures["revise"][0], fixtures["confirm"][0]
    ar_inc_rev, ar_inc_save = fixtures["revise"][1], fixtures["confirm"][1]
    en_priced_rev, en_priced_save = fixtures["revise"][2], fixtures["confirm"][2]
    status_validator = build_validator(profile, base, operations["status"]["response"])

    def conflict_cmd(approved, other, key):
        cmd = {k: (approved[k] if k == key else other[k]) for k in approved if k != "payload_digest"}
        cmd["payload_digest"] = payload_digest(cmd)
        return cmd

    policy_checks = 0
    for expected_outcome, rev, save, cmd, facts in (
        ("COMMIT_ONCE", en_inc_rev, en_inc_save, en_inc_save["request"], {"cost_view": False}),
        ("DENIED_WITHOUT_DATA", en_priced_rev, en_priced_save, en_priced_save["request"], {"cost_view": False}),
        ("COMMIT_ONCE", en_priced_rev, en_priced_save, en_priced_save["request"], {"cost_view": True}),
        ("ORIGINAL_RECEIPT", en_inc_rev, en_inc_save, en_inc_save["request"], {"committed": True}),
        ("PENDING", en_inc_rev, en_inc_save, en_inc_save["request"], {"in_flight": True}),
        ("CONFLICT", en_inc_rev, en_inc_save, conflict_cmd(en_inc_save["request"], ar_inc_save["request"], "request_key"), {"committed": True}),
        ("CONFLICT", en_inc_rev, en_inc_save, conflict_cmd(en_inc_save["request"], ar_inc_save["request"], "client_event_id"), {"committed": True}),
        ("CONFLICT", en_inc_rev, en_inc_save, conflict_cmd(en_inc_save["request"], ar_inc_save["request"], "action_ref"), {"in_flight": True}),
        ("CONFLICT", en_inc_rev, en_inc_save, en_inc_save["request"], {"prior_key_conflict": True}),
        ("DENIED_WITHOUT_DATA", en_inc_rev, en_inc_save, en_inc_save["request"], {"stock_view": False}),
        ("DENIED_WITHOUT_DATA", en_inc_rev, en_inc_save, en_inc_save["request"], {"stock_adjust": False}),
        ("DENIED_WITHOUT_DATA", en_inc_rev, en_inc_save, en_inc_save["request"], {"assistant_use": False}),
        ("DENIED_WITHOUT_DATA", en_inc_rev, en_inc_save, en_inc_save["request"], {"support_view": True}),
        ("STOPPED", en_inc_rev, en_inc_save, en_inc_save["request"], {"corrections_enabled": False}),
        ("STALE_REVIEW", en_inc_rev, en_inc_save, en_inc_save["request"], {"cancelled": True}),
        ("STALE_REVIEW", en_inc_rev, en_inc_save, en_inc_save["request"], {"missing_positive_stock": True}),
        ("STALE_REVIEW", en_inc_rev, en_inc_save, en_inc_save["request"], {"insufficient_stock": True}),
        ("STALE_REVIEW", en_inc_rev, en_inc_save, en_inc_save["request"], {"lot_collision": True}),
        ("STALE_REVIEW", en_inc_rev, en_inc_save, en_inc_save["request"], {"expiry_mismatch": True}),
        ("STALE_REVIEW", en_inc_rev, en_inc_save, en_inc_save["request"], {"shop_date": "2026-12-31"}),
        ("STALE_REVIEW", en_inc_rev, en_inc_save, en_inc_save["request"], {"now": "2026-12-30T09:05:00Z"}),
    ):
        require(confirm_decision(rev["response"], save["request"], cmd, facts) == expected_outcome,
                f"Confirm policy mismatch for {expected_outcome}")
        policy_checks += 1

    ar_saved_status = next(p for p in fixtures["status"]
                           if p["response"]["state"] == "saved"
                           and p["response"]["operation_ref"] == ar_inc_rev["response"]["operation_ref"])
    ar_absent_status = next(p for p in fixtures["status"] if p["response"]["state"] == "known_absent")
    ar_unknown_status = next(p for p in fixtures["status"] if p["response"]["state"] == "unknown")
    ar_cancelled_status = next(p for p in fixtures["status"] if p["response"]["state"] == "cancelled")

    for expected_outcome, pair, facts in (
        ("keep_original", ar_saved_status, {"record_status_header": "posted"}),
        ("lookup_only", ar_saved_status, {"record_status_header": "draft"}),
        ("lookup_only", ar_saved_status, {"record_status_header": None}),
        ("clear_scope", ar_saved_status, {"http": 401}),
        ("clear_scope", ar_saved_status, {"http": 403}),
        ("clear_scope", ar_saved_status, {"stock_view": False}),
        ("clear_scope", ar_saved_status, {"support_view": True}),
        ("lookup_only", ar_saved_status, {"http": 503}),
        ("lookup_only", ar_unknown_status, {}),
        ("stop", ar_cancelled_status, {}),
        ("cancel_then_reprepare", ar_absent_status, {}),
        ("stop", ar_absent_status, {"now": "2026-12-30T09:05:00Z"}),
        ("lookup_only", ar_absent_status, {"corrections_enabled": False}),
    ):
        require(recovery_decision(ar_inc_rev["response"], pair["request"], pair["response"], status_validator, facts) == expected_outcome,
                f"Recovery policy mismatch for {expected_outcome}")
        policy_checks += 1

    # Movement ID reused by entity rejected during recovery.
    reused_in_recovery = deepcopy(ar_saved_status["response"])
    reused_in_recovery["record"]["id"] = ar_inc_rev["response"]["terms"]["lot"]["id"]
    require(recovery_decision(ar_inc_rev["response"], ar_saved_status["request"], reused_in_recovery, status_validator, {}) == "lookup_only",
            "Reused lot ID accepted as movement ID during recovery")
    policy_checks += 1

    # Semantic negative checks.
    semantic_negatives = 0

    def neg(fn, name):
        nonlocal semantic_negatives
        expect_rejected(fn, name)
        semantic_negatives += 1

    inc_new_terms = fixtures["prepare"][0]["response"]["terms"]
    inc_old_terms = fixtures["prepare"][1]["response"]["terms"]
    priced_terms = fixtures["prepare"][2]["response"]["terms"]
    disp_terms = fixtures["prepare"][8]["response"]["terms"]

    t = deepcopy(priced_terms); t["currency"] = "USD"
    neg(lambda: check_correction_terms("stock.increase_priced", t), "non-ILS currency")

    t = deepcopy(priced_terms); t["form"]["unit_cost_base"] = None
    neg(lambda: check_correction_terms("stock.increase_priced", t), "missing cost on priced increase")

    t = deepcopy(inc_old_terms); t["form"]["unit_cost_base"] = "1.00"
    neg(lambda: check_correction_terms("stock.increase", t), "unexpected cost on unpriced increase")

    t = deepcopy(inc_old_terms); t["form"]["expiry_date"] = "2027-06-30"
    neg(lambda: check_correction_terms("stock.increase", t), "expiry_date supplied for existing lot")

    t = deepcopy(inc_new_terms); t["form"]["expiry_date"] = "2026-12-29"; t["lot"]["expiry_date"] = "2026-12-29"
    neg(lambda: check_correction_terms("stock.increase", t), "expired new lot")

    t = deepcopy(inc_new_terms); t["lot_after"] = "31.000000"
    neg(lambda: check_correction_terms("stock.increase", t), "new lot lot_after != quantity_base")

    t = deepcopy(inc_new_terms)
    neg(lambda: check_correction_terms("stock.decrease", t), "new lot on decrease")

    t = deepcopy(inc_old_terms); t["lot"]["expiry_date"] = "2026-12-29"
    neg(lambda: check_correction_terms("stock.increase", t), "expired existing lot on increase")

    t = deepcopy(disp_terms); t["lot"]["expiry_date"] = "2026-12-30"
    neg(lambda: check_correction_terms("stock.dispose", t), "non-expired lot on dispose (boundary today)")

    t = deepcopy(priced_terms)
    neg(lambda: check_correction_terms("stock.dispose", t), "untracked product on dispose")

    t = deepcopy(inc_old_terms); t["lot"]["number"] = "42-أ"
    neg(lambda: check_correction_terms("stock.increase", t), "dropped leading zero in lot number")

    t = deepcopy(inc_old_terms); t["quantity_base"] = "0.000002"
    neg(lambda: check_correction_terms("stock.increase", t), "mismatched quantity_base")

    swap_action = deepcopy(fixtures["revise"][0])
    swap_action["request"]["action"] = "stock.increase_priced"
    swap_action["response"]["action"] = "stock.increase_priced"
    neg(lambda: check_review_pair(fixtures["prepare"][0], swap_action), "action changed across revise")

    # Movement ID collision checks across every entity role.
    for role, bad_id in (
        ("company", ar_inc_rev["response"]["company"]["id"]),
        ("actor", ar_inc_rev["response"]["actor"]["id"]),
        ("product", ar_inc_rev["response"]["terms"]["product"]["id"]),
        ("warehouse", ar_inc_rev["response"]["terms"]["warehouse"]["id"]),
        ("unit", ar_inc_rev["response"]["terms"]["unit"]["id"]),
        ("base_unit", ar_inc_rev["response"]["terms"]["base_unit"]["id"]),
        ("lot", ar_inc_rev["response"]["terms"]["lot"]["id"]),
    ):
        bad_save = deepcopy(ar_inc_save)
        bad_save["response"]["record"]["id"] = bad_id
        neg(lambda bs=bad_save: check_confirm_receipt(ar_inc_rev["response"], bs), f"movement ID reused by {role}")

    print(
        f"Assistant corrections {EXPECTED_MANIFEST}: {len(operations)} operations, "
        f"{checked} messages, {rejected} schema negative checks, "
        f"{semantic_negatives} semantic negative checks, {policy_checks} policy checks"
    )


if __name__ == "__main__":
    main()
