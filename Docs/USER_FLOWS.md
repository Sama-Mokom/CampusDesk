# CampusDesk — User Roles, Permissions & Flows

**Last reviewed:** 4 December 2026

## User Roles

| Role | Storage | Description |
|------|---------|-------------|
| Student | `users.role = 'student'` + `student_profiles` row | Submits and tracks requests |
| Staff (plain) | `users.role = 'staff'` + `staff_profiles.admin_level = null` | Processes stages in their department(s) |
| Department Admin | `users.role = 'staff'` + `staff_profiles.admin_level = 'dept_admin'` | Oversees primary department, reassigns stages |
| Super Admin | `users.role = 'staff'` + `staff_profiles.admin_level = 'super_admin'` | Full system management |

**Seeder note:** `DepartmentStaffSeeder` automatically elevates each department's primary staff to `dept_admin`. Every department is guaranteed exactly one primary (dept_admin) staff member after seeding.

## Permission Matrix

| Action | Student | Staff | Dept Admin | Super Admin |
|---|---|---|---|---|
| Submit a request | ✅ | ❌ | ❌ | ❌ |
| View own requests | ✅ | ❌ | ❌ | ❌ |
| View any request detail | ❌ | ✅ | ✅ | ✅ |
| Pay request fee / switch tier (awaiting payment) | ✅ (owner) | ❌ | ❌ | ❌ |
| View department queue | ❌ | ✅ | ✅ | ✅ (API only) |
| Claim a stage | ❌ | ✅ (own dept only) | ✅ (own dept) | ✅ (API only, if assigned) |
| Resolve a stage | ❌ | ✅ (own claim only) | ✅ (own claim only) | ✅ (own claim only) |
| Reassign a claimed stage | ❌ | ❌ | ✅ (primary dept) | ❌ |
| Reopen rejected request | ✅ (owner) | ❌ | ❌ | ✅ |
| Upload attachments | ✅ | ❌ | ❌ | ❌ |
| View attachments | ✅ (own) | ✅ (request-route department or assigned) | ✅ (request-route department or assigned) | ✅ |
| Download receipt PDF / read receipt endpoint | ✅ (own) | ❌ | ❌ | ✅ |
| Look up a receipt code at the counter | ❌ | ✅ (own pickup department) | ✅ (own pickup department) | ✅ (if assigned to that department) |
| Record a handover against a receipt | ❌ | ✅ (own pickup department) | ✅ (own pickup department) | ✅ (if assigned; otherwise use override) |
| Release without a receipt (override) | ❌ | ❌ | ✅ (own pickup department) | ✅ |
| Re-point a request's collection office | ❌ | ❌ | ❌ | ✅ |
| Manage users | ❌ | ❌ | ❌ | ✅ |
| Disable/enable users | ❌ | ❌ | ❌ | ✅ |
| Manage departments/faculties | ❌ | ❌ | ❌ | ✅ |
| Manage request types, tiers, pickup offices | ❌ | ❌ | ❌ | ✅ |
| View request/stage status audit log | ❌ | ❌ | ❌ | ✅ |
| View administrative action log | ❌ | ❌ | ❌ | ✅ |
| Receive email notifications | ✅ | ❌ | ❌ | ❌ |
| Change theme (light/dark/system) | ✅ | ✅ | ✅ | ✅ |

**Notes:**
- "API only" means the route is open to any `role = 'staff'` user through the `staff` gate, but the Super Admin UI does not expose a queue page; Super Admin work is done from `/admin`.
- Super Admins cannot use `PATCH /api/dept-admin/stages/{stage}/reassign` (that route is behind the `dept_admin` gate). Collection-desk staff cannot call the receipt JSON/PDF endpoints — only the owning student or a Super Admin can — but the staff request-detail resource does include the receipt code; the counter lookup returns the identity data instead.
- Department admins only see and reassign work in their **primary** department; a stage in another department is 403 for reassignment.
- Super Admin management and status-history access are enforced by the protected `/api/admin` routes. Department admins do not have access to the system-wide status or administrative logs.

**Implementation update:** Department-admin reassignment is enforced by `GET /api/dept-admin/requests` and `PATCH /api/dept-admin/stages/{stage}/reassign`. The effective scope is the admin's primary department. Super Admin management and request-status audit endpoints are live under `/api/admin`; counter handover lives under `/api/pickup` and is closed to students.

---

## Authentication Flow

```mermaid
sequenceDiagram
    participant U as User (browser)
    participant V as Vue SPA
    participant A as Axios (api.ts)
    participant L as Laravel API

    U->>V: Enter email + password
    V->>A: login(credentials)
    A->>L: POST /api/login
    L->>L: Validate credentials (LoginRequest::authenticate; disabled_at must be null)
    L->>L: createToken() via Sanctum
    L-->>A: { token, user: {..., student_profile/staff_profile} }
    A-->>V: user object
    V->>V: useAuth().setUser(user)
    V->>V: localStorage.setItem('token', token)
    V->>V: localStorage.setItem('user', JSON)
    V->>V: router.replace(homePathForUser()) based on role
```

Every subsequent request:
```mermaid
sequenceDiagram
    participant V as Vue Component
    participant S as Service (e.g. requests.ts)
    participant AX as Axios instance
    participant L as Laravel API

    V->>S: fetchRequests()
    S->>AX: api.get('/requests')
    AX->>AX: Request interceptor reads localStorage token
    AX->>AX: Sets Authorization: Bearer {token}
    AX->>L: GET /api/requests (with header)
    L->>L: auth:sanctum middleware validates token
    L->>L: active_account rejects disabled accounts (401 ACCOUNT_DISABLED)
    L->>L: student middleware checks role
    L-->>AX: { data: [...] }
    AX-->>S: response
    S-->>V: unwrapped array
```

On 401 response:
```
Axios response interceptor → clears `token` + `user` from localStorage → window.location.replace('/login')
```

---

## Student Request Submission Flow

```mermaid
sequenceDiagram
    participant St as Student
    participant SD as StudentNewRequestPage.vue
    participant RS as requests.ts
    participant RC as RequestController
    participant RCS as RequestCreationService
    participant SGS as StageGenerationService
    participant DB as Database

    St->>SD: Fill form, select type + tier, attach files
    SD->>RS: createRequest(payload)
    RS->>RS: Build FormData (if files) or JSON
    RS->>RC: POST /api/requests
    RC->>RC: StoreRequestRequest validates (tier belongs to type; file types/size)
    RC->>DB: BEGIN TRANSACTION
    RC->>RCS: createForStudent(user, type, description, tierId)
    RCS->>RCS: Reject if type has no pickup office (422)
    RCS->>DB: INSERT requests (status=awaiting_payment, tier + office snapshots)
    RCS->>SGS: Resolve symbolic department sequence
    loop for each department in sequence
        RCS->>DB: INSERT request_stages (sequence_order=n, status=pending)
    end
    RCS->>DB: INSERT status_history (old=null, new=awaiting_payment, changed_by=null)
    RC->>DB: Store files, then INSERT attachments (if any)
    RC->>DB: INSERT request_events (request.created)
    RC->>DB: COMMIT
    RC-->>SD: 201 RequestResource (amount_due, pickup_office, stages)
    SD->>SD: Show payment panel (awaiting_payment), not a queue confirmation
```

The request does not enter any staff queue in this step: `awaiting_payment` is filtered out of `GET /api/stages` and blocked in `claim` until the fee payment succeeds.

---

## Fee Payment & Tier Flow

```mermaid
sequenceDiagram
    participant St as Student
    participant PP as StudentPaymentPanel.vue
    participant API as PaymentController / PaymentService
    participant DB as Database
    participant GW as Payment gateway (fake, fapshi, notchpay)

    St->>PP: Choose hosted checkout or direct mobile-money push
    PP->>API: POST /api/requests/{id}/payments
    API->>API: Require status=awaiting_payment and amount_due > 0
    API->>DB: Expire prior pending/processing payments
    API->>DB: INSERT payment (pending, expires_at=+30 min)
    API->>GW: initiateHosted() or initiateDirectPush()
    GW-->>API: provider_transaction_id / checkout_url / status
    API-->>PP: 201 PaymentResource
    alt hosted checkout
        St->>GW: Pay on provider page
    else direct push
        GW-->>St: USSD prompt; student approves
    end
    St->>PP: "I have completed payment — Verify status" (or 8s poll)
    PP->>API: POST .../payments/{payment}/verify
    API->>GW: fetchStatus(payment)
    GW-->>API: successful | failed | expired | processing
    alt successful
        API->>DB: payment=successful; request=pending; amount_paid += amount
        API->>DB: status_history + request_events + notification
        API-->>PP: payment + updated request
    else failed/expired
        API->>DB: payment terminal; request stays awaiting_payment
        API-->>PP: failure_reason; retry offered
    end
    Note over GW,API: Providers may instead POST /api/webhooks/payments/{provider}<br/>signature-verified, same syncStatus path
```

**Tier switching:** `PATCH /api/requests/{id}/tier` is allowed only while `awaiting_payment`. For an initial request it replaces the tier snapshot and the amount due; for a reopened request it either records a `pending_upgrade_tier_id` (and a top-up payment is required) or cancels the upgrade and reopens at the already-paid tier.

**Reopen with upgrade:** a rejected request can be reopened free at the same tier (immediate `pending`) or at a higher tier (`awaiting_payment` + pending upgrade). The top-up amount is `new tier fee − amount_paid`; only a successful `reopen_upgrade` payment re-queues the rejected stage and applies the new tier snapshot.

---

## Staff Claim & Resolve Flow (with concurrency fix)

```mermaid
sequenceDiagram
    participant S1 as Staff Member A (Dept X)
    participant S2 as Staff Member B (Dept Y)
    participant RSC as RequestStageController
    participant DB as Database (locked rows)

    S2->>RSC: GET /api/stages (queue for Dept Y)
    RSC->>DB: whereExists(predecessor approved OR seq=1)
    DB-->>RSC: Stage 2 EXCLUDED (predecessor not approved)
    RSC-->>S2: Empty/filtered queue — Stage 2 not visible

    S1->>RSC: POST .../stages/{stage}/claim
    RSC->>DB: BEGIN TRANSACTION + lockForUpdate(stage)
    RSC->>DB: Verify request.status != awaiting_payment (422)
    RSC->>DB: lockForUpdate(predecessor stage, if seq > 1)
    RSC->>DB: Verify status=pending, handled_by=null (409 if claimed)
    RSC->>DB: UPDATE stage: status=in_review, handled_by=A
    RSC->>DB: UPDATE request: status=in_review
    RSC->>DB: INSERT parent status_history (request_stage_id=null, changed_by=A)
    RSC->>DB: INSERT request_events(request_stage.claimed) + notification
    RSC->>DB: COMMIT
    RSC-->>S1: 200 "Stage claimed"

    S1->>RSC: PATCH .../stages/{stage}/resolve {status: approved}
    RSC->>DB: Verify handled_by=A, status=in_review
    RSC->>DB: UPDATE stage: status=approved, staff_note=...
    RSC->>DB: RequestStageObserver INSERT stage status_history
    RSC->>RSC: handleApproval() — more stages exist → request.status=forwarded
    RSC->>DB: INSERT parent status_history + request_events + notification
    RSC->>DB: COMMIT
    RSC-->>S1: 200 "Stage resolved."
    Note over RSC,DB: Final stage instead: request.status=ready,<br/>RequestReceiptObserver INSERTs the receipt,<br/>and the ready email carries the receipt PDF
    S2->>RSC: GET /api/stages
    RSC-->>S2: Stage 2 now included (predecessor approved)
    S2->>RSC: POST .../stages/{stage2}/claim
    RSC-->>S2: 200 "Stage claimed"
```

---

## Department-Admin Reassignment Flow

Department-admin oversight is restricted to the administrator's **primary** department. The overview endpoint includes every stage that passed through that department, while reassignment is deliberately narrower: only an already claimed `in_review` stage can move from one eligible staff member to another.

```mermaid
sequenceDiagram
    participant DA as Department Admin
    participant UI as DeptAdminRequestsPage.vue
    participant API as DeptAdminController
    participant DB as Database
    participant RS as Receiving Staff

    DA->>UI: Select an in-review claimed stage and recipient
    UI->>API: PATCH /api/dept-admin/stages/{stage}/reassign
    API->>API: Verify dept_admin role
    API->>DB: Resolve admin's primary department
    API->>DB: BEGIN + lockForUpdate(stage)
    API->>API: Verify stage belongs to primary department
    API->>API: Verify status=in_review and handled_by is set
    API->>API: Verify recipient is staff in that department
    API->>DB: UPDATE request_stages.handled_by
    API->>DB: INSERT stage_reassignments
    API->>DB: COMMIT
    API->>DB: afterCommit INSERT notifications(type=stage_reassigned)
    API-->>UI: Updated stage and handler
    UI-->>DA: Refresh overview and show success
    RS->>UI: Sees the case in My Active Cases after refresh
```

### Reassignment decision table

| Condition | Result |
|---|---|
| Stage is pending/unclaimed | Rejected; staff must use the normal atomic claim flow |
| Stage is claimed and `in_review` in primary department | Eligible for reassignment |
| Stage is approved or rejected | Rejected; resolved work cannot be reassigned |
| Recipient is a student or staff outside the primary department | Rejected |
| Admin reassigns their own claimed stage | Allowed, subject to the same recipient rule |
| Recipient equals existing handler | Rejected as a no-op |

Direct assignment of pending/unclaimed stages is intentionally deferred. It must not bypass the existing claim transaction or sequential-routing guard.

## Request Lifecycle State Machine

```mermaid
stateDiagram-v2
    [*] --> awaiting_payment : student submits request
    awaiting_payment --> pending : fee payment confirmed\n(verify or webhook)
    awaiting_payment --> awaiting_payment : tier switched / payment failed\n(active payment expired)
    awaiting_payment --> pending : upgrade cancelled while reopened\n(current tier already paid)
    pending --> in_review : staff claims next stage
    in_review --> forwarded : stage approved,\nmore stages remain
    forwarded --> in_review : next staff claims
    in_review --> ready : final stage approved\n(receipt is issued)
    in_review --> rejected : stage rejected
    in_review --> in_review : department admin reassigns handler\n(no request-status change)
    rejected --> pending : student or super admin reopens\nsame tier (is_reopened=true,\nrejected stage reset and requeued)
    rejected --> awaiting_payment : reopen with higher tier\n(pending_upgrade_tier_id set,\ntop-up payment required)
    ready --> collected : staff hand over document\n(receipt lookup or override)
    collected --> [*]
```

`draft` exists as a constant but no current endpoint creates a request in it. In the HTTP application path, `collected` has exactly one producer: `PickupHandoverService::release()`. The seeder's `SeedRequestProgressionService` writes the same `collected` + `pickup_records` pair directly when building fixtures.

## Stage-Level State Machine

```mermaid
stateDiagram-v2
    [*] --> pending
    pending --> in_review : staff claims\n(predecessor must be\napproved if not first stage;\nrequest must not be awaiting_payment)
    in_review --> approved : staff approves
    in_review --> rejected : staff rejects
    in_review --> in_review : department admin hands off\nclaimed work; status unchanged
    approved --> [*]
    rejected --> pending : request reopened
    rejected --> [*]
```

A stage row stays `pending` while its parent is `awaiting_payment`; it simply cannot be claimed until payment succeeds.

---

## Role-Based Post-Login Routing (Frontend)

```mermaid
flowchart TD
    A[Login success] --> B{user.role?}
    B -->|student| C["/student"]
    B -->|staff| D{staff_profile.admin_level?}
    D -->|null| E["/staff"]
    D -->|dept_admin| F["/dept-admin"]
    D -->|super_admin| G["/admin"]
```

Implemented in `router/index.ts`'s `homePathForUser()` function, reading from `useAuth().user`.

Route guard logic:
- `/student` — requires `requiresAuth: true`, `roles: ['student']`; children `requests`, `requests/new`, `requests/:id`
- `/staff` — requires `requiresAuth: true`, `staffLevel: 'plain'` (admin_level must be null); children `queue`, `cases`, `pickup`
- `/dept-admin` — requires `requiresAuth: true`, `staffLevel: 'dept_admin'`; children `requests`, `pickup`
- `/admin` — requires `requiresAuth: true`, `staffLevel: 'super_admin'`; children `requests`, `users`, `faculties`, `departments`, `programmes`, `request-types`, `history`

The collection desk is the same `PickupPage.vue` at `/staff/pickup` and `/dept-admin/pickup`; Super Admins act through `AdminPickupActions` on the admin request detail instead.

---

## Document Viewing Flow (Secure Blob Pattern)

```mermaid
sequenceDiagram
    participant U as User (Student/Staff)
    participant DV as DocumentViewer.vue
    participant AX as Axios
    participant AC as AttachmentController

    U->>DV: Click attachment button
    DV->>AX: GET /api/attachments/{id} (responseType: blob)
    AX->>AX: Interceptor attaches Bearer token
    AX->>AC: Authenticated request
    AC->>AC: Check owner OR Super Admin OR assigned handler OR request-route department staff
    AC->>AC: Storage::disk('local')->exists(file_path)
    AC-->>AX: Binary file stream + Content-Type header
    AX-->>DV: Blob response
    DV->>DV: URL.createObjectURL(blob)
    DV->>U: Render in <img> or <iframe> using blob: URL
    U->>DV: Click same attachment again (or deselect)
    DV->>DV: URL.revokeObjectURL() — free memory
    DV->>U: Viewer collapsed
```

---

## Email Notification Flow

```mermaid
sequenceDiagram
    participant SVC as Business service (claim/resolve/reopen/payment/handover)
    participant NS as RequestStatusNotificationService
    participant DB as Database
    participant RO as RequestStageObserver
    participant JQ as jobs table (queue)
    participant QW as queue:work process
    participant M as Mailtrap (dev)
    participant ST as Student (email inbox)

    SVC->>RO: stage.update({status: ...})
    RO->>DB: INSERT stage status_history (authenticated user, else handled_by)
    SVC->>NS: notifyStudent(request, newStatus)
    NS->>DB: INSERT notifications(user_id=student)
    NS->>JQ: SendRequestStatusNotification::dispatch(...)->afterCommit()
    QW->>JQ: Pick up job
    QW->>M: Mail::to(student)->send(RequestStatusUpdated)
    M->>ST: Email: "Update on your {request_type} request"
    Note over M,ST: When newStatus = ready, the A5 receipt PDF is attached.<br/>A render failure is reported but the email is still sent.
```

The observer only records stage history; it does **not** dispatch mail. Mail is queued by `RequestStatusNotificationService`, which is called from the claim, resolve, reopen, payment-confirmation, upgrade and handover paths.

**Note:** The queue worker must be running. Use `composer run dev-mail` to start Laravel, the worker, and Vite together. `composer run dev` does not start a worker.

---

## In-App Reassignment Notification Flow

```mermaid
sequenceDiagram
    participant TX as Reassignment transaction
    participant N as Notification model
    participant DB as Database
    participant B as NotificationBell.vue
    participant Staff as Receiving staff member

    TX->>TX: Commit stage handler update + audit row
    TX->>N: afterCommit create stage_reassigned notification
    N->>DB: INSERT notifications(user_id=recipient)
    Staff->>B: Open or refresh application
    B->>DB: GET /api/notifications via NotificationController
    DB-->>B: Recipient's notifications only
    B-->>Staff: Display reassignment message
```

The notification is created only after a successful database commit, so a failed or rolled-back reassignment cannot generate a recipient alert. This is an in-app notification; it does not add a staff email notification job.

---

## 8. Pickup Receipt and Collection Flow

### 8.1 Student: document is ready

```mermaid
sequenceDiagram
    participant S as Student
    participant App as CampusDesk
    participant Mail as Email
    participant O as Collection office

    App->>App: Final stage approved → status ready
    App->>App: Mint receipt (one per request, immutable code)
    App-->>S: In-app notification "download your pickup receipt"
    App-->>Mail: Ready email + A5 receipt PDF attached
    S->>App: Open request → Collection card
    App-->>S: Office, instructions, receipt number, A5/A4/A6 download
    S->>O: Present printed receipt + student ID
```

The card appears as soon as the request is ready and stays after collection, showing the
handover date and office. The receipt remains downloadable forever.

### 8.2 Staff: releasing a document

```mermaid
sequenceDiagram
    participant St as Collection staff
    participant App as CampusDesk
    participant DB as Database

    St->>App: Type receipt code
    App->>DB: Normalise code (CD prefix, case, dashes, O/I/L) → look up receipt
    alt Code unknown or belongs to another office
        App-->>St: 404 "No receipt found for your office."
    else Code found
        App-->>St: Student, document, payments, office, state
    end
    St->>St: Compare matricule with the physical ID
    St->>App: Hand over document (confirm)
    App->>DB: Lock request; reject if not ready or already collected (409)
    App->>DB: pickup_records + status collected + history + outbox event + notification
    App-->>St: "Document handed over."
    App-->>DB: Notification for the student
```

A second attempt on the same code returns `409 This document has already been handed over.`
A request that is not `ready` returns `409 This request is not ready for collection.`
Two staff cannot both succeed: the service locks the request row and
`pickup_records.request_id` is unique. There is no student-facing collect endpoint or
"mark collected" button — this staff release is the only producer of `collected`.

### 8.3 Representative collection

A representative may collect with the physical receipt plus a photocopy of the student's
school ID. The system proves which request the document belongs to, not who the person is;
the staff member's identity check remains the human control, and the handover record names
the staff member, the request and the time (plus an optional `received_by_note`).

### 8.4 No receipt presented

Ordinary staff cannot release without a code, and the awaiting-pickup list offers no release
action. The collection office's Dept Admin (primary department) or a Super Admin may release
with a mandatory written reason (10–500 chars). The API returns
`403 Only the collection office's administrator can override.` to anyone else, including a
Dept Admin from another office. The record is flagged `is_override` with the reason attached,
and the status history says so. There is no receipt regeneration path by design.

### 8.5 Moving the collection office

A Super Admin may re-point one request while it is not `collected`
(`PATCH /api/admin/requests/{request}/pickup-office`). The reason is required (10–500 chars),
the before/after office is written to `administrative_actions` as
`request.pickup_office_repointed`, and the student is told to download the receipt again for
the updated office. Changing a request type's default office never moves in-flight requests,
because each request snapshots its office at submission.
