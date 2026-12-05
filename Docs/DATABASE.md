# CampusDesk — Database Documentation

**Last reviewed:** 4 December 2026

## Super Admin data integrity

The dashboard uses the existing faculty, department, programme, request type, request type tier, user/profile, request, stage, payment, receipt (`receipts`), pickup (`pickup_records`), and `status_history` tables. Programme `faculty_id` derives from its department. Staff memberships use `department_staff`, with one primary membership selected through the admin API. Referenced records are checked before deletion and return HTTP 409. `status_history` records request and stage transitions only. `administrative_actions` records high-privilege account and custody mutations (`user.disabled`, `user.enabled`, `user.password_rotated`, `request.pickup_office_repointed`), while `request_events` serves as the transactional outbox table for reliable real-time push notification delivery and cache invalidation. Service tiers (`request_type_tiers`) and Mobile Money payments (`payments`) gate request queue admission through the `awaiting_payment` lifecycle state.

## Technology

- **Database:** MySQL (via XAMPP locally; MySQL 8.4 in Docker / staging)
- **ORM:** Laravel Eloquent
- **Charset:** `utf8mb4` / `utf8mb4_unicode_ci`
- **Migrations:** 41 migration files in `database/migrations/`

## Framework support tables

The default Laravel migrations also create `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, and `personal_access_tokens`. `users` is application-owned and is modelled in the ER diagram; the other support tables are framework-managed, have no CampusDesk domain relationships beyond `users`, and are therefore omitted from the diagram. They are listed in the migration history at the end of this document. The queue, cache, and session drivers are `database` in Docker and staging, so `sessions`, `jobs`, `failed_jobs`, `cache`, and `cache_locks` do hold runtime data there.

## Entity Relationship Diagram

```mermaid
erDiagram
    FACULTIES {
        bigint id PK
        string name
        string code UK
        string matricule_prefix UK
        timestamps created_at
    }
    DEPARTMENTS {
        bigint id PK
        bigint faculty_id FK
        string name
        string code UK
        enum type
        timestamps created_at
    }
    PROGRAMMES {
        bigint id PK
        bigint faculty_id FK
        bigint department_id FK
        string name
        string code
        enum degree_type
        timestamps created_at
        unique code_department_id_degree_type
    }
    USERS {
        bigint id PK
        string name
        string email UK
        string password
        enum role
        timestamp disabled_at
        timestamps created_at
    }
    STUDENT_PROFILES {
        bigint id PK
        bigint user_id FK
        bigint faculty_id FK
        bigint department_id FK
        bigint programme_id FK
        string matricule UK
        enum level
        enum status
        timestamps created_at
    }
    STAFF_PROFILES {
        bigint id PK
        bigint user_id FK
        string staff_id UK
        enum admin_level
        timestamps created_at
    }
    DEPARTMENT_STAFF {
        bigint id PK
        bigint staff_profile_id FK
        bigint department_id FK
        boolean is_primary
        timestamps created_at
        unique staff_profile_id_department_id
    }
    REQUEST_TYPES {
        bigint id PK
        string name
        text description
        json default_department_sequence
        bigint pickup_department_id FK
        text collection_instructions
        timestamps created_at
    }
    REQUEST_TYPE_TIERS {
        bigint id PK
        bigint request_type_id FK
        string code
        string name
        text description
        unsignedBigInteger fee_amount
        string currency
        unsignedSmallInteger turnaround_days
        unsignedTinyInteger priority
        boolean is_active
        unsignedTinyInteger sort_order
        timestamps created_at
        unique request_type_id_code
    }
    REQUESTS {
        bigint id PK
        bigint student_id FK
        bigint request_type_id FK
        bigint request_type_tier_id FK
        bigint pending_upgrade_tier_id FK
        string tier_name_snapshot
        unsignedBigInteger fee_amount
        unsignedBigInteger amount_paid
        string currency
        unsignedSmallInteger turnaround_days_snapshot
        unsignedTinyInteger tier_priority
        timestamp paid_at
        timestamp target_ready_at
        bigint pickup_department_id FK
        string pickup_office_name_snapshot
        text description
        enum status
        boolean is_reopened
        timestamps created_at
    }
    PAYMENTS {
        bigint id PK
        bigint request_id FK
        bigint request_type_tier_id FK
        string external_id UK
        string provider
        string provider_transaction_id
        string payment_type
        string checkout_mode
        string payment_method
        string payer_phone
        unsignedBigInteger amount
        string currency
        string status
        text checkout_url
        string failure_reason
        json raw_last_payload
        timestamp initiated_at
        timestamp completed_at
        timestamp expires_at
        timestamps created_at
        unique provider_provider_transaction_id
    }
    RECEIPTS {
        bigint id PK
        bigint request_id FK
        char code UK
        timestamp issued_at
        timestamps created_at
    }
    PICKUP_RECORDS {
        bigint id PK
        bigint request_id FK
        bigint receipt_id FK
        bigint office_department_id FK
        string office_name_snapshot
        bigint handed_over_by FK
        string handed_over_by_name
        timestamp collected_at
        string received_by_note
        boolean is_override
        text override_reason
        timestamps created_at
    }
    REQUEST_STAGES {
        bigint id PK
        bigint request_id FK
        bigint department_id FK
        tinyint sequence_order
        enum status
        bigint handled_by FK
        text staff_note
        timestamps created_at
    }
    STATUS_HISTORY {
        bigint id PK
        bigint request_id FK
        bigint request_stage_id FK
        string old_status
        string new_status
        bigint changed_by FK
        text note
        timestamp changed_at
        timestamps created_at
    }
    ATTACHMENTS {
        bigint id PK
        bigint request_id FK
        string file_path
        string original_name
        string mime_type
        bigint file_size
        timestamps created_at
    }
    NOTIFICATIONS {
        bigint id PK
        bigint user_id FK
        string type
        text message
        boolean read
        timestamp read_at
        timestamps created_at
    }
    STAGE_REASSIGNMENTS {
        bigint id PK
        bigint request_stage_id FK
        bigint from_user_id FK
        bigint to_user_id FK
        bigint reassigned_by FK
        timestamps created_at
    }
    ADMINISTRATIVE_ACTIONS {
        bigint id PK
        bigint actor_id FK
        string action
        string subject_type
        bigint subject_id
        json before_values
        json after_values
        json metadata
        timestamp created_at
    }
    REQUEST_EVENTS {
        uuid id PK
        bigint request_id FK
        string event_name
        smallint schema_version
        bigint aggregate_sequence
        string delivery_status
        json payload
        json audiences
        int attempt_count
        timestamp last_attempt_at
        timestamp published_at
        timestamp failed_at
        text last_error
        timestamps created_at
    }

    FACULTIES ||--o{ DEPARTMENTS : "has"
    FACULTIES ||--o{ PROGRAMMES : "offers"
    DEPARTMENTS ||--o{ PROGRAMMES : "has"
    USERS ||--o| STUDENT_PROFILES : "has"
    USERS ||--o| STAFF_PROFILES : "has"
    STUDENT_PROFILES }o--|| FACULTIES : "belongs to"
    STUDENT_PROFILES }o--|| DEPARTMENTS : "belongs to"
    STUDENT_PROFILES }o--|| PROGRAMMES : "enrolled in"
    STAFF_PROFILES ||--o{ DEPARTMENT_STAFF : "assigned via"
    DEPARTMENTS ||--o{ DEPARTMENT_STAFF : "has staff via"
    REQUEST_TYPES ||--o{ REQUEST_TYPE_TIERS : "offers"
    REQUEST_TYPES ||--o{ REQUESTS : "categorises"
    DEPARTMENTS ||--o{ REQUEST_TYPES : "default collection office"
    REQUEST_TYPE_TIERS ||--o{ REQUESTS : "selected tier"
    REQUEST_TYPE_TIERS ||--o{ REQUESTS : "upgrade tier"
    USERS ||--o{ REQUESTS : "submits"
    DEPARTMENTS ||--o{ REQUESTS : "collection office"
    REQUESTS ||--|{ REQUEST_STAGES : "has stages"
    REQUESTS ||--o{ PAYMENTS : "has payments"
    REQUEST_TYPE_TIERS ||--o{ PAYMENTS : "priced at"
    REQUESTS ||--o| RECEIPTS : "has receipt"
    REQUESTS ||--o| PICKUP_RECORDS : "handover"
    RECEIPTS ||--o| PICKUP_RECORDS : "presented for"
    DEPARTMENTS ||--o{ PICKUP_RECORDS : "handed over at"
    USERS ||--o{ PICKUP_RECORDS : "handed over by"
    DEPARTMENTS ||--o{ REQUEST_STAGES : "handles"
    USERS ||--o| REQUEST_STAGES : "handles_by"
    REQUESTS ||--o{ ATTACHMENTS : "has"
    REQUESTS ||--o{ STATUS_HISTORY : "logs"
    REQUEST_STAGES ||--o{ STATUS_HISTORY : "logs"
    USERS ||--o{ STATUS_HISTORY : "changed_by"
    USERS ||--o{ NOTIFICATIONS : "receives"
    REQUEST_STAGES ||--o{ STAGE_REASSIGNMENTS : "handoff audit"
    USERS ||--o{ STAGE_REASSIGNMENTS : "previous handler"
    USERS ||--o{ STAGE_REASSIGNMENTS : "new handler"
    USERS ||--o{ STAGE_REASSIGNMENTS : "administrator actor"
    USERS ||--o{ ADMINISTRATIVE_ACTIONS : "actor"
    REQUESTS ||--o{ REQUEST_EVENTS : "outbox events"
```

## Table Definitions

### `faculties`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | auto-increment |
| name | string | e.g. "Faculty of Engineering & Technology" |
| code | string(20) UK | e.g. "FET" |
| matricule_prefix | string UK | e.g. "FE" — used for auto-generating student matricules |
| created_at / updated_at | timestamps | |

**Note:** `matricule_prefix` was added in migration `2026_07_21_090019_add_matricule_prefix_to_faculties_table`. The `Faculty.$fillable` includes `matricule_prefix`. The seeder populates this from `FacultyMatriculeMapper`.

### `departments`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | |
| faculty_id | bigint FK | → faculties.id, cascadeOnDelete |
| name | string | e.g. "Computer Engineering" |
| code | string(20) UK | e.g. "CE" |
| type | enum | `academic` \| `records` \| `admin` — added migration `2026_07_27_000001` |
| created_at / updated_at | timestamps | |

**Design note:** The `type` column classifies departments for routing logic. `FACULTY_RECORDS` symbolic token resolution uses `Department::where('type', 'records')`. The `Department.$fillable` includes `type`.

### `programmes`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | |
| faculty_id | bigint FK | → faculties.id (denormalised from department; auto-synced via model boot hook) |
| department_id | bigint FK | → departments.id, restrictOnDelete — added migration `2026_07_21_090636` |
| name | string | e.g. "BEng Computer Engineering" |
| code | string(20) | Unique per (code, department_id, degree_type) — see compound unique below |
| degree_type | enum | `BACHELOR` \| `CERTIFICATE` \| `MASTER` \| `PHD` |
| created_at / updated_at | timestamps | |

**Unique constraint:** `(code, department_id, degree_type)` — compound key introduced in migration `2026_07_27_000004`. Earlier migrations used a single-column `code` unique, then `(code, department_id)` — both were too restrictive for UB's programme data.

**Note on degree_type values:** The enum was originally `BSc`, `BEng`, `MEng`, `MSc`, `PhD` and was changed to `BACHELOR`, `CERTIFICATE`, `MASTER`, `PHD` in migration `2026_07_27_000002`.

**Model boot hook:** `Programme::booted()` automatically synchronises `faculty_id` from `department->faculty_id` on `creating` and `updating` (when `department_id` changes). Do not set `faculty_id` manually when creating/updating programmes.

### `users`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | |
| name | string | |
| email | string UK | |
| password | string | hashed |
| role | enum | `student` \| `staff` (default: `student`) |
| email_verified_at | timestamp nullable | |
| remember_token | string nullable | |
| disabled_at | timestamp nullable | index; null = active, timestamp = disabled (added `2026_10_08_000001`) |
| created_at / updated_at | timestamps | |

**Note:** `role` enum was added via separate migration `add_role_to_users_table` after the default Breeze migration. `disabled_at` enables administrative account deactivation and token invalidation.

### `student_profiles`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | |
| user_id | bigint FK | → users.id, cascadeOnDelete |
| faculty_id | bigint FK | → faculties.id, cascadeOnDelete |
| department_id | bigint FK | → departments.id, cascadeOnDelete |
| programme_id | bigint FK | → programmes.id, cascadeOnDelete |
| matricule | string UK | e.g. "FE24A001" — format: {prefix}{year2}{section}{seq3} |
| level | enum | `100` \| `200` \| `300` \| `400` \| `500` \| `600` |
| status | enum | `active` \| `on_leave` \| `graduated` \| `suspended` (default: active) |
| created_at / updated_at | timestamps | |

**⚠️ Level enum values:** The level enum was changed from `L100`–`L600` to `100`–`600` (no `L` prefix) in migration `2026_07_21_111603_change_enum_values_on_student_profiles_table`. The backend validates `in:100,200,300,400,500,600`.

**Matricule format:** `{FACULTY_PREFIX}{ENROLLMENT_YEAR_2DIGIT}{SECTION_LETTER}{SEQ_3DIGIT}` — e.g. `FE24A001`. Generated by `UserFactory::createStudentProfile()`.

### `staff_profiles`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | |
| user_id | bigint FK | → users.id, cascadeOnDelete |
| staff_id | string UK | auto-generated in format `STAFF-{RANDOM6}` |
| admin_level | enum nullable | null = plain staff \| `dept_admin` \| `super_admin` |
| created_at / updated_at | timestamps | |

**Design decision:** `admin_level` is nullable on `staff_profiles` rather than a separate admin table. null = plain staff, `dept_admin` = scoped admin, `super_admin` = full access.

**Seeder behaviour:** `DepartmentStaffSeeder` auto-elevates each department's primary staff to `dept_admin`.

### `department_staff` (pivot)
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | |
| staff_profile_id | bigint FK | → staff_profiles.id, cascadeOnDelete |
| department_id | bigint FK | → departments.id, cascadeOnDelete |
| is_primary | boolean | default false — drives default queue view |
| created_at / updated_at | timestamps | standard Laravel timestamps |
| UNIQUE | (staff_profile_id, department_id) | prevents duplicate assignments |

**Relationship configuration:** `department_staff` includes `created_at` and `updated_at` columns generated by migration `2026_04_10_072013_create_department_staff_table`. The relationship in `Department.php` declares `->withTimestamps()` and `->withPivot('is_primary')`.

**Seeder behaviour:** Every department is guaranteed exactly one primary staff member. Remaining staff pool members are assigned as secondary to random departments.

### `request_types`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | |
| name | string | e.g. "Transcript Request" |
| description | text nullable | |
| default_department_sequence | json | array of dept IDs and/or symbolic tokens |
| pickup_department_id | bigint FK nullable | → departments.id, nullOnDelete — the office that hands this type over (see Pickup receipts below) |
| collection_instructions | text nullable | Printed on the receipt and shown on the request page |
| created_at / updated_at | timestamps | |

**Seeded request types:**
1. Transcript Request — sequence: `['STUDENT_DEPARTMENT', 'FACULTY_RECORDS', <TRD dept id>]`
2. Attestation of Enrollment — sequence: `['STUDENT_DEPARTMENT', 'FACULTY_RECORDS', <AOE dept id>]`
3. Attestation of Completion of Degree — sequence: `['STUDENT_DEPARTMENT', 'FACULTY_RECORDS', <AOC dept id>]`
4. Correction of Transcript — sequence: `['STUDENT_DEPARTMENT', 'FACULTY_RECORDS', <TRD dept id>]`

**Symbolic token resolution:** Tokens are resolved per-student at request-creation time. `"STUDENT_DEPARTMENT"` → student's department. `"FACULTY_RECORDS"` → the `records`-type department in the student's faculty. See DECISIONS.md ADR-07 and `app/Services/StageGenerationService.php`.

### `request_type_tiers`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | auto-increment |
| request_type_id | bigint FK | → request_types.id, cascadeOnDelete |
| code | string(50) | e.g. `normal`, `fast`, `super_fast`, `standard` |
| name | string(100) | e.g. `Normal Mode`, `Fast Mode`, `Super Fast Mode`, `Standard` |
| description | text nullable | user-facing summary of speed and SLA guarantees |
| fee_amount | unsignedBigInteger | processing fee in whole XAF (e.g. 1000, 2000, 5000) |
| currency | string(3) | default `XAF` |
| turnaround_days | unsignedSmallInteger | target turnaround period in calendar days |
| priority | unsignedTinyInteger | queue priority (higher sorts first; seeder uses 1 normal, 2 fast/standard, 3 super fast; default: 1) |
| is_active | boolean | default true — enables/disables tier from student selection |
| sort_order | unsignedTinyInteger | default 1 — display ordering in student selection cards |
| created_at / updated_at | timestamps | |

**Unique constraint:** `['request_type_id', 'code']` ensures tier codes are unique per request type. Introduced in migration `2026_10_23_000001_create_request_type_tiers_table`. Seeded across all request types in `RequestTypeSeeder`.

### `requests`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | |
| student_id | bigint FK | → users.id, cascadeOnDelete |
| request_type_id | bigint FK | → request_types.id, cascadeOnDelete |
| request_type_tier_id | bigint FK nullable | → request_type_tiers.id, nullOnDelete (active processing tier) |
| pending_upgrade_tier_id | bigint FK nullable | → request_type_tiers.id, nullOnDelete (upgrade tier awaiting payment) |
| tier_name_snapshot | string(100) | default `'Standard'` — immutable tier name captured at creation |
| fee_amount | unsignedBigInteger | default `0` — snapshot tier processing fee in whole XAF |
| amount_paid | unsignedBigInteger | default `0` — cumulative fee amount successfully settled |
| currency | string(3) | default `'XAF'` |
| turnaround_days_snapshot | unsignedSmallInteger | default `3` — snapshot turnaround duration in days |
| tier_priority | unsignedTinyInteger | default `2` — priority rank driving queue ordering |
| paid_at | timestamp nullable | timestamp when initial processing fee was verified |
| target_ready_at | timestamp nullable | estimated completion timestamp (`paid_at + turnaround_days`) |
| pickup_department_id | bigint FK nullable | → departments.id, nullOnDelete — copied from the request type at submission |
| pickup_office_name_snapshot | string(150) nullable | Survives a department rename or deletion |
| description | text nullable | |
| status | enum | `draft` \| `awaiting_payment` \| `pending` \| `in_review` \| `forwarded` \| `ready` \| `collected` \| `rejected` (default: `awaiting_payment`) |
| is_reopened | boolean | default false — set true when student reopens rejected request |
| created_at / updated_at | timestamps | |

**Composite index:** `requests_queue_priority_idx` on `['status', 'tier_priority', 'created_at']` introduced in migration `2026_10_23_000002` to optimize staff queue ordering.
**Lifecycle modifications:** `pending_upgrade_tier_id` and the `awaiting_payment` enum value and default were introduced in migration `2026_10_23_000003`. Unpaid requests (`awaiting_payment`) are withheld from staff claim queues until payment verification completes.

### `payments`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | auto-increment |
| request_id | bigint FK | → requests.id, cascadeOnDelete |
| request_type_tier_id | bigint FK | → request_type_tiers.id, cascadeOnDelete |
| external_id | string(36) UK | unique ULID token exposed to clients and payment gateways |
| provider | string(30) | payment gateway key (e.g. `fake`, `fapshi`, `notchpay`; default: `fake`) |
| provider_transaction_id | string(100) nullable | gateway-assigned transaction or reference identifier |
| payment_type | string(30) | `initial` \| `reopen_upgrade` (default: `initial`) |
| checkout_mode | string(30) | `hosted` \| `direct_push` (default: `hosted`) |
| payment_method | string(30) nullable | `mtn_momo` \| `orange_money` (for direct push mode) |
| payer_phone | string(20) nullable | mobile money phone number used for payment push |
| amount | unsignedBigInteger | fee amount in whole XAF |
| currency | string(3) | default `XAF` |
| status | string(30) | `pending` \| `processing` \| `successful` \| `failed` \| `expired` \| `cancelled` (default: `pending`) |
| checkout_url | text nullable | hosted checkout redirect URL returned by gateway |
| failure_reason | string(255) nullable | failure or cancellation explanation provided by provider |
| raw_last_payload | json nullable | raw gateway response or webhook payload for debugging |
| initiated_at | timestamp | defaults to `useCurrent()` |
| completed_at | timestamp nullable | timestamp of terminal status resolution |
| expires_at | timestamp nullable | session expiration deadline (typically 30 minutes) |
| created_at / updated_at | timestamps | |

**Constraints & Indexes:**
- Unique: `['provider', 'provider_transaction_id']` prevents duplicate transaction recordings per provider.
- Composite index: `['request_id', 'status']` for efficient payment lookup and reconciliation per request.
- Composite index: `['status', 'initiated_at']` for background reconciliation commands (`ReconcilePendingPaymentsCommand`).
- Created in migration `2026_10_23_000004_create_payments_table`.

### `request_stages`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | |
| request_id | bigint FK | → requests.id, cascadeOnDelete |
| department_id | bigint FK | → departments.id, cascadeOnDelete |
| sequence_order | tinyint unsigned | 1-based position in the workflow |
| status | enum | `pending` \| `in_review` \| `approved` \| `rejected` (default: pending) |
| handled_by | bigint FK nullable | → users.id, nullOnDelete (staff who claimed the stage) |
| staff_note | text nullable | |
| created_at / updated_at | timestamps | |

**Critical:** `handled_by` is null = unclaimed, set when staff claims the stage. The concurrency fix uses `lockForUpdate()` when claiming to prevent two staff members claiming the same stage.

**Reassignment invariant:** A department administrator may change `handled_by` only for a claimed `in_review` stage in that administrator's primary department. The recipient must be a staff user assigned to that same department. Pending/unclaimed stages are not directly assignable; they remain in the atomic claim queue.

### `stage_reassignments`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | auto-increment |
| request_stage_id | bigint FK | → request_stages.id, cascadeOnDelete |
| from_user_id | bigint FK nullable | → users.id, nullOnDelete; handler before the handoff |
| to_user_id | bigint FK | → users.id, restrictOnDelete; receiving handler |
| reassigned_by | bigint FK nullable | → users.id, nullOnDelete; department-admin actor |
| created_at / updated_at | timestamps | immutable handoff audit timestamp |

Each successful reassignment writes exactly one row in the same transaction as the `request_stages.handled_by` update. This table is intentionally separate from `status_history`: a handoff does not change the stage or request status, so recording a synthetic `in_review → in_review` status event would be misleading.

### `status_history`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | |
| request_id | bigint FK | → requests.id, cascadeOnDelete |
| request_stage_id | bigint FK nullable | → request_stages.id, cascadeOnDelete |
| old_status | string nullable | null for initial submission |
| new_status | string | |
| changed_by | bigint FK nullable | → **users.id**, nullOnDelete |
| note | text nullable | |
| changed_at | timestamp | defaults to `useCurrent()` — exact timestamp of the status transition |
| created_at / updated_at | timestamps | |

**Audit actor convention:** `changed_by` references `users.id`. Stage transitions are written by `RequestStageObserver`, using the authenticated user when available; parent-request transitions are written by the request-stage controller. Initial submission remains system-authored (`changed_by: null`).

**Table name override:** `StatusHistory` model declares `protected $table = 'status_history'` (not `status_histories`).

**`$fillable` confirmed:** `['new_status', 'old_status', 'changed_by', 'request_id', 'request_stage_id', 'note']` — `request_stage_id` is included.

### `attachments`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | |
| request_id | bigint FK | → requests.id, cascadeOnDelete |
| file_path | string | storage path e.g. "attachments/abc123.pdf" |
| original_name | string | original filename |
| mime_type | string(100) | |
| file_size | bigint unsigned nullable | bytes |
| created_at / updated_at | timestamps | |

Files are stored through Laravel's explicit local disk under `storage/app/private/attachments/` (private). `AttachmentController` streams them only after scoped authorization; staging initializes the mounted directory as `www-data:www-data` mode `0750` before the application starts.

### `notifications`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | |
| user_id | bigint FK | → users.id, cascadeOnDelete |
| type | string | e.g. `request_status_updated` or `stage_reassigned` |
| message | text | |
| read | boolean | default false |
| read_at | timestamp nullable | |
| created_at / updated_at | timestamps | |

**Status:** In-app notifications are active. `Notification.$fillable` permits `user_id`, `type`, `message`, `read`, and `read_at`; authenticated users can list and mark their own notifications as read. A successful stage reassignment creates a `stage_reassigned` notification for the receiving staff member after the handoff transaction commits.

### `administrative_actions`
| Column | Type | Notes |
|--------|------|-------|
| id | bigint PK | auto-increment |
| actor_id | bigint FK nullable | → users.id, nullOnDelete |
| action | string | e.g. `user.disabled`, `user.enabled`, `user.password_rotated`, `request.pickup_office_repointed` (indexed) |
| subject_type | string | Eloquent model class or target identifier |
| subject_id | unsignedBigInteger | Primary key of the affected target |
| before_values | json nullable | Snapshot of target properties prior to mutation |
| after_values | json nullable | Snapshot of target properties following mutation |
| metadata | json nullable | Contextual operation parameters (e.g., `reason`, `source`) |
| created_at | timestamp | defaults to `useCurrent()`; table is append-only |

**Composite index:** `['subject_type', 'subject_id']`. Created in migration `2026_10_08_000002_create_administrative_actions_table`. Provides an immutable audit log for high-privilege administrative operations separate from request lifecycle transitions.

### `request_events` (Transactional Outbox)
| Column | Type | Notes |
|--------|------|-------|
| id | uuid PK | UUID string primary key |
| request_id | bigint FK | → requests.id, restrictOnDelete |
| event_name | string | `request.created` \| `request.status_changed` \| `request_stage.claimed` |
| schema_version | unsignedSmallInteger | default 1 |
| aggregate_sequence | unsignedBigInteger | strictly increasing sequence number per `request_id` |
| delivery_status | string | `pending` \| `published` \| `failed` (default: `pending`) |
| payload | json | event-specific IDs only (`request_id`, plus `request_stage_id` for claims); no PII |
| audiences | json | target recipients keyed `users` and `departments` (ID lists only) |
| attempt_count | unsignedInteger | delivery attempts (default 0) |
| last_attempt_at | timestamp nullable | timestamp of most recent publish attempt |
| published_at | timestamp nullable | timestamp of successful WebSocket broadcast |
| failed_at | timestamp nullable | timestamp of unrecoverable or final delivery failure |
| last_error | text nullable | serialized summary of the last transport error |
| created_at / updated_at | timestamps | standard Laravel timestamps |

**Unique constraint:** `['request_id', 'aggregate_sequence']` guarantees aggregate idempotency and sequential ordering. Created across migrations `2026_10_14_000001`, `2026_10_14_000002`, and `2026_10_16_000001`. Serves as the transactional outbox table driving asynchronous broadcast via Laravel Reverb and client-side invalidation via Laravel Echo.

## Table Name Overrides

Two models require explicit table name declarations due to non-standard names:

```php
// StatusHistory model
protected $table = 'status_history';  // NOT 'status_histories'

// DepartmentStaff model
protected $table = 'department_staff';  // NOT 'department_staffs'
```

## Request Status State Machine

```mermaid
stateDiagram-v2
    [*] --> awaiting_payment : student submits request
    awaiting_payment --> pending : fee paid & confirmed via webhook/verification
    pending --> in_review : staff claims first stage
    in_review --> forwarded : stage approved,\nmore stages remain
    forwarded --> in_review : next staff claims
    in_review --> ready : final stage approved
    in_review --> rejected : stage rejected
    rejected --> awaiting_payment : student reopens with tier upgrade\n(awaits upgrade top-up fee)
    rejected --> pending : student or super admin reopens\nwithout tier upgrade\n(is_reopened=true,\nrejected stage reset and requeued)
    awaiting_payment --> pending : upgrade cancelled before top-up\n(current tier already paid)
    ready --> collected : staff hands over at the collection office\n(receipt verified, or audited override)
    collected --> [*]
```

There is no student self-collect transition. At runtime `collected` is written only by `PickupHandoverService`, which also writes the corresponding `pickup_records` row and a `status_history` entry in the same transaction. `SeedRequestProgressionService` writes the same pair directly when building `collected` fixtures.

## Stage Status State Machine

```mermaid
stateDiagram-v2
    [*] --> pending
    pending --> in_review : staff claims\n(predecessor must be\napproved if not first)
    in_review --> approved : staff approves
    in_review --> rejected : staff rejects
    in_review --> in_review : department admin reassigns handler\n(status unchanged; handoff audited)
    rejected --> pending : request reopened\n(rejected stage reset and requeued)
    approved --> [*]
    rejected --> [*]
```

## Stage Ownership Handoff State Machine

This is intentionally separate from the status machine. Reassignment changes assignment, not workflow status.

```mermaid
stateDiagram-v2
    [*] --> unclaimed_pending : stage generated or reopened
    unclaimed_pending --> claimed_in_review : eligible staff claims atomically
    claimed_in_review --> claimed_in_review : department admin reassigns\nfrom handler A to handler B\n(primary department only)
    claimed_in_review --> resolved : handler approves or rejects
    resolved --> [*]
```

## Migration History (41 migrations)

| File | Purpose |
|------|---------|
| `0001_01_01_000000_create_users_table` | Default Laravel users and password-reset/session tables |
| `0001_01_01_000001_create_cache_table` | Cache and cache-lock tables |
| `0001_01_01_000002_create_jobs_table` | Queue jobs, batches, and failed-jobs tables |
| `2026_04_10_005904_create_faculties_table` | faculties |
| `2026_04_10_010421_create_departments_table` | departments |
| `2026_04_10_011049_create_programmes_table` | programmes |
| `2026_04_10_011810_add_role_to_users_table` | adds role enum to users |
| `2026_04_10_012850_create_student_profiles_table` | student_profiles |
| `2026_04_10_071558_create_staff_profiles_table` | staff_profiles |
| `2026_04_10_072013_create_department_staff_table` | department_staff pivot |
| `2026_04_10_072730_create_request_types_table` | request_types |
| `2026_04_10_074853_create_requests_table` | requests |
| `2026_04_10_133618_create_request_stages_table` | request_stages |
| `2026_04_10_134327_create_status_history_table` | status_history |
| `2026_04_10_135144_create_attachments_table` | attachments |
| `2026_04_10_135313_create_notifications_table` | notifications |
| `2026_04_12_232151_create_personal_access_tokens_table` | Sanctum tokens |
| `2026_04_12_235141_add_role_to_student_profiles_table` | adds profile FKs, matricule, level, and status fields to student_profiles |
| `2026_04_27_010207_add_column_to_departments_table` | adds name column to departments |
| `2026_07_21_090019_add_matricule_prefix_to_faculties_table` | adds matricule_prefix to faculties |
| `2026_07_21_090636_add_department_id_to_programmes_table` | adds department_id FK to programmes |
| `2026_07_21_111603_change_enum_values_on_student_profiles_table` | level: L100→100, etc. |
| `2026_07_25_083626_change_foreign_key_constraint_on_status_history_table` | changed_by FK is `users.id` |
| `2026_07_27_000001_add_type_to_departments_table` | adds type enum to departments |
| `2026_07_27_000002_change_degree_type_enum_on_programmes_table` | BSc/BEng→BACHELOR/CERTIFICATE/etc. |
| `2026_07_27_000003_fix_programmes_code_unique_constraint` | code unique → (code, dept_id) unique |
| `2026_07_27_000004_fix_programmes_triple_unique_constraint` | (code, dept_id) → (code, dept_id, degree_type) |
| `2026_09_16_000000_create_stage_reassignments_table` | immutable claimed-stage handoff audit |
| `2026_10_08_000001_add_disabled_at_to_users_table` | adds `disabled_at` timestamp index to `users` |
| `2026_10_08_000002_create_administrative_actions_table` | creates append-only administrative audit table |
| `2026_10_14_000001_create_request_events_table` | creates transactional outbox table for domain events |
| `2026_10_14_000002_add_delivery_tracking_to_request_events_table` | adds attempt_count, last_attempt_at, published_at, last_error |
| `2026_10_16_000001_add_failed_at_to_request_events_table` | adds `failed_at` timestamp to `request_events` |
| `2026_10_23_000001_create_request_type_tiers_table` | creates request_type_tiers table for service tiers and fees |
| `2026_10_23_000002_add_tier_snapshot_columns_to_requests_table` | adds tier snapshot columns, fee/payment fields, SLA dates, and queue priority index to requests |
| `2026_10_23_000003_add_awaiting_payment_and_upgrade_tier_to_requests_table` | adds pending_upgrade_tier_id to requests and updates status enum with awaiting_payment as default |
| `2026_10_23_000004_create_payments_table` | creates payments table for Mobile Money (MTN/Orange) payment transactions |
| `2026_11_28_000001_create_receipts_table` | creates one pickup receipt per request (unique `request_id`, unique six-character `code`) |
| `2026_11_28_000002_create_pickup_records_table` | records the staff handover that closes a request |
| `2026_11_28_000003_add_pickup_configuration_to_request_types_table` | adds `pickup_department_id` and `collection_instructions` to `request_types` |
| `2026_11_28_000004_add_pickup_office_to_requests_table` | snapshots the collection office onto `requests` |

## Seeder Data

The `DatabaseSeeder` calls in dependency order:

1. `FacultySeeder` — all UB faculties parsed from `university_programs_structure.md`
2. `DepartmentSeeder` — all departments with type; creates one `records` dept per faculty
3. `ProgrammeSeeder` — all programmes linked to departments
4. `StaffSeeder(80)` — 80 staff users with auto-generated profiles
5. `StudentSeeder(10/dept)` — 10 students per academic department
6. `DepartmentStaffSeeder` — assigns staff to departments; primary → `dept_admin`
7. `RequestTypeSeeder` — 4 request types with symbolic sequences and configured tiers (`request_type_tiers`)
8. `RequestSeeder(24)` — creates base request graphs and advances fixtures across all lifecycle states via `SeedRequestProgressionService` (including simulated payment settlement)
9. `AttachmentSeeder` — creates private-storage attachment fixtures
10. `NotificationSeeder` — creates in-app demonstration notifications

**No Tinker required:** Full seeder suite including staff and department assignments is fully automated. `php artisan migrate:fresh --seed` produces a complete, usable dataset.

**Super admin accounts** are never seeded — create manually via Tinker:
```php
$user = App\Models\User::factory()->staff('super_admin')->create();
```

---

## Pickup receipts and handovers

Added by the pickup feature: `2026_11_28_000001`–`000004`.

### `request_types` — configuration

| Column | Type | Notes |
|---|---|---|
| `pickup_department_id` | bigint FK → `departments.id`, nullable, nullOnDelete | The office that hands this document over. Required before students can submit against the type |
| `collection_instructions` | text nullable | Printed on the receipt and shown on the request page |

### `requests` — frozen snapshot

| Column | Type | Notes |
|---|---|---|
| `pickup_department_id` | bigint FK → `departments.id`, nullable, nullOnDelete | Copied from the request type at submission |
| `pickup_office_name_snapshot` | string(150) nullable | Survives a department rename or deletion |

The snapshot is deliberately not re-read from configuration: changing a request type never
moves a document already in flight. Moving one request is an explicit, audited Super Admin
action.

### `receipts`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | auto-increment |
| `request_id` | bigint FK → `requests.id`, **unique**, cascadeOnDelete | One receipt per request |
| `code` | `char(6)` **unique** | The lookup key, e.g. `4F7QK2` — Crockford base32 without `I`, `L`, `O`, `U` |
| `issued_at` | timestamp | Set when the request becomes `ready` |
| `created_at` / `updated_at` | timestamps | |

The printed number `CD-2026-4F7QK2` is derived by `Receipt::receiptCode()` from the code,
`issued_at` in `config('receipts.timezone')`, and `config('receipts.code_prefix')`. Only the
code is stored, so no second column can disagree with it.

### `pickup_records`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | auto-increment |
| `request_id` | bigint FK → `requests.id`, **unique**, cascadeOnDelete | Prevents a second handover at the database level |
| `receipt_id` | bigint FK → `receipts.id` nullable, nullOnDelete | |
| `office_department_id` | bigint FK → `departments.id` nullable, nullOnDelete | |
| `office_name_snapshot` | string(150) | Office as it was at handover |
| `handed_over_by` | bigint FK → `users.id` nullable, nullOnDelete | |
| `handed_over_by_name` | string(150) | Survives account deletion |
| `collected_at` | timestamp, indexed | |
| `received_by_note` | string(150) nullable | Optional "who physically received it" |
| `is_override` | boolean, default false | |
| `override_reason` | text nullable | Required when `is_override` |
| `created_at` / `updated_at` | timestamps | |

### Invariants

1. A request that becomes `ready` has exactly one receipt — `RequestReceiptObserver` plus
   the unique index. The observer fires on Eloquent model events only; a mass update to
   `ready` would bypass it.
2. `collected` implies a `pickup_records` row: `PickupHandoverService` is the only runtime path that writes that status, and the seeder writes the row alongside the status when building collected fixtures.
3. Receipt codes are immutable; there is no regeneration path.
4. The code never appears in the awaiting-pickup list, and admin list endpoints do not include it; the admin request detail does expose it for support.

`php artisan receipts:backfill [--dry-run]` issues receipts for requests already `ready`
without one, and never touches `collected` requests.
