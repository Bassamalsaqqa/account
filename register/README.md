# Android #43 · Merchant and staff checks · فحوص التاجر والموظف

[Register · السجل](matrix.md) · [Gallery · الصور](gallery.md) · [Invoice review · مقارنة الفاتورة](invoice.md) · [Input incident · فحص الإدخال](input.md)

[Source at f1b5baf9](https://github.com/Bassamalsaqqa/small-trader-android/commit/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4) · [Draft #43](https://github.com/Bassamalsaqqa/small-trader-android/pull/43) · [Host tests · الاختبارات](tests.md) · [Method and limits · الطريقة والحدود](method.md) · [Reproduce · إعادة الفحص](harness/README.md)

**Release on hold.** The register covers 225 Android entries and 55 workflow criteria. Open an ID to see the exact scope, known limitations, test sources and bilingual examples. All 268 Android-applicable entries still require acceptance. Twelve web-only entries are kept for traceability.

**الإصدار معلّق.** يشمل السجل 225 بندًا لأندرويد و55 معيارًا لمسارات العمل. افتح الرقم لمراجعة النطاق والقيود والاختبارات والصور باللغتين. يبقى اعتماد 268 بندًا تخص أندرويد معلّقًا. احتفظنا بـ12 بندًا للويب فقط.

**Open finding at f1b5baf9** · [A046](rows/A046.md) shows a currency symbol on a line by itself in English at 320 dp and 150% text. [Light theme](frames/render/statement-en-light-320dp-150.png) · [Dark theme](frames/render/statement-en-dark-320dp-150.png)

**ملاحظة مفتوحة** · انفصل رمز الشيكل عن مبلغ الرصيد في سطر مستقل في المظهرين عند عرض 320 وخط 150% بالإنجليزية. يخصّ ذلك صفحة الزبون وكشفه ومسار التحصيل.

## What changed · ما تغير

| Current · التصنيف | Rows · عدد الصفوف | From the 238 · من الصفوف الـ238 |
| --- | --- | --- |
| Web only · ويب فقط | 12 | 12 |
| Pilot held · التجربة معلّقة | 5 | 0 |
| Launch open · فتح النسخة معلّق | 6 | 0 |
| Rotation open · الدوران معلّق | 1 | 0 |
| Fix retested · أعيد فحص الإصلاح | 5 | 0 |
| Host control · اختبار سلوك محلي | 2 | 2 |
| Host workflow · مسار محاكى | 56 | 31 |
| Host state · حالة معروضة | 193 | 193 |
| Total · المجموع | 280 | 238 |

The previous register marked 238 entries as “not rerun.” The refreshed Android evidence for those entries consists of 193 related states, 31 workflow entries and two non-screen controls. The 12 web-only entries receive no Android result. A state or workflow entry can have partial evidence. Five previous findings have focused host regression checks. The 11 blocked entries and physical rotation remain open.

من أصل 238 بندًا لم يُعد فحصها سابقًا، توجد الآن شواهد محلية لـ193 حالة و31 بندًا لمسارات عمل واختبارين لسلوك غير مرئي. لا تخص البنود الـ12 المتبقية تطبيق أندرويد. تظل النتائج جزئية وتبقى 11 حالة متعذرة وفحص تدوير الجهاز مفتوحة.

## Host evidence · الدليل المحلي

674 distinct tests passed and 1236 captures were produced on this app revision. All inputs are synthetic. Shared states can support several entries. [Image hashes](images.csv) · [Earlier image comparisons](comparisons.csv) · [Source locations](sources.csv) · [Checksums](SHA256SUMS)

نجح 674 اختبارًا مختلفًا وأُنشئت 1236 صورة لهذا الإصدار ببيانات تجريبية. يمكن أن ترتبط الصورة بأكثر من بند.

| Batch · المجموعة | JUnit | Images · صور |
| --- | --- | --- |
| render | 113 | 750 |
| supplement | 84 | 214 |
| focused | 462 | 246 |
| controls6 | 15 | 26 |

## How to browse · طريقة التصفح

The register and gallery above open directly on GitHub. To search by ID, scope or prior result, download the entire evidence snapshot, extract it and open [register/index.html](index.html) locally. Keep the original folders beside this one. An unchanged image links to its byte-identical file in the preserved evidence.

يمكن فتح السجل والصور مباشرة. للبحث بالرقم أو النطاق أو الحالة السابقة نزّل الأرشيف كاملًا وفك ضغطه ثم افتح ملف الفهرس داخل مجلد السجل. أبقِ المجلدات السابقة بجانبه لأن بعض الروابط تستخدم صورًا مطابقة تمامًا.

## Separate evidence · أدلة منفصلة

The [earlier register](../acceptance/coverage/README.md) and [short-window follow-up](../short-window/README.md) retain their original revisions. The quarantined emulator image is historical and separate from all counts above. No physical device, real sign-in, active offline pilot, merge or deployment was qualified.

احتفظت الأدلة السابقة بإصداراتها الأصلية. صورة المحاكي السابقة منفصلة عن الأعداد أعلاه. لم تُعتمد تجربة جهاز فعلي أو تسجيل دخول حقيقي أو تشغيل البيع دون اتصال أو أي دمج أو نشر.
