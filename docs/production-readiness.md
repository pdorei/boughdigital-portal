# Production readiness

State on 27 December 2026. Nothing has been deployed.

**The code is ready for a trial on a staging server. It is not ready for full production use yet.** What is missing are a server, accounts, a staging run and an outside security test.

## What stands in the way

| | Needed | From |
|---|---|---|
| 1 | A server: [hosting-requirements.md](hosting-requirements.md). File-only hosting works, but without live updates, writing together or quick background work. | You |
| 2 | Safe releases. The present FTP upload leaves out `vendor/`, so the next push to `main` would break the site. | You, see [deployment-strategy.md](deployment-strategy.md) |
| 3 | The daily backup set up on the server, with a copy in another place | You, see [backup-and-recovery.md](backup-and-recovery.md) |
| 4 | A real S3 test, if files go to S3 | Bucket and key |
| 5 | A mail account and one real test email | You |
| 6 | An independent security test, before clients get access | Outside company |

Row-level security should be switched on in production before clients get access. It is on in the local database.

The three existing Admins must set up two-factor before **2 January 2027** in the local database. After that they are sent to the set-up page; nobody is locked out. In production the 7 days start with the migration.

## Where it can run

| | File-only hosting | Server with a shell |
|---|---|---|
| All pages and approvals | Yes | Yes |
| Two-factor | Yes | Yes |
| Background work | Within a minute | At once |
| Row-level security | Yes, if the host allows a second database role | Yes |
| Live updates (Reverb) | No | Yes |
| Several people in one piece | No, one person at a time | Yes |

I recommend the server, with 4 processors and 8 GB of memory. In the [load test](2027-load-test-report.md) 50 people at once needed less than 1 processor and 3.3 GB.

## Services

| Service | Needed for | If it is missing | Document |
|---|---|---|---|
| PHP 8.4.1 or later (8.5 recommended), PostgreSQL 17 | Everything | — | [deployment.md](deployment.md) |
| Cron | Schedules | No reminders, reports or outreach | [queue-infrastructure.md](queue-infrastructure.md) |
| Redis and Horizon | Quick background work | The database is used | [queue-infrastructure.md](queue-infrastructure.md) |
| Reverb | Live updates | People reload | [realtime-infrastructure.md](realtime-infrastructure.md) |
| Node.js 24 (at least 22.13) | Writing together | One person at a time | [collaborative-editing.md](collaborative-editing.md) |
| S3 | Private files off the server | Files stay on the server | [storage-configuration.md](storage-configuration.md) |
| Second database role | Row-level security | Laravel's checks only | [postgresql-rls.md](postgresql-rls.md) |

## Secrets

| Secret | Kept in |
|---|---|
| `APP_KEY` | `.env`, and a copy apart from the backups |
| Database passwords, for the portal and the owner | `.env` |
| `REDIS_PASSWORD`, `REVERB_APP_SECRET`, `COLLABORATION_SECRET` | `.env` |
| Mail and Google sign-in | `.env` |
| Claude, Upwork, Semrush, Slack, Google, Xero, WhatsApp and S3 keys | Entered in the portal, stored encrypted |

## What was tested

| Area | Built | Tested here | How | In production |
|---|---|---|---|---|
| Row-level security | Yes | PASS | On in the local database; all tests and browser workflows | Not on |
| Release and going back | Scripts | PASS | A separate folder on this computer | Not set up |
| Backup and recovery | Scripts | PASS | Restored into a new database | Not set up |
| Two-factor | Yes | PASS | Automated and browser | Not deployed |
| Queues | Yes | PASS | Real Redis and Horizon on this computer | Not deployed |
| Live updates | Yes | PASS | Real Reverb, five browsers | Not deployed |
| Writing together | Yes | PASS | Real server, two browsers | Needs Node.js |
| Private files | Yes | PASS on local storage | S3 only with a stand-in | **S3 NOT RUN** |
| Claude | Yes | PASS with a stand-in | No real call | BLOCKED: key |
| Client email | Yes | PASS, simulated | Nothing left this computer | BLOCKED: mail account |
| Semrush, Slack, Google sign-in, Upwork | Yes | PASS with stand-ins | No real call | BLOCKED: accounts |
| Gmail, Google files and data, Xero, WhatsApp, Places, WordPress | Yes | PASS with stand-ins | No real call | BLOCKED: accounts |
| Load, up to 50 people | — | PASS | On this computer | NOT RUN |
| Chrome, Firefox, WebKit | — | PASS | Test builds and imitated phones | — |
| Real Safari, real phones, screen readers | — | NOT RUN | — | — |

Totals: 996 automated tests with 10,595 assertions, run twice (with and without row-level security), 433 browser checks in Chrome and 258 in other browsers. See the [browser report](2027-browser-test-report.md).

## Watching it

- `GET /up` answers 200 while Laravel runs. Point an uptime service at it.
- **Admin → Operations**: last sign of worker and scheduler, waiting and failed jobs.
- `/horizon` for Super Admins.
- `http://127.0.0.1:6402/health` for the collaboration server.
- `php artisan portal:rls status` after each release, once row-level security is on. It ends with an error code when something is wrong.
- `storage/logs/laravel.log`: rotate it with `LOG_STACK=daily`.
- Free disk space and the age of the last backup.
- **Admin → Prompts and services → Data retention**: last removal, once Upwork or Semrush is connected.
- `journalctl -u php8.5-fpm` and the PHP-FPM log for `signal 11`, `signal 10` and `max_children`.
- The Nginx error log for `502` and `504`.

### Crashes seen on the Mac

During testing PHP crashed five times on this computer, and the test server sometimes answered 502. This is what the crash reports and logs show:

| What | Cause | On a Linux server |
|---|---|---|
| PHP-FPM, 26 December 16:07 and 21:33, 27 December 09:28 | Proven. The PostgreSQL library asks macOS for Kerberos settings in a copied process, which macOS forbids. `PGGSSENCMODE=disable` prevents it; none since | Cannot happen: that part of macOS is not there |
| PHP’s own small web server, 26 December 15:36 | Crash inside PHP. That server is meant for development only | Not used |
| PHP-FPM, 26 December 23:40 and 23:42 | **Not proven.** Crash inside PHP itself, twice, not seen again | **Watch this on staging** |
| 502 answers when a test started | Three test browsers left open by stopped runs asked about 200 times a second, and all 30 PHP processes were taken | The same limit exists. Set `pm.max_children` to the memory and watch it |

An error page of the portal itself was not among the causes of a 502: those answer 500 and are in the Laravel log. The test scripts now close everything they started, also after a stop.

On staging, let the portal run for a week with these alerts: any `signal` line in the PHP-FPM log, more than five 502 answers in five minutes, `max_children` reached. If a signal line appears, turn off OPcache’s JIT first, then update PHP.

## Backups and recovery

Scripts, settings and the tested recovery steps are in [backup-and-recovery.md](backup-and-recovery.md).

## Known limits

- Files are not scanned for viruses.
- Of 248 requirements, 166 are complete and 76 wait for a real account, server or file. 3 are partial, 2 wait for your decision and 1 for a file. See the [completion tracker](2027-completion-tracker.md) and the [external blocker checklist](external-blocker-checklist.md).
