# Verification

Every branch push runs Verify on standard hosted Linux. External pull requests targeting main run on GitHub only. No release secrets, signing, deployment or build uploads.

For trusted work only, run `python3 tools/verify.py "$(git rev-parse HEAD)"` in a clean prepared QA checkout after pushing. It checks the exact push run via GitHub CLI. It waits automatically for up to six hours. Exit 75 means still pending. A recognized pre-start billing or hosted allocation refusal runs the same test script locally. Missing evidence, cancellations and test failures remain failures. Never automate checkout of external contributions on a personal machine.

Use the versions and locked dependencies listed in the workflow. Use an isolated Python environment and a fresh checkout without application or signing secrets. The local result does not change GitHub status or authorize a release.

Web requires Linux with MariaDB client and server tools. Set MARIADB_BASE to a nonstandard installation prefix containing bin and sbin if needed. Each run requires 127.0.0.1:3342 free for its own disposable MariaDB. If occupied, leave the existing service untouched and use an isolated worker. Its directory is printed at startup. Keep the results and remove obsolete logs after review.
