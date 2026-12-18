---
name: safe-testing
description: Use before running any automated test (php artisan test, composer test, phpunit, pest, a single test file or filter). Confirms the test database name ends in _testing via phpunit.xml, the TestCase guard and the absence of a cached config; if isolation cannot be confirmed, does not run tests and reports "Tests: NOT RUN".
---

# Safe testing

Rules: AGENTS.md → "Testing Database Safety". Tests use `RefreshDatabase`
and would wipe whatever database they connect to.

## Steps — all must pass before any test command

1. **phpunit.xml** forces the testing DB:
   `grep -n 'DB_DATABASE' phpunit.xml` → `<env name="DB_DATABASE" value="boughdigital_testing" force="true"/>`.
2. **TestCase guard is intact:** `tests/TestCase.php` still refuses to boot
   when the database name does not end in `_testing`. Never remove or weaken it.
3. **No cached config:** `ls bootstrap/cache/config.php` must say "No such
   file". If it exists, run `php artisan config:clear` (a cached config
   ignores phpunit.xml env values).
4. **No override in the shell/env files:** `env | grep DB_DATABASE` is empty
   or ends in `_testing`; no `.env.testing` pointing at `boughdigital`
   (`grep DB_DATABASE .env.testing 2>/dev/null`).
5. **The testing DB exists** (PostgreSQL `boughdigital_testing`). Never create
   it by copying or renaming `boughdigital`.

## Run

- Prefer `composer test` (clears config, then `php artisan test`), or
  `php artisan test --filter=…` for one area.
- Never pass `--env` / `DB_DATABASE=` that points elsewhere.

## If any check fails or is unclear

Do not run the suite. Report exactly:

    Tests: NOT RUN — isolated test database not confirmed

and say which check failed. Preserving development data beats a green suite.

Never delete development data, edit tests, or loosen assertions to make tests pass.
