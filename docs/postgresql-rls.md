# Row-level security in PostgreSQL

Laravel checks every request. Row-level security makes PostgreSQL check again, so a mistake in the code cannot show one workspace's rows to another.

**State on 26 December 2026:** switched on in the local development database. Not switched on in production. What was done and checked is in the [activation report](2027-rls-activation-report.md).

## How it works

Two database roles:

| Role | Used for | May bypass the rules |
|---|---|---|
| Owner (`boughdigital`) | Migrations and switching the rules on or off | Yes, it owns the tables |
| Portal (`boughdigital_app`) | Every request, job and schedule | No. It owns nothing and cannot change tables |

Before each statement the portal tells PostgreSQL who is asking: the signed-in person and the workspace in the address. The values are set for one transaction only, so a reused connection never carries them over.

| Work | Context |
|---|---|
| Pages, portal API, MCP | The signed-in person and the workspace from the address |
| Jobs and schedules for a workspace | That workspace only (`RunsInWorkspace`) |
| Upwork and platform jobs | Platform tables only, no workspace data (`RunsOnPlatform`) |
| Super Admin | Every workspace, through their own account |
| Nobody | No rows |

A job that names neither contract gets no context and sees no rows.

The rules are in `App\Services\Security\RowLevelSecurity`. They cover workspace, client access, ownership, and the permission needed for money, client logins and leads. Which action a person may take stays in the Laravel policies.

`EXCLUDED` in the same class lists the tables without rules and why. The main one is `users`: sign-in has to find an account before anyone is known.

## Switch it on

Do this on a copy of the database first.

1. Back up the database.
2. Create the portal's role as a database administrator. Choose your own password.

   ```sql
   create role boughdigital_app login password '…' nosuperuser nobypassrls nocreatedb nocreaterole;
   grant connect on database boughdigital to boughdigital_app;
   ```

3. Add the owner to `.env`, leave the rest unchanged, and create the rules:

   ```
   DB_OWNER_USERNAME=boughdigital
   DB_OWNER_PASSWORD=…
   ```

   ```bash
   php artisan portal:rls enable
   ```

   The portal still works after this step, because the owner is not limited by the rules.

4. Change the portal's own login:

   ```
   DB_USERNAME=boughdigital_app
   DB_PASSWORD=…
   DB_RLS=true
   ```

5. Run `php artisan config:clear`, then restart PHP-FPM, Horizon and Reverb.
6. Run `php artisan portal:rls status`. It must say that row-level security is active and applies to the portal's role.
7. Open one page as each role.

Without a shell, `php artisan portal:rls sql` run on another machine prints the statements for step 3. Run them as the owner with the database tool of the host.

## Switch it off

1. Put the old `DB_USERNAME` and `DB_PASSWORD` back and set `DB_RLS=false`.
2. Clear the configuration cache and restart the workers.

That is enough, because the owner is not limited. To remove the rules as well, run `php artisan portal:rls disable`. No rows, tables or grants are changed.

## Migrations

The portal’s login cannot change tables. Run migrations as the owner: `php artisan migrate --database=pgsql_owner`. **Admin → Database** does this by itself.

## When you add a table

Add it to `rules()`, or to `EXCLUDED` with a reason. A test fails if you forget. When `DB_RLS` is on, migrations run as the owner and the rules are renewed after them.

## Tests

| Check | Result |
|---|---|
| Whole test suite as the restricted role, rules on | PASS: 720 tests, 7,288 assertions |
| Every page for every real account on a copy of the data | PASS: 3,159 requests, 0 server errors |
| Rehearsal on a copy of the development data: on, use, migrate, off, on | PASS |
| Reading without a context, from another workspace, and writing into another workspace | Refused |
| The portal's role switching the rules off | Refused |
| Browser workflows for all seven roles as the restricted role | PASS |

Run the suite this way with `composer test:rls`.

## Limits

- The rules trust the context the portal sets. Someone who can run any SQL as the portal's role could set another context. They protect against a missing filter, not against a taken-over server.
- `users` has no rules. Names and email addresses of all accounts can be read by the portal's role.
