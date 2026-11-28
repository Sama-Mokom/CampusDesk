# CampusDesk — User Roles, Permissions & Flows

**Last reviewed:** 7 October 2026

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
| View all requests | ❌ | ❌ | ❌ | ✅ |
| View department queue | ❌ | ✅ | ✅ | ✅ |
| Claim a stage | ❌ | ✅ (own dept only) | ✅ | ✅ |
| Resolve a stage | ❌ | ✅ (own claim only) | ✅ | ✅ |
| Reassign a claimed stage | ❌ | ❌ | ✅ (own dept) | ❌ |
| Reopen rejected request | ✅ | ❌ | ❌ | ✅ |
| Upload attachments | ✅ | ❌ | ❌ | ❌ |
| View attachments | ✅ (own) | ✅ (request-route department or assigned) | ✅ (request-route department or assigned) | ✅ |
| Manage users | ❌ | ❌ | ❌ | ✅ |
| Manage departments/faculties | ❌ | ❌ | ❌ | ✅ |
| Manage request types | ❌ | ❌ | ❌ | ✅ |
| View request/stage status audit log | ❌ | ❌ | ❌ | ✅ |
| Receive email notifications | ✅ | ❌ | ❌ | ❌ |

**Note:** Super Admin management and status-history access are enforced by the protected `/api/admin` routes. Department admins can reassign claimed stages in their primary department; they do not have access to the system-wide status log.

**Implementation update:** Department-admin reassignment is enforced by `GET /api/dept-admin/requests` and `PATCH /api/dept-admin/stages/{stage}/reassign`. The effective scope is the admin's primary department. Super Admin management and request-status audit endpoints are live under `/api/admin`.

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
    L->>L: Validate credentials (LoginRequest::authenticate)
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
    L->>L: student middleware checks role
    L-->>AX: { data: [...] }
    AX-->>S: response
    S-->>V: unwrapped array
```

On 401 response:
```
Axios response interceptor → clears localStorage → window.location.href = '/login'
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

    St->>SD: Fill form, select type, attach files
    SD->>RS: createRequest(payload)
    RS->>RS: Build FormData (if files) or JSON
    RS->>RC: POST /api/requests
    RC->>RC: StoreRequestRequest validates
    RC->>DB: BEGIN TRANSACTION
    RC->>RCS: createForStudent(user, type, description)
    RCS->>DB: INSERT requests (status=pending)
    RCS->>SGS: Resolve symbolic department sequence
    loop for each department in sequence
        RCS->>DB: INSERT request_stages (sequence_order=n, status=pending)
    end
    RCS->>DB: INSERT status_history (old=null, new=pending, changed_by=null)
    RC->>DB: Store files, then INSERT attachments (if any)
    RC->>DB: COMMIT
    RC-->>SD: RequestResource (with stages, attachments, status_history)
    SD->>SD: Show confirmation, add new request to list
```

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
    RSC->>DB: lockForUpdate(predecessor stage, if seq > 1)
    RSC->>DB: Verify status=pending, handled_by=null
    RSC->>DB: UPDATE stage: status=in_review, handled_by=A
    RSC->>DB: UPDATE request: status=in_review
    RSC->>DB: INSERT parent status_history (request_stage_id=null, changed_by=A)
    RSC->>DB: COMMIT
    RSC-->>S1: 200 "Stage claimed"

    S1->>RSC: PATCH .../stages/{stage}/resolve {status: approved}
    RSC->>DB: Verify handled_by=A, status=in_review
    RSC->>DB: UPDATE stage: status=approved, staff_note=...
    RSC->>RSC: handleApproval() — more stages exist → request.status=forwarded
    RSC->>DB: UPDATE request: status=forwarded
    RSC->>DB: COMMIT
    RSC-->>S1: 200 "Stage resolved."
    S2->>RSC: GET /api/stages
    RSC-->>S2: Stage 2 now included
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
    [*] --> pending : student submits
    pending --> in_review : staff claims first stage
    in_review --> forwarded : stage approved,\nmore stages remain
    forwarded --> in_review : next staff claims
    in_review --> ready : final stage approved
    in_review --> rejected : stage rejected
    in_review --> in_review : department admin reassigns handler\n(no request-status change)
    rejected --> pending : student or super admin reopens\n(is_reopened=true,\nrejected stage reset and requeued)
    ready --> collected : student marks collected
    collected --> [*]
```

## Stage-Level State Machine

```mermaid
stateDiagram-v2
    [*] --> pending
    pending --> in_review : staff claims\n(predecessor must be\napproved if not first stage)
    in_review --> approved : staff approves
    in_review --> rejected : staff rejects
    in_review --> in_review : department admin hands off\nclaimed work; status unchanged
    approved --> [*]
    rejected --> [*]
```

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
- `/student` — requires `requiresAuth: true`, `roles: ['student']`
- `/staff` — requires `requiresAuth: true`, `staffLevel: 'plain'` (admin_level must be null)
- `/dept-admin` — requires `requiresAuth: true`, `staffLevel: 'dept_admin'`
- `/admin` — requires `requiresAuth: true`, `staffLevel: 'super_admin'`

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
    participant RSC as RequestStageController (resolve/claim)
    participant RO as RequestStageObserver
    participant JQ as jobs table (queue)
    participant QW as queue:work process
    participant M as Mailtrap (dev)
    participant ST as Student (email inbox)

    RSC->>RSC: stage.update({status: ...})
    RO->>RO: Observer fires after stage update
    RO->>RO: isDirty('status') check
    RO->>RO: Insert stage status_history (authenticated user ID when available)
    RO->>JQ: SendRequestStatusNotification::dispatch(student, request, newStatus)
    QW->>QW: queue worker is running
    QW->>JQ: Pick up job
    QW->>M: Mail::to(student)->send(RequestStatusUpdated)
    M->>ST: Email: "Update on your {request_type} request"
```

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
    App->>DB: Normalise code → look up receipt
    alt Code belongs to another office
        App-->>St: 404 "No receipt found for your office."
    else Code found
        App-->>St: Student, document, payments, office, state
    end
    St->>St: Compare matricule with the physical ID
    St->>App: Hand over document (confirm)
    App->>DB: pickup_records + status collected + history + outbox event
    App-->>St: "Document handed over and recorded."
    App-->>DB: Notification for the student
```

A second attempt on the same code returns `409 This document has already been handed over.`
Two staff cannot both succeed: the service locks the request row and
`pickup_records.request_id` is unique.

### 8.3 Representative collection

A representative may collect with the physical receipt plus a photocopy of the student's
school ID. The system proves which request the document belongs to, not who the person is;
the staff member's identity check remains the human control, and the handover record names
the staff member, the request and the time.

### 8.4 No receipt presented

Ordinary staff cannot release without a code, and the awaiting-pickup list offers no release
action. The collection office's administrator (or a Super Admin) may release with a mandatory
written reason; the record is flagged `is_override` with the reason attached, and the status
history says so. There is no receipt regeneration path by design.
