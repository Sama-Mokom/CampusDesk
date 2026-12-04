# CampusDesk — Testing

**Last reviewed:** 4 December 2026

## Current State

Automated tests cover authentication, account disablement and credential remediation, the request lifecycle (including awaiting-payment gating and tier selection), payments and gateway webhooks, department administration, the Super Admin API, in-app notifications, push notifications and WebSocket invalidations, attachment storage/access, pickup receipts, staff handover and collection-office overrides, routed role pages, theme handling, and shared frontend interactions.

Current test suite baseline (4 December 2026):
- `php artisan test`: **233 tests passed (1171 assertions)** across **53 test files**.
- `npm test`: **28 test files passed (230 tests)**.
- `python -m unittest discover -s .github/scripts/security_scan/tests`: **46 tests passed** (security scan helper, 3 December).
- `npm run lint` (`eslint .`): **passed** on 4 December (0 errors, 0 warnings).
- `npm run typecheck` (`vue-tsc --noEmit`): **passed** on 4 December (0 errors).
- `npm run build` (`vite build`): **passed** on 4 December 2026 (production bundle built in 16.03 s).
- `./vendor/bin/pint --dirty`: **not verified** — Pint requires PHP ^8.3 and the local CLI is 8.2.12.

Backend coverage added on 28 November (pickup receipt feature): `ReceiptIssuanceTest`, `ReceiptPdfTest`, `ReceiptNotificationTest`, `PickupLookupTest`, `PickupHandoverTest`, `PickupAwaitingListTest`, `PickupOverrideTest`, `PickupRepointTest`, `PickupOfficeConfigTest`, `BackfillReceiptsCommandTest`, and rewrites in `CollectionAndNotificationTest`, `RequestEventOutboxTest` and `PublishRequestEventTest` after the collect endpoint was removed.

Frontend coverage added with the pickup feature: `StudentReceipt.spec.ts`, `PickupPage.spec.ts`, `AdminPickupActions.spec.ts`, plus updates to `StudentPages.spec.ts`, `AdminDashboard.spec.ts` and `error.spec.ts`.

The 18 November follow-up was frontend-only; the PHPUnit baseline was not rerun for it. New frontend coverage includes badge/callout tone emission and status mappings (`BadgeTones.spec.ts`) and notification mark-all success, failure and rollback (`NotificationBell.spec.ts`). See [THEME_REFINEMENT.md](THEME_REFINEMENT.md) for the full verification record.

Historical local baselines:
- 4 December 2026: 233 PHPUnit tests / 1171 assertions (53 test files); 28 Vitest files / 230 tests.
- 28 November 2026: 224 PHPUnit tests / 1146 assertions; 28 Vitest files / 230 tests.
- 18 November 2026: 111 PHPUnit tests / 592 assertions; 25 Vitest files / 209 tests.
- 9 October 2026: 71 PHPUnit tests / 457 assertions; 14 Vitest files / 132 tests.
- 24 September 2026: 54 PHPUnit tests / 354 assertions; 37 Vitest tests.

---

## Backend Tests (PHPUnit)

**Location:** `campusdesk/tests/` (`Feature/`, `Feature/Auth/`, and `Unit/`)

**Run command:**
```bash
cd campusdesk
php artisan test
# or
composer run test   # also clears config cache first
```

### Written Feature Tests

#### `RequestTypeSeederTest.php`
Validates that `RequestTypeSeeder` persists the four canonical names, descriptions, cast `default_department_sequence` arrays, and dynamically resolved final department IDs. Runs the seeder twice to lock in idempotency.

#### `DatabaseSeederIntegrationTest.php`
Runs the complete `DatabaseSeeder` against the test database and validates reference-data relationships, records departments, 80 staff users with no Super Admin, primary department assignments, eligible students, all six seeded request states, stages/history, attachments, collection offices and pickup records, and in-app notification fixtures.

#### `SequentialRoutingBugConditionTest.php`
Tests that confirm sequential routing guards in `RequestStageController`:
- Downstream stage is not visible in queue while predecessor is in review.
- Second serial claim on the same stage returns 409.
- Claiming downstream stage before predecessor approval returns 422.

#### `SequentialRoutingPreservationTest.php`
Tests guarding correct sequential routing behavior:
- First-stage visibility and predecessor-dependent downstream queue visibility.
- Atomic stage claim, state transition, and history recording.
- Staff `myCases` and ordered `forRequest` timeline endpoints.
- Approval advancing to `forwarded` (non-final) or `ready` (final stage).
- Rejection setting request to `rejected`.

#### `SuperAdminDashboardTest.php`
Covers the Super Admin gate, reference CRUD and safe deletion, staff creation and elevation, token revocation, self/last-admin protection, profile consistency, routing-template validation, statistics, and paginated request/status-history reads.

#### `AccountDisablingTest.php`
Covers enabled and disabled login behavior, generic authentication failures, active-account middleware, immediate token/reset-token/remember-token invalidation, role authorization, self-disable protection, enabled-only Super Admin counting, idempotent disable/enable transitions, re-authentication after password rotation, safe audit values, and append-only audit-model enforcement.

#### `DemoCredentialRemediationCommandTest.php`
Covers staging-environment enforcement, dry-run immutability, known-password selection, Super Admin abort behavior, non-echoing retained-persona rotation, transactional apply behavior, random password replacement, account disablement, credential invalidation, audit creation, and second-run idempotency.

#### `AttachmentStorageTest.php`
Covers attachment-backed student request submission and storage integrity:
- Student upload creates a non-empty local-disk path and physical file.
- Owner, department-route staff, assigned handler, and Super Admin can download.
- Unrelated student and staff receive HTTP 403; missing file returns HTTP 404.
- Failed storage write rolls back request and attachment records; multi-file failure cleans up partial writes.

#### `CollectionAndNotificationTest.php`
Pins the removal of student self-collection: `PATCH`/`POST`/`PUT` to `/api/requests/{id}/collect` all return 404, the request stays `ready`, no `collected` history is written, and no pickup record exists. Also covers user-scoped notification retrieval (`GET /api/notifications`) and marking notifications as read (`PATCH /api/notifications/{id}/read`).

#### `ReopenRequestTest.php`
Covers atomic reopening of rejected requests, clearing stage assignment, restoring `pending` status, setting `is_reopened = true`, and creating audit records.

#### `BroadcastChannelAuthorizationTest.php`
Validates private broadcast channel authorization callbacks in `routes/channels.php`:
- Student authorizes own private channel `private-users.{id}`; forbidden on other users' channels.
- Staff authorizes assigned department channel `private-departments.{id}`; forbidden on unassigned department channels.
- Super Admin authorizes any department channel.
- Students forbidden on all department channels; unauthenticated requests return 401.

#### `BroadcastingRequestEventTransportTest.php`
Validates that `BroadcastingRequestEventTransport` implements `RequestEventTransport`, binds in the service container, maps channel strings to `PrivateChannel` instances, and broadcasts synchronously with generic wire event `request.event`.

#### `RequestEventOutboxTest.php`
Validates durable event recording in `request_events`:
- Request creation records `request.created` with aggregate sequence 1 and initial department/student audience.
- A staff pickup handover against a ready request's receipt records `request.status_changed` with the incremented sequence.
- Claiming a stage records `request_stage.claimed` with stage ID and claimant audience.
- Resolving and reopening requests record `request.status_changed` with sequential numbering.

#### `PublishRequestEventTest.php`
Validates after-commit queue dispatching:
- Committed request creation, status changes, and stage claims push `PublishRequestEvent` to the isolated `realtime` queue on the `database` connection.
- Rolled-back transactions queue nothing.
- Job handler publishes through `RequestEventDelivery` and updates delivery status to `published`.
- Post-commit queue dispatch failure is reported to error logging without turning the committed database mutation into a false failure.

#### `PublishRequestEventReliabilityTest.php`
Validates queue reliability configuration:
- Job implements `ShouldBeUnique` keyed by event ID with 1-hour lock.
- Configures 6 tries and exponential backoff `[1, 5, 30, 120, 600]`.
- Exhausted failure marks outbox event `failed`, sets `failed_at`, and audits truncated error summary.
- Failure callback does not overwrite an already published event.

#### `RequestEventDeliveryTest.php`
Validates delivery logic:
- Pending event is published to targeted audiences and marked `published` with attempt timestamps.
- Transport failure records sanitized, byte-bounded `last_error` and rethrows for queue retry.
- Re-publishing an already published event is an idempotent no-op.

#### `ReconcileRequestEventsCommandTest.php`
Validates the one-minute durability reconciler `realtime:reconcile`:
- Dispatches delivery jobs for orphaned `pending` events only; ignores `published` and `failed` events.
- Verifies scheduled execution `everyMinute()->withoutOverlapping()`.

#### `RetryRequestEventsCommandTest.php`
Validates the manual recovery command `realtime:retry`:
- Retrying specific event resets delivery status to `pending` and dispatches job.
- `--all` option retries all failed events.
- Rejecting retry for non-failed events.

#### `RealtimeRuntimeConfigurationTest.php`
Validates feature-flag gating (`REALTIME_DELIVERY_ENABLED`), config definition, and delivery suppression when disabled.

### Payment and Tier Tests

#### `StudentRequestTierCreationTest.php`
Covers tier resolution at submission: a single-tier type auto-resolves, a multi-tier type requires `request_type_tier_id`, a tier belonging to another request type is rejected, and the selected tier's name, fee, currency, turnaround, and priority are snapshotted onto the request.

#### `AwaitingPaymentLifecycleTest.php`
Covers the payment gate: new requests start `awaiting_payment`, are hidden from claimable staff queues, cannot be claimed, are marked not claimable in the department-admin overview, and can switch tier while unpaid.

#### `PaymentProcessingTest.php`
Covers hosted-checkout and direct-push initiation, verification moving the request to `pending` with an audit record, idempotent verification, the fake gateway's magic failure phone, and recovery from a previously failed payment when the gateway later confirms success.

#### `PaymentWebhookTest.php`
Covers the fake provider webhook syncing payment status and moving the request to `pending`.

#### `LivePaymentWebhooksTest.php`
Covers Fapshi and Notch Pay webhooks: Fapshi rejects an invalid secret and accepts a valid one with authoritative status sync, while Notch Pay verifies the HMAC signature and syncs status from the provider.

#### `FapshiGatewayTest.php` / `NotchPayGatewayTest.php`
Cover each gateway's hosted-checkout payload and headers/auth, direct-push prompt, status mapping for successful and failed states, and webhook signature verification with reference extraction.

#### `ReconcilePendingPaymentsCommandTest.php`
Covers `payments:reconcile-pending`: recent payments are skipped, eligible ones are synced from the gateway, and `--dry-run` reports without changing state.

#### `AdminRequestTypeTierTest.php` / `RequestTypeTierSeederTest.php`
`AdminRequestTypeTierTest` covers tier exposure on the public and admin reference endpoints, Super Admin tier updates, and rejection of a fee below 100 XAF. `RequestTypeTierSeederTest` verifies that `RequestTypeSeeder` creates the three transcript tiers and one `standard` tier for each other type, idempotently.

#### `ReopenTierUpgradeTest.php`
Covers reopening at the same tier (free, returns to `pending`), reopening with a higher tier (requires upgrade payment), and cancelling the upgrade to reopen at the current tier.

#### `StaffQueuePriorityOrderingTest.php`
Covers staff-queue ordering by tier priority descending, then FIFO.

### Pickup and Receipt Tests

#### `PickupLookupTest.php`
Covers lookup by printed label, bare code, or any case; the full identity, document, and payment response; indistinguishable unknown/foreign-office responses; already-collected reporting; student rejection; and the unambiguous receipt-code alphabet.

#### `PickupHandoverTest.php`
Covers a handover closing the request, duplicate-handover refusal (including the database constraint), refusal for not-ready, other-office, and student actors, required and unknown codes, and the student notification naming the office.

#### `PickupAwaitingListTest.php`
Covers the office-scoped awaiting list (oldest first), exclusion of other offices and collected requests, name-only rows that never expose the receipt code, department-admin parity, student rejection, aged-request flagging, and stable `ready_at`.

#### `PickupOverrideTest.php`
Covers collection-office-admin release without a receipt with the reason retained, Super Admin override from anywhere, refusal for another office's admin and plain staff, a required meaningful reason, collected/not-ready refusal, and visibility in the admin request detail.

#### `PickupRepointTest.php`
Covers Super Admin office reassignment with before/after audit values, the student notification naming the new office, Super-Admin-only authorization, a required reason, collected-request refusal, and lookup following the new office.

#### `PickupOfficeConfigTest.php`
Covers Super Admin configuration of the collection office and instructions, submission blocked when a type has no office, unconfigured types hidden from the public list, the office snapshot at submission surviving later configuration changes, and deletion protection for a department used as a collection office.

#### `ReceiptIssuanceTest.php`
Covers exactly one receipt on final approval, none on intermediate approval or rejection, no duplicate when a request reaches `ready` again, no observer minting for requests created already ready, the student endpoint returning the receipt, an approved request downloadable as PDF, and the label year resolved in the receipt timezone.

#### `ReceiptPdfTest.php`
Covers owner download of the default A5 PDF, A4/A6 support with unknown formats rejected, other-student forbidden and Super Admin allowed, 404 without a receipt, the JSON receipt payload (payments office and instructions), an email-sized PDF, and template content.

#### `ReceiptNotificationTest.php`
Covers the ready email carrying the receipt PDF (including the actual MIME part and a body naming the attachment), the queued job sending it, no attachment on non-ready statuses, PDF failure not blocking the email, and collected/ready notification wording naming the office and receipt.

#### `BackfillReceiptsCommandTest.php`
Covers `receipts:backfill` issuing a receipt for a ready request without one, idempotency, leaving collected requests alone, ignoring requests that never reached ready, and `--dry-run` reporting without writing.

### Authentication, Administration, and Support Tests

#### `Auth/AuthenticationTest.php`, `Auth/EmailVerificationTest.php`, `Auth/PasswordResetTest.php`, `Auth/RegistrationTest.php`
Cover login/logout (including the Sanctum token requirement), email verification, password-reset link and token handling, and student registration.

#### `DeptAdminAuthorizationTest.php` / `DeptAdminDashboardTest.php`
Cover the department-admin gate and middleware, primary-department-only stage visibility, reassigning a claimed case, and refusal to assign a still-pending stage directly.

#### `ApiExceptionHandlingTest.php`
Covers a database exception returning a clean message with no SQL leak, a generic exception returning a safe 500, and a domain HTTP exception preserving its custom message.

#### `DestructiveCommandsProhibitedTest.php`
Covers `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback`, and `db:wipe` being prohibited in staging, `migrate:fresh`/`db:wipe` being prohibited in production, and the prohibition being inactive in testing.

#### `UserFactoryTest.php`
Covers the `staff()` admin-level state (including bulk creates and create attributes), plain staff remaining null, the student state's explicit scope, default and role-driven profile creation, and no profile-spec leakage between factories.

#### `VersionEndpointTest.php`
Covers `GET /api/version` returning the baked build SHA and build time with `Cache-Control: no-store`.

#### `ExampleTest.php` (Feature and Unit)
The framework placeholders: the Feature copy asserts `GET /` returns 200, and the Unit copy asserts `true`.

---

## Frontend Tests (Vitest)

**Location:** `Frontend/src/**/__tests__/`

**Run command:**
```bash
cd Frontend
npm test           # vitest run --reporter=verbose
```

### Written Test Files

#### `echo.spec.ts`
Tests Laravel Echo configuration and Pusher setup:
- Creates default Reverb configuration with correct host, port, TLS settings, and authorizer.
- Bypasses `window.location.port` when running on Vite dev ports (5173-5179) and defaults to Reverb port 8085.
- Uses proxy port when on custom non-Vite reverse proxy.
- Sanctum authorizer dispatches `POST /broadcasting/auth` with Bearer credentials and handles errors.

#### `realtime.spec.ts`
Tests `RealtimeManager` lifecycle and invalidation handling:
- Subscribes students to `users.{id}` and staff to `users.{id}` plus assigned `departments.{id}`.
- Handles camelCase `staffProfile` property fallbacks.
- Unsubscribes and disconnects Echo on user logout.
- Dispatches typed invalidations on incoming `.request.event`.
- Deduplicates identical event IDs across multiple channels.
- Enforces per-request sequence high-watermark to discard stale or out-of-order events.
- Coalesces rapid invalidation bursts within a configurable debounce window.
- Binds Reverb reconnect handlers to trigger registered reconnect callbacks.

#### `useRealtime.spec.ts`
Tests the `useRealtime` composable:
- Registers invalidation and coalesced listeners.
- Automatically unbinds listeners when the surrounding Vue `effectScope` is disposed (component unmount).

#### `RealtimeIntegration.spec.ts`
Tests integration between real-time invalidations and UI components:
- `NotificationBell` refetches notifications upon receiving real-time invalidation.
- `useStudentRequests` refetches request collection upon receiving real-time invalidation.
- Reconnect triggers immediate refetch across loaded views.

#### `NotificationBell.spec.ts`
Ensures guests do not request protected notifications, authenticated users load them normally, loading errors provide retries, and read states update optimistically with rollback on failure.

#### `DocumentViewer.spec.ts` & `DocumentViewer.lifecycle.spec.ts`
Tests attachment viewer rendering (empty, images, PDFs, fallback) and lifecycle cleanup (canceling pending requests, revoking object URLs).

#### `StaffDashboard.preserve.spec.ts` & `StaffDashboard.resolve.spec.ts`
Tests staff resolution workflow, note validation, and claim independence.

#### `RequestTimeline.spec.ts`
Tests stage display, approved/rejected states, active stage detection, and sorting.

#### `AdminDashboard.spec.ts` & `DeptAdminDashboard.spec.ts`
Test Super Admin page separation and account management (search/filter, disable/enable, self-disable protection, reference CRUD, request history pagination) and Department Admin oversight (API-scoped lists, reassignment only to department members, eligible claiming, and load-failure recovery).

#### `Registration.spec.ts` & `BaseModal.spec.ts` & `StatusBadge.spec.ts`
Tests registration cascading dropdowns, modal focus trapping/accessibility, and status badge styling.

#### `AuthAndShell.spec.ts`
Tests the role-aware shell and authentication: most-specific student navigation highlighting, guest redirect that retains the intended destination, role navigation with a keyboard-operable mobile disclosure, logout revoking the backend token before clearing the session and preventing duplicate logout, login field submission with API validation errors, and sidebar collapse persistence.

#### `StaffDashboard.workspace.spec.ts`
Tests the split staff workspace: overview, queue, and cases on distinct URLs; queue defaulting to the primary department (including pivot-only `is_primary`); matricule search and type filters with a filtered empty state; claim confirmation, duplicate-submission prevention, and server conflicts; rejection-note requirements; approval without a note; retained notes after API failure; request detail with timeline and protected attachment metadata; and retry or legitimate empty states for both lists.

#### `StudentPages.spec.ts`
Tests student page routing and data loading: overview limited to summaries, separate list/create/detail URLs, a bookmarked detail URL loading without dashboard collections, late responses ignored on route change, skeletons then honest empty or retry states, filters/pagination, form and file validation, single submission then navigation, failed-submission retention, attachment viewing, and reopen including tier-upgrade escalation.

#### `StudentPaymentPanel.spec.ts`
Tests the payment panel: amount due with tier badge and fee instructions, hosted-checkout redirect, direct USSD push with phone validation, fake-mode simulation of success, tier switching before payment, and the upgrade top-up notice with cancellation.

#### `StudentReceipt.spec.ts`
Tests the student receipt card: pickup office, instructions, and receipt number; PDF download in the selected paper size; failed-download handling; collected handover details; never offering to mark the request collected; and guidance when no receipt exists.

#### `PickupPage.spec.ts`
Tests the staff pickup counter: typed-code lookup with owner identity, confirmation-gated handover, already-collected state, wrong-office message, awaiting list with age and revealed name, receipt code kept out of the list, and override hidden from plain staff with matricule and reason required for admins.

#### `AdminPickupActions.spec.ts`
Tests the admin request pickup actions: office and receipt number for a ready request, both actions hidden once collected, reason required before repointing, and release through the override endpoint.

#### `ThemeToggle.spec.ts` & `useTheme.spec.ts`
Test the theme menu's accessibility attributes, Light/Dark/System selection, Escape handling, DOM class and `color-scheme` updates, localStorage persistence, and system-mode resolution with `matchMedia` change tracking.

#### `BadgeTones.spec.ts`
Tests every shared badge and callout tone plus the request-status to tone mapping.

#### `TierBadge.spec.ts`
Tests XAF amount formatting and the normal, fast, and super-fast tier badge treatments.

#### `requests.spec.ts` & `error.spec.ts`
Test that request creation includes `request_type_tier_id` in both FormData and JSON payloads, and that the error utility detects or suppresses technical messages, parses validation errors, preserves safe domain messages, and handles network and timeout failures.

---

## Security Scan Tests (Python `unittest`)

The scheduled vulnerability scan delegates its decisions to
`.github/scripts/security_scan/scan.py`. That module has no third-party
dependencies, so its suite runs anywhere Python 3 is available — no Docker, AWS,
Trivy or `gh`:

```bash
python -m unittest discover -s .github/scripts/security_scan/tests -v
```

| Suite | Covers |
|---|---|
| `DockerfileMatrixTests` | `FROM` parsing, build-stage vs runtime detection, `scratch`, digest validation, cross-Dockerfile deduplication, conflicting pins |
| `ReleaseResolutionTests` | release-manifest validation, the two targets, and the rule that no registry host escapes into the matrix |
| `DriftTests` | `current`, `stale`, `unknown`, `unpinned`, and the `GITHUB_OUTPUT` contract |
| `ReportModelTests` | Trivy JSON validation, grouping, severity ordering, fingerprint stability, state-marker round trip |
| `BodyRenderingTests` | one subject body with every package, remediation per kind, and the change-comment delta |
| `ReconciliationTests` | create / unchanged / refresh / update / close rules, per-package retirement, build-stage subjects, and `report_issues=false` |
| `GhClientTests` | the real `gh` argument paths against a stub process |
| `ReportCommandTests` | the CLI end to end, including refusal to close on an untrustworthy report |

These tests run on every pull request as the `security-scan-helper` job in
`ci.yml`, and can be run locally with the command above. They guard the
reporting workflow, not application behaviour, which is why they are a separate
job from the application suites.

---

## Test Infrastructure

| Tool | Installed | Used |
|------|-----------|------|
| PHPUnit 11.x | ✅ | ✅ Backend test suite |
| Vitest 2.x | ✅ | ✅ Frontend unit tests |
| Python `unittest` (stdlib) | ✅ | ✅ Security scan helper tests |
| `@vue/test-utils` | ✅ | ✅ Component mounting in Vitest |
| jsdom | ✅ | ✅ Vitest `environment: 'jsdom'` |
| Pest | ❌ Not installed | — |
| Cypress | ❌ Not installed | — |
| Playwright | ❌ Not installed | — |

---

## Testing Coverage Summary

| Area | Coverage |
|------|----------|
| Sequential routing and serial claim conflict (backend) | ✅ Covered by feature tests; true parallel claim test remains open |
| Stage claim/resolve flow (backend) | ✅ Covered by preservation tests |
| DocumentViewer component (frontend) | ✅ Covered by unit and lifecycle tests |
| Staff resolution workspace (frontend) | ✅ Covered by unit tests |
| RequestTimeline component (frontend) | ✅ Covered by unit tests |
| Authentication flows | ✅ Covered across registration, login, logout, password reset, and active-account middleware |
| Attachment storage and authorization | ✅ Covered by `AttachmentStorageTest` |
| Student request submission & lifecycle | ✅ Covered across creation, tier selection, awaiting-payment gating, reopen (including upgrade), and staff pickup handover |
| Payments, tiers, and gateway webhooks | ✅ Covered by the payment, tier, gateway, webhook, and reconciliation suites |
| Pickup receipts and staff handover | ✅ Covered by receipt, lookup, handover, awaiting-list, override, repoint, office-config, and backfill suites |
| In-app notification system | ✅ Covered by backend controller tests and `NotificationBell.spec.ts` |
| Theme system (frontend) | ✅ Covered by `ThemeToggle.spec.ts` and `useTheme.spec.ts` |
| Real-time push & WebSocket delivery | ✅ Covered by 9 backend feature tests and 4 frontend unit/integration test suites |
| Admin endpoints & audit records | ✅ Covered across reference CRUD, user management, and administrative actions |
| Scheduled vulnerability scan (scan helper) | ✅ Covered by 46 Python tests |
| Frontend E2E | ❌ Not covered (Playwright/Cypress not installed) |
