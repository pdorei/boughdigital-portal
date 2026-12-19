---
name: deploy-file-upload
description: Use when preparing, performing or checking a production release of the portal. Production has file access only (FTP, no shell), so this covers building assets locally, uploading changed files plus public_html/build, deleting stale bootstrap cache files, running migrations from /admin/database, the scheduler cron line, running the queue via the scheduler, and post-deploy checks.
---

# Deploy by file upload

Production (`portal.boughdigital.com`) has **file access only**: no SSH, no
`php artisan`, no long-running processes. Everything below works within that.
See also README.md ("production upload") and `.github/workflows/deploy.yml`
(push to `main` → `npm ci && npm run build` → FTP upload).

## 1. Build locally

1. `npm ci && npm run build` — produces `public_html/build` (manifest + assets).
2. `vendor/bin/pint --test` passes; tests per `safe-testing`.
3. If `composer.json`/`composer.lock` changed, `vendor/` must be uploaded too
   (built with `composer install --no-dev --optimize-autoloader`).

## 2. Upload

- Changed source files (`app/`, `config/`, `routes/`, `resources/views/`,
  `database/migrations/`, `bootstrap/app.php`, …).
- **All of `public_html/build`** from the same build — the manifest and
  hashed assets must match.
- Never upload `.env`, `.env.*`, `.git`, `node_modules`, `storage/logs`,
  `tests/`, or local `storage/app` files.
- Production `.env` is edited on the server only; never copy the local one.

## 3. Clear stale caches (delete via FTP)

    bootstrap/cache/config.php
    bootstrap/cache/routes-v7.php
    bootstrap/cache/events.php

A stale cache keeps old config/routes/listeners alive after an upload.

## 4. Migrations — from the browser

Sign in as Super Admin → **Configuration → Database** (`/admin/database`) →
Refresh status → review the pending migration files → **Run pending
migrations** → confirm the upload is complete. Do not use the rollback or
seed actions on production unless the user explicitly asks. Migrations must
already follow `safe-migration` (additive, data-safe).

## 5. Scheduler (cron) and queue

The hosting control panel must have one cron entry (path is the server's
portal root):

    * * * * * cd /path/to/portal && php artisan schedule:run >> /dev/null 2>&1

There is no supervised worker, so the **queue runs via the scheduler**: the
`queue:drain` entry in `routes/console.php`
(`queue:work --queue=upwork,default --stop-when-empty --max-time=50 --tries=1`,
every minute, `withoutOverlapping`, only when `QUEUE_CONNECTION=database`)
drains the queue each minute. Production `.env` also needs
`DB_QUEUE_RETRY_AFTER=900`, `CACHE_STORE=database` and `UPWORK_DRIVER=graphql`
(see docs/deployment.md). Before deploying a queued feature, confirm that
entry exists and `QUEUE_CONNECTION` in production uses a backend the host has
(e.g. `database`, not `redis`, if Redis is unavailable). If either is
missing, queued jobs (e.g. `DiscoverUpworkJobs`) never run — report it.

## 6. Checks after deploy

1. `/login` loads with styles/JS (no Vite manifest error).
2. `/admin/database` shows **no pending migrations**.
3. The changed workflow works in the browser (Super Admin and a workspace user).
4. Workspace logos still render; a private document still downloads via its
   `download_url`.
5. Scheduler is alive: a recent `last run` on scheduled features (e.g. Upwork overview).
6. `storage/logs/laravel.log` (via FTP) has no new errors since the upload.

Report with `final-report`; list what was uploaded and which checks were actually done.
