#!/usr/bin/env bash
# Recompute the source tree without checking out or updating either branch.
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
cd "$here"
sha256sum -c SHA256SUMS
sed 's|^$| |' vendor.patch | sha256sum | grep -Fqx '8a999cea389320c07fc38024ff364221b5ed014c1b38898858582036f3d4a5b0  -'
cd "$(git rev-parse --show-toplevel)"
tmp=$(mktemp -d)
trap 'rm -f "$tmp/index" "$tmp/index.lock"; rmdir "$tmp"' EXIT
raw=$(git merge-tree --write-tree 2e0d716dfff71545d5afe1d3d635efc492f5d2ca f535b35a69edd72a0530731c1c6d11a0a714c78e)
test "$raw" = 2ae79c824f8ae6121781a66410eff9a984b9f7b4
export GIT_INDEX_FILE="$tmp/index"
git read-tree "$raw"
git apply --cached "$here/vendor.patch"
tree=$(git write-tree)
test "$tree" = d74af9b1a6d4bb779ec30654dbc41ec211cf9336
test "$(git rev-parse "$tree:contracts/assistant")" = 2d3dfd679d6c91d63caa8a75a0adce1b6608f249
printf 'Account source verified %s\n' "$tree"
