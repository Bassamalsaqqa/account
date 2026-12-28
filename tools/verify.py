"""Check the current trusted local commit. Never fetch or run code from a PR."""
import json
import subprocess
import sys
import time

REPO = "Bassamalsaqqa/account"
CHECK = "tools/verify-web.sh"


def output(*args):
    return subprocess.check_output(args, text=True).strip()


def api(path):
    return json.loads(output("gh", "api", "repos/" + REPO + "/" + path))


def decision(run, messages):
    if run["status"] != "completed":
        return "pending"
    if run["conclusion"] == "success":
        return "passed"
    # A refused rerun can conceal a real failure on a previous attempt.
    if run.get("run_attempt") != 1:
        return "failed"
    if run["conclusion"] in {"failure", "startup_failure"} and any(
        phrase in message.lower()
        for message in messages
        for phrase in ("job was not started because recent account payments have failed",
                       "job was not started because your account has exceeded",
                       "job was not acquired by a hosted runner",
                       "job was not acquired by runner of type hosted")
    ):
        return "local"
    return "failed"


def main():
    sha = output("git", "rev-parse", "HEAD")
    if sys.argv[1:] != [sha] or output("git", "status", "--porcelain"):
        sys.exit("Pass the reviewed local HEAD SHA from a clean checkout.")
    branch = output("git", "symbolic-ref", "--short", "HEAD")
    # A branch push may take a few seconds to appear in Actions.
    for attempt in range(7):
        runs = api(f"actions/runs?event=push&head_sha={sha}&per_page=100")
        matches = [r for r in runs["workflow_runs"] if r["head_sha"] == sha and r["head_branch"] == branch
                   and r["event"] == "push" and r["path"] == ".github/workflows/verify.yml"
                   and r["repository"]["full_name"] == REPO]
        if matches:
            break
        if attempt < 6:
            time.sleep(10)
    else:
        sys.exit("No Verify push run for this commit. Check Actions permissions and branch.")
    run = max(matches, key=lambda r: r["id"])
    print(run["html_url"], flush=True)
    deadline = time.monotonic() + 6 * 3600
    while run["status"] != "completed":
        if time.monotonic() >= deadline:
            return 75
        time.sleep(60)
        run = api(f"actions/runs/{run['id']}")
        if run["head_sha"] != sha or run["head_branch"] != branch or run["event"] != "push":
            sys.exit("Unexpected workflow identity.")
    messages = []
    if run.get("run_attempt") == 1 and run["conclusion"] in {"failure", "startup_failure"}:
        jobs = api(f"actions/runs/{run['id']}/attempts/{run['run_attempt']}/jobs")["jobs"]
        # Do not trust annotations emitted by test code or retry a started job.
        if len(jobs) == 1 and not jobs[0]["steps"]:
            check_id = int(jobs[0]["check_run_url"].split("/")[-1])
            messages = [a["message"] for a in api(f"check-runs/{check_id}/annotations")]
    result = decision(run, messages)
    if result == "local":
        if (output("git", "rev-parse", "HEAD") != sha
                or output("git", "symbolic-ref", "--short", "HEAD") != branch
                or output("git", "status", "--porcelain")):
            sys.exit("Checkout changed.")
        print("Hosted job refused before startup. Running local checks.", flush=True)
        return subprocess.call(["bash", CHECK])
    print(result)
    return {"passed": 0, "pending": 75, "failed": 1}[result]


if __name__ == "__main__":
    sys.exit(main())
