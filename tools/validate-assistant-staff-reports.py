"""Offline checks for the synthetic staff reports profile. No application runtime."""
from datetime import date, datetime
from decimal import Decimal
from hashlib import sha256
from pathlib import Path
from zoneinfo import ZoneInfo

from jsonschema import Draft202012Validator, FormatChecker

from assistant_wire import mutate, parse, require


folder = Path(__file__).resolve().parents[1] / "contracts/assistant/staff_reports/v1"
expected = "d1238eece450ab7c1422d8c265f7f6ded21603f8da3d8cddf8a51ae28c4bd9ee"
manifest = (folder / "manifest.sha256").read_bytes()
require(sha256(manifest).hexdigest() == expected, "Staff reports manifest mismatch")
files = ["README.md", "examples.json", "staff_reports.json"]
require(manifest == "".join(f"{sha256((folder / f).read_bytes()).hexdigest()}  {f}\n" for f in files).encode(),
        "Staff reports source mismatch")
schema = parse((folder / "staff_reports.json").read_bytes())
examples = parse((folder / "examples.json").read_bytes())
Draft202012Validator.check_schema(schema)
operations = schema["x-operations"]
require(set(operations) == set(examples) == {"capabilities", "search", "read"}, "Wrong operations")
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
            for key in ("protocol_version", "staff_report_version", "statement_version", "internal_id"):
                refuse(verb, side, body | {key: 2})
            for key in ("actor", "company", "party", "summary", "matches", "rows"):
                if body.get(key):
                    path = key + (".0" if isinstance(body[key], list) else "")
                    for field in ("notes", "contact", "default_salary", "internal_id"):
                        refuse(verb, side, mutate(body, path + "." + field, "private"))


def verify(exchange, discovery, selected=None):
    request, reply = exchange["request"], exchange["response"]
    require(discovery["metrics"] == ["payroll.statement"], "Unavailable metric")
    for key in ("actor", "company"):
        require(reply[key] == discovery[key], "Stale scope")
    for key, value in request.items():
        if key != "party_id":
            require(reply[key] == value, "Stale echo")
    people = reply["matches"] if "matches" in reply else [reply["party"]]
    ids = [p["id"] for p in people + [reply["actor"], reply["company"]]]
    require(len(ids) == len(set(ids)), "Overlapping identities")
    if "matches" in reply:
        codes = [p["code"] for p in people]
        require(codes == sorted(set(codes)), "Ambiguous or unordered codes")
        for person in people:
            require(any(person[k].startswith(request["query"]) for k in ("code", "label")), "Wrong prefix")
        return

    if selected:
        require(request["party_id"] == selected["id"] and
                reply["party"] | {"code": request["party_code"]} == selected, "Stale selection")
    if request["party_id"] is not None:
        require(request["party_id"] == reply["party"]["id"], "Wrong employee")
    start, end = (date.fromisoformat(reply[k]) for k in ("from", "to"))
    today = datetime.fromisoformat(reply["as_of"].replace("Z", "+00:00")).astimezone(
        ZoneInfo(reply["timezone"])).date()
    require(0 <= (end - start).days < 366 and end <= today, "Invalid period")
    remaining = reply["total"] - (reply["page"] - 1) * 5
    require(remaining > 0 or reply["page"] == 1, "Empty tail")
    rows = reply["rows"]
    require(len(rows) == min(5, remaining), "Wrong page size")
    dates = [row["date"] for row in rows]
    require(dates == sorted(dates) and all(reply["from"] <= day <= reply["to"] for day in dates),
            "Invalid row dates")
    for row in rows:
        amount = Decimal(row["amount"])
        reversal = row["type"].endswith("_reversal")
        require((amount < 0 if reversal else amount > 0) or
                (amount == 0 and row["type"] in ("salary_entry", "salary_entry_reversal")), "Wrong sign")


en, ar, disabled = [x["response"] for x in examples["capabilities"]]
search, arabic, literal = examples["search"]
first, second, offset, direct = examples["read"]
keys = [x["request"]["request_key"] for x in examples["search"] + examples["read"]]
require(len(set(keys)) == len(keys), "Repeated claim")
for exchange, cap in ((search, en), (arabic, ar), (literal, en)):
    verify(exchange, cap)
choice = search["response"]["matches"][0]
verify(first, en, choice)
verify(second, en, choice)
verify(offset, ar, arabic["response"]["matches"][0])
verify(direct, en)
a, b = first["response"], second["response"]
for key in ("party", "party_code", "actor", "company", "from", "to", "metric", "currency", "summary", "total"):
    require(a[key] == b[key], "Fixture continuation drift")
require(a["page"] == 1 and b["page"] == 2 and a["as_of"] < b["as_of"] and
        a["rows"][-1]["date"] <= b["rows"][0]["date"], "Missing fresh continuation")
require(direct["request"]["party_id"] is None and direct["response"]["total"] == 0 and
        set(direct["response"]["summary"].values()) == {"0.00"}, "Missing direct empty currency case")
require(a["summary"] == {"salary_outstanding": "700.15", "advance_outstanding": "25.50"},
        "Wrong separate fixture balances")

for metrics in (["customers.statement"], en["metrics"] * 2, None):
    refuse("capabilities", "response", en | {"metrics": metrics})
padding = [" x", "x ", "a\n", "a\x80b", "a\u061cb", "a\u200bb", "a\u2028b", "a\u2029b", "a\U000e0020b"]
for query in padding + ["x", "x" * 65]:
    refuse("search", "request", search["request"] | {"query": query})
for path, values in {
    "matches.0.code": padding + ["", "0" * 33], "matches.0.label": padding + ["", "x" * 256],
    "matches.0.id": ["8" * 26], "matches": [[], search["response"]["matches"] * 2], "more": [1],
}.items():
    for value in values:
        refuse("search", "response", mutate(search["response"], path, value))
for key, values in {
    "party_code": padding + ["", "x" * 33], "party_id": ["8" * 26], "page": [0, 2, 10001, True],
    "from": ["2025-02-29"], "currency": ["usd", "USD\n"], "metric": ["vendors.statement"],
    "request_key": ["11111111-2222-3333-8444-000000000001", "AAAAAAAA-2222-4333-8444-000000000001"],
}.items():
    for value in values:
        refuse("read", "request", direct["request"] | {key: value})
bad_amounts = ["-0.00", "01.00", "١.٠٠", "100000000000000.00", "1.0", "1.000", "1.00\n", 1]
for path, values in {
    "rows.0.number": padding + ["x" * 121], "party.label": padding + ["x" * 256],
    "rows.0.type": ["payment", "reversal"], "rows": [a["rows"] * 2], "rows.0.balance": ["1.00"],
    "summary.salary_outstanding": bad_amounts + ["-0.01"], "summary.advance_outstanding": ["-1.00"],
    "summary": [None], "total": [-1, 50001], "rows.0.amount": bad_amounts,
    "as_of": ["2025-01-02T25:00:00Z", "2025-01-02T12:00:00+00:00"], "timezone": ["", "x" * 65],
}.items():
    for value in values:
        refuse("read", "response", mutate(a, path, value))
for page in (a, b):
    for i, row in enumerate(page["rows"]):
        path = f"rows.{i}.amount"
        refuse("read", "response", mutate(page, path, "1.00" if row["type"].endswith("_reversal") else "-1.00"))
        if not row["type"].startswith("salary_entry"):
            refuse("read", "response", mutate(page, path, "0.00"))

# These substitutions still satisfy the individual schemas.
for bad, cap, selection in (
    (first, disabled, choice),
    (mutate(literal, "response.matches", search["response"]["matches"]), en, None),
    (mutate(search, "response.matches.1.id", choice["id"]), en, None),
    (mutate(search, "response.query", "01"), en, None),
    (mutate(search, "response.matches.0.id", en["actor"]["id"]), en, None),
    (mutate(search, "response.matches.0.code", "0099"), en, None),
    (mutate(arabic, "response.matches.0.label", "أخرى"), ar, None),
    (mutate(first, "request.party_id", None), en, choice),
    (mutate(second, "request.party_id", en["actor"]["id"]), en, choice),
    (mutate(first, "response.party.id", direct["response"]["party"]["id"]), en, choice),
    (mutate(first, "response.actor", ar["actor"]), en, choice),
    (mutate(first, "response.party.label", "Changed"), en, choice),
    (mutate(direct, "response.party.id", en["company"]["id"]), en, None),
    (mutate(first, "response.company", ar["company"]), en, choice),
    (mutate(first, "response.request_key", b["request_key"]), en, choice),
    (mutate(first, "response.currency", "ILS"), en, choice),
    (mutate(first, "response.rows.0.date", "2025-01-10"), en, choice),
    (mutate(first, "response.rows.0.date", "2024-12-31"), en, choice),
    (mutate(first, "response.as_of", "2024-12-29T12:00:00Z"), en, choice),
    (mutate(first, "response.total", 4), en, choice),
    (mutate(mutate(second, "response.total", 5), "response.rows", []), en, choice),
):
    verb = "search" if "query" in bad["request"] else "read"
    for side, body in bad.items():
        validators[verb, side].validate(body)
    try:
        verify(bad, cap, selection)
    except ValueError:
        rejected += 1
    else:
        raise ValueError("Accepted contradictory exchange")
print(f"Assistant staff reports {expected}: {len(operations)} operations, {checked} messages, {rejected} negative checks")
