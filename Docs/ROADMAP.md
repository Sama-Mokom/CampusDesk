# CampusDesk — Roadmap

**Last reviewed:** 4 December 2026

## Completed ✅

- [x] System modeling (ERD, state machine, permission matrix)
- [x] Laravel project setup
- [x] All current migrations (41 total) and Eloquent models
- [x] Authentication via Sanctum Bearer tokens
- [x] Core request lifecycle: submit, stage generation, claim, resolve
- [x] Automatic status history via Observer pattern
- [x] Queues & email notifications via Mailtrap
- [x] Rate limiting and API Resources
- [x] Frontend/backend CORS integration
- [x] Axios service layer with auth interceptors
- [x] Auth flow wiring (login, register, route guards)
- [x] Reference data endpoints (faculties, departments, programmes, request types)
- [x] Student request pages — fully wired
- [x] Staff queue and active-case pages — fully wired
- [x] Multi-claim concurrency bug — identified and fixed
- [x] Protected attachment viewing (blob URL pattern)
- [x] Staff request-detail timeline (reused student show() endpoint)
- [x] University of Buea data seeder suite (parsers, factories, automated seeders)
- [x] `StageGenerationService` extracted as a service class
- [x] `StageGenerationService::resolveSequence()` adopted by request creation
- [x] PHPUnit feature tests for sequential routing (2 files, 20+ tests)
- [x] Establish the initial Vitest component baseline (DocumentViewer, staff workflow x2, RequestTimeline)
- [x] Reopen rejected request endpoint and student detail-page wiring
- [x] Reopen/audit-trail feature tests
- [x] Sanctum-token logout and revocation tests
- [x] `forRequest()` route-model binding and timeline tests
- [x] Department-admin gate authorization tests
- [x] Frontend student-level and degree-type enum alignment
- [x] ~~Mark collected endpoint and student detail-page wiring~~ — superseded by counter-verified pickup receipts (PR #58); the student self-collect endpoint and button were removed
- [x] In-app notification API, lifecycle delivery service, and notification bell wiring
- [x] Department Admin page wiring: primary-department oversight, workflow-aware claimability, active-stage reassignment, immutable handoff audit records, and receiving-staff notifications
- [x] Super Admin page wiring: protected CRUD, elevation, statistics, request oversight, and request/stage status audit
- [x] Repair the September CI baseline: 54 PHPUnit tests / 354 assertions, 37 Vitest tests, ESLint, `vue-tsc`, and the production build
- [x] Dockerize Laravel/Apache and Vue/Nginx with production-style dependency installation
- [x] Add the local four-service Docker Compose stack (frontend, backend, queue worker, and MySQL 8.4), later expanded to the seven-service topology that includes reverb, realtime-worker, and scheduler
- [x] Verify service health, same-origin API proxying, database persistence, private attachment persistence, queued mail processing, upload limits, and graceful worker shutdown
- [x] Add GitHub Actions backend and frontend quality gates on Ubuntu 24.04
- [x] Validate backend and frontend Docker image builds on pull requests
- [x] Configure GitHub OIDC authentication to AWS without stored access keys
- [x] Publish commit-SHA-tagged backend and frontend images to immutable Amazon ECR repositories
- [x] Configure least-privilege, pull-only ECR access for the EC2 runtime role
- [x] Deploy a digest-pinned seven-service staging stack (frontend, backend, worker, db, reverb, realtime-worker, scheduler) to Ubuntu 24.04 AMD64 on EC2
- [x] Run staging migrations and the full demonstration seed explicitly
- [x] Create student and Super Admin profiles and verify tunneled SPA access
- [x] Configure frontend Nginx to re-resolve the recreated backend through Docker DNS
- [x] Verify persistent 1 GiB swap and record post-seed host, container, disk, and volume usage
- [x] Add the protected, manually approved GitHub-to-EC2 deployment workflow using OIDC and a restricted SSM document
- [x] Deploy exact ECR digests through a locked host script with one migration run, health checks, smoke tests, and explicit recovery boundaries
- [x] Verify the deployment no-op path by redeploying the already active release
- [x] Add the one-shot attachment-volume initializer and require it before backend and worker startup
- [x] Reject failed attachment writes, clean up partial uploads, and scope download authorization to related users and staff
- [x] Add attachment storage/access regression tests and functionally verify upload and authenticated retrieval in staging
- [x] Implement the Issue #7 shared design system and split all role dashboards into guarded nested pages
- [x] Provision a private versioned recovery bucket, KMS key, encrypted SNS alerts, scoped EC2 permissions, and a missing-heartbeat CloudWatch alarm
- [x] Automate coherent database, attachment, image-reference, checksum, and metadata capture at 00:00 and 12:00 UTC
- [x] Upload and download-verify every recovery artifact with the configured KMS key and S3 version IDs
- [x] Restore-test a recovery set in isolated Docker resources without changing live volumes
- [x] Enable 15-minute backup-freshness monitoring and verify the first unattended timer-triggered backup cycle
- [x] Remove the unreachable request-stage queue branch that used the obsolete PHP-level predecessor filter
- [x] Add permanent account disablement (`disabled_at`), active-token rejection, credential revocation, enabled-only last-Super-Admin protection, and idempotent enablement
- [x] Add append-only `administrative_actions` table with a separate Super Admin-only read API
- [x] Add staging-only retained-persona password rotation and transactional known-demo-credential remediation commands
- [x] Add Super Admin account-state badges, filters, disable confirmation/reason handling, self-disable suppression, and re-enable controls
- [x] Deploy the account-security release, rotate three retained personas, and remediate 618 remaining known-password staging accounts
- [x] Implement Transactional Outbox pattern (`request_events` table) with strictly ordered aggregate sequences and delivery tracking
- [x] Implement Real-time event broadcasting via Laravel Reverb (WebSockets) on private Sanctum-authorized channels (`users.{id}`, `departments.{id}`)
- [x] Add dedicated `realtime` queue worker, asynchronous event publishing (`PublishRequestEvent`), and periodic reconciliation console job (`realtime:reconcile`)
- [x] Integrate frontend Laravel Echo / Pusher JS subscription, connection lifecycle management, and scoped query invalidation
- [x] Surgical audit and deduplication of push notification feature across backend and frontend
- [x] Add service tiers and fee snapshots, admin tier CRUD, student tier selection, and staff priority ordering (PR #24, 26 October 2026)
- [x] Add the `awaiting_payment` lifecycle, `payments` domain, fake gateway, payment panel, Fapshi and Notch Pay adapters, provider webhook verification (fail-open when a secret is unset; see [SECURITY.md](SECURITY.md)), and five-minute pending-payment reconciliation (PRs #25 and #26, 28 October–6 November 2026)
- [x] Add pickup receipts and counter handover: six-character Crockford codes, JSON and A5/A4/A6 PDFs, ready-email attachment, counter lookup/handover/override/repoint/awaiting, and `receipts:backfill`; remove the student self-collect path (PR #58, 29 November 2026)
- [x] Merge the dark/light theme, notification unread/mark-all treatment, and the follow-up fixes into `development` (PR #27, 18 November 2026)
- [x] Add scheduled container and dependency scanning with pull-request image scans, one issue per subject, build-stage summary-only reporting, and silent context-only body refresh (PRs #60 and #125, 29 November–3 December 2026)
- [x] Add the Python security-scan helper suite (46 tests) to CI, and make the release gate fail on CRITICAL/HIGH findings
- [x] Add the grouped-update and major-version Dependabot policy for npm, Composer, Docker, and GitHub Actions (PR #95, 30 November 2026)
- [x] Upgrade Laravel 12.74 to Laravel 13.44.1 and refresh the locked dependency baseline (PR #78, 30 November 2026)
- [x] Expand the backend suite to 233 tests / 1,171 assertions (53 files) and the frontend suite to 230 tests (28 files) with zero lint/type errors
- [x] Deploy `4bd4f26` to staging (3 December 2026), superseding `6de2f36`, with `action=recreate`, migrations applied, and the release identity verified

## Immediate Fixes Cleared ✅

All previously listed immediate fixes are complete.

## Next (recommended order)

1. **Public staging readiness**
   - Establish stable addressing and DNS.
   - Add TLS termination and certificate renewal (including WebSocket WSS termination for Reverb on port 8085/443).
   - Expose only reviewed HTTP/HTTPS ports after DNS, TLS, security-group, and final application-origin review.
   - Configure final application origins and verify authentication, CORS, uploads, queue processing, payment webhooks, and authorization.
   - Staging is still reachable only through a loopback port forward (Session Manager, with source-restricted SSH as the rollback path) and still runs `PAYMENT_PROVIDER=fake`; these are the current public-access and payment go-live gaps ([HANDOFF.md](HANDOFF.md), [SECURITY.md](SECURITY.md)).

2. **Browser acceptance and E2E automation**
   - Complete the routed-page visual and workflow checklist at 375, 768, 1024, and 1440 pixels.
   - Add browser E2E coverage with Playwright or Cypress; neither is installed. Keep the existing API and authorization contracts intact. See [TESTING.md](TESTING.md).

3. **Remaining administrative audit coverage**
   - Extend `administrative_actions` coverage to the remaining Super Admin CRUD and staff elevation/demotion actions.
   - Add a dedicated dashboard view for administrative actions; do not merge these records into the request-status audit UI.

4. **Staging operations and payment provider go-live**
   - Complete the pickup-receipt rollout: `4bd4f26` (3 December 2026) applied the migrations on staging, but the one-time `receipts:backfill` is a separate step. Confirm/run it for requests already `ready`, then finish the deferred T21 browser pass.
   - Continue scheduled capture and monitoring; investigate every failed service run and perform periodic isolated restore drills.
   - Provision live Fapshi/Notch Pay credentials and webhook secrets, run a reviewed staging payment test, then switch `PAYMENT_PROVIDER` away from `fake`.
   - Treat any future full demonstration seed or pre-remediation restore as requiring the credential-remediation runbook again before broader access.
   - Record deployed image digests, backup IDs, restore evidence, and operator decisions in an approved operational location.

5. **Controlled deployment maintenance**
   - Keep the workflow, protected environment, IAM restrictions, SSM document, and root-owned host script synchronized.
   - Define a repeatable reviewed rollout for `compose.staging.yaml` and host-script changes; staging already runs the seven-service topology (reverb, realtime-worker, scheduler).
   - Re-run the idempotent no-op check whenever deployment behavior changes.
   - Exercise the documented deployment failure paths in a deliberately isolated environment; do not use live volumes for a destructive drill.
   - Evaluate Systems Manager Session Manager separately so interactive SSH can eventually be removed.

See [CI_CD_SESSION_2_HANDOFF.md](CI_CD_SESSION_2_HANDOFF.md) and [HANDOFF.md](HANDOFF.md) for the complete implementation and current-state record.

## Later

6. **Additional automated testing gaps**
   - Concurrency test (true multi-connection parallel claim attempt)
   - End-to-end staff requeue test after reopening a stage
   - Invalid and oversized attachment validation tests
   - Broader request-submission routing integration cases beyond the attachment-backed path

## Future Strategic Initiatives

- **Direct assignment of pending/unclaimed stages:** Intentionally deferred. Staff must continue to use the normal concurrency-safe claim flow; any future direct-assignment feature requires separate workflow and audit design.

These GitHub issues are intentionally deferred. They require design review and must not bypass the current request lifecycle, authorization, or audit-history rules:

7. **Scoped AI support with human escalation**
   - Build an isolated AI gateway with read-only, least-privilege tools and retrieval over approved, versioned support content.
   - Redact PII and credentials before any external-model call; never permit the model to approve requests, change roles, or mutate workflow state.
   - Add support conversations, messages, and handoff tickets, routing escalations to the relevant department admin or super admin with the sanitized transcript.

Mobile Money fee processing is implemented (see Completed); only live-provider activation and the public-staging gates above remain before real payments.

## Blocked

*(Nothing is currently blocked by an external dependency.)*

## Needs Decision

- **Payment provider go-live:** confirm the default aggregator and live provider credentials, then switch `PAYMENT_PROVIDER` from `fake` only after a reviewed staging payment test with webhook secrets configured.
- **SSH removal:** staging has been validated through Session Manager, but source-restricted SSH remains the current rollback path. Removing it needs a separate gated decision.
