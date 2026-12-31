"""Verify opt-in current status against the frozen original receipt actions."""
from hashlib import sha256
from pathlib import Path

from assistant_wire import parse, require

root = Path(__file__).resolve().parents[1] / "contracts/assistant"
folder = root / "receipt_lifecycle/v1"
manifest = (folder / "manifest.sha256").read_bytes()
require(sha256(manifest).hexdigest() == "5292c72fbe33cec2c29917518760c1c745b8718c161d41689d986ed7a68b6319", "Lifecycle manifest drift")
require(manifest == "".join(f"{sha256((folder / f).read_bytes()).hexdigest()}  {f}\n"
                            for f in ["README.md", "lifecycle.json"]).encode(), "Lifecycle source drift")
contract = parse((folder / "lifecycle.json").read_bytes())
for profile, rule in contract["profiles"].items():
    cases = parse((root / profile / "v1/examples.json").read_bytes())
    require(all(verb in cases for verb in contract["verbs"]), "Missing receipt operation")
    require(any(item["response"]["kind"] == "record_result" and item["response"]["action"] == rule["action"]
                for item in cases["confirm"]), "Unknown receipt action")
print("Receipt lifecycle verified against four frozen profiles")
