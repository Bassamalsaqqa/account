# Ink & Jade web review

[Application revision 4a62dca8](https://github.com/Bassamalsaqqa/account/commit/4a62dca84f89267923c9908b0faaa584d231d584) includes localized calendar hints beside native date controls, a purchase date label and shorter purchase search prompts. Synthetic shops only.

Download this branch as a ZIP, extract it and open index.html locally. Use Tab and Enter to open a screen and size. Follow each image link for the original. Examples include [English sales entry](current/sale__en__1024x768.png), [Arabic purchases](current/purchase__ar__320x720.png) and [Arabic invoice review](current/sale-review__ar__390x844.png).

Each pair uses the original approved reference and the new application capture. The [pixel comparison](comparison.csv) instead compares the new capture with the preceding 579ccb58 application gallery. Bounding boxes use unmasked RGB differences. Header-only differences are limited to the first 55 pixels vertically and include changing synthetic account identifiers. A pixel match does not establish design approval.

[Register and zoom](https://github.com/Bassamalsaqqa/account/actions/runs/53084149621) passed. Two invoice jobs from that run used an obsolete draft selector which picked a hidden recovery action. Those invoice captures are excluded. [Both corrected invoice jobs](https://github.com/Bassamalsaqqa/account/actions/runs/53085376559) passed on the same application revision. The supplementary partial-payment probe opens review programmatically. These checks do not establish physical touch, screen reader or final paired acceptance.

The [prior 69 invoice assessments](prior-invoice-assessment.csv) and [earlier open cases](coverage-disposition.csv) retain their original scope. Neither establishes independent visual approval of this revision. No release approval.

## Measured coverage

Across 556 pairs, 247 matched the preceding application capture, 213 differed in the top 55 pixels only and 96 differed in the body. Body changes include 18 purchase entries, 10 purchase detail screens and 68 sales or form states. This classifies the location of the changes. It does not approve all 96. The harness sampled 5,760 fields and reported no field problems or page overflow. Each invoice job checked eight changes to the date hint and 24 mobile date layouts at 100% and 200% text.

## Supplemental partial payment captures

The synthetic sale shows 170.00 ILS total, 100.00 received and 70.00 due. The purchase shows 125.30 ILS total, 100.00 paid and 25.30 due. Numbered suffixes identify scroll positions.

- [purchase-ar-320-100-lines](partial/purchase-ar-320-100-lines.png)
- [purchase-ar-320-100-settlement](partial/purchase-ar-320-100-settlement.png)
- [purchase-ar-320-200-lines](partial/purchase-ar-320-200-lines.png)
- [purchase-ar-320-200-settlement-1100](partial/purchase-ar-320-200-settlement-1100.png)
- [purchase-ar-320-200-settlement-550](partial/purchase-ar-320-200-settlement-550.png)
- [purchase-ar-320-200-settlement](partial/purchase-ar-320-200-settlement.png)
- [purchase-ar-390-100-lines](partial/purchase-ar-390-100-lines.png)
- [purchase-ar-390-100-settlement](partial/purchase-ar-390-100-settlement.png)
- [purchase-ar-390-200-lines](partial/purchase-ar-390-200-lines.png)
- [purchase-ar-390-200-settlement-1100](partial/purchase-ar-390-200-settlement-1100.png)
- [purchase-ar-390-200-settlement-550](partial/purchase-ar-390-200-settlement-550.png)
- [purchase-ar-390-200-settlement](partial/purchase-ar-390-200-settlement.png)
- [purchase-en-320-100-lines](partial/purchase-en-320-100-lines.png)
- [purchase-en-320-100-settlement](partial/purchase-en-320-100-settlement.png)
- [purchase-en-320-200-lines](partial/purchase-en-320-200-lines.png)
- [purchase-en-320-200-settlement-1100](partial/purchase-en-320-200-settlement-1100.png)
- [purchase-en-320-200-settlement-550](partial/purchase-en-320-200-settlement-550.png)
- [purchase-en-320-200-settlement](partial/purchase-en-320-200-settlement.png)
- [purchase-en-390-100-lines](partial/purchase-en-390-100-lines.png)
- [purchase-en-390-100-settlement](partial/purchase-en-390-100-settlement.png)
- [purchase-en-390-200-lines](partial/purchase-en-390-200-lines.png)
- [purchase-en-390-200-settlement-1100](partial/purchase-en-390-200-settlement-1100.png)
- [purchase-en-390-200-settlement-550](partial/purchase-en-390-200-settlement-550.png)
- [purchase-en-390-200-settlement](partial/purchase-en-390-200-settlement.png)
- [sale-ar-320-100-lines-550](partial/sale-ar-320-100-lines-550.png)
- [sale-ar-320-100-lines](partial/sale-ar-320-100-lines.png)
- [sale-ar-320-100-settlement](partial/sale-ar-320-100-settlement.png)
- [sale-ar-320-200-lines-1100](partial/sale-ar-320-200-lines-1100.png)
- [sale-ar-320-200-lines-550](partial/sale-ar-320-200-lines-550.png)
- [sale-ar-320-200-lines](partial/sale-ar-320-200-lines.png)
- [sale-ar-320-200-settlement-1100](partial/sale-ar-320-200-settlement-1100.png)
- [sale-ar-320-200-settlement-550](partial/sale-ar-320-200-settlement-550.png)
- [sale-ar-320-200-settlement](partial/sale-ar-320-200-settlement.png)
- [sale-ar-390-100-lines-550](partial/sale-ar-390-100-lines-550.png)
- [sale-ar-390-100-lines](partial/sale-ar-390-100-lines.png)
- [sale-ar-390-100-settlement](partial/sale-ar-390-100-settlement.png)
- [sale-ar-390-200-lines-1100](partial/sale-ar-390-200-lines-1100.png)
- [sale-ar-390-200-lines-550](partial/sale-ar-390-200-lines-550.png)
- [sale-ar-390-200-lines](partial/sale-ar-390-200-lines.png)
- [sale-ar-390-200-settlement-550](partial/sale-ar-390-200-settlement-550.png)
- [sale-ar-390-200-settlement](partial/sale-ar-390-200-settlement.png)
- [sale-en-320-100-lines-550](partial/sale-en-320-100-lines-550.png)
- [sale-en-320-100-lines](partial/sale-en-320-100-lines.png)
- [sale-en-320-100-settlement](partial/sale-en-320-100-settlement.png)
- [sale-en-320-200-lines-1100](partial/sale-en-320-200-lines-1100.png)
- [sale-en-320-200-lines-550](partial/sale-en-320-200-lines-550.png)
- [sale-en-320-200-lines](partial/sale-en-320-200-lines.png)
- [sale-en-320-200-settlement-1100](partial/sale-en-320-200-settlement-1100.png)
- [sale-en-320-200-settlement-550](partial/sale-en-320-200-settlement-550.png)
- [sale-en-320-200-settlement](partial/sale-en-320-200-settlement.png)
- [sale-en-390-100-lines-550](partial/sale-en-390-100-lines-550.png)
- [sale-en-390-100-lines](partial/sale-en-390-100-lines.png)
- [sale-en-390-100-settlement](partial/sale-en-390-100-settlement.png)
- [sale-en-390-200-lines-1100](partial/sale-en-390-200-lines-1100.png)
- [sale-en-390-200-lines-550](partial/sale-en-390-200-lines-550.png)
- [sale-en-390-200-lines](partial/sale-en-390-200-lines.png)
- [sale-en-390-200-settlement-1100](partial/sale-en-390-200-settlement-1100.png)
- [sale-en-390-200-settlement-550](partial/sale-en-390-200-settlement-550.png)
- [sale-en-390-200-settlement](partial/sale-en-390-200-settlement.png)
