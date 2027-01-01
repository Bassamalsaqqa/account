# Host method and limits · الطريقة وحدود التحقق

[Overview · نظرة عامة](README.md) · [Register · السجل](matrix.md) · [Tests · الاختبارات](tests.md) · [Image index · الصور](images.csv)

## Revisions and method · الإصدارات والطريقة

All current rows refer to [Android f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4](https://github.com/Bassamalsaqqa/small-trader-android/commit/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4). The 145 screen and 45 journey criteria in the [original implementation kit](https://github.com/Bassamalsaqqa/account/tree/b89953d4cd20d092be82bff18137e8424be02191/references/ui/ink-jade/implementation/coverage) are preserved. The expanded register adds 80 screens, calls or components and 10 journeys. Current line mappings in [sources.csv](sources.csv) follow the point in source, including the new stock-label signature. “Screen” also covers wrappers, branches and dialogs. Some states deliberately share supporting images.

ترتبط الصفوف الحالية بإصدار أندرويد المذكور. بقيت معايير الشاشات الـ145 والمسارات الـ45 الأصلية وأضيف 80 مكوّنًا أو موضع استدعاء و10 مسارات. قد تشترك عدة بنود في صورة عنصر واحد، وقد يكون البند غلافًا أو فرعًا برمجيًا بلا شاشة مستقلة.

- [Build inputs](inputs.csv) list the tracked files checked before and after the runs. [Batch records](builds.csv) identify the application tree, runtime class archive, test-only sources and counts. [Method records](tests.csv) identify the selected tests, source hashes and private XML digests. Console streams and raw XML stay out of this publication.
- The fresh runs exercise the existing Android unit and Compose fixtures plus the [test-only sources](harness/README.md). Robolectric native graphics draws Android views on the host. English and Arabic direction, the dimensions of each image and the relevant fixture are recorded separately. Pixel dimensions may differ from layout dimensions in dp. A dialog may occupy a window smaller than the activity.
- The checkout, receipt and recovery examples use local records, injected repositories, callbacks, test storage or mock responses. The signed-in shell fixture injects a fake coordinator. No live sign-in, external submission or production data is part of these runs. No assertion count is inferred from the number of JUnit cases.
- The 67 historical native methods, 331 earlier focused methods, 84 supplementary methods and 116 distinct short-window methods overlap. Every earlier selector was matched against a fresh passing method. The total counts each distinct current method once. Additional checks cover launch policy, callback disposal, storage and synthetic recovery. Elapsed times are excluded from this report.
- [Image comparisons](comparisons.csv) map current files to 964 previous scene entries and 445 short-window observations. These are regression comparisons. The [original design assessment](invoice.md) is separate. Multiple prior observations can refer to the same scene. The baseline folders are unchanged.
- New renders were hashed before reuse. Every reused file must match its new capture byte for byte. A link to an older folder means the current image has the same digest. No unmatched image is carried forward as a current result. Differences in PNG bytes are recorded without treating them as defects or approvals.
- A link from a register entry to a screen, neighboring state, component or test class can establish only what the fixture actually shows or asserts. A successful host method does not prove every route, language, interaction, visual criterion, permission or device combination. Web-only criteria remain assigned to web review.

تشمل الأدلة ملفات الإدخال وبصماتها ونتائج كل اختبار وأبعاد كل صورة. لا نعرض سجلات النظام الخاصة أو ملفات النتائج الخام. رُسمت الواجهات محليًا باستعمال بيانات تجريبية واستجابات محاكاة دون اتصال ببيانات حقيقية. لا يُحتسب الاختبار المتكرر مرتين. كل صورة استُخدم لها رابط قديم طابقت الصورة الجديدة بايتًا ببايت. تبقى مقارنة التصميم الأصلي منفصلة عن المقارنة بالنسخة السابقة.

## What stays open · ما بقي معلّقًا

| Area · المجال | Current extent · حدود الدليل |
| --- | --- |
| Merchant identity · هوية التاجر | Synthetic sign-in, challenge, role and recovery screens. The [separate emulator session](input.md) ended before authentication. No authorized merchant walkthrough. |
| Input · الإدخال | Compose touch, keyboard, text actions and simulated available heights. Physical and software keyboards, autofill service, system insets and TalkBack need device checks. |
| Orientation · التدوير | Compose resizing, saved-state simulation and a test activity with orientation changes. Real device rotation and process death remain open. |
| Offline · دون اتصال | Disabled gate, synthetic outbox and local recovery checks only. No activation, real lease, field synchronization or live recovery qualification. |
| Hardware · الأجهزة | No physical phone, scanner, Bluetooth printer, camera, document picker, file recipient, system share sheet or upgrade qualification. |
| Authorization · الصلاحيات | Testing a permission combination or synthetic server response cannot establish production authorization. |
| Visual review · الفحص البصري | The comparison covers identified views. No blanket visual, contrast, accessibility or merchant acceptance. |
| Stack · الفروع | The isolated Assistant trial is reported separately. Its source and results are excluded from this register. |
| Release · الإصدار | No application merge, offline rollout, signing, distribution or deployment. |

تبقى تجربة التاجر المعتمد واختبارات الجهاز الفعلي والإتاحة ولوحة النظام والدوران واستعادة العملية والكاميرا والملفات والمزامنة غير مكتملة. لا يمنح هذا السجل إذنًا بالدمج أو التفعيل أو النشر التشغيلي.

## Image comparisons · مقارنة الصور

The [comparisons](comparisons.csv) retain a row for each earlier image, even when the same view has more than one historical version. The first set has 964 files. The next set adds 445 comparisons with 175 shared scene names. Together they cover 1,210 existing views. The 26 new control and invoice captures have no old image in this index.

The file records the exact before and after digests and paths. For each changed file, the count measures pixels with any changed color channel. Each box in **changed_bands** encloses consecutive rows of differences, ordered left, top, right and bottom in original pixels, with right and bottom excluded. No pixels outside those bands changed. The area name describes the relevant region. Date and time rows vary with the host clock. They remain in the report. An earlier classification is reused only for the same pair of file hashes and the same count of different pixels. These comparisons describe changes and have no effect on any visual baseline. Unchanged images can still contain a defect, including the statement balance at 150% text.

يتضمن ملف المقارنة صفًا لكل صورة سابقة، حتى عند تكرار المشهد في أكثر من إصدار. ارتبطت 1,210 حالة حالية بـ1,409 صور سابقة. أُضيفت 26 صورة بلا مقابل قديم. يبيّن كل صف بصمتي الملفين وموضعهما وعدد البكسلات المتغيّرة. تحدد المربعات مواضع التغير من اليسار والأعلى ثم الحدين الأيمن والسفلي غير المشمولين. بقيت الفروق الناتجة من عرض التاريخ والوقت في التقرير. لم تُستبدل الصور المرجعية، وتطابق الصور لا ينفي احتمال وجود عيب.

## Activity recreation · إعادة إنشاء شاشة الاختبار

The first orientation fixture lost the Compose hierarchy after a direct Robolectric controller change. Thirteen other checks in that attempt passed. Both orientation cases stopped before checking the wide layout. The final test uses the existing ActivityScenario recreation pattern, changes resource qualifiers, mounts the same screen on the new component activity and checks activity identity, orientation and retention of the same view model. The test starts at 360 × 760 dp, changes to 960 × 540 dp and returns to 360 × 760 dp, all at mdpi. Both languages keep the search query, two lines, the last line identity and the increment from two to three. Review remains actionable and the product list restores the query. No evidence in this sequence covers physical rotation, an installed app session or process death.

فقد الاختبار الأول واجهة Compose بعد تغيير الاتجاه مباشرةً داخل المحاكي المحلي للاختبارات، فتوقف التحقق باللغتين قبل فحص الوضع الأفقي. أعاد الاختبار النهائي إنشاء شاشة تجريبية وفحص تغيّر هوية الشاشة والاتجاه وبقاء نموذج الحالة نفسه. انتقل العرض من 360 × 760 إلى 960 × 540 ثم عاد، وبقي البحث والسطران والكمية بعد زيادتها من اثنتين إلى ثلاث. بقيت المراجعة متاحة وظهر البحث عند العودة للأصناف. يبقى تدوير الجهاز الفعلي واسترجاع التطبيق بعد إنهاء العملية دون تحقق.

## Last invoice row · آخر سطر في الفاتورة

The 390 dp review showed a partly visible third row in English. A follow-up adds one upward drag and checks the full row, price, total and both step buttons before going to payment. Two runs were interrupted before image capture. A later run stalled in Robolectric’s frame loop. A thread dump showed the Compose lazy-list prefetch scheduler requesting another frame while the host waited for idle. That test worker was stopped. The published test follows the existing Android ShortWindowLayoutTest setup and advances the synthetic clock to the same starting point as JVM time before composing. The gesture and visibility checks remain in place. Earlier attempts are excluded from the passing counts.

ظهر جزء من السطر الثالث في المراجعة الإنجليزية بعرض 390. أضيف سحب واحد إلى أعلى وفحص ظهور السطر كاملًا وسعره ومجموعه وزرّي الكمية قبل متابعة الدفع. توقفت محاولتان قبل التقاط الصور، ثم لم تكتمل محاولة أخرى بسبب دوران جدولة الإطارات ضمن بيئة الاختبار. في الفحص النهائي جرت مزامنة ساعة الاختبار وفق طريقة مستخدمة سابقًا. بقيت شروط الظهور والتمرير كما هي. لم تدخل المحاولات السابقة في الأعداد النهائية.
