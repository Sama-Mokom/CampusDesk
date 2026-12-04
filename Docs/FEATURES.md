# CampusDesk — Features & Implementation Status

**Last reviewed:** 4 December 2026

Status legend: ✅ IMPLEMENTED · 🟡 PARTIALLY IMPLEMENTED · ❌ PLANNED/TODO

---

## Feature 0: Pickup Receipt & Recorded Handover ✅ IMPLEMENTED

**Purpose:** Make collection a controlled, auditable handover instead of a student's
unverified claim. Before this, `PATCH /api/requests/{id}/collect` let a student close their
own request, so nothing recorded that a document actually left an office, or to whom.

**Actors:** Student, collection-desk staff, Super Admin.

**Main flow:**
1. Staff resolve the final processing stage; the request becomes `ready`.
2. `RequestReceiptObserver` calls `ReceiptIssuer`, which mints exactly one receipt with a six-character Crockford base32 code (`0123456789ABCDEFGHJKMNPQRSTVWXYZ`, so no `I`, `L`, `O`, `U`). The printed number is `{prefix}-{issue year}-{code}`, e.g. `CD-2026-4F7QK2`.
3. The student is notified in-app and by email **with the A5 receipt PDF attached**, and can
   download A5/A4/A6 from the request page indefinitely.
4. The student — or a representative holding the receipt and a photocopy of the student ID —
   presents it at the collection office named on the receipt.
5. Staff type the code. The lookup normalises case, dashes and prefix, then applies a
   department scope: another office's code returns the same 404 as an unknown one.
6. Staff compare the matricule with the physical ID and press **Hand over document**.
7. That action — and only that action — writes `pickup_records`, sets `collected`, records
   `status_history`, emits the outbox event and notifies the student.

**Configuration:** Super Admin sets the collection office and free-text collection
instructions per request type. The office is snapshotted onto each request at submission, so
reconfiguring a type never moves a document already in flight; moving one request is a
separate audited action.

**Exceptions:** An administrator of the collection office (or a Super Admin) can release a
document without a receipt, with a mandatory reason, recorded as an override. The
awaiting-pickup list is read-only for ordinary staff so the receipt cannot be bypassed by
releasing from a list.

**Not included:** QR/camera scanning, receipt expiry, abandonment state, matricule search for
pickup staff, refunds, student photographs, an office directory, SMS, public verification,
code regeneration, multi-copy quantities, appointments, thermal printing.

---

## Feature 1: Student Registration ✅ IMPLEMENTED

**Purpose:** Allow a new student to create an account tied to their academic identity.

**Actors:** Prospective student (unauthenticated)

**Main flow:**
1. Student visits `/register`
2. Frontend loads faculties, departments, and programmes via `GET /api/faculties`, `/departments`, and `/programmes` on mount
3. Student fills form: name, email, password, matricule, faculty, department filtered by faculty, programme filtered by department, and level
4. Frontend submits `POST /api/register` with `password_confirmation` duplicated from `password`
5. Backend validates all fields, creates `User` (role=student) + `StudentProfile`
6. Backend returns `{ token, user }` with nested `student_profile`
7. Frontend stores token + user in localStorage via `useAuth().setUser()`
8. Frontend redirects to `/student`

**Validation:**
- Email: unique, lowercase
- Matricule: unique in `student_profiles`
- Faculty/department/programme IDs: must exist
- Level: one of `100`, `200`, `300`, `400`, `500`, `600` (no `L` prefix)
- Password: confirmed

**Type alignment:** The frontend and backend both use level values `'100'` through `'600'`; programmes are filtered by the selected department and submit the existing `department_id` contract.

**Database interactions:** INSERT into `users`, INSERT into `student_profiles`.

---

## Feature 2: Login (Student & Staff) ✅ IMPLEMENTED

**Purpose:** Authenticate any user and issue a Bearer token.

**Actors:** Student, Staff (plain), Dept Admin, Super Admin (all use the same login form/endpoint)

**Main flow:**
1. User submits email + password to `LoginView.vue`
2. `POST /api/login`
3. Backend validates credentials (which require `disabled_at = null`), issues Sanctum token via `createToken()`
4. Backend returns `{ token, user }` — `user` includes nested `student_profile` OR `staff_profile` depending on role
5. Frontend stores token + user
6. Frontend redirects based on role:
   - `role === 'student'` → `/student`
   - `role === 'staff'`, `admin_level === null` → `/staff`
   - `admin_level === 'dept_admin'` → `/dept-admin`
   - `admin_level === 'super_admin'` → `/admin`

**Disablement:** a disabled account (`users.disabled_at` non-null) cannot log in at all — the credential attempt includes `disabled_at = null` and fails with the generic `auth.failed` message. An existing token stops working immediately: `active_account` returns **401** with `{"message":"Unauthenticated.","code":"ACCOUNT_DISABLED"}`.

**Database interactions:** SELECT on `users`, INSERT into `personal_access_tokens` (Sanctum).

---

## Feature 3: Submit Document Request ✅ IMPLEMENTED

**Purpose:** Student initiates a document request that will flow through one or more departments once the processing fee is paid.

**Actors:** Student

**Main flow:**
1. Student selects a request type from the dropdown (populated from `GET /api/request-types`, which omits types without a collection office) and a processing tier from that type's active `tiers`.
2. Student writes description, optionally attaches files (PDF/DOCX/JPG/PNG, max 5 MB each).
3. Frontend submits `POST /api/requests` as `multipart/form-data` (if files) or JSON, with `request_type_tier_id`.
4. Backend, in a DB transaction:
   - `StoreRequestRequest` validates the tier belongs to the type's active tiers (required when the type has more than one active tier) and validates files.
   - `RequestCreationService` refuses a type with no pickup office, resolves the tier (or creates the default `standard` tier for a legacy type with none), snapshots the tier (`tier_name_snapshot`, `fee_amount`, `amount_paid = 0`, `currency`, `turnaround_days_snapshot`, `tier_priority`) and the pickup office (`pickup_department_id`, `pickup_office_name_snapshot`), and creates the `requests` row with **status `awaiting_payment`**.
   - `StageGenerationService` resolves `request_type.default_department_sequence` and creates one ordered `request_stages` row per department, all `pending`.
   - The service creates the initial `status_history` entry (`old_status: null`, `new_status: awaiting_payment`, `changed_by: null`).
   - The controller stores uploaded files through the explicit private local disk and creates `attachments` rows only after successful writes.
   - On storage/transaction failure, metadata rolls back and files already written by that request are removed.
   - `RequestEventRecorder` persists a `request.created` event in the `request_events` outbox and queues `PublishRequestEvent` after commit.
5. Backend returns **201** with the full created request, including `amount_due` and `pickup_office`, plus nested `stages`, `attachments` and `status_history`.

**Seeded request types and default tiers** (`RequestTypeSeeder`):
- Transcript Request (`STUDENT_DEPARTMENT` → `FACULTY_RECORDS` → TRD), with `Normal Mode` 1,000 XAF / 14 days, `Fast Mode` 2,500 XAF / 7 days, `Super Fast Mode` 5,000 XAF / 3 days.
- Attestation of Enrollment (`STUDENT_DEPARTMENT` → `FACULTY_RECORDS` → AOE) with a single `Standard` tier, 2,000 XAF / 3 days.
- Attestation of Completion of Degree (`STUDENT_DEPARTMENT` → `FACULTY_RECORDS` → AOC), `Standard` 2,000 XAF.
- Correction of Transcript (`STUDENT_DEPARTMENT` → `FACULTY_RECORDS` → TRD), `Standard` 2,000 XAF.

**Payment gate:** because submission ends in `awaiting_payment`, the request is hidden from the staff claim queue and cannot be claimed until `POST /api/requests/{id}/payments` succeeds and verification moves it to `pending` (Feature 11).

**Database interactions:** INSERT `requests` (including tier and pickup snapshots), INSERT `attachments` (0+), INSERT `request_stages` (1+), INSERT `status_history` (1), INSERT `request_events` (1).

---

## Feature 4: Track Request Status (Student Pages) ✅ IMPLEMENTED

**Purpose:** Student views all their requests and drills into detail for any one of them.

**Actors:** Student

**Main flow:**
1. `/student` loads summary metrics and recent requests; `/student/requests` loads the request collection.
2. `/student/requests/new` loads request types (with their active tiers and fees) and submits the request form.
3. `/student/requests/{id}` calls `GET /api/requests/{id}` directly, so details can be bookmarked or refreshed.
4. The detail page shows description, status, tier/fee, reopened state, protected attachments, ordered stage timeline, handler/note data, payments, and status history.
5. While `awaiting_payment`, `StudentPaymentPanel` offers hosted checkout or direct mobile-money push, tier switching, and (for a reopened upgrade) cancelling the upgrade.
6. If status is `rejected`, a "Reopen request" action calls the backend; the student may reopen free at the same tier or choose a higher tier, which moves the request to `awaiting_payment` for the top-up.
7. If status is `ready` or `collected`, `StudentReceiptCard` shows the collection office, instructions, receipt number, A5/A4/A6 download and — after handover — the collection date. There is **no student "mark collected" button**; collection is recorded by staff.
8. Detail page listens for real-time WebSocket invalidations and automatically refetches when updates occur.

**Database interactions:** SELECT `requests` with eager-loaded `requestType.activeTiers`, `attachments`, `requestStages.department`, `statusHistories`, `payments`, `pendingUpgradeTier`, `receipt`, `pickupRecord`.

---

## Feature 5: Staff Queue & Claim ✅ IMPLEMENTED

**Purpose:** Staff see requests waiting for action in their department(s) and claim them.

**Actors:** Staff (any admin_level, including admins)

**Main flow:**
1. Staff dashboard loads: `GET /api/stages` (unclaimed queue) and `GET /api/stages/my-cases` (active claims) in parallel.
2. Queue shows only actionable stages — a stage appears only if it is `pending`/unclaimed, the parent request is not `awaiting_payment`, `draft` or `rejected`, and it is the first in its sequence OR its predecessor has `status = approved` (SQL-level `whereExists` filter). Ordering is `tier_priority` descending (paid priority tiers first), then `created_at` ascending.
3. Staff clicks "Pick Up" → `POST /api/requests/{docRequest}/stages/{stage}/claim`.
4. Backend verifies department membership, rejects unpaid requests with 422, verifies predecessor approval, and atomically claims inside a locked transaction (409 if another staff member won the race).
5. `RequestEventRecorder` writes `request_stage.claimed` to the outbox and triggers real-time invalidation to the student and department staff; the student also gets an in-app notification and queued email.
6. Stage moves from queue to "My Active Cases"; the parent request becomes `in_review`.

**Concurrency safety:** Both the queue filter and the claim endpoint enforce sequential ordering and the awaiting-payment gate. PHPUnit tests in `tests/Feature/` verify and protect this behaviour.

**Database interactions:** SELECT `request_stages` (filtered), UPDATE `request_stages` (claim), UPDATE `requests` (status), INSERT `status_history`, INSERT `request_events`, INSERT `notifications`.

---

## Feature 6: Staff Resolve Stage (Approve/Reject) ✅ IMPLEMENTED

**Purpose:** Staff approve or reject a stage they have claimed.

**Actors:** Staff who currently holds the claim (`handled_by = auth user id`)

**Main flow:**
1. Staff opens resolve modal, selects `approved` or `rejected`, and enters a staff note (required when rejecting, max 1000).
2. Frontend submits `PATCH /api/requests/{docRequest}/stages/{stage}/resolve`.
3. Backend verifies: stage belongs to request (404), `handled_by` matches auth user (403), stage status is `in_review` (422).
4. On approval: parent request → `forwarded` (if more stages remain) or `ready` (if final stage). On rejection: parent request → `rejected`.
5. `RequestStageObserver::updated()` writes the stage `status_history` row; the controller writes the parent transition and invokes `RequestStatusNotificationService` for the in-app notification plus queued email.
6. If the parent becomes `ready`, `RequestReceiptObserver` mints the pickup receipt in the same transaction, and the ready email carries the A5 PDF.
7. `RequestEventRecorder` records `request.status_changed` in the outbox and triggers push invalidation to the student and assigned departments.

**Validation:** `status` required (`approved|rejected`), `staff_note` required if rejecting.

**Database interactions:** UPDATE `request_stages`, UPDATE `requests` (status), INSERT `status_history` (stage + parent), INSERT `receipts` (on `ready`), INSERT `notifications`, INSERT `request_events`, queue `SendRequestStatusNotification`.

---

## Feature 7: View Request Details (Staff) ✅ IMPLEMENTED

**Purpose:** Staff review a request's full description, attachments, and stage progression.

**Main flow:**
1. Staff clicks "View Details" on a queued or active stage
2. Frontend fetches `GET /api/requests/{id}` (reused from student endpoint — ownership check includes `role === 'staff'`)
3. Modal shows: description, full stage timeline (ALL stages regardless of status), attachments, status history

**Note:** The staff timeline endpoint uses `{docRequest}` route binding and returns ordered stages. The staff request-detail view can also use the authenticated request show endpoint.

**Database interactions:** SELECT `requests` with `requestStages`, `attachments`, `statusHistories`.

---

## Feature 8: View Document Attachments (Authorized Roles) ✅ IMPLEMENTED

**Purpose:** Securely preview uploaded documents inline.

**Actors:** Student (own request), Super Admin, assigned stage handler, or staff in a department on the request route

**Main flow:**
1. User clicks attachment in `DocumentViewer.vue`
2. Frontend calls `GET /api/attachments/{attachment}` via Axios with `responseType: 'blob'`
3. Backend verifies ownership or the scoped Super Admin/handler/department relationship; unrelated users receive 403
4. Backend returns 404 for a missing physical file, otherwise streams it from the explicit local disk
5. Frontend creates `URL.createObjectURL(blob)` and displays in `<img>` (images) or `<iframe>` (PDFs)
6. "Open in new tab" button opens blob URL in a new window
7. Deselecting calls `URL.revokeObjectURL()` to free memory

**Tests:** `DocumentViewer.spec.ts` covers empty state, image display, PDF display, unsupported type fallback, and toggle behaviour. `AttachmentStorageTest` covers successful persistence, allowed/denied access, missing files, failed-write rollback, and partial-upload cleanup.

---

## Feature 9: Email Notifications on Status Change ✅ IMPLEMENTED

**Purpose:** Notify the student by email (and in-app) whenever their request changes status.

**Main flow:**
1. Business services call `RequestStatusNotificationService::notifyStudent($request, $status)` on claim, resolve, reopen, payment confirmation, upgrade and handover. The service creates the in-app `notifications` row and dispatches `SendRequestStatusNotification` **after commit**.
2. Any `RequestStage` status change separately triggers `RequestStageObserver::updated()`, which writes the stage `status_history` row (it no longer dispatches mail itself).
3. `SendRequestStatusNotification` is queued on the default queue (the `jobs` table) and sends `RequestStatusUpdated` → Mailtrap in dev.
4. The mailable renders the correct message per status (`awaiting_payment`, `pending`, `in_review`, `rejected`, `ready`, `collected`); when the status is `ready` it renders the A5 receipt PDF and attaches it. A PDF failure is reported but never suppresses the email.

**Why queued (not synchronous):** Decouples email from the HTTP request cycle; allows automatic retry on mail server failure.

**Database interactions:** Status transitions write `status_history`; `RequestStatusNotificationService` inserts `notifications` and queues a job.

---

## Feature 10: Reopen a Rejected Request ✅ IMPLEMENTED

**Purpose:** Allow a request owner or super admin to return a rejected request to the appropriate department queue.

**Design decision (ADR-06):** Preserve the original stages and audit history. The one rejected stage is restored to `pending`, its assignment is cleared, and its staff note is retained.

**Implementation:** `POST /api/requests/{request}/reopen` runs atomically, locks the parent request and rejected stage, requires exactly one rejected stage, clears `handled_by`, sets the stage/request to `pending`, sets `is_reopened = true`, and writes stage and parent audit events. `RequestEventRecorder` records `request.status_changed` in the outbox. `StudentRequestDetailPage.vue` calls the endpoint and refreshes its standalone detail state with success/error feedback.

**Tier upgrade variant:** passing `request_type_tier_id` for a different tier of the same type moves the request to `awaiting_payment` with `pending_upgrade_tier_id`; the student pays the difference, and only a successful upgrade payment returns the rejected stage to `pending`. `{"cancel_upgrade": true}` abandons the upgrade, expires active payments, and reopens at the already-paid tier.

**Status:** ✅ Implemented and covered by backend feature tests and routed student-page Vitest tests.

---

## Feature 11: Fee Tiers & Mobile-Money Payments ✅ IMPLEMENTED

**Purpose:** Charge the processing fee before work starts, let students choose a speed/priority tier, and support top-ups when a rejected request is reopened at a higher tier.

**Actors:** Student (owner only); payment providers via signed webhooks.

**Model:**
- `request_type_tiers` stores `code`, `name`, `description`, `fee_amount` (whole XAF, min 100 via admin validation), `currency` (XAF in seeded/admin-created data), `turnaround_days`, `priority` 1–3, `is_active`, `sort_order`.
- Request rows snapshot `request_type_tier_id`, `tier_name_snapshot`, `fee_amount`, `amount_paid`, `currency`, `turnaround_days_snapshot`, `tier_priority`, `paid_at`, `target_ready_at`, and `pending_upgrade_tier_id`.
- `payments` stores `external_id` (ULID, unique), `provider`, `provider_transaction_id`, `payment_type` (`initial` | `reopen_upgrade`), `checkout_mode` (`hosted` | `direct_push`), `payment_method` (`mtn_momo` | `orange_money`), `payer_phone`, `amount`, `currency`, raw gateway payload, and timestamps. Statuses: `pending`, `processing`, `successful`, `failed`, `expired`, `cancelled`; only `successful` is terminal.

**Lifecycle:**
1. Submission creates the request in `awaiting_payment`; staff cannot see or claim it.
2. `POST /api/requests/{docRequest}/payments` requires `awaiting_payment` and a positive `amount_due()`, expires any earlier pending/processing payment, creates a payment with a 30-minute expiry, and calls the configured driver (`fake`, `fapshi`, `notchpay` — `PAYMENT_PROVIDER`, default `fake`).
3. `PATCH /api/requests/{docRequest}/tier` may change the tier only while awaiting payment; it expires active payments and updates the snapshot (initial) or the pending upgrade (reopen).
4. Verification (`POST .../payments/{payment}/verify`) or a signed provider webhook (`POST /api/webhooks/payments/{provider}`, unauthenticated, 120/minute) syncs the gateway status. Success moves the request to `pending`, increments `amount_paid`, sets `paid_at` / `target_ready_at`, applies an upgrade tier if present, and returns the rejected stage to the queue. Failure/expiry leaves the request in `awaiting_payment` so the student can retry.
5. `payments:reconcile-pending` re-checks stale pending payments every five minutes.

**Webhook signing:** Fapshi compares `X-Wh-Secret` with `FAPSHI_WEBHOOK_SECRET`; NotchPay compares an HMAC-SHA256 of the raw body against `X-Notch-Signature` with `NOTCH_WEBHOOK_SECRET`. When a gateway's secret is unset, verification is skipped; when NotchPay is configured, a missing signature header is rejected. The fake driver always verifies. References resolve against `payments.external_id` or `provider_transaction_id`; unknown references return 404.

**Frontend:** `StudentPaymentPanel.vue` handles hosted checkout, direct push (operator + phone), fake-driver simulation, polling every 8 seconds, tier switching, and upgrade cancellation. `TierBadge.vue` renders the tier/fee/turnaround.

**Database interactions:** INSERT/UPDATE `payments`, UPDATE `requests` snapshots/status, INSERT `status_history` on confirmation, INSERT `request_events`, INSERT `notifications`, queue email.

---

## Feature 12: In-App Notifications & Real-Time Push Delivery ✅ IMPLEMENTED

**Purpose:** Provide instantaneous notification updates and live screen refreshes without manual reloading.

**Implementation Details:**
1. **Persistent Notifications:**
   - In-app notification records are stored in `notifications` table (`id`, `user_id`, `type`, `message`, `read`, `read_at`).
   - `GET /api/notifications` lists the authenticated user's notifications (paginated 25 per page, newest first, with an unread `read` flag).
   - `PATCH /api/notifications/{notification}/read` marks a specific owned notification as read.
   - `NotificationBell.vue` renders the unread badge, dropdown list, relative dates, per-item mark-as-read, and **Mark all read** (implemented client-side as a PATCH per unread notification).
2. **Real-Time WebSockets via Laravel Reverb & Echo:**
   - Outbox pattern via `request_events` table ensures reliable, at-least-once delivery.
   - `RequestEventRecorder` persists events inside business transactions and triggers fast-path queue jobs after transaction commit (`DB::afterCommit`).
   - Dedicated `realtime` database queue isolates event publication from slow mail jobs.
   - `PublishRequestEvent` job invokes `RequestEventDelivery::publish()`, broadcasting through `BroadcastingRequestEventTransport` to Reverb WebSockets.
   - Private channels: `users.{id}` (authorized to the target user) and `departments.{id}` (authorized to assigned department staff or a Super Admin); Echo subscribes with the `private-` prefix.
   - Wire event contract: `request.event` carries a lightweight invalidation envelope (`event_id`, `event_name`, `schema_version`, `request_id`, `aggregate_sequence`, `occurred_at`, `payload`). No PII or sensitive payload data is sent over WebSockets.
   - Frontend `RealtimeManager` subscribes to relevant channels, deduplicates by `event_id`, checks per-request high-watermarks, debounces bursts, and triggers invalidation callbacks.
   - Reconnect handler re-executes REST fetch calls to guarantee UI consistency after network drops.
   - Background durability: scheduled command `realtime:reconcile` runs every minute to re-enqueue pending outbox events.

**Status:** ✅ Implemented and verified end-to-end.

---

## Feature 13: Department Admin Pages — IMPLEMENTED

**Purpose:** Dept admins see all requests through their primary department, can reassign stages, view department-level stats.

**Current state:** `DeptAdminView.vue` hosts guarded nested pages: `/dept-admin` for primary-department metrics, `/dept-admin/requests` for claimed, unclaimed, and completed work, and `/dept-admin/pickup` for the collection desk. Department admins may reassign active claimed stages to staff in that department.

**Oversight:** `GET /api/dept-admin/requests` returns stage rows with `is_claimable` / `blocked_reason` (including "Waiting for student to complete fee payment." for `awaiting_payment` requests), plus department stats (`total`, `unclaimed`, `claimable`, `blocked`, `in_review`, `completed`) and the department's staff list. Scope is the admin's **primary** department, falling back to the first assignment.

**Reassignment rules:** Only an `in_review` stage that is already claimed may be reassigned. The stage must be in the administrator's primary department and its recipient must be staff assigned there; the recipient must differ from the current handler. The handoff changes only `handled_by`, records an immutable `stage_reassignments` entry, and creates an in-app notification for the receiving staff member. Pending/unclaimed stages cannot be directly assigned; they remain available through the normal atomic claim flow.

**Status:** Implemented for primary-department oversight, claimed-stage reassignment and the scoped collection desk.

---

## Feature 14: Super Admin Pages — IMPLEMENTED

**Purpose:** Full system administration.

**Current state:** `SuperAdminView.vue` hosts guarded pages for overview, requests, users, four reference collections, and status history. Page-scoped composables use protected `/api/admin` endpoints. Lists are server-paginated, rejected requests can be reopened through the existing transition endpoint, and referenced records return 409 on deletion.

**Implementation:** Protected CRUD, staff elevation, system statistics, request oversight, user disable/enable, administrative action logging, request-type tiers/pickup-office configuration, per-request pickup-office re-pointing, and the request/stage status audit are wired to the routed pages under `Frontend/src/views/admin/`. The user form provides searchable, faculty-grouped staff department assignments. `AdminPickupActions.vue` exposes "Release without receipt" and "Move the collection office" where applicable.

**Status:** Implemented.

---

## Feature 15: Account Disablement & Administrative Audit ✅ IMPLEMENTED

**Purpose:** Let a Super Admin suspend an account immediately and keep an append-only record of privileged mutations.

**Implementation:**
- `users.disabled_at` is the switch. `PATCH /api/admin/users/{user}/disable` sets it, revokes all Sanctum tokens and password-reset tokens, rotates `remember_token`, and writes a `user.disabled` administrative action with optional reason (max 500). Disable is idempotent and refuses to remove the **last active Super Admin** (409) or to disable the calling account (409). `PATCH .../enable` clears `disabled_at`, writes `user.enabled`, and is idempotent. Self-demotion through the admin-level endpoint is also refused (409).
- `active_account` blocks any request from a disabled account with 401 `ACCOUNT_DISABLED`, so revocation is immediate even for a token that was already issued. Login additionally requires `disabled_at = null`.
- `administrative_actions` is append-only (the model throws on update/delete) and records actor, action, subject, before/after values, metadata and timestamp. `GET /api/admin/administrative-actions` exposes it; known actions include `user.disabled`, `user.enabled`, `user.password_rotated`, `request.pickup_office_repointed`.
- A password change through `PATCH /api/admin/users/{user}` also revokes tokens and logs `user.password_rotated`.

**Database interactions:** UPDATE `users.disabled_at`, DELETE `personal_access_tokens` / `password_reset_tokens`, INSERT `administrative_actions`.

---

## Feature 16: Theme (Light / Dark / System) ✅ IMPLEMENTED

**Purpose:** Respect the user's appearance preference across the SPA.

**Implementation:** `useTheme.ts` stores `light`, `dark` or `system` in `localStorage` under `campusdesk_theme` (default `system`), follows `prefers-color-scheme`, toggles the Tailwind `dark` class and `color-scheme` on `<html>`, and updates the `theme-color` meta tag. `ThemeToggle.vue` is rendered in the authenticated app shell and on the unauthenticated shell. `main.ts` calls `initTheme()` before mount so the correct theme is applied on first paint.

**Status:** Implemented.

---

## Feature Status Summary

| Feature | Backend | Frontend | Overall |
|---|---|---|---|
| Student registration | ✅ | ✅ | ✅ |
| Login (all roles) | ✅ | ✅ | ✅ |
| Submit request (tier + awaiting payment) | ✅ | ✅ | ✅ |
| Track requests (student) | ✅ | ✅ | ✅ |
| Staff queue & claim | ✅ | ✅ | ✅ |
| Staff resolve stage | ✅ | ✅ | ✅ |
| View request details (staff) | ✅ | ✅ | ✅ |
| View attachments (both roles) | ✅ | ✅ | ✅ |
| Email notifications | ✅ | N/A | ✅ |
| Reopen request (same tier or upgrade) | ✅ | ✅ | ✅ |
| Fee tiers & mobile-money payments | ✅ | ✅ | ✅ |
| Pickup receipt & staff-recorded handover | ✅ | ✅ | ✅ |
| In-app notifications, unread state & Mark all read | ✅ | ✅ | ✅ |
| Real-Time push invalidation (Reverb/Echo) | ✅ | ✅ | ✅ |
| Department Admin pages | ✅ | ✅ | ✅ |
| Super Admin pages | ✅ | ✅ | ✅ |
| User disable/enable & admin audit | ✅ | ✅ | ✅ |
| Light/dark/system theme | N/A | ✅ | ✅ |
| Logout (token revocation) | ✅ | ✅ | ✅ |
