# Small Trader · Merchant assistant

[Web review #153](https://github.com/Bassamalsaqqa/account/pull/153) · [Tested revision 1a29cf6e](https://github.com/Bassamalsaqqa/account/commit/1a29cf6e7cb138e50975ab7ea06d7c9f95e45809) · [Runner and synthetic fixture](https://github.com/Bassamalsaqqa/account/tree/dd28ff112627112fa08e13c6258fe3f6a21854c6) · [Hosted run](https://github.com/Bassamalsaqqa/account/actions/runs/52689863936)

The browser completed **146 checks across six sessions**. All sessions used the built Laravel application, an isolated MariaDB database, a synthetic shop and a temporary HTTPS endpoint on loopback. Four sessions saved a corrected customer record and found the revised code on the actual customer page after reload. The two 320 px sessions cancelled instead. Each session tested the dashboard dialog, Escape, required fields, editing and renewed review. No live records, paid calls or messages were used.

The 320 px workspace used 200% root text size. The opening dashboard dialog used the default size. The colored mask covers the disposable login address in the desktop shell.

| Language | Viewport | Checks | Images in order |
|---|---|---|---|
| EN | 1363 × 936 | 25 | [dashboard-dialog](frames/dashboard-dialog__en__1363x936.png) · [workspace](frames/workspace__en__1363x936.png) · [required](frames/required__en__1363x936.png) · [filled](frames/filled__en__1363x936.png) · [review](frames/review__en__1363x936.png) · [revised](frames/revised__en__1363x936.png) · [saved](frames/saved__en__1363x936.png) |
| EN | 390 × 844 | 25 | [dashboard-dialog](frames/dashboard-dialog__en__390x844.png) · [workspace](frames/workspace__en__390x844.png) · [required](frames/required__en__390x844.png) · [filled](frames/filled__en__390x844.png) · [review](frames/review__en__390x844.png) · [revised](frames/revised__en__390x844.png) · [saved](frames/saved__en__390x844.png) |
| EN | 320 × 740 | 23 | [dashboard-dialog](frames/dashboard-dialog__en__320x740.png) · [workspace](frames/workspace__en__320x740.png) · [required](frames/required__en__320x740.png) · [filled](frames/filled__en__320x740.png) · [review](frames/review__en__320x740.png) · [revised](frames/revised__en__320x740.png) |
| AR | 1363 × 936 | 25 | [dashboard-dialog](frames/dashboard-dialog__ar__1363x936.png) · [workspace](frames/workspace__ar__1363x936.png) · [required](frames/required__ar__1363x936.png) · [filled](frames/filled__ar__1363x936.png) · [review](frames/review__ar__1363x936.png) · [revised](frames/revised__ar__1363x936.png) · [saved](frames/saved__ar__1363x936.png) |
| AR | 390 × 844 | 25 | [dashboard-dialog](frames/dashboard-dialog__ar__390x844.png) · [workspace](frames/workspace__ar__390x844.png) · [required](frames/required__ar__390x844.png) · [filled](frames/filled__ar__390x844.png) · [review](frames/review__ar__390x844.png) · [revised](frames/revised__ar__390x844.png) · [saved](frames/saved__ar__390x844.png) |
| AR | 320 × 740 | 23 | [dashboard-dialog](frames/dashboard-dialog__ar__320x740.png) · [workspace](frames/workspace__ar__320x740.png) · [required](frames/required__ar__320x740.png) · [filled](frames/filled__ar__320x740.png) · [review](frames/review__ar__320x740.png) · [revised](frames/revised__ar__320x740.png) |

## Limits of this run

This is a scoped test of customer creation. The successful assertions do not establish full accessibility or product acceptance. The review, revision and save steps kept the record heading focused and unobscured at the center. The editing step returned keyboard focus to the record heading. The displayed clocks matched Asia/Hebron and the measured checkbox labels were at least 44 by 44 CSS pixels. These captures do not verify other assistant workflows, WhatsApp, physical devices or independent merchant use.

[Detailed checks and control measurements](results.json) · [Runtime and build manifest digest](runtime.txt) · [File digests](SHA256SUMS)
