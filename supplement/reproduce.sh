#!/usr/bin/env bash
# Run with bash from a machine with a fully cached, trusted Android toolchain.
set -euo pipefail
umask 077
if [[ $# != 2 ]]; then
    printf '%s\n' 'Usage: bash reproduce.sh TRUSTED_REPO NEW_WORK_DIRECTORY' >&2
    exit 2
fi
bundle=$(cd "$(dirname "$0")" && pwd -P)
source_repo=$(cd "$1" && pwd -P)
commit=1c88b5124a8c96dd75666a6e8ec3415f8f0da5b2
export GIT_OPTIONAL_LOCKS=0 GIT_NO_LAZY_FETCH=1
[[ "$(git -C "$source_repo" rev-parse --verify "$commit^{commit}")" == "$commit" ]]
(cd "$bundle" && sha256sum -c --quiet SHA256SUMS)
: "${JAVA_HOME:?Use a local JDK 21}"
: "${ANDROID_HOME:?Use a local Android SDK with API 36.1}"
gradle_cache=${GRADLE_USER_HOME:-"$HOME/.gradle"}
gradle=("$gradle_cache"/wrapper/dists/gradle-9.3.1-bin/*/gradle-9.3.1/bin/gradle)
[[ -x "${gradle[0]}" ]] || { echo 'Missing cached Gradle 9.3.1' >&2; exit 2; }
gradle_bin=$(realpath "${gradle[0]}")
cpus=$(python3 -c 'import os; print(",".join(map(str,sorted(os.sched_getaffinity(0))[:2])))')
mkdir -- "$2"
work=$(cd "$2" && pwd -P)
mkdir "$work"/{src,frames,cache-jars}
for version in 15-robolectric-13954326-i7 16-robolectric-13921718-i7; do
    jar="$HOME/.m2/repository/org/robolectric/android-all-instrumented/$version/android-all-instrumented-$version.jar"
    [[ -s "$jar" ]] || { echo "Missing cached android-all-instrumented $version" >&2; exit 2; }
    ln -s "$jar" "$work/cache-jars/"
done
git -C "$source_repo" archive --format=tar "$commit" | tar -xf - -C "$work/src"
cd "$work/src"
sha256sum --check --quiet "$bundle/FONTS.sha256"
git apply --no-index --check "$bundle/test-only.patch"
git apply --no-index "$bundle/test-only.patch"
export JAVA_TOOL_OPTIONS="-XX:ActiveProcessorCount=2 -XX:+UseSerialGC -Duser.timezone=UTC -Drobolectric.offline=true -Drobolectric.dependency.dir=\"$work/cache-jars\""
export TRADER_VISUAL_OUTPUT_DIR="$work/frames"
taskset -c "$cpus" "$gradle_bin" --offline --no-daemon --no-watch-fs --no-parallel --no-configuration-cache --max-workers=1 \
    --no-build-cache -Psmalltrader.lowThreadTests=true -Psmalltrader.testIoParallelism=2 -Psmalltrader.testForkEvery=8 -Dorg.gradle.jvmargs="-Xmx2304m -XX:ActiveProcessorCount=2 -XX:+UseSerialGC -Dfile.encoding=UTF-8" \
    :app:testDebugUnitTest --tests com.example.ExpandedNativeTest
python3 "$bundle/verify.py" "$work"
