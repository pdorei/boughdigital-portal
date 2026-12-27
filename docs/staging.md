# Staging

A copy of the portal to try every release before production. Nothing has been set up yet.

## Where

A second, small server is best: 2 processors, 4 GB, Ubuntu 24.04. Then a mistake on staging cannot touch production, and the set-up itself is practised once.

On the same server it works too, with everything in this table different. It then shares memory and processors with production, so do no load tests there.

## Nothing shared

| | Production | Staging |
|---|---|---|
| Folder, settings | `/srv/portal`, `/etc/portal` | `/srv/portal-staging`, `/etc/portal-staging` |
| Address | `portal.example.com` | `staging.example.com` |
| Database and logins | `boughdigital`, `boughdigital_app` | `portal_staging`, `portal_staging_app` |
| Redis | Numbers 0 and 1, `portal-` | Numbers 2 and 3, `portal-staging-` |
| Queue | `portal_horizon:` | `portal_staging_horizon:` |
| Cookie | `portal-session` | `portal-staging-session` |
| Live updates | Port 8080, own key and secret | Port 8081, own key and secret |
| Writing together | Port 6402, own secret | Port 6403, own secret |
| Files | Own bucket and key | Own bucket and key |
| `APP_KEY` | Its own | Its own |
| Google sign-in, Xero and others | Own app and callback address | Own test app, callback on `staging.example.com` |
| User, PHP-FPM, Supervisor | `portal` | `portal-staging`, socket `/run/php/portal-staging.sock` |

Start from [env.staging.example](../deploy/env.staging.example). Put the names of production into `PORTAL_PRODUCTION_…` there. `php artisan portal:check-config` then refuses a staging copy that shares its address, database, Redis prefix or bucket with production.

The other server files come from the same examples, with every name changed:

```bash
deploy/staging-files.sh staging-files staging.example.com
```

They run as their own user, `portal-staging`, who cannot read the files of production. PHP-FPM and Redis settings for the whole server exist only once.

Let only your own addresses in. Add to the HTTPS part of Nginx, with the server’s own address too, because the release tests come from there:

```nginx
allow 203.0.113.10;   # office
allow 198.51.100.20;  # this server
deny all;
add_header X-Robots-Tag "noindex, nofollow" always;
```

## Nothing leaves

With `APP_ENV=staging` the portal enforces this itself, whatever `.env` says:

| | On staging |
|---|---|
| Email to clients and prospects | Recorded, not sent |
| Sign-in links and password resets | Written to the log, or shown by a mail catcher such as Mailpit on the same server |
| Upwork | Invented jobs, no proposals sent |
| Slack | Off |
| Every other outside service | May not create, change, send or publish anything (`PORTAL_LIVE_SERVICES`) |

The list is `staging_overrides` in `config/portal.php`. **A new outside service needs its switch there, or has to check `portal.live_services` before it writes.**

For automated browser tests, set `PORTAL_OFFLINE=true`. Then the portal reaches nothing outside its own computer.

Claude may be connected with its own key and a small monthly limit. Then only invented texts go to it.

## Data

Make workspaces, clients and people by hand, with invented names and addresses at `example.com`. That is enough for every workflow.

**Do not copy production.** It holds client logins, prices and personal data. If a problem can only be found with real data, the owner of the data approves it in writing, the copy is restored on a server with the same protection as production, and it is deleted afterwards. Stored keys and client logins cannot be read there, because `APP_KEY` differs. That is intended.

## Order

1. Set up the server as in [hosting-requirements.md](hosting-requirements.md), with the names above.
2. Release the commit you want to put live, with the same build file that production will get.
3. `portal:check-config`, `smoke-test.sh` and `health-check.sh` pass.
4. Create a Super Admin, two-factor, a workspace and one person for each role.
5. Go through one piece: brief, writing with two people, score, client approval, held and approved email, upload, invoice.
6. Try to go back with `--back`, and restore a backup.
7. Switch on S3, then one outside service at a time with its test account.
8. Load test with 5, 10, 25 and 50 people.
9. Let it run for a week. Look at the health log, failed jobs and memory.
10. Independent security test, against staging.
11. Production.
