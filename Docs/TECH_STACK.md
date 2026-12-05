# CampusDesk technology stack

**Last reviewed:** 4 December 2026

## Frontend

| Technology | Version | Use |
| --- | --- | --- |
| Vue 3 | 3.5 | Single-page application and component system |
| TypeScript | 5.9 | Strictly typed frontend code |
| Vite | 6.4 | Development server and production build |
| Vue Router | 4.6 | Client-side role-aware routes |
| Axios | 1.21 | Laravel API client and Bearer-token interceptors |
| Laravel Echo + Pusher JS | 2.6 / 8.6 | WebSocket client for Reverb push notifications and live UI invalidation |
| Tailwind CSS | 3.4 | Utility styling and semantic theme tokens |
| Zod | 4.6 | Installed for schema validation; not imported by production code |
| Vitest + Vue Test Utils | 2.1 / 2.6 | Frontend component and unit tests |
| daisyUI | 5.8 | Installed but intentionally not enabled in Tailwind — its theme variables reduced contrast |

The only frontend application is the Vue/Vite project in `Frontend/`. Its
runtime code is under `Frontend/src/`; there is no Next.js, React/shadcn, or
mock-data application in the repository.

## Backend

| Technology | Version | Use |
| --- | --- | --- |
| Laravel | 13.44.1 | REST API, business logic, queues, and email |
| PHP | `^8.2` (`platform.php` 8.3.0); PHP 8.3 Apache container | Application runtime and packaging |
| Laravel Reverb | 1.14 | WebSocket server for real-time invalidation broadcasting |
| MySQL | 8.4 | Relational application database |
| Eloquent | Laravel 13 | ORM, relationships, observers, and factories |
| Laravel Sanctum | 4.x | Bearer-token authentication and private broadcast-channel authorization |
| barryvdh/laravel-dompdf | 3.1.2 | A5/A4/A6 pickup-receipt PDF rendering |
| PHPUnit | 11.5 | Backend feature and unit tests |
| Laravel Storage | — | Private attachment storage and authenticated streaming |
| Database queue driver | — | Asynchronous notification email dispatch and isolated `realtime` delivery queue |
| Laravel Console Scheduler | — | One-minute outbox reconciliation (`realtime:reconcile`) and five-minute payment reconciliation (`payments:reconcile-pending`) |

## Application conventions

- The frontend stores the current user and Bearer token in `localStorage`.
- API traffic is configured by `VITE_API_URL` and defaults to the relative `/api`
  prefix; the Vite dev server proxies `/api` to `http://127.0.0.1:8000`, and the
  Nginx container proxies it to the backend service.
- The backend permits the frontend origin through `FRONTEND_URL`, which defaults
  to `http://localhost:5173`.
- Reverb connection credentials use `REVERB_APP_KEY`, `REVERB_HOST`, and `REVERB_PORT` on the backend, paired with `VITE_REVERB_*` on the frontend.
- There is no Pinia or Vuex store. `useAuth.ts` owns the shared auth state, `useTheme.ts` owns the light/dark preference, `usePickup.ts` owns counter work, and `useRealtime.ts` / `realtimeManager` coordinates client WebSocket invalidations.
- Payments default to the `fake` gateway locally; `PAYMENT_PROVIDER=fapshi|notchpay` selects a live Mobile Money gateway. All amounts are XAF.
- There is no browser E2E framework installed; coverage is Vitest/jsdom plus PHPUnit.

## Local tooling

Development supports both the Windows bare-development workflow and a verified Docker Desktop workflow. Docker Compose runs MySQL 8.4, Laravel on PHP 8.3 with Apache, a dedicated Laravel default queue worker, a dedicated `realtime` queue worker, a Laravel Reverb WebSocket server, a console scheduler, and the compiled Vue application on Nginx. The frontend build stage uses a digest-pinned Node 26 Alpine image; the runtime stage uses a digest-pinned `nginx:alpine`. See the consolidated [CI/CD implementation and operations guide](CI_CD_SESSION_2_HANDOFF.md).

Composer scripts support backend setup, development, real-time development, and tests. npm scripts in `Frontend/package.json` run Vite, ESLint, Vitest, TypeScript checking, and the production build. Browser E2E coverage is not installed.

GitHub Actions runs the backend/frontend quality gates, validates Compose, builds images, publishes immutable commit-SHA images to Amazon ECR through OIDC, and runs a scheduled and pull-request vulnerability scan. A separate manual-triggered workflow uses a protected `staging` environment, an environment-scoped OIDC role, and a restricted Systems Manager document to deploy exact digests to EC2. The current staging runtime is one Ubuntu 24.04 AMD64 host running Docker Compose. Encrypted, versioned S3 recovery, KMS, SNS, CloudWatch heartbeat monitoring, twice-daily systemd capture, and isolated restore testing are implemented; public DNS/HTTPS and automatic failover are not.

## Delivery and recovery

| Technology | Use |
| --- | --- |
| GitHub Actions | Ubuntu 24.04 quality gates, Compose validation, image builds/publication, vulnerability scanning, and manual staging deployment |
| GitHub OIDC | Short-lived AWS credentials without stored access keys |
| Amazon ECR | Immutable commit-SHA backend/frontend images resolved to digests for deployment |
| AWS Systems Manager | Restricted, approval-gated invocation of the root-owned EC2 deployment script |
| AWS CloudFormation | Recovery bucket, KMS key, alert topic, scoped instance-role policy, and heartbeat alarm |
| Amazon S3 + AWS KMS | Private versioned recovery sets encrypted with the dedicated customer-managed key |
| Amazon SNS + CloudWatch | Encrypted alerts and missing-backup-heartbeat detection |
| systemd timers | Recovery capture at 00:00/12:00 UTC and freshness monitoring every 15 minutes |
