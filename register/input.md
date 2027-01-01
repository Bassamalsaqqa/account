# Sign-in input · إدخال البريد عند تسجيل الدخول

[Overview · نظرة عامة](README.md) · [Sign-in · الدخول](rows/A132.md) · [Company selection · اختيار المنشأة](rows/J01.md) · [Tests · الاختبارات](tests.md#registerhosttest)

## What the emulator established · ما أثبته المحاكي

The [blank Arabic sign-in capture](emulator/login-ar.png) is from a separate Android API 35 QA build. It shows a 720 × 1520 display, the email and password labels, two blank fields and a disabled sign-in action. The sanitized run record reports exit code 1 at the first masked email fill. Output was suppressed. No password was entered, no login completed and no merchant screen was reached. The session remains quarantined. This investigation used only the sanitized image, its summary and application source. There was no device retry.

تعود الصورة إلى نسخة اختبار منفصلة. تظهر شاشة دخول عربية فارغة قبل محاولة إدخال البريد. توقفت الأداة عند محاولة الإدخال الأولى برمز خروج 1 وحُجب الخرج لحماية الخصوصية. لم تُدخل كلمة مرور ولم يتم تسجيل الدخول أو الوصول إلى شاشة تاجر. بقيت الجلسة معزولة ولم تُعد المحاولة.

| Provenance · المصدر | Identifier · المعرّف |
| --- | --- |
| QA Git tree · شجرة الاختبار | 8d33db2f162f90ae5541f49475e2b13ea0c6a339 |
| Blank capture SHA-256 · بصمة الصورة | 9273cf09ed64936856d856b119a936eb25aabad2ee60f4a0149b88bfadf8e47c |
| Android #43 · رمز التطبيق | f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4 |

## Comparable code · المصدر المشترك

The QA tree and #43 have identical Git blobs for the [sign-in fields](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/main/java/com/example/ui/staff/StaffSignInScreen.kt#L207), [shared input](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/main/java/com/example/ui/components/TraderField.kt#L37) and [autofill registration](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/main/java/com/example/ui/staff/CredentialAutofill.kt#L19). The surrounding app and the build are different. The Compose email editor uses a plain text field with an email keyboard type, a label in its decoration, an autofill modifier, a test tag and a Next action. Password masking belongs to the separate password input. A masked automation operation describes how input was handled by the tool. It does not demonstrate password semantics on the email field.

تطابقت ملفات حقل الدخول والمحرر المشترك والتعبئة التلقائية بين النسختين. يستعمل البريد حقلًا نصيًا وإجراء الانتقال إلى الحقل التالي. إخفاء إدخال الأداة لا يثبت أن حقل البريد نفسه يعامل البريد ككلمة مرور.

## What the host checked · الفحص المحلي

[English](rows/A132.md) and [Arabic](rows/A132.md) checks use a synthetic empty form on Robolectric API 35, 360 × 760 dp at xhdpi. They require an enabled editor with the SetText action, an empty form before input, focus from a simulated tap, exact entry and replacement of reserved example text, Next focus on the password editor, an empty password and zero submissions. Only the blank state is captured. [Test source](harness/RegisterHostTest.kt). The form has no server connection.

تتحقق الفحوص باللغتين من قابلية تحرير الحقل واكتساب التركيز باللمس المحاكى وإدخال نص تجريبي واستبداله ثم الانتقال إلى حقل كلمة المرور. بقيت كلمة المرور فارغة ولم تُرسل البيانات. لا يوجد اتصال بخادم في هذا المثال.

**Cause unresolved.** A pre-action image cannot establish which accessibility node the device tool selected, whether the editor held focus, whether the platform accepted the input or which operation returned the failure. Host semantics cannot recover any of those missing observations. The retained record has no redacted error category or post-action state. Device input, the real keyboard and authenticated access remain open. A future separately approved investigation would need only the failed step, a non-sensitive error category and the editable, focus and empty-state flags. Typed text, session data and secrets should remain excluded.

**السبب غير محسوم.** لا تكشف صورة ما قبل المحاولة العنصر الذي اختارته الأداة ولا حالة التركيز أو نتيجة الإدخال. تبقى لوحة المفاتيح الفعلية والدخول بحساب معتمد دون تحقق. يكفي عند السماح بتحقيق مستقل توثيق الخطوة ونوع الخطأ وحالات التحرير والتركيز وفراغ الحقل دون تسجيل النص أو بيانات الجلسة.
