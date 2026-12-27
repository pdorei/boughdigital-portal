# Hosting requirements

For running the portal with all its parts on a server you can reach by SSH. Laravel stays as it is. Nothing has been ordered or set up.

**Decided:** Ubuntu 24.04 LTS, 4 processors, 8 GB of memory, about 160 GB NVMe, everything on one server. Files go to private S3-compatible storage.

## Size

| | Minimum | Recommended |
|---|---|---|
| Processors | 2 | 4 |
| Memory | 4 GB, with 2 GB swap | 8 GB |
| Disk | 40 GB SSD | 160 GB NVMe |
| For | A trial, a few people | The whole team and clients, everything on one server |

**How this was worked out.** In the [load test](2027-load-test-report.md), 50 people at once needed less than 1 processor and all parts together about 3.3 GB at the peak:

| Part | Highest memory |
|---|---|
| PHP, all 30 processes busy | 1,715 MB |
| Horizon and its workers | 894 MB |
| PostgreSQL | 482 MB |
| Collaboration server | 129 MB |
| Reverb | 66 MB |
| Nginx | 46 MB |
| Redis | 7 MB |

Production may start more workers than ran here, up to 13, at 60 to 70 MB each. A release needs room for a second copy of the code. The rest is reserve, because a server’s processors are slower than those of the computer used. Repeat the test on staging. The database is 15 MB today and a build is 28 MB; disk space mostly goes to files and backups.

## Software

| Part | Needed by the project | Install | Not in Ubuntu 24.04 by itself |
|---|---|---|---|
| PHP | **8.4.1 or later** (`composer.lock`, Symfony 8) | 8.5, as used here | Ubuntu has 8.3, which is too old. Use the `ondrej/php` packages |
| Node.js | 22.13 or later (`package-lock.json`) | 24, as used here | Ubuntu has 18. Use the NodeSource packages |
| PostgreSQL | 17, as developed and tested | 17 | Ubuntu has 16. Use the packages of postgresql.org |
| Redis | 6.2 or later; tested with 7.2 | 7 | Ubuntu has 7.0, which is enough |
| Nginx | 1.18 or later | 1.24 from Ubuntu | — |
| Supervisor, Certbot, logrotate, ufw | Any current one | From Ubuntu | — |

PHP packages: `php8.5-{fpm,cli,bcmath,curl,intl,mbstring,pgsql,redis,xml,zip}`. `pcntl`, `posix`, `ctype`, `dom`, `fileinfo`, `openssl` and `tokenizer` come with them. Node.js is only for the collaboration server; pages are built elsewhere.

## Settings, ready to copy

| File | For |
|---|---|
| [nginx.conf.example](../deploy/nginx.conf.example) | HTTPS, live updates and writing together through one address |
| [php-fpm.conf.example](../deploy/php-fpm.conf.example) | Processes, memory, uploads, OPcache |
| [postgresql-roles.sql](../deploy/postgresql-roles.sql), [postgresql.conf.example](../deploy/postgresql.conf.example) | Database, the two logins, memory, who may connect |
| [redis.conf.example](../deploy/redis.conf.example) | Password, memory limit, waiting jobs survive a restart |
| [supervisor.conf.example](../deploy/supervisor.conf.example) | Horizon, Reverb and collaboration, started again when they stop |
| [cron.example](../deploy/cron.example) | Schedule, health check, backup, restore check |
| [logrotate.example](../deploy/logrotate.example) | Logs, 14 days |
| [firewall.sh.example](../deploy/firewall.sh.example) | Only 80, 443 and SSH from your address |
| [env.production.example](../deploy/env.production.example), [env.staging.example](../deploy/env.staging.example) | `.env`, without secrets |
| [release.conf.example](../deploy/release.conf.example) | Releases and checks |

`php artisan portal:check-config` says which setting is missing or unsafe, and never shows its value. A release runs it by itself.

## Setting up, in this order

1. Packages, and automatic security updates (`unattended-upgrades`). 2 GB of swap.
2. User `portal` without administrator rights. SSH with keys only (`PasswordAuthentication no`, `PermitRootLogin no`).
3. Firewall, then `ss -ltnp`: PostgreSQL, Redis, Reverb and collaboration on `127.0.0.1` only.
4. PostgreSQL and Redis settings, database and two logins.
5. Folders and settings files as in [deployment-strategy.md](deployment-strategy.md). `mkdir /var/log/portal`, owner `portal`.
6. PHP-FPM pool. Remove the pool `www` that comes with the package.
7. Certificate: `mkdir -p /var/www/certbot`, start Nginx with only the port 80 part, then `certbot certonly --webroot -w /var/www/certbot -d portal.example.com --deploy-hook 'systemctl reload nginx'`. It renews by itself; try it with `certbot renew --dry-run`.
8. Nginx, Supervisor, cron, logrotate.
9. First release, then `health-check.sh`.

Do all of this for [staging](staging.md) first.

## PHP settings

| Setting | Value | Why |
|---|---|---|
| `pm` | `dynamic` | |
| `pm.max_children` | 15 with 4 GB, 30 with 8 GB | At about 80 MB each |
| `request_terminate_timeout`, `max_execution_time` | `120s`, `110` | A page that hangs ends by itself |
| `memory_limit` | `256M` | Large spreadsheets |
| `upload_max_filesize`, `post_max_size` | `25M`, `64M` | The portal allows 20 MB for each file |
| `opcache.enable`, `opcache.validate_timestamps` | `1`, `0` | Releases reload PHP-FPM |

## Open to the internet

Only 80 and 443, and SSH with keys, best limited to your addresses. PostgreSQL (5432), Redis (6379), Reverb (8080) and collaboration (6402) listen on `127.0.0.1` only.

## Files

Private S3 storage is recommended, with public access blocked and versioning on. See [storage-configuration.md](storage-configuration.md). Without it, files stay in `shared/storage` on the server and must be in the backup.

## Watching it

[health-check.sh](../deploy/health-check.sh) runs every 5 minutes. It asks the portal, workers, live updates, writing together and the database rules, and looks at the disk, memory, certificate and age of the backup. It is silent while all is well; otherwise it writes to `/var/log/portal/health.log` and to `ALERT_COMMAND`.

A server that is down cannot report itself. Let an outside service ask `https://portal.example.com/up` every minute as well.

| Log | Where |
|---|---|
| Portal | `shared/storage/logs`, one file a day, 14 days |
| PHP, Horizon, Reverb, collaboration, backup, health | `/var/log/portal` |
| Requests | `/var/log/nginx/portal.*.log` |

## If the present hosting stays

The portal also runs with file access and one cron line only. Background work then starts within a minute, people reload to see changes, and one person at a time edits a piece.
