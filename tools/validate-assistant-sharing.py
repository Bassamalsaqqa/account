"""Offline checks for the synthetic sharing profile and its recovery transcripts."""
from datetime import date, datetime, timedelta
from decimal import Decimal
from hashlib import sha256
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker, ValidationError

from assistant_wire import mutate, parse, require


folder = Path(__file__).resolve().parents[1] / "contracts/assistant/sharing/v1"
manifest = (folder / "manifest.sha256").read_bytes()
expected = "07d59cf78707f4dc29380ec4d7c8df6f2ca2997ac68dfb82ac0efcaf74245e19"
require(sha256(manifest).hexdigest() == expected, "Sharing manifest mismatch")
files = ["README.md", "examples.json", "sharing.json"]
require(manifest == "".join(f"{sha256((folder / f).read_bytes()).hexdigest()}  {f}\n" for f in files).encode(),
        "Sharing source mismatch")
schema = parse((folder / "sharing.json").read_bytes())
examples = parse((folder / "examples.json").read_bytes())
Draft202012Validator.check_schema(schema)
operations = schema["x-operations"]
require(set(operations) == set(examples) == {"capabilities", "review", "approve", "status"}, "Operations")
validators = {(op, side): Draft202012Validator(ref | {"$defs": schema["$defs"]}, format_checker=FormatChecker())
              for op, sides in operations.items() for side, ref in sides.items()}


def instant(value):
    return datetime.strptime(value, "%Y-%m-%dT%H:%M:%SZ")


def snapshot(body):
    start, end = (date.fromisoformat(body[k]) for k in ("from", "to"))
    created = instant("2026-02-01T09:00:00Z")
    require(0 <= (end - start).days < 366 and end <= created.date(), "Period")
    expiry = instant(body["review_expires_at"])
    require(instant(body["issued_at"]) <= created < expiry <= instant(body["expires_at"]), "Expiry")
    require(expiry - created <= timedelta(minutes=5), "Review lifetime")
    require(body["party_id"] == body["party"]["id"], "Customer mismatch")
    require(len({body[k]["id"] for k in ("company", "actor", "party")}) == 3, "Identity overlap")
    codes = [item["currency"] for item in body["currencies"]]
    require(codes == sorted(set(codes)), "Currency order or duplicate")
    require(sum(len(item["rows"]) for item in body["currencies"]) <= 100, "Too many rows")
    for item in body["currencies"]:
        balance = Decimal(item["opening"])
        previous = body["from"]
        for row in item["rows"]:
            require(previous <= row["date"] <= body["to"], "Row date")
            previous = row["date"]
            balance += Decimal(row["debit"]) - Decimal(row["credit"])
            require(balance == Decimal(row["balance"]), "Running balance")
        require(balance == Decimal(item["closing"]), "Closing")
        for column in ("debit", "credit"):
            require(sum(Decimal(row[column]) for row in item["rows"]) == Decimal(item[column + "s"]), "Sum")


def exchange(op, request, response):
    validators[op, "request"].validate(request)
    validators[op, "response"].validate(response)
    require(all(response[k] == v for k, v in request.items() if k != "approved"), "Echo")
    require(response["company"]["id"] != response["actor"]["id"], "Identity overlap")
    if op == "review":
        snapshot(response)
    if op in ("approve", "status"):
        review = reviews.get(request["review_ref"])
        require(review and request["request_key"] not in reviews, "Review reference or approval key")
        for k in ("company", "actor", "review_digest", "share_id", "channel", "scope"):
            require(response[k] == review[k], "Proof mismatch")
        if response["simulated_at"]:
            require(review["issued_at"] <= response["simulated_at"] < review["review_expires_at"], "Simulation time")


reviews = {x["request"]["request_key"]: x["response"] for x in examples["review"]}
require(len(reviews) == len(examples["review"]), "Repeated review")
rejected = checked = 0


def refuse(op, pair):
    global rejected
    try:
        exchange(op, **pair)
    except (ValidationError, ValueError):
        rejected += 1
        return
    raise ValueError(f"Accepted invalid {op} exchange")


for op, pairs in examples.items():
    require(pairs and set(operations[op]) == {"request", "response"}, "Missing exchange")
    for pair in pairs:
        exchange(op, **pair)
        checked += 1
        for side, body in pair.items():
            for key in body:
                refuse(op, pair | {side: {k: v for k, v in body.items() if k != key}})
            for key in ("protocol_version", "sharing_version", "password", "url"):
                refuse(op, mutate(pair, side + "." + key, 2))
            for key in ("company", "actor", "party"):
                if key in body:
                    refuse(op, mutate(pair, side + "." + key + ".private", True))

require({r["locale"] for r in reviews.values()} == {"en", "ar"}, "Locales")
require({x["response"]["available"] for x in examples["capabilities"]} == {True, False}, "Discovery")
for review in reviews.values():
    require(any(c["response"]["available"] and all(c["response"][k] == review[k] for k in ("actor", "company"))
                for c in examples["capabilities"]), "Scope unavailable")
statuses = examples["status"]
require({x["request"]["review_ref"] for x in statuses} == set(reviews), "Recovery coverage")
require(len({x["request"]["request_key"] for x in statuses}) == len(statuses), "Reused approval key")
require({x["response"]["state"] for x in statuses} == {"simulated", "not_simulated"}, "Outcomes")
require(examples["approve"] == [x | {"request": x["request"] | {"approved": True}}
                                for x in statuses if x["response"]["state"] == "simulated"], "Recovery mismatch")

pair = examples["review"][0]
currencies = pair["response"]["currencies"]
require(len(currencies) == 2, "Two-currency example")
for path, value in [
    ("recipient", "+123456789"), ("review_digest", "sha256:" + "A" * 64),
    ("review_expires_at", "2026-02-01T09:05:01Z"), ("issued_at", "2026-02-01T09:00:00.000Z"),
    ("party.id", pair["response"]["actor"]["id"]), ("party_code", "changed"),
    ("currencies", []), ("currencies", currencies[::-1]), ("currencies", currencies * 2),
    ("currencies.0.rows", currencies[0]["rows"][:1] * 100),
    ("currencies.1.rows", currencies[0]["rows"] * 50),
    ("currencies.0.rows.0.date", "2025-12-31"), ("currencies.0.rows.0.number", "x" * 121),
    ("currencies.0.rows.0.balance", "9.90"), ("currencies.0.rows.0.note", "private"),
    ("currencies.0.debits", "10.02"), ("currencies.0.credits", "-1.00"),
    ("currencies.1.closing", "9007199254740993.00"), ("currencies.0.extra", True),
]:
    refuse("review", mutate(pair, "response." + path, value))
for amount in ("-0.00", "01.00", "0.001", "1.00\n", "1000000000000000000.00", 1):
    refuse("review", mutate(pair, "response.currencies.0.opening", amount))
for op, path, value in [
    ("capabilities", "response.available", 1), ("review", "request.party_id", None),
    ("review", "request.request_key", "00000000-0000-4000-8000-00000000000A"),
    ("approve", "request.approved", False), ("status", "request.approved", True),
    ("status", "response.simulated_at", None), ("status", "response.state", "not_simulated"),
]:
    refuse(op, mutate(examples[op][0], path, value))
for field in ("review_digest", "share_id", "review_ref"):
    wrong = statuses[1]["request"][field]
    refuse("status", {side: body | {field: wrong} for side, body in statuses[0].items()})
print(f"Sharing v1: {checked} exchanges checked, {rejected} invalid exchanges rejected")
