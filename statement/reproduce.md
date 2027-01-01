# Reproduce the statement check · إعادة فحص كشف الحساب

[Review · المقارنة](README.md) · [Test cases · النتائج](checks.csv)

Run this from the appropriate trusted Android source revision using the repository’s documented JDK and Android SDK. Set **GROUP** to before, narrow or after. Set **EVIDENCE** to this statement directory by absolute path and **OUTPUT** to an unused absolute directory. Keep each attempt separate. The normal project build directory must also be disposable. The example assumes the project and Robolectric dependencies are available. An offline host can use its prepared dependency directories.

- **Before** uses the application at f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4 with only app/src/test/java/com/example/NativeVisualEvidenceTest.kt from 2ff17cb832a203fedd0a4db3a3117c672060c254. The two new line checks fail in this configuration.
- Run the first correction at 2ff17cb832a203fedd0a4db3a3117c672060c254 unchanged with after.args to reproduce the initial 16 checks. **Narrow** uses that application with only the same test file from 1951cb1e6a9088700fac3bce4063943250a152c5. Its stricter one-line requirement fails on the first correction.
- **After** uses 1951cb1e6a9088700fac3bce4063943250a152c5 without changes. The checks cover the existing native test matrix, long currency cases and related statement tests.

من مجلد مصدر أندرويد حدّد مسار مجلد الأدلة ومجلد نتائج فارغًا واختر مجموعة الفحص. في الحالة السابقة يتغير ملف الاختبار وحده. استخدم النسخة المصححة دون أي تعديل للفحص اللاحق. افصل مجلدات النتائج واتبع متطلبات إعداد مشروع أندرويد.

```bash
set -euo pipefail
case "$GROUP" in
  before|narrow|after) ;;
  *) exit 2 ;;
esac
mkdir "$OUTPUT"
export TRADER_VISUAL_OUTPUT_DIR="$OUTPUT/frames"
mkdir "$TRADER_VISUAL_OUTPUT_DIR"
export JAVA_TOOL_OPTIONS="-XX:ActiveProcessorCount=2 -XX:+UseSerialGC -Duser.timezone=UTC"
selection=()
while read -r method
do
  if test -n "$method"
  then
    selection+=(--tests "$method")
  fi
done < "$EVIDENCE/$GROUP.args"
bash gradlew --no-daemon --no-parallel --no-watch-fs --max-workers=1 \
  --no-configuration-cache --no-build-cache --rerun-tasks \
  -Dorg.gradle.jvmargs="-Xmx1920m -XX:ActiveProcessorCount=2 -XX:+UseSerialGC -Dfile.encoding=UTF-8" \
  -Psmalltrader.lowThreadTests=true -Psmalltrader.testIoParallelism=2 -Psmalltrader.testForkEvery=8 \
  :app:testDebugUnitTest "${selection[@]}"
```

The archived attempt used a dedicated project cache and build directory, offline dependencies, one test worker and native Robolectric graphics. The runtime and report hashes identify those specific attempts. Timestamps in the fixture, host directory layout, archive metadata and report timings can change file hashes.
