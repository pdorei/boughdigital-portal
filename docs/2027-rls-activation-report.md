# Row-level security: activation and data check

26 December 2026, local development database `boughdigital`. Production was not touched.

**Row-level security is on, and no data was lost.** The portal now signs in to PostgreSQL with a restricted role, so the database itself refuses rows a person may not see.

## State

| | Before | Now |
|---|---|---|
| Portal signs in as | `boughdigital`, the owner of the tables | `boughdigital_app`, which owns nothing |
| May bypass the rules | Yes | No |
| Tables with rules | 0 | 69 |
| Rules | 0 | 276 |
| Migrations run as | The same login | The owner: `php artisan migrate --database=pgsql_owner` |

Fourteen tables have no rules, each for a stated reason, for example `users`: sign-in must find an account before anyone is known. The list is in `RowLevelSecurity::EXCLUDED`.

## What was done

1. A new backup was made outside the repository, with a checksum, and restored once to prove it.
2. The whole change was rehearsed on that copy: on, use, off, on.
3. The rules and the restricted login were switched on in `boughdigital`.
4. A second backup was made before the later migration `2026_12_26_001000`, which was also rehearsed on a copy first.

The backups are in the `backups` folder next to the project. Earlier ones were kept. The old settings file is there too.

## Is all data still there?

Yes. A fingerprint of every row was compared before and after, as an administrator who sees everything.

| Check | Result |
|---|---|
| Rows and contents of all 73 tables, in the columns that existed before | PASS, identical |
| Accounts, workspaces, clients | 8, 2 and 2, as before |
| Passwords, roles, grants | PASS, unchanged |
| Two-factor deadline of the three existing Admins | PASS, unchanged: 2 January 2027 |

If the portal shows fewer rows to someone, that is the rules at work and not lost data. To count everything, use an administrator login in PostgreSQL.

## Who sees what

Checked again later the same day with only reading requests, as the portal’s own login, for all 8 accounts in both workspaces: each one sees the clients, documents and tasks of its own workspace and grants, and nothing else. **PASS**

The rule for exchange rates was changed so that the weekly job may add rates. Three more migrations are in place; the contents of all earlier tables are unchanged.

## Does the portal still work?

| Check | Result |
|---|---|
| All tests as the restricted role, and again as the owner | PASS: 720 tests each time, 7,288 assertions |
| Every page and list for every real account, on an exact copy of the data | PASS: 3,159 requests, 0 server errors |
| Browser workflows with real queue, live-update and collaboration servers | PASS, see the [browser report](2027-browser-test-report.md) |
| Real queue workers: each job sees only its own workspace, also after another job | PASS |

## Going back

1. Put the earlier `DB_USERNAME` and `DB_PASSWORD` back in `.env` and set `DB_RLS=false`.
2. Run `php artisan config:clear` and restart the workers.

Nothing in the database has to change, because the owner is not limited by the rules. How it works and how to switch it on elsewhere is in [postgresql-rls.md](postgresql-rls.md).
