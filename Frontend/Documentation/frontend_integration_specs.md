# CampusDesk frontend integration reference

**Last reviewed:** 4 December 2026

## Current implementation

`Frontend/` is a single Vue 3 + Vite SPA. The application entry point is
`src/main.ts`; production UI, routing, view state, types and API integrations
live under `src/`. There is no Next.js application, React component library, or
in-memory mock-data layer.

The SPA calls the Laravel API in `../campusdesk/routes/api.php` through Axios.
`VITE_API_URL` defaults to `/api`: the Vite dev server proxies `/api` to
`http://127.0.0.1:8000` (`vite.config.js`) and the nginx container proxies it to
the backend service. Start from `Frontend/.env.example` for local development.

## Transport and authentication

- `src/services/api.ts` creates the shared Axios client (`baseURL` from
  `VITE_API_URL`, falling back to `/api`; 30-second timeout; JSON `Accept`
  header).
- A request interceptor sends the Sanctum Bearer token stored as `token` in
  `localStorage`.
- `src/composables/useAuth.ts` persists the authenticated user as `user` in
  `localStorage` and restores it when `useAuth()` is first called; `App.vue`
  refreshes it from `GET /user` when a token exists.
- A `401` response clears `token` and `user` and redirects to `/login` unless
  the current page is already `/login`.
- `src/services/auth.ts` implements `POST /login`, `POST /register` and
  `POST /logout`; logout clears local state even if revocation fails.
- Guards in `src/router/index.ts` require authentication and enforce the student
  role or the staff `admin_level` (`plain`, `dept_admin`, `super_admin`) on
  parent routes, so nested and direct URLs inherit them.

The backend allows the local frontend origin through `FRONTEND_URL` (default
`http://localhost:5173`) in `config/cors.php`. Sanctum's stateful-domain setting
remains available, but this SPA uses Bearer tokens rather than cookie
authentication.

## Realtime

- `src/services/echo.ts` creates a Laravel Echo/Reverb client. It uses
  `window.__APP_CONFIG__.reverbAppKey` at runtime when present, otherwise the
  `VITE_REVERB_*` build variables, and authorises private channels through
  `POST /broadcasting/auth` on the shared Axios instance.
- `src/services/realtime.ts` (`RealtimeManager`) subscribes every user to
  `users.{id}` and staff users to `departments.{id}` for each assigned
  department. It listens for `.request.event`, deduplicates event IDs and
  per-request aggregate-sequence high-watermarks, coalesces bursts (50 ms) and
  exposes invalidate, coalesced-invalidate and reconnect hooks.
- `src/composables/useRealtime.ts` binds those hooks to component scopes; pages
  reload their own collections after an invalidation or reconnect.
- Realtime is enabled unless `VITE_REALTIME_ENABLED=false`.

## Application modules

| Area | Frontend module | API area |
|---|---|---|
| Authentication | `services/auth.ts`, `composables/useAuth.ts` | `/api/register`, `/api/login`, `/api/logout`, `/api/user` |
| Student requests | `services/requests.ts`, `composables/useStudentRequests.ts`, `views/student/` | `/api/requests`, `/api/requests/{id}`, `/api/requests/{id}/reopen` |
| Payments and tiers | `services/requests.ts`, `components/student/StudentPaymentPanel.vue` | `/api/requests/{id}/payments`, `/api/requests/{id}/payments/{payment}/verify`, `/api/requests/{id}/tier` |
| Staff stages | `services/stages.ts`, `views/staff/`, `components/staff/` | `/api/stages`, `/api/stages/my-cases`, request-stage claim/resolve |
| Department administration | `services/deptAdmin.ts`, `views/dept-admin/` | `/api/dept-admin/requests`, `/api/dept-admin/stages/{id}/reassign` |
| Collection desk | `services/pickup.ts`, `composables/usePickup.ts`, `components/pickup/`, `views/PickupPage.vue` | `/api/pickup/receipts/{code}`, `/api/pickup/handovers`, `/api/pickup/awaiting` |
| Receipts | `services/requests.ts` (`fetchReceiptPdf`), `components/student/StudentReceiptCard.vue` | `/api/requests/{id}/receipt.pdf` |
| Super administration | `services/admin.ts`, `composables/admin/`, `views/admin/` | `/api/admin` |
| Reference data | `services/reference.ts` | public `/api/faculties`, `/api/departments`, `/api/programmes`, `/api/request-types` |
| Notifications | `services/notifications.ts`, `NotificationBell.vue` | `/api/notifications`, `/api/notifications/{id}/read` |
| Theme | `composables/useTheme.ts`, `components/ThemeToggle.vue` | browser `localStorage` (`campusdesk_theme`) |

`DocumentViewer.vue` retrieves attachments as authenticated blobs from
`/api/attachments/{attachment}`; it does not use public storage URLs.

## Routing

`src/router/index.ts` uses `createWebHistory` with saved-position scroll
restoration and a `/` redirect to the signed-in user's home.

- Public: `/login`, `/register`.
- Student: `/student`, `/student/requests`, `/student/requests/new`,
  `/student/requests/:id`.
- Ordinary staff: `/staff`, `/staff/queue`, `/staff/cases`, `/staff/pickup`.
- Department admin: `/dept-admin`, `/dept-admin/requests`,
  `/dept-admin/pickup`.
- Super admin: `/admin`, `/admin/requests`, `/admin/users`, `/admin/faculties`,
  `/admin/departments`, `/admin/programmes`, `/admin/request-types`,
  `/admin/history`.

Role views (`StudentView`, `StaffView`, `DeptAdminView`, `SuperAdminView`) are
nested `RouterView` hosts keyed by the signed-in user (the staff hosts also key
on the route); their child pages are lazy-loaded. Parent-route guards therefore
protect every direct child URL. `/staff/pickup` and `/dept-admin/pickup` share
`views/PickupPage.vue`. Unknown paths redirect to the signed-in user's home.

## Types and shared contracts

`src/types/index.ts` is the shared contract for `User`, `StudentProfile`,
`StaffProfile`, `Request`, `RequestStage`, `Payment`, `ReceiptSummary`,
`PickupSummary`, `PickupLookup`, `AwaitingPickupRow`, `Notification` and the
request/stage label helpers. Service modules return those shapes.

## Local commands

```bash
cd Frontend
npm install
# cp .env.example .env (VITE_API_URL=/api; add VITE_REVERB_* for realtime)
npm run dev
npm run test       # vitest run
npm run typecheck  # vue-tsc --noEmit
npm run lint       # eslint .
npm run build
```

For endpoint payloads, authorization rules and status transitions, use the
maintained [API reference](../../Docs/API.md) and
[user-flow documentation](../../Docs/USER_FLOWS.md). The design-system and
verification records are [UI_UX.md](../../Docs/UI_UX.md) and
[THEME_REFINEMENT.md](../../Docs/THEME_REFINEMENT.md).
