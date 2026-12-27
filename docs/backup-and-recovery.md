# Backup and recovery

The scripts were tried on this computer with a copy of the development data. On production, nothing is set up yet.

## What is saved, every day

| Part | How | Why |
|---|---|---|
| Database | `pg_dump` as the **owner** | The portal’s own login may not see every row. With it the backup stops with an error |
| Private files | `storage/app` | Files that are not in S3. For S3 switch on versioning and a copy to a second bucket |
| Settings | `.env` | Without `APP_KEY`, client logins, two-factor and connections cannot be read again |

All three go into one encrypted file with a checksum. Redis is not saved: it holds waiting jobs, not business data.

## Set it up

1. Make a passphrase: `openssl rand -base64 32 > /etc/portal/backup.pass`, readable only by the backup user. **Keep a second copy away from the server**, for example in the company password manager. Without it no backup can be opened.
2. Put the owner’s password into `~/.pgpass`, readable only by the backup user.
3. Create `/etc/portal/backup.conf`:

   ```bash
   PORTAL_DIR=/srv/portal/shared
   BACKUP_DIR=/var/backups/portal
   PASS_FILE=/etc/portal/backup.pass
   DB_NAME=boughdigital
   DB_OWNER=boughdigital
   DB_ADMIN=postgres
   KEEP_DAYS=30
   OFFSITE_COMMAND='aws s3 cp "$BACKUP_FILE" s3://BUCKET/ && aws s3 cp "$CHECKSUM_FILE" s3://BUCKET/'
   ```

   Use another bucket, and best another provider, than the portal’s files. Its key should be able to add files but not delete them.
4. The two backup lines from [cron.example](../deploy/cron.example).

   Both end with an error code when something is wrong. [health-check.sh](../deploy/health-check.sh) warns when the newest backup is older than 26 hours. A failed monthly restore check only shows in `/var/log/portal/backup.log`, so read that once a month.
5. A release makes a backup too, before it migrates.

`PORTAL_DIR` is the folder that holds `.env` and `storage`.

## How long

30 days on the server. In the other place, let the bucket keep one a month for a year. Older files are removed only after a new backup is complete.

At worst one day of work is lost. If that is too much, add continuous archiving of PostgreSQL or a managed database with it.

## Is the backup good?

[restore-check.sh](../deploy/restore-check.sh) checks the newest backup, restores it into a new database with its own name, counts the main tables and removes that database again. It never opens the portal’s database.

| Tried | Result |
|---|---|
| Backup and restore check | PASS: 2 workspaces, 8 accounts, 2 clients, 38 migrations, as in the source |
| Damaged file | Refused |
| Wrong passphrase | Refused |
| Backup with the portal’s restricted login | Refused, no incomplete file left |
| The recovery steps below, up to step 7, then every page for every account | PASS: 3,150 requests; the only errors came from a bug that is fixed now |
| Copy to another folder as the second place | PASS |
| Copy to a real S3 bucket | **NOT RUN** |

## Recovery

1. **Stop everything that writes.** `php artisan down`, then stop cron, Horizon, Reverb and collaboration.
2. **Keep what is there.** Do not delete or overwrite the damaged database. It may hold newer work.
3. **Open the backup.** On a new server, first set it up as in [hosting-requirements.md](hosting-requirements.md).

   ```bash
   mkdir -m 700 restore && cd restore
   openssl dgst -sha256 -r portal-DATE.tar.enc        # compare with portal-DATE.sha256
   openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass file:/etc/portal/backup.pass -in portal-DATE.tar.enc | tar -xf -
   ```

4. **Restore into a new database.**

   ```bash
   createdb --username=postgres --owner=boughdigital portal_restored
   pg_restore --username=postgres --dbname=portal_restored --no-owner --role=boughdigital --no-privileges --exit-on-error database.dump
   ```

5. **Settings.** Use `env` from the backup as `.env`, with the same `APP_KEY`, and set `DB_DATABASE=portal_restored`. On a new server create the login `boughdigital_app` first, see [postgresql-rls.md](postgresql-rls.md).
6. **Files.** `tar -xzf files.tar.gz -C /srv/portal/shared`, only when files are not in S3.
7. **Rules and rights.** `php artisan config:clear`, `php artisan portal:rls enable`, then `php artisan portal:rls status`. It must say that row-level security is active.
8. **Check** before anyone gets in: compare counts, sign in as two different roles, open one private file, show one stored client login.
9. **Start** the services, then `php artisan up`.
10. Look in the old database for work done after the backup, and enter it by hand.

Practise this once before going live, and once a year. Write down how long it took.
