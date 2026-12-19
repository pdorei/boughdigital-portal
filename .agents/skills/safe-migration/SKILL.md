---
name: safe-migration
description: Use when adding or changing database schema (new table, column, index, constraint, enum/JSON change) or when a migration fails or looks out of sync. Inspects schema, data and code first, writes an additive migration, runs only `php artisan migrate`, and verifies existing records. Never fresh/refresh/reset/rollback/wipe on the boughdigital database.
---

# Safe migration

Rules: AGENTS.md → "Critical Database Safety Rule", "Migrations", "PostgreSQL",
"Existing Data Is Important". The `boughdigital` database holds data that must
survive every change.

## Never

`migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback`,
`db:wipe`, `db:seed` as a "fix", dropping tables, truncating, or editing an
already-run migration. Not even "just locally". If one seems needed: STOP and
ask the user.

## Steps

1. **Confirm the target DB.** `php artisan migrate:status` and
   `php artisan tinker --execute="echo DB::connection()->getDatabaseName();" < /dev/null`.
   Expect `boughdigital` (dev) — act accordingly.
2. **Inspect the schema.** `php artisan db:table <table>` (or `db:show`).
   Read the existing migrations for that table under `database/migrations/`.
3. **Inspect the data.** Read-only counts/samples via tinker: how many rows,
   nulls, duplicates, values that would break a new constraint.
4. **Inspect code references.** `grep -rn` the table/column across `app/`,
   `resources/js/`, `routes/`, `database/`, `tests/` (models, `$fillable`,
   casts, resources, services, MCP tools, React).
5. **Write a new, additive migration** (`php artisan make:migration …`):
   - add nullable columns or columns with a default; backfill in a separate
     step if needed; tighten (NOT NULL / unique) only after data is clean;
   - rename/drop only when asked, and keep data (copy → switch code → drop later);
   - PostgreSQL-compatible Laravel schema builder; no raw SQL without reason;
   - a `down()` that is safe, but you will not run it.
6. **Run** `php artisan migrate` (nothing else).
7. **Verify**: `migrate:status` shows it ran; `db:table` shows the new shape;
   re-run the step-3 counts — existing rows are intact and backfilled values
   are correct; the changed page/API/MCP tool still works.
8. Update model casts/fillable, resources, and docs if the schema meaning changed.
9. Report with the `final-report` skill, including the "Database changes" line.

Production has no shell: migrations there run from **/admin/database** (see
the `deploy-file-upload` skill).
