---
name: final-report
description: Use when finishing any task in this repository, before handing back to the user. Produces the AGENTS.md final report with PASS / FAIL / NOT RUN for each check, the list of changed files, and one suggested git commit command (never runs it).
---

# Final report

Format and honesty rules: AGENTS.md → "Final Reports", "Runtime Verification".

## Steps

1. Collect changed files read-only: `git status --short` and `git diff --stat`.
2. Record what was actually run and its result. Anything not run is `NOT RUN`
   with the reason. Never claim PASS from a build alone.
3. Write the report:

```
Root cause / requirement:  <one or two sentences>
Files changed:             <path — what changed> (one per line; include new/deleted)
Architecture used:         <service/controller/policy/React/API/MCP pieces>
Database changes:          <migration file(s) + effect, or "None">
Authorization behavior:    <who can do what; workspace isolation>
Runtime verification:      PASS | FAIL | NOT RUN — <what was exercised>
Build status:              PASS | FAIL | NOT RUN — npm run build
Pint status:               PASS | FAIL | NOT RUN — vendor/bin/pint --test
Test status:               PASS | FAIL | NOT RUN — <command, counts, or reason>
```

   If tests were skipped for safety, use exactly:
   `Tests: NOT RUN — isolated test database not confirmed`.

4. End with **one** suggested commit command that stages only the listed
   files, for the user to run:

```
git add <files…> && git commit -m "<imperative summary>"
```

   Do not commit, push, or amend unless the user asked. Never stage `.env*`,
   `.claude/settings.local.json`, or credentials.
