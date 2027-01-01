# Customer statements · كشف حساب الزبون

**The running balance stays on one line with its currency.** At 320 dp with English text enlarged to 150%, “185.00” occupied one line and “₪” sat alone on the next in both light and dark themes. The two parts now move together. If the full number is wider than the row, the balance description stays in view and an arrow shows which way to scroll the amount.

**يبقى المبلغ ورمز العملة معًا في سطر واحد.** عند عرض 320 وتكبير الخط بالإنجليزية إلى 150% كان رمز الشيكل يظهر وحيدًا تحت مبلغ 185.00 في المظهرين. الآن ينتقل المبلغ ورمزه معًا. إذا تجاوز عرض الرقم المساحة المتاحة يبقى وصف الرصيد ظاهرًا ويشير سهم إلى اتجاه تمرير المبلغ.

[Changes · التعديل](https://github.com/Bassamalsaqqa/small-trader-android/compare/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4...1951cb1e6a9088700fac3bce4063943250a152c5) · [Statement row · سطر الكشف](https://github.com/Bassamalsaqqa/small-trader-android/blob/1951cb1e6a9088700fac3bce4063943250a152c5/app/src/main/java/com/example/ui/screens/CustomersScreen.kt#L1195) · [Tests · الاختبارات](https://github.com/Bassamalsaqqa/small-trader-android/blob/1951cb1e6a9088700fac3bce4063943250a152c5/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1103) · [Original finding · الملاحظة السابقة](../register/rows/A046.md) · [Register · السجل](../register/matrix.md)

## Matched views · مقارنة الصور

Each “Before” link opens the original capture on **f1b5baf9**. Each “After” link opens **1951cb1e**. Each pair uses API 35 native host graphics, 320 × 720 dp at mdpi and the same customer, two entries and transaction balances. The transaction clock varies with the run. At 150% in English, check both instances of “Balance after.” At 200%, the next entry can be below the fold. The [image index](images.csv) includes exact digests, different pixel counts and positions in the original images. Each rectangle gives left, top, right and bottom in order. Right and bottom are exclusive.

تفتح روابط «قبل» الصور السابقة وروابط «بعد» التصحيح. في كل زوج تظهر الحركتان للزبون نفسه بالمقاس نفسه. يتغيّر وقت تسجيل الحركة حسب وقت تشغيل الفحص. راجع سطر «الرصيد بعدها» تحت كل حركة. يعرض فهرس الصور بصمات الملفات وعدد البكسلات المتغيّرة ومواقعها.

| Language and theme · اللغة والمظهر | 100% | 150% | 200% |
| --- | --- | --- | --- |
| EN · Light / فاتح | [Before · قبل](../register/frames/render/statement-en-light-320dp-100.png) · [After · بعد](frames/statement-en-light-320dp-100.png) | [Before · قبل](../register/frames/render/statement-en-light-320dp-150.png) · [After · بعد](frames/statement-en-light-320dp-150.png) | [Before · قبل](../register/frames/render/statement-en-light-320dp-200.png) · [After · بعد](frames/statement-en-light-320dp-200.png) |
| EN · Dark / داكن | [Before · قبل](../register/frames/render/statement-en-dark-320dp-100.png) · [After · بعد](frames/statement-en-dark-320dp-100.png) | [Before · قبل](../register/frames/render/statement-en-dark-320dp-150.png) · [After · بعد](frames/statement-en-dark-320dp-150.png) | [Before · قبل](../register/frames/render/statement-en-dark-320dp-200.png) · [After · بعد](frames/statement-en-dark-320dp-200.png) |
| AR · Light / فاتح | [Before · قبل](../register/frames/render/statement-ar-light-320dp-100.png) · [After · بعد](frames/statement-ar-light-320dp-100.png) | [Before · قبل](../register/frames/render/statement-ar-light-320dp-150.png) · [After · بعد](frames/statement-ar-light-320dp-150.png) | [Before · قبل](../register/frames/render/statement-ar-light-320dp-200.png) · [After · بعد](frames/statement-ar-light-320dp-200.png) |
| AR · Dark / داكن | [Before · قبل](../register/frames/render/statement-ar-dark-320dp-100.png) · [After · بعد](frames/statement-ar-dark-320dp-100.png) | [Before · قبل](../register/frames/render/statement-ar-dark-320dp-150.png) · [After · بعد](frames/statement-ar-dark-320dp-150.png) | [Before · قبل](../register/frames/render/statement-ar-dark-320dp-200.png) · [After · بعد](frames/statement-ar-dark-320dp-200.png) |

## Narrow display · عرض أضيق

The 280 × 640 dp double-text test covers unavailable, settled, 0.001 JOD in credit, 1,234.50 USD in credit and two oversized balances. Positive means the customer owes money. Negative balances keep the original “In credit” wording with the absolute value. The matching Arabic labels are «عليه» and «له». The JOD case retains the “less than 0.01” display.

في عرض 280 وارتفاع 640 مع خط مضاعف اختبرنا رصيدًا غير متاح وحسابًا خالصًا ورصيدين للزبون بقيمة 0.001 دينار و1,234.50 دولار ومبلغين طويلين. تعني «عليه» أن الزبون مدين وتعني «له» أن المبلغ لصالحه. تظهر القيمة المطلقة مع وصف جهة الرصيد كما في السابق. يظهر مبلغ الدينار بأقل من 0.01.

**How to read the long examples.** Start with the leading digits on the left in both languages. Swipe left to reveal the decimals and currency, then swipe right to return. Direction arrows sit outside the number. The test checks a full-height touch area of at least 48 dp, both ends and the return gesture. Every digit, grouping comma, decimal point and currency character must have visible bounds across the two positions. The label, directional isolates and amount remain intact in the original text exposed to accessibility services.

**لقراءة المبلغ الطويل** ابدأ بالأرقام الأولى على اليسار في اللغتين واسحب إلى اليسار لعرض الكسور والعملة ثم إلى اليمين للعودة. تقع أسهم الاتجاه خارج الرقم. يتحقق الفحص من ارتفاع لا يقل عن 48 ومن ظهور جميع الأرقام وفواصل الآلاف والعلامة العشرية ورمز العملة عبر الموضعين. يبقى الوصف والمبلغ والعملة معًا في النص المخصص لإتاحة الاستخدام.

| State and theme · الحالة والمظهر | English | العربية |
| --- | --- | --- |
| ILS · Owes · عليه · Light / فاتح | [Start · البداية](frames/statement-long-en-light-280dp-200-ILS-start.png) · [End · النهاية](frames/statement-long-en-light-280dp-200-ILS-end.png) | [Start · البداية](frames/statement-long-ar-light-280dp-200-ILS-start.png) · [End · النهاية](frames/statement-long-ar-light-280dp-200-ILS-end.png) |
| ILS · Owes · عليه · Dark / داكن | [Start · البداية](frames/statement-long-en-dark-280dp-200-ILS-start.png) · [End · النهاية](frames/statement-long-en-dark-280dp-200-ILS-end.png) | [Start · البداية](frames/statement-long-ar-dark-280dp-200-ILS-start.png) · [End · النهاية](frames/statement-long-ar-dark-280dp-200-ILS-end.png) |
| USD · In credit · له · Light / فاتح | [Start · البداية](frames/statement-long-en-light-280dp-200-USD-start.png) · [End · النهاية](frames/statement-long-en-light-280dp-200-USD-end.png) | [Start · البداية](frames/statement-long-ar-light-280dp-200-USD-start.png) · [End · النهاية](frames/statement-long-ar-light-280dp-200-USD-end.png) |
| USD · In credit · له · Dark / داكن | [Start · البداية](frames/statement-long-en-dark-280dp-200-USD-start.png) · [End · النهاية](frames/statement-long-en-dark-280dp-200-USD-end.png) | [Start · البداية](frames/statement-long-ar-dark-280dp-200-USD-start.png) · [End · النهاية](frames/statement-long-ar-dark-280dp-200-USD-end.png) |

## Additional states · حالات أخرى

| State · الحالة | English | العربية |
| --- | --- | --- |
| Entry · الحركة | [Before · قبل](../register/frames/render/journeys/statement-row-en.png) · [After · بعد](frames/journeys/statement-row-en.png) | [Before · قبل](../register/frames/render/journeys/statement-row-ar.png) · [After · بعد](frames/journeys/statement-row-ar.png) |
| Loading · التحميل | [Before · قبل](../main/journeys/statement-loading-200-en.png) · [After · بعد](frames/journeys/statement-loading-200-en.png) | [Before · قبل](../main/journeys/statement-loading-200-ar.png) · [After · بعد](frames/journeys/statement-loading-200-ar.png) |
| Read failed · تعذّر العرض | [Before · قبل](../main/journeys/statement-failed-200-en.png) · [After · بعد](frames/journeys/statement-failed-200-en.png) | [Before · قبل](../main/journeys/statement-failed-200-ar.png) · [After · بعد](frames/journeys/statement-failed-200-ar.png) |
| Totals · المجاميع | [Before · قبل](../main/journeys/statement-totals-200-en.png) · [After · بعد](frames/journeys/statement-totals-200-en.png) | [Before · قبل](../main/journeys/statement-totals-200-ar.png) · [After · بعد](frames/journeys/statement-totals-200-ar.png) |
| After retry · بعد المحاولة | [Before · قبل](../main/journeys/statement-recovered-200-en.png) · [After · بعد](frames/journeys/statement-recovered-200-en.png) | [Before · قبل](../main/journeys/statement-recovered-200-ar.png) · [After · بعد](frames/journeys/statement-recovered-200-ar.png) |
| Confirmed empty · فارغ مؤكد | [Before · قبل](../main/journeys/statement-empty-200-en.png) · [After · بعد](frames/journeys/statement-empty-200-en.png) | [Before · قبل](../main/journeys/statement-empty-200-ar.png) · [After · بعد](frames/journeys/statement-empty-200-ar.png) |

## Reproduction and limits · التحقق والحدود

- The [two regression cases](before.args) used f1b5baf9 with only the test file from [2ff17cb8](https://github.com/Bassamalsaqqa/small-trader-android/commit/2ff17cb832a203fedd0a4db3a3117c672060c254). Both failed at the line assertion. With English at 150% the first digit and ₪ were on lines 0 and 1. With Arabic at 200% on the narrower screen the comparison mark and JOD were also on lines 0 and 1. The baseline runtime archive matched the one used for the retained register.
- The first correction at 2ff17cb8 passed 16 tests. Its [original captures](intermediate.csv) still showed a long credit split inside a group of digits, visible in [English](prior/statement-long-en-light-280dp-200.png) and [Arabic](prior/statement-long-ar-light-280dp-200.png). The [stronger narrow test](narrow.args) from [1951cb1e](https://github.com/Bassamalsaqqa/small-trader-android/commit/1951cb1e6a9088700fac3bce4063943250a152c5), applied to that intermediate application, failed on the single-line requirement. These intermediate attempts are separate from the final totals.
- The [focused selection](after.args) passed **16 tests** on 1951cb1e and produced **40 captures**. The [case list](checks.csv) keeps both application and test revisions, result, report and runtime hashes. The [manifest](manifest.json) lists the source trees and the retained register. Verify the files with [SHA256SUMS](SHA256SUMS).
- Use a trusted Android project with its documented SDK, Java and Gradle setup. To reproduce the original failure in disposable test sources, take the application at f1b5baf9 and replace only the NativeVisualEvidenceTest file with the matching test at 2ff17cb8. For the corrected run use 1951cb1e unchanged. Use the corresponding selector file with [the test command](reproduce.md). This follow-up uses only tracked Android unit tests.
- The original [674 checks](../register/tests.md), [gallery](../register/gallery.md), [invoice comparison](../register/invoice.md) and [input investigation](../register/input.md) remain tied to f1b5baf9. This follow-up covers only the changed presentation and adjacent statement behavior. The generated amounts and callbacks are synthetic. Authenticated-device use, TalkBack, actual sharing, posting, offline activation, signing and distribution remain outside this verification. The release hold remains in effect.

فشل الفحصان في الإصدار السابق لانتقال العملة إلى سطر مستقل. نجح الإصلاح الأول في الفحوص الأولية لكن صور الرصيد الطويل كشفت انقسام الأرقام داخل المجموعة. أضفنا فحص السطر الواحد والتمرير لعلاج هذه الحالة. نجحت الاختبارات المحددة في الإصدار المصحح، وتبقى نتائج السجل الأصلي وصوره مرتبطة بالإصدار السابق. هذه فحوص محلية ببيانات تجريبية تخصّ عرض الرصيد والحالات المتصلة به. لم نختبر جهازًا مسجل الدخول أو قارئ الشاشة أو مشاركة فعلية أو ترحيل حركة أو تفعيل العمل دون اتصال. يبقى الإصدار معلّقًا.
