# Historical verification

The November 7 release candidate screenshots and agent reports are historical evidence. Retrieve them from the original Git tree in an empty directory and check each file against the retained manifest.

```sh
root=$(git rev-parse --show-toplevel)
dest=$(mktemp -d)
git -C "$root" archive 4430e39db7bc0f964c38926f3ba8272522df97ca docs/evidence/release-candidate-20261107 | tar -x -C "$dest"
(cd "$dest" && sha256sum -c "$root/docs/evidence/20261107.sha256")
```

Use the [governing scoreboard](https://github.com/Bassamalsaqqa/account/issues/112#issuecomment-7373955277) for current release status.

## Operator, subscription, settlement and interface history

The [milestone manifest](milestones.sha256) preserves the October platform access correction, manual billing decisions and original acceptance, FIN-1 posting review the November 7 handoff and the mobile contract correction and V1/V2 review evidence at b1.5. For active instructions use [support and billing](../PLATFORM_SUPPORT_VIEW.md), [workflow rules](../UI_WORKFLOW_RULES.md) and [reopening](../CONTROLLED_RELEASE_CHECKLIST.md).

```bash
root=$(git rev-parse --show-toplevel)
dest=$(mktemp -d)
cut -c67- "$root/docs/evidence/milestones.sha256" | xargs -d '\n' git -C "$root" archive 9fcea74361470aeabd02a8ff7429ac1bd6ccabcb -- | tar -x -C "$dest"
(cd "$dest" && sha256sum -c "$root/docs/evidence/milestones.sha256")
```
