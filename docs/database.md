# Database

Initial schema corrections applied:

- `workspaces.slug` is unique and active/inactive state is indexed.
- `users.workspace_id` is nullable only for platform users such as `super_admin`.
- Workspace data tables include `workspace_id` where it materially improves isolation and query performance.
- Structured JSON data uses PostgreSQL `jsonb` columns where the Phase 1 schema stores settings, metadata, and audit details.
- Client child tables use foreign keys to `clients`; services and policies verify the parent client belongs to the active workspace.
- `documents` was added as the client document library requested by the brief.
- `activity_log` includes `source`, `ip_address`, `user_agent`, and `request_id` while avoiding secret fields.
- Token authentication uses Sanctum `personal_access_tokens`.

Migration order:

1. Workspaces, users, auth/session tables.
2. Personal access tokens.
3. Clients, client children, documents, task/time tracking, client access, audit log.

Later phases should add content, SEO, reporting, outreach, integration, and queue-specific tables in dependency order after this foundation is green.

## Upwork (platform level, no workspace)

Tables: `upwork_runs`, `upwork_jobs`, `upwork_job_decisions`, `upwork_proposals`, `upwork_api_usage`. Settings and OAuth tokens live in `platform_integrations` (provider `upwork`, credentials encrypted).

`2026_12_19_002000_create_upwork_categories`:

- `upwork_categories`: `name`, `slug` (unique, never changed), `enabled`, `sort_order`, `keywords` / `good_fit` / `not_a_fit` / `sample_tags` (jsonb lists), `description`, `proposal_guidance`, `filters` (jsonb, null = use the global Search settings), `combined_search`. Seeded with Content and Website (insert only; keywords taken from the old track settings).
- `upwork_jobs.upwork_category_id` (nullable, restrict on delete: a used category cannot be deleted) and `match_rule` (`filters` or `focus_country`). Existing jobs were mapped from `track` (`content` → content, `wordpress` → website); their `track` values were left unchanged. New jobs write the category slug to `track`.
- `upwork_runs.upwork_category_id` (one-category check, null = all), `requested_by`, `queued_at`, `compare_modes`. Run status gains `queued`.

`2026_12_18_001900_add_upwork_api_budget_and_proposal_type`:

- `upwork_api_usage`: one row per day (`day` unique, in `UPWORK_TIMEZONE`) with `calls` (every Upwork request), `discovery_calls` (search + job details) and `by_kind` (jsonb counts per kind: search, details, token, account, connection_test, schema_check, identity, submit). `UpworkApiBudget` increments it under a row lock before each request.
- `upwork_proposals.proposal_type` (nullable): the job type Upwork returned in the job details (`hourly` / `fixed`). Null when details were not fetched; such a proposal cannot be sent through the API.

Columns added by `2026_12_14_001800` (Claude-managed flow, superseded):

- Reused by Apply (`UpworkApplyService`): `submit_token_hash`, `submit_token_expires_at`, `submit_token_used_at` (single-use confirm token, hash only), `submission_started_at`, `submission_error`, `upwork_proposal_id`.
- Kept but unused (deliberately not dropped; nothing reads or writes them): `upwork_proposals.claude_session_id`, `claude_session_url`, `preview_bid`, `preview_connects`, `submission_checked_at`, `submission_checked_by`, `call_log`; `upwork_runs.fired_at`, `claude_session_id`, `claude_session_url`, `summary`, `call_log`.
