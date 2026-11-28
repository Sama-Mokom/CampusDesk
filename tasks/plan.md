# Implementation Plan: Pickup Receipts — V1

Source spec: `Docs/SPEC_PICKUP_RECEIPTS.md` (restored in T0 — the approved spec and its
intent record were part of the reverted working tree and are not yet in this branch)
Task list: [tasks/todo.md](todo.md)

## Overview

Replace student self-attestation of collection with an authorized handover. A receipt is
minted when a request becomes `ready`; the student downloads and presents it; staff at the
configured pickup office type its code, confirm the student's identity, and record the
handover. That action becomes the only path to `collected`.

The work spans four areas: schema and configuration on `request_types`/`requests`, receipt
issuance and PDF rendering, a pickup surface for staff, and the retirement of the existing
collect endpoint. It also touches seeders, the notification/email path, admin configuration
UI, and six documentation files.

## Architecture decisions

1. **Receipts are minted by an observer on the `ready` transition, not by a controller.**
   `RequestReceiptObserver` covers every path to `ready` — final-stage approval, seeders,
   the backfill command, and any future path — through one choke point. Idempotent via
   `firstOrCreate` plus the unique index on `receipts.request_id`.

2. **Handover lives in `PickupHandoverService`, not in the controller.** It owns the
   transaction: `lockForUpdate` on the request, the guards, the pickup record, the status
   change, the status history, the outbox event and the student notification. Override
   reuses it with `is_override = true`.

3. **One receipt column, derived label.** `receipts.code` stores the 6-character core and
   is the lookup key; `CD-2026-4F7QK2` is rendered from the core plus `issued_at` in the
   receipt timezone. One fact, one column, and the part staff type is the part that is
   unique.

4. **Server-side PDF with dompdf.** The receipt must exist as an email attachment, which
   rules out browser printing. One Blade template, page size as a parameter.

5. **Lookup is department-scoped and leaks nothing.** Out-of-scope and unknown codes
   return the same 404, so the endpoint cannot enumerate other offices' receipts.

6. **The awaiting list stays read-only for ordinary staff.** Release happens only from a
   code lookup. This is the decision that keeps the receipt mandatory; a row-level release
   button would quietly make it optional.

7. **The student collect path is retired last (Phase 6), not first.** Removing it before a
   staff handover exists would leave no way to close a request. Every phase leaves the
   system in a working state.

8. **Time is pinned.** Storage stays UTC; the receipt renders in
   `config('receipts.timezone')` (`Africa/Douala`), and the label's year comes from the
   same timezone as the printed date.

9. **Tests follow the existing shape.** PHPUnit feature tests with `RefreshDatabase` on
   SQLite in memory, `Mail::fake`/`Queue::fake` for side effects; Vitest for views and
   composables.

## Dependency graph

```
T0  restore spec + intent
      │
T1  dompdf + config
      │
      ├── T2  receipts / pickup_records schema + models
      │        │
      │        ├── T6  issuer + observer ── T7  PDF + receipt endpoints ── T8  email
      │        │                                                        │
      │        │                                                        └── T9  student UI
      │        │
      │        └── T11 handover service ── T10 lookup ── T12 awaiting ── T13 override + re-point
      │                                                                        │
T3  request-type config + request snapshot ── T4 admin config API/guard/UI ── T5 seeders
      │                                                                        │
      └────────────────────────────────────────────────────────────────────────┤
                                                                               ├── T14 verify UI
                                                                               ├── T15 awaiting UI
                                                                               └── T16 admin actions
                                                                                      │
                                                                        T17 + T18 retire student collect
                                                                                      │
                                                                        T19 backfill ── T20 docs ── T21 release
```

## Phases and tasks

Detailed acceptance criteria and verification steps live in [tasks/todo.md](todo.md).

| Phase | Tasks | Outcome |
|---|---|---|
| 0. Baseline | T0–T1 | Spec and intent restored; dompdf installed; `config/receipts.php` in place |
| 1. Data foundation | T2–T5 | Schema, models, request-type configuration, snapshot on creation, seed data |
| 2. Receipt issuance | T6–T8 | A `ready` request mints exactly one receipt; PDF and email work |
| 3. Student surface | T9 | Student can see the office and download the receipt |
| 4. Pickup API | T10–T13 | Lookup, handover, awaiting list, override, re-point |
| 5. Staff and admin UI | T14–T16 | Counter workflow, override dialog, admin request actions |
| 6. Retire collect | T17–T18 | No student-reachable path to `collected` |
| 7. Backfill and docs | T19–T21 | Existing `ready` requests minted, docs updated, release checked |

Checkpoints sit after T5, T9, T13, T16, T18 and T21. Each one requires the full backend
and frontend suites to pass before the next phase starts.

## Environment notes

These cost time on the previous attempt; check them before starting T1.

- **Pint cannot run on this machine.** It requires PHP `^8.3`; the local CLI is 8.2.12
  (XAMPP). Format manually to the surrounding style, and run Pint in CI or on a 8.3 host.
- **`composer require` may fail on its post-install script.** `PackageManifest` checks
  `is_writable(bootstrap/cache)` and this OneDrive path reports false even though writes
  succeed. `composer require … --no-scripts` installs correctly; the package manifest still
  picks up the provider because the directory is in fact writable.
- **PowerShell eats the caret in `package:^3.1.2`.** Quote it, verify what landed in
  `composer.json`, and fix the constraint by editing the file plus
  `composer update --lock --no-scripts` if the caret is missing.
- **Mass updates skip observers.** `DocumentRequest::query()->whereKey($id)->update([...])`
  does not fire `RequestReceiptObserver`. Fixtures and the backfill must load the model and
  call `update()` on it.
- **Frontend tests need an unconfined process.** Vitest's esbuild helper spawns with piped
  stdio, which the sandboxed shell blocks with `EPERM`. Run `npm run test` outside the
  sandbox, or the suite reports a startup error rather than a test failure.
- **Seeding check without touching local data.** Point `DB_CONNECTION=sqlite` and
  `DB_DATABASE=database/seed_check.sqlite` at a throwaway file and run
  `migrate:fresh --seed`; delete the file afterwards. The `.env` default is MySQL
  (`campusdesk`), which holds the developer's local data.

## Manual verification script

Run once at Checkpoint E, and again at T21 against staging:

1. `php artisan migrate:fresh --seed`
2. Sign in as a seeded student with a `ready` request; confirm the Collection card shows
   office, instructions and receipt number; download A5 and A4 PDFs and check the payment
   table, the stamp box, and that no request id is printed.
3. Sign in as staff of that pickup department; type the code in lowercase, without the
   prefix → identity resolves.
4. Press Hand over Document → success; the request shows `collected`; the student's
   notification reads as a handover.
5. Re-enter the same code → "already handed over".
6. Sign in as staff of a different department; enter the same code → 404 "No receipt found
   for your office."
7. As the pickup department admin, open the awaiting list, release a row without a receipt
   with a reason → `pickup_records.is_override` is true.
8. Re-point a `ready` request's office as Super Admin → student notified, receipt PDF shows
   the new office, old office no longer sees it in its list.
9. As the student, confirm there is no "Mark as collected" button anywhere.

## Risks and mitigations

| Risk | Impact | Mitigation |
|---|---|---|
| Observer mints during seeders and the backfill, producing duplicates | High | `firstOrCreate` on `request_id` + unique index; `ReceiptIssuanceTest` asserts exactly one receipt per ready request |
| Two staff hand over the same document concurrently | High | `lockForUpdate` on the request inside the service; unique index on `pickup_records.request_id`; a test that fires the second call after the first commits |
| dompdf renders accented names/matricules badly or overflows A5 | Medium | DejaVu Sans, fixed table widths, one fixture with accents and a long programme name; visual check at T7 |
| Retiring `collect` breaks existing tests | Medium | Expected. Rewrite the tests that exercise collection in the same task that removes the endpoint, including the two outbox/event tests that use it as a convenient status change |
| A request type left without a pickup office blocks submissions silently | Medium | Submission guard returns a clear 422; the type is hidden from the public list; seeder sets one for every type |
| Seeded `collected` requests have no pickup record | Low | Seeder creates a record with a pickup-office staff actor; legacy prod rows documented in spec §13 |
| PDF generation slows the queue worker or fails on memory | Low | Attach inside the mailable with a try/catch; a PDF failure must not block the email |
| Department deleted while configured as a pickup office | Medium | 409 from the admin controller, matching the existing reference guards |
| Timezone drift makes the printed year disagree with the printed date | Low | Both read from `config('receipts.timezone')`; test with a receipt issued just after local midnight |

## Parallelization

- **Sequential:** T1 → T2/T3 → T4 → T5 (migrations and shared schema), and T6 → T7 → T8
  (issuance chain), and T17 before T18.
- **Can run in parallel:** T10–T13 against T14–T16 once the API contract is fixed; T19 and
  T20 once T14 lands.
- **Coordination point:** the receipt JSON shape (`RequestResource.receipt`) is consumed by
  T9 and T14 — settle it in T7 before either UI task starts.

## Out of scope for this plan

Everything in spec §16: QR scanning, expiry, abandonment state, matricule search, refunds,
photos, office directory, SMS, public verification, code regeneration, quantities,
appointments, thermal printing, logo asset, dashboard metrics.
