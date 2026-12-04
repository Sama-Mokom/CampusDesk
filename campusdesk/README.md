# CampusDesk API

This directory contains the Laravel 13 API for CampusDesk. The active Vue application is in [`../Frontend/`](../Frontend/), and the project documentation starts at [`../README.md`](../README.md).

The API supports Sanctum token authentication, student request submission and tracking, fee tiers and Mobile Money payments, pickup receipts and counter handover, staff stage processing, department administration, Super Admin management, in-app notifications, real-time invalidation, and protected attachment access. See [`../Docs/API.md`](../Docs/API.md) for routes and [`../Docs/SECURITY.md`](../Docs/SECURITY.md) for authorization rules.

## Local development

Follow [`../Docs/DEVELOPMENT_SETUP.md`](../Docs/DEVELOPMENT_SETUP.md) for environment, database, mail, and queue setup. From this directory:

```bash
composer install
php artisan migrate --seed
composer run dev
```

`composer run dev` starts Laravel and the Vue dev server. Use `composer run dev-mail` when queued notification email must also be processed, or `composer run dev-realtime` to run the server, queues, Reverb, scheduler, and Vite together.

## Tests

```bash
php artisan test
```

On 4 December 2026 the suite passes 233 tests with 1,171 assertions. The focused Super Admin suite is `php artisan test tests/Feature/SuperAdminDashboardTest.php`. Current full-suite limitations are recorded in [`../Docs/TESTING.md`](../Docs/TESTING.md).
