# Merchant assistant · Sales return and customer statement

[Web review #153](https://github.com/Bassamalsaqqa/account/pull/153) · [Tested revision 435099d1](https://github.com/Bassamalsaqqa/account/commit/435099d172fe83b1951be45fa8f368c80722fae0) · [Run 52718731238](https://github.com/Bassamalsaqqa/account/actions/runs/52718731238) · [Assertions and measurements](results.json) · [Checksums](SHA256SUMS)

The application completed 64 checks in four English and Arabic sessions against a synthetic MariaDB shop. The 320 px sessions used 200% root text size. All screenshots are unmodified viewport captures.

Reviewing the return left the transaction untouched. Approving a two-unit return raised stock to 46 units, credited 48.00 ILS and reduced the open invoice from 144.00 to 96.00 ILS without refunding cash. Reloading preserved the same totals. Both pages of the seven-entry customer statement matched the expected rows and balances. The statement closed at 102.21 ILS after 6.21 ILS of additional debits. Changing customers cleared the old results. Reading the statement caused no further posting.

| Language | Viewport | Checks | Captures |
|---|---|---:|---|
| EN | 390 × 844 | 16 | [review](frames/review__en__390x844.png) · [review-effect](frames/review-effect__en__390x844.png) · [saved](frames/saved__en__390x844.png) · [statement-first](frames/statement-first__en__390x844.png) · [statement-next](frames/statement-next__en__390x844.png) · [statement-empty](frames/statement-empty__en__390x844.png) |
| EN | 320 × 740 | 16 | [review](frames/review__en__320x740.png) · [review-effect](frames/review-effect__en__320x740.png) · [saved](frames/saved__en__320x740.png) · [statement-first](frames/statement-first__en__320x740.png) · [statement-next](frames/statement-next__en__320x740.png) · [statement-empty](frames/statement-empty__en__320x740.png) |
| AR | 390 × 844 | 16 | [review](frames/review__ar__390x844.png) · [review-effect](frames/review-effect__ar__390x844.png) · [saved](frames/saved__ar__390x844.png) · [statement-first](frames/statement-first__ar__390x844.png) · [statement-next](frames/statement-next__ar__390x844.png) · [statement-empty](frames/statement-empty__ar__390x844.png) |
| AR | 320 × 740 | 16 | [review](frames/review__ar__320x740.png) · [review-effect](frames/review-effect__ar__320x740.png) · [saved](frames/saved__ar__320x740.png) · [statement-first](frames/statement-first__ar__320x740.png) · [statement-next](frames/statement-next__ar__320x740.png) · [statement-empty](frames/statement-empty__ar__320x740.png) |

The saved result repeats its success text at this revision. At 200% the visible portion of the long review may include part of the next action. The scripted click completed, but these captures do not verify the full focus path with an on-screen keyboard. Independent visual acceptance remains open.
