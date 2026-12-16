# Historical verification

The November 7 release candidate screenshots and agent reports are historical evidence. Retrieve them from the original Git tree in an empty directory and check each file against the retained manifest.

```sh
root=$(git rev-parse --show-toplevel)
dest=$(mktemp -d)
git -C "$root" archive 4430e39db7bc0f964c38926f3ba8272522df97ca docs/evidence/release-candidate-20261107 | tar -x -C "$dest"
(cd "$dest" && sha256sum -c "$root/docs/evidence/20261107.sha256")
```

Use the [governing scoreboard](https://github.com/Bassamalsaqqa/account/issues/112#issuecomment-7373955277) for current release status.
