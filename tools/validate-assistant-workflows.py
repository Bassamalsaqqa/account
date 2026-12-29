"""Offline companion checks. Do not resolve network resources or regenerate the pins."""
from hashlib import sha256
import json
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker

from assistant_wire import parse, require

root = Path(__file__).resolve().parents[1] / "contracts/assistant"
folder = root / "workflows/v1"
digest = "c34fe5ae2fe23081323f69f4c886e80bf0ed73e9043da74e47ea952ca518f2e3"
manifest = (folder / "manifest.sha256").read_bytes()
require(sha256(manifest).hexdigest() == digest, "Workflow manifest mismatch")
names = ["README.md", "examples.json", "workflows.json"]
expected = "".join(f"{sha256((folder / name).read_bytes()).hexdigest()}  {name}\n" for name in names)
require(expected.encode() == manifest, "Workflow source mismatch")
base = parse((root / "v1/openapi.json").read_bytes())
workflows = parse((folder / "workflows.json").read_bytes())
fixtures = parse((folder / "examples.json").read_bytes())
verbs = workflows["x-operations"]
require(set(verbs) == set(fixtures), "Missing exchange")
checked = 0
rejected = 0
for name, rows in fixtures.items():
    require(len(rows) > 0, "Missing example")
    for side in ("request", "response"):
        schema = json.loads(json.dumps(verbs[name][side] | {
            "$defs": workflows["$defs"], "components": base["components"],
        }).replace("../../v1/openapi.json#", "#"))
        Draft202012Validator.check_schema(schema)
        validator = Draft202012Validator(schema, format_checker=FormatChecker())
        for row in rows:
            message = row[side]
            validator.validate(message)
            checked += 1
            for bad in [message | {"grant": True}, message | {"protocol_version": 2},
                        *[{k: v for k, v in message.items() if k != key}
                          for key in message if key != "context_ref"]]:
                require(not validator.is_valid(bad), name + " accepted an inconsistent " + side)
                rejected += 1
print(f"Assistant workflows {digest}: {len(verbs)} operations, {checked} messages, {rejected} negative checks")

def fingerprint(payload):
    raw = json.dumps(payload, ensure_ascii=False, separators=(",", ":"), sort_keys=True)
    return "sha256:" + sha256(raw.encode()).hexdigest()


for records in fixtures.values():
    for record in records:
        for side in record.values():
            identifiers = [side[key] for key in ("operation_ref", "request_key", "client_event_id", "lookup_id", "review_ref") if key in side]
            require(len(set(identifiers)) == len(identifiers), "Reused workflow identifiers")
            if "terms" in side:
                require(fingerprint({key: side[key] for key in ("action", "terms")}) == side["review_digest"], "Review drift")
for record in fixtures["confirm"]:
    confirm = record["request"]
    require(fingerprint({k: v for k, v in confirm.items() if k != "payload_digest"}) == confirm["payload_digest"], "Payload drift")
    for key in ("request_key", "client_event_id", "payload_digest", "review_digest", "operation_ref"):
        require(record["response"][key] == confirm[key], "Receipt drift")
