"""Check the pinned Account alias examples, including Unicode names, offline."""
from hashlib import sha256
from pathlib import Path
from unicodedata import category, normalize

from jsonschema import Draft202012Validator, FormatChecker

from assistant_wire import parse, require

folder = Path(__file__).resolve().parents[1] / "contracts/assistant/aliases/v1"
manifest = (folder / "manifest.sha256").read_bytes()
require(sha256(manifest).hexdigest() == "0b7da4e91314fae8d0888bf7384bc61c8fcd8846e2dfa23cb374554f3f95e48f",
        "Alias manifest mismatch")
files = ["README.md", "aliases.json", "examples.json"]
require(manifest == "".join(f"{sha256((folder / f).read_bytes()).hexdigest()}  {f}\n" for f in files).encode(),
        "Alias source mismatch")
schema = parse((folder / "aliases.json").read_bytes())
examples = parse((folder / "examples.json").read_bytes())
formats = FormatChecker()


# Python re lacks the Unicode property escapes used by Account and the Android validator.
@formats.checks("customer-nickname")
def valid(value):
    if not isinstance(value, str):
        return True
    if not value or normalize("NFC", value) != value or category(value[0])[0] != "L":
        return False
    separator = False
    for char in value:
        point = ord(char)
        if (point in (0x34F, 0x115F, 0x1160, 0x3164, 0xFFA0, 0x180F) or 0x180B <= point <= 0x180D or
                0xFE00 <= point <= 0xFE0F or 0xE0100 <= point <= 0xE01EF):
            return False
        kind = category(char)
        if separator and kind[0] != "L" and kind != "Nd":
            return False
        separator = char in " -"
        if not separator and kind[0] not in "LM" and kind != "Nd":
            return False
    return not separator


name = schema["$defs"]["Nickname"]
del name["pattern"]
name["format"] = "customer-nickname"
require(set(examples) == set(schema["x-operations"]) == {"lookup", "remember", "forget"}, "Missing operation")
for verb, cases in examples.items():
    require(cases, "Missing alias cases")
    for case in cases:
        for side in ("request", "response"):
            wire = {"$defs": schema["$defs"], **schema["x-operations"][verb][side]}
            Draft202012Validator.check_schema(wire)
            validator = Draft202012Validator(wire, format_checker=formats)
            validator.validate(case[side])
            require(not validator.is_valid(dict(case[side], extra=1)), "Open alias object")
        require(case["request"]["request_key"] == case["response"]["request_key"], "Unbound request")
        if verb == "lookup":
            require(case["request"]["nickname"] == case["response"]["nickname"], "Unbound nickname")
            require(not case["response"]["match"] or case["response"]["revision"], "Unbound match")
