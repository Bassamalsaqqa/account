"""Offline compatibility checks for account choices and cash-to-draft reviews."""
import json
from hashlib import sha256
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker

from assistant_wire import digest, parse, require


root = Path(__file__).resolve().parents[1] / "contracts/assistant"
folder = root / "clarifications/v1"
manifest = (folder / "manifest.sha256").read_bytes()
require(sha256(manifest).hexdigest() == "24736cb06dd9b32e9ccee86ee547d497b3e945e09289f55d83afc77af0b65232",
        "Clarifications manifest mismatch")
files = ["README.md", "clarifications.json", "examples.json"]
require(manifest == "".join(f"{sha256((folder / f).read_bytes()).hexdigest()}  {f}\n" for f in files).encode(),
        "Clarifications source mismatch")
contract = parse((folder / "clarifications.json").read_bytes())
cases = parse((folder / "examples.json").read_bytes())
base = parse((root / "v1/openapi.json").read_bytes())
sale = parse((root / "v1/examples/sale.json").read_bytes())["revised"]
profiles = parse((root / "profiles/v1/profiles.json").read_bytes())
records = parse((root / "records/v1/records.json").read_bytes())


def validate(key, source, schema):
    local = json.loads(json.dumps(schema | {
        "$defs": source["$defs"], "components": base["components"],
    }).replace("../../v1/openapi.json#", "#"))
    Draft202012Validator.check_schema(local)
    validator = Draft202012Validator(local, format_checker=FormatChecker())
    validator.validate(cases[key])
    require(not validator.is_valid(cases[key] | {"unexpected": True}), "Open message")
    return validator


validate("ask", profiles, profiles["x-operations"]["ask"]["request"])
choices = validate("choices", contract, contract["choices"])
validate("handoff", contract, contract["handoff"])
validate("draft", records, records["x-operations"]["prepare"]["response"])
options = cases["choices"]["choices"]
require(not choices.is_valid(cases["choices"] | {"choices": [options[0] | {"balance": "0.00"}, options[1]]}),
        "Balance before selection")
for field in ("id", "token", "code"):
    require(len({item[field] for item in options}) == len(options), "Ambiguous choices")
draft = cases["draft"]
for field in ("operation_ref", "review_ref", "revision", "review_digest"):
    require(cases["handoff"][field] == sale[field], "Wrong parent")
for field in ("operation_ref", "review_ref", "action_ref"):
    require(draft[field] != sale[field], "Reused approval")
require(draft["action"] == "sale.draft" and draft["review_digest"] == digest({
    "action": draft["action"], "terms": draft["terms"]}), "Invalid draft")
before, after = sale["terms"], draft["terms"]
for field in ("customer", "warehouse", "total", "currency"):
    require(before[field] == after[field], "Sale scope changed")
require(before["business_date"] == after["issue_date"] and before["tax"] == after["tax_amount"] == "0.00",
        "Sale terms changed")
for old, new, form in zip(before["lines"], after["lines"], after["form"]["lines"], strict=True):
    for field in ("product", "unit", "quantity", "unit_price"):
        require(old[field] == new[field], "Basket changed")
    manual = old["basis"]["kind"] != "catalogue"
    require(old["line_total"] == new["total"] and new["basis"] == ("manual" if manual else "catalogue")
            and form["unit_price"] == (new["unit_price"] if manual else None), "Price changed")
print("Clarifications v1: scoped choices, handoff and matching draft passed")
