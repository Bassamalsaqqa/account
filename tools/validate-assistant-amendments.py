"""Validate the optional purchase-draft amendments profile and its synthetic evidence."""
from copy import deepcopy
from datetime import datetime
from decimal import Decimal
from hashlib import sha256
import importlib.util
from pathlib import Path
import sys

TOOLS_DIR = Path(__file__).resolve().parent
if str(TOOLS_DIR) not in sys.path:
    sys.path.insert(0, str(TOOLS_DIR))

from assistant_wire import digest, parse, require

spec = importlib.util.spec_from_file_location(
    "validate_assistant_purchases", TOOLS_DIR / "validate-assistant-purchases.py"
)
require(spec is not None and spec.loader is not None, "Missing purchases validator")
purchases_mod = importlib.util.module_from_spec(spec)
spec.loader.exec_module(purchases_mod)

REUSED_DEFS = (
    "Code32",
    "VendorInvoiceNumber",
    "InputLine",
    "Purchase",
    "TaxDetail",
    "ReviewLine",
    "PurchaseTerms",
)
EXPECTED_MANIFEST = "cac1c9481e4265e2aff813a385ab3f8518acef42c020e8b76e1ac9fb03b44eec"
MANIFEST_FILES = ["README.md", "amendments.json", "examples.json"]
ACTION = "purchase.edit"
VERBS = {"capabilities", "open", "prepare", "revise", "confirm", "status", "cancel"}
EXTRA_FORBIDDEN_DISCRIMINATORS = ("draft_version", "purchase_version")
ALL_FORBIDDEN_DISCRIMINATORS = (
    *purchases_mod.FORBIDDEN_DISCRIMINATORS,
    *EXTRA_FORBIDDEN_DISCRIMINATORS,
)
NOW = purchases_mod.NOW
DISPATCHED = purchases_mod.DISPATCHED
REQUESTED = purchases_mod.REQUESTED


def check_no_foreign_discriminators(node):
    if isinstance(node, list):
        for item in node:
            check_no_foreign_discriminators(item)
    elif isinstance(node, dict):
        for key in EXTRA_FORBIDDEN_DISCRIMINATORS:
            require(key not in node, f"Foreign discriminator in schema: {key}")
        for value in node.values():
            check_no_foreign_discriminators(value)


def collect_ids(body):
    ids = [body[key] for key in purchases_mod.ID_KEYS if key in body]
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
    return ids


def check_distinct_ids(body):
    ids = collect_ids(body)
    require(len(ids) == len(set(ids)), "Overlapping identities")


def check_selections(before, after, old_conversions=None, new_conversions=None,
                     old_private=None, new_private=None):
    """Ensure unchanged selectors do not remap and catalog conversions stay identical across aliases/reordering."""
    require(before["vendor"]["id"] == after["vendor"]["id"], "Vendor changed")
    if old_private is not None or new_private is not None:
        require(old_private == new_private, "Non-proposed snapshot changed")
    if after["form"]["warehouse"] is None or before["form"]["warehouse"] == after["form"]["warehouse"]:
        require(before["warehouse"]["id"] == after["warehouse"]["id"], "Warehouse selector remapped")

    def index_lines(terms):
        by_product_sel, by_pair_sel, by_tax_sel = {}, {}, {}
        for inp, line in zip(terms["form"]["lines"], terms["lines"], strict=True):
            pid, uid = line["product"]["id"], line["unit"]["id"]
            if inp["product"] in by_product_sel:
                require(by_product_sel[inp["product"]] == pid, "Ambiguous product selector")
            by_product_sel[inp["product"]] = pid
            pair_sel = (inp["product"], inp["unit_code"])
            if pair_sel in by_pair_sel:
                require(by_pair_sel[pair_sel] == (pid, uid), "Ambiguous unit selector")
            by_pair_sel[pair_sel] = (pid, uid)
            if inp["tax_code"] is not None:
                if inp["tax_code"] in by_tax_sel:
                    require(by_tax_sel[inp["tax_code"]] == line["tax"], "Ambiguous tax selector")
                by_tax_sel[inp["tax_code"]] = line["tax"]
        return by_product_sel, by_pair_sel, by_tax_sel

    old_prod, old_pair, old_tax = index_lines(before)
    new_prod, new_pair, new_tax = index_lines(after)
    for sel, pid in old_prod.items():
        if sel in new_prod:
            require(new_prod[sel] == pid, f"Product selector remapped: {sel!r}")
    for sel, resolved in old_pair.items():
        if sel in new_pair:
            require(new_pair[sel] == resolved, f"Unit selector remapped: {sel!r}")
    for sel, snap in old_tax.items():
        if sel in new_tax:
            require(new_tax[sel] == snap, f"Tax snapshot changed for selector: {sel!r}")

    if old_conversions is not None and new_conversions is not None:
        # Compare canonical (product_id, unit_id) -> conversion factor independent of aliases or order.
        old_ids = {(l["product"]["id"], l["unit"]["id"]) for l in before["lines"]}
        new_ids = {(l["product"]["id"], l["unit"]["id"]) for l in after["lines"]}
        for key in old_ids & new_ids:
            require(
                old_conversions.get(key) == new_conversions.get(key),
                f"Unit conversion changed for {key!r}",
            )


def intent(terms):
    form = terms["form"]
    lines = [
        (line["product"]["id"], line["unit"]["id"], Decimal(line["quantity"]), line["unit_cost"], spec["tax_code"])
        for spec, line in zip(form["lines"], terms["lines"], strict=True)
    ]
    return terms["warehouse"]["id"], form["vendor_invoice_number"], form["due_date"], lines


def check_edit(terms, old_conversions=None, new_conversions=None,
               old_private=None, new_private=None):
    before, after = terms["before"], terms["after"]
    purchases_mod.check_purchase_terms(before)
    purchases_mod.check_purchase_terms(after)
    require(terms["source"]["number"] is None, "Purchase draft must be unnumbered")
    require(before["purchase_date"] == after["purchase_date"], "Purchase date changed")
    require(before["currency"] == after["currency"] == "ILS", "Currency must stay ILS")
    require(before["vendor"]["id"] == after["vendor"]["id"], "Vendor changed")
    require(
        before["form"]["document_locale"] == after["form"]["document_locale"],
        "Document locale changed",
    )
    require(intent(before) != intent(after), "No real changes")
    check_selections(before, after, old_conversions, new_conversions, old_private, new_private)


def check_result_matches_source(result, source, company_id, actor_id):
    require(result["action"] == ACTION, "Swapped receipt action")
    require(result["company_id"] == company_id, "Result company drift")
    require(
        result["record"] == {"id": source["id"], "number": None},
        "Result does not match source record",
    )
    require(source["id"] not in (company_id, actor_id), "Source id collided with party id")


def confirm_decision(review, approved, command, facts):
    if (not facts.get("authorized", True)
            or not facts.get("binding_current", True)
            or not facts.get("same_actor_workspace", True)
            or not facts.get("purchase_draft_grants", True)
            or not facts.get("edit_draft_grant", True)
            or not facts.get("cost_view", True)
            or facts.get("support_view", False)):
        return "DENIED_WITHOUT_DATA"
    if not facts.get("purchases_enabled", True) or not facts.get("amendments_enabled", True):
        return "STOPPED"
    if facts.get("committed") or facts.get("in_flight"):
        if command == approved:
            return "ORIGINAL_RECEIPT" if facts.get("committed") else "PENDING"
        if any(command[k] == approved[k] for k in ("request_key", "client_event_id", "action_ref")):
            return "CONFLICT"
        return "STALE_REVIEW"
    if (facts.get("cancelled")
            or not facts.get("source_is_latest", True)
            or facts.get("source_status", "draft") != "draft"
            or facts.get("has_landed_costs", False)
            or facts.get("has_receipts", False)
            or facts.get("invoice_collision", False)
            or not facts.get("dependency_current", True)
            or not facts.get("snapshot_current", True)
            or facts.get("shop_date", review["terms"]["before"]["purchase_date"])
               != review["terms"]["before"]["purchase_date"]
            or facts.get("now", NOW) >= review["expires_at"]
            or not all(command[k] == review[k] for k in (
                "operation_ref", "review_ref", "revision", "review_digest", "action_ref"
            ))):
        return "STALE_REVIEW"
    return "COMMIT_ONCE"


def recovery_decision(review, lookup_req, body, validator, facts):
    if (facts.get("http") in (401, 403)
            or not facts.get("authorized", True)
            or not facts.get("binding_current", True)
            or not facts.get("scope_current", True)
            or not facts.get("vendors_view", True)
            or not facts.get("purchase_view", True)
            or not facts.get("cost_view", True)
            or facts.get("support_view", False)):
        return "clear_scope"
    if facts.get("previous_terminal") == "saved":
        return "keep_original"
    if facts.get("previous_terminal") in ("cancelled", "rejected"):
        return "stop"
    if facts.get("http", 200) != 200 or not facts.get("current_lookup", True):
        return "lookup_only"
    if not validator.is_valid(body) or body["company_id"] != review["company"]["id"]:
        return "lookup_only"
    for key in ("operation_ref", "request_key", "client_event_id", "payload_digest"):
        if body[key] != lookup_req[key]:
            return "lookup_only"
    ts = body["saved_at"] if body["state"] == "saved" else body["checked_at"]
    try:
        datetime.fromisoformat(ts)
    except ValueError:
        return "lookup_only"
    now = facts.get("now", NOW)
    dispatched = facts.get("dispatched_at", DISPATCHED)
    requested = facts.get("requested_at", REQUESTED)
    earliest = dispatched if body["state"] == "saved" else requested
    if not (dispatched <= requested <= now and earliest <= ts <= now):
        return "lookup_only"
    if body["state"] == "saved":
        if (body["action"] != ACTION
                or body["review_digest"] != review["review_digest"]
                or body["record"] != {"id": review["terms"]["source"]["id"], "number": None}):
            return "lookup_only"
        return "keep_original"
    if body["state"] == "known_absent":
        if (body["review_ref"] != review["review_ref"]
                or body["revision"] != review["revision"]
                or body["review_digest"] != review["review_digest"]
                or body["expires_at"] != review["expires_at"]
                or body["lookup_id"] != lookup_req["lookup_id"]
                or not all(facts.get(k, True) for k in (
                    "can_commit", "purchases_enabled", "amendments_enabled", "review_current"
                ))):
            return "lookup_only"
        if not facts.get("request_retained", True) or now >= body["expires_at"]:
            return "stop"
        return "cancel_then_reprepare"
    if body["state"] in ("cancelled", "rejected"):
        return "stop"
    return "lookup_only"


def main():
    root = Path(__file__).resolve().parents[1] / "contracts/assistant"
    folder = root / "amendments/v1"
    require(folder.is_dir() and not folder.is_symlink(), "Invalid amendments directory")
    for name in MANIFEST_FILES:
        require(not (folder / name).is_symlink(), f"Symlink not allowed: {name}")
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Amendments manifest mismatch")
    recomputed = "".join(
        f"{sha256((folder / name).read_bytes()).hexdigest()}  {name}\n" for name in MANIFEST_FILES
    ).encode()
    require(manifest == recomputed, "Amendments source mismatch")

    base = parse((root / "v1/openapi.json").read_bytes())
    purchases = parse((root / "purchases/v1/purchases.json").read_bytes())
    profile = parse((folder / "amendments.json").read_bytes())
    fixtures = parse((folder / "examples.json").read_bytes())
    purchases_mod.check_closed_local(profile)
    check_no_foreign_discriminators(profile)

    for name in REUSED_DEFS:
        require(profile["$defs"][name] == purchases["$defs"][name], f"Drift from purchases/v1 $defs/{name}")

    operations = profile["x-operations"]
    require(set(fixtures) == set(operations) == VERBS, "Incomplete exchange set")

    checked = rejected = 0
    bad_actions = ("purchase.draft", "sale.edit", "quotation.edit", "purchase.post", "purchase.pay", "goods.receive")
    bad_invoices = ("", "   ", "0", " 00042", "00042 ", "0" * 129, "001\n", "001\u202e", 42, None)
    bad_costs = (None, "", "5", "5.0", "-1.00", "05.00", "00.00", 5.0)
    bad_qtys = ("0", "0.0", "-1", "01", "1.0000001", 1, None)

    for verb, messages in fixtures.items():
        require(len(messages) >= 2, f"Missing exchanges for {verb}")
        for side in ("request", "response"):
            validator = purchases_mod.build_validator(profile, base, operations[verb][side])
            for pair in messages:
                body = pair[side]
                validator.validate(body)
                checked += 1
                check_distinct_ids(body)

                invalid = [
                    body | {"model": "suggest"},
                    body | {"grant": True},
                    *[{d: 1} | body for d in ALL_FORBIDDEN_DISCRIMINATORS],
                    body | {"amendment_version": 2},
                    body | {"amendment_version": "1"},
                    body | {"amendment_version": True},
                    body | {"protocol_version": 2},
                    *[{k: v for k, v in body.items() if k != key} for key in body],
                ]
                if verb == "capabilities" and side == "response":
                    invalid += [
                        body | {"actions": ["purchase.draft"]},
                        body | {"actions": ["sale.edit"]},
                        body | {"actions": [ACTION, ACTION]},
                    ]
                if verb == "open" and side == "request":
                    invalid += [
                        *[body | {"action": a} for a in bad_actions],
                        body | {"source": "not-a-uuid"},
                        body | {"source": "01JSZX6QRP3T8X14AA00090100"},
                    ]
                if verb == "open" and side == "response":
                    invalid += [
                        body | {"kind": "record_review"},
                        body | {"source": body["source"] | {"number": "PO-1"}},
                        body | {"source": body["source"] | {"extra": True}},
                        body | {"terms": body["terms"] | {"issue_date": body["terms"]["purchase_date"]}},
                    ]
                if "form" in body:
                    form = body["form"]
                    proposed = form["proposed"]
                    line0 = proposed["lines"][0]
                    invalid += [
                        *[body | {"action": a} for a in bad_actions],
                        body | {"form": {k: v for k, v in form.items() if k != "source"}},
                        body | {"form": {k: v for k, v in form.items() if k != "proposed"}},
                        body | {"form": form | {"extra": True}},
                        body | {"form": form | {"source": "01JSZX6QRP3T8X14AA00090100"}},
                        body | {"form": form | {"proposed": proposed | {"post": True}}},
                        body | {"form": form | {"proposed": proposed | {"currency": "USD"}}},
                        body | {"form": form | {"proposed": proposed | {"purchase_date": "2026-12-30"}}},
                        body | {"form": form | {"proposed": proposed | {"document_locale": "fr"}}},
                        body | {"form": form | {"proposed": proposed | {"lines": []}}},
                        body | {"form": form | {"proposed": proposed | {"lines": [line0] * 13}}},
                        body | {"form": form | {"proposed": proposed | {"lines": [line0 | {"unit_price": "1.00"}]}}},
                        body | {"form": form | {"proposed": proposed | {"lines": [line0 | {"basis": "manual"}]}}},
                        *[body | {"form": form | {"proposed": proposed | {"vendor_invoice_number": v}}} for v in bad_invoices],
                        *[body | {"form": form | {"proposed": proposed | {"lines": [line0 | {"unit_cost": c}]}}} for c in bad_costs],
                        *[body | {"form": form | {"proposed": proposed | {"lines": [line0 | {"quantity": q}]}}} for q in bad_qtys],
                    ]
                if verb in ("prepare", "revise") and side == "response":
                    terms = body["terms"]
                    invalid += [
                        body | {"terms": terms | {"source": terms["source"] | {"number": "PO-1"}}},
                        body | {"terms": {k: v for k, v in terms.items() if k != "source"}},
                        body | {"terms": {k: v for k, v in terms.items() if k != "before"}},
                        body | {"terms": {k: v for k, v in terms.items() if k != "after"}},
                        body | {"terms": terms | {"extra": True}},
                    ]
                if "record" in body:
                    invalid += [
                        body | {"record": body["record"] | {"number": "PO-1"}},
                        body | {"record": body["record"] | {"extra": True}},
                    ]
                for bad in invalid:
                    require(not validator.is_valid(bad), f"Open {verb} {side}: {bad!r}")
                    rejected += 1

    # Positive schema edge checks.
    cap_validator = purchases_mod.build_validator(profile, base, {"$ref": "#/$defs/Capabilities"})
    cap_validator.validate(fixtures["capabilities"][0]["response"] | {"actions": []})
    checked += 1
    form_validator = purchases_mod.build_validator(profile, base, {"$ref": "#/$defs/PurchaseEditForm"})
    sample_line = {"product": "Book", "unit_code": None, "quantity": "0.000001", "unit_cost": "0.00", "tax_code": None}
    for ref in ("00", "000", "00042", "0" * 128):
        form_validator.validate({
            "source": "d4e1c392-6f5a-4b34-9c32-000900000000",
            "proposed": {
                "vendor": "V-01",
                "vendor_invoice_number": ref,
                "warehouse": None,
                "document_locale": "en",
                "due_date": None,
                "lines": [sample_line] * 12,
            },
        })
        checked += 1

    cap_labels = set()
    for item in fixtures["capabilities"]:
        require(item["response"]["actions"] == [ACTION], "Discovery drift")
        cap_labels.add(item["response"]["company"]["label"])
    require(cap_labels == {"Test shop", "دكان الاختبار"}, "Missing EN/AR capabilities")

    locales = set()
    saw_ref_change = saw_wh_change = saw_reorder_alias = saw_zero_cost = False
    reviews = {}
    results_by_review = {}

    for opened, start, edit, save in zip(
        fixtures["open"], fixtures["prepare"], fixtures["revise"], fixtures["confirm"], strict=True
    ):
        open_req, open_res = opened["request"], opened["response"]
        first, review = start["response"], edit["response"]
        source_op = open_req["source"]
        require(open_req["action"] == open_res["action"] == first["action"] == review["action"] == ACTION, "Action drift")
        require(source_op == open_res["source"]["operation_ref"], "Open source drift")
        require(open_res["source"] == first["terms"]["source"] == review["terms"]["source"], "Source mismatch")
        require(open_res["terms"] == first["terms"]["before"] == review["terms"]["before"], "Before terms mismatch")
        require(open_res["company_id"] == first["company"]["id"] == review["company"]["id"], "Company drift")
        require(start["request"]["form"]["source"] == edit["request"]["form"]["source"] == source_op, "Form source drift")
        require(first["revision"] == 1 and review["revision"] == 2, "Revision drift")
        require(first["review_ref"] != review["review_ref"] and first["action_ref"] != review["action_ref"], "Reused approval")
        for key in ("operation_ref", "review_ref", "revision"):
            require(edit["request"][key] == first[key], "Stale edit parent")
        for key in ("operation_ref", "actor", "company", "action"):
            require(first[key] == review[key], "Identity drift")

        check_selections(first["terms"]["after"], review["terms"]["after"])

        # Source operation_ref must never collide with any new UUID across the whole journey.
        new_ids = {
            first["operation_ref"], first["review_ref"], review["review_ref"],
            start["request"]["request_key"], edit["request"]["request_key"],
            save["request"]["request_key"], save["request"]["client_event_id"],
        }
        require(source_op not in new_ids, "Source operation_ref collided with journey UUID")

        for entry in (start, edit):
            resp = entry["response"]
            terms = resp["terms"]
            require(terms["after"]["form"] == entry["request"]["form"]["proposed"], "Proposed form drift")
            require(resp["review_digest"] == digest({"action": resp["action"], "terms": terms}), "Review digest drift")
            check_edit(terms)
            reviews[resp["review_ref"]] = resp
            if terms["before"]["form"]["vendor_invoice_number"] != terms["after"]["form"]["vendor_invoice_number"]:
                saw_ref_change = True
            if terms["before"]["warehouse"]["id"] != terms["after"]["warehouse"]["id"]:
                saw_wh_change = True
            if any(line["unit_cost"] == "0.00" for line in terms["after"]["lines"]):
                saw_zero_cost = True

        # Detect alias + reorder preserving exact product/unit identity.
        b_lines = [(l["product"]["id"], l["unit"]["id"]) for l in review["terms"]["before"]["lines"]]
        a_lines = [(l["product"]["id"], l["unit"]["id"]) for l in review["terms"]["after"]["lines"]]
        b_sels = [l["product"] for l in review["terms"]["before"]["form"]["lines"]]
        a_sels = [l["product"] for l in review["terms"]["after"]["form"]["lines"]]
        if b_lines != a_lines and set(b_lines) == set(a_lines) and set(b_sels) != set(a_sels):
            saw_reorder_alias = True

        locales.add(first["terms"]["before"]["form"]["document_locale"])

        event, result = save["request"], save["response"]
        require(event["payload_digest"] == purchases_mod.payload_digest(event), "Payload digest drift")
        for key in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"):
            require(review[key] == event[key], "Confirm parent drift")
        for key in ("operation_ref", "review_ref", "revision", "request_key",
                    "client_event_id", "payload_digest", "review_digest"):
            require(event[key] == result[key], "Receipt drift")
        check_result_matches_source(result, review["terms"]["source"], review["company"]["id"], review["actor"]["id"])
        require(any(row["response"] == result for row in fixtures["status"]), "Missing recovery example")
        results_by_review[(result["operation_ref"], result["review_ref"], result["revision"])] = result

    require(locales == {"en", "ar"}, "Missing EN/AR document locales")
    require(saw_ref_change and saw_wh_change and saw_reorder_alias and saw_zero_cost, "Missing edit scenario coverage")

    seen_states = set()
    seen_absent = 0
    for row in fixtures["status"]:
        purchases_mod.check_status_pair(row)
        req, resp = row["request"], row["response"]
        for opened in fixtures["open"]:
            require(opened["request"]["source"] not in collect_ids(req), "Source collided with status id")
        if resp["kind"] == "record_status":
            seen_states.add(resp["state"])
            if resp["state"] == "known_absent":
                rev = reviews[resp["review_ref"]]
                for key in ("operation_ref", "review_ref", "revision", "review_digest", "expires_at"):
                    require(resp[key] == rev[key], "Absent review drift")
                require(resp["company_id"] == rev["company"]["id"], "Absent company drift")
                seen_absent += 1
    require(seen_states == {"in_progress", "unknown", "rejected", "cancelled", "known_absent"}, "Missing status states")
    require(seen_absent >= 2, "Missing bilingual known_absent examples")

    seen_cancelled = seen_race = 0
    for row in fixtures["cancel"]:
        purchases_mod.check_cancel_pair(row, results_by_review)
        for opened in fixtures["open"]:
            require(opened["request"]["source"] not in collect_ids(row["request"]), "Source collided with cancel id")
        if row["response"]["kind"] == "record_status":
            seen_cancelled += 1
        else:
            seen_race += 1
    require(seen_cancelled >= 2 and seen_race >= 2, "Incomplete cancel coverage")

    # Header normalization checks.
    for h in ("draft", "changed", "unverified", "posted", "cancelled"):
        require(purchases_mod.normalize_record_status_header(h) == h, f"Header rejected: {h}")
    for h in (None, "", "active", "superseded", "DRAFT"):
        require(purchases_mod.normalize_record_status_header(h) == "unverified", f"Bad header not unverified: {h!r}")

    # Positive catalog comparison: alias + reorder with unchanged conversion factor must pass.
    en_review = fixtures["revise"][0]["response"]
    en_conv = {(l["product"]["id"], l["unit"]["id"]): "12.000000" if l["unit"]["label"] == "Box" else "1.000000"
               for l in en_review["terms"]["before"]["lines"]}
    check_edit(en_review["terms"], old_conversions=en_conv, new_conversions=en_conv,
               old_private={"vendor_id": 1}, new_private={"vendor_id": 1})

    # Negative semantic checks: source collision, identity, stale, remapping and conversion.
    semantic_negatives = 0

    def neg(fn, label):
        nonlocal semantic_negatives
        purchases_mod.expect_rejected(fn, label)
        semantic_negatives += 1

    # Source collision.
    src_op = fixtures["open"][0]["request"]["source"]
    collided_prep = deepcopy(fixtures["prepare"][0]["request"])
    collided_prep["request_key"] = src_op
    neg(lambda: check_distinct_ids(collided_prep), "source reused as request_key")

    collided_rev = deepcopy(fixtures["revise"][0]["response"])
    collided_rev["operation_ref"] = src_op
    neg(lambda: check_distinct_ids(collided_rev), "source reused as operation_ref")

    collided_review_ref = deepcopy(fixtures["revise"][0]["response"])
    collided_review_ref["review_ref"] = src_op
    neg(lambda: check_distinct_ids(collided_review_ref), "source reused as review_ref")

    # Identity, stale and digest drift.
    base_terms = en_review["terms"]
    for label, mutate in (
        ("changed purchase_date", lambda t: t["after"].__setitem__("purchase_date", "2026-12-31")),
        ("non-ILS currency", lambda t: t["after"].__setitem__("currency", "USD")),
        ("changed vendor id", lambda t: t["after"]["vendor"].__setitem__("id", "01JSZX6QRP3T8X14AA99999999")),
        ("changed locale", lambda t: t["after"]["form"].__setitem__("document_locale", "ar")),
        ("no-op edit", lambda t: t.__setitem__("after", deepcopy(t["before"]))),
        ("non-null source number", lambda t: t["source"].__setitem__("number", "PO-1")),
        ("arithmetic drift", lambda t: t["after"].__setitem__("total", "999.99")),
        ("implicit warehouse change", lambda t: (
            t["after"]["form"].__setitem__("warehouse", None),
            t["after"]["warehouse"].__setitem__("id", "01JSZX6QRP3T8X14AA99999998"),
        )),
        ("selector-only edit", lambda t: (
            t.__setitem__("after", deepcopy(t["before"])),
            t["after"]["form"].__setitem__("vendor", "Another exact alias"),
        )),
        ("remapped warehouse", lambda t: (
            t["after"]["form"].__setitem__("warehouse", t["before"]["form"]["warehouse"]),
            t["after"]["warehouse"].__setitem__("id", "01JSZX6QRP3T8X14AA99999998"),
        )),
        ("remapped product selector", lambda t: (
            t["after"]["lines"][1]["product"].__setitem__("id", "01JSZX6QRP3T8X14AA99999997"),
        )),
        ("remapped unit selector", lambda t: (
            t["after"]["lines"][2]["unit"].__setitem__("id", "01JSZX6QRP3T8X14AA99999996"),
        )),
        ("changed tax snapshot", lambda t: (
            t["after"]["lines"][1]["tax"].__setitem__("rate", "17.000000"),
        )),
    ):
        mutated = deepcopy(base_terms)
        mutate(mutated)
        neg(lambda m=mutated: check_edit(m), label)

    # Conversion drift under alias + reorder and non-proposed private snapshot drift.
    drifted_conv = deepcopy(en_conv)
    drifted_conv[("01JSZX6QRP3T8X14AA00070102", "01JSZX6QRP3T8X14AA00070202")] = "10.000000"
    neg(lambda: check_edit(base_terms, old_conversions=en_conv, new_conversions=drifted_conv),
        "unit conversion changed under alias and reorder")
    neg(lambda: check_edit(base_terms, old_private={"vendor_id": 1}, new_private={"vendor_id": 2}),
        "non-proposed private snapshot changed")

    en_save = fixtures["confirm"][0]
    bad_rec = deepcopy(en_save["response"])
    bad_rec["record"]["id"] = "01JSZX6QRP3T8X14AA99999999"
    neg(lambda: check_result_matches_source(bad_rec, base_terms["source"], en_review["company"]["id"], en_review["actor"]["id"]),
        "wrong record id")

    # Policy oracle checks (amendment-specific gates + suspension recovery).
    ar_review = fixtures["revise"][1]["response"]
    ar_saved_status = next(p for p in fixtures["status"] if p["response"]["state"] == "saved" and p["response"]["operation_ref"] == ar_review["operation_ref"])
    ar_absent_status = next(
        p for p in fixtures["status"]
        if p["response"]["state"] == "known_absent" and p["response"]["operation_ref"] == ar_review["operation_ref"]
    )
    status_validator = purchases_mod.build_validator(profile, base, operations["status"]["response"])

    def single_conflict(approved, other, key):
        cmd = {k: (approved[k] if k == key else other[k]) for k in approved if k != "payload_digest"}
        cmd["payload_digest"] = purchases_mod.payload_digest(cmd)
        return cmd

    policy_checks = 0
    for expected, cmd, facts in (
        ("COMMIT_ONCE", en_save["request"], {}),
        ("ORIGINAL_RECEIPT", en_save["request"], {"committed": True}),
        ("PENDING", en_save["request"], {"in_flight": True}),
        ("CONFLICT", single_conflict(en_save["request"], fixtures["confirm"][1]["request"], "request_key"), {"committed": True}),
        ("DENIED_WITHOUT_DATA", en_save["request"], {"edit_draft_grant": False}),
        ("DENIED_WITHOUT_DATA", en_save["request"], {"purchase_draft_grants": False}),
        ("DENIED_WITHOUT_DATA", en_save["request"], {"same_actor_workspace": False}),
        ("DENIED_WITHOUT_DATA", en_save["request"], {"cost_view": False}),
        ("DENIED_WITHOUT_DATA", en_save["request"], {"support_view": True}),
        ("STOPPED", en_save["request"], {"purchases_enabled": False}),
        ("STOPPED", en_save["request"], {"amendments_enabled": False}),
        ("STALE_REVIEW", en_save["request"], {"source_is_latest": False}),
        ("STALE_REVIEW", en_save["request"], {"source_status": "posted"}),
        ("STALE_REVIEW", en_save["request"], {"source_status": "deleted"}),
        ("STALE_REVIEW", en_save["request"], {"has_landed_costs": True}),
        ("STALE_REVIEW", en_save["request"], {"has_receipts": True}),
        ("STALE_REVIEW", en_save["request"], {"invoice_collision": True}),
        ("STALE_REVIEW", en_save["request"], {"snapshot_current": False}),
        ("STALE_REVIEW", en_save["request"], {"shop_date": "2026-12-31"}),
        ("STALE_REVIEW", en_save["request"], {"now": "2026-12-30T09:05:00Z"}),
    ):
        require(confirm_decision(en_review, en_save["request"], cmd, facts) == expected, f"Confirm mismatch: {expected}")
        policy_checks += 1

    for expected, pair, facts in (
        ("keep_original", ar_saved_status, {"purchases_enabled": False, "amendments_enabled": False}),
        ("clear_scope", ar_saved_status, {"vendors_view": False}),
        ("clear_scope", ar_saved_status, {"purchase_view": False}),
        ("clear_scope", ar_saved_status, {"cost_view": False}),
        ("clear_scope", ar_saved_status, {"support_view": True}),
        ("cancel_then_reprepare", ar_absent_status, {}),
        ("lookup_only", ar_absent_status, {"amendments_enabled": False}),
        ("lookup_only", ar_absent_status, {"purchases_enabled": False}),
        ("stop", ar_absent_status, {"now": "2026-12-30T09:05:00Z"}),
    ):
        require(recovery_decision(ar_review, pair["request"], pair["response"], status_validator, facts) == expected,
                f"Recovery mismatch: {expected}")
        policy_checks += 1

    print(
        f"Assistant amendments {EXPECTED_MANIFEST}: {len(operations)} operations, "
        f"{checked} messages, {rejected} schema negative checks, "
        f"{semantic_negatives} semantic negative checks, {policy_checks} policy checks"
    )


if __name__ == "__main__":
    main()
