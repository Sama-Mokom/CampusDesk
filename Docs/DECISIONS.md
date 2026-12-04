# CampusDesk — Architecture Decision Record (ADR)

**Last reviewed:** 4 December 2026

Each entry: Decision, Context, Options Considered, Decision Made, Reasoning, Consequences, Status.

---

## ADR-01: Bearer Token Auth over Sanctum SPA Cookie Mode

**Context:** Vue SPA needs to authenticate against Laravel API. Sanctum supports two modes: SPA cookie mode (session-based, requires CSRF handling and `withCredentials`) or Bearer token mode (stateless, token in `Authorization` header).

**Options considered:**
- A. Sanctum SPA cookie mode
- B. Sanctum Bearer token mode

**Decision:** Bearer token mode (B).

**Reasoning:** The backend was already built and tested end-to-end with Bearer tokens via Postman before frontend integration began. Login already returned `{ token, user }`. Switching to cookie mode would mean rebuilding what was already working. Token mode is also simpler for a single-frontend SPA.

**Consequences:** `EnsureFrontendRequestsAreStateful` middleware had to be REMOVED from `bootstrap/app.php` — it caused a redirect loop that broke CORS entirely when both were present. Frontend Axios instance uses a request interceptor to attach `Authorization: Bearer {token}` from localStorage.

**Status:** ✅ Implemented and stable.

---

## ADR-02: `status_history.changed_by` References `users.id`

**Context:** Every status transition needs to be logged with who made the change.

**Options considered:**
- A. `changed_by` → `users.id`
- B. `changed_by` → `staff_profiles.id`

**Decision:** A — `users.id`, with `nullOnDelete()`.

**Reasoning:** Both students and staff can now cause auditable transitions, including reopen. Referencing the shared user account prevents the `handled_by` (user ID) / `changed_by` (staff-profile ID) mismatch.

**Consequences:** The observer uses `Auth::id()` when an HTTP actor is available, falling back to `handled_by` in non-HTTP contexts. Parent request transitions use the authenticated user directly.

**Status:** ✅ Implemented.

---

## ADR-03: Staff Can Belong to Multiple Departments

**Context:** Modeling how staff relate to departments — one department per staff member, or many-to-many?

**Options considered:**
- A. One staff = one department (simple foreign key)
- B. Staff can belong to multiple departments (pivot table)

**Decision:** B — many-to-many via `department_staff` pivot table with an `is_primary` flag.

**Reasoning:** Real university staff often have responsibilities across multiple departments. The `is_primary` flag determines default queue view and scopes department-admin powers.

**Consequences:** Every query for "staff's departments" must go through the pivot: `$staffProfile->departments`. The seeder (`DepartmentStaffSeeder`) assigns each department one primary staff member and distributes remaining staff as secondaries.

**Status:** ✅ Implemented.

---

## ADR-04: Two-Tier Admin System (`dept_admin` / `super_admin`) via `staff_profiles.admin_level`

**Context:** Need to model administrative privilege levels.

**Options considered:**
- A. Separate `Admin` role entirely, disconnected from staff
- B. Staff can be elevated to admin (single flag)
- C. Multiple admin levels stored on `staff_profiles`

**Decision:** C — `admin_level` nullable enum column on `staff_profiles`: `null` (plain staff), `dept_admin`, `super_admin`.

**Reasoning:** Admins are always staff first. A nullable enum avoids restructuring the whole record when someone is elevated.

**Consequences:** All admin authorization checks must check both `role === 'staff'` AND `admin_level`. Gates encode this compound check. The seeder auto-elevates each department's primary staff to `dept_admin`.

**Status:** Data model and both admin API route groups are implemented. Department-admin scope follows the primary department; Super Admin management uses `/api/admin`.

---

## ADR-05: Stage Claiming — "Any Staff Can Pick Up, But Then It Gets Locked to Them"

**Context:** How does stage assignment work when multiple staff can belong to the same department?

**Options considered:**
- A. Any staff can act on any stage at any time (no locking)
- B. Stage must be explicitly assigned by admin
- C. Any staff can pick up (claim) an unclaimed stage, which then locks it to them

**Decision:** C.

**Reasoning:** Mirrors a real physical queue — first to pick up a ticket owns it.

**Consequences:** Required careful concurrency handling. This led to the multi-claim concurrency bug where Stage 2 was claimable before Stage 1 was approved. Fixed with:
1. SQL-level `whereExists` predecessor check in the queue query
2. `DB::transaction()` + `lockForUpdate()` in `claim()`

PHPUnit tests in `SequentialRoutingPreservationTest` and `SequentialRoutingBugConditionTest` lock this behaviour in.

**Status:** ✅ Implemented, concurrency-safe. Tests written.

---

## ADR-06: Rejected Requests Are Closed But Reopenable (Not Editable In-Place)

**Context:** What happens when a request is rejected?

**Options considered:**
- A. Rejected requests are permanently closed
- B. Student can revise and resubmit the same request
- C. Request is closed but student can reopen it at the rejected stage

**Decision:** C.

**Reasoning:** Explicit decision from the developer: "It is closed completely but the student can reopen it." Editing in place would corrupt the original rejection's audit trail.

**Consequences:** Reopening is atomic: it restores the single rejected stage to `pending`, clears `handled_by` to requeue it, preserves `staff_note`, sets the request to `pending` with `is_reopened = true`, and records stage and parent audit events. It is available to the owning student and super admins.

**Status:** ✅ Implemented.

---

## ADR-07: Request Types Support Symbolic Department Tokens

**Context:** `default_department_sequence` needs to handle cases where the routing depends on the specific requesting student (e.g. "their own department").

**Options considered:**
- A. Always store raw department IDs
- B. Support symbolic tokens (`STUDENT_DEPARTMENT`, `FACULTY_RECORDS`) resolved per-student at request-creation time

**Decision:** B — hybrid sequences with symbolic tokens and literal IDs.

**Reasoning:** A request type like "Official Transcript" must route through "the student's own department" — this varies per student. Symbolic tokens let one `request_types` row serve all students.

**Consequences:** `resolveSequence()` in `RequestController` maps:
- `"STUDENT_DEPARTMENT"` → `$profile->department_id`
- `"FACULTY_RECORDS"` → `Department::where('faculty_id', ...)->where('type', 'records')->first()`
- Integer → used as-is

`StageGenerationService` provides the canonical, service-level implementation of the same logic. The `departments.type` column (confirmed present via migration) is what `FACULTY_RECORDS` resolution depends on.

**Current implementation:** `StageGenerationService::resolveSequence()` is the canonical implementation and is injected into `RequestController::store()`.

**Status:** ✅ VERIFIED and implemented. `departments.type` column confirmed to exist.

---

## ADR-08: File Attachments Served Through a Protected Controller, Not Public Storage

**Context:** Uploaded documents need to be viewable client-side without being publicly accessible.

**Options considered:**
- A. Store in `storage/app/public/`, symlink, serve as static files
- B. Store on Laravel's private local disk, serve through an authenticated controller

**Decision:** B.

**Reasoning:** Attachments contain sensitive academic records. A university document system should not expose them via guessable public URLs.

**Consequences:** Files live under `storage/app/private/attachments/`. `AttachmentController::show()` permits the owning student, a Super Admin, an assigned handler, or staff in a department on the request route, then streams from the explicit local disk. Frontend cannot use plain `<img src>` or `<iframe src>` with a Bearer token — instead it fetches as a blob via Axios and creates a temporary `URL.createObjectURL()` for display. Staging must initialize the named volume for `www-data` before backend/worker startup, and failed writes must abort and clean up rather than create attachment rows.

**Status:** ✅ Implemented and verified. `DocumentViewer.vue` unit tests cover display behavior; `AttachmentStorageTest` covers storage success/failure, cleanup, missing files, and role-scoped access. Staging upload/download was functionally verified on 2 October 2026.

---

## ADR-09: Frontend State Management — No Pinia/Vuex, Composable Pattern Instead

**Context:** Vue SPA needs shared/global state for auth (current user, token).

**Options considered:**
- A. Pinia (Vue's recommended state library)
- B. Vuex (legacy)
- C. Custom composable with module-level refs

**Decision:** C — `useAuth.ts` composable with a module-level `ref<User | null>`.

**Reasoning:** The application uses a small module-level composable for real auth state, backed by `localStorage` for persistence, without introducing a global store dependency.

**Consequences:** Simpler dependency footprint. Less scalable than Pinia if the admin dashboards introduce significant shared state.

**Status:** ✅ Implemented and working.

---

## ADR-10: API Resources Use `whenLoaded()` for Conditional Relationship Exposure

**Context:** API Resources need to expose relationships conditionally to avoid N+1 queries.

**Decision:** Use Laravel's `whenLoaded()` on all relationship fields, and have controllers explicitly eager-load only what's needed per endpoint.

**Consequences:** `RequestResource`, `RequestStageResource`, and `UserResource` all use `whenLoaded()`. Controllers call `->with([...])` with different relationship sets depending on the endpoint (list vs. detail). Frontend code assumes the fields it expects are present for a given call — this creates a soft coupling.

**Status:** ✅ Implemented.

---

## ADR-11: Automated Seeder Suite with Parsed University Data

**Context:** Initial development used manually-created Tinker commands to seed staff and test data. As the data model grew more complex (27 migrations at the time, `departments.type`, programmes with `department_id`, matricule prefixes on faculties), manual seeding became impractical and fragile.

**Decision:** Build a comprehensive, fully-automated seeder suite driven by a parsed University of Buea faculty/department/programme data markdown file.

**Reasoning:** Reproducible, realistic test data that mirrors the actual target university's structure is more useful for testing the routing logic (which depends on faculty/department relationships) than toy data. Parsing from a structured document also catches structural assumptions in the code (e.g. that every faculty has a records department).

**Consequences:** `php artisan migrate:fresh --seed` now produces a complete dataset including ~80 staff, students in every department, and all department-staff assignments. Super admin accounts must still be created manually via Tinker (never seeded — by design).

**Implementation:** `FacultyMarkdownParser`, `FacultyMatriculeMapper`, `DepartmentTypeMapper`, `StudentDistributionHelper` in `database/seeders/Support/`. `UserFactory` handles profile creation with proper matricule generation.

**Status:** ✅ Implemented and working.

---

## ADR-12: Real-time Invalidation & Push Delivery via Outbox Pattern, Laravel Reverb, and Laravel Echo

**Context:** As users interact with requests across different departments, clients need real-time updates when a request is submitted, claimed, approved, rejected, reassigned, or reopened, without polling the server constantly and without risking dual-write inconsistencies between database transactions and WebSocket broadcasting.

**Options considered:**
- A. Client-side HTTP polling every N seconds.
- B. Synchronous WebSocket broadcasting inside controller HTTP requests (`broadcast(new RequestUpdated())`).
- C. Transactional Outbox pattern (`request_events` table) with asynchronous publishing via a dedicated queue worker, Laravel Reverb WebSockets, and client-side invalidation via Laravel Echo.

**Decision:** C — Transactional Outbox pattern with asynchronous delivery and client-side invalidation.

**Reasoning:**
1. **Transactional Safety:** Direct broadcasts during HTTP execution can broadcast events for transactions that subsequently roll back, or fail silently if the WebSocket daemon is temporarily unreachable. Storing an outbox record (`request_events`) within the same database transaction guarantees at-least-once persistence.
2. **Decoupled Asynchronous Transport:** Event dispatching is offloaded to a dedicated `realtime` queue worker running `PublishRequestEvent`. HTTP responses remain instantaneous.
3. **Reconciliation & Resilience:** The `realtime:reconcile` scheduled console command (running every minute, `routes/console.php`) scans for any stranded or un-broadcast events, guaranteeing reliability even through worker crashes or network interruptions.
4. **Data Privacy (Invalidate-and-Refetch):** Broadcast envelopes contain only aggregate metadata (`event_id`, `event_name`, `request_id`, `aggregate_sequence`, `occurred_at`, and the event's ID-only payload). No student Personally Identifiable Information (PII) or internal staff notes travel over WebSockets. The client's `realtime.ts` receives the event and triggers targeted, authenticated REST refetches.

**Consequences:**
- Added `request_events` table with unique constraint `(request_id, aggregate_sequence)`.
- Added Laravel Reverb server, a dedicated `realtime` database queue worker, and a console scheduler to the application and Docker Compose topology (expanding it to 7 services).
- Added `routes/channels.php` private channel authorizations for `users.{id}` and `departments.{id}` (subscribed by Echo as `private-users.{id}` / `private-departments.{id}`) with Sanctum Bearer token integration.
- Frontend integrated Laravel Echo and Pusher JS with connection lifecycle management and automatic fallback refetching on reconnection.

**Status:** ✅ Implemented, optimized, verified. Suite at 4 December 2026: 233 backend tests / 1171 assertions and 230 frontend tests.

---

## ADR-13: Defense-in-Depth Error Handling, Sanitization, and Diagnostic Logging

**Context:** During development, an unhandled database query exception (`QueryException`: missing `payments` table) returned a raw SQL error containing table names, SQL queries, host, and port directly in the HTTP 500 response. The frontend composable extracted `data.message` and displayed the raw SQL error string directly in the UI banner. Raw technical errors pose a security risk (information disclosure) and present a poor user experience.

**Options considered:**
- A. Rely solely on Laravel's `APP_DEBUG=false` in production.
- B. Patch each frontend component individually to catch and format errors.
- C. Defense-in-depth architecture: Global exception rendering boundary in backend (`bootstrap/app.php`) + unified frontend error parser (`src/utils/error.ts`) with diagnostic `console.error` logging.

**Decision:** C — Full-stack defense-in-depth architecture.

**Reasoning:**
1. **Security & Information Leakage Prevention:** Even in local development or staging environments (`APP_DEBUG=true`), API routes must never leak database structure, SQL statements, credentials, or file paths over HTTP JSON responses.
2. **User Experience:** End users must see courteous, human-friendly, and actionable feedback in alert banners (e.g. *"Your requests could not be loaded. Please try again."*), while preserving legitimate domain messages (401, 403, 404, 409, 422).
3. **Developer Diagnostics:** Developers still need full visibility. Technical errors are logged to `laravel.log` on the backend and output to `console.error` on the frontend with HTTP status, URL, method, and raw payload.
4. **Code Quality & Maintainability:** Replaced 5 duplicated message-extraction helpers across the codebase with a single centralized engine (`parseApiError`).

**Consequences:**
- Added custom exception renderers in `campusdesk/bootstrap/app.php` for `QueryException`, `PDOException`, and unhandled 500 `Throwable`s on API requests.
- Created `Frontend/src/utils/error.ts` with `parseApiError()` and `isTechnicalMessage()` heuristic detector.
- Re-routed composable helpers (`studentApiMessage`, `message`) and component catch blocks through `parseApiError`.
- Created backend feature tests (`ApiExceptionHandlingTest.php`) and frontend unit tests (`error.spec.ts`).

**Status:** ✅ Implemented and verified. Suite at 4 December 2026: 233 backend tests / 1171 assertions and 230 frontend tests.

---

## ADR-14: Semantic CSS Colour Tokens with a Class-Based Dark Theme

**Context:** The Vue frontend mixed raw Tailwind palette utilities with light/dark pairs (`bg-white dark:bg-slate-900`) and component-level CSS. The dark theme existed only partially: 785 raw colour utilities remained in 33 application `.vue` files (790 including test assertions), several surfaces stayed light in dark mode, and muted text, placeholders and input borders failed WCAG AA. The brief required one token set, one dark mechanism and no raw themeable colours in components.

**Options considered:**
- A. Keep paired light/dark utility classes and patch individual screens.
- B. Define semantic CSS custom properties on `:root`/`.dark`, map them into Tailwind, and consume only those tokens.
- C. Adopt a component library theme or CSS-in-JS system.

**Decision:** B — semantic CSS variables in `Frontend/src/style.css`, exposed through `tailwind.config.js` aliases (`surface`, `heading`, `muted`, `accent-soft`, `status-*`, `inverse-*`). Dark mode uses the existing `.dark` class on `<html>`.

**Reasoning:** A single token layer makes both themes use the same names, keeps the existing Tailwind stack and CSS architecture, avoids a new dependency, and makes the audit objective (zero raw palette utilities). The existing mechanism and class name were retained to avoid a migration and a flash risk. `tailwind.config.ts` was reduced to a re-export of the JS config so two copies cannot drift.

**Consequences:**
- Light values were adjusted where the old palette failed contrast: muted/placeholder `#586777`, input border `#7b8a9e`, warning/orange text darkened, accent hover `#075985`.
- Tailwind component-layer classes that are selected at runtime must be written as literal class strings; dynamic ``badge-${tone}`` interpolation is purged. `AppBadge` and `AppCallout` therefore use literal tone maps.
- Semantic token classes are not used inside scoped `@apply`; scoped styles use `var(--token)` so a stale Tailwind config cannot break compilation.
- Opacity modifiers are not applied to `var()` colours; alpha variants are explicit tokens.
- Verification: 0 raw colour utilities in components, 0 contrast failures, 0 axe violations; the frontend suite passed (230 Vitest tests at 4 December 2026). See [THEME_REFINEMENT.md](THEME_REFINEMENT.md).

**Status:** ✅ Implemented and verified (18 November 2026); merged to `development` in PR #27 (commit `a73ec77`).

---

## ADR-15: One Persisted Light/Dark/System Theme Toggle

**Context:** The student header previously showed a moon icon and the admin header a monitor icon, implying two behaviours. The app needed one control for every role, a System option, persistence and no flash of the wrong theme.

**Options considered:**
- A. Keep the two icon controls and make them both binary toggles.
- B. Use one accessible dropdown with Light, Dark and System, persist the choice, apply it before paint and listen to media-query changes.
- C. Follow the operating-system preference only, with no user choice.

**Decision:** B — one `ThemeToggle` component (renamed from `ThemeSwitcher`) used in every authenticated header and on auth pages. It stores `light`, `dark` or `system` under `campusdesk_theme` (the existing key), defaults to `system`, provides sun/moon/monitor icons, `aria-haspopup`/`aria-expanded`/`aria-checked`, keyboard navigation and outside-click dismissal.

**Reasoning:** This matches the product requirement, keeps the existing storage key so saved preferences survive, and uses the existing `.dark` class and inline `<head>` script. The component has no Axios or store dependency and is tested in isolation.

**Consequences:**
- `Frontend/index.html` and `useTheme.ts` both encode the storage key, class name and theme-colour meta values; they must be kept in sync.
- The meta `theme-color` values remain hardcoded because a meta tag cannot resolve a CSS custom property.
- System mode updates live via `matchMedia('(prefers-color-scheme: dark)')`.
- The pre-paint script blocks first paint only long enough to set the class; no Vue mount is required to avoid the flash.

**Status:** ✅ Implemented and verified; Light/Dark/System, persistence, live System changes and pre-paint application checked in headless Chrome.

---

## ADR-16: Mark All Notifications Read via Frontend Fan-Out

**Context:** Notifications could only be marked read one at a time. Users with several unread items needed a quick “mark all” action, but the backend was out of scope and only exposes `PATCH /api/notifications/{id}/read`.

**Options considered:**
- A. Add a bulk `PATCH /notifications/read-all` endpoint and make one atomic server call.
- B. Reuse the existing per-notification endpoint from the client with `Promise.allSettled`, optimistic updates and per-row rollback.
- C. Mark all items read only in local state without persisting.

**Decision:** B for this iteration. A is documented as the preferred future change if inbox sizes grow or the API can be extended.

**Reasoning:** B needs no backend or permission change, uses the already verified read endpoint, and gives immediate UI feedback. `Promise.allSettled` prevents one failure from discarding successful reads, and only failed rows are reverted. A visible error is shown for partial failure and success is announced through a `role="status"` element.

**Consequences:**
- One PATCH request per unread notification; the operation is not atomic and can be slow against a serialised development server.
- Successful and failed rows can diverge; the server remains authoritative on refresh.
- A real-time invalidation arriving during the action can race the local snapshot; the next refresh corrects it.
- The action is hidden when the count is zero and disabled while loading or another read is in progress.
- Moving to option A later should add feature tests for ownership scoping, idempotency and an authoritative unread count.

**Status:** ✅ Implemented and verified with success, partial-failure and rollback tests (18 November 2026).

---

## ADR-17: Pickup Receipts Gate Collection, and Staff Are the Only Ones Who Can Close a Request

**Context:** Requests reached `collected` through a student-initiated `PATCH /requests/{id}/collect`. The system recorded no artifact and no handover, so any student could present themselves at an office and claim any ready document, and nothing afterwards could contradict the claim.

**Options considered:**
- A. Keep student self-attestation and add a printable receipt as a courtesy.
- B. Require a receipt, but let the student close the request once they have it.
- C. Mint a receipt at `ready`, verify its code at the counter, and make the staff handover the only path to `collected`.

**Decision:** C.

**Reasoning:** A receipt nobody checks is decoration; A and B leave the trust problem intact. The control that actually matters is the recorded handover — who released which document, to which request, and when. The receipt is the artifact that carries the request from the student's phone to the counter, not the thing that protects it: a forged PDF holding a real, unconsumed code is indistinguishable from a genuine one, so the effort belongs in the department-scoped lookup, the uniqueness of the code, and the handover record.

**Consequences:**
- `receipts` (one per request, unique `request_id`, unique six-character `code`) and `pickup_records` (unique `request_id`) are additive tables.
- The printed label is derived (`CD-{year}-{code}`), not stored, so one fact lives in one column and the part staff type is the part that is unique.
- Receipts are minted by `RequestReceiptObserver` on the `ready` transition, so every path to `ready` — controller, seeder, backfill — goes through one choke point. Mass updates bypass model events and would skip it.
- The lookup is scoped to the verifier's departments and returns the same 404 for someone else's code as for an unknown one, so it cannot enumerate other offices' requests.
- The awaiting-pickup list is read-only. A release action on a list would make the receipt optional, because "find the row, click release" is faster than "ask for the receipt".
- Releasing without a receipt is possible only for the collection office's administrator or a Super Admin, with a reason, and it is recorded.
- Requests collected before this change have no pickup record and are deliberately not backfilled — inventing an authorisation that never happened would corrupt the audit trail. `receipts:backfill` covers only requests still `ready`.
- The receipt PDF must stay small enough to survive a mail server. dompdf embeds font families unless subsetting is enabled, which produced a 1.1 MB one-page receipt that a sandbox silently dropped while the email body still claimed an attachment. Subsetting keeps it near 32 KB, and a size guard test enforces the ceiling.

**Status:** ✅ Implemented (28 November 2026); merged to `development` in PR #58 (29 November 2026).

---

## ADR-18: Scheduled Vulnerability Scanning Reports Through Issues, Not the Release Gate

**Context:** Base images are pinned by digest, so the OS packages inside them cannot change until someone rebuilds against a newer base. Trivy already runs in `ci.yml`, but only when a pull request builds an image or a `development` push publishes one. A CVE fixed upstream can therefore sit frozen in a pin until the next unrelated pull request happens to run the gate — which is how the `libxml2` advisories surfaced. The scan has to answer a different question from the gate: *what changed upstream since we last built?*

**Options considered:**
- A. Add a scheduled trigger to `ci.yml` and let the existing gate fail the scheduled run.
- B. Add a separate scheduled workflow that reports into GitHub Issues and never fails on findings.
- C. Rely on Dependabot alerts and delegate triage to a third-party scanning service.

**Decision:** B — [`.github/workflows/security-scan.yml`](../.github/workflows/security-scan.yml) scans three surfaces daily (the deployed digests, the upstream base tags, and the two lockfiles) and files one deduplicated issue per subject, with a table of every package in it. A small standard-library Python helper, [`.github/scripts/security_scan/scan.py`](../.github/scripts/security_scan/scan.py), owns the decisions, and its suite runs without Docker, AWS, Trivy or network.

**Reasoning:** A conflates two different failure modes. A gate blocks a release because the artifact is unacceptable; a schedule reports because the world moved. Making the schedule red for a finding would either block nothing useful or teach everyone to ignore the run, and the pressure would land on weakening the gate. B keeps the gate exactly as it is, gives a permanent searchable record without a new secret or external service, and its dedupe and auto-close rules keep the open-issue list equal to the current finding set rather than a growing log.

C does not solve the problem that produced the incident. Dependabot's docker ecosystem opens digest bumps but does not read what is inside the pinned image, so an advisory fixed upstream in a base that has not republished stays invisible. Dependabot stays the remediation path — it opens the same bump the issue recommends — not the detection path.

The reconciliation rules are the part most likely to cause noise or lose a finding: stable titles, a fingerprint over the advisory ids and versions, a comment only on change, a close only on a clean scan. That is why they live in a tested module instead of an inline shell block; the alternative is debugging cron-driven issue spam.

**Consequences:**
- Three new pieces: the workflow, the `security-scan` label it creates on first use, and the helper plus its 46 tests — and the tests run on every pull request as the `security-scan-helper` job in `ci.yml`.
- The job reuses the release-scan OIDC role and therefore needs `ssm:GetParameter` on `/campusdesk/staging/*` and `/campusdesk/releases/*` in addition to ECR pull access.
- Tier 1 fails loudly when `/campusdesk/staging/last-deployed-sha` or its release manifest is missing. Images are tagged by commit SHA, so "newest in ECR" is only approximately what is running.
- The base-image matrix is derived from the `FROM` lines at run time. Adding a base adds a row; pinning one tag two different ways fails the plan job.
- Findings never fail a run (`exit-code: '0'`). A red run now means the scan could not run, which is a different alert with a different owner.
- Scheduled workflows only run from the default branch and GitHub disables them after 60 days of repository inactivity; the dispatch trigger exists for both reasons.
- SARIF upload, external alerting, suppression lists and automatic remediation remain out of scope, so nothing here changes how a release is blocked.

**Status:** ✅ Implemented (29 November 2026); merged to `development` on 3 December 2026 (PR #125). The workflow has run in production; it now files one issue per subject rather than per package (see [SECURITY.md](SECURITY.md)).

---

## ADR-19: Fee Tiers and a Provider-Agnostic Mobile-Money Gate Before the Queue

**Context:** Request types need different processing speeds at different prices, and students pay in Cameroon by MTN or Orange mobile money. The original lifecycle admitted a submitted request straight into staff queues at no cost. A paid request must not be visible to staff until the money is confirmed, and the gateway is not fixed: the project needed a real provider integration without making the domain depend on one vendor's API or on network access during tests.

**Options considered:**
- A. Keep requests free and first-come-first-served, with no payment records.
- B. Hard-code one mobile-money provider and call its API from the request controller.
- C. Model priced tiers in `request_type_tiers`, create a `payments` row per attempt through a `PaymentGatewayInterface` with `fake`, `fapshi` and `notchpay` drivers, and gate queue admission on an `awaiting_payment` request status resolved by provider-authenticated webhooks plus polling reconciliation.

**Decision:** C.

**Reasoning:** A priced tier is data, not code: fee, currency, turnaround and queue priority live in `request_type_tiers` and are snapshotted onto the request at submission, so later edits never rewrite an in-flight request. The gateway interface keeps provider quirks (Fapshi's `apiuser`/`apikey` headers and shared-secret webhook header, Notch Pay's HMAC-SHA256 signature) outside `PaymentService`. The `fake` driver makes the whole lifecycle testable without network access, including deterministic failure paths. `awaiting_payment` is the gate: the queue query excludes it and `claim()` rejects it with 422, so no staff member can start work on an unpaid request. Payments are recorded in whole XAF integers; `amountDue()` is the target tier fee minus `amount_paid`, which makes a reopen-with-upgrade a top-up rather than a second full charge. `syncStatus()` locks the payment and request rows and is idempotent, so a webhook and a reconciliation poll can race without double-crediting.

**Consequences:**
- Added `request_type_tiers`, `payments`, and the tier/fee/SLA snapshot columns on `requests` (`2026_10_23_000001`–`000004`).
- Payments use `external_id` (ULID) as the client/provider reference; `provider_transaction_id` holds the gateway reference. `(provider, provider_transaction_id)` is unique.
- Webhooks are public but throttled (`POST /api/webhooks/payments/{provider}`, 120/min) and must pass the driver's `verifyWebhookSignature()`; the fake driver always passes, which is safe only because it is the default in local/testing.
- `payments:reconcile-pending` runs every five minutes for payments older than 90 seconds and younger than 24 hours, and refreshes status from the provider.
- Switching tiers while awaiting payment is a separate operation (`PATCH /api/requests/{docRequest}/tier`); it marks active pending/processing payments `expired` and either updates the initial snapshot or sets `pending_upgrade_tier_id`.
- The student UI is [`StudentPaymentPanel.vue`](../Frontend/src/components/student/StudentPaymentPanel.vue); hosted checkout returns to the request page, and direct push collects phone and method.
- The webhook route is necessarily unauthenticated; it relies on the provider secret, the unique reference lookup, and idempotent synchronisation rather than on Sanctum.

**Status:** ✅ Implemented and verified. Tier catalogue merged 26 October 2026 (PR #24); the payment gate merged 28 October 2026 (PR #25); the Fapshi and Notch Pay drivers, webhooks and reconciliation merged 6 November 2026 (PR #26). Covered by `AwaitingPaymentLifecycleTest`, `PaymentProcessingTest`, `PaymentWebhookTest`, `LivePaymentWebhooksTest`, `FapshiGatewayTest`, `NotchPayGatewayTest`, `ReconcilePendingPaymentsCommandTest` and `ReopenTierUpgradeTest`.
