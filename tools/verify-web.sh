#!/usr/bin/env bash
# Run only in a clean QA checkout with locked dependencies and no application environment.
set -euo pipefail
umask 077
[[ $EUID != 0 && ! -e .env && ! -e .env.testing && ! -e bootstrap/cache/config.php ]]
head=$(git rev-parse HEAD)
[[ -z $(git status --porcelain) ]]
# Round-trip the synthetic voice fixtures before starting the database suite.
check_voice_fixture() {
  local codec=$1 format=$2 bytes
  bytes=$(ffmpeg -nostdin -v error -f lavfi -i sine=d=0.2 -c:a "$codec" \
    -movflags frag_keyframe+empty_moov -f "$format" pipe:1 |
    ffmpeg -nostdin -v error -xerror -protocol_whitelist pipe -i pipe:0 \
      -map 0:a:0 -ac 1 -ar 16000 -f s16le pipe:1 | wc -c)
  ((bytes >= 3200))
  echo "Synthetic $format/$codec audio round-trip passed"
}
check_voice_fixture libopus ogg
check_voice_fixture aac mp4
python3 -B tools/test_verify.py
python3 tools/validate-mobile-contract.py
python3 -O tools/validate-mobile-contract.py
python3 -OB tools/validate-assistant-contract.py
python3 -OB tools/validate-assistant-profiles.py
python3 -OB tools/validate-assistant-workflows.py
python3 -OB tools/validate-assistant-records.py
python3 -OB tools/validate-assistant-updates.py
python3 -OB tools/validate-assistant-drafts.py
python3 -OB tools/validate-assistant-catalog.py
python3 -OB tools/validate-assistant-directories.py
python3 -OB tools/validate-assistant-quotes.py
python3 -OB tools/validate-assistant-purchases.py
python3 -OB tools/validate-assistant-inventory.py
python3 -OB tools/validate-assistant-amendments.py
python3 -OB tools/validate-assistant-corrections.py
python3 -OB tools/validate-assistant-openings.py
python3 -OB tools/validate-assistant-posting.py
python3 -OB tools/validate-assistant-receiving.py
python3 -OB tools/validate-assistant-payroll-reversals.py
python3 -OB tools/validate-assistant-payroll.py
python3 -OB tools/validate-assistant-returns.py
python3 -OB tools/validate-assistant-staff-reports.py
python3 -OB tools/validate-assistant-staff.py
python3 -OB tools/validate-assistant-statements.py
python3 -OB tools/validate-assistant-sharing.py
python3 -OB tools/validate-assistant-clarifications.py
python3 -OB tools/validate-assistant-aliases.py
python3 -OB tools/validate-assistant-receipt-lifecycle.py
python3 -OB tools/validate-assistant-stock-openings.py
base=${MARIADB_BASE:-/usr}
work=$(mktemp -d /tmp/trader-qa.XXXXXXXX)
echo "QA directory $work"
export TMPDIR="$work/tmp" APP_ENV=testing DB_SOCKET=''
pid=
# shellcheck disable=SC2317 # EXIT trap
cleanup() {
  rc=$?
  trap - EXIT
  trap '' INT HUP TERM
  rm -f "$work/init.sql"
  if [[ -z $pid ]]; then
    rm -rf -- "$work/data" "$TMPDIR"
    exit "$rc"
  fi
  if kill -0 "$pid" 2>/dev/null && [[ $(readlink "/proc/$pid/exe") == "$(realpath "$base/sbin/mariadbd")" ]]; then
    kill -TERM "$pid" || rc=1
  fi
  wait "$pid" || rc=1
  if [[ ! -e "$work/pid" && ! -e "$work/socket" ]] && grep -q 'Shutdown complete$' "$work/server.log"; then
    rm -rf -- "$work/data" "$TMPDIR"
  else
    rc=1
  fi
  exit "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT HUP TERM
mkdir "$TMPDIR" "$work/data"
export PHASE8_ALLOW_DISPOSABLE_DB=1 PHASE8_TEST_DB_HOST=127.0.0.1 PHASE8_TEST_DB_USERNAME=test_runner
PHASE8_TEST_DB_PASSWORD=$(openssl rand -hex 32)
# Non-transactional fixtures require this exact disposable endpoint.
PHASE8_TEST_DB_PORT=3342
python3 - "$PHASE8_TEST_DB_PORT" <<'PYTHON'
import socket
import sys

with socket.socket() as sock:
    try:
        sock.bind(("127.0.0.1", int(sys.argv[1])))
    except OSError as exc:
        sys.exit(f"Disposable QA port {sys.argv[1]} unavailable: {exc}")
PYTHON
export PHASE8_TEST_DB_PASSWORD PHASE8_TEST_DB_PORT
"$base/bin/mariadb-install-db" --no-defaults --basedir="$base" --datadir="$work/data" \
  --auth-root-authentication-method=socket --skip-test-db >"$work/init.log"
cat >"$work/init.sql" <<SQL
CREATE USER 'test_runner'@'127.0.0.1' IDENTIFIED BY '$PHASE8_TEST_DB_PASSWORD';
GRANT CREATE, DROP, ALTER, INDEX, INSERT, SELECT, UPDATE, DELETE, TRIGGER ON \`accounting\_p8\_tmp\_%\`.* TO 'test_runner'@'127.0.0.1';
SQL
"$base/sbin/mariadbd" --no-defaults --basedir="$base" --datadir="$work/data" \
  --socket="$work/socket" --pid-file="$work/pid" --port="$PHASE8_TEST_DB_PORT" \
  --bind-address=127.0.0.1 --skip-name-resolve --skip-log-bin --tmpdir="$TMPDIR" \
  --init-file="$work/init.sql" --log-error="$work/server.log" &
pid=$!
for _ in {1..120}; do
  if grep -qs 'ready for connections' "$work/server.log"; then break; fi
  kill -0 "$pid"
  sleep .5
done
[[ $(cat "$work/pid") == "$pid" ]]
sql() {
  MYSQL_PWD="$PHASE8_TEST_DB_PASSWORD" "$base/bin/mariadb" --no-defaults --protocol=TCP \
    -h127.0.0.1 -P"$PHASE8_TEST_DB_PORT" -utest_runner -NB -e "$1"
}
identity=$(sql 'select @@datadir,@@port,current_user()')
[[ $identity == "$(printf '%s/\t%s\ttest_runner@127.0.0.1' "$work/data" "$PHASE8_TEST_DB_PORT")" ]]
rm "$work/init.sql"
rc=0
php -d variables_order=EGPCS tools/release/qualify --expected-commit="$head" \
  --batch-size=25 --batch-timeout=7200 --out-dir="$work/results" || rc=$?
remaining=$(sql "show databases like 'accounting%'")
[[ -z $remaining && $(git rev-parse HEAD) == "$head" && -z $(git status --porcelain) ]]
if ((rc)); then
  find "$work/results" -name '*.log' -print -exec tail -n 12 {} \;
  exit "$rc"
fi

# shellcheck disable=SC2016 # PHP reads argv.
php -r '
  $report = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
  if ($report["commit"] !== $argv[2] || $report["passed"] !== true
      || $report["coverage"]["full_inventory_completed"] !== true || $report["full_release_qualified"] !== true
      || $report["verdict"] !== "FULL_QUALIFICATION_PASSED") {
      fwrite(STDERR, "Incomplete or mismatched qualification report.\n");
      exit(1);
  }
  // Retain the verdict and counts in the job log without environment or filesystem details.
  unset($report["totals"]["failure_messages"]);
  $fields = ["commit", "passed", "full_release_qualified", "verdict", "coverage", "totals"];
  echo "Qualification receipt ", json_encode(array_intersect_key($report, array_flip($fields)), JSON_THROW_ON_ERROR), PHP_EOL;
' "$work/results/qualification-summary.json" "$head"
