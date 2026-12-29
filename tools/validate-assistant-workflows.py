"""Offline companion checks. Do not resolve network resources or regenerate the pins."""
from hashlib import sha256
import json
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker

from assistant_wire import parse, require

root = Path(__file__).resolve().parents[1] / "contracts/assistant"
folder = root / "workflows/v1"
digest = "2e28ebd2995c27430da10bd14db396ba9c57ca585af9974a9cf48bf0861cbeb7"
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
