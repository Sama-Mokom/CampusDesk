# CampusDesk — API Documentation

**Last reviewed:** 4 December 2026

## Base URL

```
http://127.0.0.1:8000/api
```

## Authentication

All protected endpoints require:
```
Authorization: Bearer {token}
Accept: application/json
```

Token is obtained from `POST /api/login` or `POST /api/register`.
Protected endpoints also pass through the `active_account` middleware (`EnsureAccountIsActive`). An account with a non-null `disabled_at` timestamp is blocked immediately with HTTP **401**:

```json
{ "message": "Unauthenticated.", "code": "ACCOUNT_DISABLED" }
```

`POST /api/login` also requires `disabled_at = null`, so a disabled account cannot obtain a new token; login fails with the generic credential error instead.

## Response Shape

Laravel API Resources wrap responses in a `data` key for collections and single resources:

```json
// Collection
{ "data": [ {...}, {...} ] }

// Single resource
{ "data": { "id": 1, ... } }

// Paginated resource collection (GET /api/notifications)
{
  "data": [ {...} ],
  "links": { "first": "…", "last": "…", "prev": null, "next": "…" },
  "meta": { "current_page": 1, "from": 1, "last_page": 3, "per_page": 25, "to": 25, "total": 45 }
}

// Admin list endpoints (custom pagination shape)
{
  "data": [ {...} ],
  "meta": { "current_page": 1, "last_page": 3, "per_page": 20, "total": 45 },
  "links": { "next": "…", "prev": null }
}

// Plain JSON (reference data endpoints — no wrapper)
[ {...}, {...} ]

// Simple message responses
{ "message": "Stage claimed" }
```

A `JsonResource` returned for a just-created model carries HTTP **201** (for example `POST /api/requests` and `POST /api/requests/{docRequest}/payments`); other resource reads return 200. Frontend unwraps `response.data.data` for resource endpoints and `response.data` for plain endpoints.

### Standard Error Shapes

All error responses return standard JSON. Internal database queries, table names, hostnames, and stack traces are suppressed globally (see [ERROR_HANDLING.md](ERROR_HANDLING.md)):

```json
// Validation Error (HTTP 422)
{
  "message": "The given data was invalid.",
  "errors": {
    "field_name": ["Specific validation error message."]
  }
}

// Domain / Business Rule Error (HTTP 400, 403, 404, 409)
{
  "message": "Clear, intentional explanation of why the action failed."
}

// Server or Database Error (HTTP 500)
{
  "message": "A database error occurred while processing your request. Please try again later."
}
// or
{
  "message": "An unexpected server error occurred. Please try again later."
}
```

---

## General Endpoints

### GET /api/version
Deployment identity for smoke checks. Public; no authentication.

**Response 200:** `{"build_sha": "…", "build_time": "…"}` with `Cache-Control: no-store`. Both values come from `APP_BUILD_SHA` / `APP_BUILD_TIME` and default to `"unknown"`.

### GET /api/user
Returns the authenticated user with `studentProfile`, or `staffProfile.departments`, eager-loaded. Plain user model (no `data` wrapper).

**Auth:** `auth:sanctum` + `active_account`. No throttle.

---

## Authentication Endpoints

### POST /api/register
Register a new student account.

**Auth:** None (public)
**Rate limit:** 5/minute (via `throttle:5,1` on the route)

**Request body:**
```json
{
  "name": "Nkeng Sama Mokom",
  "email": "sama@ub.cm",
  "password": "password",
  "password_confirmation": "password",
  "matricule": "FE24A001",
  "faculty_id": 1,
  "department_id": 1,
  "programme_id": 1,
  "level": "400"
}
```

**Level values:** The `level` field must be `"100"`, `"200"`, `"300"`, `"400"`, `"500"`, or `"600"` (no `L` prefix).

**Validation:**
- `matricule`: required, unique in `student_profiles`
- `faculty_id`, `department_id`, `programme_id`: must exist in respective tables
- `level`: one of `100`, `200`, `300`, `400`, `500`, `600`
- `password`: confirmed (matches `password_confirmation`)

**Response 200:**
```json
{
  "token": "1|abc123...",
  "user": {
    "id": 1,
    "name": "Nkeng Sama Mokom",
    "email": "sama@ub.cm",
    "role": "student",
    "student_profile": {
      "id": 1,
      "matricule": "FE24A001",
      "level": "400",
      "status": "active",
      "faculty_id": 1,
      "department_id": 1,
      "programme_id": 1
    },
    "staff_profile": null
  }
}
```

**Side effects:** Creates `users` row + `student_profiles` row. Dispatches `Registered` event.

---

### POST /api/login
Authenticate and receive a Bearer token.

**Auth:** None (public)
**Rate limit:** 5/minute

**Request body:**
```json
{ "email": "sama@ub.cm", "password": "password" }
```

**Response 200:** Same shape as register response (token + user with nested profiles). Disabled accounts (`disabled_at !== null`) are denied authentication with generic credential failure credentials.

---

### POST /api/logout
Revoke the current token.

**Auth:** Bearer token required

Deletes the current Sanctum personal access token and returns HTTP 204.

**Response 204:** No content.

---

### POST /api/forgot-password
Send a password-reset link.

**Auth:** None (public; `guest` middleware)
**Body:** `{ "email": "…" }`
**Response 200:** `{"status": "We have emailed your password reset link."}` (Laravel translation of the broker status). An unknown address or throttled broker returns 422 with an `email` validation error.

### POST /api/reset-password
Consume a reset token and set a new password.

**Auth:** None (public; `guest` middleware)
**Body:** `{ "token", "email", "password", "password_confirmation" }`
**Side effects:** Updates the password, regenerates `remember_token`, and deletes **all** of the user's Sanctum tokens inside a transaction.
**Response 200:** `{"status": "Your password has been reset."}`; invalid token → 422.

### GET /api/verify-email/{id}/{hash}
Signed email-verification link.

**Auth:** `auth` + `active_account` + `signed`; **Rate limit:** 6/minute.
**Response:** 302 redirect to `{FRONTEND_URL}/dashboard?verified=1`; already-verified users get the same redirect.

### POST /api/email/verification-notification
Resend the verification email.

**Auth:** `auth` + `active_account`; **Rate limit:** 6/minute.
**Response 200:** `{"status": "verification-link-sent"}`, or a redirect when the address is already verified.

---

## Real-Time Broadcasting & WebSockets

CampusDesk uses Laravel Reverb and Laravel Echo for real-time invalidation and notification push delivery over private WebSocket channels.

### POST /api/broadcasting/auth
Authenticates private channel subscriptions for Laravel Echo / Pusher JS.

**Auth:** Bearer token required (`auth:sanctum` via the `withBroadcasting` configuration in `bootstrap/app.php`)

**Request body:**
```
socket_id: string
channel_name: string
```

**Authorized Channel Patterns (`routes/channels.php`):**
1. `users.{id}` (subscribed by Echo as `private-users.{id}`):
   - Evaluates: `(int) $user->id === (int) $id`
   - Scopes: Allows students and staff to receive events specifically addressed to their user ID.
2. `departments.{id}` (subscribed by Echo as `private-departments.{id}`):
   - Evaluates: `$user->role === 'staff'` AND (`$user->staffProfile?->admin_level === 'super_admin'` OR assigned to department `{id}`).
   - Scopes: Allows departmental staff to receive queue-invalidation events for requests entering or progressing in their department.

**Response 200:**
```json
{
  "auth": "campusdesk-key:signature..."
}
```

### Wire Event & Envelope Contract

- **Wire Event Name:** `request.event` (Listened to by Laravel Echo on the client with `.request.event` to bypass Laravel namespace prefixing).
- **Channels Broadcast To:** `users.{id}` and `departments.{id}` based on the event's stored audiences (the client subscribes with the `private-` prefix).
- **Recorded event names:** `request.created`, `request.status_changed`, `request_stage.claimed`.
- **Envelope Payload Structure** (`RequestEventDelivery::publish()`):
```json
{
  "event_id": "9d41d1a7-6f81-4966-96a9-8397a61d1e44",
  "event_name": "request.status_changed",
  "schema_version": 1,
  "request_id": 12,
  "aggregate_sequence": 3,
  "occurred_at": "2026-10-21T14:30:00Z",
  "payload": { "request_id": 12 }
}
```

`payload` is event-specific and deliberately minimal: `request.created` and `request.status_changed` carry `request_id`; `request_stage.claimed` adds `request_stage_id`.

**Security & Privacy Contract:**
Broadcast payloads strictly avoid transmitting student Personally Identifiable Information (PII) or sensitive staff notes over WebSockets. The payload serves as a lightweight cache-invalidation signal. The frontend client (`realtime.ts`) catches the event and triggers scoped query refetches through standard authenticated API endpoints.

Outbox delivery: events are written to `request_events` inside the business transaction and published after commit. `realtime:reconcile` is scheduled every minute to re-enqueue unpublished events; `payments:reconcile-pending` runs every five minutes (see `routes/console.php`).

---

## Reference Data Endpoints (Public)

These endpoints require no authentication. Used to populate registration and form dropdowns.

### GET /api/faculties
Returns all faculties (`id`, `name`, `code`, `matricule_prefix`, `created_at`) as a plain JSON array (no `data` wrapper).

### GET /api/departments
Returns all departments (`id`, `faculty_id`, `name`, `code`, `type`, `created_at`). `type` is one of `academic`, `records`, `admin`.

### GET /api/programmes
Returns all programmes with `id`, `faculty_id`, `department_id`, `name`, `code`, `degree_type`.

### GET /api/request-types
Returns request types that have a collection office configured (`pickup_department_id` non-null), as a plain JSON array. Each item carries `id`, `name`, `description`, `default_department_sequence`, and `tiers`: the **active** tiers only, each with `id`, `code`, `name`, `description`, `fee_amount`, `currency`, `turnaround_days`, `priority`, `is_active`, `sort_order` (ordered by `sort_order`, then `priority`).

Types with no pickup office are deliberately omitted: students cannot submit against them.

---

## Student Endpoints

### GET /api/requests
Returns all requests for the authenticated student, newest first.

**Auth:** `auth:sanctum` + `active_account` + `student`.
**Rate limit:** 60/minute.
**Eager loads:** `requestType`, `attachments`, `requestStages.department`, `statusHistories`, `payments`, `pendingUpgradeTier`, `receipt`, `pickupRecord`.

### GET /api/requests/{request}
Returns a single request with its full stage timeline, attachments, payments, receipt and pickup state.

**Auth:** `auth:sanctum` + `active_account`.
**Authorization:** the owning student or **any staff member** (`role === 'staff'`, including Dept Admin and Super Admin); everyone else receives 403.
**Rate limit:** 60/minute.
**Eager loads:** `requestType.activeTiers`, `requestStages`, `attachments`, `statusHistories`, `payments`, `pendingUpgradeTier`, `receipt`, `pickupRecord`.

The resource includes `available_tiers`, `amount_due`, `pending_upgrade_tier`, `latest_payment`, plus the `pickup_office`, `receipt` and `pickup` blocks described under [Pickup Receipts](#pickup-receipts).

### POST /api/requests
Submit a new document request. The request starts in `awaiting_payment`.

**Auth:** `auth:sanctum` + `active_account` + `student`.
**Rate limit:** 30/minute.
**Content-Type:** `multipart/form-data` if attachments, `application/json` otherwise.

**Request body:**
```
request_type_id: 1                 required, exists
request_type_tier_id: 2            nullable; required when the type has >1 active tier
description: "Needed for MSc application abroad."   nullable, max 1000
attachments[]: (file, optional, pdf/docx/jpg/png, max 5120 KB each)
```

**Validation added by the request:**
- the selected tier must belong to the chosen request type's active tiers (enforced whenever the type has active tiers);
- the request type must have a collection office (`pickup_department_id`), otherwise 422 on `request_type_id`.

**Response 201:** the created request resource.

**Side effects (one transaction):**
1. Creates the `requests` row with `status = awaiting_payment`, tier snapshots (`tier_name_snapshot`, `fee_amount`, `amount_paid = 0`, `currency`, `turnaround_days_snapshot`, `tier_priority`) and the pickup office snapshot (`pickup_department_id`, `pickup_office_name_snapshot`).
2. Resolves symbolic tokens in `default_department_sequence` via `StageGenerationService::resolveSequence()` and creates one `request_stages` row per department (all `pending`).
3. Creates the initial `status_history` entry (`old_status = null`, `new_status = awaiting_payment`).
4. Stores uploaded files privately on the `local` disk under `attachments/`, then inserts `attachments` rows; if anything fails, written files are deleted.
5. Records a `request.created` event in the `request_events` outbox and publishes after commit.

No staff member can claim a stage until the fee is paid (see claim below).

### POST /api/requests/{request}/reopen
Reopen a rejected request, optionally with a paid tier upgrade.

**Auth:** `auth:sanctum` + `active_account`; route has no role gate. The controller allows the owning student or a Super Admin (`role === 'staff'` and `admin_level === 'super_admin'`); everyone else receives 403.
**Rate limit:** 60/minute.

**Body (optional, alternatives):**
```json
{ "request_type_tier_id": 5 }   // reopen at a different (usually higher) tier
{ "cancel_upgrade": true }      // abandon an in-progress upgrade
```

**Behaviour:**
- Standard reopen (no tier, or the same tier): parent must be `rejected`, exactly one rejected stage must exist. That stage returns to `pending`, `handled_by` is cleared, `staff_note` is retained, the parent becomes `pending`, `is_reopened = true`, and a `status_history` row is written.
- Tier upgrade: passing a different tier of the same request type sets the parent to `awaiting_payment` and stores `pending_upgrade_tier_id`; the student must pay the difference (`amount_due()`) before the request returns to the queue.
- Cancelling an upgrade: `{"cancel_upgrade": true}` while `awaiting_payment` clears the pending upgrade, expires active `pending`/`processing` payments, and returns the request to `pending` if the current tier is already paid for.
- The standard and cancel branches record an outbox event and notify the student; the upgrade branch waits for the top-up payment (its event/notification happen on payment success).

### PATCH /api/requests/{request}/collect — REMOVED
The student self-collection endpoint no longer exists. Requests become `collected` only through the staff counter handover flow (`POST /api/pickup/handovers`). Do not build against this path; it is not registered in `routes/api.php`.

---

## Payments & Fee Tiers

Payments are mobile-money payments in **XAF**. The gateway driver is selected by `PAYMENT_PROVIDER` (`fake`, `fapshi`, `notchpay`; default `fake` — see `config/payments.php`). Payment statuses are `pending`, `processing`, `successful`, `failed`, `expired`, `cancelled`.

Payment endpoints are student-only and owner-scoped: another student receives 403, and a payment that does not belong to the request returns 404.

### POST /api/requests/{docRequest}/payments
Initiate a payment session.

**Auth:** `auth:sanctum` + `active_account` + `student`.
**Rate limit:** 30/minute.

**Body:**
```json
{
  "checkout_mode": "hosted",              // required: hosted | direct_push
  "payment_method": "mtn_momo",           // required for direct_push: mtn_momo | orange_money
  "phone": "677123456"                    // required for direct_push, 8–20 chars
}
```

**Guards (422):** the request must be `awaiting_payment`; `amount_due()` must be > 0; direct push requires both method and phone; the target tier must resolve.

**Side effects:** expires any previous `pending`/`processing` payments for this request, creates a `payments` row (`amount = amount_due()`, `currency = XAF`, 30-minute `expires_at`, `external_id` ULID, `payment_type = initial | reopen_upgrade`), calls the gateway, and stores `provider_transaction_id`, `checkout_url`, gateway status and last payload. The **fake** driver returns `pending` for hosted checkout and `processing` for direct push.

**Response 201:** `{ "data": PaymentResource }`. Useful fields: `id`, `status`, `amount`, `currency`, `checkout_mode`, `checkout_url`, `external_id`, `provider_transaction_id`, `failure_reason`, `initiated_at`, `expires_at`.

### PATCH /api/requests/{docRequest}/tier
Switch tier while the request is awaiting payment.

**Body:** `{ "request_type_tier_id": 5 }` (required, exists).
**Guards (422):** request must be `awaiting_payment`; the tier must belong to the request's type.
**Side effects:** expires active payments; for an initial request it updates the tier snapshot (`request_type_tier_id`, `tier_name_snapshot`, `fee_amount`, `turnaround_days_snapshot`, `tier_priority`); for a reopened request it either cancels the upgrade (resuming the paid tier) or stores the new `pending_upgrade_tier_id`.

**Response 200:** `{ "data": RequestResource }`.

### POST /api/requests/{docRequest}/payments/{payment}/verify
Poll/verify the payment with the gateway.

**Body:** empty, or `{ "fake_outcome": "successful" | "failed" | "expired" }` only when the `fake` driver is active (tester UI).
**Guards:** payment must belong to the request (404 otherwise).
**Side effects on success:** marks the payment `successful`/`completed_at`; if the request is `awaiting_payment`, sets it to `pending`, adds the payment amount to `amount_paid`, sets `paid_at` and `target_ready_at = now + turnaround_days`. An upgrade payment also applies the new tier snapshot, clears `pending_upgrade_tier_id`, and returns the rejected stage to `pending`. Failed/expired/cancelled payments leave the request in `awaiting_payment`.
**Idempotency:** a `successful` payment is terminal and is returned unchanged.

**Response 200:** `{ "data": { "payment": PaymentResource, "request": RequestResource } }`.

### POST /api/webhooks/payments/{provider}
Provider callback. **Unauthenticated**; protected by signature verification rather than Sanctum.
**Rate limit:** 120/minute.

- `provider` must be a configured driver (`fake`, `fapshi`, `notchpay`); an unsupported driver raises a server error.
- `fapshi`: verifies the shared secret in `X-Wh-Secret` (skipped when `FAPSHI_WEBHOOK_SECRET` is empty); reference read from `externalId` or `transId`.
- `notchpay`: verifies `X-Notch-Signature` as an HMAC-SHA256 of the raw body (rejected when the header is missing; skipped when `NOTCH_WEBHOOK_SECRET` is empty); reference read from `data.reference` or `reference`.
- `fake`: always verifies; reference read from `external_id`, `reference` or `externalId`.

The reference is matched against `payments.external_id` or `payments.provider_transaction_id`; an unknown reference returns 404. On a match the payment is synchronised exactly as in `verify`.

**Response 200:** `{"status": "processed", "payment_status": "successful"}`. Invalid signature → 401; missing reference → 400.

### Reconciliation

`php artisan payments:reconcile-pending [--dry-run] [--limit=50]` re-checks `pending`/`processing` payments initiated 90 seconds to 24 hours ago and is scheduled every five minutes. `payment.expires_at` is 30 minutes after initiation.

---

## Staff Endpoints

All require: `auth:sanctum` + `active_account` + `staff` middleware + 60/minute rate limit.

### GET /api/stages
Returns the unclaimed stage queue for the authenticated staff member's departments.

A stage is included only when it is `pending` and unclaimed, the parent request is not `awaiting_payment`, `draft` or `rejected`, and it is either the first stage or its immediate predecessor is `approved` (SQL-level correlated `whereExists`). Results are ordered by `requests.tier_priority` descending, then `created_at` ascending.

### GET /api/stages/my-cases
Returns stages currently claimed by the authenticated staff member (`status = in_review`, `handled_by = auth user id`).

### GET /api/requests/{docRequest}/stages
Returns all stages for a specific request in `sequence_order` order. No department scope is applied beyond the `staff` gate.

### POST /api/requests/{docRequest}/stages/{stage}/claim
Claim an unclaimed stage.

**Guards:** stage must belong to the request (404); the actor must be staff in the stage's department (403); parent must not be `awaiting_payment` (422, `This request cannot be claimed until the processing fee is paid.`); predecessor must be approved for stage 2+ (422); stage must still be `pending` and unclaimed (409, `Stage already claimed.`).

**Side effects:** inside a locked transaction, sets stage `status = in_review`, `handled_by = auth user id`, sets the parent request to `in_review`, writes parent `status_history`, records a `request_stage.claimed` outbox event, and notifies the student.

**Response 200:** `{"message": "Stage claimed"}`.

### PATCH /api/requests/{docRequest}/stages/{stage}/resolve
Resolve a claimed stage (`approved` or `rejected`).

**Body:** `{ "status": "approved" | "rejected", "staff_note": "…" }`. `staff_note` is optional for approval, **required for rejection**, max 1000 characters.

**Guards:** stage must belong to the request (404); the actor must be the current handler (403); stage must be `in_review` (422).

**Side effects:** updates the stage, writes the stage history via `RequestStageObserver`, moves the parent to `forwarded` (more stages remain) or `ready` (final stage), or `rejected`; writes parent `status_history` with the staff note; records an outbox event; creates an in-app notification and queues the email. The `ready` transition also mints the pickup receipt (see [Pickup Receipts](#pickup-receipts)).

**Response 200:** `{"message": "Stage resolved."}`.

---

## Department Admin Endpoints

All require: `auth:sanctum` + `active_account` + `dept_admin` middleware + 60/minute rate limit. The gate requires `users.role = 'staff'` **and** `staff_profiles.admin_level = 'dept_admin'`.

### GET /api/dept-admin/requests
Returns stages, staff members, and summary statistics scoped to the administrator's **primary** department. If no primary department is marked, the first assigned department is used.

**Response `data`:** stage rows with `is_claimable` and `blocked_reason`; **`meta`:** `department`, `staff`, and `stats` (`total`, `unclaimed`, `claimable`, `blocked`, `in_review`, `completed`). Unpaid requests are reported as `blocked` with `Waiting for student to complete fee payment.`

### PATCH /api/dept-admin/stages/{stage}/reassign
Reassign a claimed, in-review stage inside the administrator's primary department.

**Body:** `{ "handled_by": 12 }` (required, exists in `users`).
**Guards:** stage must be in the primary department (403); stage must be `in_review` and already claimed (422); the recipient must differ from the current handler (422); the recipient must be staff assigned to that department (422).

**Side effects:** changes only `handled_by`; writes an immutable `stage_reassignments` row (`from_user_id`, `to_user_id`, `reassigned_by`); after commit creates a `stage_reassigned` in-app notification for the recipient. There is no outbox event for this action.

**Response 200:** `{"message": "Stage reassigned successfully.", "data": <stage payload>}`.

---

## Attachment Endpoint

### GET /api/attachments/{attachment}
Stream a protected attachment file from the private `local` disk.

**Auth:** `auth:sanctum` + `active_account`. No throttle.
**Authorization:** requester must be the owning student, a Super Admin, the staff member who handled any stage of the request, or staff assigned to a department on the request route. Everyone else receives 403; a missing physical file returns 404.

---

## Super Admin API

All `/api/admin/*` routes require `auth:sanctum`, `active_account`, `super_admin` middleware, and throttling (60/minute). The `super_admin` gate requires `users.role = 'staff'` **and** `staff_profiles.admin_level = 'super_admin'`. Lists accept `page` (default 1) and `per_page` (default 20, maximum 100), and return `data`, pagination `meta`, and `links` (see [Response Shape](#response-shape)).

| Routes | Inputs / Description |
|---|---|
| `GET/POST /api/admin/faculties`, `PATCH/DELETE /api/admin/faculties/{id}` | Reference CRUD for faculties (`name`, `code`, `matricule_prefix`). `GET` also accepts `search`, `page`, `per_page`. `matricule_prefix` cannot change while students belong to the faculty (409). |
| `GET/POST /api/admin/departments`, `PATCH/DELETE /api/admin/departments/{id}` | Reference CRUD for departments (`faculty_id`, `name`, `code`, `type` = `academic\|records\|admin`). Deletion is blocked (409) when referenced by programmes, stages, staff, student profiles, a routing sequence, or a request type's pickup office. |
| `GET/POST /api/admin/programmes`, `PATCH/DELETE /api/admin/programmes/{id}` | Reference CRUD for programmes (`department_id`, `name`, `code`, `degree_type` = `BACHELOR\|CERTIFICATE\|MASTER\|PHD`). Code + department + degree must be unique; a programme with students cannot move department (409). |
| `GET/POST /api/admin/request-types`, `PATCH/DELETE /api/admin/request-types/{id}` | Request-type CRUD: `name`, `description`, `pickup_department_id`, `collection_instructions` (max 1000), `default_department_sequence` (array; accepts `STUDENT_DEPARTMENT`, `FACULTY_RECORDS`, or department IDs), and optional `tiers[]` (`code`, `name`, `fee_amount` min 100, `currency` 3 chars, `turnaround_days` min 1, `priority` 1–3, `is_active`, `sort_order`). `GET` eager-loads `tiers` and `pickupDepartment`. A type referenced by requests cannot be deleted (409). |
| `GET/POST /api/admin/users`, `GET/PATCH/DELETE /api/admin/users/{user}` | User and profile CRUD. `GET` filters `role` (`student\|staff`), `status` (`enabled\|disabled`), `search` (name/email), plus pagination. Create requires `role`; student accounts need `matricule`, `faculty_id`, `department_id`, `programme_id`, `level`; staff accounts need `staff_id`, `department_ids[]`, `primary_department_id` (which must be in the list). Role is immutable on update. Passwords are re-hashed automatically and, on update, all tokens are revoked and `user.password_rotated` is audited. Delete returns 409 when the user is referenced by requests, stages, status history, reassignments, or notifications; otherwise 204. |
| `PATCH /api/admin/users/{user}/admin-level` | Body `{"admin_level": null \| "dept_admin" \| "super_admin"}` (the key must be present). Staff only (422 otherwise); `dept_admin` requires a primary department (422); guarded against removing the last active Super Admin and against self-demotion (409); changing the level revokes the user's tokens. |
| `PATCH /api/admin/users/{user}/disable` | Deactivates the account (`disabled_at = now()`), revokes Sanctum tokens and password-reset tokens, guards the last active Super Admin, refuses self-disable (409), and logs `user.disabled`. Optional body `{"reason": "string"}` (max 500). Idempotent for an already-disabled account. |
| `PATCH /api/admin/users/{user}/enable` | Idempotently re-enables the account (`disabled_at = null`) and logs `user.enabled`. |
| `GET /api/admin/administrative-actions` | Append-only administrative audit (`administrative_actions`), newest first, with `actor`. Filters: `action`, `page`, `per_page`. Known actions include `user.disabled`, `user.enabled`, `user.password_rotated`, `request.pickup_office_repointed`. |
| `GET /api/admin/stats` | `total`, `requests_today`, `by_status` (all eight request statuses, zero-filled), `avg_resolution_hours`, and the 10 most recent status transitions. |
| `GET /api/admin/requests`, `GET /api/admin/requests/{request}` | System-wide request oversight. Filters: `search` (request id, student name, matricule), `faculty_id`, `department_id`, `request_type_id`, `status`, `reopened`, `date_from`, `date_to` (`Y-m-d`). The detail response adds `pickup_office`, `receipt` and `pickup` blocks. |
| `PATCH /api/admin/requests/{request}/pickup-office` | Body `{"pickup_department_id": 4, "reason": "…"}` (reason 10–500 chars). Re-points one request's collection office, snapshots the office name, writes `request.pickup_office_repointed` to `administrative_actions`, notifies the student, and returns the updated request resource. 409 once the request is `collected`. |
| `GET /api/admin/audit-log` | Request and stage `status_history` rows only, newest first. Filters: `request_id`, `actor_id`, `new_status`, `date_from`, `date_to`, `page`, `per_page`. |

---

## Route Summary (68 API routes)

Counts are from `php artisan route:list` on 4 December 2026: 67 routes declared in `routes/api.php` + `routes/auth.php`, plus the broadcasting auth route registered by `withBroadcasting()`. All routes are also under the `api` middleware group.

**Middleware key:** `sanctum` = `auth:sanctum` · `active_account` = `active_account` · `60` / `30` / `120` = `throttle:N,1`. Role aliases map to the gates in `AppServiceProvider` (`student`, `staff`, `dept_admin`, `super_admin`).

### Public

| Method | Path | Middleware |
|---|---|---|
| `GET` | `/api/version` | none |
| `GET` | `/api/faculties` | none |
| `GET` | `/api/departments` | none |
| `GET` | `/api/programmes` | none |
| `GET` | `/api/request-types` | none |
| `POST` | `/api/register` | `guest`, `5` |
| `POST` | `/api/login` | `guest`, `5` |
| `POST` | `/api/forgot-password` | `guest` |
| `POST` | `/api/reset-password` | `guest` |
| `POST` | `/api/webhooks/payments/{provider}` | `120` (no auth; signature-verified) |

### Authenticated (any role)

| Method | Path | Middleware |
|---|---|---|
| `GET` | `/api/user` | `sanctum`, `active_account` |
| `GET/POST/HEAD` | `/api/broadcasting/auth` | `sanctum` |
| `GET` | `/api/attachments/{attachment}` | `sanctum`, `active_account` |
| `GET` | `/api/requests/{request}` | `sanctum`, `active_account`, `60` |
| `GET` | `/api/requests/{request}/receipt` | `sanctum`, `active_account`, `60` |
| `GET` | `/api/requests/{request}/receipt.pdf` | `sanctum`, `active_account`, `60` |
| `POST` | `/api/requests/{request}/reopen` | `sanctum`, `active_account`, `60` |
| `GET` | `/api/notifications` | `sanctum`, `active_account`, `60` |
| `PATCH` | `/api/notifications/{notification}/read` | `sanctum`, `active_account`, `60` |
| `POST` | `/api/logout` | `sanctum` |
| `GET` | `/api/verify-email/{id}/{hash}` | `auth`, `active_account`, `signed`, `6` |
| `POST` | `/api/email/verification-notification` | `auth`, `active_account`, `6` |

### Student (`student` gate)

| Method | Path | Middleware |
|---|---|---|
| `GET` | `/api/requests` | `sanctum`, `active_account`, `student`, `60` |
| `POST` | `/api/requests` | `sanctum`, `active_account`, `student`, `30` |
| `PATCH` | `/api/requests/{docRequest}/tier` | `sanctum`, `active_account`, `student`, `30` |
| `POST` | `/api/requests/{docRequest}/payments` | `sanctum`, `active_account`, `student`, `30` |
| `POST` | `/api/requests/{docRequest}/payments/{payment}/verify` | `sanctum`, `active_account`, `student`, `30` |

### Staff (`staff` gate)

| Method | Path | Middleware |
|---|---|---|
| `GET` | `/api/requests/{docRequest}/stages` | `sanctum`, `active_account`, `staff`, `60` |
| `GET` | `/api/stages` | `sanctum`, `active_account`, `staff`, `60` |
| `GET` | `/api/stages/my-cases` | `sanctum`, `active_account`, `staff`, `60` |
| `POST` | `/api/requests/{docRequest}/stages/{stage}/claim` | `sanctum`, `active_account`, `staff`, `60` |
| `PATCH` | `/api/requests/{docRequest}/stages/{stage}/resolve` | `sanctum`, `active_account`, `staff`, `60` |
| `GET` | `/api/pickup/receipts/{code}` | `sanctum`, `active_account`, `staff`, `60`, `30` |
| `POST` | `/api/pickup/handovers` | `sanctum`, `active_account`, `staff`, `60` |
| `POST` | `/api/pickup/handovers/override` | `sanctum`, `active_account`, `staff`, `60` |
| `GET` | `/api/pickup/awaiting` | `sanctum`, `active_account`, `staff`, `60` |

### Department Admin (`dept_admin` gate)

| Method | Path | Middleware |
|---|---|---|
| `GET` | `/api/dept-admin/requests` | `sanctum`, `active_account`, `dept_admin`, `60` |
| `PATCH` | `/api/dept-admin/stages/{stage}/reassign` | `sanctum`, `active_account`, `dept_admin`, `60` |

### Super Admin (`super_admin` gate)

| Method | Path | Middleware |
|---|---|---|
| `GET/POST` | `/api/admin/{faculties\|departments\|programmes\|request-types}` | `sanctum`, `active_account`, `super_admin`, `60` |
| `PATCH/DELETE` | `/api/admin/{faculties\|departments\|programmes\|request-types}/{id}` | `sanctum`, `active_account`, `super_admin`, `60` |
| `GET/POST` | `/api/admin/users` | `sanctum`, `active_account`, `super_admin`, `60` |
| `GET/PATCH/DELETE` | `/api/admin/users/{user}` | `sanctum`, `active_account`, `super_admin`, `60` |
| `PATCH` | `/api/admin/users/{user}/admin-level` | `sanctum`, `active_account`, `super_admin`, `60` |
| `PATCH` | `/api/admin/users/{user}/disable` | `sanctum`, `active_account`, `super_admin`, `60` |
| `PATCH` | `/api/admin/users/{user}/enable` | `sanctum`, `active_account`, `super_admin`, `60` |
| `GET` | `/api/admin/stats` | `sanctum`, `active_account`, `super_admin`, `60` |
| `GET` | `/api/admin/requests` | `sanctum`, `active_account`, `super_admin`, `60` |
| `GET` | `/api/admin/requests/{request}` | `sanctum`, `active_account`, `super_admin`, `60` |
| `PATCH` | `/api/admin/requests/{request}/pickup-office` | `sanctum`, `active_account`, `super_admin`, `60` |
| `GET` | `/api/admin/audit-log` | `sanctum`, `active_account`, `super_admin`, `60` |
| `GET` | `/api/admin/administrative-actions` | `sanctum`, `active_account`, `super_admin`, `60` |

**Removed:** `PATCH /api/requests/{request}/collect` is not registered. Collection is recorded only by the staff handover endpoints below.

---

## Pickup Receipts

A request that reaches `ready` is issued exactly one receipt by `RequestReceiptObserver` → `ReceiptIssuer`. The code is normally the only thing that authorises the document to leave the office, and `PATCH /api/requests/{request}/collect` **no longer exists** — only a staff handover can move a request to `collected`.

**Code format:** six characters from the Crockford base32 alphabet `0123456789ABCDEFGHJKMNPQRSTVWXYZ` (no `I`, `L`, `O`, `U`), stored in `receipts.code`; the printed number is derived as `{prefix}-{issue year}-{code}` (default prefix `CD`, year in `Africa/Douala`), e.g. `CD-2026-4F7QK2`. Codes are unique, and a request can never have a second receipt.

### Student

| Method | Path | Notes |
|---|---|---|
| `GET` | `/api/requests/{request}/receipt` | JSON receipt; 404 when the request has none |
| `GET` | `/api/requests/{request}/receipt.pdf?format=a5\|a4\|a6` | PDF, default `a5`; 422 for an unsupported format; served inline as `receipt-{code}.pdf` |

**Auth:** `sanctum` + `active_account`, 60/minute. The owning student or a Super Admin may read them; **anyone else, including collection-desk staff, receives 403**. The PDF stays reachable after collection — it is the permanent record.

`GET /api/requests/{request}/receipt` returns a single `data` object:

```json
{
  "receipt": { "code": "CD-2026-4F7QK2", "issued_at": "…", "download_url": "…" },
  "student": { "name": "…", "matricule": "…", "level": "400", "programme": "…", "department": "…", "faculty": "…" },
  "document": { "type": "…", "tier": "…", "description": "…", "submitted_at": "…", "ready_at": "…" },
  "payments": [ { "type": "initial", "reference": "…", "provider": "…", "amount": 2500, "currency": "XAF", "paid_at": "…" } ],
  "total_paid": 2500,
  "currency": "XAF",
  "office": { "id": 4, "name": "Transcripts & Records", "instructions": "…" }
}
```

`GET /api/requests/{request}` and `GET /api/admin/requests/{request}` also return:

```json
"pickup_office": {
  "id": 4,
  "name": "Transcripts & Records",
  "instructions": "First floor, 8:00–15:00."
},
"receipt": { "code": "CD-2026-4F7QK2", "issued_at": "…", "download_url": "…" },
"pickup": { "collected_at": "…", "office_name": "…", "received_by_note": null }
```

The admin detail response's `pickup` block additionally includes `handed_over_by` and `is_override`.

### Collection desk (any staff member, scoped to their departments)

| Method | Path | Notes |
|---|---|---|
| `GET` | `/api/pickup/receipts/{code}` | Verify a code; full student/document/payment identity; 30/minute (effective; also inside the 60/minute group) |
| `POST` | `/api/pickup/handovers` | `{ receipt_code, received_by_note? }` — the only path to `collected` |
| `GET` | `/api/pickup/awaiting` | Read-only list of ready requests held by the actor's departments |
| `POST` | `/api/pickup/handovers/override` | `{ request_id, reason, received_by_note? }` — collection-office Dept Admin or Super Admin |

**Lookup response:** a single `data` object with `state` (`ready` or `collected`), `receipt`, `student`, `document` (including `request_id`), `payments`, `total_paid`, `currency`, `office`, and `pickup` (`collected_at`, `office_name`, `handed_over_by`, `received_by_note`, `is_override`) or `null`.

**Awaiting list response:** `data` array of `{request_id, document_type, tier, student_name, matricule, ready_at, age_days, aged}`. It deliberately contains no receipt code; `aged` is true from 30 days. There is no release action on this list.

**Handover body:** `receipt_code` (required, max 32) and `received_by_note` (nullable, max 150). **Override body:** `request_id` (required, exists), `reason` (required, 10–500), `received_by_note` (nullable, max 150).

Codes are accepted as printed (`CD-2026-4F7QK2`), bare (`4F7QK2`), in any case, or without separators. `O`, `I` and `L` are read as `0`, `1` and `1`.

| Case | Status | Message |
|---|---|---|
| Unknown code, or a code belonging to another office | 404 | `No receipt found for your office.` |
| Handover attempted by staff outside the pickup office | 404 | `No receipt found for your office.` |
| Already handed over | 409 | `This document has already been handed over.` |
| Not `ready` | 409 | `This request is not ready for collection.` |
| Ordinary staff (or another office's Dept Admin) attempting an override | 403 | `Only the collection office's administrator can override.` |
| Super Admin/office admin overrides a non-`ready` or already-collected request | 409 | As above (`not ready` / `already handed over`) |

**Responses:** handover → `{"message": "Document handed over.", "pickup": PickupRecordResource}`; override → `{"message": "Document handed over without a receipt.", "pickup": PickupRecordResource}`.

**Side effects of a release (either path):** locks the request row, inserts the unique `pickup_records` row (office snapshot, staff name, `collected_at`, optional note, `is_override` + reason), sets `requests.status = collected`, writes `status_history`, records an outbox event, and notifies the student.

### Super Admin

| Method | Path | Notes |
|---|---|---|
| `PATCH` | `/api/admin/requests/{request}/pickup-office` | `{ pickup_department_id, reason }` — re-point one request; audited in `administrative_actions`; 409 once collected |

`reason` is validated to 10–500 characters. The action updates `pickup_department_id` + `pickup_office_name_snapshot`, writes an append-only `request.pickup_office_repointed` administrative action (with before/after values and the reason), and creates an in-app notification telling the student to download the receipt again.

### Request-type configuration

`POST/PATCH /api/admin/request-types` accepts `pickup_department_id` (nullable; required in practice before students can submit against the type) and `collection_instructions` (max 1000). Types with no pickup office are omitted from `GET /api/request-types`, submitting against one returns 422, and deleting a department used as a pickup office returns 409.

### Operational command

`php artisan receipts:backfill [--dry-run]` issues receipts for requests already `ready` that have none. It never touches `collected` requests and is safe to run repeatedly.
