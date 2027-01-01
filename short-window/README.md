# Checkout and payments · السلة والدفعات

[Checks · السجل](register.md) · [Methods · الطريقة](method.md) · [Tests · الاختبارات](tests.csv) · [Images · الصور](captures.csv) · [Sources · المصادر](sources.csv) · [Original · السابق](../README.md)

Five reported issues were corrected in host tests. Hardware, TalkBack and rotation remain open.

تم التحقق محليًا من إصلاح خمس مشكلات. اختبارات الجهاز الفعلي وقراءة الشاشة وتدوير الجهاز ما زالت معلّقة.

The [first revision](https://github.com/Bassamalsaqqa/small-trader-android/commit/8566cd87ad69a03451f2378ae78fa39ed673b137) covers cart, search and payment tests. The [second revision](https://github.com/Bassamalsaqqa/small-trader-android/commit/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4) adds the per-line maximum on Invoice Review. Each image opens at full resolution. [Offline HTML](index.html) uses the same files.

يختص الإصدار الأول بالسلة والبحث والدفعات، ويضيف الإصدار الثاني حدّ كل سطر في مراجعة الفاتورة. افتح الصورة لعرضها بالدقة الأصلية.

## Browse · تصفح

- [Short checkout · السلة في النافذة القصيرة](#dock)
- [Quantity editor · تعديل الكمية](#edit)
- [Resize and restore · تغيير الحجم واستعادة الحالة](#restore)
- [Split checkout · السلة في العرض المنقسم](#split)
- [Find and add an item · البحث عن صنف وإضافته](#find)
- [Fractional quantities · الكميات الكسرية](#quantity)
- [Stock warnings · تنبيهات المخزون](#stock)
- [Invoice line limits · الحد الأقصى لكل سطر](#review)
- [Collect and correct payments · تحصيل الدفعات وتصحيحها](#payment)
- [Focus and dismissal · التركيز وإغلاق النوافذ](#keyboard)
- [Late search results · نتائج البحث المتأخرة](#retry)
- [Invoice history · سجل الفواتير](#history)
- [Paid sale and recent invoices · البيع المدفوع والفواتير الأخيرة](#paid)
- [Related controls · عناصر مرتبطة](#related)

<a id="dock"></a>
## Short checkout · السلة في النافذة القصيرة

The total, currency and Review remain reachable at double text, including the last expanded row. Long amounts have both start and end views. Insets are simulated. The system keyboard is unverified.

يبقى المبلغ والعملة وزر المراجعة في المتناول عند تكبير الخط، ويمكن الوصول إلى آخر سطر في السلة ورؤية طرفي المبالغ الطويلة. مساحة لوحة المفاتيح محاكاة. لم تُختبر لوحة مفاتيح النظام.

[A075](register.md#a075) · [J40](register.md#j40)

| Scene · الحالة | Run | English | العربية |
|---|---|---|---|
| basket dark 320dp 200 resized | adjacent3 · 8566cd87 | [English · 320 × 470](../main/frames/basket-en-dark-320dp-200-resized.png) | [العربية · 320 × 470](frames/adjacent3/basket-ar-dark-320dp-200-resized.png) |
| basket dark 320dp 200 rest | adjacent3 · 8566cd87 | [English · 320 × 470](../main/frames/basket-en-dark-320dp-200-rest.png) | [العربية · 320 × 470](frames/adjacent3/basket-ar-dark-320dp-200-rest.png) |
| basket dark 640dp 200 resized | adjacent3 · 8566cd87 | [English · 640 × 320](frames/adjacent3/basket-en-dark-640dp-200-resized.png) | [العربية · 640 × 320](frames/adjacent3/basket-ar-dark-640dp-200-resized.png) |
| basket dark 640dp 200 rest | adjacent3 · 8566cd87 | [English · 640 × 320](frames/adjacent3/basket-en-dark-640dp-200-rest.png) | [العربية · 640 × 320](frames/adjacent3/basket-ar-dark-640dp-200-rest.png) |
| basket light 320dp 200 resized | adjacent3 · 8566cd87 | [English · 320 × 470](../main/frames/basket-en-light-320dp-200-resized.png) | [العربية · 320 × 470](frames/adjacent3/basket-ar-light-320dp-200-resized.png) |
| basket light 320dp 200 rest | adjacent3 · 8566cd87 | [English · 320 × 470](../main/frames/basket-en-light-320dp-200-rest.png) | [العربية · 320 × 470](frames/adjacent3/basket-ar-light-320dp-200-rest.png) |
| basket light 640dp 200 resized | adjacent3 · 8566cd87 | [English · 640 × 320](frames/adjacent3/basket-en-light-640dp-200-resized.png) | [العربية · 640 × 320](frames/adjacent3/basket-ar-light-640dp-200-resized.png) |
| basket light 640dp 200 rest | adjacent3 · 8566cd87 | [English · 640 × 320](frames/adjacent3/basket-en-light-640dp-200-rest.png) | [العربية · 640 × 320](frames/adjacent3/basket-ar-light-640dp-200-rest.png) |
| pos 320dp 200 240 details | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-details.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-details.png) |
| pos 320dp 200 240 empty | adjacent3 · 8566cd87 | [English · 320 × 470](../main/frames/pos-en-320dp-200-240-empty.png) | [العربية · 320 × 470](../main/frames/pos-ar-320dp-200-240-empty.png) |
| pos 320dp 200 240 header | adjacent3 · 8566cd87 | [English · 320 × 470](../main/frames/pos-en-320dp-200-240-empty.png) | [العربية · 320 × 470](../main/frames/pos-ar-320dp-200-240-empty.png) |
| pos 320dp 200 240 line total | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-line-total.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-line-total.png) |
| pos 320dp 200 240 name | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-name.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-name.png) |
| pos 320dp 200 240 pack | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-details.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-name.png) |
| pos 320dp 200 240 price | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-price.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-price.png) |
| pos 320dp 200 240 restored | adjacent3 · 8566cd87 | [English · 320 × 470](../main/frames/pos-en-320dp-200-240-restored.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-restored.png) |
| pos 320dp 200 240 review | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-details.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-details.png) |
| pos 320dp 200 240 selected | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-selected.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-selected.png) |
| pos 320dp 200 240 stepper | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-stepper.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-stepper.png) |
| pos 320dp 200 270 details | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-details.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-details.png) |
| pos 320dp 200 270 empty | adjacent3 · 8566cd87 | [English · 320 × 470](../main/frames/pos-en-320dp-200-270-empty.png) | [العربية · 320 × 470](../main/frames/pos-ar-320dp-200-270-empty.png) |
| pos 320dp 200 270 header | adjacent3 · 8566cd87 | [English · 320 × 470](../main/frames/pos-en-320dp-200-270-empty.png) | [العربية · 320 × 470](../main/frames/pos-ar-320dp-200-270-empty.png) |
| pos 320dp 200 270 line total | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-270-line-total.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-270-line-total.png) |
| pos 320dp 200 270 name | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-name.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-name.png) |
| pos 320dp 200 270 pack | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-details.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-name.png) |
| pos 320dp 200 270 price | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-270-price.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-270-price.png) |
| pos 320dp 200 270 restored | adjacent3 · 8566cd87 | [English · 320 × 470](../main/frames/pos-en-320dp-200-240-restored.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-restored.png) |
| pos 320dp 200 270 review | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-details.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-details.png) |
| pos 320dp 200 270 selected | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-270-selected.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-270-selected.png) |
| pos 320dp 200 270 stepper | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-stepper.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-stepper.png) |
| pos 320dp 200 96 details | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-details.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-details.png) |
| pos 320dp 200 96 empty | adjacent3 · 8566cd87 | [English · 320 × 470](../main/frames/pos-en-320dp-200-96-empty.png) | [العربية · 320 × 470](../main/frames/pos-ar-320dp-200-96-empty.png) |
| pos 320dp 200 96 header | adjacent3 · 8566cd87 | [English · 320 × 470](../main/frames/pos-en-320dp-200-96-empty.png) | [العربية · 320 × 470](../main/frames/pos-ar-320dp-200-96-empty.png) |
| pos 320dp 200 96 line total | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-96-line-total.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-96-line-total.png) |
| pos 320dp 200 96 name | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-name.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-name.png) |
| pos 320dp 200 96 pack | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-details.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-name.png) |
| pos 320dp 200 96 price | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-96-price.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-96-line-total.png) |
| pos 320dp 200 96 restored | adjacent3 · 8566cd87 | [English · 320 × 470](../main/frames/pos-en-320dp-200-240-restored.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-96-restored.png) |
| pos 320dp 200 96 review | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-details.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-details.png) |
| pos 320dp 200 96 selected | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-96-selected.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-96-selected.png) |
| pos 320dp 200 96 stepper | adjacent3 · 8566cd87 | [English · 320 × 470](frames/adjacent3/pos-en-320dp-200-240-stepper.png) | [العربية · 320 × 470](frames/adjacent3/pos-ar-320dp-200-240-stepper.png) |
| pos 640dp 200 96 details | adjacent3 · 8566cd87 | [English · 640 × 320](frames/adjacent3/pos-en-640dp-200-96-details.png) | [العربية · 640 × 320](frames/adjacent3/pos-ar-640dp-200-96-details.png) |
| pos 640dp 200 96 empty | adjacent3 · 8566cd87 | [English · 640 × 320](../main/frames/pos-en-640dp-200-96-empty.png) | [العربية · 640 × 320](../main/frames/pos-ar-640dp-200-96-empty.png) |
| pos 640dp 200 96 header | adjacent3 · 8566cd87 | [English · 640 × 320](../main/frames/pos-en-640dp-200-96-empty.png) | [العربية · 640 × 320](../main/frames/pos-ar-640dp-200-96-empty.png) |
| pos 640dp 200 96 line total | adjacent3 · 8566cd87 | [English · 640 × 320](frames/adjacent3/pos-en-640dp-200-96-line-total.png) | [العربية · 640 × 320](frames/adjacent3/pos-ar-640dp-200-96-line-total.png) |
| pos 640dp 200 96 name | adjacent3 · 8566cd87 | [English · 640 × 320](frames/adjacent3/pos-en-640dp-200-96-name.png) | [العربية · 640 × 320](frames/adjacent3/pos-ar-640dp-200-96-name.png) |
| pos 640dp 200 96 pack | adjacent3 · 8566cd87 | [English · 640 × 320](frames/adjacent3/pos-en-640dp-200-96-name.png) | [العربية · 640 × 320](frames/adjacent3/pos-ar-640dp-200-96-name.png) |
| pos 640dp 200 96 price | adjacent3 · 8566cd87 | [English · 640 × 320](frames/adjacent3/pos-en-640dp-200-96-price.png) | [العربية · 640 × 320](frames/adjacent3/pos-ar-640dp-200-96-price.png) |
| pos 640dp 200 96 restored | adjacent3 · 8566cd87 | [English · 640 × 320](frames/adjacent3/pos-en-640dp-200-96-restored.png) | [العربية · 640 × 320](frames/adjacent3/pos-ar-640dp-200-96-restored.png) |
| pos 640dp 200 96 review | adjacent3 · 8566cd87 | [English · 640 × 320](frames/adjacent3/pos-en-640dp-200-96-details.png) | [العربية · 640 × 320](frames/adjacent3/pos-ar-640dp-200-96-details.png) |
| pos 640dp 200 96 selected | adjacent3 · 8566cd87 | [English · 640 × 320](frames/adjacent3/pos-en-640dp-200-96-selected.png) | [العربية · 640 × 320](frames/adjacent3/pos-ar-640dp-200-96-selected.png) |
| pos 640dp 200 96 stepper | adjacent3 · 8566cd87 | [English · 640 × 320](frames/adjacent3/pos-en-640dp-200-96-stepper.png) | [العربية · 640 × 320](frames/adjacent3/pos-ar-640dp-200-96-stepper.png) |
| sale shell empty inset 240 | adjacent3 · 8566cd87 | — | [العربية · 960 × 600](../main/frames/sale-shell-empty-inset-240.png) |
| sale shell empty inset 270 | adjacent3 · 8566cd87 | — | [العربية · 320 × 470](../main/frames/sale-shell-empty-inset-270.png) |
| sale shell empty inset 96 | adjacent3 · 8566cd87 | — | [العربية · 640 × 320](../main/frames/sale-shell-empty-inset-96.png) |
| sale shell inset 240 | adjacent3 · 8566cd87 | — | [العربية · 960 × 600](frames/adjacent3/sale-shell-inset-240.png) |
| sale shell inset 270 | adjacent3 · 8566cd87 | — | [العربية · 320 × 470](frames/adjacent3/sale-shell-inset-270.png) |
| sale shell inset 96 | adjacent3 · 8566cd87 | — | [العربية · 640 × 320](frames/adjacent3/sale-shell-inset-96.png) |
| amount 0 137 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/amount-0-137-en.png) | [العربية · 320 × 640](frames/trial3/short/amount-0-137-ar.png) |
| amount 0 359 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/amount-0-359-en.png) | [العربية · 320 × 640](frames/trial3/short/amount-0-359-ar.png) |
| amount 0 360 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/amount-0-360-en.png) | [العربية · 320 × 640](frames/trial3/short/amount-0-360-ar.png) |
| amount 1 137 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/amount-1-137-en.png) | [العربية · 320 × 640](frames/trial3/short/amount-1-137-ar.png) |
| amount 1 359 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/amount-1-359-en.png) | [العربية · 320 × 640](frames/trial3/short/amount-1-359-ar.png) |
| amount 1 360 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/amount-1-360-en.png) | [العربية · 320 × 640](frames/trial3/short/amount-1-360-ar.png) |
| amount 2 137 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/amount-2-137-en.png) | [العربية · 320 × 640](frames/trial3/short/amount-2-137-ar.png) |
| amount 2 359 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/amount-2-359-en.png) | [العربية · 320 × 640](frames/trial3/short/amount-2-359-ar.png) |
| amount 2 360 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/amount-2-360-en.png) | [العربية · 320 × 640](frames/trial3/short/amount-2-360-ar.png) |
| amount end 2 137 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/amount-end-2-137-en.png) | [العربية · 320 × 640](frames/trial3/short/amount-end-2-137-ar.png) |
| amount end 2 359 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/amount-end-2-359-en.png) | [العربية · 320 × 640](frames/trial3/short/amount-end-2-359-ar.png) |
| amount end 2 360 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/amount-end-2-360-en.png) | [العربية · 320 × 640](frames/trial3/short/amount-end-2-360-ar.png) |
| dock 137 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/dock-137-en.png) | [العربية · 320 × 640](frames/trial3/short/dock-137-ar.png) |
| dock 210 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/dock-210-en.png) | [العربية · 320 × 640](frames/trial3/short/dock-210-ar.png) |
| dock 359 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/dock-359-en.png) | [العربية · 320 × 640](frames/trial3/short/dock-359-ar.png) |
| dock 360 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/dock-360-en.png) | [العربية · 320 × 640](frames/trial3/short/dock-360-ar.png) |
| expanded 137 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/expanded-137-en.png) | [العربية · 320 × 640](frames/trial3/short/expanded-137-ar.png) |
| expanded 210 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/expanded-210-en.png) | [العربية · 320 × 640](frames/trial3/short/expanded-210-ar.png) |
| ils 137 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/ils-137-en.png) | [العربية · 320 × 640](frames/trial3/short/ils-137-ar.png) |
| last line | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/last-line-en.png) | [العربية · 320 × 640](frames/trial3/short/last-line-ar.png) |
| last line 137 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/last-line-137-en.png) | [العربية · 320 × 640](frames/trial3/short/last-line-137-ar.png) |

<a id="edit"></a>
## Quantity editor · تعديل الكمية

Apply and the secondary action remain reachable with a focused field and short or wrapped controls. Limited to the tested dialog configurations.

يمكن الوصول إلى زر التطبيق والإجراء الآخر مع تركيز المؤشر على حقل الكمية حتى في الارتفاع المحدود. تشمل النتيجة أوضاع الحوار المختبرة فقط.

[A059](register.md#a059) · [A197](register.md#a197) · [A220](register.md#a220)

| Scene · الحالة | Run | English | العربية |
|---|---|---|---|
| apply 120 | trial3 · 8566cd87 | [English · 320 × 120](frames/trial3/short/apply-120-en.png) | [العربية · 320 × 120](frames/trial3/short/apply-120-ar.png) |
| apply 136 | trial3 · 8566cd87 | [English · 320 × 136](frames/trial3/short/apply-136-en.png) | [العربية · 320 × 136](frames/trial3/short/apply-136-ar.png) |
| apply 137 | trial3 · 8566cd87 | [English · 320 × 137](frames/trial3/short/apply-137-en.png) | [العربية · 320 × 137](frames/trial3/short/apply-137-ar.png) |
| apply 138 | trial3 · 8566cd87 | [English · 320 × 138](frames/trial3/short/apply-138-en.png) | [العربية · 320 × 138](frames/trial3/short/apply-138-ar.png) |
| wrapped 120 | trial3 · 8566cd87 | [English · 320 × 120](frames/trial3/short/wrapped-120-en.png) | [العربية · 320 × 120](frames/trial3/short/wrapped-120-ar.png) |
| wrapped 136 | trial3 · 8566cd87 | [English · 320 × 136](frames/trial3/short/wrapped-136-en.png) | [العربية · 320 × 136](frames/trial3/short/wrapped-136-ar.png) |

<a id="restore"></a>
## Resize and restore · تغيير الحجم واستعادة الحالة

A populated basket, held query and final row retain access to Review across simulated resizing and saved-state restoration. Actual rotation and process death remain unverified.

يمكن متابعة مراجعة السلة المعبأة والوصول إلى آخر سطر بعد تغيير الحجم واستعادة الحالة مع بقاء البحث. لم يُختبر تدوير الجهاز فعليًا أو إنهاء العملية.

[J53](register.md#j53)

| Scene · الحالة | Run | English | العربية |
|---|---|---|---|
| held before | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/held-before-en.png) | [العربية · 960 × 720](frames/trial3/short/held-before-ar.png) |
| held phone | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/held-before-en.png) | [العربية · 960 × 720](frames/trial3/short/held-before-ar.png) |
| held restored | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/held-before-en.png) | [العربية · 960 × 720](frames/trial3/short/held-before-ar.png) |
| held wide | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/held-wide-en.png) | [العربية · 960 × 720](frames/trial3/short/held-wide-ar.png) |

<a id="split"></a>
## Split checkout · السلة في العرض المنقسم

Regular, enlarged and wrapped layouts retain room for editing. The two expanded 270 dp cases show both complete dollar totals. The fractional-density checks use local simulated density.

تبقى مساحة لتعديل الكمية في التخطيطات العادية والمكبّرة. يظهر المبلغان بالدولار كاملين عند ارتفاع 270 في العرض الموسّع. فحوص كثافة الشاشة مبنية على المحاكاة.

[A076](register.md#a076)

| Scene · الحالة | Run | English | العربية |
|---|---|---|---|
| split 839 100 137 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-839-100-137-en.png) | [العربية · 960 × 720](frames/trial3/short/split-839-100-137-ar.png) |
| split 839 100 312 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-839-100-312-en.png) | [العربية · 960 × 720](frames/trial3/short/split-839-100-312-ar.png) |
| split 839 200 137 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-839-200-137-en.png) | [العربية · 960 × 720](frames/trial3/short/split-839-200-137-ar.png) |
| split 839 200 312 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-839-200-312-en.png) | [العربية · 960 × 720](frames/trial3/short/split-839-200-312-ar.png) |
| split 840 100 137 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-840-100-137-en.png) | [العربية · 960 × 720](frames/trial3/short/split-840-100-137-ar.png) |
| split 840 100 312 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-840-100-312-en.png) | [العربية · 960 × 720](frames/trial3/short/split-840-100-312-ar.png) |
| split 840 100 last 137 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-840-100-last-137-en.png) | [العربية · 960 × 720](frames/trial3/short/split-840-100-last-137-ar.png) |
| split 840 100 last 312 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-840-100-last-312-en.png) | [العربية · 960 × 720](frames/trial3/short/split-840-100-last-312-ar.png) |
| split 840 200 137 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-840-200-137-en.png) | [العربية · 960 × 720](frames/trial3/short/split-840-200-137-ar.png) |
| split 840 200 312 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-840-200-312-en.png) | [العربية · 960 × 720](frames/trial3/short/split-840-200-312-ar.png) |
| split 840 200 last 137 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-840-200-last-137-en.png) | [العربية · 960 × 720](frames/trial3/short/split-840-200-last-137-ar.png) |
| split 840 200 last 312 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-840-200-last-312-en.png) | [العربية · 960 × 720](frames/trial3/short/split-840-200-last-312-ar.png) |
| split 960 100 137 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-960-100-137-en.png) | [العربية · 960 × 720](frames/trial3/short/split-960-100-137-ar.png) |
| split 960 100 312 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-960-100-312-en.png) | [العربية · 960 × 720](frames/trial3/short/split-960-100-312-ar.png) |
| split 960 100 last 137 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-960-100-last-137-en.png) | [العربية · 960 × 720](frames/trial3/short/split-960-100-last-137-ar.png) |
| split 960 100 last 312 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-960-100-last-312-en.png) | [العربية · 960 × 720](frames/trial3/short/split-960-100-last-312-ar.png) |
| split 960 200 137 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-960-200-137-en.png) | [العربية · 960 × 720](frames/trial3/short/split-960-200-137-ar.png) |
| split 960 200 312 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-960-200-312-en.png) | [العربية · 960 × 720](frames/trial3/short/split-960-200-312-ar.png) |
| split 960 200 last 137 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-960-200-last-137-en.png) | [العربية · 960 × 720](frames/trial3/short/split-960-200-last-137-ar.png) |
| split 960 200 last 312 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/short/split-960-200-last-312-en.png) | [العربية · 960 × 720](frames/trial3/short/split-960-200-last-312-ar.png) |
| split 430 2930 170 | trial3 · 8566cd87 | [English · 3900 × 900](frames/trial3/split-430-EN-2930-170.png) | [العربية · 3900 × 900](frames/trial3/split-430-AR-2930-170.png) |
| split 430 2932 170 | trial3 · 8566cd87 | [English · 3900 × 900](frames/trial3/split-430-EN-2932-170.png) | [العربية · 3900 × 900](frames/trial3/split-430-AR-2932-170.png) |
| split 430 3850 170 | trial3 · 8566cd87 | [English · 3900 × 900](frames/trial3/split-430-EN-3850-170.png) | [العربية · 3900 × 900](frames/trial3/split-430-AR-3850-170.png) |
| split fit 100 collapsed 160 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/split-fit-EN-100-collapsed-160.png) | [العربية · 960 × 720](frames/trial3/split-fit-AR-100-collapsed-160.png) |
| split fit 100 expanded 214 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/split-fit-EN-100-expanded-214.png) | [العربية · 960 × 720](frames/trial3/split-fit-AR-100-expanded-214.png) |
| split fit 100 updated | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/split-fit-EN-100-updated.png) | [العربية · 960 × 720](frames/trial3/split-fit-AR-100-updated.png) |
| split fit 200 collapsed 200 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/split-fit-EN-200-collapsed-200.png) | [العربية · 960 × 720](frames/trial3/split-fit-AR-200-collapsed-200.png) |
| split fit 200 expanded 254 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/split-fit-EN-200-expanded-254.png) | [العربية · 960 × 720](frames/trial3/split-fit-AR-200-expanded-254.png) |
| split fit 200 updated | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/split-fit-EN-200-updated.png) | [العربية · 960 × 720](frames/trial3/split-fit-AR-200-updated.png) |
| split fit wrap collapsed 312 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/split-fit-EN-wrap-collapsed-312.png) | [العربية · 960 × 720](frames/trial3/split-fit-AR-wrap-collapsed-312.png) |
| split fit wrap expanded 270 | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/split-fit-EN-wrap-expanded-270.png) | [العربية · 960 × 720](frames/trial3/split-fit-AR-wrap-expanded-270.png) |
| split fit wrap updated | trial3 · 8566cd87 | [English · 960 × 720](frames/trial3/split-fit-EN-wrap-updated.png) | [العربية · 960 × 720](frames/trial3/split-fit-AR-wrap-updated.png) |

<a id="find"></a>
## Find and add an item · البحث عن صنف وإضافته

Search by code and Arabic name, leading-zero barcode input, repeated addition and touch scrolling to another match were exercised. No hardware scanner or system IME was used.

شملت الفحوص البحث بالرمز والاسم العربي وإدخال باركود يبدأ بصفر والإضافة المتكررة والتمرير إلى نتيجة أخرى. لم يُستخدم قارئ باركود فعلي أو لوحة مفاتيح النظام.

[A070](register.md#a070) · [A071](register.md#a071) · [A072](register.md#a072) · [A074](register.md#a074) · [J05](register.md#j05)

| Scene · الحالة | Run | English | العربية |
|---|---|---|---|
| j05 barcode | trial3 · 8566cd87 | [English · 390 × 860](frames/trial3/j05-EN-barcode.png) | [العربية · 390 × 860](frames/trial3/j05-AR-barcode.png) |
| j05 code | trial3 · 8566cd87 | [English · 390 × 860](frames/trial3/j05-EN-code.png) | [العربية · 390 × 860](frames/trial3/j05-AR-code.png) |
| j05 one | trial3 · 8566cd87 | [English · 390 × 860](frames/trial3/j05-EN-one.png) | [العربية · 390 × 860](frames/trial3/j05-AR-one.png) |
| j05 two | trial3 · 8566cd87 | [English · 390 × 860](frames/trial3/j05-EN-two.png) | [العربية · 390 × 860](frames/trial3/j05-AR-two.png) |
| matches added | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/matches-added-en.png) | [العربية · 320 × 640](frames/trial3/short/matches-added-ar.png) |
| matches start | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/matches-start-en.png) | [العربية · 320 × 640](frames/trial3/short/matches-start-ar.png) |
| matches visible | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/matches-visible-en.png) | [العربية · 320 × 640](frames/trial3/short/matches-visible-ar.png) |
| product basket total oil0 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/product_basket_total_oil0-en.png) | [العربية · 320 × 640](frames/trial3/short/product_basket_total_oil0-ar.png) |
| product unit price oil0 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/product_basket_total_oil0-en.png) | [العربية · 320 × 640](frames/trial3/short/product_unit_price_oil0-ar.png) |
| selected name | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/selected-name-en.png) | [العربية · 320 × 640](frames/trial3/short/product_unit_price_oil0-ar.png) |
| two product basket total oil0 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/two-product_basket_total_oil0-en.png) | [العربية · 320 × 640](frames/trial3/short/two-product_basket_total_oil0-ar.png) |
| two product unit price oil0 | trial3 · 8566cd87 | [English · 320 × 640](frames/trial3/short/two-product_basket_total_oil0-en.png) | [العربية · 320 × 640](frames/trial3/short/two-product_basket_total_oil0-ar.png) |

<a id="quantity"></a>
## Fractional quantities · الكميات الكسرية

Typed and stepped quantities, unit price, line amount and partial availability were checked in English and Arabic. These are local stock fixtures.

جرى فحص إدخال الكمية وأزرار تعديلها وسعر الوحدة ومبلغ السطر والكمية المتاحة باللغتين. استُخدمت بيانات مخزون اختبارية محلية.

[J07](register.md#j07)

| Scene · الحالة | Run | English | العربية |
|---|---|---|---|
| tub 200 | check1 · f1b5baf9 | [English · 320 × 720](../main/journeys/tub-200-en.png) | [العربية · 320 × 720](../main/journeys/tub-200-ar.png) |
| tub editor 200 | check1 · f1b5baf9 | [English · 320 × 662](../main/journeys/tub-editor-200-en.png) | [العربية · 320 × 584](../main/journeys/tub-editor-200-ar.png) |
| tub editor focus 200 | check1 · f1b5baf9 | [English · 320 × 662](../main/journeys/tub-editor-focus-200-en.png) | [العربية · 320 × 584](../main/journeys/tub-editor-focus-200-ar.png) |
| tub pricing 200 | check1 · f1b5baf9 | [English · 320 × 720](../main/journeys/tub-pricing-200-en.png) | [العربية · 320 × 720](../main/journeys/tub-pricing-200-ar.png) |
| j07 maximum | trial3 · 8566cd87 | [English · 390 × 860](frames/trial3/j07-EN-maximum.png) | [العربية · 390 × 860](frames/trial3/j07-AR-maximum.png) |
| j07 minus product basket total grain | trial3 · 8566cd87 | [English · 320 × 820](frames/trial3/j07-EN-minus-product_basket_total_grain.png) | [العربية · 320 × 820](frames/trial3/j07-AR-minus-product_basket_total_grain.png) |
| j07 minus product unit price grain | trial3 · 8566cd87 | [English · 320 × 820](frames/trial3/j07-EN-minus-product_basket_total_grain.png) | [العربية · 320 × 820](frames/trial3/j07-AR-minus-product_basket_total_grain.png) |
| j07 minus qty product grain | trial3 · 8566cd87 | [English · 320 × 820](frames/trial3/j07-EN-minus-product_basket_total_grain.png) | [العربية · 320 × 820](frames/trial3/j07-AR-minus-product_basket_total_grain.png) |
| j07 partial | trial3 · 8566cd87 | [English · 390 × 860](frames/trial3/j07-EN-partial.png) | [العربية · 390 × 860](frames/trial3/j07-AR-partial.png) |
| j07 plus product basket total grain | trial3 · 8566cd87 | [English · 320 × 820](frames/trial3/j07-EN-plus-product_basket_total_grain.png) | [العربية · 320 × 820](frames/trial3/j07-AR-plus-product_basket_total_grain.png) |
| j07 plus product unit price grain | trial3 · 8566cd87 | [English · 320 × 820](frames/trial3/j07-EN-plus-product_basket_total_grain.png) | [العربية · 320 × 820](frames/trial3/j07-AR-plus-product_basket_total_grain.png) |
| j07 plus qty product grain | trial3 · 8566cd87 | [English · 320 × 820](frames/trial3/j07-EN-plus-product_basket_total_grain.png) | [العربية · 320 × 820](frames/trial3/j07-AR-plus-product_basket_total_grain.png) |
| j07 typed product basket total grain | trial3 · 8566cd87 | [English · 320 × 820](frames/trial3/j07-EN-minus-product_basket_total_grain.png) | [العربية · 320 × 820](frames/trial3/j07-AR-minus-product_basket_total_grain.png) |
| j07 typed product unit price grain | trial3 · 8566cd87 | [English · 320 × 820](frames/trial3/j07-EN-minus-product_basket_total_grain.png) | [العربية · 320 × 820](frames/trial3/j07-AR-minus-product_basket_total_grain.png) |
| j07 typed qty product grain | trial3 · 8566cd87 | [English · 320 × 820](frames/trial3/j07-EN-minus-product_basket_total_grain.png) | [العربية · 320 × 820](frames/trial3/j07-AR-minus-product_basket_total_grain.png) |
| tablet mixed prices | trial3 · 8566cd87 | [English · 960 × 600](../main/journeys/tablet-mixed-prices-en.png) | [العربية · 960 × 600](../main/journeys/tablet-mixed-prices-ar.png) |
| tablet quantity | trial3 · 8566cd87 | [English · 960 × 600](../main/frames/shell-en-light-960dp-NEW_SALE.png) | [العربية · 960 × 600](../main/frames/shell-ar-light-960dp-NEW_SALE.png) |

<a id="stock"></a>
## Stock warnings · تنبيهات المخزون

The catalog and basket distinguish maximum, excess, shortage and zero. A box and loose units draw from one stock balance. Warehouse balances were synthetic.

تميّز القائمة والسلة بين الحد الأقصى وتجاوزه والنقص والنفاد. تخصم العبوة والوحدات المفردة من الرصيد نفسه. أرصدة المستودع تجريبية.

[A077](register.md#a077)

| Scene · الحالة | Run | English | العربية |
|---|---|---|---|
| stock phone fraction | check1 · f1b5baf9 | [English · 390 × 1000](frames/trial3/stock-phone-EN-fraction.png) | [العربية · 390 × 1000](frames/trial3/stock-phone-AR-fraction.png) |
| stock phone mixed | check1 · f1b5baf9 | [English · 390 × 1000](frames/trial3/stock-phone-EN-mixed.png) | [العربية · 390 × 1000](frames/trial3/stock-phone-AR-mixed.png) |
| stock phone mixed excess | check1 · f1b5baf9 | [English · 390 × 1000](frames/trial3/stock-phone-EN-mixed-excess.png) | [العربية · 390 × 1000](frames/trial3/stock-phone-AR-mixed-excess.png) |
| stock phone mixed limits | check1 · f1b5baf9 | [English · 390 × 1000](frames/trial3/stock-phone-EN-mixed-limits.png) | [العربية · 390 × 1000](frames/trial3/stock-phone-AR-mixed-limits.png) |
| stock phone pack | check1 · f1b5baf9 | [English · 390 × 1000](frames/trial3/stock-phone-EN-pack.png) | [العربية · 390 × 1000](frames/trial3/stock-phone-AR-pack.png) |
| stock phone scoped zero | check1 · f1b5baf9 | [English · 390 × 1000](frames/trial3/stock-phone-EN-scoped-zero.png) | [العربية · 390 × 1000](frames/trial3/stock-phone-AR-scoped-zero.png) |
| stock wide fraction | check1 · f1b5baf9 | [English · 960 × 900](frames/trial3/stock-wide-EN-fraction.png) | [العربية · 960 × 900](frames/trial3/stock-wide-AR-fraction.png) |
| stock wide mixed | check1 · f1b5baf9 | [English · 960 × 900](frames/trial3/stock-wide-EN-mixed.png) | [العربية · 960 × 900](frames/trial3/stock-wide-AR-mixed.png) |
| stock wide mixed excess | check1 · f1b5baf9 | [English · 960 × 900](frames/trial3/stock-wide-EN-mixed-excess.png) | [العربية · 960 × 900](frames/trial3/stock-wide-AR-mixed-excess.png) |
| stock wide mixed limits | check1 · f1b5baf9 | [English · 960 × 900](frames/trial3/stock-wide-EN-mixed-limits.png) | [العربية · 960 × 900](frames/trial3/stock-wide-AR-mixed-limits.png) |
| stock wide pack | check1 · f1b5baf9 | [English · 960 × 900](frames/trial3/stock-wide-EN-pack.png) | [العربية · 960 × 900](frames/trial3/stock-wide-AR-pack.png) |
| stock wide scoped zero | check1 · f1b5baf9 | [English · 960 × 900](frames/trial3/stock-wide-EN-scoped-zero.png) | [العربية · 960 × 900](frames/trial3/stock-wide-AR-scoped-zero.png) |
| basket phone excess | trial3 · 8566cd87 | [English · 320 × 720](frames/trial3/journeys/basket-phone-excess-en.png) | [العربية · 320 × 720](frames/trial3/journeys/basket-phone-excess-ar.png) |
| basket phone maximum | trial3 · 8566cd87 | [English · 320 × 720](frames/trial3/journeys/basket-phone-maximum-en.png) | [العربية · 320 × 720](frames/trial3/journeys/basket-phone-maximum-ar.png) |
| basket tablet excess | trial3 · 8566cd87 | [English · 920 × 720](frames/trial3/journeys/basket-tablet-excess-en.png) | [العربية · 920 × 720](frames/trial3/journeys/basket-tablet-excess-ar.png) |
| basket tablet maximum | trial3 · 8566cd87 | [English · 920 × 720](../main/journeys/basket-tablet-maximum-en.png) | [العربية · 920 × 720](../main/journeys/basket-tablet-maximum-ar.png) |
| stock phone fraction | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/stock-phone-EN-fraction.png) | [العربية · 390 × 1000](frames/trial3/stock-phone-AR-fraction.png) |
| stock phone mixed | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/stock-phone-EN-mixed.png) | [العربية · 390 × 1000](frames/trial3/stock-phone-AR-mixed.png) |
| stock phone mixed excess | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/stock-phone-EN-mixed-excess.png) | [العربية · 390 × 1000](frames/trial3/stock-phone-AR-mixed-excess.png) |
| stock phone mixed limits | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/stock-phone-EN-mixed-limits.png) | [العربية · 390 × 1000](frames/trial3/stock-phone-AR-mixed-limits.png) |
| stock phone pack | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/stock-phone-EN-pack.png) | [العربية · 390 × 1000](frames/trial3/stock-phone-AR-pack.png) |
| stock phone scoped zero | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/stock-phone-EN-scoped-zero.png) | [العربية · 390 × 1000](frames/trial3/stock-phone-AR-scoped-zero.png) |
| stock wide fraction | trial3 · 8566cd87 | [English · 960 × 900](frames/trial3/stock-wide-EN-fraction.png) | [العربية · 960 × 900](frames/trial3/stock-wide-AR-fraction.png) |
| stock wide mixed | trial3 · 8566cd87 | [English · 960 × 900](frames/trial3/stock-wide-EN-mixed.png) | [العربية · 960 × 900](frames/trial3/stock-wide-AR-mixed.png) |
| stock wide mixed excess | trial3 · 8566cd87 | [English · 960 × 900](frames/trial3/stock-wide-EN-mixed-excess.png) | [العربية · 960 × 900](frames/trial3/stock-wide-AR-mixed-excess.png) |
| stock wide mixed limits | trial3 · 8566cd87 | [English · 960 × 900](frames/trial3/stock-wide-EN-mixed-limits.png) | [العربية · 960 × 900](frames/trial3/stock-wide-AR-mixed-limits.png) |
| stock wide pack | trial3 · 8566cd87 | [English · 960 × 900](frames/trial3/stock-wide-EN-pack.png) | [العربية · 960 × 900](frames/trial3/stock-wide-AR-pack.png) |
| stock wide scoped zero | trial3 · 8566cd87 | [English · 960 × 900](frames/trial3/stock-wide-EN-scoped-zero.png) | [العربية · 960 × 900](frames/trial3/stock-wide-AR-scoped-zero.png) |

<a id="review"></a>
## Invoice line limits · الحد الأقصى لكل سطر

With twelve units available, the invoice and editor agree on one box of six and six loose kilograms. Higher quantities are rejected. The restricted session cannot post. The older image is a separate host run.

عند توفر 12 كغم تعرض الفاتورة ونافذة التعديل الحد نفسه لكل سطر، علبة من 6 كغم و6 كغم مفردة. تُرفض الزيادة. لا تستطيع الجلسة المقيّدة الترحيل. صورة الوضع السابق من تشغيل منفصل.

[A056](register.md#a056)

| Scene · الحالة | Run | English | العربية |
|---|---|---|---|
| review mixed limit | check1 · f1b5baf9 | [English · 390 × 1050](frames/check1/review-mixed-limit-EN.png) | [العربية · 390 × 1050](frames/check1/review-mixed-limit-AR.png) |

<a id="payment"></a>
## Collect and correct payments · تحصيل الدفعات وتصحيحها

Explicit Cancel clears editable fields. Direct, corrected and reopened submissions each added one fixture transaction. Excess allocations do not promise credit. No live settlement, loss of server reply or real database was exercised.

يمسح الإلغاء الصريح الحقول القابلة للتعديل. أضاف كل إرسال تجريبي معاملة واحدة. لا يظهر رصيد دائن عند رفض التخصيص الزائد. لم تجرِ تسوية حقيقية أو محاكاة لفقدان رد الخادم أو كتابة في قاعدة حقيقية.

[A082](register.md#a082) · [A083](register.md#a083) · [A085](register.md#a085) · [A088](register.md#a088) · [A089](register.md#a089) · [A200](register.md#a200) · [J15](register.md#j15) · [J16](register.md#j16)

| Scene · الحالة | Run | English | العربية |
|---|---|---|---|
| j15 cancel cancelled | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/j15-cancel-EN-cancelled.png) | [العربية · 390 × 1000](frames/trial3/j15-cancel-AR-cancelled.png) |
| j15 cancel preview | trial3 · 8566cd87 | [English · 390 × 686](frames/trial3/j15-cancel-EN-preview.png) | [العربية · 390 × 658](frames/trial3/j15-cancel-AR-preview.png) |
| j15 cancel ready | trial3 · 8566cd87 | [English · 390 × 686](frames/trial3/j15-cancel-EN-ready.png) | [العربية · 390 × 658](frames/trial3/j15-cancel-AR-ready.png) |
| j15 cancel recorded | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/j15-cancel-EN-recorded.png) | [العربية · 390 × 1000](frames/trial3/j15-cancel-AR-recorded.png) |
| j15 cancel reopened | trial3 · 8566cd87 | [English · 390 × 515](frames/trial3/j15-cancel-EN-reopened.png) | [العربية · 390 × 487](frames/trial3/j15-cancel-AR-reopened.png) |
| j15 direct ready | trial3 · 8566cd87 | [English · 390 × 686](frames/trial3/j15-cancel-EN-ready.png) | [العربية · 390 × 658](frames/trial3/j15-cancel-AR-ready.png) |
| j15 direct recorded | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/j15-cancel-EN-recorded.png) | [العربية · 390 × 1000](frames/trial3/j15-cancel-AR-recorded.png) |
| j15 supplier edit | trial3 · 8566cd87 | [English · 390 × 597](frames/trial3/j15-supplier-EN-edit.png) | [العربية · 390 × 597](frames/trial3/j15-supplier-AR-edit.png) |
| j15 supplier reopen | trial3 · 8566cd87 | [English · 390 × 543](frames/trial3/j15-supplier-EN-reopen.png) | [العربية · 390 × 543](frames/trial3/j15-supplier-AR-reopen.png) |
| j16 invalid | trial3 · 8566cd87 | [English · 390 × 636](frames/trial3/j16-EN-invalid.png) | [العربية · 390 × 608](frames/trial3/j16-AR-invalid.png) |
| j16 ready | trial3 · 8566cd87 | [English · 390 × 686](frames/trial3/j16-EN-ready.png) | [العربية · 390 × 658](frames/trial3/j16-AR-ready.png) |
| j16 recorded | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/j16-EN-recorded.png) | [العربية · 390 × 1000](frames/trial3/j16-AR-recorded.png) |

<a id="keyboard"></a>
## Focus and dismissal · التركيز وإغلاق النوافذ

Cancel, Back, Escape, caller focus and preserved selection were exercised. Tab leaves the payment note. Enter inserts a line break. Reverse Tab from the note itself, full hover coverage, platform input and all permission combinations remain open.

شملت الفحوص الإلغاء والرجوع ومفتاح الهروب وعودة التركيز والاحتفاظ بالاختيار. ينقل Tab التركيز من الملاحظة، ويضيف Enter سطرًا. تبقى حركة الرجوع من حقل الملاحظة نفسه وحالات التحويم وإدخال النظام وجميع تركيبات الصلاحيات دون تحقق كامل.

[A066](register.md#a066) · [A199](register.md#a199) · [J06](register.md#j06) · [J38](register.md#j38) · [J42](register.md#j42)

| Scene · الحالة | Run | English | العربية |
|---|---|---|---|
| j42 back | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/j42-back-EN.png) | [العربية · 390 × 1000](frames/trial3/j42-back-AR.png) |
| j42 cancel | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/j42-back-EN.png) | [العربية · 390 × 1000](frames/trial3/j42-back-AR.png) |
| j42 escape | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/j42-back-EN.png) | [العربية · 390 × 1000](frames/trial3/j42-back-AR.png) |
| j42 picker | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/j42-picker-EN.png) | [العربية · 390 × 1000](frames/trial3/j42-picker-AR.png) |

<a id="retry"></a>
## Late search results · نتائج البحث المتأخرة

A stale response, retry and query retention were checked. This test alone cannot establish live authorization.

جرى فحص الرد المتأخر وإعادة المحاولة وبقاء نص البحث. لا يثبت هذا الاختبار وحده صلاحيات الخادم الفعلية.

[J39](register.md#j39)

| Scene · الحالة | Run | English | العربية |
|---|---|---|---|
| j39 late | trial3 · 8566cd87 | [English · 390 × 860](frames/trial3/j39-EN-late.png) | [العربية · 390 × 860](frames/trial3/j39-AR-late.png) |
| j39 retry | trial3 · 8566cd87 | [English · 390 × 860](frames/trial3/j39-EN-retry.png) | [العربية · 390 × 860](frames/trial3/j39-AR-retry.png) |

<a id="history"></a>
## Invoice history · سجل الفواتير

Exercise invoice selection and return with touch and keyboard for INV-1048. History is synthetic.

جرى فحص اختيار الفاتورة INV-1048 والرجوع باللمس ولوحة المفاتيح. السجل تجريبي.

[J14](register.md#j14)

| Scene · الحالة | Run | English | العربية |
|---|---|---|---|
| j14 date | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/j14-EN-date.png) | [العربية · 390 × 1000](frames/trial3/j14-AR-date.png) |
| j14 first | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/j14-EN-first.png) | [العربية · 390 × 1000](frames/trial3/j14-AR-first.png) |
| j14 receipt keyboard | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/j14-EN-receipt-keyboard.png) | [العربية · 390 × 1000](frames/trial3/j14-AR-receipt-keyboard.png) |
| j14 receipt tap | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/j14-EN-receipt-tap.png) | [العربية · 390 × 1000](frames/trial3/j14-AR-receipt-tap.png) |
| j14 return keyboard | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/j14-EN-return-keyboard.png) | [العربية · 390 × 1000](frames/trial3/j14-AR-return-keyboard.png) |
| j14 return tap | trial3 · 8566cd87 | [English · 390 × 1000](frames/trial3/j14-EN-return-keyboard.png) | [العربية · 390 × 1000](frames/trial3/j14-AR-return-keyboard.png) |

<a id="paid"></a>
## Paid sale and recent invoices · البيع المدفوع والفواتير الأخيرة

The paid line was followed through completion, Home and History. No live checkout or network call was qualified.

جرى تتبع سطر البيع المدفوع حتى إتمام البيع وظهوره في الرئيسية والسجل. لم يُعتمد دفع فعلي أو اتصال بالشبكة.

[A055](register.md#a055)

| Scene · الحالة | Run | English | العربية |
|---|---|---|---|
| paid cleared | adjacent3 · 8566cd87 | [English · 320 × 720](frames/adjacent3/journeys/paid-cleared-en.png) | [العربية · 320 × 720](frames/adjacent3/journeys/paid-cleared-ar.png) |
| paid history | adjacent3 · 8566cd87 | [English · 320 × 720](frames/adjacent3/journeys/paid-history-en.png) | [العربية · 320 × 720](frames/adjacent3/journeys/paid-history-ar.png) |
| paid home | adjacent3 · 8566cd87 | [English · 320 × 720](frames/adjacent3/journeys/paid-home-en.png) | [العربية · 320 × 720](frames/adjacent3/journeys/paid-home-ar.png) |
| sale basket | adjacent3 · 8566cd87 | [English · 320 × 720](../main/frames/shell-en-light-320dp-NEW_SALE.png) | [العربية · 320 × 720](frames/adjacent3/journeys/sale-basket-ar.png) |
| sale completed | adjacent3 · 8566cd87 | [English · 320 × 720](frames/adjacent3/journeys/sale-completed-en.png) | [العربية · 320 × 720](frames/adjacent3/journeys/sale-completed-ar.png) |
| sale completed line | adjacent3 · 8566cd87 | [English · 320 × 720](frames/adjacent3/journeys/sale-completed-line-en.png) | [العربية · 320 × 720](frames/adjacent3/journeys/sale-completed-line-ar.png) |
| sale history | adjacent3 · 8566cd87 | [English · 320 × 720](frames/adjacent3/journeys/sale-history-en.png) | [العربية · 320 × 720](frames/adjacent3/journeys/sale-history-ar.png) |
| sale history line | adjacent3 · 8566cd87 | [English · 320 × 720](frames/adjacent3/journeys/sale-history-line-en.png) | [العربية · 320 × 720](frames/adjacent3/journeys/sale-history-line-ar.png) |
| sale home | adjacent3 · 8566cd87 | [English · 320 × 720](frames/adjacent3/journeys/sale-history-en.png) | [العربية · 320 × 720](frames/adjacent3/journeys/sale-history-ar.png) |
| sale home line | adjacent3 · 8566cd87 | [English · 320 × 720](frames/adjacent3/journeys/sale-history-line-en.png) | [العربية · 320 × 720](frames/adjacent3/journeys/sale-history-line-ar.png) |
| sale review | adjacent3 · 8566cd87 | [English · 320 × 720](../main/frames/shell-en-light-320dp-INVOICE_REVIEW.png) | [العربية · 320 × 720](../main/frames/shell-ar-light-320dp-INVOICE_REVIEW.png) |
| sale tender | adjacent3 · 8566cd87 | [English · 320 × 720](../main/journeys/sale-tender-en.png) | [العربية · 320 × 720](../main/journeys/sale-tender-ar.png) |

<a id="related"></a>
## Related controls · عناصر مرتبطة

Additional price, currency, theme and sale controls provide context. A neighboring capture does not verify an unrelated register row.

توضح صور إضافية السعر والعملة والمظهر وعناصر البيع. الصورة المرتبطة لا تثبت تحقق الصفوف الأخرى.

| Scene · الحالة | Run | English | العربية |
|---|---|---|---|
| 05 compact catalog 360dp font1 5 stress | adjacent3 · 8566cd87 | — | [العربية · 720 × 1560](frames/adjacent3/05_compact_catalog_360dp_font1_5_stress.png) |
| 07 compact catalog 360dp font2 stress | adjacent3 · 8566cd87 | — | [العربية · 720 × 1560](frames/adjacent3/07_compact_catalog_360dp_font2_stress.png) |
| 09 full app 360dp font2 stress | adjacent3 · 8566cd87 | — | [العربية · 720 × 1560](frames/adjacent3/09_full_app_360dp_font2_stress.png) |
| applied invoice 200 | adjacent3 · 8566cd87 | [English · 320 × 720](../main/journeys/applied-invoice-200-en.png) | [العربية · 320 × 720](../main/journeys/applied-invoice-200-ar.png) |
| applied opening trade item 200 | adjacent3 · 8566cd87 | [English · 320 × 720](../main/journeys/applied-opening_trade_item-200-en.png) | [العربية · 320 × 720](../main/journeys/applied-opening_trade_item-200-ar.png) |
| applied purchase 200 | adjacent3 · 8566cd87 | [English · 320 × 720](../main/journeys/applied-purchase-200-en.png) | [العربية · 320 × 720](../main/journeys/applied-purchase-200-ar.png) |
| apply invoice 200 | adjacent3 · 8566cd87 | [English · 320 × 720](../main/journeys/apply-invoice-200-en.png) | [العربية · 320 × 720](../main/journeys/apply-invoice-200-ar.png) |
| apply opening trade item 200 | adjacent3 · 8566cd87 | [English · 320 × 720](../main/journeys/apply-opening_trade_item-200-en.png) | [العربية · 320 × 720](../main/journeys/applied-opening_trade_item-200-ar.png) |
| apply purchase 200 | adjacent3 · 8566cd87 | [English · 320 × 720](../main/journeys/apply-purchase-200-en.png) | [العربية · 320 × 720](../main/journeys/applied-purchase-200-ar.png) |
| cash keypad | adjacent3 · 8566cd87 | [English · 320 × 720](../main/journeys/cash-keypad-en.png) | [العربية · 320 × 720](../main/journeys/cash-keypad-ar.png) |
| first bottle | trial3 · 8566cd87 | [English · 320 × 720](../main/journeys/first-bottle-en.png) | [العربية · 320 × 720](../main/journeys/first-bottle-ar.png) |
| last bottle | trial3 · 8566cd87 | [English · 320 × 720](../main/journeys/last-bottle-en.png) | [العربية · 320 × 720](frames/trial3/journeys/last-bottle-ar.png) |
