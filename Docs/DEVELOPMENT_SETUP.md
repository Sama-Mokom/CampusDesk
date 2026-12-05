# CampusDesk — Development Setup Guide

**Last reviewed:** 4 December 2026

## Prerequisites

| Tool | Version | Notes |
|------|---------|-------|
| PHP | 8.2+; Docker image uses 8.3 | Required by Laravel 13 |
| Composer | 2.x | |
| Node.js | LTS; Docker build uses Node 26 | Compatible with Vite 6 |
| MySQL | Docker MySQL 8.4 or an existing local server | |
| Docker Desktop | Current Linux-container release | Required for the 7-service Compose workflow |
| XAMPP | Any recent version | Provides PHP, MySQL, Apache/phpMyAdmin on Windows |

**Confirmed environments:** Windows bare development with local PHP/MySQL, plus Docker Desktop using Linux containers for the reproducible Compose stack.

## Repository Structure

```
CampusDesk/
├── campusdesk/         ← Laravel backend (PHP)
│   ├── app/
│   ├── database/
│   │   ├── migrations/      ← 41 migration files
│   │   ├── seeders/         ← automated seeder suite
│   │   │   └── Support/     ← parsers, mappers, university data markdown
│   │   └── factories/
│   ├── routes/
│   │   ├── api.php          ← REST API endpoints
│   │   ├── auth.php         ← Authentication routes
│   │   └── channels.php     ← WebSocket channel authorizations
│   ├── config/
│   ├── bootstrap/
│   ├── resources/views/emails/
│   ├── tests/              ← PHPUnit suite (53 files, 233 tests)
│   │   ├── Feature/        ← HTTP and feature tests
│   │   └── Unit/           ← unit tests
│   └── .env
├── Frontend/            ← Vue 3 SPA (TypeScript)
│   ├── src/             ← ALL active Vue code lives here
│   │   ├── components/
│   │   ├── views/
│   │   ├── services/        ← API clients, Echo setup, realtime subscription
│   │   ├── composables/
│   │   ├── router/
│   │   └── types/
│   ├── package.json
│   ├── vite.config.js
│   └── .env
└── Docs/               ← This documentation
```

All frontend application code is in `Frontend/src/`; `Frontend/` contains one Vue/Vite project. Vitest tests live beside the code under `Frontend/src/**/__tests__/` (28 files, 230 tests); there is no `Frontend/tests/` directory.

## Verified Docker Compose Setup

The reproducible containerized local environment is the seven-service Docker Compose stack expanded in October 2026 to support real-time WebSocket push delivery. It runs:

- `frontend`: Vue production assets served via Nginx at `http://localhost:8080`;
- `backend`: Laravel on PHP 8.3 and Apache, reachable internally as `backend:80`;
- `worker`: Default Laravel database-queue worker processing background email jobs;
- `db`: MySQL 8.4 with a persistent named volume;
- `reverb`: Laravel Reverb WebSocket server daemon listening on port 8085 internally;
- `realtime-worker`: Dedicated queue worker processing the `realtime` queue for fast-path outbox publishing (`PublishRequestEvent`);
- `scheduler`: Background console scheduler running `realtime:reconcile` every minute and `payments:reconcile-pending` every five minutes, to guarantee at-least-once WebSocket delivery and reconcile stale payments.

Create the runtime file from `.env.docker.example`, replace its placeholder passwords, and add a generated `APP_KEY`. Then, on a new database:

```cmd
docker compose --env-file .env.docker build backend frontend
docker compose --env-file .env.docker up -d db backend
docker compose --env-file .env.docker exec backend php artisan migrate
docker compose --env-file .env.docker up -d
```

For routine use:

```cmd
docker compose --env-file .env.docker up -d
docker compose --env-file .env.docker ps
docker compose --env-file .env.docker logs -f
docker compose --env-file .env.docker down
```

Do not use `docker compose down -v` unless the MySQL data is intentionally being deleted. See the consolidated [CI/CD implementation and operations guide](CI_CD_SESSION_2_HANDOFF.md) for the architecture, full setup, rebuild procedure, verification record, and troubleshooting history.

The bare setup below remains available for fast application development without containers.

## Backend Setup

```bash
cd campusdesk

# Install PHP dependencies
composer install

# Environment setup
cp .env.example .env
php artisan key:generate
```

Edit `.env` — the database change is required; the mail and Reverb values must match the services you actually run:
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=campusdesk
DB_USERNAME=root
DB_PASSWORD=         # blank for default XAMPP MySQL

APP_URL=http://127.0.0.1:8000
FRONTEND_URL=http://localhost:5173
SANCTUM_STATEFUL_DOMAINS=localhost:5173

QUEUE_CONNECTION=database

MAIL_MAILER=smtp
MAIL_HOST=sandbox.smtp.mailtrap.io
MAIL_PORT=2525
MAIL_USERNAME=YOUR_MAILTRAP_USERNAME
MAIL_PASSWORD=YOUR_MAILTRAP_PASSWORD
MAIL_FROM_ADDRESS=noreply@campusdesk.com
MAIL_FROM_NAME="CampusDesk"

# Laravel Reverb (WebSockets)
BROADCAST_CONNECTION=reverb
REVERB_APP_ID=campusdesk
REVERB_APP_KEY=campusdesk-key
REVERB_APP_SECRET=campusdesk-secret
REVERB_HOST="127.0.0.1"
REVERB_PORT=8085
REVERB_SCHEME=http
```

Create the `campusdesk` database in phpMyAdmin (or via MySQL CLI), then:

```bash
# Run migrations + full automated seeder suite
php artisan migrate:fresh --seed
```

This seeds: all UB faculties, departments, programmes, 80 staff users, students (~10 per eligible academic department), department-staff assignments with one primary — and therefore `dept_admin` — per department, four request types with their fee tiers and collection offices, 24 lifecycle-varied requests across all six states, attachment fixtures, and in-app notification fixtures. Email is never sent by the seeders.

The tracked `.env.example` documents the feature settings below; their defaults are safe for local work:

- `PAYMENT_PROVIDER=fake` and `FAKE_PAYMENT_AUTO_SUCCEED=false`; the Fapshi (`FAPSHI_*`) and Notch Pay (`NOTCH_*`) values can stay blank unless you are testing a provider sandbox.
- `RECEIPT_UNIVERSITY_NAME`, `RECEIPT_PLATFORM_NAME`, and `RECEIPT_TIMEZONE` configure pickup receipts; `config/receipts.php` defines the defaults. `RECEIPT_CODE_PREFIX` (default `CD`) is also read by that config for the printed label, but it is not listed in `.env.example` and the counter lookup currently normalizes only the `CD-{year}-{code}` label form.
- `REALTIME_DELIVERY_ENABLED=true` and `REALTIME_REPLAY_HISTORICAL_BACKLOG=true` control realtime publishing and historical backlog replay.

### Starting Local Services

To start the full-featured stack (HTTP server, queues, Reverb WebSockets, scheduler, and Vite frontend) in a single unified terminal:

```bash
composer run dev-realtime
```

Or run individual components across dedicated terminals:

```bash
# Terminal 1: Laravel HTTP API server
php artisan serve
# → http://127.0.0.1:8000

# Terminal 2: Default queue worker (for email notifications)
php artisan queue:work

# Terminal 3: Dedicated realtime queue worker (for WebSocket outbox publishing)
php artisan queue:work database --queue=realtime

# Terminal 4: Laravel Reverb WebSocket server
php artisan reverb:start --debug
# → ws://127.0.0.1:8085

# Terminal 5: Console scheduler (realtime:reconcile every minute; payments:reconcile-pending every five minutes)
php artisan schedule:work
```

## Creating Manual Staff Test Users (Tinker)

Public HTTP registration intentionally creates students only. For local manual testing, use the comprehensive [Staff Tinker guide](TINKER_STAFF_USERS.md). It covers plain staff, department admins, super admins, any department assignment, multi-department membership, verification, and cleanup.

## Frontend Setup

```bash
cd Frontend

npm install

# Create .env from the tracked template
cp .env.example .env

npm run dev
# → http://localhost:5173
```

Use `VITE_API_URL=/api` (the value in `.env.example`). It is the same relative prefix the nginx container proxies to the backend, so development and Docker differ only in origin — never in the request path. Only set an absolute URL when the frontend and backend are served from different origins. The same template also defines `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, and `VITE_REVERB_SCHEME` for the Echo client; keep them aligned with the backend's `REVERB_*` values.

`.env` is local-only and ignored by Git, so it is **not** created by `git pull`. If logins or any other endpoint suddenly return `404` from the Vite port, the usual cause is a missing `Frontend/.env`: a relative request like `/login` then resolves against the frontend origin instead of the backend. Copy the template and restart `npm run dev`; Vite reads `VITE_*` variables at server start. If UI changes do not appear after editing `tailwind.config.js`, the PostCSS config, or the design tokens in `src/style.css`, restart `npm run dev` — Vite keeps the previous config and module graph cached. A stale local dev server, not staging, caused the 18 November 2026 "missing changes" report.

## Running Tests & Quality Gates

```bash
# Backend (PHPUnit — 233 tests, 1171 assertions, 53 test files)
cd campusdesk
php artisan test
# or
composer run test

# Frontend (Vitest — 28 files, 230 tests)
cd Frontend
npm test

# Frontend Linting & Typecheck
npm run lint
npm run typecheck

# Frontend Production Build
npm run build
```

## Common Development Commands

| Command | Purpose |
|---------|---------|
| `composer run dev-realtime` | Start Laravel, a default and realtime queue listener, Reverb, scheduler, and Vite concurrently |
| `composer run dev-mail` | Start Laravel, a default-queue listener, and Vite together |
| `composer run dev` | Start Laravel and Vite without background queue workers |
| `php artisan serve` | Start Laravel dev server only |
| `php artisan reverb:start` | Start Laravel Reverb WebSocket server |
| `php artisan queue:work --queue=realtime,default` | Process both real-time outbox and email background queues |
| `php artisan schedule:work` | Run local Laravel console scheduler |
| `php artisan realtime:reconcile` | Manually run outbox delivery reconciliation command |
| `php artisan payments:reconcile-pending` | Reconcile payments pending for more than 90 seconds (last 24 hours only) with the gateway API |
| `php artisan migrate:fresh --seed` | Reset database completely and reseed all reference and demo data |
| `php artisan route:list` | Verify registered API and broadcasting routes |
| `php artisan tinker` | Interactive REPL for manual data manipulation |
| `php artisan test` | Run the PHPUnit test suite |
| `npm run dev` | Start Vite dev server (frontend) |
| `npm test` | Run Vitest tests (frontend) |
| `npm run lint` | Run ESLint check |
| `npm run typecheck` | Run `vue-tsc` type checker |
| `npm run build` | Production build of frontend |

## Common Problems & Troubleshooting

See KNOWN_ISSUES.md for the full bug history. Quick reference for common setup issues:

| Symptom | Likely Cause | Fix |
|---------|-------------|-----|
| Echo connection fails / WebSockets unavailable | Reverb not running or port 8085 blocked | Start `php artisan reverb:start` and verify `VITE_REVERB_*` match backend `.env` |
| Real-time notifications not arriving | `realtime` queue worker not running | Ensure `queue:work database --queue=realtime` is running |
| CORS error in browser console | `FRONTEND_URL`/`SANCTUM_STATEFUL_DOMAINS` mismatch, or `HandleCors` not prepended | Check `config/cors.php`, `bootstrap/app.php` |
| Account disabled (HTTP 401, code `ACCOUNT_DISABLED`) | `disabled_at` is set on user record | Super Admin must re-enable account via `PATCH /api/admin/users/{id}/enable` |
| Payment stays `awaiting_payment` after checkout | Webhook not delivered or provider credentials missing | Check `PAYMENT_PROVIDER` and the matching `FAPSHI_*`/`NOTCH_*` values, then run `php artisan payments:reconcile-pending` |
| Field rejected on create/update | Attribute is not in the model's `$fillable`; strict mode prevents silent discarding | Add it to `$fillable` or use `forceFill()` deliberately |
| 401 on every authenticated request | Token not attached, or Axios `Authorization` header issue | Check `api.ts` interceptor |
| 403 on attachment view | Requester lacks permission or file stored in private storage | Check user ownership, stage assignment, or department route |
