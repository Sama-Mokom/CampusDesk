# CampusDesk — Security Documentation

**Last reviewed:** 29 November 2026

## Authentication Mechanism

**Laravel Sanctum 4.x, Bearer token mode** (not cookie/session mode).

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
- Every protected API route except logout runs `active_account` immediately after `auth:sanctum`. A disabled account that still presents an otherwise valid token receives HTTP 403 with code `ACCOUNT_DISABLED`.
- Super Admins use explicit `PATCH /api/admin/users/{user}/disable` and `/enable` transitions. Disablement is transactional: it locks the user, blocks self-disable, protects the last enabled Super Admin, rotates the remember token, removes Sanctum and reset tokens, and writes an audit event.
- Enablement is idempotent and does not recreate credentials. The user must authenticate again.
- Super Admin demotion and deletion count only enabled Super Admins when enforcing the last-administrator invariant.
- `administrative_actions` is append-only at the model/API layer and is separate from request workflow history. Its Super Admin-only read endpoint is `GET /api/admin/administrative-actions`; no update or delete routes exist.
- Audit payloads are limited to safe state such as account status, role, reason, and operation source. Passwords, password hashes, bearer tokens, and reset tokens are prohibited.

## Role-Based Authorization

Three layers, in order of enforcement:

1. **Route middleware** (`student`, `staff`, `dept_admin`, `super_admin`) — coarse role gating at the routing layer
2. **Form Request `authorize()`** — per-endpoint role checks using `$this->user()->role` directly (NOT `Gate::allows()`, which is unreliable in the stateless API context)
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

## API Security Measures

### Rate Limiting

| Route group | Limit | Reasoning |
|---|---|---|
| `POST /api/register` | 5/minute (`throttle:5,1`) | Prevents account creation abuse |
| `POST /api/login` | 5/minute (`throttle:5,1`) | Prevents credential-stuffing/brute-force |
| `POST /api/requests` | 10/minute (`throttle:10,1`) | Multiple DB writes per call |
| `GET /api/requests`, `GET /api/requests/{id}` | 60/minute (`throttle:60,1`) | Read-only, lower risk |
| Staff routes (`/stages`, `/claim`, `/resolve`) | 60/minute | Standard limit |
| Super Admin routes (`/api/admin/*`) | 60/minute | Protected management and oversight |
| Email verification routes | 6/minute | Breeze default |
| `GET /api/attachments/{id}` | No explicit rate limit | ⚠️ See gaps below |

### Input Validation

All mutating endpoints use Form Request classes (`StoreRequestRequest`, `UpdateStageStatusRequest`) or inline `$request->validate()` (registration). Validation includes:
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

10. **Staging remains private and single-hosted** — access is still through an SSH tunnel and deployments have planned downtime. Encrypted, versioned off-host recovery, download verification, freshness monitoring, and isolated database/attachment/backend-image restores have been proven; automatic failover and destructive live restoration have not. The account-security release and credential remediation were successfully applied on 9 October 2026. DNS and HTTPS remain required before public exposure.

11. **Frontend runtime image carries six HIGH `libxml2` advisories** — the pinned base `nginx:alpine@sha256:b50897…` is Alpine 3.24.4 with `libxml2 2.13.9-r3`; the fixes are `2.13.9-r4/r5`. The package arrives through nginx and is not reachable from this application, which serves static assets and proxies `/api` and never parses untrusted XML. It still fails the release scan gate, so the remediation is a base digest bump, handled separately from feature work. See "Container and Dependency Vulnerability Scanning" for why this was invisible until a PR ran.

## Staging Credential Remediation

Two staging-only Artisan commands provide the approved path:

- `staging:rotate-persona-password {user_id}` prompts twice without echoing, rejects reused passwords, revokes old credentials, and retains the enabled persona.
- `staging:remediate-demo-credentials` defaults to a dry run; `--apply` requires interactive confirmation, aborts if any matching account is a Super Admin, replaces the known password with an unrecorded random value, disables each affected account, revokes credentials, and records `demo_credentials.remediated`.

Both commands refuse to run unless `APP_ENV=staging`. The exact operator sequence is documented in [STAGING_CREDENTIAL_REMEDIATION.md](STAGING_CREDENTIAL_REMEDIATION.md). That runbook is safe to commit because it contains no account identifiers, email addresses, passwords, tokens, hostnames, or environment values.

The 9 October 2026 staging execution retained three role personas with separate unique credentials and remediated 618 other accounts: 540 students, 9 ordinary staff members, 69 department administrators, and no Super Admins. Verification returned zero accounts still matching the known password, 618 disabled accounts, and 618 remediation audit actions. Retained-role authentication and application health passed, followed by an off-site-verified recovery capture and successful isolated restore. Account identifiers and credentials remain only in approved private records.

## Staging Deployment Security

- GitHub obtains short-lived AWS credentials through OIDC; no long-lived AWS key or SSH private key is stored in GitHub.
- The deployment role trust policy is limited to the repository's protected `staging` environment.
- Its permissions are limited to describing the two CampusDesk ECR repositories, invoking the exact restricted SSM document on the exact staging instance, and polling that command.
- The custom SSM document validates a full release SHA and exact backend/frontend digest references, then calls only the fixed root-owned `/usr/local/sbin/campusdesk-deploy` script.
- Deployments require a manual workflow dispatch and protected-environment approval and are serialized without cancelling an active deployment.
- The EC2 runtime role can pull from the two ECR repositories and register with Systems Manager; it cannot push registry content.
- The recovery stack adds resource-scoped access to the managed S3 backup prefix, exact KMS key, encrypted SNS topic, and `CampusDesk/Backup` heartbeat metric. It does not grant general S3, KMS, or SNS administration.
- The managed recovery bucket is private, versioned, encrypted with the customer-managed KMS key, and rejects insecure transport. Recovery configuration on EC2 is root-owned mode `0600`.
- Repository changes to Compose or the host script are not silently copied by the deployment workflow and require a separate reviewed host update.

## Container and Dependency Vulnerability Scanning

**Status:** design of record. The release scan in `ci.yml` is implemented; the scheduled workflow described here is not yet added.

### Why a schedule exists alongside the release gate

Container base images are pinned by digest, so the OS packages inside them are frozen until someone rebuilds against a newer base. The existing Trivy steps in `ci.yml` run only when a PR builds an image or when `development` publishes one, which means a CVE fixed upstream can sit inside a digest-pinned image indefinitely and is discovered the next time someone opens a pull request.

A worked example: the frontend runtime image `nginx:alpine@sha256:b50897…` still carries Alpine 3.24.4 with `libxml2 2.13.9-r3`, which has six HIGH advisories fixed in `2.13.9-r4/r5`. Nothing about that image changed — the pin guarantees it cannot change — so a release-time gate can only report it after the fact.

The scheduled scan answers a different question: *what changed upstream since we last built?*

### Three scan surfaces

| Tier | Target | What it reports | Why it is separate |
|---|---|---|---|
| 1 | **Published ECR images**, by digest | Exposure in the artifact that actually runs | Scanning a digest needs no rebuild and is authoritative for what is deployed |
| 2 | **Upstream base tags** — `nginx:alpine`, `php:8.3-apache`, `node:26-alpine`, `composer:2` | "A newer base exists that carries the fix" | Tier 1 can never change on its own because of digest pinning. This is the early-warning tier |
| 3 | **Lockfiles** — `Frontend/package-lock.json`, `campusdesk/composer.lock` | npm and Composer advisories | The frontend image ships only `dist/`, so npm packages never appear in an image scan |

Tier 2 is the one that would have surfaced the `libxml2` findings before a feature PR did.

### Placement and cadence

- New `.github/workflows/security-scan.yml`, triggered by `on: schedule` (daily, off-peak) and `on: workflow_dispatch`.
- Kept out of `ci.yml`: a security scan reports, it does not block a release. The existing gate on published images stays exactly where it is.
- `ignore-unfixed: true`, `severity: CRITICAL,HIGH`, `vuln-type: os,library`, `scanners: vuln` — matching the release gate, so both surfaces agree on what counts as actionable.
- Scheduled workflows run only from the default branch, and GitHub disables a schedule after 60 days of repository inactivity. The manual dispatch trigger exists partly for that reason.
- The workflow must not fail the run on findings (`exit-code: '0'`); the alert path is the issue, not a red run nobody watches.

### Workflow skeleton

Illustrative, not the final file. The ellipses mark the three decisions listed under [Open decisions](#open-decisions); everything else is the intended shape.

```yaml
name: Security scan

on:
  schedule:
    - cron: '17 3 * * *'        # daily, off-peak, not on the hour
  workflow_dispatch:

permissions:
  contents: read
  issues: write                  # the alert channel
  id-token: write                # OIDC to ECR

concurrency:
  group: security-scan
  cancel-in-progress: false

jobs:
  base-images:                   # tier 2 — the early warning
    runs-on: ubuntu-24.04
    timeout-minutes: 20
    strategy:
      fail-fast: false
      matrix:
        image:
          - nginx:alpine
          - php:8.3-apache
          - node:26-alpine
          - composer:2
    steps:
      - uses: aquasecurity/trivy-action@v0.36.0
        with:
          image-ref: ${{ matrix.image }}
          format: table
          severity: CRITICAL,HIGH
          ignore-unfixed: true
          vuln-type: os,library
          scanners: vuln
          output: scan-${{ strategy.job-index }}.txt
          exit-code: '0'         # report, don't fail the run
      # …then one step that turns non-empty reports into issues

  published-images:              # tier 1 — what you actually run
    runs-on: ubuntu-24.04
    timeout-minutes: 20
    permissions:
      contents: read
      issues: write
      id-token: write
    steps:
      - uses: aws-actions/configure-aws-credentials@v6.3.0
        with:
          role-to-assume: ${{ vars.AWS_ROLE_ARN }}
          aws-region: ${{ vars.AWS_REGION }}
      - uses: aws-actions/amazon-ecr-login@v2
      - name: Resolve the digest currently deployed
        run: |
          # scan the digest from your deploy manifest, not "latest"
      - uses: aquasecurity/trivy-action@v0.36.0
        with:
          image-ref: ${{ env.DEPLOYED_IMAGE }}
          # …same flags

  lockfiles:                     # tier 3 — npm and composer
    runs-on: ubuntu-24.04
    steps:
      - uses: actions/checkout@v6
      - uses: aquasecurity/trivy-action@v0.36.0
        with:
          scan-type: fs
          scan-ref: Frontend
          severity: CRITICAL,HIGH
          ignore-unfixed: true
      - uses: aquasecurity/trivy-action@v0.36.0
        with:
          scan-type: fs
          scan-ref: campusdesk
          # …same flags
```

The matrix in `base-images` deliberately mirrors the four `FROM` lines across both Dockerfiles, including the build-stage images: `node:26-alpine` and `composer:2` only run at build time, but a compromise there still produces the published artifact.

### Alerting

**GitHub Issues is the alert channel.** `issues: write`, no external service, no secret, permanent searchable record.

Rules that keep it usable:

- One issue per subject, with a stable title: `[security] libxml2 in campusdesk/frontend`.
- Search open issues for that title before creating; comment only when the finding set changes (package, installed version, severity).
- Close the issue automatically when a scan for that subject comes back clean.
- The issue body names the affected image or lockfile, the installed and fixed versions, the advisory links, and the remediation path.

Other channels — chat webhooks, SNS, email — are deliberately **not** wired up. They can be added later behind the same scan without changing what is scanned.

### Remediation rules for findings

Because the images are digest-pinned, an OS finding in tier 1 or 2 has exactly two fixes, and the issue should say which applies:

1. **Bump the base digest** in `Frontend/Dockerfile` or `campusdesk/Dockerfile` to a base that carries the patched package. Preferred: the build stays deterministic and `verify-reproducibility` still holds.
2. **If upstream has not rebuilt yet**, pin the package explicitly (`apk add --no-cache "libxml2=2.13.9-r5"`). This fails loudly when Alpine prunes that revision instead of drifting.

`apk upgrade --no-cache` is not the preferred remedy: it makes the image content depend on when it was built, which is precisely what the digest pins exist to prevent, and `verify-reproducibility` (two builds of the same commit) would not catch the drift.

### Suggested rollout

1. Scan only, with a job summary — read the noise level for a week.
2. Add issue creation with the dedupe and auto-close rules for tiers 1 and 2.
3. Add tier 3 lockfile scanning once the transitive npm signal is understood.
4. Optionally upload SARIF to the Security tab for trends; it is a second consumer of the same findings, so it comes after the issues are trustworthy.

### Open decisions

- **`ignore-unfixed: true`** keeps the signal actionable but hides "no fix exists yet, still exposed". A monthly unfiltered report is a reasonable compromise.
- **A stable reference for what is deployed.** Images are tagged by commit SHA, so "newest in ECR" is only approximately what is running. The scan should read the digest recorded by the last successful deployment rather than guess.
- **Severity is not urgency.** A `libxml2` XML-parsing CVE in a static-file nginx has near-zero reachable surface; a PHP or OpenSSL advisory in the backend image does not. Worth writing down so every alert does not read as equally urgent.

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
- **Payments:** Provider credentials and webhook secrets belong only in environment configuration. Webhook verification precedes any database write; provider transaction IDs must be unique; payment state changes must be idempotent, locked, logged, and never trusted from the browser redirect alone.
