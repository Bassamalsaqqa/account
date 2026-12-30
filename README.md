# Small Trader · Merchant assistant

[Web review #153](https://github.com/Bassamalsaqqa/account/pull/153) · [Tested revision 3b68a1ee](https://github.com/Bassamalsaqqa/account/commit/3b68a1eeba1791d962e03fc6c35564522cbd7e3b) · [Runner and synthetic fixture](https://github.com/Bassamalsaqqa/account/tree/23a4a91fe07a01bbaef3e90bfb3f26783294d3d3) · [Hosted run](https://github.com/Bassamalsaqqa/account/actions/runs/52649877276)

The browser completed **100 checks across six sessions**. All sessions used the built Laravel application, an isolated MariaDB database, a synthetic shop and a temporary HTTPS endpoint on loopback. Four sessions saved a corrected customer record and found the revised code on the actual customer page after reload. The two 320 px sessions cancelled instead. Each session tested the dashboard dialog, Escape, required fields, editing and renewed review. No live records, paid calls or messages were used.

The 320 px workspace used 200% root text size. The opening dashboard dialog used the default size. The colored mask covers the disposable login address in the desktop shell.

| Language | Viewport | Checks | Images in order |
|---|---|---|---|
| EN | 1363 × 936 | 17 | [dashboard-dialog](frames/dashboard-dialog__en__1363x936.png) · [workspace](frames/workspace__en__1363x936.png) · [required](frames/required__en__1363x936.png) · [filled](frames/filled__en__1363x936.png) · [review](frames/review__en__1363x936.png) · [revised](frames/revised__en__1363x936.png) · [saved](frames/saved__en__1363x936.png) |
| EN | 390 × 844 | 17 | [dashboard-dialog](frames/dashboard-dialog__en__390x844.png) · [workspace](frames/workspace__en__390x844.png) · [required](frames/required__en__390x844.png) · [filled](frames/filled__en__390x844.png) · [review](frames/review__en__390x844.png) · [revised](frames/revised__en__390x844.png) · [saved](frames/saved__en__390x844.png) |
| EN | 320 × 740 | 16 | [dashboard-dialog](frames/dashboard-dialog__en__320x740.png) · [workspace](frames/workspace__en__320x740.png) · [required](frames/required__en__320x740.png) · [filled](frames/filled__en__320x740.png) · [review](frames/review__en__320x740.png) · [revised](frames/revised__en__320x740.png) |
| AR | 1363 × 936 | 17 | [dashboard-dialog](frames/dashboard-dialog__ar__1363x936.png) · [workspace](frames/workspace__ar__1363x936.png) · [required](frames/required__ar__1363x936.png) · [filled](frames/filled__ar__1363x936.png) · [review](frames/review__ar__1363x936.png) · [revised](frames/revised__ar__1363x936.png) · [saved](frames/saved__ar__1363x936.png) |
| AR | 390 × 844 | 17 | [dashboard-dialog](frames/dashboard-dialog__ar__390x844.png) · [workspace](frames/workspace__ar__390x844.png) · [required](frames/required__ar__390x844.png) · [filled](frames/filled__ar__390x844.png) · [review](frames/review__ar__390x844.png) · [revised](frames/revised__ar__390x844.png) · [saved](frames/saved__ar__390x844.png) |
| AR | 320 × 740 | 16 | [dashboard-dialog](frames/dashboard-dialog__ar__320x740.png) · [workspace](frames/workspace__ar__320x740.png) · [required](frames/required__ar__320x740.png) · [filled](frames/filled__ar__320x740.png) · [review](frames/review__ar__320x740.png) · [revised](frames/revised__ar__320x740.png) |

## Limits of this run

This is a scoped test of customer creation. The successful assertions do not establish full accessibility or product acceptance. Focus was outside the assistant region following a revised review and a save. Review those transitions, the visible area at large text sizes, the effective target of the small input and how the expiry time reads in each language. These captures do not verify other assistant workflows, WhatsApp, physical devices or independent merchant use.

[Detailed checks and control measurements](results.json) · [Runtime and build manifest digest](runtime.txt) · [File digests](SHA256SUMS)
