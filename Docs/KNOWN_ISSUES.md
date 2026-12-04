# CampusDesk — Known Issues, Root Causes & Preventive Guidance

**Last reviewed:** 4 December 2026

This document is a knowledge base of every significant bug encountered during development, its root cause, and its resolution. Future agents should read this before touching related code to avoid repeating the same mistakes.

**Current status (4 December 2026):** every entry in this file is a resolved historical bug; no open functional application defect is tracked here. Current security weaknesses are listed in [SECURITY.md](SECURITY.md), and open work is in [ROADMAP.md](ROADMAP.md). Recent closures carry their commit or PR and date.

---

## ✅ RECENTLY RESOLVED BUGS

---

### ✅ RESOLVED — Tailwind Purged Dynamically Generated Badge and Callout Classes

**Symptom:** Ready, Collected and Rejected request badges rendered grey in both themes even though `StatusBadge` mapped them to success/danger. Forwarded stayed purple. “What happens next?” lost its tinted callout background and border.

**Root cause:** `AppBadge` built class names by interpolation (``badge-${tone}``) and `AppCallout` did the same (``callout-${tone}``). Tailwind’s content scanner only sees literal strings, so `.badge-success`, `.badge-danger`, `.badge-warning`, `.badge-info`, `.badge-orange` and all `.callout-*` rules were purged from the generated component layer. `badge-purple` and `badge-neutral` survived only because a test file happened to contain those literal strings.

**Fix:** Both components now map their prop to a static object of full class names (`TONE_CLASS`) and `BadgeTones.spec.ts` asserts every badge/callout tone and the request-status mapping.

**Prevention:** Never compose Tailwind class names with template literals. If a class is selected at runtime, include every full class name literally in source or a tested constant map. See [THEME_REFINEMENT.md](THEME_REFINEMENT.md) and ADR-14.

**Status:** ✅ RESOLVED — all tone classes are present in the compiled CSS and verified in the browser. Fixed in `610f6fc` (18 November 2026, PR #27), with `BadgeTones.spec.ts` covering every tone and mapping.

---

### ✅ RESOLVED — `UserFactory` Ignored `staff()` and `student()` State Arguments

**Symptom:** `User::factory()->staff('super_admin')->create()` persisted `admin_level = null`, and `User::factory()->student($faculty, $department, $level)` silently ignored its scope. Tests that depended on those states therefore exercised plain staff or default student profiles.

**Root cause:** The state methods stored their arguments on private factory properties. Laravel's factory builder returns a new instance from every `state()` call and binds the `configure()` `afterCreating` closure to yet another instance, so the values were written to one clone and read from another.

**Fix:** The per-call spec is now carried in a `WeakMap` keyed by the model instance: state methods write it in `afterMaking()`, and the single `afterCreating()` hook consumes and unsets it before creating the profile. This preserves caller-registered `afterCreating` callbacks and works for bulk creates.

**Prevention:** Do not store per-model factory state on the factory object; a builder chain and its `configure()` hook are not guaranteed to share one instance. `UserFactoryTest` covers staff levels, attributes, bulk creates, student scope, defaults, hook preservation, and spec isolation.

**Status:** ✅ RESOLVED — commits `d26e594` (fix) and `0e598a5` (test) merged as PR #102 on 2 December 2026.

---

### ✅ RESOLVED — Blue Focus Frame Around Main Content

**Symptom:** A blue/cyan line appeared along the header boundary and the left edge of the content area on initial page load, then disappeared after clicking. It looked like a stray theme border or glow.

**Root cause:** `App.vue` focuses `#main-content` after every route change for keyboard/screen-reader navigation. The global `:focus-visible` rule drew a 2px accent outline around the entire main landmark.

**Fix:** `#main-content:focus` and `#main-content:focus-visible` now suppress the outline. Interactive controls keep the global focus ring.

**Prevention:** Programmatic focus targets that are layout landmarks should not receive the interactive focus-ring style. Do not remove the global `:focus-visible` rule; scope the exception to the landmark.

**Status:** ✅ RESOLVED — computed outline is `none` while the main region is focused; shell borders align without a glow. Fixed in `610f6fc` (18 November 2026, PR #27).

---

### ✅ RESOLVED — Staging Attachment Writes Silently Persisted `file_path = 0`

**Symptom:** Both student and staff attachment retrieval returned HTTP 404. Request resources exposed a malformed `/storage/0` value even though the database contained an attachment row.

**Root cause:** The staging named volume mounted at `/var/www/html/storage/app/private/attachments` was created as `root:root` mode `0755`. HTTP requests ran as `www-data`, which could not write there. Laravel's non-throwing upload operation returned `false`, and the value was persisted as `0` instead of aborting the request.

**Immediate recovery:** The live volume directory was changed to `www-data:www-data` mode `0750`; a subsequent upload received a real generated path and the protected attachment endpoint returned the PDF with HTTP 200.

**Permanent fix:**

- `compose.staging.yaml` now has a network-isolated, one-shot `attachments-init` service that creates the directory, applies and verifies ownership/mode, and must complete before backend and worker startup.
- `RequestController` writes explicitly to the local disk, rejects false or empty results, tracks stored paths, rolls back database records, and deletes files already written if any later step fails.
- `AttachmentController` uses the explicit local disk and permits only the owning student, a Super Admin, an assigned handler, or staff in a department on the request route.
- `AttachmentStorageTest` locks in successful storage/access, denied unrelated access, missing-file 404, failed-write rollback, and partial-upload cleanup.

**Status:** ✅ RESOLVED and functionally verified in staging on 2 October 2026. The fail-fast storage/cleanup path and regression coverage landed in `72c359f` (2 October 2026).

---

### ✅ RESOLVED — Logout Endpoint Revokes the Current Sanctum Token

**Symptom:** `POST /api/logout` crashes with a session-related error because `AuthenticatedSessionController::destroy()` calls `$request->session()->invalidate()` and `$request->session()->regenerateToken()`. The session driver is not active on API routes.

**Root cause:** The default Breeze-generated `destroy()` method is designed for cookie/session-based auth. This project uses stateless Bearer token auth. The session methods have no valid session to operate on.

**Impact:** Logout does not revoke the Sanctum token. The user's token remains valid even after "logout". The frontend clears `localStorage` on its side (via `clearAuth()`), but the token itself is not invalidated on the server.

**Fix needed:**
```php
public function destroy(Request $request): Response
{
    $request->user()->currentAccessToken()->delete();
    return response()->noContent();
}
```

**Status:** ✅ RESOLVED — the logout route uses `auth:sanctum`; the controller deletes the current token. Feature coverage verifies revocation and subsequent API denial. The Issue #7 shell now calls the existing logout service before clearing local auth; a frontend regression test verifies that call and the pending guard. Token revocation was fixed in `13511cd` (15 September 2026).

---

### ✅ RESOLVED — `forRequest()` Route-Model Binding

**Symptom:** `GET /api/requests/{request}/stages` always returns an empty `data` array, regardless of which request ID is in the URL.

**Root cause:** The route defines `{request}` as the parameter name, but the controller method signature is `forRequest(DocumentRequest $docRequest)`. Laravel's implicit route-model binding resolves by matching the `{parameter}` name to the `$variable` name in the controller. Since `{request}` ≠ `$docRequest`, the model is never resolved and the method receives an empty/default model.

**Evidence:** Explicitly documented in `SequentialRoutingPreservationTest::test_for_request_endpoint_returns_200_for_staff()` as a pre-existing known bug.

**Fix needed:** Change the route parameter to match:
```php
Route::get('/requests/{docRequest}/stages', [RequestStageController::class, 'forRequest']);
```

**Status:** ✅ RESOLVED — the route uses `{docRequest}` and the endpoint returns the ordered stage timeline. The routed staff pages may also use the authenticated request-show endpoint. Route binding was corrected in `f2a1c90` (15 September 2026).

---

### ✅ RESOLVED — Department-Admin Gate Name Consistency

**Symptom:** The `dept_admin` middleware always returns 403, even for users with `admin_level = 'dept_admin'`.

**Root cause:** `AppServiceProvider` defines the gate as `'is_dept-admin'` (underscore at start, hyphen separator). `EnsureIsDeptAdmin::handle()` checks `Gate::allows('is-dept-admin')` (all hyphens). The strings do not match, so the gate check always fails.

```php
// AppServiceProvider (BUG):
Gate::define('is_dept-admin', fn(User $user) => ...);

// EnsureIsDeptAdmin (expects all-hyphen):
if (! Gate::allows('is-dept-admin')) { ... }
```

**Fix needed:** In `AppServiceProvider`, change `'is_dept-admin'` to `'is-dept-admin'`.

**Status:** ✅ RESOLVED — both the provider and middleware use `is-dept-admin`; gate and middleware tests cover allowed and denied staff roles. Gate naming was corrected in `f2a1c90` (15 September 2026).

---

### ✅ RESOLVED — Frontend Student-Level Type Alignment

**Symptom:** The TypeScript type `RegisterCredentials.level` in `Frontend/src/types/index.ts` is typed as `'L100' | 'L200' | 'L300' | 'L400' | 'L500' | 'L600'`. The backend validation rule is `in:100,200,300,400,500,600` (no `L` prefix). If the frontend sends `'L400'`, the backend returns 422 validation error.

**Root cause:** The `level` enum on `student_profiles` was changed from `L100`-`L600` to `100`-`600` in migration `2026_07_21_111603`, but the frontend TypeScript types were not updated to match.

**Impact:** May cause registration failures. Needs verification of what `RegisterView.vue` actually sends.

**Fix needed:**
1. Update `RegisterCredentials.level` in `types/index.ts` to `'100' | '200' | '300' | '400' | '500' | '600'`
2. Update `StudentLevel` type to match
3. Verify and update any dropdown options in `RegisterView.vue`

**Status:** ✅ RESOLVED — frontend types, registration options, and dashboard values use `100` through `600`. Aligned in `f2a1c90` (15 September 2026).

---

### ✅ RESOLVED — Frontend Degree-Type Enum Alignment

**Symptom:** The TypeScript type `DegreeType` in `Frontend/src/types/index.ts` is `'BSc' | 'BEng' | 'MEng' | 'MSc' | 'PhD'`. The database enum is now `BACHELOR | CERTIFICATE | MASTER | PHD`.

**Root cause:** The `degree_type` enum was changed in migration `2026_07_27_000002` but the frontend type was not updated.

**Impact:** Any dropdown or display component that shows degree types will use incorrect values. The `Programme.degree_type` field in API responses will now return `BACHELOR`, etc.

**Fix needed:** Update `DegreeType` in `types/index.ts`:
```typescript
export type DegreeType = 'BACHELOR' | 'CERTIFICATE' | 'MASTER' | 'PHD'
```

**Status:** ✅ RESOLVED — frontend types and dashboard options/defaults use the canonical database values. Aligned in `f2a1c90` (15 September 2026).

---

## 🟡 RESOLVED BUGS (historical — read before touching related code)

---

### ✅ RESOLVED — Scoped `@apply` Token Classes Broke the Dev Stylesheet

**Symptom:** The staff unclaimed queue could not be opened. Vite showed “The `border-subtle` class does not exist” at `StaffCaseCard.vue` line 124. While that stylesheet was failing, the theme dropdown appeared transparent, the sidebar lost its background, badges lost their tone rules and shell borders looked inconsistent.

**Root cause:** Scoped SFC styles used `@apply border-subtle bg-surface-card text-muted`. Those are semantic classes generated from the Tailwind config. A dev server started before the token/config change kept the previous config cached, so `@apply` could not resolve the new classes and the CSS pipeline failed.

**Fix:** Scoped styles in `StaffCaseCard.vue` and `StaffCaseWorkspace.vue` now declare colours with explicit CSS variables (`border-color: var(--border-subtle)`, `background-color: var(--surface-card)`) and use `@apply` only for core layout utilities. The theme and notification popovers also set explicit opaque token backgrounds.

**Prevention:** Do not use custom token classes inside scoped `@apply`. Use `var(--token)` for colours. Restart the Vite dev server after changing `tailwind.config.js` to discard a stale PostCSS config.

**Status:** ✅ RESOLVED — both scoped styles return HTTP 200 in Vite dev; staff queue and cases render in dark and light. The scoped `@apply` fixes and the opaque popover backgrounds landed in `610f6fc` (18 November 2026, PR #27).

---

### ✅ RESOLVED — Multi-Claim Concurrency Bug

**Symptom:** A request with stage sequence `[dept A, dept B]` had its Stage 2 (dept B) claimed by a staff member BEFORE Stage 1 (dept A) was approved. Both stages ended up `in_review` simultaneously.

**Root cause (two-part):**
1. The staff queue (`index()`) filtered only by `status = pending` and `handled_by = null` — it never checked whether the previous stage in the sequence had been approved.
2. The `claim()` endpoint had a TOCTOU race condition: it checked predecessor approval as a separate query, then performed the claim as a second, unrelated query.

**Fix:**
1. `index()` — added SQL-level `whereExists` correlated subquery: a stage is included only if `sequence_order = 1` OR a sibling stage with `sequence_order - 1` on the same `request_id` has `status = 'approved'`.
2. `claim()` — wrapped the check-then-act in `DB::transaction()` with `->lockForUpdate()` on both the target stage and the predecessor row.

**Regression tests:** `SequentialRoutingBugConditionTest` and `SequentialRoutingPreservationTest` in `tests/Feature/` lock this fix in.

**Status:** ✅ RESOLVED. The queue filter and row locks landed in `baf9f4a` (3 September 2026), which also added the two sequential-routing regression test files.

---

### ✅ RESOLVED — Foreign Key Violation: `status_history.changed_by`

**Symptom:** Stage transitions were written twice, and parent transitions were recorded with an incorrect hard-coded status.

**Root cause:** Both the controller and `RequestStageObserver` wrote stage history. The former `staff_profiles.id` foreign key also did not represent student actors.

**Fix:** `changed_by` now references `users.id`. The observer is the single stage-history writer and uses `Auth::id()` when available; controllers write only parent-request events with `request_stage_id: null`.

**Current implementation:** Claim, resolve, and reopen all produce one stage-level event plus the appropriate parent-request event.

**Status:** ✅ RESOLVED. **⚠️ Reintroduction risk is high** — any new code path that writes to `status_history` must follow this pattern.

---

### ✅ RESOLVED — Recurring Pattern: Silent Data Loss via Missing `$fillable`

**Symptom:** Multiple instances where a field was correctly present in the request payload but silently discarded by `Model::create()`, resulting in `null` values.

**Occurrences:**
- `StudentProfile` — `faculty_id`, `department_id`, `programme_id`, `matricule`, `level`
- `RequestStage` — `sequence_order`
- `Attachment` — various fields
- `StatusHistory` — `request_stage_id`

**Root cause:** Laravel's mass-assignment protection (`$fillable`) silently ignores keys not listed.

**Prevention:** **Whenever a field is null after create/update despite being in the input, check `$fillable` first.** Always update `$fillable` immediately when adding a migration column.

**Current status:** Active model write fields, including `Notification`, have explicit fillable lists. Check these lists when adding fields.

**Status:** ✅ Resolved for all currently-used fields. Live risk for new fields.

---

### ✅ RESOLVED — Gate Name Inconsistency (Partial)

**Symptom:** `EnsureIsStudent` and `EnsureIsStaff` were calling `Gate::allows('is_student')` / `Gate::allows('is_staff')` with mismatched names.

**Current state:** All four route gates match their middleware checks. `is_student` and `is_staff` use underscores; `is-dept-admin` and `is-super-admin` use hyphens.

**Status:** ✅ Resolved.

---

### ✅ RESOLVED — Form Request `authorize()` Using `Gate::allows()` Without Explicit User (API Context)

**Symptom:** 403 on `StoreRequestRequest` for a correctly authenticated student.

**Root cause:** `Gate::allows('is-student')` in a Form Request's `authorize()` method tries to resolve the user through the default web guard/session — which doesn't exist in a stateless API context.

**Fix:** `StoreRequestRequest::authorize()` now uses `$this->user()->role === 'student'` directly.

**Note:** `UpdateStageStatusRequest::authorize()` uses `Gate::allows('is_staff')`. Since `is_staff` is defined and works correctly (it uses underscore naming consistently), this works.

**Status:** ✅ RESOLVED.

---

### ✅ RESOLVED — `EnsureFrontendRequestsAreStateful` Broke CORS

**Symptom:** Browser fetch to `/api/login` failed with "No 'Access-Control-Allow-Origin' header".

**Root cause:** Sanctum's SPA-cookie-mode middleware was present alongside Bearer token auth and issued a redirect before CORS headers could be attached.

**Fix:** Removed `EnsureFrontendRequestsAreStateful` from `bootstrap/app.php`. Added `HandleCors` explicitly prepended.

**Status:** ✅ RESOLVED.

---

### ✅ RESOLVED — Axios `Content-Type` Default Broke `FormData` File Uploads

**Symptom:** File uploads arrived as `{}` instead of binary data.

**Root cause:** Axios instance had a default `Content-Type: application/json` that overrode automatic multipart detection for `FormData`.

**Fix:** Removed `Content-Type` from Axios instance defaults. Axios now sets it per-request automatically.

**Status:** ✅ RESOLVED.

---

### ✅ RESOLVED — Native Browser `Request` Type Shadowing Custom TypeScript Interface

**Symptom:** TypeScript errors like `Property 'data' does not exist on type 'Request[]'`.

**Root cause:** `lib.dom.d.ts` defines a built-in `Request` (Fetch API) type that collides with the custom `Request` interface.

**Fix:** Always alias on import: `import type { Request as DocumentRequest } from '../types'`. Same alias pattern used on the PHP side (`use App\Models\Request as DocumentRequest`).

**Status:** ✅ RESOLVED — convention applied consistently.

---

### ✅ RESOLVED — Route Model Binding Parameter Name Mismatches

**Symptom:** `Argument #3 ($stage) must be of type App\Models\RequestStage, string given`.

**Root cause:** Route `{parameter}` names must exactly match controller method variable names for implicit model binding.

**Current routes:** `claim` and `resolve` use `{docRequest}` and `{stage}` matching `DocumentRequest $docRequest` and `RequestStage $stage`. These work correctly.

**Status:** Resolved for `claim`, `resolve`, and `forRequest`; route placeholders now match controller parameters.

---

### ✅ RESOLVED — Attachments Returning 403 (Public Storage Bug)

**Symptom:** Clicking to view an uploaded file returned 403.

**Root cause:** Files stored on Laravel's private local disk were treated as public URLs.

**Fix:** `AttachmentController::show()` authenticates and streams files. Frontend uses Axios blob fetch + `URL.createObjectURL()`.

**Status:** ✅ RESOLVED. The authenticated streaming fix landed in `9d63043` (1 September 2026).

---

### ✅ RESOLVED — Wrong Endpoint Used for Staff "View Request Details" (Empty Timeline)

**Symptom:** "View details" in the original staff dashboard showed an empty stage timeline. The current staff case workspace retains regression coverage for the corrected endpoint.

**Root cause:** Frontend was calling `fetchRequestStages(requestId)` which hits the staff queue endpoint — that endpoint deliberately filters to only actionable/unclaimed stages, so claimed/resolved stages disappeared.

**Fix:** Staff view now uses `GET /api/requests/{id}` (the `show()` endpoint) with relaxed ownership check (`isOwner || isStaff`).

**Status:** ✅ RESOLVED. The corrected endpoint wiring landed in `e56cc7f` (1 September 2026).

---

### ✅ RESOLVED — Hardcoded IDs in Seeders

**Symptom:** "duplicate entry" and "base table not found" errors when re-running seeders.

**Fix:** Seeders now use `updateOrCreate()` with stable unique fields, and `Faculty::where('code', ...)->value('id')` patterns instead of hardcoded IDs.

**Status:** ✅ RESOLVED — fully automated seeder suite with no hardcoded IDs.

---

## ⚪ PREVIOUSLY UNVERIFIED ITEMS — NOW RESOLVED

These items were marked UNVERIFIED in the original documentation. They have since been confirmed against actual source files:

1. ✅ **`departments.type` column** — CONFIRMED EXISTS. Migration `2026_07_27_000001_add_type_to_departments_table`. Enum: `academic|records|admin`. `Department.$fillable` includes `type`.

2. ✅ **Symbolic department sequence tokens** — CONFIRMED INTENTIONAL. `StageGenerationService.php` provides the canonical implementation, used by `RequestController::store()`.

3. ✅ **Current live `RequestStageController::index()` implementation** — CONFIRMED uses the SQL `whereExists` correlated subquery for the main staff queue path. The obsolete `$docRequest` branch that used the old PHP-level filter was removed in commit `8fdb14f` (9 October 2026); `index()` now contains only the SQL-filtered queue path.

4. ✅ **`StatusHistory.$fillable` includes `request_stage_id`** — CONFIRMED. Current `$fillable`: `['new_status', 'old_status', 'changed_by', 'request_id', 'request_stage_id', 'note']`.

5. ✅ **`RequestStageObserver::created()` logging behaviour** — CONFIRMED that `created()` is empty (no status history logged on stage creation). Only `updated()` logs transitions.

6. ✅ **`.env` gitignore status** — CONFIRMED. `campusdesk/.gitignore` lists `.env`. The `.env` file is not committed.

---

## Containerization issues resolved in CI/CD Session 1

The full investigation and verification record is in the consolidated [CI/CD implementation and operations guide](CI_CD_SESSION_2_HANDOFF.md).

- Composer could not install distribution archives in the initial backend image because neither PHP Zip nor `unzip` was available. The image now installs `unzip`.
- The base PHP image's 2 MB file limit contradicted Laravel's 5 MB attachment rule. A versioned PHP INI file now allows 6 MB per file and a 32 MB POST body, while Nginx limits the total request to 30 MB.
- Rebuilding `campusdesk-backend:local` did not replace the already-running worker. Backend and worker are now force-recreated together after backend image changes.
- The shared Apache image declared `STOPSIGNAL SIGWINCH`, which the Laravel worker did not treat as a shutdown request. The worker service now overrides the signal with `SIGTERM` and stops gracefully.
- Plain curl requests without `Accept: application/json` received an authentication redirect. API smoke tests now send the same JSON accept header as the Axios client and correctly receive 401 JSON responses.
- Uploaded attachments disappeared conceptually when considered part of a replaceable container. Both backend and worker now mount the ignored host directory `docker-data/attachments`, and persistence was verified across container replacement.
