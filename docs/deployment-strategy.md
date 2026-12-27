# Safer releases

A proposal, with scripts that were tried on this computer. **Nothing here is switched on.** Today a push to `main` still uploads the code by FTP.

## What is wrong with the present way

| Problem | Effect |
|---|---|
| Every push to `main` goes live | No moment to check first |
| `vendor/` is not uploaded | This release needs new PHP packages, so **the next push would break the site** |
| Files are replaced one by one | People get a mix of old and new for minutes |
| Plain FTP | Password and code travel unencrypted |
| No backup, no health check, no way back | A mistake stays live until someone uploads again |

## How it would work

```
build one commit → copy it to the server → check settings → back up → migrate → switch → test → keep or go back
```

| Step | Where | Script |
|---|---|---|
| Build PHP packages and pages from one commit, with a checksum | GitHub or your computer | [build.sh](../deploy/build.sh) |
| Everything after that | Server | [release.sh](../deploy/release.sh) |

Folders on the server:

```
/srv/portal
├── current → releases/20270105…      the live one; Nginx points here
├── releases/                         the last 5
└── shared/.env, shared/storage       the same for every release
```

The switch is one renamed link, so nobody gets a half-uploaded portal. During backup and migration, people see “being updated”.

If the new release does not answer or fails a test, the script puts the earlier one back by itself. **Migrations stay.** They only add tables and columns, so the earlier code keeps working. Keep it that way: remove a column only one release after the last code that used it.

## All steps

| | Step | Done by |
|---|---|---|
| 1 | Prepare: one commit, checksum, new folder | `build.sh`, `release.sh` |
| 2 | Composer packages | `build.sh` |
| 3 | npm packages | `build.sh` |
| 4 | Build of the pages | `build.sh` |
| 5 | Check the settings | `portal:check-config` in `release.sh`. Nothing has changed yet |
| 6 | Database backup | `backup.sh` |
| 7 | Migrations, as the owner of the tables | `release.sh`, then the settings are checked again with row-level security |
| 8 | Switch the link | `release.sh` |
| 9–12 | PHP-FPM, Horizon, Reverb, collaboration | `RELOAD_COMMAND` |
| 13 | Health check at `/up` | `release.sh` |
| 14 | Smoke test: sign-in page, script, closed doors, HTTPS, migrations, rules, workers, both live connections | [smoke-test.sh](../deploy/smoke-test.sh) |
| 15 | Back to the earlier release when 8 to 14 fail | `release.sh` |

## Which push goes live today

`.github/workflows/deploy.yml` starts on **every push to `main`**, also a merged pull request, and has no other condition. It builds the pages, never runs Composer, and uploads everything by FTP on port 21. The file was not changed. Until it is replaced, **do not push or merge to `main`**.

To replace it: put the new file on a branch, take `deploy.yml` out in the same change, and first switch off the old workflow in GitHub (Actions → Deploy to FTP → Disable workflow). Otherwise that very merge would still upload by FTP.

## Setting it up once

1. Set up the server: [hosting-requirements.md](hosting-requirements.md).
2. Create a user `portal` without administrator rights, and the folders above.
3. Put `.env` into `shared`, readable only by that user.
4. Create `/etc/portal/release.conf` from [release.conf.example](../deploy/release.conf.example).

   Allow exactly those two `sudo` commands for the user, and no others.
5. Copy the scripts to `/srv/portal/tools`, so that a release never replaces the script that is running.
6. Replace `.github/workflows/deploy.yml` as described above. An example for GitHub that starts only by hand, for staging or production, is in [github-release.yml.example](../deploy/github-release.yml.example).

## Each release

1. Tests, Pint and build pass.
2. `deploy/build.sh out`
3. Release it on [staging](staging.md) first, and check it there.
4. Copy the build and its `.sha256` to the server.
5. `release.sh /etc/portal/release.conf portal-<commit>.tar.gz`
6. Go through part 4 of the [release checklist](deployment-checklist.md).

To go back later: `release.sh /etc/portal/release.conf --back`

## Tried on this computer

With a complete build, a separate folder and a separate database, and with the Nginx, PHP-FPM and Redis settings from `deploy/` (Nginx 1.26 on macOS, own certificate).

| Case | Result |
|---|---|
| Build of one commit | PASS: 27 MB, 28 seconds, no tests or settings inside |
| First release into an empty database, with row-level security | PASS |
| Second and third release | PASS |
| Wrong setting (`APP_DEBUG` on) | Refused, nothing changed |
| Migration that fails | PASS: the earlier release stayed live |
| Sign-in page broken while `/up` still answers | PASS: found by the smoke test, the earlier release was live again by itself |
| Going back by hand | PASS |
| A damaged build | Refused, nothing changed |
| HTTPS, live updates and writing together through Nginx | PASS |
| Health check: silent when well, alarm when a limit is passed | PASS |
| Backup made by the release, restored | PASS |
| Ubuntu itself, Supervisor, Certbot, ufw, logrotate, cron, `sudo` and GitHub | **NOT RUN**: not available here |
