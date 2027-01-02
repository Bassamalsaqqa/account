#!/usr/bin/env python3
"""Validate the portable Assistant contract. No network or application boot."""
import argparse
from hashlib import sha256
from pathlib import Path

from assistant_policy import check_admission, check_budget
from assistant_sale import check_confirm, check_recovery, check_sale, check_transitions
from assistant_wire import check_messages, parse, require

ROOT = Path(__file__).resolve().parents[1] / "contracts/assistant/v1"


PIN = "49b107fe2a3951c4a4a1f0c55d8d3c8f3db44bd1951d7c423085ab6584f05877"


def manifest(root):
    require(root.is_dir() and not root.is_symlink(), "Invalid contract directory")
    rows = []
    for file in sorted(root.rglob("*")):
        require(not file.is_symlink(), "Links are not contract files")
        if file.is_dir() or file == root / "manifest.sha256":
            continue
        require(file.is_file(), "Invalid file")
        name = file.relative_to(root).as_posix()
        require(name.isascii() and not any(c.isspace() for c in name), "Invalid manifest name")
        rows.append(f"{sha256(file.read_bytes()).hexdigest()}  {name}\n")
    return "".join(rows).encode("ascii")


def verify(root):
    computed = manifest(root)
    require((root / "manifest.sha256").read_bytes() == computed, "Contract file drift")
    require(sha256(computed).hexdigest() == PIN, "Unreviewed manifest")
    print(f"PASS {len(computed.splitlines())} pinned files, sha256:{PIN}")


def load(name):
    return parse((ROOT / f"{name}.json").read_bytes())


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    group = parser.add_mutually_exclusive_group()
    group.add_argument("--print-manifest", action="store_true", help="Print candidate rows only")
    group.add_argument("--peer", type=Path, help="Verify another v1 directory against the same pin")
    args = parser.parse_args()
    if args.print_manifest:
        print(manifest(ROOT).decode("ascii"), end="")
        return
    verify(ROOT)
    if args.peer:
        require(not ROOT.samefile(args.peer), "Peer must be a distinct directory")
        verify(args.peer)
    sale = load("examples/sale")
    other = load("examples/other")
    require(not sale.keys() & other.keys(), "Duplicate example")
    check_admission(load("fixtures/admission"))
    check_budget(load("fixtures/budget"))
    api = load("openapi")
    check_messages(api, {**sale, **other}, load("fixtures/messages"), load("fixtures/negative"))
    states = load("states")
    check_transitions(states, load("fixtures/transitions"))
    check_sale(sale, load("fixtures/inconsistent"))
    check_confirm(sale, load("fixtures/confirmation"))
    check_recovery(api, sale, states, load("fixtures/recovery"))


if __name__ == "__main__":
    main()
