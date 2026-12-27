# Release checklist

For the Portal 2027 release. Background is in [production-readiness.md](production-readiness.md). For a server with a shell, use the scripts in [deployment-strategy.md](deployment-strategy.md); they cover parts 1 to 3. Try every release on [staging](staging.md) first.

> **A push to `main` goes live at once.** `.github/workflows/deploy.yml` uploads the code by FTP on every push. It does not upload `vendor/`, and this release needs new PHP packages. Work through part 1 before anything reaches `main`.

## 1. Before the upload

- [ ] Decide where it will run: the present file-only hosting, or a server with a shell. See the table in [production-readiness.md](production-readiness.md).
- [ ] Back up the production database and files, and restore the backup once somewhere else to check it.
- [ ] Write down who is Super Admin. There should be two.
- [ ] Tell Admins and Super Admins that two-factor becomes required 7 days after the migration.
- [ ] Switch off the FTP workflow in GitHub before anything is merged: [deployment-strategy.md](deployment-strategy.md).
- [ ] Only if the FTP hosting stays: add `composer install --no-dev --optimize-autoloader` to the workflow and use `ftps`. FTP sends the password and the code unencrypted.
- [ ] Run `composer install --no-dev --optimize-autoloader` and `npm ci && npm run build` from the same commit.
- [ ] Tests, Pint and build pass.

## 2. Settings on the server

Start from [env.production.example](../deploy/env.production.example). `php artisan portal:check-config` checks this list and more.

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://…`, `SESSION_SECURE_COOKIE=true`
- [ ] `APP_KEY` unchanged. Client logins, two-factor and connections cannot be read without it. Keep a copy apart from the database backup.
- [ ] `PORTAL_OUTBOUND_MAIL` is `dry_run`
- [ ] `MAIL_MAILER` works, for password resets and client sign-in links
- [ ] `QUEUE_CONNECTION`, `CACHE_STORE` and `DB_QUEUE_RETRY_AFTER=900` as in [queue-infrastructure.md](queue-infrastructure.md)
- [ ] `UPWORK_DRIVER=graphql`
- [ ] The cron line exists

## 3. Upload and migrate

- [ ] Upload code, `vendor/` and `public_html/build` together
- [ ] Delete `bootstrap/cache/config.php`, `routes-v7.php`, `events.php`, `packages.php` and `services.php`
- [ ] Run the migrations from **Admin → Database**, or `php artisan migrate --force`. They only add, and cannot be rolled back.
- [ ] Restart the workers, where there are any

## 4. Check

With the scripts, the smoke test has already looked at the portal, workers, live updates and rules.

- [ ] Sign in as Super Admin and as one person of each role in use
- [ ] **Admin → Operations**: worker and scheduler seen in the last 5 minutes, nothing failed
- [ ] A private document downloads for someone with access and not for someone without
- [ ] Every client has a Team Leader. Without one, email to that client is held.
- [ ] **Admin → Roles & Permissions** is as expected

## 5. Later, one at a time

Give each step a few days before the next.

- [ ] Private S3 storage: [storage-configuration.md](storage-configuration.md)
- [ ] Redis and Horizon: [queue-infrastructure.md](queue-infrastructure.md)
- [ ] Reverb: [realtime-infrastructure.md](realtime-infrastructure.md)
- [ ] Collaboration server: [collaborative-editing.md](collaborative-editing.md)
- [ ] Row-level security: [postgresql-rls.md](postgresql-rls.md)
- [ ] Claude key with a monthly limit
- [ ] Live email, after one real email to your own address

## If something goes wrong

| Problem | Do this |
|---|---|
| Pages fail after the upload | Upload the previous code, `vendor/` and build. The new tables may stay. |
| Pages are empty after switching on row-level security | Put back the old database login and `DB_RLS=false` |
| Nothing runs in the background | Check the cron line, then **Admin → Operations** |
| Email must stop now | `PORTAL_OUTBOUND_MAIL=dry_run`, then clear the configuration cache |
| Data is damaged | Stop the cron and workers, restore into a new database, compare, then switch |

After going back to code from before this release, two-factor and the approval rules are gone, but the database still refuses client email without an approval.
