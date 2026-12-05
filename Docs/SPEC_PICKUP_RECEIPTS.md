# Spec: Pickup Receipts — V1

**Status:** Implemented (28 November 2026) — see [Implementation record](#18-implementation-record)
**Last reviewed:** 4 December 2026
**Intent record:** [intent/pickup-receipts.md](intent/pickup-receipts.md)
**Implementation plan:** [../tasks/plan.md](../tasks/plan.md)
**Supersedes:** the `PATCH /api/requests/{request}/collect` self-attestation flow

---

## 1. Objective

Today a request ends its life when the *student* presses "Mark as collected". The system
records no artifact, no handover, and no relationship between the person at the counter and
the document. Any student can claim any ready document, and afterwards nothing in the system
can contradict the claim.

This feature makes collection an *authorized handover*:

- A receipt is minted the moment a request becomes `ready`.
- The receipt carries the document, the fees paid, and the student's identity, plus a short
  human-readable code.
- Staff at the pickup office type that code, see who the document belongs to, and press
  **Hand over Document**.
- That action — and only that action — moves the request to `collected`.

### Users and stories

| Actor | Story |
|---|---|
| Student | "When my document is ready I download a receipt that tells me which office to visit and what to bring." |
| Pickup staff | "A student hands me a receipt; I type the code, confirm the name and matricule, and record that I released the document." |
| Pickup staff | "I can see what is sitting in my office waiting to be collected, and how long it has been there." |
| Dept admin / Super Admin | "If a student cannot produce a receipt, I can release the document deliberately, with a written reason that is on the record." |
| Super Admin | "I can configure, per request type, which office issues the collected document, and what instructions the student gets." |
| Super Admin | "If a document has physically moved, I can re-point one request's pickup office without touching the others." |

### Success looks like

- Every `collected` request has a pickup record: who released it, when, at which office.
- No handover happens without a code except a logged, reason-bearing override.
- A staff member completes verification and release in under a minute from a desktop.
- No student-reachable path to `collected` exists.

---

## 2. Tech stack

Existing, unchanged:

- **Backend:** Laravel 13.44.1, PHP 8.2+ (platform pinned 8.3), MySQL 8.4 (SQLite `:memory:` in
  tests), Sanctum, Reverb/Echo, queue worker.
- **Frontend:** Vue 3, vue-router 4, TypeScript, Vite, Vitest, Tailwind.

New dependency (approved in review):

- **`barryvdh/laravel-dompdf`** (`^3.1.2`; 3.1.0 and 3.1.1 cap at Laravel 11) — renders the
  receipt Blade template to PDF server-side. Pure PHP, no system binaries, works on Windows
  and in the existing `php:8.3` image. Required because the PDF must be generated for the
  email attachment, not only in the browser.

No QR library is added; QR is deferred (§16).

---

## 3. Commands

Backend (from `campusdesk/`):

```bash
php artisan migrate
php artisan migrate:fresh --seed
php artisan test
php artisan test --filter=Pickup
./vendor/bin/pint --dirty
php artisan receipts:backfill --dry-run
php artisan serve
php artisan queue:listen --tries=1
```

Frontend (from `Frontend/`):

```bash
npm run dev
npm run build
npm run test
npm run typecheck
npm run lint
```

---

## 4. Project structure

```
campusdesk/app/
  Console/Commands/BackfillPickupReceipts.php     ← new: receipts:backfill
  Http/Controllers/
    PickupController.php                          ← new: lookup, handover, override, awaiting, re-point
    ReceiptController.php                         ← new: student JSON + PDF
    AdminOverviewController.php                   ← edit: pickup/receipt in the detail payload
    AdminReferenceController.php                  ← edit: pickup office + instructions config
    ReferenceDataController.php                   ← edit: hide types without a pickup office
    RequestController.php                         ← edit: remove collect()
  Http/Requests/
    PickupHandoverRequest.php                     ← new
    PickupOverrideRequest.php                     ← new
  Http/Resources/
    ReceiptResource.php                           ← new
    PickupLookupResource.php                      ← new
    PickupRecordResource.php                      ← new
    AwaitingPickupResource.php                    ← new
    RequestResource.php                           ← edit: pickup_office, receipt, pickup blocks
  Models/Receipt.php                              ← new
  Models/PickupRecord.php                         ← new
  Models/Request.php                              ← edit: relations, fillable
  Models/RequestType.php                          ← edit: fillable, pickupDepartment()
  Models/User.php                                 ← edit: staffDepartmentIds()
  Observers/RequestReceiptObserver.php            ← new: mint on transition to ready
  Services/ReceiptIssuer.php                      ← new: code generation + mint
  Services/ReceiptDocument.php                    ← new: one payload for JSON, PDF and email
  Services/PickupHandoverService.php              ← new: handover + override transactions
  Services/SeedRequestProgressionService.php      ← edit: pickup record for seeded collected requests
  Mail/RequestStatusUpdated.php                   ← edit: attach PDF when status = ready
  Providers/AppServiceProvider.php                ← edit: register observer
campusdesk/config/receipts.php                    ← new: identity, prefix, alphabet, timezone, formats
campusdesk/resources/views/receipts/pickup.blade.php ← new
campusdesk/database/migrations/                   ← 4 new migrations (§5)
campusdesk/database/seeders/                      ← RequestTypeSeeder edit
campusdesk/tests/Concerns/BuildsPickupScenario.php ← new: shared pickup fixture
campusdesk/tests/Feature/                         ← new suites (§11)

Frontend/src/
  views/PickupPage.vue                            ← new: verify + awaiting list (staff & dept-admin)
  components/pickup/PickupVerifyPanel.vue         ← new: code input, identity panel, handover action
  components/pickup/PickupAwaitingTable.vue       ← new: read-only list, optional admin override action
  components/pickup/PickupOverrideDialog.vue      ← new: reason + matricule confirmation
  components/admin/AdminPickupActions.vue         ← new: re-point + release from the admin request detail
  components/student/StudentReceiptCard.vue       ← new: office, instructions, download, collected state
  composables/usePickup.ts                        ← new
  services/pickup.ts                              ← new
  views/student/StudentRequestDetailPage.vue      ← edit: receipt card, remove collect button
  views/admin/AdminRequestsPage.vue               ← edit: admin pickup actions
  views/admin/AdminReferencesPage.vue             ← edit: pickup office + instructions fields
  router/index.ts                                 ← edit: /staff/pickup, /dept-admin/pickup
  App.vue                                         ← edit: navigation entries
  types/index.ts                                  ← edit: Receipt, PickupOffice, PickupLookup types

Docs/  API.md, DATABASE.md, FEATURES.md, DECISIONS.md, USER_FLOWS.md, TESTING.md ← update
```

---

## 5. Data model

Four additive migrations, following the existing `2026_MM_DD_NNNNNN_description.php`
convention.

### 5.1 `request_types` — configuration

| Column | Type | Notes |
|---|---|---|
| `pickup_department_id` | `unsignedBigInteger` nullable, FK → `departments.id` **nullOnDelete**, indexed | Which office hands the document over |
| `collection_instructions` | `text` nullable | Printed on the receipt and shown on the request page |

`RequestType::$fillable` gains both fields; new relation `pickupDepartment()`.

### 5.2 `requests` — snapshot

| Column | Type | Notes |
|---|---|---|
| `pickup_department_id` | `unsignedBigInteger` nullable, FK → `departments.id` nullOnDelete, indexed | Frozen at submission |
| `pickup_office_name_snapshot` | `string(150)` nullable | Survives department rename/deletion |

Frozen at submission so a Super Admin reconfiguring a request type never reroutes documents
already in flight. The snapshot is *not* updated when the request type is edited; only the
explicit re-point action (§6.5) changes it.

### 5.3 `receipts`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `request_id` | bigint FK → `requests.id` cascadeOnDelete, **unique** | One receipt per request, enforced by the database |
| `code` | `char(6)` **unique** | The canonical identifier and the only lookup key, e.g. `4F7QK2`. Global uniqueness is required so a bare six-character entry is unambiguous |
| `issued_at` | timestamp | Set at mint |
| `created_at` / `updated_at` | timestamps | |

The printed label (`CD-2026-4F7QK2`) is **derived**, not stored: `CD` is a config constant
and the year comes from `issued_at` in the receipt timezone. Storing it alongside the code
would duplicate one fact in two columns that nothing forces to agree.

### 5.4 `pickup_records`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `request_id` | bigint FK → `requests.id` cascadeOnDelete, **unique** | Prevents a second handover at the database level |
| `receipt_id` | bigint FK → `receipts.id` nullOnDelete, nullable | Null only when the request had no receipt (legacy) |
| `office_department_id` | bigint FK → `departments.id` nullOnDelete, nullable | |
| `office_name_snapshot` | `string(150)` | Office as it was at handover |
| `handed_over_by` | bigint FK → `users.id` nullOnDelete, nullable | Staff actor |
| `handed_over_by_name` | `string(150)` | Actor name at handover, survives account deletion |
| `collected_at` | timestamp, indexed | |
| `received_by_note` | `string(150)` nullable | Optional "who physically received it" |
| `is_override` | boolean default false | |
| `override_reason` | text nullable | Required when `is_override` |
| `created_at` / `updated_at` | timestamps | |

### 5.5 Invariants

1. **A request that becomes `ready` has exactly one receipt.** Enforced by minting inside the
   `ready` transition plus the unique index on `receipts.request_id`.
2. **`collected` implies a pickup record.** No HTTP path reaches `collected` except
   `PickupHandoverService`, which writes both in one transaction; the seeding path
   (`SeedRequestProgressionService`) writes the same pair. Requests collected *before*
   V1 are the documented exception (§13).
3. **The code is immutable.** No endpoint rewrites `code`. There is no regeneration path, by
   decision.
4. **The receipt code never appears in a staff list.** It is only ever supplied by the student
   (or read from the PDF).
5. **One fact, one column.** The label is derived from `code` + `issued_at`; no second column
   restates it.

### 5.6 Receipt code format

- Alphabet: `0123456789ABCDEFGHJKMNPQRSTVWXYZ` (Crockford base32 — no `I`, `L`, `O`, `U`).
- Code length 6 → 32⁶ ≈ 1.07 × 10⁹ combinations, unique across all receipts.
- **Stored:** the 6-character code (`4F7QK2`).
- **Rendered label:** `{prefix}-{issue year}-{code}` → `CD-2026-4F7QK2`, where the prefix is
  `config('receipts.code_prefix')` and the year is `issued_at` in
  `config('receipts.timezone')` — the same timezone the printed date uses, so a receipt
  issued just after midnight never shows a year that contradicts its own date.
- Generation: random, retried up to 5 times on unique-constraint collision, then throws (a 500
  is correct here; retrying forever hides an RNG problem).
- **Input normalization** (lookup only, never stored): uppercase; strip everything
  non-alphanumeric; map `O→0`, `I→1`, `L→1`; strip a leading `CD` and any 4-digit year, then
  match the remaining 6 characters against `code`.

---

## 6. Lifecycle and flows

```
awaiting_payment ──► pending ──► in_review ──► forwarded ──► in_review ──► ready ──► collected
                                                                 │          │
                                                final stage     │          └─ mint receipt (once)
                                                approved ───────┘             │
                                                                              └─ staff handover
                                                                                 (code) or override
                                                                                 writes pickup_records
```

### 6.1 Minting (on `ready`)

`RequestReceiptObserver::updated()` fires on any `Request` save; if
`$request->wasChanged('status') && $request->status === 'ready'`, it calls
`ReceiptIssuer::issueFor($request)` inside the surrounding transaction.

- Idempotent: `firstOrCreate(['request_id' => …])`; the unique index is the backstop.
- Chosen over an explicit call in `RequestStageController::handleApproval()` so that *every*
  path to `ready` is covered — controller, seeder, backfill command, and any future path —
  with one choke point.
- Observed on model events only: `query()->update([...])` bypasses the observer, so mass
  updates must never be used to move a request to `ready`.

`RequestStageController::handleApproval()` is otherwise unchanged.

### 6.2 Student flow

1. Request turns `ready` → receipt minted → in-app notification, email with PDF attached.
2. Student opens the request and sees a **Collection** card: office name,
   `collection_instructions`, receipt number, and **Download receipt (PDF)** with a size
   selector (A5 default / A4 / A6). Available forever, including after collection.
3. Student prints or shows it at the office.

### 6.3 Staff verification and handover

`GET /api/pickup/receipts/{code}`:

1. Normalize the code.
2. Resolve the receipt; then check the request's `pickup_department_id` is one of the actor's
   departments. **Not in scope → 404 `"No receipt found for your office."`** (identical
   message to a nonexistent code, so the endpoint cannot be used to probe which codes exist
   elsewhere).
3. Return the full identity block immediately (name, matricule, programme, faculty,
   department, level), the document block, the payment block, the office, and a `state` of
   `ready` or `collected` — with the pickup record summary when already collected.

`POST /api/pickup/handovers`:

```
BEGIN
  lock the request row     (SELECT … FOR UPDATE via receipt → request)
  if pickup_record exists → 409 "This document has already been handed over."
  if status !== 'ready'   → 409 "This request is not ready for collection."
  insert pickup_records    (handed_over_by = actor, office snapshot, collected_at = now)
  requests.status = 'collected'
  insert status_history    (old ready → new collected, changed_by = actor, note)
  record outbox event      (existing RequestEventRecorder::recordRequestStatusChanged)
  notify student           ('collected' message; new match arm in the notification service)
COMMIT
```

Return `{ message, pickup: PickupRecordResource }`.

### 6.4 Awaiting-pickup list

`GET /api/pickup/awaiting` — `ready` requests whose `pickup_department_id` is in the actor's
departments. Fields per row: request id, document type + tier, `student_name`, matricule,
`ready` date, `age_days`. Sorted oldest first by the most recent `ready` status-history
timestamp (falling back to `updated_at` when a request has no `ready` history). Rows 30 days
old or more are flagged `aged: true`. **No code, no release action for ordinary staff.**

`student_name` is returned in the payload but **not displayed in the row** — the table shows
document, matricule, ready date and age, and reveals the name on hover **and on keyboard
focus**. Hover-only content is unreachable by keyboard and fails WCAG 2.2 §1.4.13. Hover is a
visual courtesy here, not an access control: staff who can see the row can already see the
full identity on code lookup.

Deliberately read-only: a release action on the list would make the receipt optional, because
"find the row, click release" is faster than "ask for the receipt".

### 6.5 Re-pointing a request's pickup office

`PATCH /api/admin/requests/{request}/pickup-office` — Super Admin only.

- Body: `pickup_department_id` (required, exists), `reason` (required, 10–500 chars).
- Writes `requests.pickup_department_id` + `pickup_office_name_snapshot`.
- Writes `administrative_actions` (`action = 'request.pickup_office_repointed'`, before/after
  snapshots, reason in metadata).
- Creates a student notification naming the new office.
- Rejected with 409 when the request is already `collected`.

### 6.6 Override (no receipt presented)

`POST /api/pickup/handovers/override` — pickup-department admin or Super Admin.

- Body: `request_id`, `reason` (required, 10–500 chars), `received_by_note` (optional).
- Allowed targets: request is `ready`, and (actor is Super Admin **or** actor's primary
  department is the request's pickup department).
- Same transaction as §6.3, but `is_override = true`, `override_reason = reason`, and the
  status history note says the release happened without a receipt.
- Plain staff and admins of other departments get 403.

The receipt number cannot be the thing that identifies the request here — the whole point is
that no receipt is available — so the admin supplies the request id from the awaiting list and
retypes the matricule as a deliberate confirmation in the UI.

---

## 7. API contract

All endpoints use the existing conventions: `auth:sanctum` + `active_account`, Bearer token,
`data` wrapper on resources, standard error shapes.

### Student

| Method | Path | Auth | Notes |
|---|---|---|---|
| `GET` | `/api/requests/{request}/receipt` | owner, Super Admin | `ReceiptResource` payload; 404 if none |
| `GET` | `/api/requests/{request}/receipt.pdf` | owner, Super Admin | `?format=a5\|a4\|a6` (default `a5`); `Content-Type: application/pdf`, inline disposition |
| ~~`PATCH`~~ | ~~`/api/requests/{request}/collect`~~ | — | **Removed.** Route, controller method, frontend service and button all deleted |

`RequestResource` gains:

```json
"pickup_office": {
  "id": 4,
  "name": "Faculty of Engineering & Technology — Records Office",
  "instructions": "Second floor, Block C. Mon–Fri, 8:00–15:00."
},
"receipt": {
  "code": "CD-2026-4F7QK2",
  "issued_at": "2026-11-27T13:05:00.000000Z",
  "download_url": "/api/requests/12/receipt.pdf"
}
```

Both blocks are `null` when not applicable.

### Pickup (staff of the pickup department)

| Method | Path | Notes |
|---|---|---|
| `GET` | `/api/pickup/receipts/{code}` | Verification lookup; 404 when out of scope; 30/min |
| `POST` | `/api/pickup/handovers` | `{ "receipt_code": "4F7QK2", "received_by_note": null }` |
| `GET` | `/api/pickup/awaiting` | Read-only list; no pagination in V1 (a single office's drawer) |
| `POST` | `/api/pickup/handovers/override` | Admin-only; `{ request_id, reason, received_by_note? }` |

Lookup response (abridged):

```json
{
  "data": {
    "state": "ready",
    "receipt": { "code": "CD-2026-4F7QK2", "issued_at": "…" },
    "student": { "name": "…", "matricule": "FE24A001", "level": "400",
                 "programme": "BEng Computer Engineering",
                 "department": "Computer Engineering", "faculty": "Faculty of Engineering & Technology" },
    "document": { "request_id": 12, "type": "Transcript Request", "tier": "Fast Mode",
                  "submitted_at": "…", "ready_at": "…" },
    "payments": [ { "amount": 5000, "currency": "XAF", "reference": "FAP-…", "paid_at": "…", "type": "initial" } ],
    "total_paid": 5000,
    "office": { "id": 4, "name": "…", "instructions": "…" }
  }
}
```

Errors, all with the standard `{ "message": … }` shape:

| Case | Status | Message |
|---|---|---|
| Code unknown or belongs to another office | 404 | `No receipt found for your office.` |
| Already handed over | 409 | `This document has already been handed over.` |
| Not `ready` | 409 | `This request is not ready for collection.` |
| Ordinary staff, or an admin of another department, calls override | 403 | `Only the collection office's administrator can override.` |

Throttling: `throttle:30,1` on the lookup (brute-force surface), `throttle:60,1` elsewhere.

---

## 8. UI surfaces

### Student — request detail (`StudentRequestDetailPage.vue`)

- Remove the **Mark as collected** button and `performAction('collect')` branch.
- Add a **Collection** card on `ready` and `collected`:
  - Office name, `collection_instructions`, receipt number in mono type.
  - **Download receipt** with format select (A5/A4/A6).
  - On `collected`: "Collected on 27 Nov 2026 at 14:32 — FET Records Office". The card stays;
    the receipt stays downloadable.
- On `ready` only: one-line instruction — "Bring this receipt and your student ID card to the
  office above. If someone is collecting on your behalf, they need this receipt and a
  photocopy of your student ID card."

### Staff — `PickupPage.vue` (routes `/staff/pickup` and `/dept-admin/pickup`)

One component, two route entries, differing only in whether the override affordance is
rendered (from `user.staff_profile.admin_level`).

- Top: **Verify receipt** panel (`components/pickup/PickupVerifyPanel.vue`) — one
  autofocused input, monospace, placeholder `CD-2026-4F7QK2`, Enter to submit. On success the
  panel expands into the identity, document, payment and office blocks with a single primary
  **Hand over document** button and a confirm step (`components/ui/BaseModal.vue`). On
  `collected`, the panel renders a non-actionable "Already handed over on … by …" state.
- Bottom: **Awaiting pickup** table (`components/pickup/PickupAwaitingTable.vue`) — document,
  matricule, ready date, age; **student name revealed on hover and keyboard focus** (a
  tooltip anchored to the row, not a mouse-only overlay); aged rows styled with the existing
  warning tone. No row actions for plain staff. For dept admins, a row-level **Release
  without receipt** action opening a modal (`PickupOverrideDialog.vue`) that shows the
  matricule to retype, a required reason, and an optional "received by" note.

### Super Admin

- `AdminReferencesPage.vue` (request types): **Collection office** (department select) and
  **Collection instructions** (textarea) in the form; both shown in the row.
- `AdminRequestsPage.vue` (request detail): `AdminPickupActions.vue` — office, receipt number
  and handover state, with **Move collection office** (the re-point action) and **Release
  without receipt**, hidden once `collected`.

### Receipt document (`resources/views/receipts/pickup.blade.php`)

Single Blade template, inline CSS (dompdf does not run Tailwind), sizes driven by
`@page { size: {{ $paper }} }`.

Contents, in order:

1. Header — `University of Buea` (the `receipts.university_name` default; not forced to upper
   case) and `CampusDesk · Document collection`, with the title **Document collection
   receipt** (visually upper-cased by the template CSS). **Text-only in V1**; the logo asset
   is in progress and adding it later is a template change, not a schema change.
2. Receipt no. (`CD-2026-4F7QK2`, large, mono) and issue date/time.
3. **Student** — name, matricule, programme, faculty. (Department and level are in the lookup
   payload, not on the printed receipt.)
4. **Document** — document type, tier, ready date. **No submitted date and no internal
   request id**: the receipt number is the only reference the student or staff ever quote.
5. **Payment** — table of payments (payment type, provider reference, date, amount), then
   **Total paid** and currency. Whole XAF, `number_format`, no decimals.
6. **Collection office** — office name and `collection_instructions`.
7. **Instructions** — bring this receipt and your student ID; if a representative collects,
   they must present this receipt and a photocopy of your school ID; do not share a
   photograph of the receipt with anyone who is not collecting the document.
8. **Office stamp** — dashed-border box labelled "Office stamp", carrying the note "Staff
   verify this receipt number in CampusDesk before releasing the document."
9. Footer — "This receipt authorises collection of the document named above, at the office
   named above, and only for the student named above." + generation timestamp.

No signature line (decided). All dates rendered in `config('receipts.timezone')`
(`Africa/Douala`, UTC+1) regardless of the app's UTC default, formatted `27 Nov 2026, 14:32`.

Formats: A5 default, A4 selectable, A6 available in the selector; the emailed attachment is
always A5.

---

## 9. Security and privacy rules

- **Lookup is authenticated and department-scoped.** There is no unauthenticated verification
  endpoint; the QR/verification-URL idea is deferred.
- **Out-of-scope requests are indistinguishable from unknown codes** (same 404), so the lookup
  cannot enumerate other offices' receipts.
- **The code is never listed** in any staff list or admin table. The only sources are the PDF
  and the student's request page.
- **Full identity is shown on lookup**, by decision: staff must compare the matricule against
  a physical ID.
- **Handover is idempotent and race-safe** via `lockForUpdate` on the request plus the unique
  index on `pickup_records.request_id`.
- **PII stays out of broadcast payloads** — the existing outbox envelope is unchanged; the
  frontend invalidation refetches over authenticated endpoints.
- **PDF access**: owning student or Super Admin (support). Not other students, not other staff.
  The JSON receipt endpoint uses the same owner-or-Super-Admin rule.
- **Every privileged mutation is attributable**: override and re-point both record an actor, a
  reason, and a timestamp; handovers record actor + office + time.
- **Downloaded PDFs are not secrets**: they contain the code, which is the only secret, but it
  is only useful to staff in the correct office together with the physical document.

---

## 10. Code style

Follow the existing patterns. A service that owns a transaction looks like this:

```php
// app/Services/PickupHandoverService.php
public function handOver(Receipt $receipt, User $actor, ?string $receivedByNote = null): PickupRecord
{
    return DB::transaction(function () use ($receipt, $actor, $receivedByNote) {
        $request = DocumentRequest::query()
            ->whereKey($receipt->request_id)
            ->lockForUpdate()
            ->firstOrFail();

        abort_unless($this->actorMayRelease($request, $actor), 404, 'No receipt found for your office.');
        abort_if($request->pickupRecord()->exists(), 409, 'This document has already been handed over.');
        abort_unless($request->status === DocumentRequest::STATUS_READY, 409, 'This request is not ready for collection.');

        $record = $request->pickupRecord()->create([
            'receipt_id'           => $receipt->id,
            'office_department_id' => $request->pickup_department_id,
            'office_name_snapshot' => $request->pickup_office_name_snapshot,
            'handed_over_by'       => $actor->id,
            'handed_over_by_name'  => $actor->name,
            'collected_at'         => now(),
            'received_by_note'     => $receivedByNote,
        ]);

        $request->update(['status' => DocumentRequest::STATUS_COLLECTED]);
        // status history, outbox event, student notification …
        return $record;
    });
}
```

Conventions to hold:

- Whole XAF as integers; never floats.
- Model imports alias `App\Models\Request as DocumentRequest` inside controllers, as the
  codebase already does.
- One responsibility per service; controllers validate and delegate.
- Frontend: `<script setup lang="ts">`, API calls only in `src/services/*`, state in
  `src/composables/*`, shared UI from `src/components/*`, no `fetch`/axios in views.
- User-facing copy in the project's existing voice ("Your transcript request is ready for
  collection."), no technical strings.

---

## 11. Testing strategy

Backend — PHPUnit 11 feature tests, `RefreshDatabase`, SQLite in memory, `Mail::fake` /
`Queue::fake` where side effects matter.

| Test class | Covers |
|---|---|
| `ReceiptIssuanceTest` | Receipt minted exactly once on final-stage approval; stored code is 6 chars from the base32 alphabet; rendered label matches `^CD-\d{4}-[0-9A-Z]{6}$` and uses the issue year in the receipt timezone; no receipt on `rejected`; none while `in_review`; a second transition to ready does not duplicate; a request created already `ready` mints nothing |
| `ReceiptPdfTest` | 200 + `application/pdf` for the owner; 403 for another student; 200 for Super Admin; `?format=a4` and `a6` accepted, invalid format 422; content contains the receipt code and office name and no request id; 404 without a receipt |
| `ReceiptNotificationTest` | `ready` email attaches `receipt-{code}.pdf`; no attachment on other statuses; a dompdf failure is reported and the email still sends; `collected` copy names the office |
| `PickupLookupTest` | Normalization variants resolve; full identity payload; identical 404 for another office and an unknown code; collected state includes the handover summary; students refused |
| `PickupHandoverTest` | Handover writes one record + status history + outbox event + notification; second attempt 409; not-ready 409; other office 404; student 403; missing code 422 |
| `PickupAwaitingListTest` | Scoped to the actor's departments; oldest first by the ready timestamp; `age_days` and `aged`; `student_name` present; **no receipt code**; `collected` rows absent |
| `PickupOverrideTest` | Pickup admin and Super Admin can override with a reason; another department's admin and plain staff 403; short reason 422; already collected 409; not-ready 409 |
| `PickupRepointTest` | Super Admin only; before/after audit row with reason; student notification; collected 409; lookup follows the new office |
| `PickupOfficeConfigTest` | Configuration accepted and returned with the relation; submission blocked without an office (422); public list hides unconfigured types; snapshot survives config changes; department delete 409 |
| `BackfillReceiptsCommandTest` | Issues only for `ready`; idempotent; skips `collected` and non-ready; `--dry-run` writes nothing |
| `CollectionAndNotificationTest` (rewritten) | Student cannot reach `collected` by patch, post or put |
| `RequestEventOutboxTest`, `PublishRequestEventTest` (updated) | Drive the status change through the pickup handover instead of the removed collect endpoint |

Fixtures use `tests/Concerns/BuildsPickupScenario.php`: one faculty, an academic department,
the pickup office, a second office, a configured request type, and the student, pickup staff,
other staff, pickup admin and Super Admin. Fixtures must move requests with model updates so
the receipt observer fires.

Frontend — Vitest, one spec per new surface:

| Spec | Covers |
|---|---|
| `StudentReceipt.spec.ts` | Card renders office, instructions and code; download per format; error state; collected state; no collect affordance; empty state |
| `PickupPage.spec.ts` | Lookup normalizes and submits; ready state renders identity + handover button; nothing sent before confirming; collected state hides the action; 404 message; awaiting list with age and name tooltip; override affordance only for dept admins; matricule gate |
| `AdminPickupActions.spec.ts` | Re-point and release visible only when ready; reason required; collected state is read-only |
| `StudentPages.spec.ts` (updated) | Remove the collect-flow expectations, add the receipt ones |

No request-type configuration or handover test may rely on ordering of unordered collections;
assert sets, as the existing tests do.

---

## 12. Migration, seeding, backfill

- Migrations are additive; `pickup_department_id` is nullable so existing rows survive.
- **`RequestTypeSeeder`** sets a pickup office per type (the office that produces the
  document — e.g. transcripts at the Transcripts & Records Department) and sample
  `collection_instructions`.
- **`SeedRequestProgressionService`** relies on the observer for `ready`; for `collected`
  fixtures it must also create a `pickup_records` row with a staff actor from the pickup
  department, otherwise seeded demos show `collected` without a handover.
- **`php artisan receipts:backfill {--dry-run}`** — for every `ready` request without a
  receipt, mint one; skip `collected` entirely; report how many receipts it issued
  (`--dry-run` reports the count without writing); safe to run repeatedly. Must run once
  after deploy, before staff start releasing.

---

## 13. Legacy data

Requests already `collected` before this feature shipped have no receipt and no pickup record.
They are **not** backfilled: manufacturing an authorization that never existed would corrupt
the audit trail. They remain `collected` and are visibly "legacy" by the absence of a pickup
record. Any report that counts `collected` requests should state whether it includes legacy
rows; the admin stats endpoint keeps its current definition until V2.

---

## 14. Boundaries

**Always**
- Run `php artisan test` and `npm run test` before committing.
- Mint inside the `ready` transaction; never create a receipt from a controller action.
- Snapshot the office name on the request and on the pickup record.
- Write an audit record for override and re-point.
- Keep money in integer XAF.
- Keep the receipt code out of lists and broadcast payloads.

**Ask first**
- Adding any dependency beyond the approved `barryvdh/laravel-dompdf`.
- Any schema change beyond §5.
- Changing how `ready` is detected or adding a new path to `ready`.
- Changing the app-wide timezone (the receipt pins its own).
- Touching `status_history` semantics.
- Changing the receipt label format or the code alphabet (printed receipts in the wild).

**Never**
- Re-introduce a student-reachable path to `collected`.
- Allow staff to look up receipts outside their departments.
- Show the receipt code in the awaiting list or any admin table.
- Regenerate or reissue a code.
- Store or print a student photograph.
- Put student PII in a broadcast payload.
- Delete a failing test without a replacement that covers the removed behaviour.

---

## 15. Success criteria

1. Approving the final stage of a request produces exactly one receipt, and the request page
   shows its code within one refetch.
2. `PATCH /api/requests/{request}/collect` no longer exists (404), and no student UI offers
   collection.
3. A staff member in the pickup department can type `4F7QK2` (or the full code, any case, with
   or without dashes) and reach a Hand over Document action.
4. A staff member of any other department receives `404 No receipt found for your office.` for
   the same code.
5. A completed handover writes one `pickup_records` row, one `status_history` row, one outbox
   event, and one student notification; a second attempt returns 409.
6. The awaiting list returns only that office's `ready` requests, oldest first, with no receipt
   code and no release action for plain staff; each row reveals the student name on hover
   **and** on keyboard focus.
7. The PDF renders on A5 and A4 with the university header, student block, document block,
   payment breakdown, office and instructions, and an empty stamp box; it is reachable after
   collection and contains no internal request id.
8. The `ready` email arrives with an A5 PDF attached, and a PDF failure does not block the
   email.
9. A request type with no pickup office cannot be submitted against (422), and every seeded
   request type has one.
10. Override and re-point both require a reason and are attributable in the database.
11. `php artisan test` and `npm run test` pass; `receipts:backfill` is idempotent and leaves
    `collected` rows untouched.

---

## 16. Out of scope (deferred)

| Deferred item | Why |
|---|---|
| QR codes / camera scanning | No camera at the counter; adds a dependency and a failure mode for no gain |
| Receipt expiry or "collect by" dates | Creates a second class of stuck student; the confirmed decision was no expiry |
| Abandoned/uncollected terminal state | Invites staff to close cases instead of chasing students; needs real data first |
| Matricule search for pickup staff | Would make the receipt optional |
| Admin code regeneration | A reissued code strands a printout someone may already carry |
| Refunds for rejected requests | Separate money feature; rejection simply means no receipt |
| Student photographs on the receipt | No photo exists anywhere; data-protection scope |
| Office directory (address, hours, phone) | Covered in V1 by free-text `collection_instructions` |
| SMS delivery | Email + in-app already exist; SMS needs a provider |
| Public/unauthenticated verification URL | Nothing to verify without PII exposure |
| Multi-copy quantities per request | Not modelled anywhere in the request flow |
| Appointment scheduling for pickup | Different feature |
| Thermal (58/80 mm) receipt printing | Different template and hardware |
| Pickup metrics on the admin dashboard | Needs a release cycle of real data first |
| University logo in the receipt header | Asset still in production; text-only header ships first |

---

## 17. Review decisions (closed)

| # | Question | Decision |
|---|---|---|
| 1 | Approve `barryvdh/laravel-dompdf`? | **Approved.** It is the only option that supports the emailed attachment |
| 2 | Student name in the awaiting list | **Excluded from the row, revealed on hover.** The API returns `student_name`; the table shows document, matricule, ready date and age, and reveals the name on hover **and on keyboard focus**. The name is in the payload — hover is a visual courtesy, not a control |
| 3 | Receipt header | **Text-only** (`University of Buea` / `CampusDesk`) for V1; the logo asset is in progress and is deferred |
| 4 | Super Admin PDF access | **Granted** for support |
| 5 | Override identification | **Select the row, retype the matricule** (§6.6) |
| 6 | Request reference on the receipt | **Receipt number alone**; the internal request id is not printed |

No open questions remain.

---

## 18. Implementation record

Built as specified on 28 November 2026, on `feat/pickup-receipts`, one commit per task. Notes
worth keeping:

- **Deviations:** none in behaviour. Three implementation choices are worth recording:
  a `ReceiptDocument` service builds the receipt payload once for the JSON endpoint, the PDF
  and the email attachment; `receipts:backfill` is a command rather than a migration step;
  and `RequestReceiptObserver` only fires on Eloquent model events, so a request created
  already `ready` (and any mass update to `ready`) skips issuance — the
  `created already ready` case is covered in `ReceiptIssuanceTest`.
- **Three defects caught by testing and the browser pass, not by review:**
  `status_history.changed_at` is not cast, so rendering `receipt.ready_at` for a genuinely
  approved request threw — found by the end-to-end test that approves through the API and
  then downloads the PDF. The verification panel did not display the receipt number it had
  just resolved — found by a test asserting the code appears in the panel but never in the
  awaiting list. And `RequestResource` exposed `receipt` through `whenLoaded`, so the student
  request endpoint silently omitted the key and the Collection card showed "no receipt" for a
  request that had one — found in the browser, fixed at both layers (relations are loaded, and
  the keys are always present).
- **The receipt PDF must stay small.** Without font subsetting dompdf embeds the full DejaVu
  families and a one-page receipt is 1.1 MB; a mail sandbox dropped the part silently while
  the body still claimed it was attached. Subsetting brings it to 32 KB, and
  `ReceiptPdfTest` fails if it grows past 200 KB.
- **Status at 28 November 2026 — not yet verified:** the manual verification script had not
  been run in a browser; it was deferred to the T21 staging pass. Pint had not been run
  locally (requires PHP ^8.3; the machine has 8.2.12). Track T21 in
  [tasks/todo.md](../tasks/todo.md).
- **Release step still outstanding at 28 November 2026:** run `php artisan receipts:backfill`
  on staging after deploying, before staff begin releasing documents.
