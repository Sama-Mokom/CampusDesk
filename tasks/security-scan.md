# Implementation Plan: Container and Dependency Vulnerability Scanning

Source design: [Docs/SECURITY.md](../Docs/SECURITY.md#container-and-dependency-vulnerability-scanning)
(committed as the design of record in `d788821` and `fb3e544`).

This file holds the plan, the task list and the verification record together.
The pickup-receipts work needed two documents because it spanned schema, API,
UI and email; this change is one reporting workflow plus the helper it calls, so
splitting the criteria from the record would only add indirection.

## Overview

Base images are pinned by digest, and the only Trivy run today happens when a
pull request or a `development` push builds an image. An OS package fixed
upstream can therefore sit frozen inside a pin until an unrelated pull request
happens to run the gate — which is exactly how the six HIGH `libxml2` advisories
were found.

The change adds a second, independent surface: a daily scheduled scan that asks
*what changed upstream since we last built?* and records the answer where a
human will see it. It scans the deployed digests, the upstream base tags and
both lockfiles, and it files one deduplicated GitHub issue per package per
subject. It never blocks a release and never fails a run because of a finding.

## What was already in place

| Piece | Where | State |
|---|---|---|
| Release gate on published digests (table + SARIF artifacts) | `ci.yml` `scan-release` | Untouched |
| Release manifest recording `scan.status` | `ci.yml` `release-manifest` | Untouched |
| Deployed-release record | `/campusdesk/staging/last-deployed-sha` | Read by tier 1 |
| Digest-pinned `FROM` lines | both Dockerfiles | Read by the plan job |
| Dependabot docker + Composer bumps | `.github/dependabot.yml` | The remediation path, not the detection path |

## Decisions

| # | Decision | Why |
|---|---|---|
| D1 | A separate workflow, not a scheduled trigger inside `ci.yml` | The gate blocks; the schedule reports. A red scheduled run would either block nothing or train people to ignore it, and the pressure would land on weakening the gate |
| D2 | GitHub Issues is the only alert channel | No secret, no external service, and a permanent searchable record that survives a re-run |
| D3 | One issue per **(package, subject)** with a stable title | `[security] libxml2 in campusdesk/frontend` is searchable and specific; one issue per image would bury the package list |
| D4 | A fingerprint in a hidden body marker drives dedupe | Comment only when the advisory set, installed version, fixed versions or severity changes; re-rendering is not news |
| D5 | Auto-close when a package disappears from a subject's scan | The open-issue list stays equal to the current finding set instead of growing into a log |
| D6 | Tier 1 reads the deployment record and **fails** without it | Images are tagged by commit SHA, so "newest in ECR" is only approximately what is running. Guessing would defeat the point of scanning the artifact that runs |
| D7 | The base matrix is derived from the `FROM` lines at run time | A hardcoded matrix drifts the first time someone adds a base. A conflicting pin for one tag fails the plan job instead of scanning it once |
| D8 | The helper is Python, not inline bash | The reconciliation rules are the part that produces either noise or silence. They need a stable fingerprint, a diff and a state marker, all of which are testable off-runner |
| D9 | `exit-code: '0'` everywhere; unparsable reports fail the run | A half-finished scan must never look clean, and a finding must never look like an infrastructure failure |

## Tasks

Status at 29 November 2026 — all acceptance criteria below are met except where
the row says otherwise.

| Task | State |
|---|---|
| T1 — scan helper: matrix, drift, resolve, report | ✅ Done |
| T2 — unit suite for the helper | ✅ Done (46 tests) |
| T3 — `security-scan.yml` with the three tiers | ✅ Done |
| T4 — issue lifecycle: create, dedupe, comment, close | ✅ Done |
| T5 — documentation (SECURITY, ADR, CI-CD, TESTING) | ✅ Done |
| T6 — local verification of the helper and the workflow blocks | ✅ Done |
| T7 — first dispatch on `development` | ⬜ Waits for the merge |

### T1 — Scan helper

**Description:** `.github/scripts/security_scan/scan.py` with four subcommands:
`matrix` (Dockerfile `FROM` → scan matrix), `drift` (pinned vs upstream digest),
`resolve` (release manifest → two ECR digest references), and `report` (Trivy
JSON + open issues → issue actions, summary and exit status).

**Acceptance criteria:**
- [x] `matrix` skips build-stage aliases and `scratch`, rejects malformed digests, deduplicates across Dockerfiles, and fails on conflicting pins for one tag
- [x] `resolve` rejects a short SHA, a missing role, a malformed repository and an unpinned digest
- [x] `drift` reports `current`, `stale`, `unknown` or `unpinned`, and writes `drift`/`pinned_digest`/`upstream_digest` to `GITHUB_OUTPUT`
- [x] `report` groups findings by package, renders the body and the change comment, and closes only issues whose title belongs to the scanned subject
- [x] A report without a `Results` key exits non-zero and closes nothing
- [x] `--report-issues/--no-report-issues` and `--dry-run` never mutate the issue list when reporting is disabled

**Verification:** `python -m unittest discover -s .github/scripts/security_scan/tests -v`.

**Files:** `.github/scripts/security_scan/scan.py`

### T2 — Unit suite

**Description:** `unittest` coverage of every branch that can produce a wrong
issue: parsing, resolution, drift, fingerprints, rendering, reconciliation and
the `gh` argument paths.

**Acceptance criteria:**
- [x] 46 tests, no network, Docker, AWS or `gh` required
- [x] The stub `gh` process proves `issue create --body-file` and `issue close --comment` are well-formed
- [x] Second run with the same findings performs no comment, edit or create
- [x] A clean scan closes only the packages of that subject
- [x] `report_issues=false` performs no mutation but still reports
- [x] The suite runs on every pull request as the `security-scan-helper` job in `ci.yml`

**Verification:** the suite exits 0; a deliberate fingerprint change produces the
update test failure.

**Files:** `.github/scripts/security_scan/tests/test_scan.py`, `.github/workflows/ci.yml`

### T3 — The workflow

**Description:** `.github/workflows/security-scan.yml`: `plan` (options + derived
base matrix), `base-images` (matrix over the tags), `resolve-release` (SSM →
manifest → digests), `published-images` (matrix over the deployed digests),
`lockfiles` (npm and Composer).

**Acceptance criteria:**
- [x] Daily `17 3 * * *` UTC plus `workflow_dispatch`, with `report_issues` and `include_unfixed` inputs
- [x] `concurrency: security-scan`, `cancel-in-progress: false`
- [x] Least-privilege permissions per job (`issues: write` and `id-token: write` only where needed)
- [x] `severity: CRITICAL,HIGH`, `ignore-unfixed` derived from `include_unfixed`, `vuln-type` and `scanners` matching the release gate
- [x] `exit-code: '0'`; a missing deployment record or an unparsable report fails the job
- [x] Every job writes a findings table to the run summary and keeps its Trivy JSON as an artifact
- [x] Build-stage images are scanned, and their findings are reported in the run summary only — never as issues
- [x] No AWS account identifier appears in an issue body

**Verification:** YAML structure + `bash -n` on every `run:` block (T6).

**Files:** `.github/workflows/security-scan.yml`

### T4 — Issue lifecycle

**Description:** The rules from the design, implemented in `reconcile()`: one
issue per subject with a package table, stable title, label, hidden state
marker, comment on finding changes, silent body refresh on context changes,
close on clean.

**Acceptance criteria:**
- [x] Issues carry the `security-scan` label, created with `gh label create --force`
- [x] One issue per subject (`container findings in …` / `dependency findings in …`), with every package in one table
- [x] Same fingerprint and context → no API call beyond `issue list`; a context-only change rewrites the body without a comment
- [x] Changed fingerprint → one delta comment plus a refreshed body
- [x] Subject clean in a later scan → one comment and a close
- [x] A per-package issue from the earlier model is retired with a note pointing at the subject issue
- [x] Build-stage subjects never file an issue, and any issue they had is retired
- [x] An issue for another subject is never touched, even when titles share a suffix
- [x] A body without a state marker (hand-edited, or filed by an older version) is rewritten rather than mis-diffed

**Verification:** `ReconciliationTests` and `ReportCommandTests`.

### T5 — Documentation

**Acceptance criteria:**
- [x] `SECURITY.md`: status, jobs, cadence, alerting rules, remediation, exposure notes, operations, deliberate exclusions, testing
- [x] `DECISIONS.md`: ADR-18 recording the separate-workflow decision and its consequences
- [x] `CI-CD.md`: the scheduled scan next to the release gate, plus a status checkbox
- [x] `TESTING.md`: the new suite, its table, and how to run it
- [x] `KNOWN ISSUES` item 11 cross-references the issues the scan will file
- [x] No document claims a finding is fixed

### T6 — Local verification

**Acceptance criteria:**
- [x] `matrix` produces exactly the four `FROM` images from both Dockerfiles
- [x] 46 unit tests pass under both Python 3.12 and 3.14
- [x] All eight `run:` blocks pass `bash -n`
- [x] No tabs, trailing whitespace or duplicated top-level keys in the workflow

### T7 — First run on `development`

**Acceptance criteria:**
- [x] `workflow_dispatch` with `report_issues=false` completes the non-tier-1 jobs and writes no issues
- [x] A dispatch with reporting enabled files the expected issues (11 across tiers 2 and 3)
- [x] A placeholder issue is closed automatically when the next scan is clean (issue #72)
- [x] The `security-scan` label exists
- [x] The OIDC role can read `/campusdesk/staging/last-deployed-sha` and its manifest (policy updated after the first `AccessDenied`)
- [x] `published-images` resolves the deployed release and builds its two rows
- [x] Scanning a deployed release whose findings are fixed closes the deployed-image issue automatically (issue #74, release `6de2f36`)
- [x] A lockfile update closes the tier 3 issues on the next scan (six npm findings, #61–#68)
- [x] A clean dispatch leaves the remaining packages `unchanged:` with no new comments
- [x] A scheduled run appears in the run list (30 November, delayed by about ten hours)

## Verification record

Local, 29 November 2026:

- `python -m unittest discover -s .github/scripts/security_scan/tests` → 46 tests, OK under Python 3.12 (the runner's version) and 3.14 (the local one).
- `python .github/scripts/security_scan/scan.py matrix --dockerfile campusdesk/Dockerfile --dockerfile Frontend/Dockerfile` → `composer:2`, `php:8.3-apache`, `node:26-alpine`, `nginx:alpine`, each with its pinned digest and source Dockerfile.
- Every `run:` block in the workflow passed `bash -n`; the file has no tabs, trailing whitespace or duplicated top-level keys.
- `ci.yml` gained the `security-scan-helper` job, so the suite is a pull-request gate rather than a local convention.

On `development`, 30 November 2026 — the parts of the design that only a live
run could exercise:

- Tiers 2 and 3 scanned and filed 11 issues (#61–#71) with the intended titles,
  bodies, drift values and exposure notes; no AWS account id appeared in any of
  them.
- A dispatch with `report_issues=false` filed nothing, so the flag gates writes.
- Issue #72, a deliberate placeholder, was closed by the workflow 90 seconds
  into the next run: the auto-close rule works end to end.

Defects surfaced during verification and were fixed:

1. **Tier 1 could not read the deployment record.** The release-scan role had
   `ssm:PutParameter` on the release parameters but no `ssm:GetParameter`;
   AWS returned `AccessDeniedException` for
   `parameter/campusdesk/staging/last-deployed-sha`. The role now has a
   statement scoped to exactly that parameter and `releases/*`.
2. **The tier-1 matrix arrived empty.** `resolve-release` emitted the full
   image reference, whose registry host contains the AWS account id. GitHub
   registers that id as a masked value and drops any job output containing one
   (`Skip output 'targets' since it may contain secret.`), leaving
   `fromJSON('')` to fail. The resolver now emits repository and digest only,
   the matrix job assembles the pull reference from repository variables, and a
   regression test asserts the output contains no registry host.
3. **A context-only change left the body stale.** The finding fingerprint
   deliberately ignores the pinned digest, the upstream digest and the drift,
   so after the php and composer pins were bumped their issues still claimed
   `Base drift: stale` with the old pins. The state marker now carries a
   context hash too: when the findings are unchanged but the context moved, the
   body is rewritten without a comment, so the pin and drift lines stay true.

Not verifiable locally, and therefore deferred to T7: a live Trivy database and
image pull, ECR authentication, the SSM reads, and actual issue creation. The
first dispatch with `report_issues=false` exists to exercise all of that without
writing to the issue list.

On the evening of 30 November 2026 the loop closed. Release `6de2f36` was
deployed with the libxml2 pin and the bumped php and composer digests, and the
deployment summary recorded `Release scan: passed` and `Host scan status:
passed`, so the release gate stopped blocking.

- Run 46491246702 resolved that release's digests and scanned them: all ten
  jobs succeeded, and issue #74 (`[security] libxml2 in campusdesk/frontend`)
  closed itself with the clean-scan comment. The tier 1 path works against the
  artifact that is actually running.
- The same run closed the six npm findings (#61, #62, #64, #66, #67, #68) that
  the lockfile update had fixed, and left five issues open: three upstream base
  tags (`libxml2` in `nginx:alpine` and `composer:2`, `libzstd1` in
  `php:8.3-apache`) and the two build-stage `node:26-alpine` packages.
- The first scheduled run appeared at 13:42 UTC for the 03:17 UTC slot, about
  ten hours late. The schedule is registered; GitHub's delay explains the wait,
  not the workflow.

## Outstanding and follow-ups

1. **IAM check — done.** The release-scan role can now `ssm:GetParameter` on `/campusdesk/staging/last-deployed-sha` and `/campusdesk/releases/*`, scoped to exactly those resources.
2. **npm Dependabot — done.** `.github/dependabot.yml` tracks the npm, Composer and docker ecosystems, with the policy recorded in `SECURITY.md`.
3. **SARIF.** Uploading the same findings to the Security tab is the documented next consumer, after the issues are trustworthy and if code scanning is enabled on the repository.
4. **The schedule is late, not absent.** The 30 November 03:17 UTC slot ran at 13:42 UTC. Expect variance from GitHub's scheduler; a completely absent run over two days would still be worth investigating.

## Remediation of the first scan (30 November 2026)

The first clean run produced twelve issues, and three changes address the
container half of them:

| Change | Addresses | State |
|---|---|---|
| `libxml2=2.13.9-r5` pinned in the frontend runtime stage | `campusdesk/frontend` (deployed digest), the release gate | Shipped in `6de2f36`; the deployed-image issue closed |
| `php:8.3-apache` and `composer:2` digests bumped to upstream | the two `Base drift: stale` rows | Shipped; the upstream tags still carry the packages until they rebuild |
| npm added to Dependabot | the six `Frontend/package-lock.json` findings | All six closed after the lockfile update |

The base-image issues remain open by design: they track the upstream tag, not
our pin, and close when nginx, composer and the php image republish against
fixed packages.

## Revision: issue noise and pre-merge scanning (3 December 2026)

An Alpine advisory batch on 1–2 December (`busybox` CVE-2026-140044 and two
OpenSSL CVEs, all fixed) exposed two weaknesses in the first design. The
scheduled scan filed 24 issues — three CVEs across five packages in four
Alpine-based images — and the release gate failed on the published frontend
image, because `nginx:alpine` was still on its 25 November digest eight days
after Alpine shipped the fixes. The backend image was clean.

Four changes followed:

1. **Pin the fixes when upstream lags.** `Frontend/Dockerfile` now pins
   `busybox`, `busybox-binsh` and `ssl_client` at `1.37.0-r32` and
   `libcrypto3`/`libssl3` at `3.5.10-r0`, alongside the existing `libxml2`
   pin. The release gate passes again, and the `campusdesk/frontend` subject
   closes on the next scan after a release carries the pins.
2. **Build stages are summary-only.** `scan.py` derives build-stage vs runtime
   from the Dockerfile stage order (the last external `FROM` is the runtime).
   `node:26-alpine` and `composer:2` are still scanned, but their findings are
   reported in the run summary only and any issue they had is retired with a
   note. Retention of a finding there is not lost: the summary shows it every
   run.
3. **One issue per subject.** The reporter now files
   `[security] container findings in …` or `[security] dependency findings
   in …` with every package in one table and one advisory-detail table. The
   state marker is v2 and carries a subject-wide fingerprint; per-package
   issues from the first model are retired with a note. An Alpine wave is now
   two or three issues instead of twenty.
4. **Scan the PR build.** `validate-images` passes `scan: true` to the
   reusable build workflow, so the images a pull request builds are scanned
   with the same Trivy flags before merge. The failure that blocked the
   release now surfaces on the pull request that introduces it.

The scheduled run also raises a `::warning::` annotation for every stale base,
so drift is visible without opening the summary, and `SECURITY.md` records the
base-refresh cadence: take the Dependabot digest bump when it appears, pin the
packages when the tag has not moved.

Verification: 46 helper tests pass under Python 3.12 and 3.14, every `run:`
block passes `bash -n`, and the workflow files carry no tabs or trailing
whitespace. The first run after this revision is expected to retire the
per-package issues, create three subject issues, and leave the two build-stage
subjects in the summary alone.
