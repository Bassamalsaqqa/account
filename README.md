# Mobile sale review checks
 
Trial only. The web source and build include the bundled cancellation patch on 2ae78a9c. No application branch has changed for this trial.

Each job checks out the exact application commit named in the workflow, builds it and starts an isolated synthetic shop. Chrome emulates a 390 × 844 touch viewport in English or Arabic. No physical device or external payment service is involved.

The sale totals 170 ILS. Test partial payment of 100 with 70 due, receipt of 200 with 30 returned, and receipt of 200 with 30 kept as customer credit. Each case requires a review screen, cancellation with focus restored, a second review and explicit confirmation. After reload, verify the posted invoice, payment, allocation, balanced batches and stock movements against MariaDB. Only the payment kept by the shop belongs on the receipt.

Check the six job results, the passed field in each JSON observation and the screenshots. This evidence covers these interactions only.

After the posted sale checks, each credit job also enters an unsaved purchase for 125.30 ILS with 100 paid. It records the focused field, action bar and button positions at 320 × 720 with 100%, 150% and 200% root type. Inspect those screenshots separately for usable space. The partial jobs check product lookup placement, tablet detail, the desktop register, drawer focus and the payment dialog. Browser type enlargement does not simulate a hardware keyboard or an Android display setting.
