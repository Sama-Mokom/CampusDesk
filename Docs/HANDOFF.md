# CampusDesk handoff

## Current handoff (updated 4 December 2026)

CampusDesk is a Laravel 13.44.1 and Vue 3 university document-request system with a complete student → staff → department-admin → Super Admin workflow, real-time invalidation, Mobile Money fee payment, and counter-verified document collection.

The real-time pipeline remains live: Laravel Reverb (WebSockets), Laravel Echo, Pusher JS, a dedicated `realtime` database queue worker, and the transactional outbox (`request_events`). The November–December work added fee tiers and Mobile Money payments (`payments`, signed provider webhooks, `awaiting_payment`), pickup receipts (`receipts`, `pickup_records`, A5/A4/A6 PDFs and a counter handover flow), a merged dark/light theme with a notification unread/mark-all treatment, and a scheduled vulnerability scan that also runs on pull-request image builds. Administrative action auditing (`administrative_actions`), permanent account disablement (`disabled_at`), and last-active Super Admin protection remain in place.

The automated baseline on 4 December 2026 is **233 PHPUnit tests (1,171 assertions)** across 53 test files and **230 Vitest tests across 28 files**, with ESLint and `vue-tsc` reporting no errors. The Python security-scan helper suite has 46 tests.

## Current state (4 December 2026)

Students register, submit requests with private attachments, choose a service tier, pay any required fee, track stages, reopen rejected requests, and present a pickup receipt at the issuing office. Staff claim and resolve stages and operate the collection counter. Department admins oversee their primary department, reassign claimed stages, and can release documents at their office. Super Admins manage reference data and users, see system statistics and requests, disable/enable accounts, re-point a request's pickup office, and review both request lifecycle history and administrative mutation audits. The notification bell and dashboards update in real time via private WebSocket channels (`private-users.{id}` and `private-departments.{id}`). Email dispatch continues via the default background queue worker.

The local Docker Compose environment is a 7-service topology: `frontend`, `backend`, `worker`, `db`, `reverb`, `realtime-worker`, and `scheduler`. Staging adds a one-shot `attachments-init` service. Staging runs on an Ubuntu 24.04 AMD64 EC2 instance behind a loopback port forward — a Session Manager port-forwarding session, with source-restricted SSH retained as the rollback path — backed by off-host encrypted S3 recovery with automated twice-daily captures and 15-minute freshness monitoring.

| Area | Implementation |
|---|---|
| Student, staff, department admin, and Super Admin workflows | Wired to Laravel APIs with real-time UI invalidation |
| Sanctum Bearer login, registration, logout | Implemented; logout revokes the current token |
| Account disablement & security | `users.disabled_at`, `active_account` middleware, credential revocation, last-active Super Admin safeguard |
| Fee tiers and Mobile Money payments | `request_type_tiers`, `payments`, `awaiting_payment`, signed Fapshi/Notch Pay webhooks, five-minute reconciliation; `fake` driver locally |
| Sequential routing, stage claim/resolve, reopen | Implemented with concurrency locking |
| Department admin oversight and claimed-stage reassignment | Implemented for the primary department with audit logging |
| Pickup receipts and counter handover | Six-character Crockford code, JSON + A5/A4/A6 PDF, ready-email attachment, lookup/handover/override/awaiting, `receipts:backfill` |
| Super Admin CRUD, elevation, statistics, oversight, status audit | Implemented under `/api/admin` |
| Administrative mutation audit | Append-only `administrative_actions` table and Super Admin read API |
| Real-time push delivery & invalidation | Laravel Reverb WebSockets, Laravel Echo client, `request_events` outbox, dedicated `realtime` worker, and `realtime:reconcile` scheduler |
| Dark/light theme and notification inbox | Merged into `development`; `ThemeToggle`, unread treatment and Mark all read are live |
| Local Docker images and 7-service Compose stack | Complete, integrated, and durability-tested |
| GitHub Actions quality gates and image build validation | Implemented and passing (PHPUnit, Vitest, lint, typecheck, build, Compose validation) |
| Vulnerability scanning | Scheduled daily scan plus PR image scans; one issue per subject, build stages in the summary; release gate on CRITICAL/HIGH findings |
| GitHub OIDC and immutable Amazon ECR publication | Implemented for pushes to `development` |
| AWS EC2 staging deployment | Manual GitHub dispatch, protected-environment approval, exact ECR digests, restricted SSM command, fixed root-owned host script |
| Staging database initialization | Migrations for the `4bd4f26` deployment (3 December 2026) applied with `migration_step_completed=true`, plus a one-time full demonstration seed |
| Staging credential remediation | Staging commands executed; 618 demo accounts remediated and disabled (9 October 2026) |
| Attachment durability and access | One-shot volume initializer, fail-fast write handling, cleanup on rollback, scoped download authorization, regression tests complete |
| Off-host recovery | Private versioned S3, SSE-KMS, least-privilege EC2 access, twice-daily coherent captures, download verification, isolated restore test, 15-minute monitoring verified |
| Public DNS and HTTPS | Not implemented; staging access remains through a loopback port forward (Session Manager, or source-restricted SSH as the rollback path) |

## Where to work next

The next operational and development tasks are:
1. Establish stable public staging addressing, DNS, and TLS termination (including WSS WebSocket termination for Reverb).
2. Add browser end-to-end test coverage (Playwright or Cypress), which is still not installed.
3. Continue periodic isolated restore drills and backup freshness verification.
4. Expand administrative action auditing beyond the current admin mutation coverage.
5. Complete the pickup-receipt rollout: `4bd4f26` (3 December 2026) applied the pickup migrations on staging, but the deployment does not run the one-time `php artisan receipts:backfill`. Confirm/run it for requests that were already `ready`, then finish the deferred T21 browser pass.
6. Provision live Fapshi/Notch Pay credentials and webhook secrets, then switch `PAYMENT_PROVIDER` from `fake` in staging after a reviewed payment test.

See [CI_CD_SESSION_2_HANDOFF.md](CI_CD_SESSION_2_HANDOFF.md), [STAGING_RECOVERY.md](STAGING_RECOVERY.md), [TECH_STACK.md](TECH_STACK.md), and [ROADMAP.md](ROADMAP.md).

## Key implementation files

- Backend routes and authorization: `campusdesk/routes/api.php`, `campusdesk/routes/channels.php`, `campusdesk/app/Providers/AppServiceProvider.php`, `campusdesk/app/Http/Middleware/`.
- Real-time pipeline: `campusdesk/app/Services/RequestEventRecorder.php`, `campusdesk/app/Services/RequestEventDelivery.php`, `campusdesk/app/Jobs/PublishRequestEvent.php`, `campusdesk/app/Console/Commands/ReconcileRequestEvents.php`.
- Payments: `campusdesk/app/Services/Payments/`, `campusdesk/app/Http/Controllers/PaymentController.php`, `campusdesk/app/Http/Controllers/PaymentWebhookController.php`, `campusdesk/config/payments.php`.
- Pickup receipts: `campusdesk/app/Services/ReceiptIssuer.php`, `ReceiptDocument.php`, `PickupHandoverService.php`, `campusdesk/app/Http/Controllers/ReceiptController.php`, `PickupController.php`, `campusdesk/config/receipts.php`.
- Request lifecycle: `RequestController.php`, `RequestStageController.php`, `StageGenerationService.php`, `RequestStageObserver.php`, and `RequestReceiptObserver.php` under `campusdesk/app/`.
- Admin API: `campusdesk/app/Http/Controllers/AdminReferenceController.php`, `AdminUserController.php`, `AdministrativeActionController.php`, and `AdminOverviewController.php`.
- Frontend real-time: `Frontend/src/services/echo.ts`, `Frontend/src/services/realtime.ts`.
- Frontend: `Frontend/src/router/index.ts`, `App.vue`, role page directories under `src/views/`, composables under `src/composables/`, and shared workflow components under `src/components/`.
- Test fixtures: `campusdesk/database/seeders/`, `campusdesk/tests/Feature/`, and `Frontend/src/**/__tests__/`.
- Local containers: `compose.yaml`.
- Staging containers: `compose.staging.yaml` and `ops/staging/`.

## Constraints

- Keep Sanctum Bearer token auth; do not introduce session-based API auth.
- Preserve the SQL eligibility check and transaction locks in stage claiming and pickup handover.
- Broadcast envelopes must strictly contain event metadata and identifiers; do NOT transmit student PII or staff notes over WebSockets.
- Real-time events are cache invalidation triggers; clients must refetch authoritative state from existing authenticated REST endpoints.
- Preserve `disabled_at` checks on protected routes via `active_account` middleware.
- Stream attachments through authenticated `/api/attachments/{id}`. Do not expose storage paths as public URLs.
- Payment webhooks are unauthenticated by design; the gateways verify the provider signature only when a webhook secret is configured, so set `FAPSHI_WEBHOOK_SECRET` or `NOTCH_WEBHOOK_SECRET` before leaving the `fake` driver (see [SECURITY.md](SECURITY.md) gap 12).
- Receipt codes are read off paper: keep the Crockford alphabet (no I, L, O, U) and the six-character length.
- Super Admin accounts are intentionally not seeded. Use [TINKER_STAFF_USERS.md](TINKER_STAFF_USERS.md) for local testing.

## Local commands

Verified Docker Compose environment (7 services):

```cmd
docker compose --env-file .env.docker up -d
docker compose --env-file .env.docker ps
docker compose --env-file .env.docker logs -f
docker compose --env-file .env.docker down
```

Bare development environment:

```bash
cd campusdesk

# Start complete real-time dev environment (server, queues, reverb, scheduler, vite):
composer run dev-realtime

# Or run tests:
php artisan test

cd ../Frontend
npm test
npm run lint
npm run typecheck
npm run build
```
