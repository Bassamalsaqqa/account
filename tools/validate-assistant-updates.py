"""Validate the independently discoverable record updates profile and its evidence."""
from datetime import date, timedelta
from decimal import Decimal, ROUND_HALF_UP, getcontext
from hashlib import sha256
import json
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker

from assistant_wire import parse, require


def digest(value):
    data = json.dumps(value, sort_keys=True, ensure_ascii=False, separators=(",", ":")).encode()
    return "sha256:" + sha256(data).hexdigest()


def check_party(terms):
    changes = terms["form"]["changes"]
    require(terms["before"] | changes == terms["after"], "Unrequested changes")
    require(terms["before"] != terms["after"], "No changes")
    require(terms["party"]["label"] == (terms["before"]["name_ar"] or terms["before"]["name_en"]), "Wrong label")


def check_terms(terms):
    source = terms["source"]
    today = date.fromisoformat(terms["issue_date"])
    require(date.fromisoformat(source["issue_date"]) <= today, "Future source")
    require(not source["expiry_date"] or date.fromisoformat(source["expiry_date"]) >= today, "Expired source")
    require(date.fromisoformat(terms["due_date"]) == today + timedelta(days=30), "Wrong draft due date")
    subtotal = taxes = total = Decimal(0)
    for line in terms["lines"]:
        quantity = Decimal(line["quantity"])
        require(quantity > 0, "Empty quantity")
        base = round(quantity * Decimal(line["unit_price"]), 2)
        detail = line["tax"]
        rate = Decimal(detail["rate"]) / 100 if detail else Decimal(0)
        included = detail and detail["calculation"] == "inclusive"
        tax = base - round(base / (1 + rate), 2) if included else round(base * rate, 2)
        gross = base if included else base + tax
        require(tax == Decimal(line["tax_amount"]) and gross == Decimal(line["total"]), "Line drift")
        subtotal += base
        taxes += tax
        total += gross
    require(all(Decimal(terms[key]) == value for key, value in (
        ("subtotal", subtotal), ("tax_amount", taxes), ("total", total))), "Document drift")


getcontext().prec = 64
getcontext().rounding = ROUND_HALF_UP
root = Path(__file__).resolve().parents[1] / "contracts/assistant"
folder = root / "updates/v1"
expected = "fcbea43579eb31425353c8f5f1a7f897297d918f6672f1a10c6f5a1fbf9e27c8"
manifest = (folder / "manifest.sha256").read_bytes()
require(sha256(manifest).hexdigest() == expected, "Updates manifest mismatch")
files = ["README.md", "examples.json", "updates.json"]
require(manifest == "".join(f"{sha256((folder / f).read_bytes()).hexdigest()}  {f}\n" for f in files).encode(),
        "Updates source mismatch")
base = parse((root / "v1/openapi.json").read_bytes())
profile = parse((folder / "updates.json").read_bytes())
fixtures = parse((folder / "examples.json").read_bytes())
operations = profile["x-operations"]
require(set(fixtures) == set(operations) == {"capabilities", "prepare", "revise", "confirm", "status", "cancel"},
        "Incomplete exchange set")
checked = rejected = 0
for verb, messages in fixtures.items():
    require(len(messages) >= 2, "Missing exchanges")
    for side in ("request", "response"):
        schema = json.loads(json.dumps(operations[verb][side] | {
            "$defs": profile["$defs"], "components": base["components"],
        }).replace("../../v1/openapi.json#", "#"))
        Draft202012Validator.check_schema(schema)
        validator = Draft202012Validator(schema, format_checker=FormatChecker())
        for pair in messages:
            body = pair[side]
            validator.validate(body)
            checked += 1
            ids = [body[key] for key in ("operation_ref", "review_ref", "lookup_id", "request_key", "client_event_id") if key in body]
            require(len(ids) == len(set(ids)), "Overlapping identities")
            invalid = [body | {"model": "suggest"}, body | {"record_version": 1}, body | {"update_version": 2},
                       *[{k: v for k, v in body.items() if k != key} for key in body]]
            if "form" in body:
                invalid += [body | {"form": body["form"] | {"post": True}}, body | {"action": "sale.draft"}]
            if "form" in body and "changes" in body["form"]:
                for wrong in ({}, {"credit": "1"}, {"phone": None}, {"name_en": ""}, {"preferred_locale": "es"}):
                    invalid.append(body | {"form": body["form"] | {"changes": wrong}})
            if "record" in body and body["action"] == "quotation.convert":
                invalid.append(body | {"record": body["record"] | {"number": "POSTED"}})
            for bad in invalid:
                require(not validator.is_valid(bad), f"Open {verb} {side}")
                rejected += 1

locales = set()
actions = {"quotation.convert", "customer.edit", "vendor.edit"}
for item in fixtures["capabilities"]:
    require(set(item["response"]["actions"]) == actions, "Discovery drift")
require({pair["request"]["action"] for pair in fixtures["prepare"]} == actions, "Missing proposals")
for start, edit, save in zip(fixtures["prepare"], fixtures["revise"], fixtures["confirm"], strict=True):
    first = start["response"]
    review = edit["response"]
    require(first["revision"] == 1 and review["revision"] == 2, "Revision drift")
    require(first["review_ref"] != review["review_ref"] and first["action_ref"] != review["action_ref"], "Reused approval")
    for key in ("operation_ref", "review_ref", "revision"):
        require(edit["request"][key] == first[key], "Stale edit")
    for key in ("operation_ref", "actor", "company", "action"):
        require(first[key] == review[key], "Identity drift")
    for entry in (start, edit):
        response = entry["response"]
        terms = response["terms"]
        require(terms["form"] == entry["request"]["form"], "Form drift")
        require(response["review_digest"] == digest({"action": response["action"], "terms": terms}), "Review drift")
        require(response["action"] == entry["request"]["action"], "Action drift")
        if review["action"] == "quotation.convert":
            check_terms(terms)
            locales.add(terms["document_locale"])
        else:
            check_party(terms)
    if review["action"] == "quotation.convert":
        keys = ("source", "customer", "document_locale", "currency", "lines", "subtotal", "tax_amount", "total")
        require(first["terms"]["form"]["quotation_number"] == review["terms"]["form"]["quotation_number"], "Number changed")
    else:
        keys = ("party", "code", "before", "currency")
    for key in keys:
        require(first["terms"][key] == review["terms"][key], "Source changed")
    event = save["request"]
    result = save["response"]
    require(digest({k: v for k, v in event.items() if k != "payload_digest"}) == event["payload_digest"], "Save drift")
    for key in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"):
        require(review[key] == event[key], "Parent drift")
    for key in ("operation_ref", "review_ref", "revision", "request_key", "client_event_id", "payload_digest", "review_digest"):
        require(event[key] == result[key], "Receipt drift")
    require(result["action"] == review["action"], "Swapped receipt")
    if review["action"] == "quotation.convert":
        require(result["record"]["id"] != review["terms"]["source"]["id"], "Source reused as invoice")
    else:
        require(result["record"] == {"id": review["terms"]["party"]["id"], "number": review["terms"]["code"]},
                "Party changed")
    require(result["company_id"] == review["company"]["id"], "Company drift")
    require(any(row["response"] == result for row in fixtures["status"]), "No recovery example")
require(locales == {"en", "ar"}, "Missing language")
print(f"Assistant updates {expected}: {len(operations)} operations, {checked} messages, {rejected} negative checks")
