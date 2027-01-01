# Invoice clarity · وضوح الفاتورة

[Overview · نظرة عامة](README.md) · [Selling · البيع](rows/J09.md) · [Review · المراجعة](rows/A056.md) · [Test source · الاختبار](harness/RegisterInvoiceTest.kt) · [Reference hashes · بصمات المرجع](references.csv)

**Takeaway.** The cashier can check three quantities and line totals before tender, then verify the customer, received amount and remaining debt before confirming a partial sale. On a short screen with the keyboard up, the unit price and line total can require separate scroll positions. The original design and the Android sale also have different totals for a concrete reason.

**الخلاصة.** يستطيع البائع مراجعة الكميات ومجموع كل سطر قبل الدفع، ثم التأكد من الزبون والمقبوض والباقي عليه قبل تأكيد البيع الجزئي. على شاشة قصيرة مع لوحة المفاتيح قد يحتاج البائع إلى التمرير لرؤية سعر الوحدة ومجموع السطر بالتتابع. يختلف إجمالي البيع بين المرجع وأندرويد بسبب الخصم.

## Same items · الأصناف نفسها

| Item · الصنف | Quantity · الكمية | Price · السعر | Amount · المجموع |
| --- | --- | --- | --- |
| A4 copy paper · ورق تصوير | 4 | 25.00 | 100.00 |
| College notebook · دفتر جامعي | 3 | 12.00 | 36.00 |
| Box of pens · علبة أقلام حبر | 2 | 18.00 | 36.00 |

All amounts are in shekels. The [approved reference](https://github.com/Bassamalsaqqa/account/tree/2cae8709bea301835d2ada62bac491b78b2e7ebb/reference) applies a 2.00 discount, leaving 170.00. After 100.00 received, 70.00 remains. Android keeps the three lines at 172.00 because mobile discounts are unavailable. Receiving 100.00 leaves **72.00 due on account**. In a separate full sale example, receiving 200.00 means giving **28.00 back to the buyer**. In the independent collection example, applying 100.00 against a 480.00 invoice leaves 380.00 unpaid.

كل المبالغ بالشيكل. يخصم التصميم المرجعي 2.00 من 172.00 فيصبح الإجمالي 170.00 ويتبقى 70.00 بعد قبض 100.00. لا يتيح تطبيق الهاتف خصمًا هنا، فيبقى المجموع 172.00 وعند قبض 100.00 يبقى **72.00 على حساب الزبون**. في مثال نقدي منفصل، عند استلام 200.00 **نعيد للزبون 28.00**. وفي مثال التحصيل المنفصل، يبقى 380.00 على فاتورة رصيدها 480.00 بعد قبض 100.00.

## Compare by decision · المقارنة حسب الخطوة

Open either language in each column. The first seven Android examples use a 390 × 844 dp light host at standard text size. Dialogs show their own window. Collection uses a separate fixture. The original images are 390 × 844 pixels. This comparison concerns the cashier’s decisions and displayed values. The layouts differ by platform.

افتح إحدى اللغتين في كل عمود. تستخدم أمثلة البيع على أندرويد شاشة تجريبية 390 × 844 بمظهر فاتح وخط عادي. تعرض صور الحوار نافذته فقط. للتحصيل مثال مستقل. أبعاد صور التصميم الأصلي 390 × 844 بكسل. تركز المقارنة على قرار البائع والقيم المعروضة، ويختلف ترتيب العناصر باختلاف المنصة.

| Stage · المرحلة | Approved original · الأصل | Current Android · أندرويد الحالي |
| --- | --- | --- |
| Catalog · الأصناف | [EN](reference/sale-lookup__en__390x844.png) · [AR](reference/sale-lookup__ar__390x844.png) | [EN](frames/controls6/jade-match-en-390dp-catalog.png) · [AR](frames/controls6/jade-match-ar-390dp-catalog.png) |
| Basket · السلة | [EN](reference/sale__en__390x844.png) · [AR](reference/sale__ar__390x844.png) | [EN](frames/controls6/jade-match-en-390dp-basket.png) · [AR](frames/controls6/jade-match-ar-390dp-basket.png) |
| Review · المراجعة | [EN](reference/sale-review__en__390x844.png) · [AR](reference/sale-review__ar__390x844.png) | [EN](frames/controls6/jade-match-en-390dp-invoice.png) · [AR](frames/controls6/jade-match-ar-390dp-invoice.png) |
| Last line after swipe · آخر سطر بعد التمرير | See review sheet above · راجع نافذة المراجعة أعلاه | [EN](frames/controls6/jade-match-en-390dp-invoice-end.png) · [AR](frames/controls6/jade-match-ar-390dp-invoice-end.png) |
| Tender · المقبوض | [EN](reference/sale-review__en__390x844.png) · [AR](reference/sale-review__ar__390x844.png) | [EN](frames/controls6/jade-match-en-390dp-cash.png) · [AR](frames/controls6/jade-match-ar-390dp-cash.png) |
| Confirm · التأكيد | [EN](reference/sale-review__en__390x844.png) · [AR](reference/sale-review__ar__390x844.png) | [EN](frames/controls6/jade-match-en-390dp-confirm.png) · [AR](frames/controls6/jade-match-ar-390dp-confirm.png) |
| Return change · الفكة | Separate full cash case · حالة مستقلة | [EN](frames/controls6/jade-match-en-390dp-change.png) · [AR](frames/controls6/jade-match-ar-390dp-change.png) |
| Collect · تحصيل فاتورة | [EN](reference/payment__en__390x844.png) · [AR](reference/payment__ar__390x844.png) | [EN](../short-window/frames/trial3/j15-cancel-EN-preview.png) · [AR](../short-window/frames/trial3/j15-cancel-AR-preview.png) |

- **Find and edit.** The reference begins with the customer, due date, warehouse and currency above the items. Android starts with the catalog and a basket that opens for editing. Check the selected unit and the amount per line before proceeding. The comparison does not add a due-date editor or change warehouse, currency or discount policy.
- **Review and collect.** The reference brings tender and invoice details into one review sheet. Android uses distinct basket, review and payment screens. The host starts with the same three lines and customer already selected. It taps Open basket, Review, Proceed, Review partial payment and Confirm. Each tested control met the 48 dp minimum in both dimensions. Opening the confirmation produced no submission. Confirm delivered the expected partial-sale callback once. This host records no sale in a live ledger.
- **Amount checks.** The host checks the full amount and currency glyphs on the payment total and the three confirmation amounts. Change has its own check. A blocked allocation should leave the cashier able to correct it. No rejected allocation promises credit.

يبدأ المرجع بالزبون والاستحقاق والمستودع والعملة، بينما يبدأ أندرويد بالأصناف وسلة تفتح للتعديل. يراجع البائع الوحدة والمجموع قبل الانتقال إلى الدفع. لا تضيف المقارنة خيار استحقاق أو خصم ولا تغيّر قواعد المستودع أو العملة.

يجمع المرجع تفاصيل الدفع والفاتورة في نافذة واحدة، ويفصل أندرويد السلة والمراجعة والدفع. بدأت التجربة بثلاثة أصناف وزبون محدّد. جرّبنا فتح السلة ومراجعة الفاتورة والانتقال للدفع ومراجعة الدفعة الجزئية ثم تأكيدها. بلغ عرض وارتفاع كل زر مختبَر 48 على الأقل. لم يُرسل فتح الحوار أي طلب. أعاد التأكيد نتيجة محاكية مطابقة مرة واحدة فقط، بلا قيد في حساب حقيقي.

تحقق الاختبار من أرقام الإجمالي ورمز العملة والمبالغ الثلاثة في التأكيد والفكة في المثال المستقل. التخصيص المرفوض قابل للتصحيح ولا يعرض رصيدًا دائنًا وهميًا.

**Where to scroll.** In the initial English Invoice Review the third item’s total is visible, while the lower part of its controls lies below the viewport. Swipe up in the list for the full row. The matched follow-up checks that the 18.00 unit price, the 36.00 line total and both 48 dp step buttons fit after the gesture in each language. The catalog and expanded basket show all three lines together. The seeded items are untracked. The stock note here is not evidence of an inventory movement.

**موضع التمرير.** يظهر مجموع الصنف الثالث في بداية المراجعة بالإنجليزية، ويقع جزء من أزراره أسفل المساحة الظاهرة. مرّر إلى أعلى داخل القائمة لعرض السطر كاملًا. تحققت التجربة بعد التمرير باللغتين من سعر الوحدة 18.00 ومجموع السطر 36.00 وزرّي الكمية بمقاس 48. تظهر السطور الثلاثة معًا في قائمة الأصناف والسلة المفتوحة. الأصناف التجريبية غير متتبعة مخزنيًا، ولم نثبت حركة مخزون في هذا المثال.

## Difficult cases · حالات تستحق المراجعة

| Case · الحالة | Current · الحالي |
| --- | --- |
| Unit price · سعر الوحدة | [EN](../short-window/frames/adjacent3/pos-en-320dp-200-270-price.png) · [AR](../short-window/frames/adjacent3/pos-ar-320dp-200-270-price.png) |
| Line total after scroll · مجموع السطر بعد التمرير | [EN](../short-window/frames/adjacent3/pos-en-320dp-200-270-line-total.png) · [AR](../short-window/frames/adjacent3/pos-ar-320dp-200-270-line-total.png) |
| Stock shared across units · مخزون مشترك | [EN](../short-window/frames/check1/review-mixed-limit-EN.png) · [AR](../short-window/frames/check1/review-mixed-limit-AR.png) |
| Rejected allocation · تخصيص مرفوض | [EN](../short-window/frames/trial3/j16-EN-invalid.png) · [AR](../short-window/frames/trial3/j16-AR-invalid.png) |
| Corrected allocation · تصحيح التخصيص | [EN](../short-window/frames/trial3/j16-EN-ready.png) · [AR](../short-window/frames/trial3/j16-AR-ready.png) |
| Reopened after Cancel · فتح بعد الإلغاء | [EN](../short-window/frames/trial3/j15-cancel-EN-reopened.png) · [AR](../short-window/frames/trial3/j15-cancel-AR-reopened.png) |

At **320 dp, 200% text and a simulated 270 dp keyboard inset**, the search view can show only one complete price row at a time. The adjacent images show two different positions. Scroll to check the line total. Review remains reachable. For lines sharing stock, the available maximum accounts for the other line’s quantity in its selling unit. Cancel and return to verify that an earlier allocation cannot be submitted accidentally.

عند عرض 320 وخط 200% مع حجز 270 للوحة المفاتيح لا يظهر سعر الوحدة ومجموع السطر كاملين معًا في البحث. توضح الصورتان موضعين مختلفين للتمرير. يبقى إجراء المراجعة متاحًا. عند استخدام وحدتين للصنف نفسه تراعي الكمية القصوى للسطر ما استهلكه السطر الآخر. بعد الإلغاء والعودة لا ينبغي حفظ تخصيص سابق بالخطأ.

The evidence comes from synthetic native host fixtures. The matched sale does not exercise barcode hardware, actual keyboard behavior, a restored login, physical touch or TalkBack. Those checks and end-to-end account verification are still open.

الأمثلة على بيئة اختبار محلية ببيانات تجريبية. تبقى تجربة قارئ الباركود ولوحة المفاتيح الفعلية واستعادة الدخول واللمس وقارئ الشاشة والتحقق الكامل من الحساب مطلوبة.
