# Invoice creation with compression enabled

Candidate `105e0d29eff4311727d5a18cd9a112a053272b7f` and baseline `6a5656ecc33d4a7855edc20b84f5c6808099fd7d`. [Hosted run](https://github.com/Bassamalsaqqa/account/actions/runs/52713323916) and [reproduction code](https://github.com/Bassamalsaqqa/account/tree/b9fcdd71a90e41079d4fc536965bad94dac4410e). [All resource observations](profile.json).

Each row shows medians over 20 trials per build on the same standard Ubuntu runner with synthetic records. Ready time includes the initial form. Cold transfer is the sum of browser transferSize including the reported header allowance. Warm reloads retain the hashed assets. No live service or device is measured.

| Language and width | Build | Cold ms | Warm ms | Cold bytes | Warm bytes | HTML | CSS | App JS | Fonts | Livewire | Requests |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| AR 390 | baseline | 245 | 216 | 570458 | 29919 | 28802 | 24192 | 30689 | 223000 | 262659 | 8 |
| AR 390 | candidate | 262 | 213 | 578662 | 29742 | 28627 | 31819 | 31441 | 223000 | 262659 | 8 |
| AR 1363 | baseline | 245 | 203 | 646695 | 29920 | 28803 | 24192 | 30689 | 299236 | 262659 | 9 |
| AR 1363 | candidate | 261 | 232 | 654898 | 29741.5 | 28627.5 | 31819 | 31441 | 299236 | 262659 | 9 |
| EN 390 | baseline | 245 | 218 | 568991 | 28451.5 | 27335 | 24192 | 30689 | 223000 | 262659 | 8 |
| EN 390 | candidate | 261 | 220 | 577198 | 28278 | 27163 | 31819 | 31441 | 223000 | 262659 | 8 |
| EN 1363 | baseline | 245 | 208 | 645226 | 28447.5 | 27333.5 | 24192 | 30689 | 299236 | 262659 | 9 |
| EN 1363 | candidate | 261 | 231 | 653434 | 28278 | 27163 | 31819 | 31441 | 299236 | 262659 | 9 |

CSS and application JavaScript used gzip level 6. The invoice HTML was compressed by the loopback server. Both arms transferred the same uncompressed Livewire runtime and already compressed fonts. The table includes the favicon in cold bytes. Individual medians need not sum exactly to the median total.

Separate the additional bytes from timing variation. The linked [uncompressed run](../) uses a different runner, so these numbers do not estimate a production speedup.
