# Queues and schedules

Slow work runs in the background: Claude calls, outreach, reminders, reports and Upwork.

| Queue | Work | Horizon processes in production | Longest job |
|---|---|---|---|
| `default` | Message labels and quick work | up to 6, shared with `outreach` | 180 s |
| `outreach` | Planned outreach | shared | 180 s |
| `ai` | Scores and proposals | 3 | 200 s |
| `reports` | Keyword reports, invoice reminders | 1 | 300 s |
| `connectors` | Google, Xero, lead finder, keyword gaps | 2 | 600 s |
| `upwork` | Upwork checks and drafts | 1, one call at a time | 600 s |

## Two ways to run it

| | Server with a shell | File-only hosting (production today) |
|---|---|---|
| Driver | `QUEUE_CONNECTION=redis` | `QUEUE_CONNECTION=database` |
| Worker | `php artisan horizon`, kept running by systemd or Supervisor | The scheduler starts a worker every minute |
| Start of a job | At once | Within a minute |
| Also needed | Redis 7 with a password, not reachable from outside | Nothing |

Both need one cron line:

```
* * * * * cd /path/to/portal && php artisan schedule:run >> /dev/null 2>&1
```

## Settings

| Key | With Redis | Without |
|---|---|---|
| `QUEUE_CONNECTION` | `redis` | `database` |
| `CACHE_STORE` | `redis` | `database` |
| `REDIS_CLIENT` | `phpredis`, or `predis` if the PHP extension is missing | — |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD` | your server | — |
| `DB_QUEUE_RETRY_AFTER`, `REDIS_QUEUE_RETRY_AFTER` | `900` | `900` |

The last value must be longer than the longest job. Otherwise a running job is started a second time.

Example for Supervisor:

```ini
[program:portal-horizon]
command=php /path/to/portal/artisan horizon
user=www-data
autostart=true
autorestart=true
stopwaitsecs=620
```

After each release run `php artisan horizon:terminate`. Supervisor starts it again with the new code.

## Schedule

| Every | Work |
|---|---|
| Minute | Planned outreach, new mail in Gmail, worker on file-only hosting, sign that the scheduler is alive |
| 5 minutes | Upwork expiry, Horizon figures |
| 15 minutes | Tracker sheets |
| Hour | Exchange rates, only with `PORTAL_FX_SOURCE=ecb` |
| Hour at :40 | Payments from Xero |
| Hour at :05 | Keyword positions that are due, only with a Semrush key |
| Hour at :10 | Drafts of invoice reminders |
| Hour at :20 | Drafts of keyword reports |
| Day at 18:00 UTC | Figures and reviews from Google |
| Day at 19:30 UTC | News from accepted sources |
| Day at 03:15 | Keeps the Upwork connection alive |

Repeating a step does not send or draft anything twice.

## Watching it

**Admin → Operations** shows when the worker and the scheduler were last seen, how much is waiting, and what failed. A failed job can be retried or dropped there. Admins of the workspace and Super Admins get a notification, at most once an hour for each kind of work. Horizon has its own page at `/horizon`, for Super Admins only.

## Adding a job

Implement `RunsInWorkspace` or `RunsOnPlatform`. Without one of them the job sees no data once row-level security is on. Put it on one of the queues above, and make it safe to run twice.

## Tests

Jobs were run by a real Horizon with a real Redis on the test database, not only checked for being queued: 41 jobs, none failed. In the browser story, a submitted piece was scored and a proposal was written by the queue, using a local stand-in for Claude. No job contacted an outside service.
