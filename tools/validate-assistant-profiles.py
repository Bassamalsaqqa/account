"""Offline companion checks. Do not resolve network resources or regenerate the pins."""
from hashlib import sha256
import json
from pathlib import Path

from jsonschema import Draft202012Validator, FormatChecker

from assistant_wire import parse, require

root = Path(__file__).resolve().parents[1] / "contracts/assistant"
folder = root / "profiles/v1"
digest = "601d83ac8e2b6a393644e454748682b1d9fd2528a49f1f0dc4bf01eed29d02e8"
manifest = (folder / "manifest.sha256").read_bytes()
require(sha256(manifest).hexdigest() == digest, "Profile manifest mismatch")
names = ["README.md", "examples.json", "profiles.json"]
expected = "".join(f"{sha256((folder / name).read_bytes()).hexdigest()}  {name}\n" for name in names)
require(expected.encode() == manifest, "Profile source mismatch")
base = parse((root / "v1/openapi.json").read_bytes())
profiles = parse((folder / "profiles.json").read_bytes())
fixtures = parse((folder / "examples.json").read_bytes())
verbs = profiles["x-operations"]
require(set(verbs) == set(fixtures), "Missing exchange")
checked = 0
rejected = 0
for name, rows in fixtures.items():
    require(len(rows) > 0, "Missing example")
    for side in ("request", "response"):
        schema = json.loads(json.dumps(verbs[name][side] | {
            "$defs": profiles["$defs"], "components": base["components"],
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
print(f"Assistant profiles {digest}: {len(verbs)} operations, {checked} messages, {rejected} negative checks")
