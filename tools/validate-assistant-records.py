"""Validate the optional records companion against local pinned sources and bilingual examples."""
from copy import deepcopy
from decimal import Decimal, ROUND_HALF_UP
from hashlib import sha256
import json
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker

from assistant_wire import parse, require


def fingerprint(payload):
    data = json.dumps(payload, ensure_ascii=False, separators=(",", ":"), sort_keys=True)
    return "sha256:" + sha256(data.encode()).hexdigest()


def amounts(terms):
    lines = terms["lines"]
    require(len(lines) == len(terms["form"]["lines"]), "Line drift")
    subtotal = tax_total = total = Decimal(0)
    def rounded(value):
        return value.quantize(Decimal("0.01"), rounding=ROUND_HALF_UP)
    for form, line in zip(terms["form"]["lines"], lines):
        require(Decimal(line["quantity"]) == Decimal(form["quantity"]), "Quantity drift")
        require((form["unit_price"] is None) == (line["basis"] == "catalogue"), "Price source drift")
        if form["unit_price"] is not None:
            require(line["unit_price"] == form["unit_price"], "Manual price drift")
        base = rounded(Decimal(line["quantity"]) * Decimal(line["unit_price"]))
        detail = line["tax"]
        require(form["tax_code"] == (detail["code"] if detail else None), "Tax drift")
        rate = Decimal(detail["rate"]) / 100 if detail else Decimal(0)
        inclusive = detail and detail["calculation"] == "inclusive"
        tax = base - rounded(base / (1 + rate)) if inclusive else rounded(base * rate)
        gross = base if inclusive else base + tax
        require(tax == Decimal(line["tax_amount"]) and gross == Decimal(line["total"]), "Line amount drift")
        subtotal += base
        tax_total += tax
        total += gross
    for key, expected in (("subtotal", subtotal), ("tax_amount", tax_total), ("total", total)):
        require(Decimal(terms[key]) == expected, "Document amount drift")


root = Path(__file__).resolve().parents[1] / "contracts/assistant"
folder = root / "records/v1"
expected = "e15f1ae38ced251d53420642149c23e34f63f5f21693b43297f8017bddab4da3"
manifest = (folder / "manifest.sha256").read_bytes()
require(sha256(manifest).hexdigest() == expected, "Records manifest mismatch")
files = ["README.md", "examples.json", "records.json"]
require(manifest == "".join(f"{sha256((folder / f).read_bytes()).hexdigest()}  {f}\n" for f in files).encode(),
        "Records source mismatch")
base = parse((root / "v1/openapi.json").read_bytes())
records = parse((folder / "records.json").read_bytes())
fixtures = parse((folder / "examples.json").read_bytes())
operations = records["x-operations"]
require(set(fixtures) == set(operations), "Incomplete exchange set")
checked = rejected = 0
reviews = {}
for verb, messages in fixtures.items():
    require(len(messages) > 0, "Missing examples")
    for side in ("request", "response"):
        schema = json.loads(json.dumps(operations[verb][side] | {
            "$defs": records["$defs"], "components": base["components"],
        }).replace("../../v1/openapi.json#", "#"))
        Draft202012Validator.check_schema(schema)
        validator = Draft202012Validator(schema, format_checker=FormatChecker())
        for exchange in messages:
            body = exchange[side]
            validator.validate(body)
            checked += 1
            ids = [body[key] for key in ("operation_ref", "request_key", "client_event_id", "lookup_id", "review_ref") if key in body]
            require(len(set(ids)) == len(ids), "Overlapping identities")
            for bad in [body | {"grant": True}, body | {"record_version": 2},
                        *[{k: v for k, v in body.items() if k != key} for key in body]]:
                require(not validator.is_valid(bad), f"Unclosed {verb} {side}")
                rejected += 1
            if "form" in body:
                bad = deepcopy(body)
                bad["form"]["post"] = True
                require(not validator.is_valid(bad), "Unsupported form member")
                rejected += 1
            if "terms" in body:
                require(fingerprint({k: body[k] for k in ("action", "terms")}) == body["review_digest"], "Review drift")
                if body["action"].endswith(".draft"):
                    amounts(body["terms"])
                reviews[body["review_ref"]] = body

for exchange in fixtures["confirm"]:
    event, saved = exchange["request"], exchange["response"]
    require(fingerprint({k: v for k, v in event.items() if k != "payload_digest"}) == event["payload_digest"], "Save drift")
    review = reviews[event["review_ref"]]
    for key in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"):
        require(review[key] == event[key], "Parent drift")
    for key in ("operation_ref", "review_ref", "revision", "request_key", "review_digest", "client_event_id", "payload_digest"):
        require(saved[key] == event[key], "Evidence drift")
    require(saved["action"] == review["action"] and saved["company_id"] == review["company"]["id"], "Identity drift")
    require(any(row["response"] == saved for row in fixtures["status"]), "No recovery example")
print(f"Assistant records {expected}: {len(operations)} operations, {checked} messages, {rejected} negative checks")
