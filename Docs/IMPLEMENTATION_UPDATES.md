# CampusDesk — Recent Implementation Updates

**Last reviewed:** 4 December 2026

This document records completed implementation corrections. It is a log, not a current specification: each section keeps the date it was written, and later dated sections record changes since. Source code and executable configuration remain authoritative where an older entry has been superseded. The original entries below describe the data-seeding, request-fixture, staff-test-user, and frontend authentication work of 7 October 2026 and the AWS staging and attachment work of 2 October 2026; the 4 December 2026 corrections at the end list what has changed since.

## Complete Development Dataset

`php artisan migrate:fresh --seed` now creates a deterministic development dataset in dependency order:

1. Faculties, departments, programmes, and Records Office routing departments.
2. Eighty staff users and eligible students in academic departments.
3. Department-staff memberships, with exactly one primary staff member per department; primary staff are elevated to `dept_admin`.
4. Four request types with resolved Records Office final-stage IDs.
5. Twenty-four seeded requests across `pending`, `in_review`, `forwarded`, `ready`, `rejected`, and `collected` states.
6. Three private-storage attachment fixtures and four in-app demonstration notifications.

Seeded request progression is valid rather than arbitrary: every handled stage uses a staff `users.id` assigned to that stage's department, stage transitions create stage history through `RequestStageObserver`, and parent request transitions create matching parent history records. Seeders intentionally do not invoke the notification service, queue jobs, or email delivery.

The seeder support directory is `database/seeders/Support/`. Its uppercase casing matches the `Database\\Seeders\\Support` namespace and is safe on case-sensitive filesystems. `university_programs_structure.md` is the one canonical parser input; the exact unused copy formerly named `university_programs_structure (1).md` was removed during the 7 October documentation reconciliation.

## Shared Request Creation

`RequestCreationService` is the canonical creation path for a request's initial graph. It validates that the requester has a student profile, creates the request, resolves the request-type sequence, creates pending stages, and records the submitted history entry atomically.

`RequestController::store()` and `RequestSeeder` both use this service. `SeedRequestProgressionService` then advances seeded examples without changing production notification behavior. `RequestFactory` is available for direct base-model test fixtures; it does not fabricate workflow stages.

## Mass-Assignment Policy

`Model::preventSilentlyDiscardingAttributes()` is enabled in `AppServiceProvider`. Unsupported mass-assigned attributes now fail immediately instead of disappearing silently.

All current models use explicit `$fillable` allow-lists, with one exception: the append-only `AdministrativeAction` audit model uses `$guarded = []` and throws on update or delete in `booted()`. The protected Super Admin CRUD endpoints validate and pass only named fields for `Faculty`, `Department`, `Programme`, and `RequestType`; identity, roles, ownership, workflow state, files, and notifications likewise retain explicit allow-lists.

## Staff Test Users

Public registration continues to create students only. The complete local-only workflow for plain staff, department admins, super admins, multi-department assignment, verification, and deletion is documented in [TINKER_STAFF_USERS.md](TINKER_STAFF_USERS.md).

## Notification Request Loop Fix

The global notification bell previously mounted for guests, requested the protected `/notifications` endpoint, received 401, and triggered a hard `/login` navigation through the Axios interceptor. That remounted the page and could repeat indefinitely.

The fix has three safeguards:

1. `App.vue` only renders `NotificationBell` when `isAuthenticated` is true.
2. `NotificationBell` and `fetchNotifications()` do not issue notification requests without authentication/token state.
3. The Axios 401 handler clears an existing stale session and redirects only when a token was present and the browser is not already on `/login`.

Guests can now visit `/login` and `/register` without any notification request. Authenticated users retain notification loading and stale-token logout behavior.

## Verification

The following automated coverage was added:

- `RequestTypeSeederTest`: validates all request-type names, descriptions, cast sequences, final department IDs, and idempotent reruns.
- `DatabaseSeederIntegrationTest`: validates the complete seed graph, department records coverage, staff assignments, student eligibility, request lifecycle distribution, histories, attachments, and notifications.
- `NotificationBell.spec.ts`: verifies guests make no notification request and authenticated users do.

Run the full checks with:

```bash
cd campusdesk
php artisan test

cd ../Frontend
npm test
npm run build
```

## AWS Staging and Attachment Reliability Update — 2 October 2026

The delivery path now includes GitHub Actions quality gates, immutable ECR publication, and a manual-triggered, protected-environment deployment through a restricted Systems Manager document. The EC2 host script deploys exact digests, serializes releases, runs migrations once, checks service health, and supports an idempotent no-op when the requested release is already active.

The staging attachment defect was traced to the named volume being `root:root` mode `0755`, which made the private upload directory unwritable by the Apache `www-data` process. The permanent implementation now:

- runs a network-isolated `attachments-init` service as root to create and verify a `www-data:www-data` mode `0750` directory before backend and worker startup;
- treats false/empty upload results as errors instead of persisting corrupt attachment rows;
- removes files already written if a later upload or transaction step fails;
- serves through the explicit local disk; and
- authorizes only the owning student, Super Admin, assigned handler, or staff in a department on the request route.

`AttachmentStorageTest` covers the successful upload path, allowed and denied download roles, missing physical files, write-failure rollback, and partial multi-file cleanup. Staging functional testing confirmed a real generated attachment path and HTTP 200 PDF retrieval, along with the complete request lifecycle through collection.

## 4 December 2026 — Current-state corrections

These notes supersede the earlier sections where they conflict.

### Framework and build

The backend runs Laravel 13.44.1 (`composer.json` requires `^13.44`; `composer.lock` pins `v13.44.1`) on PHP `^8.2`, with Composer platform PHP `8.3.0` and the `php:8.3-apache` container image. The frontend build image is `node:26-alpine` and the runtime is `nginx:alpine`. The schema now has 41 migrations.

### Payments, request tiers, and the creation path

`RequestCreationService` now requires the request type to have a collection office, resolves a `RequestTypeTier` (or accepts `request_type_tier_id`), snapshots the tier's name, fee, currency, turnaround, and priority onto the request, and creates the request in `awaiting_payment` rather than `pending`. Unpaid requests are hidden from claimable staff queues and cannot be claimed; verified payment moves the request to `pending`. `ReopenTierUpgradeTest` covers the extra payment required to reopen at a higher tier.

`config/payments.php` selects `fake`, `fapshi`, or `notchpay` through `PAYMENT_PROVIDER`; `FAKE_PAYMENT_AUTO_SUCCEED`, `FAPSHI_*`, and `NOTCH_*` hold the gateway settings. `payments:reconcile-pending` runs every five minutes from `routes/console.php`. The seeders still create four request types, now with their tiers and collection offices; `SeedRequestProgressionService` marks seeded requests paid before advancing them.

### Pickup receipts and handover

Final approval mints exactly one receipt through `RequestReceiptObserver` and `ReceiptIssuer`. Students no longer have a collect endpoint — `CollectionAndNotificationTest` pins the 404 — and collection is a staff handover at the collection office (`PickupController::handover`). A reasoned override is available to the collection-office Department Admin or a Super Admin, and repointing between offices is Super Admin-only. The printed receipt number is `{prefix}-{issue year}-{code}` (default `CD-2026-XXXXXX`), the document is available as JSON and as A5/A4/A6 PDF, and the ready email carries the PDF. `receipts:backfill` issues missing receipts for requests that are already ready. Collections are now recorded in `pickup_records`, not as a student action.

### Theme work

The dark-theme token system, `ThemeToggle`, and the `useTheme` composable are merged into `development`; `ThemeToggle.spec.ts` and `useTheme.spec.ts` cover the menu, persistence, and system-mode behaviour. See [THEME_REFINEMENT.md](THEME_REFINEMENT.md).

### Verification

On 4 December 2026, `php artisan test` passed 233 tests (1171 assertions) across 53 test files, and `npm test` passed 28 files (230 tests). `npm run lint` and `npm run typecheck` also passed (0 errors). `./vendor/bin/pint --dirty` remains unverified because Pint requires PHP `^8.3` and the local CLI is 8.2.12.
