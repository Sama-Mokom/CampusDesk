# Task List: Pickup Receipts — V1

Plan: [tasks/plan.md](plan.md) · Spec: [Docs/SPEC_PICKUP_RECEIPTS.md](../Docs/SPEC_PICKUP_RECEIPTS.md)

## Status at 28 November 2026

| Tasks | State |
|---|---|
| T0–T1 (spec restored, dompdf + config) | ✅ Done |
| T2–T5 (schema, models, configuration, seeders) | ✅ Done |
| T6–T8 (issuance, PDF, email) | ✅ Done |
| T9 (student receipt card) | ✅ Done |
| T10–T13 (lookup, handover, awaiting list, override, re-point) | ✅ Done |
| T14–T16 (pickup page, awaiting table, override dialog, admin panel) | ✅ Done |
| T17–T18 (student collect path removed) | ✅ Done |
| T19 (backfill command) | ✅ Done |
| T20 (documentation) | ✅ Done |
| T21 (release preparation) | ⬜ Outstanding: `receipts:backfill` and the browser pass. Staging deployed `4bd4f26` on 3 December 2026 with migrations applied. |

Every task must leave the test suites green. Backend tasks run
`php artisan test --filter=<Focus>` while working and the full `php artisan test` before
being marked done. Frontend tasks run `npm run test`, `npm run typecheck` and `npm run lint`
from `Frontend/`. See the Environment notes in the plan before T1.

---

## Phase 0 — Baseline

### T0 — Restore the approved spec and intent record

**Description:** The approved spec (`Docs/SPEC_PICKUP_RECEIPTS.md`), the confirmed
statement of intent (`Docs/intent/pickup-receipts.md`) and the review decisions were lost
when the working tree was reverted. Re-author both documents from the approved content:
18 confirmed decisions, four new tables/columns, five endpoints, the removal of the student
collect path, and the six review decisions (dompdf approved, name on hover, text-only
header, Super Admin PDF access, override by row + matricule, receipt number only).

**Acceptance criteria:**
- [ ] Spec contains Objective, Tech Stack, Commands, Structure, Data model, Lifecycle, API,
      UI surfaces, Receipt document, Security, Code style, Testing, Migration, Boundaries,
      Success criteria, Out of scope, Review decisions
- [ ] Intent record lists the 18 decisions and the out-of-scope list
- [ ] Both documents are reviewed by the human before T1 starts

**Verification:** Human read-through against this task list; no endpoint or column described
that the plan does not build.

**Dependencies:** None · **Scope:** Medium · **Files:** `Docs/SPEC_PICKUP_RECEIPTS.md`,
`Docs/intent/pickup-receipts.md`

### T1 — Add the PDF dependency and receipt configuration

**Description:** Install `barryvdh/laravel-dompdf` (^3.1.2 — earlier versions cap at Laravel
11) and add `config/receipts.php` holding the prefix, university name, timezone, default
format and allowed formats. Add the variables to `.env.example`.

**Acceptance criteria:**
- [ ] `barryvdh/laravel-dompdf` is locked at `^3.1.2` with the caret intact in `composer.json`
- [ ] `config('receipts.timezone')` is `Africa/Douala`, `prefix` is `CD`, `default_format`
      is `a5`, `formats` is `['a5','a4','a6']`, and the alphabet excludes `I`, `L`, `O`, `U`
- [ ] `app('dompdf.wrapper')->loadHTML('<p>x</p>')->output()` returns `%PDF` bytes
- [ ] Existing suite still passes

**Verification:** `php artisan test`; a throwaway script that resolves `dompdf.wrapper` and
prints the first four bytes.

**Dependencies:** T0 · **Scope:** Small · **Files:** `campusdesk/composer.json`,
`campusdesk/composer.lock`, `campusdesk/config/receipts.php`, `campusdesk/.env.example`

---

## Phase 1 — Data foundation

### T2 — Create `receipts` and `pickup_records`

**Description:** Two migrations and their Eloquent models, with the relations on `Request`
(`receipt()`, `pickupRecord()`, `pickupDepartment()`) and the unique indexes that make
double-minting and double handover impossible at the database level.

**Acceptance criteria:**
- [ ] `receipts`: `request_id` unique FK cascade, `code` `char(6)` unique, `issued_at`
- [ ] `pickup_records`: `request_id` unique FK cascade, nullable `receipt_id`,
      `office_department_id`, `office_name_snapshot`, `handed_over_by`,
      `handed_over_by_name`, `collected_at` (indexed), `received_by_note`, `is_override`,
      `override_reason`
- [ ] `Receipt::receiptCode()` returns `CD-{year in receipts.timezone}-{code}`
- [ ] A second `pickup_records` row for the same request throws a query exception

**Verification:** `php artisan test`; migrate a throwaway SQLite database from scratch.

**Dependencies:** None · **Scope:** Medium · **Files:** two migrations,
`app/Models/Receipt.php`, `app/Models/PickupRecord.php`, `app/Models/Request.php`

### T3 — Add pickup configuration and the request snapshot

**Description:** Column additions for configuration (`request_types`) and the frozen
snapshot (`requests`), plus fillable/relations/casts on both models.

**Acceptance criteria:**
- [ ] `request_types`: `pickup_department_id` (nullable FK, nullOnDelete, indexed),
      `collection_instructions` (text nullable)
- [ ] `requests`: `pickup_department_id` (nullable FK, indexed),
      `pickup_office_name_snapshot` (string 150)
- [ ] Both models expose the relations; `$fillable` includes the new columns
- [ ] Existing rows migrate without error

**Verification:** `php artisan test`; `migrate:fresh --seed` on a throwaway database.

**Dependencies:** None · **Scope:** Medium · **Files:** two migrations,
`app/Models/RequestType.php`, `app/Models/Request.php`

### T4 — Configure pickup offices and require one at submission

**Description:** Super Admin can set the pickup office and collection instructions on a
request type; values are snapshotted onto a new request; a type with no office cannot be
submitted against and is hidden from the public list; a department used as a pickup office
cannot be deleted.

**Acceptance criteria:**
- [ ] `POST/PATCH /api/admin/request-types` accepts `pickup_department_id`
      (`exists:departments,id`) and `collection_instructions` (`max:1000`), and returns both
      with the `pickup_department` relation
- [ ] `DELETE /api/admin/departments/{id}` returns 409 when referenced as a pickup office
- [ ] `RequestCreationService` writes the office id + name snapshot; later edits to the type
      do not change an existing request
- [ ] Submitting against an unconfigured type returns 422 with a clear message
- [ ] `GET /api/request-types` omits unconfigured types
- [ ] The admin request-type form exposes both fields and requires the office

**Verification:** `php artisan test --filter=PickupOfficeConfigTest`;
`npm run test -- src/components/__tests__/AdminDashboard.spec.ts`; manual form check.

**Dependencies:** T3 · **Scope:** Medium · **Files:**
`app/Http/Controllers/AdminReferenceController.php`,
`app/Services/RequestCreationService.php`,
`app/Http/Controllers/ReferenceDataController.php`,
`Frontend/src/views/admin/AdminReferencesPage.vue`,
`Frontend/src/composables/admin/useAdminReferences.ts`,
`Frontend/src/composables/admin/shared.ts`

### T5 — Seed pickup offices, instructions and handovers

**Description:** Give every seeded request type a pickup office and sample instructions; make
`collected` fixtures carry a pickup record so demos match the new model.

**Acceptance criteria:**
- [ ] Every seeded request type has a non-null `pickup_department_id` and
      `collection_instructions`
- [ ] Seeded `collected` requests have a `pickup_records` row written by a staff member of
      their pickup department; seeded `ready` requests have exactly one receipt
- [ ] `DatabaseSeederIntegrationTest` asserts both

**Verification:** `php artisan test`; `migrate:fresh --seed` on a throwaway database.

**Dependencies:** T2, T4 · **Scope:** Small · **Files:**
`database/seeders/RequestTypeSeeder.php`,
`database/seeders/SeedRequestProgressionService.php`,
`tests/Feature/DatabaseSeederIntegrationTest.php`

### Checkpoint A — Foundation
- [ ] Migrations and seeders run clean on a throwaway database
- [ ] `php artisan test`, `npm run test`, `npm run typecheck`, `npm run lint` pass
- [ ] Review with human before Phase 2

---

## Phase 2 — Receipt issuance

### T6 — Mint a receipt when a request becomes ready

**Description:** `ReceiptIssuer` generates a unique 6-character core with the base32
alphabet and retry-on-collision; `RequestReceiptObserver` calls it inside the `ready`
transition. Registered in `AppServiceProvider`.

**Acceptance criteria:**
- [ ] Final-stage approval creates exactly one receipt with `issued_at` set
- [ ] Rejection and intermediate approval create none
- [ ] Reaching `ready` again does not create a second receipt or change the code
- [ ] A request *created* already `ready` mints nothing (the backfill owns that case)
- [ ] Codes match the configured alphabet and are unique across requests
- [ ] The label year follows `receipts.timezone` at a year boundary

**Verification:** `php artisan test --filter=ReceiptIssuanceTest`. Fixtures must use model
updates, not `query()->update()`.

**Dependencies:** T2 · **Scope:** Small · **Files:** `app/Services/ReceiptIssuer.php`,
`app/Observers/RequestReceiptObserver.php`, `app/Providers/AppServiceProvider.php`,
`tests/Feature/ReceiptIssuanceTest.php`

### T7 — Receipt endpoints and PDF template

**Description:** The receipt as JSON and as a PDF from one payload builder and one Blade
template whose page size is a parameter; `RequestResource` exposes the pickup office and
receipt blocks.

**Acceptance criteria:**
- [ ] `GET /api/requests/{request}/receipt` returns the payload; 404 when the request has none
- [ ] `GET /api/requests/{request}/receipt.pdf?format=a5|a4|a6` returns `application/pdf` for
      the owner and a Super Admin; 403 for another student; 422 for an unknown format
- [ ] The PDF carries the receipt number, student, document, payment table, total, office,
      instructions and an empty stamp box — and no internal request id
- [ ] An accented name and a long programme name do not overflow A5

**Verification:** `php artisan test --filter=ReceiptPdfTest`; open a generated A4 and A5.

**Dependencies:** T2, T6 · **Scope:** Medium · **Files:**
`app/Services/ReceiptDocument.php`, `app/Http/Controllers/ReceiptController.php`,
`app/Http/Resources/ReceiptResource.php`, `resources/views/receipts/pickup.blade.php`,
`routes/api.php`, `app/Http/Resources/RequestResource.php`,
`tests/Feature/ReceiptPdfTest.php`

### T8 — Attach the receipt to the ready email and update the copy

**Description:** The `ready` email carries the A5 PDF; a PDF failure must not block the
email. The `collected` notification becomes a handover message naming the office.

**Acceptance criteria:**
- [ ] The `ready` mailable attaches `receipt-{code}.pdf` with `application/pdf`
- [ ] A dompdf exception is reported and the email still sends, without the attachment
- [ ] Other statuses carry no attachment
- [ ] `collected` and `ready` notification copy matches the new flow

**Verification:** `php artisan test --filter=ReceiptNotificationTest`.

**Dependencies:** T6, T7 · **Scope:** Small · **Files:** `app/Mail/RequestStatusUpdated.php`,
`app/Services/RequestStatusNotificationService.php`,
`tests/Feature/ReceiptNotificationTest.php`

### Checkpoint B — Issuance
- [ ] A request driven to `ready` through the API has a receipt and a downloadable PDF
- [ ] Full backend suite passes

---

## Phase 3 — Student surface

### T9 — Show the receipt to the student

**Description:** A Collection card on the request detail page: office, instructions, receipt
number, download with a size selector, and a collected state showing the handover. The
"Mark as collected" button stays until T18 so the system keeps a working close path.

**Acceptance criteria:**
- [ ] On `ready`, the card shows office, instructions and receipt number, and downloads the
      chosen format
- [ ] On `collected`, the card shows "Collected on … — …" and stays downloadable
- [ ] The card is absent before `ready`; a download failure leaves the details visible

**Verification:** `npm run test -- src/components/__tests__/StudentReceipt.spec.ts`;
`npm run typecheck`.

**Dependencies:** T7 · **Scope:** Medium · **Files:**
`Frontend/src/components/student/StudentReceiptCard.vue`,
`Frontend/src/views/student/StudentRequestDetailPage.vue`,
`Frontend/src/services/requests.ts`, `Frontend/src/types/index.ts`,
`Frontend/src/components/__tests__/StudentReceipt.spec.ts`

### Checkpoint C — Student
- [ ] Seeded ready request → student sees the office and downloads the PDF
- [ ] Both suites pass

---

## Phase 4 — Pickup API

### T10 — Verification lookup

**Description:** `GET /api/pickup/receipts/{code}` with input normalisation and
department-scoped authorisation, returning full identity, document, payments and state.

**Acceptance criteria:**
- [ ] `CD-2026-4F7QK2`, `CD20264F7QK2`, `4F7QK2`, `4f7qk2` all resolve; `O/I/L` are read as
      `0/1/1`
- [ ] Staff of the pickup department get the full payload; staff of another department get
      404 `No receipt found for your office.` — byte-identical to an unknown code
- [ ] `state` is `ready` or `collected`; collected responses include the handover summary
- [ ] Throttled at 30 requests/minute; students and staff of other offices are refused

**Verification:** `php artisan test --filter=PickupLookupTest`.

**Dependencies:** T2, T7 · **Scope:** Medium · **Files:**
`app/Http/Controllers/PickupController.php`, `app/Http/Resources/PickupLookupResource.php`,
`app/Models/Receipt.php` (normaliser), `routes/api.php`, `tests/Concerns/BuildsPickupScenario.php`,
`tests/Feature/PickupLookupTest.php`

### T11 — Handover

**Description:** `PickupHandoverService` and `POST /api/pickup/handovers`: the only path to
`collected`.

**Acceptance criteria:**
- [ ] A successful handover writes one `pickup_records` row, flips the request to
      `collected`, writes `status_history` with the staff actor, records the outbox event
      (`request.status_changed`) and notifies the student
- [ ] A second handover returns 409 and writes nothing
- [ ] A request that is not `ready` returns 409
- [ ] Staff of another office get 404; students get 403

**Verification:** `php artisan test --filter=PickupHandoverTest`.

**Dependencies:** T2, T10 · **Scope:** Medium · **Files:**
`app/Services/PickupHandoverService.php`, `app/Http/Controllers/PickupController.php`,
`app/Http/Requests/PickupHandoverRequest.php`, `app/Http/Resources/PickupRecordResource.php`,
`tests/Feature/PickupHandoverTest.php`

### T12 — Awaiting-pickup list

**Description:** `GET /api/pickup/awaiting` — read-only, department-scoped, oldest first,
with age and an aged flag.

**Acceptance criteria:**
- [ ] Returns only `ready` requests whose pickup office is one of the actor's departments
- [ ] Oldest first by the `ready` status-history timestamp, not `updated_at`
- [ ] `student_name`, `matricule`, `age_days` and `aged` (30+) present; **no receipt code**
- [ ] `collected` requests are absent; students are refused

**Verification:** `php artisan test --filter=PickupAwaitingListTest`.

**Dependencies:** T10 · **Scope:** Small · **Files:**
`app/Http/Controllers/PickupController.php`, `app/Http/Resources/AwaitingPickupResource.php`,
`tests/Feature/PickupAwaitingListTest.php`

### T13 — Override and re-point

**Description:** `POST /api/pickup/handovers/override` (pickup-dept admin or Super Admin,
reason required) and `PATCH /api/admin/requests/{request}/pickup-office` (Super Admin,
reason required, audited).

**Acceptance criteria:**
- [ ] Override by the pickup department's admin and by a Super Admin succeeds, sets
      `is_override`, stores the reason and says so in the status history
- [ ] Another department's admin and plain staff get 403; short reason 422; already
      collected 409
- [ ] Re-point writes before/after to `administrative_actions`, updates the snapshot,
      notifies the student, returns 409 once collected, and moves the lookup to the new office
- [ ] Only a Super Admin may re-point

**Verification:** `php artisan test --filter=PickupOverrideTest` and
`--filter=PickupRepointTest`.

**Dependencies:** T11, T4 · **Scope:** Medium · **Files:**
`app/Http/Controllers/PickupController.php`, `app/Http/Requests/PickupOverrideRequest.php`,
`app/Http/Controllers/AdminOverviewController.php` (detail payload), `routes/api.php`,
`tests/Feature/PickupOverrideTest.php`, `tests/Feature/PickupRepointTest.php`

### Checkpoint D — Pickup API
- [ ] The full pickup flow works through HTTP only
- [ ] Full backend suite passes

---

## Phase 5 — Staff and admin UI

### T14 — Pickup page with verification and handover

**Description:** `PickupPage.vue` mounted at `/staff/pickup` and `/dept-admin/pickup`, with
an autofocused verify panel, a confirm-then-hand-over action, and navigation entries.

**Acceptance criteria:**
- [ ] One input; Enter submits; lowercase and prefix-free input work
- [ ] Success renders identity, document, payments and office with one **Hand over document**
      button behind a confirm dialog; nothing is sent before confirming
- [ ] Already collected renders a non-actionable state with the handover summary
- [ ] 404 renders `No receipt found for your office.`
- [ ] Both shells link to the page

**Verification:** `npm run test -- src/components/__tests__/PickupPage.spec.ts`; manual pass.

**Dependencies:** T10, T11 · **Scope:** Medium · **Files:**
`Frontend/src/views/PickupPage.vue`, `Frontend/src/components/pickup/PickupVerifyPanel.vue`,
`Frontend/src/composables/usePickup.ts`, `Frontend/src/services/pickup.ts`,
`Frontend/src/router/index.ts`, `Frontend/src/App.vue`, `Frontend/src/types/index.ts`

### T15 — Awaiting-pickup table

**Description:** The read-only list inside `PickupPage`, with the student name revealed on
hover **and keyboard focus**.

**Acceptance criteria:**
- [ ] Columns: document, matricule, ready date, age; aged rows use the warning tone
- [ ] A tooltip opens on hover and on `focus`/`focus-within`; the name is reachable without a
      mouse
- [ ] No receipt code appears in the DOM at all
- [ ] No row action for plain staff

**Verification:** `npm run test -- src/components/__tests__/PickupPage.spec.ts`; keyboard-only
pass (Tab to the matricule, confirm the tooltip opens).

**Dependencies:** T12, T14 · **Scope:** Medium · **Files:**
`Frontend/src/components/pickup/PickupAwaitingTable.vue`,
`Frontend/src/views/PickupPage.vue`

### T16 — Override dialog and Super Admin request actions

**Description:** The row-level **Release without receipt** flow for pickup admins, and the
**Move collection office** / **Release document** panel on the Super Admin request detail.

**Acceptance criteria:**
- [ ] The dialog shows the matricule to retype, a required reason (min 10 chars) and an
      optional "received by" note; the action stays disabled until the matricule matches
- [ ] The affordance renders only for dept admins, only on their own office's rows
- [ ] The admin request detail shows the office, receipt number and handover state, with
      re-point and release actions hidden once collected
- [ ] Both surfaces have component specs (`PickupPage.spec.ts` for the dialog, plus a new
      spec for the admin panel)

**Verification:** `npm run test`; `npm run typecheck`; manual pass.

**Dependencies:** T13, T15 · **Scope:** Medium · **Files:**
`Frontend/src/components/pickup/PickupOverrideDialog.vue`,
`Frontend/src/components/admin/AdminPickupActions.vue`,
`Frontend/src/views/admin/AdminRequestsPage.vue`,
`Frontend/src/services/pickup.ts`, `Frontend/src/services/admin.ts`,
`Frontend/src/components/__tests__/AdminPickupActions.spec.ts`

### Checkpoint E — UI complete
- [ ] Run the full manual verification script in `tasks/plan.md`
- [ ] Both suites pass; `typecheck` and `lint` clean

---

## Phase 6 — Retire student collection

### T17 — Remove the backend collect path

**Description:** Delete the route and `RequestController::collect`, and rewrite the tests
that used it — including the two outbox/event tests that relied on it as a convenient
status change.

**Acceptance criteria:**
- [ ] `PATCH /api/requests/{request}/collect` returns 404 for patch, post and put
- [ ] `RequestController::collect` no longer exists and nothing calls it
- [ ] `CollectionAndNotificationTest` proves a student cannot reach `collected` by any route
- [ ] `RequestEventOutboxTest` and `PublishRequestEventTest` drive the status change through
      the pickup handover instead, and pass

**Verification:** `php artisan test` (full suite).

**Dependencies:** T11 · **Scope:** Small · **Files:** `routes/api.php`,
`app/Http/Controllers/RequestController.php`,
`tests/Feature/CollectionAndNotificationTest.php`,
`tests/Feature/RequestEventOutboxTest.php`, `tests/Feature/PublishRequestEventTest.php`

### T18 — Remove the student collect UI

**Description:** Delete `markRequestCollected`, the button and the `pending === 'collect'`
branch; update the specs that assert them.

**Acceptance criteria:**
- [ ] No "Mark as collected" text or collect call remains in `Frontend/src`
- [ ] `StudentPages.spec.ts` asserts the absence and covers the receipt card instead
- [ ] `utils/__tests__/error.spec.ts` no longer quotes the removed message

**Verification:** `npm run test`, `npm run typecheck`, `npm run lint`.

**Dependencies:** T17, T9 · **Scope:** Small · **Files:**
`Frontend/src/services/requests.ts`,
`Frontend/src/views/student/StudentRequestDetailPage.vue`,
`Frontend/src/components/__tests__/StudentPages.spec.ts`,
`Frontend/src/utils/__tests__/error.spec.ts`

### Checkpoint F — No student path
- [ ] `grep -ri "collect" Frontend/src campusdesk/app` shows only pickup code
- [ ] Both suites pass

---

## Phase 7 — Backfill, docs, release

### T19 — `receipts:backfill` command

**Description:** Mint receipts for `ready` requests that lack one; skip `collected` entirely;
idempotent; `--dry-run`.

**Acceptance criteria:**
- [ ] Creates one receipt per ready request without one; a second run creates nothing
- [ ] Never touches `collected` requests, nor requests that never reached `ready`
- [ ] `--dry-run` writes nothing and reports the count

**Verification:** `php artisan test --filter=BackfillReceiptsCommandTest`.

**Dependencies:** T6 · **Scope:** Small · **Files:**
`app/Console/Commands/BackfillPickupReceipts.php`,
`tests/Feature/BackfillReceiptsCommandTest.php`

### T20 — Documentation

**Description:** Bring the project docs in line with the shipped behaviour.

**Acceptance criteria:**
- [ ] `API.md`: the five new endpoints, the removal of collect, the error table, throttles
- [ ] `DATABASE.md`: new tables/columns, relations, invariants, migration history
- [ ] `FEATURES.md` and `USER_FLOWS.md`: the receipt and pickup journey per role
- [ ] `DECISIONS.md`: an ADR for mint-at-ready, code-only lookup, read-only list
- [ ] `TESTING.md`: the new suites and the current baselines
- [ ] Spec `Status:` updated to implemented, with an implementation record

**Verification:** Read-through against the code; no endpoint or column described that does not
exist.

**Dependencies:** T17 · **Scope:** Medium · **Files:** `Docs/API.md`, `Docs/DATABASE.md`,
`Docs/FEATURES.md`, `Docs/USER_FLOWS.md`, `Docs/DECISIONS.md`, `Docs/TESTING.md`,
`Docs/SPEC_PICKUP_RECEIPTS.md`

### T21 — Release preparation

**Description:** Staging deployment checks and the post-deploy backfill.

**Acceptance criteria:**
- [x] Staging deployed `4bd4f26` on 3 December 2026; `migration_step_completed=true`
- [ ] `receipts:backfill --dry-run`, review, then run it
- [ ] The manual verification script passes against staging over a loopback port forward (Session Manager, or SSH as the rollback path)
- [ ] Rollback documented: the tables are additive and the previous image returns the old
      collect endpoint
- [x] `Docs/HANDOFF.md` records the backfill as a required deploy step

**Verification:** Staging smoke test; CI green.

**Dependencies:** T18, T19, T20 · **Scope:** Small · **Files:** `Docs/HANDOFF.md`,
`CI-CD.md` (if the release checklist lives there)

### Checkpoint G — Complete
- [ ] All acceptance criteria met
- [ ] Both suites, `typecheck` and `lint` pass
- [ ] Backfill run recorded
