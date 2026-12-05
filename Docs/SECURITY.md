# CampusDesk — Security Documentation

**Last reviewed:** 4 December 2026

## Authentication Mechanism

**Laravel 13.44.1 with Sanctum 4.x, Bearer token mode** (not cookie/session mode); PHP `^8.2` with the runtime and `platform.php` pinned to 8.3.

- Tokens issued via `$user->createToken('auth_token')->plainTextToken` on login/register
- Tokens stored hashed in `personal_access_tokens` table
- Plain text token is only ever visible once, in the login/register HTTP response
- Frontend stores the plain token in `localStorage`
- Every subsequent request attaches `Authorization: Bearer {token}` via an Axios request interceptor in `api.ts`
- `auth:sanctum` middleware validates the token on every protected route
- Real-time WebSocket broadcasting route (`POST /api/broadcasting/auth`) is also protected by `auth:sanctum`

**Explicitly NOT used:** `EnsureFrontendRequestsAreStateful` (Sanctum's cookie-based SPA middleware) — this was tried, caused a redirect-based CORS failure, and was removed. See KNOWN_ISSUES.md.

## Password Handling

- Passwords hashed via `Hash::make()` (bcrypt, Laravel default) on registration
- Login validated via Breeze-provided `LoginRequest::authenticate()` flow
- Password reset backend routes exist (from Breeze scaffolding) but no frontend UI was built for them
- Administrator-driven password changes and successful self-service resets revoke all Sanctum tokens and rotate the remember token. Administrator-driven changes also delete pending password-reset tokens and append a `user.password_rotated` administrative action without storing password material.

## Account Disablement and Credential Revocation

- `users.disabled_at` is the authoritative account-state field; `null` means enabled.
- Login adds `disabled_at = null` to the credential lookup while retaining Laravel's generic authentication-failure response.
- Every authenticated API route except `POST /api/logout` and the broadcasting-auth endpoint runs `active_account` immediately after `auth:sanctum`. A disabled account that still presents an otherwise valid token receives HTTP 401 with code `ACCOUNT_DISABLED`. Disablement deletes that account's tokens, so the residual case is a token issued after `disabled_at` was set out-of-band; the broadcasting-auth route does not run `active_account`.
- Super Admins use explicit `PATCH /api/admin/users/{user}/disable` and `/enable` transitions. Disablement is transactional: it locks the user, blocks self-disable, protects the last enabled Super Admin, rotates the remember token, removes Sanctum and reset tokens, and writes an audit event.
- Enablement is idempotent and does not recreate credentials. The user must authenticate again.
- Super Admin demotion and deletion count only enabled Super Admins when enforcing the last-administrator invariant.
- `administrative_actions` is append-only at the model/API layer and is separate from request workflow history. Its Super Admin-only read endpoint is `GET /api/admin/administrative-actions`; no update or delete routes exist.
- Audit payloads are limited to safe state such as account status, role, reason, and operation source. Passwords, password hashes, bearer tokens, and reset tokens are prohibited.

## Role-Based Authorization

Three layers, in order of enforcement:

1. **Route middleware** (`student`, `staff`, `dept_admin`, `super_admin`) — coarse role gating at the routing layer
2. **Form Request `authorize()`** — per-endpoint role checks. Most call `$this->user()->role` directly rather than `Gate::allows()`, to avoid guard-resolution surprises in the stateless API; `UpdateStageStatusRequest` still uses `Gate::allows('is_staff')` and behaves correctly in the stage lifecycle.
3. **Controller-level ownership/business-rule checks** — e.g., `RequestController::show()` checks `$request->student_id === Auth::id() || Auth::user()->role === 'staff'`; `RequestStageController::claim()` checks department membership and predecessor-stage approval

The department-admin gate and middleware both use `is-dept-admin`. The protected department-admin routes are active.

## Real-Time Push Notification & WebSocket Security

- **Private Channels Only:** WebSockets communicate exclusively over authenticated private channels:
  - `private-users.{id}`: Strictly limited to the authenticated user matching `{id}`.
  - `private-departments.{id}`: Strictly limited to staff members assigned to that department, or Super Admins.
- **Zero PII on Wire:** Broadcast envelopes strictly avoid transmitting student names, matricules, sensitive staff notes, or attachment details over WebSockets. Payloads contain only event IDs, aggregate sequence numbers, timestamps, target IDs, and request status enums.
- **Invalidation-and-Refetch Pattern:** The client treats incoming WebSocket messages as cache-invalidation triggers, refetching authoritative, fully authorized domain data over standard Sanctum-authenticated REST endpoints.
- **Sanitized Audit & Error Logging:** The `request_events` outbox logs delivery attempts and failure reasons using `RequestEventDelivery::summarizeError()`, truncating error strings to 500 characters and eliminating sensitive memory or credential traces.

## File Upload Security

- Validated file types: `pdf`, `docx`, `jpg`, `png` (via `mimes:` validation rule in `StoreRequestRequest`)
- Max file size: 5MB per file (`max:5120`)
- Files stored on Laravel's explicit `local` disk under `storage/app/private/attachments/`, outside the public webroot
- The staging `attachments-init` one-shot service creates the mounted directory as `www-data:www-data` mode `0750`, verifies those permissions, and must succeed before backend or worker startup
- A failed or empty storage result raises an error before an attachment record can be committed; a failed multi-file request also deletes files written earlier in that transaction
- Files served exclusively through `AttachmentController::show()`, which checks:
  - Requester is authenticated (Bearer token via `auth:sanctum`)
  - Requester is the owning student, a Super Admin, a handler assigned to any stage of the request, or staff belonging to a department in the request route
  - File exists on the explicit local disk (`Storage::disk('local')->exists(...)`)
- No direct public URL ever exposes an attachment
- `AttachmentStorageTest` covers authorized and denied roles, missing physical files, failed-write rollback, and cleanup after a partial multi-file write

## Pickup, Receipt, and Collection Access

- A student can download only the receipt for their own request: `GET /api/requests/{request}/receipt` and `/receipt.pdf` allow the owning student or a Super Admin acting in support. The PDF format is restricted to the configured `a5`, `a4`, or `a6` values; any other value is rejected with HTTP 422 (`ReceiptController`, `config/receipts.php`).
- Receipt codes are six-character Crockford base32 values with the ambiguous `I`, `L`, `O`, and `U` removed. Only the code is stored; the printed `{prefix}-{year}-{code}` label is derived, so the year and printed date cannot disagree.
- Counter lookup (`GET /api/pickup/receipts/{code}`) is staff-only and returns the receipt only when the authenticated staff member belongs to the request's `pickup_department_id`; a receipt from another office returns 404 rather than revealing that it exists.
- Handover (`POST /api/pickup/handovers`) runs in a transaction and locks the request row. It requires a matching receipt code, the collection office's staff membership, `status = ready`, and no existing pickup record. The same lock and one-record rule apply to the override path.
- Override (`POST /api/pickup/handovers/override`) is deliberately narrower: the collection office's department admin (primary department only) or a Super Admin, with a 10–500 character reason. It records `is_override` and `override_reason` on `pickup_records`, a parent `status_history` entry, and a student notification; it does not create an `administrative_actions` row.
- Re-pointing a request's collection office (`PATCH /api/admin/requests/{request}/pickup-office`) is Super Admin-only, requires a reason, refuses a collected request with HTTP 409, and writes an `administrative_actions` record before notifying the student.
- The awaiting list (`GET /api/pickup/awaiting`) is read-only and scoped to the staff member's departments. It exists so the counter can see what is in the drawer without becoming a way to release a document without a receipt.

## API Security Measures

### Rate Limiting

| Route group | Limit | Reasoning |
|---|---|---|
| `POST /api/register` | 5/minute (`throttle:5,1`) | Prevents account creation abuse |
| `POST /api/login` | 5/minute (`throttle:5,1`, plus the per-email/IP limiter in `LoginRequest`) | Prevents credential-stuffing/brute-force |
| `POST /api/requests` | 30/minute (`throttle:30,1`) | Multiple DB writes and possible attachments per call |
| `PATCH /api/requests/{docRequest}/tier`, `POST /api/requests/{docRequest}/payments`, `POST /api/requests/{docRequest}/payments/{payment}/verify` | 30/minute | Payment-session writes and provider calls |
| `GET /api/requests`, `GET /api/requests/{id}`, receipts, notifications | 60/minute (`throttle:60,1`) | Read-only, lower risk |
| Staff routes (`/stages`, `/stages/my-cases`, `/claim`, `/resolve`) | 60/minute | Standard limit |
| `GET /api/pickup/receipts/{code}` | 30/minute | Code lookup at the counter; signature-free but office-scoped |
| Pickup handover, override, and awaiting list | 60/minute | Counter operations, protected by the row lock and office scope |
| Super Admin routes (`/api/admin/*`) | 60/minute | Protected management and oversight |
| `POST /api/webhooks/payments/{provider}` | 120/minute | Provider callbacks; the signature check is the authorization control |
| Email verification routes | 6/minute | Breeze default |
| `GET /api/attachments/{id}` | No explicit route limit | ⚠️ See gaps below |

### Input Validation

Mutating endpoints validate through Form Request classes (`StoreRequestRequest`, `UpdateStageStatusRequest`, and the pickup requests) or inline `$request->validate()` (registration, payments, admin, notifications). Validation includes:
- `exists:` rules for all foreign key references
- `mimes:` and `max:` rules for file uploads
- `in:` rules for enum fields (`status`, `level`)
- `required_if:` for conditional requirements (`staff_note` required when rejecting)

### CORS

Configured in `config/cors.php`:
```php
'allowed_origins' => [env('FRONTEND_URL', 'http://localhost:5173')],
'supports_credentials' => true,
'paths' => ['*'],
'allowed_methods' => ['*'],
'allowed_headers' => ['*'],
```

`HandleCors` middleware explicitly prepended in `bootstrap/app.php` to guarantee it runs before any other middleware.

## Payment Security

- Provider credentials and webhook secrets are read only from environment configuration (`config/payments.php`); none are committed. The default driver is `fake`, which is the local and staging default until live provider credentials are provisioned.
- The only public payment route is `POST /api/webhooks/payments/{provider}` (120/minute). `PaymentWebhookController` verifies the provider-specific signature before it looks up or writes a payment.
  - **Fapshi** compares the `x-wh-secret` header against `FAPSHI_WEBHOOK_SECRET` with `hash_equals`.
  - **Notch Pay** verifies `X-Notch-Signature` as an HMAC-SHA256 of the raw request body under `NOTCH_WEBHOOK_SECRET`, also with `hash_equals`.
- **Fail-open warning:** both gateways return `true` from `verifyWebhookSignature()` when their webhook secret is empty. The `fake` driver also returns `true` unconditionally. That keeps local and test runs working, but an unset secret is not verification, and `fake` is not an authorization control. A deployment must set the provider secret before switching `PAYMENT_PROVIDER` away from `fake`, and `fake` must never serve as the public provider.
- The webhook body is not trusted for status. The handler extracts only the reference, then `PaymentService::syncStatus()` re-queries the provider's authoritative status. `syncStatus()` locks the payment and request rows with `lockForUpdate()`, returns immediately for terminal payments, and releases an `awaiting_payment` request only on a successful provider result.
- `payments.external_id` is unique, and `(provider, provider_transaction_id)` is unique. Student-initiated payment, verification, and tier-switch routes require the authenticated student to own the request; a tier must belong to the request's document type and can change only while `awaiting_payment`.
- The `payments` log records Fapshi request payloads and gateway response payloads (daily, `storage/logs/payments.log`, 30 days). Fapshi logs truncate the payer phone, but payloads still contain the student email and provider response data, so these logs are treated as sensitive operational data.

## Data Integrity / Concurrency Security

The **multi-claim concurrency bug** (see KNOWN_ISSUES.md) was a data-integrity/business-logic issue — it allowed two staff members to simultaneously act on sequentially-dependent stages. The fix uses:
- SQL-level predecessor-approval filtering in the queue query (`whereExists` correlated subquery)
- `DB::transaction()` + `->lockForUpdate()` in the claim endpoint to close the TOCTOU window

PHPUnit regression tests in `SequentialRoutingPreservationTest` lock this behaviour in.

## Known Security Weaknesses / Gaps

1. **Logout revocation** — `AuthenticatedSessionController::destroy()` deletes the current Sanctum token. Previously documented session-method failures have been resolved.

2. **No token expiration configured** — `sanctum.expiration` is `null` (tokens never expire automatically). No token refresh mechanism exists. A leaked or stolen token remains valid until manually revoked.

3. **No rate limiting on `GET /api/attachments/{id}`** — sequential IDs can still be probed, although scoped ownership, assignment, department-route, and Super Admin checks deny unrelated users and staff.

4. **Admin authorization** — `/api/admin` requires Sanctum, the Super Admin gate, and throttling. Department-admin endpoints are limited to the primary department.

5. **No CSRF protection needed/considered** — since the app uses Bearer tokens exclusively (stateless), CSRF is not applicable to API routes. This is correct for the chosen auth strategy.

6. **Separate audit domains** — `/api/admin/audit-log` remains the Super Admin-only request/stage workflow history. Account disablement, enablement, administrative password rotation, and staging remediation use the separate append-only `/api/admin/administrative-actions` resource.

7. **Email content includes request details** — `RequestStatusUpdated` mailable includes request type and status. Standard for this kind of system; no additional sensitivity controls have been discussed.

8. **`.env` is gitignored** — confirmed via `campusdesk/.gitignore`. No secrets are committed to the repository.

9. **`personal_access_tokens` table is manually migrated** — Sanctum tokens are stored in `personal_access_tokens` via migration `2026_04_12_232151_create_personal_access_tokens_table`. This is redundant with Sanctum's own migration. Verify this does not cause conflicts (no issues observed in practice).

10. **Staging remains private and single-hosted** — access is through a loopback port forward (Session Manager, with source-restricted SSH retained as the rollback path) and deployments have planned downtime. Encrypted, versioned off-host recovery, download verification, freshness monitoring, and isolated database/attachment/backend-image restores have been proven; automatic failover and destructive live restoration have not. The account-security release and credential remediation were successfully applied on 9 October 2026. DNS and HTTPS remain required before public exposure.

11. **Frontend runtime image carries HIGH findings in base OS packages** — the digest-pinned `nginx:alpine` base predates the Alpine revisions that fix six `libxml2` advisories (`2.13.9-r4/r5`), `busybox`/`busybox-binsh`/`ssl_client` (`CVE-2026-140044`), and `libcrypto3`/`libssl3` (`CVE-2026-107494`, `CVE-2026-124709`). The packages arrive through nginx and are not reachable from this application, which serves static assets and proxies `/api` and never parses untrusted XML. `Frontend/Dockerfile` pins the fixed revisions in the runtime stage; the pins fail loudly if Alpine prunes a revision. Release `6de2f36` carried the libxml2 pin, the release gate passed, and the scan closed the `campusdesk/frontend` issue once that release became the deployed digest. `[security] container findings in base image nginx:alpine` stays open by design: it tracks the upstream tag, which still ships the vulnerable packages, and closes when nginx republishes against the fixed Alpine revision.

12. **Payment webhook verification fails open when a secret is unset** — `FapshiGateway` and `NotchPayGateway` return `true` from `verifyWebhookSignature()` when their configured webhook secret is empty, and `FakePaymentGateway` returns `true` unconditionally. That keeps local and test runs working, and the handler still re-queries the provider's authoritative status, but the signature check itself is absent. Configure `FAPSHI_WEBHOOK_SECRET` or `NOTCH_WEBHOOK_SECRET` before switching `PAYMENT_PROVIDER` from `fake`; an unset secret must never be treated as verified in a public deployment, and `fake` must never be the public provider.

13. **Payment logs contain payer and provider data** — the daily `payments` log records Fapshi request payloads (including the student email) and gateway response payloads for 30 days. Fapshi phone numbers are truncated in direct-push request logs, but there is no application-level redaction of the remaining payload. Treat `storage/logs/payments.log` as restricted operational data.

## Staging Credential Remediation

Two staging-only Artisan commands provide the approved path:

- `staging:rotate-persona-password {user_id}` prompts twice without echoing, rejects reused passwords, revokes old credentials, and retains the enabled persona.
- `staging:remediate-demo-credentials` defaults to a dry run; `--apply` requires interactive confirmation, aborts if any matching account is a Super Admin, replaces the known password with an unrecorded random value, disables each affected account, revokes credentials, and records `demo_credentials.remediated`.

Both commands refuse to run unless `APP_ENV=staging`. The exact operator sequence is documented in [STAGING_CREDENTIAL_REMEDIATION.md](STAGING_CREDENTIAL_REMEDIATION.md). That runbook is safe to commit because it contains no account identifiers, email addresses, passwords, tokens, hostnames, or environment values.

The 9 October 2026 staging execution retained three role personas with separate unique credentials and remediated 618 other accounts: 540 students, 9 ordinary staff members, 69 department administrators, and no Super Admins. Verification returned zero accounts still matching the known password, 618 disabled accounts, and 618 remediation audit actions. Retained-role authentication and application health passed, followed by an off-site-verified recovery capture and successful isolated restore. Account identifiers and credentials remain only in approved private records.

## Staging Deployment Security

- GitHub obtains short-lived AWS credentials through OIDC; no long-lived AWS key or SSH private key is stored in GitHub.
- The deployment role trust policy is limited to the repository's protected `staging` environment.
- Its permissions are limited to describing the two CampusDesk ECR repositories, reading the release and staging parameters (`/campusdesk/releases/*`, `/campusdesk/staging/latest`, `/campusdesk/staging/last-deployed-sha`), invoking the exact restricted SSM document on the exact staging instance, and polling that command.
- The custom SSM document validates a full release SHA and exact backend/frontend digest references, then calls only the fixed root-owned `/usr/local/sbin/campusdesk-deploy` script.
- Deployments require a manual workflow dispatch and protected-environment approval and are serialized without cancelling an active deployment.
- The EC2 runtime role can pull from the two ECR repositories and register with Systems Manager; it cannot push registry content.
- The recovery stack adds resource-scoped access to the managed S3 backup prefix, exact KMS key, encrypted SNS topic, and `CampusDesk/Backup` heartbeat metric. It does not grant general S3, KMS, or SNS administration.
- The managed recovery bucket is private, versioned, encrypted with the customer-managed KMS key, and rejects insecure transport. Recovery configuration on EC2 is root-owned mode `0600`.
- Repository changes to Compose or the host script are not silently copied by the deployment workflow and require a separate reviewed host update.

## Container and Dependency Vulnerability Scanning

**Status:** implemented. The scheduled scan is [`.github/workflows/security-scan.yml`](../.github/workflows/security-scan.yml); the decision logic it delegates to is [`.github/scripts/security_scan/scan.py`](../.github/scripts/security_scan/scan.py), covered by [`.github/scripts/security_scan/tests/test_scan.py`](../.github/scripts/security_scan/tests/test_scan.py) (46 tests). The release gate in `ci.yml` scans published images, and since 3 December 2026 the pull-request image build also passes `scan: true` (`validate-images`), so a base-image finding fails the pull request before merge. The `security-scan-helper` job in `ci.yml` runs the helper tests.

### Why a schedule exists alongside the release gate

Container base images are pinned by digest, so the OS packages inside them are frozen until someone rebuilds against a newer base. The existing Trivy steps in `ci.yml` run only when a PR builds an image or when `development` publishes one, which means a CVE fixed upstream can sit inside a digest-pinned image indefinitely and is discovered the next time someone opens a pull request.

A worked example: the digest-pinned `nginx:alpine` base lagged the Alpine revision that carries the `libxml2`, `busybox`, and OpenSSL fixes. Nothing about that image changed — the pin guarantees it cannot change — so a release-time gate can only report it after the fact. When the tag had not been rebuilt, `Frontend/Dockerfile` pinned the fixed package revisions in the runtime stage.

The scheduled scan answers a different question: *what changed upstream since we last built?*

### Three scan surfaces

| Tier | Target | What it reports | Why it is separate |
|---|---|---|---|
| 1 | **Published ECR images**, by digest | Exposure in the artifact that actually runs | Scanning a digest needs no rebuild and is authoritative for what is deployed |
| 2 | **Upstream base tags** — derived from the `FROM` lines | "A newer base exists that carries the fix" | Tier 1 can never change on its own because of digest pinning. This is the early-warning tier |
| 3 | **Lockfiles** — `Frontend/package-lock.json`, `campusdesk/composer.lock` | npm and Composer advisories | The frontend image ships only `dist/`, so npm packages never appear in an image scan |

Tier 2 is the one that would have surfaced the `libxml2` findings before a feature PR did.

### Jobs

| Job | Matrix | What it scans | Issue subject |
|---|---|---|---|
| `plan` | — | derives the base matrix from both Dockerfiles, marking build stages; resolves the run's options | — |
| `base-images` | one row per `FROM` image | the upstream tag | runtime rows report issues; build-stage rows are summary-only |
| `resolve-release` | — | reads `/campusdesk/staging/last-deployed-sha` and its release manifest | — |
| `published-images` | backend, frontend | each deployed digest | `campusdesk/backend`, `campusdesk/frontend` |
| `lockfiles` | npm, Composer | `Frontend/`, `campusdesk/` | `Frontend/package-lock.json`, `campusdesk/composer.lock` |

The base matrix is **derived from the Dockerfiles at run time**, not duplicated in the workflow: adding a `FROM` line adds a scan row, and two different pins for one tag fail the `plan` job instead of being silently scanned once. Build-stage images are included deliberately — `node:26-alpine` and `composer:2` only run at build time, but a compromise there still produces the published artifact — so they are scanned and reported in the run summary, and a finding there never opens an issue. The last external `FROM` in each Dockerfile is the runtime stage; everything before it is a build stage.

Tier 2 scans the **tag**, not the pinned digest, because that is the question it exists to answer: what would bumping the base give you? The pinned digest that actually runs is tier 1's job. The scan also records whether the pin has moved upstream (`stale`), is still current, is unpinned, or could not be resolved (`unknown`), and that state decides which remediation the issue recommends. A `stale` base also raises a warning annotation in the run, so a base that has moved is visible without opening the summary.

Tier 1 scans the digest recorded by the last successful deployment. Images are tagged by commit SHA, so "newest in ECR" is only approximately what is running; if the deployment record or its release manifest is missing, the job fails instead of guessing.

That record is read with the release-scan OIDC role, which needs `ssm:GetParameter` on `/campusdesk/staging/last-deployed-sha` and `/campusdesk/releases/*`. The role originally only had `PutParameter` on the release parameters, so the first tier 1 run failed on `AccessDenied`; the permission is scoped to exactly those two resources.

The `resolve-release` output carries repository, digest and release only — never the registry host. The host contains the AWS account id, which the credentials action registers as a masked value, and GitHub silently drops any job output that contains one ("Skip output 'targets' since it may contain secret"), which empty-matrixed the first successful resolve. `published-images` assembles the pull reference from repository variables instead.

### Cadence, options and failure semantics

- `on: schedule` daily at `17 3 * * *` UTC (04:17 `Africa/Douala`, off-peak and not on the hour) and `on: workflow_dispatch`.
- `workflow_dispatch` inputs: `report_issues` (default `true`) and `include_unfixed` (default `false`, which becomes `ignore-unfixed: true`).
- `concurrency: security-scan` with `cancel-in-progress: false`: a second run queues instead of aborting a scan midway.
- `severity: CRITICAL,HIGH`, `vuln-type: os,library`, `scanners: vuln` — matching the release gate, so both surfaces agree on what counts as actionable.
- In the scheduled workflow, findings never fail a run (`exit-code: '0'`). A red run means the scan itself could not run: an unreachable tag, a missing deployment record, a failed `gh` call. That deserves a different reaction from a vulnerability. The separate pull-request scan below does block.
- Pull requests scan the images they build: `validate-images` passes `scan: true` to the reusable build, so a base-image finding fails the pull request instead of the `development` push that follows the merge. That step blocks on purpose — it is the release gate moved earlier, where the fix can still be reviewed before landing.
- Each job writes its findings table to the run summary before it touches GitHub, so a run without issue reporting is still a readable report.
- The raw Trivy JSON is kept as a `security-scan-*` artifact for 30 days.

### Alerting

**GitHub Issues is the alert channel.** `issues: write`, no external service, no secret, a permanent searchable record.

- Issues carry the `security-scan` label, created on first use.
- One issue per **subject** — an image digest, a base tag, or a lockfile — with a table of every package in it and a stable title:
  - `[security] container findings in campusdesk/frontend`
  - `[security] container findings in base image nginx:alpine`
  - `[security] dependency findings in Frontend/package-lock.json`
- Build-stage subjects (`node:26-alpine`, `composer:2`) never open an issue: their findings are in the run summary only, and any issue they already had is retired with a note. Only artifacts that run belong in the alert queue.
- The subject-level model replaced per-package issues on 3 December 2026: one Alpine advisory wave touched five packages across four images, which per-package issues turned into 24 issues for three CVEs.
- Each body carries a hidden state marker: a subject-wide fingerprint over every advisory id, installed version, fixed version and severity, plus a hash of the context the body states. The next scan compares them:
  - title absent → create the issue;
  - both unchanged → do nothing, not even a comment;
  - fingerprint unchanged but the context moved (pinned digest, upstream digest, base drift) → the body is rewritten silently, with no comment, so the issue describes the current state;
  - fingerprint changed → one comment describing the delta (packages added or gone, advisories added or resolved, version and severity changes) and a refreshed body;
  - subject clean in a later scan → one comment and an automatic close.
- A per-package issue from the previous model is retired with a note pointing at its subject's issue.
- The body names the artifact or lockfile, the image digest or release, a package table, an advisory detail table, the remediation path, an exposure note, and the run that found it.
- A missing or unparsable Trivy report fails the run and closes nothing: a half-finished scan must never look clean.
- Other channels — chat webhooks, SNS, email — remain deliberately unwired. They can be added later behind the same scan without changing what is scanned.

### Remediation rules for findings

Because the images are digest-pinned, an OS finding in tier 1 or 2 has exactly two fixes, and the issue says which applies:

1. **Bump the base digest** in `Frontend/Dockerfile` or `campusdesk/Dockerfile` to a base that carries the patched package. Preferred: the build stays deterministic and `verify-reproducibility` still holds. Dependabot already opens this digest bump weekly for both directories, so taking that pull request is the same change.
2. **If upstream has not rebuilt yet**, pin the package explicitly (`apk add --no-cache "libxml2=2.13.9-r5"`, or the `apt-get install` equivalent). This fails loudly when the repository prunes that revision instead of drifting.

`apk upgrade --no-cache` is not the preferred remedy: it makes the image content depend on when it was built, which is precisely what the digest pins exist to prevent, and `verify-reproducibility` (two builds of the same commit) would not catch the drift.

Dependabot tracks the docker, Composer and npm ecosystems for this repository, so a tier 2 digest or tier 3 lockfile finding usually arrives as a weekly pull request, and taking it is the same change. Only the tier 1 sequence — publish, then deploy — stays manual.

Keeping the bases moving is part of the process, not an afterthought. When a scan reports `Base drift: stale`, the digest bump is the fix. When the tag has not moved for more than a week — `nginx:alpine` stayed on its 25 November digest while Alpine published `busybox` and OpenSSL fixes — the explicit package pin is the only lever, and it is removed once the base republishes. The issue states which case applies, and the run raises a warning annotation for every stale base so it is visible without reading the summary.

### Dependency update policy

Dependabot's version updates follow one rule: routine updates arrive grouped, and a major that needs a coordinated change is ignored until someone does that change.

- **npm** (`/Frontend`) — minor and patch updates arrive as one weekly group. Majors are ignored for the frontend toolchain (`vite`, `@vitejs/plugin-vue`, `vitest`, `tailwindcss`, `vue-router`, `@vue/tsconfig`, `typescript`) because each needs a paired upgrade or a migration: vite 8 needs plugin-vue 6, vue-router 5 needs vite 7.3 or 8, Tailwind 4 moved its PostCSS plugin, and `typescript-eslint` caps TypeScript below 6.1. `@vue/test-utils` and `@vue/tsconfig` also stay out of the group so a breaking minor fails alone rather than taking eleven good updates with it.
- **Composer** (`/campusdesk`) — the same grouping, with the Laravel runtime stack's majors ignored (`laravel/framework`, `laravel/sanctum`, `laravel/reverb`, `laravel/tinker`, `laravel/breeze`). A framework major is a migration with its own release notes, and those packages track it. Development tooling keeps its majors visible; the test suite gates them.
- **Docker** — a digest refresh of the pinned tag is the tier 2 remediation and is never suppressed. A tag jump is a different thing: `php:8.3-apache` to `8.6-apache` swaps the runtime, and CI tests PHP 8.3 while `composer.json` pins `platform.php` to `8.3.0`, so `php` updates at `>= 8.4` are ignored. Docker tags carry no semantic version, so that range is matched against whatever version Dependabot derives from the tag, under the image's repository name. If a PHP 8.6 pull request appears anyway, the rule did not take effect — the name may need to be `library/php` — so delete it and triage by hand: same tag with a new digest is taken, a changed tag is closed with a note until a planned runtime upgrade.

Ignore rules also apply to Dependabot's security-update pull requests, which is why each list holds only packages whose next major cannot be adopted in isolation. Advisory-driven work still arrives from the scan, and the effect of each rule is visible in the Dependabot update-job log under Insights → Dependency graph → Dependabot, rather than inferred from a quiet week.

### Severity is not urgency

Identical severities carry very different reachability, so every issue carries an exposure note chosen per subject:

- **`nginx:alpine`, `campusdesk/frontend`** — serves static assets and proxies `/api`; it does not parse untrusted XML or run application code. The `libxml2`, `busybox`, and OpenSSL advisories here have near-zero reachable surface.
- **`campusdesk/backend`, `php:8.3-apache`** — runs the public API. A CRITICAL or HIGH finding in PHP, OpenSSL or libc is reachable and is urgent.
- **`node:26-alpine`, `composer:2`** — build-stage only; not shipped. A compromise of the build image can still alter the artifact, so it is not ignored.

The note is written into the issue so that no alert reads as equally urgent as every other alert. It is a prompt for the reader, not a scoring system: the issue is filed for every CRITICAL/HIGH finding regardless.

### Operating the scan

1. **First week:** dispatch with `report_issues=false` and read the summary tables. Nothing is filed and nothing is closed; the point is to measure the noise before it becomes a backlog.
2. **Then:** let the schedule run. Issues are created one per subject, update only when the finding set changes, refresh silently when only the scan context changes, and close themselves when a scan comes back clean.
3. **Monthly:** dispatch with `include_unfixed=true` for the unfiltered view. Findings with no fix yet are hidden by default so the issues stay actionable, but they are not invisible.
4. **Re-running:** dispatch the workflow at any time; `report_issues=false` is the safe way to look without touching the issue list.
5. **Inactivity:** GitHub disables a schedule after 60 days of repository inactivity. A manual dispatch re-arms it, and the release gate still runs on every pull request in the meantime.

Prerequisites and assumptions:

- The workflow reuses the release-scan OIDC role (`vars.AWS_ROLE_ARN`). It needs `ssm:GetParameter` on `/campusdesk/staging/*` and `/campusdesk/releases/*`, and pull access to both ECR repositories. It needs no write access to either.
- `issues: write` on the job; `gh` (used by the reporting script) is preinstalled on `ubuntu-24.04` runners.
- Scheduled workflows only run from the default branch, which is `development` here.
- If the repository has issues disabled or the workflow token cannot write issues, the run fails visibly instead of reporting nowhere.

### Not implemented, on purpose

- **SARIF and the Security tab.** It is a second consumer of the same findings and comes after the issues are trustworthy. It also needs GitHub code scanning on the repository.
- **Automatic remediation.** The scan files findings; it does not push bumps or dismiss them.
- **External alerting.** Chat, email and SNS add a secret and a destination to maintain. The issue is the record.
- **Suppression lists and SLAs.** A finding accepted as a risk is closed by a human with a comment; the next scan re-files it if it is still present. The issue is evidence of the current state, not a triage workflow.

### Testing

```bash
python -m unittest discover -s .github/scripts/security_scan/tests -v
```

The suite covers Dockerfile parsing (build stages, deduplication, conflicting pins, malformed digests), release-manifest resolution, all four drift states, report validation, body and comment rendering, and the create/update/unchanged/close rules against a recording double plus a stub `gh` process. It needs no Docker, AWS, Trivy or network, and it runs on every pull request as the `security-scan-helper` job in `ci.yml`.

## Error Handling and Information Disclosure Prevention

CampusDesk enforces a defense-in-depth model to prevent sensitive technical data from leaking across API responses:

- **Backend Global Exception Barrier (`bootstrap/app.php`):**
  - All `QueryException` and `PDOException` instances on API requests are caught globally. Raw SQL statements, table structures, column definitions, database credentials, hostnames, and ports are stripped and replaced with a generic 500 error (`"A database error occurred while processing your request. Please try again later."`).
  - Unhandled 500 `Throwable`s return clean generic error responses, preventing stack traces, file paths, or line numbers from reaching clients even when `APP_DEBUG=true`.
  - Detailed exception traces are recorded securely on the server via `laravel.log`.
- **Frontend Heuristic Sanitizer (`Frontend/src/utils/error.ts`):**
  - The client runs a heuristic detector (`isTechnicalMessage`) checking for SQL keywords, framework namespaces, and stack traces.
  - If a technical message or 500 status is received, the UI renders only sanitized, human-friendly fallbacks while routing the full technical error object to `console.error` for developer inspection.
  - Form validation errors (422) and safe domain status messages (401, 403, 404, 409) are preserved for legitimate user feedback.
- See [ERROR_HANDLING.md](ERROR_HANDLING.md) for the full convention and code examples.

## Deferred Integration Security Requirements

- **AI support:** External models must never receive passwords, bearer tokens, attachments, or unredacted personal data. AI tools must be read-only and allowlisted; all workflow changes remain human-authorized API actions. Human escalation transcripts require role-scoped access and retention rules.
- **Outbound Webhooks / Third-Party Consumers:** Any future external webhook delivery will require per-consumer shared secrets, HMAC signatures, timestamp/replay protection, idempotency keys, bounded retries, and delivery audit logs.
