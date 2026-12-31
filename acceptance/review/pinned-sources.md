# Which revision produced these images

This gallery describes Android commit [df5212895cbcd8fd281a008f7858b6ea97dafcc4](https://github.com/Bassamalsaqqa/small-trader-android/commit/df5212895cbcd8fd281a008f7858b6ea97dafcc4), tree 75a4c576769547435146234c30a53fd4036a508c. Its [render manifest](../../main/frames.json), [checks](../../main/checks.json), [revision file](../../main/head) and [94 repeated POS images](../../main/pos-repeat.json) agree. The checks below use the files stored in that Git commit. Later work on the same branch has separate results.

| Source at this revision | Lines | Git blob ID |
|---|---|---|
| [NewSaleScreen.kt](https://github.com/Bassamalsaqqa/small-trader-android/blob/df5212895cbcd8fd281a008f7858b6ea97dafcc4/app/src/main/java/com/example/ui/screens/NewSaleScreen.kt#L240-L271) | 240–271 | 4be54d0bb634bd7672d78dad2db70ab84d9c0dc5 |
| [TraderDialog.kt](https://github.com/Bassamalsaqqa/small-trader-android/blob/df5212895cbcd8fd281a008f7858b6ea97dafcc4/app/src/main/java/com/example/ui/components/TraderDialog.kt#L61-L79) | 61–79 | e6c521fad482f7a21582c4811591eeda18f43fbe |
| [InvoiceReviewScreen.kt](https://github.com/Bassamalsaqqa/small-trader-android/blob/df5212895cbcd8fd281a008f7858b6ea97dafcc4/app/src/main/java/com/example/ui/screens/InvoiceReviewScreen.kt#L1428-L1537) | 1428–1537 | 92dbf995bdd838a52ef0dd03df5a34de83138de9 |
| [NativeVisualEvidenceTest.kt](https://github.com/Bassamalsaqqa/small-trader-android/blob/df5212895cbcd8fd281a008f7858b6ea97dafcc4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1399-L1458) | 1399–1458 | 0519387da7280acb44dd8b91760742de63d1fec8 |

See the [source digests](pinned-sources.json). Each Git blob and SHA256 can be reproduced by reading the file at this commit. All four digests also match the inputs of a separate local baseline regression run with only an additional test file. That run reproduced the absent basket total at 137 dp and the loss of expanded state after Compose restoration. The attempted quantity-editor regression failed to open the field. It produced no direct confirmation of the size of the action. Those diagnostic cases are separate from the archived test and image totals.

## Short basket and dialog

- At this revision the branch below 210 dp renders only the toggle, Review and Options. The expanded basket wraps [the item list and the checkout controls](https://github.com/Bassamalsaqqa/small-trader-android/blob/df5212895cbcd8fd281a008f7858b6ea97dafcc4/app/src/main/java/com/example/ui/screens/NewSaleScreen.kt#L1440-L1610) in one scrolling container. Its expanded flag is [remembered only for the current composition](https://github.com/Bassamalsaqqa/small-trader-android/blob/df5212895cbcd8fd281a008f7858b6ea97dafcc4/app/src/main/java/com/example/ui/screens/NewSaleScreen.kt#L169). A later working copy inspected during the initial review added a compact amount, separate scrolling and saved expansion. Those changes are absent from this revision.
- The original dialog action area is capped at 35% of the available height before padding. At 120, 136, 137 and 138 dp the cap is 42, 47.6, 47.95 and 48.3 dp respectively. At mdpi, rounding to 48 px still leaves no room for a fully visible 48 dp target plus padding together. Larger text can require a taller control. This is a source constraint. No real IME or platform dialog failure was observed on a device. The minimum action area seen in the working copy belongs to a later candidate.

## When the inset is present

The [capture test](https://github.com/Bassamalsaqqa/small-trader-android/blob/df5212895cbcd8fd281a008f7858b6ea97dafcc4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1339-L1457) applies bottom padding at line 1350. On the 320 × 470 dp host, a 270 dp inset leaves 200 dp for the shell including its header. This number differs from the remaining height inside the catalog. The keyboard itself is simulated.

| Stage | English | العربية | Inset and observed content |
|---|---|---|---|
| selected | [English](../../main/frames/pos-en-320dp-200-270-selected.png) | [العربية](../../main/frames/pos-ar-320dp-200-270-selected.png) | Inset active. A selected product and Review appear without a basket total. |
| price | [English](../../main/frames/pos-en-320dp-200-270-price.png) | [العربية](../../main/frames/pos-ar-320dp-200-270-price.png) | Inset active. The scrolled unit price belongs to the selected line. |
| line-total | [English](../../main/frames/pos-en-320dp-200-270-line-total.png) | [العربية](../../main/frames/pos-ar-320dp-200-270-line-total.png) | Inset active. The visible line amount is distinct from the missing basket total. |
| restored | [English](../../main/frames/pos-en-320dp-200-270-restored.png) | [العربية](../../main/frames/pos-ar-320dp-200-270-restored.png) | Inset removed at line 1422. The catalog and total reappear. |
| name | [English](../../main/frames/pos-en-320dp-200-270-name.png) | [العربية](../../main/frames/pos-ar-320dp-200-270-name.png) | Basket expanded after removal. Product name is visible. |
| details | [English](../../main/frames/pos-en-320dp-200-270-details.png) | [العربية](../../main/frames/pos-ar-320dp-200-270-details.png) | Basket expanded after removal. Unit computation is visible. |
| stepper | [English](../../main/frames/pos-en-320dp-200-270-stepper.png) | [العربية](../../main/frames/pos-ar-320dp-200-270-stepper.png) | Basket expanded after removal. The quantity is two. |
| review | [English](../../main/frames/pos-en-320dp-200-270-review.png) | [العربية](../../main/frames/pos-ar-320dp-200-270-review.png) | Basket expanded after removal. The test scrolls to Review. |

The earlier [main description](../../main/README.md) groups these images by the original inset setting. Only header, empty, selected, price and line-total were drawn with the inset still active. All 88 original POS image files retain their names. The [image index](../images.md) and offline gallery distinguish every stage.

## Independent review boundary

Huda Gmail Codex independently confirmed the held status of A002, A006, A176 and A177. None is approved for activation or excluded from coverage. A005 is an unavailable-workspace example. The initial review also identified the link and timing ambiguity. J40 and A075 now open the populated selected item with the inset active. A review of the source and these associations alone cannot certify the complete screen, journey, physical device, or keyboard.
