# Deployment

Target stack:

- Nginx
- PHP-FPM running Laravel
- PostgreSQL
- Redis
- Horizon queue workers
- Laravel Scheduler
- S3-compatible private storage

Environment defaults should use `DB_CONNECTION=pgsql`, `QUEUE_CONNECTION=redis`, and `CACHE_STORE=redis`. Queue workers should be supervised with systemd, Supervisor, or an equivalent process manager.

Create the first super admin with:

```bash
php artisan bough:create-super-admin admin@example.com "Admin Name"
```

## File-only hosting (current production)

Production currently has file access only (FTP, no shell, no Redis, no supervised worker). There the portal runs like this:

- **Cron**: the hosting control panel needs exactly one cron entry (use the server's real portal path):

  ```
  * * * * * cd /path/to/portal && php artisan schedule:run >> /dev/null 2>&1
  ```

- **Queue via the scheduler** (required for Upwork **Check for new jobs**: the check is queued and only runs when this worker runs; without the cron the page shows "The background worker isn't running — check the cron job"): `routes/console.php` schedules `queue:work --queue=upwork,default --stop-when-empty --max-time=50 --tries=1` every minute (`withoutOverlapping`). It only runs when `QUEUE_CONNECTION=database`. A worker stops taking new jobs after 50 seconds but always finishes the job it has; the longest Upwork job (discovery) has a 600 second timeout.
- **Environment keys** (set in the server `.env`):

  | Key | Value | Why |
  | --- | --- | --- |
  | `QUEUE_CONNECTION` | `database` | Jobs are stored in the `jobs` table; no Redis on the host. |
  | `DB_QUEUE_RETRY_AFTER` | `900` | Must be longer than the longest job timeout (600 s), or a running job is handed out twice. |
  | `CACHE_STORE` | `database` | Locks (`withoutOverlapping`, the one-at-a-time Upwork send lock) need a shared cache. |
  | `UPWORK_DRIVER` | `graphql` | Required in production. If it is missing the portal refuses to run Upwork work instead of quietly using fixtures. `fake` is for local work and tests only. |
  | `UPWORK_TIMEZONE` | e.g. `Australia/Sydney` | The day the 500-call Upwork budget resets. |

- **Upwork API key**: enter the client ID and secret on **Admin → Connections** (stored encrypted). They are no longer read from `.env`; remove any `UPWORK_CLIENT_ID` / `UPWORK_CLIENT_SECRET` lines from server `.env` files after saving them on Connections.
- **Migrations**: run from **/admin/database** after uploading files.
- **After deploy**: Connections → Upwork → **Check schema**. Job search and sending stay locked until the live schema confirms the fields the portal uses.

The Horizon/Redis setup above is the target for a host with a shell.

## Multi-workspace cutover

1. Back up PostgreSQL and the current release. Pause web writes, cron and workers during the cutover. Keep the Super Admin maintenance path available.
2. Deploy PHP and matching built assets together. Run pending migrations via **/admin/database** or `php artisan migrate` on shell hosts. The migration locks legacy assignment, grant and token tables. If validation fails, review the reported IDs with the data owner and retry after correction.
3. Before reopening writes, compare every assigned user ID, workspace ID and role with workspace_user, verify client grant counts and token scopes, and try a platform and a workspace login. Restart long-lived workers. Verify outbound password recovery mail.
4. If the migration failed transactionally, restore the previous code and assets before reopening. After a successful migration keep the new tables. Repair forward if memberships have changed. The old code cannot enforce new revocations or multiple roles. For disaster recovery reconcile newer writes with the backup before restoring a consistent release and database. The migration deliberately refuses destructive rollback.

## Global permission release

Follow the [controlled cutover and rollback plan](global-permissions.md) after the membership release. Keep the additive table and configured revocations. Deploying the older static policies after revocations can restore withdrawn access.
