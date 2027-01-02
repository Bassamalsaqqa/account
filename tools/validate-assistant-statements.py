"""Check the frozen statements profile and its synthetic, unchanged-ledger examples offline."""
from datetime import date, datetime
from decimal import Decimal
from hashlib import sha256
from pathlib import Path
from zoneinfo import ZoneInfo

from jsonschema import Draft202012Validator, FormatChecker

from assistant_wire import mutate, parse, require


folder = Path(__file__).resolve().parents[1] / "contracts/assistant/statements/v1"
expected = "024c7361aa47cb1122e121a245a0119d3644da8d34f61d29d19af53992a21bc6"
manifest = (folder / "manifest.sha256").read_bytes()
require(sha256(manifest).hexdigest() == expected, "Statements manifest mismatch")
files = ["README.md", "examples.json", "statements.json"]
require(manifest == "".join(f"{sha256((folder / f).read_bytes()).hexdigest()}  {f}\n" for f in files).encode(),
        "Statements source mismatch")
schema = parse((folder / "statements.json").read_bytes())
examples = parse((folder / "examples.json").read_bytes())
Draft202012Validator.check_schema(schema)
operations = schema["x-operations"]
require(set(operations) == set(examples) == {"capabilities", "read"}, "Wrong operation set")
validators = {}
checked = rejected = 0


def refuse(verb, side, body):
    global rejected
    require(not validators[verb, side].is_valid(body), f"Accepted invalid {verb} {side}")
    rejected += 1


for verb, sides in operations.items():
    require(set(sides) == {"request", "response"} and examples[verb], "Missing exchanges")
    for side, ref in sides.items():
        validator = Draft202012Validator(ref | {"$defs": schema["$defs"]}, format_checker=FormatChecker())
        validators[verb, side] = validator
        for exchange in examples[verb]:
            require(set(exchange) == set(sides), "Wrong exchange keys")
            body = exchange[side]
            validator.validate(body)
            checked += 1
            for key in body:
                refuse(verb, side, {k: v for k, v in body.items() if k != key})
            for key in ("protocol_version", "statement_version", "grant"):
                refuse(verb, side, body | {key: 2})
            if side == "response":
                require(body["company"]["id"] != body["actor"]["id"], "Overlapping scope")
                for key in ("actor", "company", "party", "summary"):
                    if body.get(key):
                        refuse(verb, side, mutate(body, key + ".private", True))


def check_page(exchange):
    request, result = exchange["request"], exchange["response"]
    for key, value in request.items():
        if key == "party_id":
            require(value is None or value == result["party"]["id"], "Wrong party")
        else:
            require(result[key] == value, "Request mismatch")
    require(len({result[k]["id"] for k in ("party", "company", "actor")}) == 3, "Overlapping identities")
    require(any(all(cap["response"][k] == result[k] for k in ("actor", "company"))
                and result["metric"] in cap["response"]["metrics"] for cap in examples["capabilities"]),
            "Missing matching discovery")
    start, end = (date.fromisoformat(result[k]) for k in ("from", "to"))
    today = datetime.fromisoformat(result["as_of"].replace("Z", "+00:00")).astimezone(
        ZoneInfo(result["timezone"])).date()
    require(0 <= (end - start).days < 366 and end <= today, "Invalid period")
    rows = result["rows"]
    offset = (result["page"] - 1) * 5
    require(len(rows) == max(0, min(5, result["total"] - offset)), "Wrong page size")
    dates = [row["date"] for row in rows]
    require(dates == sorted(dates) and all(result["from"] <= day <= result["to"] for day in dates),
            "Invalid row dates")
    summary = result["summary"]
    if summary is None:
        require(result["total"] == 0 and not rows, "Missing summary")
        return
    sign = 1 if result["metric"] == "customers.statement" else -1
    balance = Decimal(summary["opening"]) if offset == 0 else None
    debits, credits = Decimal(summary["debits"]), Decimal(summary["credits"])
    closing = Decimal(summary["closing"])
    require(closing == Decimal(summary["opening"]) + sign * (debits - credits), "Wrong closing")
    for row in rows:
        if balance is not None:
            require(Decimal(row["balance"]) == balance + sign * (Decimal(row["debit"]) - Decimal(row["credit"])),
                    "Wrong running balance")
        balance = Decimal(row["balance"])
    if offset + len(rows) == result["total"] and balance is not None:
        require(balance == closing, "Wrong last balance")
    for column in ("debit", "credit"):
        subtotal = sum(Decimal(row[column]) for row in rows)
        total = Decimal(summary[column + "s"])
        require(subtotal == total if len(rows) == result["total"] else subtotal <= total, "Wrong column sum")


reads = examples["read"]
require(len({item["request"]["request_key"] for item in reads}) == len(reads), "Repeated request key")
for item in reads:
    check_page(item)

# Only this fixture has a known unchanged ledger. Live pages are independent reads.
first, second, vendor, empty, _, carried = reads
a, b = first["response"], second["response"]
for key in ("party", "party_code", "actor", "company", "from", "to", "metric", "currency", "summary", "total"):
    require(a[key] == b[key], "Fixture continuation drift")
require(a["page"] == 1 and b["page"] == 2 and a["as_of"] < b["as_of"], "Missing fresh continuation")
require(a["rows"][-1]["date"] <= b["rows"][0]["date"], "Page order drift")
for col in ("debit", "credit"):
    require(sum(Decimal(row[col]) for row in a["rows"] + b["rows"]) == Decimal(a["summary"][col + "s"]),
            "Fixture period sum drift")
require(empty["response"]["summary"] is None and carried["response"]["summary"] and
        carried["response"]["total"] == 0, "Missing empty and carry cases")

cap = examples["capabilities"][0]["response"]
for metrics in (cap["metrics"][::-1], cap["metrics"] * 2, ["other"]):
    refuse("capabilities", "response", cap | {"metrics": metrics})
for key, values in {
    "party_code": ["", " x", "x ", "a\u061cb", "a\u202eb", "a\x80b", "x" * 65],
    "page": [0, 2, 10001, True], "currency": ["usd", "USD\n", "US", "UＳD"],
    "request_key": ["11111111-2222-3333-8444-000000000001"], "party_id": ["8" * 26],
    "from": ["2023-02-29", "2024-1-01"], "metric": ["sales.statement"],
}.items():
    for value in values:
        refuse("read", "request", first["request"] | {key: value})
for key, values in {
    "rows.0.number": [" a", "a\n", "a\u2067b", "x" * 121], "rows.0.description": ["private"],
    "rows.0.type": ["purchase", "other"], "rows": [a["rows"] * 2],
    "summary.opening": ["-0.00", "01.00", "١.٠٠", "100000000000000.00", "1.0", "1.000", 1],
    "rows.0.credit": ["-1.00"], "summary": [None], "total": [-1, 50001],
    "as_of": ["2025-01-02T25:00:00Z", "2025-01-02T12:00:00+00:00"], "timezone": ["", "x" * 65],
}.items():
    for value in values:
        refuse("read", "response", mutate(a, key, value))
refuse("read", "response", mutate(vendor["response"], "rows.0.type", "invoice"))

for bad in (
    mutate(second, "request.party_id", a["actor"]["id"]),
    mutate(first, "response.party.id", a["company"]["id"]),
    mutate(first, "response.currency", "USD"),
    mutate(first, "response.rows.0.date", "2024-03-01"),
    mutate(first, "response.rows.0.date", "2023-12-31"),
    mutate(first, "response.rows.0.balance", "0.00"),
    mutate(first, "response.summary.closing", "0.00"),
    mutate(vendor, "response.summary.closing", "5.50"),
    mutate(first, "response.total", 4),
    mutate(first, "response.as_of", "2024-12-29T12:00:00Z"),
    mutate(mutate(first, "request.from", "2023-12-31"), "response.from", "2023-12-31"),
):
    try:
        check_page(bad)
    except ValueError:
        rejected += 1
    else:
        raise ValueError("Accepted contradictory statement")
print(f"Assistant statements {expected}: {len(operations)} operations, {checked} messages, {rejected} negative checks")
