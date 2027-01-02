# Isolated Android and Account pairing

The [sanitized results](proof.json) record all inputs, disposable commits, checks and output hashes. Android 3607dc93 and 1951cb1e with the reviewed caption patch produced d7954d93. Account 2e0d716d and f535b35a with the reviewed vendor statement adjustment produced d74af9b1. The four published refs, both disposable trees, full shared Assistant contract tree and harness passed preflight. The source guards passed again before releasing the lock.

One loopback run passed three JUnit suites, one workflow test each, without skips. The ordinary sale, Assistant and product reselection used a disposable schema. The Assistant checked 51 approvals, nine movements, two posted returns, stock correction journal, three payroll reversals, resumed audio sale, recovered documents and original receipt. Twelve balance reads preserved protected data. Retired cash confirmation returned HTTP 409. Six reconciliations passed.

SKU and barcode conflicts were each tested against fresh and saved drafts. Three refusals per fresh case and four per saved case left the existing review intact. Exact retries recovered the same revision after lost acknowledgement. Ordered product identities, units, prices and quantities matched. Only the two intended saved drafts persisted. No unintended posting occurred. All six reconciliations passed in each case.

Account confirmed the same database process from initial inventory to shutdown, unchanged nine-schema inventory, exit zero and removal of listener, socket and PID file. The Android wrapper returned zero and released the worker after shutdown. A background KSP exception occurred during precompilation. Gradle exited successfully, all three test classes existed and all three executed successfully.

## Reproduce the Account source

With both input commits and their shared history available locally, run `bash docs/qa/assistant-pair-d74af9b1/reproduce.sh` using Git 2.38+ and GNU sha256sum. This checks the two files in [SHA256SUMS](SHA256SUMS), combines the committed trees in a temporary index, applies [the vendor adjustment](vendor.patch), and checks the resulting Account and shared contract tree IDs. It does not move any branch or execute application code.

The two input lists in [proof.json](proof.json) are ordered Assistant first, redesign second. The disposable commit IDs identify the original checkouts. Tree IDs identify reproducible file contents independently of commit metadata. The Android patch and harness hashes identify the companion Android inputs. The checksums object identifies the original private reports and source manifest. Those files are omitted because they may contain local paths or fixture details. The summary is a record of one synthetic run. Rebuilding the tree does not rerun the tests.

This result covers the repository workflows only. It does not establish installed UI behavior, device accessibility, upgrade or rollback safety, hosted CI for the combined source, or any later revision. No live provider or deployment was involved.
The stored patch omits one whitespace-only context marker. The script restores it in memory to verify the original account_patch digest.
