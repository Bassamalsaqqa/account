# Reproduce the host checks · إعادة الفحوص المحلية

Use a trusted working copy of the Android app at **f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4**, the Android project’s documented JDK and SDK, and a shell with Bash. The desktop test process uses one Gradle worker and Robolectric. No emulator, phone, live account, signing or offline pilot is required. Use a dedicated empty directory for the generated output.

The Kotlin files in this folder are added only to the unit-test source set. The expanded harness matches the [historical test patch](../../supplement/test-only.patch). The remaining classes are additional checks for the sign-in editor, connectivity, theme, activity recreation and the reference invoice. The initialization script adds the three new controls only for their own batch. [Build records](../builds.csv) specify the exact overlay for each evidence run. Folder names and classpath cache locations are local choices. The earlier runs used separate input checks and private logs.

من جذر مصدر أندرويد الموثوق استخدم نسخة الإصدار أعلاه وأدوات البناء الموثقة. اختر مجلدًا فارغًا للنتائج. يضيف السكربت الملفات لمجموعة فحوص الوحدة فقط ولا يفعّل المبيعات دون اتصال أو يحتاج حسابًا حقيقيًا. يمكن إعادة تشغيل مجموعات محددة من خلال ملفات الاختيار.

Set **HARNESS** to this extracted harness folder and **RESULTS** to the absolute path of your new directory. Follow the project’s dependency setup instructions first. The example assumes the Gradle and Robolectric dependencies are available. In a prepared offline environment add the normal offline options for the cached Android runtimes. Images can depend on the runtime, time and rendering environment. Do not replace the retained evidence.

```bash
set -euo pipefail
test "$(git rev-parse HEAD)" = "f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4"
test -z "$(git status --porcelain)"
test -f "$HARNESS/test.init.gradle"
mkdir "$RESULTS"
export HARNESS RESULTS
export TEST_OVERLAY="$RESULTS/test-only"
mkdir "$TEST_OVERLAY"
cp "$HARNESS/ExpandedNativeTest.kt" "$TEST_OVERLAY/"
export JAVA_TOOL_OPTIONS="-XX:ActiveProcessorCount=2 -XX:+UseSerialGC -Duser.timezone=UTC"
for batch in render supplement focused controls6
do
  heap=1920m
  if [[ "$batch" == controls* ]]
  then
    cp "$HARNESS"/Register*Test.kt "$TEST_OVERLAY/"
    heap=1920m
  fi
  export TRADER_VISUAL_OUTPUT_DIR="$RESULTS/$batch/frames"
  mkdir -p "$TRADER_VISUAL_OUTPUT_DIR"
  selection=()
  while read -r method
  do
    if test -n "$method"
    then
      selection+=(--tests "$method")
    fi
  done < "$HARNESS/$batch.args"
  bash gradlew --no-daemon --no-parallel --no-watch-fs --max-workers=1 \
    --no-configuration-cache --no-build-cache --project-cache-dir "$RESULTS/project-cache" \
    -Dorg.gradle.jvmargs="-Xmx$heap -XX:MinHeapFreeRatio=15 -XX:MaxHeapFreeRatio=30 -XX:ActiveProcessorCount=2 -XX:+UseSerialGC -Dfile.encoding=UTF-8" \
    -Psmalltrader.lowThreadTests=true -Psmalltrader.testIoParallelism=2 -Psmalltrader.testForkEvery=8 \
    -I "$HARNESS/test.init.gradle" :app:testDebugUnitTest "${selection[@]}"
  cp -R "$RESULTS/build/app/test-results/testDebugUnitTest" "$RESULTS/$batch/results"
done
```

The tests include local mock transports and scheduled host timeouts. They do not send a real sale, change a permission or bypass the disabled offline pilot. A retry must start in a new output directory with the same source pin and documented cause.
