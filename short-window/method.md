# Verification methods · أسلوب التحقق

[Browse results · عرض النتائج](README.md) · [Registers · السجل](coverage.csv) · [All captures · الصور](captures.csv) · [Source manifest · المصادر](sources.csv) · [Test log · الاختبارات](tests.csv)

## Scope · النطاق

The original [review register](../acceptance/coverage/README.md) and [images](../acceptance/images.md) describe Android df5212895cbcd8fd281a008f7858b6ea97dafcc4. This addition preserves the files of [the original evidence commit](https://github.com/Bassamalsaqqa/account/tree/779812f18ca29ee790a821333f5ad2842c852e26). It keeps original and subsequent outcomes separate. A “host fix verified” row means the specific reported symptom was checked in a host test. “Host checks only” records related evidence without accepting the entire workflow. Other rows carry no new acceptance.

تظل الصور والنتائج الأصلية محفوظة. يصف كل صف نتيجة المراجعة السابقة وما جرى التحقق منه لاحقًا. تأكيد الإصلاح في بيئة الاختبار يقتصر على العَرَض المحدد. لا تثبت الصورة وحدها اكتمال رحلة كاملة أو نجاحها على هاتف حقيقي.

## Inputs · إصدارات الاختبار

| Group | Exact Android commit | Tests | Captures |
|---|---|---:|---:|
| trial3 | [8566cd87ad69a03451f2378ae78fa39ed673b137](https://github.com/Bassamalsaqqa/small-trader-android/commit/8566cd87ad69a03451f2378ae78fa39ed673b137) | 69 | 260 |
| adjacent3 | [8566cd87ad69a03451f2378ae78fa39ed673b137](https://github.com/Bassamalsaqqa/small-trader-android/commit/8566cd87ad69a03451f2378ae78fa39ed673b137) | 41 | 151 |
| check1 | [f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4](https://github.com/Bassamalsaqqa/small-trader-android/commit/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4) | 16 | 34 |

The tests ran on isolated Kotlin overlays based on f1556651fe9ae83657c22034e84c99da3291dfc8. After the commits were created every application and test input was checked for byte equality against Git, 283 paths for the first two groups and 284 for the final group. The [test ledger](tests.csv) includes each test file digest, exact commit URL, result XML digest and debug runtime JAR digest. All 126 executions passed with zero skips, representing 116 different methods across the two revisions. Only the 16 final checks ran with the last change. Earlier groups used the first revision. The terminal group changed the shared-stock label in Invoice Review. The two new captures show the restricted session, 24 match trial3, and eight match previously archived product and mixed-unit editor captures. The host compiler logged a KSP disposal exception on a background AWT thread. Gradle reported success and all selected JUnit cases completed.

أُجريت الاختبارات على نسخ معزولة من ملفات كوتلن، ثم طوبقت الملفات مع الإصدارين في Git. نجحت 126 عملية اختبار تشمل 116 حالة مختلفة. أُجريت 16 حالة فقط مع آخر تعديل لحد الكمية في مراجعة الفاتورة. يحدد السجل إصدار كل اختبار وصورة على حدة.

Each record in [captures.csv](captures.csv) describes the actual render and its source commit. A reference can point to an earlier byte-identical image. The 445 records require 293 new PNGs. The other references reuse 62 original files or previously indexed renders and 90 matching renders within this addition. Image dimensions describe the PNG canvas. Empty background outside a constrained window is part of the original capture.

## Actions and dimensions · المهام والأبعاد

* Robolectric SDK 35 with native Android graphics, Compose test input, local fixtures, English LTR and Arabic RTL. Isolated debug tests used one Gradle worker and a two-core limit. The test method links identify exact test setup and assertions. The app's offline pilot stayed disabled.
* On a 320 × 640 dp mdpi host at 2× text, the focused catalog and checkout were checked at 137, 138, 209, 210, 211, 359, 360 and 361 dp remaining height. Multiple-result tests start at the first result. At 270 dp remaining height they swipe to an initially invisible second match, require a full Add target, check the name, add the item and confirm identity, quantity and unit price.
* At 137, 359 and 360 dp the amount checks cover pending and large totals. A very long amount may scroll horizontally. The two ends are separate captured positions. The expanded 270 dp wrapped-unit examples keep the whole USD amount visible and leave a 51 dp editor in English and 57 dp in Arabic. The [measured ink bounds](totals.csv) supplement the uncropped text layout and single-line tests.
* Split layouts use a 960 × 720 dp mdpi host with widths including 839, 840 and 960 dp. The [fractional-density checks](density.csv) simulate 430/160 local density within a 3900 × 900 pixel mdpi host. The three composition widths are 2930, 2932 and 3850 px. The available heights are 137, 170 and 312 dp. These are local density and layout checks.
* The editor test changes only the dialog configuration of a 320 × 1600 dp host, giving the dialog 120, 136, 137 or 138 dp of height. It checks a full editable row, a visible Apply button, a touch click and the stored view-model quantity. Focus and traversal are exercised in Compose. The wrapped actions also exercise Tab and Enter.
* A 390 × 1050 dp fixture gives two rice lines 12 kg of shared warehouse stock while their product snapshots still say ten. The box uses six kg. The screen and quantity editor show one box and six kg of loose stock as the respective line maxima. Two boxes or 6.001 kg are rejected. The restricted fixture cannot post.
* The [payment outcomes](payments.csv) record direct, corrected and reopened customer payments in both languages. Each final submission yielded one repository call, one added in-memory fixture transaction, and one displayed result after the test dispatched queued work. The original timeouts lacked these observations. They cannot establish whether an earlier transaction was recorded. Explicit Cancel clears editable fields. Back and Escape preserve resumable content.

تُختبر واجهة أندرويد باللغتين مع تكبير الخط والمحافظة على اتجاه الأرقام. يجري تقليص مساحة العرض لمحاكاة لوحة المفاتيح واختبار التمرير والوصول إلى الإجراءات. تتحقق اختبارات الدفعات من طلب واحد وزيادة المعاملات التجريبية بمقدار واحد وظهور النتيجة. عند توفر 12 كغم يظهر الحد الأقصى علبة واحدة و6 كغم للسطر الآخر، وتُرفض الزيادة في كلتا اللغتين.

## Limits · حدود التحقق

Only synthetic host results are included. No authenticated emulator build was available. The [earlier device inventory](../acceptance/review/method.md) recorded an emulator with unverified installed variants, no physical device and no verified TalkBack setup. Physical keyboard and IME input, TalkBack, actual rotation, process death, live settlement, printing and signed installation remain unverified. J53 covers layout resizing and saved-state restoration only. No distribution, release or offline activation is represented here.

النتائج من بيئة اختبار محلية فقط. لم يتوفر إصدار موثّق على المحاكي أو جهاز فعلي. لم يُختبر قارئ الشاشة TalkBack أو لوحة المفاتيح الفعلية أو تدوير الجهاز أو إنهاء العملية أو التسوية الحقيقية أو الطباعة. لم يُنفذ توزيع أو تفعيل للعمل دون اتصال.
